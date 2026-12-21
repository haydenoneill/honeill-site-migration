<?php
/**
 * Plugin Name: Honeill Site Migration spike 05 (throwaway)
 * Description: Tests a commit under WordPress's .maintenance with a heartbeat, for issue #5. Puts the site into maintenance for about a minute and a half. Remove after use.
 * Version: 0.0.1
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 */

defined('ABSPATH') || exit;

const HONEILL_SM_SPIKE5_MARKER = 'honeill-site-migration spike 05';

function honeill_sm_spike5_paths()
{
    return [
        'maintenance' => ABSPATH . '.maintenance',
        'heartbeat' => WP_CONTENT_DIR . '/hsm-spike5-heartbeat',
        'staging' => WP_CONTENT_DIR . '/hsm-spike5-staging',
        'plugins' => WP_PLUGIN_DIR,
    ];
}

function honeill_sm_spike5_start_maintenance()
{
    $p = honeill_sm_spike5_paths();
    if (file_exists($p['maintenance']) && false === strpos((string) file_get_contents($p['maintenance']), HONEILL_SM_SPIKE5_MARKER)) {
        return 'a .maintenance this spike did not write exists';
    }
    touch($p['heartbeat']);
    $php = "<?php\n// " . HONEILL_SM_SPIKE5_MARKER . ": commit in progress. Ends 60 s after the heartbeat stops.\n\$upgrading = (int) @filemtime(" . var_export($p['heartbeat'], true) . ") - 540;\n";
    return false === file_put_contents($p['maintenance'], $php, LOCK_EX) ? 'could not write .maintenance' : null;
}

function honeill_sm_spike5_end_maintenance()
{
    $p = honeill_sm_spike5_paths();
    if (file_exists($p['maintenance']) && false !== strpos((string) file_get_contents($p['maintenance']), HONEILL_SM_SPIKE5_MARKER)) {
        unlink($p['maintenance']);
    }
    @unlink($p['heartbeat']);
}

function honeill_sm_spike5_probe($path)
{
    $response = wp_remote_get(home_url($path), ['timeout' => 10, 'redirection' => 0, 'sslverify' => false, 'headers' => ['Cache-Control' => 'no-cache']]);
    if (is_wp_error($response)) {
        return ['path' => $path, 'error' => $response->get_error_message()];
    }
    $body = wp_remote_retrieve_body($response);
    $headers = wp_remote_retrieve_headers($response);
    return [
        'path' => $path,
        'status' => wp_remote_retrieve_response_code($response),
        'maintenance_page' => false !== stripos($body, 'Briefly unavailable'),
        'cache' => $headers['x-proxy-cache'] ?? $headers['x-cache'] ?? $headers['sg-f-cache'] ?? null,
    ];
}

function honeill_sm_spike5_probe_all()
{
    $paths = ['/', '/?hsm=' . wp_rand(), '/wp-admin/', '/wp-json/', '/wp-admin/admin-ajax.php', '/wp-cron.php'];
    return array_map('honeill_sm_spike5_probe', $paths);
}

function honeill_sm_spike5_check()
{
    $mu = defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
    $probe = ABSPATH . '.hsm-spike5-write-test';
    $root_ok = false !== @file_put_contents($probe, 'x');
    @unlink($probe);
    return [
        'abspath_writable' => $root_ok,
        'mu_plugins_exists' => is_dir($mu),
        'mu_plugins_writable' => is_dir($mu) ? is_writable($mu) : is_writable(WP_CONTENT_DIR),
        'plugins_writable' => is_writable(WP_PLUGIN_DIR),
        'same_device_content_plugins' => @stat(WP_CONTENT_DIR)['dev'] === @stat(WP_PLUGIN_DIR)['dev'],
        'foreign_maintenance_present' => file_exists(ABSPATH . '.maintenance'),
        'object_cache' => wp_using_ext_object_cache(),
    ];
}

