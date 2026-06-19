<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupSettings — تنظیمات مستقل برای هر گروه
 *
 * • ذخیره‌ی key/value (JSON) برای هر گروه
 * • فعال/غیرفعال کردن هر قابلیت به‌صورت جداگانه
 * • پشتیبان‌گیری، بازیابی و انتقال تنظیمات بین گروه‌ها
 * • تنظیمات با زبان طبیعی («ضد لینک فعال شود» و …)
 */
class GRB_GroupSettings {

    const OPT_DB_READY = 'grb_gm_pro_db_ready';

    /** کلیدهای بولی قابلیت‌ها + مقدار پیش‌فرض */
    public static function feature_defaults(): array {
        return [
            // ضد اسپم
            'anti_link'        => 0,  // حذف لینک‌های غیرمجاز
            'anti_username'    => 0,  // حذف @یوزرنیم
            'anti_forward'     => 0,  // ضد فوروارد
            'anti_flood'       => 0,  // ضد فلود (محدودیت پیام در بازه)
            'anti_duplicate'   => 0,  // ضد پیام تکراری
            'anti_words'       => 0,  // فیلتر کلمات ممنوعه
            'anti_phone'       => 0,  // حذف شماره تماس
            'anti_ad'          => 0,  // حذف شناسه/متن تبلیغاتی
            'lock_photo'       => 0,
            'lock_video'       => 0,
            'lock_file'        => 0,
            'lock_sticker'     => 0,
            'lock_gif'         => 0,
            'lock_voice'       => 0,
            'suspicious_guard' => 0,  // تشخیص حساب‌های مشکوک

            // اعضا
            'welcome_enabled'  => 0,
            'leave_enabled'    => 0,
            'rules_on_join'    => 0,
            'captcha_enabled'  => 0,

            // ابزار
            'admins_only'      => 0,  // حالت فقط مدیران
            'quiet_enabled'    => 0,  // قفل گروه در ساعات مشخص
            'autoreply_enabled'=> 1,

            // تعامل و آمار
            'xp_enabled'       => 1,
            'stats_enabled'    => 1,
            'games_enabled'    => 1,  // بازی‌های گروهی (حقیقت‌جرات/نبردکلمات/حدس‌ایموجی)
            // هوش مصنوعی
            'ai_enabled'       => 0,  // پاسخ با * در انتهای پیام (پیش‌فرض خاموش — فقط با فعال‌سازی مدیر)
            'ai_moderator'     => 0,  // ناظر هوشمند پیام‌ها
            'ai_faq'           => 1,  // پاسخ به سؤالات متداول
            'nl_settings'      => 1,  // تنظیمات با زبان طبیعی

            // دستیار هوشمند (ریپلای/منشن) و یادگیری
            'brain_enabled'    => 1,  // پاسخ‌گویی با ریپلای روی پیام ربات یا منشن
            'brain_web'        => 1,  // جستجوی خودکار در وب
            'brain_learn'      => 1,  // یادگیری از مکالمات گروه
            'brain_noai_reply' => '', // پاسخ پیش‌فرض هنگام ریپلای روی ربات وقتی چیزی یاد نگرفته (بدون AI)

            // پاسخ‌گوی هوشمند الگویی (جوک/فال/پیشنهاد/بازی‌های حرفی و …)
            'smartchat_enabled'=> 0,  // پاسخ به الگوهای سرگرمی در گروه (پیش‌فرض خاموش)
            'smartchat_sass'   => 1,  // لحنِ طنز/شوخ در پاسخ‌ها

            // دانلودر
            'rubino_dl'        => 1,  // روبینو دانلودر داخل گروه
            'gif_enabled'      => 1,  // ساختِ گیفِ متحرک از متن («گیف <متن>»)

            // لاگ
            'log_enabled'      => 1,

            // ───────── 🆕 قابلیت‌های جدیدِ مدیریت گروه (همه پیش‌فرض خاموش) ─────────
            // تحلیل و نظارت پیشرفته
            'mood_track'       => 0,  // تحلیل جو گروه (کلمات مثبت/منفی + تنش)
            'tension_alert'    => 0,  // تشخیص دعوا/تنش و هشدار به مدیران
            // رویدادها
            'weekly_league'    => 0,  // لیگ هفتگی با ریست خودکار
            'top_daily'        => 0,  // اعلامِ فعال‌ترین عضوِ روز
            'top_weekly'       => 0,  // اعلامِ فعال‌ترین عضوِ هفته
            'missions_enabled' => 0,  // مأموریت‌های گروهی روزانه
            'contests_enabled' => 0,  // مسابقاتِ زمان‌بندی‌شده‌ی روزانه
            'weekly_report'    => 0,  // گزارش هفتگیِ خودکار به مدیران
            // حالت‌ها
            'slow_mode'        => 0,  // حالت بحث (فاصله بین پیام‌های هر کاربر)
            'smart_silence'    => 0,  // سکوت هوشمند هنگام شلوغیِ بیش از حد
            'guest_mode'       => 0,  // محدودیتِ موقتِ اعضای تازه‌وارد
            'invite_gate'      => 0,  // اجبارِ دعوتِ عضو برای اجازه‌ی چت
            // 🆕 عضویت اجباری (نمایشی) — چون روبیکا بررسیِ عضویت در کانال را برای ربات پشتیبانی نمی‌کند،
            // این حالت پیام را حذف نمی‌کند؛ فقط پیامِ عضویت را تا چند بار برای هر کاربر نمایش می‌دهد و سپس محدودیت برداشته می‌شود.
            'force_join'       => 0,
        ];
    }

