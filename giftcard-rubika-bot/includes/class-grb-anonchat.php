<?php
/**
 * GRB_AnonChat — چت ناشناس کاربران ربات
 *
 * قابلیت‌ها:
 *  • چت شانسی: اتصال تصادفی دو کاربر (با اولویت علایق مشترک) — به‌صورت چت عادی
 *  • چت با لینک/کد دعوت: کاربر کد می‌سازد و برای دوستش می‌فرستد (کد بدون خط تیره و قابل کپی)
 *  • چت گروهی (۲ تا ۱۰ نفر)
 *  • پایان چت / چت جدید / بازگشت به آخرین هم‌صحبت
 *  • آمار گفتگو: مدت زمان + تعداد پیام‌های ردوبدل‌شده
 *  • پروفایل (کاملاً اختیاری): نام، نام کاربری، جنسیت، سن، استان/شهر، علایق — تکمیل آن اجباری نیست
 *  • مسدودسازی کاربر مزاحم
 *  • ریله‌ی متن، عکس، ویس، گیف و استیکر بین طرفین
 *  • درخواست دوستی + تبدیل به چت عادی (دیدن پروفایل) با رضایت دو طرف
 *  • هشدار خودکار درباره‌ی ارسال اطلاعات شخصی (شماره/لینک/آیدی)
 *  • ذخیره‌ی پیام‌ها و یادگیریِ جفت‌های پیام↔پاسخ برای پاسخ‌گویی بهتر در گروه‌ها
 *  • ضدفلاد ساده + پایان خودکار گفتگوهای رهاشده
 *
 * نکته‌ی محرمانگی: در پیام شروع چت به کاربران اعلام می‌شود که گفتگوها
 * برای بهبود پاسخ‌گویی ربات ذخیره می‌شوند.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_AnonChat {

    const OPT_ENABLED  = 'grb_anonchat_enabled';
    const OPT_DB_READY = 'grb_anonchat_db_ready';

    /** برچسب‌های دکمه‌های متنیِ داخل چت → اکشن داخلی */
    private static function chat_labels(): array {
        return [
            '⏹ پایان چت'            => 'end',
            'پایان چت'              => 'end',
            '📊 آمار چت'            => 'stats',
            'آمار چت'               => 'stats',
            '👤 دیدن پروفایل'       => 'viewprofile',
            'دیدن پروفایل'          => 'viewprofile',
            '🤝 درخواست دوستی'      => 'friend',
            'درخواست دوستی'         => 'friend',
            '🔓 تبدیل به چت عادی'   => 'reveal',
            'تبدیل به چت عادی'      => 'reveal',
            '⛔ مسدود کردن'         => 'block',
            'مسدود کردن'            => 'block',
            '🔗 لینک دعوت گروه'     => 'grouplink',
            'لینک دعوت گروه'        => 'grouplink',
            '🚪 خروج از گروه'       => 'end',
            'خروج از گروه'          => 'end',
        ];
    }

    /** برچسب‌های منوی ناشناس (وقتی دکمه‌ها متنی هستند) */
    private static function menu_labels(): array {
        return [
            '🎭 چت ناشناس'          => 'menu',
            'چت ناشناس'             => 'menu',
            '🎲 چت شانسی'           => 'rand',
            '👥 چت گروهی'            => 'group',
            '👥 چت ناشناس (۲ تا ۶ نفره)' => 'group',
            'چت ناشناس گروهی'       => 'group',
            '🔗 چت ناشناس'           => 'mylink',
            '🔗 لینک دعوت به چت ناشناس' => 'mylink',
            'لینک دعوت به چت ناشناس'   => 'mylink',
            '🔗 لینک دعوت من'       => 'mylink',
            '🎟 ورود با کد دعوت'    => 'entercode',
            '👤 پروفایل من'         => 'profile',
            '🤝 دوستان من'          => 'friends',
            '🔄 بازگشت به چت قبلی'  => 'rejoin',
        ];
    }

    /* ───────────────────────── نصب و فعال‌بودن ───────────────────────── */

    public static function is_enabled(): bool {
        return get_option( self::OPT_ENABLED, '1' ) !== '0';
    }

    public static function init(): void {
        if ( get_option( self::OPT_DB_READY ) === GRB_VERSION ) return;
        self::install_tables();
        update_option( self::OPT_DB_READY, GRB_VERSION, false );
    }

    private static function t( string $name ): string {
        global $wpdb; return $wpdb->prefix . 'grb_anon_' . $name;
    }

    public static function install_tables(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $p = $wpdb->prefix;

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_anon_profiles (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id VARCHAR(80) NOT NULL,
            name VARCHAR(120) DEFAULT '',
            username VARCHAR(80) DEFAULT '',
            gender VARCHAR(10) DEFAULT '',
            age_range VARCHAR(20) DEFAULT '',
            city VARCHAR(80) DEFAULT '',
            interests TEXT,
            last_peer VARCHAR(80) DEFAULT '',
            last_session BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT NULL,
            updated_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY chat (chat_id)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_anon_sessions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            kind VARCHAR(12) NOT NULL DEFAULT 'random',
            status VARCHAR(12) NOT NULL DEFAULT 'active',
            capacity TINYINT UNSIGNED NOT NULL DEFAULT 2,
            revealed TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT NULL,
            started_at DATETIME DEFAULT NULL,
            ended_at DATETIME DEFAULT NULL,
            last_msg_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY status_kind (status, kind)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_anon_members (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            session_id BIGINT UNSIGNED NOT NULL,
            chat_id VARCHAR(80) NOT NULL,
            label VARCHAR(30) DEFAULT '',
            msg_count INT UNSIGNED NOT NULL DEFAULT 0,
            joined_at DATETIME DEFAULT NULL,
            left_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY s_c (session_id, chat_id),
            KEY chat (chat_id, left_at)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_anon_queue (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id VARCHAR(80) NOT NULL,
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY chat (chat_id)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_anon_invites (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(20) NOT NULL,
            owner VARCHAR(80) NOT NULL,
            kind VARCHAR(10) NOT NULL DEFAULT 'p2p',
            session_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            used_by VARCHAR(80) DEFAULT '',
            status VARCHAR(10) NOT NULL DEFAULT 'open',
            created_at DATETIME DEFAULT NULL,
            used_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY code (code),
            KEY owner (owner, status)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_anon_blocks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            blocker VARCHAR(80) NOT NULL,
            blocked VARCHAR(80) NOT NULL,
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY pair (blocker, blocked),
            KEY blocked (blocked)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_anon_reports (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            session_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            reporter VARCHAR(80) NOT NULL,
            reported VARCHAR(80) NOT NULL,
            reason VARCHAR(300) DEFAULT '',
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY reported (reported)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_anon_friends (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            a_chat VARCHAR(80) NOT NULL,
            b_chat VARCHAR(80) NOT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'accepted',
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY pair (a_chat, b_chat)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_anon_favorites (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            owner VARCHAR(80) NOT NULL,
            target VARCHAR(80) NOT NULL,
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY pair (owner, target)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_anon_requests (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            from_chat VARCHAR(80) NOT NULL,
            to_chat VARCHAR(80) NOT NULL,
            type VARCHAR(10) NOT NULL,
            session_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(10) NOT NULL DEFAULT 'pending',
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY to_st (to_chat, status)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$p}grb_anon_messages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            session_id BIGINT UNSIGNED NOT NULL,
            sender VARCHAR(80) NOT NULL,
            kind VARCHAR(10) NOT NULL DEFAULT 'text',
            body TEXT,
            file_id VARCHAR(120) DEFAULT '',
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY sess (session_id, id)
        ) {$charset};");

        // dbDelta با IF NOT EXISTS ستون‌های جدید را به جدول‌های قدیمی اضافه نمی‌کند
        $col = $wpdb->get_var( "SHOW COLUMNS FROM {$p}grb_anon_sessions LIKE 'revealed'" );
        if ( ! $col ) {
            $wpdb->query( "ALTER TABLE {$p}grb_anon_sessions ADD COLUMN revealed TINYINT(1) NOT NULL DEFAULT 0 AFTER capacity" );
        }
        $col = $wpdb->get_var( "SHOW COLUMNS FROM {$p}grb_anon_invites LIKE 'kind'" );
        if ( ! $col ) {
            $wpdb->query( "ALTER TABLE {$p}grb_anon_invites ADD COLUMN kind VARCHAR(10) NOT NULL DEFAULT 'p2p' AFTER owner" );
            $wpdb->query( "ALTER TABLE {$p}grb_anon_invites ADD COLUMN session_id BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER kind" );
        }
    }

    /* ═════════════════════════ نقطه‌ی ورود از هسته‌ی ربات ═════════════════════════ */

    /**
     * در ابتدای handle_update صدا زده می‌شود.
     * اگر آپدیت را مصرف کرد true برمی‌گرداند.
     */
    public static function maybe_handle( string $chat_id, string $text, string $button_id, array $msg, array $upd, $user, string $display_name ): bool {
        if ( ! self::is_enabled() ) return false;

        // شناسه‌ی پیامِ کلیک‌شده‌ی شیشه‌ای (برای حذف دکمه‌های یک‌بارمصرف)
        $mid = isset( $upd['inline_message'] )
            ? (string) ( $upd['inline_message']['message_id'] ?? $msg['message_id'] ?? '' )
            : '';

        // ۱) دکمه‌های شیشه‌ایِ ناشناس (anon:*) و ورودی منو (m:anon)
        if ( $button_id === 'm:anon' ) { self::consume_rejoin_offer( $chat_id ); self::show_menu( $chat_id ); return true; }
        if ( strpos( $button_id, 'anon:' ) === 0 ) {
            self::handle_button( $chat_id, substr( $button_id, 5 ), $display_name, $mid );
            return true;
        }

        $state  = is_object( $user ) ? (string) ( $user->state ?? 'idle' ) : 'idle';
        $session = self::active_session_for( $chat_id );

        // ۲) داخل یک گفتگوی فعال: دستورها یا ریله
        if ( $session ) {
            // /start و سایر دستورهای اسلش داخل چت → یادآوری به‌جای خروج بی‌صدا
            if ( $text !== '' && $text[0] === '/' ) {
                GRB_API::send_message_custom( $chat_id,
                    "🎭 شما الان در یک چت ناشناس هستید.\nبرای خروج «⏹ پایان چت» را بزنید.",
                    self::inchat_inline( $session )
                );
                return true;
            }
            // کلیک روی دکمه‌های سایر بخش‌های ربات داخل چت → ریله نشود
            $labels = self::chat_labels();
            if ( $button_id !== '' && $button_id !== 'x' && strpos( $button_id, 'anon:' ) !== 0
                 && ! isset( $labels[ trim( $text ) ] ) ) {
                GRB_API::send_message_custom( $chat_id,
                    "🎭 شما در حال گفتگوی ناشناس هستید و منوهای ربات موقتاً غیرفعال‌اند.\nاول «⏹ پایان چت» را بزنید.",
                    self::inchat_inline( $session )
                );
                return true;
            }
            if ( $text !== '' && isset( $labels[ trim( $text ) ] ) ) {
                self::inchat_action( $chat_id, $session, $labels[ trim( $text ) ] );
                return true;
            }
            self::relay( $chat_id, $session, $text, $msg, $upd );
            return true;
        }

        // ۳) در صف چت شانسی: امکان انصراف
        if ( self::in_queue( $chat_id ) ) {
            if ( $text === '⏹ پایان چت' || $text === 'انصراف' || $text === 'پایان چت' || strpos( $text, '/start' ) === 0 ) {
                self::queue_remove( $chat_id );
                GRB_API::send_message( $chat_id, "✅ جستجو لغو شد.", self::menu_inline( $chat_id ) );
                return true;
            }
            GRB_API::send_message( $chat_id,
                "⏳ هنوز در صف جستجوی هم‌صحبت هستید…",
                GRB_API::inline_keypad( [
                    [ GRB_API::inline_button( 'anon:qcancel', '❌ لغو جستجو' ) ],
                ] )
            );
            return true;
        }

        // ۴) ویزاردهای پروفایل و ورود کد (state-محور)
        if ( strpos( $state, 'anon_' ) === 0 && $text !== '' ) {
            if ( self::handle_state_input( $chat_id, $state, $text, $display_name ) ) return true;
        }

        // ۵) برچسب‌های متنی منو
        $t = trim( $text );
        if ( $t !== '' ) {
            $ml = self::menu_labels();
            if ( isset( $ml[ $t ] ) ) {
                self::handle_button( $chat_id, $ml[ $t ], $display_name );
                return true;
            }
            // تشخیص خودکار کد دعوت (مثلاً AC7K2P9 یا فرمت قدیمی AC-7K2P9)
            if ( preg_match( '/^AC[-_]?([A-Z0-9]{4,10})$/i', $t ) ) {
                self::use_invite_code( $chat_id, $t, $display_name );
                return true;
            }
            // /start با payload کد دعوت (برای آینده)
            if ( preg_match( '/^\/start\s+(AC[-_]?[A-Z0-9]{4,10})$/i', $t, $m ) ) {
                self::use_invite_code( $chat_id, $m[1], $display_name );
                return true;
            }
        }

        return false;
    }

    /* ───────────────────────── روتر دکمه‌ها ───────────────────────── */

    /** پیشنهاد «بازگشت به چت قبلی» یک‌بارمصرف است؛ با هر اقدام دیگری منقضی می‌شود */
    private static function rejoin_key( string $chat_id ): string {
        return 'grb_anon_rj_' . substr( md5( $chat_id ), 0, 14 );
    }
    private static function offer_rejoin( string $chat_id ): void {
        set_transient( self::rejoin_key( $chat_id ), 1, 6 * HOUR_IN_SECONDS );
    }
    private static function rejoin_available( string $chat_id ): bool {
        return (bool) get_transient( self::rejoin_key( $chat_id ) );
    }
    private static function consume_rejoin_offer( string $chat_id ): void {
        delete_transient( self::rejoin_key( $chat_id ) );
    }

    private static function handle_button( string $chat_id, string $action, string $display_name, string $mid = '' ): void {
        // هر اقدامی به‌جز خودِ «بازگشت» و پاسخ به درخواست‌ها → پیشنهاد بازگشت منقضی می‌شود
        if ( $action !== 'rejoin'
             && strpos( $action, 'acc:' ) !== 0 && strpos( $action, 'dec:' ) !== 0
             && $action !== 'endask' && $action !== 'endno' ) {
            self::consume_rejoin_offer( $chat_id );
        }

        // اکشن‌های پارامتردار
        if ( strpos( $action, 'acc:' ) === 0 )      { self::request_decide( $chat_id, (int) substr( $action, 4 ), true,  $mid ); return; }
        if ( strpos( $action, 'dec:' ) === 0 )      { self::request_decide( $chat_id, (int) substr( $action, 4 ), false, $mid ); return; }
        if ( strpos( $action, 'g:' )   === 0 )      { self::set_profile_field( $chat_id, 'gender', substr( $action, 2 ) ); return; }
        if ( strpos( $action, 'i:' )   === 0 )      { self::toggle_interest( $chat_id, substr( $action, 2 ) ); return; }
        if ( strpos( $action, 'chatreq:' ) === 0 )  { self::send_chat_request( $chat_id, substr( $action, 8 ) ); return; }
        if ( strpos( $action, 'acceptq:' ) === 0 )  { self::accept_queue_invite( $chat_id, substr( $action, 8 ), $mid ); return; }

        switch ( $action ) {
            case 'menu':       self::show_menu( $chat_id ); return;
            case 'rand':       self::start_random( $chat_id ); return;
            case 'group':      self::join_group_chat( $chat_id ); return;
            case 'qcancel':
                if ( $mid !== '' ) GRB_API::delete_message( $chat_id, $mid );
                self::queue_remove( $chat_id );
                GRB_API::send_message( $chat_id, "✅ جستجو لغو شد.", self::menu_inline( $chat_id ) );
                return;
            case 'qwait':
                if ( $mid !== '' ) GRB_API::delete_message( $chat_id, $mid );
                GRB_API::send_message( $chat_id, "👍 باشه! همچنان در صف می‌مانی؛ به‌محض پیداشدن هم‌صحبت، خبرت می‌کنیم." );
                return;
            case 'dismiss':
                if ( $mid !== '' ) GRB_API::delete_message( $chat_id, $mid );
                return;
            case 'ai':
                if ( $mid !== '' ) GRB_API::delete_message( $chat_id, $mid );
                self::queue_remove( $chat_id );
                if ( class_exists( 'GRB_Bot' ) && method_exists( 'GRB_Bot', 'start_ai_chat' ) ) {
                    GRB_Bot::start_ai_chat( $chat_id );
                } else {
                    GRB_API::send_message( $chat_id, "❌ دستیار هوش مصنوعی در حال حاضر در دسترس نیست.", self::menu_inline( $chat_id ) );
                }
                return;
            case 'endask':     self::ask_end_confirm( $chat_id ); return;
            case 'endyes':
                if ( $mid !== '' ) GRB_API::delete_message( $chat_id, $mid );
                $s = self::active_session_for( $chat_id );
                if ( $s ) {
                    self::end_session( (int) $s->id, $chat_id, 'user_end' );
                } else {
                    GRB_API::send_message( $chat_id, "ℹ️ گفتگوی فعالی ندارید.", self::menu_inline( $chat_id ) );
                }
                return;
            case 'endno':
                if ( $mid !== '' ) GRB_API::delete_message( $chat_id, $mid );
                // کیبورد داخل چت را دوباره بفرست تا دکمه‌های «بله/نه» از کیبورد پاک شوند
                $s = self::active_session_for( $chat_id );
                if ( $s ) {
                    GRB_API::send_message( $chat_id, "👍 گفتگو ادامه دارد.", null, self::inchat_keypad( $s ) );
                } else {
                    GRB_API::send_message( $chat_id, "👍 گفتگو ادامه دارد." );
                }
                return;
            case 'mylink':     self::show_my_invite( $chat_id ); return;
            case 'entercode':
                GRB_Database::set_state( $chat_id, 'anon_enter_code' );
                GRB_API::send_message_custom( $chat_id, "🎟 کد دعوتی که دریافت کرده‌اید را بفرستید:\n(مثل AC7K2P9)" );
                return;
            case 'profile':    self::show_profile( $chat_id, $display_name ); return;
            case 'p_name':
                GRB_Database::set_state( $chat_id, 'anon_p_name' );
                GRB_API::send_message( $chat_id, "✏️ نام نمایشی‌تان را بفرستید:" );
                return;
            case 'p_user':
                GRB_Database::set_state( $chat_id, 'anon_p_user' );
                GRB_API::send_message_custom( $chat_id, "🆔 نام کاربری — اختیاری — را بفرستید؛ همان آیدی روبیکا، مثلاً @example\nاین آیدی فقط در صورت «دوستی/افشای هویت با رضایت دو طرف» به طرف مقابل نشان داده می‌شود." );
                return;
            case 'p_city':
                GRB_Database::set_state( $chat_id, 'anon_p_city' );
                GRB_API::send_message( $chat_id, "📍 نام استان یا شهرتان را بفرستید:" );
                return;
            case 'p_gender':   self::show_gender_menu( $chat_id ); return;
            case 'p_age':      self::prompt_age( $chat_id ); return;
            case 'p_int':      self::show_interests_menu( $chat_id ); return;
            case 'friends':    self::show_friends( $chat_id ); return;
            case 'rejoin':     self::request_rejoin( $chat_id ); return;
            // اکشن‌های بعد از پایان چت (روی آخرین هم‌صحبت)
            case 'friend_last':self::send_request_last( $chat_id, 'friend' ); return;
            case 'blk_last':   self::block_last( $chat_id ); return;
        }
    }

    /* ───────────────────────── منوی اصلی ناشناس ───────────────────────── */

    private static function menu_inline( string $chat_id ): array {
        $rows   = [];
        $rows[] = [ GRB_API::inline_button( 'anon:rand',  '🎲 چت شانسی' ) ];
        $rows[] = [ GRB_API::inline_button( 'anon:group', '👥 چت گروهی' ) ];
        $rows[] = [
            GRB_API::inline_button( 'anon:entercode', '🎟 ورود با کد دعوت' ),
            GRB_API::inline_button( 'anon:mylink',    '🔗 چت ناشناس' ),
        ];
        $rows[] = [
            GRB_API::inline_button( 'anon:profile', '👤 پروفایل من' ),
            GRB_API::inline_button( 'anon:friends', '🤝 دوستان من' ),
        ];
        $rows[] = [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ];
        return GRB_API::inline_keypad( $rows );
    }

    private static function show_menu( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'idle' );
        GRB_API::send_message_custom(
            $chat_id,
            "«🎭 چت ناشناس»\n━━━━━━━━━━━━━━\n"
          . "در این بخش می‌توانی بدون نمایش هویت خود با دیگران گفتگو کنی.\n\n"
          . "✨ امکانات چت ناشناس:\n"
          . "(🎲 پیدا کردن هم‌صحبت به‌صورت تصادفی • 🔗 ایجاد کد دعوت برای گفتگوی خصوصی با دوستان • 👥 ساخت چت گروهی ۲ تا ۱۰ نفره با لینک دعوت اختصاصی)",
            self::menu_inline( $chat_id )
        );
    }

    /* ───────────────────────── پروفایل ───────────────────────── */

    private static function profile( string $chat_id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . self::t('profiles') . " WHERE chat_id=%s LIMIT 1", $chat_id
        ) );
    }

    private static function ensure_profile( string $chat_id, string $display_name = '' ) {
        global $wpdb;
        $p = self::profile( $chat_id );
        if ( $p ) return $p;
        $wpdb->insert( self::t('profiles'), [
            'chat_id'    => $chat_id,
            'name'       => mb_substr( $display_name, 0, 100 ),
            'interests'  => '[]',
            'created_at' => current_time('mysql'),
            'updated_at' => current_time('mysql'),
        ] );
        self::sync_profile_meta( $chat_id );
        return self::profile( $chat_id );
    }

    private static function update_profile( string $chat_id, array $fields ): void {
        global $wpdb;
        $fields['updated_at'] = current_time('mysql');
        $wpdb->update( self::t('profiles'), $fields, [ 'chat_id' => $chat_id ] );
        // همگام‌سازی با اطلاعات اصلی ربات (برای نمایش در پشتیبانی/سفارش‌ها)
        self::sync_profile_meta( $chat_id );
    }

    /** ذخیره‌ی نسخه‌ی JSON پروفایل ناشناس در user_meta اصلی ربات */
    private static function sync_profile_meta( string $chat_id ): void {
        global $wpdb;
        $p = self::profile( $chat_id );
        if ( ! $p ) return;
        $data = wp_json_encode( [
            'name'      => (string) $p->name,
            'username'  => (string) $p->username,
            'gender'    => (string) $p->gender,
            'age'       => (string) $p->age_range,
            'city'      => (string) $p->city,
            'interests' => json_decode( (string) $p->interests, true ) ?: [],
        ], JSON_UNESCAPED_UNICODE );
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}grb_user_meta (chat_id, meta_key, meta_value)
             VALUES (%s, 'anon_profile', %s)
             ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
            $chat_id, $data
        ) );
    }

    /**
     * خلاصه‌ی پروفایل ناشناس برای نمایش به ادمین (پشتیبانی/سفارش).
     * اگر پروفایلی ثبت نشده باشد رشته‌ی خالی برمی‌گرداند.
     */
    public static function admin_profile_block( string $chat_id ): string {
        $raw = class_exists('GRB_Database') ? GRB_Database::get_user_meta( $chat_id, 'anon_profile' ) : null;
        if ( ! $raw ) return '';
        $d = json_decode( (string) $raw, true );
        if ( ! is_array( $d ) ) return '';
        $cat = self::interests_catalog();
        $ints = is_array( $d['interests'] ?? null )
            ? implode( '، ', array_map( fn($k) => $cat[$k] ?? $k, $d['interests'] ) ) : '';
        $lines = [];
        if ( ($d['name'] ?? '') !== '' )     $lines[] = "✏️ نام: {$d['name']}";
        if ( ($d['username'] ?? '') !== '' ) $lines[] = "🆔 آیدی: {$d['username']}";
        if ( ($d['gender'] ?? '') !== '' )   $lines[] = "🚻 جنسیت: " . self::gender_fa( (string) $d['gender'] );
        if ( ($d['age'] ?? '') !== '' )      $lines[] = "🎂 سن: " . ( is_numeric($d['age']) ? "{$d['age']} سال" : $d['age'] );
        if ( ($d['city'] ?? '') !== '' )     $lines[] = "📍 شهر: {$d['city']}";
        if ( $ints !== '' )                  $lines[] = "🎯 علایق: {$ints}";
        if ( ! $lines ) return '';
        return "🎭 پروفایل چت ناشناس:\n" . implode( "\n", $lines );
    }

    private static function interests_catalog(): array {
        return [
            'film'  => '🎬 فیلم',
            'music' => '🎵 موسیقی',
            'game'  => '🎮 بازی',
            'sport' => '⚽ ورزش',
            'book'  => '📚 کتاب',
            'trip'  => '✈️ سفر',
            'tech'  => '💻 تکنولوژی',
            'cook'  => '🍳 آشپزی',
            'art'   => '🎨 هنر',
            'anime' => '🌸 انیمه',
        ];
    }

    private static function gender_fa( string $g ): string {
        return [ 'm' => 'آقا', 'f' => 'خانم', 'n' => 'نامشخص' ][ $g ] ?? 'تنظیم نشده';
    }

    private static function show_profile( string $chat_id, string $display_name ): void {
        $p   = self::ensure_profile( $chat_id, $display_name );
        $ints = json_decode( (string) $p->interests, true ) ?: [];
        $cat  = self::interests_catalog();
        $int_txt = $ints ? implode( '، ', array_map( fn($k) => $cat[$k] ?? $k, $ints ) ) : 'تنظیم نشده';

        $txt = "«👤 پروفایل ناشناس شما»\n━━━━━━━━━━━━━━\n"
             . "«✏️ نام»: " . ( $p->name !== '' ? $p->name : 'تنظیم نشده' ) . "\n"
             . "«🆔 نام کاربری»: " . ( $p->username !== '' ? $p->username : 'تنظیم نشده — اختیاری' ) . "\n"
             . "«🚻 جنسیت»: " . self::gender_fa( (string) $p->gender ) . "\n"
             . "«🎂 سن»: " . ( $p->age_range !== '' ? ( is_numeric($p->age_range) ? "{$p->age_range} سال" : $p->age_range ) : 'تنظیم نشده' ) . "\n"
             . "«📍 استان/شهر»: " . ( $p->city !== '' ? $p->city : 'تنظیم نشده' ) . "\n"
             . "«🎯 علایق»: {$int_txt}\n\n"
             . "ℹ️ نام کاربری فقط با رضایت خودتان «دوستی/افشای هویت» به طرف مقابل نشان داده می‌شود.";

        $rows = [
            [ GRB_API::inline_button( 'anon:p_name', '✏️ نام' ),       GRB_API::inline_button( 'anon:p_user', '🆔 نام کاربری' ) ],
            [ GRB_API::inline_button( 'anon:p_gender', '🚻 جنسیت' ),   GRB_API::inline_button( 'anon:p_age', '🎂 سن' ) ],
            [ GRB_API::inline_button( 'anon:p_city', '📍 استان/شهر' ), GRB_API::inline_button( 'anon:p_int', '🎯 علایق' ) ],
            [ GRB_API::inline_button( 'anon:menu', '↩️ بازگشت' ) ],
        ];
        GRB_API::send_message_custom( $chat_id, $txt, GRB_API::inline_keypad( $rows ) );
    }

    private static function show_gender_menu( string $chat_id ): void {
        GRB_API::send_message( $chat_id, "🚻 جنسیت خود را انتخاب کنید — اختیاری:", GRB_API::inline_keypad( [
            [ GRB_API::inline_button( 'anon:g:m', '👨 آقا' ), GRB_API::inline_button( 'anon:g:f', '👩 خانم' ) ],
            [ GRB_API::inline_button( 'anon:g:n', '🤐 ترجیح می‌دهم نگویم' ) ],
            [ GRB_API::inline_button( 'anon:profile', '↩️ بازگشت' ) ],
        ] ) );
    }

    private static function prompt_age( string $chat_id, string $head = '' ): void {
        GRB_Database::set_state( $chat_id, 'anon_p_age' );
        $head = $head !== '' ? $head : "🎂 سن خود را به عدد وارد کنید:";
        GRB_API::send_message_custom( $chat_id, $head . "\n(مثلاً 25)" );
    }

    private static function show_interests_menu( string $chat_id ): void {
        $p    = self::ensure_profile( $chat_id );
        $ints = json_decode( (string) $p->interests, true ) ?: [];
        $rows = [];
        $row  = [];
        foreach ( self::interests_catalog() as $key => $label ) {
            $mark  = in_array( $key, $ints, true ) ? '✅ ' : '';
            $row[] = GRB_API::inline_button( 'anon:i:' . $key, $mark . $label );
            if ( count( $row ) === 2 ) { $rows[] = $row; $row = []; }
        }
        if ( $row ) $rows[] = $row;
        $rows[] = [ GRB_API::inline_button( 'anon:profile', '↩️ بازگشت' ) ];
        GRB_API::send_message( $chat_id, "🎯 علایق خود را انتخاب کنید تا هم‌صحبتِ هم‌سلیقه پیدا کنی:", GRB_API::inline_keypad( $rows ) );
    }

    private static function toggle_interest( string $chat_id, string $key ): void {
        $p    = self::ensure_profile( $chat_id );
        $ints = json_decode( (string) $p->interests, true ) ?: [];
        if ( in_array( $key, $ints, true ) ) {
            $ints = array_values( array_diff( $ints, [ $key ] ) );
        } else {
            $ints[] = $key;
        }
        self::update_profile( $chat_id, [ 'interests' => wp_json_encode( array_values( $ints ), JSON_UNESCAPED_UNICODE ) ] );
        self::show_interests_menu( $chat_id );
    }

    private static function set_profile_field( string $chat_id, string $field, string $value ): void {
        self::ensure_profile( $chat_id );
        self::update_profile( $chat_id, [ $field => mb_substr( $value, 0, 20 ) ] );
        GRB_API::send_message( $chat_id, "✅ ذخیره شد." );
        self::show_profile( $chat_id, '' );
    }

    /** ورودی‌های متنی state-محور (نام/نام کاربری/شهر/کد دعوت) */
    private static function handle_state_input( string $chat_id, string $state, string $text, string $display_name ): bool {
        $text = trim( $text );
        switch ( $state ) {
            case 'anon_p_name':
                self::ensure_profile( $chat_id, $display_name );
                self::update_profile( $chat_id, [ 'name' => mb_substr( $text, 0, 100 ) ] );
                GRB_Database::set_state( $chat_id, 'idle' );
                GRB_API::send_message( $chat_id, "✅ نام ذخیره شد." );
                self::show_profile( $chat_id, $display_name );
                return true;
            case 'anon_p_user':
                $u = ltrim( $text, '@' );
                if ( ! preg_match( '/^[A-Za-z0-9_]{3,32}$/', $u ) ) {
                    GRB_API::send_message( $chat_id, "❌ نام کاربری معتبر نیست. فقط حروف انگلیسی/عدد/آندرلاین (۳ تا ۳۲ کاراکتر)." );
                    return true;
                }
                self::ensure_profile( $chat_id, $display_name );
                self::update_profile( $chat_id, [ 'username' => '@' . $u ] );
                GRB_Database::set_state( $chat_id, 'idle' );
                GRB_API::send_message( $chat_id, "✅ نام کاربری ذخیره شد." );
                self::show_profile( $chat_id, $display_name );
                return true;
            case 'anon_p_age':
                $age_s = class_exists('GRB_GroupAntiSpam') ? GRB_GroupAntiSpam::normalize_digits( $text ) : $text;
                $age_s = preg_replace( '/[^0-9]/', '', $age_s );
                $age   = (int) $age_s;
                if ( $age_s === '' || $age < 1 || $age > 99 ) {
                    GRB_API::send_message( $chat_id, "❌ لطفاً سن را فقط به عدد بفرستید (مثلاً 25)." );
                    return true;
                }
                self::ensure_profile( $chat_id, $display_name );
                self::update_profile( $chat_id, [ 'age_range' => (string) $age ] );
                GRB_Database::set_state( $chat_id, 'idle' );
                GRB_API::send_message( $chat_id, "✅ سن ذخیره شد." );
                self::show_profile( $chat_id, $display_name );
                return true;
            case 'anon_p_city':
                self::ensure_profile( $chat_id, $display_name );
                self::update_profile( $chat_id, [ 'city' => mb_substr( $text, 0, 80 ) ] );
                GRB_Database::set_state( $chat_id, 'idle' );
                GRB_API::send_message( $chat_id, "✅ ذخیره شد." );
                self::show_profile( $chat_id, $display_name );
                return true;
            case 'anon_enter_code':
                GRB_Database::set_state( $chat_id, 'idle' );
                self::use_invite_code( $chat_id, strtoupper( $text ), $display_name );
                return true;
        }
        return false;
    }

    /* ───────────────────────── جلسات (Session) ───────────────────────── */

    /** جلسه‌ی فعالِ کاربر (active یا waiting برای گروه) */
    private static function active_session_for( string $chat_id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT s.* FROM " . self::t('sessions') . " s
             JOIN " . self::t('members') . " m ON m.session_id = s.id
             WHERE m.chat_id=%s AND m.left_at IS NULL AND s.status IN ('active','waiting')
             ORDER BY s.id DESC LIMIT 1",
            $chat_id
        ) );
        if ( ! $row ) return null;
        // پایان خودکار جلسات رهاشده (بدون پیام بیش از ۲۴ ساعت)
        $last = $row->last_msg_at ?: $row->created_at;
        if ( $row->status === 'active' && $last && ( time() - strtotime( $last ) ) > DAY_IN_SECONDS ) {
            self::end_session( (int) $row->id, '', 'idle_timeout' );
            return null;
        }
        return $row;
    }

    private static function session_members( int $session_id, bool $only_active = true ): array {
        global $wpdb;
        $sql = "SELECT * FROM " . self::t('members') . " WHERE session_id=%d";
        if ( $only_active ) $sql .= " AND left_at IS NULL";
        $sql .= " ORDER BY id ASC";
        return (array) $wpdb->get_results( $wpdb->prepare( $sql, $session_id ) );
    }

    private static function peers_of( int $session_id, string $chat_id ): array {
        $out = [];
        foreach ( self::session_members( $session_id ) as $m ) {
            if ( $m->chat_id !== $chat_id ) $out[] = $m;
        }
        return $out;
    }

    private static function member_label( int $session_id, string $chat_id ): string {
        foreach ( self::session_members( $session_id, false ) as $m ) {
            if ( $m->chat_id === $chat_id ) return (string) $m->label;
        }
        return 'ناشناس';
    }

    private static function create_session( string $kind, array $chat_ids, int $capacity = 2, string $status = 'active', int $revealed = 0 ): int {
        global $wpdb;
        $wpdb->insert( self::t('sessions'), [
            'kind'        => $kind,
            'status'      => $status,
            'capacity'    => $capacity,
            'revealed'    => $revealed,
            'created_at'  => current_time('mysql'),
            'started_at'  => $status === 'active' ? current_time('mysql') : null,
            'last_msg_at' => current_time('mysql'),
        ] );
        $sid = (int) $wpdb->insert_id;
        $i = 1;
        foreach ( $chat_ids as $cid ) {
            $wpdb->insert( self::t('members'), [
                'session_id' => $sid,
                'chat_id'    => $cid,
                'label'      => $capacity > 2 ? "ناشناس {$i}" : 'ناشناس',
                'joined_at'  => current_time('mysql'),
            ] );
            $i++;
        }
        return $sid;
    }

    /** کیبورد متنیِ داخل چت (زیر صفحه) — دکمه‌ی پایان/خروج همیشه ردیف آخر است */
    private static function inchat_keypad( $session ): array {
        if ( (int) $session->capacity > 2 ) {
            $rows = [
                [ GRB_API::inline_button( 'x', '🔗 لینک دعوت گروه' ), GRB_API::inline_button( 'x', '📊 آمار چت' ) ],
                [ GRB_API::inline_button( 'x', '🚪 خروج از گروه' ) ],
            ];
        } elseif ( ! empty( $session->revealed ) ) {
            // چت عادی: پروفایل قابل مشاهده است
            $rows = [
                [ GRB_API::inline_button( 'x', '👤 دیدن پروفایل' ),  GRB_API::inline_button( 'x', '📊 آمار چت' ) ],
                [ GRB_API::inline_button( 'x', '🤝 درخواست دوستی' ), GRB_API::inline_button( 'x', '⛔ مسدود کردن' ) ],
                [ GRB_API::inline_button( 'x', '⏹ پایان چت' ) ],
            ];
        } else {
            // چت ناشناس: برای دیدن پروفایل باید دوستی/تبدیل به عادی بفرستند
            $rows = [
                [ GRB_API::inline_button( 'x', '📊 آمار چت' ),        GRB_API::inline_button( 'x', '🤝 درخواست دوستی' ) ],
                [ GRB_API::inline_button( 'x', '🔓 تبدیل به چت عادی' ), GRB_API::inline_button( 'x', '⛔ مسدود کردن' ) ],
                [ GRB_API::inline_button( 'x', '⏹ پایان چت' ) ],
            ];
        }
        return GRB_API::chat_keypad( $rows );
    }

    /** کارت پروفایل برای نمایش به طرف مقابل */
    private static function profile_card( $p ): string {
        $ints = json_decode( (string) $p->interests, true ) ?: [];
        $cat  = self::interests_catalog();
        $int_txt = $ints ? implode( '، ', array_map( fn($k) => $cat[$k] ?? $k, $ints ) ) : '';
        $card = "«✏️ نام»: " . ( $p->name !== '' ? $p->name : 'بدون نام' ) . "\n"
              . "«🆔 نام کاربری»: " . ( $p->username !== '' ? $p->username : 'ثبت نشده' );
        if ( (string) $p->gender !== '' )    $card .= "\n«🚻 جنسیت»: " . self::gender_fa( (string) $p->gender );
        if ( (string) $p->age_range !== '' ) $card .= "\n«🎂 سن»: " . ( is_numeric($p->age_range) ? "{$p->age_range} سال" : $p->age_range );
        if ( (string) $p->city !== '' )      $card .= "\n«📍 شهر»: {$p->city}";
        if ( $int_txt !== '' )               $card .= "\n«🎯 علایق»: {$int_txt}";
        return $card;
    }

    /** آیا این دو کاربر دوستِ تأییدشده هستند؟ */
    private static function are_friends( string $a, string $b ): bool {
        global $wpdb;
        [ $x, $y ] = $a < $b ? [ $a, $b ] : [ $b, $a ];
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . self::t('friends') . " WHERE a_chat=%s AND b_chat=%s AND status='accepted' LIMIT 1",
            $x, $y
        ) );
    }

    private static function inchat_inline( $session ): array {
        $end_label = ( is_object( $session ) && (int) $session->capacity > 2 ) ? '🚪 خروج از گروه' : '⏹ پایان چت';
        return GRB_API::inline_keypad( [
            [ GRB_API::inline_button( 'anon:endask', $end_label ) ],
        ] );
    }

    private static function start_notice( $session ): string {
        $is_group = (int) $session->capacity > 2;
        if ( ! $is_group && ! empty( $session->revealed ) ) {
            // چت عادی (بین دوستان / چت شانسی / افشاشده) — با نشانه‌گذاری «بولد» و (نقل‌قول)
            return "💬 «گفتگوی عادی شروع شد!»\n━━━━━━━━━━━━━━\n"
                 . "(با دکمه «👤 دیدن پروفایل» می‌توانید پروفایل یکدیگر را ببینید.\n"
                 . "برای خروج از چت، دکمه «⏹ پایان چت» را بزنید.\n"
                 . "پیام‌های این گفتگو برای بهبود کیفیت پاسخ‌گویی ربات ذخیره می‌شوند.)\n\n"
                 . "💬 حالا پیام، عکس، ویس، گیف یا استیکر بفرستید — مستقیم به طرف مقابل می‌رسد.";
        }
        $head = $is_group
            ? "«👥 چت گروهی شروع شد!»"
            : "«🎉 هم‌صحبت پیدا شد! گفتگوی ناشناس شروع شد.»";
        return $head . "\n━━━━━━━━━━━━━━\n"
             . "(⚠️ نکات مهم:\n"
             . "• هویت شما برای طرف مقابل نمایش داده نمی‌شود.\n"
             . "• اطلاعات شخصی مثل شماره تلفن، آدرس و آیدی را به اشتراک نگذارید.\n"
             . "• محتوای توهین‌آمیز/نامناسب نفرستید؛ امکان مسدودسازی وجود دارد.\n"
             . "• پیام‌های این گفتگو برای بهبود کیفیت پاسخ‌گویی ربات ذخیره می‌شوند.)\n\n"
             . "💬 حالا پیام، عکس، ویس، گیف یا استیکر بفرستید — مستقیم به طرف مقابل می‌رسد.";
    }

    /* ───────────────────────── چت شانسی (صف) ───────────────────────── */

    private static function in_queue( string $chat_id ): bool {
        global $wpdb;
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . self::t('queue') . " WHERE chat_id=%s LIMIT 1", $chat_id
        ) );
    }

    private static function queue_remove( string $chat_id ): void {
        global $wpdb;
        $wpdb->delete( self::t('queue'), [ 'chat_id' => $chat_id ] );
        // پیام‌های دعوتی که برای کاربران دیگر رفته بود را هم پاک کن
        self::purge_chat_invites( $chat_id );
    }

    /* ── دعوت‌نامه‌های چت شانسی (ارسال به ۱۰ کاربر آخر + حذف خودکار) ── */

    private static function qinv_key( string $chat_id ): string {
        return 'grb_anon_qi_' . substr( md5( $chat_id ), 0, 14 );
    }

    /** ارسال پیام دعوت به ۱۰ کاربر اخیر ربات؛ شناسه پیام‌ها برای حذف بعدی ذخیره می‌شود */
    private static function broadcast_chat_invites( string $waiter ): void {
        global $wpdb;
        // اگر قبلاً برای این انتظار دعوت فرستاده‌ایم، دوباره نفرست
        if ( get_transient( self::qinv_key( $waiter ) ) !== false ) return;

        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT chat_id FROM {$wpdb->prefix}grb_users
             WHERE chat_id <> %s AND is_blocked = 0
             ORDER BY updated_at DESC LIMIT 30",
            $waiter
        ) );

        $sent = [];
        foreach ( $rows as $r ) {
            if ( count( $sent ) >= 10 ) break;
            $cid = (string) $r->chat_id;
            if ( $cid === $waiter ) continue;
            if ( self::is_blocked_pair( $waiter, $cid ) ) continue;
            if ( self::in_queue( $cid ) ) continue;
            if ( self::active_session_for( $cid ) ) continue;

            $res = GRB_API::send_message_custom( $cid,
                "🎲 «یک نفر در چت شانسی منتظر هم‌صحبت است!»\nدوست داری همین حالا ناشناس باهاش گپ بزنی؟",
                GRB_API::inline_keypad( [
                    [
                        GRB_API::inline_button( 'anon:acceptq:' . $waiter, '✅ شروع گفتگو' ),
                        GRB_API::inline_button( 'anon:dismiss', '❌ نه، ممنون' ),
                    ],
                ] ),
                null,
                true // شیشه‌ای بماند تا کیبورد اصلی کاربر دست نخورد
            );
            $mid = is_array( $res['data'] ?? null ) ? (string) ( $res['data']['message_id'] ?? '' ) : '';
            $sent[] = [ $cid, $mid ];
        }

        // حتی لیست خالی هم ذخیره می‌شود تا ارسال تکراری نشود
        set_transient( self::qinv_key( $waiter ), $sent, 30 * MINUTE_IN_SECONDS );
    }

    /** حذف پیام‌های دعوتِ ارسال‌شده برای یک انتظار (وقتی صف را ترک کرد یا وصل شد) */
    private static function purge_chat_invites( string $chat_id ): void {
        $sent = get_transient( self::qinv_key( $chat_id ) );
        if ( is_array( $sent ) ) {
            foreach ( $sent as $row ) {
                $to  = (string) ( $row[0] ?? '' );
                $mid = (string) ( $row[1] ?? '' );
                if ( $to !== '' && $mid !== '' ) {
                    GRB_API::delete_message( $to, $mid );
                }
            }
        }
        delete_transient( self::qinv_key( $chat_id ) );
    }

    /** کرون: ۵ دقیقه بعد از ورود به صف — اگر هنوز هم‌صحبت پیدا نشده، پیشنهاد چت با هوش مصنوعی */
    public static function ai_offer_tick( $chat_id ): void {
        $chat_id = (string) $chat_id;
        if ( $chat_id === '' || ! self::in_queue( $chat_id ) ) return;
        if ( ! class_exists( 'GRB_AI' ) || ! GRB_AI::is_ready() ) return;
        GRB_API::send_message_custom( $chat_id,
            "⏳ هنوز هم‌صحبتی پیدا نشده…\n"
          . "تا وقتی کسی پیدا شود، می‌توانی با «🤖 هوش مصنوعی» ربات گپ بزنی!",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'anon:ai', '🤖 گفتگو با هوش مصنوعی' ) ],
                [ GRB_API::inline_button( 'anon:qwait', '⏳ منتظر می‌مانم' ), GRB_API::inline_button( 'anon:qcancel', '❌ لغو جستجو' ) ],
            ] ),
            null,
            true
        );
    }

    private static function is_blocked_pair( string $a, string $b ): bool {
        global $wpdb;
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . self::t('blocks') . "
             WHERE (blocker=%s AND blocked=%s) OR (blocker=%s AND blocked=%s) LIMIT 1",
            $a, $b, $b, $a
        ) );
    }

    /** قبول دعوتِ «یک نفر منتظر است» — اتصال کلیک‌کننده به کاربر در صف */
    private static function accept_queue_invite( string $chat_id, string $waiter, string $mid = '' ): void {
        if ( $mid !== '' ) GRB_API::delete_message( $chat_id, $mid );
        if ( $waiter === '' || $waiter === $chat_id ) return;

        if ( ! self::in_queue( $waiter ) ) {
            GRB_API::send_message( $chat_id, "ℹ️ این درخواست دیگر فعال نیست؛ کاربر منتظر، هم‌صحبت پیدا کرده یا جستجو را لغو کرده است.", self::menu_inline( $chat_id ) );
            return;
        }
        if ( self::active_session_for( $chat_id ) ) {
            GRB_API::send_message( $chat_id, "⚠️ شما الان در یک گفتگو هستید. اول آن را ببندید:", GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'anon:endask', '⏹ پایان چت فعلی' ) ],
            ] ) );
            return;
        }
        if ( self::is_blocked_pair( $chat_id, $waiter ) ) {
            GRB_API::send_message( $chat_id, "❌ امکان شروع گفتگو با این کاربر وجود ندارد." );
            return;
        }

        // اتصال — مثل چت شانسی: گفتگوی «عادی»
        self::queue_remove( $waiter );  // پیام‌های دعوتِ بقیه هم خودکار حذف می‌شوند
        self::queue_remove( $chat_id );
        self::ensure_profile( $chat_id );
        self::ensure_profile( $waiter );
        self::create_session( 'random', [ $waiter, $chat_id ], 2, 'active', 1 );
        $s = (object) [ 'capacity' => 2, 'revealed' => 1 ];
        $notice = "«🎉 هم‌صحبت پیدا شد!»\n\n" . self::start_notice( $s );
        foreach ( [ $waiter, $chat_id ] as $cid ) {
            GRB_API::send_message_custom( $cid, $notice, null, self::inchat_keypad( $s ) );
        }
    }

    private static function start_random( string $chat_id ): void {
        global $wpdb;
        if ( self::active_session_for( $chat_id ) ) {
            GRB_API::send_message( $chat_id, "⚠️ شما الان در یک گفتگو هستید. اول آن را ببندید:", GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'anon:endask', '⏹ پایان چت فعلی' ) ],
            ] ) );
            return;
        }
        $me = self::ensure_profile( $chat_id );

        // پاکسازی صف کهنه (بیش از ۳۰ دقیقه)
        $wpdb->query( "DELETE FROM " . self::t('queue') . " WHERE created_at < '" .
            esc_sql( gmdate( 'Y-m-d H:i:s', time() - 30 * MINUTE_IN_SECONDS ) ) . "'" );

        // جستجوی نامزد: قدیمی‌ترین‌ها، با امتیاز علایق مشترک
        $cands = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT q.chat_id, p.interests FROM " . self::t('queue') . " q
             LEFT JOIN " . self::t('profiles') . " p ON p.chat_id = q.chat_id
             WHERE q.chat_id <> %s ORDER BY q.id ASC LIMIT 20",
            $chat_id
        ) );
        $my_ints = json_decode( (string) $me->interests, true ) ?: [];

        $best = null; $best_score = -1;
        foreach ( $cands as $c ) {
            if ( self::is_blocked_pair( $chat_id, (string) $c->chat_id ) ) continue;
            if ( self::active_session_for( (string) $c->chat_id ) ) {
                self::queue_remove( (string) $c->chat_id );
                continue;
            }
            $ci = json_decode( (string) $c->interests, true ) ?: [];
            $score = count( array_intersect( $my_ints, $ci ) );
            if ( $score > $best_score ) { $best_score = $score; $best = $c; }
        }

        if ( ! $best ) {
            $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO " . self::t('queue') . " (chat_id, created_at) VALUES (%s, %s)",
                $chat_id, current_time('mysql')
            ) );
            GRB_API::send_message_custom( $chat_id,
                "🔍 در حال جستجوی هم‌صحبت…\nبه‌محض پیداشدن نفر بعدی، به هم وصل می‌شوید.\n\nبرای انصراف «⏹ پایان چت» را بفرستید."
            );
            // کسی در صف نبود → به ۱۰ کاربر اخیر ربات خبر بده
            self::broadcast_chat_invites( $chat_id );
            // ۵ دقیقه بعد: اگر هنوز کسی پیدا نشد، پیشنهاد گفتگو با هوش مصنوعی
            if ( function_exists( 'wp_schedule_single_event' ) ) {
                wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'grb_anon_ai_offer', [ $chat_id ] );
            }
            return;
        }

        $peer = (string) $best->chat_id;
        self::queue_remove( $peer );
        self::queue_remove( $chat_id );
        self::ensure_profile( $peer );
        // چت شانسی از ابتدا یک «چت عادی» است (پروفایل قابل مشاهده؛ بدون نیاز به تبدیل)
        $sid = self::create_session( 'random', [ $chat_id, $peer ], 2, 'active', 1 );
        $s   = (object) [ 'capacity' => 2, 'revealed' => 1 ];
        $notice = "«🎉 هم‌صحبت پیدا شد!»\n\n" . self::start_notice( $s );
        foreach ( [ $chat_id, $peer ] as $cid ) {
            GRB_API::send_message_custom( $cid, $notice, null, self::inchat_keypad( $s ) );
        }
    }

    /* ───────────────────────── کد دعوت ───────────────────────── */

    private static function gen_code(): string {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $c = '';
        for ( $i = 0; $i < 5; $i++ ) $c .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
        return 'AC' . $c; // بدون خط تیره
    }

    private static function show_my_invite( string $chat_id ): void {
        global $wpdb;
        self::ensure_profile( $chat_id );
        // کد بازِ موجود را دوباره بده؛ وگرنه بساز
        $code = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT code FROM " . self::t('invites') . " WHERE owner=%s AND kind='p2p' AND status='open' ORDER BY id DESC LIMIT 1",
            $chat_id
        ) );
        if ( $code === '' ) {
            do { $code = self::gen_code(); }
            while ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . self::t('invites') . " WHERE code=%s", $code ) ) );
            $wpdb->insert( self::t('invites'), [
                'code'       => $code,
                'owner'      => $chat_id,
                'kind'       => 'p2p',
                'created_at' => current_time('mysql'),
            ] );
        }
        $bu   = ltrim( (string) get_option( 'grb_bot_username', '' ), '@' );
        $link = $bu !== '' ? "https://rubika.ir/{$bu}" : '';
        $code_show = str_replace( '-', '', $code ); // کدهای قدیمی هم بدون خط تیره نمایش داده شوند
        $txt  = "🔗 «دعوت به چت ناشناس»\n━━━━━━━━━━━━━━\n"
              . "این کد را برای هرکسی که می‌خواهی بفرست:\n\n"
              . "🎟 کد دعوت:\n[{$code_show}]\n"
              . ( $link !== '' ? "🤖 لینک ربات:\n[{$link}]\n" : '' )
              . "\n(📋 با لمس کد یا لینک، کپی می‌شود.\n"
              . "طرف مقابل کافیست وارد ربات شود و همین کد را بفرستد تا گفتگوی ناشناسِ شما دو نفر شروع شود.\n"
              . "⚠️ هر کد فقط یک‌بار قابل استفاده است؛ بعد از مصرف، کد جدید بگیر.)";
        GRB_API::send_message_custom( $chat_id, $txt, self::menu_inline( $chat_id ) );
    }

    private static function use_invite_code( string $chat_id, string $code, string $display_name ): void {
        global $wpdb;
        // نرمال‌سازی: کدهای جدید بدون خط تیره‌اند؛ کدهای قدیمی AC-XXXXX را هم بپذیر
        $raw = preg_replace( '/[^A-Z0-9]/', '', strtoupper( trim( $code ) ) ); // ACXXXXX
        $inv = null;
        if ( $raw !== '' ) {
            $candidates = [ $raw ];
            if ( strpos( $raw, 'AC' ) === 0 && strlen( $raw ) > 2 ) {
                $candidates[] = 'AC-' . substr( $raw, 2 ); // فرمت قدیمی
            }
            foreach ( $candidates as $c ) {
                $inv = $wpdb->get_row( $wpdb->prepare(
                    "SELECT * FROM " . self::t('invites') . " WHERE code=%s LIMIT 1", $c
                ) );
                if ( $inv ) break;
            }
        }
        if ( ! $inv || $inv->status !== 'open' ) {
            GRB_API::send_message( $chat_id, "❌ این کد دعوت معتبر نیست یا قبلاً استفاده شده.", self::menu_inline( $chat_id ) );
            return;
        }

        // ─── کد گروهی → هدایت به همان گروه ───
        if ( (string) ( $inv->kind ?? 'p2p' ) === 'group' ) {
            self::ensure_profile( $chat_id, $display_name );
            self::join_group_by_code( $chat_id, $inv );
            return;
        }

        // ─── کد دونفره (چت ناشناس خصوصی) ───
        if ( (string) $inv->owner === $chat_id ) {
            GRB_API::send_message( $chat_id, "😅 این کدِ خودِ شماست! آن را برای دوستتان بفرستید." );
            return;
        }
        if ( self::is_blocked_pair( $chat_id, (string) $inv->owner ) ) {
            GRB_API::send_message( $chat_id, "❌ امکان شروع گفتگو با صاحب این کد وجود ندارد." );
            return;
        }
        if ( self::active_session_for( $chat_id ) ) {
            GRB_API::send_message( $chat_id, "⚠️ اول گفتگوی فعلی خود را ببندید:", GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'anon:endask', '⏹ پایان چت فعلی' ) ],
            ] ) );
            return;
        }
        if ( self::active_session_for( (string) $inv->owner ) ) {
            GRB_API::send_message( $chat_id, "⏳ صاحب این کد همین حالا در گفتگوی دیگری است. کمی بعد دوباره کد را بفرستید." );
            return;
        }
        $wpdb->update( self::t('invites'), [
            'status'  => 'used',
            'used_by' => $chat_id,
            'used_at' => current_time('mysql'),
        ], [ 'id' => $inv->id ] );

        self::ensure_profile( $chat_id, $display_name );
        self::ensure_profile( (string) $inv->owner );
        self::create_session( 'invite', [ (string) $inv->owner, $chat_id ], 2, 'active' );
        $s = (object) [ 'capacity' => 2, 'revealed' => 0 ];
        GRB_API::send_message( (string) $inv->owner, "🎟 یک نفر با کد دعوت شما وارد شد!\n\n" . self::start_notice( $s ), null, self::inchat_keypad( $s ) );
        GRB_API::send_message( $chat_id, self::start_notice( $s ), null, self::inchat_keypad( $s ) );
    }

    /* ───────────────────────── چت گروهی (۲ تا ۱۰ نفر) ───────────────────────── */

    private static function join_group_chat( string $chat_id ): void {
        global $wpdb;
        if ( ! self::group_join_gates( $chat_id ) ) return;

        // پیداکردن گروهِ بازِ دارای ظرفیت
        $open = (array) $wpdb->get_results(
            "SELECT s.*, (SELECT COUNT(*) FROM " . self::t('members') . " m WHERE m.session_id=s.id AND m.left_at IS NULL) AS cnt
             FROM " . self::t('sessions') . " s
             WHERE s.kind='group' AND s.status IN ('waiting','active')
             ORDER BY s.id ASC LIMIT 10"
        );
        $target = null;
        foreach ( $open as $s ) {
            if ( (int) $s->cnt >= (int) $s->capacity ) continue;
            // مسدودی با اعضای فعلی؟
            $ok = true;
            foreach ( self::session_members( (int) $s->id ) as $m ) {
                if ( self::is_blocked_pair( $chat_id, (string) $m->chat_id ) ) { $ok = false; break; }
            }
            if ( $ok ) { $target = $s; break; }
        }

        if ( ! $target ) {
            $sid = self::create_session( 'group', [ $chat_id ], 10, 'waiting' );
            GRB_API::send_message_custom( $chat_id,
                "👥 اتاق چت گروهی جدید ساخته شد!\n"
              . "⏳ منتظر نفر بعدی بمان… به‌محض ورود نفر دوم، گفتگو شروع می‌شود — تا ۱۰ نفر می‌توانند هم‌زمان باشند.\n\n"
              . "🔗 با دکمه «لینک دعوت گروه» می‌توانی دوستانت را مستقیم به همین اتاق دعوت کنی.\n"
              . "برای انصراف «🚪 خروج از گروه» را بفرست.",
                null,
                self::inchat_keypad( (object)[ 'capacity' => 10, 'revealed' => 0 ] )
            );
            return;
        }

        self::add_member_to_group( $chat_id, $target );
    }

    /** شرط‌های مشترک ورود به گروه (نبودن در گفتگوی دیگر) */
    private static function group_join_gates( string $chat_id ): bool {
        if ( self::active_session_for( $chat_id ) ) {
            GRB_API::send_message( $chat_id, "⚠️ شما الان در یک گفتگو هستید. اول آن را ببندید:", GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'anon:endask', '⏹ پایان چت فعلی' ) ],
            ] ) );
            return false;
        }
        self::ensure_profile( $chat_id );
        return true;
    }

    /**
     * افزودن کاربر به یک گروهِ موجود (مسیر مشترک جستجوی خودکار و کد دعوت).
     * $target باید ستون cnt (تعداد اعضای فعال) را داشته باشد.
     */
    private static function add_member_to_group( string $chat_id, $target ): void {
        global $wpdb;
        $sid = (int) $target->id;
        $n   = (int) $target->cnt + 1;

        // برچسب یکتا بر اساس کل اعضای تاریخی (تا بعد از خروج‌ها تکراری نشود)
        $ever = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::t('members') . " WHERE session_id=%d", $sid
        ) );
        $label_no = max( $n, $ever + 1 );

        $wpdb->insert( self::t('members'), [
            'session_id' => $sid,
            'chat_id'    => $chat_id,
            'label'      => "ناشناس {$label_no}",
            'joined_at'  => current_time('mysql'),
        ] );

        $cap = (int) $target->capacity;
        $sk  = (object) [ 'capacity' => $cap, 'revealed' => 0 ];

        if ( $target->status === 'waiting' && $n >= 2 ) {
            $wpdb->update( self::t('sessions'), [
                'status'     => 'active',
                'started_at' => current_time('mysql'),
            ], [ 'id' => $sid ] );
            $notice = self::start_notice( $sk )
                    . "\n\n👥 اعضای فعلی: «{$n} نفر» (تا {$cap} نفر — با «🔗 لینک دعوت گروه» بقیه را هم دعوت کنید)";
            foreach ( self::session_members( $sid ) as $m ) {
                GRB_API::send_message_custom( (string) $m->chat_id, $notice, null, self::inchat_keypad( $sk ) );
            }
            return;
        }

        if ( $target->status === 'waiting' ) {
            GRB_API::send_message_custom( $chat_id,
                "👥 به اتاق در حال تشکیل پیوستی! — {$n} نفر\n⏳ با ورود نفر بعدی گفتگو شروع می‌شود.",
                null, self::inchat_keypad( $sk )
            );
            foreach ( self::peers_of( $sid, $chat_id ) as $m ) {
                GRB_API::send_message( (string) $m->chat_id, "➕ یک نفر به اتاق اضافه شد. — {$n} نفر" );
            }
        } else {
            GRB_API::send_message_custom( $chat_id,
                "👥 به چت گروهی پیوستی! تو «ناشناس {$label_no}» هستی.\n" . self::start_notice( $sk ),
                null, self::inchat_keypad( $sk )
            );
            foreach ( self::peers_of( $sid, $chat_id ) as $m ) {
                GRB_API::send_message_custom( (string) $m->chat_id, "➕ «ناشناس {$label_no}» وارد اتاق شد. — {$n} نفر" );
            }
        }
    }

    /** ساخت/بازیابی کد دعوتِ چندبارمصرفِ مخصوص یک گروه و ارسال آن */
    private static function send_group_invite( string $chat_id, $session ): void {
        global $wpdb;
        $sid  = (int) $session->id;
        $code = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT code FROM " . self::t('invites') . " WHERE kind='group' AND session_id=%d AND status='open' LIMIT 1",
            $sid
        ) );
        if ( $code === '' ) {
            do { $code = self::gen_code(); }
            while ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . self::t('invites') . " WHERE code=%s", $code ) ) );
            $wpdb->insert( self::t('invites'), [
                'code'       => $code,
                'owner'      => $chat_id,
                'kind'       => 'group',
                'session_id' => $sid,
                'created_at' => current_time('mysql'),
            ] );
        }
        $bu   = ltrim( (string) get_option( 'grb_bot_username', '' ), '@' );
        $link = $bu !== '' ? "https://rubika.ir/{$bu}" : '';
        $cnt  = count( self::session_members( $sid ) );
        $cap  = (int) $session->capacity;
        $code_show = str_replace( '-', '', $code ); // کدهای قدیمی هم بدون خط تیره نمایش داده شوند
        GRB_API::send_message_custom( $chat_id,
            "«🔗 دعوت به این گروه»\n━━━━━━━━━━━━━━\n"
          . "این کد را برای دوستانت بفرست تا مستقیم وارد همین اتاق شوند:\n\n"
          . "🎟 کد دعوت گروه:\n[{$code_show}]\n"
          . ( $link !== '' ? "🤖 لینک ربات:\n[{$link}]\n" : '' )
          . "\n(📋 با لمس کد یا لینک، کپی می‌شود.\n"
          . "کافیست وارد ربات شوند و همین کد را بفرستند.\n"
          . "♻️ این کد چندبارمصرف است — تا پرشدن ظرفیت.)\n"
          . "👥 ظرفیت فعلی: «{$cnt} از {$cap} نفر»"
        );
    }

    /** ورود به گروه با کد دعوت گروهی */
    private static function join_group_by_code( string $chat_id, $inv ): void {
        global $wpdb;
        $sess = $wpdb->get_row( $wpdb->prepare(
            "SELECT s.*, (SELECT COUNT(*) FROM " . self::t('members') . " m WHERE m.session_id=s.id AND m.left_at IS NULL) AS cnt
             FROM " . self::t('sessions') . " s WHERE s.id=%d LIMIT 1",
            (int) $inv->session_id
        ) );
        if ( ! $sess || $sess->status === 'ended' ) {
            GRB_API::send_message( $chat_id, "❌ این گروه به پایان رسیده است.", self::menu_inline( $chat_id ) );
            return;
        }
        // عضوِ فعلی همین گروه؟ (وقتی به اینجا برسد یعنی جلسه‌ی فعال ندارد، ولی برای اطمینان)
        foreach ( self::session_members( (int) $sess->id ) as $m ) {
            if ( (string) $m->chat_id === $chat_id ) {
                GRB_API::send_message( $chat_id, "ℹ️ شما همین حالا عضو این گروه هستید." );
                return;
            }
        }
        if ( (int) $sess->cnt >= (int) $sess->capacity ) {
            GRB_API::send_message( $chat_id, "⛔ ظرفیت این گروه تکمیل است ({$sess->capacity} نفر)." );
            return;
        }
        foreach ( self::session_members( (int) $sess->id ) as $m ) {
            if ( self::is_blocked_pair( $chat_id, (string) $m->chat_id ) ) {
                GRB_API::send_message( $chat_id, "❌ امکان ورود به این گروه برای شما وجود ندارد." );
                return;
            }
        }
        if ( ! self::group_join_gates( $chat_id ) ) return;
        self::add_member_to_group( $chat_id, $sess );
    }

    /* ───────────────────────── ریله‌ی پیام‌ها ───────────────────────── */

    private static function relay( string $chat_id, $session, string $text, array $msg, array $upd ): void {
        global $wpdb;
        $sid = (int) $session->id;

        // در گروهِ در انتظار، پیام عادی ریله نمی‌شود
        if ( $session->status === 'waiting' ) {
            GRB_API::send_message( $chat_id, "⏳ هنوز کسی وارد اتاق نشده؛ با ورود نفر بعدی گفتگو شروع می‌شود." );
            return;
        }

        // ضدفلاد ساده: حداکثر یک پیام در ثانیه
        $fk = 'grb_anon_fl_' . substr( md5( $chat_id ), 0, 12 );
        if ( get_transient( $fk ) ) return;
        set_transient( $fk, 1, 1 );

        $file_inline = $msg['file_inline'] ?? $upd['file_inline'] ?? $msg['file'] ?? $upd['file'] ?? null;
        $file_id     = is_array( $file_inline ) ? (string) ( $file_inline['file_id'] ?? '' ) : '';
        $ftype       = is_array( $file_inline ) ? (string) ( $file_inline['type'] ?? 'File' ) : '';

        // استیکر: روبیکا آن را جدا از file_inline می‌فرستد
        $sticker = $msg['sticker'] ?? $upd['sticker'] ?? null;
        if ( $file_id === '' && is_array( $sticker ) ) {
            $file_id = (string) ( $sticker['file']['file_id'] ?? $sticker['file_id'] ?? $sticker['sticker_id'] ?? '' );
            $ftype   = 'Sticker';
            if ( $file_id === '' ) {
                // استیکری که فایل قابل‌دانلود ندارد
                GRB_API::send_message( $chat_id, "ℹ️ این استیکر قابل انتقال نیست؛ یک استیکر دیگر یا عکس امتحان کن." );
                return;
            }
        }

        // گیف: بعضی نسخه‌های روبیکا آن را در کلید جداگانه‌ی animation می‌فرستند
        $anim = $msg['animation'] ?? $upd['animation'] ?? null;
        if ( $file_id === '' && is_array( $anim ) ) {
            $file_id = (string) ( $anim['file']['file_id'] ?? $anim['file_id'] ?? '' );
            $ftype   = 'Gif';
        }

        if ( $text === '' && $file_id === '' ) return;

        $peers = self::peers_of( $sid, $chat_id );
        if ( ! $peers ) {
            GRB_API::send_message( $chat_id, "❌ طرف مقابل گفتگو را ترک کرده است.", self::menu_inline( $chat_id ) );
            self::end_session( $sid, $chat_id, 'peer_gone' );
            return;
        }

        $label    = self::member_label( $sid, $chat_id );
        $is_group = (int) $session->capacity > 2;
        // در چت دونفره پیام بدون هیچ پیشوندی می‌رسد؛ در گروه فقط برچسب گوینده
        $prefix   = $is_group ? "{$label}:\n" : '';

        // هشدار اطلاعات شخصی (فقط به فرستنده)
        if ( $text !== '' && self::looks_like_personal_info( $text ) ) {
            GRB_API::send_message( $chat_id, "⚠️ مراقب باش! به‌نظر می‌رسد پیام شما حاوی اطلاعات شخصی (شماره/لینک/آیدی) است. در چت ناشناس، اشتراک‌گذاری این اطلاعات توصیه نمی‌شود." );
        }

        // فایل: روش مطمئن = دانلود یک‌باره و آپلود دوباره (مثل ماژول پشتیبانی)
        $dl_bytes = ''; $dl_name = ''; $rk_type = 'File'; $try_types = [ 'File' ];
        if ( $file_id !== '' ) {
            $type_map = [
                'image'   => [ 'Image', 'photo.jpg'   ],
                'voice'   => [ 'Voice', 'voice.ogg'   ],
                'video'   => [ 'Video', 'video.mp4'   ],
                'music'   => [ 'Music', 'audio.mp3'   ],
                'audio'   => [ 'Music', 'audio.mp3'   ],
                'gif'     => [ 'Gif',   'anim.gif'    ],
                'sticker' => [ 'Image', 'sticker.png' ],
            ];
            $tk = strtolower( $ftype );
            // اسامی جایگزینی که بعضی نسخه‌های روبیکا برای ویس می‌فرستند
            if ( in_array( $tk, [ 'voicemessage', 'voice_message', 'ptt', 'oga', 'ogg' ], true ) ) $tk = 'voice';
            [ $rk_type, $dl_name ] = $type_map[ $tk ] ?? [ 'File', 'file.bin' ];
            // بعضی سرورها/فرمت‌ها با نوع اصلی رد می‌شوند → نوع‌های جایگزین را هم امتحان می‌کنیم
            if ( $tk === 'gif' )          $try_types = [ 'Gif', 'Video', 'File' ];
            elseif ( $tk === 'sticker' )  $try_types = [ 'Image', 'File' ];
            elseif ( $tk === 'voice' )    $try_types = [ 'Voice', 'Music', 'File' ];
            elseif ( $tk === 'music' )    $try_types = [ 'Music', 'Voice', 'File' ];
            elseif ( $tk === 'image' )    $try_types = [ 'Image', 'File' ];
            elseif ( $tk === 'video' )    $try_types = [ 'Video', 'File' ];
            else                          $try_types = [ $rk_type, 'File' ];
            // نام واقعی فایل اگر در آپدیت بود
            $orig_name = is_array( $file_inline ) ? (string) ( $file_inline['file_name'] ?? '' ) : '';
            if ( $orig_name !== '' ) $dl_name = $orig_name;

            $finfo = GRB_API::get_file( $file_id );
            $url   = $finfo['data']['file_url'] ?? $finfo['data']['download_url'] ?? $finfo['data']['url'] ?? '';
            if ( ! empty( $finfo['ok'] ) && $url ) {
                $dl = GRB_API::download_file( $url );
                if ( ! empty( $dl['ok'] ) ) {
                    $dl_bytes = (string) $dl['bytes'];
                    // اگر نام پیش‌فرض بود، پسوند واقعی را اعمال کن
                    if ( $orig_name === '' && ! empty( $dl['ext'] ) ) {
                        $dl_name = preg_replace( '/\.[A-Za-z0-9]+$/', '', $dl_name ) . '.' . $dl['ext'];
                        $real_ext = strtolower( (string) $dl['ext'] );
                        // گیفِ روبیکا معمولاً mp4 است؛ پسوند gif روی محتوای mp4 باعث ردشدن آپلود می‌شود
                        if ( $tk === 'gif' && $real_ext === 'mp4' ) {
                            $try_types = [ 'Video', 'Gif', 'File' ];
                        }
                        // ویسی که در واقع mp3/m4a است را با نوع Music بهتر می‌پذیرد
                        if ( $tk === 'voice' && in_array( $real_ext, [ 'mp3', 'm4a', 'wav' ], true ) ) {
                            $try_types = [ 'Music', 'Voice', 'File' ];
                        }
                    }
                }
            }
        }

        // ویس/گیف/استیکر: اول ارسال مستقیم با همان file_id (روش نسخه‌های قبلی که ویس در آن کار می‌کرد)،
        // بعد دانلود/آپلود مجدد. بقیه انواع: اول آپلود مجدد (روش فعلی که برای عکس/ویدیو جواب می‌دهد).
        $direct_first = in_array( $tk ?? '', [ 'voice', 'gif', 'sticker' ], true );

        // ارسال به همه‌ی طرف‌ها
        foreach ( $peers as $m ) {
            $to = (string) $m->chat_id;
            if ( $file_id !== '' ) {
                $cap  = trim( $prefix . $text );
                $ok   = false;
                $errs = [];

                if ( $direct_first ) {
                    $r0 = GRB_API::send_file( $to, $file_id, $cap );
                    $ok = ! empty( $r0['ok'] );
                    if ( ! $ok ) $errs[] = 'direct: ' . (string) ( $r0['error'] ?? '?' );
                }
                if ( ! $ok && $dl_bytes !== '' ) {
                    foreach ( $try_types as $tt ) {
                        $r  = GRB_API::send_media_from_bytes( $to, $dl_bytes, $dl_name, $tt, $cap );
                        if ( ! empty( $r['ok'] ) ) { $ok = true; break; }
                        $errs[] = $tt . ': ' . (string) ( $r['error'] ?? '?' );
                    }
                }
                if ( ! $ok && ! $direct_first ) {
                    // fallback: ارسال مستقیم با همان file_id
                    $r2 = GRB_API::send_file( $to, $file_id, $cap );
                    $ok = ! empty( $r2['ok'] );
                    if ( ! $ok ) $errs[] = 'direct: ' . (string) ( $r2['error'] ?? '?' );
                }
                if ( ! $ok ) {
                    // ثبت دلیل دقیق خطا برای عیب‌یابی (در لاگ ربات)
                    if ( class_exists( 'GRB_Database' ) ) {
                        GRB_Database::log( $chat_id, 'out', 'anon_relay_fail', [
                            'type' => $tk ?? '', 'name' => $dl_name, 'has_bytes' => $dl_bytes !== '' ? 1 : 0,
                            'errors' => $errs,
                        ] );
                    }
                    GRB_API::send_message( $to, $prefix . "📎 (یک فایل ارسال شد اما انتقال آن ممکن نشد)" );
                    GRB_API::send_message( $chat_id, "⚠️ ارسال فایل به طرف مقابل ناموفق بود؛ دوباره امتحان کنید." );
                }
            } else {
                GRB_API::send_message_no_keypad( $to, $prefix . $text );
            }
        }

        // شمارش پیام و زمان آخرین فعالیت
        $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::t('members') . " SET msg_count=msg_count+1 WHERE session_id=%d AND chat_id=%s",
            $sid, $chat_id
        ) );
        $wpdb->update( self::t('sessions'), [ 'last_msg_at' => current_time('mysql') ], [ 'id' => $sid ] );

        // ذخیره‌ی پیام
        $kind = 'text';
        if ( $file_id !== '' ) {
            $kind_map = [ 'voice'=>'voice','image'=>'image','gif'=>'gif','sticker'=>'sticker','video'=>'video','music'=>'music' ];
            $kind = $kind_map[ strtolower( $ftype ) ] ?? 'file';
        }
        $wpdb->insert( self::t('messages'), [
            'session_id' => $sid,
            'sender'     => $chat_id,
            'kind'       => $kind,
            'body'       => mb_substr( $text, 0, 2000 ),
            'file_id'    => mb_substr( $file_id, 0, 120 ),
            'created_at' => current_time('mysql'),
        ] );
        $this_msg_id = (int) $wpdb->insert_id;

        // یادگیری جفت پیام↔پاسخ برای «مغز» گروه‌ها
        if ( $kind === 'text' && $text !== '' && $this_msg_id && class_exists( 'GRB_GroupBrain' ) ) {
            $prev = $wpdb->get_row( $wpdb->prepare(
                "SELECT sender, body FROM " . self::t('messages') . "
                 WHERE session_id=%d AND kind='text' AND body<>'' AND id < %d
                 ORDER BY id DESC LIMIT 1",
                $sid, $this_msg_id
            ) );
            if ( $prev && (string) $prev->sender !== $chat_id && (string) $prev->body !== '' ) {
                GRB_GroupBrain::learn_reply( 'ANON', (string) $prev->body, $text );
            }
        }
    }

    private static function looks_like_personal_info( string $t ): bool {
        if ( class_exists( 'GRB_GroupAntiSpam' ) ) {
            $t = GRB_GroupAntiSpam::normalize_digits( $t );
        }
        if ( preg_match( '/(?:\+?98|0)?9\d{9}/', preg_replace( '/[\s\-]/', '', $t ) ) ) return true; // موبایل
        if ( preg_match( '/@[A-Za-z][A-Za-z0-9_]{3,}/', $t ) ) return true;                          // آیدی
        if ( preg_match( '#https?://|rubika\.ir/|t\.me/#i', $t ) ) return true;                      // لینک
        return false;
    }

    /* ───────────────────────── اکشن‌های داخل چت ───────────────────────── */

    /** پرسش تأیید قبل از بستن گفتگو */
    private static function ask_end_confirm( string $chat_id ): void {
        $s = self::active_session_for( $chat_id );
        if ( ! $s ) {
            GRB_API::send_message( $chat_id, "ℹ️ گفتگوی فعالی ندارید.", self::menu_inline( $chat_id ) );
            return;
        }
        $is_group = (int) $s->capacity > 2;
        $q = $is_group
            ? "🚪 مطمئنی می‌خواهی از گروه خارج شوی؟"
            : "⏹ مطمئنی می‌خواهی این گفتگو را ببندی؟";
        GRB_API::send_message( $chat_id, $q, GRB_API::inline_keypad( [
            [
                GRB_API::inline_button( 'anon:endyes', '✅ بله، ببند' ),
                GRB_API::inline_button( 'anon:endno',  '↩️ نه، ادامه می‌دهم' ),
            ],
        ] ) );
    }

    private static function inchat_action( string $chat_id, $session, string $action ): void {
        switch ( $action ) {
            case 'end':
                self::ask_end_confirm( $chat_id );
                return;
            case 'stats':
                GRB_API::send_message_custom( $chat_id, self::stats_text( $session, $chat_id ) );
                return;
            case 'viewprofile':
                self::view_peer_profile( $chat_id, $session );
                return;
            case 'grouplink':
                if ( (int) $session->capacity > 2 ) {
                    self::send_group_invite( $chat_id, $session );
                } else {
                    GRB_API::send_message( $chat_id, "ℹ️ این گزینه مخصوص چت گروهی است." );
                }
                return;
            case 'friend':
                self::send_consent_request( $chat_id, $session, 'friend' );
                return;
            case 'reveal':
                self::send_consent_request( $chat_id, $session, 'reveal' );
                return;
            case 'block':
                self::block_in_session( $chat_id, $session );
                return;
        }
    }

    /** نمایش پروفایل طرف مقابل — فقط در چت عادی (افشاشده) یا بین دوستان */
    private static function view_peer_profile( string $chat_id, $session ): void {
        if ( (int) $session->capacity > 2 ) {
            GRB_API::send_message( $chat_id, "ℹ️ این گزینه فقط در چت دونفره در دسترس است." );
            return;
        }
        $peers = self::peers_of( (int) $session->id, $chat_id );
        if ( count( $peers ) !== 1 ) return;
        $peer = (string) $peers[0]->chat_id;

        $allowed = ! empty( $session->revealed ) || self::are_friends( $chat_id, $peer );
        if ( ! $allowed ) {
            GRB_API::send_message_custom( $chat_id,
                "🔒 این یک گفتگوی ناشناس است و پروفایل طرف مقابل پنهان است.\n"
              . "برای دیدن پروفایل، «🤝 درخواست دوستی» یا «🔓 تبدیل به چت عادی» بفرست — اگر طرف مقابل قبول کند، پروفایل هر دو نمایان می‌شود."
            );
            return;
        }
        $p = self::ensure_profile( $peer );
        GRB_API::send_message_custom( $chat_id, "«👤 پروفایل هم‌صحبت شما»\n━━━━━━━━━━━━━━\n" . self::profile_card( $p ) );
    }

    private static function fmt_duration( int $seconds ): string {
        $seconds = max( 0, $seconds );
        $h = intdiv( $seconds, 3600 );
        $m = intdiv( $seconds % 3600, 60 );
        if ( $h > 0 ) return "{$h} ساعت و {$m} دقیقه";
        if ( $m > 0 ) return "{$m} دقیقه";
        return "کمتر از یک دقیقه";
    }

    private static function stats_text( $session, string $chat_id ): string {
        $start = $session->started_at ?: $session->created_at;
        $dur   = self::fmt_duration( time() - strtotime( (string) $start ) );
        $members = self::session_members( (int) $session->id, false );
        $total = 0; $mine = 0; $lines = '';
        foreach ( $members as $m ) {
            $total += (int) $m->msg_count;
            if ( $m->chat_id === $chat_id ) $mine = (int) $m->msg_count;
            if ( (int) $session->capacity > 2 ) {
                $lines .= "• {$m->label}: {$m->msg_count} پیام" . ( $m->left_at ? ' — خارج شده' : '' ) . "\n";
            }
        }
        $txt = "«📊 آمار این گفتگو»\n━━━━━━━━━━━━━━\n"
             . "⏱ مدت گفتگو: {$dur}\n"
             . "✉️ مجموع پیام‌ها: {$total}\n"
             . "🙋 پیام‌های شما: {$mine}\n";
        if ( $lines !== '' ) $txt .= $lines;
        return rtrim( $txt );
    }

    /** پایان جلسه؛ $by = چه کسی آن را تمام کرد (خالی = سیستم) */
    private static function end_session( int $session_id, string $by, string $why ): void {
        global $wpdb;
        $session = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . self::t('sessions') . " WHERE id=%d", $session_id
        ) );
        if ( ! $session || $session->status === 'ended' ) return;

        $members  = self::session_members( $session_id );
        $is_group = (int) $session->capacity > 2;

        if ( $is_group && $by !== '' ) {
            // در گروه: فقط همین عضو خارج می‌شود؛ اگر کمتر از ۲ نفر ماند، کل گروه تمام
            $wpdb->update( self::t('members'),
                [ 'left_at' => current_time('mysql') ],
                [ 'session_id' => $session_id, 'chat_id' => $by ]
            );
            $label = self::member_label( $session_id, $by );
            GRB_API::send_message_custom( $by, "🚪 از گروه ناشناس خارج شدی.\n\n" . self::stats_text( $session, $by ), self::menu_inline( $by ) );
            self::restore_main_keyboard( $by );

            $remain = self::session_members( $session_id );
            foreach ( $remain as $m ) {
                GRB_API::send_message_custom( (string) $m->chat_id, "🚪 «{$label}» گروه را ترک کرد. — " . count( $remain ) . " نفر باقی مانده" );
            }
            if ( count( $remain ) < 2 ) {
                foreach ( $remain as $m ) {
                    GRB_API::send_message_custom( (string) $m->chat_id, "⏹ چت گروهی به دلیل کمبود اعضا پایان یافت.\n\n" . self::stats_text( $session, (string) $m->chat_id ), self::menu_inline( (string) $m->chat_id ) );
                    self::restore_main_keyboard( (string) $m->chat_id );
                    $wpdb->update( self::t('members'), [ 'left_at' => current_time('mysql') ], [ 'session_id' => $session_id, 'chat_id' => (string) $m->chat_id ] );
                }
                $wpdb->update( self::t('sessions'), [ 'status' => 'ended', 'ended_at' => current_time('mysql') ], [ 'id' => $session_id ] );
            }
            return;
        }

        // ۱به۱ (یا پایان کامل گروه توسط سیستم)
        $wpdb->update( self::t('sessions'), [ 'status' => 'ended', 'ended_at' => current_time('mysql') ], [ 'id' => $session_id ] );
        $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::t('members') . " SET left_at=%s WHERE session_id=%d AND left_at IS NULL",
            current_time('mysql'), $session_id
        ) );

        // ثبت آخرین هم‌صحبت برای «بازگشت به چت قبلی» (فقط ۱به۱) — پیشنهادِ یک‌بارمصرف
        if ( ! $is_group && count( $members ) === 2 ) {
            $a = (string) $members[0]->chat_id; $b = (string) $members[1]->chat_id;
            self::ensure_profile( $a ); self::ensure_profile( $b );
            self::update_profile( $a, [ 'last_peer' => $b, 'last_session' => $session_id ] );
            self::update_profile( $b, [ 'last_peer' => $a, 'last_session' => $session_id ] );
            self::offer_rejoin( $a );
            self::offer_rejoin( $b );
        }

        foreach ( $members as $m ) {
            $cid  = (string) $m->chat_id;
            $head = $cid === $by ? "⏹ گفتگو را پایان دادی." : "⏹ طرف مقابل گفتگو را پایان داد.";
            if ( $why === 'idle_timeout' ) $head = "⏹ گفتگو به دلیل بی‌فعالیتی طولانی به‌صورت خودکار بسته شد.";
            if ( $why === 'blocked' && $cid !== $by ) $head = "⏹ گفتگو پایان یافت.";
            $rows = [];
            if ( ! $is_group ) {
                $rows[] = [ GRB_API::inline_button( 'anon:rand', '🎲 چت جدید' ), GRB_API::inline_button( 'anon:rejoin', '🔄 بازگشت به همین چت' ) ];
                $rows[] = [ GRB_API::inline_button( 'anon:friend_last', '🤝 درخواست دوستی' ), GRB_API::inline_button( 'anon:blk_last', '⛔ مسدود کردن' ) ];
            }
            $rows[] = [ GRB_API::inline_button( 'anon:menu', '🎭 منوی چت ناشناس' ) ];
            GRB_API::send_message_custom( $cid, $head . "\n\n" . self::stats_text( $session, $cid ), GRB_API::inline_keypad( $rows ) );
            self::restore_main_keyboard( $cid );
        }
    }

    /** برگرداندن کیبورد اصلی ربات بعد از خروج از چت */
    private static function restore_main_keyboard( string $chat_id ): void {
        if ( ! class_exists( 'GRB_Bot' ) ) return;
        $kb = GRB_Bot::main_reply_keyboard_public( $chat_id );
        if ( ! $kb ) return;
        GRB_API::send_raw( 'sendMessage', [
            'chat_id'          => $chat_id,
            'text'             => '🏠 به منوی اصلی برگشتی.',
            'chat_keypad'      => $kb,
            'chat_keypad_type' => 'New',
        ] );
    }

    /* ───────────────────────── مسدودسازی ───────────────────────── */

    private static function do_block( string $chat_id, string $target ): void {
        global $wpdb;
        if ( $target === '' || $target === $chat_id ) return;
        $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO " . self::t('blocks') . " (blocker, blocked, created_at) VALUES (%s,%s,%s)",
            $chat_id, $target, current_time('mysql')
        ) );
    }

    private static function block_in_session( string $chat_id, $session ): void {
        $peers = self::peers_of( (int) $session->id, $chat_id );
        if ( (int) $session->capacity > 2 ) {
            GRB_API::send_message_custom( $chat_id, "ℹ️ در چت گروهی، مسدودسازی تکی ممکن نیست؛ می‌توانی «🚪 خروج از گروه» بزنی." );
            return;
        }
        if ( count( $peers ) === 1 ) {
            self::do_block( $chat_id, (string) $peers[0]->chat_id );
            GRB_API::send_message( $chat_id, "⛔ کاربر مسدود شد و دیگر به شما وصل نمی‌شود." );
            self::end_session( (int) $session->id, $chat_id, 'blocked' );
        }
    }

    private static function block_last( string $chat_id ): void {
        $p = self::profile( $chat_id );
        if ( ! $p || (string) $p->last_peer === '' ) {
            GRB_API::send_message( $chat_id, "❌ هم‌صحبت قبلی‌ای ثبت نشده." );
            return;
        }
        self::do_block( $chat_id, (string) $p->last_peer );
        GRB_API::send_message( $chat_id, "⛔ کاربر مسدود شد و دیگر به شما وصل نمی‌شود.", self::menu_inline( $chat_id ) );
    }

    /* ───────────────────────── درخواست‌های رضایت‌محور ───────────────────────── */
    /* friend = دوستی (افشای هویت + افزودن به لیست دوستان)
       reveal = تبدیل چت ناشناس به عادی (فقط افشای هویت، چت ادامه می‌یابد)
       chat   = درخواست شروع گفتگوی جدید (بازگشت به چت قبلی/دوستان) */

    private static function create_request( string $from, string $to, string $type, int $session_id = 0 ): int {
        global $wpdb;
        // درخواستِ مشابهِ در انتظار را دوباره نساز
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . self::t('requests') . "
             WHERE from_chat=%s AND to_chat=%s AND type=%s AND status='pending'
               AND created_at > %s LIMIT 1",
            $from, $to, $type, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS )
        ) );
        if ( $exists ) return 0;
        $wpdb->insert( self::t('requests'), [
            'from_chat'  => $from,
            'to_chat'    => $to,
            'type'       => $type,
            'session_id' => $session_id,
            'created_at' => current_time('mysql'),
        ] );
        return (int) $wpdb->insert_id;
    }

    private static function send_consent_request( string $chat_id, $session, string $type ): void {
        if ( (int) $session->capacity > 2 ) {
            GRB_API::send_message( $chat_id, "ℹ️ این گزینه فقط در چت دونفره در دسترس است." );
            return;
        }
        $peers = self::peers_of( (int) $session->id, $chat_id );
        if ( count( $peers ) !== 1 ) return;
        $peer = (string) $peers[0]->chat_id;

        $rid = self::create_request( $chat_id, $peer, $type, (int) $session->id );
        if ( ! $rid ) {
            GRB_API::send_message( $chat_id, "⏳ قبلاً همین درخواست را فرستاده‌ای؛ منتظر پاسخ طرف مقابل بمان." );
            return;
        }
        $what = $type === 'friend'
            ? "🤝 هم‌صحبتت «درخواست دوستی» فرستاد!\nاگر قبول کنی، نام و نام کاربری هر دو طرف برای هم نمایش داده می‌شود و به لیست دوستان هم اضافه می‌شوید."
            : "🔓 هم‌صحبتت می‌خواهد چت از حالت ناشناس خارج شود!\nاگر قبول کنی، نام و نام کاربری هر دو طرف برای هم نمایش داده می‌شود.";
        GRB_API::send_message_custom( $peer, $what, GRB_API::inline_keypad( [
            [ GRB_API::inline_button( "anon:acc:{$rid}", '✅ قبول می‌کنم' ), GRB_API::inline_button( "anon:dec:{$rid}", '❌ نه، ممنون' ) ],
        ] ) );
        GRB_API::send_message( $chat_id, "📨 درخواست ارسال شد؛ منتظر پاسخ طرف مقابل بمان." );
    }

    private static function send_request_last( string $chat_id, string $type ): void {
        $p = self::profile( $chat_id );
        if ( ! $p || (string) $p->last_peer === '' ) {
            GRB_API::send_message( $chat_id, "❌ هم‌صحبت قبلی‌ای ثبت نشده." );
            return;
        }
        $peer = (string) $p->last_peer;
        if ( self::is_blocked_pair( $chat_id, $peer ) ) {
            GRB_API::send_message( $chat_id, "❌ امکان ارسال درخواست به این کاربر وجود ندارد." );
            return;
        }
        $rid = self::create_request( $chat_id, $peer, $type, (int) $p->last_session );
        if ( ! $rid ) {
            GRB_API::send_message( $chat_id, "⏳ قبلاً همین درخواست را فرستاده‌ای." );
            return;
        }
        $what = "🤝 هم‌صحبتِ قبلی‌ات برایت «درخواست دوستی» فرستاد!\nاگر قبول کنی، نام و نام کاربری هر دو طرف برای هم نمایش داده می‌شود.";
        GRB_API::send_message_custom( $peer, $what, GRB_API::inline_keypad( [
            [ GRB_API::inline_button( "anon:acc:{$rid}", '✅ قبول می‌کنم' ), GRB_API::inline_button( "anon:dec:{$rid}", '❌ نه، ممنون' ) ],
        ] ) );
        GRB_API::send_message( $chat_id, "📨 درخواست ارسال شد." );
    }

    private static function request_rejoin( string $chat_id ): void {
        if ( ! self::rejoin_available( $chat_id ) ) {
            GRB_API::send_message_custom( $chat_id, "ℹ️ مهلت بازگشت به چت قبلی گذشته است.\nمی‌توانی با «🎲 چت شانسی» هم‌صحبت جدیدی پیدا کنی.", self::menu_inline( $chat_id ) );
            return;
        }
        $p = self::profile( $chat_id );
        if ( ! $p || (string) $p->last_peer === '' ) {
            GRB_API::send_message( $chat_id, "❌ هم‌صحبت قبلی‌ای ثبت نشده.", self::menu_inline( $chat_id ) );
            return;
        }
        self::consume_rejoin_offer( $chat_id );
        self::send_chat_request( $chat_id, (string) $p->last_peer );
    }

    private static function send_chat_request( string $chat_id, string $target ): void {
        if ( self::is_blocked_pair( $chat_id, $target ) ) {
            GRB_API::send_message( $chat_id, "❌ امکان شروع گفتگو با این کاربر وجود ندارد." );
            return;
        }
        if ( self::active_session_for( $chat_id ) ) {
            GRB_API::send_message( $chat_id, "⚠️ اول گفتگوی فعلی‌ات را ببند:", GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'anon:endask', '⏹ پایان چت فعلی' ) ],
            ] ) );
            return;
        }
        $rid = self::create_request( $chat_id, $target, 'chat' );
        if ( ! $rid ) {
            GRB_API::send_message( $chat_id, "⏳ قبلاً درخواست گفتگو فرستاده‌ای؛ منتظر پاسخ بمان." );
            return;
        }
        GRB_API::send_message( $target,
            "🔄 یکی از هم‌صحبت‌های قبلی/دوستانت می‌خواهد دوباره با تو گفتگو کند.\nقبول می‌کنی؟",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( "anon:acc:{$rid}", '✅ شروع گفتگو' ), GRB_API::inline_button( "anon:dec:{$rid}", '❌ نه' ) ],
            ] )
        );
        GRB_API::send_message( $chat_id, "📨 درخواست گفتگو ارسال شد؛ اگر طرف مقابل قبول کند، به هم وصل می‌شوید." );
    }

    private static function request_decide( string $chat_id, int $rid, bool $accept, string $mid = '' ): void {
        global $wpdb;
        // حذف پیامِ دکمه‌دار تا «قبول/رد» باقی نماند
        if ( $mid !== '' ) GRB_API::delete_message( $chat_id, $mid );

        $req = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . self::t('requests') . " WHERE id=%d AND to_chat=%s AND status='pending' LIMIT 1",
            $rid, $chat_id
        ) );
        if ( ! $req ) {
            GRB_API::send_message( $chat_id, "❌ این درخواست دیگر معتبر نیست." );
            self::fix_keyboard( $chat_id );
            return;
        }
        $wpdb->update( self::t('requests'), [ 'status' => $accept ? 'accepted' : 'declined' ], [ 'id' => $rid ] );
        $from = (string) $req->from_chat;

        if ( ! $accept ) {
            // کیبورد ردکننده را به حالت درست برگردان (دکمه‌های قبول/رد از کیبورد پاک شوند)
            $s = self::active_session_for( $chat_id );
            if ( $s ) {
                GRB_API::send_message( $chat_id, "✅ درخواست رد شد.", null, self::inchat_keypad( $s ) );
            } else {
                GRB_API::send_message( $chat_id, "✅ درخواست رد شد." );
                self::restore_main_keyboard( $chat_id );
            }
            GRB_API::send_message( $from, "ℹ️ طرف مقابل درخواست شما را نپذیرفت." );
            return;
        }

        if ( $req->type === 'chat' ) {
            if ( self::active_session_for( $from ) || self::active_session_for( $chat_id ) ) {
                GRB_API::send_message( $chat_id, "⏳ یکی از طرفین الان در گفتگوی دیگری است؛ بعداً دوباره امتحان کنید." );
                self::fix_keyboard( $chat_id );
                GRB_API::send_message( $from, "⏳ الان امکان شروع گفتگو نیست — یکی از طرفین مشغول است." );
                return;
            }
            self::ensure_profile( $from ); self::ensure_profile( $chat_id );
            // بین دوستان → گفتگوی «عادی» (پروفایل قابل مشاهده)؛ وگرنه ناشناس
            $revealed = self::are_friends( $from, $chat_id ) ? 1 : 0;
            self::create_session( 'invite', [ $from, $chat_id ], 2, 'active', $revealed );
            $s = (object) [ 'capacity' => 2, 'revealed' => $revealed ];
            $head = $revealed ? "💬 «گفتگو با دوستت شروع شد!»" : "🔄 گفتگوی دوباره شروع شد!";
            foreach ( [ $from, $chat_id ] as $cid ) {
                GRB_API::send_message_custom( $cid, $head . "\n\n" . self::start_notice( $s ), null, self::inchat_keypad( $s ) );
            }
            return;
        }

        // friend / reveal → افشای هویت دوطرفه
        $pa = self::ensure_profile( $from );
        $pb = self::ensure_profile( $chat_id );
        if ( $req->type === 'friend' ) {
            // ثبت دوستی (جفت مرتب‌شده برای یکتایی)
            [ $a, $b ] = $from < $chat_id ? [ $from, $chat_id ] : [ $chat_id, $from ];
            $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO " . self::t('friends') . " (a_chat, b_chat, status, created_at) VALUES (%s,%s,'accepted',%s)",
                $a, $b, current_time('mysql')
            ) );
        }
        $head = $req->type === 'friend' ? "«🤝 دوستی برقرار شد!»" : "«🔓 چت به گفتگوی عادی تبدیل شد!»";
        GRB_API::send_message_custom( $from,    "{$head}\n━━━━━━━━━━━━━━\nمشخصات طرف مقابل:\n" . self::profile_card( $pb ) );
        GRB_API::send_message_custom( $chat_id, "{$head}\n━━━━━━━━━━━━━━\nمشخصات طرف مقابل:\n" . self::profile_card( $pa ) );

        // اگر همین حالا با هم در یک گفتگوی فعال هستند → جلسه «عادی» می‌شود و کیبورد تازه می‌شود
        $sess = self::active_session_for( $chat_id );
        $kb_refreshed = false;
        if ( $sess && (int) $sess->capacity === 2 && empty( $sess->revealed ) ) {
            $with_from = false;
            foreach ( self::peers_of( (int) $sess->id, $chat_id ) as $m ) {
                if ( (string) $m->chat_id === $from ) { $with_from = true; break; }
            }
            if ( $with_from ) {
                $wpdb->update( self::t('sessions'), [ 'revealed' => 1 ], [ 'id' => (int) $sess->id ] );
                $sess->revealed = 1;
                $kb_refreshed = true;
                foreach ( [ $from, $chat_id ] as $cid ) {
                    GRB_API::send_message_custom( $cid,
                        "🔓 این گفتگو از این پس «عادی» است؛ با دکمه «👤 دیدن پروفایل» می‌توانید پروفایل یکدیگر را ببینید.",
                        null,
                        self::inchat_keypad( $sess )
                    );
                }
            }
        }
        // در غیر این صورت، کیبورد پذیرنده را که با دکمه‌های قبول/رد جایگزین شده بود برگردان
        if ( ! $kb_refreshed ) {
            self::fix_keyboard( $chat_id );
        }
    }

    /** کیبورد کاربر را به وضعیت درست برگردان: داخل چت → کیبورد چت؛ وگرنه کیبورد اصلی ربات */
    private static function fix_keyboard( string $chat_id ): void {
        $s = self::active_session_for( $chat_id );
        if ( $s ) {
            GRB_API::send_raw( 'sendMessage', [
                'chat_id'          => $chat_id,
                'text'             => '⌨️ دکمه‌های گفتگو فعال شدند.',
                'chat_keypad'      => self::inchat_keypad( $s ),
                'chat_keypad_type' => 'New',
            ] );
        } else {
            self::restore_main_keyboard( $chat_id );
        }
    }

    /* ───────────────────────── دوستان ───────────────────────── */

    private static function show_friends( string $chat_id ): void {
        global $wpdb;
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT a_chat, b_chat FROM " . self::t('friends') . "
             WHERE status='accepted' AND (a_chat=%s OR b_chat=%s) ORDER BY id DESC LIMIT 10",
            $chat_id, $chat_id
        ) );
        if ( ! $rows ) {
            GRB_API::send_message_custom( $chat_id, "🤝 هنوز دوستی ثبت نشده.\nداخل چت ناشناس «🤝 درخواست دوستی» بفرست؛ اگر طرف مقابل قبول کند، اینجا اضافه می‌شود.", self::menu_inline( $chat_id ) );
            return;
        }
        $kb = [];
        foreach ( $rows as $r ) {
            $other = (string) ( $r->a_chat === $chat_id ? $r->b_chat : $r->a_chat );
            $p = self::profile( $other );
            $nm = $p && $p->name !== '' ? $p->name : 'دوست ناشناس';
            $u  = $p && $p->username !== '' ? " ({$p->username})" : '';
            $kb[] = [ GRB_API::inline_button( 'anon:chatreq:' . $other, "💬 {$nm}{$u}" ) ];
        }
        $kb[] = [ GRB_API::inline_button( 'anon:menu', '↩️ بازگشت' ) ];
        GRB_API::send_message( $chat_id, "🤝 دوستان شما — برای ارسال درخواست گفتگو روی هرکدام بزنید:", GRB_API::inline_keypad( $kb ) );
    }

    /* ───────────────────────── اعلان به مدیران ───────────────────────── */

}
