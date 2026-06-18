<?php
/**
 * GRB_Services — فروش خدمات شبکه‌های اجتماعی (فالوور، لایک، ویو و ...)
 * تحویل خودکار از طریق API استاندارد پنل‌های SMM (Perfect Panel / استاندارد رایج).
 *
 * این ماژول کاملاً مستقل است: جداول، صفحات ادمین، هندلر پرداخت آنلاین و
 * کرون همگام‌سازی وضعیت سفارش‌ها را خودش ثبت می‌کند.
 *
 * جداول:
 *   {prefix}grb_services        ← کاتالوگ سرویس‌هایی که در ربات فروخته می‌شوند
 *   {prefix}grb_service_orders  ← سفارش‌های کاربران
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Services {

    /* ───────── کلیدهای تنظیمات ───────── */
    const OPT_ENABLED        = 'grb_smm_enabled';
    const OPT_API_URL        = 'grb_smm_api_url';     // پنل پیش‌فرض (backward compat)
    const OPT_API_KEY        = 'grb_smm_api_key';     // کلید پنل پیش‌فرض
    const OPT_PANELS         = 'grb_smm_panels';      // آرایه JSON پنل‌های چندگانه
    const OPT_MANUAL_ENABLED = 'grb_smm_manual_enabled';
    const OPT_CARD_NUMBER    = 'grb_smm_card_number';
    const OPT_CARD_HOLDER    = 'grb_smm_card_holder';
    const OPT_RATE_TOMAN     = 'grb_smm_rate_toman';  // تومان به‌ازای هر ۱ واحد ارز پنل
    const OPT_MARKUP         = 'grb_smm_markup';       // ضریب سود (مثلاً 1.3 = ۳۰٪)
    const OPT_INTRO          = 'grb_smm_intro';
    const OPT_DB_VER         = 'grb_smm_db_ver';

    const DB_VERSION = '3';

    /* وضعیت‌های نرمال‌شده‌ی سفارش */
    const STATUSES = ['pending','processing','in_progress','completed','partial','canceled','failed','refunded'];

    /* ───────────────────────── راه‌اندازی ───────────────────────── */

    public static function init(): void {
        self::maybe_install();

        // صفحات و اکشن‌های ادمین
        add_action( 'admin_menu', [ __CLASS__, 'admin_menu' ], 21 );
        add_action( 'admin_post_grb_smm_save',          [ __CLASS__, 'action_save_settings' ] );
        add_action( 'admin_post_grb_smm_panel_add',     [ __CLASS__, 'action_panel_add' ] );
        add_action( 'admin_post_grb_smm_panel_save',    [ __CLASS__, 'action_panel_save' ] );
        add_action( 'admin_post_grb_smm_panel_delete',  [ __CLASS__, 'action_panel_delete' ] );
        add_action( 'admin_post_grb_smm_panel_test',    [ __CLASS__, 'action_panel_test' ] );
        add_action( 'admin_post_grb_smm_panel_sync',    [ __CLASS__, 'action_panel_sync_services' ] );
        add_action( 'admin_post_grb_smm_test',          [ __CLASS__, 'action_test_connection' ] );
        add_action( 'admin_post_grb_smm_sync',          [ __CLASS__, 'action_sync_services' ] );
        add_action( 'admin_post_grb_smm_reprice',       [ __CLASS__, 'action_reprice' ] );
        add_action( 'admin_post_grb_smm_service_add',   [ __CLASS__, 'action_service_add' ] );
        add_action( 'admin_post_grb_smm_service_save',  [ __CLASS__, 'action_service_save' ] );
        add_action( 'admin_post_grb_smm_service_save_all', [ __CLASS__, 'action_service_save_all' ] );
        add_action( 'admin_post_grb_smm_service_del',   [ __CLASS__, 'action_service_delete' ] );
        add_action( 'admin_post_grb_smm_category_del',  [ __CLASS__, 'action_category_delete' ] );
        add_action( 'admin_post_grb_smm_order_confirm', [ __CLASS__, 'action_order_confirm' ] );
        add_action( 'admin_post_grb_smm_order_sync',    [ __CLASS__, 'action_order_sync' ] );
        add_action( 'admin_post_grb_smm_order_refund',  [ __CLASS__, 'action_order_refund' ] );

        // هندلر بازگشت پرداخت آنلاین
        add_action( 'template_redirect', [ __CLASS__, 'handle_payment_callback' ] );

        // کرون همگام‌سازی وضعیت سفارش‌ها (هر دقیقه — schedule قبلاً ثبت شده)
        add_action( 'grb_smm_sync_cron', [ __CLASS__, 'cron_sync_orders' ] );
        if ( self::is_enabled() && ! wp_next_scheduled('grb_smm_sync_cron') ) {
            wp_schedule_event( time() + 45, 'grb_every_minute', 'grb_smm_sync_cron' );
        }
    }

    public static function maybe_install(): void {
        if ( get_option( self::OPT_DB_VER ) === self::DB_VERSION ) return;

        global $wpdb;
        $c = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_services (
            id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            panel_id         TINYINT UNSIGNED NOT NULL DEFAULT 0,
            panel_service_id VARCHAR(40)    NOT NULL DEFAULT '',
            category         VARCHAR(120)   NOT NULL DEFAULT '',
            name             VARCHAR(255)   NOT NULL DEFAULT '',
            description      TEXT,
            panel_rate       DECIMAL(14,4)  NOT NULL DEFAULT 0,
            sell_rate        BIGINT UNSIGNED NOT NULL DEFAULT 0,
            min_qty          INT UNSIGNED   NOT NULL DEFAULT 1,
            max_qty          INT UNSIGNED   NOT NULL DEFAULT 100000,
            enabled          TINYINT(1)     NOT NULL DEFAULT 0,
            sort_order       INT            NOT NULL DEFAULT 0,
            updated_at       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_panel (panel_service_id),
            KEY idx_enabled (enabled),
            KEY idx_cat (category)
        ) $c;");

        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_service_orders (
            id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id          VARCHAR(64)    NOT NULL,
            user_name        VARCHAR(100)   DEFAULT '',
            service_id       BIGINT UNSIGNED NOT NULL DEFAULT 0,
            panel_service_id VARCHAR(40)    NOT NULL DEFAULT '',
            service_name     VARCHAR(255)   DEFAULT '',
            link             TEXT,
            quantity         INT UNSIGNED   NOT NULL DEFAULT 0,
            amount           BIGINT UNSIGNED NOT NULL DEFAULT 0,
            payment_method   VARCHAR(20)    NOT NULL DEFAULT '',
            payment_status   VARCHAR(20)    NOT NULL DEFAULT 'pending',
            wallet_tx_id     BIGINT UNSIGNED DEFAULT NULL,
            authority        VARCHAR(100)   DEFAULT NULL,
            ref_id           VARCHAR(100)   DEFAULT NULL,
            panel_order_id   VARCHAR(40)    DEFAULT NULL,
            start_count      BIGINT         DEFAULT NULL,
            remains          BIGINT         DEFAULT NULL,
            panel_charge     DECIMAL(14,4)  DEFAULT NULL,
            status           VARCHAR(20)    NOT NULL DEFAULT 'pending',
            last_synced_at   DATETIME       DEFAULT NULL,
            admin_note       TEXT,
            created_at       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_chat (chat_id),
            KEY idx_status (status),
            KEY idx_pay (payment_status),
            KEY idx_authority (authority),
            KEY idx_panel_order (panel_order_id)
        ) $c;");

        // تضمین وجود ستون‌های جدید روی نصب‌های قدیمی (در صورت عدم افزودن توسط dbDelta)
        self::ensure_column( $wpdb->prefix.'grb_service_orders', 'panel_charge', "panel_charge DECIMAL(14,4) DEFAULT NULL" );
        self::ensure_column( $wpdb->prefix.'grb_services',       'panel_id',     "panel_id TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER id" );
        self::ensure_column( $wpdb->prefix.'grb_service_orders', 'panel_id',     "panel_id TINYINT UNSIGNED NOT NULL DEFAULT 0" );

        // مهاجرت: اگه پنل‌های قدیمی (single) وجود دارن، به پنل 0 نسبت بده
        $old_url = get_option( self::OPT_API_URL, '' );
        $old_key = get_option( self::OPT_API_KEY, '' );
        if ( $old_url && $old_key && ! get_option( self::OPT_PANELS ) ) {
            $panels = [[
                'id'      => 0,
                'name'    => 'پنل پیش‌فرض',
                'url'     => $old_url,
                'key'     => $old_key,
                'enabled' => true,
            ]];
            update_option( self::OPT_PANELS, wp_json_encode($panels) );
        }

        update_option( self::OPT_DB_VER, self::DB_VERSION );
    }

    private static function ensure_column( string $table, string $col, string $ddl ): void {
        global $wpdb;
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND COLUMN_NAME=%s",
            $table, $col
        ));
        if ( ! $exists ) {
            $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN {$ddl}" );
        }
    }

    /* ───────────────────────── تنظیمات ───────────────────────── */

    public static function is_enabled(): bool {
        return (int) get_option( self::OPT_ENABLED, 0 ) === 1
            && self::get_api_url() && self::get_api_key();
    }
    public static function is_manual_enabled(): bool {
        return (int) get_option( self::OPT_MANUAL_ENABLED, 0 ) === 1;
    }
    public static function get_api_url(): string  { return trim( (string) get_option( self::OPT_API_URL, '' ) ); }
    public static function get_api_key(): string  { return trim( (string) get_option( self::OPT_API_KEY, '' ) ); }

    /** لیست همه پنل‌ها */
    public static function get_panels(): array {
        $json = get_option( self::OPT_PANELS, '' );
        if ( ! $json ) {
            // backward compat: اگه پنل‌های جدید نداریم، از تنظیمات قدیمی بساز
            $url = self::get_api_url();
            $key = self::get_api_key();
            if ( $url && $key ) {
                return [[ 'id'=>0, 'name'=>'پنل پیش‌فرض', 'url'=>$url, 'key'=>$key, 'enabled'=>true ]];
            }
            return [];
        }
        $panels = json_decode( $json, true );
        return is_array($panels) ? $panels : [];
    }

    /** یک پنل مشخص با id */
    public static function get_panel( int $panel_id ): ?array {
        foreach ( self::get_panels() as $p ) {
            if ( (int)($p['id'] ?? -1) === $panel_id ) return $p;
        }
        return null;
    }

    /** ذخیره لیست پنل‌ها */
    public static function save_panels( array $panels ): void {
        update_option( self::OPT_PANELS, wp_json_encode( array_values($panels) ) );
        // backward compat: اولین پنل فعال رو به opt های قدیمی هم بنویس
        foreach ( $panels as $p ) {
            if ( ! empty($p['enabled']) ) {
                update_option( self::OPT_API_URL, $p['url'] ?? '' );
                update_option( self::OPT_API_KEY, $p['key'] ?? '' );
                break;
            }
        }
    }

    /** تعداد پنل‌های فعال */
    public static function get_enabled_panels(): array {
        return array_values( array_filter( self::get_panels(), fn($p) => ! empty($p['enabled']) ) );
    }
    public static function get_card_number(): string { return (string) get_option( self::OPT_CARD_NUMBER, '' ); }
    public static function get_card_holder(): string { return (string) get_option( self::OPT_CARD_HOLDER, '' ); }
    public static function get_rate_toman(): float { return (float) get_option( self::OPT_RATE_TOMAN, 1 ); }
    public static function get_markup(): float {
        $m = (float) get_option( self::OPT_MARKUP, 1 );
        return $m > 0 ? $m : 1;
    }
    public static function get_intro(): string {
        $default = "🚀 *خدمات شبکه‌های اجتماعی*\n\n"
                 . "افزایش فالوور، لایک، بازدید و سایر خدمات شبکه‌های اجتماعی با تحویل خودکار و سریع.\n\n"
                 . "✅ تحویل آنی و خودکار\n"
                 . "✅ بدون نیاز به رمز عبور\n"
                 . "✅ پشتیبانی کامل\n\n"
                 . "یک دسته را انتخاب کنید 👇";
        $saved = get_option( self::OPT_INTRO, '' );
        return $saved ?: $default;
    }

    /* ───────────────────────── کلاینت API پنل SMM ───────────────────────── */
    /* استاندارد رایج: POST فرم‌انکد با key/action و خروجی JSON */

    /** api_call با پنل مشخص (یا پنل پیش‌فرض اگه panel_id=-1) */
    private static function api_call_panel( int $panel_id, array $params ): array {
        $panel = self::get_panel( $panel_id );
        if ( ! $panel ) {
            return ['ok'=>false, 'error'=>"پنل #{$panel_id} یافت نشد", 'data'=>null];
        }
        $url = trim($panel['url'] ?? '');
        $key = trim($panel['key'] ?? '');
        if ( ! $url || ! $key ) {
            return ['ok'=>false, 'error'=>'آدرس یا کلید API پنل تنظیم نشده', 'data'=>null];
        }
        $body = array_merge( ['key'=>$key], $params );

        $res = wp_remote_post( $url, [
            'timeout'   => 30,
            'sslverify' => true,
            'headers'   => [ 'Accept' => 'application/json' ],
            'body'      => $body,
        ]);

        if ( is_wp_error($res) ) {
            return ['ok'=>false, 'error'=>$res->get_error_message(), 'data'=>null];
        }
        $code = wp_remote_retrieve_response_code($res);
        $raw  = wp_remote_retrieve_body($res);
        $data = json_decode( $raw, true );

        if ( $code !== 200 ) {
            return ['ok'=>false, 'error'=>"HTTP {$code}", 'data'=>$data, 'raw'=>$raw];
        }
        if ( is_array($data) && isset($data['error']) ) {
            return ['ok'=>false, 'error'=>(string)$data['error'], 'data'=>$data];
        }
        return ['ok'=>true, 'error'=>'', 'data'=>$data, 'raw'=>$raw];
    }

    /** backward compat — از پنل پیش‌فرض (id=0) استفاده می‌کنه */
    private static function api_call( array $params ): array {
        $url = self::get_api_url();
        $key = self::get_api_key();
        if ( ! $url || ! $key ) {
            return ['ok'=>false, 'error'=>'آدرس یا کلید API پنل تنظیم نشده', 'data'=>null];
        }
        $body = array_merge( ['key'=>$key], $params );

        $res = wp_remote_post( $url, [
            'timeout'   => 30,
            'sslverify' => true,
            'headers'   => [ 'Accept' => 'application/json' ],
            'body'      => $body,   // وردپرس به‌صورت x-www-form-urlencoded می‌فرستد
        ]);

        if ( is_wp_error($res) ) {
            return ['ok'=>false, 'error'=>$res->get_error_message(), 'data'=>null];
        }
        $code = wp_remote_retrieve_response_code($res);
        $raw  = wp_remote_retrieve_body($res);
        $data = json_decode( $raw, true );

        if ( $code !== 200 ) {
            return ['ok'=>false, 'error'=>"HTTP {$code}", 'data'=>$data, 'raw'=>$raw];
        }
        if ( is_array($data) && isset($data['error']) ) {
            return ['ok'=>false, 'error'=>(string)$data['error'], 'data'=>$data];
        }
        return ['ok'=>true, 'error'=>'', 'data'=>$data, 'raw'=>$raw];
    }

    /** موجودی حساب پنل */
    public static function api_balance( int $panel_id = -1 ): array {
        if ( $panel_id >= 0 ) return self::api_call_panel( $panel_id, ['action'=>'balance'] );
        return self::api_call( ['action'=>'balance'] );
    }

    /**
     * موجودی پنل را به تومان و قالب‌بندی‌شده برمی‌گرداند.
     * (مقدار خام پنل × ضریب تبدیل؛ صفرهای اعشاری حذف و جداکننده‌ی هزارگان اضافه می‌شود)
     */
    public static function format_balance_toman( $raw_balance ): string {
        $conv = self::get_rate_toman();
        if ( $conv <= 0 ) $conv = 1;
        $toman = (float) $raw_balance * $conv;
        return number_format( (int) round($toman) ) . ' تومان';
    }

    /** لیست همه سرویس‌های پنل */
    public static function api_services( int $panel_id = -1 ): array {
        $r = $panel_id >= 0
            ? self::api_call_panel( $panel_id, ['action'=>'services'] )
            : self::api_call( ['action'=>'services'] );
        if ( empty($r['ok']) || ! is_array($r['data']) ) return $r;
        return ['ok'=>true, 'error'=>'', 'data'=>$r['data']];
    }

    /** ثبت سفارش روی پنل → برمی‌گرداند ['ok','order'=>id] */
    public static function api_add_order( string $service, string $link, int $quantity, array $extra = [] ): array {
        $params = [
            'action'   => 'add',
            'service'  => $service,
            'link'     => $link,
            'quantity' => $quantity,
        ];
        if ( ! empty($extra['comments']) ) $params['comments'] = $extra['comments'];
        if ( ! empty($extra['runs']) )     $params['runs']     = (int)$extra['runs'];
        if ( ! empty($extra['interval']) ) $params['interval'] = (int)$extra['interval'];

        $r = self::api_call( $params );
        if ( empty($r['ok']) ) return $r;
        $order = $r['data']['order'] ?? null;
        if ( ! $order ) return ['ok'=>false, 'error'=>'پنل شناسه سفارش برنگرداند', 'data'=>$r['data']];
        return ['ok'=>true, 'error'=>'', 'order'=>(string)$order, 'data'=>$r['data']];
    }

    /** وضعیت یک سفارش پنل */
    public static function api_status( string $order ): array {
        return self::api_call( ['action'=>'status', 'order'=>$order] );
    }

    /** وضعیت چند سفارش (آرایه‌ای از panel_order_id) */
    public static function api_multi_status( array $orders ): array {
        if ( ! $orders ) return ['ok'=>true, 'data'=>[]];
        return self::api_call( ['action'=>'status', 'orders'=>implode(',', $orders)] );
    }

    /** نرمال‌سازی وضعیت پنل به وضعیت داخلی */
    public static function normalize_status( string $panel_status ): string {
        $s = strtolower( trim($panel_status) );
        $map = [
            'pending'      => 'pending',
            'in progress'  => 'in_progress',
            'processing'   => 'processing',
            'completed'    => 'completed',
            'partial'      => 'partial',
            'canceled'     => 'canceled',
            'cancelled'    => 'canceled',
            'refunded'     => 'refunded',
            'error'        => 'failed',
            'fail'         => 'failed',
        ];
        return $map[$s] ?? 'processing';
    }

    /* ───────────────────────── محاسبه قیمت ───────────────────────── */

    /**
     * ضریب نهایی قیمت‌گذاری:
     *   قیمت فروش هر ۱۰۰۰ (تومان) = نرخ پنل × (ضریب تبدیل × ضریب سود)
     * مثال‌ها:
     *   - پنل تومانی، بدون سود:      تبدیل=1،   سود=1   → ضریب=1
     *   - پنل ریالی:                تبدیل=0.1، سود=1.2 → ضریب=0.12
     *   - پنل دلاری (دلار ۷۰هزار):  تبدیل=70000،سود=1.2 → ضریب=84000
     */
    public static function price_factor(): float {
        $conv   = self::get_rate_toman();   // ضریب تبدیل نرخ پنل به تومان
        $markup = self::get_markup();       // ضریب سود
        return $conv * $markup;
    }

    /** قیمت فروش پیشنهادی هر ۱۰۰۰ تا بر اساس نرخ پنل و ضریب */
    public static function suggest_sell_rate( float $panel_rate ): int {
        $factor = self::price_factor();
        if ( $factor <= 0 ) return 0; // ضریب تنظیم نشده → ادمین دستی قیمت بگذارد
        $val = $panel_rate * $factor;
        if ( $val <= 0 ) return 0;
        return (int) ( ceil( $val / 100 ) * 100 ); // رُند به ۱۰۰ تومان بالا
    }

    /** مبلغ قابل پرداخت کاربر برای تعداد مشخص */
    public static function calc_price( object $service, int $quantity ): int {
        $rate = (int) $service->sell_rate; // تومان به‌ازای هر ۱۰۰۰
        $price = (int) ceil( $quantity / 1000 * $rate );
        return (int) ( ceil( $price / 100 ) * 100 );
    }

    /** بازقیمت‌گذاری دسته‌جمعی بر اساس ضریب فعلی */
    public static function reprice_all( bool $only_zero = false ): int {
        global $wpdb;
        $table = $wpdb->prefix . 'grb_services';
        $rows = $wpdb->get_results( "SELECT id, panel_rate, sell_rate FROM {$table}" );
        $n = 0;
        foreach ( (array)$rows as $r ) {
            if ( $only_zero && (int)$r->sell_rate > 0 ) continue;
            if ( (float)$r->panel_rate <= 0 ) continue; // سرویس دستی بدون نرخ پنل
            $new = self::suggest_sell_rate( (float)$r->panel_rate );
            if ( $new > 0 ) { $wpdb->update( $table, ['sell_rate'=>$new], ['id'=>$r->id] ); $n++; }
        }
        return $n;
    }

    /* ───────────────────────── CRUD کاتالوگ ───────────────────────── */

    public static function get_service( int $id ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_services WHERE id=%d LIMIT 1", $id
        ));
    }

    public static function get_enabled_categories(): array {
        global $wpdb;
        return $wpdb->get_col(
            "SELECT DISTINCT category FROM {$wpdb->prefix}grb_services
             WHERE enabled=1 AND sell_rate>0 AND category<>''
             ORDER BY sort_order ASC, category ASC"
        ) ?: [];
    }

    /**
     * دسته‌بندی‌ها رو بر اساس پلتفرم فیلتر می‌کنه
     * platform='rubika'  → فقط دسته‌هایی که نامشان شامل روبیکا/rubika است
     * platform='other'   → دسته‌هایی که نامشان شامل روبیکا/rubika نیست
     */
    public static function get_categories_by_platform( string $platform ): array {
        $all = self::get_enabled_categories();
        return array_values( array_filter( $all, function( $cat ) use ( $platform ) {
            $is_rubika = (
                mb_stripos( $cat, 'روبیکا' ) !== false ||
                mb_stripos( $cat, 'rubika' ) !== false
            );
            return $platform === 'rubika' ? $is_rubika : ! $is_rubika;
        }));
    }

    /** نمایش intro فیلترشده بر اساس پلتفرم */
    public static function show_intro_platform( string $chat_id, string $platform ): void {
        if ( ! self::is_enabled() ) {
            GRB_API::send_message( $chat_id, "⏳ این سرویس در حال حاضر غیرفعال است.", self::back_to_menu_inline(), null );
            return;
        }
        $cats = self::get_categories_by_platform( $platform );
        if ( ! $cats ) {
            GRB_API::send_message( $chat_id, "⏳ در حال حاضر سرویسی موجود نیست.", self::back_to_menu_inline(), null );
            return;
        }

        $map  = [];
        $rows = [];
        foreach ( $cats as $i => $cat ) {
            $map[$i] = $cat;
            $rows[]  = [ GRB_API::inline_button( 'svc_cat:'.$i, $cat ) ];
        }
        $rows[] = [ GRB_API::inline_button('back:menu', '↩️ منوی اصلی') ];

        $user = GRB_Database::get_user( $chat_id );
        $sd   = $user ? GRB_Database::get_state_data( $user ) : [];
        if ( ! is_array($sd) ) $sd = [];
        $sd['svc_cat_map'] = $map;
        GRB_Database::set_state( $chat_id, 'idle', $sd );

        $title = $platform === 'rubika' ? '📱 خدمات روبیکا' : '🌐 خدمات شبکه‌های اجتماعی';
        GRB_API::send_message( $chat_id, $title . "\n\nدسته مورد نظر را انتخاب کنید:", GRB_API::inline_keypad($rows), null );
    }

    public static function get_services_in_category( string $category ): array {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_services
             WHERE enabled=1 AND sell_rate>0 AND category=%s
             ORDER BY sort_order ASC, id ASC", $category
        )) ?: [];
    }

    public static function list_services( int $limit = 1000 ): array {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_services
             ORDER BY enabled DESC, category ASC, sort_order ASC, id ASC LIMIT %d", $limit
        )) ?: [];
    }

    /** لیست سرویس‌ها با فیلترِ پنل (API) و دسته. panel_id=-999 یعنی همه. */
    public static function list_services_filtered( int $panel_id = -999, string $category = '', int $limit = 5000 ): array {
        global $wpdb;
        $t = $wpdb->prefix.'grb_services';
        $where = []; $args = [];
        if ( $panel_id !== -999 ) { $where[] = 'panel_id=%d'; $args[] = $panel_id; }
        if ( $category !== '' )   { $where[] = 'category=%s'; $args[] = $category; }
        $wsql = $where ? ( 'WHERE '.implode(' AND ', $where) ) : '';
        $args[] = $limit;
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$t} {$wsql} ORDER BY enabled DESC, category ASC, sort_order ASC, id ASC LIMIT %d",
            $args
        )) ?: [];
    }

    /** دسته‌های موجود (اختیاری محدود به یک پنل). panel_id=-999 یعنی همه. */
    public static function list_categories( int $panel_id = -999 ): array {
        global $wpdb;
        $t = $wpdb->prefix.'grb_services';
        if ( $panel_id !== -999 ) {
            return $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT category FROM {$t} WHERE panel_id=%d AND category<>'' ORDER BY category ASC", $panel_id
            )) ?: [];
        }
        return $wpdb->get_col(
            "SELECT DISTINCT category FROM {$t} WHERE category<>'' ORDER BY category ASC"
        ) ?: [];
    }

    /**
     * همگام‌سازی کاتالوگ از پنل.
     * سرویس‌های جدید با enabled=0 اضافه می‌شوند (ادمین باید فعالشان کند)؛
     * نرخ پنل سرویس‌های موجود به‌روزرسانی می‌شود.
     */
    public static function sync_from_panel(): array {
        $r = self::api_services();
        if ( empty($r['ok']) ) return ['ok'=>false, 'error'=>$r['error'] ?? 'خطای ناشناخته'];

        global $wpdb;
        $table = $wpdb->prefix . 'grb_services';
        $added = 0; $updated = 0;

        foreach ( (array) $r['data'] as $svc ) {
            $pid  = (string) ( $svc['service'] ?? '' );
            if ( $pid === '' ) continue;
            $name = (string) ( $svc['name'] ?? '' );
            $cat  = (string) ( $svc['category'] ?? 'عمومی' );
            $rate = (float)  ( $svc['rate'] ?? 0 );
            $min  = (int)    ( $svc['min'] ?? 1 );
            $max  = (int)    ( $svc['max'] ?? 100000 );
            // توضیحات سرویس از پنل (کلیدهای رایج)
            $desc = (string) ( $svc['desc'] ?? $svc['description'] ?? '' );
            $desc = trim( wp_strip_all_tags( $desc ) );

            $exists = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, sell_rate, description FROM {$table} WHERE panel_service_id=%s LIMIT 1", $pid
            ));

            if ( $exists ) {
                $update = [
                    'name'       => $name,
                    'panel_rate' => $rate,
                    'min_qty'    => max(1, $min),
                    'max_qty'    => max($min, $max),
                ];
                // اگر ادمین قیمت دستی نگذاشته، پیشنهاد بده
                if ( (int)$exists->sell_rate === 0 ) {
                    $update['sell_rate'] = self::suggest_sell_rate( $rate );
                }
                // توضیحات را فقط اگر ادمین چیزی ننوشته به‌روزرسانی کن (ویرایش دستی حفظ شود)
                if ( $desc !== '' && trim((string)$exists->description) === '' ) {
                    $update['description'] = $desc;
                }
                $wpdb->update( $table, $update, ['id'=>$exists->id] );
                $updated++;
            } else {
                $wpdb->insert( $table, [
                                'panel_id'         => $panel_id,
            'panel_service_id' => $pid,         'category'         => $cat,
                    'name'             => $name,
                    'description'      => $desc,
                    'panel_rate'       => $rate,
                    'sell_rate'        => self::suggest_sell_rate( $rate ),
                    'min_qty'          => max(1, $min),
                    'max_qty'          => max($min, $max),
                    'enabled'          => 0,
                ]);
                $added++;
            }
        }
        return ['ok'=>true, 'added'=>$added, 'updated'=>$updated, 'total'=>count((array)$r['data'])];
    }

    /* ───────────────────────── CRUD سفارش ───────────────────────── */

    public static function create_order( string $chat_id, array $data ): int {
        global $wpdb;
        $wpdb->insert( $wpdb->prefix . 'grb_service_orders', [
            'chat_id'          => $chat_id,
            'user_name'        => (string) ($data['user_name'] ?? ''),
            'service_id'       => (int)    ($data['service_id'] ?? 0),
            'panel_service_id' => (string) ($data['panel_service_id'] ?? ''),
            'service_name'     => (string) ($data['service_name'] ?? ''),
            'link'             => (string) ($data['link'] ?? ''),
            'quantity'         => (int)    ($data['quantity'] ?? 0),
            'amount'           => (int)    ($data['amount'] ?? 0),
            'payment_method'   => (string) ($data['payment_method'] ?? ''),
            'payment_status'   => 'pending',
            'status'           => 'pending',
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function get_order( int $id ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_service_orders WHERE id=%d LIMIT 1", $id
        ));
    }

    public static function get_order_by_authority( string $authority ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_service_orders WHERE authority=%s LIMIT 1", $authority
        ));
    }

    public static function update_order( int $id, array $data ): bool {
        global $wpdb;
        return false !== $wpdb->update( $wpdb->prefix . 'grb_service_orders', $data, ['id'=>$id] );
    }

    public static function set_order_paid( int $id, string $method, array $extra = [] ): void {
        global $wpdb;
        $update = [ 'payment_status' => 'paid', 'payment_method' => $method ];
        if ( isset($extra['wallet_tx_id']) ) $update['wallet_tx_id'] = (int) $extra['wallet_tx_id'];
        if ( isset($extra['ref_id']) )       $update['ref_id']       = (string) $extra['ref_id'];
        if ( isset($extra['authority']) )    $update['authority']    = (string) $extra['authority'];
        $wpdb->update( $wpdb->prefix . 'grb_service_orders', $update, ['id'=>$id] );
    }

    public static function list_orders( string $filter = 'all', int $limit = 100 ): array {
        global $wpdb;
        $where = ''; $args = [];
        if ( $filter === 'awaiting_manual' ) {
            $where = " WHERE payment_method='manual' AND payment_status='pending'";
        } elseif ( in_array($filter, self::STATUSES, true) ) {
            $where = " WHERE status=%s"; $args[] = $filter;
        }
        $args[] = $limit;
        $sql = "SELECT * FROM {$wpdb->prefix}grb_service_orders{$where} ORDER BY id DESC LIMIT %d";
        return $wpdb->get_results( $wpdb->prepare( $sql, ...$args ) ) ?: [];
    }

    public static function count_by_status(): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT status, COUNT(*) c FROM {$wpdb->prefix}grb_service_orders GROUP BY status"
        );
        $out = array_fill_keys(self::STATUSES, 0); $out['all'] = 0;
        foreach ( $rows as $r ) { $out[$r->status] = (int)$r->c; $out['all'] += (int)$r->c; }
        return $out;
    }

    /* ───────────── ارسال به پنل + بازپرداخت ───────────── */

    /**
     * سفارش پرداخت‌شده را به پنل می‌فرستد.
     * در صورت شکست، مبلغ به کیف پول کاربر بازگردانده می‌شود.
     */
    public static function submit_to_panel( int $order_id ): array {
        $o = self::get_order( $order_id );
        if ( ! $o ) return ['ok'=>false, 'error'=>'سفارش یافت نشد'];
        if ( $o->panel_order_id ) return ['ok'=>true, 'order'=>$o->panel_order_id]; // قبلاً ارسال شده

        // پنل مرتبط با این سرویس
        $svc = self::get_service( (int)$o->service_id );
        $panel_id = $svc ? (int)($svc->panel_id ?? 0) : 0;
        $panel = self::get_panel( $panel_id );
        if ( ! $panel ) {
            self::update_order( $order_id, ['status'=>'failed','admin_note'=>"پنل #{$panel_id} یافت نشد"] );
            return ['ok'=>false,'error'=>"پنل #{$panel_id} یافت نشد"];
        }
        $res = self::api_call_panel( $panel_id, [
            'action'   => 'add',
            'service'  => $o->panel_service_id,
            'link'     => $o->link,
            'quantity' => (int)$o->quantity,
        ] );

        if ( empty($res['ok']) ) {
            self::update_order( $order_id, [
                'status'     => 'failed',
                'admin_note' => 'خطای پنل: ' . ($res['error'] ?? ''),
            ]);
            self::refund_order( $order_id, 'ارسال به پنل ناموفق بود' );
            return ['ok'=>false, 'error'=>$res['error'] ?? 'خطای پنل'];
        }

        self::update_order( $order_id, [
            'panel_order_id' => $res['order'],
            'status'         => 'processing',
            'last_synced_at' => current_time('mysql'),
        ]);
        return ['ok'=>true, 'order'=>$res['order']];
    }

    /** بازپرداخت به کیف پول (فقط یک‌بار) */
    public static function refund_order( int $order_id, string $reason = '' ): bool {
        $o = self::get_order( $order_id );
        if ( ! $o ) return false;
        if ( $o->status === 'refunded' ) return false;
        if ( $o->payment_status !== 'paid' ) return false;
        if ( (int)$o->amount <= 0 ) return false;

        GRB_Wallet::credit( $o->chat_id, (int)$o->amount, 'refund', [
            'note'     => 'بازپرداخت سفارش خدمات #' . $order_id . ($reason ? " — {$reason}" : ''),
            'order_id' => $order_id,
        ]);
        self::update_order( $order_id, [
            'status'         => 'refunded',
            'payment_status' => 'refunded',
            'admin_note'     => trim( ($o->admin_note ? $o->admin_note."\n" : '') . 'بازپرداخت شد: ' . $reason ),
        ]);

        $amt = number_format( (int)$o->amount );
        GRB_API::send_message( $o->chat_id,
            "💸 *بازپرداخت سفارش #{$order_id}*\n\n"
          . "متأسفانه سفارش شما تکمیل نشد و مبلغ *{$amt} تومان* به کیف پول شما بازگردانده شد."
          . ( $reason ? "\n\nدلیل: {$reason}" : '' )
        );
        return true;
    }

    /* ───────────── کرون: همگام‌سازی وضعیت ───────────── */

    public static function cron_sync_orders(): void {
        if ( ! self::is_enabled() ) return;
        global $wpdb;

        // سفارش‌های پرداخت‌شده‌ای که هنوز به پنل نرفته‌اند را ارسال کن
        $pending_submit = $wpdb->get_results(
            "SELECT id FROM {$wpdb->prefix}grb_service_orders
             WHERE payment_status='paid' AND (panel_order_id IS NULL OR panel_order_id='')
               AND status NOT IN ('refunded','failed')
             ORDER BY id ASC LIMIT 20"
        );
        foreach ( (array)$pending_submit as $row ) {
            self::submit_to_panel( (int)$row->id );
        }

        // سفارش‌های در جریان را برای وضعیت چک کن
        $active = $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}grb_service_orders
             WHERE panel_order_id IS NOT NULL AND panel_order_id<>''
               AND status IN ('processing','in_progress','pending','partial')
             ORDER BY id ASC LIMIT 30"
        );
        foreach ( (array)$active as $o ) {
            self::sync_one_order( (int)$o->id );
        }
    }

    public static function sync_one_order( int $order_id ): void {
        $o = self::get_order( $order_id );
        if ( ! $o || ! $o->panel_order_id ) return;

        $svc_panel_id = (int)( $o->panel_id ?? 0 );
        $r = self::api_call_panel( $svc_panel_id, ['action'=>'status','order'=>$o->panel_order_id] );
        if ( empty($r['ok']) || ! is_array($r['data']) ) return;

        $d = $r['data'];
        $new_status = self::normalize_status( (string)($d['status'] ?? '') );
        $remains    = isset($d['remains']) ? (int)$d['remains'] : null;
        $start      = isset($d['start_count']) ? (int)$d['start_count'] : null;
        $charge     = isset($d['charge']) ? (float)$d['charge'] : null;
        $old_status = $o->status;

        $update = [
            'status'         => $new_status,
            'last_synced_at' => current_time('mysql'),
        ];
        if ( $remains !== null ) $update['remains'] = $remains;
        if ( $start  !== null && $o->start_count === null ) $update['start_count'] = $start;
        if ( $charge !== null && $charge > 0 ) $update['panel_charge'] = $charge;
        self::update_order( $order_id, $update );

        if ( $new_status === $old_status ) return;

        // اطلاع‌رسانی به کاربر در تغییر وضعیت‌های مهم
        if ( $new_status === 'completed' ) {
            GRB_API::send_message( $o->chat_id,
                "✅ *سفارش #{$order_id} تکمیل شد*\n\n"
              . "🔸 {$o->service_name}\n"
              . "🔢 تعداد: " . number_format((int)$o->quantity) . "\n\n"
              . "از خرید شما سپاسگزاریم 🙏"
            );
        } elseif ( $new_status === 'partial' ) {
            // بازپرداخت بخش انجام‌نشده
            $done = max(0, (int)$o->quantity - (int)($remains ?? 0));
            GRB_API::send_message( $o->chat_id,
                "⚠️ *سفارش #{$order_id} به‌صورت ناقص تکمیل شد*\n\n"
              . "🔸 {$o->service_name}\n"
              . "🔢 انجام‌شده: " . number_format($done) . " از " . number_format((int)$o->quantity) . "\n\n"
              . "مبلغ بخش انجام‌نشده در صورت امکان توسط پشتیبانی بازگردانده می‌شود."
            );
        } elseif ( in_array($new_status, ['canceled','failed'], true) ) {
            self::refund_order( $order_id, 'سفارش در پنل لغو شد' );
        }
    }

    /* ───────────────────────── اطلاع‌رسانی به ادمین ───────────────────────── */

    public static function notify_admin_new_order( int $order_id ): void {
        $o = self::get_order( $order_id );
        if ( ! $o ) return;
        $admin_chat = get_option( 'grb_admin_chat_id', '' );
        if ( ! $admin_chat ) return;

        $method = ['wallet'=>'💎 کیف پول','online'=>'💳 آنلاین','manual'=>'💵 کارت‌به‌کارت'][$o->payment_method] ?? $o->payment_method;
        $pay    = $o->payment_status === 'paid' ? '✅ پرداخت‌شده' : '⏳ در انتظار پرداخت';

        $msg  = "🆕 *سفارش جدید خدمات #{$order_id}*\n\n";
        $msg .= "👤 {$o->user_name}\n";
        $msg .= "🔸 {$o->service_name}\n";
        $msg .= "🔢 تعداد: " . number_format((int)$o->quantity) . "\n";
        $msg .= "🔗 " . $o->link . "\n";
        $msg .= "💰 " . number_format((int)$o->amount) . " تومان — {$method}\n";
        $msg .= "وضعیت پرداخت: {$pay}";
        if ( class_exists('GRB_AnonChat') ) {
            $pb = GRB_AnonChat::admin_profile_block( (string) $o->chat_id );
            if ( $pb !== '' ) $msg .= "\n\n{$pb}";
        }
        GRB_API::send_message( $admin_chat, $msg );
    }

    /* ═══════════════════════════ جریان مکالمه در ربات ═══════════════════════════ */

    private static function back_to_menu_keypad(): array {
        return GRB_API::chat_keypad([ [ GRB_API::inline_button('back:menu', '↩️ منوی اصلی') ] ]);
    }

    private static function back_to_menu_inline(): array {
        return GRB_API::inline_keypad([ [ GRB_API::inline_button('back:menu', '↩️ منوی اصلی') ] ]);
    }

    private static function get_flow_data( string $chat_id ): array {
        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        return is_array( $sd['svc'] ?? null ) ? $sd['svc'] : [];
    }

    private static function set_flow_data( string $chat_id, array $svc, string $state ): void {
        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        if ( ! is_array($sd) ) $sd = [];
        $sd['svc'] = $svc;
        GRB_Database::set_state( $chat_id, $state, $sd );
    }

    /** صفحه‌ی ورود: لیست دسته‌ها */
    public static function show_intro( string $chat_id, string $message_id = '' ): void {
        if ( ! self::is_enabled() ) {
            GRB_API::send_message( $chat_id, "⏳ این سرویس در حال حاضر غیرفعال است.", self::back_to_menu_inline(), null );
            return;
        }
        $cats = self::get_enabled_categories();
        if ( ! $cats ) {
            GRB_API::send_message( $chat_id, "⏳ در حال حاضر سرویسی برای فروش موجود نیست.", self::back_to_menu_inline(), null );
            return;
        }

        $map = [];
        $rows = [];
        foreach ( $cats as $i => $cat ) {
            $map[$i] = $cat;
            $rows[] = [ GRB_API::inline_button( 'svc_cat:'.$i, $cat ) ];
        }
        $rows[] = [ GRB_API::inline_button('back:menu', '↩️ منوی اصلی') ];

        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        if ( ! is_array($sd) ) $sd = [];
        $sd['svc_cat_map'] = $map;
        GRB_Database::set_state( $chat_id, 'idle', $sd );

        // پیام قبلی رو حذف کن (اگه از دکمه شیشه‌ای اومده باشه)
        if ( $message_id !== '' ) {
            GRB_API::delete_message( $chat_id, $message_id );
        }

        GRB_API::send_message( $chat_id, self::get_intro(), GRB_API::inline_keypad($rows), null );
    }

    /** لیست سرویس‌های یک دسته */
    public static function show_category( string $chat_id, int $idx, string $message_id = '' ): void {
        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        $map = ( is_array($sd) && isset($sd['svc_cat_map']) && is_array($sd['svc_cat_map']) ) ? $sd['svc_cat_map'] : [];
        $cat = $map[$idx] ?? '';
        if ( $cat === '' ) { self::show_intro( $chat_id ); return; }

        $services = self::get_services_in_category( $cat );
        if ( ! $services ) { self::show_intro( $chat_id ); return; }

        $rows = [];
        foreach ( $services as $s ) {
            $price = number_format( (int)$s->sell_rate );
            $label = $s->name . " — {$price} تومان";
            if ( mb_strlen($label) > 60 ) $label = mb_substr($s->name, 0, 45) . "… {$price} تومان";
            $rows[] = [ GRB_API::inline_button( 'svc:'.(int)$s->id, $label ) ];
        }
        $rows[] = [ GRB_API::inline_button('m:services', '↩️ بازگشت به دسته‌ها') ];

        // پیام قبلی (لیست دسته‌ها) رو حذف کن
        if ( $message_id !== '' ) {
            GRB_API::delete_message( $chat_id, $message_id );
        }

        GRB_API::send_message( $chat_id, "📂 *{$cat}*\n\nیک سرویس را انتخاب کنید:", GRB_API::inline_keypad($rows), null );
    }

    /** جزئیات یک سرویس */
    public static function show_service( string $chat_id, int $service_id ): void {
        $s = self::get_service( $service_id );
        if ( ! $s || ! $s->enabled || (int)$s->sell_rate <= 0 ) { self::show_intro( $chat_id ); return; }

        // اطلاعات سرویس را ذخیره و مستقیم به مرحله‌ی دریافت تعداد برو
        self::set_flow_data( $chat_id, [
            'service_id'       => $service_id,
            'panel_service_id' => $s->panel_service_id,
            'service_name'     => $s->name,
        ], 'svc_qty' );

        $msg = '';
        if ( trim((string)$s->description) !== '' ) {
            $desc_raw   = trim((string)$s->description);
            $desc_lines = explode( "\n", $desc_raw );

            $quoted_lines = [];
            $link_lines   = [];
            $in_link_block = false;

            foreach ( $desc_lines as $line ) {
                $trimmed = trim($line);
                // خط «نمونه لینک» یا هر خطی که با http شروع می‌شه → خارج از نقل‌قول
                if ( $in_link_block || mb_strpos($trimmed, 'نمونه لینک') !== false ) {
                    $in_link_block = true;
                    $link_lines[]  = $line;
                } elseif ( preg_match('#^https?://#u', $trimmed) ) {
                    $in_link_block = true;
                    $link_lines[]  = $line;
                } else {
                    $quoted_lines[] = $line;
                }
            }

            // بخش توضیحات → نقل‌قول
            if ( $quoted_lines ) {
                $quoted = '';
                foreach ( $quoted_lines as $line ) {
                    $quoted .= '> ' . $line . "\n";
                }
                $msg .= rtrim($quoted) . "\n\n";
            }

            // بخش نمونه لینک → بدون نقل‌قول
            if ( $link_lines ) {
                $msg .= implode( "\n", $link_lines ) . "\n\n";
            }
        }
        $msg .= "💰 قیمت: **هزار** عدد = **" . number_format((int)$s->sell_rate) . "** تومان\n\n";
        $msg .= "🔢 تعداد را وارد کنید\n\n";
        $msg .= "حداقل: **" . number_format((int)$s->min_qty) . "**\n";
        $msg .= "حداکثر: **" . number_format((int)$s->max_qty) . "**\n\n";
        $msg .= "فقط عدد وارد کنید. مثال: 1000";

        GRB_API::send_message_formatted( $chat_id, $msg,
            GRB_API::inline_keypad([ [ GRB_API::inline_button('svc_cancel', '❌ انصراف') ] ]), null
        );
    }

    /** آغاز سفارش (سازگاری با دکمه‌ی قدیمی) — مستقیم به نمایش سرویس */
    public static function start_order( string $chat_id, int $service_id ): void {
        self::show_service( $chat_id, $service_id );
    }

    /** دریافت تعداد → سپس درخواست لینک */
    public static function handle_qty_input( string $chat_id, string $text, string $display_name = '' ): void {
        $data = self::get_flow_data( $chat_id );
        if ( empty($data['service_id']) ) { self::show_intro( $chat_id ); return; }

        $s = self::get_service( (int)$data['service_id'] );
        if ( ! $s ) { self::show_intro( $chat_id ); return; }

        $qty = (int) preg_replace( '/[^\d]/', '', self::fa_to_en($text) );
        if ( $qty < (int)$s->min_qty || $qty > (int)$s->max_qty ) {
            GRB_API::send_message( $chat_id,
                "❌ تعداد باید بین " . number_format((int)$s->min_qty) . " و " . number_format((int)$s->max_qty) . " باشد.\nدوباره وارد کنید."
            );
            return;
        }

        $price = self::calc_price( $s, $qty );
        $data['quantity']  = $qty;
        $data['amount']    = $price;
        if ( $display_name !== '' ) $data['user_name'] = $display_name;
        self::set_flow_data( $chat_id, $data, 'svc_link' );

        // فقط لینک(ها) را از توضیحات سرویس استخراج کن (نه کل متن)
        $example = self::extract_link_example( (string) $s->description );
        if ( $example === '' ) {
            $example = "• لینک پست\n• لینک پیج\n• @username";
        }

        $msg  = "✅ **تعداد انتخاب‌شده: " . number_format($qty) . "**\n";
        $msg .= "💰 **مبلغ قابل پرداخت: " . number_format($price) . " تومان**\n\n";
        $msg .= "🔗 لطفاً لینک یا آیدی هدف را ارسال کنید.\n\n";
        $msg .= "📌 نمونه:\n" . $example . "\n\n";
        $msg .= "> ⚠️ توجه: پیج یا پست موردنظر باید عمومی (Public) باشد، در غیر این صورت سفارش قابل انجام نخواهد بود.";
        GRB_API::send_message_formatted( $chat_id, $msg,
            GRB_API::inline_keypad([ [ GRB_API::inline_button('svc_cancel', '❌ انصراف') ] ]), null
        );
    }

    /** دریافت لینک → نمایش خلاصه و گزینه‌های پرداخت */
    public static function handle_link_input( string $chat_id, string $text, string $display_name = '' ): void {
        $link = trim( $text );
        if ( mb_strlen($link) < 3 ) {
            GRB_API::send_message( $chat_id, "❌ لینک/آیدی نامعتبر است. دوباره وارد کنید." );
            return;
        }
        $data = self::get_flow_data( $chat_id );
        if ( empty($data['service_id']) || empty($data['quantity']) ) { self::show_intro( $chat_id ); return; }

        $s = self::get_service( (int)$data['service_id'] );
        if ( ! $s ) { self::show_intro( $chat_id ); return; }

        $data['link'] = $link;
        if ( $display_name !== '' ) $data['user_name'] = $display_name;
        // اطمینان از به‌روز بودن مبلغ
        $price = (int) ( $data['amount'] ?? self::calc_price( $s, (int)$data['quantity'] ) );
        $data['amount'] = $price;
        self::set_flow_data( $chat_id, $data, 'svc_pay' );

        $wallet = GRB_Wallet::get_balance( $chat_id );
        $msg  = "📋 خلاصه سفارش\n\n";
        $msg .= "🔸 سرویس: **{$s->name}**\n";
        $msg .= "🔢 تعداد: **" . number_format((int)$data['quantity']) . "**\n";
        $msg .= "🔗 هدف:\n" . $link . "\n";
        $msg .= "─────────────────\n";
        $msg .= "💰 مبلغ: **" . number_format($price) . "** تومان\n";
        $msg .= "💎 موجودی کیف پول: **" . number_format($wallet) . "** تومان\n";
        $msg .= "─────────────────\n\n";
        $msg .= "روش پرداخت را انتخاب کنید:";

        $rows = [];
        if ( $wallet >= $price ) $rows[] = [ GRB_API::inline_button('svc_pw', '💎 پرداخت از کیف پول') ];
        if ( class_exists('GCS_Payment') ) $rows[] = [ GRB_API::inline_button('svc_po', '💳 پرداخت آنلاین') ];
        if ( self::is_manual_enabled() && self::get_card_number() ) $rows[] = [ GRB_API::inline_button('svc_pm', '💵 کارت‌به‌کارت') ];
        $rows[] = [ GRB_API::inline_button('svc_cancel', '❌ انصراف') ];

        GRB_API::send_message_formatted( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    private static function fa_to_en( string $s ): string {
        $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $en = ['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9'];
        return str_replace( $fa, $en, $s );
    }

    /** استخراج فقط لینک‌ها (یا آیدی @) از متن توضیحات سرویس */
    private static function extract_link_example( string $desc ): string {
        $desc = trim( $desc );
        if ( $desc === '' ) return '';

        $links = [];
        // آدرس‌های http/https
        if ( preg_match_all( '#https?://[^\s\)\]\,،]+#u', $desc, $m ) ) {
            foreach ( $m[0] as $u ) $links[] = rtrim( $u, '.،,؛;' );
        }
        // اگر لینکی نبود، آیدی‌های @ را امتحان کن
        if ( ! $links && preg_match_all( '/@[A-Za-z0-9_\.]{3,}/u', $desc, $m2 ) ) {
            $links = $m2[0];
        }
        // یکتا کردن با حفظ ترتیب
        $links = array_values( array_unique( $links ) );
        return implode( "\n", $links );
    }

    public static function cancel_flow( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'idle' );
        GRB_API::send_message( $chat_id, "✓ سفارش لغو شد.", null,
            class_exists('GRB_Bot') ? GRB_Bot::main_reply_keyboard_public($chat_id) : self::back_to_menu_keypad()
        );
    }

    private static function main_keypad( string $chat_id ): array {
        return class_exists('GRB_Bot') ? GRB_Bot::main_reply_keyboard_public($chat_id) : self::back_to_menu_keypad();
    }

    /** پرداخت از کیف پول */
    public static function pay_wallet( string $chat_id ): void {
        $data = self::get_flow_data( $chat_id );
        if ( empty($data['service_id']) || empty($data['quantity']) ) {
            GRB_API::send_message( $chat_id, "❌ اطلاعات یافت نشد. از ابتدا شروع کنید.", null, self::main_keypad($chat_id) );
            return;
        }
        $price = (int) $data['amount'];
        $debit = GRB_Wallet::debit( $chat_id, $price, 'purchase', [ 'note' => 'سفارش خدمات: ' . $data['service_name'] ] );
        if ( empty($debit['success']) ) {
            GRB_API::send_message( $chat_id, "❌ موجودی کیف پول کافی نیست.",
                GRB_API::inline_keypad([
                    [ GRB_API::inline_button('wallet:topup', '💳 شارژ کیف پول') ],
                    [ GRB_API::inline_button('m:services', '↩️ بازگشت') ],
                ]), null
            );
            return;
        }

        $order_id = self::create_order( $chat_id, array_merge($data, ['payment_method'=>'wallet']) );
        self::set_order_paid( $order_id, 'wallet', ['wallet_tx_id'=>$debit['tx_id']] );
        GRB_Database::set_state( $chat_id, 'idle' );

        // ارسال فوری به پنل
        $sub = self::submit_to_panel( $order_id );
        if ( ! empty($sub['ok']) ) {
            self::send_success( $chat_id, $order_id, $data, $price );
            self::notify_admin_new_order( $order_id );
        } else {
            GRB_API::send_message( $chat_id,
                "⚠️ ارسال سفارش به پنل با خطا مواجه شد و مبلغ به کیف پول شما بازگردانده شد.\nلطفاً بعداً تلاش کنید یا با پشتیبانی تماس بگیرید.",
                null, self::main_keypad($chat_id)
            );
        }
    }

    /** پرداخت آنلاین (زرین‌پال) */
    public static function pay_online( string $chat_id ): void {
        $data = self::get_flow_data( $chat_id );
        if ( empty($data['service_id']) || empty($data['quantity']) ) {
            GRB_API::send_message( $chat_id, "❌ اطلاعات یافت نشد. از ابتدا شروع کنید.", null, self::main_keypad($chat_id) );
            return;
        }
        if ( ! class_exists('GCS_Payment') ) {
            GRB_API::send_message( $chat_id, "❌ درگاه پرداخت در دسترس نیست.", null, self::main_keypad($chat_id) );
            return;
        }
        $price = (int) $data['amount'];
        $order_id = self::create_order( $chat_id, array_merge($data, ['payment_method'=>'online']) );

        $callback_url = add_query_arg([
            'grb_smm_cb' => '1',
            'rid'        => $order_id,
            'cid'        => rawurlencode($chat_id),
        ], home_url('/'));

        $result = GCS_Payment::request( $price, "خدمات SMM — #{$order_id}", '', '', $callback_url );
        if ( ! empty($result['error']) ) {
            GRB_API::send_message( $chat_id, "❌ خطا در ایجاد لینک پرداخت:\n{$result['error']}", null, self::main_keypad($chat_id) );
            return;
        }
        $authority = $result['authority'];
        self::update_order( $order_id, ['authority'=>$authority] );
        GRB_Database::set_state( $chat_id, 'idle' );

        $pay_url = GCS_Payment::gateway_url( $authority );
        $msg  = "✅ *لینک پرداخت آماده شد*\n\n";
        $msg .= "🔢 شماره سفارش: #{$order_id}\n";
        $msg .= "💰 مبلغ: *" . number_format($price) . " تومان*\n\n";
        $msg .= "برای پرداخت روی لینک زیر بزنید:\n\n{$pay_url}\n\n";
        $msg .= "⏱️ این لینک ۳۰ دقیقه اعتبار دارد.";
        GRB_API::send_message( $chat_id, $msg, null, self::main_keypad($chat_id) );
    }

    /** کارت‌به‌کارت — نیازمند تأیید دستی ادمین */
    public static function pay_manual( string $chat_id ): void {
        if ( ! self::is_manual_enabled() ) {
            GRB_API::send_message( $chat_id, "❌ پرداخت کارت‌به‌کارت فعال نیست.", null, self::main_keypad($chat_id) );
            return;
        }
        $data = self::get_flow_data( $chat_id );
        if ( empty($data['service_id']) || empty($data['quantity']) ) {
            GRB_API::send_message( $chat_id, "❌ اطلاعات یافت نشد. از ابتدا شروع کنید.", null, self::main_keypad($chat_id) );
            return;
        }
        $card = self::get_card_number(); $holder = self::get_card_holder();
        if ( ! $card ) {
            GRB_API::send_message( $chat_id, "❌ شماره کارت تنظیم نشده است.", null, self::main_keypad($chat_id) );
            return;
        }
        $price = (int) $data['amount'];
        $order_id = self::create_order( $chat_id, array_merge($data, ['payment_method'=>'manual']) );
        GRB_Database::set_state( $chat_id, 'idle' );

        $msg  = "💵 *پرداخت کارت‌به‌کارت*\n\n";
        $msg .= "🔢 شماره سفارش: #{$order_id}\n";
        $msg .= "💰 مبلغ: *" . number_format($price) . " تومان*\n\n";
        $msg .= "─────────────────\n💳 شماره کارت:\n{$card}\n";
        if ( $holder ) $msg .= "👤 صاحب کارت: {$holder}\n";
        $msg .= "─────────────────\n\n";
        $msg .= "پس از واریز، رسید را با ذکر شماره سفارش (#{$order_id}) به پشتیبانی ارسال کنید.\n";
        $msg .= "سفارش پس از تأیید پرداخت، به‌صورت خودکار به پنل ارسال می‌شود.";
        GRB_API::send_message( $chat_id, $msg, null, self::main_keypad($chat_id) );
        self::notify_admin_new_order( $order_id );
    }

    private static function send_success( string $chat_id, int $order_id, array $data, int $price ): void {
        $msg  = "✅ *سفارش شما ثبت شد*\n\n";
        $msg .= "🔢 شماره سفارش: *#{$order_id}*\n";
        $msg .= "🔸 {$data['service_name']}\n";
        $msg .= "🔢 تعداد: " . number_format((int)$data['quantity']) . "\n";
        $msg .= "💰 مبلغ: " . number_format($price) . " تومان\n\n";
        $msg .= "سفارش به پنل ارسال شد و وضعیت آن به‌صورت خودکار به‌روزرسانی می‌شود. ✨";
        GRB_API::send_message( $chat_id, $msg, null, self::main_keypad($chat_id) );
    }

    /* ═══════════════════════════ پیگیری سفارش (کاربر) ═══════════════════════════ */

    public static function status_fa( string $status ): string {
        $map = [
            'pending'=>'⏳ در انتظار', 'processing'=>'⚙️ در حال پردازش', 'in_progress'=>'🔄 در حال انجام',
            'completed'=>'✅ تکمیل‌شده', 'partial'=>'⚠️ ناقص', 'canceled'=>'❌ لغوشده',
            'failed'=>'❌ ناموفق', 'refunded'=>'💸 بازپرداخت‌شده',
        ];
        return $map[$status] ?? $status;
    }

    private static function format_order_detail( object $o ): string {
        $msg  = "📦 *سفارش #{$o->id}*\n\n";
        $msg .= "🔸 سرویس: {$o->service_name}\n";
        $msg .= "🔢 تعداد: " . number_format((int)$o->quantity) . "\n";
        $msg .= "🔗 هدف: " . $o->link . "\n";
        $msg .= "💰 مبلغ: " . number_format((int)$o->amount) . " تومان\n";
        $msg .= "📊 وضعیت: " . self::status_fa($o->status) . "\n";
        if ( $o->start_count !== null ) $msg .= "🔹 شمارش اولیه: " . number_format((int)$o->start_count) . "\n";
        if ( $o->remains !== null && in_array($o->status,['processing','in_progress','partial'],true) ) {
            $done = max(0, (int)$o->quantity - (int)$o->remains);
            $msg .= "🔹 انجام‌شده: " . number_format($done) . " از " . number_format((int)$o->quantity) . "\n";
        }
        $msg .= "🕐 تاریخ: " . get_date_from_gmt( $o->created_at, 'Y/m/d H:i' ) . "\n";
        return $msg;
    }

    /** لیست سفارش‌های کاربر */
    public static function show_my_orders( string $chat_id ): void {
        global $wpdb;
        $orders = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_service_orders WHERE chat_id=%s ORDER BY id DESC LIMIT 10", $chat_id
        ));
        if ( ! $orders ) {
            GRB_API::send_message( $chat_id, "📦 شما هنوز سفارشی ثبت نکرده‌اید.", self::back_to_menu_inline(), null );
            return;
        }
        $rows = [];
        foreach ( $orders as $o ) {
            $st = self::status_fa( $o->status );
            $name = mb_strlen($o->service_name) > 28 ? mb_substr($o->service_name,0,28).'…' : $o->service_name;
            $rows[] = [ GRB_API::inline_button( 'svc_track:'.(int)$o->id, "#{$o->id} • {$name} • {$st}" ) ];
        }
        $rows[] = [ GRB_API::inline_button('back:menu', '↩️ منوی اصلی') ];
        GRB_API::send_message( $chat_id, "📦 *سفارش‌های اخیر شما*\n\nبرای جزئیات و بروزرسانی وضعیت، روی هر سفارش بزنید:", GRB_API::inline_keypad($rows), null );
    }

    /** نمایش جزئیات + بروزرسانی زنده‌ی وضعیت یک سفارش کاربر */
    public static function track_order( string $chat_id, int $order_id ): void {
        $o = self::get_order( $order_id );
        if ( ! $o || (string)$o->chat_id !== (string)$chat_id ) {
            GRB_API::send_message( $chat_id, "❌ سفارش یافت نشد.", self::back_to_menu_inline(), null );
            return;
        }
        $active = $o->panel_order_id && in_array($o->status, ['processing','in_progress','pending','partial'], true);
        if ( $active && self::is_enabled() ) {
            self::sync_one_order( $order_id );
            $o = self::get_order( $order_id );
            $active = $o->panel_order_id && in_array($o->status, ['processing','in_progress','pending','partial'], true);
        }
        $rows = [];
        if ( $active ) $rows[] = [ GRB_API::inline_button('svc_track:'.$order_id, '🔄 بروزرسانی وضعیت') ];
        $rows[] = [ GRB_API::inline_button('m:myorders', '↩️ سفارش‌های من') ];
        GRB_API::send_message( $chat_id, self::format_order_detail($o), GRB_API::inline_keypad($rows), null );
    }

    /* ═══════════════════════════ گزارش فروش/سود (ادمین، داخل ربات) ═══════════════════════════ */

    /** هزینه‌ی واقعی پنل برای یک سفارش، به تومان */
    private static function order_cost_toman( object $o ): int {
        $conv = self::get_rate_toman();
        if ( $conv <= 0 ) $conv = 1;
        if ( isset($o->panel_charge) && (float)$o->panel_charge > 0 ) {
            return (int) round( (float)$o->panel_charge * $conv );
        }
        // برآورد از نرخ پنل سرویس
        $s = self::get_service( (int)$o->service_id );
        if ( $s && (float)$s->panel_rate > 0 ) {
            return (int) round( (float)$s->panel_rate * $conv * ((int)$o->quantity / 1000) );
        }
        return 0;
    }

    /** آمار فروش/سود از زمان مشخص تا حالا */
    private static function report_stats( string $since_mysql = '' ): array {
        global $wpdb;
        $where = "payment_status='paid' AND status<>'refunded'";
        $args = [];
        if ( $since_mysql !== '' ) { $where .= " AND created_at >= %s"; $args[] = $since_mysql; }
        $sql = "SELECT * FROM {$wpdb->prefix}grb_service_orders WHERE {$where}";
        $rows = $args ? $wpdb->get_results( $wpdb->prepare($sql, ...$args) ) : $wpdb->get_results( $sql );

        $count = 0; $sales = 0; $cost = 0;
        foreach ( (array)$rows as $o ) {
            $count++; $sales += (int)$o->amount; $cost += self::order_cost_toman($o);
        }
        return ['count'=>$count, 'sales'=>$sales, 'cost'=>$cost, 'profit'=>$sales-$cost];
    }

    private static function report_refunds( string $since_mysql = '' ): array {
        global $wpdb;
        $where = "status='refunded'";
        $args = [];
        if ( $since_mysql !== '' ) { $where .= " AND created_at >= %s"; $args[] = $since_mysql; }
        $sql = "SELECT COUNT(*) c, COALESCE(SUM(amount),0) s FROM {$wpdb->prefix}grb_service_orders WHERE {$where}";
        $row = $args ? $wpdb->get_row( $wpdb->prepare($sql, ...$args) ) : $wpdb->get_row( $sql );
        return ['count'=>(int)($row->c ?? 0), 'amount'=>(int)($row->s ?? 0)];
    }

    private static function report_block( string $title, array $st ): string {
        $margin = $st['sales'] > 0 ? round( $st['profit'] / $st['sales'] * 100 ) : 0;
        $b  = "*{$title}*\n";
        $b .= "🧾 سفارش: " . number_format($st['count']) . "\n";
        $b .= "💰 فروش: " . number_format($st['sales']) . " تومان\n";
        $b .= "🏷️ هزینه پنل: " . number_format($st['cost']) . " تومان\n";
        $b .= "📈 سود: " . number_format($st['profit']) . " تومان ({$margin}٪)\n";
        return $b;
    }

    public static function build_report_text(): string {
        $now = current_time('timestamp');
        $today = date('Y-m-d 00:00:00', $now);
        $d7    = date('Y-m-d H:i:s', $now - 7*86400);
        $d30   = date('Y-m-d H:i:s', $now - 30*86400);

        $msg  = "📊 *گزارش فروش خدمات SMM*\n";
        $msg .= "🗓 " . get_date_from_gmt( get_gmt_from_date(date('Y-m-d H:i:s',$now)), 'Y/m/d H:i' ) . "\n\n";
        $msg .= self::report_block('📅 امروز',       self::report_stats($today)) . "\n";
        $msg .= self::report_block('📆 ۷ روز اخیر',  self::report_stats($d7)) . "\n";
        $msg .= self::report_block('🗓 ۳۰ روز اخیر', self::report_stats($d30)) . "\n";
        $msg .= self::report_block('♾ کل دوران',     self::report_stats('')) . "\n";

        $ref = self::report_refunds('');
        $msg .= "💸 بازپرداخت‌ها (کل): " . number_format($ref['count']) . " سفارش — " . number_format($ref['amount']) . " تومان\n\n";

        // موجودی پنل
        if ( self::is_enabled() ) {
            $b = self::api_balance();
            if ( ! empty($b['ok']) ) {
                $msg .= "🏦 موجودی پنل: " . self::format_balance_toman( $b['data']['balance'] ?? 0 ) . "\n";
            }
        }
        $msg .= "\n_فروش = مبلغی که مشتری واقعاً پرداخت کرده (شامل قیمت‌های دستی شما). هزینه = هزینه‌ی واقعی پنل. سود = فروش − هزینه._";
        return $msg;
    }

    public static function show_admin_report( string $chat_id ): void {
        if ( ! ( class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) ) {
            return; // فقط ادمین
        }
        GRB_API::send_message( $chat_id, self::build_report_text(), self::back_to_menu_inline(), null );
    }

    /* ═══════════════════════════ صفحات ادمین ═══════════════════════════ */

    public static function admin_menu(): void {
        add_submenu_page(
            'grb-settings',
            'خدمات شبکه‌های اجتماعی',
            '🚀 خدمات SMM',
            'manage_options',
            'grb-services',
            [ __CLASS__, 'render_settings_page' ]
        );
        add_submenu_page(
            'grb-settings',
            'سفارش‌های خدمات',
            '📋 سفارش‌های SMM',
            'manage_options',
            'grb-service-orders',
            [ __CLASS__, 'render_orders_page' ]
        );
    }

    /* ───── صفحه تنظیمات + کاتالوگ ───── */
    public static function render_settings_page(): void {
        if ( ! current_user_can('manage_options') ) return;
        $services = self::list_services();
        $bal = null;
        if ( self::get_api_url() && self::get_api_key() && isset($_GET['balance']) ) {
            $b = self::api_balance();
            $bal = $b['ok'] ? self::format_balance_toman( $b['data']['balance'] ?? 0 ) : ('خطا: ' . $b['error']);
        }
        ?>
        <div class="grb-admin-wrap"><div class="grb-inner">

            <div class="grb-header">
                <div class="grb-header-icon">🚀</div>
                <div class="grb-header-title">
                    <h1>خدمات شبکه‌های اجتماعی</h1>
                    <span>مدیریت پنل‌ها، سرویس‌ها و تنظیمات SMM</span>
                </div>
            </div>

            <?php if ( isset($_GET['msg']) ): ?>
                <div class="notice notice-<?php echo esc_attr($_GET['type'] ?? 'success'); ?> is-dismissible"><p><?php echo esc_html( wp_unslash($_GET['msg']) ); ?></p></div>
            <?php endif; ?>
            <?php if ( isset($_GET['err']) ): ?>
                <div class="notice notice-error is-dismissible"><p><?php echo esc_html( wp_unslash($_GET['err']) ); ?></p></div>
            <?php endif; ?>

            <?php /* ── تب‌ها ── */ ?>
            <div class="grb-tabs" data-target="grb-smm-tabs">
                <button class="grb-tab-btn" data-tab="panels">🔌 پنل‌های API</button>
                <button class="grb-tab-btn" data-tab="settings">⚙️ تنظیمات</button>
                <button class="grb-tab-btn" data-tab="catalog">📦 کاتالوگ سرویس‌ها</button>
            </div>

            <div id="grb-smm-tabs">

            <?php /* ════════════ تب پنل‌ها ════════════ */ ?>
            <div class="grb-tab-pane" data-pane="panels">

                <?php $panels = self::get_panels(); ?>

                <?php /* کارت هر پنل */ ?>
                <?php foreach ( $panels as $panel ): ?>
                    <?php $pid = (int)($panel['id'] ?? 0); ?>
                    <div class="grb-panel" style="margin-bottom:16px">
                        <div class="grb-panel-header">
                            <div class="grb-panel-icon">🔗</div>
                            <h3><?php echo esc_html($panel['name'] ?? 'پنل بی‌نام'); ?></h3>
                            <?php if ( ! empty($panel['enabled']) ): ?>
                                <span class="grb-badge grb-badge-green" style="margin-right:auto">● فعال</span>
                            <?php else: ?>
                                <span class="grb-badge grb-badge-gray" style="margin-right:auto">غیرفعال</span>
                            <?php endif; ?>
                            <span class="grb-badge grb-badge-blue">ID: <?php echo $pid; ?></span>
                        </div>
                        <div class="grb-panel-body">
                            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                                <?php wp_nonce_field('grb_smm_panel_save'); ?>
                                <input type="hidden" name="action" value="grb_smm_panel_save">
                                <input type="hidden" name="panel_id" value="<?php echo $pid; ?>">
                                <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                                    <div class="grb-field">
                                        <label>نام پنل</label>
                                        <input type="text" name="panel_name" class="regular-text" value="<?php echo esc_attr($panel['name'] ?? ''); ?>">
                                    </div>
                                    <div class="grb-field">
                                        <label>آدرس API</label>
                                        <input type="url" name="panel_url" class="regular-text ltr" dir="ltr" value="<?php echo esc_attr($panel['url'] ?? ''); ?>" placeholder="https://panel.com/api/v2">
                                    </div>
                                    <div class="grb-field">
                                        <label>کلید API</label>
                                        <input type="text" name="panel_key" class="regular-text ltr" dir="ltr" value="<?php echo esc_attr($panel['key'] ?? ''); ?>">
                                    </div>
                                    <div class="grb-field">
                                        <label>ضریب تبدیل نرخ به تومان</label>
                                        <input type="number" step="0.0001" name="panel_rate" value="<?php echo esc_attr($panel['rate_toman'] ?? 1); ?>" placeholder="1">
                                        <p class="description">تومانی=1 | ریالی=0.1 | دلاری=نرخ دلار</p>
                                    </div>
                                    <div class="grb-field">
                                        <label>ضریب سود پیش‌فرض</label>
                                        <input type="number" step="0.01" name="panel_markup" value="<?php echo esc_attr($panel['markup'] ?? 1.2); ?>" placeholder="1.2">
                                        <p class="description">1.2 = ۲۰٪ سود</p>
                                    </div>
                                    <div class="grb-field">
                                        <label>یادداشت ادمین (اختیاری)</label>
                                        <input type="text" name="panel_note" class="regular-text" value="<?php echo esc_attr($panel['note'] ?? ''); ?>">
                                    </div>
                                </div>
                                <div class="grb-checkbox-row" style="margin-top:8px;margin-bottom:14px">
                                    <input type="checkbox" name="panel_enabled" value="1" <?php checked( ! empty($panel['enabled']), true ); ?> id="pen_<?php echo $pid; ?>">
                                    <label for="pen_<?php echo $pid; ?>">این پنل فعال باشد</label>
                                </div>
                                <div style="display:flex;gap:10px;flex-wrap:wrap">
                                    <button type="submit" class="grb-btn grb-btn-primary">💾 ذخیره</button>
                                </div>
                            </form>

                            <hr class="grb-divider">

                            <div style="display:flex;gap:10px;flex-wrap:wrap">
                                <?php /* تست اتصال */ ?>
                                <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                                    <?php wp_nonce_field('grb_smm_panel_test'); ?>
                                    <input type="hidden" name="action" value="grb_smm_panel_test">
                                    <input type="hidden" name="panel_id" value="<?php echo $pid; ?>">
                                    <button type="submit" class="grb-btn grb-btn-secondary">🔌 تست اتصال</button>
                                </form>
                                <?php /* همگام‌سازی سرویس‌ها */ ?>
                                <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                                    <?php wp_nonce_field('grb_smm_panel_sync'); ?>
                                    <input type="hidden" name="action" value="grb_smm_panel_sync">
                                    <input type="hidden" name="panel_id" value="<?php echo $pid; ?>">
                                    <button type="submit" class="grb-btn grb-btn-secondary">🔄 دریافت سرویس‌ها از این پنل</button>
                                </form>
                                <?php /* حذف */ ?>
                                <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                                    <?php wp_nonce_field('grb_smm_panel_delete'); ?>
                                    <input type="hidden" name="action" value="grb_smm_panel_delete">
                                    <input type="hidden" name="panel_id" value="<?php echo $pid; ?>">
                                    <button type="submit" class="grb-btn grb-btn-danger" data-confirm="پنل «<?php echo esc_attr($panel['name'] ?? ''); ?>» حذف شود؟">🗑 حذف پنل</button>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>

                <?php if ( empty($panels) ): ?>
                    <div class="grb-panel" style="margin-bottom:16px">
                        <div class="grb-panel-body" style="text-align:center;padding:40px">
                            <div style="font-size:40px;margin-bottom:12px">🔌</div>
                            <p style="color:var(--grb-text2)">هنوز هیچ پنلی تعریف نشده. اولین پنل را اضافه کنید.</p>
                        </div>
                    </div>
                <?php endif; ?>

                <?php /* ── افزودن پنل جدید ── */ ?>
                <div class="grb-section-title">افزودن پنل جدید</div>
                <div class="grb-panel">
                    <div class="grb-panel-header">
                        <div class="grb-panel-icon">➕</div>
                        <h3>اتصال به پنل SMM جدید</h3>
                    </div>
                    <div class="grb-panel-body">
                        <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                            <?php wp_nonce_field('grb_smm_panel_add'); ?>
                            <input type="hidden" name="action" value="grb_smm_panel_add">
                            <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px">
                                <div class="grb-field">
                                    <label>نام پنل</label>
                                    <input type="text" name="panel_name" class="regular-text" placeholder="مثلاً: SMMKings" required>
                                </div>
                                <div class="grb-field">
                                    <label>آدرس API</label>
                                    <input type="url" name="panel_url" class="regular-text ltr" dir="ltr" placeholder="https://panel.com/api/v2" required>
                                </div>
                                <div class="grb-field">
                                    <label>کلید API</label>
                                    <input type="text" name="panel_key" class="regular-text ltr" dir="ltr" placeholder="کلید API از پنل" required>
                                </div>
                            </div>
                            <button type="submit" class="grb-btn grb-btn-primary" style="margin-top:8px">➕ اضافه کردن پنل</button>
                        </form>
                        <p class="description" style="margin-top:12px">هر پنل SMM که از استاندارد JSON API (action=add/services/status/balance) پشتیبانی کند قابل اتصال است.</p>
                    </div>
                </div>

            </div><?php /* end panels tab */ ?>

            <?php /* ════════════ تب تنظیمات ════════════ */ ?>
            <div class="grb-tab-pane" data-pane="settings" style="display:none">
                <div class="grb-section-title">تنظیمات عمومی</div>
            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                <?php wp_nonce_field('grb_smm_save','grb_smm_n'); ?>
                <input type="hidden" name="action" value="grb_smm_save">
                <table class="form-table">
                    <tr><th>فعال‌سازی سرویس</th><td>
                        <label><input type="checkbox" name="enabled" value="1" <?php checked( get_option(self::OPT_ENABLED,0), 1 ); ?>> نمایش دکمه خدمات در ربات</label>
                    </td></tr>
                    <tr><th>آدرس API پنل</th><td>
                        <input type="url" name="api_url" class="regular-text" dir="ltr" placeholder="https://yourpanel.com/api/v2" value="<?php echo esc_attr( self::get_api_url() ); ?>">
                        <p class="description">آدرس کامل endpoint پنل (معمولاً به api/v2 یا api.php ختم می‌شود).</p>
                    </td></tr>
                    <tr><th>کلید API</th><td>
                        <input type="text" name="api_key" class="regular-text" dir="ltr" value="<?php echo esc_attr( self::get_api_key() ); ?>">
                    </td></tr>
                    <tr><th>ضریب تبدیل نرخ پنل</th><td>
                        <input type="number" step="0.0001" name="rate_toman" value="<?php echo esc_attr( self::get_rate_toman() ); ?>">
                        <p class="description">
                            «نرخ پنل ضرب در این عدد = تومان».<br>
                            • اگر نرخ پنل <b>تومانی</b> است → <code>1</code><br>
                            • اگر نرخ پنل <b>ریالی</b> است → <code>0.1</code><br>
                            • اگر نرخ پنل <b>دلاری</b> است → نرخ دلار به تومان (مثلاً <code>70000</code>)
                        </p>
                    </td></tr>
                    <tr><th>ضریب سود</th><td>
                        <input type="number" step="0.01" name="markup" value="<?php echo esc_attr( self::get_markup() ); ?>">
                        <p class="description"><code>1</code> = بدون سود، <code>1.2</code> = ۲۰٪ سود، <code>1.5</code> = ۵۰٪ سود.</p>
                    </td></tr>
                    <tr><th>ضریب نهایی</th><td>
                        <code style="font-size:14px"><?php echo esc_html( rtrim(rtrim(sprintf('%.4f', self::price_factor()),'0'),'.') ); ?></code>
                        <p class="description">قیمت فروش هر ۱۰۰۰ = نرخ پنل × این عدد. مثال: اگر نرخ پنل سرویسی <code>10000</code> باشد، قیمت فروش = <b><?php echo number_format( (int) ( ceil( 10000 * self::price_factor() / 100 ) * 100 ) ); ?> تومان</b> به‌ازای هر ۱۰۰۰.</p>
                    </td></tr>
                    <tr><th>پرداخت کارت‌به‌کارت</th><td>
                        <label><input type="checkbox" name="manual_enabled" value="1" <?php checked( get_option(self::OPT_MANUAL_ENABLED,0), 1 ); ?>> فعال (نیازمند تأیید دستی ادمین و سپس ارسال خودکار به پنل)</label><br>
                        <input type="text" name="card_number" class="regular-text" dir="ltr" placeholder="شماره کارت" value="<?php echo esc_attr( self::get_card_number() ); ?>"><br>
                        <input type="text" name="card_holder" class="regular-text" placeholder="نام صاحب کارت" value="<?php echo esc_attr( self::get_card_holder() ); ?>">
                    </td></tr>
                    <tr><th>متن معرفی</th><td>
                        <textarea name="intro" rows="5" class="large-text" dir="rtl"><?php echo esc_textarea( get_option(self::OPT_INTRO,'') ); ?></textarea>
                        <p class="description">خالی بگذارید تا متن پیش‌فرض استفاده شود.</p>
                    </td></tr>
                </table>
                <?php submit_button('💾 ذخیره تنظیمات'); ?>
            </form>

            <div class="grb-panel" style="margin-top:14px">
                <div class="grb-panel-header"><div class="grb-panel-icon">🔄</div><h3>اتصال و همگام‌سازی (پنل پیش‌فرض)</h3></div>
                <div class="grb-panel-body">
                <div style="display:flex;gap:10px;flex-wrap:wrap">
                    <a class="grb-btn grb-btn-secondary" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=grb_smm_test'), 'grb_smm_test','grb_smm_tn') ); ?>">🔌 تست اتصال</a>
                    <a class="grb-btn grb-btn-primary" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=grb_smm_sync'), 'grb_smm_sync','grb_smm_sn') ); ?>">🔄 دریافت سرویس‌ها</a>
                    <a class="grb-btn grb-btn-secondary" data-confirm="قیمت همه سرویس‌ها بازنویسی شود؟" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=grb_smm_reprice&mode=all'), 'grb_smm_reprice','grb_smm_rpn') ); ?>">🧮 بازقیمت‌گذاری همه</a>
                    <a class="grb-btn grb-btn-secondary" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=grb_smm_reprice&mode=zero'), 'grb_smm_reprice','grb_smm_rpn') ); ?>">🧮 قیمت سرویس‌های بدون قیمت</a>
                </div>
                <p class="description" style="margin-top:10px">برای هر پنل جداگانه از تب «پنل‌های API» استفاده کنید.</p>
                </div>
            </div>

            </div><?php /* end settings tab */ ?>

            <?php /* ════════════ تب کاتالوگ ════════════ */ ?>
            <div class="grb-tab-pane" data-pane="catalog" style="display:none">
                <div class="grb-section-title">افزودن سرویس دستی</div>
            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>" style="border:1px solid #ddd;border-radius:8px;padding:10px 14px;background:#f8fbff">
                <?php wp_nonce_field('grb_smm_service_add','grb_smm_san'); ?>
                <input type="hidden" name="action" value="grb_smm_service_add">
                <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end">
                    <label>پنل<br>
                        <select name="panel_id" style="min-width:140px">
                            <?php foreach( self::get_panels() as $p ): ?>
                                <option value="<?php echo (int)($p['id']??0); ?>"><?php echo esc_html($p['name']??''); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>شناسه سرویس در پنل<br><input type="text" name="panel_service_id" dir="ltr" placeholder="مثلاً 1234" style="width:120px" required></label>
                    <label>دسته<br><input type="text" name="category" placeholder="اینستاگرام - فالوور" style="width:160px" required></label>
                    <label>نام<br><input type="text" name="name" placeholder="نام نمایشی" style="width:220px" required></label>
                    <label>قیمت/۱۰۰۰ (تومان)<br><input type="number" name="sell_rate" value="0" style="width:120px"></label>
                    <label>حداقل<br><input type="number" name="min_qty" value="100" style="width:80px"></label>
                    <label>حداکثر<br><input type="number" name="max_qty" value="100000" style="width:90px"></label>
                    <label style="white-space:nowrap"><input type="checkbox" name="enabled" value="1"> فعال</label>
                    <button class="button button-primary">➕ افزودن</button>
                </div>
                <label style="display:block;margin-top:8px">توضیحات (اختیاری)<br><textarea name="description" rows="2" class="large-text" dir="rtl" placeholder="توضیح این سرویس برای نمایش در ربات"></textarea></label>
                <p class="description">برای افزودن دستی، فقط شناسه‌ی سرویس در پنل (همان عددی که در پنل SMM می‌بینید) را وارد کنید. قیمت را مستقیماً به تومان به‌ازای هر ۱۰۰۰ بگذارید.</p>
            </form>

            <hr>
            <?php
            $f_panel = ( isset($_GET['f_panel']) && $_GET['f_panel'] !== '' ) ? (int) $_GET['f_panel'] : -999;
            $f_cat   = isset($_GET['f_cat']) ? sanitize_text_field( wp_unslash($_GET['f_cat']) ) : '';
            $cat_list = self::list_categories( $f_panel );
            $flist    = self::list_services_filtered( $f_panel, $f_cat );
            $panels_all = self::get_panels();
            ?>
            <h2>کاتالوگ سرویس‌ها</h2>
            <p class="description">قیمت فروش = تومان به‌ازای هر ۱۰۰۰ عدد. فقط سرویس‌های فعال با قیمت بزرگ‌تر از صفر در ربات نمایش داده می‌شوند.</p>

            <!-- فیلتر بر اساس پنل (API) و دسته -->
            <form method="get" style="border:1px solid #ccd;border-radius:8px;padding:10px 14px;background:#eef4ff;display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end">
                <input type="hidden" name="page" value="grb-services">
                <input type="hidden" name="tab" value="catalog">
                <label>پنل (API)<br>
                    <select name="f_panel" onchange="this.form.submit()" style="min-width:160px">
                        <option value="">— همه پنل‌ها —</option>
                        <?php foreach( $panels_all as $p ): $pid=(int)($p['id']??0); ?>
                            <option value="<?php echo $pid; ?>" <?php selected($f_panel,$pid); ?>><?php echo esc_html($p['name']??('پنل #'.$pid)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>دسته<br>
                    <select name="f_cat" onchange="this.form.submit()" style="min-width:200px">
                        <option value="">— همه دسته‌ها —</option>
                        <?php foreach( $cat_list as $c ): ?>
                            <option value="<?php echo esc_attr($c); ?>" <?php selected($f_cat,$c); ?>><?php echo esc_html($c); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="button">🔎 فیلتر</button>

                <?php if ( $f_cat !== '' ): ?>
                    <a class="button" style="color:#b91c1c" onclick="return confirm('همه‌ی سرویس‌های دسته‌ی «<?php echo esc_js($f_cat); ?>» حذف شوند؟ این عمل قابل بازگشت نیست.')"
                       href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=grb_smm_category_del&cat='.rawurlencode($f_cat).'&panel='.($f_panel===-999?'':$f_panel)),'grb_smm_category_del','grb_smm_cdn') ); ?>">🗑 حذف کل این دسته</a>
                <?php elseif ( $f_panel !== -999 ): ?>
                    <a class="button" style="color:#b91c1c" onclick="return confirm('همه‌ی سرویس‌های این پنل حذف شوند؟ این عمل قابل بازگشت نیست.')"
                       href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=grb_smm_category_del&panel='.$f_panel),'grb_smm_category_del','grb_smm_cdn') ); ?>">🗑 حذف همه‌ی سرویس‌های این پنل</a>
                <?php endif; ?>
            </form>

            <p class="description" style="margin:8px 0">تعداد نمایش‌داده‌شده با این فیلتر: <b><?php echo count($flist); ?></b></p>

            <?php if ( ! $flist ): ?>
                <p>سرویسی با این فیلتر نیست. ابتدا «دریافت سرویس‌ها» را بزنید یا فیلتر را تغییر دهید.</p>
            <?php else: ?>
                <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                    <?php wp_nonce_field('grb_smm_service_save_all','grb_smm_san_all'); ?>
                    <input type="hidden" name="action" value="grb_smm_service_save_all">
                    <input type="hidden" name="ret_panel" value="<?php echo $f_panel===-999?'':$f_panel; ?>">
                    <input type="hidden" name="ret_cat" value="<?php echo esc_attr($f_cat); ?>">

                    <div style="position:sticky;top:32px;z-index:9;background:#fff;padding:10px 0;border-bottom:2px solid #2271b1;margin-bottom:6px">
                        <button class="button button-primary" style="font-size:15px;padding:4px 18px">💾 ذخیره همه تغییرات</button>
                        <span class="description">همه‌ی سرویس‌های زیر با یک کلیک ذخیره می‌شوند.</span>
                    </div>

                    <?php foreach ( $flist as $s ): $sid=(int)$s->id; ?>
                        <div style="border:1px solid #ddd;border-radius:8px;padding:10px 14px;margin:8px 0;background:<?php echo $s->enabled?'#f6fff6':'#fafafa'; ?>">
                            <input type="hidden" name="ids[]" value="<?php echo $sid; ?>">
                            <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end">
                                <span style="font-family:monospace;color:#888">#<?php echo esc_html($s->panel_service_id); ?></span>
                                <label>دسته<br><input type="text" name="category[<?php echo $sid; ?>]" value="<?php echo esc_attr($s->category); ?>" style="width:150px"></label>
                                <label>نام<br><input type="text" name="name[<?php echo $sid; ?>]" value="<?php echo esc_attr($s->name); ?>" style="width:240px"></label>
                                <label>نرخ پنل<br><input type="text" value="<?php echo esc_attr( rtrim(rtrim((string)$s->panel_rate,'0'),'.') ); ?>" dir="ltr" disabled style="width:90px"></label>
                                <label>قیمت/۱۰۰۰<br><input type="number" name="sell_rate[<?php echo $sid; ?>]" value="<?php echo (int)$s->sell_rate; ?>" style="width:110px"></label>
                                <label>حداقل<br><input type="number" name="min_qty[<?php echo $sid; ?>]" value="<?php echo (int)$s->min_qty; ?>" style="width:80px"></label>
                                <label>حداکثر<br><input type="number" name="max_qty[<?php echo $sid; ?>]" value="<?php echo (int)$s->max_qty; ?>" style="width:90px"></label>
                                <label>ترتیب<br><input type="number" name="sort_order[<?php echo $sid; ?>]" value="<?php echo (int)$s->sort_order; ?>" style="width:60px"></label>
                                <label style="white-space:nowrap"><input type="checkbox" name="enabled[<?php echo $sid; ?>]" value="1" <?php checked((int)$s->enabled,1); ?>> فعال</label>
                                <a class="button" style="color:#b91c1c" onclick="return confirm('حذف این سرویس؟')"
                                   href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=grb_smm_service_del&id='.$sid),'grb_smm_service_del','grb_smm_sdn') ); ?>">حذف</a>
                            </div>
                            <label style="display:block;margin-top:6px">توضیحات (نمایش در ربات)<br>
                                <textarea name="description[<?php echo $sid; ?>]" rows="2" class="large-text" dir="rtl" placeholder="توضیح این سرویس..."><?php echo esc_textarea( (string)$s->description ); ?></textarea>
                            </label>
                        </div>
                    <?php endforeach; ?>

                    <div style="margin-top:10px">
                        <button class="button button-primary" style="font-size:15px;padding:4px 18px">💾 ذخیره همه تغییرات</button>
                    </div>
                </form>
            <?php endif; ?>
            </div><!-- end catalog tab -->
            </div><!-- end grb-smm-tabs -->

        </div></div><!-- /.grb-inner /.grb-admin-wrap -->
        <?php
    }

    /* ───── صفحه سفارش‌ها ───── */
    public static function render_orders_page(): void {
        if ( ! current_user_can('manage_options') ) return;
        $filter = isset($_GET['f']) ? sanitize_text_field($_GET['f']) : 'all';
        $orders = self::list_orders( $filter, 200 );
        $counts = self::count_by_status();
        $st_fa = [
            'pending'=>'در انتظار','processing'=>'در حال پردازش','in_progress'=>'در حال انجام',
            'completed'=>'تکمیل‌شده','partial'=>'ناقص','canceled'=>'لغوشده','failed'=>'ناموفق','refunded'=>'بازپرداخت',
        ];
        ?>
        <div class="wrap">
            <h1>📋 سفارش‌های خدمات SMM</h1>
            <?php if ( isset($_GET['msg']) ): ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html( wp_unslash($_GET['msg']) ); ?></p></div><?php endif; ?>
            <?php if ( isset($_GET['err']) ): ?><div class="notice notice-error is-dismissible"><p><?php echo esc_html( wp_unslash($_GET['err']) ); ?></p></div><?php endif; ?>

            <?php
            $now = current_time('timestamp');
            $r_today = self::report_stats( date('Y-m-d 00:00:00', $now) );
            $r_30    = self::report_stats( date('Y-m-d H:i:s', $now - 30*86400) );
            $r_all   = self::report_stats('');
            $box = function($t,$st){
                $m = $st['sales']>0 ? round($st['profit']/$st['sales']*100) : 0;
                echo '<div style="flex:1;min-width:200px;border:1px solid #e2e8f0;border-radius:8px;padding:12px 16px;background:#fff">';
                echo '<div style="font-weight:700;color:#334155;margin-bottom:6px">'.esc_html($t).'</div>';
                echo '<div style="color:#475569;font-size:13px;line-height:1.9">';
                echo '🧾 سفارش: <b>'.number_format($st['count']).'</b><br>';
                echo '💰 فروش: <b>'.number_format($st['sales']).'</b> تومان<br>';
                echo '🏷️ هزینه پنل: '.number_format($st['cost']).' تومان<br>';
                echo '📈 سود: <b style="color:#16a34a">'.number_format($st['profit']).'</b> تومان ('.$m.'٪)';
                echo '</div></div>';
            };
            ?>
            <h2>گزارش فروش/سود</h2>
            <div style="display:flex;flex-wrap:wrap;gap:12px;margin:10px 0 6px">
                <?php $box('📅 امروز', $r_today); $box('🗓 ۳۰ روز اخیر', $r_30); $box('♾ کل دوران', $r_all); ?>
            </div>
            <p class="description"><b>فروش</b> = مبلغی که مشتری واقعاً پرداخت کرده (شامل قیمت‌های دستی که خودتان بیشتر/کمتر کرده‌اید). <b>هزینه</b> = هزینه‌ی واقعی پنل (از مقدار charge یا برآورد نرخ پنل). <b>سود</b> = فروش − هزینه.</p>

            <p>
                <a class="button <?php echo $filter==='all'?'button-primary':''; ?>" href="?page=grb-service-orders&f=all">همه (<?php echo $counts['all']; ?>)</a>
                <a class="button <?php echo $filter==='awaiting_manual'?'button-primary':''; ?>" href="?page=grb-service-orders&f=awaiting_manual">⏳ در انتظار تأیید کارت‌به‌کارت</a>
                <?php foreach ( ['processing','in_progress','completed','partial','canceled','failed','refunded'] as $st ): ?>
                    <a class="button <?php echo $filter===$st?'button-primary':''; ?>" href="?page=grb-service-orders&f=<?php echo $st; ?>"><?php echo $st_fa[$st]; ?> (<?php echo $counts[$st]; ?>)</a>
                <?php endforeach; ?>
            </p>

            <table class="widefat striped">
                <thead><tr>
                    <th>#</th><th>کاربر</th><th>سرویس</th><th>لینک</th><th>تعداد</th><th>مبلغ</th>
                    <th>پرداخت</th><th>پنل#</th><th>وضعیت</th><th>باقی‌مانده</th><th>عملیات</th>
                </tr></thead>
                <tbody>
                <?php foreach ( $orders as $o ): ?>
                    <tr>
                        <td>#<?php echo (int)$o->id; ?></td>
                        <td><?php echo esc_html($o->user_name); ?><br><small dir="ltr"><?php echo esc_html($o->chat_id); ?></small></td>
                        <td><?php echo esc_html($o->service_name); ?></td>
                        <td dir="ltr" style="max-width:200px;word-break:break-all"><?php echo esc_html($o->link); ?></td>
                        <td><?php echo number_format((int)$o->quantity); ?></td>
                        <td><?php echo number_format((int)$o->amount); ?></td>
                        <td><?php echo esc_html($o->payment_method); ?><br><small><?php echo esc_html($o->payment_status); ?></small></td>
                        <td dir="ltr"><?php echo esc_html($o->panel_order_id ?: '—'); ?></td>
                        <td><b><?php echo esc_html($st_fa[$o->status] ?? $o->status); ?></b></td>
                        <td><?php echo $o->remains===null?'—':number_format((int)$o->remains); ?></td>
                        <td>
                            <?php if ( $o->payment_method==='manual' && $o->payment_status==='pending' ): ?>
                                <a class="button button-small button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=grb_smm_order_confirm&id='.(int)$o->id),'grb_smm_order_confirm','grb_smm_ocn') ); ?>">✅ تأیید پرداخت و ارسال</a>
                            <?php endif; ?>
                            <?php if ( $o->panel_order_id && in_array($o->status,['processing','in_progress','pending','partial'],true) ): ?>
                                <a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=grb_smm_order_sync&id='.(int)$o->id),'grb_smm_order_sync','grb_smm_osn') ); ?>">🔄 وضعیت</a>
                            <?php endif; ?>
                            <?php if ( $o->payment_status==='paid' && $o->status!=='refunded' ): ?>
                                <a class="button button-small" style="color:#b91c1c" onclick="return confirm('مبلغ به کیف پول کاربر بازگردانده شود؟')" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=grb_smm_order_refund&id='.(int)$o->id),'grb_smm_order_refund','grb_smm_orn') ); ?>">💸 بازپرداخت</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ( ! $orders ): ?><tr><td colspan="11">سفارشی یافت نشد.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    /* ═══════════════════════════ اکشن‌های ادمین ═══════════════════════════ */

    private static function redirect( string $page, array $args = [] ): void {
        wp_safe_redirect( add_query_arg( $args, admin_url('admin.php?page='.$page) ) );
        exit;
    }

    public static function action_save_settings(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_smm_save','grb_smm_n');

        update_option( self::OPT_ENABLED,        isset($_POST['enabled']) ? 1 : 0 );
        update_option( self::OPT_MANUAL_ENABLED, isset($_POST['manual_enabled']) ? 1 : 0 );
        update_option( self::OPT_API_URL,  esc_url_raw( wp_unslash($_POST['api_url'] ?? '') ) );
        update_option( self::OPT_API_KEY,  sanitize_text_field( wp_unslash($_POST['api_key'] ?? '') ) );
        update_option( self::OPT_RATE_TOMAN, (float) ($_POST['rate_toman'] ?? 1) );
        update_option( self::OPT_MARKUP,   (float) ($_POST['markup'] ?? 1) );
        update_option( self::OPT_CARD_NUMBER, sanitize_text_field( wp_unslash($_POST['card_number'] ?? '') ) );
        update_option( self::OPT_CARD_HOLDER, sanitize_text_field( wp_unslash($_POST['card_holder'] ?? '') ) );
        update_option( self::OPT_INTRO,    wp_kses_post( wp_unslash($_POST['intro'] ?? '') ) );

        // مدیریت کرون بر اساس وضعیت فعال‌سازی
        if ( self::is_enabled() && ! wp_next_scheduled('grb_smm_sync_cron') ) {
            wp_schedule_event( time() + 45, 'grb_every_minute', 'grb_smm_sync_cron' );
        } elseif ( ! self::is_enabled() ) {
            wp_clear_scheduled_hook('grb_smm_sync_cron');
        }

        self::redirect('grb-services', ['msg'=>'تنظیمات ذخیره شد.', 'tab'=>'settings']);
    }

    public static function action_test_connection(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_smm_test','grb_smm_tn');
        $b = self::api_balance();
        if ( empty($b['ok']) ) {
            self::redirect('grb-services', ['err'=>'اتصال ناموفق: ' . ($b['error'] ?? ''), 'tab'=>'settings']);
        }
        $bal = self::format_balance_toman( $b['data']['balance'] ?? 0 );
        self::redirect('grb-services', ['msg'=>'اتصال موفق ✅ — موجودی پنل: ' . $bal, 'tab'=>'settings']);
    }

    public static function action_sync_services(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_smm_sync','grb_smm_sn');
        $r = self::sync_from_panel();
        if ( empty($r['ok']) ) {
            self::redirect('grb-services', ['err'=>'همگام‌سازی ناموفق: ' . ($r['error'] ?? ''), 'tab'=>'catalog']);
        }
        self::redirect('grb-services', ['msg'=>"همگام‌سازی شد: {$r['added']} سرویس جدید، {$r['updated']} به‌روزرسانی (مجموع {$r['total']}).", 'tab'=>'catalog']);
    }

    public static function action_reprice(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_smm_reprice','grb_smm_rpn');
        if ( self::price_factor() <= 0 ) {
            self::redirect('grb-services', ['err'=>'ابتدا «ضریب تبدیل نرخ پنل» را تنظیم و ذخیره کنید.', 'tab'=>'settings']);
        }
        $only_zero = ( ($_GET['mode'] ?? 'all') === 'zero' );
        $n = self::reprice_all( $only_zero );
        self::redirect('grb-services', ['msg'=>"قیمت {$n} سرویس بر اساس ضریب فعلی محاسبه شد.", 'tab'=>'catalog']);
    }

    public static function action_service_add(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_smm_service_add','grb_smm_san');

        $panel_id = (int)($_POST['panel_id'] ?? 0);
        $pid = sanitize_text_field( wp_unslash($_POST['panel_service_id'] ?? '') );
        $name = sanitize_text_field( wp_unslash($_POST['name'] ?? '') );
        if ( $pid === '' || $name === '' ) {
            self::redirect('grb-services', ['err'=>'شناسه سرویس و نام الزامی است.', 'tab'=>'catalog']);
        }
        global $wpdb;
        $wpdb->insert( $wpdb->prefix.'grb_services', [
            'panel_service_id' => $pid,
            'category'         => sanitize_text_field( wp_unslash($_POST['category'] ?? 'عمومی') ),
            'name'             => $name,
            'description'      => sanitize_textarea_field( wp_unslash($_POST['description'] ?? '') ),
            'panel_rate'       => 0,
            'sell_rate'        => max(0, (int)($_POST['sell_rate'] ?? 0)),
            'min_qty'          => max(1, (int)($_POST['min_qty'] ?? 1)),
            'max_qty'          => max(1, (int)($_POST['max_qty'] ?? 1)),
            'enabled'          => isset($_POST['enabled']) ? 1 : 0,
        ]);
        self::redirect('grb-services', ['msg'=>'سرویس دستی اضافه شد.', 'tab'=>'catalog']);
    }

    public static function action_service_save(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_smm_service_save','grb_smm_ssn');
        $id = (int) ($_POST['id'] ?? 0);
        if ( ! $id ) self::redirect('grb-services', ['err'=>'شناسه نامعتبر', 'tab'=>'catalog']);

        global $wpdb;
        $wpdb->update( $wpdb->prefix.'grb_services', [
            'category'    => sanitize_text_field( wp_unslash($_POST['category'] ?? '') ),
            'name'        => sanitize_text_field( wp_unslash($_POST['name'] ?? '') ),
            'description' => sanitize_textarea_field( wp_unslash($_POST['description'] ?? '') ),
            'sell_rate'   => max(0, (int)($_POST['sell_rate'] ?? 0)),
            'min_qty'     => max(1, (int)($_POST['min_qty'] ?? 1)),
            'max_qty'     => max(1, (int)($_POST['max_qty'] ?? 1)),
            'enabled'     => isset($_POST['enabled']) ? 1 : 0,
            'sort_order'  => (int)($_POST['sort_order'] ?? 0),
        ], ['id'=>$id] );
        self::redirect('grb-services', ['msg'=>'سرویس به‌روزرسانی شد.', 'tab'=>'catalog']);
    }

    /** ذخیره‌ی همه‌ی سرویس‌های ویرایش‌شده با یک کلیک */
    public static function action_service_save_all(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_smm_service_save_all','grb_smm_san_all');

        global $wpdb;
        $ids      = array_map('intval', (array)($_POST['ids'] ?? []));
        $cat      = (array)($_POST['category'] ?? []);
        $name     = (array)($_POST['name'] ?? []);
        $desc     = (array)($_POST['description'] ?? []);
        $rate     = (array)($_POST['sell_rate'] ?? []);
        $min      = (array)($_POST['min_qty'] ?? []);
        $max      = (array)($_POST['max_qty'] ?? []);
        $sort     = (array)($_POST['sort_order'] ?? []);
        $enabled  = (array)($_POST['enabled'] ?? []);

        $n = 0;
        foreach ( $ids as $id ) {
            if ( ! $id ) continue;
            $wpdb->update( $wpdb->prefix.'grb_services', [
                'category'    => sanitize_text_field( wp_unslash($cat[$id] ?? '') ),
                'name'        => sanitize_text_field( wp_unslash($name[$id] ?? '') ),
                'description' => sanitize_textarea_field( wp_unslash($desc[$id] ?? '') ),
                'sell_rate'   => max(0, (int)($rate[$id] ?? 0)),
                'min_qty'     => max(1, (int)($min[$id] ?? 1)),
                'max_qty'     => max(1, (int)($max[$id] ?? 1)),
                'enabled'     => isset($enabled[$id]) ? 1 : 0,
                'sort_order'  => (int)($sort[$id] ?? 0),
            ], ['id'=>$id] );
            $n++;
        }

        $ret = [ 'msg' => "✅ {$n} سرویس با موفقیت ذخیره شد.", 'tab'=>'catalog' ];
        if ( isset($_POST['ret_panel']) && $_POST['ret_panel'] !== '' ) $ret['f_panel'] = (int) $_POST['ret_panel'];
        if ( isset($_POST['ret_cat'])   && $_POST['ret_cat']   !== '' ) $ret['f_cat']   = sanitize_text_field( wp_unslash($_POST['ret_cat']) );
        self::redirect('grb-services', $ret);
    }

    /** حذف یک دسته‌ی کامل (یا همه‌ی سرویس‌های یک پنل) */
    public static function action_category_delete(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_smm_category_del','grb_smm_cdn');

        global $wpdb;
        $t     = $wpdb->prefix.'grb_services';
        $cat   = isset($_GET['cat']) ? sanitize_text_field( wp_unslash($_GET['cat']) ) : '';
        $panel = ( isset($_GET['panel']) && $_GET['panel'] !== '' ) ? (int) $_GET['panel'] : -999;

        $deleted = 0;
        if ( $cat !== '' && $panel !== -999 ) {
            $deleted = $wpdb->delete( $t, ['category'=>$cat, 'panel_id'=>$panel] );
        } elseif ( $cat !== '' ) {
            $deleted = $wpdb->delete( $t, ['category'=>$cat] );
        } elseif ( $panel !== -999 ) {
            $deleted = $wpdb->delete( $t, ['panel_id'=>$panel] );
        }

        $ret = [ 'msg' => "🗑 {$deleted} سرویس حذف شد.", 'tab'=>'catalog' ];
        // اگه فقط بر اساس پنل حذف کردیم، فیلتر پنل رو نگه دار
        if ( $cat === '' && $panel !== -999 ) $ret['f_panel'] = $panel;
        self::redirect('grb-services', $ret);
    }

    public static function action_service_delete(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_smm_service_del','grb_smm_sdn');
        $id = (int) ($_GET['id'] ?? 0);
        if ( $id ) { global $wpdb; $wpdb->delete( $wpdb->prefix.'grb_services', ['id'=>$id] ); }
        self::redirect('grb-services', ['msg'=>'حذف شد.', 'tab'=>'catalog']);
    }

    public static function action_order_confirm(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_smm_order_confirm','grb_smm_ocn');
        $id = (int) ($_GET['id'] ?? 0);
        $o = self::get_order( $id );
        if ( ! $o ) self::redirect('grb-service-orders', ['err'=>'سفارش یافت نشد']);

        self::set_order_paid( $id, 'manual' );
        $res = self::submit_to_panel( $id );
        if ( empty($res['ok']) ) {
            self::redirect('grb-service-orders', ['err'=>'ارسال به پنل ناموفق: ' . ($res['error'] ?? '')]);
        }
        // اطلاع به کاربر
        GRB_API::send_message( $o->chat_id,
            "✅ پرداخت سفارش #{$id} تأیید شد و سفارش به پنل ارسال گردید. وضعیت به‌زودی به‌روز می‌شود."
        );
        self::redirect('grb-service-orders', ['msg'=>"سفارش #{$id} تأیید و به پنل ارسال شد."]);
    }

    public static function action_order_sync(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_smm_order_sync','grb_smm_osn');
        $id = (int) ($_GET['id'] ?? 0);
        if ( $id ) self::sync_one_order( $id );
        self::redirect('grb-service-orders', ['msg'=>"وضعیت سفارش #{$id} به‌روز شد."]);
    }

    public static function action_order_refund(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_smm_order_refund','grb_smm_orn');
        $id = (int) ($_GET['id'] ?? 0);
        $ok = $id ? self::refund_order( $id, 'بازپرداخت دستی توسط ادمین' ) : false;
        self::redirect('grb-service-orders', [ $ok?'msg':'err' => $ok ? "سفارش #{$id} بازپرداخت شد." : 'بازپرداخت انجام نشد.' ]);
    }

    /* ═══════════════════════════ بازگشت پرداخت آنلاین ═══════════════════════════ */

    public static function handle_payment_callback(): void {
        if ( empty($_GET['grb_smm_cb']) ) return;

        $order_id  = (int) ( $_GET['rid'] ?? 0 );
        $chat_id   = sanitize_text_field( rawurldecode( $_GET['cid'] ?? '' ) );
        $status    = sanitize_text_field( $_GET['Status'] ?? '' );
        $authority = sanitize_text_field( $_GET['Authority'] ?? '' );

        if ( ! $order_id || ! $chat_id || ! $authority ) {
            wp_die('پارامترهای ناقص', 'خطا', ['response'=>400]);
        }
        $o = self::get_order( $order_id );
        if ( ! $o ) wp_die('سفارش یافت نشد', 'خطا', ['response'=>404]);

        if ( $o->payment_status === 'paid' ) {
            self::result_page( true, $order_id, (int)$o->amount, $o->ref_id ?: '' );
        }

        if ( strtoupper($status) !== 'OK' ) {
            self::update_order( $order_id, ['status'=>'canceled'] );
            GRB_API::send_message( $chat_id, "❌ پرداخت لغو شد. سفارش #{$order_id} لغو گردید." );
            self::result_page( false, $order_id, (int)$o->amount, '' );
        }

        if ( ! class_exists('GCS_Payment') ) wp_die('درگاه در دسترس نیست', 'خطا', ['response'=>500]);
        $verify = GCS_Payment::verify( (int)$o->amount, $authority );
        if ( ! empty($verify['error']) ) {
            self::update_order( $order_id, ['status'=>'canceled'] );
            GRB_API::send_message( $chat_id, "❌ تأیید پرداخت ناموفق بود: {$verify['error']}" );
            wp_die('خطا در تأیید پرداخت', 'خطا', ['response'=>200]);
        }

        $ref_id = (string)( $verify['ref_id'] ?? '' );
        self::set_order_paid( $order_id, 'online', ['authority'=>$authority, 'ref_id'=>$ref_id] );

        // ارسال فوری به پنل
        $sub = self::submit_to_panel( $order_id );
        if ( ! empty($sub['ok']) ) {
            GRB_API::send_message( $chat_id,
                "✅ *پرداخت موفق — سفارش #{$order_id} ثبت شد*\n\n"
              . "🔸 {$o->service_name}\n"
              . "🔢 تعداد: " . number_format((int)$o->quantity) . "\n"
              . "🔗 " . $o->link . "\n\n"
              . "سفارش به پنل ارسال شد و وضعیت به‌صورت خودکار به‌روز می‌شود."
            );
            self::notify_admin_new_order( $order_id );
        } else {
            GRB_API::send_message( $chat_id,
                "⚠️ پرداخت شما تأیید شد اما ارسال به پنل با خطا مواجه شد و مبلغ به کیف پول شما بازگردانده شد.\nدر صورت نیاز با پشتیبانی تماس بگیرید."
            );
        }

        self::result_page( true, $order_id, (int)$o->amount, $ref_id );
    }

    private static function result_page( bool $ok, int $order_id, int $amount, string $ref_id ): void {
        $amt = number_format($amount);
        if ( $ok ) {
            echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="utf-8"><title>پرداخت موفق</title>';
            echo '<style>body{font-family:Tahoma;background:#f0fdf4;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}.box{background:#fff;padding:40px;border-radius:16px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.1);max-width:400px}.ic{font-size:64px}h1{color:#15803d}p{color:#475569;line-height:1.8}.amt{font-size:22px;color:#16a34a;font-weight:800;margin:14px 0}</style></head><body><div class="box">';
            echo '<div class="ic">✅</div><h1>پرداخت موفق</h1>';
            echo "<p>سفارش خدمات <strong>#{$order_id}</strong> ثبت شد</p>";
            echo "<div class=\"amt\">{$amt} تومان</div>";
            if ( $ref_id ) echo "<p style=\"font-size:13px;color:#94a3b8\">کد پیگیری: {$ref_id}</p>";
            echo '<p>به ربات روبیکا بازگردید.</p></div></body></html>';
        } else {
            echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="utf-8"><title>پرداخت لغو شد</title></head><body><div style="font-family:Tahoma;text-align:center;padding:60px"><h2>❌ پرداخت لغو شد</h2><p>به ربات بازگردید.</p></div></body></html>';
        }
        exit;
    }

    /* ══════════════════════════════════════════════════════════════
       مدیریت پنل‌های چندگانه
    ══════════════════════════════════════════════════════════════ */

    public static function action_panel_add(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_smm_panel_add');

        $name = sanitize_text_field( wp_unslash($_POST['panel_name'] ?? '') );
        $url  = esc_url_raw( wp_unslash($_POST['panel_url'] ?? '') );
        $key  = sanitize_text_field( wp_unslash($_POST['panel_key'] ?? '') );

        if ( ! $name || ! $url || ! $key ) {
            self::smm_redirect('نام، آدرس و کلید API الزامی هستند', 'error');
        }

        $panels   = self::get_panels();
        $max_id   = 0;
        foreach ( $panels as $p ) {
            if ( (int)($p['id'] ?? 0) > $max_id ) $max_id = (int)$p['id'];
        }
        $panels[] = [
            'id'      => $max_id + 1,
            'name'    => $name,
            'url'     => $url,
            'key'     => $key,
            'enabled' => true,
        ];
        self::save_panels( $panels );
        self::smm_redirect('✅ پنل جدید اضافه شد', 'success');
    }

    public static function action_panel_save(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_smm_panel_save');

        $panel_id = (int)($_POST['panel_id'] ?? -1);
        $name     = sanitize_text_field( wp_unslash($_POST['panel_name'] ?? '') );
        $url      = esc_url_raw( wp_unslash($_POST['panel_url'] ?? '') );
        $key      = sanitize_text_field( wp_unslash($_POST['panel_key'] ?? '') );
        $enabled  = ! empty($_POST['panel_enabled']);
        $rate     = (float)($_POST['panel_rate'] ?? 0);
        $markup   = (float)($_POST['panel_markup'] ?? 0);
        $note     = sanitize_textarea_field( wp_unslash($_POST['panel_note'] ?? '') );

        $panels = self::get_panels();
        foreach ( $panels as &$p ) {
            if ( (int)($p['id'] ?? -1) === $panel_id ) {
                if ( $name )    $p['name']    = $name;
                if ( $url )     $p['url']     = $url;
                if ( $key )     $p['key']     = $key;
                $p['enabled']  = $enabled;
                if ( $rate > 0 )   $p['rate_toman'] = $rate;
                if ( $markup > 0 ) $p['markup']     = $markup;
                $p['note'] = $note;
                break;
            }
        }
        unset($p);
        self::save_panels( $panels );
        self::smm_redirect('✅ پنل ذخیره شد', 'success');
    }

    public static function action_panel_delete(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_smm_panel_delete');

        $panel_id = (int)($_POST['panel_id'] ?? -1);
        $panels   = array_values( array_filter( self::get_panels(), fn($p) => (int)($p['id'] ?? -1) !== $panel_id ) );
        self::save_panels( $panels );
        self::smm_redirect('پنل حذف شد', 'success');
    }

    public static function action_panel_test(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_smm_panel_test');

        $panel_id = (int)($_POST['panel_id'] ?? 0);
        $r = self::api_balance( $panel_id );

        if ( $r['ok'] ) {
            $bal = $r['data']['balance'] ?? $r['data'][0]['balance'] ?? '?';
            self::smm_redirect("✅ اتصال موفق — موجودی: {$bal}", 'success');
        } else {
            self::smm_redirect('❌ خطا: ' . ($r['error'] ?? 'ناشناخته'), 'error');
        }
    }

    public static function action_panel_sync_services(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_smm_panel_sync');

        $panel_id = (int)($_POST['panel_id'] ?? 0);
        $r = self::api_services( $panel_id );

        if ( ! $r['ok'] ) {
            self::smm_redirect('❌ خطا: ' . ($r['error'] ?? 'ناشناخته'), 'error');
        }

        global $wpdb;
        $table   = $wpdb->prefix . 'grb_services';
        $added   = 0;
        $updated = 0;

        foreach ( $r['data'] as $svc ) {
            $pid  = (string)($svc['service'] ?? $svc['id'] ?? '');
            $name = sanitize_text_field($svc['name'] ?? '');
            $cat  = sanitize_text_field($svc['category'] ?? '');
            $rate = isset($svc['rate']) ? round((float)$svc['rate'], 4) : 0;
            $min  = isset($svc['min'])  ? (int)$svc['min']  : 1;
            $max  = isset($svc['max'])  ? (int)$svc['max']  : 100000;
            if ( ! $pid || ! $name ) continue;

            $existing = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$table} WHERE panel_service_id=%s AND panel_id=%d LIMIT 1",
                $pid, $panel_id
            ));

            if ( $existing ) {
                $wpdb->update( $table,
                    ['name'=>$name,'category'=>$cat,'panel_rate'=>$rate,'min_qty'=>$min,'max_qty'=>$max],
                    ['id'=>$existing]
                );
                $updated++;
            } else {
                $wpdb->insert( $table, [
                    'panel_id'         => $panel_id,
                    'panel_service_id' => $pid,
                    'name'             => $name,
                    'category'         => $cat,
                    'panel_rate'       => $rate,
                    'min_qty'          => $min,
                    'max_qty'          => $max,
                    'enabled'          => 0,
                    'sell_rate'        => 0,
                ]);
                $added++;
            }
        }
        self::smm_redirect("✅ همگام‌سازی کامل — {$added} سرویس جدید، {$updated} آپدیت", 'success');
    }

    private static function smm_redirect( string $msg, string $type = 'info', string $tab = 'panels' ): void {
        $url = add_query_arg([
            'page' => 'grb-services',
            'msg'  => urlencode($msg),
            'type' => $type,
            'tab'  => $tab,
        ], admin_url('admin.php'));
        wp_safe_redirect( $url );
        exit;
    }
}
