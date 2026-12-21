<?php
/**
 * Plugin Name: Honeill Site Migration spike 09 prototype pull (throwaway)
 * Description: A minimal chunked read, encrypt and transfer prototype for issue #9: pulls every table and the uploads folder from another site into temp tables and a scratch folder, timed. Remove after use.
 * Version: 0.0.1
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 */

defined('ABSPATH') || exit;

const HONEILL_SM_P9_NS = 'honeill-sm-p9/v1';
const HONEILL_SM_P9_PREFIX = 'hsmp9_';
const HONEILL_SM_P9_CHUNK = 6 * 1048576;

function honeill_sm_p9_key()
{
    $hex = is_readable(__DIR__ . '/key.php') ? (string) include __DIR__ . '/key.php' : '';
    return 64 === strlen($hex) ? hex2bin($hex) : null;
}

function honeill_sm_p9_sign($ts, $nonce, $body)
{
    return hash_hmac('sha256', $ts . "\n" . $nonce . "\n" . hash('sha256', $body), honeill_sm_p9_key());
}

function honeill_sm_p9_seal($plain)
{
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, 'hsm-p9', $nonce, honeill_sm_p9_key());
}

function honeill_sm_p9_open($sealed)
{
    $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    return sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($sealed, $n), 'hsm-p9', substr($sealed, 0, $n), honeill_sm_p9_key());
}

function honeill_sm_p9_db()
{
    $db = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, preg_replace('/^p:/', '', DB_HOST));
    $db->suppress_errors(true);
    $db->show_errors(false);
    $db->query('SET NAMES binary');
    $db->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,NO_AUTO_VALUE_ON_ZERO'");
    return $db;
}

// ---- Serving side -------------------------------------------------------

function honeill_sm_p9_manifest_path()
{
    return WP_CONTENT_DIR . '/hsm-p9-manifest.json';
}

function honeill_sm_p9_serve($req)
{
    global $wpdb;
    $op = $req['op'] ?? '';
    if ('tables' === $op) {
        $db = honeill_sm_p9_db();
        $out = [];
        foreach ($db->get_col($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($wpdb->prefix) . '%')) as $table) {
            $keys = $db->get_results("SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'", ARRAY_A);
            $out[] = ['name' => $table, 'create' => $db->get_row("SHOW CREATE TABLE `$table`", ARRAY_N)[1], 'pk' => 1 === count($keys) ? $keys[0]['Column_name'] : null, 'rows' => (int) $db->get_var("SELECT COUNT(*) FROM `$table`")];
        }
        return $out;
    }
    if ('rows' === $op) {
        $db = honeill_sm_p9_db();
        $table = $req['table'];
        if (!in_array($table, $db->get_col($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($wpdb->prefix) . '%')), true)) {
            return ['error' => 'unknown table'];
        }
        $pk = $req['pk'];
        $limit = 2000;
        $rows = [];
        $bytes = 0;
        $start = microtime(true);
        $cursor = $req['cursor'];
        $offset = (int) ($req['offset'] ?? 0);
        while ($bytes < HONEILL_SM_P9_CHUNK && microtime(true) - $start < 8) {
            if ($pk) {
                $sql = null === $cursor ? "SELECT * FROM `$table` ORDER BY `$pk` LIMIT $limit" : $db->prepare("SELECT * FROM `$table` WHERE `$pk` > %s ORDER BY `$pk` LIMIT $limit", $cursor);
            } else {
                $sql = "SELECT * FROM `$table` LIMIT $limit OFFSET $offset";
            }
            $batch = $db->get_results($sql, ARRAY_A);
            if (!$batch) {
                return ['rows' => $rows, 'cursor' => $cursor, 'offset' => $offset, 'done' => true];
            }
            foreach ($batch as $row) {
                $line = [];
                foreach ($row as $value) {
                    $line[] = null === $value ? null : (mb_check_encoding($value, 'UTF-8') ? $value : ['b' => base64_encode($value)]);
                }
                $encoded = json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $rows[] = $encoded;
                $bytes += strlen($encoded);
            }
            $cursor = $pk ? end($batch)[$pk] : null;
            $offset += count($batch);
            if (count($batch) < $limit) {
                return ['rows' => $rows, 'cursor' => $cursor, 'offset' => $offset, 'done' => true];
            }
        }
        return ['rows' => $rows, 'cursor' => $cursor, 'offset' => $offset, 'done' => false];
    }
    if ('manifest' === $op) {
        $path = honeill_sm_p9_manifest_path();
        if (!empty($req['rebuild']) || !is_readable($path)) {
            $base = wp_get_upload_dir()['basedir'];
            $list = [];
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile()) {
                    $list[] = [substr($file->getPathname(), strlen($base) + 1), $file->getSize()];
                }
            }
            usort($list, fn($a, $b) => strcmp($a[0], $b[0]));
            file_put_contents($path, json_encode($list));
        }
        $list = json_decode(file_get_contents($path), true);
        return ['files' => count($list), 'bytes' => array_sum(array_column($list, 1)), 'list' => array_slice($list, (int) $req['from'], 20000)];
    }
    if ('files' === $op) {
        $base = realpath(wp_get_upload_dir()['basedir']);
        $head = [];
        $data = '';
        foreach ($req['paths'] as $rel) {
            $real = realpath($base . '/' . $rel);
            if (!$real || 0 !== strpos($real, $base . '/') || !is_file($real)) {
                $head[] = [$rel, -1];
                continue;
            }
            $bytes = file_get_contents($real);
            $head[] = [$rel, strlen($bytes)];
            $data .= $bytes;
        }
        $json = json_encode($head, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return ['raw' => pack('N', strlen($json)) . $json . $data];
    }
    if ('cleanup' === $op) {
        @unlink(honeill_sm_p9_manifest_path());
        return ['ok' => true];
    }
    return ['error' => 'unknown op'];
}

