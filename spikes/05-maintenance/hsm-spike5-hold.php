<?php
// Spike: while the commit lock is held, WP-CLI and cron runs wait (up to 30 s here) before WordPress carries on.
if ((defined('WP_CLI') && WP_CLI) || (defined('DOING_CRON') && DOING_CRON)) {
    global $wpdb;
    $start = time();
    while ('0' === $wpdb->get_var("SELECT IS_FREE_LOCK('hsm_spike5')") && time() - $start < 30) {
        sleep(1);
    }
}
