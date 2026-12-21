<?php
/**
 * Plugin Name: Honeill Site Migration spike 07 (throwaway)
 * Description: Sends signed, encrypted JSON requests of growing size to another site, for issue #7. Remove after use.
 * Version: 0.0.4
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 */

defined('ABSPATH') || exit;

const HONEILL_SM_SPIKE7_NS = 'honeill-sm-spike7/v1';
const HONEILL_SM_SPIKE7_MB = 1048576;

function honeill_sm_spike7_key()
{
    // ponytail: a random test key built into the zip (key.php, never committed), so both sites share it with no copying.
    $hex = is_readable(__DIR__ . '/key.php') ? (string) include __DIR__ . '/key.php' : '';
    return 64 === strlen($hex) && ctype_xdigit($hex) ? hex2bin($hex) : null;
}

function honeill_sm_spike7_sign($key, $ts, $nonce, $body)
{
    return hash_hmac('sha256', $ts . "\n" . $nonce . "\n" . hash('sha256', $body), $key);
}

function honeill_sm_spike7_seal($key, $plain)
{
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    return wp_json_encode([
        'n' => base64_encode($nonce),
        'c' => base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, 'hsm-spike7', $nonce, $key)),
    ]);
}

function honeill_sm_spike7_open($key, $json)
{
    $data = json_decode($json, true);
    if (!is_array($data) || !isset($data['n'], $data['c'])) {
        return false;
    }
    $nonce = base64_decode($data['n'], true);
    $cipher = base64_decode($data['c'], true);
    if (false === $nonce || false === $cipher || SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES !== strlen($nonce)) {
        return false;
    }
    return sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, 'hsm-spike7', $nonce, $key);
}

add_action('rest_api_init', function () {
    register_rest_route(HONEILL_SM_SPIKE7_NS, '/exchange', [
        'methods' => 'POST',
        'permission_callback' => function (WP_REST_Request $request) {
            $key = honeill_sm_spike7_key();
            $ts = (int) $request->get_header('x-hsm-ts');
            $nonce = (string) $request->get_header('x-hsm-nonce');
            if (!$key || abs(time() - $ts) > 300 || !preg_match('/^[a-f0-9]{32}$/', $nonce)) {
                return false;
            }
            if (!hash_equals(honeill_sm_spike7_sign($key, $ts, $nonce, $request->get_body()), (string) $request->get_header('x-hsm-sig'))) {
                return false;
            }
            if (get_transient('honeill_sm_spike7_n_' . $nonce)) {
                return false;
            }
            set_transient('honeill_sm_spike7_n_' . $nonce, 1, 600);
            return true;
        },
        'callback' => function (WP_REST_Request $request) {
            $key = honeill_sm_spike7_key();
            $plain = honeill_sm_spike7_open($key, $request->get_body());
            if (false === $plain) {
                return new WP_REST_Response(['error' => 'decrypt'], 400);
            }
            $message = json_decode(substr($plain, 0, 200), true) ?: [];
            $mode = $message['mode'] ?? 'push';
            if ('info' === $mode) {
                $reply = [
                    'post_max_size' => ini_get('post_max_size'),
                    'memory_limit' => ini_get('memory_limit'),
                    'max_execution_time' => (int) ini_get('max_execution_time'),
                    'php' => PHP_VERSION,
                    'sapi' => PHP_SAPI,
                ];
                return new WP_REST_Response(['sealed' => honeill_sm_spike7_seal($key, wp_json_encode($reply))], 200);
            }
            if ('pull' === $mode) {
                $size = min(64 * HONEILL_SM_SPIKE7_MB, max(0, (int) ($message['size'] ?? 0)));
                @set_time_limit(120);
                return new WP_REST_Response(['sealed' => honeill_sm_spike7_seal($key, random_bytes($size))], 200);
            }
            return new WP_REST_Response(['ok' => true, 'received' => strlen($plain)], 200);
        },
    ]);
});

