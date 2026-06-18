<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * صفحه تنظیمات افزونه در پیشخوان وردپرس
 */
class GRB_Admin {

    public static function init(): void {
        // priority 20 برای اطمینان از اینکه بعد از گیفت‌کارت (که priority 10 پیش‌فرض را دارد) اجرا شود
        add_action( 'admin_menu',            [ __CLASS__, 'menu' ], 20 );
        add_action( 'admin_init',            [ __CLASS__, 'register_settings' ] );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
        add_action( 'admin_post_grb_set_webhook',     [ __CLASS__, 'action_set_webhook' ] );
        add_action( 'admin_post_grb_toggle_text_buttons', [ __CLASS__, 'action_toggle_text_buttons' ] );
        add_action( 'admin_post_grb_set_button_mode',     [ __CLASS__, 'action_set_button_mode' ] );
        add_action( 'admin_post_grb_check_webhook',   [ __CLASS__, 'action_check_webhook' ] );
        add_action( 'admin_post_grb_test_bot',        [ __CLASS__, 'action_test_bot' ] );
        add_action( 'admin_post_grb_test_send',       [ __CLASS__, 'action_test_send' ] );
        add_action( 'admin_post_grb_run_polling',     [ __CLASS__, 'action_run_polling' ] );
        add_action( 'admin_post_grb_reset_offset',    [ __CLASS__, 'action_reset_offset' ] );
        add_action( 'admin_post_grb_start_loop',      [ __CLASS__, 'action_start_loop' ] );
        add_action( 'admin_post_grb_stop_loop',       [ __CLASS__, 'action_stop_loop' ] );
        add_action( 'admin_post_grb_regen_secret',    [ __CLASS__, 'action_regen_secret' ] );
        add_action( 'admin_post_grb_broadcast',       [ __CLASS__, 'action_broadcast_start' ] );
        add_action( 'admin_post_grb_broadcast_stop',  [ __CLASS__, 'action_broadcast_stop' ] );
        add_action( 'admin_post_grb_groupcast_refresh', [ __CLASS__, 'action_groupcast_refresh' ] );
        add_action( 'admin_post_grb_groupcast',         [ __CLASS__, 'action_groupcast_start' ] );
        add_action( 'admin_post_grb_groupcast_stop',    [ __CLASS__, 'action_groupcast_stop' ] );
        add_action( 'admin_post_grb_groupjoin_refresh', [ __CLASS__, 'action_groupjoin_refresh' ] );
        add_action( 'admin_post_grb_groupjoin',         [ __CLASS__, 'action_groupjoin_start' ] );
        add_action( 'admin_post_grb_groupjoin_stop',    [ __CLASS__, 'action_groupjoin_stop' ] );
        add_action( 'admin_post_grb_groupharvest_scan', [ __CLASS__, 'action_groupharvest_scan' ] );
        add_action( 'admin_post_grb_groupharvest',      [ __CLASS__, 'action_groupharvest_start' ] );
        add_action( 'admin_post_grb_groupharvest_stop', [ __CLASS__, 'action_groupharvest_stop' ] );
        add_action( 'admin_post_grb_groupharvest_resume',[ __CLASS__, 'action_groupharvest_resume_now' ] );
        add_action( 'admin_post_grb_groupharvest_reset',[ __CLASS__, 'action_groupharvest_reset' ] );
        add_action( 'admin_post_grb_groupwelcome_save', [ __CLASS__, 'action_groupwelcome_save' ] );
        add_action( 'admin_post_grb_self_sendcode',     [ __CLASS__, 'action_self_sendcode' ] );
        add_action( 'admin_post_grb_self_signin',       [ __CLASS__, 'action_self_signin' ] );
        add_action( 'admin_post_grb_self_activate',     [ __CLASS__, 'action_self_activate' ] );
        add_action( 'admin_post_grb_self_delete',       [ __CLASS__, 'action_self_delete' ] );
        add_action( 'admin_post_grb_self_rename',       [ __CLASS__, 'action_self_rename' ] );
        add_action( 'admin_post_grb_wallet_adjust',   [ __CLASS__, 'action_wallet_adjust' ] );
        add_action( 'admin_post_grb_set_discount',    [ __CLASS__, 'action_set_discount' ] );
        add_action( 'admin_post_grb_save_bulk_tiers', [ __CLASS__, 'action_save_bulk_tiers' ] );
        add_action( 'admin_post_grb_unsuspend_save',  [ __CLASS__, 'action_unsuspend_save_settings' ] );
        add_action( 'admin_post_grb_unsuspend_status',[ __CLASS__, 'action_unsuspend_status' ] );
        add_action( 'admin_post_grb_unsuspend_refund',[ __CLASS__, 'action_unsuspend_refund' ] );
        add_action( 'admin_post_grb_vnumber_save',   [ __CLASS__, 'action_vnumber_save_settings' ] );
        add_action( 'admin_post_grb_vnumber_deliver',[ __CLASS__, 'action_vnumber_deliver' ] );
        add_action( 'admin_post_grb_vnumber_status', [ __CLASS__, 'action_vnumber_status' ] );
        add_action( 'admin_post_grb_vnumber_refund', [ __CLASS__, 'action_vnumber_refund' ] );
        add_action( 'admin_post_grb_chlock_save',    [ __CLASS__, 'action_chlock_save' ] );
        add_action( 'admin_post_grb_chlock_reset',   [ __CLASS__, 'action_chlock_reset' ] );
        add_action( 'admin_post_grb_rubino_save',    [ __CLASS__, 'action_rubino_save' ] );
        add_action( 'admin_post_grb_rubino_sendcode',[ __CLASS__, 'action_rubino_sendcode' ] );
        add_action( 'admin_post_grb_rubino_signin',  [ __CLASS__, 'action_rubino_signin' ] );
        add_action( 'admin_post_grb_rubino_logout',  [ __CLASS__, 'action_rubino_logout' ] );
        add_action( 'admin_post_grb_rubino_refreshmembers', [ __CLASS__, 'action_rubino_refresh_members' ] );
        add_action( 'admin_post_grb_rubino_conntest',[ __CLASS__, 'action_rubino_conntest' ] );

        // cron برای polling fallback
        add_action( 'grb_polling_cron', [ __CLASS__, 'cron_polling' ] );

        // ── auto-poll on admin page load ──
        add_action( 'admin_init', [ __CLASS__, 'maybe_auto_poll' ] );

        // ── watchdog: اگه حلقه قطع شد، خودش رو ری‌استارت می‌کنه ──
        add_action( 'init', [ __CLASS__, 'watchdog_loop' ] );
    }

    /**
     * watchdog: چک می‌کنه حلقه‌ی polling کار می‌کنه یا نه
     * اگه بیش از ۶۰ ثانیه از آخرین heartbeat گذشته، دوباره trigger می‌کنه
     */
    public static function watchdog_loop(): void {
        if ( ! get_option('grb_loop_enabled', 0) ) return;
        if ( ! get_option('grb_polling_enabled', 0) ) return;
        $last_hb = (int) get_option('grb_loop_last_heartbeat', 0);
        if ( time() - $last_hb < 60 ) return; // حلقه فعاله

        // حلقه قطع شده — restart
        GRB_Database::log( null, 'in', 'watchdog_restart_loop', ['last_hb'=>$last_hb] );
        self::trigger_loopback_async();
    }

    public static function maybe_auto_poll(): void {
        if ( ! get_option('grb_polling_enabled', 0) ) return;
        $last = (int) get_option('grb_polling_last_run', 0);
        // کاهش از ۲۰ ثانیه به ۵ ثانیه برای پاسخ سریع‌تر
        if ( time() - $last < 5 ) return;
        update_option('grb_polling_last_run', time());
        // در background اجرا کن تا UI کند نشه
        try {
            @set_time_limit( 30 );
            self::do_polling( 20 );  // ۲۰ ثانیه burst اگه پیام گرفتیم
        } catch ( Throwable $e ) {}
    }

    public static function action_reset_offset(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_reset_offset');
        delete_option('grb_polling_offset');
        self::redirect_back('✅ offset پاک شد — polling از ابتدا شروع می‌کنه', 'success');
    }

    /** هدر یکپارچه برای همه صفحه‌های فرعی */
    private static function page_header( string $icon, string $title, string $subtitle = '' ): void {
        echo '<div class="grb-admin-wrap"><div class="grb-inner grb-inner--head">';
        echo '<div class="grb-header">';
        echo '<div class="grb-header-icon">' . $icon . '</div>';
        echo '<div class="grb-header-title">';
        echo '<h1>' . esc_html($title) . '</h1>';
        if ( $subtitle ) echo '<span>' . esc_html($subtitle) . '</span>';
        echo '</div></div>';
        echo '</div></div>';
    }

    public static function enqueue_assets( string $hook ): void {
        global $plugin_page;
        // روی همه صفحات grb-* بارگذاری شود (پوسته سفید یکپارچه)
        if ( strpos( (string) ( $plugin_page ?? '' ), 'grb-' ) !== 0 ) return;

        $base = plugin_dir_url( dirname(__FILE__) );
        $ver  = class_exists('GRB_Admin_UI') ? GRB_Admin_UI::ASSET_VER : '2.0.0';
        wp_enqueue_style(  'grb-admin-css', $base . 'assets/css/grb-admin.css', [], $ver );
        wp_enqueue_script( 'grb-admin-js',  $base . 'assets/js/grb-admin.js',  [], $ver, true );
    }

    public static function menu(): void {
        // ─── مسیر اول: اگر افزونه گیفت‌کارت نصب است، منو را زیر آن قرار می‌دهیم ───
        // ─── ربات روبیکا منوی اصلی مستقل خودش رو داره ───
        add_menu_page(
            'ربات روبیکا',
            '🤖 ربات روبیکا',
            'manage_options',
            'grb-settings',
            [ __CLASS__, 'render_page' ],
            'dashicons-format-chat',
            27
        );
        add_submenu_page(
            'grb-settings',
            'تنظیمات ربات روبیکا',
            '⚙️ تنظیمات',
            'manage_options',
            'grb-settings',
            [ __CLASS__, 'render_page' ]
        );
        add_submenu_page(
            'grb-settings',
            'پیام انبوه روبیکا',
            '📢 پیام انبوه',
            'manage_options',
            'grb-broadcast',
            [ __CLASS__, 'render_broadcast_page' ]
        );
        add_submenu_page(
            'grb-settings',
            'حساب‌های سلف روبیکا',
            '🪪 حساب‌های سلف',
            'manage_options',
            'grb-rubino-accounts',
            [ __CLASS__, 'render_self_page' ]
        );
        add_submenu_page(
            'grb-settings',
            'انتشار در گروه‌ها',
            '📣 انتشار در گروه‌ها',
            'manage_options',
            'grb-groupcast',
            [ __CLASS__, 'render_groupcast_page' ]
        );
        add_submenu_page(
            'grb-settings',
            'افزودن به گروه‌ها',
            '➕ افزودن به گروه‌ها',
            'manage_options',
            'grb-groupjoin',
            [ __CLASS__, 'render_groupjoin_page' ]
        );
        add_submenu_page(
            'grb-settings',
            'پیوستن از کانال',
            '🔗 پیوستن از کانال',
            'manage_options',
            'grb-groupharvest',
            [ __CLASS__, 'render_groupharvest_page' ]
        );
        add_submenu_page(
            'grb-settings',
            'کیف پول کاربران',
            '💰 کیف پول کاربران',
            'manage_options',
            'grb-wallet',
            [ __CLASS__, 'render_wallet_page' ]
        );
        add_submenu_page(
            'grb-settings',
            'درخواست‌های رفع تعلیق',
            '🔓 رفع تعلیق',
            'manage_options',
            'grb-unsuspend',
            [ __CLASS__, 'render_unsuspend_page' ]
        );
        add_submenu_page(
            'grb-settings',
            'درخواست‌های شماره مجازی',
            '📱 شماره مجازی',
            'manage_options',
            'grb-vnumber',
            [ __CLASS__, 'render_vnumber_page' ]
        );
        add_submenu_page(
            'grb-settings',
            'قفل کانال',
            '🔒 قفل کانال',
            'manage_options',
            'grb-chlock',
            [ __CLASS__, 'render_chlock_page' ]
        );
        add_submenu_page(
            'grb-settings',
            'روبینو دانلودر',
            '🎬 روبینو دانلودر',
            'manage_options',
            'grb-rubino',
            [ __CLASS__, 'render_rubino_page' ]
        );

        add_submenu_page(
            'grb-settings',
            'اشتراک‌های روبینو',
            '💳 اشتراک‌های روبینو',
            'manage_options',
            'grb-rubino-subs',
            [ __CLASS__, 'render_rubino_subs_page' ]
        );

        add_action( 'admin_post_grb_rubino_grant_sub',  [ __CLASS__, 'action_rubino_grant_sub' ] );
        add_action( 'admin_post_grb_rubino_revoke_sub', [ __CLASS__, 'action_rubino_revoke_sub' ] );
    }

