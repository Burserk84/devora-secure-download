<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * یکپارچه‌سازی افزونه با قالب edris-theme:
 *   ۱. تشخیص نوع مرجع دانلود (file_id API / لینک مستقیم / دامنه خارجی)
 *   ۲. پچ خودکار functions.php قالب تا لینک‌های دانلود از فیلتر افزونه عبور کنند
 *   ۳. گیت سهمیه و کسر خودکار برای دانلودهای API (MediaBridge)
 */
class Devora_Theme_Integration
{
    /** تنها قالب‌هایی که اجازه پچ خودکار دارند */
    private const ALLOWED_THEMES = ['edris-theme', 'edris-theme-clean'];

    /** نشانگر بلوک تزریق‌شده در functions.php قالب */
    private const MARKER_OPEN  = '/* [devora-lock] */';
    private const MARKER_CLOSE = '/* [/devora-lock] */';

    public function __construct()
    {
        if (!self::theme_supported()) {
            return;
        }

        if (self::auto_quota_enabled()) {
            // اولویت ۱: پیش از هندلر MediaBridge (اولویت پیش‌فرض ۱۰) اجرا می‌شود.
            add_action('wp_ajax_api_bridge_bot_generate_link', [$this, 'gate_api_download'], 1);
            add_action('wp_ajax_api_bridge_bot_generate_window', [$this, 'gate_api_download'], 1);

            // فقط پس از تولید موفق لینک، سهمیه کسر می‌شود.
            add_action('api_bridge_after_link_generate', [$this, 'deduct_api_download'], 10, 5);
        }
    }

    /* ------------------------------------------------------------------ */
    /* تشخیص نوع لینک                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * @return string 'api' | 'direct' | 'external' | 'invalid'
     */
    public static function detect_link_type($ref): string
    {
        $ref  = is_string($ref) ? trim($ref) : '';
        $type = 'invalid';

        if ($ref !== '') {
            if (preg_match('/^[a-z0-9]{16,64}$/', $ref) || stripos($ref, 'javascript:') === 0) {
                $type = 'api'; // شناسه فایل ربات / دکمه API
            } elseif (preg_match('#^https?://#i', $ref)) {
                $type = Devora_Server_Manager::get_server_by_url($ref) ? 'direct' : 'external';
            }
        }

        return (string) apply_filters('devora_sd_link_type', $type, $ref);
    }

    /* ------------------------------------------------------------------ */
    /* وضعیت قالب                                                          */
    /* ------------------------------------------------------------------ */

    public static function current_theme(): string
    {
        return (string) get_template();
    }

    public static function theme_supported(): bool
    {
        return in_array(self::current_theme(), self::ALLOWED_THEMES, true);
    }

    public static function theme_lock_enabled(): bool
    {
        return get_option('devora_sd_theme_lock', '0') === '1';
    }

    public static function auto_quota_enabled(): bool
    {
        return get_option('devora_sd_auto_quota', '0') === '1';
    }

    public static function theme_file(): string
    {
        return trailingslashit(get_template_directory()) . 'functions.php';
    }

    public static function is_patched(): bool
    {
        if (!self::theme_supported()) {
            return false;
        }
        $file = self::theme_file();
        if (!is_readable($file)) {
            return false;
        }

        return strpos((string) file_get_contents($file), self::MARKER_OPEN) !== false;
    }

