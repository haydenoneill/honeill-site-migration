<?php
/**
 * Plugin Name: Honeill Site Migration spike 08 (throwaway)
 * Description: Tests the plugin's own database connection: exact bytes and collation-aware paging, for issue #8. Creates and drops its own tables. Remove after use.
 * Version: 0.1.0
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 */

defined('ABSPATH') || exit;

function honeill_sm_spike8_t($name)
{
    global $wpdb;
    return $wpdb->prefix . 'hsmspk8_' . $name;
}

function honeill_sm_spike8_own()
{
    $host = preg_replace('/^p:/', '', DB_HOST);
    $db = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, $host);
    $db->suppress_errors(true);
    $db->show_errors(false);
    $db->query('SET NAMES binary');
    $db->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,NO_AUTO_VALUE_ON_ZERO'");
    return $db;
}

function honeill_sm_spike8_host_form()
{
    $host = preg_replace('/^p:/', '', DB_HOST);
    if (false !== strpos($host, '/')) {
        return 'socket';
    }
    if (preg_match('/:\d+$/', $host)) {
        return 'host:port';
    }
    return 'localhost' === $host ? 'localhost' : 'host';
}

function honeill_sm_spike8_hex($bytes)
{
    return '' === $bytes ? "''" : "X'" . bin2hex($bytes) . "'";
}

// Runs a prepared statement on the own connection with every value bound as raw bytes, as ADR 0004 specifies.
function honeill_sm_spike8_prep($db, $sql, $values)
{
    $stmt = $db->dbh->prepare($sql);
    if (!$stmt) {
        return ['ok' => false, 'error' => $db->dbh->error];
    }
    if ($values) {
        $stmt->bind_param(str_repeat('s', count($values)), ...$values);
    }
    $ok = $stmt->execute();
    $result = $ok ? $stmt->get_result() : false;
    $out = ['ok' => $ok, 'error' => $ok ? null : $stmt->error, 'rows' => $result ? $result->fetch_all(MYSQLI_NUM) : null];
    $stmt->close();
    return $out;
}

function honeill_sm_spike8_drop()
{
    global $wpdb;
    foreach ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'hsmspk8_') . '%')) as $table) {
        $wpdb->query("DROP TABLE IF EXISTS `$table`");
    }
}

// Copies every row from $src to $dst on the own connection, reading raw bytes and writing them back as hex.
function honeill_sm_spike8_copy($db, $src, $dst, $cols)
{
    $rows = $db->get_results('SELECT ' . implode(',', array_map(fn($c) => "`$c`", $cols)) . " FROM `$src` ORDER BY id", ARRAY_A);
    $errors = [];
    foreach ($rows as $row) {
        $sql = "INSERT INTO `$dst` (`" . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $result = honeill_sm_spike8_prep($db, $sql, array_values($row));
        if (!$result['ok']) {
            $errors[] = substr((string) $result['error'], 0, 160);
        }
    }
    $GLOBALS['honeill_sm_spike8_copy_errors'] = $errors;
    return count($rows);
}

function honeill_sm_spike8_same($db, $a, $b, $cols)
{
    $sel = fn($t) => 'SELECT id,' . implode(',', array_map(fn($c) => "HEX(`$c`)", $cols)) . " FROM `$t` ORDER BY id";
    return $db->get_results($sel($a), ARRAY_N) === $db->get_results($sel($b), ARRAY_N);
}