    public static function register_settings(): void {
        register_setting( 'grb_settings', 'grb_bot_token',        [ 'sanitize_callback'=>'sanitize_text_field' ] );
        register_setting( 'grb_settings', 'grb_welcome_text',     [ 'sanitize_callback'=>'sanitize_textarea_field' ] );
        register_setting( 'grb_settings', 'grb_admin_chat_ids',   [ 'sanitize_callback'=>'sanitize_text_field' ] );
        register_setting( 'grb_settings', 'grb_notify_new_user',  [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_notify_new_trial', [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_support_username', [ 'sanitize_callback'=>'sanitize_text_field' ] );
        register_setting( 'grb_settings', 'grb_support_message',  [ 'sanitize_callback'=>'sanitize_textarea_field' ] );
        register_setting( 'grb_settings', 'grb_download_message', [ 'sanitize_callback'=>'sanitize_textarea_field' ] );
        register_setting( 'grb_settings', 'grb_download_link_message', [ 'sanitize_callback'=>'sanitize_textarea_field' ] );
        register_setting( 'grb_settings', 'grb_faq_message',      [ 'sanitize_callback'=>'sanitize_textarea_field' ] );
        register_setting( 'grb_settings', 'grb_trial_enabled',    [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_vpn_features_enabled', [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_numlookup_enabled',    [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_truecaller_token',    [ 'sanitize_callback'=>'sanitize_text_field' ] );
        register_setting( 'grb_settings', 'grb_enable_logs',      [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_debug_log_updates', [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_fastlane_enabled',  [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_fastlane_mode',     [ 'sanitize_callback'=>function( $v ){ return $v === 'exit' ? 'exit' : 'continue'; } ] );
        // رفرال
        register_setting( 'grb_settings', 'grb_referral_enabled', [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_referral_threshold', [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_bot_username',     [
            'sanitize_callback' => function( $v ) { return trim( (string)$v, '@ ' ); },
        ]);
        register_setting( 'grb_settings', 'grb_referral_promo',   [ 'sanitize_callback'=>'sanitize_textarea_field' ] );
        register_setting( 'grb_settings', 'grb_referral_intro_alt', [ 'sanitize_callback'=>'sanitize_textarea_field' ] );
        register_setting( 'grb_settings', 'grb_referral_promo_alt', [ 'sanitize_callback'=>'sanitize_textarea_field' ] );

        // ─── تنظیمات سهمیه روبینو ────────────────────────────────────────
        register_setting( 'grb_settings', 'grb_rubino_daily_limit',      [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_rubino_invite_for_unlock',[ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_rubino_invite_reward_days',[ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_rubino_sub_price',        [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_rubino_sub_days',         [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_rubino_sub_enabled',      [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_rubino_invite_enabled',   [ 'sanitize_callback'=>'absint' ] );

        // پنهان‌کردن دکمه‌های ربات
        register_setting( 'grb_settings', 'grb_hidden_bot_buttons', [
            'sanitize_callback' => function( $val ) {
                // مقدار واقعی از آرایه چک‌باکس‌ها می‌آید
                $selected = isset($_POST['grb_hidden_btn']) && is_array($_POST['grb_hidden_btn'])
                    ? $_POST['grb_hidden_btn']
                    : [];
                $allowed = [
                    'm:shop','m:trial','m:orders','m:referral','m:wallet',
                    'm:support','m:other','m:download','m:faq','m:channel',
                    'm:shop:vpn','m:shop:smm','m:shop:trial',
                    'm:shop:vnumber','m:shop:unsuspend',
                    'admin:service_report','admin:top',
                ];
                $clean = array_intersect( array_map('sanitize_text_field', $selected), $allowed );
                return implode(',', $clean);
            }
        ]);

        // چیدمانِ منوی اصلی (قابل‌ویرایش از همین صفحه) — به‌صورت JSON ذخیره می‌شود
        register_setting( 'grb_settings', 'grb_main_menu_layout', [
            'sanitize_callback' => function( $val ) {
                $rows_in = ( isset($_POST['grb_menu_row']) && is_array($_POST['grb_menu_row']) ) ? $_POST['grb_menu_row'] : null;
                $ord_in  = ( isset($_POST['grb_menu_ord']) && is_array($_POST['grb_menu_ord']) ) ? $_POST['grb_menu_ord']  : [];

                // اگر فیلدهای ویرایشگر ارسال نشده‌اند، مقدار قبلی را دست‌نخورده نگه دار
                if ( $rows_in === null ) {
                    return is_string($val) ? $val : get_option('grb_main_menu_layout', '');
                }

                $known = class_exists('GRB_Bot') ? array_keys( GRB_Bot::menu_button_catalog() ) : [];

                $buckets = [];
                foreach ( $known as $key ) {
                    $r = isset($rows_in[$key]) ? max(0, (int) $rows_in[$key]) : 0;
                    if ( $r <= 0 ) continue; // ردیف ۰ یا خالی = حذف از منو
                    $o = isset($ord_in[$key]) ? (int) $ord_in[$key] : 0;
                    $buckets[$r][] = [ 'k' => $key, 'o' => $o ];
                }
                ksort( $buckets );

                $layout = [];
                foreach ( $buckets as $items ) {
                    usort( $items, function( $a, $b ) {
                        if ( $a['o'] === $b['o'] ) return strcmp($a['k'], $b['k']);
                        return $a['o'] <=> $b['o'];
                    } );
                    $layout[] = array_map( function( $i ) { return $i['k']; }, $items );
                }

                return wp_json_encode( $layout, JSON_UNESCAPED_UNICODE );
            }
        ]);

        // اینستاگرام دانلودر
        register_setting( 'grb_settings', 'grb_instagram_enabled',        [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_instagram_rapidapi_key',   [ 'sanitize_callback'=>'sanitize_text_field' ] );
        register_setting( 'grb_settings', 'grb_instagram_use_rubino_quota', [ 'sanitize_callback'=>'absint' ] );

        register_setting( 'grb_settings', 'grb_gm_enabled',     [ 'sanitize_callback'=>'absint' ] );
        register_setting( 'grb_settings', 'grb_gm_fun_enabled', [ 'sanitize_callback'=>'absint' ] );

        register_setting( 'grb_polling',  'grb_polling_enabled',  [
            'sanitize_callback' => function( $v ) {
                $v = absint( $v );
                if ( $v && ! wp_next_scheduled('grb_polling_cron') ) {
                    wp_schedule_event( time() + 30, 'grb_every_minute', 'grb_polling_cron' );
                } elseif ( ! $v ) {
                    wp_clear_scheduled_hook('grb_polling_cron');
                }
                return $v;
            },
        ]);

        if ( ! get_option('grb_webhook_secret') ) {
            update_option( 'grb_webhook_secret', wp_generate_password(40, false, false) );
        }

        add_filter( 'cron_schedules', function( $s ) {
            $s['grb_every_minute'] = [ 'interval' => 60, 'display' => 'هر دقیقه' ];
            return $s;
        });
    }

    public static function render_page(): void {
        if ( ! current_user_can('manage_options') ) return;

        $token       = get_option('grb_bot_token', '');
        $webhook_url = GRB_Webhook::get_webhook_url();
        $current_url = get_option('grb_webhook_current', '');
        $bot_info    = get_transient('grb_bot_info');
        $bot_raw     = get_transient('grb_bot_raw');

        // URL تریگر خارجی polling — همیشه تعریف شود (قبلاً فقط داخل شرط polling تعریف می‌شد
        // و بخش «راه‌حل cron هاست‌های ایرانی» با polling خاموش، PHP warning می‌داد)
        $secret   = get_option('grb_webhook_secret', '');
        $cron_url = rest_url( GRB_REST_NS . '/cron/' . $secret );

        ?>
        <div class="grb-admin-wrap">
        <div class="grb-inner">

            <?php /* ── Header ── */ ?>
            <div class="grb-header">
                <div class="grb-header-icon">🤖</div>
                <div class="grb-header-title">
                    <h1>ربات روبیکا</h1>
                    <span>مدیریت و تنظیمات افزونه گیفت‌کارت</span>
                </div>
            </div>

            <?php if ( isset($_GET['msg']) ): ?>
                <div class="notice notice-<?php echo esc_attr($_GET['type'] ?? 'info'); ?> is-dismissible">
                    <p><?php echo esc_html( wp_unslash( $_GET['msg'] ) ); ?></p>
                </div>
            <?php endif; ?>

            <div class="grb-section-title">تنظیمات اصلی</div>
            <form method="post" action="options.php">
                <?php settings_fields('grb_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th><label for="grb_bot_token">توکن ربات روبیکا</label></th>
                        <td>
                            <input type="text" id="grb_bot_token" name="grb_bot_token"
                                value="<?php echo esc_attr($token); ?>"
                                class="regular-text ltr" dir="ltr" style="width:100%;max-width:600px"
                                placeholder="مثلاً: BOTabcdef:xxxxxxxxxxxx">
                            <p class="description">از @BotFather در روبیکا بگیرید.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_welcome_text">پیام خوش‌آمد</label></th>
                        <td>
                            <textarea id="grb_welcome_text" name="grb_welcome_text"
                                rows="3" class="large-text"><?php echo esc_textarea( get_option('grb_welcome_text','') ); ?></textarea>
                            <p class="description">یک خط معرفی فروشگاه که زیر «خوش آمدید» نمایش داده می‌شود.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_admin_chat_ids">chat_id ادمین‌های ربات</label></th>
                        <td>
                            <input type="text" id="grb_admin_chat_ids" name="grb_admin_chat_ids"
                                value="<?php echo esc_attr( get_option('grb_admin_chat_ids','') ); ?>"
                                class="regular-text ltr" dir="ltr" style="width:100%;max-width:600px"
                                placeholder="b0Gqgxj0dJl05654a61efe31772a35af,b0XYZ...">
                            <p class="description">
                                chat_id کاربرانی که می‌توانند پنل آمار و مدیریت داخل ربات را ببینند.<br>
                                چند chat_id با کاما (<code>,</code>) جدا کنید. برای دیدن chat_id خودتان، در روبیکا یک پیام به ربات بفرستید و در بخش «آخرین لاگ‌ها» پایین این صفحه آن را پیدا کنید.<br>
                                ادمین‌ها با دستور <code>/admin</code> یا <code>/stats</code> در ربات به آمار دسترسی دارند.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th>اعلان‌های لحظه‌ای</th>
                        <td>
                            <label style="display:block;margin-bottom:6px">
                                <input type="checkbox" name="grb_notify_new_user" value="1"
                                    <?php checked( 1, get_option('grb_notify_new_user', 0) ); ?>>
                                اعلان «کاربر جدید» (وقتی کاربری برای اولین بار /start می‌زند)
                            </label>
                            <label style="display:block;margin-bottom:6px">
                                <input type="checkbox" name="grb_notify_new_trial" value="1"
                                    <?php checked( 1, get_option('grb_notify_new_trial', 0) ); ?>>
                                اعلان «کانفیگ تست جدید» (وقتی کاربری کانفیگ تست رایگان می‌گیرد)
                            </label>
                            <p class="description">اعلان فروش موفق همیشه ارسال می‌شود.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_support_username">آی‌دی پشتیبانی</label></th>
                        <td>
                            <input type="text" id="grb_support_username" name="grb_support_username"
                                value="<?php echo esc_attr( get_option('grb_support_username','') ); ?>"
                                class="regular-text ltr" dir="ltr" placeholder="@support_username">
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_support_message">متن پشتیبانی</label></th>
                        <td>
                            <textarea id="grb_support_message" name="grb_support_message"
                                rows="4" class="large-text"><?php echo esc_textarea( get_option('grb_support_message','') ); ?></textarea>
                            <p class="description">متن کامل پیامی که با کلیک روی «🎧 پشتیبانی» نمایش داده می‌شود. اگه خالی باشه، متن پیش‌فرض نمایش داده می‌شود.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label>تیکت‌های پشتیبانی</label></th>
                        <td>
                            <?php
                            if ( class_exists('GRB_Database') ) {
                                $open_tickets = GRB_Database::get_open_tickets_for_admin();
                                $count = count($open_tickets);
                                if ( $count > 0 ) {
                                    echo '<p><strong style="color:#d63638;">⚠️ ' . $count . ' تیکت باز</strong> در انتظار پاسخ</p>';
                                    echo '<p class="description">برای پاسخ، از پنل ادمین ربات روبیکا استفاده کنید (دکمه «🎫 تیکت‌های پشتیبانی»).</p>';
                                } else {
                                    echo '<p style="color:#00a32a;">✅ هیچ تیکت بازی وجود ندارد.</p>';
                                }
                            }
                            ?>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_download_message">📱 متن معرفی دانلود اپ</label></th>
                        <td>
                            <textarea id="grb_download_message" name="grb_download_message"
                                rows="5" class="large-text" dir="rtl"><?php echo esc_textarea( get_option('grb_download_message','') ); ?></textarea>
                            <p class="description">متن معرفی که بالای دکمه‌ی «📲 دانلود اپلیکیشن» نمایش داده می‌شود. اگه خالی باشه، متن پیش‌فرض نمایش داده می‌شود.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_download_link_message">🔗 متن لینک دانلود</label></th>
                        <td>
                            <textarea id="grb_download_link_message" name="grb_download_link_message"
                                rows="6" class="large-text" dir="rtl"><?php echo esc_textarea( get_option('grb_download_link_message','') ); ?></textarea>
                            <p class="description">متنی که پس از کلیک روی دکمه‌ی «📲 دانلود اپلیکیشن» برای کاربر ارسال می‌شود. لینک مستقیم و لینک آموزش را اینجا بنویسید. اگه خالی باشه، لینک پیش‌فرض ارسال می‌شود.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_faq_message">❓ سوالات متداول</label></th>
                        <td>
                            <textarea id="grb_faq_message" name="grb_faq_message"
                                rows="14" class="large-text" dir="rtl"><?php echo esc_textarea( get_option('grb_faq_message','') ); ?></textarea>
                            <p class="description">متن کامل سوالات متداول که با کلیک روی «❓ سوالات متداول» نمایش داده می‌شود. اگه خالی باشه، متن پیش‌فرض (با ۸ سوال آماده) نمایش داده می‌شود.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>کانفیگ تست</th>
                        <td>
                            <label>
                                <input type="checkbox" name="grb_trial_enabled" value="1"
                                    <?php checked( 1, get_option('grb_trial_enabled', 1) ); ?>>
                                فعال‌سازی دکمه «🧪 کانفیگ رایگان»
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th>بخش‌های VPN / کانفیگ</th>
                        <td>
                            <label>
                                <input type="checkbox" name="grb_vpn_features_enabled" value="1"
                                    <?php checked( 1, get_option('grb_vpn_features_enabled', 1) ); ?>>
                                نمایش موضوعات کانفیگ در «تیکت‌ها» و «دعوت دوستان»
                            </label>
                            <p class="description">
                                با غیرفعال کردن این گزینه: دستهٔ «🔐 سفارشات VPN» از منوی تیکت حذف می‌شود و
                                بخش «دعوت دوستان» به‌جای متن کانفیگ، متن جایگزین (مربوط به سایر امکانات ربات) را نمایش می‌دهد.
                                برای نمایش مجدد، دوباره تیک بزنید و ذخیره کنید.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th>مزاحم‌یاب</th>
                        <td>
                            <label>
                                <input type="checkbox" name="grb_numlookup_enabled" value="1"
                                    <?php checked( 1, get_option('grb_numlookup_enabled', 1) ); ?>>
                                نمایش دکمهٔ «🔎 مزاحم‌یاب» در «⚙️ سایر خدمات»
                            </label>
                            <p class="description">
                                کاربر شماره را وارد می‌کند؛ اگر توکن Truecaller تنظیم شده باشد، اسم و اطلاعات صاحب شماره از پایگاه داده Truecaller نمایش داده می‌شود. در غیر این صورت لینک مشاهدهٔ شماره در تلگرام و واتساپ ارسال می‌شود.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th>توکن Truecaller</th>
                        <td>
                            <input type="text" name="grb_truecaller_token" class="regular-text"
                                value="<?php echo esc_attr( get_option('grb_truecaller_token', '') ); ?>"
                                placeholder="installationId از اپ Truecaller">
                            <p class="description">
                                برای دریافت توکن، <a href="https://github.com/sumithemmadi/truecallerjs" target="_blank">truecallerjs</a> را نصب کرده و دستور <code>truecallerjs --login</code> را اجرا کنید.
                                سپس <code>installationId</code> از فایل <code>~/.truecallerjs/config.json</code> را اینجا وارد کنید.
                                در صورت خالی بودن، فقط لینک‌های تلگرام/واتساپ نمایش داده می‌شوند.
                            </p>
                        </td>
                    </tr>

                    <tr><th colspan="2"><h3 style="margin:20px 0 10px">🧩 چیدمان دکمه‌های منوی اصلی</h3></th></tr>
                    <tr>
                        <th>چیدمان منو</th>
                        <td>
                            <?php
                            // فهرست دکمه‌ها + برچسب‌ها از خودِ ربات
                            $menu_labels = class_exists('GRB_Bot') ? GRB_Bot::menu_button_catalog() : [];
                            // چیدمانِ فعلی → نگاشتِ کلید به (شماره ردیف، ترتیب در ردیف)
                            $cur_layout = class_exists('GRB_Bot') ? GRB_Bot::get_main_menu_layout() : [];
                            $pos = [];
                            foreach ( $cur_layout as $ri => $row ) {
                                foreach ( $row as $oi => $key ) {
                                    $pos[ $key ] = [ 'row' => $ri + 1, 'ord' => $oi + 1 ];
                                }
                            }
                            ?>
                            <p class="description" style="margin-bottom:10px">
                                شماره‌ی «ردیف» و «ترتیب» هر دکمه را تعیین کنید. دکمه‌هایی با شماره‌ی ردیفِ یکسان،
                                در یک ردیف و کنار هم قرار می‌گیرند (به‌ترتیبِ عددِ «ترتیب»). ردیف‌ها از کوچک به بزرگ از بالا به پایین چیده می‌شوند.
                                ردیفِ <code>0</code> یعنی آن دکمه از منو حذف شود.
                            </p>
                            <table class="widefat striped" style="max-width:640px" id="grb-menu-layout-table">
                                <thead>
                                    <tr>
                                        <th style="text-align:right">دکمه</th>
                                        <th style="width:90px;text-align:center">ردیف</th>
                                        <th style="width:90px;text-align:center">ترتیب</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ( $menu_labels as $key => $info ) :
                                    $row_v = isset($pos[$key]) ? (int) $pos[$key]['row'] : 0;
                                    $ord_v = isset($pos[$key]) ? (int) $pos[$key]['ord'] : 1;
                                ?>
                                    <tr>
                                        <td style="text-align:right"><?= esc_html( $info['label'] ) ?>
                                            <code style="opacity:.6;font-size:11px"><?= esc_html($key) ?></code></td>
                                        <td style="text-align:center">
                                            <input type="number" min="0" step="1" class="small-text grb-menu-row"
                                                data-key="<?= esc_attr($key) ?>" data-label="<?= esc_attr($info['label']) ?>"
                                                name="grb_menu_row[<?= esc_attr($key) ?>]" value="<?= esc_attr($row_v) ?>">
                                        </td>
                                        <td style="text-align:center">
                                            <input type="number" min="0" step="1" class="small-text grb-menu-ord"
                                                data-key="<?= esc_attr($key) ?>"
                                                name="grb_menu_ord[<?= esc_attr($key) ?>]" value="<?= esc_attr($ord_v) ?>">
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <input type="hidden" name="grb_main_menu_layout" value="">
                            <p style="margin:14px 0 6px;font-weight:600">پیش‌نمایش زنده:</p>
                            <div id="grb-menu-preview" dir="rtl"
                                style="max-width:360px;background:#0b1220;border:1px solid #243049;border-radius:14px;padding:10px;"></div>
                            <p class="description">پیش‌نمایش بر اساس مقادیرِ بالا به‌روز می‌شود (دکمه‌های پنهان‌شده در بخشِ زیر، اینجا با کم‌رنگی نشان داده می‌شوند).</p>
                            <script>
                            (function(){
                                var table = document.getElementById('grb-menu-layout-table');
                                var preview = document.getElementById('grb-menu-preview');
                                if(!table || !preview) return;
                                function build(){
                                    var rows = {};
                                    table.querySelectorAll('.grb-menu-row').forEach(function(inp){
                                        var r = parseInt(inp.value,10)||0;
                                        if(r<=0) return;
                                        var key = inp.getAttribute('data-key');
                                        var label = inp.getAttribute('data-label');
                                        var ordInp = table.querySelector('.grb-menu-ord[data-key="'+key+'"]');
                                        var o = ordInp ? (parseInt(ordInp.value,10)||0) : 0;
                                        (rows[r]=rows[r]||[]).push({label:label,ord:o});
                                    });
                                    var keys = Object.keys(rows).map(Number).sort(function(a,b){return a-b;});
                                    preview.innerHTML='';
                                    if(!keys.length){ preview.innerHTML='<div style="color:#8aa;padding:8px">— منو خالی است —</div>'; return; }
                                    keys.forEach(function(r){
                                        var items = rows[r].sort(function(a,b){return a.ord-b.ord;});
                                        var rowEl = document.createElement('div');
                                        rowEl.style.cssText='display:flex;gap:6px;margin-bottom:6px;';
                                        items.forEach(function(it){
                                            var b=document.createElement('div');
                                            b.textContent=it.label;
                                            b.style.cssText='flex:1;text-align:center;background:#1c2740;color:#dfe7f5;border:1px solid #2c3a57;border-radius:10px;padding:9px 6px;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;';
                                            rowEl.appendChild(b);
                                        });
                                        preview.appendChild(rowEl);
                                    });
                                }
                                table.addEventListener('input', build);
                                build();
                            })();
                            </script>
                        </td>
                    </tr>

                    <tr><th colspan="2"><h3 style="margin:20px 0 10px">🙈 پنهان‌کردن دکمه‌های ربات</h3></th></tr>
                    <tr>
                        <th>دکمه‌های پنهان</th>
                        <td>
                            <?php
                            $hidden_raw = get_option('grb_hidden_bot_buttons', '');
                            $hidden     = array_filter( array_map('trim', explode(',', $hidden_raw)) );
                            $all_buttons = [
                                // منوی اصلی
                                'm:shop'               => '🛒 سفارش جدید',
                                'm:trial'              => '🧪 کانفیگ رایگان',
                                'm:orders'             => '📦 سفارشات من',
                                'm:referral'           => '🎁 هدایا و دعوت',
                                'm:wallet'             => '💰 کیف پول',
                                'm:support'            => '📞 پشتیبانی',
                                'm:other'              => '⚙️ سایر خدمات',
                                // زیرمنوی ثبت سفارش
                                'm:shop:vpn'           => '├ 🔐 خرید VPN (داخل ثبت سفارش)',
                                'm:shop:smm'           => '├ 🚀 خدمات شبکه‌های اجتماعی (داخل ثبت سفارش)',
                                'm:shop:trial'         => '├ 🧪 کانفیگ رایگان (داخل ثبت سفارش)',
                                'm:shop:vnumber'       => '├ 📱 شماره مجازی (داخل ثبت سفارش)',
                                'm:shop:unsuspend'     => '└ 🔓 رفع تعلیق روبیکا (داخل ثبت سفارش)',
                                // زیرمنوی سایر خدمات
                                'm:download'           => '├ 📱 دانلود اپ (سایر خدمات)',
                                'm:faq'                => '├ ❓ سوالات متداول (سایر خدمات)',
                                'm:channel'            => '└ 📢 کانال اطلاع‌رسانی (سایر خدمات)',
                                // پنل ادمین
                                'admin:service_report' => '📊 گزارش فروش خدمات (پنل ادمین)',
                                'admin:top'            => '🏆 پرفروش‌ترین (پنل ادمین)',
                            ];
                            foreach ( $all_buttons as $key => $label ) :
                                $checked = in_array($key, $hidden, true) ? 'checked' : '';
                            ?>
                            <label style="display:block;margin-bottom:8px;">
                                <input type="checkbox" name="grb_hidden_btn[]" value="<?= esc_attr($key) ?>" <?= $checked ?>>
                                <?= esc_html($label) ?>
                            </label>
                            <?php endforeach; ?>
                            <input type="hidden" name="grb_hidden_bot_buttons" value="">
                            <p class="description">دکمه‌های تیک‌خورده در ربات نمایش داده نمی‌شوند.</p>
                        </td>
                    </tr>

                    <tr><th colspan="2"><h3 style="margin:20px 0 10px">🎁 سیستم دعوت دوستان</h3></th></tr>

                    <tr>
                        <th>فعال‌سازی</th>
                        <td>
                            <label>
                                <input type="checkbox" name="grb_referral_enabled" value="1"
                                    <?php checked( 1, get_option('grb_referral_enabled', 1) ); ?>>
                                سیستم دعوت دوستان فعال باشد
                            </label>
                            <p class="description">با فعال‌سازی، دکمه «🎁 دعوت دوستان» در منو نمایش داده می‌شود.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_referral_threshold">تعداد دعوت لازم</label></th>
                        <td>
                            <input type="number" id="grb_referral_threshold" name="grb_referral_threshold"
                                value="<?php echo esc_attr( get_option('grb_referral_threshold', 3) ); ?>"
                                min="1" max="100" class="small-text">
                            <p class="description">با چند نفر دعوت موفق یک کانفیگ رایگان به کاربر هدیه داده شود.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_bot_username">نام کاربری ربات</label></th>
                        <td>
                            <input type="text" id="grb_bot_username" name="grb_bot_username"
                                value="<?php echo esc_attr( get_option('grb_bot_username','') ); ?>"
                                class="regular-text ltr" dir="ltr" placeholder="NetBox_bot">
                            <p class="description">نام کاربری ربات (بدون @). برای ساخت لینک دعوت استفاده می‌شود: <code class="ltr">https://rubika.ir/USERNAME?start=ref_XXX</code></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_referral_promo">متن تبلیغاتی دعوت</label></th>
                        <td>
                            <textarea id="grb_referral_promo" name="grb_referral_promo"
                                rows="10" class="large-text"><?php echo esc_textarea( get_option('grb_referral_promo','') ); ?></textarea>
                            <p class="description">
                                متنی که بعد از پنل دعوت برای کاربر ارسال می‌شود تا برای دوستانش فوروارد کند.<br>
                                متغیرها: <code>{threshold}</code> = تعداد دعوت لازم، <code>{link}</code> = لینک ربات، <code>{code}</code> = کد دعوت کاربر.<br>
                                اگه خالی باشه، متن پیش‌فرض استفاده می‌شود.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_referral_intro_alt">سرتیتر دعوت (حالت بدون VPN)</label></th>
                        <td>
                            <textarea id="grb_referral_intro_alt" name="grb_referral_intro_alt"
                                rows="4" class="large-text" dir="rtl"><?php echo esc_textarea( get_option('grb_referral_intro_alt','') ); ?></textarea>
                            <p class="description">
                                وقتی «بخش‌های VPN / کانفیگ» خاموش باشد، این متن به‌جای متن کانفیگ در بالای پنل «دعوت دوستان» نمایش داده می‌شود.<br>
                                متغیر: <code>{threshold}</code> = تعداد دعوت لازم. اگه خالی باشه، متن پیش‌فرض (مربوط به جوایز و امکانات ربات) استفاده می‌شود.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_referral_promo_alt">متن تبلیغاتی دعوت (حالت بدون VPN)</label></th>
                        <td>
                            <textarea id="grb_referral_promo_alt" name="grb_referral_promo_alt"
                                rows="10" class="large-text" dir="rtl"><?php echo esc_textarea( get_option('grb_referral_promo_alt','') ); ?></textarea>
                            <p class="description">
                                وقتی «بخش‌های VPN / کانفیگ» خاموش باشد، این متن برای فوروارد به دوستان ارسال می‌شود (به‌جای متن کانفیگ).<br>
                                متغیرها: <code>{threshold}</code>، <code>{link}</code>، <code>{code}</code>. اگه خالی باشه، متن پیش‌فرض (معرفی بازی‌ها، هوش مصنوعی، روبینو و...) استفاده می‌شود.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th>لاگ پیام‌ها</th>
                        <td>
                            <label>
                                <input type="checkbox" name="grb_enable_logs" value="1"
                                    <?php checked( 1, get_option('grb_enable_logs', 1) ); ?>>
                                ثبت لاگ پیام‌ها برای دیباگ (فقط ۱۰۰۰ رکورد آخر نگه داشته می‌شود)
                            </label>
                            <br><br>
                            <label>
                                <input type="checkbox" name="grb_debug_log_updates" value="1"
                                    <?php checked( 1, get_option('grb_debug_log_updates', 0) ); ?>>
                                ثبت کاملِ هر آپدیتِ خام وب‌هوک (raw_update)
                            </label>
                            <p class="description" style="margin-top:6px">
                                ⚠️ فقط هنگام عیب‌یابی روشن کنید. این گزینه روی <strong>هر</strong> پیامِ گروه/خصوصی
                                یک رکوردِ سنگین در دیتابیس می‌نویسد و در گروه‌های شلوغ می‌تواند ربات را کند کند.
                                به‌صورت پیش‌فرض خاموش است و واکنشِ ربات را سریع‌تر نگه می‌دارد.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th>خط سریع (Fast Lane)</th>
                        <td>
                            <label>
                                <input type="checkbox" name="grb_fastlane_enabled" value="1"
                                    <?php checked( 1, get_option('grb_fastlane_enabled', 1) ); ?>>
                                حذفِ فوریِ لینک/یوزرنیم/فوروارد پیش از بارگذاریِ کاملِ وردپرس
                            </label>
                            <p class="description" style="margin-top:6px">
                                نیازمندِ کپیِ فایلِ <code>grb-fastlane.php</code> در پوشه‌ی
                                <code>wp-content/mu-plugins/</code> است؛ بدونِ آن فایل این گزینه اثری ندارد.
                            </p>
                            <p style="margin-top:10px">
                                <label>حالت:
                                    <select name="grb_fastlane_mode">
                                        <?php $fm = get_option('grb_fastlane_mode','continue'); ?>
                                        <option value="continue" <?php selected('continue', $fm); ?>>حذفِ فوری + اخطار (پیشنهادی)</option>
                                        <option value="exit" <?php selected('exit', $fm); ?>>حذفِ فوری، بدونِ اخطار (سریع‌ترین)</option>
                                    </select>
                                </label>
                            </p>
                        </td>
                    </tr>
                </table>

                <hr style="margin:30px 0">
                <h2 class="title">🎬 تنظیمات سهمیه روبینو دانلودر</h2>
                <p class="description" style="margin-bottom:16px">
                    کنترل کنید هر کاربر روزانه چه تعداد دانلود رایگان دارد و برای بیشتر دانلود چه گزینه‌هایی دارد.
                </p>
                <table class="form-table">
                    <tr>
                        <th><label for="grb_rubino_daily_limit">سهمیه روزانه رایگان</label></th>
                        <td>
                            <input type="number" id="grb_rubino_daily_limit" name="grb_rubino_daily_limit"
                                value="<?php echo esc_attr( get_option('grb_rubino_daily_limit', 5) ); ?>"
                                min="0" max="999" style="width:90px">
                            <span> دانلود در روز</span>
                            <p class="description">هر کاربر بدون نیاز به دعوت یا خرید، این تعداد دانلود روزانه دارد. (۰ = همه باید اشتراک بخرند)</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_rubino_invite_for_unlock">دعوت برای آنلاک</label></th>
                        <td>
                            <input type="number" id="grb_rubino_invite_for_unlock" name="grb_rubino_invite_for_unlock"
                                value="<?php echo esc_attr( get_option('grb_rubino_invite_for_unlock', 3) ); ?>"
                                min="1" max="100" style="width:90px">
                            <span> نفر</span>
                            <p class="description">برای دریافت اشتراک رایگان دعوتی، کاربر باید این تعداد نفر را دعوت کند.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_rubino_invite_reward_days">مدت جایزه دعوت</label></th>
                        <td>
                            <input type="number" id="grb_rubino_invite_reward_days" name="grb_rubino_invite_reward_days"
                                value="<?php echo esc_attr( get_option('grb_rubino_invite_reward_days', 7) ); ?>"
                                min="1" max="365" style="width:90px">
                            <span> روز دانلود نامحدود</span>
                            <p class="description">پس از دعوت موفق، این تعداد روز دانلود نامحدود به کاربر داده می‌شود.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>فعال‌سازی سیستم دعوت و اشتراک</th>
                        <td>
                            <label>
                                <input type=\"checkbox\" name=\"grb_rubino_invite_enabled\" value=\"1\"
                                    <?php checked( 1, get_option('grb_rubino_invite_enabled', 1) ); ?>>
                                فعال — کاربران باید دعوت کنند یا اشتراک بخرند
                            </label>
                            <p class=\"description\">
                                ⚠️ با <strong>غیرفعال</strong> کردن این گزینه، همه کاربران بدون هیچ محدودیتی به صورت نامحدود از روبینو دانلودر استفاده می‌کنند.
                                دکمه‌های دعوت و خرید اشتراک نمایش داده نخواهند شد.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th>فعال‌سازی خرید اشتراک</th>
                        <td>
                            <label>
                                <input type="checkbox" name="grb_rubino_sub_enabled" value="1"
                                    <?php checked( 1, get_option('grb_rubino_sub_enabled', 1) ); ?>>
                                فعال — دکمه «💳 خرید اشتراک» در ربات نمایش داده شود
                            </label>
                            <p class="description">برای فعال‌سازی خرید، کد مرچنت زرین‌پال باید در تنظیمات افزونه فروشگاه گیفت‌کارت تنظیم شده باشد.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_rubino_sub_price">قیمت اشتراک</label></th>
                        <td>
                            <input type="number" id="grb_rubino_sub_price" name="grb_rubino_sub_price"
                                value="<?php echo esc_attr( get_option('grb_rubino_sub_price', 29000) ); ?>"
                                min="1000" step="1000" style="width:130px">
                            <span> تومان</span>
                            <p class="description">قیمت اشتراک پرداختی به تومان. از درگاه زرین‌پال (تنظیم‌شده در افزونه فروشگاه) استفاده می‌شود.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_rubino_sub_days">مدت اشتراک</label></th>
                        <td>
                            <input type="number" id="grb_rubino_sub_days" name="grb_rubino_sub_days"
                                value="<?php echo esc_attr( get_option('grb_rubino_sub_days', 30) ); ?>"
                                min="1" max="365" style="width:90px">
                            <span> روز</span>
                            <p class="description">مدت اشتراک خریداری‌شده به روز.</p>
                        </td>
                    </tr>
                </table>

                <hr style="margin:30px 0">
                <h2 class="title">📸 تنظیمات اینستاگرام دانلودر</h2>
                <p class="description" style="margin-bottom:16px">
                    برای دانلود از اینستاگرام به کلید API از <a href="https://rapidapi.com/emadtoranji6/api/instagram-downloader2" target="_blank">RapidAPI</a> نیاز دارید.
                    پلن رایگان برای شروع کافی است.
                </p>
                <table class="form-table">
                    <tr>
                        <th>فعال‌سازی اینستاگرام دانلودر</th>
                        <td>
                            <label>
                                <input type="checkbox" name="grb_instagram_enabled" value="1"
                                    <?php checked( 1, get_option('grb_instagram_enabled', 0) ); ?>>
                                فعال — دکمه «📸 دانلود از اینستاگرام» در ربات نمایش داده شود
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="grb_instagram_rapidapi_key">کلید RapidAPI</label></th>
                        <td>
                            <input type="text" id="grb_instagram_rapidapi_key" name="grb_instagram_rapidapi_key"
                                value="<?php echo esc_attr( get_option('grb_instagram_rapidapi_key', '') ); ?>"
                                class="regular-text ltr" dir="ltr" placeholder="xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx">
                            <p class="description">
                                کلید API را از <a href="https://rapidapi.com/emadtoranji6/api/instagram-downloader2" target="_blank">این صفحه</a> دریافت کنید.
                                از منوی «Subscribe to Test» نسخه رایگان را انتخاب کنید، سپس کلید «X-RapidAPI-Key» را اینجا وارد کنید.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th>محدودیت سهمیه</th>
                        <td>
                            <label>
                                <input type="checkbox" name="grb_instagram_use_rubino_quota" value="1"
                                    <?php checked( 1, get_option('grb_instagram_use_rubino_quota', 1) ); ?>>
                                از سهمیه روبینو دانلودر استفاده شود
                            </label>
                            <p class="description">با فعال بودن این گزینه، کاربران برای دانلود اینستاگرام هم از همان سهمیه روزانه روبینو استفاده می‌کنند.</p>
                        </td>
                    </tr>
                </table>

                <hr style="margin:30px 0">
                <h2 class="title">👥 مدیریت گروه (Bot API)</h2>
                <p class="description" style="margin-bottom:16px">
                    ربات را در گروه <strong>ادمین با دسترسی حذف پیام</strong> کنید، سپس یک مالک داخل گروه «<code>نصب</code>» را بفرستد.
                    تنظیمات (قفل لینک/یوزرنیم/فروارد، افزودن/حذف مالک و ادمین، وضعیت، جوک، چالش) همگی با دستور متنی داخل خود گروه اعمال می‌شوند.
                    برای ارسال پیام به همه‌ی گروه‌های نصب‌شده، در چت خصوصی با ربات دستور <code dir="ltr">/gcast متن</code> را بزنید (فقط ادمین).
                </p>
                <table class="form-table">
                    <tr>
                        <th>فعال‌سازی مدیریت گروه</th>
                        <td>
                            <label>
                                <input type="checkbox" name="grb_gm_enabled" value="1"
                                    <?php checked( 1, get_option('grb_gm_enabled', 1) ); ?>>
                                فعال — ربات دستورات مدیریت گروه را پردازش کند
                            </label>
                            <p class="description">با غیرفعال کردن، ربات هیچ پیام گروهی را پردازش نمی‌کند (فقط چت خصوصی/فروشگاه کار می‌کند).</p>
                        </td>
                    </tr>
                    <tr>
                        <th>فعال‌سازی سرگرمی</th>
                        <td>
                            <label>
                                <input type="checkbox" name="grb_gm_fun_enabled" value="1"
                                    <?php checked( 1, get_option('grb_gm_fun_enabled', 1) ); ?>>
                                فعال — دستورهای «جوک»، «چالش» و پاسخ تصادفی در گروه‌ها کار کنند
                            </label>
                        </td>
                    </tr>
                </table>

                <?php submit_button('ذخیره تنظیمات'); ?>
            </form>

            <div class="grb-section-title">وب‌هوک روبیکا</div>
            <div class="grb-panel">
                <div class="grb-panel-header">
                    <div class="grb-panel-icon">🔗</div>
                    <h3>ثبت و مدیریت وب‌هوک</h3>
                </div>
                <div class="grb-panel-body">
                    <?php if ( $current_url ): ?>
                    <div class="grb-webhook-status ok">
                        <div class="dot"></div>
                        <span>وب‌هوک فعال: <code class="ltr" dir="ltr" data-copy="<?php echo esc_attr($current_url); ?>"><?php echo esc_html($current_url); ?></code></span>
                    </div>
                    <?php else: ?>
                    <div class="grb-webhook-status warn">
                        <div class="dot"></div>
                        <span>وب‌هوک هنوز ثبت نشده</span>
                    </div>
                    <?php endif; ?>

                    <?php
                    // 🆕 نشانگرِ تشخیصیِ زنده‌بودنِ وب‌هوک
                    $last_hit    = (int) get_option('grb_webhook_last_hit', 0);
                    $last_status = (string) get_option('grb_webhook_last_status', '');
                    $method_used = (string) get_option('grb_webhook_method_used', '');
                    if ( $last_hit > 0 ) {
                        $ago      = human_time_diff( $last_hit, time() );
                        $is_fresh = ( time() - $last_hit ) < 600; // کمتر از ۱۰ دقیقه = زنده
                        $cls      = $is_fresh ? 'ok' : 'warn';
                        $st_fa    = $last_status === 'ok' ? 'مجاز ✅' : ( $last_status === 'unauthorized' ? 'غیرمجاز (secret اشتباه) ⛔️' : '—' );
                        echo '<div class="grb-webhook-status '.esc_attr($cls).'" style="margin-top:8px"><div class="dot"></div>'
                           . '<span>آخرین POST دریافتی از روبیکا: <b>'.esc_html($ago).' پیش</b> — وضعیت: '.esc_html($st_fa).'</span></div>';
                    } else {
                        echo '<div class="grb-webhook-status warn" style="margin-top:8px"><div class="dot"></div>'
                           . '<span>⚠️ تا کنون هیچ POSTی از روبیکا دریافت نشده. یعنی یا وب‌هوک در روبیکا ثبت نشده، یا هاست POSTهای روبیکا را مسدود می‌کند. (ربات روی polling کار می‌کند → تأخیر)</span></div>';
                    }
                    if ( $method_used !== '' ) {
                        echo '<p class="description" dir="rtl">روشِ ثبت‌شده در روبیکا: <code class="ltr" dir="ltr">'.esc_html($method_used).'</code></p>';
                    }
                    ?>

                    <div class="grb-field">
                        <label>URL وب‌هوک</label>
                        <input type="text" readonly class="regular-text ltr" dir="ltr"
                            value="<?php echo esc_attr($webhook_url); ?>"
                            onclick="this.select()" style="cursor:pointer">
                        <p class="description">این URL را در روبیکا ثبت کنید یا از دکمه زیر استفاده کنید.</p>
                    </div>

                    <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:4px">
                        <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                            <?php wp_nonce_field('grb_set_webhook'); ?>
                            <input type="hidden" name="action" value="grb_set_webhook">
                            <button type="submit" class="grb-btn grb-btn-primary">🔗 ثبت خودکار وب‌هوک</button>
                        </form>
                        <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                            <?php wp_nonce_field('grb_check_webhook'); ?>
                            <input type="hidden" name="action" value="grb_check_webhook">
                            <button type="submit" class="grb-btn grb-btn-secondary">🔍 بررسی وضعیت</button>
                        </form>
                        <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                            <?php wp_nonce_field('grb_regen_secret'); ?>
                            <input type="hidden" name="action" value="grb_regen_secret">
                            <button type="submit" class="grb-btn grb-btn-secondary">🔁 ساخت secret جدید</button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="grb-section-title">🔘 حالت نمایش دکمه‌ها</div>
            <div class="grb-panel">
                <div class="grb-panel-header">
                    <div class="grb-panel-icon">🔘</div>
                    <h3>نوع نمایش دکمه‌های ربات</h3>
                </div>
                <div class="grb-panel-body">
                    <?php
                    $tb_on  = (bool) get_option('grb_text_button_mode', 0);
                    $mir_on = (bool) get_option('grb_mirror_buttons', 0);
                    $cur_mode = $tb_on ? 'text' : ( $mir_on ? 'mirror' : 'glass' );
                    $mode_label = [
                        'glass'  => 'شیشه‌ای (inline)',
                        'text'   => 'متنی (کیبورد پایین)',
                        'mirror' => 'آینه‌ای (شیشه‌ای + متنی هم‌زمان)',
                    ];
                    ?>
                    <p class="description" style="margin-top:0">
                        یکی از سه حالت زیر را برای نمایش دکمه‌های ربات انتخاب کنید:
                    </p>
                    <ul style="margin:8px 0 14px;line-height:2">
                        <li><strong>شیشه‌ای:</strong> دکمه‌ها زیر پیام (inline) — حالت پیش‌فرض.</li>
                        <li><strong>متنی:</strong> همه‌ی دکمه‌ها به کیبورد متنیِ پایین صفحه تبدیل می‌شن.</li>
                        <li><strong>آینه‌ای:</strong> دکمه‌ها هم شیشه‌ای می‌مونن و هم معادلِ متنی‌شون در کیبورد پایین قرار می‌گیره؛ اگه دکمه‌ی شیشه‌ای کار نکرد، کاربر می‌تونه همون دکمه رو از کیبورد متنی بزنه.</li>
                    </ul>

                    <div class="grb-webhook-status <?php echo $cur_mode === 'glass' ? 'warn' : 'ok'; ?>">
                        <div class="dot"></div>
                        <span>حالت فعلی: <strong><?php echo esc_html( $mode_label[$cur_mode] ); ?></strong></span>
                    </div>

                    <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:12px">
                        <?php
                        $modes = [
                            'glass'  => '💎 شیشه‌ای',
                            'text'   => '🔘 متنی',
                            'mirror' => '🪞 آینه‌ای',
                        ];
                        foreach ( $modes as $mkey => $mlabel ):
                            $is_active = ( $cur_mode === $mkey );
                        ?>
                        <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                            <?php wp_nonce_field('grb_set_button_mode'); ?>
                            <input type="hidden" name="action" value="grb_set_button_mode">
                            <input type="hidden" name="mode" value="<?php echo esc_attr($mkey); ?>">
                            <button type="submit" class="grb-btn <?php echo $is_active ? 'grb-btn-primary' : 'grb-btn-secondary'; ?>" <?php echo $is_active ? 'disabled' : ''; ?>>
                                <?php echo $mlabel . ( $is_active ? ' ✓' : '' ); ?>
                            </button>
                        </form>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="grb-section-title">⚠️ جایگزین webhook: حالت Polling</div>
            <p>اگه webhook به هر دلیلی کار نکرد (مثلاً HTTPS سایت OK نیست یا روبیکا نمی‌تونه به سایت وصل بشه)، می‌تونید از polling استفاده کنید. در این حالت، خود سایت هر دقیقه یک بار از روبیکا پیام‌های جدید رو می‌گیره.</p>

            <table class="form-table">
                <tr>
                    <th>وضعیت Polling</th>
                    <td>
                        <?php $polling_on = (bool) get_option('grb_polling_enabled', 0); ?>
                        <?php if ( $polling_on ): ?>
                            ✅ فعال
                        <?php else: ?>
                            ❌ غیرفعال
                        <?php endif; ?>
                    </td>
                </tr>
                <?php if ( $polling_on ): ?>
                <tr>
                    <th>وضعیت cron</th>
                    <td>
                        <?php
                        $next = wp_next_scheduled('grb_polling_cron');
                        if ( $next ) {
                            $diff = $next - time();
                            $when = $diff > 0 ? "تا {$diff} ثانیه دیگر" : "گذشته (در حال اجرا)";
                            echo '✅ زمان‌بندی شده — اجرای بعدی: ' . esc_html( date_i18n('Y-m-d H:i:s', $next) ) . " ({$when})";
                        } else {
                            echo '❌ زمان‌بندی نشده — صفحه را reload کنید یا تیک polling را بردارید و دوباره بزنید';
                        }
                        ?>
                    </td>
                </tr>
                <tr>
                    <th>URL trigger خارجی</th>
                    <td>
                        <?php
                        $secret = get_option('grb_webhook_secret', '');
                        $cron_url = rest_url( GRB_REST_NS . '/cron/' . $secret );
                        ?>
                        <input type="text" readonly class="regular-text ltr" dir="ltr"
                            value="<?php echo esc_attr($cron_url); ?>" style="width:100%;max-width:600px"
                            onclick="this.select()">
                        <p class="description">
                            ⚠️ اگه wp-cron داخلی وردپرس کار نمی‌کنه (به خاطر کم بودن ترافیک سایت)، می‌تونید این URL رو هر دقیقه با ابزار <b>cron-job.org</b> (رایگان) یا cron واقعی سرور صدا بزنید.<br>
                            دستور cron برای سرور لینوکس:<br>
                            <code class="ltr" dir="ltr" style="display:inline-block;padding:4px 8px;background:#f1f1f1;margin-top:4px">* * * * * curl -s "<?php echo esc_html($cron_url); ?>" > /dev/null 2>&1</code>
                        </p>
                    </td>
                </tr>
                <?php endif; ?>
                <tr>
                    <th>فعال‌سازی</th>
                    <td>
                        <form method="post" action="options.php" style="display:inline">
                            <?php settings_fields('grb_polling'); ?>
                            <label>
                                <input type="checkbox" name="grb_polling_enabled" value="1" <?php checked( 1, $polling_on ); ?>>
                                Polling فعال باشد (هر دقیقه یک بار)
                            </label>
                            <?php submit_button('ذخیره', 'small', 'submit', false); ?>
                        </form>
                    </td>
                </tr>
            </table>

            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>" style="display:inline">
                <?php wp_nonce_field('grb_run_polling'); ?>
                <input type="hidden" name="action" value="grb_run_polling">
                <?php submit_button('▶️ اجرای دستی polling (تست)', 'secondary', 'submit', false); ?>
            </form>

            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>" style="display:inline;margin-right:10px">
                <?php wp_nonce_field('grb_reset_offset'); ?>
                <input type="hidden" name="action" value="grb_reset_offset">
                <?php submit_button('🔄 پاک کردن offset polling', 'secondary', 'submit', false); ?>
            </form>

            <div class="grb-section-title">🔥 حلقه‌ی Polling دائمی (سریع‌ترین حالت)</div>
            <p>این روش <b>بدون نیاز به cron یا ترافیک سایت</b>، ربات رو همیشه فعال نگه می‌داره. ربات خودش هر ۲۵ ثانیه خودش رو ری‌استارت می‌کنه.</p>
            <p>✅ <b>پاسخ هر کلیک کاربر در ۲-۵ ثانیه</b></p>

            <?php
            $loop_on   = (bool) get_option('grb_loop_enabled', 0);
            $last_hb   = (int) get_option('grb_loop_last_heartbeat', 0);
            $hb_age    = $last_hb ? (time() - $last_hb) : null;
            $hb_status = '';
            if ( $loop_on ) {
                if ( $hb_age === null )   $hb_status = '⏳ منتظر اولین heartbeat...';
                elseif ( $hb_age < 35 )   $hb_status = "✅ زنده — آخرین heartbeat: {$hb_age} ثانیه پیش";
                elseif ( $hb_age < 120 )  $hb_status = "⚠️ ممکنه قطع شده — آخرین heartbeat: {$hb_age} ثانیه پیش (watchdog در حال ری‌استارت)";
                else                      $hb_status = "❌ قطع شده — آخرین heartbeat: {$hb_age} ثانیه پیش";
            }
            ?>

            <table class="form-table">
                <tr>
                    <th>وضعیت حلقه</th>
                    <td>
                        <?php if ( $loop_on ): ?>
                            🔥 <b>فعال</b> — <?php echo esc_html( $hb_status ); ?>
                        <?php else: ?>
                            ⏸️ غیرفعال
                        <?php endif; ?>
                    </td>
                </tr>
            </table>

            <?php if ( ! $loop_on ): ?>
                <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>" style="display:inline">
                    <?php wp_nonce_field('grb_start_loop'); ?>
                    <input type="hidden" name="action" value="grb_start_loop">
                    <?php submit_button('🔥 شروع حلقه‌ی دائمی', 'primary', 'submit', false); ?>
                </form>
            <?php else: ?>
                <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>" style="display:inline">
                    <?php wp_nonce_field('grb_stop_loop'); ?>
                    <input type="hidden" name="action" value="grb_stop_loop">
                    <?php submit_button('⏸️ توقف حلقه', 'secondary', 'submit', false); ?>
                </form>
                <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>" style="display:inline;margin-right:10px">
                    <?php wp_nonce_field('grb_start_loop'); ?>
                    <input type="hidden" name="action" value="grb_start_loop">
                    <?php submit_button('🔁 ری‌استارت', 'secondary', 'submit', false); ?>
                </form>
            <?php endif; ?>

            <p class="description" style="margin-top:15px">
                💡 <b>نحوه‌ی کار:</b> این حلقه یه HTTP request غیربلاکینگ به سایت خودتون می‌فرسته که ۲۵ ثانیه polling می‌کنه، و در پایانش دوباره خودش رو trigger می‌کنه. watchdog هم چک می‌کنه اگه به هر دلیلی قطع شد، خودکار ری‌استارت کنه.
            </p>
            <p class="description">
                ⚠️ <b>محدودیت:</b> روی بعضی هاست‌های اشتراکی (به‌خصوص با max_execution_time کم) ممکنه نتونه ۲۵ ثانیه اجرا بشه. در این صورت watchdog هر دقیقه ری‌استارت می‌کنه. برای بهترین عملکرد روی VPS یا hostای که محدودیت زمان نداره استفاده کنید.
            </p>

            <hr>

            <p class="description" style="margin-top:10px">
                📌 <b>auto-poll روی پیشخوان:</b> در حالی که شما در پیشخوان وردپرس هستید، هر ۵ ثانیه یک بار خودکار polling اجرا می‌شه — بدون نیاز به cron جداگانه.
            </p>

            <h3 style="margin-top:30px">🇮🇷 راه‌حل cron برای هاست‌های ایرانی</h3>
            <ol style="line-height:2">
                <li>
                    <b>cPanel هاست شما (بهترین روش):</b> در cPanel هاست‌تون قسمت <b>Cron Jobs</b> رو پیدا کنید. یه job جدید بسازید:
                    <ul style="margin-right:30px;list-style:disc">
                        <li>Common Settings: <code>Once Per Minute (* * * * *)</code></li>
                        <li>Command: <code class="ltr" dir="ltr" style="background:#f1f1f1;padding:2px 6px"><?php echo esc_html('curl -s "' . $cron_url . '" > /dev/null 2>&1'); ?></code></li>
                    </ul>
                </li>
                <li>
                    <b>یا اگه SSH دارید:</b> دستور <code>crontab -e</code> رو بزنید و خط زیر رو اضافه کنید:
                    <pre class="ltr" dir="ltr" style="background:#f1f1f1;padding:8px;max-width:700px">* * * * * curl -s "<?php echo esc_html($cron_url); ?>" > /dev/null 2>&1</pre>
                </li>
                <li>
                    <b>سرویس‌های ایرانی cron:</b> <a href="https://cronjob.ir/" target="_blank">cronjob.ir</a> یا cron داخلی پنل هاست
                </li>
            </ol>

            <div class="grb-section-title">۳) تست اتصال</div>
            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                <?php wp_nonce_field('grb_test_bot'); ?>
                <input type="hidden" name="action" value="grb_test_bot">
                <?php submit_button('🧪 تست توکن (getMe)', 'secondary'); ?>
            </form>

            <h3>🧪 تست ارسال پیام به یک chat_id خاص</h3>
            <p class="description">برای پیدا کردن chat_id خودتون، ابتدا در روبیکا به ربات /start بفرستید، بعد از قسمت «آخرین لاگ‌ها» پایین صفحه chat_id رو پیدا کنید.</p>
            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                <?php wp_nonce_field('grb_test_send'); ?>
                <input type="hidden" name="action" value="grb_test_send">
                <table class="form-table">
                    <tr>
                        <th><label for="test_chat_id">chat_id مقصد</label></th>
                        <td>
                            <input type="text" id="test_chat_id" name="test_chat_id"
                                class="regular-text ltr" dir="ltr"
                                placeholder="مثلاً: b0QFt...">
                        </td>
                    </tr>
                </table>
                <?php submit_button('📤 ارسال پیام تست', 'secondary'); ?>
            </form>

            <?php if ( $bot_info ): ?>
                <div class="notice notice-success">
                    <p><b>اطلاعات ربات:</b></p>
                    <pre style="direction:ltr;text-align:left;background:#f5f5f5;padding:10px;border-radius:4px;max-width:600px;overflow:auto"><?php echo esc_html( wp_json_encode($bot_info, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) ); ?></pre>
                </div>
            <?php endif; ?>

            <?php if ( $bot_raw && ! empty($bot_raw['raw']) ): ?>
                <div class="notice notice-<?php echo $bot_raw['ok'] ? 'info' : 'warning'; ?>">
                    <p><b>🔎 پاسخ خام دریافتی از روبیکا (برای دیباگ):</b></p>
                    <?php if ( ! $bot_raw['ok'] && ! empty($bot_raw['error']) ): ?>
                        <p>پیغام خطا: <code><?php echo esc_html($bot_raw['error']); ?></code></p>
                    <?php endif; ?>
                    <pre style="direction:ltr;text-align:left;background:#fff8e1;padding:10px;border-radius:4px;max-width:700px;overflow:auto;max-height:300px"><?php
                        $raw = $bot_raw['raw'];
                        // اگه JSON معتبره، زیباسازی کن
                        $decoded = json_decode($raw, true);
                        if ( is_array($decoded) ) {
                            echo esc_html( wp_json_encode($decoded, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) );
                        } else {
                            echo esc_html( $raw );
                        }
                    ?></pre>
                    <p class="description">این پاسخ کاملی است که سرور روبیکا برگردانده. اگه ساختارش با چیزی که افزونه انتظار داره فرق داره، این متن رو برای پشتیبانی بفرستید.</p>
                </div>
            <?php endif; ?>

            <div class="grb-section-title">📜 آخرین update دریافت‌شده</div>
            <?php
            $last_upd = get_transient('grb_last_update');
            if ( $last_upd ): ?>
                <p class="description">آخرین پیامی که از روبیکا دریافت کردیم (مهم‌ترین چیز برای دیباگ):</p>
                <pre style="direction:ltr;text-align:left;background:#e8f5e9;padding:10px;border-radius:4px;max-width:700px;overflow:auto;max-height:400px"><?php
                    echo esc_html( wp_json_encode($last_upd, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) );
                ?></pre>
            <?php else: ?>
                <p>هیچ update ای دریافت نشده. در روبیکا به ربات /start بفرستید و سپس polling رو اجرا کنید.</p>
            <?php endif; ?>

            <div class="grb-section-title">۴) آمار</div>
            <?php self::render_stats(); ?>

            <div class="grb-section-title">۵) آخرین لاگ‌ها</div>
            <?php self::render_logs(); ?>

        </div><!-- /.grb-inner -->
        </div><!-- /.grb-admin-wrap -->
        <?php
    }

    private static function render_stats(): void {
        global $wpdb;
        $users  = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}grb_users");
        $orders = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders");
        $paid   = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             WHERE m.order_type='paid' AND o.status='paid'"
        );
        $trials = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders WHERE order_type='trial' AND delivered=1"
        );
        ?>
        <div class="grb-stats-grid">
            <div class="grb-stat-card">
                <span class="grb-stat-icon">👥</span>
                <div class="grb-stat-value" data-target="<?php echo $users; ?>"><?php echo number_format($users); ?></div>
                <div class="grb-stat-label">کاربران ربات</div>
            </div>
            <div class="grb-stat-card">
                <span class="grb-stat-icon">📦</span>
                <div class="grb-stat-value" data-target="<?php echo $orders; ?>"><?php echo number_format($orders); ?></div>
                <div class="grb-stat-label">کل سفارش‌ها</div>
            </div>
            <div class="grb-stat-card">
                <span class="grb-stat-icon">✅</span>
                <div class="grb-stat-value" data-target="<?php echo $paid; ?>"><?php echo number_format($paid); ?></div>
                <div class="grb-stat-label">پرداخت‌های موفق</div>
            </div>
            <div class="grb-stat-card">
                <span class="grb-stat-icon">🧪</span>
                <div class="grb-stat-value" data-target="<?php echo $trials; ?>"><?php echo number_format($trials); ?></div>
                <div class="grb-stat-label">کانفیگ‌های تست</div>
            </div>
        </div>

        <?php if ( class_exists('GRB_Referral') && GRB_Referral::is_enabled() ): ?>
            <?php $ref_stats = GRB_Referral::admin_stats(); ?>
            <div class="grb-section-title">آمار سیستم دعوت</div>
            <div class="grb-stats-grid">
                <div class="grb-stat-card">
                    <span class="grb-stat-icon">🔗</span>
                    <div class="grb-stat-value" data-target="<?php echo (int)$ref_stats['total_invites']; ?>"><?php echo number_format((int)$ref_stats['total_invites']); ?></div>
                    <div class="grb-stat-label">کل دعوت‌ها</div>
                </div>
                <div class="grb-stat-card">
                    <span class="grb-stat-icon">⏳</span>
                    <div class="grb-stat-value" data-target="<?php echo (int)$ref_stats['pending_invites']; ?>"><?php echo number_format((int)$ref_stats['pending_invites']); ?></div>
                    <div class="grb-stat-label">در انتظار تأیید</div>
                    <?php if ((int)$ref_stats['pending_invites'] > 0): ?>
                        <span class="grb-stat-badge warn">⚠ معلق</span>
                    <?php endif; ?>
                </div>
                <div class="grb-stat-card">
                    <span class="grb-stat-icon">✔️</span>
                    <div class="grb-stat-value" data-target="<?php echo (int)$ref_stats['confirmed_invites']; ?>"><?php echo number_format((int)$ref_stats['confirmed_invites']); ?></div>
                    <div class="grb-stat-label">دعوت‌های تأییدشده</div>
                </div>
                <div class="grb-stat-card">
                    <span class="grb-stat-icon">🎁</span>
                    <div class="grb-stat-value" data-target="<?php echo (int)$ref_stats['total_rewards']; ?>"><?php echo number_format((int)$ref_stats['total_rewards']); ?></div>
                    <div class="grb-stat-label">جایزه‌های توزیع‌شده</div>
                </div>
            </div>
        <?php endif; ?>
        <?php
    }

    private static function render_logs(): void {
        global $wpdb;

        // جعبه‌ی تشخیصِ یوزرنیم — آخرین تلاش برای پیدا کردن @username
        $ud = get_option( 'grb_uname_last_debug', '' );
        if ( $ud !== '' ) {
            echo '<div style="background:#1b1f2a;border:1px solid #3a4256;border-radius:10px;padding:12px;margin-bottom:14px">';
            echo '<div style="font-weight:700;margin-bottom:6px">🔎 آخرین تشخیصِ یوزرنیم (برای عیب‌یابی)</div>';
            echo '<pre class="ltr" dir="ltr" style="white-space:pre-wrap;word-break:break-all;font-size:11px;margin:0;color:#cdd3e0">'
                . esc_html( (string) $ud ) . '</pre>';
            echo '</div>';
        }

        $rows = $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}grb_logs ORDER BY id DESC LIMIT 40"
        );
        if ( empty($rows) ) {
            echo '<p style="color:var(--grb-text2)">لاگی وجود ندارد.</p>';
            return;
        }
        echo '<div class="grb-table-wrap">';
        echo '<table class="grb-table"><thead><tr>
            <th>زمان</th><th>جهت</th><th>رویداد</th><th>chat_id</th><th>محتوا</th>
        </tr></thead><tbody>';
        foreach ( $rows as $r ) {
            $dir_badge = $r->direction === 'in'
                ? '<span class="grb-badge grb-badge-blue">IN</span>'
                : '<span class="grb-badge grb-badge-purple">OUT</span>';
            echo '<tr>';
            echo '<td><span class="grb-mono" style="font-size:11px">' . esc_html($r->created_at) . '</span></td>';
            echo '<td>' . $dir_badge . '</td>';
            echo '<td><span class="grb-badge grb-badge-gray">' . esc_html($r->event) . '</span></td>';
            echo '<td><span class="grb-mono" data-copy="' . esc_attr($r->chat_id ?: '') . '">' . esc_html($r->chat_id ?: '-') . '</span></td>';
            echo '<td><code class="ltr" dir="ltr" style="max-width:380px;overflow:hidden;display:block;white-space:nowrap;text-overflow:ellipsis">'
                . esc_html( mb_substr( (string)$r->payload, 0, 200 ) )
                . '</code></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    // ─── عملیات ────────────────────────────────────────────────────────────

    public static function action_set_webhook(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_set_webhook');

        $url = GRB_Webhook::get_webhook_url();
        if ( ! $url ) {
            self::redirect_back('ابتدا secret تنظیم کنید', 'error');
        }

        $res = GRB_API::set_webhook( $url );

        // پاسخ خام رو همیشه ذخیره کن
        set_transient('grb_bot_raw', [
            'ok'    => $res['ok'],
            'error' => $res['error'] ?? '',
            'raw'   => $res['raw']  ?? '',
            'data'  => $res['data'] ?? null,
        ], 120);

        if ( $res['ok'] ) {
            update_option('grb_webhook_current', $url);
            self::redirect_back('✅ وب‌هوک با موفقیت در روبیکا ثبت شد', 'success');
        }
        self::redirect_back('❌ خطا: ' . ($res['error'] ?? 'ناشناخته') . ' — پاسخ خام را در پایین ببینید', 'error');
    }

    public static function action_toggle_text_buttons(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_toggle_text_buttons');

        $enable = isset($_POST['enable']) && $_POST['enable'] === '1';
        update_option( 'grb_text_button_mode', $enable ? 1 : 0 );

        self::redirect_back(
            $enable
                ? '✅ همه‌ی دکمه‌ها از این پس به‌صورت متنی نمایش داده می‌شوند'
                : '✅ دکمه‌ها به حالت شیشه‌ای بازگشتند',
            'success'
        );
    }

    public static function action_set_button_mode(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_set_button_mode');

        $mode = isset($_POST['mode']) ? sanitize_text_field( wp_unslash( $_POST['mode'] ) ) : 'glass';
        if ( ! in_array( $mode, [ 'glass', 'text', 'mirror' ], true ) ) {
            $mode = 'glass';
        }

        // دو گزینه‌ی زیربنایی بر اساس حالت انتخابی تنظیم می‌شن
        switch ( $mode ) {
            case 'text':
                update_option( 'grb_text_button_mode', 1 );
                update_option( 'grb_mirror_buttons',   0 );
                $msg = '✅ حالت دکمه‌ها: متنی (همه‌ی دکمه‌ها در کیبورد پایین)';
                break;
            case 'mirror':
                update_option( 'grb_text_button_mode', 0 );
                update_option( 'grb_mirror_buttons',   1 );
                $msg = '✅ حالت دکمه‌ها: آینه‌ای (شیشه‌ای + متنیِ هم‌زمان)';
                break;
            case 'glass':
            default:
                update_option( 'grb_text_button_mode', 0 );
                update_option( 'grb_mirror_buttons',   0 );
                $msg = '✅ حالت دکمه‌ها: شیشه‌ای (inline)';
                break;
        }

        self::redirect_back( $msg, 'success' );
    }

    public static function action_check_webhook(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_check_webhook');

        $res = GRB_API::get_endpoints();

        set_transient('grb_bot_raw', [
            'ok'    => $res['ok'],
            'error' => $res['error'] ?? '',
            'raw'   => $res['raw']  ?? '',
            'data'  => $res['data'] ?? null,
        ], 120);

        if ( $res['ok'] ) {
            self::redirect_back('✅ webhook فعلی روبیکا در پایین نمایش داده شد', 'success');
        }
        self::redirect_back('❌ ' . ($res['error'] ?? 'خطا') . ' — پاسخ خام را ببینید', 'error');
    }

    /**
     * اجرای دستی polling — برای زمانی که webhook کار نمی‌کنه
     */
    public static function action_run_polling(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_run_polling');

        $count = self::do_polling();
        self::redirect_back( "✅ polling اجرا شد — {$count} پیام پردازش شد", 'success' );
    }

    /**
     * یه دور polling انجام بده و updateها رو به bot بفرست
     */
    /**
     * یه دور polling انجام بده و updateها رو به bot بفرست
     * @param int $burst_seconds اگه >0، در صورت گرفتن پیام، برای این مدت سریع‌پی‌سریع poll کن
     */
    public static function do_polling( int $burst_seconds = 0 ): int {
        // ─── قفل سراسری: فقط یه instance همزمان polling کنه ───
        // اگه قفل گرفته نشد، یعنی polling دیگه‌ای در حال اجراست — برگرد
        if ( ! self::acquire_polling_lock() ) {
            return 0;
        }

        try {
            $total = self::do_single_poll();

            // ─── Burst Mode ───
            if ( $burst_seconds > 0 && $total > 0 ) {
                $end = time() + $burst_seconds;
                $max_iterations = 14;
                $iter = 0;
                while ( time() < $end && $iter < $max_iterations ) {
                    usleep( 2_000_000 );
                    $n = self::do_single_poll();
                    $total += $n;
                    if ( $n === 0 ) {
                        usleep( 2_000_000 );
                        $n = self::do_single_poll();
                        $total += $n;
                        if ( $n === 0 ) break;
                    }
                    $iter++;
                }
            }
        } finally {
            self::release_polling_lock();
        }

        return $total;
    }

    /**
     * گرفتن قفل polling با استفاده از MySQL GET_LOCK
     * این تابع تضمین می‌کنه فقط یه instance همزمان polling انجام می‌ده
     * در صورتی که MySQL GET_LOCK در دسترس نباشه، از transient استفاده می‌کنیم
     */
    private static function acquire_polling_lock(): bool {
        global $wpdb;
        // تلاش با MySQL GET_LOCK (atomic و قابل اعتماد)
        $got = $wpdb->get_var( "SELECT GET_LOCK('grb_polling_lock', 0)" );
        if ( $got === '1' ) {
            return true;
        }
        return false;
    }

    private static function release_polling_lock(): void {
        global $wpdb;
        $wpdb->get_var( "SELECT RELEASE_LOCK('grb_polling_lock')" );
    }

    /**
     * یه دور polling بدون burst
     */
    private static function do_single_poll(): int {
        $offset = get_option('grb_polling_offset', null);
        $res    = GRB_API::get_updates( $offset );

        // لاگ کامل وضعیت polling
        GRB_Database::log( null, 'in', 'polling_run', [
            'offset_sent'    => $offset,
            'ok'             => $res['ok'],
            'error'          => $res['error'] ?? '',
            'data_keys'      => is_array($res['data'] ?? null) ? array_keys($res['data']) : null,
            'updates_count'  => is_array($res['data']['updates'] ?? null) ? count($res['data']['updates']) : 0,
        ]);

        if ( ! $res['ok'] || ! is_array($res['data'] ?? null) ) {
            return 0;
        }

        $updates = $res['data']['updates'] ?? [];
        if ( ! is_array($updates) ) return 0;

        $count = 0;
        $last_id = null;
        foreach ( $updates as $upd ) {
            try {
                GRB_Bot::handle_update( ['update' => $upd] );
                $count++;
                $last_id = $upd['new_message']['message_id'] ?? ($upd['message_id'] ?? $last_id);
            } catch ( Throwable $e ) {
                GRB_Database::log( null, 'in', 'polling_exception', $e->getMessage() );
            }
        }

        // ذخیره offset برای دور بعد
        $next_offset = $res['data']['next_offset_id'] ?? $last_id;
        if ( $next_offset ) {
            update_option('grb_polling_offset', $next_offset);
        }

        return $count;
    }

    /**
     * cron callback — هر دقیقه یک بار polling رو اجرا می‌کنه
     */
    public static function cron_polling(): void {
        if ( ! get_option('grb_polling_enabled', 0) ) return;
        // burst mode: اگه پیام گرفتیم، تا ۲۵ ثانیه با interval کوتاه ادامه بده
        self::do_polling( 25 );
    }

    /**
     * Self-perpetuating polling: همینجور خود-بخود ادامه میده
     * یه روش هوشمندانه برای polling دائمی بدون cron خارجی:
     * هر بار که این تابع اجرا می‌شه، در پایان یه HTTP request غیربلاکینگ به خودش می‌زنه
     * تا چند ثانیه بعد دوباره اجرا بشه. این الگو "loopback" نام داره.
     */
    public static function action_start_loop(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_start_loop');

        update_option('grb_loop_enabled', 1);
        update_option('grb_loop_last_heartbeat', time());
        self::trigger_loopback_async();
        self::redirect_back('✅ حلقه‌ی polling دائمی شروع شد — ربات الان همیشه فعاله', 'success');
    }

    public static function action_stop_loop(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_stop_loop');
        update_option('grb_loop_enabled', 0);
        self::redirect_back('⏸️ حلقه‌ی polling متوقف شد', 'warning');
    }

    /**
     * تابع اصلی loopback - این endpoint برای ۲۵ ثانیه polling می‌کنه
     * و در پایان خودش رو دوباره trigger می‌کنه برای دور بعد
     */
    public static function run_loopback(): void {
        if ( ! get_option('grb_polling_enabled', 0) ) return;
        if ( ! get_option('grb_loop_enabled', 0) ) return;

        // محافظت در برابر اجرای موازی متعدد
        $lock = get_option('grb_loop_lock', 0);
        if ( $lock && ( time() - $lock < 30 ) ) {
            return; // حلقه‌ی دیگه‌ای داره اجرا می‌شه
        }
        update_option('grb_loop_lock', time());
        update_option('grb_loop_last_heartbeat', time());

        @set_time_limit( 30 );
        @ignore_user_abort( true );

        // ۲۵ ثانیه polling کن
        try {
            self::do_polling( 25 );
        } catch ( Throwable $e ) {
            GRB_Database::log( null, 'in', 'loop_exception', $e->getMessage() );
        }

        // آزاد کردن lock
        delete_option('grb_loop_lock');

        // trigger دور بعد (غیربلاکینگ)
        if ( get_option('grb_loop_enabled', 0) ) {
            self::trigger_loopback_async();
        }
    }

    /**
     * یه درخواست HTTP غیربلاکینگ به endpoint خودمون می‌زنه
     */
    private static function trigger_loopback_async(): void {
        $secret = (string) get_option('grb_webhook_secret', '');
        if ( ! $secret ) return;
        $url = rest_url( GRB_REST_NS . '/loop/' . $secret );

        wp_remote_get( $url, [
            'timeout'   => 0.1,
            'blocking'  => false,
            'sslverify' => false,
        ]);
    }

    /**
     * Self-trigger: بلافاصله بعد از پاسخ ربات، یه polling سریع دیگه را شروع کن
     * این تابع از داخل handle_update صدا زده می‌شه تا کاربر سریع پاسخ کلیک بعدیش رو ببینه
     */
    public static function schedule_quick_follow_poll(): void {
        // یه non-blocking HTTP request به خودمون می‌زنیم تا یه polling اضافی اجرا بشه
        // این از connection فعلی جدا اجرا می‌شه و response رو معطل نمی‌کنه
        if ( ! get_option('grb_polling_enabled', 0) ) return;
        $secret   = (string) get_option('grb_webhook_secret', '');
        if ( ! $secret ) return;
        $cron_url = rest_url( GRB_REST_NS . '/cron/' . $secret );

        // non-blocking HTTP - فقط درخواست رو می‌فرستیم و منتظر response نمی‌مونیم
        wp_remote_get( $cron_url, [
            'timeout'   => 0.05,  // ۵۰ میلی‌ثانیه — تقریباً non-blocking
            'blocking'  => false,
            'sslverify' => false,
        ]);
    }

    public static function action_test_send(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_test_send');

        $chat_id = sanitize_text_field( $_POST['test_chat_id'] ?? '' );
        if ( ! $chat_id ) {
            self::redirect_back('❌ chat_id را وارد کنید', 'error');
        }

        $res = GRB_API::send_message( $chat_id, "✅ تست ربات گیفت‌کارت\n\nاگه این پیام را می‌بینید، ربات درست کار می‌کند! 🎉" );

        set_transient('grb_bot_raw', [
            'ok'    => $res['ok'],
            'error' => $res['error'] ?? '',
            'raw'   => $res['raw']  ?? '',
            'data'  => $res['data'] ?? null,
        ], 120);

        if ( $res['ok'] ) {
            self::redirect_back('✅ پیام تست با موفقیت ارسال شد', 'success');
        }
        self::redirect_back('❌ ' . ($res['error'] ?? 'خطا') . ' — پاسخ خام را در پایین ببینید', 'error');
    }

    public static function action_test_bot(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_test_bot');

        $res = GRB_API::get_me();

        // همیشه پاسخ خام رو ذخیره کن تا کاربر ببینه
        set_transient('grb_bot_raw', [
            'ok'    => $res['ok'],
            'error' => $res['error'] ?? '',
            'raw'   => $res['raw']  ?? '',
            'data'  => $res['data'] ?? null,
        ], 120);

        if ( $res['ok'] ) {
            set_transient('grb_bot_info', $res['data'], 60);
            self::redirect_back('✅ توکن معتبر است — جزئیات ربات پایین نمایش داده شد', 'success');
        }
        self::redirect_back('❌ ' . ($res['error'] ?? 'توکن نامعتبر') . ' — پاسخ خام را در پایین صفحه ببینید', 'error');
    }

    public static function action_regen_secret(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_regen_secret');

        update_option('grb_webhook_secret', wp_generate_password(40, false, false));
        delete_option('grb_webhook_current');
        self::redirect_back('🔁 secret جدید ساخته شد. URL وب‌هوک تغییر کرد — دوباره ثبتش کنید.', 'warning');
    }

    private static function redirect_back( string $msg, string $type = 'info' ): void {
        wp_safe_redirect( add_query_arg([
            'page' => 'grb-settings',
            'msg'  => rawurlencode($msg),
            'type' => $type,
        ], admin_url('admin.php') ) );
        exit;
    }

    // ─── ریدایرکت به صفحه broadcast ──────────────────────────────────
    private static function redirect_broadcast( string $msg, string $type = 'info' ): void {
        wp_safe_redirect( add_query_arg([
            'page' => 'grb-broadcast',
            'msg'  => rawurlencode($msg),
            'type' => $type,
        ], admin_url('admin.php') ) );
        exit;
    }

    // ─── handler: شروع کمپین broadcast ────────────────────────────────
    public static function action_broadcast_start(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_broadcast');

        if ( ! class_exists('GRB_Broadcast') ) {
            self::redirect_broadcast('کلاس Broadcast بارگذاری نشده', 'error');
        }

        $message = wp_unslash( $_POST['bc_message'] ?? '' );
        $filter  = sanitize_key( $_POST['bc_filter'] ?? 'all' );

        $result = GRB_Broadcast::start_campaign( $message, $filter );
        if ( $result['success'] ) {
            self::redirect_broadcast(
                '✅ کمپین آغاز شد — ارسال به ' . number_format($result['total']) . ' کاربر در پس‌زمینه',
                'success'
            );
        } else {
            self::redirect_broadcast( $result['message'] ?? 'خطا', 'error' );
        }
    }

    // ─── handler: توقف کمپین ───────────────────────────────────────────
    public static function action_broadcast_stop(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_broadcast_stop');

        if ( ! class_exists('GRB_Broadcast') ) {
            self::redirect_broadcast('کلاس Broadcast بارگذاری نشده', 'error');
        }

        $result = GRB_Broadcast::stop_current();
        $type   = $result['success'] ? 'warning' : 'error';
        self::redirect_broadcast(
            $result['success'] ? '⏸ ' . $result['message'] : $result['message'],
            $type
        );
    }

    // ═══════════════════════════════════════════════════════════════════
    //  حساب‌های سلف روبیکا (افزودن/فعال‌سازی/حذف چند حساب)
    // ═══════════════════════════════════════════════════════════════════
    private static function redirect_self( string $msg, string $type = 'info' ): void {
        wp_safe_redirect( add_query_arg([
            'page' => 'grb-rubino-accounts',
            'msg'  => rawurlencode( $msg ),
            'type' => $type,
        ], admin_url('admin.php') ) );
        exit;
    }

    // مرحله ۱: ارسال کد به شماره
    public static function action_self_sendcode(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_self_sendcode');

        $phone = sanitize_text_field( wp_unslash( $_POST['self_phone'] ?? '' ) );
        $res   = GRB_Rubino::send_code( $phone );
        if ( empty($res['ok']) ) {
            self::redirect_self( 'خطا در ارسال کد: ' . ( $res['error'] ?? '' ), 'error' );
        }
        set_transient( 'grb_self_pending_phone', GRB_Rubino::normalize_phone( $phone ), 10 * MINUTE_IN_SECONDS );
        self::redirect_self( '📩 کد تأیید پیامک شد. کد را وارد کنید.', 'success' );
    }

    // مرحله ۲: تأیید کد و ثبت خودکار سلف
    public static function action_self_signin(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_self_signin');

        $phone = (string) get_transient( 'grb_self_pending_phone' );
        if ( $phone === '' ) {
            $phone = sanitize_text_field( wp_unslash( $_POST['self_phone'] ?? '' ) );
        }
        $code = sanitize_text_field( wp_unslash( $_POST['self_code'] ?? '' ) );

        $res = GRB_Rubino::sign_in( $phone, $code );
        if ( empty($res['ok']) ) {
            self::redirect_self( 'ثبت ناموفق: ' . ( $res['error'] ?? '' ), 'error' );
        }
        if ( ! GRB_Rubino::is_enabled() ) {
            update_option( 'grb_rubino_enabled', 1 );
        }
        delete_transient( 'grb_self_pending_phone' );
        delete_option( 'grb_groupcast_groups' ); // کش گروه‌ها متعلق به حساب قبلی بود
        delete_option( 'grb_groupjoin_groups' );
        delete_option( 'grb_groupharvest_links' );
        self::redirect_self( '✅ سلف جدید ثبت و فعال شد.', 'success' );
    }

    public static function action_self_activate(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_self_activate');
        $id = sanitize_text_field( wp_unslash( $_POST['self_id'] ?? '' ) );
        if ( GRB_Rubino::set_active_account( $id ) ) {
            delete_option( 'grb_groupcast_groups' );
            delete_option( 'grb_groupjoin_groups' );
        delete_option( 'grb_groupharvest_links' );
            self::redirect_self( '✅ حساب فعال شد.', 'success' );
        }
        self::redirect_self( 'حساب پیدا نشد.', 'error' );
    }

    public static function action_self_delete(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_self_delete');
        $id = sanitize_text_field( wp_unslash( $_POST['self_id'] ?? '' ) );
        GRB_Rubino::delete_account( $id );
        delete_option( 'grb_groupcast_groups' );
        delete_option( 'grb_groupjoin_groups' );
        delete_option( 'grb_groupharvest_links' );
        self::redirect_self( '🗑 حساب حذف شد.', 'warning' );
    }

    public static function action_self_rename(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_self_rename');
        $id    = sanitize_text_field( wp_unslash( $_POST['self_id'] ?? '' ) );
        $title = sanitize_text_field( wp_unslash( $_POST['self_title'] ?? '' ) );
        GRB_Rubino::set_account_title( $id, $title );
        self::redirect_self( '✏️ نام حساب ذخیره شد.', 'success' );
    }

    // ─── صفحه‌ی حساب‌های سلف ────────────────────────────────────────────
    public static function render_self_page(): void {
        if ( ! current_user_can('manage_options') ) return;
        if ( ! class_exists('GRB_Rubino') ) {
            echo '<div class="wrap"><div class="notice notice-error"><p>کلاس روبینو بارگذاری نشده.</p></div></div>';
            return;
        }

        // انتقالِ حساب قدیمیِ تک‌حسابه به رجیستری (یک‌بار)
        GRB_Rubino::migrate_legacy_account();

        // امکان واردکردن شماره‌ی دیگر
        if ( isset($_GET['reset_pending']) ) {
            delete_transient( 'grb_self_pending_phone' );
        }

        $msg   = sanitize_text_field( wp_unslash( $_GET['msg']  ?? '' ) );
        $msg_t = sanitize_text_field( $_GET['type'] ?? 'info' );

        $accounts = GRB_Rubino::get_accounts();
        $active   = GRB_Rubino::get_active_id();
        $pending  = (string) get_transient( 'grb_self_pending_phone' );

        self::page_header('🪪', 'حساب‌های سلف روبیکا', 'افزودن و مدیریت چند حساب سلف');
        ?>
        <div class="grb-admin-wrap"><div class="grb-inner">
        <?php if ($msg): ?>
            <div class="notice notice-<?= esc_attr($msg_t === 'error' ? 'error' : ($msg_t === 'warning' ? 'warning' : 'success')) ?> is-dismissible">
                <p><?= esc_html( rawurldecode($msg) ) ?></p>
            </div>
        <?php endif; ?>

        <!-- افزودن سلف جدید -->
        <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px">
            <h2 style="margin:0 0 14px;font-size:16px">➕ افزودن سلف جدید</h2>

            <?php if ( $pending === '' ): ?>
            <!-- مرحله ۱: شماره -->
            <form method="post" action="<?= admin_url('admin-post.php') ?>" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
                <?php wp_nonce_field('grb_self_sendcode') ?>
                <input type="hidden" name="action" value="grb_self_sendcode">
                <label style="font-size:13px">شماره‌ی موبایل (حساب روبیکا)
                    <br><input type="text" name="self_phone" required dir="ltr" placeholder="09xxxxxxxxx"
                               style="width:220px;padding:8px;border:1px solid #cbd5e1;border-radius:8px;margin-top:4px">
                </label>
                <button type="submit" class="button button-primary" style="background:#2563eb;border-color:#2563eb">📩 ارسال کد</button>
            </form>
            <p class="description" style="margin-top:10px">کد تأیید با پیامک به همین شماره ارسال می‌شود.</p>
            <?php else: ?>
            <!-- مرحله ۲: کد -->
            <div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:10px;padding:12px;margin-bottom:12px;font-size:13px;color:#1e3a8a">
                کد تأیید به شماره‌ی <strong dir="ltr"><?= esc_html($pending) ?></strong> ارسال شد.
                <a href="<?= esc_url( admin_url('admin.php?page=grb-rubino-accounts&reset_pending=1') ) ?>">شماره‌ی دیگری وارد می‌کنم</a>
            </div>
            <form method="post" action="<?= admin_url('admin-post.php') ?>" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
                <?php wp_nonce_field('grb_self_signin') ?>
                <input type="hidden" name="action" value="grb_self_signin">
                <input type="hidden" name="self_phone" value="<?= esc_attr($pending) ?>">
                <label style="font-size:13px">کد تأیید
                    <br><input type="text" name="self_code" required dir="ltr" placeholder="- - - - -" inputmode="numeric"
                               style="width:160px;padding:8px;border:1px solid #cbd5e1;border-radius:8px;margin-top:4px;letter-spacing:4px;text-align:center">
                </label>
                <button type="submit" class="button button-primary" style="background:#16a34a;border-color:#16a34a">✅ تأیید و ثبت سلف</button>
            </form>
            <?php endif; ?>
        </div>

        <!-- لیست حساب‌ها -->
        <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06)">
            <h2 style="margin:0 0 14px;font-size:16px">👥 سلف‌های ثبت‌شده (<?= number_format( count($accounts) ) ?>)</h2>
            <?php if ( empty($accounts) ): ?>
                <p style="color:#64748b">هنوز هیچ سلفی ثبت نشده است. از بخش بالا یک حساب اضافه کنید.</p>
            <?php else: ?>
            <table class="widefat striped" style="border-radius:8px;overflow:hidden">
                <thead>
                    <tr style="background:#f8fafc">
                        <th>شماره</th><th>نام دلخواه</th><th>افزوده‌شده</th><th>وضعیت</th><th style="width:220px">عملیات</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ( $accounts as $id => $a ):
                    $is_active = ( (string)$id === $active );
                    $phone = (string) ($a['phone'] ?? '');
                ?>
                    <tr>
                        <td dir="ltr" style="text-align:left;font-family:monospace"><?= $phone !== '' ? esc_html($phone) : '—' ?></td>
                        <td>
                            <form method="post" action="<?= admin_url('admin-post.php') ?>" style="display:flex;gap:6px;align-items:center;margin:0">
                                <?php wp_nonce_field('grb_self_rename') ?>
                                <input type="hidden" name="action" value="grb_self_rename">
                                <input type="hidden" name="self_id" value="<?= esc_attr($id) ?>">
                                <input type="text" name="self_title" value="<?= esc_attr( $a['title'] ?? '' ) ?>" placeholder="مثلاً سلف اصلی"
                                       style="width:130px;padding:5px;border:1px solid #e2e8f0;border-radius:6px;font-size:12px">
                                <button type="submit" class="button button-small">ذخیره</button>
                            </form>
                        </td>
                        <td style="font-size:11px;direction:ltr;text-align:left"><?= esc_html( $a['added'] ?? '' ) ?></td>
                        <td>
                            <?php if ( $is_active ): ?>
                                <span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;border-radius:999px;padding:3px 10px;font-size:12px;font-weight:700">● فعال</span>
                            <?php else: ?>
                                <span style="color:#94a3b8;font-size:12px">غیرفعال</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div style="display:flex;gap:6px">
                                <?php if ( ! $is_active ): ?>
                                <form method="post" action="<?= admin_url('admin-post.php') ?>" style="margin:0">
                                    <?php wp_nonce_field('grb_self_activate') ?>
                                    <input type="hidden" name="action" value="grb_self_activate">
                                    <input type="hidden" name="self_id" value="<?= esc_attr($id) ?>">
                                    <button type="submit" class="button button-small" style="background:#16a34a;color:#fff;border-color:#16a34a">فعال‌سازی</button>
                                </form>
                                <?php endif; ?>
                                <form method="post" action="<?= admin_url('admin-post.php') ?>" style="margin:0"
                                      onsubmit="return confirm('این سلف حذف شود؟')">
                                    <?php wp_nonce_field('grb_self_delete') ?>
                                    <input type="hidden" name="action" value="grb_self_delete">
                                    <input type="hidden" name="self_id" value="<?= esc_attr($id) ?>">
                                    <button type="submit" class="button button-small" style="background:#fee2e2;color:#b91c1c;border-color:#fca5a5">حذف</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="description" style="margin-top:12px">
                «حساب فعال» همان حسابی است که برای انتشار در گروه‌ها، قفل کانال و سایر قابلیت‌های سلف استفاده می‌شود.
                با تعویض حساب فعال، لیست گروه‌ها دوباره از همان حساب گرفته می‌شود.
            </p>
            <?php endif; ?>
        </div>
        </div></div>
        <?php
    }

    // ═══════════════════════════════════════════════════════════════════
    //  انتشار در گروه‌ها (GroupCast)
    // ═══════════════════════════════════════════════════════════════════
    private static function redirect_groupcast( string $msg, string $type = 'info' ): void {
        wp_safe_redirect( add_query_arg([
            'page' => 'grb-groupcast',
            'msg'  => rawurlencode( $msg ),
            'type' => $type,
        ], admin_url('admin.php') ) );
        exit;
    }

    // ─── handler: دریافت/به‌روزرسانی لیست گروه‌ها ─────────────────────
    public static function action_groupcast_refresh(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_groupcast_refresh');

        if ( ! class_exists('GRB_GroupCast') ) {
            self::redirect_groupcast('کلاس GroupCast بارگذاری نشده', 'error');
        }
        $r = GRB_GroupCast::refresh_groups();
        if ( ! empty($r['ok']) ) {
            self::redirect_groupcast( '✅ ' . number_format( (int)$r['count'] ) . ' گروه دریافت شد', 'success' );
        }
        self::redirect_groupcast( $r['error'] ?? 'خطا در دریافت گروه‌ها', 'error' );
    }

    // ─── handler: شروع انتشار ─────────────────────────────────────────
    public static function action_groupcast_start(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_groupcast');

        if ( ! class_exists('GRB_GroupCast') ) {
            self::redirect_groupcast('کلاس GroupCast بارگذاری نشده', 'error');
        }

        $message = wp_unslash( $_POST['gc_message'] ?? '' );
        $guids   = ( isset($_POST['gc_groups']) && is_array($_POST['gc_groups']) )
                 ? array_map( 'sanitize_text_field', wp_unslash( $_POST['gc_groups'] ) )
                 : [];
        $min = isset($_POST['gc_min']) ? (int) $_POST['gc_min'] : 8;
        $max = isset($_POST['gc_max']) ? (int) $_POST['gc_max'] : 15;

        $r = GRB_GroupCast::start( $message, $guids, $min, $max );
        if ( ! empty($r['success']) ) {
            self::redirect_groupcast(
                '✅ کمپین آغاز شد — انتشار در ' . number_format( (int)$r['total'] ) . ' گروه در پس‌زمینه',
                'success'
            );
        }
        self::redirect_groupcast( $r['message'] ?? 'خطا', 'error' );
    }

    // ─── handler: توقف انتشار ─────────────────────────────────────────
    public static function action_groupcast_stop(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_groupcast_stop');

        if ( ! class_exists('GRB_GroupCast') ) {
            self::redirect_groupcast('کلاس GroupCast بارگذاری نشده', 'error');
        }
        $r = GRB_GroupCast::stop();
        self::redirect_groupcast(
            ! empty($r['success']) ? '⏸ ' . $r['message'] : ( $r['message'] ?? 'خطا' ),
            ! empty($r['success']) ? 'warning' : 'error'
        );
    }

    // ─── صفحه انتشار در گروه‌ها ────────────────────────────────────────
    public static function render_groupcast_page(): void {
        if ( ! current_user_can('manage_options') ) return;

        if ( ! class_exists('GRB_GroupCast') || ! class_exists('GRB_Rubino') ) {
            echo '<div class="wrap"><div class="notice notice-error"><p>کلاس‌های لازم بارگذاری نشده‌اند.</p></div></div>';
            return;
        }

        $msg   = sanitize_text_field( wp_unslash( $_GET['msg']  ?? '' ) );
        $msg_t = sanitize_text_field( $_GET['type'] ?? 'info' );

        $logged_in  = GRB_Rubino::is_logged_in();
        $cache      = GRB_GroupCast::get_groups();
        $groups     = $cache['groups'] ?? [];
        $cache_time = (int) ( $cache['time'] ?? 0 );
        $current    = GRB_GroupCast::get_current();
        $history    = GRB_GroupCast::get_history();
        $is_running = ! empty($current) && in_array( ($current['status'] ?? ''), ['queued','running'], true );

        self::page_header('📣', 'انتشار در گروه‌ها', 'انتشار مرحله‌ای پیام در گروه‌های منتخبِ اکانت روبیکا');
        ?>
        <div class="grb-admin-wrap"><div class="grb-inner">

        <?php if ($msg): ?>
            <div class="notice notice-<?= esc_attr($msg_t === 'error' ? 'error' : ($msg_t === 'warning' ? 'warning' : 'success')) ?> is-dismissible">
                <p><?= esc_html( rawurldecode($msg) ) ?></p>
            </div>
        <?php endif; ?>

        <?php if ( ! $logged_in ): ?>
            <div class="notice notice-warning" style="border-radius:10px">
                <p>برای استفاده از این قابلیت ابتدا باید اکانت روبیکا متصل باشد.
                <a href="<?= esc_url( admin_url('admin.php?page=grb-rubino') ) ?>">رفتن به صفحه‌ی اتصال اکانت روبیکا</a></p>
            </div>
            </div></div>
            <?php
            return;
        endif;
        ?>

        <?php if ( $is_running ):
            $total    = (int) ($current['total'] ?? 0);
            $sent     = (int) ($current['sent'] ?? 0);
            $failed   = (int) ($current['failed'] ?? 0);
            $progress = $total ? round( (($sent + $failed) / $total) * 100 ) : 0;
        ?>
        <!-- کمپین فعال -->
        <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:12px;padding:18px;margin-bottom:18px">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
                <div>
                    <h2 style="margin:0 0 6px;font-size:16px;color:#92400e">⏳ انتشار در حال اجرا</h2>
                    <p style="margin:0;font-size:13px;color:#78350f">شروع شده در: <?= esc_html($current['started'] ?? '') ?> •
                    فاصله: <?= esc_html( (int)($current['min_delay'] ?? 0) ) ?> تا <?= esc_html( (int)($current['max_delay'] ?? 0) ) ?> ثانیه</p>
                </div>
                <form method="post" action="<?= admin_url('admin-post.php') ?>" onsubmit="return confirm('انتشار متوقف شود؟ گروه‌هایی که پیام دریافت کرده‌اند برگشت نمی‌خورند.')" style="margin:0">
                    <?php wp_nonce_field('grb_groupcast_stop') ?>
                    <input type="hidden" name="action" value="grb_groupcast_stop">
                    <button type="submit" class="button button-secondary" style="background:#dc2626;color:#fff;border-color:#dc2626">⏹ توقف انتشار</button>
                </form>
            </div>
            <div style="margin-top:14px">
                <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:6px">
                    <strong>پیشرفت: <?= esc_html($sent + $failed) ?> / <?= esc_html($total) ?></strong>
                    <span><?= esc_html($progress) ?>٪</span>
                </div>
                <div style="height:14px;background:#fff;border-radius:8px;overflow:hidden;border:1px solid #fcd34d">
                    <div style="width:<?= esc_attr($progress) ?>%;height:100%;background:linear-gradient(90deg,#f59e0b,#d97706);transition:width .5s"></div>
                </div>
                <div style="display:flex;gap:14px;margin-top:10px;font-size:12px;color:#475569">
                    <span>✅ موفق: <strong style="color:#15803d"><?= esc_html($sent) ?></strong></span>
                    <span>❌ ناموفق: <strong style="color:#b91c1c"><?= esc_html($failed) ?></strong></span>
                    <span>⏳ باقی‌مانده: <strong><?= esc_html( max(0, $total - $sent - $failed) ) ?></strong></span>
                </div>
                <?php if ( ! empty($current['last_error']) ): ?>
                <div style="margin-top:10px;padding:10px;background:#fee2e2;border:1px solid #fca5a5;border-radius:8px;font-size:11px;color:#7f1d1d;word-break:break-all">
                    🔍 آخرین خطا: <code style="background:transparent"><?= esc_html($current['last_error']) ?></code>
                </div>
                <?php endif; ?>
            </div>
            <p style="color:#78350f;font-size:12px;margin:12px 0 0">این صفحه هر ۷ ثانیه به‌صورت خودکار به‌روزرسانی می‌شود.</p>
        </div>
        <script>setTimeout(function(){ location.reload(); }, 7000);</script>

        <?php else: ?>

        <!-- دریافت/به‌روزرسانی لیست گروه‌ها -->
        <div style="background:#fff;border-radius:12px;padding:18px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
            <div>
                <h2 style="margin:0 0 6px;font-size:16px">👥 گروه‌های اکانت شما</h2>
                <p style="margin:0;font-size:12px;color:#64748b">
                    <?php if ( $cache_time ): ?>
                        <?= number_format( count($groups) ) ?> گروه •
                        آخرین به‌روزرسانی: <?= esc_html( date_i18n('Y/m/d H:i', $cache_time) ) ?>
                    <?php else: ?>
                        هنوز لیستی دریافت نشده است. ابتدا روی دکمه‌ی روبه‌رو بزنید.
                    <?php endif; ?>
                </p>
            </div>
            <form method="post" action="<?= admin_url('admin-post.php') ?>" style="margin:0">
                <?php wp_nonce_field('grb_groupcast_refresh') ?>
                <input type="hidden" name="action" value="grb_groupcast_refresh">
                <button type="submit" class="button button-secondary">🔄 دریافت / به‌روزرسانی لیست گروه‌ها</button>
            </form>
        </div>

        <?php if ( ! empty($groups) ): ?>
        <!-- فرم انتشار -->
        <form method="post" action="<?= admin_url('admin-post.php') ?>" id="grb-gc-form">
            <?php wp_nonce_field('grb_groupcast') ?>
            <input type="hidden" name="action" value="grb_groupcast">

            <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px">
                    <h2 style="margin:0;font-size:16px">۱) انتخاب گروه‌های مقصد</h2>
                    <div style="display:flex;gap:10px;align-items:center">
                        <input type="text" id="grb-gc-search" placeholder="جستجوی گروه..." style="padding:6px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px">
                        <label style="font-size:13px;cursor:pointer"><input type="checkbox" id="grb-gc-all"> انتخاب همه</label>
                        <span style="font-size:13px;color:#475569">انتخاب‌شده: <strong id="grb-gc-count">0</strong></span>
                    </div>
                </div>
                <div style="max-height:340px;overflow:auto;border:1px solid #e2e8f0;border-radius:10px;padding:6px">
                    <?php foreach ( $groups as $g ):
                        $guid  = (string) ($g['guid'] ?? '');
                        $title = (string) ($g['title'] ?? 'بدون‌نام');
                        $mem   = (int) ($g['members'] ?? 0);
                        if ( $guid === '' ) continue;
                    ?>
                    <label class="grb-gc-row" data-title="<?= esc_attr( mb_strtolower($title) ) ?>"
                           style="display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:8px;cursor:pointer">
                        <input type="checkbox" class="grb-gc-cb" name="gc_groups[]" value="<?= esc_attr($guid) ?>">
                        <span style="flex:1;font-size:14px"><?= esc_html($title) ?></span>
                        <?php if ($mem > 0): ?><span style="font-size:11px;color:#94a3b8"><?= number_format($mem) ?> عضو</span><?php endif; ?>
                    </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px">
                <h2 style="margin:0 0 12px;font-size:16px">۲) متن پیام</h2>
                <textarea name="gc_message" rows="7" class="large-text" required dir="rtl"
                          placeholder="متن اعلان را اینجا بنویسید... (قابل ویرایش)" style="font-family:Tahoma"></textarea>
                <p class="description" style="margin-top:8px">حداکثر ۴۰۰۰ کاراکتر. متن قبل از ارسال نهایی قابل ویرایش است.</p>

                <h2 style="margin:18px 0 12px;font-size:16px">۳) فاصله‌ی زمانی بین ارسال‌ها</h2>
                <div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap">
                    <label style="font-size:13px">حداقل (ثانیه):
                        <input type="number" name="gc_min" value="8" min="5" max="300" style="width:90px;padding:6px;border:1px solid #cbd5e1;border-radius:8px">
                    </label>
                    <label style="font-size:13px">حداکثر (ثانیه):
                        <input type="number" name="gc_max" value="15" min="5" max="300" style="width:90px;padding:6px;border:1px solid #cbd5e1;border-radius:8px">
                    </label>
                    <span style="font-size:12px;color:#64748b">بین هر دو گروه یک فاصله‌ی تصادفی در این بازه رعایت می‌شود.</span>
                </div>
            </div>

            <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06)">
                <p style="margin:0 0 12px;font-size:13px;color:#475569">
                    ۴) پس از بررسی، روی دکمه‌ی زیر بزنید. ارسال در پس‌زمینه و مرحله‌ای انجام می‌شود و هر لحظه قابل توقف است.
                </p>
                <button type="submit" class="button button-primary"
                        onclick="return grbGcConfirm()"
                        style="background:#16a34a;border-color:#16a34a;padding:8px 22px;font-weight:700">
                    📤 تأیید و شروع انتشار
                </button>
            </div>
        </form>

        <script>
        (function(){
            var cbs   = document.querySelectorAll('.grb-gc-cb');
            var all   = document.getElementById('grb-gc-all');
            var count = document.getElementById('grb-gc-count');
            var search= document.getElementById('grb-gc-search');
            function refresh(){
                var n=0; cbs.forEach(function(c){ if(c.checked) n++; });
                count.textContent = n;
            }
            cbs.forEach(function(c){ c.addEventListener('change', refresh); });
            if(all){ all.addEventListener('change', function(){
                document.querySelectorAll('.grb-gc-row').forEach(function(row){
                    if(row.style.display!=='none'){ row.querySelector('.grb-gc-cb').checked = all.checked; }
                });
                refresh();
            }); }
            if(search){ search.addEventListener('input', function(){
                var q=this.value.trim().toLowerCase();
                document.querySelectorAll('.grb-gc-row').forEach(function(row){
                    row.style.display = (!q || row.getAttribute('data-title').indexOf(q)!==-1) ? 'flex':'none';
                });
            }); }
            window.grbGcConfirm = function(){
                var n=0; cbs.forEach(function(c){ if(c.checked) n++; });
                if(n===0){ alert('حداقل یک گروه را انتخاب کنید.'); return false; }
                return confirm('پیام در '+n+' گروه منتشر شود؟ این کار به‌صورت مرحله‌ای انجام می‌شود.');
            };
        })();
        </script>
        <?php endif; /* groups */ ?>
        <?php endif; /* is_running */ ?>

        <!-- تاریخچه -->
        <?php if ( ! empty($history) ): ?>
        <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-top:18px">
            <h2 style="margin:0 0 14px;font-size:16px">📜 تاریخچه ۲۰ انتشار اخیر</h2>
            <table class="widefat striped" style="border-radius:8px;overflow:hidden">
                <thead>
                    <tr style="background:#f8fafc">
                        <th>تاریخ</th><th>گروه‌ها</th><th>موفق</th><th>ناموفق</th><th>وضعیت</th><th>پیام</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($history as $h):
                    $status_labels = ['done'=>'✅ پایان','stopped'=>'⏸ متوقف','running'=>'⏳ اجرا'];
                    $preview = mb_substr( $h['message'] ?? '', 0, 60 ) . ( mb_strlen($h['message'] ?? '') > 60 ? '…' : '' );
                ?>
                    <tr>
                        <td style="font-size:11px;direction:ltr;text-align:left"><?= esc_html($h['started'] ?? '') ?></td>
                        <td><?= number_format( (int)($h['total'] ?? 0) ) ?></td>
                        <td><strong style="color:#15803d"><?= number_format( (int)($h['sent'] ?? 0) ) ?></strong></td>
                        <td><strong style="color:#b91c1c"><?= number_format( (int)($h['failed'] ?? 0) ) ?></strong></td>
                        <td><?= esc_html( $status_labels[$h['status'] ?? ''] ?? ($h['status'] ?? '?') ) ?></td>
                        <td style="font-size:12px;color:#475569;max-width:300px"><?= esc_html($preview) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        </div></div>
        <?php
    }

    // ═══════════════════════════════════════════════════════════════════
    //  افزودن حساب/ربات به گروه‌ها (GroupJoin)
    // ═══════════════════════════════════════════════════════════════════
    private static function redirect_groupjoin( string $msg, string $type = 'info' ): void {
        wp_safe_redirect( add_query_arg([
            'page' => 'grb-groupjoin',
            'msg'  => rawurlencode( $msg ),
            'type' => $type,
        ], admin_url('admin.php') ) );
        exit;
    }

    // ─── handler: دریافت/به‌روزرسانی لیست گروه‌های مدیریتی ────────────
    public static function action_groupjoin_refresh(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_groupjoin_refresh');

        if ( ! class_exists('GRB_GroupJoin') ) {
            self::redirect_groupjoin('کلاس GroupJoin بارگذاری نشده', 'error');
        }
        $r = GRB_GroupJoin::refresh_groups();
        if ( ! empty($r['ok']) ) {
            self::redirect_groupjoin( '✅ ' . number_format( (int)$r['count'] ) . ' گروه مدیریتی دریافت شد', 'success' );
        }
        self::redirect_groupjoin( $r['error'] ?? 'خطا در دریافت گروه‌ها', 'error' );
    }

    // ─── handler: شروع افزودن ─────────────────────────────────────────
    public static function action_groupjoin_start(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_groupjoin');

        if ( ! class_exists('GRB_GroupJoin') || ! class_exists('GRB_Rubino') ) {
            self::redirect_groupjoin('کلاس‌های لازم بارگذاری نشده', 'error');
        }

        $target_in = sanitize_text_field( wp_unslash( $_POST['gj_target'] ?? '' ) );
        $guids = ( isset($_POST['gj_groups']) && is_array($_POST['gj_groups']) )
               ? array_map( 'sanitize_text_field', wp_unslash( $_POST['gj_groups'] ) )
               : [];
        $min = isset($_POST['gj_min']) ? (int) $_POST['gj_min'] : 8;
        $max = isset($_POST['gj_max']) ? (int) $_POST['gj_max'] : 15;

        if ( $target_in === '' ) {
            self::redirect_groupjoin( 'حساب/ربات هدف را وارد کنید (نام کاربری، لینک یا guid).', 'error' );
        }

        // تبدیل ورودی هدف به guid
        $resolved = GRB_Rubino::resolve_object_guid( $target_in );
        if ( empty( $resolved['ok'] ) || empty( $resolved['guid'] ) ) {
            self::redirect_groupjoin( 'هدف یافت نشد: ' . ( $resolved['error'] ?? 'نامشخص' ), 'error' );
        }

        $r = GRB_GroupJoin::start( $resolved['guid'], $target_in, $guids, $min, $max );
        if ( ! empty($r['success']) ) {
            self::redirect_groupjoin(
                '✅ عملیات آغاز شد — افزودن «' . $target_in . '» به ' . number_format( (int)$r['total'] ) . ' گروه در پس‌زمینه',
                'success'
            );
        }
        self::redirect_groupjoin( $r['message'] ?? 'خطا', 'error' );
    }

    // ─── handler: توقف افزودن ─────────────────────────────────────────
    public static function action_groupjoin_stop(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_groupjoin_stop');

        if ( ! class_exists('GRB_GroupJoin') ) {
            self::redirect_groupjoin('کلاس GroupJoin بارگذاری نشده', 'error');
        }
        $r = GRB_GroupJoin::stop();
        self::redirect_groupjoin(
            ! empty($r['success']) ? '⏸ ' . $r['message'] : ( $r['message'] ?? 'خطا' ),
            ! empty($r['success']) ? 'warning' : 'error'
        );
    }

    // ─── صفحه افزودن به گروه‌ها ────────────────────────────────────────
    public static function render_groupjoin_page(): void {
        if ( ! current_user_can('manage_options') ) return;

        if ( ! class_exists('GRB_GroupJoin') || ! class_exists('GRB_Rubino') ) {
            echo '<div class="wrap"><div class="notice notice-error"><p>کلاس‌های لازم بارگذاری نشده‌اند.</p></div></div>';
            return;
        }

        $msg   = sanitize_text_field( wp_unslash( $_GET['msg']  ?? '' ) );
        $msg_t = sanitize_text_field( $_GET['type'] ?? 'info' );

        $logged_in  = GRB_Rubino::is_logged_in();
        $cache      = GRB_GroupJoin::get_groups();
        $groups     = $cache['groups'] ?? [];
        $cache_time = (int) ( $cache['time'] ?? 0 );
        $current    = GRB_GroupJoin::get_current();
        $history    = GRB_GroupJoin::get_history();
        $is_running = ! empty($current) && in_array( ($current['status'] ?? ''), ['queued','running'], true );

        self::page_header('➕', 'افزودن به گروه‌ها', 'افزودن مرحله‌ای یک حساب/ربات به گروه‌های مدیریتیِ اکانت روبیکا');
        ?>
        <div class="grb-admin-wrap"><div class="grb-inner">

        <?php if ($msg): ?>
            <div class="notice notice-<?= esc_attr($msg_t === 'error' ? 'error' : ($msg_t === 'warning' ? 'warning' : 'success')) ?> is-dismissible">
                <p><?= esc_html( rawurldecode($msg) ) ?></p>
            </div>
        <?php endif; ?>

        <?php if ( ! $logged_in ): ?>
            <div class="notice notice-warning" style="border-radius:10px">
                <p>برای استفاده از این قابلیت ابتدا باید اکانت روبیکا متصل باشد.
                <a href="<?= esc_url( admin_url('admin.php?page=grb-rubino-accounts') ) ?>">رفتن به صفحه‌ی حساب‌های سلف</a></p>
            </div>
            </div></div>
            <?php
            return;
        endif;
        ?>

        <?php if ( $is_running ):
            $total    = (int) ($current['total'] ?? 0);
            $added    = (int) ($current['added'] ?? 0);
            $failed   = (int) ($current['failed'] ?? 0);
            $progress = $total ? round( (($added + $failed) / $total) * 100 ) : 0;
        ?>
        <!-- عملیات فعال -->
        <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:12px;padding:18px;margin-bottom:18px">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
                <div>
                    <h2 style="margin:0 0 6px;font-size:16px;color:#92400e">⏳ افزودن در حال اجرا</h2>
                    <p style="margin:0;font-size:13px;color:#78350f">هدف: <code style="background:#fef3c7"><?= esc_html($current['target_label'] ?? '') ?></code> •
                    فاصله: <?= esc_html( (int)($current['min_delay'] ?? 0) ) ?> تا <?= esc_html( (int)($current['max_delay'] ?? 0) ) ?> ثانیه</p>
                </div>
                <form method="post" action="<?= admin_url('admin-post.php') ?>" onsubmit="return confirm('عملیات متوقف شود؟ گروه‌هایی که عضو به آن‌ها اضافه شده برگشت نمی‌خورند.')" style="margin:0">
                    <?php wp_nonce_field('grb_groupjoin_stop') ?>
                    <input type="hidden" name="action" value="grb_groupjoin_stop">
                    <button type="submit" class="button button-secondary" style="background:#dc2626;color:#fff;border-color:#dc2626">⏹ توقف عملیات</button>
                </form>
            </div>
            <div style="margin-top:14px">
                <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:6px">
                    <strong>پیشرفت: <?= esc_html($added + $failed) ?> / <?= esc_html($total) ?></strong>
                    <span><?= esc_html($progress) ?>٪</span>
                </div>
                <div style="height:14px;background:#fff;border-radius:8px;overflow:hidden;border:1px solid #fcd34d">
                    <div style="width:<?= esc_attr($progress) ?>%;height:100%;background:linear-gradient(90deg,#f59e0b,#d97706);transition:width .5s"></div>
                </div>
                <div style="display:flex;gap:14px;margin-top:10px;font-size:12px;color:#475569">
                    <span>✅ افزوده‌شده: <strong style="color:#15803d"><?= esc_html($added) ?></strong></span>
                    <span>❌ ناموفق: <strong style="color:#b91c1c"><?= esc_html($failed) ?></strong></span>
                    <span>⏳ باقی‌مانده: <strong><?= esc_html( max(0, $total - $added - $failed) ) ?></strong></span>
                </div>
                <?php if ( ! empty($current['last_error']) ): ?>
                <div style="margin-top:10px;padding:10px;background:#fee2e2;border:1px solid #fca5a5;border-radius:8px;font-size:11px;color:#7f1d1d;word-break:break-all">
                    🔍 آخرین خطا: <code style="background:transparent"><?= esc_html($current['last_error']) ?></code>
                </div>
                <?php endif; ?>
            </div>
            <p style="color:#78350f;font-size:12px;margin:12px 0 0">این صفحه هر ۷ ثانیه به‌صورت خودکار به‌روزرسانی می‌شود.</p>
        </div>
        <script>setTimeout(function(){ location.reload(); }, 7000);</script>

        <?php else: ?>

        <!-- دریافت/به‌روزرسانی لیست گروه‌ها -->
        <div style="background:#fff;border-radius:12px;padding:18px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
            <div>
                <h2 style="margin:0 0 6px;font-size:16px">👥 گروه‌هایی که در آن‌ها مدیر/مالک هستید</h2>
                <p style="margin:0;font-size:12px;color:#64748b">
                    <?php if ( $cache_time ): ?>
                        <?= number_format( count($groups) ) ?> گروه •
                        آخرین به‌روزرسانی: <?= esc_html( date_i18n('Y/m/d H:i', $cache_time) ) ?>
                    <?php else: ?>
                        هنوز لیستی دریافت نشده است. ابتدا روی دکمه‌ی روبه‌رو بزنید.
                    <?php endif; ?>
                </p>
            </div>
            <form method="post" action="<?= admin_url('admin-post.php') ?>" style="margin:0">
                <?php wp_nonce_field('grb_groupjoin_refresh') ?>
                <input type="hidden" name="action" value="grb_groupjoin_refresh">
                <button type="submit" class="button button-secondary">🔄 دریافت / به‌روزرسانی لیست گروه‌ها</button>
            </form>
        </div>

        <?php if ( ! empty($groups) ): ?>
        <!-- فرم افزودن -->
        <form method="post" action="<?= admin_url('admin-post.php') ?>" id="grb-gj-form">
            <?php wp_nonce_field('grb_groupjoin') ?>
            <input type="hidden" name="action" value="grb_groupjoin">

            <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px">
                <h2 style="margin:0 0 12px;font-size:16px">۱) حساب/ربات هدف</h2>
                <input type="text" name="gj_target" class="large-text" required dir="ltr"
                       placeholder="نام کاربری (مثل @myaccount)، لینک rubika.ir یا guid خام"
                       style="font-family:monospace">
                <p class="description" style="margin-top:8px">
                    این حساب/ربات به گروه‌های انتخاب‌شده اضافه می‌شود. توجه: اکانت سلف باید در هر گروه مجوز «افزودن عضو» داشته باشد.
                </p>
            </div>

            <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px">
                    <h2 style="margin:0;font-size:16px">۲) انتخاب گروه‌های مقصد</h2>
                    <div style="display:flex;gap:10px;align-items:center">
                        <input type="text" id="grb-gj-search" placeholder="جستجوی گروه..." style="padding:6px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px">
                        <label style="font-size:13px;cursor:pointer"><input type="checkbox" id="grb-gj-all"> انتخاب همه</label>
                        <span style="font-size:13px;color:#475569">انتخاب‌شده: <strong id="grb-gj-count">0</strong></span>
                    </div>
                </div>
                <div style="max-height:340px;overflow:auto;border:1px solid #e2e8f0;border-radius:10px;padding:6px">
                    <?php foreach ( $groups as $g ):
                        $guid  = (string) ($g['guid'] ?? '');
                        $title = (string) ($g['title'] ?? 'بدون‌نام');
                        $mem   = (int) ($g['members'] ?? 0);
                        $role  = (string) ($g['role'] ?? '');
                        $can   = ! empty($g['can_add']);
                        if ( $guid === '' ) continue;
                        $role_fa = $role === 'owner' ? 'مالک' : ( $role === 'admin' ? 'مدیر' : 'نامشخص' );
                    ?>
                    <label class="grb-gj-row" data-title="<?= esc_attr( mb_strtolower($title) ) ?>"
                           style="display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:8px;cursor:pointer<?= $can ? '' : ';opacity:.55' ?>">
                        <input type="checkbox" class="grb-gj-cb" name="gj_groups[]" value="<?= esc_attr($guid) ?>" <?= $can ? '' : 'disabled' ?>>
                        <span style="flex:1;font-size:14px"><?= esc_html($title) ?></span>
                        <span style="font-size:11px;color:#0369a1;background:#e0f2fe;border-radius:6px;padding:1px 7px"><?= esc_html($role_fa) ?></span>
                        <?php if (!$can): ?><span style="font-size:11px;color:#b91c1c">بدون مجوز افزودن</span><?php endif; ?>
                        <?php if ($mem > 0): ?><span style="font-size:11px;color:#94a3b8"><?= number_format($mem) ?> عضو</span><?php endif; ?>
                    </label>
                    <?php endforeach; ?>
                </div>
                <p class="description" style="margin-top:8px">فقط گروه‌هایی که در آن‌ها مجوز افزودن عضو دارید قابل‌انتخاب‌اند.</p>
            </div>

            <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px">
                <h2 style="margin:0 0 12px;font-size:16px">۳) فاصله‌ی زمانی بین افزودن‌ها</h2>
                <div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap">
                    <label style="font-size:13px">حداقل (ثانیه):
                        <input type="number" name="gj_min" value="8" min="8" max="300" style="width:90px;padding:6px;border:1px solid #cbd5e1;border-radius:8px">
                    </label>
                    <label style="font-size:13px">حداکثر (ثانیه):
                        <input type="number" name="gj_max" value="15" min="8" max="300" style="width:90px;padding:6px;border:1px solid #cbd5e1;border-radius:8px">
                    </label>
                    <span style="font-size:12px;color:#64748b">بین هر دو گروه یک فاصله‌ی تصادفی در این بازه رعایت می‌شود (برای رعایت محدودیت نرخ پلتفرم).</span>
                </div>
            </div>

