<?php

if (!defined('ABSPATH')) {
    exit;
}

class Devora_User_Quota_Manager
{
    private $table;

    public function __construct()
    {
        global $wpdb;
        $this->table = $wpdb->prefix . 'devora_user_quotas';
    }

    /**
     * محاسبه سقف مجاز کاربر بر اساس وضعیت اشتراک از دیتابیس
     */
    /**
     * محاسبه سقف مجاز کاربر بر اساس وضعیت اشتراک از دیتابیس
     */
    public function get_user_allowed_limits($user_id)
    {
        $membership_callback = get_option('devora_sd_membership_callback', '');
        $is_premium = false;

        if (!empty($membership_callback) && is_callable($membership_callback)) {
            $is_premium = (bool) call_user_func($membership_callback, $user_id);
        }

        if ($is_premium) {
            $daily_count        = (int) get_option('devora_default_daily_limit', 10);
            $monthly_count      = (int) get_option('devora_default_monthly_limit', -1);
            $monthly_traffic_gb = (int) get_option('devora_default_monthly_traffic', 100);
        } else {
            $daily_count        = (int) get_option('devora_free_daily_limit', 3);
            $monthly_count      = (int) get_option('devora_free_monthly_limit', -1);
            $monthly_traffic_gb = (int) get_option('devora_free_monthly_traffic', 30);
        }

        return [
            'daily_limit'        => $daily_count,
            'monthly_limit'      => $monthly_count,
            'monthly_traffic_gb' => $monthly_traffic_gb,
            'is_premium'         => $is_premium
        ];
    }

    /**
     * ریست در لحظه سهمیه اگر روز یا ماه تغییر کرده باشد
     */
    private function ensure_fresh_quota($user_id, &$quota)
    {
        if (!$quota || empty($quota['last_reset'])) {
            return;
        }

        $now = current_time('timestamp', 1);
        $today = gmdate('Y-m-d', $now);
        $current_month = gmdate('Y-m', $now);
        
        $db_date = substr($quota['last_reset'], 0, 10);
        $db_month = substr($quota['last_reset'], 0, 7);

        $needs_update = false;
        $update_data = [];

        if ($db_date !== $today) {
            $quota['used_today'] = 0;
            $update_data['used_today'] = 0;
            $needs_update = true;
        }

        if ($db_month !== $current_month) {
            $quota['used_month'] = 0;
            $update_data['used_month'] = 0;
            $needs_update = true;
        }

        if ($needs_update) {
            $update_data['last_reset'] = current_time('mysql', 1);
            $quota['last_reset'] = $update_data['last_reset']; // به‌روزرسانی متغیر رفرنس

            global $wpdb;
            $wpdb->update(
                $this->table,
                $update_data,
                ['user_id' => $user_id]
            );
        }
    }

    /**
     * Check if user can download (Boolean Return)
     */
    public function can_download($user_id, $count = 1)
    {
        $check = $this->check_quota($user_id, $count);
        return $check['allowed'];
    }

    /**
     * Check quota with detailed reason
     *
     * @return array ['allowed' => bool, 'reason' => string]
     */
    public function check_quota($user_id, $count = 1)
    {
        $limits = $this->get_user_allowed_limits($user_id);
        $quota  = $this->get_user_quota($user_id);

        if (!$quota) {
            $this->set_quota($user_id, $limits['daily_limit'], $limits['monthly_limit']);
            $quota = $this->get_user_quota($user_id); // دریافت مجدد پس از ایجاد
        }

        // ریست در لحظه (در صورت نیاز) پیش از اعمال بررسی‌ها
        $this->ensure_fresh_quota($user_id, $quota);

        $today_usage = intval($quota['used_today']) + $count;
        $month_usage = intval($quota['used_month']) + $count;

        // چک تعداد دانلود روزانه (-1 به معنی نامحدود است)
        if ($limits['daily_limit'] !== -1 && $today_usage > $limits['daily_limit']) {
            return [
                'allowed' => false,
                'reason'  => sprintf('Daily limit exceeded: %d / %d', ($today_usage - $count), $limits['daily_limit'])
            ];
        }

        // چک تعداد دانلود ماهانه
        if ($limits['monthly_limit'] !== -1 && $month_usage > $limits['monthly_limit']) {
            return [
                'allowed' => false,
                'reason'  => sprintf('Monthly limit exceeded: %d / %d', ($month_usage - $count), $limits['monthly_limit'])
            ];
        }

        // چک ترافیک ماهانه (گیگابایت)
        $traffic_check = $this->check_traffic_quota($user_id);
        if (!$traffic_check['allowed']) {
            return $traffic_check;
        }

        return ['allowed' => true, 'reason' => 'OK'];
    }