    /** مقادیر عددی/متنی + پیش‌فرض */
    public static function value_defaults(): array {
        return [
            'warn_limit'        => 3,            // تعداد اخطار مجاز
            'warn_action'       => 'mute',       // mute | ban
            'warn_mute_minutes' => 60,
            'flood_count'       => 5,            // n پیام
            'flood_seconds'     => 10,           // در n ثانیه
            'flood_mute_minutes'=> 10,
            'dup_window'        => 60,           // ثانیه برای پیام تکراری
            'quiet_from'        => 23,           // ساعت شروع سکوت
            'quiet_to'          => 7,            // ساعت پایان
            'welcome_text'      => "👋 سلام {name} عزیز!\nبه گروه {group} خوش آمدی 🌹",
            'welcome_file_id'   => '',           // تصویر خوشامد (اختیاری)
            'leave_text'        => "👋 {name} گروه را ترک کرد.",
            'rules_text'        => '',
            'banned_words'      => [],           // آرایه‌ی کلمات
            'auto_replies'      => [],           // [ 'کلید' => 'پاسخ' ]
            'faq'               => [],           // [ ['q'=>..,'a'=>..], ... ]
            'titles'            => [],           // [ guid => 'عنوان' ]
            'lottery'           => null,         // ['active'=>bool,'prize'=>str,'users'=>[]]
            'log_chat'          => '',           // chat_id برای ارسال زنده‌ی لاگ‌ها (اختیاری)

            // ───────── 🆕 مقادیرِ قابلیت‌های جدید ─────────
            'slow_seconds'      => 60,           // حالت بحث: فاصله‌ی مجاز بین پیام‌ها (ثانیه)
            'silence_threshold' => 25,           // سکوت هوشمند: پیام در ۳۰ ثانیه برای فعال‌شدن
            'silence_cooldown'  => 60,           // سکوت هوشمند: مدتِ قفل (ثانیه)
            'guest_hours'       => 24,           // حالت مهمان: مدتِ مهمان‌بودنِ عضوِ جدید (ساعت)
            'guest_no_link'     => 1,            // مهمان: ممنوعیتِ لینک
            'guest_no_media'    => 1,            // مهمان: ممنوعیتِ رسانه
            'guest_msg_limit'   => 0,            // مهمان: سقفِ پیامِ روزانه (۰ = نامحدود)
            'mission_msg_target'=> 100,          // مأموریت: هدفِ پیامِ روزانه
            'mission_reward_xp' => 50,           // مأموریت: جایزه‌ی XP
            'contest_hour'      => 21,           // مسابقه: ساعتِ اجرای روزانه (۰–۲۳)
            'contest_questions' => [],           // مسابقه: سوالاتِ سفارشی ["سوال | گزینه | گزینه", …]
            'league_last_week'  => '',           // داخلی: آخرین هفته‌ی اعلامِ لیگ
            'top_last_day'      => '',           // داخلی
            'top_last_week'     => '',           // داخلی
            'invite_gate_count' => 2,            // 🆕 تعدادِ دفعاتِ نمایشِ پیامِ دعوت (نمایشی)؛ سپس محدودیت برداشته می‌شود
            'invite_gate_scope' => 'new',        // 'new' = فقط تازه‌واردها | 'all' = همه‌ی غیرمدیرها
            'invite_gate_since' => '',           // داخلی: زمانِ فعال‌شدنِ قانون (برای حالتِ new)
            'invite_gate_text'  => '',           // 🆕 متنِ سفارشیِ پیامِ دعوت (خالی = پیش‌فرض)؛ {name} پشتیبانی می‌شود

            // 🆕 عضویت اجباری (نمایشی)
            'force_join_count'  => 2,            // تعدادِ دفعاتِ نمایشِ پیام برای هر کاربر (سپس محدودیت برداشته می‌شود)
            'force_join_channel'=> '',           // یوزرنیم/لینکِ کانال (برای ساختِ خودکارِ متن؛ اختیاری)
            'force_join_text'   => '',           // متنِ سفارشیِ پیام (خالی = متنِ پیش‌فرض)؛ {name} و {channel} پشتیبانی می‌شوند
        ];
    }

