<?php
/**
 * Plugin Name: Honeill Site Migration spike 09 generator (throwaway)
 * Description: Fills this site with a tagged test load (about 1 GB of posts and 7 GB of media) for issue #9, and removes it again. Remove after use.
 * Version: 0.2.0
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 */

defined('ABSPATH') || exit;

const HONEILL_SM_SPIKE9_META = '_hsm_spike9';
const HONEILL_SM_SPIKE9_DIR = 'hsm-spike9';

function honeill_sm_spike9_targets()
{
    $scale = (float) get_option('honeill_sm_spike9_scale', 1);
    return ['db' => (int) (1024 ** 3 * $scale), 'media' => (int) (7 * 1024 ** 3 * $scale)];
}

function honeill_sm_spike9_upload_dir()
{
    return wp_get_upload_dir()['basedir'] . '/' . HONEILL_SM_SPIKE9_DIR;
}

function honeill_sm_spike9_status()
{
    global $wpdb;
    $state = get_option('honeill_sm_spike9_state', ['db_bytes' => 0, 'media_bytes' => 0, 'files' => 0, 'posts' => 0, 'attachments' => 0]);
    $free = @disk_free_space(wp_get_upload_dir()['basedir']);
    return $state + [
        'targets' => honeill_sm_spike9_targets(),
        'free_disk_bytes' => false === $free ? null : (int) $free,
        'tagged_posts_in_db' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", HONEILL_SM_SPIKE9_META)),
        'db_size_bytes' => (int) $wpdb->get_var($wpdb->prepare('SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = %s', DB_NAME)),
    ];
}

// About 290 KB of real JPEG data per image (full size plus WordPress's medium and thumbnail made from it); each copy gets random bytes after the end marker, so every file is unique and still opens.
function honeill_sm_spike9_bases()
{
    $image = imagecreatetruecolor(1600, 1067);
    for ($i = 0; $i < 400; $i++) {
        imagefilledellipse($image, wp_rand(0, 1600), wp_rand(0, 1067), wp_rand(20, 300), wp_rand(20, 300), imagecolorallocate($image, wp_rand(0, 255), wp_rand(0, 255), wp_rand(0, 255)));
    }
    for ($i = 0; $i < 9000; $i++) {
        imagesetpixel($image, wp_rand(0, 1599), wp_rand(0, 1066), imagecolorallocate($image, wp_rand(0, 255), wp_rand(0, 255), wp_rand(0, 255)));
    }
    $out = [];
    foreach (['full' => null, 'medium' => [300, 200], 'thumb' => [150, 150]] as $size => $dims) {
        $copy = $dims ? imagescale($image, $dims[0], $dims[1]) : $image;
        ob_start();
        imagejpeg($copy, null, 86);
        $out[$size] = ob_get_clean();
        if ($dims) {
            imagedestroy($copy);
        }
    }
    imagedestroy($image);
    return $out;
}

function honeill_sm_spike9_step_media($budget)
{
    global $wpdb;
    $state = get_option('honeill_sm_spike9_state');
    $targets = honeill_sm_spike9_targets();
    $bases = honeill_sm_spike9_bases();
    $start = microtime(true);
    $now = current_time('mysql');
    $now_gmt = current_time('mysql', true);
    while ($state['media_bytes'] < $targets['media'] && microtime(true) - $start < $budget) {
        $n = $state['attachments'] + 1;
        $folder = sprintf('%s/%02d', HONEILL_SM_SPIKE9_DIR, intdiv($n, 1000));
        $dir = wp_get_upload_dir()['basedir'] . '/' . $folder;
        wp_mkdir_p($dir);
        $name = sprintf('test-image-%06d', $n);
        $bytes = 0;
        foreach (['full' => '', 'medium' => '-300x200', 'thumb' => '-150x150'] as $size => $suffix) {
            $data = $bases[$size] . random_bytes(wp_rand(16, 64));
            file_put_contents("$dir/$name$suffix.jpg", $data);
            $bytes += strlen($data);
            $state['files']++;
        }
        $wpdb->insert($wpdb->posts, ['post_author' => 1, 'post_date' => $now, 'post_date_gmt' => $now_gmt, 'post_title' => "Test image $n", 'post_name' => $name, 'post_status' => 'inherit', 'post_type' => 'attachment', 'post_mime_type' => 'image/jpeg', 'guid' => wp_get_upload_dir()['baseurl'] . "/$folder/$name.jpg", 'post_modified' => $now, 'post_modified_gmt' => $now_gmt, 'post_content' => '', 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '']);
        $id = (int) $wpdb->insert_id;
        $meta = ['width' => 1600, 'height' => 1067, 'file' => "$folder/$name.jpg", 'filesize' => strlen($bases['full']), 'sizes' => ['medium' => ['file' => "$name-300x200.jpg", 'width' => 300, 'height' => 200, 'mime-type' => 'image/jpeg'], 'thumbnail' => ['file' => "$name-150x150.jpg", 'width' => 150, 'height' => 150, 'mime-type' => 'image/jpeg']], 'image_meta' => []];
        $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (%d, '_wp_attached_file', %s), (%d, '_wp_attachment_metadata', %s), (%d, %s, '1')", $id, "$folder/$name.jpg", $id, maybe_serialize($meta), $id, HONEILL_SM_SPIKE9_META));
        $state['attachments']++;
        $state['media_bytes'] += $bytes;
    }
    update_option('honeill_sm_spike9_state', $state, false);
    return $state['media_bytes'] >= $targets['media'];
}

