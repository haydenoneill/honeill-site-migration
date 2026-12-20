<?php
/**
 * Plugin Name: Honeill Site Migration spike 06 (throwaway)
 * Description: Checks sodium, carrying on after replying, signed requests to the site itself and WP-Cron, for issue #6. Remove after use.
 * Version: 0.0.2
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 */

defined('ABSPATH') || exit;

const HONEILL_SM_SPIKE6_OPTION = 'honeill_sm_spike6';
const HONEILL_SM_SPIKE6_NS = 'honeill-sm-spike6/v1';

function honeill_sm_spike6_key()
{
    return hash_hmac('sha256', 'honeill-sm-spike6', wp_salt('auth'), true);
}

function honeill_sm_spike6_sign($ts, $nonce, $body)
{
    return hash_hmac('sha256', $ts . "\n" . $nonce . "\n" . hash('sha256', $body), honeill_sm_spike6_key());
}

// One option per result, written by whichever request finds it, read straight from the database.
function honeill_sm_spike6_record($key, $value)
{
    update_option(HONEILL_SM_SPIKE6_OPTION . '__' . $key, $value, false);
}

function honeill_sm_spike6_results()
{
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like(HONEILL_SM_SPIKE6_OPTION . '__') . '%'));
    $out = [];
    foreach ($rows as $row) {
        $out[substr($row->option_name, strlen(HONEILL_SM_SPIKE6_OPTION) + 2)] = maybe_unserialize($row->option_value);
    }
    if (isset($out['started'])) {
        $out['viewed_s_after_start'] = time() - $out['started'];
    }
    return $out;
}

function honeill_sm_spike6_clear()
{
    global $wpdb;
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like(HONEILL_SM_SPIKE6_OPTION . '__') . '%'));
    wp_cache_flush();
}

function honeill_sm_spike6_crypto_checks()
{
    $out = [
        'php' => PHP_VERSION,
        'sapi' => PHP_SAPI,
        'sodium_extension' => extension_loaded('sodium'),
        'sodium_library' => defined('SODIUM_LIBRARY_VERSION') ? SODIUM_LIBRARY_VERSION : null,
    ];
    if (!extension_loaded('sodium')) {
        return $out;
    }
    try {
        $a = sodium_crypto_kx_keypair();
        $b = sodium_crypto_kx_keypair();
        [$a_rx, $a_tx] = sodium_crypto_kx_client_session_keys($a, sodium_crypto_kx_publickey($b));
        [$b_rx, $b_tx] = sodium_crypto_kx_server_session_keys($b, sodium_crypto_kx_publickey($a));
        $out['kx'] = hash_equals($a_tx, $b_rx) && hash_equals($a_rx, $b_tx);

        $key = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $plain = random_bytes(1048576);
        $start = hrtime(true);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(gzdeflate($plain, 1), 'headers', $nonce, $key);
        $back = gzinflate(sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, 'headers', $nonce, $key));
        $out['aead_1mb'] = $back === $plain;
        $out['aead_1mb_ms'] = round((hrtime(true) - $start) / 1e6, 1);
        $out['aead_rejects_tampering'] = false === @sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, 'other', $nonce, $key);

        $ss_key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($ss_key);
        $c1 = sodium_crypto_secretstream_xchacha20poly1305_push($state, 'one');
        $c2 = sodium_crypto_secretstream_xchacha20poly1305_push($state, 'two', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        $pull = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $ss_key);
        [$m1] = sodium_crypto_secretstream_xchacha20poly1305_pull($pull, $c1);
        [$m2, $tag] = sodium_crypto_secretstream_xchacha20poly1305_pull($pull, $c2);
        $out['secretstream'] = $m1 === 'one' && $m2 === 'two' && $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;

        $start = hrtime(true);
        sodium_crypto_pwhash(32, 'a test passphrase', random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES), SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $out['argon2id_interactive_ms'] = round((hrtime(true) - $start) / 1e6, 1);
    } catch (Throwable $e) {
        $out['error'] = get_class($e) . ': ' . $e->getMessage();
    }
    return $out;
}

