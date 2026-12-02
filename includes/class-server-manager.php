<?php

if (!defined('ABSPATH')) {
    exit;
}

class Devora_Server_Manager
{
    /**
     * رمزنگاری secret key
     */
    private static function encrypt_secret($secret)
    {
        if (empty($secret)) {
            return '';
        }

        $key = substr(hash('sha256', wp_salt('auth'), true), 0, 32);
        $iv = openssl_random_pseudo_bytes(16);
        $encrypted = openssl_encrypt($secret, 'aes-256-cbc', $key, 0, $iv);

        if ($encrypted === false) {
            return ''; // به جای بازگرداندن متن خام، خالی برمی‌گردانیم تا دیتای حساس فاش نشود
        }

        // ترکیب IV و متن رمزنگاری شده برای ذخیره در دیتابیس
        return base64_encode($iv . $encrypted);
    }

    /**
     * رمزگشایی secret key
     */
    private static function decrypt_secret($payload)
    {
        if (empty($payload)) {
            return '';
        }

        $decoded = base64_decode($payload);
        if ($decoded === false || strlen($decoded) < 16) {
            // پشتیبانی از فرمت‌های قدیمی (کد قبلی شما) که Base64 نبودند
            $key = substr(hash('sha256', wp_salt('auth'), true), 0, 32);
            $old_iv = substr(md5(wp_salt('secure_auth')), 0, 16);
            $decrypted = openssl_decrypt($payload, 'aes-256-cbc', $key, 0, $old_iv);
            return $decrypted !== false ? $decrypted : $payload;
        }

        $iv = substr($decoded, 0, 16);
        $encrypted = substr($decoded, 16);
        $key = substr(hash('sha256', wp_salt('auth'), true), 0, 32);

        $decrypted = openssl_decrypt($encrypted, 'aes-256-cbc', $key, 0, $iv);
        return $decrypted !== false ? $decrypted : '';
    }

    /**
     * دریافت تمام سرورهای فعال
     */
    public static function get_active_servers()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'devora_servers';

        $servers = $wpdb->get_results(
            "SELECT * FROM {$table} WHERE is_active = 1 ORDER BY id ASC",
            ARRAY_A
        );

        // رمزگشایی secret_key برای هر سرور
        foreach ($servers as &$server) {
            if (!empty($server['secret_key'])) {
                $server['secret_key'] = self::decrypt_secret($server['secret_key']);
            }
        }

        return $servers;
    }

    /**
     * دریافت سرور بر اساس base_url
     */
    public static function get_server_by_url($url)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'devora_servers';

        $parsed = parse_url($url);
        $scheme = $parsed['scheme'] ?? 'https';
        $host = $parsed['host'] ?? '';
        $port = !empty($parsed['port']) ? ':' . $parsed['port'] : '';

        if (empty($host)) {
            error_log('[Devora Debug] get_server_by_url: empty host from URL: ' . $url);
            return null;
        }

        // فقط domain + port (بدون path)
        $base_url = rtrim($scheme . '://' . $host . $port, '/');

        error_log('[Devora Debug] get_server_by_url: searching for base_url: ' . $base_url);

        $server = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE is_active = 1 AND (base_url = %s OR base_url = %s) LIMIT 1",
                $base_url,
                $base_url . '/'
            ),
            ARRAY_A
        );

        error_log('[Devora Debug] get_server_by_url: query result: ' . print_r($server, true));

        if ($server && !empty($server['secret_key'])) {
            $server['secret_key'] = self::decrypt_secret($server['secret_key']);
        }

        return $server;
    }

    /**
     * دریافت سرور بر اساس API Key
     */
    public static function get_server_by_api_key($api_key)
    {
        if (empty($api_key)) {
            return null;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'devora_servers';

        // فرض بر این است که ستون api_key در دیتابیس وجود دارد
        $server = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE api_key = %s AND is_active = 1 LIMIT 1", $api_key),
            ARRAY_A
        );

        if ($server && !empty($server['secret_key'])) {
            $server['secret_key'] = self::decrypt_secret($server['secret_key']);
        }

        return $server;
    }


    /**
     * دریافت سرور بر اساس ID
     */
    public static function get_server($server_id)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'devora_servers';

        $server = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $server_id),
            ARRAY_A
        );

        // رمزگشایی secret_key
        if ($server && !empty($server['secret_key'])) {
            $server['secret_key'] = self::decrypt_secret($server['secret_key']);
        }

        return $server;
    }

    /**
     * ایجاد سرور جدید
     */
    public static function create_server($data)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'devora_servers';

        $defaults = [
            'name'              => '',
            'base_url'          => '',
            'secret_key'        => wp_generate_password(32, false, false),
            'connection_method' => 'remote_php', // تغییر به مقدار پیش‌فرض جدید
            'access_type'       => 'both',       // فیلد جدید اضافه شده
            'expiration_val'    => 24,
            'expiration_unit'   => 'hours',
            'policy'            => 'medium',
            'ip_header'         => 'REMOTE_ADDR',
            'strict_cookie'     => 'devora_session',
            // فیلدهای file_root, internal_path, media_path حذف شدند
            'server_type'       => 'subscription',
            'is_active'         => 1,
        ];


        $data = wp_parse_args($data, $defaults);

        // اطمینان از متنی بودن site_id
        if (isset($data['site_id'])) {
            $data['site_id'] = (string) $data['site_id'];
        }

        // رمزنگاری secret_key قبل از ذخیره
        if (!empty($data['secret_key'])) {
            $data['secret_key'] = self::encrypt_secret($data['secret_key']);
        }

        // تولید آرایه فرمت‌ها به صورت پویا (عدد برای is_active و expiration_val، متن برای بقیه)
        $formats = [];
        foreach ($data as $key => $value) {
            if (in_array($key, ['is_active', 'expiration_val'])) {
                $formats[] = '%d';
            } else {
                $formats[] = '%s';
            }
        }

        return $wpdb->insert($table, $data, $formats);
    }

    /**
     * بروزرسانی سرور
     */
    public static function update_server($server_id, $data)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'devora_servers';

        // رمزنگاری secret_key قبل از ذخیره (اگر در data موجود باشد)
        if (isset($data['secret_key']) && !empty($data['secret_key'])) {
            $data['secret_key'] = self::encrypt_secret($data['secret_key']);
        }

        // تولید آرایه فرمت‌ها به صورت پویا
        $formats = [];
        foreach ($data as $key => $value) {
            if (in_array($key, ['is_active', 'expiration_val'])) {
                $formats[] = '%d';
            } else {
                $formats[] = '%s';
            }
        }

        return $wpdb->update($table, $data, ['id' => $server_id], $formats, ['%d']);
    }

    /**
     * حذف سرور
     */
    public static function delete_server($server_id)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'devora_servers';

        return $wpdb->delete($table, ['id' => $server_id]);
    }

    /**
     * دریافت تمام سرورها (فعال و غیرفعال)
     */
    public static function get_all_servers()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'devora_servers';

        $servers = $wpdb->get_results(
            "SELECT * FROM {$table} ORDER BY id ASC",
            ARRAY_A
        );

        // رمزگشایی secret_key برای هر سرور
        foreach ($servers as &$server) {
            if (!empty($server['secret_key'])) {
                $server['secret_key'] = self::decrypt_secret($server['secret_key']);
            }
        }

        return $servers;
    }
}