    /**
     * تزریق یک بلوک کوتاه در moviedb_render_dl_link_attrs().
     * idempotent: اجرای دوباره چیزی را دوباره تزریق نمی‌کند.
     */
    public static function patch_theme()
    {
        if (!self::theme_supported()) {
            return new WP_Error('devora_theme_unsupported', 'قالب فعلی در لیست قالب‌های پشتیبانی‌شده نیست.');
        }

        $file = self::theme_file();
        if (!is_readable($file) || !is_writable($file)) {
            return new WP_Error('devora_theme_io', 'functions.php قالب قابل خواندن/نوشتن نیست.');
        }

        $src = (string) file_get_contents($file);
        if (strpos($src, self::MARKER_OPEN) !== false) {
            return true; // از قبل پچ شده
        }

        $anchor = "\$href = \$norm['href'];";
        if (substr_count($src, $anchor) !== 1) {
            return new WP_Error('devora_theme_anchor', 'نقطه اتصال در قالب پیدا نشد (نسخه قالب تغییر کرده است).');
        }

        $block = "\n            " . self::MARKER_OPEN
            . "\n            // هش خودکار لینک دانلود — افزونه Devora Secure Download. دست نزنید."
            . "\n            if (\$kind === 'download' && \$href !== '' && preg_match('#^https?://#i', \$href)) {"
            . "\n                \$href = apply_filters('wcpl_download_url', \$href, 'download');"
            . "\n            }"
            . "\n            " . self::MARKER_CLOSE;

        // نسخه پشتیبان دست‌نخورده (فقط بار اول؛ پچ‌های بعدی آن را بازنویسی نمی‌کنند)
        $backup = $file . '.devora-bak';
        if (!file_exists($backup)) {
            copy($file, $backup);
        }

        $out = str_replace($anchor, $anchor . $block, $src);
        if (file_put_contents($file, $out) === false) {
            return new WP_Error('devora_theme_write', 'نوشتن functions.php ناموفق بود.');
        }

        return true;
    }

    /** حذف بلوک تزریق‌شده (بدون بازگردانی کل فایل، تا آپدیت‌های قالب حفظ شوند) */
    public static function revert_theme()
    {
        if (!self::theme_supported()) {
            return new WP_Error('devora_theme_unsupported', 'قالب فعلی در لیست قالب‌های پشتیبانی‌شده نیست.');
        }

        $file = self::theme_file();
        if (!is_readable($file) || !is_writable($file)) {
            return new WP_Error('devora_theme_io', 'functions.php قالب قابل خواندن/نوشتن نیست.');
        }

        $src = (string) file_get_contents($file);
        if (strpos($src, self::MARKER_OPEN) === false) {
            return true; // چیزی برای حذف نیست
        }

        $out = preg_replace(
            '/\n *' . preg_quote(self::MARKER_OPEN, '/') . '.*?' . preg_quote(self::MARKER_CLOSE, '/') . '/s',
            '',
            $src
        );

        if ($out === null || file_put_contents($file, $out) === false) {
            return new WP_Error('devora_theme_write', 'نوشتن functions.php ناموفق بود.');
        }

        return true;
    }

    /* ------------------------------------------------------------------ */
    /* سهمیه دانلودهای API                                                 */
    /* ------------------------------------------------------------------ */

    /** پیش‌دروازه: قبل از اینکه MediaBridge لینک را بسازد، سهمیه بررسی می‌شود */
    public function gate_api_download()
    {
        if (!is_user_logged_in()) {
            return; // خود MediaBridge پاسخ 401 می‌دهد
        }

        $manager = new Devora_User_Quota_Manager();
        $check   = $manager->check_quota(get_current_user_id());

        if (empty($check['allowed'])) {
            wp_send_json_error([
                'code'    => 'devora_quota',
                'message' => 'سهمیه دانلود شما به پایان رسیده است.',
                'reason'  => $check['reason'] ?? '',
            ], 403);
        }
    }

    /** کسر سهمیه + ثبت آمار فقط بعد از تولید موفق لینک */
    public function deduct_api_download($user_id, $post_id, $file_id, $download_link, $link_data = [])
    {
        $user_id = (int) $user_id;
        if ($user_id <= 0) {
            return;
        }

        $manager = new Devora_User_Quota_Manager();
        $manager->increase_usage($user_id, 1);

        $stats = new Devora_Stats_Manager();
        $stats->log_download(0, (string) $file_id, 0, 'success', 'api');
    }
}

/**
 * تشخیص نوع لینک برای استفاده در قالب/سایر افزونه‌ها.
 *
 * @param mixed $ref آدرس کامل یا file_id
 * @return string api | direct | external | invalid
 */
function devora_sd_detect_link_type($ref): string
{
    return Devora_Theme_Integration::detect_link_type($ref);
}
