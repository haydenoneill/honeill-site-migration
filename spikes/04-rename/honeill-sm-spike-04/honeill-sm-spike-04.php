<?php
/**
 * Plugin Name: Honeill Site Migration spike 04 (throwaway)
 * Description: Times a multi-table RENAME and an AUTO_INCREMENT change, free and with a table held, for issue #4. Creates and drops its own tables. Remove after use.
 * Version: 0.0.1
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 */

defined('ABSPATH') || exit;

const HONEILL_SM_SPIKE4_TABLES = 12;
const HONEILL_SM_SPIKE4_HELD = 5;

function honeill_sm_spike4_name($kind, $i)
{
    global $wpdb;
    return $wpdb->prefix . 'hsmspk4' . $kind . '_t' . $i;
}

function honeill_sm_spike4_db()
{
    $db = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $db->suppress_errors(true);
    $db->show_errors(false);
    return $db;
}

function honeill_sm_spike4_is_mariadb($db)
{
    return false !== stripos((string) $db->get_var('SELECT VERSION()'), 'mariadb');
}

function honeill_sm_spike4_tables()
{
    global $wpdb;
    $found = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'hsmspk4') . '%'));
    sort($found);
    return $found;
}

function honeill_sm_spike4_expected()
{
    $names = [];
    for ($i = 1; $i <= HONEILL_SM_SPIKE4_TABLES; $i++) {
        $names[] = honeill_sm_spike4_name('live', $i);
        $names[] = honeill_sm_spike4_name('tmp', $i);
    }
    sort($names);
    return $names;
}

function honeill_sm_spike4_drop()
{
    $db = honeill_sm_spike4_db();
    foreach (honeill_sm_spike4_tables() as $table) {
        $db->query("DROP TABLE IF EXISTS `$table`");
    }
}

function honeill_sm_spike4_setup()
{
    honeill_sm_spike4_drop();
    $db = honeill_sm_spike4_db();
    $values = implode(',', array_fill(0, 1000, "('" . str_repeat('x', 80) . "')"));
    foreach (['live', 'tmp'] as $kind) {
        for ($i = 1; $i <= HONEILL_SM_SPIKE4_TABLES; $i++) {
            $table = honeill_sm_spike4_name($kind, $i);
            $db->query("CREATE TABLE `$table` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, v VARCHAR(100) NOT NULL) ENGINE=InnoDB");
            $db->query("INSERT INTO `$table` (v) VALUES $values");
        }
    }
    return ['tables' => count(honeill_sm_spike4_tables()), 'expected' => count(honeill_sm_spike4_expected()), 'error' => $db->last_error ?: null];
}

// One statement: every live table to backup, then every temp table to live; $back reverses it so tests can repeat.
function honeill_sm_spike4_rename_sql($wait, $back = false)
{
    $pairs = [];
    for ($i = 1; $i <= HONEILL_SM_SPIKE4_TABLES; $i++) {
        [$live, $tmp, $bak] = [honeill_sm_spike4_name('live', $i), honeill_sm_spike4_name('tmp', $i), honeill_sm_spike4_name('bak', $i)];
        if ($back) {
            $pairs[] = "`$live` TO `$tmp`";
        } else {
            $pairs[] = "`$live` TO `$bak`";
        }
    }
    for ($i = 1; $i <= HONEILL_SM_SPIKE4_TABLES; $i++) {
        [$live, $tmp, $bak] = [honeill_sm_spike4_name('live', $i), honeill_sm_spike4_name('tmp', $i), honeill_sm_spike4_name('bak', $i)];
        $pairs[] = $back ? "`$bak` TO `$live`" : "`$tmp` TO `$live`";
    }
    if ('wait' === $wait) {
        $pairs[0] = preg_replace('/^(`[^`]+`) TO/', '$1 WAIT 2 TO', $pairs[0]);
    }
    return 'RENAME TABLE ' . implode(', ', $pairs);
}

function honeill_sm_spike4_alter_sql($wait, $value)
{
    $table = honeill_sm_spike4_name('live', HONEILL_SM_SPIKE4_HELD);
    return 'wait' === $wait ? "ALTER TABLE `$table` WAIT 2 AUTO_INCREMENT = $value" : "ALTER TABLE `$table` AUTO_INCREMENT = $value";
}