function honeill_sm_spike9_step_posts($budget)
{
    global $wpdb;
    $state = get_option('honeill_sm_spike9_state');
    $targets = honeill_sm_spike9_targets();
    $start = microtime(true);
    $words = explode(' ', 'lorem ipsum dolor sit amet consectetur adipiscing elit sed do eiusmod tempor incididunt ut labore et dolore magna aliqua caf' . "\u{e9}" . ' na' . "\u{ef}" . 've ' . "\u{1F600}" . ' Stra' . "\u{df}" . 'e');
    $now = current_time('mysql');
    $now_gmt = current_time('mysql', true);
    $home = home_url('/');
    while ($state['db_bytes'] < $targets['db'] && microtime(true) - $start < $budget) {
        $before = $state['db_bytes'];
        for ($batch = 0; $batch < 50; $batch++) {
            $n = $state['posts'] + 1;
            $paragraphs = [];
            for ($p = 0; $p < 24; $p++) {
                $sentence = [];
                for ($w = 0; $w < 70; $w++) {
                    $sentence[] = $words[array_rand($words)];
                }
                $paragraphs[] = '<!-- wp:paragraph --><p>' . implode(' ', $sentence) . ' <a href="' . $home . 'test-post-' . wp_rand(1, max(1, $n)) . '/">' . $home . '</a></p><!-- /wp:paragraph -->';
            }
            $content = implode("\n\n", $paragraphs);
            $wpdb->insert($wpdb->posts, ['post_author' => 1, 'post_date' => $now, 'post_date_gmt' => $now_gmt, 'post_title' => "Test post $n", 'post_name' => "test-post-$n", 'post_status' => 'publish', 'post_type' => 'post', 'post_content' => $content, 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '', 'post_modified' => $now, 'post_modified_gmt' => $now_gmt, 'guid' => $home . "?p=test-$n"]);
            $id = (int) $wpdb->insert_id;
            $rows = [$wpdb->prepare('(%d, %s, %s)', $id, HONEILL_SM_SPIKE9_META, '1')];
            for ($m = 0; $m < 12; $m++) {
                $value = 0 === $m % 3 ? maybe_serialize(['url' => $home . "test-post-$n/", 'items' => range(1, 20), 'label' => "caf\u{e9} $n"]) : wp_generate_password(120, false);
                $rows[] = $wpdb->prepare('(%d, %s, %s)', $id, "_test_meta_$m", $value);
            }
            $wpdb->query("INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode(',', $rows));
            $state['posts']++;
            $state['db_bytes'] += strlen($content) + 12 * 140 + 400;
        }
        if ($state['db_bytes'] === $before) {
            break;
        }
    }
    update_option('honeill_sm_spike9_state', $state, false);
    return $state['db_bytes'] >= $targets['db'];
}

function honeill_sm_spike9_step_remove($budget)
{
    global $wpdb;
    $start = microtime(true);
    while (microtime(true) - $start < $budget) {
        $ids = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 500", HONEILL_SM_SPIKE9_META));
        if (!$ids) {
            break;
        }
        $list = implode(',', array_map('intval', $ids));
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ($list)");
        $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID IN ($list)");
    }
    $dir = honeill_sm_spike9_upload_dir();
    if (is_dir($dir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $item) {
            if (microtime(true) - $start > $budget) {
                return false;
            }
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
    $done = !is_dir($dir) && !$wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1", HONEILL_SM_SPIKE9_META));
    if ($done) {
        delete_option('honeill_sm_spike9_state');
        delete_option('honeill_sm_p9_target');
        // InnoDB keeps deleted rows' space until the tables are rebuilt (spike runbook).
        $wpdb->query("OPTIMIZE TABLE {$wpdb->posts}, {$wpdb->postmeta}, {$wpdb->options}");
    }
    return $done;
}

add_action('wp_ajax_honeill_sm_spike9', function () {
    check_ajax_referer('honeill_sm_spike9');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(null, 403);
    }
    @set_time_limit(90);
    $step = sanitize_key(wp_unslash($_POST['step'] ?? ''));
    $budget = 20;
    if ('status' === $step) {
        wp_send_json_success(honeill_sm_spike9_status());
    }
    if ('start' === $step) {
        $status = honeill_sm_spike9_status();
        $needed = (int) (array_sum($status['targets']) * 1.25);
        if (null !== $status['free_disk_bytes'] && $status['free_disk_bytes'] < $needed) {
            wp_send_json_error(['refused' => 'not enough free disk', 'free' => $status['free_disk_bytes'], 'needed' => $needed]);
        }
        if (!get_option('honeill_sm_spike9_state')) {
            update_option('honeill_sm_spike9_state', ['db_bytes' => 0, 'media_bytes' => 0, 'files' => 0, 'posts' => 0, 'attachments' => 0], false);
        }
        wp_send_json_success($status);
    }
    if ('media' === $step) {
        wp_send_json_success(['done' => honeill_sm_spike9_step_media($budget)] + get_option('honeill_sm_spike9_state'));
    }
    if ('posts' === $step) {
        wp_send_json_success(['done' => honeill_sm_spike9_step_posts($budget)] + get_option('honeill_sm_spike9_state'));
    }
    if ('remove' === $step) {
        $done = honeill_sm_spike9_step_remove($budget);
        global $wpdb;
        $mb = $done ? (int) $wpdb->get_var('SELECT ROUND(SUM(data_length + index_length) / 1048576) FROM information_schema.tables WHERE table_schema = DATABASE()') : null;
        wp_send_json_success(['done' => $done, 'database_mb' => $mb]);
    }
    wp_send_json_error('unknown step', 400);
});

add_action('admin_menu', function () {
    add_management_page('Site Migration spike 09', 'Site Migration spike 09', 'manage_options', 'honeill-sm-spike9', 'honeill_sm_spike9_page');
});

function honeill_sm_spike9_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    ?>
    <div class="wrap">
        <h1>Site Migration spike 09 generator</h1>
        <p>Adds a tagged test load (about 1 GB of posts and 7 GB of media) in short steps, and removes all of it again. Keep this tab open while it runs.</p>
        <p>
            <button type="button" class="button button-primary" data-hsm-run="generate">Generate</button>
            <button type="button" class="button" data-hsm-run="remove">Remove everything it made</button>
            <button type="button" class="button" data-hsm-run="status">Status</button>
        </p>
        <p id="honeill-sm-spike9-state" role="status">Idle.</p>
        <textarea id="honeill-sm-spike9-results" readonly rows="20" class="large-text code"></textarea>
    </div>
    <script>
    (() => {
        const nonce = <?php echo wp_json_encode(wp_create_nonce('honeill_sm_spike9')); ?>;
        const state = document.getElementById('honeill-sm-spike9-state');
        const box = document.getElementById('honeill-sm-spike9-results');
        const call = async (step) => {
            const response = await fetch(ajaxurl, { method: 'POST', body: new URLSearchParams({ action: 'honeill_sm_spike9', _ajax_nonce: nonce, step }) });
            const text = await response.text();
            try { return JSON.parse(text); } catch (e) { return { success: false, data: { failed: response.status, body_start: text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200) } }; }
        };
        const loop = async (step) => {
            const started = Date.now();
            let errors = 0;
            for (;;) {
                const r = await call(step);
                box.value = JSON.stringify(r.data, null, 2);
                if (!r.success) { if (++errors > 5) { state.textContent = 'Stopped: ' + step + ' failed five times.'; return false; } continue; }
                errors = 0;
                state.textContent = step + ' running, ' + Math.round((Date.now() - started) / 1000) + ' s';
                if (r.data.done) return true;
            }
        };
        document.querySelectorAll('[data-hsm-run]').forEach((button) => button.addEventListener('click', async () => {
            const what = button.dataset.hsmRun;
            if (what === 'status') { box.value = JSON.stringify((await call('status')).data, null, 2); return; }
            if (what === 'remove') { state.textContent = 'Removing…'; if (await loop('remove')) state.textContent = 'Removed.'; return; }
            const start = await call('start');
            box.value = JSON.stringify(start.data, null, 2);
            if (!start.success) { state.textContent = 'Refused.'; return; }
            if (await loop('posts') && await loop('media')) {
                state.textContent = 'Done.';
                box.value = JSON.stringify((await call('status')).data, null, 2);
            }
        }));
    })();
    </script>
    <?php
}
