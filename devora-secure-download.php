<?php
/**
 * Plugin Name: Devora Secure Download Manager
 * Description: Advanced secure file delivery system with multi-server support, Nginx Secure Link, X-Sendfile, and membership integration for WordPress.
 * Version: 1.14.0
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: SharifiaslDev
 * License: GPL v2 or later
 * Text Domain: devora-secure-download
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('DEVORA_SD_VERSION', '1.14.0');
define('DEVORA_SD_DIR', plugin_dir_path(__FILE__));
define('DEVORA_SD_URL', plugin_dir_url(__FILE__));
define('DEVORA_SD_BASENAME', plugin_basename(__FILE__));

// Core classes
require_once DEVORA_SD_DIR . 'includes/class-db-schema.php';
require_once DEVORA_SD_DIR . 'includes/class-server-manager.php';
require_once DEVORA_SD_DIR . 'includes/class-secure-download.php';

// Stats & Analytics classes
require_once DEVORA_SD_DIR . 'includes/class-stats-manager.php';
require_once DEVORA_SD_DIR . 'includes/class-user-quota-manager.php';
require_once DEVORA_SD_DIR . 'includes/class-theme-integration.php';

// Admin classes
if (is_admin()) {
    require_once DEVORA_SD_DIR . 'includes/class-admin-settings.php';
    require_once DEVORA_SD_DIR . 'includes/class-admin-servers.php';
    require_once DEVORA_SD_DIR . 'includes/class-admin-dashboard.php';
    require_once DEVORA_SD_DIR . 'includes/class-admin-stats.php';
}

function devora_sd_init()
{
    new Devora_Secure_Download();
    new Devora_Stats_Manager();
    new Devora_User_Quota_Manager();
    new Devora_Theme_Integration();

    if (is_admin()) {
        new Devora_Admin_Settings();
        new Devora_Admin_Servers();
        new Devora_Admin_Dashboard();
        new Devora_Admin_Stats();
    }
}
add_action('plugins_loaded', 'devora_sd_init');

add_action('admin_init', function () {
    Devora_DB_Schema::maybe_upgrade();

    // خودترمیمی: اگر قفل هش فعال است ولی آپدیت قالب پچ را پاک کرده، دوباره اعمال شود.
    if (Devora_Theme_Integration::theme_lock_enabled() && !Devora_Theme_Integration::is_patched()) {
        Devora_Theme_Integration::patch_theme();
    }
});

function devora_sd_activate()
{
    Devora_DB_Schema::create_tables();

    $defaults = [
        'devora_sd_connection_method'  => 'nginx_secure_link',
        'devora_sd_expiration_val'     => 24,
        'devora_sd_expiration_unit'    => 'hours',
        'devora_sd_policy'             => 'medium',
        'devora_sd_ip_header'          => 'REMOTE_ADDR',
        'devora_sd_strict_cookie'      => 'devora_session',
        'devora_sd_enable_logging'     => '1',
        'devora_sd_log_retention_days' => 30,
        'devora_sd_theme_lock'         => '0',
        'devora_sd_auto_quota'         => '0',
    ];

    foreach ($defaults as $key => $value) {
        if (get_option($key) === false) {
            update_option($key, $value);
        }
    }

    // Schedule cron for log cleanup
    if (!wp_next_scheduled('devora_sd_cleanup_logs')) {
        wp_schedule_event(time(), 'daily', 'devora_sd_cleanup_logs');
    }

    // Schedule cron for period aggregation
    if (!wp_next_scheduled('devora_sd_aggregate_period_stats')) {
        wp_schedule_event(time(), 'daily', 'devora_sd_aggregate_period_stats');
    }

    flush_rewrite_rules();
}
register_activation_hook(__FILE__, 'devora_sd_activate');

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('devora_sd_cleanup_logs');
    wp_clear_scheduled_hook('devora_sd_aggregate_period_stats');
    flush_rewrite_rules();
});

// Cron: log cleanup
add_action('devora_sd_cleanup_logs', function () {
    $stats = new Devora_Stats_Manager();
    $stats->cleanup_old_logs();
});

// Cron: aggregate weekly/monthly stats
add_action('devora_sd_aggregate_period_stats', function () {
    $stats = new Devora_Stats_Manager();
    $stats->aggregate_period_stats();
});

add_filter('plugin_action_links_' . DEVORA_SD_BASENAME, function ($links) {
    array_unshift(
        $links,
        '<a href="' . esc_url(admin_url('admin.php?page=devora-settings')) . '">' .
        esc_html__('Settings', 'devora-secure-download') .
        '</a>'
    );
    return $links;
});

add_action('user_register', function ($user_id) {
    $quota_manager = new Devora_User_Quota_Manager();
    
    // خواندن مقادیر کاربران عادی (چون کاربر تازه ثبت‌نام کرده معمولا اشتراک ندارد)
    $free_daily = intval(get_option('devora_free_daily_limit', 3));
    $free_monthly = intval(get_option('devora_free_monthly_traffic', 30));
    
    $quota_manager->set_quota($user_id, $free_daily, $free_monthly);
}, 10, 1);
