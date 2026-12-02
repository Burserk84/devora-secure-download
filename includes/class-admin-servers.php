<?php

if (!defined('ABSPATH')) {
    exit;
}

class Devora_Admin_Servers
{
    private const VALID_POLICIES = ['low', 'medium', 'strict'];
    private const VALID_UNITS = ['minutes', 'hours', 'days', 'weeks', 'month'];
    private const VALID_IP_HEADERS = [
        'REMOTE_ADDR',
        'HTTP_X_FORWARDED_FOR',
        'HTTP_CF_CONNECTING_IP',
    ];
    private const VALID_SERVER_TYPES = ['subscription', 'free', 'both'];
    private const VALID_ACCESS_TYPES = ['download', 'stream', 'both'];
    private const VALID_CONNECTION_METHODS = ['remote_php', 'nginx_secure_link'];

    public function __construct()
    {
        add_action('admin_menu', [$this, 'add_menu'], 20);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_server_styles']);
        add_action('admin_post_devora_download_proxy', [$this, 'download_proxy_file']);
    }

    public function download_proxy_file()
    {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.');
        }

        $server_id = absint($_GET['server_id'] ?? 0);
        if (!$server_id) {
            wp_die('Invalid Server ID.');
        }

        $server = Devora_Server_Manager::get_server($server_id);
        if (!$server) {
            wp_die('Server not found.');
        }

        $secret_key  = $server['secret_key'] ?? '';
        $policy      = $server['policy'] ?? 'medium';
        $ip_header   = $server['ip_header'] ?? 'REMOTE_ADDR';
        $cookie_name = $server['strict_cookie'] ?? 'devora_session';
        $access_type = $server['access_type'] ?? 'both';

        if ($policy === 'low') {
            $validation_logic = "\$client_ip = '';\n\$session_val = '';";
        } elseif ($policy === 'medium') {
            $validation_logic = "\$client_ip = \$_SERVER['{$ip_header}'] ?? '';\n\$session_val = '';";
        } else {
            $validation_logic = "\$client_ip = \$_SERVER['{$ip_header}'] ?? '';\n\$session_val = \$_COOKIE['{$cookie_name}'] ?? '';";
        }

        $php_content = <<<PHP
<?php
/**
 * Devora Remote Download Handler
 * قرارگیری در روت سرور دانلود (مثلاً public_html/server.php)
 * تولید شده اختصاصی برای سرور: {$server['name']}
 * وظیفه: فقط اعتبارسنجی هش و آزادسازی فایل برای Nginx
 */

// تنظیمات اختصاصی
\$secret_key   = '{$secret_key}';
\$allowed_type = '{$access_type}'; // 'both', 'download', 'stream'

\$expire     = \$_GET['expire'] ?? 0;
\$user_id    = \$_GET['uid'] ?? '';
\$server_id  = \$_GET['salt'] ?? '';
\$file_param = \$_GET['file'] ?? ''; // رشته رمزنگاری شده (AES-256)
\$hash_token = \$_GET['dl'] ?? '';
\$wp_url     = rtrim(\$_GET['wp'] ?? '', '/');
\$req_type   = \$_GET['type'] ?? 'download';

// بررسی دسترسی سرور
if (\$allowed_type !== 'both' && \$allowed_type !== \$req_type && !(\$allowed_type === 'stream' && \$req_type === 'subtitle')) {
    http_response_code(403);
    exit('This server does not support ' . htmlspecialchars(\$req_type));
}

// تعیین متغیرهای اعتبارسنجی بر اساس سیاست
{$validation_logic}

// 1. اعتبارسنجی اولیه پارامترها
if (empty(\$hash_token) || empty(\$expire) || time() > \$expire || empty(\$file_param) || empty(\$wp_url)) {
    http_response_code(403);
    exit('Link Expired, Invalid, or Missing WP URL');
}

// 2. تولید و بررسی هش
\$hash_string  = \$expire . \$file_param . \$client_ip . \$user_id . \$session_val . \$server_id . \$wp_url . ' ' . \$secret_key;
\$expected_hash = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode(md5(\$hash_string, true)));

