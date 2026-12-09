<?php

// Deleted from the Plugins screen: the processor's settings go (its keys and
// signing secrets with them), and LatePoint's switch for it; its scheduled
// read-backs and closes, the closes kept for them (a paid order's other
// pages, the pages a customer's cancel left open for their coin), and the
// locks an interrupted request left. Orders keep their transactions, statuses, notes
// and Orboni's session ids, and bookings their statuses: they are the site's
// records.
defined('WP_UNINSTALL_PLUGIN') || exit;

global $wpdb;

$orboni_latepoint_table = $wpdb->prefix.'latepoint_settings';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- LatePoint's settings table, whose rows are the processor's; LatePoint itself may be gone already.
if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($orboni_latepoint_table))) === $orboni_latepoint_table) {
    foreach (['orboni_live_secret_key', 'orboni_live_webhook_secret', 'orboni_test_secret_key', 'orboni_test_webhook_secret', 'orboni_currency', 'orboni_debug', 'enable_payment_processor_orboni'] as $orboni_latepoint_name) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE name = %s', $orboni_latepoint_table, $orboni_latepoint_name));
    }
}

$orboni_latepoint_meta = $wpdb->prefix.'latepoint_order_meta';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- LatePoint's order meta table: the closes kept there are the plugin's alone.
if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($orboni_latepoint_meta))) === $orboni_latepoint_meta) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE meta_key IN (%s, %s)', $orboni_latepoint_meta, '_orboni_close', '_orboni_cancel_spared'));
}

wp_unschedule_hook('orboni_latepoint_check_order');
wp_unschedule_hook('orboni_latepoint_close_kept');

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the locks are kept outside the options' cache.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('orboni_latepoint_lock_').'%'));
