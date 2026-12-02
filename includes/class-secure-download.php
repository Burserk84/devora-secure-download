<?php

if (!defined('ABSPATH')) {
    exit;
}

class Devora_Secure_Download
{
    private $stats_manager;
    private $quota_manager;

    public function __construct()
    {
        $this->stats_manager = new Devora_Stats_Manager();
        $this->quota_manager = new Devora_User_Quota_Manager();

        // تبدیل لینک‌های دانلود به لینک ریدایرکت داخلی وردپرس
        add_filter('wcpl_download_url', [$this, 'generate_local_redirect_url'], 10, 2);
        
        // هندل کردن درخواست‌های ریدایرکت داخلی
        add_action('init', [$this, 'handle_local_redirect']);
        
        // تنظیم کوکی نشست برای سیاست‌های سخت‌گیرانه
        add_action('init', [$this, 'ensure_strict_session_cookie']);
    }

    /**
     * جایگزینی لینک اصلی با لینک ریدایرکت داخلی وردپرس (برای دانلود/استریم)
     * و تولید لینک مستقیم امن (بدون ریدایرکت) برای زیرنویس
     */
    public function generate_local_redirect_url($original_url, $mode = 'download')
    {
        // --- اگر درخواست زیرنویس است، مستقیماً لینک امن نهایی تولید شود ---
        if ($mode === 'subtitle') {
            $server = Devora_Server_Manager::get_server_by_url($original_url);
            
            // اگر سرور پیدا نشد، همان لینک خام را برگردان
            if (!$server) {
                return $original_url;
            }

            $user_id = get_current_user_id();
            $is_vip = false;
            
            // بررسی وضعیت VIP برای تنظیم صحیح زمان انقضا (Expiration Callback)
            $server_type = $server['server_type'] ?? 'both'; 
            if (in_array($server_type, ['subscription', 'both'])) {
                $membership_callback = get_option('devora_sd_membership_callback', '');
                if (!empty($membership_callback) && is_callable($membership_callback)) {
                    $is_vip = call_user_func($membership_callback, $user_id);
                }
            }

            // تولید و بازگشت مستقیم لینک دارای md5 و expires
            return $this->build_final_secure_url($server, $original_url, $mode, $user_id, $is_vip);
        }
        // -----------------------------------------------------------------

        // منطق قبلی برای دانلود و استریم (ساخت لینک ریدایرکت داخلی)
        $parsed_url = parse_url($original_url);
        $path = $parsed_url['path'] ?? '';
        $filename = basename($path);
        
        if (empty($filename)) {
            $filename = 'download-file';
        }

        return add_query_arg([
            'devora_action' => 'redirect',
            'mode'          => $mode,
            'target'        => base64_encode($original_url),
            'file'          => rawurlencode($filename)
        ], home_url('/'));
    }

    /**
     * پردازش کلیک کاربر، کسر سهمیه، ثبت آمار و ریدایرکت به سرور فایل
     */
    public function handle_local_redirect()
    {
        if (empty($_GET['devora_action']) || $_GET['devora_action'] !== 'redirect' || empty($_GET['target'])) {
            return;
        }

        $mode = sanitize_text_field($_GET['mode'] ?? 'download');

        // اضافه کردن هدرهای CORS برای ریدایرکت زیرنویس و مدیریت Preflight مرورگر
        if ($mode === 'subtitle') {
            header('Access-Control-Allow-Origin: *');
            header('Access-Control-Allow-Methods: GET, OPTIONS');
            if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
                http_response_code(200);
                exit;
            }
        }

        // حذف urldecode چون $_GET به صورت خودکار URL-Decode می‌شود
        $original_url = base64_decode($_GET['target']);

        // تشخیص نوع مرجع: شناسه فایل API باید اول به لینک واقعی تبدیل شود
        if (devora_sd_detect_link_type($original_url) === 'api') {
            $resolved = $this->resolve_api_link($original_url);
            if (is_wp_error($resolved)) {
                wp_die(esc_html($resolved->get_error_message()), 'خطا در دریافت لینک', ['response' => 502]);
            }
            $original_url = $resolved;
        }

        // تبدیل موقت فاصله‌ها و براکت‌ها فقط برای عبور از فیلتر اعتبارسنجی
        $validate_url = str_replace([' ', '[', ']'], ['%20', '%5B', '%5D'], $original_url);

        if (!filter_var($validate_url, FILTER_VALIDATE_URL)) {
            wp_die('لینک نامعتبر است.', 'خطا', ['response' => 400]);
        }

        $user_id = get_current_user_id();

        if (!is_user_logged_in()) {
            wp_redirect(wp_login_url(home_url($_SERVER['REQUEST_URI'])));
            exit;
        }