    /* ───────────────────────── نصب جداول ───────────────────────── */

    public static function init(): void {
        if ( get_option( self::OPT_DB_READY ) === GRB_VERSION ) return;
        self::install_tables();
        update_option( self::OPT_DB_READY, GRB_VERSION, false );
    }

    public static function install_tables(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $p = $wpdb->prefix;

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_group_settings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            skey VARCHAR(80) NOT NULL,
            svalue LONGTEXT,
            updated_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_setting (group_chat_id, skey)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_group_violations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            user_guid VARCHAR(80) NOT NULL,
            vtype VARCHAR(20) NOT NULL,
            reason VARCHAR(500) DEFAULT '',
            admin_guid VARCHAR(80) DEFAULT '',
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY g_u (group_chat_id, user_guid),
            KEY u (user_guid)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_group_restrictions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            user_guid VARCHAR(80) NOT NULL,
            rtype VARCHAR(10) NOT NULL,
            reason VARCHAR(500) DEFAULT '',
            admin_guid VARCHAR(80) DEFAULT '',
            expires_at DATETIME DEFAULT NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY g_u_a (group_chat_id, user_guid, active)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_group_actions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            admin_guid VARCHAR(80) NOT NULL,
            action VARCHAR(40) NOT NULL,
            target_guid VARCHAR(80) DEFAULT '',
            payload TEXT,
            undone TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY g (group_chat_id)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_group_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            event VARCHAR(40) NOT NULL,
            user_guid VARCHAR(80) DEFAULT '',
            payload TEXT,
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY g_e (group_chat_id, event),
            KEY created_at (created_at)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_group_messages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            message_id VARCHAR(40) NOT NULL,
            sender_guid VARCHAR(80) NOT NULL,
            text_hash CHAR(32) DEFAULT '',
            body TEXT,
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY g_m (group_chat_id, message_id),
            KEY g_s (group_chat_id, sender_guid),
            KEY created_at (created_at)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_group_activity (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            user_guid VARCHAR(80) NOT NULL,
            day DATE NOT NULL,
            msg_count INT UNSIGNED NOT NULL DEFAULT 0,
            xp INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY g_u_d (group_chat_id, user_guid, day),
            KEY g_d (group_chat_id, day)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_group_hours (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            day DATE NOT NULL,
            hour TINYINT UNSIGNED NOT NULL,
            msg_count INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY g_d_h (group_chat_id, day, hour)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_group_members (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            user_guid VARCHAR(80) NOT NULL,
            first_name VARCHAR(120) DEFAULT '',
            username VARCHAR(80) DEFAULT '',
            joined_at DATETIME DEFAULT NULL,
            last_seen DATETIME DEFAULT NULL,
            birthday VARCHAR(20) DEFAULT '',
            captcha_pending TINYINT(1) NOT NULL DEFAULT 0,
            captcha_answer VARCHAR(10) DEFAULT '',
            suspicious TINYINT(1) NOT NULL DEFAULT 0,
            invites_count INT UNSIGNED NOT NULL DEFAULT 0,
            force_join_shown INT UNSIGNED NOT NULL DEFAULT 0,
            invite_gate_shown INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY g_u (group_chat_id, user_guid),
            KEY g_seen (group_chat_id, last_seen)
        ) {$charset};");

        // 🆕 جوِ روزانه‌ی گروه (تحلیل جو — شمارشِ مثبت/منفی/تنش)
        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_group_mood (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            day DATE NOT NULL,
            msg INT UNSIGNED NOT NULL DEFAULT 0,
            pos INT UNSIGNED NOT NULL DEFAULT 0,
            neg INT UNSIGNED NOT NULL DEFAULT 0,
            conflict INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY g_d (group_chat_id, day)
        ) {$charset};");

        // 🆕 لاگِ مأموریت‌های انجام‌شده (جلوگیری از اعطای تکراری)
        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_group_mission_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            user_guid VARCHAR(80) NOT NULL,
            day DATE NOT NULL,
            kind VARCHAR(30) NOT NULL DEFAULT 'daily_msg',
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY g_u_d_k (group_chat_id, user_guid, day, kind)
        ) {$charset};");

        // پایگاه دانش سراسری دستیار هوشمند (مشترک بین همه‌ی گروه‌ها)
        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_brain_knowledge (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) DEFAULT '',
            question VARCHAR(500) NOT NULL,
            norm_q VARCHAR(500) NOT NULL,
            keywords VARCHAR(500) DEFAULT '',
            answer TEXT,
            source VARCHAR(20) NOT NULL DEFAULT 'learned',
            uses INT UNSIGNED NOT NULL DEFAULT 0,
            score INT NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT NULL,
            updated_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY norm_q (norm_q(191)),
            KEY source (source),
            KEY score (score)
        ) {$charset};");

        // اصطلاحات/کلمات رایج هر گروه (برای لحن طبیعی پاسخ‌ها)
        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_brain_phrases (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            phrase VARCHAR(100) NOT NULL,
            cnt INT UNSIGNED NOT NULL DEFAULT 1,
            updated_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY g_p (group_chat_id, phrase(60)),
            KEY g_cnt (group_chat_id, cnt)
        ) {$charset};");

        // پاسخ‌های یادگرفته‌شده از ریپلای‌های اعضا (پیامِ اصلی ← ریپلای)
        // برای پاسخ‌دهیِ بدونِ هوش مصنوعی هنگام ریپلای روی پیام ربات
        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_brain_replies (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) DEFAULT '',
            norm_trigger VARCHAR(255) NOT NULL,
            trigger_text VARCHAR(500) DEFAULT '',
            reply_text TEXT,
            cnt INT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME DEFAULT NULL,
            updated_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY norm_trigger (norm_trigger(191)),
            KEY g (group_chat_id),
            KEY cnt (cnt)
        ) {$charset};");
    }

    /* ───────────────────────── خواندن/نوشتن ───────────────────────── */

    private static function tbl(): string { global $wpdb; return $wpdb->prefix . 'grb_group_settings'; }

    /** کش درون‌درخواستی تنظیمات گروه‌ها */
    private static array $cache = [];

    /** همه‌ی تنظیمات گروه (با پیش‌فرض‌ها merge می‌شود) */
    public static function all( string $chat_id ): array {
        if ( isset( self::$cache[ $chat_id ] ) ) return self::$cache[ $chat_id ];

        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT skey, svalue FROM " . self::tbl() . " WHERE group_chat_id=%s", $chat_id
        ), ARRAY_A );

        $stored = [];
        foreach ( (array) $rows as $r ) {
            $stored[ $r['skey'] ] = json_decode( (string) $r['svalue'], true );
        }
        $merged = array_merge( self::feature_defaults(), self::value_defaults(), $stored );
        self::$cache[ $chat_id ] = $merged;
        return $merged;
    }

    public static function get( string $chat_id, string $key, $default = null ) {
        $all = self::all( $chat_id );
        if ( array_key_exists( $key, $all ) ) return $all[ $key ];
        return $default;
    }

    public static function set( string $chat_id, string $key, $value ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO " . self::tbl() . " (group_chat_id, skey, svalue, updated_at)
             VALUES (%s,%s,%s,%s)
             ON DUPLICATE KEY UPDATE svalue=VALUES(svalue), updated_at=VALUES(updated_at)",
            $chat_id, $key, wp_json_encode( $value ), current_time('mysql')
        ) );
        // باطل کردن کش استاتیک
        self::flush_cache();
    }

    public static function flush_cache(): void {
        self::$cache = [];
    }

    public static function is_on( string $chat_id, string $feature ): bool {
        return (int) self::get( $chat_id, $feature, 0 ) === 1;
    }

    public static function toggle( string $chat_id, string $feature, bool $on ): void {
        self::set( $chat_id, $feature, $on ? 1 : 0 );
    }

    /* ───────────────────────── پشتیبان‌گیری/بازیابی/انتقال ───────────────────────── */

    /** خروجی پشتیبان به‌صورت کد base64 کوتاه */
    public static function export( string $chat_id ): string {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT skey, svalue FROM " . self::tbl() . " WHERE group_chat_id=%s", $chat_id
        ), ARRAY_A );
        $data = [];
        foreach ( (array) $rows as $r ) $data[ $r['skey'] ] = json_decode( (string) $r['svalue'], true );
        $json = wp_json_encode( [ 'v' => 1, 'data' => $data ] );
        return 'GRBGS:' . base64_encode( $json );
    }

    /** بازیابی از کد پشتیبان؛ true در صورت موفقیت */
    public static function import( string $chat_id, string $code ): bool {
        $code = trim( $code );
        if ( strpos( $code, 'GRBGS:' ) !== 0 ) return false;
        $json = base64_decode( substr( $code, 6 ), true );
        if ( $json === false ) return false;
        $arr = json_decode( $json, true );
        if ( ! is_array( $arr ) || empty( $arr['data'] ) || ! is_array( $arr['data'] ) ) return false;

        $known = array_merge( self::feature_defaults(), self::value_defaults() );
        foreach ( $arr['data'] as $k => $v ) {
            if ( ! array_key_exists( $k, $known ) ) continue; // فقط کلیدهای شناخته‌شده
            self::set( $chat_id, $k, $v );
        }
        return true;
    }

    /** کپی تنظیمات از گروهی به گروه دیگر */
    public static function copy_to( string $from_chat_id, string $to_chat_id ): bool {
        $code = self::export( $from_chat_id );
        return self::import( $to_chat_id, $code );
    }

    /* ───────────────────────── تنظیمات با زبان طبیعی ───────────────────────── */

    /** نگاشت عبارت‌های فارسی → کلید قابلیت */
    public static function nl_feature_map(): array {
        return [
            'ضد لینک'        => 'anti_link',     'قفل لینک'      => 'anti_link',
            'ضد یوزرنیم'     => 'anti_username', 'قفل یوزرنیم'   => 'anti_username',
            'ضد فوروارد'     => 'anti_forward',  'ضد فروارد'     => 'anti_forward', 'قفل فروارد' => 'anti_forward',
            'ضد فلود'        => 'anti_flood',    'ضد اسپم'       => 'anti_flood',
            'ضد تکرار'       => 'anti_duplicate',
            'فیلتر کلمات'    => 'anti_words',    'کلمات ممنوعه'  => 'anti_words',
            'ضد شماره'       => 'anti_phone',    'قفل شماره'     => 'anti_phone',
            'ضد تبلیغ'       => 'anti_ad',       'ضد تبلیغات'    => 'anti_ad',
            'قفل عکس'        => 'lock_photo',    'قفل تصویر'     => 'lock_photo',
            'قفل ویدئو'      => 'lock_video',    'قفل ویدیو'     => 'lock_video', 'قفل فیلم' => 'lock_video',
            'قفل فایل'       => 'lock_file',
            'قفل استیکر'     => 'lock_sticker',
            'قفل گیف'        => 'lock_gif',
            'قفل ویس'        => 'lock_voice',    'قفل صدا'       => 'lock_voice',
            'ضد ربات'        => 'captcha_enabled','کپچا'          => 'captcha_enabled',
            'خوشامد'         => 'welcome_enabled','خوش آمد'       => 'welcome_enabled', 'پیام خوشامدگویی' => 'welcome_enabled', 'پیام خوشامد' => 'welcome_enabled',
            'پیام خروج'      => 'leave_enabled',
            'قوانین برای اعضای جدید' => 'rules_on_join', 'نمایش قوانین' => 'rules_on_join',
            'حالت مدیران'    => 'admins_only',   'فقط مدیران'    => 'admins_only',
            'ساعت سکوت'      => 'quiet_enabled', 'قفل شبانه'     => 'quiet_enabled',
            'پاسخ خودکار'    => 'autoreply_enabled',
            'امتیازدهی'      => 'xp_enabled',    'سیستم امتیاز'  => 'xp_enabled',
            'آمار'           => 'stats_enabled',
            'هوش مصنوعی'     => 'ai_enabled',
            'ناظر هوشمند'    => 'ai_moderator',  'هوش مصنوعی ناظر' => 'ai_moderator',
            'سوالات متداول'  => 'ai_faq',        'سؤالات متداول' => 'ai_faq',
            'دانلودر'        => 'rubino_dl',     'روبینو دانلودر' => 'rubino_dl',
            'گزارش'          => 'log_enabled',   'لاگ'           => 'log_enabled',
            'حساب مشکوک'     => 'suspicious_guard','ضد حساب مشکوک' => 'suspicious_guard',
            'دستیار هوشمند'  => 'brain_enabled', 'پاسخگوی هوشمند' => 'brain_enabled',
            'جستجوی وب'      => 'brain_web',     'جستجو در اینترنت' => 'brain_web',
            'یادگیری'        => 'brain_learn',   'سیستم یادگیری' => 'brain_learn',
        ];
    }

    /**
     * تلاش برای اجرای دستور زبان طبیعی مثل «ضد لینک فعال شود».
     * خروجی: null (تشخیص نداد) یا متن پاسخ.
     */
    public static function try_natural_language( string $chat_id, string $text ): ?string {
        if ( ! self::is_on( $chat_id, 'nl_settings' ) ) return null;

        $t = trim( $text );
        if ( mb_strlen( $t ) > 60 ) return null;

        $on  = preg_match( '/(فعال|روشن|باز)\s*(شود|شه|کن|بشه|گردد)?$/u', $t );
        $off = preg_match( '/(غیرفعال|غیر فعال|خاموش|بسته)\s*(شود|شه|کن|بشه|گردد)?$/u', $t );
        if ( ! $on && ! $off ) return null;

        foreach ( self::nl_feature_map() as $phrase => $key ) {
            if ( mb_stripos( $t, $phrase ) !== false ) {
                self::toggle( $chat_id, $key, (bool) $on );
                $label = $phrase;
                return $on ? "✅ «{$label}» فعال شد." : "❌ «{$label}» غیرفعال شد.";
            }
        }
        return null;
    }

    /** متن «تنظیمات» — وضعیت کامل همه‌ی قابلیت‌ها */
    public static function status_text( string $chat_id ): string {
        $s   = self::all( $chat_id );
        $on  = '✅'; $off = '❌';
        $f   = function( $k ) use ( $s, $on, $off ) { return ( (int)($s[$k] ?? 0) === 1 ) ? $on : $off; };

        return "⚙️ تنظیمات گروه\n"
             . "━━━━━━━━━━━━━━━━\n"
             . "🚫 ضد اسپم:\n"
             . "{$f('anti_link')} ضد لینک  {$f('anti_username')} ضد یوزرنیم\n"
             . "{$f('anti_forward')} ضد فوروارد  {$f('anti_flood')} ضد فلود\n"
             . "{$f('anti_duplicate')} ضد تکرار  {$f('anti_words')} فیلتر کلمات\n"
             . "{$f('anti_phone')} ضد شماره  {$f('anti_ad')} ضد تبلیغ\n"
             . "{$f('suspicious_guard')} ضد حساب مشکوک\n"
             . "━━━━━━━━━━━━━━━━\n"
             . "🖼 قفل مدیا:\n"
             . "{$f('lock_photo')} عکس  {$f('lock_video')} ویدئو  {$f('lock_file')} فایل\n"
             . "{$f('lock_sticker')} استیکر  {$f('lock_gif')} گیف  {$f('lock_voice')} ویس\n"
             . "━━━━━━━━━━━━━━━━\n"
             . "👋 اعضا:\n"
             . "{$f('welcome_enabled')} خوشامد  {$f('leave_enabled')} پیام خروج\n"
             . "{$f('rules_on_join')} قوانین برای جدیدها  {$f('captcha_enabled')} کپچا\n"
             . "━━━━━━━━━━━━━━━━\n"
             . "🛠 ابزار:\n"
             . "{$f('admins_only')} فقط مدیران  {$f('quiet_enabled')} ساعت سکوت ({$s['quiet_from']}–{$s['quiet_to']})\n"
             . "{$f('autoreply_enabled')} پاسخ خودکار\n"
             . "━━━━━━━━━━━━━━━━\n"
             . "🏆 تعامل: {$f('xp_enabled')} امتیازدهی  {$f('stats_enabled')} آمار\n"
             . "🤖 هوش مصنوعی: {$f('ai_enabled')} پاسخ‌گویی  {$f('ai_moderator')} ناظر  {$f('ai_faq')} FAQ\n"
             . "🎬 {$f('rubino_dl')} روبینو دانلودر    📋 {$f('log_enabled')} گزارش‌ها\n"
             . "━━━━━━━━━━━━━━━━\n"
             . "⚠️ اخطار مجاز: {$s['warn_limit']} | فلود: {$s['flood_count']} پیام / {$s['flood_seconds']} ثانیه\n"
             . "برای تغییر کافی است بنویسید: «ضد لینک فعال شود» و …";
    }
}