add_action('rest_api_init', function () {
    register_rest_route(HONEILL_SM_P9_NS, '/exchange', [
        'methods' => 'POST',
        'permission_callback' => function (WP_REST_Request $request) {
            $ts = (int) $request->get_header('x-hsm-ts');
            $nonce = (string) $request->get_header('x-hsm-nonce');
            if (!honeill_sm_p9_key() || abs(time() - $ts) > 300 || !preg_match('/^[a-f0-9]{32}$/', $nonce) || !hash_equals(honeill_sm_p9_sign($ts, $nonce, $request->get_body()), (string) $request->get_header('x-hsm-sig'))) {
                return false;
            }
            if (get_transient('honeill_sm_p9_n_' . $nonce)) {
                return false;
            }
            set_transient('honeill_sm_p9_n_' . $nonce, 1, 600);
            return true;
        },
        'callback' => function (WP_REST_Request $request) {
            @set_time_limit(60);
            $req = json_decode(honeill_sm_p9_open($request->get_body()) ?: 'null', true);
            $reply = honeill_sm_p9_serve(is_array($req) ? $req : []);
            $packed = isset($reply['raw']) ? $reply['raw'] : gzdeflate(json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1);
            header('Content-Type: application/octet-stream');
            echo honeill_sm_p9_seal($packed);
            exit;
        },
    ]);
});

// ---- Pulling side ------------------------------------------------------

function honeill_sm_p9_call($req)
{
    $body = honeill_sm_p9_seal(json_encode($req));
    $ts = time();
    $nonce = bin2hex(random_bytes(16));
    $target = trailingslashit((string) get_option('honeill_sm_p9_target')) . 'wp-json/' . HONEILL_SM_P9_NS . '/exchange';
    $response = wp_remote_post($target, ['body' => $body, 'timeout' => 90, 'redirection' => 0, 'headers' => ['Content-Type' => 'application/octet-stream', 'X-HSM-Ts' => $ts, 'X-HSM-Nonce' => $nonce, 'X-HSM-Sig' => honeill_sm_p9_sign($ts, $nonce, $body)]]);
    if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
        return ['error' => is_wp_error($response) ? $response->get_error_message() : 'status ' . wp_remote_retrieve_response_code($response), 'wire' => 0];
    }
    $raw = wp_remote_retrieve_body($response);
    $plain = honeill_sm_p9_open($raw);
    if (false === $plain) {
        return ['error' => 'decrypt', 'wire' => strlen($raw)];
    }
    if ('files' === $req['op']) {
        $len = unpack('N', substr($plain, 0, 4))[1];
        return ['head' => json_decode(substr($plain, 4, $len), true), 'data' => substr($plain, 4 + $len), 'wire' => strlen($raw) + strlen($body)];
    }
    return (json_decode(gzinflate($plain), true) ?: []) + ['wire' => strlen($raw) + strlen($body)];
}

function honeill_sm_p9_local_table($name)
{
    return HONEILL_SM_P9_PREFIX . $name;
}