            <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06)">
                <p style="margin:0 0 12px;font-size:13px;color:#475569">
                    ۴) پس از بررسی، روی دکمه‌ی زیر بزنید. افزودن در پس‌زمینه و مرحله‌ای انجام می‌شود و هر لحظه قابل توقف است.
                </p>
                <button type="submit" class="button button-primary"
                        onclick="return grbGjConfirm()"
                        style="background:#16a34a;border-color:#16a34a;padding:8px 22px;font-weight:700">
                    ➕ تأیید و شروع افزودن
                </button>
            </div>
        </form>

        <script>
        (function(){
            var cbs   = document.querySelectorAll('.grb-gj-cb');
            var all   = document.getElementById('grb-gj-all');
            var count = document.getElementById('grb-gj-count');
            var search= document.getElementById('grb-gj-search');
            function refresh(){
                var n=0; cbs.forEach(function(c){ if(c.checked) n++; });
                count.textContent = n;
            }
            cbs.forEach(function(c){ c.addEventListener('change', refresh); });
            if(all){ all.addEventListener('change', function(){
                document.querySelectorAll('.grb-gj-row').forEach(function(row){
                    var cb = row.querySelector('.grb-gj-cb');
                    if(row.style.display!=='none' && cb && !cb.disabled){ cb.checked = all.checked; }
                });
                refresh();
            }); }
            if(search){ search.addEventListener('input', function(){
                var q=this.value.trim().toLowerCase();
                document.querySelectorAll('.grb-gj-row').forEach(function(row){
                    row.style.display = (!q || row.getAttribute('data-title').indexOf(q)!==-1) ? 'flex':'none';
                });
            }); }
            window.grbGjConfirm = function(){
                var t=document.querySelector('input[name="gj_target"]');
                if(t && !t.value.trim()){ alert('حساب/ربات هدف را وارد کنید.'); return false; }
                var n=0; cbs.forEach(function(c){ if(c.checked) n++; });
                if(n===0){ alert('حداقل یک گروه را انتخاب کنید.'); return false; }
                return confirm('این حساب/ربات به '+n+' گروه اضافه شود؟ این کار به‌صورت مرحله‌ای انجام می‌شود.');
            };
        })();
        </script>
        <?php endif; /* groups */ ?>
        <?php endif; /* is_running */ ?>

        <!-- تاریخچه -->
        <?php if ( ! empty($history) ): ?>
        <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-top:18px">
            <h2 style="margin:0 0 14px;font-size:16px">📜 تاریخچه ۲۰ عملیات اخیر</h2>
            <table class="widefat striped" style="border-radius:8px;overflow:hidden">
                <thead>
                    <tr style="background:#f8fafc">
                        <th>تاریخ</th><th>هدف</th><th>گروه‌ها</th><th>افزوده‌شده</th><th>ناموفق</th><th>وضعیت</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($history as $h):
                    $status_labels = ['done'=>'✅ پایان','stopped'=>'⏸ متوقف','running'=>'⏳ اجرا'];
                ?>
                    <tr>
                        <td style="font-size:11px;direction:ltr;text-align:left"><?= esc_html($h['started'] ?? '') ?></td>
                        <td style="font-size:12px;direction:ltr;text-align:left"><?= esc_html($h['target_label'] ?? '') ?></td>
                        <td><?= number_format( (int)($h['total'] ?? 0) ) ?></td>
                        <td><strong style="color:#15803d"><?= number_format( (int)($h['added'] ?? 0) ) ?></strong></td>
                        <td><strong style="color:#b91c1c"><?= number_format( (int)($h['failed'] ?? 0) ) ?></strong></td>
                        <td><?= esc_html( $status_labels[$h['status'] ?? ''] ?? ($h['status'] ?? '?') ) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        </div></div>
        <?php
    }

    // ═══════════════════════════════════════════════════════════════════
    //  پیوستن سلف به گروه‌ها از روی لینک‌های یک کانال (GroupHarvest)
    // ═══════════════════════════════════════════════════════════════════
    private static function redirect_groupharvest( string $msg, string $type = 'info' ): void {
        wp_safe_redirect( add_query_arg([
            'page' => 'grb-groupharvest',
            'msg'  => rawurlencode( $msg ),
            'type' => $type,
        ], admin_url('admin.php') ) );
        exit;
    }

    // ─── handler: اسکن کانال و استخراج لینک‌ها ────────────────────────
    public static function action_groupharvest_scan(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_groupharvest_scan');

        if ( ! class_exists('GRB_GroupHarvest') ) {
            self::redirect_groupharvest('کلاس GroupHarvest بارگذاری نشده', 'error');
        }
        $channel = sanitize_text_field( wp_unslash( $_POST['gh_channel'] ?? '' ) );
        $maxmsg  = isset($_POST['gh_max']) ? (int) $_POST['gh_max'] : 300;

        $r = GRB_GroupHarvest::scan( $channel, $maxmsg );
        if ( ! empty($r['ok']) ) {
            self::redirect_groupharvest(
                '✅ ' . number_format( (int)$r['scanned'] ) . ' پیام اسکن شد — ' . number_format( (int)$r['count'] ) . ' لینک گروه استخراج شد',
                'success'
            );
        }
        self::redirect_groupharvest( $r['error'] ?? 'خطا در اسکن کانال', 'error' );
    }

    // ─── handler: شروع عضویت ──────────────────────────────────────────
    public static function action_groupharvest_start(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_groupharvest');

        if ( ! class_exists('GRB_GroupHarvest') ) {
            self::redirect_groupharvest('کلاس GroupHarvest بارگذاری نشده', 'error');
        }
        $links = ( isset($_POST['gh_links']) && is_array($_POST['gh_links']) )
               ? array_map( 'sanitize_text_field', wp_unslash( $_POST['gh_links'] ) )
               : [];
        $min = isset($_POST['gh_min']) ? (int) $_POST['gh_min'] : 12;
        $max = isset($_POST['gh_max_delay']) ? (int) $_POST['gh_max_delay'] : 30;

        $r = GRB_GroupHarvest::start( $links, $min, $max );
        if ( ! empty($r['success']) ) {
            self::redirect_groupharvest(
                '✅ عملیات آغاز شد — عضویت سلف در ' . number_format( (int)$r['total'] ) . ' گروه در پس‌زمینه',
                'success'
            );
        }
        self::redirect_groupharvest( $r['message'] ?? 'خطا', 'error' );
    }

    // ─── handler: پاک‌کردن سابقه‌ی عضویت ──────────────────────────────
    public static function action_groupharvest_reset(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_groupharvest_reset');

        if ( ! class_exists('GRB_GroupHarvest') ) {
            self::redirect_groupharvest('کلاس GroupHarvest بارگذاری نشده', 'error');
        }
        GRB_GroupHarvest::reset_joined();
        self::redirect_groupharvest( '🧹 سابقه‌ی عضویت پاک شد.', 'warning' );
    }

    // ─── handler: شروع دستیِ مجددِ عملیاتِ متوقف‌شده ───────────────────
    public static function action_groupharvest_resume_now(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_groupharvest_resume');

        if ( class_exists('GRB_GroupHarvest') ) {
            GRB_GroupHarvest::resume( true );
        }
        self::redirect_groupharvest( '▶️ عملیات از سر گرفته شد.', 'success' );
    }

    // ─── handler: ذخیره‌ی تنظیمات پیام خوش‌آمد ─────────────────────────
    public static function action_groupwelcome_save(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_groupwelcome_save');

        if ( ! class_exists('GRB_GroupWelcome') ) {
            self::redirect_groupharvest('کلاس GroupWelcome بارگذاری نشده', 'error');
        }
        $enabled = ! empty( $_POST['gw_enabled'] );
        $text    = sanitize_textarea_field( wp_unslash( $_POST['gw_text'] ?? '' ) );
        $delay   = isset($_POST['gw_delay']) ? (int) $_POST['gw_delay'] : 60;

        GRB_GroupWelcome::save( $enabled, $text, $delay );
        self::redirect_groupharvest( '✅ تنظیمات پیام خوش‌آمد ذخیره شد.', 'success' );
    }

    // ─── handler: توقف ────────────────────────────────────────────────
    public static function action_groupharvest_stop(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_groupharvest_stop');

        if ( ! class_exists('GRB_GroupHarvest') ) {
            self::redirect_groupharvest('کلاس GroupHarvest بارگذاری نشده', 'error');
        }
        $r = GRB_GroupHarvest::stop();
        self::redirect_groupharvest(
            ! empty($r['success']) ? '⏸ ' . $r['message'] : ( $r['message'] ?? 'خطا' ),
            ! empty($r['success']) ? 'warning' : 'error'
        );
    }

    // ─── صفحه پیوستن از کانال ─────────────────────────────────────────
    public static function render_groupharvest_page(): void {
        if ( ! current_user_can('manage_options') ) return;

        if ( ! class_exists('GRB_GroupHarvest') || ! class_exists('GRB_Rubino') ) {
            echo '<div class="wrap"><div class="notice notice-error"><p>کلاس‌های لازم بارگذاری نشده‌اند.</p></div></div>';
            return;
        }

        $msg   = sanitize_text_field( wp_unslash( $_GET['msg']  ?? '' ) );
        $msg_t = sanitize_text_field( $_GET['type'] ?? 'info' );

        $logged_in  = GRB_Rubino::is_logged_in();
        $cache      = GRB_GroupHarvest::get_links();
        $links      = $cache['links'] ?? [];
        $cache_time = (int) ( $cache['time'] ?? 0 );
        $scanned    = (int) ( $cache['scanned'] ?? 0 );
        $last_chan  = (string) ( $cache['channel'] ?? '' );
        $current    = GRB_GroupHarvest::get_current();
        $history    = GRB_GroupHarvest::get_history();
        $is_running = ! empty($current) && in_array( ($current['status'] ?? ''), ['queued','running'], true );
        $is_paused  = ! empty($current) && ($current['status'] ?? '') === 'paused_error';

        self::page_header('🔗', 'پیوستن از کانال', 'استخراج لینک گروه‌ها از یک کانال و عضویت مرحله‌ای اکانت سلف');
        ?>
        <div class="grb-admin-wrap"><div class="grb-inner">

        <?php if ($msg): ?>
            <div class="notice notice-<?= esc_attr($msg_t === 'error' ? 'error' : ($msg_t === 'warning' ? 'warning' : 'success')) ?> is-dismissible">
                <p><?= esc_html( rawurldecode($msg) ) ?></p>
            </div>
        <?php endif; ?>

        <?php if ( ! $logged_in ): ?>
            <div class="notice notice-warning" style="border-radius:10px">
                <p>برای استفاده از این قابلیت ابتدا باید اکانت روبیکا متصل باشد.
                <a href="<?= esc_url( admin_url('admin.php?page=grb-rubino-accounts') ) ?>">رفتن به صفحه‌ی حساب‌های سلف</a></p>
            </div>
            </div></div>
            <?php
            return;
        endif;
        ?>

        <?php
        // ─── تنظیمات پیام خوش‌آمد پس از عضویت ───
        $gw_on    = class_exists('GRB_GroupWelcome') ? GRB_GroupWelcome::is_enabled() : false;
        $gw_text  = class_exists('GRB_GroupWelcome') ? GRB_GroupWelcome::get_text()   : '';
        $gw_delay = class_exists('GRB_GroupWelcome') ? GRB_GroupWelcome::get_delay()  : 60;
        ?>
        <form method="post" action="<?= admin_url('admin-post.php') ?>" style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px;border:1px solid #e0e7ff">
            <?php wp_nonce_field('grb_groupwelcome_save') ?>
            <input type="hidden" name="action" value="grb_groupwelcome_save">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px">
                <h2 style="margin:0;font-size:16px">💬 پیام خوش‌آمد پس از عضویت</h2>
                <label style="font-size:13px;cursor:pointer;background:#eef2ff;padding:4px 12px;border-radius:8px">
                    <input type="checkbox" name="gw_enabled" value="1" <?= $gw_on ? 'checked' : '' ?>> فعال
                </label>
            </div>
            <p style="margin:0 0 10px;font-size:12px;color:#64748b">پس از هر بار عضویتِ موفق در یک گروه، این پیام با تأخیرِ تعیین‌شده از طرف اکانت سلف در همان گروه ارسال می‌شود.</p>
            <textarea name="gw_text" rows="4" class="large-text" dir="rtl"
                      placeholder="متن خوش‌آمد/اطلاع‌رسانی... (خالی‌گذاشتن یعنی غیرفعال)"
                      style="font-family:Tahoma"><?= esc_textarea($gw_text) ?></textarea>
            <div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin-top:12px">
                <label style="font-size:13px">تأخیر پس از عضویت (ثانیه):
                    <input type="number" name="gw_delay" value="<?= esc_attr($gw_delay) ?>" min="0" max="86400" style="width:110px;padding:6px;border:1px solid #cbd5e1;border-radius:8px">
                </label>
                <span style="font-size:12px;color:#64748b">مثلاً ۶۰ یعنی یک دقیقه بعد از join. حداکثر ۸۶۴۰۰ (۲۴ ساعت).</span>
                <button type="submit" class="button button-secondary">💾 ذخیره تنظیمات خوش‌آمد</button>
            </div>
        </form>

        <?php if ( $is_running ):
            $total    = (int) ($current['total'] ?? 0);
            $joined   = (int) ($current['joined'] ?? 0);
            $failed   = (int) ($current['failed'] ?? 0);
            $progress = $total ? round( (($joined + $failed) / $total) * 100 ) : 0;
        ?>
        <!-- عملیات فعال -->
        <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:12px;padding:18px;margin-bottom:18px">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
                <div>
                    <h2 style="margin:0 0 6px;font-size:16px;color:#92400e">⏳ عضویت در حال اجرا</h2>
                    <p style="margin:0;font-size:13px;color:#78350f">اکانت سلف یک‌به‌یک در گروه‌ها join می‌شود •
                    فاصله: <?= esc_html( (int)($current['min_delay'] ?? 0) ) ?> تا <?= esc_html( (int)($current['max_delay'] ?? 0) ) ?> ثانیه</p>
                    <?php $gh_accts = (array)($current['accounts'] ?? []); if ( count($gh_accts) > 0 ): ?>
                    <p style="margin:6px 0 0;font-size:12px;color:#92400e">🔄 چرخش اکانت: اکانت <?= (int)($current['acct_pos'] ?? 0) + 1 ?> از <?= count($gh_accts) ?> • هر <?= (int) GRB_GroupHarvest::ACCT_BATCH ?> عضویت یک‌بار تعویض • این بَچ: <?= (int)($current['batch_done'] ?? 0) ?>/<?= (int) GRB_GroupHarvest::ACCT_BATCH ?></p>
                    <?php endif; ?>
                </div>
                <form method="post" action="<?= admin_url('admin-post.php') ?>" onsubmit="return confirm('عملیات متوقف شود؟ گروه‌هایی که عضو شده‌اید برگشت نمی‌خورند.')" style="margin:0">
                    <?php wp_nonce_field('grb_groupharvest_stop') ?>
                    <input type="hidden" name="action" value="grb_groupharvest_stop">
                    <button type="submit" class="button button-secondary" style="background:#dc2626;color:#fff;border-color:#dc2626">⏹ توقف عملیات</button>
                </form>
            </div>
            <div style="margin-top:14px">
                <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:6px">
                    <strong>پیشرفت: <?= esc_html($joined + $failed) ?> / <?= esc_html($total) ?></strong>
                    <span><?= esc_html($progress) ?>٪</span>
                </div>
                <div style="height:14px;background:#fff;border-radius:8px;overflow:hidden;border:1px solid #fcd34d">
                    <div style="width:<?= esc_attr($progress) ?>%;height:100%;background:linear-gradient(90deg,#f59e0b,#d97706);transition:width .5s"></div>
                </div>
                <div style="display:flex;gap:14px;margin-top:10px;font-size:12px;color:#475569">
                    <span>✅ عضو شد: <strong style="color:#15803d"><?= esc_html($joined) ?></strong></span>
                    <span>❌ ناموفق: <strong style="color:#b91c1c"><?= esc_html($failed) ?></strong></span>
                    <span>⏳ باقی‌مانده: <strong><?= esc_html( max(0, $total - $joined - $failed) ) ?></strong></span>
                </div>
                <?php if ( ! empty($current['last_error']) ): ?>
                <div style="margin-top:10px;padding:10px;background:#fee2e2;border:1px solid #fca5a5;border-radius:8px;font-size:11px;color:#7f1d1d;word-break:break-all">
                    🔍 آخرین خطا: <code style="background:transparent"><?= esc_html($current['last_error']) ?></code>
                </div>
                <?php endif; ?>
            </div>
            <p style="color:#78350f;font-size:12px;margin:12px 0 0">این صفحه هر ۷ ثانیه به‌صورت خودکار به‌روزرسانی می‌شود.</p>
        </div>
        <script>setTimeout(function(){ location.reload(); }, 7000);</script>

        <?php elseif ( $is_paused ):
            $next = wp_next_scheduled('grb_groupharvest_resume');
            $rc   = (int) ($current['resume_count'] ?? 0);
            $nacc = count( (array)($current['accounts'] ?? []) );
        ?>
        <!-- متوقف‌شده چون همه‌ی اکانت‌ها خطا دادند -->
        <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:12px;padding:18px;margin-bottom:18px">
            <h2 style="margin:0 0 6px;font-size:16px;color:#991b1b">⛔️ عملیات متوقف شد — همه‌ی اکانت‌ها خطا دادند</h2>
            <p style="margin:0;font-size:13px;color:#7f1d1d">
                هر <?= $nacc ?> اکانت پشت‌سرهم به سقف <?= (int) GRB_GroupHarvest::PER_ACCT_FAIL_LIMIT ?> خطای پیاپی رسیدند
                (احتمال محدودیت موقتِ همه‌ی سلف‌ها). <?= number_format( (int)($current['joined'] ?? 0) ) ?> عضویت موفق تا اینجا.
            </p>
            <?php if ( ! empty($current['last_error']) ): ?>
            <p style="margin:8px 0 0;font-size:11px;color:#7f1d1d;word-break:break-all">آخرین خطا: <code style="background:transparent"><?= esc_html($current['last_error']) ?></code></p>
            <?php endif; ?>
            <p style="margin:10px 0 0;font-size:13px;color:#1e3a8a">
                ⏰ شروع خودکارِ مجدد:
                <?php if ( $next ): ?><strong><?= esc_html( date_i18n('Y/m/d H:i', $next) ) ?></strong> (تلاش <?= $rc + 1 ?> از <?= (int) GRB_GroupHarvest::MAX_RESUMES ?>)<?php else: ?>زمان‌بندی نشده<?php endif; ?>
            </p>
            <div style="display:flex;gap:10px;margin-top:14px;flex-wrap:wrap">
                <form method="post" action="<?= admin_url('admin-post.php') ?>" style="margin:0">
                    <?php wp_nonce_field('grb_groupharvest_resume') ?>
                    <input type="hidden" name="action" value="grb_groupharvest_resume">
                    <button type="submit" class="button button-primary" style="background:#16a34a;border-color:#16a34a">▶️ شروع همین حالا</button>
                </form>
                <form method="post" action="<?= admin_url('admin-post.php') ?>" onsubmit="return confirm('عملیات کاملاً لغو شود؟')" style="margin:0">
                    <?php wp_nonce_field('grb_groupharvest_stop') ?>
                    <input type="hidden" name="action" value="grb_groupharvest_stop">
                    <button type="submit" class="button button-secondary" style="background:#dc2626;color:#fff;border-color:#dc2626">⏹ لغو کامل</button>
                </form>
            </div>
            <p style="margin:12px 0 0;font-size:12px;color:#64748b">باقی‌مانده: <?= number_format( count( (array)($current['targets'] ?? []) ) ) ?> گروه</p>
        </div>

        <?php else: ?>

        <!-- مرحله ۱: اسکن کانال -->
        <form method="post" action="<?= admin_url('admin-post.php') ?>" style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px">
            <?php wp_nonce_field('grb_groupharvest_scan') ?>
            <input type="hidden" name="action" value="grb_groupharvest_scan">
            <h2 style="margin:0 0 12px;font-size:16px">۱) کانالِ حاوی لینک گروه‌ها</h2>
            <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end">
                <div style="flex:1;min-width:240px">
                    <input type="text" name="gh_channel" class="large-text" dir="ltr"
                           value="<?= esc_attr($last_chan) ?>"
                           placeholder="یوزرنیم کانال (@mychannel)، لینک عمومی rubika.ir یا guid" style="font-family:monospace">
                </div>
                <label style="font-size:13px">تعداد پیام برای اسکن:
                    <input type="number" name="gh_max" value="300" min="20" max="2000" step="20" style="width:100px;padding:6px;border:1px solid #cbd5e1;border-radius:8px">
                </label>
                <button type="submit" class="button button-secondary">🔍 اسکن کانال و استخراج لینک‌ها</button>
            </div>
            <p class="description" style="margin-top:8px">اکانت سلف باید عضو/مشترک این کانال باشد تا بتواند پیام‌ها را بخواند.</p>
        </form>

        <?php $gh_joined_n = class_exists('GRB_GroupHarvest') ? GRB_GroupHarvest::get_joined_count() : 0; ?>
        <?php if ( $gh_joined_n > 0 ): ?>
        <form method="post" action="<?= admin_url('admin-post.php') ?>"
              onsubmit="return confirm('سابقه‌ی عضویت پاک شود؟ پس از این، گروه‌هایی که قبلاً عضو شده‌ای دوباره در نتایج اسکن ظاهر می‌شوند.')"
              style="margin:-8px 0 18px;display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <?php wp_nonce_field('grb_groupharvest_reset') ?>
            <input type="hidden" name="action" value="grb_groupharvest_reset">
            <span style="font-size:12px;color:#64748b">🧠 <?= number_format($gh_joined_n) ?> گروه در سابقه‌ی عضویت ثبت شده و از اسکن‌های بعدی حذف می‌شوند.</span>
            <button type="submit" class="button-link" style="color:#b91c1c;font-size:12px">🧹 پاک‌کردن سابقه</button>
        </form>
        <?php endif; ?>

        <?php if ( ! empty($links) ): ?>
        <!-- مرحله ۲: انتخاب لینک‌ها و شروع -->
        <form method="post" action="<?= admin_url('admin-post.php') ?>" id="grb-gh-form">
            <?php wp_nonce_field('grb_groupharvest') ?>
            <input type="hidden" name="action" value="grb_groupharvest">

            <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px">
                    <div>
                        <h2 style="margin:0;font-size:16px">۲) لینک‌های استخراج‌شده</h2>
                        <p style="margin:4px 0 0;font-size:12px;color:#64748b">
                            <?= number_format( count($links) ) ?> لینک یکتا •
                            از <?= number_format($scanned) ?> پیام •
                            <?php if ($cache_time): ?>آخرین اسکن: <?= esc_html( date_i18n('Y/m/d H:i', $cache_time) ) ?><?php endif; ?>
                        </p>
                    </div>
                    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
                        <input type="text" id="grb-gh-search" placeholder="جستجو..." style="padding:6px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px">
                        <button type="button" id="grb-gh-cap" class="button button-small">✅ انتخاب تا سقف (<?= (int) GRB_GroupHarvest::HARD_CAP ?>)</button>
                        <label style="font-size:13px;cursor:pointer"><input type="checkbox" id="grb-gh-all" checked> انتخاب همه</label>
                        <span style="font-size:13px;color:#475569">انتخاب‌شده: <strong id="grb-gh-count">0</strong> / <?= (int) GRB_GroupHarvest::HARD_CAP ?></span>
                    </div>
                </div>
                <div style="max-height:340px;overflow:auto;border:1px solid #e2e8f0;border-radius:10px;padding:6px">
                    <?php foreach ( $links as $l ):
                        $l = (string) $l;
                        if ( $l === '' ) continue;
                    ?>
                    <label class="grb-gh-row" data-title="<?= esc_attr( strtolower($l) ) ?>"
                           style="display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:8px;cursor:pointer">
                        <input type="checkbox" class="grb-gh-cb" name="gh_links[]" value="<?= esc_attr($l) ?>" checked>
                        <span style="flex:1;font-size:13px;direction:ltr;text-align:left;font-family:monospace"><?= esc_html($l) ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px">
                <h2 style="margin:0 0 12px;font-size:16px">۳) فاصله‌ی زمانی بین عضویت‌ها</h2>
                <div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap">
                    <label style="font-size:13px">حداقل (ثانیه):
                        <input type="number" name="gh_min" value="12" min="10" max="600" style="width:90px;padding:6px;border:1px solid #cbd5e1;border-radius:8px">
                    </label>
                    <label style="font-size:13px">حداکثر (ثانیه):
                        <input type="number" name="gh_max_delay" value="30" min="10" max="600" style="width:90px;padding:6px;border:1px solid #cbd5e1;border-radius:8px">
                    </label>
                    <span style="font-size:12px;color:#64748b">join شدن پی‌درپی ریسک محدودیت دارد؛ فاصله‌ی بیشتر امن‌تر است.</span>
                </div>
            </div>

            <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06)">
                <p style="margin:0 0 12px;font-size:13px;color:#475569">
                    ۴) پس از بررسی، روی دکمه‌ی زیر بزنید. اکانت سلف به‌صورت مرحله‌ای و یک‌به‌یک در گروه‌ها عضو می‌شود و هر لحظه قابل توقف است.
                </p>
                <button type="submit" class="button button-primary"
                        onclick="return grbGhConfirm()"
                        style="background:#16a34a;border-color:#16a34a;padding:8px 22px;font-weight:700">
                    🔗 تأیید و شروع عضویت
                </button>
            </div>
        </form>

        <script>
        (function(){
            var CAP   = <?= (int) GRB_GroupHarvest::HARD_CAP ?>;
            var cbs   = Array.prototype.slice.call(document.querySelectorAll('.grb-gh-cb'));
            var all   = document.getElementById('grb-gh-all');
            var capBtn= document.getElementById('grb-gh-cap');
            var count = document.getElementById('grb-gh-count');
            var search= document.getElementById('grb-gh-search');
            function refresh(){
                var n=0; cbs.forEach(function(c){ if(c.checked) n++; });
                if(count) count.textContent = n;
            }
            // فقط تا سقف CAP را تیک بزن (اولین‌ها)؛ بقیه را بردار
            function selectUpToCap(){
                var n=0;
                cbs.forEach(function(c){
                    if(n < CAP){ c.checked = true; n++; }
                    else { c.checked = false; }
                });
                if(all){ all.checked = (cbs.length <= CAP); }
                refresh();
            }
            cbs.forEach(function(c){ c.addEventListener('change', function(){
                var n=0; cbs.forEach(function(x){ if(x.checked) n++; });
                if(n > CAP){ c.checked = false; alert('حداکثر '+CAP+' گروه قابل‌انتخاب است.'); }
                refresh();
            }); });
            if(all){ all.addEventListener('change', function(){
                if(all.checked){ selectUpToCap(); }
                else { cbs.forEach(function(c){ c.checked = false; }); refresh(); }
            }); }
            if(capBtn){ capBtn.addEventListener('click', selectUpToCap); }
            if(search){ search.addEventListener('input', function(){
                var q=this.value.trim().toLowerCase();
                document.querySelectorAll('.grb-gh-row').forEach(function(row){
                    row.style.display = (!q || row.getAttribute('data-title').indexOf(q)!==-1) ? 'flex':'none';
                });
            }); }
            window.grbGhConfirm = function(){
                var n=0; cbs.forEach(function(c){ if(c.checked) n++; });
                if(n===0){ alert('حداقل یک لینک را انتخاب کنید.'); return false; }
                if(n>CAP){ alert('حداکثر '+CAP+' گروه قابل‌انتخاب است.'); return false; }
                return confirm('اکانت سلف در '+n+' گروه عضو شود؟ این کار به‌صورت مرحله‌ای انجام می‌شود.');
            };
            // در بارگذاری: اگر بیشتر از CAP لینک باشد، فقط تا سقف نگه‌دار
            if(cbs.length > CAP){ selectUpToCap(); } else { refresh(); }
        })();
        </script>
        <?php endif; /* links */ ?>
        <?php endif; /* is_running */ ?>

        <!-- تاریخچه -->
        <?php if ( ! empty($history) ): ?>
        <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-top:18px">
            <h2 style="margin:0 0 14px;font-size:16px">📜 تاریخچه ۲۰ عملیات اخیر</h2>
            <table class="widefat striped" style="border-radius:8px;overflow:hidden">
                <thead>
                    <tr style="background:#f8fafc">
                        <th>تاریخ</th><th>گروه‌ها</th><th>عضو شد</th><th>ناموفق</th><th>وضعیت</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($history as $h):
                    $status_labels = ['done'=>'✅ پایان','stopped'=>'⏸ متوقف','running'=>'⏳ اجرا'];
                ?>
                    <tr>
                        <td style="font-size:11px;direction:ltr;text-align:left"><?= esc_html($h['started'] ?? '') ?></td>
                        <td><?= number_format( (int)($h['total'] ?? 0) ) ?></td>
                        <td><strong style="color:#15803d"><?= number_format( (int)($h['joined'] ?? 0) ) ?></strong></td>
                        <td><strong style="color:#b91c1c"><?= number_format( (int)($h['failed'] ?? 0) ) ?></strong></td>
                        <td><?= esc_html( $status_labels[$h['status'] ?? ''] ?? ($h['status'] ?? '?') ) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        </div></div>
        <?php
    }

    // ─── صفحه پیام انبوه ───────────────────────────────────────────────
    public static function render_broadcast_page(): void {
        if ( ! current_user_can('manage_options') ) return;

        if ( ! class_exists('GRB_Broadcast') ) {
            echo '<div class="wrap"><div class="notice notice-error"><p>کلاس Broadcast بارگذاری نشده.</p></div></div>';
            return;
        }

        $msg     = sanitize_text_field( wp_unslash( $_GET['msg']  ?? '' ) );
        $msg_t   = sanitize_text_field( $_GET['type'] ?? 'info' );
        $summary = GRB_Broadcast::audience_summary();
        $current = GRB_Broadcast::get_current();
        $history = GRB_Broadcast::get_history();
        $is_running = ! empty($current) && in_array( ($current['status'] ?? ''), ['queued','running'], true );
        ?>
        <?php self::page_header('📢', 'پیام انبوه', 'ارسال پیام به تمام کاربران ربات'); ?>
        <div class="grb-admin-wrap"><div class="grb-inner">

        <?php if ($msg): ?>
            <div class="notice notice-<?= esc_attr($msg_t === 'error' ? 'error' : ($msg_t === 'warning' ? 'warning' : 'success')) ?> is-dismissible">
                <p><?= esc_html( rawurldecode($msg) ) ?></p>
            </div>
        <?php endif; ?>

        <!-- خلاصه مخاطبین -->
        <div style="background:#fff;border-radius:12px;padding:18px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px">
            <h2 style="margin:0 0 12px;font-size:16px">📊 مخاطبین قابل ارسال</h2>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px">
                <div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:10px;padding:14px;text-align:center">
                    <div style="font-size:24px;font-weight:800;color:#1e40af"><?= number_format($summary['all']) ?></div>
                    <div style="font-size:12px;color:#475569">همه کاربران</div>
                </div>
                <div style="background:#dcfce7;border:1px solid #86efac;border-radius:10px;padding:14px;text-align:center">
                    <div style="font-size:24px;font-weight:800;color:#15803d"><?= number_format($summary['paid_customers']) ?></div>
                    <div style="font-size:12px;color:#475569">خریداران</div>
                </div>
                <div style="background:#cffafe;border:1px solid #67e8f9;border-radius:10px;padding:14px;text-align:center">
                    <div style="font-size:24px;font-weight:800;color:#0e7490"><?= number_format($summary['trial_users']) ?></div>
                    <div style="font-size:12px;color:#475569">کاربران تست</div>
                </div>
                <div style="background:#fef3c7;border:1px solid #fcd34d;border-radius:10px;padding:14px;text-align:center">
                    <div style="font-size:24px;font-weight:800;color:#92400e"><?= number_format($summary['recent_30d']) ?></div>
                    <div style="font-size:12px;color:#475569">خرید ۳۰ روز اخیر</div>
                </div>
            </div>
            <p style="color:#64748b;font-size:12px;margin:10px 0 0">
                توجه: فقط کاربرانی که از طریق <strong>ربات روبیکا</strong> با شما در تعامل بوده‌اند پیام را دریافت می‌کنند.
            </p>
        </div>

        <?php if ( $is_running ): ?>
        <!-- نمایش کمپین فعال -->
        <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:12px;padding:18px;margin-bottom:18px">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
                <div>
                    <h2 style="margin:0 0 6px;font-size:16px;color:#92400e">⏳ کمپین در حال اجرا</h2>
                    <p style="margin:0;font-size:13px;color:#78350f">شروع شده در: <?= esc_html($current['started']) ?></p>
                </div>
                <form method="post" action="<?= admin_url('admin-post.php') ?>" onsubmit="return confirm('کمپین متوقف شود؟ پیام‌های ارسال‌شده برگشت نمی‌خورند.')" style="margin:0">
                    <?php wp_nonce_field('grb_broadcast_stop') ?>
                    <input type="hidden" name="action" value="grb_broadcast_stop">
                    <button type="submit" class="button button-secondary" style="background:#dc2626;color:#fff;border-color:#dc2626">⏸ توقف کمپین</button>
                </form>
            </div>
            <?php
            $total = (int) ($current['total'] ?? 0);
            $sent  = (int) ($current['sent'] ?? 0);
            $failed = (int) ($current['failed'] ?? 0);
            $progress = $total ? round( (($sent + $failed) / $total) * 100 ) : 0;
            ?>
            <div style="margin-top:14px">
                <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:6px">
                    <strong>پیشرفت: <?= esc_html($sent + $failed) ?> / <?= esc_html($total) ?></strong>
                    <span><?= esc_html($progress) ?>٪</span>
                </div>
                <div style="height:14px;background:#fff;border-radius:8px;overflow:hidden;border:1px solid #fcd34d">
                    <div style="width:<?= esc_attr($progress) ?>%;height:100%;background:linear-gradient(90deg,#f59e0b,#d97706);transition:width .5s"></div>
                </div>
                <div style="display:flex;gap:14px;margin-top:10px;font-size:12px;color:#475569">
                    <span>✅ موفق: <strong style="color:#15803d"><?= esc_html($sent) ?></strong></span>
                    <span>❌ ناموفق: <strong style="color:#b91c1c"><?= esc_html($failed) ?></strong></span>
                </div>
                <?php if ( ! empty($current['last_error']) ): ?>
                <div style="margin-top:10px;padding:10px;background:#fee2e2;border:1px solid #fca5a5;border-radius:8px;font-size:11px;color:#7f1d1d;word-break:break-all">
                    🔍 آخرین خطا: <code style="background:transparent"><?= esc_html($current['last_error']) ?></code>
                </div>
                <?php endif; ?>
            </div>
            <p style="color:#78350f;font-size:12px;margin:12px 0 0">صفحه را رفرش کنید تا پیشرفت به‌روز شود.</p>
        </div>
        <?php else: ?>

        <!-- فرم شروع کمپین جدید -->
        <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06);margin-bottom:18px">
            <h2 style="margin:0 0 14px;font-size:16px">✍️ ارسال پیام جدید</h2>

            <form method="post" action="<?= admin_url('admin-post.php') ?>">
                <?php wp_nonce_field('grb_broadcast') ?>
                <input type="hidden" name="action" value="grb_broadcast">

                <table class="form-table">
                    <tr>
                        <th style="width:180px">گروه مخاطب</th>
                        <td>
                            <label style="display:block;padding:6px 0">
                                <input type="radio" name="bc_filter" value="all" checked>
                                همه کاربران (<?= number_format($summary['all']) ?> نفر)
                            </label>
                            <label style="display:block;padding:6px 0">
                                <input type="radio" name="bc_filter" value="paid_customers">
                                فقط خریداران (<?= number_format($summary['paid_customers']) ?> نفر)
                            </label>
                            <label style="display:block;padding:6px 0">
                                <input type="radio" name="bc_filter" value="trial_users">
                                فقط کاربران تست (<?= number_format($summary['trial_users']) ?> نفر)
                            </label>
                            <label style="display:block;padding:6px 0">
                                <input type="radio" name="bc_filter" value="recent_30d">
                                خریداران ۳۰ روز اخیر (<?= number_format($summary['recent_30d']) ?> نفر)
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th>متن پیام</th>
                        <td>
                            <textarea name="bc_message" rows="8" class="large-text" required dir="rtl" placeholder="متن پیام را اینجا بنویسید..." style="font-family:Tahoma"></textarea>
                            <p class="description" style="margin-top:8px">
                                <strong>نکات:</strong>
                                حداکثر ۴۰۰۰ کاراکتر •
                                ارسال با سرعت ۵ پیام در ثانیه برای جلوگیری از مسدودیت •
                                کمپین در پس‌زمینه اجرا می‌شود
                            </p>
                        </td>
                    </tr>
                </table>

                <p style="margin-top:16px">
                    <button type="submit" class="button button-primary"
                            onclick="return confirm('پیام برای کاربران منتخب ارسال شود؟\nاین عمل قابل بازگشت نیست.')"
                            style="background:#16a34a;border-color:#16a34a;padding:8px 22px;font-weight:700">
                        📤 شروع ارسال
                    </button>
                </p>
            </form>
        </div>
        <?php endif; ?>

        <!-- تاریخچه کمپین‌ها -->
        <?php if ( ! empty($history) ): ?>
        <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.06)">
            <h2 style="margin:0 0 14px;font-size:16px">📜 تاریخچه ۲۰ کمپین اخیر</h2>
            <table class="widefat striped" style="border-radius:8px;overflow:hidden">
                <thead>
                    <tr style="background:#f8fafc">
                        <th>تاریخ</th>
                        <th>گروه</th>
                        <th>مخاطب</th>
                        <th>موفق</th>
                        <th>ناموفق</th>
                        <th>وضعیت</th>
                        <th>پیام</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($history as $h):
                    $filter_labels = [
                        'all'=>'همه','paid_customers'=>'خریداران',
                        'trial_users'=>'کاربران تست','recent_30d'=>'خرید ۳۰ روز'
                    ];
                    $status_labels = ['done'=>'✅ پایان','stopped'=>'⏸ متوقف','running'=>'⏳ اجرا'];
                    $msg_preview = mb_substr( $h['message'] ?? '', 0, 60 ) . (mb_strlen($h['message'] ?? '') > 60 ? '...' : '');
                ?>
                    <tr>
                        <td style="font-size:11px;direction:ltr;text-align:left"><?= esc_html($h['started'] ?? '') ?></td>
                        <td><?= esc_html( $filter_labels[$h['filter']] ?? $h['filter'] ?? '?' ) ?></td>
                        <td><?= number_format( (int)($h['total'] ?? 0) ) ?></td>
                        <td><strong style="color:#15803d"><?= number_format( (int)($h['sent'] ?? 0) ) ?></strong></td>
                        <td><strong style="color:#b91c1c"><?= number_format( (int)($h['failed'] ?? 0) ) ?></strong></td>
                        <td><?= esc_html( $status_labels[$h['status']] ?? $h['status'] ?? '?' ) ?></td>
                        <td style="font-size:12px;color:#475569;max-width:300px"><?= esc_html($msg_preview) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        </div>
        </div><!-- /.grb-admin-wrap -->
        <?php
    }

    // ─── کیف پول کاربران ─────────────────────────────────────────────────

    public static function render_wallet_page(): void {
        if ( ! current_user_can('manage_options') ) return;

        $msg = isset($_GET['msg']) ? sanitize_text_field( $_GET['msg'] ) : '';
        $err = isset($_GET['err']) ? sanitize_text_field( $_GET['err'] ) : '';

        $wallets = GRB_Wallet::list_wallets( 200 );
        $total   = GRB_Wallet::total_balance();

        global $wpdb;
        $tx_count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_wallet_tx WHERE status='completed'"
        );

        $total_deposits = (int) $wpdb->get_var(
            "SELECT COALESCE(SUM(amount),0) FROM {$wpdb->prefix}grb_wallet_tx
             WHERE tx_type='deposit' AND status='completed'"
        );
        ?>
        <?php self::page_header('💰', 'کیف پول کاربران', 'مدیریت موجودی کاربران'); ?>
        <div class="grb-admin-wrap"><div class="grb-inner">

            <?php if ( $msg ): ?>
                <div class="notice notice-success is-dismissible"><p><?= esc_html($msg) ?></p></div>
            <?php endif; ?>
            <?php if ( $err ): ?>
                <div class="notice notice-error is-dismissible"><p><?= esc_html($err) ?></p></div>
            <?php endif; ?>

            <div style="display:flex;gap:14px;margin:20px 0;flex-wrap:wrap">
                <div style="background:#fff;padding:18px 22px;border-radius:12px;border:1px solid #e2e8f0;flex:1;min-width:160px">
                    <div style="font-size:12px;color:#64748b;margin-bottom:6px">👥 کاربران دارای کیف پول</div>
                    <div style="font-size:24px;font-weight:800;color:#0f172a"><?= number_format(count($wallets)) ?></div>
                </div>
                <div style="background:linear-gradient(135deg,#f0fdf4 0%,#dcfce7 100%);padding:18px 22px;border-radius:12px;border:1px solid #86efac;flex:1;min-width:160px">
                    <div style="font-size:12px;color:#15803d;margin-bottom:6px">💎 مجموع موجودی</div>
                    <div style="font-size:24px;font-weight:800;color:#14532d"><?= number_format($total) ?> <small>تومان</small></div>
                </div>
                <div style="background:#fff;padding:18px 22px;border-radius:12px;border:1px solid #e2e8f0;flex:1;min-width:160px">
                    <div style="font-size:12px;color:#64748b;margin-bottom:6px">💳 مجموع شارژها</div>
                    <div style="font-size:24px;font-weight:800;color:#0f172a"><?= number_format($total_deposits) ?> <small>تومان</small></div>
                </div>
                <div style="background:#fff;padding:18px 22px;border-radius:12px;border:1px solid #e2e8f0;flex:1;min-width:160px">
                    <div style="font-size:12px;color:#64748b;margin-bottom:6px">📋 تعداد تراکنش‌ها</div>
                    <div style="font-size:24px;font-weight:800;color:#0f172a"><?= number_format($tx_count) ?></div>
                </div>
            </div>

            <h2 style="margin-top:30px">📊 لیست کیف پول‌ها</h2>

            <?php if ( empty($wallets) ): ?>
                <p style="background:#fffbeb;padding:16px;border-radius:8px;border:1px solid #fde68a">هنوز هیچ کاربری کیف پول ندارد.</p>
            <?php else: ?>
                <table class="widefat striped" style="margin-top:14px">
                    <thead>
                        <tr>
                            <th>chat_id</th>
                            <th>موجودی</th>
                            <th>🎉 تخفیف ویژه</th>
                            <th>تراکنش‌ها</th>
                            <th>آخرین به‌روزرسانی</th>
                            <th style="width:280px">تنظیم دستی موجودی</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($wallets as $w):
                            $user_disc = class_exists('GRB_Pricing') ? GRB_Pricing::get_user_discount( $w->chat_id ) : 0;
                        ?>
                        <tr>
                            <td style="font-family:monospace;font-size:11px;direction:ltr"><?= esc_html($w->chat_id) ?></td>
                            <td><strong style="color:<?= $w->balance > 0 ? '#16a34a' : '#94a3b8' ?>"><?= number_format($w->balance) ?> تومان</strong></td>
                            <td>
                                <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="display:flex;gap:4px;align-items:center">
                                    <?php wp_nonce_field('grb_set_discount','grb_sd') ?>
                                    <input type="hidden" name="action" value="grb_set_discount">
                                    <input type="hidden" name="chat_id" value="<?= esc_attr($w->chat_id) ?>">
                                    <input type="number" name="percent" min="0" max="99" value="<?= $user_disc ?>" style="width:60px"> ٪
                                    <button type="submit" class="button button-small">ذخیره</button>
                                </form>
                            </td>
                            <td><?= number_format($w->tx_count) ?></td>
                            <td style="font-size:12px;color:#64748b"><?= esc_html($w->updated_at) ?></td>
                            <td>
                                <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="display:flex;gap:6px;align-items:center">
                                    <?php wp_nonce_field('grb_wallet_adjust','grb_wa') ?>
                                    <input type="hidden" name="action" value="grb_wallet_adjust">
                                    <input type="hidden" name="chat_id" value="<?= esc_attr($w->chat_id) ?>">
                                    <select name="op" style="flex:0 0 80px">
                                        <option value="add">➕ افزودن</option>
                                        <option value="sub">➖ کاهش</option>
                                        <option value="set">= تنظیم</option>
                                    </select>
                                    <input type="number" name="amount" min="0" step="1000" placeholder="تومان" required style="flex:1;min-width:80px">
                                    <button type="submit" class="button button-primary button-small">اعمال</button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <h2 style="margin-top:40px">📊 جدول تخفیف عمده</h2>
            <?php
            $bulk_tiers = class_exists('GRB_Pricing') ? GRB_Pricing::get_bulk_tiers() : [];
            $combine_mode = class_exists('GRB_Pricing') ? GRB_Pricing::get_combine_mode() : 'add';
            ?>
            <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="background:#fff;padding:18px;border:1px solid #e2e8f0;border-radius:12px;margin-top:14px">
                <?php wp_nonce_field('grb_save_bulk','grb_sb') ?>
                <input type="hidden" name="action" value="grb_save_bulk_tiers">

                <p style="margin:0 0 14px;color:#475569">جدول تخفیف بر اساس تعداد خرید عمده. هر ردیف یک پله تخفیف است.</p>

                <table class="widefat" style="max-width:500px">
                    <thead>
                        <tr><th>حداقل تعداد</th><th>درصد تخفیف</th></tr>
                    </thead>
                    <tbody>
                        <?php for ( $i = 0; $i < 6; $i++ ):
                            $t = $bulk_tiers[$i] ?? [($i === 0 ? 1 : ''), ''];
                        ?>
                        <tr>
                            <td><input type="number" name="tier_qty[]" value="<?= esc_attr($t[0] ?? '') ?>" min="1" style="width:120px"></td>
                            <td><input type="number" name="tier_pct[]" value="<?= esc_attr($t[1] ?? '') ?>" min="0" max="99" style="width:120px"> ٪</td>
                        </tr>
                        <?php endfor; ?>
                    </tbody>
                </table>

                <div style="margin-top:18px;padding:14px;background:#f8fafc;border-radius:8px">
                    <label style="font-weight:600;margin-bottom:8px;display:block">حالت ترکیب تخفیف ویژه کاربر + تخفیف عمده:</label>
                    <label style="display:inline-block;margin-left:20px">
                        <input type="radio" name="combine_mode" value="add" <?= $combine_mode === 'add' ? 'checked' : '' ?>>
                        ➕ جمع شدن (مثلاً ۱۵٪ + ۱۰٪ = ۲۵٪)
                    </label>
                    <label style="display:inline-block">
                        <input type="radio" name="combine_mode" value="max" <?= $combine_mode === 'max' ? 'checked' : '' ?>>
                        ⬆️ بزرگ‌تر (فقط بیشترین یکی اعمال می‌شود)
                    </label>
                </div>

                <p style="margin-top:14px"><button type="submit" class="button button-primary">💾 ذخیره جدول تخفیف</button></p>
                <p style="margin-top:8px;color:#94a3b8;font-size:12px">ردیف‌های خالی نادیده گرفته می‌شوند. حداقل یک ردیف لازم است.</p>
            </form>

            <p style="margin-top:20px;color:#64748b;font-size:13px">
                💡 برای تنظیم دستی موجودی، عملیات را انتخاب کنید (افزودن/کاهش/تنظیم به مقدار)، مبلغ را به تومان وارد کنید و دکمه «اعمال» را بزنید. تراکنش با نوع <code>admin_adjust</code> ثبت می‌شود.
            </p>
        </div>
        </div><!-- /.grb-admin-wrap -->
        <?php
    }

    public static function action_wallet_adjust(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_wallet_adjust','grb_wa');

        $chat_id = sanitize_text_field( wp_unslash($_POST['chat_id'] ?? '') );
        $op      = sanitize_key( $_POST['op'] ?? '' );
        $amount  = (int) ( $_POST['amount'] ?? 0 );

        if ( ! $chat_id || $amount < 0 || ! in_array($op, ['add','sub','set'], true) ) {
            wp_redirect( admin_url('admin.php?page=grb-wallet&err=' . urlencode('پارامترهای نامعتبر')) );
            exit;
        }

        $current = GRB_Wallet::get_balance( $chat_id );

        if ( $op === 'add' ) {
            GRB_Wallet::credit( $chat_id, $amount, 'admin_adjust', [
                'note' => 'افزودن دستی توسط ادمین',
            ]);
            $msg = "موجودی {$chat_id} افزایش یافت — " . number_format($amount) . " تومان";
        }
        elseif ( $op === 'sub' ) {
            if ( $amount > $current ) {
                wp_redirect( admin_url('admin.php?page=grb-wallet&err=' . urlencode('مقدار بیش از موجودی فعلی است')) );
                exit;
            }
            GRB_Wallet::debit( $chat_id, $amount, 'admin_adjust', [
                'note' => 'کاهش دستی توسط ادمین',
            ]);
            $msg = "موجودی {$chat_id} کاهش یافت — " . number_format($amount) . " تومان";
        }
        elseif ( $op === 'set' ) {
            $diff = $amount - $current;
            if ( $diff > 0 ) {
                GRB_Wallet::credit( $chat_id, $diff, 'admin_adjust', [
                    'note' => 'تنظیم به مقدار مشخص توسط ادمین',
                ]);
            } elseif ( $diff < 0 ) {
                GRB_Wallet::debit( $chat_id, abs($diff), 'admin_adjust', [
                    'note' => 'تنظیم به مقدار مشخص توسط ادمین',
                ]);
            }
            $msg = "موجودی {$chat_id} روی " . number_format($amount) . " تومان تنظیم شد";
        }

        wp_redirect( admin_url('admin.php?page=grb-wallet&msg=' . urlencode($msg)) );
        exit;
    }

    public static function action_set_discount(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_set_discount','grb_sd');

        $chat_id = sanitize_text_field( wp_unslash($_POST['chat_id'] ?? '') );
        $percent = (int) ( $_POST['percent'] ?? 0 );
        if ( ! $chat_id ) {
            wp_redirect( admin_url('admin.php?page=grb-wallet&err=' . urlencode('chat_id نامعتبر')) );
            exit;
        }
        $ok = GRB_Pricing::set_user_discount( $chat_id, $percent );
        $msg = $ok ? "تخفیف {$chat_id} روی {$percent}٪ تنظیم شد" : 'خطا در ذخیره';
        wp_redirect( admin_url('admin.php?page=grb-wallet&' . ($ok ? 'msg' : 'err') . '=' . urlencode($msg)) );
        exit;
    }

    public static function action_save_bulk_tiers(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_save_bulk','grb_sb');

        $qtys = $_POST['tier_qty'] ?? [];
        $pcts = $_POST['tier_pct'] ?? [];
        $tiers = [];
        foreach ( $qtys as $i => $q ) {
            $q = (int) $q;
            $p = (int) ( $pcts[$i] ?? 0 );
            if ( $q < 1 ) continue;
            $tiers[] = [$q, $p];
        }

        if ( empty($tiers) ) {
            wp_redirect( admin_url('admin.php?page=grb-wallet&err=' . urlencode('حداقل یک ردیف لازم است')) );
            exit;
        }

        GRB_Pricing::save_bulk_tiers( $tiers );

        $combine = sanitize_key( $_POST['combine_mode'] ?? 'add' );
        if ( ! in_array($combine, ['add','max'], true) ) $combine = 'add';
        update_option( GRB_Pricing::OPTION_COMBINE_MODE, $combine );

        wp_redirect( admin_url('admin.php?page=grb-wallet&msg=' . urlencode('جدول تخفیف عمده ذخیره شد')) );
        exit;
    }

    // ─── صفحه رفع تعلیق روبیکا ──────────────────────────────────────────

    public static function render_unsuspend_page(): void {
        if ( ! current_user_can('manage_options') ) return;

        $msg = isset($_GET['msg']) ? sanitize_text_field($_GET['msg']) : '';
        $err = isset($_GET['err']) ? sanitize_text_field($_GET['err']) : '';
        $filter = isset($_GET['filter']) ? sanitize_key($_GET['filter']) : 'all';

        $enabled        = GRB_Unsuspend::is_enabled();
        $manual_enabled = GRB_Unsuspend::is_manual_enabled();
        $price          = GRB_Unsuspend::get_price();
        $description    = get_option( GRB_Unsuspend::OPT_DESCRIPTION, '' );
        $card_number    = GRB_Unsuspend::get_card_number();
        $card_holder    = GRB_Unsuspend::get_card_holder();

        $counts   = GRB_Unsuspend::count_by_status();
        $requests = GRB_Unsuspend::list_all( $filter, 200 );

        $status_labels = [
            'pending'     => '🟡 در انتظار',
            'in_progress' => '🔵 در حال پیگیری',
            'completed'   => '🟢 موفق',
            'failed'      => '🔴 ناموفق',
            'cancelled'   => '⚪ لغو شده',
        ];
        ?>
        <?php self::page_header('🔓', 'رفع تعلیق', 'مدیریت درخواست‌های رفع تعلیق'); ?>
        <div class="grb-admin-wrap"><div class="grb-inner">

            <?php if ( $msg ): ?>
                <div class="notice notice-success is-dismissible"><p><?= esc_html($msg) ?></p></div>
            <?php endif; ?>
            <?php if ( $err ): ?>
                <div class="notice notice-error is-dismissible"><p><?= esc_html($err) ?></p></div>
            <?php endif; ?>

            <!-- آمار -->
            <div style="display:flex;gap:12px;margin:20px 0;flex-wrap:wrap">
                <div style="background:#fff;padding:14px 18px;border-radius:10px;border:1px solid #e2e8f0;flex:1;min-width:130px">
                    <div style="font-size:12px;color:#64748b">📊 کل</div>
                    <div style="font-size:22px;font-weight:800"><?= number_format($counts['all']) ?></div>
                </div>
                <div style="background:#fffbeb;padding:14px 18px;border-radius:10px;border:1px solid #fde68a;flex:1;min-width:130px">
                    <div style="font-size:12px;color:#92400e">🟡 در انتظار</div>
                    <div style="font-size:22px;font-weight:800;color:#92400e"><?= number_format($counts['pending']) ?></div>
                </div>
                <div style="background:#eff6ff;padding:14px 18px;border-radius:10px;border:1px solid #93c5fd;flex:1;min-width:130px">
                    <div style="font-size:12px;color:#1e40af">🔵 در حال پیگیری</div>
                    <div style="font-size:22px;font-weight:800;color:#1e40af"><?= number_format($counts['in_progress']) ?></div>
                </div>
                <div style="background:#f0fdf4;padding:14px 18px;border-radius:10px;border:1px solid #86efac;flex:1;min-width:130px">
                    <div style="font-size:12px;color:#15803d">🟢 موفق</div>
                    <div style="font-size:22px;font-weight:800;color:#15803d"><?= number_format($counts['completed']) ?></div>
                </div>
                <div style="background:#fef2f2;padding:14px 18px;border-radius:10px;border:1px solid #fca5a5;flex:1;min-width:130px">
                    <div style="font-size:12px;color:#991b1b">🔴 ناموفق</div>
                    <div style="font-size:22px;font-weight:800;color:#991b1b"><?= number_format($counts['failed']) ?></div>
                </div>
            </div>

            <!-- تنظیمات سرویس -->
            <h2 style="margin-top:30px">⚙️ تنظیمات سرویس</h2>
            <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="background:#fff;padding:18px;border:1px solid #e2e8f0;border-radius:12px">
                <?php wp_nonce_field('grb_unsuspend_save','grb_us_save') ?>
                <input type="hidden" name="action" value="grb_unsuspend_save">

                <table class="form-table">
                    <tr>
                        <th>وضعیت سرویس</th>
                        <td>
                            <label><input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>> فعال (نمایش دکمه در منوی ربات)</label>
                        </td>
                    </tr>
                    <tr>
                        <th>قیمت سرویس (تومان)</th>
                        <td><input type="number" name="price" min="0" step="1000" value="<?= esc_attr($price) ?>" required style="width:200px"></td>
                    </tr>
                    <tr>
                        <th>متن توضیحات</th>
                        <td>
                            <textarea name="description" rows="12" class="large-text" dir="rtl"><?= esc_textarea($description) ?></textarea>
                            <p class="description">اگه خالی باشه، متن پیش‌فرض نمایش داده می‌شود.</p>
                        </td>
                    </tr>
                    <tr style="background:#fef3c7">
                        <th>💵 پرداخت کارت‌به‌کارت</th>
                        <td>
                            <label><input type="checkbox" name="manual_enabled" value="1" <?= $manual_enabled ? 'checked' : '' ?>> فعال (به کاربر گزینه کارت‌به‌کارت نمایش داده می‌شود)</label>
                            <p class="description">برای نمایش این گزینه، علاوه بر فعال‌سازی باید شماره کارت زیر را هم پر کنید.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>شماره کارت</th>
                        <td>
                            <input type="text" name="card_number" value="<?= esc_attr($card_number) ?>" placeholder="6037-9999-9999-9999" style="width:300px;direction:ltr">
                        </td>
                    </tr>
                    <tr>
                        <th>صاحب کارت</th>
                        <td>
                            <input type="text" name="card_holder" value="<?= esc_attr($card_holder) ?>" placeholder="نام و نام خانوادگی" style="width:300px">
                        </td>
                    </tr>
                </table>

                <p><button type="submit" class="button button-primary">💾 ذخیره تنظیمات</button></p>
            </form>

            <!-- فیلتر -->
            <h2 style="margin-top:30px">📋 لیست درخواست‌ها</h2>
            <p>
                <?php foreach ([['all','همه'],['pending','🟡 در انتظار'],['in_progress','🔵 در حال پیگیری'],['completed','🟢 موفق'],['failed','🔴 ناموفق'],['cancelled','⚪ لغو']] as [$k,$lbl]): ?>
                    <a class="button <?= $filter === $k ? 'button-primary' : '' ?>" href="<?= esc_url( admin_url('admin.php?page=grb-unsuspend&filter='.$k) ) ?>">
                        <?= esc_html($lbl) ?>
                    </a>
                <?php endforeach; ?>
            </p>

            <?php if ( empty($requests) ): ?>
                <p style="background:#f8fafc;padding:16px;border-radius:8px">هیچ درخواستی یافت نشد.</p>
            <?php else: ?>
                <table class="widefat striped" style="margin-top:14px">
                    <thead>
                        <tr>
                            <th style="width:50px">#</th>
                            <th>کاربر روبیکا</th>
                            <th>اطلاعات اکانت تعلیق‌شده</th>
                            <th>پرداخت</th>
                            <th>وضعیت</th>
                            <th style="width:300px">عملیات</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($requests as $r):
                        $method_lbl = ['wallet'=>'💎 کیف پول','online'=>'💳 آنلاین','manual'=>'💵 کارت‌به‌کارت'][$r->payment_method] ?? $r->payment_method;
                        $pay_lbl = $r->payment_status === 'paid' ? '<span style="color:#16a34a;font-weight:700">✓ پرداخت شده</span>' : '<span style="color:#92400e">⏳ منتظر پرداخت</span>';
                    ?>
                        <tr>
                            <td><strong>#<?= $r->id ?></strong></td>
                            <td>
                                <div><?= esc_html($r->user_name ?: '-') ?></div>
                                <div style="font-family:monospace;font-size:10px;color:#64748b;direction:ltr"><?= esc_html($r->chat_id) ?></div>
                                <div style="font-size:11px;color:#64748b;margin-top:4px">📞 <?= esc_html($r->contact_id) ?></div>
                            </td>
                            <td style="font-size:12px;line-height:1.7">
                                📱 <strong><?= esc_html($r->target_phone) ?></strong><br>
                                👤 <?= esc_html($r->target_username) ?><br>
                                📅 <?= esc_html($r->suspended_at) ?><br>
                                📝 <?= esc_html(mb_substr($r->reason, 0, 100)) ?><?= mb_strlen($r->reason) > 100 ? '…' : '' ?>
                            </td>
                            <td style="font-size:12px">
                                <strong><?= number_format( (int)$r->amount ) ?></strong> تومان<br>
                                <?= $method_lbl ?><br>
                                <?= $pay_lbl ?>
                                <?php if ( $r->ref_id ): ?><br><span style="font-size:10px;color:#64748b">پیگیری: <?= esc_html($r->ref_id) ?></span><?php endif; ?>
                            </td>
                            <td><strong><?= esc_html($status_labels[$r->status] ?? $r->status) ?></strong>
                                <div style="font-size:11px;color:#64748b;margin-top:4px"><?= esc_html(mb_substr($r->created_at, 0, 16)) ?></div>
                            </td>
                            <td>
                                <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="display:flex;gap:4px;align-items:center;margin-bottom:6px">
                                    <?php wp_nonce_field('grb_unsuspend_status','grb_uss') ?>
                                    <input type="hidden" name="action" value="grb_unsuspend_status">
                                    <input type="hidden" name="id" value="<?= $r->id ?>">
                                    <select name="status" style="flex:1">
                                        <?php foreach ($status_labels as $k => $lbl): ?>
                                            <option value="<?= esc_attr($k) ?>" <?= $r->status === $k ? 'selected' : '' ?>><?= esc_html($lbl) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="button button-small">به‌روزرسانی</button>
                                </form>
                                <?php if ( $r->payment_status === 'paid' && ! in_array($r->status, ['failed','cancelled'], true) ): ?>
                                <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" onsubmit="return confirm('با این کار وضعیت به ناموفق تغییر می‌کند و مبلغ به کیف پول کاربر بازگردانده می‌شود. مطمئنید؟')">
                                    <?php wp_nonce_field('grb_unsuspend_refund','grb_usr') ?>
                                    <input type="hidden" name="action" value="grb_unsuspend_refund">
                                    <input type="hidden" name="id" value="<?= $r->id ?>">
                                    <button type="submit" class="button button-small" style="background:#fef2f2;color:#991b1b;border-color:#fca5a5;width:100%">❌ ناموفق + بازگشت پول</button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        </div><!-- /.grb-admin-wrap -->
        <?php
    }

    public static function action_unsuspend_save_settings(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_unsuspend_save','grb_us_save');

        update_option( GRB_Unsuspend::OPT_ENABLED,        isset($_POST['enabled']) ? 1 : 0 );
        update_option( GRB_Unsuspend::OPT_MANUAL_ENABLED, isset($_POST['manual_enabled']) ? 1 : 0 );
        update_option( GRB_Unsuspend::OPT_PRICE,          max(0, (int) ($_POST['price'] ?? 0)) );
        update_option( GRB_Unsuspend::OPT_DESCRIPTION,    sanitize_textarea_field( wp_unslash($_POST['description'] ?? '') ) );
        update_option( GRB_Unsuspend::OPT_CARD_NUMBER,    sanitize_text_field( wp_unslash($_POST['card_number'] ?? '') ) );
        update_option( GRB_Unsuspend::OPT_CARD_HOLDER,    sanitize_text_field( wp_unslash($_POST['card_holder'] ?? '') ) );

        wp_redirect( admin_url('admin.php?page=grb-unsuspend&msg=' . urlencode('تنظیمات ذخیره شد')) );
        exit;
    }

    public static function action_unsuspend_status(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_unsuspend_status','grb_uss');

        $id = (int) ($_POST['id'] ?? 0);
        $new_status = sanitize_key( $_POST['status'] ?? '' );
        if ( ! $id || ! in_array($new_status, ['pending','in_progress','completed','failed','cancelled'], true) ) {
            wp_redirect( admin_url('admin.php?page=grb-unsuspend&err=' . urlencode('ورودی نامعتبر')) );
            exit;
        }

        $req = GRB_Unsuspend::get( $id );
        if ( ! $req ) {
            wp_redirect( admin_url('admin.php?page=grb-unsuspend&err=' . urlencode('درخواست یافت نشد')) );
            exit;
        }

        $old_status = $req->status;
        GRB_Unsuspend::update( $id, ['status' => $new_status] );

        // پیام به کاربر برای وضعیت‌های مهم
        if ( $old_status !== $new_status ) {
            if ( $new_status === 'in_progress' ) {
                GRB_API::send_message( $req->chat_id,
                    "🔵 *درخواست رفع تعلیق #{$id}*\n\nدرخواست شما در حال پیگیری است. به‌زودی نتیجه را اطلاع می‌دهیم."
                );
            } elseif ( $new_status === 'completed' ) {
                GRB_API::send_message( $req->chat_id,
                    "🎉 *درخواست رفع تعلیق #{$id} با موفقیت انجام شد!*\n\n"
                  . "اکانت روبیکای شما رفع تعلیق شد. اگر هنوز مشکلی هست با پشتیبانی تماس بگیرید."
                );
            }
        }

        wp_redirect( admin_url('admin.php?page=grb-unsuspend&msg=' . urlencode('وضعیت به‌روزرسانی شد')) );
        exit;
    }

    public static function action_unsuspend_refund(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_unsuspend_refund','grb_usr');

        $id = (int) ($_POST['id'] ?? 0);
        $req = GRB_Unsuspend::get( $id );
        if ( ! $req ) {
            wp_redirect( admin_url('admin.php?page=grb-unsuspend&err=' . urlencode('درخواست یافت نشد')) );
            exit;
        }

        if ( $req->payment_status !== 'paid' ) {
            wp_redirect( admin_url('admin.php?page=grb-unsuspend&err=' . urlencode('این درخواست هنوز پرداخت نشده')) );
            exit;
        }

        // بازگشت پول به کیف پول
        GRB_Wallet::credit( $req->chat_id, (int)$req->amount, 'refund', [
            'note' => "بازگشت — درخواست رفع تعلیق #{$id} ناموفق",
        ]);

        GRB_Unsuspend::update( $id, [
            'status'         => 'failed',
            'payment_status' => 'refunded',
        ]);

        $new_balance = GRB_Wallet::get_balance( $req->chat_id );
        GRB_API::send_message( $req->chat_id,
            "🔴 *درخواست رفع تعلیق #{$id} ناموفق بود*\n\n"
          . "متأسفانه نتوانستیم اکانت شما را رفع تعلیق کنیم.\n\n"
          . "✅ مبلغ *" . number_format((int)$req->amount) . " تومان* به کیف پول شما بازگردانده شد.\n"
          . "💎 موجودی فعلی: " . number_format($new_balance) . " تومان"
        );

        wp_redirect( admin_url('admin.php?page=grb-unsuspend&msg=' . urlencode('پول بازگردانده شد و وضعیت به ناموفق تغییر کرد')) );
        exit;
    }

    // ─── صفحه شماره مجازی روبیکا ─────────────────────────────────────────

    public static function render_vnumber_page(): void {
        if ( ! current_user_can('manage_options') ) return;

        $msg = isset($_GET['msg']) ? sanitize_text_field($_GET['msg']) : '';
        $err = isset($_GET['err']) ? sanitize_text_field($_GET['err']) : '';
        $filter = isset($_GET['filter']) ? sanitize_key($_GET['filter']) : 'all';

        $enabled        = GRB_Vnumber::is_enabled();
        $manual_enabled = GRB_Vnumber::is_manual_enabled();
        $price          = GRB_Vnumber::get_price();
        $description    = get_option( GRB_Vnumber::OPT_DESCRIPTION, '' );
        $card_number    = GRB_Vnumber::get_card_number();
        $card_holder    = GRB_Vnumber::get_card_holder();

        $counts   = GRB_Vnumber::count_by_status();
        $requests = GRB_Vnumber::list_all( $filter, 200 );

        $status_labels = [
            'pending'     => '🟡 در انتظار',
            'in_progress' => '🔵 در حال پیگیری',
            'completed'   => '🟢 تحویل شده',
            'failed'      => '🔴 ناموفق',
            'cancelled'   => '⚪ لغو شده',
        ];
        ?>
        <?php self::page_header('📱', 'شماره مجازی', 'مدیریت درخواست‌های شماره مجازی'); ?>
        <div class="grb-admin-wrap"><div class="grb-inner">

            <?php if ( $msg ): ?>
                <div class="notice notice-success is-dismissible"><p><?= esc_html($msg) ?></p></div>
            <?php endif; ?>
            <?php if ( $err ): ?>
                <div class="notice notice-error is-dismissible"><p><?= esc_html($err) ?></p></div>
            <?php endif; ?>

            <div style="display:flex;gap:12px;margin:20px 0;flex-wrap:wrap">
                <div style="background:#fff;padding:14px 18px;border-radius:10px;border:1px solid #e2e8f0;flex:1;min-width:130px">
                    <div style="font-size:12px;color:#64748b">📊 کل</div>
                    <div style="font-size:22px;font-weight:800"><?= number_format($counts['all']) ?></div>
                </div>
                <div style="background:#fffbeb;padding:14px 18px;border-radius:10px;border:1px solid #fde68a;flex:1;min-width:130px">
                    <div style="font-size:12px;color:#92400e">🟡 در انتظار</div>
                    <div style="font-size:22px;font-weight:800;color:#92400e"><?= number_format($counts['pending']) ?></div>
                </div>
                <div style="background:#f0fdf4;padding:14px 18px;border-radius:10px;border:1px solid #86efac;flex:1;min-width:130px">
                    <div style="font-size:12px;color:#15803d">🟢 تحویل شده</div>
                    <div style="font-size:22px;font-weight:800;color:#15803d"><?= number_format($counts['completed']) ?></div>
                </div>
                <div style="background:#fef2f2;padding:14px 18px;border-radius:10px;border:1px solid #fca5a5;flex:1;min-width:130px">
                    <div style="font-size:12px;color:#991b1b">🔴 ناموفق</div>
                    <div style="font-size:22px;font-weight:800;color:#991b1b"><?= number_format($counts['failed']) ?></div>
                </div>
            </div>

            <h2 style="margin-top:30px">⚙️ تنظیمات سرویس</h2>
            <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="background:#fff;padding:18px;border:1px solid #e2e8f0;border-radius:12px">
                <?php wp_nonce_field('grb_vnumber_save','grb_vn_save') ?>
                <input type="hidden" name="action" value="grb_vnumber_save">

                <table class="form-table">
                    <tr>
                        <th>وضعیت سرویس</th>
                        <td><label><input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>> فعال (نمایش دکمه در منوی ربات)</label></td>
                    </tr>
                    <tr>
                        <th>قیمت سرویس (تومان)</th>
                        <td><input type="number" name="price" min="0" step="1000" value="<?= esc_attr($price) ?>" required style="width:200px"></td>
                    </tr>
                    <tr>
                        <th>متن توضیحات</th>
                        <td>
                            <textarea name="description" rows="12" class="large-text" dir="rtl"><?= esc_textarea($description) ?></textarea>
                            <p class="description">اگه خالی باشه، متن پیش‌فرض نمایش داده می‌شود.</p>
                        </td>
                    </tr>
                    <tr style="background:#fef3c7">
                        <th>💵 پرداخت کارت‌به‌کارت</th>
                        <td>
                            <label><input type="checkbox" name="manual_enabled" value="1" <?= $manual_enabled ? 'checked' : '' ?>> فعال</label>
                            <p class="description">برای نمایش این گزینه، علاوه بر فعال‌سازی باید شماره کارت زیر را هم پر کنید.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>شماره کارت</th>
                        <td><input type="text" name="card_number" value="<?= esc_attr($card_number) ?>" placeholder="6037-9999-9999-9999" style="width:300px;direction:ltr"></td>
                    </tr>
                    <tr>
                        <th>صاحب کارت</th>
                        <td><input type="text" name="card_holder" value="<?= esc_attr($card_holder) ?>" placeholder="نام و نام خانوادگی" style="width:300px"></td>
                    </tr>
                </table>

                <p><button type="submit" class="button button-primary">💾 ذخیره تنظیمات</button></p>
            </form>

            <h2 style="margin-top:30px">📋 لیست درخواست‌ها</h2>
            <p>
                <?php foreach ([['all','همه'],['pending','🟡 در انتظار'],['completed','🟢 تحویل شده'],['failed','🔴 ناموفق'],['cancelled','⚪ لغو']] as [$k,$lbl]): ?>
                    <a class="button <?= $filter === $k ? 'button-primary' : '' ?>" href="<?= esc_url( admin_url('admin.php?page=grb-vnumber&filter='.$k) ) ?>">
                        <?= esc_html($lbl) ?>
                    </a>
                <?php endforeach; ?>
            </p>

            <?php if ( empty($requests) ): ?>
                <p style="background:#f8fafc;padding:16px;border-radius:8px">هیچ درخواستی یافت نشد.</p>
            <?php else: ?>
                <?php foreach ($requests as $r):
                    $method_lbl = ['wallet'=>'💎 کیف پول','online'=>'💳 آنلاین','manual'=>'💵 کارت‌به‌کارت'][$r->payment_method] ?? $r->payment_method;
                    $pay_lbl = $r->payment_status === 'paid' ? '<span style="color:#16a34a;font-weight:700">✓ پرداخت شده</span>' : '<span style="color:#92400e">⏳ منتظر پرداخت</span>';
                    $border_color = [
                        'pending' => '#fde68a', 'completed' => '#86efac',
                        'failed' => '#fca5a5', 'cancelled' => '#cbd5e1',
                        'in_progress' => '#93c5fd',
                    ][$r->status] ?? '#e2e8f0';
                ?>
                <div style="background:#fff;border:2px solid <?= $border_color ?>;border-radius:12px;padding:16px;margin-top:14px">
                    <div style="display:flex;justify-content:space-between;align-items:start;flex-wrap:wrap;gap:12px">
                        <div style="flex:1;min-width:200px">
                            <h3 style="margin:0 0 8px">#<?= $r->id ?> — <?= esc_html($r->user_name ?: 'بدون نام') ?></h3>
                            <div style="font-size:12px;color:#64748b;line-height:1.7">
                                🆔 <code style="direction:ltr"><?= esc_html($r->chat_id) ?></code><br>
                                📞 آیدی پیگیری: <strong><?= esc_html($r->contact_id) ?></strong><br>
                                📅 <?= esc_html(mb_substr($r->created_at, 0, 16)) ?>
                            </div>
                        </div>
                        <div style="text-align:left;font-size:13px">
                            <div><strong><?= number_format( (int)$r->amount ) ?></strong> تومان</div>
                            <div style="font-size:11px;margin-top:4px"><?= $method_lbl ?></div>
                            <div style="font-size:11px;margin-top:2px"><?= $pay_lbl ?></div>
                            <div style="font-size:13px;font-weight:700;margin-top:8px"><?= esc_html($status_labels[$r->status] ?? $r->status) ?></div>
                            <?php if ( $r->delivered_number ): ?>
                                <div style="font-size:12px;margin-top:8px;background:#f0fdf4;padding:6px 10px;border-radius:6px;direction:ltr">📱 <?= esc_html($r->delivered_number) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ( $r->payment_status === 'paid' && in_array($r->status, ['pending','in_progress'], true) ): ?>
                    <hr style="margin:14px 0;border:0;border-top:1px solid #e2e8f0">
                    <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                        <?php wp_nonce_field('grb_vnumber_deliver','grb_vnd') ?>
                        <input type="hidden" name="action" value="grb_vnumber_deliver">
                        <input type="hidden" name="id" value="<?= $r->id ?>">
                        <input type="text" name="phone" placeholder="📱 شماره مجازی (مثال: 09001234567)" required style="flex:1;min-width:240px;direction:ltr">
                        <input type="text" name="note" placeholder="یادداشت اختیاری (کد، توضیح، ...)" style="flex:1;min-width:200px">
                        <button type="submit" class="button button-primary">📤 ارسال شماره به کاربر</button>
                    </form>
                    <?php endif; ?>

                    <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:10px">
                        <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="display:flex;gap:4px;align-items:center;flex:1;min-width:240px">
                            <?php wp_nonce_field('grb_vnumber_status','grb_vns') ?>
                            <input type="hidden" name="action" value="grb_vnumber_status">
                            <input type="hidden" name="id" value="<?= $r->id ?>">
                            <select name="status" style="flex:1">
                                <?php foreach ($status_labels as $k => $lbl): ?>
                                    <option value="<?= esc_attr($k) ?>" <?= $r->status === $k ? 'selected' : '' ?>><?= esc_html($lbl) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="button button-small">به‌روزرسانی</button>
                        </form>
                        <?php if ( $r->payment_status === 'paid' && ! in_array($r->status, ['failed','cancelled'], true) ): ?>
                        <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" onsubmit="return confirm('با این کار وضعیت به ناموفق تغییر می‌کند و مبلغ به کیف پول کاربر بازگردانده می‌شود. مطمئنید؟')">
                            <?php wp_nonce_field('grb_vnumber_refund','grb_vnr') ?>
                            <input type="hidden" name="action" value="grb_vnumber_refund">
                            <input type="hidden" name="id" value="<?= $r->id ?>">
                            <button type="submit" class="button button-small" style="background:#fef2f2;color:#991b1b;border-color:#fca5a5">❌ ناموفق + بازگشت پول</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        </div><!-- /.grb-admin-wrap -->
        <?php
    }

    public static function action_vnumber_save_settings(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_vnumber_save','grb_vn_save');

        update_option( GRB_Vnumber::OPT_ENABLED,        isset($_POST['enabled']) ? 1 : 0 );
        update_option( GRB_Vnumber::OPT_MANUAL_ENABLED, isset($_POST['manual_enabled']) ? 1 : 0 );
        update_option( GRB_Vnumber::OPT_PRICE,          max(0, (int) ($_POST['price'] ?? 0)) );
        update_option( GRB_Vnumber::OPT_DESCRIPTION,    sanitize_textarea_field( wp_unslash($_POST['description'] ?? '') ) );
        update_option( GRB_Vnumber::OPT_CARD_NUMBER,    sanitize_text_field( wp_unslash($_POST['card_number'] ?? '') ) );
        update_option( GRB_Vnumber::OPT_CARD_HOLDER,    sanitize_text_field( wp_unslash($_POST['card_holder'] ?? '') ) );

        wp_redirect( admin_url('admin.php?page=grb-vnumber&msg=' . urlencode('تنظیمات ذخیره شد')) );
        exit;
    }

    public static function action_vnumber_deliver(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_vnumber_deliver','grb_vnd');

        $id    = (int) ($_POST['id'] ?? 0);
        $phone = sanitize_text_field( wp_unslash($_POST['phone'] ?? '') );
        $note  = sanitize_text_field( wp_unslash($_POST['note'] ?? '') );

        if ( ! $id || ! $phone ) {
            wp_redirect( admin_url('admin.php?page=grb-vnumber&err=' . urlencode('شماره را وارد کنید')) );
            exit;
        }

        $req = GRB_Vnumber::get( $id );
        if ( ! $req ) {
            wp_redirect( admin_url('admin.php?page=grb-vnumber&err=' . urlencode('درخواست یافت نشد')) );
            exit;
        }

        if ( $req->payment_status !== 'paid' ) {
            wp_redirect( admin_url('admin.php?page=grb-vnumber&err=' . urlencode('این درخواست هنوز پرداخت نشده')) );
            exit;
        }

        GRB_Vnumber::update( $id, [
            'delivered_number' => $phone,
            'status'           => 'completed',
            'admin_note'       => $note,
        ]);

        // پیام به کاربر
        $msg  = "🎉 *شماره مجازی شما آماده است!* — درخواست #{$id}\n\n";
        $msg .= "📱 شماره: `{$phone}`\n";
        if ( $note ) {
            $msg .= "\n📝 توضیح: {$note}\n";
        }
        $msg .= "\n─────────────────\n";
        $msg .= "🛡️ اگر شماره کار نکرد یا کد دریافت نشد، با پشتیبانی تماس بگیرید تا مبلغ بازگردانده شود.";

        GRB_API::send_message( $req->chat_id, $msg );

        wp_redirect( admin_url('admin.php?page=grb-vnumber&msg=' . urlencode('شماره با موفقیت برای کاربر ارسال شد')) );
        exit;
    }

    public static function action_vnumber_status(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_vnumber_status','grb_vns');

        $id = (int) ($_POST['id'] ?? 0);
        $new_status = sanitize_key( $_POST['status'] ?? '' );
        if ( ! $id || ! in_array($new_status, ['pending','in_progress','completed','failed','cancelled'], true) ) {
            wp_redirect( admin_url('admin.php?page=grb-vnumber&err=' . urlencode('ورودی نامعتبر')) );
            exit;
        }

        $req = GRB_Vnumber::get( $id );
        if ( ! $req ) {
            wp_redirect( admin_url('admin.php?page=grb-vnumber&err=' . urlencode('درخواست یافت نشد')) );
            exit;
        }

        GRB_Vnumber::update( $id, ['status' => $new_status] );

        if ( $new_status === 'in_progress' && $req->status !== 'in_progress' ) {
            GRB_API::send_message( $req->chat_id,
                "🔵 درخواست شماره مجازی #{$id} در حال پردازش است. به‌زودی شماره ارسال می‌شود."
            );
        }

        wp_redirect( admin_url('admin.php?page=grb-vnumber&msg=' . urlencode('وضعیت به‌روزرسانی شد')) );
        exit;
    }

    public static function action_vnumber_refund(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_vnumber_refund','grb_vnr');

        $id = (int) ($_POST['id'] ?? 0);
        $req = GRB_Vnumber::get( $id );
        if ( ! $req ) {
            wp_redirect( admin_url('admin.php?page=grb-vnumber&err=' . urlencode('درخواست یافت نشد')) );
            exit;
        }

        if ( $req->payment_status !== 'paid' ) {
            wp_redirect( admin_url('admin.php?page=grb-vnumber&err=' . urlencode('این درخواست هنوز پرداخت نشده')) );
            exit;
        }

        GRB_Wallet::credit( $req->chat_id, (int)$req->amount, 'refund', [
            'note' => "بازگشت — درخواست شماره مجازی #{$id}",
        ]);

        GRB_Vnumber::update( $id, [
            'status'         => 'failed',
            'payment_status' => 'refunded',
        ]);

        $new_balance = GRB_Wallet::get_balance( $req->chat_id );
        GRB_API::send_message( $req->chat_id,
            "🔴 *درخواست شماره مجازی #{$id}*\n\n"
          . "متأسفانه نتوانستیم درخواست شما را انجام دهیم.\n\n"
          . "✅ مبلغ *" . number_format((int)$req->amount) . " تومان* به کیف پول شما بازگردانده شد.\n"
          . "💎 موجودی فعلی: " . number_format($new_balance) . " تومان"
        );

        wp_redirect( admin_url('admin.php?page=grb-vnumber&msg=' . urlencode('پول بازگردانده شد')) );
        exit;
    }

    // ─── صفحه قفل کانال ────────────────────────────────────────────────

    public static function render_chlock_page(): void {
        if ( ! current_user_can('manage_options') ) return;

        $msg = isset($_GET['msg']) ? sanitize_text_field($_GET['msg']) : '';
        $err = isset($_GET['err']) ? sanitize_text_field($_GET['err']) : '';

        $enabled = GRB_ChannelLock::is_enabled();
        $scope   = GRB_ChannelLock::get_scope();
        $link    = GRB_ChannelLock::get_channel_link();
        $name    = GRB_ChannelLock::get_channel_name();
        $message = get_option( GRB_ChannelLock::OPT_MESSAGE, '' );

        global $wpdb;
        $verified_count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_user_meta WHERE meta_key=%s AND meta_value='1'",
            GRB_ChannelLock::META_VERIFIED
        ));
        ?>
        <?php self::page_header('🔒', 'قفل کانال', 'مدیریت قفل کانال‌ها'); ?>
        <div class="grb-admin-wrap"><div class="grb-inner">

            <?php if ( $msg ): ?>
                <div class="notice notice-success is-dismissible"><p><?= esc_html($msg) ?></p></div>
            <?php endif; ?>
            <?php if ( $err ): ?>
                <div class="notice notice-error is-dismissible"><p><?= esc_html($err) ?></p></div>
            <?php endif; ?>

            <?php
            $rubino_ready = class_exists('GRB_Rubino') && GRB_Rubino::is_enabled() && GRB_Rubino::is_logged_in();
            if ( $rubino_ready ): ?>
                <div style="background:#ecfdf5;border:1px solid #6ee7b7;border-radius:10px;padding:12px 16px;margin:14px 0;max-width:760px;line-height:1.9">
                    ✅ <b>بررسی عضویت واقعی فعال است.</b> روبینو (سلف‌بات) متصل است؛ وقتی کاربر «✅ عضو شدم» را بزند،
                    عضویتش واقعاً از روی لیست اعضای کانال بررسی می‌شود. حتماً «نام/آیدی کانال» را درست (همان یوزرنیم کانال) وارد کنید.
                </div>
            <?php else: ?>
                <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:10px;padding:12px 16px;margin:14px 0;max-width:760px;line-height:1.9">
                    ⚠️ <b>الان حالت «تأیید دستی» فعال است</b> (اعتمادی — کاربر می‌تواند بدون عضویت دکمه را بزند).
                    برای <b>عضویت اجباری واقعی</b>، از صفحه‌ی «روبینو» اکانت ادمین را وصل کنید؛ بعد همین قفل به‌صورت خودکار واقعی می‌شود.
                </div>
            <?php endif; ?>

            <div style="background:#fff;padding:14px 18px;border-radius:10px;border:1px solid #e2e8f0;margin:18px 0;display:inline-block">
                <div style="font-size:12px;color:#64748b">👥 کاربران تأیید شده</div>
                <div style="font-size:24px;font-weight:800;color:#16a34a"><?= number_format($verified_count) ?></div>
            </div>

            <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="background:#fff;padding:18px;border:1px solid #e2e8f0;border-radius:12px">
                <?php wp_nonce_field('grb_chlock_save','grb_chl') ?>
                <input type="hidden" name="action" value="grb_chlock_save">

                <table class="form-table">
                    <tr>
                        <th>وضعیت قفل کانال</th>
                        <td>
                            <label><input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>> فعال — کاربران تا عضو نشدن نمی‌توانند از ربات استفاده کنند</label>
                        </td>
                    </tr>
                    <tr>
                        <th>قفل روی چه چیزی اعمال شود؟</th>
                        <td>
                            <label style="display:block;margin-bottom:8px">
                                <input type="radio" name="scope" value="all" <?= $scope !== 'trial' ? 'checked' : '' ?>>
                                <b>کل ربات</b> — کاربر تا عضو نشود هیچ بخشی از ربات (حتی /start) برایش کار نمی‌کند. (پیشنهادی)
                            </label>
                            <label style="display:block">
                                <input type="radio" name="scope" value="trial" <?= $scope === 'trial' ? 'checked' : '' ?>>
                                <b>فقط کانفیگ رایگان</b> — قفل فقط وقتی روی دکمه‌ی «🧪 کانفیگ رایگان» بزند نشان داده می‌شود.
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th>کانال‌ها (می‌توانی چند تا بگذاری)</th>
                        <td>
                            <?php
                            $channels_raw = (string) get_option( GRB_ChannelLock::OPT_CHANNELS, '' );
                            if ( $channels_raw === '' && $name ) {
                                // پیش‌پرکردن با کانال تک‌گانه‌ی قبلی
                                $channels_raw = GRB_ChannelLock::extract_username( $name ?: $link );
                            }
                            ?>
                            <textarea name="channels" rows="5" class="large-text" dir="ltr" placeholder="هر خط یک کانال:&#10;BlueNet_ir&#10;@channel2&#10;https://rubika.ir/channel3"><?= esc_textarea($channels_raw) ?></textarea>
                            <p class="description">
                                هر خط یک کانال (یوزرنیم، <code dir="ltr">@یوزرنیم</code> یا لینک کامل).
                                کاربر باید عضو <b>همه‌ی</b> این کانال‌ها شود تا تأیید گردد.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th>نام/آیدی کانال <span style="color:#94a3b8">(قدیمی)</span></th>
                        <td>
                            <input type="text" name="channel_name" value="<?= esc_attr($name) ?>" placeholder="@BlueNet_ir" style="width:300px;direction:ltr">
                            <p class="description">فقط برای حالت تک‌کانالی و متن دلخواه استفاده می‌شود. اگر بالا چند کانال گذاشتی، این نادیده گرفته می‌شود.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>لینک کامل کانال <span style="color:#94a3b8">(قدیمی)</span></th>
                        <td>
                            <input type="url" name="channel_link" value="<?= esc_attr($link) ?>" placeholder="https://rubika.ir/BlueNet_ir" style="width:400px;direction:ltr">
                            <p class="description">فقط برای حالت تک‌کانالی استفاده می‌شود.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>متن پیام قفل</th>
                        <td>
                            <textarea name="message" rows="10" class="large-text" dir="rtl"><?= esc_textarea($message) ?></textarea>
                            <p class="description">
                                می‌توانید از این متغیرها استفاده کنید:<br>
                                <code dir="ltr">{channel_name}</code> — نام/آیدی کانال<br>
                                <code dir="ltr">{channel_link}</code> — لینک کانال<br>
                                اگر خالی باشد، متن پیش‌فرض نمایش داده می‌شود.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th>بازبینیِ مجدد عضویت</th>
                        <td>
                            <?php $rch = (int) get_option( GRB_ChannelLock::OPT_RECHECK_HOURS, 6 ); ?>
                            هر
                            <input type="number" name="recheck_hours" value="<?= esc_attr($rch) ?>" min="0" max="168" style="width:80px">
                            ساعت یک‌بار، عضویتِ کاربرانِ تأییدشده دوباره بررسی شود.
                            <p class="description">
                                اگر کاربری بعد از تأیید، کانال را ترک کند، در بازبینیِ بعدی شناسایی می‌شود، پیام «کانال را ترک کرده‌اید» می‌گیرد و تا عضویت دوباره قفل می‌شود.
                                <br>عدد <code>0</code> یعنی غیرفعال (یک‌بار تأیید، برای همیشه).
                            </p>
                        </td>
                    </tr>
                </table>

                <p><button type="submit" class="button button-primary">💾 ذخیره تنظیمات</button></p>
            </form>

            <h2 style="margin-top:30px">🔄 بازنشانی</h2>
            <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" onsubmit="return confirm('با این کار وضعیت تأیید عضویت همه کاربران پاک می‌شود و دفعه بعد که وارد ربات شوند باید دوباره عضویتشان را تأیید کنند. ادامه می‌دهید؟')">
                <?php wp_nonce_field('grb_chlock_reset','grb_chr') ?>
                <input type="hidden" name="action" value="grb_chlock_reset">
                <p style="background:#fef2f2;padding:14px;border-radius:8px;border:1px solid #fca5a5;color:#7f1d1d">
                    اگر کانال را تغییر دادید و می‌خواهید همه کاربران دوباره عضویتشان را تأیید کنند، روی دکمه زیر بزنید:
                </p>
                <button type="submit" class="button" style="background:#fef2f2;color:#991b1b;border-color:#fca5a5">🔄 بازنشانی همه تأییدها</button>
            </form>
        </div>
        </div><!-- /.grb-admin-wrap -->
        <?php
    }

    public static function action_chlock_save(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_chlock_save','grb_chl');

        update_option( GRB_ChannelLock::OPT_ENABLED,      isset($_POST['enabled']) ? 1 : 0 );
        $scope_in = sanitize_text_field( wp_unslash($_POST['scope'] ?? 'all') );
        update_option( GRB_ChannelLock::OPT_SCOPE,        $scope_in === 'trial' ? 'trial' : 'all' );
        update_option( GRB_ChannelLock::OPT_CHANNEL_NAME, sanitize_text_field( wp_unslash($_POST['channel_name'] ?? '') ) );
        update_option( GRB_ChannelLock::OPT_CHANNEL_LINK, esc_url_raw( wp_unslash($_POST['channel_link'] ?? '') ) );
        update_option( GRB_ChannelLock::OPT_CHANNELS,     sanitize_textarea_field( wp_unslash($_POST['channels'] ?? '') ) );
        update_option( GRB_ChannelLock::OPT_MESSAGE,      sanitize_textarea_field( wp_unslash($_POST['message'] ?? '') ) );
        update_option( GRB_ChannelLock::OPT_RECHECK_HOURS, max( 0, (int) ($_POST['recheck_hours'] ?? 6) ) );

        wp_redirect( admin_url('admin.php?page=grb-chlock&msg=' . urlencode('تنظیمات ذخیره شد')) );
        exit;
    }

    public static function action_chlock_reset(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_chlock_reset','grb_chr');

        global $wpdb;
        $deleted = (int) $wpdb->delete(
            $wpdb->prefix . 'grb_user_meta',
            ['meta_key' => GRB_ChannelLock::META_VERIFIED],
            ['%s']
        );

        wp_redirect( admin_url('admin.php?page=grb-chlock&msg=' . urlencode("تأیید عضویت {$deleted} کاربر پاک شد. دفعه بعد که وارد شوند، باید دوباره عضو شوند.")) );
        exit;
    }
    // ─── روبینو دانلودر ──────────────────────────────────────────────────

    public static function render_rubino_page(): void {
        if ( ! current_user_can('manage_options') ) return;

        $msg = isset($_GET['msg']) ? sanitize_text_field($_GET['msg']) : '';
        $err = isset($_GET['err']) ? sanitize_text_field($_GET['err']) : '';

        $enabled    = GRB_Rubino::is_enabled();
        $logged_in  = GRB_Rubino::is_logged_in();
        $auth       = GRB_Rubino::get_auth();
        $auth_mask  = $auth ? ( substr($auth, 0, 6) . str_repeat('•', 10) . substr($auth, -4) ) : '';
        $pending_phone = (string) get_transient('grb_rubino_pending_phone');
        ?>
        <?php self::page_header('🎬', 'روبینو دانلودر', 'تنظیمات و آمار روبینو'); ?>
        <div class="grb-admin-wrap"><div class="grb-inner">

            <?php if ( $msg ): ?>
                <div class="notice notice-success is-dismissible"><p><?= esc_html($msg) ?></p></div>
            <?php endif; ?>
            <?php if ( $err ): ?>
                <div class="notice notice-error is-dismissible"><p><?= esc_html($err) ?></p></div>
            <?php endif; ?>

            <div style="background:#fef9c3;padding:14px 18px;border-radius:10px;border:1px solid #fde047;margin:18px 0;color:#713f12;line-height:1.9">
                ⚠️ <b>هشدار مهم:</b> این بخش از API غیررسمی روبینو استفاده می‌کند.
                استفاده از آن خارج از اپ رسمی ممکن است باعث <b>مسدود شدن اکانت</b> شود.
                توصیه می‌شود یک اکانت روبینو <b>جداگانه</b> (نه اکانت اصلی) برای ربات بسازید.
            </div>

            <!-- وضعیت اتصال -->
            <div style="background:#fff;padding:18px;border:1px solid #e2e8f0;border-radius:12px;margin-bottom:18px">
                <h2 style="margin-top:0">وضعیت اتصال</h2>
                <?php if ( $logged_in ): ?>
                    <p style="font-size:15px">✅ <b style="color:#16a34a">متصل است</b></p>
                    <p style="color:#64748b">توکن ذخیره‌شده: <code dir="ltr"><?= esc_html($auth_mask) ?></code></p>
                    <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" onsubmit="return confirm('توکن روبینو حذف شود؟ بعد از این باید دوباره لاگین کنید.')">
                        <?php wp_nonce_field('grb_rubino_logout','grb_rbl') ?>
                        <input type="hidden" name="action" value="grb_rubino_logout">
                        <button type="submit" class="button">🚪 خروج / حذف توکن</button>
                    </form>
                <?php else: ?>
                    <p style="font-size:15px">❌ <b style="color:#dc2626">متصل نیست</b> — برای فعال‌سازی، یکی از روش‌های زیر را انجام دهید.</p>
                <?php endif; ?>
            </div>

            <!-- تنظیمات کلی -->
            <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="background:#fff;padding:18px;border:1px solid #e2e8f0;border-radius:12px;margin-bottom:18px">
                <?php wp_nonce_field('grb_rubino_save','grb_rbs') ?>
                <input type="hidden" name="action" value="grb_rubino_save">
                <table class="form-table">
                    <tr>
                        <th>وضعیت روبینو دانلودر</th>
                        <td>
                            <label><input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>> فعال — دکمه «🎬 دانلود از روبینو» در منوی ربات نمایش داده شود</label>
                            <p class="description">دکمه فقط وقتی به کاربران نشان داده می‌شود که هم این گزینه فعال باشد و هم ربات به روبینو متصل باشد.</p>
                        </td>
                    </tr>
                </table>
                <p><button type="submit" class="button button-primary">💾 ذخیره</button></p>
            </form>

            <!-- روش ۱: لاگین با موبایل -->
            <div style="background:#fff;padding:18px;border:1px solid #e2e8f0;border-radius:12px;margin-bottom:18px">
                <h2 style="margin-top:0">روش ۱: لاگین با شماره موبایل</h2>
                <p class="description">شماره اکانت روبینو را وارد کنید تا کد تأیید پیامک شود. سپس کد را وارد کنید.</p>

                <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="margin-bottom:14px">
                    <?php wp_nonce_field('grb_rubino_sendcode','grb_rbc') ?>
                    <input type="hidden" name="action" value="grb_rubino_sendcode">
                    <input type="text" name="phone" value="<?= esc_attr($pending_phone) ?>" placeholder="09120000000" style="width:200px;direction:ltr">
                    <button type="submit" class="button">📩 ارسال کد تأیید</button>
                </form>

                <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
                    <?php wp_nonce_field('grb_rubino_signin','grb_rbi') ?>
                    <input type="hidden" name="action" value="grb_rubino_signin">
                    <input type="text" name="phone" value="<?= esc_attr($pending_phone) ?>" placeholder="09120000000" style="width:200px;direction:ltr">
                    <input type="text" name="code" placeholder="کد تأیید" style="width:140px;direction:ltr">
                    <button type="submit" class="button button-primary">✅ تأیید و ورود</button>
                    <?php if ( $pending_phone ): ?>
                        <p class="description">کد تأیید برای شماره <code dir="ltr"><?= esc_html($pending_phone) ?></code> ارسال شد. کد را وارد کنید.</p>
                    <?php endif; ?>
                </form>
            </div>

            <!-- روش ۲: توکن دستی -->
            <div style="background:#fff;padding:18px;border:1px solid #e2e8f0;border-radius:12px">
                <h2 style="margin-top:0">روش ۲: وارد کردن دستی توکن + کلید خصوصی</h2>
                <p class="description">اگر توکن <code dir="ltr">auth</code> را از مرورگر (وب روبیکا) گرفته‌اید، برای «بررسی عضویت» باید <b>کلید خصوصی</b> همان اکانت را هم وارد کنید.</p>
                <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:12px 14px;margin:10px 0;line-height:2;font-size:13px">
                    📌 <b>چطور کلید خصوصی را پیدا کنم؟</b> در همان مرورگری که با آن وارد وب روبیکا شده‌اید:
                    کلید <code dir="ltr">F12</code> → تب <b>Application</b> → بخش <b>Local Storage</b> → آدرس <code dir="ltr">web.rubika.ir</code>.
                    آنجا مقدارهای <code dir="ltr">auth</code> و <code dir="ltr">private_key</code> (یا چیزی مثل <code dir="ltr">keypair</code>) را می‌بینید. هر دو را کپی و اینجا وارد کنید.
                </div>
                <?php
                $pk_ok = class_exists('GRB_Rubino') && GRB_Rubino::has_valid_private_key();
                $au_ok = class_exists('GRB_Rubino') && GRB_Rubino::is_logged_in();
                ?>
                <p style="line-height:2">
                    وضعیت فعلی: توکن <?= $au_ok ? '✅ ذخیره شده' : '❌ ندارد' ?> &nbsp;|&nbsp;
                    کلید خصوصی <?= $pk_ok ? '✅ معتبر' : '❌ ندارد/نامعتبر' ?>
                </p>
                <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
                    <?php wp_nonce_field('grb_rubino_save','grb_rbs') ?>
                    <input type="hidden" name="action" value="grb_rubino_save">
                    <input type="hidden" name="enabled" value="<?= $enabled ? '1' : '0' ?>">
                    <p style="margin-bottom:4px"><b>توکن (auth):</b></p>
                    <textarea name="manual_auth" rows="2" class="large-text" dir="ltr" placeholder="auth token... (اگر فقط می‌خواهی کلید خصوصی را به‌روز کنی، خالی بگذار)"></textarea>
                    <p style="margin:10px 0 4px"><b>کلید خصوصی (private key):</b></p>
                    <textarea name="manual_private_key" rows="6" class="large-text" dir="ltr" placeholder="-----BEGIN RSA PRIVATE KEY-----&#10;... یا base64 خام ..."></textarea>
                    <p><button type="submit" class="button button-primary">💾 ذخیره توکن و کلید</button></p>
                </form>
            </div>

            <h2 style="margin-top:30px">🔌 تست اتصال (برای عضویت اجباری)</h2>
            <p style="background:#eff6ff;padding:14px;border-radius:8px;border:1px solid #bfdbfe;color:#1e3a8a;line-height:1.9">
                این دکمه چک می‌کند که آیا سرور می‌تواند به روبیکا وصل شود و توکن درست است یا نه.
                کانالی که در صفحه‌ی «🔒 قفل کانال» وارد کرده‌اید آزمایش می‌شود.
            </p>
            <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="margin:10px 0">
                <?php wp_nonce_field('grb_rubino_conntest','grb_rbt') ?>
                <input type="hidden" name="action" value="grb_rubino_conntest">
                <button type="submit" class="button button-primary">🔌 تست اتصال به روبیکا</button>
            </form>

            <h2 style="margin-top:24px">👥 کش اعضای کانال (برای کانال‌های بزرگ)</h2>
            <p style="background:#fefce8;padding:14px;border-radius:8px;border:1px solid #fde68a;color:#854d0e;line-height:1.9">
                روبیکا اعضا را از جدید به قدیم می‌دهد، پس در کانال‌های بزرگ اعضای قدیمی دیر پیدا می‌شوند.
                این دکمه یک‌بار <b>کل اعضای کانال</b> را می‌گیرد و ذخیره می‌کند تا بررسی عضویت برای <b>همه</b> (قدیمی و جدید) سریع و کامل باشد.
                بعد از عضوگیریِ زیاد گاهی این را بزن (به‌صورت خودکار هم روزی یک‌بار به‌روز می‌شود).
            </p>
            <?php
            $cmeta = class_exists('GRB_Rubino') ? GRB_Rubino::get_member_cache_meta() : [];
            if ( ! empty($cmeta['time']) ) {
                echo '<p style="line-height:2">آخرین به‌روزرسانی: <b>' . esc_html( human_time_diff((int)$cmeta['time']) ) . ' پیش</b> &nbsp;|&nbsp; اعضای کش‌شده: <b>' . (int)($cmeta['count'] ?? 0) . '</b></p>';
            } else {
                echo '<p style="line-height:2;color:#b45309">هنوز کش ساخته نشده — یک‌بار دکمه‌ی زیر را بزن.</p>';
            }
            ?>
            <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="margin:10px 0">
                <?php wp_nonce_field('grb_rubino_refreshmembers','grb_rbm') ?>
                <input type="hidden" name="action" value="grb_rubino_refreshmembers">
                <button type="submit" class="button">👥 به‌روزرسانی لیست کامل اعضا</button>
            </form>
            <?php
            $conn = get_transient('grb_rubino_conntest_result');
            if ( $conn ) {
                delete_transient('grb_rubino_conntest_result');
                $pretty = wp_json_encode( $conn, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
                $pwa_ok     = ! empty($conn['test_PWA']['ok']);
                $android_ok = ! empty($conn['test_Android']['ok']);
                $target_ok  = ! empty($conn['test_getObjectByUsername']['ok']);
                $ok         = $target_ok || $pwa_ok || $android_ok;
                if ( $target_ok ) {
                    $hint = '✅ عالی! اتصال و عضویت کامل کار می‌کند. عضویت اجباری واقعی فعال است.';
                } elseif ( $pwa_ok || $android_ok ) {
                    $prof = $android_ok ? 'Android' : 'PWA';
                    $hint = '🟢 توکن/امضا با پروفایل '.$prof.' پذیرفته شد و خودکار ذخیره شد! ولی getObjectByUsername رد شد — یعنی «نام/آیدی کانال» اشتباه است. در صفحه‌ی قفل کانال یوزرنیمِ دقیقِ خودِ کانال را بگذار (مقدار فعلی: «'.esc_html($conn['username'] ?? '').'») و دوباره تست بزن.';
                } else {
                    $hint = '⚠️ هیچ‌کدام از پروفایل‌ها (PWA/Android) پذیرفته نشد. کل خروجی پایین را برایم بفرست تا تصمیم نهایی را بگیریم.';
                }
                ?>
                <div style="background:<?= $ok ? '#ecfdf5' : '#fef2f2' ?>;border:1px solid <?= $ok ? '#6ee7b7' : '#fca5a5' ?>;border-radius:10px;padding:12px 16px;margin:10px 0;line-height:1.9">
                    <?= esc_html($hint) ?>
                </div>
                <textarea readonly dir="ltr" style="width:100%;height:200px;font-family:monospace;font-size:12px;background:#0f172a;color:#e2e8f0;border-radius:8px;padding:10px" onclick="this.select()"><?= esc_textarea($pretty) ?></textarea>
                <?php
            }
            ?>

            <h2 style="margin-top:30px">📊 آمار دانلودهای روبینو</h2>
            <?php
            $rdl_stats = GRB_Database::get_rubino_download_stats();
            ?>
            <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px">
                <div style="background:#eff6ff;padding:16px 22px;border-radius:12px;border:1px solid #bfdbfe;flex:1;min-width:130px;text-align:center">
                    <div style="font-size:12px;color:#1e40af;margin-bottom:4px">📅 دانلودهای امروز</div>
                    <div style="font-size:28px;font-weight:800;color:#1d4ed8"><?= number_format($rdl_stats['today']) ?></div>
                </div>
                <div style="background:#f0fdf4;padding:16px 22px;border-radius:12px;border:1px solid #86efac;flex:1;min-width:130px;text-align:center">
                    <div style="font-size:12px;color:#15803d;margin-bottom:4px">📅 دانلودهای دیروز</div>
                    <div style="font-size:28px;font-weight:800;color:#15803d"><?= number_format($rdl_stats['yesterday']) ?></div>
                </div>
                <div style="background:#faf5ff;padding:16px 22px;border-radius:12px;border:1px solid #d8b4fe;flex:1;min-width:130px;text-align:center">
                    <div style="font-size:12px;color:#7e22ce;margin-bottom:4px">📦 کل دانلودها</div>
                    <div style="font-size:28px;font-weight:800;color:#7c3aed"><?= number_format($rdl_stats['total']) ?></div>
                </div>
                <div style="background:#fff7ed;padding:16px 22px;border-radius:12px;border:1px solid #fed7aa;flex:1;min-width:130px;text-align:center">
                    <div style="font-size:12px;color:#c2410c;margin-bottom:4px">❌ دانلودهای ناموفق</div>
                    <div style="font-size:28px;font-weight:800;color:#ea580c"><?= number_format($rdl_stats['failed']) ?></div>
                </div>
                <div style="background:#ecfdf5;padding:16px 22px;border-radius:12px;border:1px solid #6ee7b7;flex:1;min-width:130px;text-align:center">
                    <div style="font-size:12px;color:#065f46;margin-bottom:4px">👥 کاربران یکتا</div>
                    <div style="font-size:28px;font-weight:800;color:#047857"><?= number_format($rdl_stats['unique_users']) ?></div>
                </div>
            </div>

            <h2 style="margin-top:30px">🔗 تاریخچه لینک‌های دانلود‌شده</h2>
            <p class="description">لینک‌هایی که کاربران برای دانلود ارسال کرده‌اند (۱۰۰ مورد اخیر).</p>

            <?php
            $rdl_filter = isset($_GET['rdl_filter']) ? sanitize_key($_GET['rdl_filter']) : 'all';
            $rdl_history = GRB_Database::get_rubino_download_history( 100, $rdl_filter );
            $filter_labels_rdl = [ 'all' => 'همه', 'post' => '📸 پست‌ها', 'story' => '📖 استوری‌ها' ];
            ?>

            <p style="margin-bottom:12px">
                <?php foreach ( $filter_labels_rdl as $fk => $flbl ): ?>
                    <a class="button <?= $rdl_filter === $fk ? 'button-primary' : '' ?>"
                       href="<?= esc_url( admin_url('admin.php?page=grb-rubino&rdl_filter=' . $fk) ) ?>">
                        <?= esc_html($flbl) ?>
                    </a>
                <?php endforeach; ?>
            </p>

            <?php if ( empty($rdl_history) ): ?>
                <p style="background:#f8fafc;padding:14px;border-radius:8px;border:1px solid #e2e8f0;color:#64748b">
                    هنوز دانلودی ثبت نشده. پس از اینکه کاربری لینک روبینو ارسال کند، لیست اینجا نمایش داده می‌شود.
                </p>
            <?php else: ?>
                <table class="widefat striped" style="max-width:100%;margin-top:8px">
                    <thead>
                        <tr style="background:#f8fafc">
                            <th style="width:50px">#</th>
                            <th>🔗 لینک پست / پیج</th>
                            <th style="width:90px">نوع</th>
                            <th style="width:90px">فایل‌ها</th>
                            <th style="width:120px">chat_id</th>
                            <th style="width:160px">زمان</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $rdl_history as $rdl ): ?>
                        <tr>
                            <td><strong><?= $rdl->id ?></strong></td>
                            <td style="max-width:400px;word-break:break-all">
                                <a href="<?= esc_url($rdl->link) ?>" target="_blank" rel="noopener noreferrer"
                                   style="color:#2563eb;text-decoration:none;font-family:monospace;font-size:12px">
                                    <?= esc_html( mb_substr($rdl->link, 0, 80) . (mb_strlen($rdl->link) > 80 ? '…' : '') ) ?>
                                </a>
                            </td>
                            <td>
                                <?php if ($rdl->type === 'story'): ?>
                                    <span style="background:#e0f2fe;color:#0369a1;padding:2px 8px;border-radius:12px;font-size:11px">📖 استوری</span>
                                <?php else: ?>
                                    <span style="background:#f3e8ff;color:#7c3aed;padding:2px 8px;border-radius:12px;font-size:11px">📸 پست</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center;font-weight:700;color:#16a34a"><?= (int)$rdl->media_count ?></td>
                            <td style="font-family:monospace;font-size:10px;color:#64748b;direction:ltr"><?= esc_html( mb_substr($rdl->chat_id, 0, 20) ) ?>…</td>
                            <td style="font-size:12px;color:#64748b;direction:ltr"><?= esc_html( mb_substr($rdl->created_at, 0, 16) ) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

                        <h2 style="margin-top:30px">🩺 عیب‌یابی</h2>
            <p style="background:#eff6ff;padding:14px;border-radius:8px;border:1px solid #bfdbfe;color:#1e3a8a;line-height:1.9">
                لاگ‌های زیر فقط مربوط به روبینو هستند و پاسخ خام سرور را نشان می‌دهند.
                اگر لاگین یا دانلود کار نکرد، محتوای کامل آخرین رکورد را بررسی کنید (مخصوصاً قسمت <code dir="ltr">resp</code>).
            </p>

            <?php
            global $wpdb;
            $rubino_logs = $wpdb->get_results(
                "SELECT * FROM {$wpdb->prefix}grb_logs WHERE event LIKE 'rubino_%' OR event='upload_file' ORDER BY id DESC LIMIT 15"
            );
            ?>

            <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="margin:10px 0" onsubmit="return confirm('همه لاگ‌های روبینو پاک شوند؟')">
                <?php wp_nonce_field('grb_rubino_save','grb_rbs') ?>
                <input type="hidden" name="action" value="grb_rubino_save">
                <input type="hidden" name="clear_logs" value="1">
                <input type="hidden" name="enabled" value="<?= $enabled ? '1' : '0' ?>">
                <button type="submit" class="button">🗑 پاک کردن لاگ‌های روبینو</button>
                <a href="<?= esc_url(admin_url('admin.php?page=grb-rubino')) ?>" class="button">🔄 تازه‌سازی</a>
            </form>

            <?php if ( empty($rubino_logs) ): ?>
                <p style="color:#64748b">هنوز لاگی برای روبینو ثبت نشده. ابتدا یک‌بار «ارسال کد تأیید» را امتحان کنید، سپس این صفحه را تازه کنید.</p>
            <?php else: ?>
                <?php foreach ( $rubino_logs as $log ):
                    $pretty = $log->payload;
                    $decoded = json_decode( (string)$log->payload, true );
                    if ( is_array($decoded) ) {
                        $pretty = wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
                    }
                ?>
                <details style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;margin-bottom:8px;padding:10px 14px">
                    <summary style="cursor:pointer;font-weight:600">
                        <span style="color:#0ea5e9"><?= esc_html($log->event) ?></span>
                        <span style="color:#94a3b8;font-weight:400;font-size:12px">— <?= esc_html($log->created_at) ?></span>
                    </summary>
                    <textarea readonly dir="ltr" style="width:100%;height:220px;margin-top:10px;font-family:monospace;font-size:12px;direction:ltr;background:#0f172a;color:#e2e8f0;border-radius:8px;padding:10px" onclick="this.select()"><?= esc_textarea($pretty) ?></textarea>
                </details>
                <?php endforeach; ?>
                <p style="color:#64748b;font-size:12px">روی متن کلیک کنید تا انتخاب شود، سپس کپی کنید. می‌توانید همین محتوا را برای عیب‌یابی ارسال کنید.</p>
            <?php endif; ?>
        </div>
        </div><!-- /.grb-admin-wrap -->
        <?php
    }

    public static function action_rubino_save(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_rubino_save','grb_rbs');

        // پاک کردن لاگ‌های روبینو (از همین فرم با فلگ clear_logs)
        if ( ! empty($_POST['clear_logs']) ) {
            global $wpdb;
            $wpdb->query( "DELETE FROM {$wpdb->prefix}grb_logs WHERE event LIKE 'rubino_%' OR event='upload_file'" );
            wp_redirect( admin_url('admin.php?page=grb-rubino&msg=' . urlencode('لاگ‌های روبینو پاک شد')) );
            exit;
        }

        update_option( 'grb_rubino_enabled', empty($_POST['enabled']) ? 0 : 1 );

        // کلید خصوصی (چندخطی) — جدا و مستقل ذخیره می‌شه
        $priv_in = isset($_POST['manual_private_key']) ? trim( wp_unslash( $_POST['manual_private_key'] ) ) : '';
        $saved_pk = false;
        if ( $priv_in !== '' ) {
            $pk = GRB_Rubino::normalize_private_key( $priv_in );
            GRB_Rubino::set_private_key( $pk );
            $saved_pk = GRB_Rubino::has_valid_private_key();
        }

        $manual = isset($_POST['manual_auth']) ? trim( wp_unslash( $_POST['manual_auth'] ) ) : '';
        $manual = sanitize_text_field( $manual );
        if ( $manual !== '' ) {
            GRB_Rubino::set_auth( $manual );
        }

        if ( $manual !== '' || $priv_in !== '' ) {
            $msg = 'ذخیره شد';
            if ( $priv_in !== '' ) {
                $msg .= $saved_pk ? ' — کلید خصوصی معتبر بود ✅' : ' — ⚠️ کلید خصوصی نامعتبر بود، دوباره بررسی کن';
            }
            wp_redirect( admin_url('admin.php?page=grb-rubino&msg=' . urlencode($msg)) );
            exit;
        }

        wp_redirect( admin_url('admin.php?page=grb-rubino&msg=' . urlencode('تنظیمات ذخیره شد')) );
        exit;
    }

    public static function action_rubino_sendcode(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_rubino_sendcode','grb_rbc');

        $phone = sanitize_text_field( $_POST['phone'] ?? '' );
        $res = GRB_Rubino::send_code( $phone );

        if ( empty($res['ok']) ) {
            wp_redirect( admin_url('admin.php?page=grb-rubino&err=' . urlencode('خطا در ارسال کد: ' . ($res['error'] ?? ''))) );
            exit;
        }

        // شماره نرمال‌شده رو نگه دار تا فرم signIn پرش کنه
        set_transient( 'grb_rubino_pending_phone', GRB_Rubino::normalize_phone($phone), 10 * MINUTE_IN_SECONDS );
        wp_redirect( admin_url('admin.php?page=grb-rubino&msg=' . urlencode('کد تأیید ارسال شد. کد را وارد کنید.')) );
        exit;
    }

    public static function action_rubino_signin(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_rubino_signin','grb_rbi');

        $phone = sanitize_text_field( $_POST['phone'] ?? '' );
        $code  = sanitize_text_field( $_POST['code'] ?? '' );
        $res = GRB_Rubino::sign_in( $phone, $code );

        if ( empty($res['ok']) ) {
            wp_redirect( admin_url('admin.php?page=grb-rubino&err=' . urlencode('ورود ناموفق: ' . ($res['error'] ?? ''))) );
            exit;
        }

        // موفق — اگه هنوز فعال نشده، خودکار فعالش کن
        if ( ! GRB_Rubino::is_enabled() ) {
            update_option( 'grb_rubino_enabled', 1 );
        }
        delete_transient( 'grb_rubino_pending_phone' );
        wp_redirect( admin_url('admin.php?page=grb-rubino&msg=' . urlencode('✅ با موفقیت به روبینو متصل شدید!')) );
        exit;
    }

    public static function action_rubino_logout(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_rubino_logout','grb_rbl');

        GRB_Rubino::clear_session();
        wp_redirect( admin_url('admin.php?page=grb-rubino&msg=' . urlencode('توکن حذف شد')) );
        exit;
    }

    public static function action_rubino_refresh_members(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_rubino_refreshmembers','grb_rbm');

        $res = GRB_Rubino::refresh_all_caches();
        $msg = ! empty($res['ok'])
            ? ( '✅ کش اعضا به‌روز شد — ' . (int)$res['channels'] . ' کانال، ' . (int)$res['count'] . ' عضو' )
            : ( '⚠️ خطا در به‌روزرسانی: ' . ( ! empty($res['errors']) ? implode(' | ', $res['errors']) : 'نامشخص' ) );
        wp_redirect( admin_url('admin.php?page=grb-rubino&msg=' . urlencode($msg)) );
        exit;
    }

    public static function action_rubino_conntest(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_rubino_conntest','grb_rbt');

        $channel = GRB_ChannelLock::get_channel_name() ?: GRB_ChannelLock::get_channel_link();
        $result  = GRB_Rubino::debug_check( $channel );
        set_transient( 'grb_rubino_conntest_result', $result, 300 );

        wp_redirect( admin_url('admin.php?page=grb-rubino&msg=' . urlencode('تست اتصال انجام شد — نتیجه پایین‌تر')) );
        exit;
    }

    // ─── صفحه مدیریت اشتراک‌های روبینو ──────────────────────────────────

    public static function render_rubino_subs_page(): void {
        if ( ! current_user_can('manage_options') ) return;

        $msg    = isset($_GET['msg']) ? sanitize_text_field($_GET['msg']) : '';
        $err    = isset($_GET['err']) ? sanitize_text_field($_GET['err']) : '';
        $filter = isset($_GET['sf']) ? sanitize_text_field($_GET['sf']) : 'all';

        $stats = class_exists('GRB_RubinoQuota') ? GRB_RubinoQuota::admin_stats() : [];
        $subs  = class_exists('GRB_RubinoQuota') ? GRB_RubinoQuota::list_subs( 100, $filter ) : [];
        ?>
        <?php self::page_header('💳', 'اشتراک‌های روبینو', 'مدیریت اشتراک‌های کاربران'); ?>
        <div class="grb-admin-wrap"><div class="grb-inner">

            <?php if ( $msg ): ?><div class="notice notice-success is-dismissible"><p><?= esc_html($msg) ?></p></div><?php endif; ?>
            <?php if ( $err ): ?><div class="notice notice-error is-dismissible"><p><?= esc_html($err) ?></p></div><?php endif; ?>

            <!-- آمار سریع -->
            <div style="display:flex;gap:12px;flex-wrap:wrap;margin:20px 0">
                <?php
                $stat_boxes = [
                    ['اشتراک‌های پرداختی فعال', $stats['active_sub']   ?? 0, '#eff6ff', '#bfdbfe', '#1d4ed8'],
                    ['آنلاک دعوت فعال',          $stats['active_invite'] ?? 0, '#f0fdf4', '#86efac', '#16a34a'],
                    ['کل خریدهای پرداختی',       $stats['total_paid']    ?? 0, '#faf5ff', '#d8b4fe', '#7e22ce'],
                    ['کل آنلاک‌های دعوتی',        $stats['total_invite']  ?? 0, '#fff7ed', '#fed7aa', '#c2410c'],
                ];
                foreach ( $stat_boxes as [$label, $val, $bg, $border, $color] ): ?>
                <div style="background:<?= $bg ?>;border:1px solid <?= $border ?>;border-radius:12px;padding:16px 22px;flex:1;min-width:140px;text-align:center">
                    <div style="font-size:12px;color:<?= $color ?>;margin-bottom:4px"><?= esc_html($label) ?></div>
                    <div style="font-size:28px;font-weight:800;color:<?= $color ?>"><?= number_format($val) ?></div>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- فرم اعطای اشتراک دستی -->
            <div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:20px;margin-bottom:20px">
                <h2 style="margin-top:0">🎁 اعطای اشتراک دستی</h2>
                <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap">
                    <?php wp_nonce_field('grb_rubino_grant_sub','grb_rgs') ?>
                    <input type="hidden" name="action" value="grb_rubino_grant_sub">
                    <div>
                        <label style="display:block;font-weight:600;margin-bottom:4px">شناسه کاربر (chat_id)</label>
                        <input type="text" name="chat_id" required class="regular-text ltr" dir="ltr" placeholder="u0123456789abcd">
                    </div>
                    <div>
                        <label style="display:block;font-weight:600;margin-bottom:4px">تعداد روز</label>
                        <input type="number" name="days" value="30" min="1" max="3650" style="width:80px">
                    </div>
                    <div>
                        <label style="display:block;font-weight:600;margin-bottom:4px">نوع</label>
                        <select name="source">
                            <option value="sub">پرداختی</option>
                            <option value="invite">دعوتی</option>
                        </select>
                    </div>
                    <button type="submit" class="button button-primary">✅ اعطای اشتراک</button>
                </form>
            </div>

            <!-- فیلترها -->
            <div style="margin-bottom:12px">
                <?php
                $filters = ['all'=>'همه','active'=>'فعال','expired'=>'منقضی','sub'=>'پرداختی','invite'=>'دعوتی'];
                foreach ( $filters as $fk => $fl ): ?>
                <a href="<?= esc_url(admin_url('admin.php?page=grb-rubino-subs&sf=' . $fk)) ?>"
                   class="button <?= $filter === $fk ? 'button-primary' : '' ?>" style="margin-left:4px">
                    <?= esc_html($fl) ?>
                </a>
                <?php endforeach; ?>
            </div>

            <!-- جدول اشتراک‌ها -->
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th style="width:50px">ID</th>
                        <th>chat_id</th>
                        <th style="width:90px">نوع</th>
                        <th style="width:70px">روز</th>
                        <th style="width:150px">انقضا</th>
                        <th style="width:130px">مرجع</th>
                        <th style="width:130px">ثبت</th>
                        <th style="width:80px">وضعیت</th>
                        <th style="width:80px">عملیات</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ( empty($subs) ): ?>
                    <tr><td colspan="9" style="text-align:center;padding:24px;color:#9ca3af">رکوردی یافت نشد</td></tr>
                <?php else:
                    $now = current_time('mysql');
                    foreach ( $subs as $row ):
                        $active = $row->expires_at > $now;
                        $src_label = $row->source === 'sub' ? '💳 پرداختی' : '🎁 دعوتی';
                        $src_color = $row->source === 'sub' ? '#1d4ed8' : '#16a34a';
                        $exp_jalali = substr($row->expires_at, 0, 10); // نمایش ساده gregorian
                ?>
                    <tr>
                        <td><?= esc_html($row->id) ?></td>
                        <td><code dir="ltr" style="font-size:11px"><?= esc_html($row->chat_id) ?></code></td>
                        <td><span style="color:<?= $src_color ?>"><?= $src_label ?></span></td>
                        <td><?= esc_html($row->days) ?></td>
                        <td dir="ltr" style="font-size:12px"><?= esc_html($row->expires_at) ?></td>
                        <td dir="ltr" style="font-size:11px;overflow:hidden;max-width:130px"><?= esc_html(substr($row->ref,0,20)) ?></td>
                        <td dir="ltr" style="font-size:11px"><?= esc_html(substr($row->created_at,0,16)) ?></td>
                        <td>
                            <?php if ( $active ): ?>
                                <span style="color:#16a34a;font-weight:600">✅ فعال</span>
                            <?php else: ?>
                                <span style="color:#9ca3af">منقضی</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ( $active ): ?>
                            <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>"
                                  onsubmit="return confirm('اشتراک این کاربر لغو شود؟')">
                                <?php wp_nonce_field('grb_rubino_revoke_sub','grb_rrv') ?>
                                <input type="hidden" name="action" value="grb_rubino_revoke_sub">
                                <input type="hidden" name="sub_id" value="<?= esc_attr($row->id) ?>">
                                <button type="submit" class="button button-small">🗑 لغو</button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        </div><!-- /.grb-admin-wrap -->
        <?php
    }

    public static function action_rubino_grant_sub(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_rubino_grant_sub','grb_rgs');

        $chat_id = sanitize_text_field( $_POST['chat_id'] ?? '' );
        $days    = max(1, (int)($_POST['days'] ?? 30));
        $source  = in_array($_POST['source'] ?? '', ['sub','invite']) ? $_POST['source'] : 'sub';

        if ( ! $chat_id ) {
            wp_redirect( admin_url('admin.php?page=grb-rubino-subs&err=' . urlencode('chat_id الزامی است')) );
            exit;
        }

        if ( class_exists('GRB_RubinoQuota') ) {
            GRB_RubinoQuota::grant_sub( $chat_id, $source, $days, 'admin_manual' );

            // پیام به کاربر
            if ( class_exists('GRB_API') ) {
                $price_label = $source === 'sub' ? 'هدیه مدیریت' : 'جایزه دعوت';
                GRB_API::send_message( $chat_id,
                    "🎉 اشتراک روبینو فعال شد!\n\n"
                  . "✅ {$days} روز دانلود نامحدود ({$price_label})"
                );
            }

            wp_redirect( admin_url('admin.php?page=grb-rubino-subs&msg=' . urlencode("اشتراک {$days} روزه برای {$chat_id} ثبت شد")) );
        } else {
            wp_redirect( admin_url('admin.php?page=grb-rubino-subs&err=' . urlencode('کلاس GRB_RubinoQuota پیدا نشد')) );
        }
        exit;
    }

    public static function action_rubino_revoke_sub(): void {
        if ( ! current_user_can('manage_options') ) wp_die('عدم دسترسی');
        check_admin_referer('grb_rubino_revoke_sub','grb_rrv');

        $sub_id = (int)($_POST['sub_id'] ?? 0);
        if ( ! $sub_id ) {
            wp_redirect( admin_url('admin.php?page=grb-rubino-subs&err=' . urlencode('ID نامعتبر')) );
            exit;
        }

        global $wpdb;
        // انقضا رو به الان تنظیم می‌کنیم (به‌جای حذف — برای حفظ تاریخچه)
        $wpdb->update(
            $wpdb->prefix . 'grb_rubino_subs',
            [ 'expires_at' => current_time('mysql') ],
            [ 'id' => $sub_id ],
            [ '%s' ],
            [ '%d' ]
        );

        wp_redirect( admin_url('admin.php?page=grb-rubino-subs&msg=' . urlencode('اشتراک لغو شد')) );
        exit;
    }

}
