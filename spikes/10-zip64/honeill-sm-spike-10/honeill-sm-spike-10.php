<?php
/**
 * Plugin Name: Honeill Site Migration spike 10 export (throwaway)
 * Description: Exports this site as one ZIP (database.sql and wp-content/ at the root) across many short requests, for issue #10. Remove after use.
 * Version: 0.1.0
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/zip-writer.php';

function honeill_sm_s10_dir()
{
    return WP_CONTENT_DIR . '/hsm-spike10-export';
}

function honeill_sm_s10_paths()
{
    return [honeill_sm_s10_dir() . '/site-export.zip', honeill_sm_s10_dir() . '/state.json'];
}

function honeill_sm_s10_db()
{
    $db = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, preg_replace('/^p:/', '', DB_HOST));
    $db->suppress_errors(true);
    $db->query('SET NAMES binary');
    return $db;
}

function honeill_sm_s10_quote($v)
{
    return null === $v ? 'NULL' : "'" . strtr($v, ["\\" => "\\\\", "\0" => "\\0", "\n" => "\\n", "\r" => "\\r", "'" => "\\'", "\x1a" => "\\Z"]) . "'";
}

// Writes the next part of database.sql: cursor = [table index, phase, last key or offset].
function honeill_sm_s10_dump($cursor, $deadline)
{
    global $wpdb;
    $db = honeill_sm_s10_db();
    $tables = $db->get_col($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($wpdb->prefix) . '%'));
    $sql = '';
    if (!$cursor) {
        $sql .= "-- Honeill Site Migration spike 10 export\n/*!40101 SET NAMES binary */;\nSET FOREIGN_KEY_CHECKS = 0;\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n\n";
        $cursor = [0, 'create', null];
    }
    while (strlen($sql) < 4 * 1048576 && microtime(true) < $deadline) {
        [$i, $phase, $last] = $cursor;
        if ($i >= count($tables)) {
            $db->close();
            return [$sql . "SET FOREIGN_KEY_CHECKS = 1;\n", null];
        }
        $table = $tables[$i];
        if ('create' === $phase) {
            $sql .= "DROP TABLE IF EXISTS `$table`;\n" . $db->get_row("SHOW CREATE TABLE `$table`", ARRAY_N)[1] . ";\n\n";
            $cursor = [$i, 'rows', null];
            continue;
        }
        $keys = $db->get_results("SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'", ARRAY_A);
        $pk = 1 === count($keys) ? $keys[0]['Column_name'] : null;
        if ($pk) {
            $rows = null === $last ? $db->get_results("SELECT * FROM `$table` ORDER BY `$pk` LIMIT 200", ARRAY_A) : $db->get_results($db->prepare("SELECT * FROM `$table` WHERE `$pk` > %s ORDER BY `$pk` LIMIT 200", $last), ARRAY_A);
        } else {
            $rows = $db->get_results("SELECT * FROM `$table` LIMIT 200 OFFSET " . (int) $last, ARRAY_A);
        }
        if (!$rows) {
            $cursor = [$i + 1, 'create', null];
            $sql .= "\n";
            continue;
        }
        $values = [];
        foreach ($rows as $row) {
            $values[] = '(' . implode(',', array_map('honeill_sm_s10_quote', array_values($row))) . ')';
        }
        $sql .= "INSERT INTO `$table` VALUES " . implode(",\n", $values) . ";\n";
        $cursor = [$i, 'rows', $pk ? end($rows)[$pk] : (int) $last + count($rows)];
        if (count($rows) < 200) {
            $cursor = [$i + 1, 'create', null];
        }
        unset($rows, $values);
        $db->flush();
    }
    $db->close();
    return [$sql, $cursor];
}

