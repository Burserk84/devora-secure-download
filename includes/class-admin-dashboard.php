<?php
if (!defined('ABSPATH')) {
    exit;
}

class Devora_Admin_Dashboard
{
    private $stats_manager;

    public function __construct()
    {
        $this->stats_manager = new Devora_Stats_Manager();

        add_action('admin_menu', [$this, 'register_menu'], 10);
        
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_styles']);

        add_action('wp_ajax_devora_dashboard_chart', [$this, 'ajax_chart_data']);
        add_action('wp_ajax_devora_dashboard_top_users', [$this, 'ajax_top_users']);
        add_action('wp_ajax_devora_dashboard_top_servers', [$this, 'ajax_top_servers']);
        add_action('wp_ajax_devora_get_user_downloads', [$this, 'ajax_get_user_downloads']);
    }

    public function register_menu()
    {
        add_menu_page(
            'Devora Secure Download',
            __('دانلود ایمن', 'devora-secure-download'),
            'manage_options',
            'devora-secure-download',
            [$this, 'render'],
            'dashicons-download',
            30
        );

        add_submenu_page(
            'devora-secure-download',
            'Dashboard',
            'داشبورد',
            'manage_options',
            'devora-secure-download', 
            [$this, 'render']
        );
    }

    public function enqueue_assets($hook)
    {
        if (!isset($_GET['page']) || $_GET['page'] !== 'devora-secure-download') {
            return;
        }

        wp_enqueue_script(
            'devora-chart',
            DEVORA_SD_URL . 'assets/js/devora-chart.js',
            [],
            DEVORA_SD_VERSION,
            true
        );

        wp_enqueue_script(
            'devora-dashboard',
            DEVORA_SD_URL . 'assets/js/admin-dashboard.js',
            ['jquery', 'devora-chart'],
            DEVORA_SD_VERSION,
            true
        );

        wp_localize_script('devora-dashboard', 'devoraDashboard', [
            'ajax' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('devora_dashboard')
        ]);
    }

    public function enqueue_admin_styles($hook)
    {
        if (!isset($_GET['page']) || $_GET['page'] !== 'devora-secure-download') {
            return;
        }

        wp_enqueue_style(
            'devora-dashboard-style',
            DEVORA_SD_URL . 'assets/css/dashboard-style.css',
            [],
            DEVORA_SD_VERSION
        );
    }

    public function render()
    {
        $today = $this->get_period_stats('today');
        $week = $this->get_period_stats('week');
        $month = $this->get_period_stats('month');

        ?>
        <div class="wrap">
            <h1>داشبورد</h1>

            <div class="devora-stats-cards">
                <div class="card">
                    <h3>امروز</h3>
                    <p style="font-size: 1.2em; font-weight: bold; margin:0;">دانلودها: <?php echo esc_html(number_format($today['downloads'])); ?></p>
                    <p style="font-size: 1.2em; font-weight: bold; margin:5px 0 0; color:#0073aa;">استریم‌ها: <?php echo esc_html(number_format($today['streams'])); ?></p>
                </div>
                <div class="card">
                    <h3>این هفته</h3>
                    <p style="font-size: 1.2em; font-weight: bold; margin:0;">دانلودها: <?php echo esc_html(number_format($week['downloads'])); ?></p>
                    <p style="font-size: 1.2em; font-weight: bold; margin:5px 0 0; color:#0073aa;">استریم‌ها: <?php echo esc_html(number_format($week['streams'])); ?></p>
                </div>
                <div class="card">
                    <h3>این ماه</h3>
                    <p style="font-size: 1.2em; font-weight: bold; margin:0;">دانلودها: <?php echo esc_html(number_format($month['downloads'])); ?></p>
                    <p style="font-size: 1.2em; font-weight: bold; margin:5px 0 0; color:#0073aa;">استریم‌ها: <?php echo esc_html(number_format($month['streams'])); ?></p>
                </div>
            </div>

            <div class="devora-filters" style="margin-bottom: 15px;">
                <select id="devora-range">
                    <option value="daily">روزانه (۳۰ روز اخیر)</option>
                    <option value="weekly">هفتگی (۱۲ هفته اخیر)</option>
                    <option value="monthly">ماهانه (۱۲ ماه اخیر)</option>
                </select>
            </div>

            <div class="devora-charts" style="background:#fff; padding:20px; border:1px solid #ccd0d4;">
                <div id="downloads_chart" style="width: 100%; height: 250px;"></div>
            </div>

            <div class="devora-tables">
                <div>
                    <h2>۵۰ کاربر برتر (مجموع)</h2>
                    <table class="widefat" id="devora-top-users">
                        <thead>
                            <tr>
                                <th>کاربر</th>
                                <th>مجموع دانلودها</th>
                                <th>مجموع استریم‌ها</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>

                <div>
                    <h2>۵۰ سرور برتر (بر اساس حجم)</h2>
                    <table class="widefat" id="devora-top-servers">
                        <thead>
                            <tr>
                                <th>سرور</th>
                                <th>مجموع پهنای باند</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>

            <!-- مودال نمایش فایل‌های کاربر -->
            <div id="devora-user-modal" style="display:none; position:fixed; top:50px; left:50%; transform:translateX(-50%); width:800px; max-height:85vh; overflow-y:auto; background:#fff; border:1px solid #ccc; padding:20px; z-index:9999; box-shadow:0 5px 15px rgba(0,0,0,0.5);">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px;">
                    <h3 style="margin:0;">تاریخچه فعالیت: <span id="devora-modal-username"></span></h3>
                    <button type="button" class="button" id="devora-close-modal">بستن</button>
                </div>
                <table class="widefat" id="devora-user-files-table">
                    <thead>
                        <tr>
                            <th>نوع</th>
                            <th>مسیر/آدرس فایل</th>
                            <th>تاریخ</th>
                            <th>حجم</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
                <!-- محل قرارگیری دکمه‌های صفحه‌بندی -->
                <div id="devora-modal-pagination" style="margin-top: 15px; text-align: center;"></div>
            </div>
            <!-- پس‌زمینه تاریک مودال -->
            <div id="devora-user-modal-backdrop" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9998;"></div>
        </div>
        <?php
    }

