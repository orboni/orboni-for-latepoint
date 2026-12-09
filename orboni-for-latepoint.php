<?php

/**
 * Plugin Name:       Orboni for LatePoint
 * Plugin URI:        https://orboni.com/docs/latepoint
 * Description:       Take payments for LatePoint bookings in crypto — USDT, USDC, BTC, ETH and more — paid straight to your own wallets. A payment processor for LatePoint's booking form; Orboni never holds your money.
 * Version:           1.0.2
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  latepoint
 * Author:            Orboni
 * Author URI:        https://orboni.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       orboni-for-latepoint
 */
defined('ABSPATH') || exit;

define('ORBONI_LATEPOINT_VERSION', '1.0.2');
define('ORBONI_LATEPOINT_FILE', __FILE__);
define('ORBONI_LATEPOINT_DIR', plugin_dir_path(__FILE__));

/** The LatePoint this is written against (plugins/latepoint/README.md, "Why"). */
define('ORBONI_LATEPOINT_MIN_LATEPOINT', '5.1.0');

/** The plugin's classes, loaded when first named. */
spl_autoload_register(static function ($class) {
    if (strpos($class, 'Orboni_LatePoint_') !== 0) {
        return;
    }
    $file = ORBONI_LATEPOINT_DIR.'includes/class-'.str_replace('_', '-', strtolower($class)).'.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

// LatePoint starts when its own file is loaded; its hooks are in place by now.
add_action('plugins_loaded', 'orboni_latepoint_init', 20);

/** Hooks in once LatePoint, recent enough, is there. */
function orboni_latepoint_init()
{
    if (! defined('LATEPOINT_VERSION') || version_compare(LATEPOINT_VERSION, ORBONI_LATEPOINT_MIN_LATEPOINT, '<')
        || ! class_exists('OsPaymentsHelper') || ! class_exists('OsOrderIntentModel') || ! class_exists('OsOrderModel')
        || ! class_exists('OsSettingsHelper') || ! class_exists('OsBookingHelper') || ! property_exists('OsOrderIntentModel', 'other_data')) {
        add_action('admin_notices', 'orboni_latepoint_missing_notice');

        return;
    }

    Orboni_LatePoint_Plugin::register();
}

/** Whether the Plugins screen is open, to whoever can activate plugins: the only place this plugin's notices show. */
function orboni_latepoint_on_plugins_screen()
{
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;

    return $screen && $screen->id === 'plugins' && current_user_can('activate_plugins');
}

/** Shown on the Plugins screen only, while LatePoint is missing or older than it needs. */
function orboni_latepoint_missing_notice()
{
    if (! orboni_latepoint_on_plugins_screen()) {
        return;
    }

    echo '<div class="notice notice-warning"><p>'.esc_html(sprintf(
        /* translators: %s: the least LatePoint version, e.g. 5.1.0 */
        __('Orboni for LatePoint needs LatePoint %s or later, active.', 'orboni-for-latepoint'),
        ORBONI_LATEPOINT_MIN_LATEPOINT
    )).'</p></div>';
}

add_filter('plugin_action_links_'.plugin_basename(__FILE__), static function ($links) {
    array_unshift($links, '<a href="'.esc_url(admin_url('admin.php?page=latepoint&route_name=settings__payments')).'">'.esc_html__('Settings', 'orboni-for-latepoint').'</a>');

    return $links;
});