// Linked code folders (architecture "Linked code folders", T6.5): a theme, plugin or must-use plugin folder that is
// itself a link is read from its target, after checks, with .git and node_modules left out.
function honeill_sm_s10_linked_code()
{
    $out = [];
    $root = realpath(ABSPATH);
    $config = realpath(ABSPATH . 'wp-config.php') ?: realpath(dirname(ABSPATH) . '/wp-config.php');
    $GLOBALS['honeill_sm_s10_links'] = [];
    foreach (['themes' => get_theme_root(), 'plugins' => WP_PLUGIN_DIR, 'mu-plugins' => WPMU_PLUGIN_DIR] as $part => $base) {
        foreach (is_dir($base) ? scandir($base) : [] as $name) {
            $path = "$base/$name";
            if ('.' === $name[0] || !is_link($path)) {
                continue;
            }
            $target = realpath($path);
            $why = null;
            if (!$target || !is_dir($target) || !is_readable($target)) {
                $why = 'target missing or not a readable folder';
            } elseif (0 === strpos($root . '/', $target . '/') || 0 === strpos($target . '/', $root . '/') || ($config && 0 === strpos($config, $target . '/')) || 0 === strpos($target . '/', honeill_sm_s10_dir() . '/')) {
                $why = 'target is or holds the WordPress root, wp-config.php or the export folder';
            } elseif ('themes' === $part && !preg_match('/^[ \t\/*#@]*Theme Name:/mi', (string) @file_get_contents("$target/style.css", false, null, 0, 8192))) {
                $why = 'no theme header in style.css';
            } elseif ('themes' !== $part && !array_filter(glob("$target/*.php") ?: [], fn($f) => preg_match('/^[ \t\/*#@]*Plugin Name:/mi', (string) file_get_contents($f, false, null, 0, 8192)))) {
                $why = 'no plugin header';
            }
            $GLOBALS['honeill_sm_s10_links'][] = ['folder' => "$part/$name", 'followed' => null === $why, 'why' => $why];
            if ($why) {
                continue;
            }
            $filter = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS), fn($f) => !in_array($f->getFilename(), ['.git', 'node_modules'], true) && !$f->isLink());
            foreach (new RecursiveIteratorIterator($filter) as $file) {
                if ($file->isFile()) {
                    $out[] = ['type' => 'file', 'path' => $file->getPathname(), 'name' => "wp-content/$part/$name/" . str_replace('\\', '/', substr($file->getPathname(), strlen($target) + 1)), 'size' => $file->getSize(), 'mtime' => $file->getMTime()];
                }
            }
        }
    }
    return $out;
}

function honeill_sm_s10_items()
{
    $items = [['type' => 'db']];
    $base = WP_CONTENT_DIR;
    $skip = [honeill_sm_s10_dir(), WP_CONTENT_DIR . '/hsm-p9-pulled'];
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = $file->getPathname();
        foreach ($skip as $s) {
            if (0 === strpos($path, $s . '/')) {
                continue 2;
            }
        }
        if ($file->isFile() && !$file->isLink()) {
            $files[] = ['type' => 'file', 'path' => $path, 'name' => 'wp-content/' . str_replace('\\', '/', substr($path, strlen($base) + 1)), 'size' => $file->getSize(), 'mtime' => $file->getMTime()];
        }
    }
    $files = array_merge($files, honeill_sm_s10_linked_code(), []);
    usort($files, fn($a, $b) => strcmp($a['name'], $b['name']));
    return array_merge($items, $files);
}