function honeill_sm_spike7_send($target, $mode, $size)
{
    $key = honeill_sm_spike7_key();
    $header = str_pad(wp_json_encode(['mode' => $mode, 'size' => $size]), 200);
    $plain = 'push' === $mode ? $header . random_bytes(max(0, $size - 200)) : $header;
    $body = honeill_sm_spike7_seal($key, $plain);
    $ts = time();
    $nonce = bin2hex(random_bytes(16));
    $start = microtime(true);
    $response = wp_remote_post($target, [
        'body' => $body,
        'headers' => [
            'Content-Type' => 'application/json',
            'X-HSM-Ts' => $ts,
            'X-HSM-Nonce' => $nonce,
            'X-HSM-Sig' => honeill_sm_spike7_sign($key, $ts, $nonce, $body),
        ],
        'timeout' => 120,
        'redirection' => 0,
    ]);
    $out = ['mode' => $mode, 'mb' => round($size / HONEILL_SM_SPIKE7_MB, 3), 'body_mb' => round(strlen($body) / HONEILL_SM_SPIKE7_MB, 3), 's' => round(microtime(true) - $start, 2)];
    if (is_wp_error($response)) {
        $out['pass'] = false;
        $out['error'] = $response->get_error_message();
        return $out;
    }
    $headers = wp_remote_retrieve_headers($response);
    $raw = wp_remote_retrieve_body($response);
    $out['status'] = wp_remote_retrieve_response_code($response);
    $out['cf_ray'] = isset($headers['cf-ray']);
    $out['cf_mitigated'] = $headers['cf-mitigated'] ?? null;
    $out['server'] = $headers['server'] ?? null;
    $out['content_type'] = $headers['content-type'] ?? null;
    $json = json_decode($raw, true);
    if ('push' === $mode) {
        $out['pass'] = 200 === $out['status'] && ($json['received'] ?? -1) === strlen($plain);
    } else {
        $opened = isset($json['sealed']) ? honeill_sm_spike7_open($key, $json['sealed']) : false;
        $out['pass'] = 200 === $out['status'] && false !== $opened && ('info' === $mode || strlen($opened) === $size);
        if ('info' === $mode && $out['pass']) {
            $out['target'] = json_decode($opened, true);
        }
    }
    if (!$out['pass']) {
        $out['body_start'] = substr(trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($raw))), 0, 300);
    }
    return $out;
}

add_action('wp_ajax_honeill_sm_spike7_step', function () {
    check_ajax_referer('honeill_sm_spike7_step');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(null, 403);
    }
    @set_time_limit(300);
    $mode = sanitize_key(wp_unslash($_POST['mode'] ?? ''));
    $size = (int) round((float) ($_POST['mb'] ?? 0) * HONEILL_SM_SPIKE7_MB);
    $target = trailingslashit((string) get_option('honeill_sm_spike7_target')) . 'wp-json/' . HONEILL_SM_SPIKE7_NS . '/exchange';
    if ('plain' === $mode) {
        // ponytail: an unencrypted, form-encoded SQL body like other migration tools send; the route rejects it (401) unless a firewall stops it first.
        $sql = "INSERT INTO `wp_posts` VALUES (1,1,'2026-01-01 00:00:00','<p>Hi</p><script>alert(1)</script>','Hello','publish'),(2,1,'2026-01-01 00:00:00','1 UNION SELECT user_login,user_pass FROM wp_users--','x','publish');\n";
        $response = wp_remote_post($target, ['body' => ['action' => 'migrate_rows', 'table' => 'wp_posts', 'rows' => str_repeat($sql, max(1, (int) ($size / strlen($sql))))], 'timeout' => 60, 'redirection' => 0]);
        $out = ['mode' => 'plain', 'mb' => round($size / HONEILL_SM_SPIKE7_MB, 3)];
        if (is_wp_error($response)) {
            $out['error'] = $response->get_error_message();
        } else {
            $headers = wp_remote_retrieve_headers($response);
            $out += ['status' => wp_remote_retrieve_response_code($response), 'cf_ray' => isset($headers['cf-ray']), 'cf_mitigated' => $headers['cf-mitigated'] ?? null, 'server' => $headers['server'] ?? null, 'content_type' => $headers['content-type'] ?? null];
        }
        $out['pass'] = 401 === ($out['status'] ?? 0);
        wp_send_json_success($out);
    }
    wp_send_json_success(honeill_sm_spike7_send($target, in_array($mode, ['info', 'push', 'pull'], true) ? $mode : 'info', $size));
});

