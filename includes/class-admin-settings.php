<?php

if (!defined('ABSPATH')) {
    exit;
}

class Devora_Admin_Settings
{
    private const VALID_POLICIES = ['low', 'medium', 'strict'];
    private const VALID_IP_HEADERS = ['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_CF_CONNECTING_IP'];

    public function __construct()
    {
        // اولویت 20 برای اینکه بعد از ساخت منوی اصلی توسط داشبورد اجرا شود
        add_action('admin_menu', [$this, 'add_admin_menu'], 20);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_styles']);
    }

    public function add_admin_menu()
    {
        add_submenu_page(
            'devora-secure-download',
            'تنظیمات',
            'تنظیمات',
            'manage_options',
            'devora-settings',
            [$this, 'settings_page_html']
        );
    }

    public function enqueue_admin_styles($hook)
    {
        if (!isset($_GET['page']) || $_GET['page'] !== 'devora-settings') {
            return;
        }

        wp_enqueue_style(
            'devora-admin-style',
            DEVORA_SD_URL . 'assets/css/admin-style.css',
            [],
            DEVORA_SD_VERSION
        );
    }

    public function settings_page_html()
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (isset($_POST['devora_quota_nonce']) && wp_verify_nonce($_POST['devora_quota_nonce'], 'devora_save_quota')) {
            // دریافت و ذخیره مقادیر کاربران ویژه
            update_option('devora_default_daily_limit', isset($_POST['devora_default_daily_count']) ? intval($_POST['devora_default_daily_count']) : 10);
            update_option('devora_default_monthly_limit', isset($_POST['devora_default_monthly_count']) ? intval($_POST['devora_default_monthly_count']) : -1);
            update_option('devora_default_monthly_traffic', isset($_POST['devora_default_monthly_traffic']) ? intval($_POST['devora_default_monthly_traffic']) : 100);

            // دریافت و ذخیره مقادیر کاربران عادی
            update_option('devora_free_daily_limit', isset($_POST['devora_free_daily_count']) ? intval($_POST['devora_free_daily_count']) : 3);
            update_option('devora_free_monthly_limit', isset($_POST['devora_free_monthly_count']) ? intval($_POST['devora_free_monthly_count']) : -1);
            update_option('devora_free_monthly_traffic', isset($_POST['devora_free_monthly_traffic']) ? intval($_POST['devora_free_monthly_traffic']) : 30);

            update_option('devora_sd_quota_check_callback', sanitize_text_field($_POST['devora_sd_quota_check_callback'] ?? ''));
            update_option('devora_sd_quota_deduct_callback', sanitize_text_field($_POST['devora_sd_quota_deduct_callback'] ?? ''));
            update_option('devora_log_retention_days', absint($_POST['devora_log_retention_days'] ?? 90));

            echo '<div class="notice notice-success is-dismissible"><p>تنظیمات ذخیره شد.</p></div>';
        }

