<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_Referral_Plus — سیستم دعوت پیشرفته
 * گردونه شانس، امتیاز، قرعه‌کشی، کمیسیون، رتبه‌بندی ماهانه، رکورد شخصی
 *
 * روی GRB_Referral پایه سوار می‌شود و آن را گسترش می‌دهد.
 */
class GRB_Referral_Plus {

    /* ───────── کلیدهای تنظیمات ───────── */
    const OPT_DB_VER             = 'grb_refplus_db_ver';
    const OPT_UNLIMITED_COUNT    = 'grb_refplus_unlimited_count';   // سقف دعوت برای کانفیگ نامحدود
    const OPT_RUBINO_COUNT       = 'grb_refplus_rubino_count';      // سقف دعوت برای اشتراک روبینو
    const OPT_RUBINO_DAYS        = 'grb_refplus_rubino_days';       // روزهای اشتراک روبینو
    const OPT_COMMISSION_TYPE    = 'grb_refplus_commission_type';   // permanent | first_only
    const OPT_COMMISSION_PERMANENT = 'grb_refplus_commission_perm'; // درصد دائمی (مثلاً 5)
    const OPT_COMMISSION_FIRST   = 'grb_refplus_commission_first';  // درصد خرید اول (مثلاً 10)
    const OPT_POINTS_PER_INVITE  = 'grb_refplus_points_per_invite'; // امتیاز هر دعوت
    const OPT_SPINS_PER_INVITE   = 'grb_refplus_spins_per_invite';  // شانس گردونه هر دعوت
    const OPT_UNLIMITED_PRODUCT  = 'grb_refplus_unlimited_product'; // محصول کانفیگ نامحدود (id) یا 0 = کد دعوت
    const OPT_TIRED_CREDIT       = 'grb_refplus_tired_credit';      // مبلغ اعتبار جایزه «خسته شدم»
    const OPT_RANK_PRIZES        = 'grb_refplus_rank_prizes';       // JSON: جوایز رتبه ماهانه

    const DB_VERSION = '1';

    /* ───────── راه‌اندازی ───────── */
    public static function init(): void {
        self::maybe_install();

        // هوک خرید موفق برای کمیسیون
        add_action( 'gcs_order_delivered', [ __CLASS__, 'on_purchase' ], 20, 1 );

        // اکشن‌های ادمین
        add_action( 'admin_menu', [ __CLASS__, 'admin_menu' ], 22 );
        add_action( 'admin_post_grb_refplus_save',         [ __CLASS__, 'action_save_settings' ] );
        add_action( 'admin_post_grb_refplus_wheel_add',    [ __CLASS__, 'action_wheel_add' ] );
        add_action( 'admin_post_grb_refplus_wheel_del',    [ __CLASS__, 'action_wheel_delete' ] );
        add_action( 'admin_post_grb_refplus_wheel_save',   [ __CLASS__, 'action_wheel_save' ] );
        add_action( 'admin_post_grb_refplus_run_lottery',  [ __CLASS__, 'action_run_lottery' ] );

        // کرون: ریست ماهانه رتبه‌بندی (با cron عمومی)
        add_action( 'grb_refplus_monthly_cron', [ __CLASS__, 'cron_monthly_reset' ] );
        if ( ! wp_next_scheduled('grb_refplus_monthly_cron') ) {
            wp_schedule_event( strtotime('tomorrow 00:30'), 'daily', 'grb_refplus_monthly_cron' );
        }
    }

    public static function is_enabled(): bool {
        return class_exists('GRB_Referral') && GRB_Referral::is_enabled();
    }