function honeill_sm_spike4_timed($db, $sql)
{
    $start = microtime(true);
    $ok = false !== $db->query($sql);
    return ['ok' => $ok, 's' => round(microtime(true) - $start, 3), 'error' => $ok ? null : $db->last_error];
}

function honeill_sm_spike4_operation($what, $wait, $held)
{
    $db = honeill_sm_spike4_db();
    if ('wait' === $wait && !honeill_sm_spike4_is_mariadb($db)) {
        return ['skipped' => 'WAIT n is MariaDB-only'];
    }
    if ('session' === $wait) {
        $db->query('SET SESSION lock_wait_timeout = 2');
    }
    $holder = null;
    if ($held) {
        $holder = honeill_sm_spike4_db();
        $holder->query('START TRANSACTION');
        $holder->get_var('SELECT id FROM `' . honeill_sm_spike4_name('live', HONEILL_SM_SPIKE4_HELD) . '` LIMIT 1');
    }
    $before = honeill_sm_spike4_tables();
    $out = ['what' => $what, 'wait' => $wait, 'held' => $held];
    if ('rename' === $what) {
        $out += honeill_sm_spike4_timed($db, honeill_sm_spike4_rename_sql($wait));
        $after = honeill_sm_spike4_tables();
        $out['names_unchanged'] = $before === $after;
        $out['swapped'] = in_array(honeill_sm_spike4_name('bak', 1), $after, true) && !in_array(honeill_sm_spike4_name('tmp', 1), $after, true);
    } else {
        $table = honeill_sm_spike4_name('live', HONEILL_SM_SPIKE4_HELD);
        $target = (int) $db->get_var("SELECT MAX(id) FROM `$table`") + 5001;
        $out += honeill_sm_spike4_timed($db, honeill_sm_spike4_alter_sql($wait, $target));
        $out['target'] = $target;
    }
    if ($holder) {
        $holder->query('ROLLBACK');
        $holder->close();
    }
    if ('rename' === $what && !empty($out['swapped'])) {
        $back = honeill_sm_spike4_timed($db, honeill_sm_spike4_rename_sql('none', true));
        $out['restored'] = $back['ok'] && honeill_sm_spike4_tables() === honeill_sm_spike4_expected();
    }
    if ('alter' === $what && $out['ok']) {
        $table = honeill_sm_spike4_name('live', HONEILL_SM_SPIKE4_HELD);
        $db->query("INSERT INTO `$table` (v) VALUES ('after')");
        $out['next_id'] = (int) $db->insert_id;
        $out['next_id_is_target'] = $out['next_id'] === $out['target'];
        $db->query("DELETE FROM `$table` WHERE id = {$out['next_id']}");
    }
    $db->close();
    return $out;
}

add_action('wp_ajax_honeill_sm_spike4', function () {
    check_ajax_referer('honeill_sm_spike4');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(null, 403);
    }
    @set_time_limit(120);
    $step = sanitize_key(wp_unslash($_POST['step'] ?? ''));
    $wait = sanitize_key(wp_unslash($_POST['wait'] ?? 'session'));
    $wait = in_array($wait, ['session', 'wait'], true) ? $wait : 'session';
    global $wpdb;
    switch ($step) {
        case 'info':
            wp_send_json_success(['version' => $wpdb->get_var('SELECT VERSION()'), 'default_lock_wait_timeout' => (int) $wpdb->get_var('SELECT @@lock_wait_timeout'), 'innodb_lock_wait_timeout' => (int) $wpdb->get_var('SELECT @@innodb_lock_wait_timeout'), 'php' => PHP_VERSION]);
        case 'setup':
            wp_send_json_success(honeill_sm_spike4_setup());
        case 'rename_free':
            wp_send_json_success(honeill_sm_spike4_operation('rename', $wait, false));
        case 'rename_held':
            wp_send_json_success(honeill_sm_spike4_operation('rename', $wait, true));
        case 'alter_free':
            wp_send_json_success(honeill_sm_spike4_operation('alter', $wait, false));
        case 'alter_held':
            wp_send_json_success(honeill_sm_spike4_operation('alter', $wait, true));
        case 'read':
            $table = 'other' === sanitize_key(wp_unslash($_POST['table'] ?? '')) ? $wpdb->options : honeill_sm_spike4_name('live', HONEILL_SM_SPIKE4_HELD);
            $start = microtime(true);
            $wpdb->get_var("SELECT COUNT(*) FROM `$table`");
            wp_send_json_success(['table' => $table === $wpdb->options ? 'other' : 'held', 's' => round(microtime(true) - $start, 3)]);
        case 'cleanup':
            honeill_sm_spike4_drop();
            wp_send_json_success(['left' => count(honeill_sm_spike4_tables())]);
    }
    wp_send_json_error('unknown step', 400);
});