        $server = Devora_Server_Manager::get_server_by_url($original_url);

        if (!$server) {
            wp_redirect($original_url);
            exit;
        }

        $server_id   = $server['id'] ?? 0;
        $server_type = $server['server_type'] ?? 'both'; 

        // 1. بررسی حق اشتراک ویژه
        $is_vip = false;
        if (in_array($server_type, ['subscription', 'both'])) {
            $membership_callback = get_option('devora_sd_membership_callback', '');
            if (!empty($membership_callback) && is_callable($membership_callback)) {
                $is_vip = call_user_func($membership_callback, $user_id);
            }
        }

        if ($server_type === 'subscription' && !$is_vip) {
            wp_die('برای دانلود از این سرور نیاز به اشتراک ویژه دارید.', 'عدم دسترسی', ['response' => 403]);
        }

        // 2. بررسی سهمیه (Quota) — در حالت «سهمیه خودکار» فقط سیستم داخلی استفاده می‌شود
        $auto_quota     = Devora_Theme_Integration::auto_quota_enabled();
        $check_callback = $auto_quota ? '' : get_option('devora_sd_quota_check_callback', '');

        if (!empty($check_callback) && is_callable($check_callback)) {
            if (!call_user_func($check_callback, $user_id)) {
                $msg = ($server_type === 'both' && !$is_vip) ? 'نیاز به اشتراک ویژه' : 'سهمیه شما به اتمام رسیده است.';
                wp_die($msg, 'محدودیت سهمیه', ['response' => 403]);
            }
        } else {
            $quota_check = $this->quota_manager->check_quota($user_id);
            if (!$quota_check['allowed']) {
                if ($server_type === 'both' && !$is_vip) {
                    wp_die('برای ادامه دانلود نیاز به تهیه اشتراک ویژه دارید.', 'عدم دسترسی', ['response' => 403]);
                }
                wp_die('محدودیت سهمیه: ' . esc_html($quota_check['reason']), 'محدودیت سهمیه', ['response' => 403]);
            }
        }

        // 3. کسر سهمیه
        if ($mode !== 'subtitle') {
            $deduct_callback = $auto_quota ? '' : get_option('devora_sd_quota_deduct_callback', '');
            if (!empty($deduct_callback) && is_callable($deduct_callback)) {
                call_user_func($deduct_callback, $user_id, $original_url);
            } else {
                $this->quota_manager->increase_usage($user_id, 1);
            }
        }

        // 4. ثبت آمار
        $file_size = $this->get_remote_file_size($server, $original_url, $user_id, $is_vip);
        $this->stats_manager->log_download($server_id, $original_url, $file_size, 'success', $mode);

        // 5. تولید لینک امن نهایی و ریدایرکت
        $secure_url = $this->build_final_secure_url($server, $original_url, $mode, $user_id, $is_vip);
        