    private function get_period_stats($period)
    {
        global $wpdb;
        $daily_table = $wpdb->prefix . 'devora_daily_stats';
        
        $where_clause = "";
        if ($period === 'today') {
            $where_clause = "stat_date = CURDATE()";
        } elseif ($period === 'week') {
            $where_clause = "stat_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)";
        } else {
            $where_clause = "stat_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)";
        }

        $query = "
            SELECT 
                SUM(total_downloads) as total_downloads,
                SUM(total_streams) as total_streams
            FROM {$daily_table}
            WHERE {$where_clause}
        ";
        
        $row = $wpdb->get_row($query);

        return [
            'downloads' => $row ? intval($row->total_downloads) : 0,
            'streams'   => $row ? intval($row->total_streams) : 0
        ];
    }

    private function format_bytes($bytes, $precision = 2)
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);

        return round($bytes, $precision) . ' ' . $units[$pow];
    }

    public function ajax_chart_data()
    {
        check_ajax_referer('devora_dashboard', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        global $wpdb;
        $range = sanitize_text_field($_GET['range'] ?? 'daily');
        $allowed_ranges = ['daily', 'weekly', 'monthly'];
        
        if (!in_array($range, $allowed_ranges)) {
            wp_send_json_error('Invalid range');
        }

        $daily_table = $wpdb->prefix . 'devora_daily_stats';
        $agg_table   = $wpdb->prefix . 'devora_aggregated_stats';
        $data = [];

        if ($range === 'daily') {
            // استفاده از جدول آمارهای روزانه (ترافیک سبک‌تر)
            $data = $wpdb->get_results("
                SELECT 
                    stat_date as label, 
                    SUM(total_downloads) as downloads,
                    SUM(total_streams) as streams
                FROM {$daily_table} 
                WHERE stat_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) 
                GROUP BY stat_date 
                ORDER BY stat_date ASC
            ");
        } elseif ($range === 'weekly') {
            // استفاده از جدول آمارهای تجمیعی برای هفته‌ها
            // فرض بر این است که period_key برای هفته‌ها با فرمت '2023-W01' ذخیره می‌شود
            $data = $wpdb->get_results("
                SELECT 
                    period_key as label, 
                    SUM(total_downloads) as downloads,
                    SUM(total_streams) as streams
                FROM {$agg_table} 
                WHERE period_type = 'weekly' 
                GROUP BY period_key 
                ORDER BY period_key DESC 
                LIMIT 12
            ");
            $data = array_reverse($data); // برعکس کردن برای نمایش درست در نمودار (از قدیم به جدید)
            
        } elseif ($range === 'monthly') {
            // استفاده از جدول آمارهای تجمیعی برای ماه‌ها
            // فرض بر این است که period_key برای ماه‌ها با فرمت '2023-01' ذخیره می‌شود
            $data = $wpdb->get_results("
                SELECT 
                    period_key as label, 
                    SUM(total_downloads) as downloads,
                    SUM(total_streams) as streams
                FROM {$agg_table} 
                WHERE period_type = 'monthly' 
                GROUP BY period_key 
                ORDER BY period_key DESC 
                LIMIT 12
            ");
            $data = array_reverse($data); // برعکس کردن برای نمایش درست در نمودار
        }

        // اطمینان از اینکه خروجی‌ها عدد (Integer) باشند
        foreach ($data as &$row) {
            $row->downloads = intval($row->downloads);
            $row->streams   = intval($row->streams);
        }

        wp_send_json($data);
    }

    public function ajax_get_user_downloads()
    {
        check_ajax_referer('devora_dashboard', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        global $wpdb;
        $user_id  = isset($_GET['user_id']) ? intval($_GET['user_id']) : 0;
        $paged    = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1;
        $per_page = 20; // تعداد رکورد در هر صفحه از مودال
        $offset   = ($paged - 1) * $per_page;
        
        $logs_table = $wpdb->prefix . 'devora_download_logs';

        if ($user_id === 0) {
            $total_items = $wpdb->get_var("SELECT COUNT(id) FROM {$logs_table} WHERE (user_id = 0 OR user_id IS NULL)");
            $query = $wpdb->prepare("
                SELECT req_type, file_path, file_size, created_at 
                FROM {$logs_table} 
                WHERE (user_id = 0 OR user_id IS NULL) 
                ORDER BY created_at DESC 
                LIMIT %d, %d
            ", $offset, $per_page);
        } else {
            $total_items = $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM {$logs_table} WHERE user_id = %d", $user_id));
            $query = $wpdb->prepare("
                SELECT req_type, file_path, file_size, created_at 
                FROM {$logs_table} 
                WHERE user_id = %d 
                ORDER BY created_at DESC 
                LIMIT %d, %d
            ", $user_id, $offset, $per_page);
        }

        $downloads   = $wpdb->get_results($query);
        $total_pages = ceil($total_items / $per_page);

        $clean_downloads = [];
        if (!empty($downloads)) {
            foreach ($downloads as $dl) {
                $is_stream = (isset($dl->req_type) && $dl->req_type === 'stream');
                $clean_downloads[] = [
                    'type'     => $is_stream ? 'استریم' : 'دانلود',
                    'file_url' => esc_html(!empty($dl->file_path) ? basename($dl->file_path) : 'نامشخص'),
                    'date'     => esc_html($dl->created_at ?? '-'),
                    'size'     => $this->format_bytes($dl->file_size ?? 0)
                ];
            }
        }

        wp_send_json_success([
            'items'        => $clean_downloads,
            'total_pages'  => $total_pages,
            'current_page' => $paged
        ]);
    }

    public function ajax_top_users()
    {
        check_ajax_referer('devora_dashboard', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        global $wpdb;
        $logs_table = $wpdb->prefix . 'devora_download_logs';

        $users = $wpdb->get_results("
            SELECT user_id, 
                   SUM(CASE WHEN req_type != 'stream' OR req_type IS NULL THEN 1 ELSE 0 END) as total_downloads,
                   SUM(CASE WHEN req_type = 'stream' THEN 1 ELSE 0 END) as total_streams
            FROM {$logs_table} 
            GROUP BY user_id 
            ORDER BY total_downloads DESC 
            LIMIT 50
        ");

        $clean_data = [];

        if (!empty($users)) {
            foreach ($users as $user) {
                $uid = intval($user->user_id);
                
                if ($uid > 0) {
                    $user_info = get_userdata($uid);
                    $display_name = $user_info ? $user_info->display_name . ' (ID: ' . $uid . ')' : 'کاربر نامشخص/حذف شده (ID: ' . $uid . ')';
                } else {
                    $display_name = 'مهمان (ID: 0)';
                }

                $clean_data[] = [
                    'user_id'         => $uid,
                    'display_name'    => $display_name,
                    'total_downloads' => intval($user->total_downloads),
                    'total_streams'   => intval($user->total_streams)
                ];
            }
        }

        wp_send_json_success($clean_data);
    }

    public function ajax_top_servers()
    {
        check_ajax_referer('devora_dashboard', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        $servers = $this->stats_manager->get_top_servers(50);

        if (!empty($servers)) {
            foreach ($servers as &$server) {
                if (is_object($server)) {
                    $server->formatted_bandwidth = $this->format_bytes($server->total_bandwidth ?? 0);
                } else {
                    $server['formatted_bandwidth'] = $this->format_bytes($server['total_bandwidth'] ?? 0);
                }
            }
        }

        wp_send_json($servers);
    }
}
