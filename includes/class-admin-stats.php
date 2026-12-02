<?php
if (!defined('ABSPATH')) {
    exit;
}

class Devora_Admin_Stats
{
    private $stats_manager;

    public function __construct()
    {
        $this->stats_manager = new Devora_Stats_Manager();

        add_action('admin_menu', [$this, 'register_menus']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);

        add_action('wp_ajax_devora_server_stats_chart', [$this, 'ajax_server_chart']);
        add_action('wp_ajax_devora_export_logs', [$this, 'ajax_export_logs']);
        add_action('wp_ajax_devora_get_user_files', [$this, 'ajax_get_user_files']);
    }

    public function register_menus()
    {
        add_submenu_page(
            'devora-secure-download',
            'آمار سرورها',
            'آمار سرورها',
            'manage_options',
            'devora-server-stats',
            [$this, 'render_server_stats']
        );

        add_submenu_page(
            'devora-secure-download',
            'لاگ دانلودها',
            'لاگ دانلودها',
            'manage_options',
            'devora-download-logs',
            [$this, 'render_download_logs']
        );
    }

    public function enqueue_assets($hook)
    {
        if (!isset($_GET['page']) || !in_array($_GET['page'], ['devora-server-stats', 'devora-download-logs'])) {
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
            'devora-stats',
            DEVORA_SD_URL . 'assets/js/admin-stats.js',
            ['jquery', 'devora-chart'],
            DEVORA_SD_VERSION,
            true
        );

        wp_localize_script('devora-stats', 'devoraStats', [
            'ajax' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('devora_stats')
        ]);
    }