        // ذخیره تنظیمات عمومی
        if (isset($_POST['devora_settings_nonce']) && wp_verify_nonce($_POST['devora_settings_nonce'], 'devora_save_settings')) {
            $membership_callback = sanitize_text_field($_POST['devora_sd_membership_callback'] ?? '');
            $expiration_callback = sanitize_text_field($_POST['devora_sd_expiration_callback'] ?? '');

            $has_error = false;

            // اعتبارسنجی توابع
            if ($membership_callback !== '' && !preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(::[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)?$/', $membership_callback)) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('نام تابع بررسی اشتراک نامعتبر است.', 'devora-secure-download') . '</p></div>';
                $has_error = true;
            }

            if ($expiration_callback !== '' && !preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(::[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)?$/', $expiration_callback)) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('نام تابع بررسی زمان اشتراک نامعتبر است.', 'devora-secure-download') . '</p></div>';
                $has_error = true;
            }

            if (!$has_error) {
                update_option('devora_sd_membership_callback', $membership_callback);
                update_option('devora_sd_expiration_callback', $expiration_callback);
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('تنظیمات ذخیره شد.', 'devora-secure-download') . '</p></div>';
            }
        }

        // ذخیره تنظیمات یکپارچه‌سازی قالب
        if (isset($_POST['devora_theme_nonce']) && wp_verify_nonce($_POST['devora_theme_nonce'], 'devora_save_theme')) {
            $want_lock  = !empty($_POST['devora_sd_theme_lock']);
            $want_quota = !empty($_POST['devora_sd_auto_quota']);

            if ($want_lock) {
                $result = Devora_Theme_Integration::patch_theme();
                if (is_wp_error($result)) {
                    $want_lock = false; // فعال نمی‌شود اگر پچ شکست بخورد
                    echo '<div class="notice notice-error"><p>' . esc_html($result->get_error_message()) . '</p></div>';
                }
            } else {
                Devora_Theme_Integration::revert_theme();
            }

            update_option('devora_sd_theme_lock', $want_lock ? '1' : '0');
            update_option('devora_sd_auto_quota', $want_quota ? '1' : '0');

            echo '<div class="notice notice-success is-dismissible"><p>تنظیمات یکپارچه‌سازی ذخیره شد.</p></div>';
        }

        $membership_callback = get_option('devora_sd_membership_callback', '');
        $expiration_callback = get_option('devora_sd_expiration_callback', '');
        $servers = Devora_Server_Manager::get_all_servers();
        $server_count = count($servers);
        $active_count = count(array_filter($servers, function ($s) { return !empty($s['is_active']); }));

        $quota_check_cb = get_option('devora_sd_quota_check_callback', '');
        $quota_deduct_cb = get_option('devora_sd_quota_deduct_callback', '');

        // خواندن مقادیر کاربران ویژه
        $daily_count = get_option('devora_default_daily_limit', 10);
        $monthly_count = get_option('devora_default_monthly_limit', -1);
        $monthly_traffic_gb = get_option('devora_default_monthly_traffic', 100);

        // خواندن مقادیر کاربران عادی
        $free_daily_count = get_option('devora_free_daily_limit', 3);
        $free_monthly_count = get_option('devora_free_monthly_limit', -1);
        $free_monthly_traffic_gb = get_option('devora_free_monthly_traffic', 30);

        ?>
        <div class="wrap">
            <h1><?php esc_html_e('تنظیمات Devora Secure Download Manager', 'devora-secure-download'); ?></h1>

            <div class="devora-tabs-container">
                <ul class="devora-tabs-menu">
                    <li><a href="#devora-tab-settings" class="devora-tab-link active"><?php esc_html_e('تنظیمات عمومی', 'devora-secure-download'); ?></a></li>
                    <li><a href="#devora-tab-theme" class="devora-tab-link"><?php esc_html_e('راهنمای راه‌اندازی و قالب', 'devora-secure-download'); ?></a></li>
                    <li><a href="#devora-tab-quota" class="devora-tab-link"><?php esc_html_e('مدیریت سهمیه', 'devora-secure-download'); ?></a></li>
                    <li><a href="#devora-tab-integration" class="devora-tab-link"><?php esc_html_e('یکپارچه‌سازی قالب', 'devora-secure-download'); ?></a></li>
                </ul>

                <div class="devora-tabs-content">

                    <!-- تب ۱: تنظیمات عمومی -->
                    <div id="devora-tab-settings" class="devora-tab-panel active">
                        <h2><?php esc_html_e('تنظیمات عمومی', 'devora-secure-download'); ?></h2>

                        <!-- خلاصه وضعیت سرورها -->
                        <div class="devora-info-box">
                            <span class="dashicons dashicons-cloud"></span>
                            <strong><?php esc_html_e('وضعیت سرورها:', 'devora-secure-download'); ?></strong>
                            <?php
                            printf(
                                esc_html__('%1$d سرور تعریف‌شده — %2$d فعال', 'devora-secure-download'),
                                $server_count,
                                $active_count
                            );
                            ?>
                            &nbsp;|&nbsp;
                            <a href="<?php echo esc_url(admin_url('admin.php?page=devora-servers')); ?>"><?php esc_html_e('مدیریت سرورها', 'devora-secure-download'); ?></a>
                        </div>

                        <?php if ($server_count === 0): ?>
                        <div class="devora-warning-box">
                            <span class="dashicons dashicons-warning"></span>
                            <strong><?php esc_html_e('هیچ سروری تعریف نشده است.', 'devora-secure-download'); ?></strong>
                            <?php esc_html_e('برای شروع کار، ابتدا یک سرور در بخش "سرورها" اضافه کنید.', 'devora-secure-download'); ?>
                        </div>
                        <?php endif; ?>

                        <form method="post" action="">
                            <?php wp_nonce_field('devora_save_settings', 'devora_settings_nonce'); ?>
                            <table class="form-table">
                                <tr>
                                    <th scope="row"><label for="devora_sd_membership_callback"><?php esc_html_e('تابع بررسی اشتراک', 'devora-secure-download'); ?></label></th>
                                    <td>
                                        <input type="text" name="devora_sd_membership_callback" id="devora_sd_membership_callback"
                                               value="<?php echo esc_attr($membership_callback); ?>"
                                               class="regular-text" placeholder="my_custom_membership_check">
                                        <p class="description">
                                            <?php esc_html_e('نام تابعی که اعتبار اشتراک کاربر را بررسی می‌کند. اگر خالی باشد، همه کاربران لاگین‌شده دسترسی دارند.', 'devora-secure-download'); ?><br>
                                            <?php esc_html_e('تابع باید user_id بگیرد و true/false برگرداند:', 'devora-secure-download'); ?>
                                            <code>function my_check($user_id) { return true; }</code>
                                        </p>
                                        <?php if (!empty($membership_callback)): ?>
                                            <?php if (is_callable($membership_callback)): ?>
                                                <p style="color:#00a32a;"><span class="dashicons dashicons-yes-alt" style="vertical-align:middle;"></span> <?php esc_html_e('تابع شناسایی شد و قابل فراخوانی است.', 'devora-secure-download'); ?></p>
                                            <?php else: ?>
                                                <p style="color:#d63638;"><span class="dashicons dashicons-dismiss" style="vertical-align:middle;"></span> <?php esc_html_e('تابع یافت نشد یا قابل فراخوانی نیست. مطمئن شوید در functions.php یا پلاگین مربوطه تعریف شده.', 'devora-secure-download'); ?></p>
                                            <?php endif; ?>
                                        <?php endif; ?>

                                        <div class="devora-info-box" style="margin-top:10px;">
                                            <span class="dashicons dashicons-info"></span>
                                            <?php esc_html_e('این تابع فقط برای سرورهای "اشتراکی" استفاده می‌شود. سرورهای "رایگان" فقط لاگین بودن کاربر را بررسی می‌کنند.', 'devora-secure-download'); ?>
                                        </div>
                                    </td>
                                </tr>

                                <tr>
                                    <th scope="row"><label for="devora_sd_expiration_callback"><?php esc_html_e('تابع بررسی زمان اشتراک', 'devora-secure-download'); ?></label></th>
                                    <td>
                                        <input type="text" name="devora_sd_expiration_callback" id="devora_sd_expiration_callback"
                                               value="<?php echo esc_attr($expiration_callback); ?>"
                                               class="regular-text" placeholder="my_get_subscription_remaining_time">
                                        <p class="description">
                                            <?php esc_html_e('نام تابعی که زمان باقی‌مانده اشتراک را به ثانیه برمی‌گرداند. اگر خالی باشد، فقط از زمان تنظیم‌شده در سرور استفاده می‌شود.', 'devora-secure-download'); ?><br>
                                            <?php esc_html_e('تابع باید user_id بگیرد و تعداد ثانیه باقی‌مانده را برگرداند (عدد صحیح):', 'devora-secure-download'); ?>
                                            <code>function my_time($user_id) { return 86400; }</code>
                                        </p>
                                        <?php if (!empty($expiration_callback)): ?>
                                            <?php if (is_callable($expiration_callback)): ?>
                                                <p style="color:#00a32a;"><span class="dashicons dashicons-yes-alt" style="vertical-align:middle;"></span> <?php esc_html_e('تابع شناسایی شد و قابل فراخوانی است.', 'devora-secure-download'); ?></p>
                                            <?php else: ?>
                                                <p style="color:#d63638;"><span class="dashicons dashicons-dismiss" style="vertical-align:middle;"></span> <?php esc_html_e('تابع یافت نشد یا قابل فراخوانی نیست. مطمئن شوید در functions.php یا پلاگین مربوطه تعریف شده.', 'devora-secure-download'); ?></p>
                                            <?php endif; ?>
                                        <?php endif; ?>

                                        <div class="devora-info-box" style="margin-top:10px;">
                                            <span class="dashicons dashicons-info"></span>
                                            <?php esc_html_e('برای سرورهای اشتراکی، کمترین مقدار بین زمان باقی‌مانده اشتراک و زمان تنظیم‌شده در policy link انتخاب می‌شود.', 'devora-secure-download'); ?>
                                        </div>
                                    </td>
                                </tr>
                            </table>
                            <?php submit_button(__('ذخیره تنظیمات', 'devora-secure-download')); ?>
                        </form>
                    </div>

                    <!-- تب ۲: راهنمای راه‌اندازی و قالب -->
                    <div id="devora-tab-theme" class="devora-tab-panel">
                        <h2><?php esc_html_e('راهنمای یکپارچه‌سازی و استفاده', 'devora-secure-download'); ?></h2>

                        <div class="devora-info-box" style="margin-bottom: 20px;">
                            <span class="dashicons dashicons-admin-network"></span>
                            <strong><?php esc_html_e('قدم صفر: راه‌اندازی سرور دانلود', 'devora-secure-download'); ?></strong>
                            <p><?php esc_html_e('پس از ایجاد سرور در تب "مدیریت سرورها"، روی دکمه "دانلود فایل پراکسی" کلیک کنید. فایل server.php دریافت شده را دقیقاً در روت (پوشه اصلی public_html) سرور دانلود خود آپلود کنید. این فایل مسئولیت اعتبارسنجی، امنیت و ارسال فایل‌ها را بر عهده دارد.', 'devora-secure-download'); ?></p>
                        </div>

                        <h3><?php esc_html_e('پیکربندی Nginx برای محافظت از فایل‌ها (X-Accel-Redirect)', 'devora-secure-download'); ?></h3>
                        <p><?php esc_html_e('برای اینکه فایل‌ها فقط از طریق لینک‌های امن تولید شده قابل دسترس باشند و جلوی دسترسی مستقیم گرفته شود، باید سرور دانلود (Nginx) را پیکربندی کنید. این کار با استفاده از قابلیت X-Accel-Redirect انجام می‌شود. بلاک زیر را در فایل کانفیگ Nginx سرور دانلود خود قرار دهید. این بلاک باید داخل بلاک `server` مربوط به سایت دانلود شما باشد:', 'devora-secure-download'); ?></p>
<pre class="devora-code-box">
# این بلاک وظیفه پخش یا دانلود فایل را پس از تایید server.php دارد
location / {
    # دستور internal بسیار مهم است!
    # مانع از این می‌شود که کسی با زدن آدرس مستقیم فایل آن را دانلود کند.
    # فایل‌ها فقط در صورتی سرو می‌شوند که PHP هدر X-Accel-Redirect را ارسال کند.
    internal;

    # تنظیمات بهینه‌سازی استریم برای ویدیوها
    mp4;
    mp4_buffer_size 5m;
    mp4_max_buffer_size 10m;

    # تنظیمات کش و هدرها برای جلوگیری از کش شدن لینک‌های موقت
    add_header Cache-Control "no-cache, no-store, must-revalidate";
    add_header X-Content-Type-Options "nosniff";
    add_header X-Robots-Tag "noindex, nofollow";

    # توجه: هدر Content-Disposition (دانلود یا استریم) مستقیماً توسط server.php
    # ارسال می‌شود و دیگر نیازی به ست کردن آن در اینجا نیست.
}
</pre>
                        <p><?php esc_html_e('نکته مهم: `location /` به این معناست که کل فایل‌های روی سرور دانلود توسط این قانون محافظت می‌شوند. اگر می‌خواهید فقط یک پوشه خاص (مثلاً /files/) محافظت شود، می‌توانید آن را به `location /files/` تغییر دهید. در این صورت، هدر X-Accel-Redirect ارسالی از PHP نیز باید شامل این مسیر باشد.', 'devora-secure-download'); ?></p>
                        <hr>

                        <h3><?php esc_html_e('۱. تولید لینک امن در قالب', 'devora-secure-download'); ?></h3>

                        <h4><?php esc_html_e('حالت ۱: دانلود ساده', 'devora-secure-download'); ?></h4>
<pre class="devora-code-box">$download_url = 'https://cdn.example.com/movies/film.mkv';
$secure_url = apply_filters('wcpl_download_url', $download_url, 'download');

echo '&lt;a href="' . esc_url($secure_url) . '"&gt;<?php esc_html_e('دانلود فایل', 'devora-secure-download'); ?>&lt;/a&gt;';</pre>

                        <h4><?php esc_html_e('حالت ۲: استریم ویدیو', 'devora-secure-download'); ?></h4>
<pre class="devora-code-box">$video_url = 'https://cdn.example.com/movies/film.mp4';
$stream_url = apply_filters('wcpl_download_url', $video_url, 'stream');

echo '&lt;video controls&gt;';
echo '  &lt;source src="' . esc_url($stream_url) . '" type="video/mp4"&gt;';
echo '&lt;/video&gt;';</pre>

                        <h4><?php esc_html_e('حالت ۳: هر دو (دانلود + استریم)', 'devora-secure-download'); ?></h4>
<pre class="devora-code-box">$file_url = 'https://cdn.example.com/movies/film.mp4';

$stream_url = apply_filters('wcpl_download_url', $file_url, 'stream');
$download_url = apply_filters('wcpl_download_url', $file_url, 'download');

echo '&lt;video controls src="' . esc_url($stream_url) . '"&gt;&lt;/video&gt;';
echo '&lt;a href="' . esc_url($download_url) . '"&gt;<?php esc_html_e('دانلود', 'devora-secure-download'); ?>&lt;/a&gt;';</pre>

                        <h4><?php esc_html_e('حالت ۴: جایگزینی در کدهای قدیمی', 'devora-secure-download'); ?></h4>
                        <p><?php esc_html_e('اگر کد قالب شما به این شکل است:', 'devora-secure-download'); ?></p>
<pre class="devora-code-box">&lt;a href="&lt;?php echo $item['dl_link']; ?&gt;" target="_blank" class="btn dllink"&gt;</pre>

                        <p><?php esc_html_e('آن را به این شکل تغییر دهید: (برای پخش آنلاین از stream استفاده کنید)', 'devora-secure-download'); ?></p>
<pre class="devora-code-box">&lt;a href="&lt;?php echo esc_url(apply_filters('wcpl_download_url', $item['dl_link'], 'download')); ?&gt;" target="_blank" class="btn dllink"&gt;</pre>

                        <h4><?php esc_html_e('حالت ۵: لینک زیرنویس (Subtitle) - بسیار مهم', 'devora-secure-download'); ?></h4>
                        <div class="notice notice-warning inline">
                            <p><strong><?php esc_html_e('نکته:', 'devora-secure-download'); ?></strong> <?php esc_html_e('برای زیرنویس‌ها (فایل‌های .vtt و .srt) حتماً باید از تابع', 'devora-secure-download'); ?> <code>esc_url_raw()</code> <?php esc_html_e('به جای esc_url استفاده کنید. در غیر این صورت کاراکترهای & به کدهای HTML تبدیل شده و باعث از کار افتادن ریدایرکت‌ها و CORS در مرورگر برای زیرنویس می‌شود.', 'devora-secure-download'); ?></p>
                        </div>
<p>کد قدیمی:</p>
<pre class="devora-code-box">
&lt;track label="فارسی" kind="captions" type="text/vtt" srclang="fa"
data-src="&lt;?php echo $item['fasub_link']; ?&gt;"&gt;
</pre>

<p>کد صحیح:</p>
<pre class="devora-code-box">
&lt;track label="فارسی" kind="captions" type="text/vtt" srclang="fa"
data-src="&lt;?php echo esc_url_raw(apply_filters('wcpl_download_url', $item['fasub_link'], 'subtitle')); ?&gt;"&gt;
</pre>
                        <hr>

                        <h3><?php esc_html_e('۲. تنظیم تابع بررسی اشتراک', 'devora-secure-download'); ?></h3>

                        <h4><?php esc_html_e('حالت ۱: تابع ساده', 'devora-secure-download'); ?></h4>
<pre class="devora-code-box">function my_membership_check($user_id) {
    $user = get_userdata($user_id);
    if (in_array('premium_member', $user->roles)) {
        return true;
    }

    $subscription_end = get_user_meta($user_id, 'subscription_expires', true);
    if ($subscription_end && strtotime($subscription_end) > time()) {
        return true;
    }

    return false;
}</pre>

                        <h4><?php esc_html_e('حالت ۲: Wrapper برای افزونه‌های VIP', 'devora-secure-download'); ?></h4>
<pre class="devora-code-box">function devora_membership_wrapper($user_id) {
    if (!$user_id) {
        return false;
    }
    return yascode_vip::is_user_vip($user_id);
}</pre>

                        <hr>

                        <h3><?php esc_html_e('۳. تنظیم تابع بررسی زمان اشتراک', 'devora-secure-download'); ?></h3>

                        <h4><?php esc_html_e('مثال ۱: محاسبه از تاریخ انقضا', 'devora-secure-download'); ?></h4>
<pre class="devora-code-box">function my_get_subscription_remaining_time($user_id) {
    $user_vip = yascode_vip::get_user_vip_status($user_id);
    
    if (empty($user_vip['expire'])) {
        return PHP_INT_MAX; // نامحدود
    }
    
    $expire_timestamp = strtotime($user_vip['expire']);
    $remaining = $expire_timestamp - time();
    
    return max(0, $remaining);
}</pre>

                        <hr>

                        <h3><?php esc_html_e('۴. تنظیم کوکی برای سیاست Strict (در صورت استفاده)', 'devora-secure-download'); ?></h3>
                        <p><?php esc_html_e('در سیستم جدید، بررسی کوکی توسط server.php انجام می‌شود. اگر سرور دانلود روی دامنه کاملاً مجزایی قرار دارد و از سیاست Strict استفاده می‌کنید، باید کوکی را با SameSite=None تنظیم کنید تا مرورگر اجازه ارسال آن را بدهد:', 'devora-secure-download'); ?></p>

                        <div class="notice notice-warning inline">
                            <p><strong><?php esc_html_e('پیش‌نیاز:', 'devora-secure-download'); ?></strong> <?php esc_html_e('هر دو سایت (وردپرس و سرور دانلود) باید گواهینامه SSL فعال (HTTPS) داشته باشند.', 'devora-secure-download'); ?></p>
                        </div>

<pre class="devora-code-box">// در functions.php قالب وردپرس شما
add_action('init', function() {
    if (is_user_logged_in() && !isset($_COOKIE['devora_session'])) {
        $session_id = wp_get_session_token();
        setcookie('devora_session', $session_id, [
            'expires'  => time() + DAY_IN_SECONDS,
            'path'     => '/',
            'domain'   => '',
            'secure'   => true,
            'httponly' => true,
            'samesite' => 'None', // ضروری برای دامنه‌های مجزا
        ]);
    }
});</pre>

                        <p><?php esc_html_e('توجه: اگر سرور دانلود روی Subdomain همان سایت است (مثل dl.site.com و سایت اصلی site.com)، استفاده از مقادیر پیش‌فرض یا SameSite=Lax امن‌تر و کافی است.', 'devora-secure-download'); ?></p>
                    </div>

                    <!-- تب ۳: مدیریت سهمیه -->
                    <div id="devora-tab-quota" class="devora-tab-panel">
                        <h2><?php esc_html_e('مدیریت سهمیه کاربران', 'devora-secure-download'); ?></h2>

                        <form method="post">
                            <?php wp_nonce_field('devora_save_quota', 'devora_quota_nonce'); ?>

                            <table class="form-table">
                                <tr>
                                    <th colspan="2"><h3>تنظیمات یکپارچه‌سازی با قالب (اختیاری)</h3></th>
                                </tr>
                                <tr>
                                    <th><label for="devora_sd_quota_check_callback">تابع بررسی سهمیه (فقط نمایش)</label></th>
                                    <td>
                                        <input type="text" name="devora_sd_quota_check_callback" id="devora_sd_quota_check_callback" value="<?php echo esc_attr($quota_check_cb); ?>" class="regular-text" placeholder="my_theme_can_download">
                                        <p class="description">تابعی که مشخص می‌کند کاربر مجاز به دانلود هست یا خیر.</p>
                                    </td>
                                </tr>
                                <tr>
                                    <th><label for="devora_sd_quota_deduct_callback">تابع کسر سهمیه (هنگام دانلود)</label></th>
                                    <td>
                                        <input type="text" name="devora_sd_quota_deduct_callback" id="devora_sd_quota_deduct_callback" value="<?php echo esc_attr($quota_deduct_cb); ?>" class="regular-text" placeholder="my_theme_deduct_quota">
                                        <p class="description">تابعی که در لحظه کلیک و شروع دانلود فراخوانی می‌شود.</p>
                                    </td>
                                </tr>

                                <tr>
                                    <th colspan="2"><h3>سهمیه پیش‌فرض (سیستم داخلی)</h3></th>
                                </tr>
                                
                                <!-- کاربران عادی -->
                                <tr>
                                    <th colspan="2" style="background: #f9f9f9; padding: 10px;"><strong>کاربران عادی (بدون اشتراک - فقط لاگین)</strong></th>
                                </tr>
                                <tr>
                                    <th>تعداد دانلود روزانه</th>
                                    <td>
                                        <input type="number" name="devora_free_daily_count" value="<?php echo esc_attr($free_daily_count); ?>" min="-1">
                                        <p class="description">-1 برای نامحدود، 0 برای غیرفعال، عدد مثبت برای محدودیت</p>
                                    </td>
                                </tr>
                                <tr>
                                    <th>تعداد دانلود ماهانه</th>
                                    <td>
                                        <input type="number" name="devora_free_monthly_count" value="<?php echo esc_attr($free_monthly_count); ?>" min="-1">
                                        <p class="description">-1 برای نامحدود، 0 برای غیرفعال، عدد مثبت برای محدودیت</p>
                                    </td>
                                </tr>
                                <tr>
                                    <th>ترافیک ماهانه (گیگابایت)</th>
                                    <td>
                                        <input type="number" name="devora_free_monthly_traffic" value="<?php echo esc_attr($free_monthly_traffic_gb); ?>" min="-1">
                                        <p class="description">-1 برای نامحدود، عدد مثبت برای محدودیت به گیگابایت</p>
                                    </td>
                                </tr>

                                <!-- کاربران ویژه -->
                                <tr>
                                    <th colspan="2" style="background: #f9f9f9; padding: 10px; margin-top: 20px;"><strong>کاربران ویژه (دارای اشتراک)</strong></th>
                                </tr>
                                <tr>
                                    <th>تعداد دانلود روزانه</th>
                                    <td>
                                        <input type="number" name="devora_default_daily_count" value="<?php echo esc_attr($daily_count); ?>" min="-1">
                                        <p class="description">-1 برای نامحدود، 0 برای غیرفعال، عدد مثبت برای محدودیت</p>
                                    </td>
                                </tr>
                                <tr>
                                    <th>تعداد دانلود ماهانه</th>
                                    <td>
                                        <input type="number" name="devora_default_monthly_count" value="<?php echo esc_attr($monthly_count); ?>" min="-1">
                                        <p class="description">-1 برای نامحدود، 0 برای غیرفعال، عدد مثبت برای محدودیت</p>
                                    </td>
                                </tr>
                                <tr>
                                    <th>ترافیک ماهانه (گیگابایت)</th>
                                    <td>
                                        <input type="number" name="devora_default_monthly_traffic" value="<?php echo esc_attr($monthly_traffic_gb); ?>" min="-1">
                                        <p class="description">-1 برای نامحدود، عدد مثبت برای محدودیت به گیگابایت</p>
                                    </td>
                                </tr>

                                <tr>
                                    <th colspan="2"><h3>تنظیمات سیستم لاگ</h3></th>
                                </tr>

                                <tr>
                                    <th>مدت نگهداری لاگ (روز)</th>
                                    <td>
                                        <input type="number" name="devora_log_retention_days" value="<?php echo esc_attr(get_option('devora_log_retention_days', 90)); ?>">
                                    </td>
                                </tr>

                            </table>

                            <?php submit_button('ذخیره تنظیمات سهمیه'); ?>
                        </form>
                    </div>

                    <!-- تب ۴: یکپارچه‌سازی قالب -->
                    <div id="devora-tab-integration" class="devora-tab-panel">
                        <h2><?php esc_html_e('یکپارچه‌سازی با قالب', 'devora-secure-download'); ?></h2>

                        <?php
                        $current_theme   = Devora_Theme_Integration::current_theme();
                        $theme_ok        = Devora_Theme_Integration::theme_supported();
                        $theme_patched   = Devora_Theme_Integration::is_patched();
                        $theme_writable  = is_writable(Devora_Theme_Integration::theme_file());
                        $theme_lock_on   = Devora_Theme_Integration::theme_lock_enabled();
                        $auto_quota_on   = Devora_Theme_Integration::auto_quota_enabled();
                        $api_bridge_on   = class_exists('ApiBridge_Client');
                        ?>

                        <div class="devora-info-box">
                            <span class="dashicons dashicons-admin-appearance"></span>
                            <strong><?php esc_html_e('قالب فعال:', 'devora-secure-download'); ?></strong>
                            <code><?php echo esc_html($current_theme); ?></code>
                            &nbsp;|&nbsp;
                            <?php if ($theme_ok): ?>
                                <span style="color:#00a32a;"><?php esc_html_e('پشتیبانی‌شده', 'devora-secure-download'); ?></span>
                            <?php else: ?>
                                <span style="color:#d63638;"><?php esc_html_e('پشتیبانی نمی‌شود (فقط edris-theme)', 'devora-secure-download'); ?></span>
                            <?php endif; ?>
                            &nbsp;|&nbsp;
                            <?php esc_html_e('وضعیت پچ:', 'devora-secure-download'); ?>
                            <?php if ($theme_patched): ?>
                                <span style="color:#00a32a;"><?php esc_html_e('اعمال‌شده', 'devora-secure-download'); ?></span>
                            <?php else: ?>
                                <span style="color:#996800;"><?php esc_html_e('اعمال نشده', 'devora-secure-download'); ?></span>
                            <?php endif; ?>
                            &nbsp;|&nbsp;
                            <?php esc_html_e('MediaBridge:', 'devora-secure-download'); ?>
                            <?php echo $api_bridge_on ? '<span style="color:#00a32a;">فعال</span>' : '<span style="color:#d63638;">غیرفعال</span>'; ?>
                        </div>

                        <?php if (!$theme_writable && $theme_ok): ?>
                            <div class="devora-warning-box">
                                <span class="dashicons dashicons-warning"></span>
                                <?php esc_html_e('functions.php قالب قابل نوشتن نیست؛ پچ خودکار ممکن نیست.', 'devora-secure-download'); ?>
                            </div>
                        <?php endif; ?>

                        <form method="post" action="">
                            <?php wp_nonce_field('devora_save_theme', 'devora_theme_nonce'); ?>
                            <table class="form-table">
                                <tr>
                                    <th scope="row"><?php esc_html_e('امنیت هش لینک‌ها', 'devora-secure-download'); ?></th>
                                    <td>
                                        <label>
                                            <input type="checkbox" name="devora_sd_theme_lock" value="1" <?php checked($theme_lock_on); ?>>
                                            <?php esc_html_e('فعال باشد (پچ خودکار قالب)', 'devora-secure-download'); ?>
                                        </label>
                                        <p class="description">
                                            <?php esc_html_e('با فعال‌سازی، دکمه‌های دانلود قالب (لینک مستقیم) به‌صورت خودکار از فیلتر امن این افزونه عبور می‌کنند. دیگر نیازی به تغییر دستی کد قالب نیست. اگر قالب آپدیت شود و پچ پاک شود، به‌طور خودکار دوباره اعمال می‌شود.', 'devora-secure-download'); ?><br>
                                            <?php esc_html_e('نکته: دکمه‌های پخش آنلاین (stream) هش نمی‌شوند تا پخش ویدیو و درخواست‌های Range مختل نشود.', 'devora-secure-download'); ?>
                                        </p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php esc_html_e('سهمیه خودکار', 'devora-secure-download'); ?></th>
                                    <td>
                                        <label>
                                            <input type="checkbox" name="devora_sd_auto_quota" value="1" <?php checked($auto_quota_on); ?>>
                                            <?php esc_html_e('بررسی و کسر سهمیه به‌صورت خودکار', 'devora-secure-download'); ?>
                                        </label>
                                        <p class="description">
                                            <?php esc_html_e('با فعال‌سازی، توابع سفارشی «بررسی سهمیه» و «کسر سهمیه» نادیده گرفته می‌شوند و سیستم داخلی افزونه استفاده می‌شود. برای دانلودهای API (MediaBridge) هم بررسی سهمیه پیش از تولید لینک انجام و پس از موفقیت، سهمیه کسر می‌شود.', 'devora-secure-download'); ?>
                                        </p>
                                    </td>
                                </tr>
                            </table>
                            <?php submit_button(__('ذخیره و اعمال', 'devora-secure-download')); ?>
                        </form>

                        <hr>
                        <h3><?php esc_html_e('تشخیص نوع لینک', 'devora-secure-download'); ?></h3>
                        <form method="post" action="">
                            <input type="text" name="devora_test_link" class="regular-text" dir="ltr"
                                   placeholder="https://dl.example.com/file.mkv یا file_id ربات"
                                   value="<?php echo esc_attr($_POST['devora_test_link'] ?? ''); ?>">
                            <?php submit_button(__('تشخیص بده', 'devora-secure-download'), 'secondary', 'submit', false); ?>
                        </form>
                        <?php
                        $test_link = isset($_POST['devora_test_link']) ? sanitize_text_field(wp_unslash($_POST['devora_test_link'])) : '';
                        if ($test_link !== ''):
                            $type_labels = [
                                'api'      => 'API (شناسه فایل ربات — از MediaBridge دریافت می‌شود)',
                                'direct'   => 'لینک مستقیم روی سرور ثبت‌شده (قابل امن‌سازی و بررسی سهمیه)',
                                'external' => 'لینک خارجی (سرور ثبت نشده — امن‌سازی ممکن نیست)',
                                'invalid'  => 'نامعتبر',
                            ];
                            $test_type = devora_sd_detect_link_type($test_link);
                            ?>
                            <p>
                                <?php esc_html_e('نتیجه:', 'devora-secure-download'); ?>
                                <strong><?php echo esc_html($test_type); ?></strong> —
                                <?php echo esc_html($type_labels[$test_type] ?? ''); ?>
                            </p>
                        <?php endif; ?>
                    </div>

                </div>

            <script>
                document.addEventListener("DOMContentLoaded", function() {
                    const links = document.querySelectorAll('.devora-tab-link');
                    const panels = document.querySelectorAll('.devora-tab-panel');

                    links.forEach(function(link) {
                        link.addEventListener('click', function(e) {
                            e.preventDefault();
                            links.forEach(function(l) { l.classList.remove('active'); });
                            panels.forEach(function(p) { p.classList.remove('active'); });
                            this.classList.add('active');
                            const target = document.getElementById(this.getAttribute('href').substring(1));
                            if (target) {
                                target.classList.add('active');
                            }
                        });
                    });
                });
            </script>

        </div>
        <?php
    }
}