function honeill_sm_spike8_run()
{
    global $wpdb;
    honeill_sm_spike8_drop();
    $out = ['server' => $wpdb->get_var('SELECT VERSION()'), 'host_form' => honeill_sm_spike8_host_form(), 'wp_collate' => $wpdb->collate];
    $db = honeill_sm_spike8_own();
    $out['own_connection'] = [
        'connected' => (bool) $db->get_var('SELECT 1'),
        'names' => $db->get_row("SELECT @@character_set_client c, @@character_set_connection n, @@character_set_results r", ARRAY_A),
        'sql_mode' => $db->get_var('SELECT @@SESSION.sql_mode'),
        'wordpress_connection_charset_unchanged' => 'binary' !== $wpdb->get_var('SELECT @@character_set_results'),
    ];

    // 1. Exact bytes: latin1 holding UTF-8, utf8mb4 emoji, binary, zero dates.
    $utf8 = "caf\u{e9} \u{2713} \u{1F600} na\u{ef}ve \u{201C}quotes\u{201D}";
    $binary = random_bytes(64) . "\x00\x00\xff" . "'\\\"";
    $cols = ['l', 'u', 'b', 'd', 'dd'];
    $ddl = "(id INT NOT NULL PRIMARY KEY, l VARCHAR(255) CHARACTER SET latin1 COLLATE latin1_swedish_ci, u VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci, b BLOB, d DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00', dd DATE) ENGINE=InnoDB";
    foreach (['bytes_src', 'bytes_dst'] as $name) {
        $db->query('CREATE TABLE `' . honeill_sm_spike8_t($name) . "` $ddl");
    }
    $src = honeill_sm_spike8_t('bytes_src');
    $inserted = $db->query("INSERT INTO `$src` VALUES (1, " . honeill_sm_spike8_hex($utf8) . ', ' . honeill_sm_spike8_hex($utf8) . ', ' . honeill_sm_spike8_hex($binary) . ", '0000-00-00 00:00:00', '0000-00-00'), (2, " . honeill_sm_spike8_hex("\x80\x81\x8d\x8f\x90\x9d\xa0\xff") . ", '', X'00', '2026-12-21 21:50:00', NULL)");
    $out['bytes_insert_error'] = false === $inserted ? $db->last_error : null;
    $copied = honeill_sm_spike8_copy($db, $src, honeill_sm_spike8_t('bytes_dst'), array_merge(['id'], $cols));
    $read = $db->get_row("SELECT l, u, b FROM `$src` WHERE id = 1", ARRAY_A);
    $out['bytes'] = [
        'rows_copied' => $copied,
        'copy_errors' => $GLOBALS['honeill_sm_spike8_copy_errors'] ?? [],
        'diff' => array_values(array_filter(array_map(function ($c) use ($db, $src) {
            $q = fn($t) => $db->get_col("SELECT CONCAT(id, ':', IFNULL(HEX(`$c`), 'NULL')) FROM `$t` WHERE id IN (1, 2) ORDER BY id");
            $a = $q($src);
            $b = $q(honeill_sm_spike8_t('bytes_dst'));
            return $a === $b ? null : ['col' => $c, 'src' => array_map(fn($v) => substr($v, 0, 60), $a), 'dst' => array_map(fn($v) => substr($v, 0, 60), $b)];
        }, $cols))),
        'copy_identical' => honeill_sm_spike8_same($db, $src, honeill_sm_spike8_t('bytes_dst'), $cols),
        'read_latin1_is_original_utf8' => ($read['l'] ?? null) === $utf8,
        'read_utf8mb4_is_original' => ($read['u'] ?? null) === $utf8,
        'read_blob_is_original' => ($read['b'] ?? null) === $binary,
        'zero_dates_kept' => '0000-00-00 00:00:00' === $db->get_var('SELECT d FROM `' . honeill_sm_spike8_t('bytes_dst') . '` WHERE id = 1') && '0000-00-00' === $db->get_var('SELECT dd FROM `' . honeill_sm_spike8_t('bytes_dst') . '` WHERE id = 1'),
        'error' => $db->last_error ?: null,
    ];
    $out['bytes'] += [
            'hex_literal_into_int' => (function () use ($db) {
                $t = honeill_sm_spike8_t('hexint');
                $db->query("CREATE TABLE `$t` (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB");
                $db->query("INSERT INTO `$t` VALUES (X'31')");
                return (int) $db->get_var("SELECT id FROM `$t`");
            })(),
            'temporal_hex_insert' => false !== $db->query('INSERT INTO `' . honeill_sm_spike8_t('bytes_dst') . "` (id, d) VALUES (9, X'323032362d31322d32312032313a35303a3030')") ? 'accepted' : substr($db->last_error, 0, 160),
            'temporal_cast_insert' => false !== $db->query('INSERT INTO `' . honeill_sm_spike8_t('bytes_dst') . "` (id, d, dd) VALUES (10, CAST(X'303030302d30302d30302030303a30303a3030' AS CHAR), CAST(X'303030302d30302d3030' AS CHAR))") ? 'accepted: ' . $db->get_var('SELECT CONCAT(d, " ", dd) FROM `' . honeill_sm_spike8_t('bytes_dst') . '` WHERE id = 10') : substr($db->last_error, 0, 160),
    ];
    $out['bytes']['wordpress_connection_reads_latin1_as'] = bin2hex(substr((string) $wpdb->get_var("SELECT l FROM `$src` WHERE id = 1"), 0, 12));
    $out['bytes']['original_starts'] = bin2hex(substr($utf8, 0, 12));

    // 2. JSON columns.
    $json = '{"b": 1, "a": "caf' . "\u{e9} \u{1F600}" . '", "c": [1, 2.50, null]}';
    $is_mariadb = false !== stripos($out['server'], 'mariadb');
    $jt = honeill_sm_spike8_t('json');
    $db->query("CREATE TABLE `$jt` (id INT NOT NULL PRIMARY KEY, j JSON, k JSON) ENGINE=InnoDB");
    $w = honeill_sm_spike8_prep($db, "INSERT INTO `$jt` (id, j) VALUES (1, ?)", [$json]);
    $without = $w['ok'] ? 1 : false;
    $without_error = $w['error'];
    $db->query("DELETE FROM `$jt`");
    $with = honeill_sm_spike8_prep($db, "INSERT INTO `$jt` (id, j) VALUES (1, CONVERT(? USING utf8mb4))", [$json])['ok'];
    $stored = $db->get_var("SELECT j FROM `$jt` WHERE id = 1");
    honeill_sm_spike8_prep($db, "UPDATE `$jt` SET k = CONVERT(? USING utf8mb4) WHERE id = 1", [(string) $stored]);
    $out['json'] = [
        'json_is_longtext_alias' => $is_mariadb,
        'binary_write_without_convert' => false === $without ? 'refused' : 'accepted',
        'binary_write_error' => $without_error ? substr($without_error, 0, 120) : null,
        'write_with_convert' => false !== $with,
        'stored_bytes_identical' => $stored === $json,
        'stored_text' => $stored,
        'round_trip_equal_as_json' => '1' === $db->get_var("SELECT JSON_CONTAINS(j, k) AND JSON_CONTAINS(k, j) FROM `$jt` WHERE id = 1"),
        'equal_to_original_as_json' => '1' === $db->get_var("SELECT JSON_CONTAINS(j, CONVERT(" . honeill_sm_spike8_hex($json) . ' USING utf8mb4)) FROM `' . $jt . '` WHERE id = 1'),
    ];

    // 3. Keyset paging on text keys in the key column's collation.
    $collations = ['utf8mb4_unicode_520_ci'];
    if ($db->get_var("SHOW COLLATION LIKE 'utf8mb4_0900_ai_ci'")) {
        $collations[] = 'utf8mb4_0900_ai_ci';
    }
    if ($db->get_var("SHOW COLLATION LIKE 'utf8mb4_uca1400_ai_ci'")) {
        $collations[] = 'utf8mb4_uca1400_ai_ci';
    }
    $words = ['apple', 'Banana', 'banana2', "\u{c9}clair", 'eclair2', 'Zebra', "z\u{e8}bre", "\u{fc}ber", 'Uber2', "na\u{ef}ve", 'naive2', "\u{c5}ngstr\u{f6}m", 'angstrom2', "Stra\u{df}e", 'strasse2', 'Mixed Case', 'mixed case 2', "\u{1F600} emoji", 'a b', 'a-b', 'a_b', 'A.B', '0001', '10', '9'];
    for ($i = 0; $i < 300; $i++) {
        $words[] = ($i % 2 ? 'Key ' : "k\u{e9}y ") . str_pad((string) $i, 3, '0', STR_PAD_LEFT) . ($i % 3 ? '' : " \u{f1}");
    }
    $paging = [];
    foreach ($collations as $collation) {
        $kt = honeill_sm_spike8_t('keys_' . substr(md5($collation), 0, 6));
        $db->query("CREATE TABLE `$kt` (k VARCHAR(100) CHARACTER SET utf8mb4 COLLATE $collation NOT NULL PRIMARY KEY, n INT) ENGINE=InnoDB");
        $n = 0;
        foreach ($words as $word) {
            if (honeill_sm_spike8_prep($db, "INSERT INTO `$kt` VALUES (CONVERT(? USING utf8mb4), ?)", [$word, (string) $n])['ok']) {
                $n++;
            }
        }
        $total = (int) $db->get_var("SELECT COUNT(*) FROM `$kt`");
        $page = function ($where_for) use ($db, $kt) {
            $seen = [];
            $last = null;
            for ($guard = 0; $guard < 400; $guard++) {
                $where = null === $last ? '' : 'WHERE ' . $where_for;
                $rows = array_column(honeill_sm_spike8_prep($db, "SELECT k FROM `$kt` $where ORDER BY k LIMIT 7", null === $last ? [] : [$last])['rows'] ?? [], 0);
                if (!$rows) {
                    break;
                }
                foreach ($rows as $row) {
                    $seen[] = $row;
                }
                $last = end($rows);
            }
            return ['rows' => count($seen), 'distinct' => count(array_unique($seen))];
        };
        $designed = "k > CONVERT(? USING utf8mb4) COLLATE $collation";
        $naive = 'k > ?';
        $explain = $db->get_row("EXPLAIN SELECT k FROM `$kt` WHERE k > CONVERT('m' USING utf8mb4) COLLATE $collation ORDER BY k LIMIT 7", ARRAY_A);
        $paging[$collation] = [
            'rows_in_table' => $total,
            'designed' => $page($designed),
            'naive_binary_compare' => $page($naive),
            'explain' => ['type' => $explain['type'] ?? null, 'key' => $explain['key'] ?? null, 'extra' => $explain['Extra'] ?? null],
        ];
    }
    $out['paging'] = $paging;
    $db->close();
    honeill_sm_spike8_drop();
    $out['cleaned'] = [] === $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'hsmspk8_') . '%'));
    return $out;
}