    public function render_server_stats()
    {
        global $wpdb;

        $servers_table = $wpdb->prefix . 'devora_servers';
        $logs_table = $wpdb->prefix . 'devora_download_logs';
        $servers = $wpdb->get_results("SELECT id, name FROM {$servers_table} WHERE is_active = 1");

        $selected_server = isset($_GET['server_id']) ? sanitize_text_field($_GET['server_id']) : 'all';
        
        $start_date = isset($_GET['start_date']) ? sanitize_text_field($_GET['start_date']) : wp_date('Y-m-d', strtotime('-30 days'));
        $end_date = isset($_GET['end_date']) ? sanitize_text_field($_GET['end_date']) : wp_date('Y-m-d');

        if (strtotime($start_date) > strtotime($end_date)) {
            $temp_date  = $start_date;
            $start_date = $end_date;
            $end_date   = $temp_date;
        }

        $orderby = isset($_GET['orderby']) ? sanitize_text_field($_GET['orderby']) : 'total_size';

        $allowed_orderby = [
            'total_size'      => 'SUM(file_size) DESC',
            'total_downloads' => 'SUM(CASE WHEN req_type != \'stream\' OR req_type IS NULL THEN 1 ELSE 0 END) DESC',
            'total_streams'   => 'SUM(CASE WHEN req_type = \'stream\' THEN 1 ELSE 0 END) DESC',
            'last_activity'   => 'MAX(created_at) DESC'
        ];
        
        $order_sql = $allowed_orderby[$orderby] ?? $allowed_orderby['total_size'];
        $server_condition = ($selected_server !== 'all') ? $wpdb->prepare("AND server_id = %d", intval($selected_server)) : "";

        $query = $wpdb->prepare(
            "SELECT 
                user_id, 
                SUM(CASE WHEN req_type != 'stream' OR req_type IS NULL THEN 1 ELSE 0 END) as total_downloads,
                SUM(CASE WHEN req_type = 'stream' THEN 1 ELSE 0 END) as total_streams,
                SUM(file_size) as total_size, 
                MAX(created_at) as last_activity
             FROM {$logs_table}
             WHERE DATE(created_at) BETWEEN %s AND %s 
             {$server_condition}
             GROUP BY user_id
             ORDER BY {$order_sql}
             LIMIT 100",
            $start_date,
            $end_date
        );

        $user_stats = $wpdb->get_results($query);

        ?>
        <div class="wrap">
            <h1>آمار سرورها</h1>

            <form method="get" class="devora-filter-form">
                <input type="hidden" name="page" value="devora-server-stats">

                <select name="server_id">
                    <option value="all" <?php selected($selected_server, 'all'); ?>>همه سرورها</option>
                    <?php foreach ($servers as $srv): ?>
                        <option value="<?php echo esc_attr($srv->id); ?>" <?php selected($selected_server, $srv->id); ?>>
                            <?php echo esc_html($srv->name); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label for="devora_start_date" style="font-weight: 500;">از تاریخ:</label>
                <input type="date" id="devora_start_date" name="start_date" value="<?php echo esc_attr($start_date); ?>" required>

                <label for="devora_end_date" style="font-weight: 500; margin-right: 10px;">تا تاریخ:</label>
                <input type="date" id="devora_end_date" name="end_date" value="<?php echo esc_attr($end_date); ?>" required>

                <select name="orderby">
                    <option value="total_size" <?php selected($orderby, 'total_size'); ?>>مرتب‌سازی بر اساس حجم</option>
                    <option value="total_downloads" <?php selected($orderby, 'total_downloads'); ?>>مرتب‌سازی بر اساس دانلودها</option>
                    <option value="total_streams" <?php selected($orderby, 'total_streams'); ?>>مرتب‌سازی بر اساس استریم‌ها</option>
                    <option value="last_activity" <?php selected($orderby, 'last_activity'); ?>>مرتب‌سازی بر اساس زمان</option>
                </select>

                <button type="submit" class="button button-primary">فیلتر</button>
            </form>

            <div class="devora-server-stats-container" style="margin-top: 20px;">
                <canvas id="server_traffic_chart" width="400" height="100"></canvas>

                <h2 style="margin-top: 30px;">جزئیات فعالیت کاربران</h2>

                <table class="widefat" id="user-stats-table">
                    <thead>
                        <tr>
                            <th>شناسه / نام کاربر</th>
                            <th>مجموع دانلودها</th>
                            <th>مجموع استریم‌ها</th>
                            <th>مجموع حجم</th>
                            <th>آخرین فعالیت</th>
                            <th>عملیات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($user_stats)): ?>
                            <tr><td colspan="6">داده‌ای یافت نشد</td></tr>
                        <?php else: ?>
                        <?php foreach ($user_stats as $stat): 
                            $uid = intval($stat->user_id);
                            
                            if ($uid > 0) {
                                $user_info = get_userdata($uid);
                                $display_name = $user_info ? $user_info->display_name . ' (ID: ' . $uid . ')' : 'کاربر نامشخص/حذف شده (ID: ' . $uid . ')';
                            } else {
                                $display_name = 'مهمان (ID: 0)';
                            }
                        ?>
                            <tr>
                                <td><?php echo esc_html($display_name); ?></td>
                                <td><?php echo esc_html($stat->total_downloads); ?></td>
                                <td><?php echo esc_html($stat->total_streams); ?></td>
                                <td><?php echo esc_html(size_format($stat->total_size)); ?></td>
                                <td dir="ltr" style="text-align: right;"><?php echo esc_html(wp_date('Y/m/d H:i:s', strtotime($stat->last_activity))); ?></td>
                                <td>
                                    <button class="button view-user-files" 
                                            data-type="download"
                                            data-user="<?php echo esc_attr($uid); ?>" 
                                            data-uname="<?php echo esc_attr($display_name); ?>"
                                            data-server="<?php echo esc_attr($selected_server); ?>"
                                            data-start="<?php echo esc_attr($start_date); ?>"
                                            data-end="<?php echo esc_attr($end_date); ?>">
                                        مشاهده دانلودها
                                    </button>
                                    <button class="button view-user-files" 
                                            data-type="stream"
                                            data-user="<?php echo esc_attr($uid); ?>" 
                                            data-uname="<?php echo esc_attr($display_name); ?>"
                                            data-server="<?php echo esc_attr($selected_server); ?>"
                                            data-start="<?php echo esc_attr($start_date); ?>"
                                            data-end="<?php echo esc_attr($end_date); ?>"
                                            style="margin-right: 5px;">
                                        مشاهده استریم‌ها
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- مودال -->
            <div id="devora-user-modal" style="display:none; position:fixed; top:50px; left:50%; transform:translateX(-50%); width:800px; max-height:85vh; overflow-y:auto; background:#fff; border:1px solid #ccc; padding:20px; z-index:9999; box-shadow:0 5px 15px rgba(0,0,0,0.5);">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px;">
                    <h3 style="margin:0;"><span id="devora-modal-title">تاریخچه</span>: <span id="devora-modal-username"></span></h3>
                    <button type="button" class="button" id="devora-close-modal">بستن</button>
                </div>
                <div id="devora-modal-content"></div>
            </div>
            <div id="devora-user-modal-backdrop" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9998;"></div>