function honeill_sm_p9_pull_step($req)
{
    $step = $req['step'];
    if ('tables' === $step) {
        $tables = honeill_sm_p9_call(['op' => 'tables']);
        if (isset($tables['error'])) {
            return $tables;
        }
        $db = honeill_sm_p9_db();
        $wire = $tables['wire'];
        unset($tables['wire']);
        foreach ($tables as $t) {
            $local = honeill_sm_p9_local_table($t['name']);
            $db->query("DROP TABLE IF EXISTS `$local`");
            $db->query(preg_replace('/^CREATE TABLE `[^`]+`/', "CREATE TABLE `$local`", $t['create']));
        }
        return ['tables' => array_map(fn($t) => ['name' => $t['name'], 'pk' => $t['pk'], 'rows' => $t['rows']], $tables), 'wire' => $wire];
    }
    if ('rows' === $step) {
        $res = honeill_sm_p9_call(['op' => 'rows', 'table' => $req['table'], 'pk' => $req['pk'] ?: null, 'cursor' => $req['cursor'] ?? null, 'offset' => (int) ($req['offset'] ?? 0)]);
        if (isset($res['error'])) {
            return $res;
        }
        $db = honeill_sm_p9_db();
        $local = honeill_sm_p9_local_table($req['table']);
        $written = 0;
        foreach (array_chunk($res['rows'], 100) as $chunk) {
            $values = [];
            $width = 0;
            foreach ($chunk as $line) {
                $row = json_decode($line, true);
                $width = count($row);
                foreach ($row as $v) {
                    $values[] = is_array($v) ? base64_decode($v['b']) : $v;
                }
            }
            $placeholders = implode(',', array_fill(0, count($chunk), '(' . implode(',', array_fill(0, $width, '?')) . ')'));
            $stmt = $db->dbh->prepare("INSERT INTO `$local` VALUES $placeholders");
            if (!$stmt) {
                return ['error' => 'prepare: ' . $db->dbh->error, 'wire' => $res['wire']];
            }
            $stmt->bind_param(str_repeat('s', count($values)), ...$values);
            if (!$stmt->execute()) {
                return ['error' => 'insert: ' . $stmt->error, 'wire' => $res['wire']];
            }
            $written += count($chunk);
            $stmt->close();
        }
        return ['written' => $written, 'cursor' => $res['cursor'], 'offset' => $res['offset'], 'done' => $res['done'], 'wire' => $res['wire']];
    }
    if ('manifest' === $step) {
        $res = honeill_sm_p9_call(['op' => 'manifest', 'from' => (int) $req['from'], 'rebuild' => !empty($req['rebuild'])]);
        return $res;
    }
    if ('files' === $step) {
        $res = honeill_sm_p9_call(['op' => 'files', 'paths' => $req['paths']]);
        if (isset($res['error'])) {
            return $res;
        }
        $base = WP_CONTENT_DIR . '/hsm-p9-pulled';
        $bytes = 0;
        $missing = 0;
        $at = 0;
        foreach ($res['head'] as [$rel, $len]) {
            if ($len < 0 || str_contains($rel, '..')) {
                $missing++;
                continue;
            }
            wp_mkdir_p(dirname("$base/$rel"));
            $bytes += (int) file_put_contents("$base/$rel", substr($res['data'], $at, $len));
            $at += $len;
        }
        return ['bytes' => $bytes, 'missing' => $missing, 'wire' => $res['wire']];
    }
    if ('cleanup' === $step) {
        global $wpdb;
        $db = honeill_sm_p9_db();
        foreach ($db->get_col($db->prepare('SHOW TABLES LIKE %s', $db->esc_like(HONEILL_SM_P9_PREFIX) . '%')) as $t) {
            $db->query("DROP TABLE IF EXISTS `$t`");
        }
        $base = WP_CONTENT_DIR . '/hsm-p9-pulled';
        $start = microtime(true);
        if (is_dir($base)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                if (microtime(true) - $start > 20) {
                    return ['done' => false];
                }
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($base);
        }
        if (!empty($req['remote'])) {
            honeill_sm_p9_call(['op' => 'cleanup']);
        }
        return ['done' => !is_dir($base)];
    }
    return ['error' => 'unknown step'];
}

add_action('wp_ajax_honeill_sm_p9', function () {
    check_ajax_referer('honeill_sm_p9');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(null, 403);
    }
    @set_time_limit(120);
    $req = json_decode(wp_unslash($_POST['req'] ?? '{}'), true) ?: [];
    if ('target' === ($req['step'] ?? '')) {
        update_option('honeill_sm_p9_target', esc_url_raw($req['url']), false);
        wp_send_json_success(['ok' => true]);
    }
    wp_send_json_success(honeill_sm_p9_pull_step($req));
});

add_action('admin_menu', function () {
    add_management_page('Site Migration spike 09 pull', 'Site Migration spike 09 pull', 'manage_options', 'honeill-sm-p9', 'honeill_sm_p9_page');
});