        wp_redirect($secure_url, 302);
        exit;
    }

    /**
     * تبدیل file_id ربات (MediaBridge) به لینک دانلود واقعی.
     *
     * @return string|WP_Error
     */
    private function resolve_api_link(string $file_id)
    {
        if (!preg_match('/^[a-z0-9]{16,64}$/', $file_id)) {
            return new WP_Error('devora_bad_file_id', 'شناسه فایل نامعتبر است.');
        }

        if (!class_exists('ApiBridge_Client')) {
            return new WP_Error('devora_no_api', 'افزونه MediaBridge فعال نیست.');
        }

        $client = new ApiBridge_Client();
        if (!$client->is_configured()) {
            return new WP_Error('devora_no_api_key', 'کلید API ربات تنظیم نشده است.');
        }

        $result = $client->get_download_link($file_id);
        if (is_wp_error($result)) {
            return $result;
        }

        $link = (string) ($result['result']['download_link'] ?? '');

        return $link !== '' ? $link : new WP_Error('devora_empty_link', 'پاسخ ربات لینک معتبری نداشت.');
    }

    /**
     * متد داخلی برای تولید ساختار نهایی لینک امن
     */
    private function build_final_secure_url($server, $original_url, $mode, $user_id, $is_vip)
    {
        if (empty($server['secret_key'])) {
            return $original_url;
        }

        $exp_val  = max(1, (int) ($server['expiration_val'] ?? 24));
        $exp_unit = $server['expiration_unit'] ?? 'hours';
        $multipliers = ['minutes' => 60, 'hours' => 3600, 'days' => 86400, 'weeks' => 604800, 'month' => 2592000];
        $ttl_seconds = $exp_val * ($multipliers[$exp_unit] ?? 3600);

        if (in_array($server['server_type'] ?? 'both', ['subscription', 'both']) && $is_vip) {
            $expiration_callback = get_option('devora_sd_expiration_callback', '');
            if (!empty($expiration_callback) && is_callable($expiration_callback)) {
                $remaining_seconds = (int) call_user_func($expiration_callback, $user_id);
                if ($remaining_seconds > 0) {
                    $ttl_seconds = min($ttl_seconds, $remaining_seconds);
                }
            }
        }

        $expires = time() + $ttl_seconds;
        $policy = $server['policy'] ?? 'medium';

        if ($policy === 'strict' && !is_ssl()) {
            $policy = 'medium'; 
        }

        $ip = '';
        if ($policy === 'medium' || $policy === 'strict') {
            $ip = $this->get_client_ip($server['ip_header'] ?? 'REMOTE_ADDR');
        }

        $session_val = '';
        if ($policy === 'strict') {
            $cookie_name = $server['strict_cookie'] ?? 'devora_session';
            $session_val = $_COOKIE[$cookie_name] ?? '';
        }

        $parsed_url    = parse_url($original_url);
        $original_path = $parsed_url['path'] ?? '/';
        $clean_path    = preg_replace('#^/(stream|download|subtitle)/#', '/', $original_path);
        $clean_path    = ltrim(urldecode($clean_path), '/'); 
        
        $connection_method = $server['connection_method'] ?? 'remote_php';

        if ($connection_method === 'nginx_secure_link') {
            $uri = '/' . ltrim($clean_path, '/');
            
            $nginx_ip = '';
            if ($policy === 'medium' || $policy === 'strict') {
                $nginx_ip = $ip;
            }
            
            $nginx_cookie = '';
            if ($policy === 'strict') {
                $nginx_cookie = $session_val;
            }

            $string_to_hash = $expires . $uri . $mode . $nginx_ip . $nginx_cookie . ' ' . $server['secret_key'];
            $md5_raw = md5($string_to_hash, true);
            $token = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($md5_raw));

            return add_query_arg([
                'md5'     => $token,
                'expires' => $expires,
                'type'    => $mode
            ], rtrim($server['base_url'], '/') . $uri);
        }

        // PHP X-Accel-Redirect
        $encoded_file = $this->encrypt_path($clean_path, $server['secret_key']);
        $wp_url = rtrim(home_url(), '/');

        $token = $this->generate_token(
            $expires,
            $encoded_file, 
            $ip,
            $user_id,
            $session_val,
            $server['secret_key'],
            $server['id'] ?? 0,
            $wp_url
        );

        // استخراج نام فایل برای ساخت مسیر مجازی
        $filename = basename($clean_path);
        if (empty($filename)) {
            $filename = 'file';
        }

        // ساخت Base URL همراه با نام فایل به عنوان مسیر مجازی (Fake Path)
        $base_proxy_url = rtrim($server['base_url'], '/') . '/server.php/' . rawurlencode($filename);

        return add_query_arg([
            'dl'     => $token,
            'now'    => time(),
            'expire' => $expires,
            'uid'    => $user_id,
            'salt'   => $server['id'] ?? 0,
            'wp'     => $wp_url, 
            'file'   => $encoded_file, 
            'type'   => $mode,
        ], $base_proxy_url);
    }

    private function encrypt_path(string $path, string $secret_key): string
    {
        $key = hash('sha256', $secret_key, true);
        $iv = openssl_random_pseudo_bytes(16);
        $encrypted = openssl_encrypt($path, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($iv . $encrypted));
    }

    private function get_remote_file_size(array $server, string $file_path, int $user_id, bool $is_vip)
    {
        $parsed_url = parse_url($file_path);
        $original_path = $parsed_url['path'] ?? '/';
        $clean_path = preg_replace('#^/(stream|download|subtitle)/#', '/', $original_path);
        $file_clean = ltrim(urldecode($clean_path), '/');

        $cache_key = 'devora_fs_' . md5(($server['id'] ?? 0) . '_' . $file_clean);
        
        $cached_size = get_transient($cache_key);
        if ($cached_size !== false) {
            return $cached_size;
        }

        $policy = $server['policy'] ?? 'medium';
        $ip_header_setting = $server['ip_header'] ?? 'REMOTE_ADDR';
        
        // ترفند: برای گرفتن حجم فایل، باید هش با IP سرور وردپرس ساخته شود نه کاربر.
        // ابتدا IP کاربر واقعی را در متغیر موقت ذخیره می‌کنیم
        $original_remote_addr = $_SERVER['REMOTE_ADDR'] ?? '';
        
        // گرفتن IP سرور وردپرس (جهت تطابق با چیزی که Nginx می‌بیند)
        // در صورت وجود پروکسی یا NAT از IP محلی سرور استفاده می‌شود
        $wp_server_ip = $_SERVER['SERVER_ADDR'] ?? '127.0.0.1';
        
        // اگر سیاست روی آی‌پی حساس است، IP کلاینت را موقتاً به IP سرور وردپرس تغییر می‌دهیم 
        // تا متد build_final_secure_url هش را بر اساس IP خود وردپرس بسازد
        if ($policy === 'medium' || $policy === 'strict') {
            $_SERVER['REMOTE_ADDR'] = $wp_server_ip;
            if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) $_SERVER['HTTP_X_FORWARDED_FOR'] = $wp_server_ip;
            if (isset($_SERVER['HTTP_CF_CONNECTING_IP'])) $_SERVER['HTTP_CF_CONNECTING_IP'] = $wp_server_ip;
        }

        // تولید لینک امن (این بار هش با IP سرور وردپرس تولید می‌شود)
        $request_url = $this->build_final_secure_url($server, $file_path, 'download', $user_id, $is_vip);

        // برگرداندن متغیرهای سرور به حالت اصلی
        if ($policy === 'medium' || $policy === 'strict') {
            $_SERVER['REMOTE_ADDR'] = $original_remote_addr;
        }

        $headers = [];
        $cookies = [];
        
        if ($policy === 'medium' || $policy === 'strict') {
            // رفع باگ فرمت نام هدرها در PHP
            $header_key = 'X-Forwarded-For';
            if ($ip_header_setting === 'HTTP_X_FORWARDED_FOR') {
                $header_key = 'X-Forwarded-For';
            } elseif ($ip_header_setting === 'HTTP_CF_CONNECTING_IP') {
                $header_key = 'CF-Connecting-IP';
            }
            
            // ارسال IP وردپرس به عنوان هدر (جهت اطمینان برای سرورهایی که با کلودفلر/پروکسی کار می‌کنند)
            $headers[$header_key] = $wp_server_ip;
        }
        
        if ($policy === 'strict') {
            $cookie_name = $server['strict_cookie'] ?? 'devora_session';
            $session_val = $_COOKIE[$cookie_name] ?? '';
            $cookies[] = new WP_Http_Cookie(['name' => $cookie_name, 'value' => $session_val]);
        }

        $response = wp_remote_head($request_url, [
            'timeout'     => 15,
            'sslverify'   => false,
            'headers'     => $headers,
            'cookies'     => $cookies
        ]);

        $size = 0;
        if (!is_wp_error($response)) {
            $status = wp_remote_retrieve_response_code($response);
            if (in_array($status, [200, 206, 301, 302])) {
                $content_length = wp_remote_retrieve_header($response, 'content-length');
                if (is_array($content_length)) {
                    $content_length = end($content_length);
                }
                if ($content_length) {
                    $size = (float) $content_length;
                }
            }
        }

        if ($size > 0) {
            set_transient($cache_key, $size, 7 * DAY_IN_SECONDS);
        }

        return $size;
    }

    public function ensure_strict_session_cookie()
    {
        if (!is_user_logged_in()) {
            return;
        }

        $servers = Devora_Server_Manager::get_active_servers();

        foreach ($servers as $server) {
            if (($server['policy'] ?? '') !== 'strict') {
                continue;
            }

            $cookie_name = $server['strict_cookie'] ?? 'devora_session';

            if (!empty($_COOKIE[$cookie_name])) {
                continue;
            }

            $session_val = wp_get_session_token();

            setcookie(
                $cookie_name,
                $session_val,
                [
                    'expires'  => time() + (86400 * 30),
                    'path'     => '/',
                    'domain'   => '', 
                    'secure'   => true, 
                    'httponly' => true,
                    'samesite' => 'None', 
                ]
            );
            $_COOKIE[$cookie_name] = $session_val;
        }
    }

    private function generate_token(
        int $expires,
        string $file,
        string $ip,
        int $user_id,
        string $session_val,
        string $secret_key,
        int $server_id = 0,
        string $wp_url = ''
    ): string {
        $string_to_hash = $expires . $file . $ip . $user_id . $session_val . $server_id . $wp_url . ' ' . $secret_key;
        $md5_raw = md5($string_to_hash, true);
        return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($md5_raw));
    }

    private function get_client_ip(string $header = 'REMOTE_ADDR'): string
    {
        if (!empty($_SERVER[$header])) {
            $ip = trim(explode(',', $_SERVER[$header])[0]);
            return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
        }

        return $_SERVER['REMOTE_ADDR'] ?? '';
    }
}
