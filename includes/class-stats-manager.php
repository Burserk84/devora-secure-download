<?php

if (!defined('ABSPATH')) {
    exit;
}

class Devora_Stats_Manager
{
    private $logs_table;
    private $daily_table;
    private $agg_table;

    public function __construct()
    {
        global $wpdb;
        $this->logs_table  = $wpdb->prefix . 'devora_download_logs';
        $this->daily_table = $wpdb->prefix . 'devora_daily_stats';
        $this->agg_table   = $wpdb->prefix . 'devora_aggregated_stats';
    }

    /**
     * Log a download event
     */
    public function log_download($server_id, $file_path, $file_size = 0, $status = 'success', $req_type = 'download')
    {
        if (get_option('devora_sd_enable_logging', '1') !== '1') {
            return false;
        }

        global $wpdb;

        $user_id    = get_current_user_id();
        $ip         = $this->get_client_ip();
        $user_agent = isset($_SERVER['HTTP_USER_AGENT'])
            ? sanitize_text_field($_SERVER['HTTP_USER_AGENT'])
            : '';

        $file_path_hash = md5($file_path);

        $result = $wpdb->insert(
            $this->logs_table,
            [
                'user_id'        => $user_id > 0 ? $user_id : null,
                'server_id'      => absint($server_id),
                'file_path'      => sanitize_text_field($file_path),
                'file_path_hash' => $file_path_hash,
                'file_size'      => sprintf('%u', $file_size),
                'ip_address'     => $ip,
                'user_agent'     => $user_agent,
                'status'         => sanitize_text_field($status),
                'req_type'       => sanitize_text_field($req_type),
                'created_at' => current_time('mysql'),
            ],
            ['%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s'] 
        );

        // بلوک مربوط به quota_manager->increase_usage از اینجا حذف شد
        // تا از کسر دوگانه (Double Deduction) جلوگیری شود.

        if ($result && $status === 'success') {
            $this->increment_daily_stat($server_id, $file_size, $req_type);
        }

        return $result !== false;
    }