            <script>
                jQuery(document).ready(function($) {
                    $.post(devoraStats.ajax, {
                        action: 'devora_server_stats_chart',
                        nonce: devoraStats.nonce,
                        server_id: '<?php echo esc_js($selected_server); ?>',
                        start_date: '<?php echo esc_js($start_date); ?>',
                        end_date: '<?php echo esc_js($end_date); ?>'
                    }, function(res) {
                        if (!res.success) return;
                        
                        const isAllServers = '<?php echo esc_js($selected_server); ?>' === 'all';
                        
                        new DevoraChart('server_traffic_chart', { 
                            labels: res.data.labels, 
                            datasets: [
                                {
                                    label: 'دانلودها',
                                    data: res.data.downloads,
                                    color: '#0073aa' // رنگ آبی
                                },
                                {
                                    label: 'استریم‌ها',
                                    data: res.data.streams,
                                    color: '#d63638' // رنگ قرمز
                                }
                            ]
                        }, {
                            type: isAllServers ? 'bar' : 'line',
                            height: 300 // ارتفاع را برای خوانایی بهتر می‌توانید افزایش دهید
                        });
                    });

                    function loadUserFiles(btn, paged) {
                        const userId = btn.data('user');
                        const uname = btn.data('uname');
                        const reqType = btn.data('type'); 
                        const container = $('#devora-modal-content');

                        if (paged === 1) {
                            $("#devora-modal-title").text(reqType === 'stream' ? 'تاریخچه استریم' : 'تاریخچه دانلود');
                            $("#devora-modal-username").text(uname);
                            $("#devora-user-modal-backdrop").fadeIn(200);
                            $("#devora-user-modal").fadeIn(200);
                        }

                        container.html('<div style="text-align:center; padding: 20px;"><span class="spinner is-active" style="float:none;"></span> در حال بارگذاری...</div>');

                        $.post(devoraStats.ajax, {
                            action: 'devora_get_user_files',
                            nonce: devoraStats.nonce,
                            user_id: userId,
                            server_id: btn.data('server'),
                            start_date: btn.data('start'),
                            end_date: btn.data('end'),
                            req_type: reqType,
                            paged: paged
                        }, function(res) {
                            if (res.success && res.data.files.length > 0) {
                                let html = '<table class="widefat striped" style="margin-bottom: 10px;">';
                                html += '<thead><tr><th>مسیر/نام فایل</th><th>حجم</th><th>زمان</th></tr></thead><tbody>';
                                
                                $.each(res.data.files, function(i, file) {
                                    html += '<tr>';
                                    html += '<td style="direction:ltr; text-align:right; word-break:break-all;">' + file.name + '</td>';
                                    html += '<td dir="ltr" style="text-align: right;">' + file.size + '</td>';
                                    html += '<td dir="ltr" style="text-align: right;">' + file.date + '</td>';
                                    html += '</tr>';
                                });
                                html += '</tbody></table>';

                                if (res.data.total_pages > 1) {
                                    let maxLinks = 5;
                                    let currentPage = res.data.current_page;
                                    let totalPages = res.data.total_pages;

                                    let startPage = Math.max(1, currentPage - Math.floor(maxLinks / 2));
                                    let endPage = Math.min(totalPages, startPage + maxLinks - 1);

                                    if (endPage - startPage < maxLinks - 1) {
                                        startPage = Math.max(1, endPage - maxLinks + 1);
                                    }

                                    html += '<div class="tablenav" style="margin-top: 10px;"><div class="tablenav-pages">';
                                    
                                    if (currentPage > 1) {
                                        html += '<button type="button" class="button load-file-page" data-page="1">اولین</button> ';
                                        html += '<button type="button" class="button load-file-page" data-page="' + (currentPage - 1) + '">&laquo; قبلی</button> ';
                                    }
                                    
                                    for (let i = startPage; i <= endPage; i++) {
                                        let btnClass = (i === currentPage) ? 'button button-primary' : 'button';
                                        html += '<button type="button" class="' + btnClass + ' load-file-page" data-page="' + i + '">' + i + '</button> ';
                                    }
                                    
                                    if (currentPage < totalPages) {
                                        html += '<button type="button" class="button load-file-page" data-page="' + (currentPage + 1) + '">بعدی &raquo;</button> ';
                                        html += '<button type="button" class="button load-file-page" data-page="' + totalPages + '">آخرین</button>';
                                    }
                                    
                                    html += '</div></div>';
                                }

                                container.html(html);

                                container.find('.load-file-page').on('click', function(e) {
                                    e.preventDefault();
                                    let targetPage = $(this).data('page');
                                    loadUserFiles(btn, targetPage);
                                });

                            } else {
                                container.html('<p style="padding: 15px; text-align:center;">هیچ رکوردی یافت نشد.</p>');
                            }
                        }).fail(function() {
                            container.html('<p style="color:red; text-align:center; padding:15px;">خطا در بارگذاری اطلاعات.</p>');
                        });
                    }

                    $('.view-user-files').on('click', function(e) {
                        e.preventDefault();
                        loadUserFiles($(this), 1);
                    });

                    $("#devora-close-modal, #devora-user-modal-backdrop").on("click", function () {
                        $("#devora-user-modal").fadeOut(200);
                        $("#devora-user-modal-backdrop").fadeOut(200);
                    });
                });
            </script>
        </div>
        <?php
    }

    public function ajax_get_user_files()
    {
        check_ajax_referer('devora_stats', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('دسترسی غیرمجاز');
        }

        global $wpdb;
        $logs_table = $wpdb->prefix . 'devora_download_logs';

        $user_id = isset($_POST['user_id']) ? intval($_POST['user_id']) : 0;
        $server_id = sanitize_text_field($_POST['server_id']);
        $start_date = isset($_POST['start_date']) ? $this->sanitize_date($_POST['start_date']) : current_time('Y-m-d');
        $end_date = isset($_POST['end_date']) ? $this->sanitize_date($_POST['end_date']) : current_time('Y-m-d');
        
        $req_type = isset($_POST['req_type']) && $_POST['req_type'] === 'stream' ? 'stream' : 'download';
        
        $paged = isset($_POST['paged']) ? max(1, intval($_POST['paged'])) : 1;
        $per_page = 10; 

        $where = ["DATE(created_at) BETWEEN %s AND %s"];
        $args = [$start_date, $end_date];

        if ($req_type === 'stream') {
            $where[] = "req_type = 'stream'";
        } else {
            $where[] = "(req_type != 'stream' OR req_type IS NULL)";
        }

        if ($user_id === 0) {
            $where[] = "(user_id = 0 OR user_id IS NULL)";
        } else {
            $where[] = "user_id = %d";
            $args[] = $user_id;
        }

        if ($server_id !== 'all') {
            $where[] = "server_id = %d";
            $args[] = intval($server_id);
        }

        $where_clause = implode(' AND ', $where);

        $count_query = $wpdb->prepare("SELECT COUNT(id) FROM {$logs_table} WHERE {$where_clause}", ...$args);
        $total_items = (int) $wpdb->get_var($count_query);
        $total_pages = ceil($total_items / $per_page);

        $offset = ($paged - 1) * $per_page;
        $args[] = $per_page;
        $args[] = $offset;

        $query = $wpdb->prepare(
            "SELECT file_path, file_size, created_at 
            FROM {$logs_table} 
            WHERE {$where_clause} 
            ORDER BY created_at DESC
            LIMIT %d OFFSET %d",
            ...$args
        );
        $files = $wpdb->get_results($query);

        if (empty($files)) {
            wp_send_json_success(['files' => [], 'total_pages' => 0]); 
            return;
        }

        $formatted_files = [];
        foreach ($files as $file) {
            $formatted_files[] = [
                'name' => esc_html(basename($file->file_path)),
                'size' => size_format($file->file_size),
                'date' => wp_date('Y/m/d H:i:s', strtotime($file->created_at))
            ];
        }

        wp_send_json_success([
            'files'        => $formatted_files,
            'total_pages'  => $total_pages,
            'current_page' => $paged
        ]);
    }

    private function sanitize_date($date)
    {
        $parsed = strtotime($date);
        return $parsed ? wp_date('Y-m-d', $parsed) : null;
    }

    private function escape_csv_value($value)
    {
        if (preg_match('/^[=\-+@]/', $value)) {
            return "'" . $value;
        }
        return $value;
    }

    public function ajax_server_chart()
    {
        check_ajax_referer('devora_stats', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('دسترسی غیرمجاز');
        }

        global $wpdb;

        $server_id  = isset($_POST['server_id']) ? sanitize_text_field($_POST['server_id']) : 'all';
        $start_date = isset($_POST['start_date']) ? $this->sanitize_date($_POST['start_date']) : null;
        $end_date   = isset($_POST['end_date']) ? $this->sanitize_date($_POST['end_date']) : null;

        if (!$start_date || !$end_date || strtotime($start_date) > strtotime($end_date)) {
            wp_send_json_error('تاریخ نامعتبر');
        }

        // استفاده از جدول تجمیعی روزانه به جای لاگ‌ها برای پرفورمنس بالا
        $daily_table = $wpdb->prefix . 'devora_daily_stats';
        
        $server_condition = ($server_id !== 'all') ? $wpdb->prepare("AND server_id = %d", intval($server_id)) : "";

        $query = $wpdb->prepare(
            "SELECT 
                stat_date,
                SUM(total_downloads) as total_downloads,
                SUM(total_streams) as total_streams
             FROM {$daily_table}
             WHERE stat_date BETWEEN %s AND %s 
             {$server_condition}
             GROUP BY stat_date
             ORDER BY stat_date ASC",
            $start_date,
            $end_date
        );

        $data = $wpdb->get_results($query);

        $labels = [];
        $downloads = [];
        $streams = [];

        foreach ($data as $row) {
            $labels[] = $row->stat_date;
            $downloads[] = intval($row->total_downloads);
            $streams[] = intval($row->total_streams);
        }

        wp_send_json_success([
            'labels' => $labels, 
            'downloads' => $downloads,
            'streams' => $streams
        ]);
    }


    public function render_download_logs()
    {
        global $wpdb;

        $search_user = isset($_GET['user_id']) ? intval($_GET['user_id']) : 0;
        $search_username = isset($_GET['username']) ? sanitize_text_field($_GET['username']) : '';
        $search_server = isset($_GET['server_id']) ? intval($_GET['server_id']) : 0;
        $search_ip = isset($_GET['ip']) ? sanitize_text_field($_GET['ip']) : '';
        $page = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1;
        $per_page = 50;

        if (!empty($search_username)) {
            $user_obj = get_user_by('login', $search_username);
            if (!$user_obj) {
                $user_obj = get_user_by('email', $search_username);
            }
            $search_user = $user_obj ? $user_obj->ID : -1; 
        }

        $args = [
            'user_id' => $search_user ?: null,
            'server_id' => $search_server ?: null,
            'ip_address' => $search_ip ?: null,
            'limit' => $per_page,
            'offset' => ($page - 1) * $per_page
        ];

        // محاسبه تعداد کل رکوردها برای صفحه‌بندی
        $logs_table = $wpdb->prefix . 'devora_download_logs';
        $count_where = ["1=1"];
        $count_args = [];
        
        if ($search_user > 0) {
            $count_where[] = "user_id = %d";
            $count_args[] = $search_user;
        } elseif ($search_user === -1) {
            $count_where[] = "0=1";
        }
        if ($search_server > 0) {
            $count_where[] = "server_id = %d";
            $count_args[] = $search_server;
        }
        if (!empty($search_ip)) {
            $count_where[] = "ip_address = %s";
            $count_args[] = $search_ip;
        }

        $count_query = "SELECT COUNT(id) FROM {$logs_table} WHERE " . implode(' AND ', $count_where);
        if (!empty($count_args)) {
            $total_items = (int) $wpdb->get_var($wpdb->prepare($count_query, ...$count_args));
        } else {
            $total_items = (int) $wpdb->get_var($count_query);
        }
        $total_pages = ceil($total_items / $per_page);

        $logs = $this->stats_manager->get_download_logs($args);

        $servers_table = $wpdb->prefix . 'devora_servers';
        $servers = $wpdb->get_results("SELECT id, name FROM {$servers_table}");

        ?>
        <div class="wrap">
            <h1>لاگ دانلودها</h1>

            <form method="get" class="devora-filter-form">
                <input type="hidden" name="page" value="devora-download-logs">
                <input type="number" name="user_id" placeholder="شناسه کاربر" value="<?php echo isset($_GET['user_id']) ? esc_attr($_GET['user_id']) : ''; ?>" style="width: 100px;">
                
                <select name="server_id">
                    <option value="">همه سرورها</option>
                    <?php foreach ($servers as $srv): ?>
                        <option value="<?php echo esc_attr($srv->id); ?>" <?php selected($search_server, $srv->id); ?>>
                            <?php echo esc_html($srv->name); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                
                <input type="text" name="ip" placeholder="آدرس IP" value="<?php echo esc_attr($search_ip); ?>">
                <input type="text" name="username" placeholder="نام کاربری (یا ایمیل)" value="<?php echo esc_attr($search_username); ?>">
                
                <button type="submit" class="button">فیلتر</button>
                <button type="button" class="button" id="devora-export-csv">خروجی CSV</button>
            </form>

            <table class="widefat" style="margin-top: 15px;">
                <thead>
                    <tr>
                        <th style="display: none;">شناسه</th>
                        <th>نوع</th>
                        <th>تاریخ</th>
                        <th>کاربر</th>
                        <th>سرور</th>
                        <th>فایل</th>
                        <th>حجم</th>
                        <th>آی‌پی</th>
                        <th>وضعیت</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                        <tr><td colspan="8">لاگی یافت نشد</td></tr>
                    <?php else: ?>
                        <?php foreach ($logs as $log): 
                            $is_stream = (isset($log['req_type']) && $log['req_type'] === 'stream');
                            $type_label = $is_stream ? 'استریم' : 'دانلود';
                        ?>
                            <tr>
                                <td style="display: none;" data-id="<?php echo esc_attr($log['id']); ?>"><?php echo esc_html($log['id']); ?></td>
                                <td><span class="badge <?php echo $is_stream ? 'badge-stream' : 'badge-download'; ?>"><?php echo esc_html($type_label); ?></span></td>
                                <td dir="ltr" style="text-align: right;"><?php echo esc_html(wp_date('Y/m/d H:i:s', strtotime($log['created_at']))); ?></td>
                                <td><?php echo esc_html($log['user_display'] ?? 'مهمان'); ?></td>
                                <td><?php echo esc_html($log['server_name'] ?? 'نامشخص'); ?></td>
                                <td><?php echo esc_html(basename($log['file_path'])); ?></td>
                                <td><?php echo esc_html(size_format($log['file_size'])); ?></td>
                                <td><?php echo esc_html($log['ip_address']); ?></td>
                                <td><?php echo esc_html($log['status']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <?php if ($total_pages > 1): ?>
                <div class="tablenav">
                    <div class="tablenav-pages">
                        <?php 
                        $max_links = 5;
                        $start_page = max(1, $page - floor($max_links / 2));
                        $end_page = min($total_pages, $start_page + $max_links - 1);

                        if ($end_page - $start_page < $max_links - 1) {
                            $start_page = max(1, $end_page - $max_links + 1);
                        }
                        
                        if ($page > 1): ?>
                            <a class="button" href="<?php echo esc_url(add_query_arg('paged', 1)); ?>">اولین</a>
                            <a class="button" href="<?php echo esc_url(add_query_arg('paged', $page - 1)); ?>">&laquo; قبلی</a>
                        <?php endif; ?>
                        
                        <?php for ($i = $start_page; $i <= $end_page; $i++): 
                            $btn_class = ($i === $page) ? 'button button-primary' : 'button';
                        ?>
                            <a class="<?php echo $btn_class; ?>" href="<?php echo esc_url(add_query_arg('paged', $i)); ?>"><?php echo $i; ?></a>
                        <?php endfor; ?>
                        
                        <?php if ($page < $total_pages): ?>
                            <a class="button" href="<?php echo esc_url(add_query_arg('paged', $page + 1)); ?>">بعدی &raquo;</a>
                            <a class="button" href="<?php echo esc_url(add_query_arg('paged', $total_pages)); ?>">آخرین</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <script>
            jQuery('#devora-export-csv').on('click', function() {
                const params = new URLSearchParams(window.location.search);
                params.set('action', 'devora_export_logs');
                params.set('nonce', devoraStats.nonce);
                window.location.href = devoraStats.ajax + '?' + params.toString();
            });
        </script>
        <?php
    }

    public function ajax_export_logs()
    {
        check_ajax_referer('devora_stats', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_die('دسترسی غیرمجاز');
        }

        set_time_limit(0);

        $search_user = isset($_GET['user_id']) ? intval($_GET['user_id']) : null;
        $search_username = isset($_GET['username']) ? sanitize_text_field($_GET['username']) : '';

        if (!empty($search_username)) {
            $user_obj = get_user_by('login', $search_username);
            if (!$user_obj) {
                $user_obj = get_user_by('email', $search_username);
            }
            $search_user = $user_obj ? $user_obj->ID : -1;
        }

        $args = [
            'user_id' => $search_user,
            'server_id' => isset($_GET['server_id']) ? intval($_GET['server_id']) : null,
            'ip_address' => isset($_GET['ip']) ? sanitize_text_field($_GET['ip']) : null
        ];

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=devora-logs-' . date('Y-m-d') . '.csv');

        $output = fopen('php://output', 'w');
        fputs($output, $bom = (chr(0xEF) . chr(0xBB) . chr(0xBF)));
        fputcsv($output, ['ID','Type','Date','User','Server','File','Size','IP','Status']);

        $limit = 1000;
        $offset = 0;

        while (true) {
            $chunk = $this->stats_manager->get_download_logs(array_merge($args, ['limit' => $limit, 'offset' => $offset]));
            if (empty($chunk)) {
                break;
            }

            foreach ($chunk as $log) {
                $type_label = (isset($log['req_type']) && $log['req_type'] === 'stream') ? 'استریم' : 'دانلود';

                fputcsv($output, [
                    $log['id'],
                    $type_label,
                    $log['created_at'],
                    $this->escape_csv_value($log['user_display'] ?? 'مهمان'),
                    $log['server_name'] ?? 'نامشخص',
                    $this->escape_csv_value(basename($log['file_path'])), 
                    $log['file_size'],
                    $log['ip_address'],
                    $log['status']
                ]);
            }
            $offset += $limit;
            ob_flush();
            flush();
        }

        fclose($output);
        exit;
    }
}