if (!hash_equals(\$expected_hash, \$hash_token)) {
    http_response_code(403);
    die("Hash Mismatch");
}

// 3. دیکد و رمزگشایی (AES-256-CBC) مسیر فایل
\$decoded_payload = base64_decode(str_replace(['-', '_'], ['+', '/'], \$file_param));
if (\$decoded_payload === false || strlen(\$decoded_payload) < 16) {
    http_response_code(400);
    die("Invalid file parameter");
}

\$iv = substr(\$decoded_payload, 0, 16);
\$encrypted_data = substr(\$decoded_payload, 16);
\$aes_key = hash('sha256', \$secret_key, true);

\$real_file_path = openssl_decrypt(\$encrypted_data, 'AES-256-CBC', \$aes_key, OPENSSL_RAW_DATA, \$iv);

// بررسی امنیتی برای جلوگیری از Directory Traversal
if (\$real_file_path === false || strpos(\$real_file_path, '..') !== false) {
    http_response_code(400);
    die("Invalid file path or decryption failed");
}

// 4. آزادسازی فایل برای Nginx
\$internal_path = '/' . ltrim(\$real_file_path, '/');
header("X-Accel-Redirect: " . \$internal_path);

if (\$req_type === 'stream' || \$req_type === 'subtitle') {
    header("Content-Disposition: inline; filename=\"" . basename(\$real_file_path) . "\"");
} else  {
    header("Content-Type: application/octet-stream");
    header("Content-Disposition: attachment; filename=\"" . basename(\$real_file_path) . "\"");
}