    /**
     * Increment today's daily stats (real-time, lightweight)
     */
    private function increment_daily_stat($server_id, $file_size, $req_type)
    {
        global $wpdb;

        $today = current_time('Y-m-d');
        
        $dl_inc = ($req_type === 'stream') ? 0 : 1;
        $stream_inc = ($req_type === 'stream') ? 1 : 0;

        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->daily_table}
            (server_id, stat_date, total_downloads, total_bandwidth, total_streams)
            VALUES (%d, %s, %d, %d, %d)
            ON DUPLICATE KEY UPDATE
                total_downloads = total_downloads + %d,
                total_bandwidth = total_bandwidth + %d,
                total_streams   = total_streams + %d",
            $server_id,
            $today,
            $dl_inc,
            $file_size,
            $stream_inc,
            $dl_inc,
            $file_size,
            $stream_inc
        ));
    }

    /**
     * Get top users by download count
     *
     * @param int         $limit
     * @param string|null $date  Specific date (Y-m-d) or null for last 30 days
     */
    public function get_top_users($limit = 50, $date = null)
    {
        global $wpdb;

        $users_table = $wpdb->users;
        $thirty_days_ago = wp_date('Y-m-d H:i:s', strtotime('-30 days'));

        if ($date) {
            $results = $wpdb->get_results($wpdb->prepare(
                "SELECT
                    l.user_id,
                    u.display_name as user_display,
                    u.user_email,
                    COUNT(*) as download_count,
                    SUM(l.file_size) as total_bandwidth
                FROM {$this->logs_table} l
                LEFT JOIN {$users_table} u ON l.user_id = u.ID
                WHERE DATE(l.created_at) = %s
                    AND l.user_id IS NOT NULL
                    AND l.status = 'success'
                GROUP BY l.user_id
                ORDER BY download_count DESC
                LIMIT %d",
                $date,
                $limit
            ), ARRAY_A);
        } else {
            $results = $wpdb->get_results($wpdb->prepare(
                "SELECT
                    l.user_id,
                    u.display_name as user_display,
                    u.user_email,
                    COUNT(*) as download_count,
                    SUM(l.file_size) as total_bandwidth
                FROM {$this->logs_table} l
                LEFT JOIN {$users_table} u ON l.user_id = u.ID
                WHERE l.created_at >= %s
                    AND l.user_id IS NOT NULL
                    AND l.status = 'success'
                GROUP BY l.user_id
                ORDER BY download_count DESC
                LIMIT %d",
                $limit
            ), ARRAY_A);
        }

        return $results;
    }

    /**
     * Get top servers by total bandwidth (volume)
     */
    public function get_top_servers($limit = 50, $start_date = null, $end_date = null)
    {
        global $wpdb;

        $start_date = $start_date ?: wp_date('Y-m-d', strtotime('-30 days'));
        $end_date   = $end_date ?: current_time('Y-m-d');
        $servers_table = $wpdb->prefix . 'devora_servers';

        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT
                d.server_id,
                s.name as server_name,
                SUM(d.total_downloads) as download_count,
                SUM(d.total_bandwidth) as total_bandwidth,
                SUM(d.total_streams) as stream_count
            FROM {$this->daily_table} d
            LEFT JOIN {$servers_table} s ON d.server_id = s.id
            WHERE d.stat_date BETWEEN %s AND %s
            GROUP BY d.server_id
            ORDER BY total_bandwidth DESC /* تغییر مبنای مرتب‌سازی به حجم مصرفی */
            LIMIT %d",
            $start_date,
            $end_date,
            $limit
        ), ARRAY_A);

        return $results;
    }

    /**
     * Get download logs with filters, including user/server names
     */
    public function get_download_logs($args = [])
    {
        global $wpdb;

        $defaults = [
            'user_id'    => null,
            'server_id'  => null,
            'ip_address' => null,
            'start_date' => null,
            'end_date'   => null,
            'limit'      => 100,
            'offset'     => 0,
        ];

        $args = wp_parse_args($args, $defaults);

        $servers_table = $wpdb->prefix . 'devora_servers';
        $users_table   = $wpdb->users;

        $where  = ['1=1'];
        $params = [];

        if (!empty($args['user_id'])) {
            $where[]  = 'l.user_id = %d';
            $params[] = $args['user_id'];
        }

        if (!empty($args['server_id'])) {
            $where[]  = 'l.server_id = %d';
            $params[] = $args['server_id'];
        }

        if (!empty($args['ip_address'])) {
            $where[]  = 'l.ip_address = %s';
            $params[] = $args['ip_address'];
        }

        if (!empty($args['start_date'])) {
            $where[]  = 'l.created_at >= %s';
            $params[] = $args['start_date'] . ' 00:00:00';
        }

        if (!empty($args['end_date'])) {
            $where[]  = 'l.created_at <= %s';
            $params[] = $args['end_date'] . ' 23:59:59';
        }

        $where_sql = implode(' AND ', $where);

        $sql = "SELECT
                    l.*,
                    s.name as server_name,
                    u.display_name as user_display
                FROM {$this->logs_table} l
                LEFT JOIN {$servers_table} s ON l.server_id = s.id
                LEFT JOIN {$users_table} u ON l.user_id = u.ID
                WHERE {$where_sql}
                ORDER BY l.created_at DESC
                LIMIT %d OFFSET %d";

        $params[] = $args['limit'];
        $params[] = $args['offset'];

        return $wpdb->get_results(
            $wpdb->prepare($sql, ...$params),
            ARRAY_A
        );
    }

    /**
     * Aggregate daily stats into weekly/monthly (called by cron)
     */
    public function aggregate_period_stats()
    {
        global $wpdb;

        // Aggregate last 7 days into current week
        $week_key      = wp_date('oW'); // استفاده از wp_date به جای date
        $start_of_week = wp_date('Y-m-d', strtotime('monday this week')); // جایگزینی gmdate
        $today         = current_time('Y-m-d'); // حذف پارامتر 1 برای استفاده از زمان محلی

        // اصلاح: اضافه شدن متغیرهای $start_of_week و $today به prepare
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->agg_table}
                (server_id, period_type, period_key, total_downloads, total_bandwidth, total_streams)
            SELECT
                server_id,
                'week',
                %s,
                SUM(total_downloads),
                SUM(total_bandwidth),
                SUM(total_streams)
            FROM {$this->daily_table}
            WHERE stat_date >= %s AND stat_date <= %s
            GROUP BY server_id
            ON DUPLICATE KEY UPDATE
                total_downloads = VALUES(total_downloads),
                total_bandwidth = VALUES(total_bandwidth),
                total_streams   = VALUES(total_streams)",
            $week_key,
            $start_of_week,
            $today
        ));

        // Aggregate current month
        $month_key      = wp_date('Y-m'); // استفاده از wp_date به جای date
        $start_of_month = wp_date('Y-m-01'); // جایگزینی gmdate

        // اصلاح: اضافه شدن متغیرهای $start_of_month و $today به prepare
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->agg_table}
                (server_id, period_type, period_key, total_downloads, total_bandwidth, total_streams)
            SELECT
                server_id,
                'month',
                %s,
                SUM(total_downloads),
                SUM(total_bandwidth),
                SUM(total_streams)
            FROM {$this->daily_table}
            WHERE stat_date >= %s AND stat_date <= %s
            GROUP BY server_id
            ON DUPLICATE KEY UPDATE
                total_downloads = VALUES(total_downloads),
                total_bandwidth = VALUES(total_bandwidth),
                total_streams   = VALUES(total_streams)",
            $month_key,
            $start_of_month,
            $today
        ));
    }

    /**
     * Cleanup old logs based on retention setting
     */
    public function cleanup_old_logs()
    {
        global $wpdb;

        $days = intval(get_option('devora_sd_log_retention_days', 30));

        if ($days < 1) {
            return;
        }

        // جایگزینی gmdate با wp_date برای محاسبه زمان دقیق در منطقه زمانی محلی
        $threshold_date = wp_date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$this->logs_table} WHERE created_at < %s",
            $threshold_date
        ));
    }

    /**
     * Get client IP with proxy support
     */
    private function get_client_ip()
    {
        $headers = [
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_REAL_IP',
            'HTTP_X_FORWARDED_FOR',
            'REMOTE_ADDR',
        ];

        foreach ($headers as $header) {
            if (!empty($_SERVER[$header])) {
                $ip = explode(',', $_SERVER[$header])[0];
                return sanitize_text_field(trim($ip));
            }
        }

        return '';
    }
    /**
 * Get total count of download logs (for pagination)
 */
    public function get_download_logs_count($args = [])
    {
        global $wpdb;

        $defaults = [
            'user_id'    => null,
            'server_id'  => null,
            'ip_address' => null,
            'start_date' => null,
            'end_date'   => null,
        ];

        $args = wp_parse_args($args, $defaults);

        $where  = ['1=1'];
        $params = [];

        if (!empty($args['user_id'])) {
            $where[]  = 'user_id = %d';
            $params[] = $args['user_id'];
        }

        if (!empty($args['server_id'])) {
            $where[]  = 'server_id = %d';
            $params[] = $args['server_id'];
        }

        if (!empty($args['ip_address'])) {
            $where[]  = 'ip_address = %s';
            $params[] = $args['ip_address'];
        }

        if (!empty($args['start_date'])) {
            $where[]  = 'created_at >= %s';
            $params[] = $args['start_date'] . ' 00:00:00';
        }

        if (!empty($args['end_date'])) {
            $where[]  = 'created_at <= %s';
            $params[] = $args['end_date'] . ' 23:59:59';
        }

        $where_sql = implode(' AND ', $where);

        $sql = "SELECT COUNT(*) FROM {$this->logs_table} WHERE {$where_sql}";

        if (!empty($params)) {
            return (int) $wpdb->get_var($wpdb->prepare($sql, ...$params));
        }

        return (int) $wpdb->get_var($sql);
    }

}
