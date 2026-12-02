<?php

if (!defined('ABSPATH')) {
    exit;
}

class Devora_DB_Schema
{
    public const DB_VERSION = '1.13.0'; // آپدیت نسخه برای اعمال تغییرات

    public static function create_tables()
    {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        // Servers table - فیلدهای منسوخ شده حذف شدند
        $servers_table = $wpdb->prefix . 'devora_servers';
        $sql_servers = "CREATE TABLE {$servers_table} (
            id bigint(20) unsigned NOT NULL auto_increment,
            name varchar(255) NOT NULL,
            base_url varchar(500) NOT NULL,
            secret_key varchar(500) NOT NULL,
            api_key varchar(191) DEFAULT NULL,
            connection_method varchar(50) DEFAULT 'remote_php',
            expiration_val int(10) unsigned DEFAULT 24,
            expiration_unit varchar(20) DEFAULT 'hours',
            policy varchar(20) DEFAULT 'medium',
            ip_header varchar(50) DEFAULT 'REMOTE_ADDR',
            strict_cookie varchar(100) DEFAULT 'devora_session',
            server_type varchar(20) DEFAULT 'subscription',
            access_type varchar(20) DEFAULT 'both',
            is_active tinyint(1) DEFAULT 1,
            created_at datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_base_url (base_url(191)),
            KEY idx_active (is_active),
            KEY idx_api_key (api_key)
        ) {$charset};";

        // Download logs table
        $logs_table = $wpdb->prefix . 'devora_download_logs';
        $sql_logs = "CREATE TABLE {$logs_table} (
            id bigint(20) unsigned NOT NULL auto_increment,
            user_id bigint(20) unsigned DEFAULT NULL,
            server_id bigint(20) unsigned NOT NULL,
            file_path varchar(500) NOT NULL,
            file_path_hash char(32) DEFAULT NULL,
            file_size bigint(20) unsigned DEFAULT 0,
            ip_address varchar(45) DEFAULT NULL,
            user_agent text,
            status varchar(20) DEFAULT 'success',
            req_type varchar(20) DEFAULT 'download',
            created_at datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_user (user_id),
            KEY idx_server (server_id),
            KEY idx_created (created_at),
            KEY idx_server_created (server_id,created_at),
            KEY idx_user_created (user_id,created_at),
            KEY idx_file_hash (file_path_hash)
        ) {$charset};";

        // Daily stats table
        $daily_table = $wpdb->prefix . 'devora_daily_stats';
        $sql_daily = "CREATE TABLE {$daily_table} (
            id bigint(20) unsigned NOT NULL auto_increment,
            server_id bigint(20) unsigned NOT NULL,
            stat_date date NOT NULL,
            total_downloads bigint(20) unsigned DEFAULT 0,
            total_bandwidth bigint(20) unsigned DEFAULT 0,
            total_streams bigint(20) unsigned DEFAULT 0,
            created_at datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY unique_server_date (server_id,stat_date),
            KEY idx_date (stat_date)
        ) {$charset};";

        // Aggregated stats (weekly/monthly)
        $agg_table = $wpdb->prefix . 'devora_aggregated_stats';
        $sql_agg = "CREATE TABLE {$agg_table} (
            id bigint(20) unsigned NOT NULL auto_increment,
            server_id bigint(20) unsigned NOT NULL,
            period_type varchar(10) NOT NULL,
            period_key varchar(10) NOT NULL,
            total_downloads bigint(20) unsigned DEFAULT 0,
            total_bandwidth bigint(20) unsigned DEFAULT 0,
            total_streams bigint(20) unsigned DEFAULT 0,
            created_at datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY unique_period (server_id,period_type,period_key),
            KEY idx_period (period_type,period_key)
        ) {$charset};";

        // User quotas table
        $quota_table = $wpdb->prefix . 'devora_user_quotas';
        $sql_quota = "CREATE TABLE {$quota_table} (
            id bigint(20) unsigned NOT NULL auto_increment,
            user_id bigint(20) unsigned NOT NULL,
            daily_limit bigint(20) unsigned DEFAULT 0,
            monthly_limit bigint(20) unsigned DEFAULT 0,
            used_today bigint(20) unsigned DEFAULT 0,
            used_month bigint(20) unsigned DEFAULT 0,
            last_reset date DEFAULT NULL,
            created_at datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY idx_user (user_id)
        ) {$charset};";

        dbDelta($sql_servers);
        dbDelta($sql_logs);
        dbDelta($sql_daily);
        dbDelta($sql_agg);
        dbDelta($sql_quota);

        update_option('devora_sd_db_version', self::DB_VERSION);
    }

    public static function maybe_upgrade()
    {
        $current = get_option('devora_sd_db_version', '0');

        if (version_compare($current, self::DB_VERSION, '<')) {
            self::create_tables();
        }
    }

    public static function drop_tables()
    {
        global $wpdb;

        $tables = [
            $wpdb->prefix . 'devora_servers',
            $wpdb->prefix . 'devora_download_logs',
            $wpdb->prefix . 'devora_daily_stats',
            $wpdb->prefix . 'devora_aggregated_stats',
            $wpdb->prefix . 'devora_user_quotas',
        ];

        foreach ($tables as $table) {
            $wpdb->query("DROP TABLE IF EXISTS {$table}");
        }

        delete_option('devora_sd_db_version');
    }
}