exit;
PHP;

        header('Content-Description: File Transfer');
        header('Content-Type: text/x-php');
        header('Content-Disposition: attachment; filename="server.php"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . strlen($php_content));
        
        echo $php_content;
        exit;
    }

    public function enqueue_server_styles($hook)
    {
        if (!isset($_GET['page']) || $_GET['page'] !== 'devora-servers') {
            return;
        }

        wp_enqueue_style(
            'devora-server-style',
            DEVORA_SD_URL . 'assets/css/server-style.css', 
            [],
            DEVORA_SD_VERSION
        );
    }

    public function add_menu()
    {
        add_submenu_page(
            'devora-secure-download',
            __('مدیریت سرورها', 'devora-secure-download'),
            __('سرورها', 'devora-secure-download'),
            'manage_options',
            'devora-servers',
            [$this, 'render_page']
        );
    }

    public static function get_server_by_api_key(string $api_key): ?array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'devora_servers';

        $server = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE api_key = %s AND is_active = 1 LIMIT 1",
                $api_key
            ),
            ARRAY_A
        );

        return $server ?: null;
    }

    private function generate_nginx_config($server)
    {
        $secret = $server['secret_key'] ?? '';
        $policy = $server['policy'] ?? 'medium';
        $ip_header = $server['ip_header'] ?? 'REMOTE_ADDR';
        $cookie_name = $server['strict_cookie'] ?? 'devora_session';
        $access_type = $server['access_type'] ?? 'both';

        $nginx_ip_var = '$remote_addr';
        if ($ip_header === 'HTTP_X_FORWARDED_FOR') $nginx_ip_var = '$http_x_forwarded_for';
        if ($ip_header === 'HTTP_CF_CONNECTING_IP') $nginx_ip_var = '$http_cf_connecting_ip';

        if ($policy === 'low') {
            $md5_str = "\$secure_link_expires\$uri\$arg_type $secret";
        } elseif ($policy === 'medium') {
            $md5_str = "\$secure_link_expires\$uri\$arg_type$nginx_ip_var $secret";
        } else { 
            $md5_str = "\$secure_link_expires\$uri\$arg_type$nginx_ip_var\$cookie_$cookie_name $secret";
        }

        $config = "location / {\n";
        
        $config .= "    if (\$request_method = 'OPTIONS') {\n";
        $config .= "        add_header 'Access-Control-Allow-Origin' '*';\n";
        $config .= "        add_header 'Access-Control-Allow-Methods' 'GET, OPTIONS';\n";
        $config .= "        add_header 'Access-Control-Max-Age' 1728000;\n";
        $config .= "        add_header 'Content-Type' 'text/plain; charset=utf-8';\n";
        $config .= "        add_header 'Content-Length' 0;\n";
        $config .= "        return 204;\n";
        $config .= "    }\n\n";

        $config .= "    secure_link \$arg_md5,\$arg_expires;\n";
        $config .= "    secure_link_md5 \"$md5_str\";\n\n";
        
        $config .= "    if (\$secure_link = \"\") {\n";
        $config .= "        return 403;\n";
        $config .= "    }\n";
        $config .= "    if (\$secure_link = \"0\") {\n";
        $config .= "        return 410;\n";
        $config .= "    }\n\n";

        if ($access_type === 'both' || $access_type === 'stream') {
            $config .= "    if (\$arg_type = \"stream\") {\n";
            $config .= "        add_header Content-Disposition \"inline\";\n";
            $config .= "    }\n\n";
            
            $config .= "    if (\$arg_type = \"subtitle\") {\n";
            $config .= "        add_header Access-Control-Allow-Origin \"*\" always;\n";
            $config .= "        add_header Access-Control-Allow-Methods \"GET, OPTIONS\" always;\n";
            $config .= "    }\n";
        }

        if ($access_type === 'both' || $access_type === 'download') {
            $config .= "    if (\$arg_type = \"download\") {\n";
            $config .= "        add_header Content-Disposition \"attachment\";\n";
            $config .= "    }\n";
        }

        $config .= "}\n";

        return esc_html(trim($config));
    }

    public function render_page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (isset($_GET['action'], $_GET['server_id'], $_GET['_wpnonce'])
            && $_GET['action'] === 'delete'
            && wp_verify_nonce($_GET['_wpnonce'], 'delete_server_' . $_GET['server_id'])) {

            Devora_Server_Manager::delete_server(absint($_GET['server_id']));
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('سرور حذف شد.', 'devora-secure-download') . '</p></div>';
        }

        if (isset($_POST['devora_server_nonce']) && wp_verify_nonce($_POST['devora_server_nonce'], 'devora_save_server')) {
            $policy = sanitize_text_field($_POST['policy'] ?? 'medium');
            $expiration_unit = sanitize_text_field($_POST['expiration_unit'] ?? 'hours');
            $ip_header = sanitize_text_field($_POST['ip_header'] ?? 'REMOTE_ADDR');
            $server_type = sanitize_text_field($_POST['server_type'] ?? 'both');
            $access_type = sanitize_text_field($_POST['access_type'] ?? 'both');
            $conn_method = sanitize_text_field($_POST['connection_method'] ?? 'remote_php');

            if (!in_array($policy, self::VALID_POLICIES, true)) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('سیاست نامعتبر است.', 'devora-secure-download') . '</p></div>';
            } elseif (!in_array($expiration_unit, self::VALID_UNITS, true)) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('واحد انقضا نامعتبر است.', 'devora-secure-download') . '</p></div>';
            } elseif (!in_array($ip_header, self::VALID_IP_HEADERS, true)) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('هدر IP نامعتبر است.', 'devora-secure-download') . '</p></div>';
            } elseif (!in_array($server_type, self::VALID_SERVER_TYPES, true)) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('نوع سرور نامعتبر است.', 'devora-secure-download') . '</p></div>';
            } elseif (!in_array($access_type, self::VALID_ACCESS_TYPES, true)) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('نوع دسترسی نامعتبر است.', 'devora-secure-download') . '</p></div>';
            } elseif (!in_array($conn_method, self::VALID_CONNECTION_METHODS, true)) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('نحوه اتصال نامعتبر است.', 'devora-secure-download') . '</p></div>';
            } else {
                $data = [
                    'name'              => sanitize_text_field($_POST['name'] ?? ''),
                    'base_url'          => esc_url_raw($_POST['base_url'] ?? ''),
                    'secret_key'        => sanitize_text_field($_POST['secret_key'] ?? ''),
                    'connection_method' => $conn_method,
                    'expiration_val'    => max(1, absint($_POST['expiration_val'] ?? 24)),
                    'expiration_unit'   => $expiration_unit,
                    'policy'            => $policy,
                    'ip_header'         => $ip_header,
                    'strict_cookie'     => sanitize_text_field($_POST['strict_cookie'] ?? 'devora_session'),
                    'server_type'       => $server_type,
                    'access_type'       => $access_type,
                    'is_active'         => isset($_POST['is_active']) ? 1 : 0,
                    'api_key'           => sanitize_text_field($_POST['api_key'] ?? wp_generate_password(40, false, false)),
                ];

                if (!empty($_POST['server_id'])) {
                    Devora_Server_Manager::update_server(absint($_POST['server_id']), $data);
                    echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('سرور بروزرسانی شد.', 'devora-secure-download') . '</p></div>';
                } else {
                    Devora_Server_Manager::create_server($data);
                    echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('سرور جدید اضافه شد.', 'devora-secure-download') . '</p></div>';
                }
            }
        }

        $editing_server = null;
        if (isset($_GET['action'], $_GET['server_id']) && $_GET['action'] === 'edit') {
            $editing_server = Devora_Server_Manager::get_server(absint($_GET['server_id']));
        }

        $servers = Devora_Server_Manager::get_all_servers();
        $is_open_class = $editing_server ? 'is-open' : '';
        ?>
        <style>
            .nginx-modal { display: none; position: fixed; z-index: 10000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.5); }
            .nginx-modal-content { background-color: #fefefe; margin: 10% auto; padding: 20px; border: 1px solid #888; width: 60%; direction: ltr; text-align: left;}
            .close-modal { color: #aaa; float: right; font-size: 28px; font-weight: bold; cursor: pointer; }
            .close-modal:hover { color: black; }
        </style>

        <div id="nginxConfigModal" class="nginx-modal">
            <div class="nginx-modal-content">
                <span class="close-modal">&times;</span>
                <h3>Nginx Secure Link Configuration</h3>
                <p>کانفیگ زیر با توجه به تنظیمات امنیت (Policy و IP Header) و کلید مخفی این سرور تولید شده است:</p>
                <textarea id="nginxConfigText" rows="12" style="width: 100%; font-family: monospace;" readonly></textarea>
            </div>
        </div>

        <div class="wrap">
            <h1><?php esc_html_e('مدیریت سرورها', 'devora-secure-download'); ?></h1>

            <div class="devora-servers-table-wrap">
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('نام', 'devora-secure-download'); ?></th>
                            <th><?php esc_html_e('آدرس پایه', 'devora-secure-download'); ?></th>
                            <th><?php esc_html_e('سیاست / اتصال', 'devora-secure-download'); ?></th>
                            <th><?php esc_html_e('نوع', 'devora-secure-download'); ?></th>
                            <th><?php esc_html_e('وضعیت', 'devora-secure-download'); ?></th>
                            <th><?php esc_html_e('عملیات', 'devora-secure-download'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($servers)): ?>
                            <tr><td colspan="6"><?php esc_html_e('هیچ سروری ثبت نشده است.', 'devora-secure-download'); ?></td></tr>
                        <?php else: ?>
                            <?php foreach ($servers as $server): ?>
                                <tr>
                                    <td><?php echo esc_html($server['name']); ?></td>
                                    <td><code dir="ltr"><?php echo esc_html($server['base_url']); ?></code></td>
                                    <td>
                                        <?php echo esc_html(strtoupper($server['policy'])); ?> <br/>
                                        <small style="color: gray;"><?php echo $server['connection_method'] === 'nginx_secure_link' ? 'Nginx Secure Link' : 'PHP X-Accel'; ?></small>
                                    </td>
                                    <td>
                                        <?php
                                        if ($server['server_type'] === 'free') {
                                            echo '<span class="dashicons dashicons-unlock" style="color:#2271b1;vertical-align:middle;"></span> ' . esc_html__('رایگان', 'devora-secure-download');
                                        } elseif ($server['server_type'] === 'both') {
                                            echo '<span class="dashicons dashicons-randomize" style="color:#8224e3;vertical-align:middle;"></span> ' . esc_html__('هر دو', 'devora-secure-download');
                                        } else {
                                            echo '<span class="dashicons dashicons-star-filled" style="color:#dba617;vertical-align:middle;"></span> ' . esc_html__('اشتراکی', 'devora-secure-download');
                                        }
                                        ?>
                                    </td>
                                    <td><?php echo $server['is_active']
                                        ? '<span class="dashicons dashicons-yes-alt" style="color:#00a32a;vertical-align:middle;"></span> ' . esc_html__('فعال', 'devora-secure-download')
                                        : '<span class="dashicons dashicons-dismiss" style="color:#d63638;vertical-align:middle;"></span> ' . esc_html__('غیرفعال', 'devora-secure-download'); ?></td>
                                    <td>
                                        <?php if (($server['connection_method'] ?? 'remote_php') === 'nginx_secure_link'): ?>
                                            <a href="#" class="view-nginx-btn" data-config="<?php echo $this->generate_nginx_config($server); ?>" style="color: #2271b1; font-weight: bold;"><?php esc_html_e('مشاهده کانفیگ Nginx', 'devora-secure-download'); ?></a> |
                                        <?php else: ?>
                                            <a href="<?php echo esc_url(admin_url('admin-post.php?action=devora_download_proxy&server_id=' . $server['id'])); ?>" style="color: #2271b1; font-weight: bold;"><?php esc_html_e('دانلود اسکریپت', 'devora-secure-download'); ?></a> |
                                        <?php endif; ?>
                                        <a href="<?php echo esc_url(admin_url('admin.php?page=devora-servers&action=edit&server_id=' . $server['id'])); ?>#devora-form-section"><?php esc_html_e('ویرایش', 'devora-secure-download'); ?></a> |
                                        <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=devora-servers&action=delete&server_id=' . $server['id']), 'delete_server_' . $server['id'])); ?>" onclick="return confirm('<?php echo esc_js(__('مطمئنید؟', 'devora-secure-download')); ?>');" style="color: #b32d2e;"><?php esc_html_e('حذف', 'devora-secure-download'); ?></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="devora-server-form-wrap" id="devora-form-section">
                <div class="devora-server-form-header" id="devora-form-header">
                    <h2>
                        <span class="dashicons dashicons-database"></span>
                        <?php echo $editing_server ? esc_html__('ویرایش سرور', 'devora-secure-download') . ': ' . esc_html($editing_server['name']) : esc_html__('افزودن سرور جدید', 'devora-secure-download'); ?>
                    </h2>
                    <button type="button" class="devora-server-form-toggle <?php echo $is_open_class; ?>" id="devora-form-toggle-btn">
                        <span class="dashicons dashicons-arrow-down-alt2"></span>
                    </button>
                </div>
                
                <div class="devora-server-form-body <?php echo $is_open_class; ?>" id="devora-form-body">
                    <form method="post" action="">
                        <?php wp_nonce_field('devora_save_server', 'devora_server_nonce'); ?>
                        <?php if ($editing_server): ?>
                            <input type="hidden" name="server_id" value="<?php echo esc_attr($editing_server['id']); ?>">
                        <?php endif; ?>

                        <div class="devora-form-grid">
                            
                            <h3 class="devora-form-section-title"><?php esc_html_e('تنظیمات پایه', 'devora-secure-download'); ?></h3>

                            <div class="devora-form-field">
                                <label for="name"><?php esc_html_e('نام سرور', 'devora-secure-download'); ?></label>
                                <input type="text" name="name" id="name" value="<?php echo esc_attr($editing_server['name'] ?? ''); ?>" required>
                            </div>

                            <div class="devora-form-field">
                                <label for="base_url"><?php esc_html_e('آدرس پایه (Base URL)', 'devora-secure-download'); ?></label>
                                <input type="url" name="base_url" id="base_url" dir="ltr" value="<?php echo esc_attr($editing_server['base_url'] ?? ''); ?>" required placeholder="https://srv.file-plus.ir">
                            </div>

                            <div class="devora-form-field" id="field_secret_key">
                                <label for="secret_key"><?php esc_html_e('Secret Key', 'devora-secure-download'); ?></label>
                                <div class="devora-key-input-wrap">
                                    <input type="text" name="secret_key" id="secret_key" dir="ltr" value="<?php echo esc_attr($editing_server['secret_key'] ?? wp_generate_password(32, false, false)); ?>" required>
                                    <button type="button" class="button" id="devora-regenerate-key" title="<?php esc_attr_e('تولید مجدد', 'devora-secure-download'); ?>">
                                        <span class="dashicons dashicons-update-alt" style="margin-top:2px;"></span>
                                    </button>
                                </div>
                            </div>

                            <div class="devora-form-field">
                                <label for="api_key"><?php esc_html_e('API Key', 'devora-secure-download'); ?></label>
                                <div class="devora-key-input-wrap">
                                    <input type="text" name="api_key" id="api_key" dir="ltr" value="<?php echo esc_attr($editing_server['api_key'] ?? wp_generate_password(40, false, false)); ?>" required>
                                    <button type="button" class="button" id="devora-regenerate-api-key" title="<?php esc_attr_e('تولید مجدد', 'devora-secure-download'); ?>">
                                        <span class="dashicons dashicons-update-alt" style="margin-top:2px;"></span>
                                    </button>
                                </div>
                            </div>

                            <div class="devora-form-field">
                                <label for="connection_method"><?php esc_html_e('نحوه اتصال', 'devora-secure-download'); ?></label>
                                <select name="connection_method" id="connection_method" required>
                                    <option value="remote_php" <?php selected($editing_server['connection_method'] ?? 'remote_php', 'remote_php'); ?>><?php esc_html_e('X-Accel-Redirect', 'devora-secure-download'); ?></option>
                                    <option value="nginx_secure_link" <?php selected($editing_server['connection_method'] ?? 'remote_php', 'nginx_secure_link'); ?>><?php esc_html_e('Nginx Secure Link', 'devora-secure-download'); ?></option>
                                </select>
                            </div>

                            <div class="devora-form-field">
                                <label for="server_type"><?php esc_html_e('نوع سرور', 'devora-secure-download'); ?></label>
                                <select name="server_type" id="server_type" required>
                                    <option value="both" <?php selected($editing_server['server_type'] ?? 'both', 'both'); ?>><?php esc_html_e('هر دو (سهمیه رایگان + اشتراک ویژه)', 'devora-secure-download'); ?></option>
                                    <option value="subscription" <?php selected($editing_server['server_type'] ?? 'both', 'subscription'); ?>><?php esc_html_e('فقط اشتراکی (نیاز به خرید اشتراک)', 'devora-secure-download'); ?></option>
                                    <option value="free" <?php selected($editing_server['server_type'] ?? 'both', 'free'); ?>><?php esc_html_e('فقط رایگان (سهمیه برای همه)', 'devora-secure-download'); ?></option>
                                </select>
                            </div>

                            <div class="devora-form-field">
                                <label for="access_type"><?php esc_html_e('نوع دسترسی', 'devora-secure-download'); ?></label>
                                <select name="access_type" id="access_type" required>
                                    <option value="both" <?php selected($editing_server['access_type'] ?? 'both', 'both'); ?>><?php esc_html_e('دانلود و استریم (/download و /stream)', 'devora-secure-download'); ?></option>
                                    <option value="download" <?php selected($editing_server['access_type'] ?? 'both', 'download'); ?>><?php esc_html_e('فقط دانلود (/download)', 'devora-secure-download'); ?></option>
                                    <option value="stream" <?php selected($editing_server['access_type'] ?? 'both', 'stream'); ?>><?php esc_html_e('فقط استریم (/stream)', 'devora-secure-download'); ?></option>
                                </select>
                            </div>

                            <hr class="devora-form-separator">
                            <h3 class="devora-form-section-title"><?php esc_html_e('تنظیمات امنیت', 'devora-secure-download'); ?></h3>

                            <div class="devora-form-field">
                                <label for="expiration_val"><?php esc_html_e('زمان انقضا', 'devora-secure-download'); ?></label>
                                <div class="devora-form-inline">
                                    <input type="number" name="expiration_val" id="expiration_val" value="<?php echo esc_attr($editing_server['expiration_val'] ?? 24); ?>" min="1" required>
                                    <select name="expiration_unit">
                                        <?php
                                        $units = ['minutes' => 'دقیقه', 'hours' => 'ساعت', 'days' => 'روز', 'weeks' => 'هفته', 'month' => 'ماه'];
                                        foreach ($units as $key => $label):
                                            $selected = ($editing_server['expiration_unit'] ?? 'hours') === $key ? 'selected' : '';
                                        ?>
                                            <option value="<?php echo esc_attr($key); ?>" <?php echo $selected; ?>><?php echo esc_html($label); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <div class="devora-form-field" id="field_policy">
                                <label for="policy"><?php esc_html_e('سیاست', 'devora-secure-download'); ?></label>
                                <select name="policy" id="policy">
                                    <?php
                                    $policies = ['low' => 'Low', 'medium' => 'Medium', 'strict' => 'Strict'];
                                    foreach ($policies as $key => $label):
                                        $selected = ($editing_server['policy'] ?? 'medium') === $key ? 'selected' : '';
                                    ?>
                                        <option value="<?php echo esc_attr($key); ?>" <?php echo $selected; ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="devora-form-field" id="field_ip_header">
                                <label for="ip_header"><?php esc_html_e('هدر IP', 'devora-secure-download'); ?></label>
                                <select name="ip_header" id="ip_header">
                                    <?php
                                    $headers = ['REMOTE_ADDR' => 'REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR' => 'X-Forwarded-For', 'HTTP_CF_CONNECTING_IP' => 'CF-Connecting-IP'];
                                    foreach ($headers as $key => $label):
                                        $selected = ($editing_server['ip_header'] ?? 'REMOTE_ADDR') === $key ? 'selected' : '';
                                    ?>
                                        <option value="<?php echo esc_attr($key); ?>" <?php echo $selected; ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="devora-form-field" id="field_strict_cookie">
                                <label for="strict_cookie"><?php esc_html_e('نام کوکی', 'devora-secure-download'); ?></label>
                                <input type="text" name="strict_cookie" id="strict_cookie" dir="ltr" value="<?php echo esc_attr($editing_server['strict_cookie'] ?? 'devora_session'); ?>">
                            </div>

                            <hr class="devora-form-separator">

                            <div class="devora-form-field full-width">
                                <div class="devora-form-checkbox">
                                    <input type="checkbox" name="is_active" id="is_active" value="1" <?php checked($editing_server['is_active'] ?? 1, 1); ?>>
                                    <div>
                                        <label for="is_active"><?php esc_html_e('سرور فعال است', 'devora-secure-download'); ?></label>
                                    </div>
                                </div>
                            </div>

                            <div class="devora-form-actions">
                                <button type="submit" class="button button-primary">
                                    <?php echo $editing_server ? esc_html__('بروزرسانی سرور', 'devora-secure-download') : esc_html__('افزودن سرور', 'devora-secure-download'); ?>
                                </button>
                                <?php if ($editing_server): ?>
                                    <a href="<?php echo esc_url(admin_url('admin.php?page=devora-servers')); ?>" class="button-link-cancel"><?php esc_html_e('انصراف از ویرایش', 'devora-secure-download'); ?></a>
                                <?php endif; ?>
                            </div>

                        </div>
                    </form>
                </div>
            </div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const formHeader = document.getElementById('devora-form-header');
    const formBody = document.getElementById('devora-form-body');
    const formToggleBtn = document.getElementById('devora-form-toggle-btn');

    formHeader.addEventListener('click', function() {
        formBody.classList.toggle('is-open');
        formToggleBtn.classList.toggle('is-open');
    });

    const policySelect = document.getElementById('policy');
    const fieldIpHeader = document.getElementById('field_ip_header');
    const fieldCookie = document.getElementById('field_strict_cookie');

    function toggleServerFields() {
        const policy = policySelect.value;
        fieldIpHeader.style.display = (policy === 'medium' || policy === 'strict') ? '' : 'none';
        fieldCookie.style.display = (policy === 'strict') ? '' : 'none';
    }

    policySelect.addEventListener('change', toggleServerFields);
    toggleServerFields();

    function checkStrictHttps() {
        const policy = policySelect.value;
        const isHttps = window.location.protocol === 'https:';
        const existing = document.getElementById('devora-https-warning');

        if (policy === 'strict' && !isHttps) {
            if (!existing) {
                const warningDiv = document.createElement('div');
                warningDiv.id = 'devora-https-warning';
                warningDiv.className = 'devora-form-field full-width';
                warningDiv.innerHTML = '<div class="notice notice-error inline" style="margin:0;"><p><strong><?php echo esc_js(__('هشدار:', 'devora-secure-download')); ?></strong> <?php echo esc_js(__('سیاست Strict با SameSite=None نیاز به HTTPS دارد. بدون SSL این سیاست کار خواهد نکرد.', 'devora-secure-download')); ?></p></div>';
                policySelect.parentNode.insertBefore(warningDiv, policySelect.nextSibling);
            }
        } else if (existing) {
            existing.remove();
        }
    }

    policySelect.addEventListener('change', checkStrictHttps);
    checkStrictHttps();

    document.getElementById('devora-regenerate-key').addEventListener('click', function() {
        if (!confirm('<?php echo esc_js(__('آیا مطمئن هستید؟ کلید فعلی جایگزین خواهد شد.', 'devora-secure-download')); ?>')) return;
        const chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        const array = new Uint8Array(32);
        crypto.getRandomValues(array);
        let key = '';
        for (let i = 0; i < 32; i++) key += chars[array[i] % chars.length];
        document.getElementById('secret_key').value = key;
    });

    document.getElementById('devora-regenerate-api-key').addEventListener('click', function() {
        if (!confirm('<?php echo esc_js(__('آیا مطمئن هستید؟ API Key فعلی جایگزین خواهد شد.', 'devora-secure-download')); ?>')) return;
        const chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        const array = new Uint8Array(40);
        crypto.getRandomValues(array);
        let key = '';
        for (let i = 0; i < 40; i++) key += chars[array[i] % chars.length];
        document.getElementById('api_key').value = key;
    });

    const modal = document.getElementById("nginxConfigModal");
    const span = document.getElementsByClassName("close-modal")[0];
    const viewBtns = document.querySelectorAll('.view-nginx-btn');
    
    viewBtns.forEach(btn => {
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            document.getElementById('nginxConfigText').value = this.getAttribute('data-config');
            modal.style.display = "block";
        });
    });

    span.onclick = function() {
        modal.style.display = "none";
    }

    window.onclick = function(event) {
        if (event.target == modal) {
            modal.style.display = "none";
        }
    }
});
</script>

        </div>
        <?php
    }
}