add_action('admin_menu', function () {
    add_management_page('Site Migration spike 04', 'Site Migration spike 04', 'manage_options', 'honeill-sm-spike4', 'honeill_sm_spike4_page');
});

function honeill_sm_spike4_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    ?>
    <div class="wrap">
        <h1>Site Migration spike 04</h1>
        <p>Creates its own test tables, times the rename and the counter change with and without a table held, then drops the tables. Results never include the site's address.</p>
        <p><button type="button" id="honeill-sm-spike4-run" class="button button-primary">Run</button></p>
        <p id="honeill-sm-spike4-state" role="status">Not run.</p>
        <textarea id="honeill-sm-spike4-results" readonly rows="30" class="large-text code"></textarea>
    </div>
    <script>
    (() => {
        const nonce = <?php echo wp_json_encode(wp_create_nonce('honeill_sm_spike4')); ?>;
        const out = { held_runs: [] };
        const state = document.getElementById('honeill-sm-spike4-state');
        const box = document.getElementById('honeill-sm-spike4-results');
        const show = () => { box.value = JSON.stringify(out, null, 2); };
        const call = async (params) => {
            const started = performance.now();
            const response = await fetch(ajaxurl, { method: 'POST', body: new URLSearchParams({ action: 'honeill_sm_spike4', _ajax_nonce: nonce, ...params }) });
            const text = await response.text();
            try {
                const json = JSON.parse(text);
                return { ...json.data, browser_s: Math.round(performance.now() - started) / 1000 };
            } catch (e) {
                return { failed: response.status, body_start: text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200) };
            }
        };
        const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
        const held = async (step, wait) => {
            state.textContent = 'Running ' + step + ' (' + wait + ')…';
            const operation = call({ step, wait });
            const reads = [];
            for (const delay of [300, 600, 900]) {
                await sleep(300);
                reads.push(call({ step: 'read', table: 'held' }).then((r) => ({ ...r, sent_after_ms: delay })));
            }
            reads.push(call({ step: 'read', table: 'other' }).then((r) => ({ ...r, sent_after_ms: 900 })));
            const result = { ...(await operation), reads: await Promise.all(reads) };
            out.held_runs.push(result);
            show();
        };
        document.getElementById('honeill-sm-spike4-run').addEventListener('click', async () => {
            out.info = await call({ step: 'info' });
            out.setup = await call({ step: 'setup' });
            show();
            const mariadb = /mariadb/i.test(out.info.version || '');
            const waits = mariadb ? ['session', 'wait'] : ['session'];
            out.free = [];
            for (const wait of waits) {
                for (let i = 0; i < 3; i++) {
                    state.textContent = 'Running free rename ' + (i + 1) + ' (' + wait + ')…';
                    out.free.push(await call({ step: 'rename_free', wait }));
                    show();
                }
                out.free.push(await call({ step: 'alter_free', wait }));
                show();
            }
            for (const wait of waits) {
                await held('rename_held', wait);
                await held('alter_held', wait);
            }
            state.textContent = 'Cleaning up…';
            out.cleanup = await call({ step: 'cleanup' });
            show();
            state.textContent = 'Done.';
        });
    })();
    </script>
    <?php
}

register_deactivation_hook(__FILE__, 'honeill_sm_spike4_drop');