function honeill_sm_spike5_maintenance_test()
{
    @set_time_limit(180);
    register_shutdown_function('honeill_sm_spike5_end_maintenance');
    $out = ['before' => honeill_sm_spike5_probe('/')];
    $error = honeill_sm_spike5_start_maintenance();
    if ($error) {
        return $out + ['error' => $error];
    }
    $out['during'] = honeill_sm_spike5_probe_all();
    sleep(5);
    touch(honeill_sm_spike5_paths()['heartbeat']);
    clearstatcache();
    $stopped = filemtime(honeill_sm_spike5_paths()['heartbeat']);
    $out['heartbeat_stopped_at'] = 0;
    $polls = [];
    while (time() - $stopped < 100) {
        sleep(5);
        $probe = honeill_sm_spike5_probe('/?hsm=' . wp_rand());
        $polls[] = ['after_s' => time() - $stopped, 'status' => $probe['status'] ?? null, 'maintenance_page' => $probe['maintenance_page'] ?? null];
        if (empty($probe['maintenance_page']) && 503 !== ($probe['status'] ?? 0)) {
            break;
        }
    }
    $out['polls'] = $polls;
    $out['ended_after_s'] = end($polls)['after_s'];
    $out['after_admin'] = honeill_sm_spike5_probe('/wp-admin/');
    honeill_sm_spike5_end_maintenance();
    $out['maintenance_file_left'] = file_exists(ABSPATH . '.maintenance');
    return $out;
}

function honeill_sm_spike5_rrmdir($dir)
{
    if (!is_dir($dir) || false === strpos($dir, 'hsm-spike5')) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

function honeill_sm_spike5_table($kind, $i)
{
    global $wpdb;
    return $wpdb->prefix . 'hsmspk5' . $kind . '_t' . $i;
}

function honeill_sm_spike5_cleanup()
{
    global $wpdb;
    honeill_sm_spike5_end_maintenance();
    foreach ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'hsmspk5') . '%')) as $table) {
        $wpdb->query("DROP TABLE IF EXISTS `$table`");
    }
    $p = honeill_sm_spike5_paths();
    honeill_sm_spike5_rrmdir($p['staging']);
    foreach (['a', 'b'] as $x) {
        honeill_sm_spike5_rrmdir($p['plugins'] . '/hsm-spike5-' . $x);
        honeill_sm_spike5_rrmdir($p['plugins'] . '/hsm-spike5-' . $x . '-old');
    }
}

function honeill_sm_spike5_commit_test()
{
    global $wpdb;
    @set_time_limit(180);
    register_shutdown_function('honeill_sm_spike5_end_maintenance');
    honeill_sm_spike5_cleanup();
    $p = honeill_sm_spike5_paths();
    $values = implode(',', array_fill(0, 500, "('" . str_repeat('x', 80) . "')"));
    for ($i = 1; $i <= 30; $i++) {
        foreach (['live', 'tmp'] as $kind) {
            $table = honeill_sm_spike5_table($kind, $i);
            $wpdb->query("CREATE TABLE `$table` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, v VARCHAR(100) NOT NULL) ENGINE=InnoDB");
            $wpdb->query("INSERT INTO `$table` (v) VALUES $values");
        }
    }
    $files = 0;
    foreach (['a', 'b'] as $x) {
        foreach ([$p['plugins'] . '/hsm-spike5-' . $x, $p['staging'] . '/hsm-spike5-' . $x] as $root) {
            for ($d = 0; $d < 10; $d++) {
                wp_mkdir_p("$root/dir$d");
                for ($f = 0; $f < 40; $f++) {
                    file_put_contents("$root/dir$d/file$f.php", "<?php\n// spike file\n" . str_repeat('// x' . "\n", 50));
                    $files++;
                }
            }
        }
    }
    $timings = [];
    $t = microtime(true);
    $error = honeill_sm_spike5_start_maintenance();
    if ($error) {
        honeill_sm_spike5_cleanup();
        return ['error' => $error];
    }
    $timings['maintenance_on'] = microtime(true) - $t;
    $db = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $db->suppress_errors(true);
    $db->query('SET SESSION lock_wait_timeout = 2');
    $pairs = [];
    for ($i = 1; $i <= 30; $i++) {
        $pairs[] = '`' . honeill_sm_spike5_table('live', $i) . '` TO `' . honeill_sm_spike5_table('bak', $i) . '`';
    }
    for ($i = 1; $i <= 30; $i++) {
        $pairs[] = '`' . honeill_sm_spike5_table('tmp', $i) . '` TO `' . honeill_sm_spike5_table('live', $i) . '`';
    }
    $s = microtime(true);
    $renamed = false !== $db->query('RENAME TABLE ' . implode(', ', $pairs));
    $timings['rename_30_tables'] = microtime(true) - $s;
    touch($p['heartbeat']);
    $s = microtime(true);
    $swapped = true;
    foreach (['a', 'b'] as $x) {
        $live = $p['plugins'] . '/hsm-spike5-' . $x;
        $swapped = $swapped && rename($live, $live . '-old') && rename($p['staging'] . '/hsm-spike5-' . $x, $live);
        touch($p['heartbeat']);
    }
    $timings['swap_2_folders'] = microtime(true) - $s;
    $s = microtime(true);
    honeill_sm_spike5_end_maintenance();
    $timings['maintenance_off'] = microtime(true) - $s;
    $timings['total_in_maintenance'] = microtime(true) - $t;
    $db->close();
    $out = ['renamed' => $renamed, 'rename_error' => $renamed ? null : $db->last_error, 'folders_swapped' => $swapped, 'files_per_folder' => $files / 4, 'timings_ms' => array_map(fn($v) => round($v * 1000, 1), $timings)];
    honeill_sm_spike5_cleanup();
    $out['cleaned'] = !is_dir($p['staging']) && !is_dir($p['plugins'] . '/hsm-spike5-a') && !is_dir($p['plugins'] . '/hsm-spike5-a-old') && [] === $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'hsmspk5') . '%'));
    return $out;
}