add_action('wp_ajax_honeill_sm_s10', function () {
    check_ajax_referer('honeill_sm_s10');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(null, 403);
    }
    @set_time_limit(120);
    [$zip, $state] = honeill_sm_s10_paths();
    $step = sanitize_key(wp_unslash($_POST['step'] ?? ''));
    if ('start' === $step) {
        wp_mkdir_p(honeill_sm_s10_dir());
        file_put_contents(honeill_sm_s10_dir() . '/.htaccess', "Require all denied\nDeny from all\n");
        $items = honeill_sm_s10_items();
        Honeill_SM_Spike10_Zip::start($zip, $state, $items);
        wp_send_json_success(['items' => count($items), 'bytes' => array_sum(array_column($items, 'size')), 'linked_code' => $GLOBALS['honeill_sm_s10_links'] ?? []]);
    }
    if ('step' === $step) {
        register_shutdown_function(function () {
            $e = error_get_last();
            if ($e && in_array($e['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR], true)) {
                file_put_contents(honeill_sm_s10_dir() . '/last-error.txt', $e['message'] . ' at ' . basename($e['file']) . ':' . $e['line'] . ' mem ' . memory_get_peak_usage(true));
            }
        });
        try {
            $writer = new Honeill_SM_Spike10_Zip($zip, $state);
            $s = $writer->step(15, 'honeill_sm_s10_dump');
        } catch (Throwable $e) {
            wp_send_json_error(['exception' => get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()]);
        }
        clearstatcache();
        wp_send_json_success(['done' => $s['done'], 'next' => $s['next'], 'entries' => $s['entries'], 'offset' => $s['offset']]);
    }
    if ('lasterror' === $step) {
        wp_send_json_success(['error' => @file_get_contents(honeill_sm_s10_dir() . '/last-error.txt'), 'memory_limit' => ini_get('memory_limit')]);
    }
    if ('interrupt' === $step) {
        // Simulates a request that died mid-write: garbage after the committed offset, never committed.
        file_put_contents($zip, random_bytes(1048576), FILE_APPEND);
        clearstatcache();
        wp_send_json_success(['file_size' => filesize($zip), 'committed' => json_decode(file_get_contents($state), true)['offset']]);
    }
    if ('remove' === $step) {
        foreach (glob(honeill_sm_s10_dir() . '/{,.}*', GLOB_BRACE) as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        @rmdir(honeill_sm_s10_dir());
        wp_send_json_success(['removed' => !is_dir(honeill_sm_s10_dir())]);
    }
    wp_send_json_error('unknown step', 400);
});

add_action('admin_menu', function () {
    add_management_page('Site Migration spike 10', 'Site Migration spike 10', 'manage_options', 'honeill-sm-s10', 'honeill_sm_s10_page');
});

function honeill_sm_s10_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    ?>
    <div class="wrap">
        <h1>Site Migration spike 10 export</h1>
        <p>Builds <code>wp-content/hsm-spike10-export/site-export.zip</code> in 15-second steps, simulating one interrupted request along the way. Remove deletes it.</p>
        <p><button type="button" class="button button-primary" id="hsm-s10-run">Export</button> <button type="button" class="button" id="hsm-s10-remove">Remove the export</button></p>
        <p id="hsm-s10-state" role="status">Idle.</p>
        <textarea id="hsm-s10-results" readonly rows="16" class="large-text code"></textarea>
    </div>
    <script>
    (() => {
        const nonce = <?php echo wp_json_encode(wp_create_nonce('honeill_sm_s10')); ?>;
        const state = document.getElementById('hsm-s10-state');
        const box = document.getElementById('hsm-s10-results');
        const call = async (step) => {
            const response = await fetch(ajaxurl, { method: 'POST', body: new URLSearchParams({ action: 'honeill_sm_s10', _ajax_nonce: nonce, step }) });
            const text = await response.text();
            try { return JSON.parse(text); } catch (e) { return { success: false, data: { failed: response.status, body: text.replace(/<[^>]*>/g, ' ').slice(0, 200) } }; }
        };
        const out = {};
        document.getElementById('hsm-s10-remove').addEventListener('click', async () => { box.value = JSON.stringify((await call('remove')).data); state.textContent = 'Removed.'; });
        document.getElementById('hsm-s10-run').addEventListener('click', async () => {
            const t0 = performance.now();
            out.start = (await call('start')).data;
            out.steps = 0; out.failures = 0;
            for (;;) {
                const r = await call('step');
                if (!r.success) { if (++out.failures > 5) { state.textContent = 'Stopped after repeated failures.'; break; } continue; }
                out.steps++;
                out.last = r.data;
                if (out.steps === 5) { out.interrupt = (await call('interrupt')).data; }
                state.textContent = 'Exporting: ' + Math.round((performance.now() - t0) / 1000) + ' s, ' + r.data.entries + ' entries, ' + Math.round(r.data.offset / 1048576) + ' MB';
                box.value = JSON.stringify(out, null, 2);
                if (r.data.done) { out.total_s = Math.round((performance.now() - t0) / 100) / 10; state.textContent = 'Done in ' + out.total_s + ' s.'; break; }
            }
            box.value = JSON.stringify(out, null, 2);
        });
    })();
    </script>
    <?php
}