    /**
     * Increase usage after download
     */
    public function increase_usage($user_id, $count = 1)
    {
        global $wpdb;

        $quota = $this->get_user_quota($user_id);
        if (!$quota) {
            $limits = $this->get_user_allowed_limits($user_id);
            $this->set_quota($user_id, $limits['daily_limit'], $limits['monthly_limit']);
            $quota = $this->get_user_quota($user_id);
        }

        // پیش از افزایش مصرف، وضعیت روز و ماه چک شود تا دیتای روز قبل به امروز اضافه نگردد
        $this->ensure_fresh_quota($user_id, $quota);

        $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET used_today = used_today + %d, used_month = used_month + %d WHERE user_id = %d",
            $count,
            $count,
            $user_id
        ));
    }

    /**
     * Get quota row
     */
    public function get_user_quota($user_id)
    {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->table} WHERE user_id = %d",
                $user_id
            ),
            ARRAY_A
        );
    }

    /**
     * Set quota for user (Creates or overrides DB limits)
     */
    public function set_quota($user_id, $daily_limit = 0, $monthly_limit = 0)
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->table}
             (user_id, daily_limit, monthly_limit, used_today, used_month, last_reset)
             VALUES (%d, %d, %d, 0, 0, %s)
             ON DUPLICATE KEY UPDATE
             daily_limit = VALUES(daily_limit),
             monthly_limit = VALUES(monthly_limit)",
            $user_id,
            $daily_limit,
            $monthly_limit,
            current_time('mysql', 1)
        ));
    }

    /**
     * Reset daily usage (Manual fallback)
     */
    public function reset_daily()
    {
        global $wpdb;
        $wpdb->query("UPDATE {$this->table} SET used_today = 0");
    }

    /**
     * Reset monthly usage (Manual fallback)
     */
    public function reset_monthly()
    {
        global $wpdb;
        $wpdb->query("UPDATE {$this->table} SET used_month = 0");
    }

    /**
     * بررسی ترافیک مصرفی ماهانه کاربر (به بایت)
     */
    public function get_user_traffic_this_month($user_id)
    {
        global $wpdb;
        $logs_table = $wpdb->prefix . 'devora_download_logs';
        $month_start = strtotime('first day of this month 00:00:00');
        $month_start_mysql = gmdate('Y-m-d H:i:s', $month_start);
        
        $traffic = $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(file_size) FROM {$logs_table} 
            WHERE user_id = %d AND created_at >= %s AND status = 'success'",
            $user_id,
            $month_start_mysql
        ));
        
        return $traffic ? (int) $traffic : 0;
    }

    /**
     * بررسی سهمیه ترافیک ماهانه
     */
    public function check_traffic_quota($user_id)
    {
        $limits = $this->get_user_allowed_limits($user_id);
        
        // خواندن محدودیت ترافیک از تنظیمات
        if ($limits['is_premium']) {
            $monthly_traffic_gb = (int) get_option('devora_default_monthly_traffic', -1);
        } else {
            $monthly_traffic_gb = (int) get_option('devora_free_monthly_traffic', -1);
        }
        
        // -1 = نامحدود
        if ($monthly_traffic_gb === -1) {
            return ['allowed' => true, 'reason' => 'OK'];
        }
        
        $used_traffic_bytes = $this->get_user_traffic_this_month($user_id);
        $limit_bytes = $monthly_traffic_gb * 1024 * 1024 * 1024;
        
        if ($used_traffic_bytes >= $limit_bytes) {
            return [
                'allowed' => false,
                'reason'  => sprintf(
                    'Monthly traffic exceeded: %s / %s GB',
                    number_format($used_traffic_bytes / (1024 * 1024 * 1024), 2),
                    $monthly_traffic_gb
                )
            ];
        }
        
        return ['allowed' => true, 'reason' => 'OK'];
    }

}