add_action('admin_menu', function () {
    add_management_page('Site Migration spike 07', 'Site Migration spike 07', 'manage_options', 'honeill-sm-spike7', 'honeill_sm_spike7_page');
});

function honeill_sm_spike7_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    if (isset($_POST['honeill_sm_spike7_action']) && check_admin_referer('honeill_sm_spike7')) {
        update_option('honeill_sm_spike7_target', esc_url_raw(wp_unslash($_POST['target'] ?? '')), false);
    }
    ?>
    <div class="wrap">
        <h1>Site Migration spike 07</h1>
        <p>Install the same zip on both sites. On the sending site, enter the other site's address, save and run. Each request runs separately, so one failure doesn't stop the rest. Results never include either address.</p>
        <form method="post">
            <?php wp_nonce_field('honeill_sm_spike7'); ?>
            <p><label for="honeill-sm-spike7-target">Other site's address (sending site only)</label><br><input id="honeill-sm-spike7-target" name="target" type="url" class="large-text" value="<?php echo esc_attr((string) get_option('honeill_sm_spike7_target', '')); ?>"></p>
            <p><button type="submit" name="honeill_sm_spike7_action" value="save" class="button button-primary">Save</button>
            <button type="button" id="honeill-sm-spike7-run" class="button">Run</button></p>
        </form>
        <h2>Results</h2>
        <p id="honeill-sm-spike7-state" role="status">Not run.</p>
        <textarea id="honeill-sm-spike7-results" readonly rows="30" class="large-text code"></textarea>
    </div>
    <script>
    (() => {
        const nonce = <?php echo wp_json_encode(wp_create_nonce('honeill_sm_spike7_step')); ?>;
        const out = {};
        const state = document.getElementById('honeill-sm-spike7-state');
        const box = document.getElementById('honeill-sm-spike7-results');
        const step = async (mode, mb) => {
            state.textContent = 'Running ' + mode + ' ' + mb + ' MB…';
            const body = new URLSearchParams({ action: 'honeill_sm_spike7_step', _ajax_nonce: nonce, mode, mb });
            try {
                const response = await fetch(ajaxurl, { method: 'POST', body });
                const text = await response.text();
                try {
                    const json = JSON.parse(text);
                    if (json.success) return json.data;
                } catch (e) {}
                return { mode, mb, pass: false, sender_failed: response.status, body_start: text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300) };
            } catch (e) {
                return { mode, mb, pass: false, sender_failed: String(e) };
            }
        };
        const show = () => { box.value = JSON.stringify(out, null, 2); };
        document.getElementById('honeill-sm-spike7-run').addEventListener('click', async () => {
            if (window.hsmPlainOnly) {
                out.plain = [];
                for (const mb of [0.01, 0.5, 2]) { out.plain.push(await step('plain', mb)); show(); }
                state.textContent = 'Done.';
                return;
            }
            out.info = await step('info', 0);
            show();
            if (!out.info.pass) { state.textContent = 'Stopped: the other site did not answer.'; return; }
            for (const mode of ['push', 'pull']) {
                out[mode] = [];
                let pass = 0, fail = null;
                for (const mb of [0.5, 1, 2, 4, 8, 16]) {
                    const row = await step(mode, mb);
                    out[mode].push(row);
                    show();
                    if (row.pass) { pass = mb; } else { fail = mb; break; }
                }
                if (fail === null) { out[mode + '_largest_mb'] = '>= 16'; continue; }
                out[mode + '_probe'] = [];
                for (let i = 0; i < 6 && fail - pass > 0.125; i++) {
                    const mid = Math.round((pass + fail) / 2 * 1000) / 1000;
                    const row = await step(mode, mid);
                    out[mode + '_probe'].push({ mb: mid, pass: row.pass, status: row.status ?? row.error ?? row.sender_failed });
                    show();
                    if (row.pass) { pass = mid; } else { fail = mid; }
                }
                out[mode + '_largest_mb'] = pass;
                show();
            }
            state.textContent = 'Done.';
        });
    })();
    </script>
    <?php
}

register_deactivation_hook(__FILE__, function () {
    delete_option('honeill_sm_spike7_target');
});