add_action('wp_ajax_honeill_sm_spike5', function () {
    check_ajax_referer('honeill_sm_spike5');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(null, 403);
    }
    $step = sanitize_key(wp_unslash($_POST['step'] ?? ''));
    if ('check' === $step) {
        wp_send_json_success(honeill_sm_spike5_check());
    }
    if ('maintenance' === $step) {
        wp_send_json_success(honeill_sm_spike5_maintenance_test());
    }
    if ('commit' === $step) {
        wp_send_json_success(honeill_sm_spike5_commit_test());
    }
    wp_send_json_error('unknown step', 400);
});

add_action('admin_menu', function () {
    add_management_page('Site Migration spike 05', 'Site Migration spike 05', 'manage_options', 'honeill-sm-spike5', 'honeill_sm_spike5_page');
});

function honeill_sm_spike5_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    ?>
    <div class="wrap">
        <h1>Site Migration spike 05</h1>
        <p>Puts this site into maintenance for about a minute and a half, then times a commit of 30 test tables and 2 test folders, and removes everything it made. Results never include the site's address.</p>
        <p><button type="button" id="honeill-sm-spike5-run" class="button button-primary">Run</button></p>
        <p id="honeill-sm-spike5-state" role="status">Not run.</p>
        <textarea id="honeill-sm-spike5-results" readonly rows="30" class="large-text code"></textarea>
    </div>
    <script>
    (() => {
        const nonce = <?php echo wp_json_encode(wp_create_nonce('honeill_sm_spike5')); ?>;
        const out = {};
        const state = document.getElementById('honeill-sm-spike5-state');
        const box = document.getElementById('honeill-sm-spike5-results');
        const call = async (step) => {
            state.textContent = 'Running ' + step + '…';
            const response = await fetch(ajaxurl, { method: 'POST', body: new URLSearchParams({ action: 'honeill_sm_spike5', _ajax_nonce: nonce, step }) });
            const text = await response.text();
            try { return JSON.parse(text).data; } catch (e) { return { failed: response.status, body_start: text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200) }; }
        };
        document.getElementById('honeill-sm-spike5-run').addEventListener('click', async () => {
            for (const step of ['check', 'maintenance', 'commit']) {
                out[step] = await call(step);
                box.value = JSON.stringify(out, null, 2);
            }
            state.textContent = 'Done.';
        });
    })();
    </script>
    <?php
}

register_deactivation_hook(__FILE__, 'honeill_sm_spike5_cleanup');