add_action('wp_ajax_honeill_sm_spike8', function () {
    check_ajax_referer('honeill_sm_spike8');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(null, 403);
    }
    wp_send_json_success(honeill_sm_spike8_run());
});

add_action('admin_menu', function () {
    add_management_page('Site Migration spike 08', 'Site Migration spike 08', 'manage_options', 'honeill-sm-spike8', 'honeill_sm_spike8_page');
});

function honeill_sm_spike8_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    ?>
    <div class="wrap">
        <h1>Site Migration spike 08</h1>
        <p>Creates its own test tables, checks exact bytes and paging on the plugin's own connection, then drops the tables. Results never include the site's address or database details.</p>
        <p><button type="button" id="honeill-sm-spike8-run" class="button button-primary">Run</button></p>
        <p id="honeill-sm-spike8-state" role="status">Not run.</p>
        <textarea id="honeill-sm-spike8-results" readonly rows="30" class="large-text code"></textarea>
    </div>
    <script>
    document.getElementById('honeill-sm-spike8-run').addEventListener('click', async () => {
        const state = document.getElementById('honeill-sm-spike8-state');
        state.textContent = 'Running…';
        const response = await fetch(ajaxurl, { method: 'POST', body: new URLSearchParams({ action: 'honeill_sm_spike8', _ajax_nonce: <?php echo wp_json_encode(wp_create_nonce('honeill_sm_spike8')); ?> }) });
        const text = await response.text();
        let data;
        try { data = JSON.parse(text).data; } catch (e) { data = { failed: response.status, body_start: text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300) }; }
        document.getElementById('honeill-sm-spike8-results').value = JSON.stringify(data, null, 2);
        state.textContent = 'Done.';
    });
    </script>
    <?php
}

register_deactivation_hook(__FILE__, 'honeill_sm_spike8_drop');