function honeill_sm_p9_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    ?>
    <div class="wrap">
        <h1>Site Migration spike 09 prototype pull</h1>
        <p>Install the same zip on both sites. On the pulling site, set the other site's address and run. Rows go into temp tables prefixed <code><?php echo esc_html(HONEILL_SM_P9_PREFIX); ?></code> and files into <code>wp-content/hsm-p9-pulled</code>; Clean up removes both. Results never include either address.</p>
        <p><label for="hsm-p9-target">Other site's address</label><br><input id="hsm-p9-target" type="url" class="large-text" value="<?php echo esc_attr((string) get_option('honeill_sm_p9_target', '')); ?>"></p>
        <p><button type="button" class="button button-primary" id="hsm-p9-run">Run timed pull</button> <button type="button" class="button" id="hsm-p9-clean">Clean up both sites</button></p>
        <p id="hsm-p9-state" role="status">Idle.</p>
        <textarea id="hsm-p9-results" readonly rows="24" class="large-text code"></textarea>
    </div>
    <script>
    (() => {
        const nonce = <?php echo wp_json_encode(wp_create_nonce('honeill_sm_p9')); ?>;
        const state = document.getElementById('hsm-p9-state');
        const box = document.getElementById('hsm-p9-results');
        const call = async (req) => {
            for (let attempt = 0; attempt < 4; attempt++) {
                try {
                    const response = await fetch(ajaxurl, { method: 'POST', body: new URLSearchParams({ action: 'honeill_sm_p9', _ajax_nonce: nonce, req: JSON.stringify(req) }) });
                    const json = JSON.parse(await response.text());
                    if (json.success && !json.data.error) return json.data;
                    window.hsmP9Errors = (window.hsmP9Errors || []).concat([String(json.data && json.data.error)]);
                } catch (e) { window.hsmP9Errors = (window.hsmP9Errors || []).concat([String(e)]); }
            }
            throw new Error('step failed four times: ' + JSON.stringify(req).slice(0, 120));
        };
        const out = {};
        const show = () => { box.value = JSON.stringify(out, null, 2); };
        document.getElementById('hsm-p9-clean').addEventListener('click', async () => {
            state.textContent = 'Cleaning up…';
            while (!(await call({ step: 'cleanup', remote: true })).done) {}
            state.textContent = 'Cleaned up on both sites.';
        });
        document.getElementById('hsm-p9-run').addEventListener('click', async () => {
            await call({ step: 'target', url: document.getElementById('hsm-p9-target').value });
            const t0 = performance.now();
            const secs = () => Math.round((performance.now() - t0) / 100) / 10;
            out.wire_bytes = 0; out.rows = 0; out.file_bytes = 0; out.files = 0; out.missing = 0;
            const tables = await call({ step: 'tables' });
            out.wire_bytes += tables.wire;
            out.tables = tables.tables.length;
            out.source_rows = tables.tables.reduce((a, t) => a + t.rows, 0);
            const manifest = await call({ step: 'manifest', from: 0, rebuild: true });
            let list = manifest.list;
            for (let from = list.length; from < manifest.files; from = list.length) {
                list = list.concat((await call({ step: 'manifest', from })).list);
            }
            out.source_files = manifest.files; out.source_file_bytes = manifest.bytes;
            out.manifest_s = secs();
            const dbWorker = async () => {
                const s = performance.now();
                for (const t of tables.tables) {
                    let cursor = null, offset = 0, done = false;
                    while (!done) {
                        const r = await call({ step: 'rows', table: t.name, pk: t.pk, cursor, offset });
                        out.rows += r.written; out.wire_bytes += r.wire;
                        cursor = r.cursor; offset = r.offset; done = r.done;
                    }
                }
                out.db_s = Math.round((performance.now() - s) / 100) / 10;
            };
            let next = 0;
            const fileWorker = async () => {
                for (;;) {
                    const batch = [];
                    let size = 0;
                    while (next < list.length && (batch.length === 0 || size + list[next][1] < 6 * 1048576)) { size += list[next][1]; batch.push(list[next][0]); next++; }
                    if (!batch.length) return;
                    const r = await call({ step: 'files', paths: batch });
                    out.files += batch.length - r.missing; out.file_bytes += r.bytes; out.missing += r.missing; out.wire_bytes += r.wire;
                }
            };
            const tick = setInterval(() => { state.textContent = 'Pulling: ' + secs() + ' s, ' + Math.round(out.file_bytes / 1048576) + ' MB of files, ' + out.rows + ' rows'; show(); }, 2000);
            try {
                await Promise.all([dbWorker(), fileWorker(), fileWorker(), fileWorker()]);
                out.total_s = secs();
                out.files_s = out.total_s;
                out.mb_per_s = Math.round((out.wire_bytes / 1048576) / out.total_s * 10) / 10;
                out.errors_retried = (window.hsmP9Errors || []).length;
                state.textContent = 'Done in ' + out.total_s + ' s.';
            } catch (e) {
                out.failed = String(e);
                state.textContent = 'Failed.';
            }
            clearInterval(tick);
            show();
        });
    })();
    </script>
    <?php
}