add_action('rest_api_init', function () {
    register_rest_route(HONEILL_SM_SPIKE6_NS, '/self', [
        'methods' => 'POST',
        'permission_callback' => function (WP_REST_Request $request) {
            $ts = (int) $request->get_header('x-hsm-ts');
            $nonce = (string) $request->get_header('x-hsm-nonce');
            $sig = (string) $request->get_header('x-hsm-sig');
            if (abs(time() - $ts) > 300 || !preg_match('/^[a-f0-9]{32}$/', $nonce)) {
                return false;
            }
            if (!hash_equals(honeill_sm_spike6_sign($ts, $nonce, $request->get_body()), $sig)) {
                return false;
            }
            if (get_transient('honeill_sm_spike6_n_' . $nonce)) {
                return false;
            }
            set_transient('honeill_sm_spike6_n_' . $nonce, 1, 600);
            return true;
        },
        'callback' => function (WP_REST_Request $request) {
            $mode = (string) $request->get_param('mode');
            $sent = (float) $request->get_param('sent');
            honeill_sm_spike6_record('self_' . $mode . '_received', microtime(true) - $sent);
            if ('finish' !== $mode) {
                return ['ok' => true];
            }
            $how = 'none';
            ignore_user_abort(true);
            @set_time_limit(90);
            $response = rest_ensure_response(['ok' => true]);
            $response->set_status(200);
            echo wp_json_encode(['ok' => true]);
            if (function_exists('fastcgi_finish_request')) {
                $how = 'fastcgi_finish_request';
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                $how = 'litespeed_finish_request';
                litespeed_finish_request();
            }
            $start = microtime(true);
            sleep(20);
            honeill_sm_spike6_record('finish', ['how' => $how, 'kept_working_s' => round(microtime(true) - $start, 1), 'done_at' => time()]);
            exit;
        },
    ]);
});

function honeill_sm_spike6_self_request($mode)
{
    $body = wp_json_encode(['mode' => $mode, 'sent' => microtime(true)]);
    $ts = time();
    $nonce = bin2hex(random_bytes(16));
    $start = microtime(true);
    $response = wp_remote_post(rest_url(HONEILL_SM_SPIKE6_NS . '/self'), [
        'body' => $body,
        'headers' => [
            'Content-Type' => 'application/json',
            'X-HSM-Ts' => $ts,
            'X-HSM-Nonce' => $nonce,
            'X-HSM-Sig' => honeill_sm_spike6_sign($ts, $nonce, $body),
        ],
        'timeout' => 'blocking' === $mode ? 15 : 30,
        'blocking' => 'nonblocking' !== $mode,
        'sslverify' => false,
        'redirection' => 0,
    ]);
    $out = ['call_s' => round(microtime(true) - $start, 2)];
    if (is_wp_error($response)) {
        $out['error'] = $response->get_error_message();
        return $out;
    }
    if ('nonblocking' === $mode) {
        return $out;
    }
    $headers = wp_remote_retrieve_headers($response);
    $out['status'] = wp_remote_retrieve_response_code($response);
    $out['server'] = $headers['server'] ?? null;
    $out['cloudflare'] = isset($headers['cf-ray']);
    $out['cf_mitigated'] = $headers['cf-mitigated'] ?? null;
    $out['body_start'] = substr(wp_strip_all_tags(wp_remote_retrieve_body($response)), 0, 120);
    return $out;
}

add_action('honeill_sm_spike6_cron', function ($scheduled) {
    honeill_sm_spike6_record('cron', ['scheduled' => $scheduled, 'ran' => time(), 'late_s' => time() - $scheduled]);
});

add_action('admin_menu', function () {
    add_management_page('Site Migration spike 06', 'Site Migration spike 06', 'manage_options', 'honeill-sm-spike6', 'honeill_sm_spike6_page');
});

function honeill_sm_spike6_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    if (isset($_POST['honeill_sm_spike6_run']) && check_admin_referer('honeill_sm_spike6')) {
        honeill_sm_spike6_clear();
        wp_unschedule_hook('honeill_sm_spike6_cron');
        honeill_sm_spike6_record('started', time());
        honeill_sm_spike6_record('crypto', honeill_sm_spike6_crypto_checks());
        honeill_sm_spike6_record('blocking', honeill_sm_spike6_self_request('blocking'));
        honeill_sm_spike6_record('nonblocking', honeill_sm_spike6_self_request('nonblocking'));
        honeill_sm_spike6_record('finish_call', honeill_sm_spike6_self_request('finish'));
        honeill_sm_spike6_record('environment', [
            'disable_wp_cron' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
            'max_execution_time' => (int) ini_get('max_execution_time'),
            'server_software' => isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : null,
            'local_site' => 'local' === wp_get_environment_type(),
        ]);
        $scheduled = time() + 60;
        wp_schedule_single_event($scheduled, 'honeill_sm_spike6_cron', [$scheduled]);
    }
    $results = honeill_sm_spike6_results();
    ?>
    <div class="wrap">
        <h1>Site Migration spike 06</h1>
        <p>Runs the checks for issue #6. After running, close this tab, wait at least 5 minutes without visiting the site, then come back to this page (don't click Run again) and copy the results. The site's address is never included.</p>
        <form method="post">
            <?php wp_nonce_field('honeill_sm_spike6'); ?>
            <p><button type="submit" name="honeill_sm_spike6_run" value="1" class="button button-primary">Run checks</button></p>
        </form>
        <h2>Results</h2>
        <textarea readonly rows="24" class="large-text code"><?php echo esc_textarea(wp_json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); ?></textarea>
    </div>
    <?php
}

register_deactivation_hook(__FILE__, function () {
    honeill_sm_spike6_clear();
    wp_unschedule_hook('honeill_sm_spike6_cron');
});