    public static function fa_num( $n ): string {
        return strtr( (string)$n, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹'] );
    }

    /* ───────── نصب جداول ───────── */
    public static function maybe_install(): void {
        if ( get_option( self::OPT_DB_VER ) === self::DB_VERSION ) return;

        global $wpdb;
        $c = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        // امتیاز و رکورد هر کاربر
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_ref_points (
            chat_id          VARCHAR(64)    NOT NULL,
            points           INT UNSIGNED   NOT NULL DEFAULT 0,
            spins_available  INT UNSIGNED   NOT NULL DEFAULT 0,
            spins_used       INT UNSIGNED   NOT NULL DEFAULT 0,
            commission_total BIGINT UNSIGNED NOT NULL DEFAULT 0,
            unlimited_claimed TINYINT(1)    NOT NULL DEFAULT 0,
            rubino_claimed   TINYINT(1)     NOT NULL DEFAULT 0,
            tired_claimed    TINYINT(1)     NOT NULL DEFAULT 0,
            best_day         INT UNSIGNED   NOT NULL DEFAULT 0,
            best_week        INT UNSIGNED   NOT NULL DEFAULT 0,
            updated_at       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (chat_id),
            KEY idx_points (points)
        ) $c;");

        // لاگ دعوت روزانه (برای رکورد روز/هفته و رتبه ماهانه)
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_ref_daily (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            referrer_id VARCHAR(64)    NOT NULL,
            invite_date DATE           NOT NULL,
            count       INT UNSIGNED   NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_ref_date (referrer_id, invite_date),
            KEY idx_date (invite_date)
        ) $c;");

        // جوایز گردونه
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_ref_wheel_prizes (
            id        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            title     VARCHAR(120)   NOT NULL DEFAULT '',
            type      VARCHAR(20)    NOT NULL DEFAULT 'none',
            amount    BIGINT         NOT NULL DEFAULT 0,
            weight    INT UNSIGNED   NOT NULL DEFAULT 1,
            enabled   TINYINT(1)     NOT NULL DEFAULT 1,
            sort_order INT           NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_enabled (enabled)
        ) $c;");

        // تاریخچه گردش گردونه
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_ref_wheel_log (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id     VARCHAR(64)    NOT NULL,
            prize_id    BIGINT UNSIGNED DEFAULT NULL,
            prize_title VARCHAR(120)   DEFAULT '',
            prize_type  VARCHAR(20)    DEFAULT '',
            amount      BIGINT         DEFAULT 0,
            created_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_chat (chat_id)
        ) $c;");

        // تاریخچه قرعه‌کشی
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_ref_lottery (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            winner_id   VARCHAR(64)    NOT NULL,
            winner_name VARCHAR(120)   DEFAULT '',
            total_points INT UNSIGNED  NOT NULL DEFAULT 0,
            participants INT UNSIGNED  NOT NULL DEFAULT 0,
            prize_desc  VARCHAR(255)   DEFAULT '',
            created_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) $c;");

        // کمیسیون خریدها
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_ref_commissions (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            referrer_id VARCHAR(64)    NOT NULL,
            buyer_id    VARCHAR(64)    NOT NULL,
            order_id    BIGINT UNSIGNED NOT NULL DEFAULT 0,
            amount      BIGINT UNSIGNED NOT NULL DEFAULT 0,
            percent     INT UNSIGNED   NOT NULL DEFAULT 0,
            created_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_ref (referrer_id),
            KEY idx_buyer (buyer_id)
        ) $c;");

        // مقادیر پیش‌فرض
        add_option( self::OPT_UNLIMITED_COUNT,    10 );
        add_option( self::OPT_RUBINO_COUNT,       5 );
        add_option( self::OPT_RUBINO_DAYS,        30 );
        add_option( self::OPT_COMMISSION_TYPE,    'permanent' );
        add_option( self::OPT_COMMISSION_PERMANENT, 5 );
        add_option( self::OPT_COMMISSION_FIRST,   10 );
        add_option( self::OPT_POINTS_PER_INVITE,  1 );
        add_option( self::OPT_SPINS_PER_INVITE,   1 );
        add_option( self::OPT_UNLIMITED_PRODUCT,  0 );
        add_option( self::OPT_TIRED_CREDIT,       20000 );

        update_option( self::OPT_DB_VER, self::DB_VERSION );
    }

    /* ───────── Getter تنظیمات ───────── */
    public static function unlimited_count(): int  { return max(1, (int) get_option(self::OPT_UNLIMITED_COUNT, 10)); }
    public static function rubino_count(): int     { return max(1, (int) get_option(self::OPT_RUBINO_COUNT, 5)); }
    public static function rubino_days(): int      { return max(1, (int) get_option(self::OPT_RUBINO_DAYS, 30)); }
    public static function commission_type(): string { return get_option(self::OPT_COMMISSION_TYPE, 'permanent') === 'first_only' ? 'first_only' : 'permanent'; }
    public static function commission_permanent(): int { return max(0, (int) get_option(self::OPT_COMMISSION_PERMANENT, 5)); }
    public static function commission_first(): int  { return max(0, (int) get_option(self::OPT_COMMISSION_FIRST, 10)); }
    public static function points_per_invite(): int { return max(0, (int) get_option(self::OPT_POINTS_PER_INVITE, 1)); }
    public static function spins_per_invite(): int  { return max(0, (int) get_option(self::OPT_SPINS_PER_INVITE, 1)); }
    public static function unlimited_product(): int { return (int) get_option(self::OPT_UNLIMITED_PRODUCT, 0); }
    public static function tired_credit_per_invite(): int { return max(0, (int) get_option(self::OPT_TIRED_CREDIT, 20000)); }

    /** جوایز رتبه ماهانه — آرایه ۵ تایی از رشته */
    public static function rank_prizes(): array {
        $json = get_option(self::OPT_RANK_PRIZES, '');
        $arr  = $json ? json_decode($json, true) : [];
        if ( ! is_array($arr) ) $arr = [];
        // پیش‌فرض‌ها
        $defaults = ['کانفیگ نامحدود', '۵۰ گیگ', '۳۰ گیگ', '۲۰ گیگ', '۱۰ گیگ'];
        $out = [];
        for ( $i=0; $i<5; $i++ ) {
            $out[$i] = isset($arr[$i]) && $arr[$i] !== '' ? $arr[$i] : ($defaults[$i] ?? '');
        }
        return $out;
    }
    public static function tired_credit(): int      { return self::tired_credit_per_invite(); } // backward compat

    /* ───────── ردیف امتیاز کاربر ───────── */
    public static function get_row( string $chat_id ): object {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_ref_points WHERE chat_id=%s", $chat_id
        ));
        if ( ! $row ) {
            $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->prefix}grb_ref_points (chat_id) VALUES (%s)", $chat_id
            ));
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}grb_ref_points WHERE chat_id=%s", $chat_id
            ));
        }
        return $row;
    }

    /* ═══════════════════════════════════════════════════════════════
       هنگام تأیید دعوت — این تابع از process_referral_confirmation صدا زده می‌شود
    ═══════════════════════════════════════════════════════════════ */
    public static function on_invite_confirmed( string $referrer_id, int $confirmed_count ): array {
        global $wpdb;
        self::get_row( $referrer_id );

        $rewards = [];

        // ۱) امتیاز + شانس گردونه
        $pts   = self::points_per_invite();
        $spins = self::spins_per_invite();
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}grb_ref_points
             SET points = points + %d, spins_available = spins_available + %d
             WHERE chat_id = %s",
            $pts, $spins, $referrer_id
        ));
        if ( $pts > 0 )   $rewards['points'] = $pts;
        if ( $spins > 0 ) $rewards['spins']  = $spins;

        // ۲) رکورد روزانه
        $today = current_time('Y-m-d');
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}grb_ref_daily (referrer_id, invite_date, count)
             VALUES (%s, %s, 1)
             ON DUPLICATE KEY UPDATE count = count + 1",
            $referrer_id, $today
        ));
        self::update_records( $referrer_id );

        // ۳) کانفیگ نامحدود (با رسیدن به سقف)
        if ( $confirmed_count >= self::unlimited_count() ) {
            $row = self::get_row( $referrer_id );
            if ( ! (int)$row->unlimited_claimed ) {
                $ok = self::grant_unlimited( $referrer_id );
                if ( $ok ) {
                    $wpdb->update( $wpdb->prefix.'grb_ref_points', ['unlimited_claimed'=>1], ['chat_id'=>$referrer_id] );
                    $rewards['unlimited'] = true;
                }
            }
        }

        // ۴) اشتراک روبینو (با رسیدن به سقف روبینو)
        if ( $confirmed_count >= self::rubino_count() ) {
            $row = self::get_row( $referrer_id );
            if ( ! (int)$row->rubino_claimed && class_exists('GRB_RubinoQuota') ) {
                $days = self::rubino_days();
                if ( method_exists('GRB_RubinoQuota', 'grant_sub') ) {
                    GRB_RubinoQuota::grant_sub( $referrer_id, 'referral', $days, 'refplus' );
                    $wpdb->update( $wpdb->prefix.'grb_ref_points', ['rubino_claimed'=>1], ['chat_id'=>$referrer_id] );
                    $rewards['rubino'] = $days;
                }
            }
        }

        return $rewards;
    }

    /** به‌روزرسانی رکورد بهترین روز/هفته */
    private static function update_records( string $referrer_id ): void {
        global $wpdb;
        $best_day = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT MAX(count) FROM {$wpdb->prefix}grb_ref_daily WHERE referrer_id=%s", $referrer_id
        ));
        // بهترین هفته (مجموع ۷ روزه‌ی متحرک ساده: مجموع هر هفته‌ی تقویمی)
        $best_week = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT MAX(wk) FROM (
                SELECT SUM(count) AS wk FROM {$wpdb->prefix}grb_ref_daily
                WHERE referrer_id=%s GROUP BY YEARWEEK(invite_date,1)
            ) t", $referrer_id
        ));
        $wpdb->update( $wpdb->prefix.'grb_ref_points',
            ['best_day'=>$best_day, 'best_week'=>$best_week],
            ['chat_id'=>$referrer_id]
        );
    }

    /* ───────── اعطای کانفیگ نامحدود ───────── */
    public static function grant_unlimited( string $chat_id ): bool {
        // اگر محصول مشخصی تنظیم شده، یک کد از انبار اون محصول؛ وگرنه از کدهای دعوت
        $pid = self::unlimited_product();
        try {
            if ( $pid > 0 && class_exists('GCS_Inventory') ) {
                $code_row = GCS_Inventory::pop_code( $pid, 0 );
            } elseif ( class_exists('GCS_Inventory') ) {
                $code_row = GCS_Inventory::pop_referral_code( 0 );
            } else {
                return false;
            }
        } catch ( \Throwable $e ) {
            return false;
        }
        if ( ! $code_row ) return false;

        // تحویل کد به کاربر از طریق ربات
        if ( class_exists('GRB_Bot') && method_exists('GRB_Bot','deliver_referral_reward') ) {
            GRB_Bot::deliver_referral_reward( $chat_id, $code_row->code, '🎉 کانفیگ نامحدود شما (جایزه دعوت حداکثری)' );
        }
        return true;
    }

    /* ───────── اعطای اعتبار ───────── */
    public static function grant_credit( string $chat_id, int $amount, string $reason = 'referral' ): bool {
        if ( $amount <= 0 || ! class_exists('GRB_Wallet') ) return false;
        GRB_Wallet::credit( $chat_id, $amount, $reason, ['note'=>'جایزه سیستم دعوت'] );
        return true;
    }

    /* ═══════════════════════════════════════════════════════════════
       گردونه شانس
    ═══════════════════════════════════════════════════════════════ */

    public static function get_wheel_prizes( bool $only_enabled = false ): array {
        global $wpdb;
        $where = $only_enabled ? 'WHERE enabled=1 AND weight>0' : '';
        return $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}grb_ref_wheel_prizes {$where} ORDER BY sort_order ASC, id ASC"
        ) ?: [];
    }

    /** یک چرخش گردونه — جایزه را بر اساس وزن انتخاب و اعطا می‌کند */
    public static function spin_wheel( string $chat_id ): array {
        global $wpdb;
        $row = self::get_row( $chat_id );

        if ( (int)$row->spins_available <= 0 ) {
            return ['ok'=>false, 'error'=>'no_spins'];
        }

        $prizes = self::get_wheel_prizes( true );
        if ( ! $prizes ) {
            return ['ok'=>false, 'error'=>'no_prizes'];
        }

        // انتخاب وزنی
        $total = 0;
        foreach ( $prizes as $p ) $total += (int)$p->weight;
        $rand = wp_rand( 1, $total );
        $acc  = 0;
        $won  = $prizes[0];
        foreach ( $prizes as $p ) {
            $acc += (int)$p->weight;
            if ( $rand <= $acc ) { $won = $p; break; }
        }

        // کسر شانس
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}grb_ref_points
             SET spins_available = spins_available - 1, spins_used = spins_used + 1
             WHERE chat_id = %s AND spins_available > 0",
            $chat_id
        ));

        // اعطای جایزه
        self::apply_prize( $chat_id, $won );

        // لاگ
        $wpdb->insert( $wpdb->prefix.'grb_ref_wheel_log', [
            'chat_id'     => $chat_id,
            'prize_id'    => (int)$won->id,
            'prize_title' => $won->title,
            'prize_type'  => $won->type,
            'amount'      => (int)$won->amount,
        ]);

        return ['ok'=>true, 'prize'=>$won];
    }

    /** اعطای یک جایزه (گردونه یا غیره) بر اساس نوع */
    private static function apply_prize( string $chat_id, object $prize ): void {
        global $wpdb;
        switch ( $prize->type ) {
            case 'credit':
                self::grant_credit( $chat_id, (int)$prize->amount, 'wheel_prize' );
                break;
            case 'config':
                // یک کد کانفیگ از انبار دعوت
                try {
                    if ( class_exists('GCS_Inventory') ) {
                        $code_row = GCS_Inventory::pop_referral_code( 0 );
                        if ( $code_row && class_exists('GRB_Bot') && method_exists('GRB_Bot','deliver_referral_reward') ) {
                            GRB_Bot::deliver_referral_reward( $chat_id, $code_row->code, '🎡 جایزه گردونه: ' . $prize->title );
                        }
                    }
                } catch ( \Throwable $e ) {}
                break;
            case 'points':
                $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->prefix}grb_ref_points SET points = points + %d WHERE chat_id=%s",
                    (int)$prize->amount, $chat_id
                ));
                break;
            case 'spin':
                $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->prefix}grb_ref_points SET spins_available = spins_available + %d WHERE chat_id=%s",
                    (int)$prize->amount, $chat_id
                ));
                break;
            case 'none':
            default:
                // پوچ
                break;
        }
    }

    /* ═══════════════════════════════════════════════════════════════
       جایزه «خسته شدم»
    ═══════════════════════════════════════════════════════════════ */
    public static function claim_tired( string $chat_id, string $choice ): array {
        global $wpdb;
        $row = self::get_row( $chat_id );

        // باید حداقل ۱ دعوت تأییدشده داشته باشد
        $confirmed = class_exists('GRB_Referral') ? GRB_Referral::count_confirmed( $chat_id ) : 0;
        if ( $confirmed < 1 ) {
            return ['ok'=>false, 'error'=>'no_invites'];
        }

        if ( $choice === 'credit' ) {
            // اعتبار = تعداد دعوت تأییدشده × مبلغ هر دعوت
            $amount = $confirmed * self::tired_credit_per_invite();
            self::grant_credit( $chat_id, $amount, 'tired_reward' );
            self::reset_progress( $chat_id );
            return ['ok'=>true, 'type'=>'credit', 'amount'=>$amount, 'invites'=>$confirmed];
        }

        // config
        try {
            $code_row = class_exists('GCS_Inventory') ? GCS_Inventory::pop_referral_code( 0 ) : null;
        } catch ( \Throwable $e ) { $code_row = null; }

        if ( ! $code_row ) {
            return ['ok'=>false, 'error'=>'no_config'];
        }
        self::reset_progress( $chat_id );
        return ['ok'=>true, 'type'=>'config', 'code'=>$code_row->code, 'invites'=>$confirmed];
    }

    /**
     * ریست پیشرفت کاربر پس از دریافت جایزه «خسته شدم»
     * دعوت‌های تأییدشده به وضعیت 'claimed' می‌روند تا دیگر شمرده نشوند،
     * ولی تاریخچه حفظ می‌شود. کاربر از صفر شروع می‌کند.
     */
    public static function reset_progress( string $chat_id ): void {
        global $wpdb;
        // دعوت‌های تأییدشده را به claimed تبدیل کن (دیگر در شمارش نمی‌آیند)
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}grb_referrals
             SET status='claimed'
             WHERE referrer_id=%s AND status='confirmed'",
            $chat_id
        ));
        // ریست فلگ‌های کانفیگ نامحدود و روبینو تا دوباره قابل کسب باشند
        $wpdb->update( $wpdb->prefix.'grb_ref_points', [
            'unlimited_claimed' => 0,
            'rubino_claimed'    => 0,
        ], ['chat_id'=>$chat_id] );
    }

    /* ═══════════════════════════════════════════════════════════════
       کمیسیون خرید زیرمجموعه
    ═══════════════════════════════════════════════════════════════ */
    public static function on_purchase( $order ): void {
        if ( ! self::is_enabled() ) return;
        if ( ! is_object($order) ) return;

        // chat_id خریدار را پیدا کن
        $buyer_id = self::resolve_buyer_chat_id( $order );
        if ( ! $buyer_id ) return;

        // معرف این خریدار کیست؟
        $referrer_id = self::get_referrer_of( $buyer_id );
        if ( ! $referrer_id ) return;

        $amount = (int) ( $order->amount ?? $order->total ?? 0 );
        if ( $amount <= 0 ) return;

        $type = self::commission_type();

        // اگر «فقط خرید اول» و خریدار قبلاً خرید کرده، کمیسیون نده
        if ( $type === 'first_only' ) {
            global $wpdb;
            $prev = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}grb_ref_commissions WHERE buyer_id=%s", $buyer_id
            ));
            if ( $prev > 0 ) return;
            $percent = self::commission_first();
        } else {
            $percent = self::commission_permanent();
        }

        if ( $percent <= 0 ) return;
        $commission = (int) floor( $amount * $percent / 100 );
        if ( $commission <= 0 ) return;

        // واریز به کیف پول معرف
        if ( class_exists('GRB_Wallet') ) {
            GRB_Wallet::credit( $referrer_id, $commission, 'referral_commission', [
                'note' => "کمیسیون {$percent}٪ خرید زیرمجموعه",
            ]);
        }

        global $wpdb;
        $wpdb->insert( $wpdb->prefix.'grb_ref_commissions', [
            'referrer_id' => $referrer_id,
            'buyer_id'    => $buyer_id,
            'order_id'    => (int)($order->id ?? 0),
            'amount'      => $commission,
            'percent'     => $percent,
        ]);
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}grb_ref_points SET commission_total = commission_total + %d WHERE chat_id=%s",
            $commission, $referrer_id
        ));

        // اعلان به معرف
        if ( class_exists('GRB_Bot') && method_exists('GRB_Bot','notify_commission') ) {
            GRB_Bot::notify_commission( $referrer_id, $commission, $percent );
        }
    }

    /** پیدا کردن chat_id خریدار از روی order گیفت‌کارت */
    private static function resolve_buyer_chat_id( $order ): string {
        global $wpdb;
        $oid = (int)($order->id ?? 0);
        if ( ! $oid ) return '';
        // جدول grb_orders ربات order_id گیفت‌کارت را به chat_id لینک می‌کند
        $chat = $wpdb->get_var( $wpdb->prepare(
            "SELECT chat_id FROM {$wpdb->prefix}grb_orders WHERE order_id=%d AND order_type='paid' LIMIT 1",
            $oid
        ));
        return $chat ?: '';
    }

    /** معرفِ یک کاربر */
    private static function get_referrer_of( string $invited_id ): string {
        global $wpdb;
        $r = $wpdb->get_var( $wpdb->prepare(
            "SELECT referrer_id FROM {$wpdb->prefix}grb_referrals WHERE invited_id=%s AND status='confirmed' LIMIT 1",
            $invited_id
        ));
        return $r ?: '';
    }

    /* ═══════════════════════════════════════════════════════════════
       رتبه‌بندی ماهانه
    ═══════════════════════════════════════════════════════════════ */
    public static function monthly_leaderboard( int $limit = 10 ): array {
        global $wpdb;
        $first = current_time('Y-m-01');
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT referrer_id, SUM(count) AS total
             FROM {$wpdb->prefix}grb_ref_daily
             WHERE invite_date >= %s
             GROUP BY referrer_id
             ORDER BY total DESC
             LIMIT %d", $first, $limit
        )) ?: [];
    }

    /** رتبه یک کاربر در ماه جاری */
    public static function user_monthly_rank( string $chat_id ): array {
        global $wpdb;
        $first = current_time('Y-m-01');
        $my = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT SUM(count) FROM {$wpdb->prefix}grb_ref_daily WHERE referrer_id=%s AND invite_date>=%s",
            $chat_id, $first
        ));
        $rank = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*)+1 FROM (
                SELECT referrer_id, SUM(count) AS total FROM {$wpdb->prefix}grb_ref_daily
                WHERE invite_date>=%s GROUP BY referrer_id HAVING total > %d
            ) t", $first, $my
        ));
        return ['count'=>$my, 'rank'=>$rank];
    }

    public static function cron_monthly_reset(): void {
        // در روز اول ماه، رتبه‌بندی ماهانه به‌طور طبیعی با فیلتر تاریخ ریست می‌شود.
        // این تابع برای آینده (مثلاً اعلام برندگان خودکار) رزرو شده است.
    }

    /* ═══════════════════════════════════════════════════════════════
       قرعه‌کشی ویژه (اجرای دستی توسط ادمین)
    ═══════════════════════════════════════════════════════════════ */
    public static function run_lottery( string $prize_desc = '' ): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT chat_id, points FROM {$wpdb->prefix}grb_ref_points WHERE points > 0"
        );
        if ( ! $rows ) {
            return ['ok'=>false, 'error'=>'no_participants'];
        }

        $total = 0;
        foreach ( $rows as $r ) $total += (int)$r->points;
        $rand = wp_rand( 1, $total );
        $acc  = 0;
        $winner = $rows[0];
        foreach ( $rows as $r ) {
            $acc += (int)$r->points;
            if ( $rand <= $acc ) { $winner = $r; break; }
        }

        $name = '';
        if ( class_exists('GRB_Database') ) {
            $u = GRB_Database::get_user( $winner->chat_id );
            $name = $u && $u->first_name ? $u->first_name : '';
        }

        $wpdb->insert( $wpdb->prefix.'grb_ref_lottery', [
            'winner_id'    => $winner->chat_id,
            'winner_name'  => $name,
            'total_points' => (int)$winner->points,
            'participants' => count($rows),
            'prize_desc'   => $prize_desc,
        ]);

        return [
            'ok'           => true,
            'winner_id'    => $winner->chat_id,
            'winner_name'  => $name,
            'winner_points'=> (int)$winner->points,
            'participants' => count($rows),
        ];
    }

    /* ═══════════════════════════════════════════════════════════════
       اکشن‌های ادمین
    ═══════════════════════════════════════════════════════════════ */
    public static function admin_menu(): void {
        add_submenu_page(
            'grb-settings',
            'سیستم دعوت پیشرفته',
            '🎁 دعوت پیشرفته',
            'manage_options',
            'grb-refplus',
            [ __CLASS__, 'render_admin' ]
        );
    }

    public static function render_admin(): void {
        if ( ! current_user_can('manage_options') ) return;
        $prizes = self::get_wheel_prizes();
        ?>
        <div class="grb-admin-wrap"><div class="grb-inner">
            <div class="grb-header">
                <div class="grb-header-icon">🎁</div>
                <div class="grb-header-title">
                    <h1>سیستم دعوت پیشرفته</h1>
                    <span>گردونه، امتیاز، قرعه‌کشی، کمیسیون و رتبه‌بندی</span>
                </div>
            </div>
            <?php if ( isset($_GET['msg']) ): ?>
                <div class="notice notice-<?php echo esc_attr($_GET['type'] ?? 'success'); ?> is-dismissible"><p><?php echo esc_html( wp_unslash($_GET['msg']) ); ?></p></div>
            <?php endif; ?>

            <div class="grb-tabs" data-target="grb-rp-tabs">
                <button class="grb-tab-btn" data-tab="settings">⚙️ تنظیمات</button>
                <button class="grb-tab-btn" data-tab="wheel">🎡 گردونه</button>
                <button class="grb-tab-btn" data-tab="lottery">🎲 قرعه‌کشی</button>
                <button class="grb-tab-btn" data-tab="leaderboard">🏆 رتبه‌بندی</button>
            </div>
            <div id="grb-rp-tabs">

            <div class="grb-tab-pane" data-pane="settings">
                <div class="grb-panel"><div class="grb-panel-body">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <?php wp_nonce_field('grb_refplus_save'); ?>
                        <input type="hidden" name="action" value="grb_refplus_save">
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                            <div class="grb-field">
                                <label>تعداد دعوت برای کانفیگ نامحدود</label>
                                <input type="number" name="unlimited_count" value="<?php echo esc_attr(self::unlimited_count()); ?>" min="1">
                            </div>
                            <div class="grb-field">
                                <label>محصول کانفیگ نامحدود (ID) — صفر = کد دعوت گیفت‌کارت</label>
                                <input type="number" name="unlimited_product" value="<?php echo esc_attr(self::unlimited_product()); ?>" min="0">
                            </div>
                            <div class="grb-field">
                                <label>تعداد دعوت برای اشتراک روبینو</label>
                                <input type="number" name="rubino_count" value="<?php echo esc_attr(self::rubino_count()); ?>" min="1">
                            </div>
                            <div class="grb-field">
                                <label>روزهای اشتراک روبینو</label>
                                <input type="number" name="rubino_days" value="<?php echo esc_attr(self::rubino_days()); ?>" min="1">
                            </div>
                            <div class="grb-field">
                                <label>امتیاز هر دعوت (برای قرعه‌کشی)</label>
                                <input type="number" name="points_per_invite" value="<?php echo esc_attr(self::points_per_invite()); ?>" min="0">
                            </div>
                            <div class="grb-field">
                                <label>شانس گردونه هر دعوت</label>
                                <input type="number" name="spins_per_invite" value="<?php echo esc_attr(self::spins_per_invite()); ?>" min="0">
                            </div>
                            <div class="grb-field">
                                <label>اعتبار جایزه «خسته شدم» به ازای هر دعوت (تومان)</label>
                                <input type="number" name="tired_credit" value="<?php echo esc_attr(self::tired_credit()); ?>" min="0">
                            </div>
                        </div>

                        <div class="grb-section-title">کمیسیون خرید زیرمجموعه</div>
                        <div class="grb-field">
                            <label>نوع کمیسیون</label>
                            <select name="commission_type">
                                <option value="permanent" <?php selected(self::commission_type(),'permanent'); ?>>درصد دائمی (روی هر خرید)</option>
                                <option value="first_only" <?php selected(self::commission_type(),'first_only'); ?>>فقط خرید اول</option>
                            </select>
                        </div>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                            <div class="grb-field">
                                <label>درصد دائمی (٪)</label>
                                <input type="number" name="commission_perm" value="<?php echo esc_attr(self::commission_permanent()); ?>" min="0" max="100">
                            </div>
                            <div class="grb-field">
                                <label>درصد خرید اول (٪)</label>
                                <input type="number" name="commission_first" value="<?php echo esc_attr(self::commission_first()); ?>" min="0" max="100">
                            </div>
                        </div>
                        <div class="grb-section-title">جوایز رتبه‌بندی ماهانه (۵ نفر برتر)</div>
                        <?php $rp = self::rank_prizes(); $medals=['🥇','🥈','🥉','🏅','🎖️']; ?>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                            <?php for ( $i=0; $i<5; $i++ ): ?>
                                <div class="grb-field">
                                    <label><?php echo $medals[$i]; ?> جایزه نفر <?php echo self::fa_num($i+1); ?></label>
                                    <input type="text" name="rank_prize_<?php echo $i; ?>" class="regular-text" value="<?php echo esc_attr($rp[$i]); ?>">
                                </div>
                            <?php endfor; ?>
                        </div>
                        <p class="description">این متن‌ها فقط نمایشی هستند و در منوی کاربر به‌عنوان جوایز نفرات برتر نشان داده می‌شوند. توزیع جایزه دستی است.</p>

                        <button type="submit" class="grb-btn grb-btn-primary" style="margin-top:14px">💾 ذخیره تنظیمات</button>
                    </form>
                </div></div>
            </div>

            <div class="grb-tab-pane" data-pane="wheel" style="display:none">
                <div class="grb-section-title">جوایز گردونه شانس</div>
                <?php foreach ( $prizes as $p ): ?>
                    <div class="grb-panel" style="margin-bottom:10px"><div class="grb-panel-body">
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
                            <?php wp_nonce_field('grb_refplus_wheel_save'); ?>
                            <input type="hidden" name="action" value="grb_refplus_wheel_save">
                            <input type="hidden" name="id" value="<?php echo (int)$p->id; ?>">
                            <div class="grb-field" style="margin:0"><label>عنوان</label><input type="text" name="title" value="<?php echo esc_attr($p->title); ?>" style="width:160px"></div>
                            <div class="grb-field" style="margin:0"><label>نوع</label>
                                <select name="type">
                                    <option value="none"   <?php selected($p->type,'none'); ?>>پوچ</option>
                                    <option value="credit" <?php selected($p->type,'credit'); ?>>اعتبار</option>
                                    <option value="config" <?php selected($p->type,'config'); ?>>کانفیگ</option>
                                    <option value="points" <?php selected($p->type,'points'); ?>>امتیاز</option>
                                    <option value="spin"   <?php selected($p->type,'spin'); ?>>شانس اضافه</option>
                                </select>
                            </div>
                            <div class="grb-field" style="margin:0"><label>مقدار</label><input type="number" name="amount" value="<?php echo (int)$p->amount; ?>" style="width:100px"></div>
                            <div class="grb-field" style="margin:0"><label>وزن (شانس)</label><input type="number" name="weight" value="<?php echo (int)$p->weight; ?>" style="width:80px" min="1"></div>
                            <div class="grb-checkbox-row" style="margin:0"><input type="checkbox" name="enabled" value="1" <?php checked((int)$p->enabled,1); ?>><label>فعال</label></div>
                            <button type="submit" class="grb-btn grb-btn-primary">💾</button>
                        </form>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:8px">
                            <?php wp_nonce_field('grb_refplus_wheel_del'); ?>
                            <input type="hidden" name="action" value="grb_refplus_wheel_del">
                            <input type="hidden" name="id" value="<?php echo (int)$p->id; ?>">
                            <button type="submit" class="grb-btn grb-btn-danger" data-confirm="حذف این جایزه؟">🗑 حذف</button>
                        </form>
                    </div></div>
                <?php endforeach; ?>

                <div class="grb-section-title">افزودن جایزه جدید</div>
                <div class="grb-panel"><div class="grb-panel-body">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
                        <?php wp_nonce_field('grb_refplus_wheel_add'); ?>
                        <input type="hidden" name="action" value="grb_refplus_wheel_add">
                        <div class="grb-field" style="margin:0"><label>عنوان</label><input type="text" name="title" placeholder="مثلاً ۵ گیگ" style="width:160px" required></div>
                        <div class="grb-field" style="margin:0"><label>نوع</label>
                            <select name="type">
                                <option value="none">پوچ</option>
                                <option value="credit">اعتبار (تومان)</option>
                                <option value="config">کانفیگ</option>
                                <option value="points">امتیاز</option>
                                <option value="spin">شانس اضافه</option>
                            </select>
                        </div>
                        <div class="grb-field" style="margin:0"><label>مقدار</label><input type="number" name="amount" value="0" style="width:100px"></div>
                        <div class="grb-field" style="margin:0"><label>وزن</label><input type="number" name="weight" value="1" style="width:80px" min="1"></div>
                        <div class="grb-checkbox-row" style="margin:0"><input type="checkbox" name="enabled" value="1" checked><label>فعال</label></div>
                        <button type="submit" class="grb-btn grb-btn-primary">➕ افزودن</button>
                    </form>
                    <p class="description" style="margin-top:10px">«وزن» احتمال نسبی برد را تعیین می‌کند. مثلاً پوچ با وزن ۵۰ و جایزه با وزن ۱۰ یعنی پوچ ۵ برابر محتمل‌تر است. «مقدار» برای اعتبار=تومان، امتیاز/شانس=تعداد.</p>
                </div></div>
            </div>

            <div class="grb-tab-pane" data-pane="lottery" style="display:none">
                <div class="grb-panel"><div class="grb-panel-header"><div class="grb-panel-icon">🎲</div><h3>برگزاری قرعه‌کشی ویژه</h3></div>
                <div class="grb-panel-body">
                    <p class="description">برنده به‌صورت تصادفی وزنی بر اساس امتیاز کاربران انتخاب می‌شود — هرکس امتیاز بیشتری دارد، شانس بردنش بیشتر است.</p>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:12px">
                        <?php wp_nonce_field('grb_refplus_run_lottery'); ?>
                        <input type="hidden" name="action" value="grb_refplus_run_lottery">
                        <div class="grb-field">
                            <label>شرح جایزه (به برنده اعلام می‌شود)</label>
                            <input type="text" name="prize_desc" class="regular-text" placeholder="مثلاً: اشتراک ۳ ماهه ویژه">
                        </div>
                        <button type="submit" class="grb-btn grb-btn-primary" data-confirm="قرعه‌کشی انجام شود؟ برنده فوراً انتخاب و مطلع می‌شود.">🎲 برگزاری قرعه‌کشی</button>
                    </form>

                    <?php
                    global $wpdb;
                    $history = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}grb_ref_lottery ORDER BY id DESC LIMIT 10");
                    if ( $history ): ?>
                        <div class="grb-section-title">تاریخچه قرعه‌کشی</div>
                        <div class="grb-table-wrap"><table class="grb-table">
                            <thead><tr><th>تاریخ</th><th>برنده</th><th>امتیاز</th><th>شرکت‌کننده</th><th>جایزه</th></tr></thead>
                            <tbody>
                            <?php foreach ($history as $h): ?>
                                <tr>
                                    <td><span class="grb-mono" style="font-size:11px"><?php echo esc_html($h->created_at); ?></span></td>
                                    <td><?php echo esc_html($h->winner_name ?: $h->winner_id); ?></td>
                                    <td><span class="grb-badge grb-badge-purple"><?php echo (int)$h->total_points; ?></span></td>
                                    <td><?php echo (int)$h->participants; ?></td>
                                    <td><?php echo esc_html($h->prize_desc); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php endif; ?>
                </div></div>
            </div>

            <div class="grb-tab-pane" data-pane="leaderboard" style="display:none">
                <div class="grb-section-title">۱۰ نفر برتر این ماه</div>
                <div class="grb-panel"><div class="grb-panel-body">
                    <?php
                    $board = self::monthly_leaderboard(10);
                    if ( ! $board ): ?>
                        <p style="color:var(--grb-text2)">هنوز دعوتی این ماه ثبت نشده.</p>
                    <?php else: ?>
                        <div class="grb-table-wrap"><table class="grb-table">
                            <thead><tr><th>رتبه</th><th>کاربر</th><th>chat_id</th><th>دعوت</th></tr></thead>
                            <tbody>
                            <?php foreach ($board as $i=>$b):
                                $name='';
                                if (class_exists('GRB_Database')) { $u=GRB_Database::get_user($b->referrer_id); $name=$u&&$u->first_name?$u->first_name:'کاربر'; }
                            ?>
                                <tr>
                                    <td><span class="grb-badge grb-badge-blue"><?php echo $i+1; ?></span></td>
                                    <td><?php echo esc_html($name); ?></td>
                                    <td><span class="grb-mono"><?php echo esc_html($b->referrer_id); ?></span></td>
                                    <td><b><?php echo (int)$b->total; ?></b></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php endif; ?>
                </div></div>
            </div>

            </div>
        </div></div>
        <?php
    }

    public static function action_save_settings(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_refplus_save');

        update_option( self::OPT_UNLIMITED_COUNT,    max(1,(int)($_POST['unlimited_count'] ?? 10)) );
        update_option( self::OPT_RUBINO_COUNT,       max(1,(int)($_POST['rubino_count'] ?? 5)) );
        update_option( self::OPT_RUBINO_DAYS,        max(1,(int)($_POST['rubino_days'] ?? 30)) );
        update_option( self::OPT_COMMISSION_TYPE,    ($_POST['commission_type'] ?? 'permanent') === 'first_only' ? 'first_only' : 'permanent' );
        update_option( self::OPT_COMMISSION_PERMANENT, max(0,(int)($_POST['commission_perm'] ?? 5)) );
        update_option( self::OPT_COMMISSION_FIRST,   max(0,(int)($_POST['commission_first'] ?? 10)) );
        update_option( self::OPT_POINTS_PER_INVITE,  max(0,(int)($_POST['points_per_invite'] ?? 1)) );
        update_option( self::OPT_SPINS_PER_INVITE,   max(0,(int)($_POST['spins_per_invite'] ?? 1)) );
        update_option( self::OPT_UNLIMITED_PRODUCT,  max(0,(int)($_POST['unlimited_product'] ?? 0)) );
        update_option( self::OPT_TIRED_CREDIT,       max(0,(int)($_POST['tired_credit'] ?? 20000)) );

        // جوایز رتبه ماهانه (۵ تایی)
        $rank = [];
        for ( $i=0; $i<5; $i++ ) {
            $rank[$i] = sanitize_text_field( wp_unslash($_POST['rank_prize_'.$i] ?? '') );
        }
        update_option( self::OPT_RANK_PRIZES, wp_json_encode($rank) );

        self::redirect('✅ تنظیمات ذخیره شد', 'success');
    }

    public static function action_wheel_add(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_refplus_wheel_add');
        global $wpdb;
        $wpdb->insert( $wpdb->prefix.'grb_ref_wheel_prizes', [
            'title'   => sanitize_text_field( wp_unslash($_POST['title'] ?? '') ),
            'type'    => sanitize_text_field( $_POST['type'] ?? 'none' ),
            'amount'  => (int)($_POST['amount'] ?? 0),
            'weight'  => max(1,(int)($_POST['weight'] ?? 1)),
            'enabled' => ! empty($_POST['enabled']) ? 1 : 0,
        ]);
        self::redirect('✅ جایزه گردونه اضافه شد', 'success');
    }

    public static function action_wheel_save(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_refplus_wheel_save');
        global $wpdb;
        $id = (int)($_POST['id'] ?? 0);
        if ( $id ) {
            $wpdb->update( $wpdb->prefix.'grb_ref_wheel_prizes', [
                'title'   => sanitize_text_field( wp_unslash($_POST['title'] ?? '') ),
                'type'    => sanitize_text_field( $_POST['type'] ?? 'none' ),
                'amount'  => (int)($_POST['amount'] ?? 0),
                'weight'  => max(1,(int)($_POST['weight'] ?? 1)),
                'enabled' => ! empty($_POST['enabled']) ? 1 : 0,
            ], ['id'=>$id]);
        }
        self::redirect('✅ جایزه ذخیره شد', 'success');
    }

    public static function action_wheel_delete(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_refplus_wheel_del');
        global $wpdb;
        $wpdb->delete( $wpdb->prefix.'grb_ref_wheel_prizes', ['id'=>(int)($_POST['id'] ?? 0)] );
        self::redirect('جایزه حذف شد', 'success');
    }

    public static function action_run_lottery(): void {
        if ( ! current_user_can('manage_options') ) wp_die('Forbidden');
        check_admin_referer('grb_refplus_run_lottery');
        $desc = sanitize_text_field( wp_unslash($_POST['prize_desc'] ?? '') );
        $res = self::run_lottery( $desc );
        if ( empty($res['ok']) ) {
            self::redirect('❌ شرکت‌کننده‌ای برای قرعه‌کشی وجود ندارد', 'error');
        }
        // اعلان به برنده
        if ( class_exists('GRB_Bot') && method_exists('GRB_Bot','notify_lottery_winner') ) {
            GRB_Bot::notify_lottery_winner( $res['winner_id'], $desc, $res['winner_points'] );
        }
        $name = $res['winner_name'] ?: $res['winner_id'];
        self::redirect("🎊 برنده قرعه‌کشی: {$name} (با {$res['winner_points']} امتیاز از {$res['participants']} شرکت‌کننده)", 'success');
    }

    private static function redirect( string $msg, string $type='info' ): void {
        wp_safe_redirect( add_query_arg([
            'page'=>'grb-refplus', 'msg'=>urlencode($msg), 'type'=>$type,
        ], admin_url('admin.php')) );
        exit;
    }
}
