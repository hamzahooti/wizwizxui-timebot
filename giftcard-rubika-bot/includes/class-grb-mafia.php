<?php
/**
 * GRB_Mafia — بازی «مافیا» چندنفره داخل ربات روبیکا
 *
 * مدل اجرا: کاملاً مبتنی بر چتِ خصوصی (relay). هیچ گروه واقعیِ روبیکا لازم نیست؛
 * میزبان یک «اتاق» می‌سازد و کدی می‌گیرد، بقیه با کد وارد می‌شوند و همه‌چیز با
 * پیام خصوصی برای تک‌تکِ بازیکن‌ها هدایت می‌شود.
 *
 * چون ربات webhook/polling است و تایمر دقیقِ پس‌زمینه ندارد، بازی «استپ‌محور»
 * است: هر فاز با کاملِ شدنِ کنش‌ها (یا با دکمه‌ی میزبان) جلو می‌رود.
 *
 * نقش‌ها
 *   تیم مافیا : 😈 مافیا · 🩸 دکتر مافیا (اختیاری)
 *   تیم شهر   : 🧑 شهروند · 🧑‍⚕️ دکتر · 🕵️ کارآگاه · 🛡 نگهبان · 🎯 حرفه‌ای (اختیاری)
 *
 * نکته‌ی طراحی: «حرفه‌ای/شات‌گان» به‌صورت تیرانداز تیمِ شهر پیاده شده تا «دکتر
 * مافیا» معنا پیدا کند (دکتر مافیا، مافیا را از تیرِ حرفه‌ای نجات می‌دهد). اگر
 * بخواهی حرفه‌ای را در تیمِ مافیا بگذاریم، با یک تغییرِ کوچک امکان‌پذیر است.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Mafia {

    const OPT_ENABLED  = 'grb_mafia_enabled';
    const OPT_DB_READY = 'grb_mafia_db_ready';

    const MIN_PLAYERS = 5;
    const MAX_PLAYERS = 15;

    // ── زمان‌بندیِ فازها (ثانیه) ──
    const T_PRENIGHT = 60;   // گفت‌وگوی پیش از شب
    const T_NIGHT    = 60;   // مهلتِ اقدام در شب
    const T_DAY      = 180;  // بحثِ روز پیش از رأی‌گیری
    const T_VOTE     = 30;   // مهلتِ رأی‌گیری
    const T_DEFENSE  = 45;   // مهلتِ دفاع در دادگاه
    const T_FINAL    = 45;   // مهلتِ رأی‌گیریِ نهاییِ دادگاه (اعدام/بخشش)
    const T_POSTCHAT = 120;  // گپِ آزادِ پس از پایانِ بازی
    const T_MATCH    = 60;   // شمارشِ معکوسِ شروعِ بازیِ آنلاین پس از رسیدن به حدِنصاب
    const ONLINE_TTL = 900;  // عمرِ مجازِ صفِ آنلاینِ ناکامل (ثانیه)

    // ── محدودیتِ استفاده از قابلیتِ نقش‌ها ──
    const ABILITY_LIMIT = 2; // هر نقشِ ویژه‌ی شهر (جز دکتر) فقط دو بار می‌تواند قابلیتش را به‌کار ببرد
    const DOCTOR_SELF_LIMIT = 1; // دکتر فقط یک‌بار می‌تواند خودش را نجات دهد

    /* ───────────────────────── فعال‌بودن و نصب ───────────────────────── */

    public static function is_enabled(): bool {
        return get_option( self::OPT_ENABLED, '1' ) !== '0';
    }

    public static function init(): void {
        if ( get_option( self::OPT_DB_READY ) !== GRB_VERSION ) {
            self::install_tables();
            update_option( self::OPT_DB_READY, GRB_VERSION );
        }
        add_action( 'grb_mafia_cleanup', [ __CLASS__, 'cron_cleanup' ] );
        if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'grb_mafia_cleanup' ) ) {
            wp_schedule_event( time() + 1200, 'hourly', 'grb_mafia_cleanup' );
        }
        // تیکِ زمان‌بندیِ فازها (با single-event زمان‌بندی می‌شود؛ این هوک اجراکننده است)
        add_action( 'grb_mafia_tick', [ __CLASS__, 'tick_rooms' ] );
    }

    private static function rooms_tbl(): string {
        global $wpdb; return $wpdb->prefix . 'grb_mafia_rooms';
    }
    private static function players_tbl(): string {
        global $wpdb; return $wpdb->prefix . 'grb_mafia_players';
    }

    private static function install_tables(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta( "CREATE TABLE IF NOT EXISTS " . self::rooms_tbl() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(20) NOT NULL DEFAULT '',
            host VARCHAR(80) NOT NULL DEFAULT '',
            status VARCHAR(16) NOT NULL DEFAULT 'lobby',
            day_no TINYINT UNSIGNED NOT NULL DEFAULT 0,
            settings TEXT NULL,
            state LONGTEXT NULL,
            created_at DATETIME DEFAULT NULL,
            updated_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY code (code),
            KEY status (status),
            KEY host (host)
        ) {$charset};" );

        dbDelta( "CREATE TABLE IF NOT EXISTS " . self::players_tbl() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            room_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            chat_id VARCHAR(80) NOT NULL DEFAULT '',
            name VARCHAR(60) NOT NULL DEFAULT '',
            role VARCHAR(20) NOT NULL DEFAULT '',
            alive TINYINT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY room_user (room_id, chat_id),
            KEY chat_id (chat_id),
            KEY room_id (room_id)
        ) {$charset};" );
    }

    /* ───────────────────────── نام بازیکن (مشترک با بازی‌ها) ───────────── */

    private static function get_name( string $chat_id ): string {
        $n = class_exists( 'GRB_Database' ) ? (string) GRB_Database::get_user_meta( $chat_id, 'grb_game_name' ) : '';
        $n = trim( $n );
        if ( $n !== '' ) return $n;
        $raw = class_exists( 'GRB_Database' ) ? GRB_Database::get_user_meta( $chat_id, 'anon_profile' ) : null;
        if ( $raw ) {
            $d = json_decode( (string) $raw, true );
            if ( is_array( $d ) && ! empty( $d['name'] ) ) {
                $name = trim( (string) $d['name'] );
                if ( $name !== '' ) { self::set_name( $chat_id, $name ); return $name; }
            }
        }
        return '';
    }

    private static function set_name( string $chat_id, string $name ): void {
        global $wpdb;
        $name = trim( mb_substr( $name, 0, 30, 'UTF-8' ) );
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}grb_user_meta (chat_id, meta_key, meta_value)
             VALUES (%s, 'grb_game_name', %s)
             ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
            $chat_id, $name
        ) );
    }

    /** اگر نام داریم اکشن را اجرا کن، وگرنه اول نام را بپرس */
    private static function require_name_then( string $chat_id, string $act ): void {
        $name = self::get_name( $chat_id );
        if ( $name !== '' ) { self::run_action( $chat_id, $act ); return; }
        GRB_Database::set_state( $chat_id, 'mafia_name', [ 'act' => $act ] );
        GRB_API::send_message_custom( $chat_id,
            "👋 قبل از شروعِ مافیا، اسمت را بفرست:\n(همین اسم به بقیه‌ی بازیکن‌ها نشان داده می‌شود)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'mafia:menu', '🔙 بازگشت' ) ] ] )
        );
    }

    private static function run_action( string $chat_id, string $act ): void {
        if ( $act === 'create' ) { self::create_room( $chat_id ); return; }
        if ( $act === 'online' ) { self::join_online( $chat_id ); return; }
        if ( strpos( $act, 'join:' ) === 0 ) { self::do_join( $chat_id, substr( $act, 5 ) ); return; }
        self::show_menu( $chat_id );
    }

    /* ───────────────────────── دسترسی به اتاق/بازیکن ───────────────────── */

    private static function get_room( int $room_id ): ?array {
        global $wpdb;
        if ( $room_id <= 0 ) return null;
        $r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::rooms_tbl() . " WHERE id=%d LIMIT 1", $room_id ), ARRAY_A );
        return $r ?: null;
    }

    private static function get_room_by_code( string $code ): ?array {
        global $wpdb;
        $r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::rooms_tbl() . " WHERE code=%s LIMIT 1", $code ), ARRAY_A );
        return $r ?: null;
    }

    /** اتاقِ فعالِ این کاربر (هر اتاقی که پایان‌نیافته باشد) */
    private static function current_room_id( string $chat_id ): int {
        global $wpdb;
        $id = $wpdb->get_var( $wpdb->prepare(
            "SELECT p.room_id FROM " . self::players_tbl() . " p
             JOIN " . self::rooms_tbl() . " r ON r.id = p.room_id
             WHERE p.chat_id=%s AND r.status <> 'ended'
             ORDER BY p.room_id DESC LIMIT 1",
            $chat_id
        ) );
        return (int) $id;
    }

    private static function roster( int $room_id ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM " . self::players_tbl() . " WHERE room_id=%d ORDER BY id ASC", $room_id
        ), ARRAY_A );
        return is_array( $rows ) ? $rows : [];
    }

    private static function alive( int $room_id ): array {
        return array_values( array_filter( self::roster( $room_id ), function( $p ) {
            return (int) $p['alive'] === 1;
        } ) );
    }

    private static function player_in( int $room_id, string $chat_id ): ?array {
        foreach ( self::roster( $room_id ) as $p ) {
            if ( (string) $p['chat_id'] === (string) $chat_id ) return $p;
        }
        return null;
    }

    private static function player_by_id( int $pid ): ?array {
        global $wpdb;
        $r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::players_tbl() . " WHERE id=%d LIMIT 1", $pid ), ARRAY_A );
        return $r ?: null;
    }

    private static function update_room( int $room_id, array $fields ): void {
        global $wpdb;
        $fields['updated_at'] = current_time( 'mysql' );
        $wpdb->update( self::rooms_tbl(), $fields, [ 'id' => $room_id ] );
    }

    private static function get_state( array $room ): array {
        $d = json_decode( (string) ( $room['state'] ?? '' ), true );
        return is_array( $d ) ? $d : [];
    }
    private static function save_state( int $room_id, array $state ): void {
        self::update_room( $room_id, [ 'state' => wp_json_encode( $state, JSON_UNESCAPED_UNICODE ) ] );
    }
    private static function get_settings( array $room ): array {
        $d = json_decode( (string) ( $room['settings'] ?? '' ), true );
        if ( ! is_array( $d ) ) $d = self::default_settings();
        if ( empty( $d['roles'] ) || ! is_array( $d['roles'] ) ) $d['roles'] = self::default_settings()['roles'];
        return $d;
    }
    private static function save_settings( int $room_id, array $settings ): void {
        self::update_room( $room_id, [ 'settings' => wp_json_encode( $settings, JSON_UNESCAPED_UNICODE ) ] );
    }

    /* ───────────────────────── تایمر/تیکِ فازها ───────────────────────── */

    /** زمان‌بندیِ یک تیکِ پس‌زمینه برای رسیدنِ ضرب‌الاجل (backstop برای وقتی ترافیکی نیست) */
    private static function schedule_tick( int $deadline ): void {
        if ( ! function_exists( 'wp_schedule_single_event' ) ) return;
        $when = max( time() + 1, $deadline + 1 );
        // آرگومانِ یکتا (خودِ deadline) تا قانونِ «عدم‌تکرارِ ۱۰دقیقه‌ایِ» وردپرس فازهای پشت‌سرهم را بلاک نکند
        wp_schedule_single_event( $when, 'grb_mafia_tick', [ (int) $deadline ] );
    }

    /** تنظیمِ ضرب‌الاجلِ فاز روی state + زمان‌بندیِ تیک */
    private static function arm_deadline( int $room_id, int $secs ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $dl = time() + $secs;
        $state['deadline'] = $dl;
        self::save_state( $room_id, $state );
        self::schedule_tick( $dl );
    }

    /** پاک‌کردنِ ضرب‌الاجلِ فعلی (تا تیک‌های بعدی دوباره فاز را جلو نبرند) */
    private static function clear_deadline( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        if ( isset( $state['deadline'] ) ) {
            $state['deadline'] = 0;
            self::save_state( $room_id, $state );
        }
    }

    /** اجراکننده‌ی تیک: همه‌ی اتاق‌هایی که ضرب‌الاجل‌شان گذشته را جلو می‌برد. */
    public static function tick_rooms(): void {
        global $wpdb;
        $now  = time();
        $rows = $wpdb->get_results(
            "SELECT id, status, state FROM " . self::rooms_tbl()
          . " WHERE status IN ('prenight','night','day','vote','defense','finalvote','postgame','matching')", ARRAY_A
        );
        foreach ( (array) $rows as $r ) {
            $st = json_decode( (string) $r['state'], true );
            $status = (string) $r['status'];

            // محدودیتِ خودکارِ ۲۰ دقیقه‌ای: بازیِ بیش‌ازحد طولانی پایان می‌یابد و مافیا برندهٔ پیش‌فرض است
            $started = is_array( $st ) ? (int) ( $st['started_at'] ?? 0 ) : 0;
            if ( $started > 0 && ( $now - $started ) >= 1200
                 && in_array( $status, [ 'prenight','night','day','vote','defense','finalvote' ], true ) ) {
                self::force_timeout_mafia( (int) $r['id'] );
                continue;
            }

            $dl = is_array( $st ) ? (int) ( $st['deadline'] ?? 0 ) : 0;
            if ( $dl > 0 && $dl <= $now ) {
                self::advance_phase( (int) $r['id'], $status );
            }
        }
    }

    /** پایانِ خودکارِ بازیِ بیش‌ازحد طولانی (بیش از ۲۰ دقیقه) با برندگیِ تیمِ مافیا */
    private static function force_timeout_mafia( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        if ( in_array( (string) $room['status'], [ 'postgame','ended','lobby','matching' ], true ) ) return;
        self::broadcast( $room_id,
            "⏰ بازی بیش از «۲۰ دقیقه» طول کشید و به‌صورتِ خودکار پایان یافت.\n"
          . "بر اساس قانون، تیمِ «مافیا» برندهٔ پیش‌فرض اعلام می‌شود." );
        self::end_game( $room_id, 'mafia' );
    }

    /** گذارِ فاز پس از رسیدنِ ضرب‌الاجل (ضدِ اجرای دوباره) */
    private static function advance_phase( int $room_id, string $expected ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== $expected ) return;
        $state = self::get_state( $room );
        $dl = (int) ( $state['deadline'] ?? 0 );
        if ( $dl === 0 || $dl > time() ) return; // یا قبلاً جلو رفته یا هنوز نرسیده

        // قفلِ سبک: ابتدا ضرب‌الاجل را صفر کن تا تیکِ هم‌زمان دوباره وارد نشود
        $state['deadline'] = 0;
        self::save_state( $room_id, $state );

        switch ( $expected ) {
            case 'prenight':  self::begin_night( $room_id );        break;
            case 'night':     self::resolve_night( $room_id );      break;
            case 'day':       self::do_open_vote( $room_id );       break;
            case 'vote':      self::tally_vote( $room_id );         break;
            case 'defense':   self::do_open_final_vote( $room_id ); break;
            case 'finalvote': self::tally_final_vote( $room_id );   break;
            case 'postgame':  self::finalize_game( $room_id );      break;
            case 'matching':  self::matching_deadline( $room_id );  break;
        }
    }

    /* ───────────────────────── کیبوردِ متنی (reply keyboard) ───────────────────────── */

    /**
     * ارسالِ پیام با دکمه‌های «شیشه‌ای + کیبوردِ متنی» هم‌زمان و ثبتِ نگاشتِ متن→اکشن.
     * $rows: آرایه‌ای از ردیف‌ها که هر ردیف آرایه‌ای از خروجیِ GRB_API::inline_button است.
     * این تضمین می‌کند اگر دکمه‌ی شیشه‌ای کار نکرد، لمسِ دکمه‌ی کیبورد همان اکشن را اجرا کند.
     */
    private static function send_keys( string $chat_id, string $text, array $rows ): void {
        $inline = GRB_API::inline_keypad( $rows );
        $chatkb = GRB_API::chat_keypad( $rows );
        $map    = [];
        foreach ( $rows as $row ) {
            foreach ( $row as $b ) {
                $lbl = (string) ( $b['button_text'] ?? '' );
                $id  = (string) ( $b['id'] ?? '' );
                if ( $lbl !== '' && $id !== '' ) $map[ $lbl ] = $id;
            }
        }
        GRB_API::send_message_custom( $chat_id, $text, $inline, $chatkb );
        GRB_API::remember_text_buttons( $chat_id, $map );
    }

    /** پاک‌سازیِ کیبوردِ متنی + نگاشتِ متن→اکشنِ همه‌ی اعضای اتاق (گذار شب→روز) */
    private static function broadcast_clear_kp( int $room_id, string $text, ?string $exclude = null ): void {
        foreach ( self::roster( $room_id ) as $p ) {
            if ( $exclude !== null && (string) $p['chat_id'] === (string) $exclude ) continue;
            GRB_API::forget_text_buttons( (string) $p['chat_id'] );
            GRB_API::send_message_remove_keypad( (string) $p['chat_id'], $text );
        }
    }

    /** جایگزینیِ کیبوردِ رأی‌گیری با دکمهٔ «خروج از بازی» برای همه‌ی زنده‌ها (پس از پایانِ رأی) */
    private static function replace_kp_with_leave( int $room_id ): void {
        foreach ( self::alive( $room_id ) as $p ) {
            self::send_keys( (string) $p['chat_id'],
                "🗳 رأی‌گیری پایان یافت؛ منتظرِ فازِ بعدی باش.",
                [ [ GRB_API::inline_button( 'mafia:leave', '🔴 خروج از بازی' ) ] ]
            );
        }
    }

    /* ───────────────────────── روتر اصلی ───────────────────────── */

    public static function maybe_handle( string $chat_id, string $text, string $button_id, array $msg, array $upd, $user, string $display_name ): bool {
        if ( ! self::is_enabled() ) return false;

        // تیکِ زمان‌بندی روی هر پیامِ مافیا (پشتیبانِ کرون؛ فازهای رسیده را جلو می‌برد)
        self::tick_rooms();

        $mid = isset( $upd['inline_message'] )
            ? (string) ( $upd['inline_message']['message_id'] ?? $msg['message_id'] ?? '' )
            : '';

        // دکمه‌های مافیا
        if ( $button_id === 'm:mafia' || $button_id === 'mafia:menu' ) { self::show_menu( $chat_id ); return true; }
        if ( strpos( $button_id, 'mafia:' ) === 0 ) {
            self::handle_button( $chat_id, substr( $button_id, 6 ), $display_name, $mid );
            return true;
        }

        $state = is_object( $user ) ? (string) ( $user->state ?? 'idle' ) : 'idle';
        $t     = trim( $text );

        // گرفتنِ نام
        if ( $state === 'mafia_name' ) {
            if ( $t === '🔙 بازگشت' || $t === 'بازگشت' || strpos( $t, '/start' ) === 0 ) {
                GRB_Database::set_state( $chat_id, 'idle' );
                self::show_menu( $chat_id );
                return true;
            }
            if ( $t !== '' ) {
                if ( mb_strlen( $t, 'UTF-8' ) < 2 ) {
                    GRB_API::send_message_custom( $chat_id, "اسم خیلی کوتاه است؛ یک اسمِ معتبر بفرست:" );
                    return true;
                }
                self::set_name( $chat_id, $t );
                $act = '';
                if ( is_object( $user ) ) {
                    $sd  = GRB_Database::get_state_data( $user );
                    $act = (string) ( $sd['act'] ?? '' );
                }
                GRB_Database::set_state( $chat_id, 'idle' );
                if ( $act !== '' ) self::run_action( $chat_id, $act );
                else               self::show_menu( $chat_id );
                return true;
            }
            return true;
        }

        // ورود با کد
        if ( $state === 'mafia_code' ) {
            if ( $t === '🔴 انصراف' || $t === 'انصراف' || strpos( $t, '/start' ) === 0 ) {
                GRB_Database::set_state( $chat_id, 'idle' );
                self::show_menu( $chat_id );
                return true;
            }
            if ( $t !== '' ) { self::join_by_code( $chat_id, $t, $display_name ); return true; }
            return true;
        }

        // داخلِ لابی یا بازی
        if ( $state === 'mafia_lobby' || $state === 'mafia_play' ) {
            $room_id = self::current_room_id( $chat_id );
            if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); return false; }

            // /start → خروج نرم
            if ( $t !== '' && strpos( $t, '/start' ) === 0 ) {
                self::leave( $chat_id, true );
                return false;
            }

            // کلیک روی دکمه‌های دیگرِ ربات → بی‌اثر + یادآوری
            if ( $button_id !== '' && strpos( $button_id, 'mafia:' ) !== 0 ) {
                GRB_API::send_message_custom( $chat_id,
                    "🎭 شما داخل بازیِ «مافیا» هستید و منوهای ربات موقتاً غیرفعال‌اند.\nبرای خروج «🔴 خروج از بازی» را بزنید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'mafia:leave', '🔴 خروج از بازی' ) ] ] )
                );
                return true;
            }

            // متنِ آزاد → چت (شب: فقط بینِ مافیا · روز: همگانی)
            if ( $t !== '' && $t[0] !== '/' ) {
                self::relay_chat( $room_id, $chat_id, $t );
                return true;
            }
            return true;
        }

        // برچسب‌های متنیِ منو
        if ( $t !== '' ) {
            if ( $t === '🎭 مافیا' || $t === 'مافیا' ) { self::show_menu( $chat_id ); return true; }
            if ( preg_match( '/^MF[-_]?[A-Z0-9]{4,8}$/i', $t ) ) { self::join_by_code( $chat_id, $t, $display_name ); return true; }
        }

        return false;
    }

    private static function handle_button( string $chat_id, string $action, string $display_name, string $mid = '' ): void {
        // اکشن‌های هدف‌دار: act / vote / fvote
        if ( strpos( $action, 'act:' ) === 0 )  { self::night_action( $chat_id, (int) substr( $action, 4 ) ); return; }
        if ( strpos( $action, 'vote:' ) === 0 ) { self::cast_vote( $chat_id, substr( $action, 5 ) ); return; }
        if ( strpos( $action, 'fvote:' ) === 0 ) { self::cast_final_vote( $chat_id, substr( $action, 6 ) ); return; }
        if ( strpos( $action, 'toggle:' ) === 0 ) { self::toggle_role( $chat_id, substr( $action, 7 ) ); return; }

        switch ( $action ) {
            case 'menu':      self::show_menu( $chat_id ); return;
            case 'create':    self::require_name_then( $chat_id, 'create' ); return;
            case 'join':      self::prompt_code( $chat_id ); return;
            case 'online':    self::require_name_then( $chat_id, 'online' ); return;
            case 'rules':     self::show_rules( $chat_id ); return;
            case 'cancel':    self::cancel_room( $chat_id ); return;
            case 'leave':    self::confirm_leave( $chat_id ); return;
            case 'leaveyes': self::leave( $chat_id ); return;
            case 'leaveno':  GRB_API::send_message_custom( $chat_id, "🎮 باشه، به بازی برگشتیم. ادامه بده!" ); return;
            case 'refresh':   self::refresh_panel( $chat_id ); return;
            case 'start':     self::start_game( $chat_id ); return;
        }
    }

    /* ───────────────────────── منو و قواعد ───────────────────────── */

    private static function show_menu( string $chat_id ): void {
        // اگر کاربر داخلِ اتاقِ پایان‌نیافته است، همان وضعیت را نشان بده
        $rid = self::current_room_id( $chat_id );
        if ( $rid > 0 ) {
            $room = self::get_room( $rid );
            if ( $room && $room['status'] === 'lobby' )    { self::show_lobby_to( $rid, $chat_id ); return; }
            if ( $room && $room['status'] === 'matching' ) { self::show_matching_to( $rid, $chat_id ); return; }
            if ( $room && $room['status'] !== 'ended' ) {
                GRB_API::send_message_custom( $chat_id,
                    "🎭 شما در یک بازیِ در جریان هستید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'mafia:leave', '🔴 خروج از بازی' ) ] ] )
                );
                return;
            }
        }
        $rows = [
            [ GRB_API::inline_button( 'mafia:online', '🌐 بازی آنلاین' ) ],
            [ GRB_API::inline_button( 'mafia:create', '👥 بازی با دوستان' ), GRB_API::inline_button( 'mafia:join', '🔢 ورود با کد' ) ],
            [ GRB_API::inline_button( 'mafia:rules',  '📖 قوانین' ), GRB_API::inline_button( 'game:menu', '🚪 خروج' ) ],
        ];
        GRB_API::send_message_custom( $chat_id,
            "«🎭 بازی مافیا»\n━━━━━━━━━━━━━━\n"
          . "یک بازیِ گروهیِ نقش‌محور:\n"
          . "🌙 شب، مافیا یکی را حذف می‌کند؛ ☀️ روز، شهر بحث و رأی‌گیری می‌کند.\n\n"
          . "👥 از «" . self::fa_num( self::MIN_PLAYERS ) . "» تا «" . self::fa_num( self::MAX_PLAYERS ) . "» نفر\n\n"
          . "🌐 «بازی آنلاین» — بدونِ دعوت؛ منتظر بمان تا هم‌بازی پیدا شود\n"
          . "➕ «ساخت بازی» — کد بساز و برای دوستانت بفرست\n"
          . "🔢 «ورود با کد» — به اتاقِ یک دوست بپیوند",
            GRB_API::inline_keypad( $rows )
        );
    }

    private static function show_rules( string $chat_id ): void {
        $txt =
            "«📖 قوانین مافیا»\n━━━━━━━━━━━━━━\n"
          . "🎭 بازیکن‌ها به دو تیم تقسیم می‌شوند:\n\n"
          . "😈 تیمِ مافیا\n"
          . "• 😈 مافیا — هر شب یک نفر را برای حذف انتخاب می‌کنند\n"
          . "• 🩸 دکتر مافیا (اختیاری) — هر شب یک هم‌تیمی را از تیرِ حرفه‌ای نجات می‌دهد\n\n"
          . "🧑‍⚖️ تیمِ شهر\n"
          . "• 🧑 شهروند — نقشِ ویژه ندارد\n"
          . "• 🧑‍⚕️ دکتر — هر شب یک نفر را نجات می‌دهد؛ بی‌نهایت بار، اما «خودش» را فقط یک‌بار\n"
          . "• 🕵️ کارآگاه — هویتِ یک نفر را استعلام می‌کند (فقط «۲ بار» در کلِ بازی)\n"
          . "• 🛡 نگهبان (اختیاری) — از یک نفر محافظت می‌کند (فقط «۲ بار» در کلِ بازی)\n"
          . "• 🎯 حرفه‌ای (اختیاری) — شلیک می‌کند؛ اگر هدف مافیا باشد مافیا می‌میرد، وگرنه خودش (فقط «۲ بار»)\n\n"
          . "⚖️ دادگاه\n"
          . "• در رأی‌گیریِ روز، فقط کسی به دادگاه می‌رود که «۲ رأی یا بیشتر» بیاورد.\n"
          . "• متهم مستقیم حذف نمی‌شود؛ ابتدا از خود دفاع می‌کند.\n"
          . "• سپس رأیِ نهایی (اعدام/بخشش) گرفته می‌شود؛ اگر اکثریت «اعدام» بدهند حذف می‌شود، وگرنه تبرئه می‌شود.\n\n"
          . "⏱ همه‌ی فازها با تایمر به‌صورتِ خودکار جلو می‌روند.\n\n"
          . "🏁 پایان: اگر همه‌ی مافیا حذف شوند «شهر» می‌برد؛ اگر شمارِ مافیا با شهر برابر شود «مافیا» می‌برد.";
        GRB_API::send_message_custom( $chat_id, $txt,
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'mafia:menu', '🔙 بازگشت' ) ] ] )
        );
    }

    private static function prompt_code( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'mafia_code' );
        GRB_API::send_message_custom( $chat_id,
            "🔢 کدِ اتاقی که از میزبان گرفتی را بفرست:\n(مثل MF7K2P9)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'mafia:menu', '🔙 بازگشت' ) ] ] )
        );
    }

    /* ───────────────────────── لابی ───────────────────────── */

    private static function default_settings(): array {
        return [ 'roles' => [
            'mafia_doctor' => false,
            'doctor'       => true,
            'detective'    => true,
            'guard'        => false,
            'sniper'       => false,
        ] ];
    }

    private static function create_room( string $chat_id ): void {
        global $wpdb;
        // اگر اتاقِ بازِ قبلی دارد، همان را نشان بده
        $rid = self::current_room_id( $chat_id );
        if ( $rid > 0 ) {
            $room = self::get_room( $rid );
            if ( $room && $room['status'] === 'lobby' ) { self::show_lobby_to( $rid, $chat_id ); return; }
        }

        $code = self::gen_code();
        $wpdb->insert( self::rooms_tbl(), [
            'code'       => $code,
            'host'       => $chat_id,
            'status'     => 'lobby',
            'day_no'     => 0,
            'settings'   => wp_json_encode( self::default_settings(), JSON_UNESCAPED_UNICODE ),
            'state'      => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ),
            'updated_at' => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%d','%s','%s','%s','%s' ] );
        $room_id = (int) $wpdb->insert_id;

        // میزبان به‌عنوان اولین بازیکن
        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id'    => $room_id,
            'chat_id'    => $chat_id,
            'name'       => $name !== '' ? $name : 'میزبان',
            'role'       => '',
            'alive'      => 1,
            'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s','%d','%s' ] );

        GRB_Database::set_state( $chat_id, 'mafia_lobby' );
        self::show_lobby_to( $room_id, $chat_id );
    }

    private static function join_by_code( string $chat_id, string $code, string $display_name ): void {
        $norm = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $code ) );
        if ( $norm === '' ) { GRB_API::send_message_custom( $chat_id, "کد نامعتبر است. دوباره امتحان کن." ); return; }
        self::require_name_then( $chat_id, 'join:' . $norm );
    }

    private static function do_join( string $chat_id, string $code ): void {
        global $wpdb;
        $room = self::get_room_by_code( $code );
        if ( ! $room ) {
            GRB_API::send_message_custom( $chat_id, "❌ اتاقی با این کد پیدا نشد. کد را بررسی کن.",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'mafia:join', '🔢 ورود با کد' ) ], [ GRB_API::inline_button( 'mafia:menu', '🔙 بازگشت' ) ] ] ) );
            return;
        }
        $room_id = (int) $room['id'];

        if ( $room['status'] !== 'lobby' ) {
            GRB_API::send_message_custom( $chat_id, "⛔ این بازی شروع شده و دیگر نمی‌توان وارد شد." );
            return;
        }
        // قبلاً عضو است؟
        if ( self::player_in( $room_id, $chat_id ) ) {
            GRB_Database::set_state( $chat_id, 'mafia_lobby' );
            self::show_lobby_to( $room_id, $chat_id );
            return;
        }
        // ظرفیت
        if ( count( self::roster( $room_id ) ) >= self::MAX_PLAYERS ) {
            GRB_API::send_message_custom( $chat_id, "🚫 ظرفیتِ این اتاق پر است (حداکثر «" . self::fa_num( self::MAX_PLAYERS ) . "» نفر)." );
            return;
        }

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id'    => $room_id,
            'chat_id'    => $chat_id,
            'name'       => $name !== '' ? $name : 'بازیکن',
            'role'       => '',
            'alive'      => 1,
            'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s','%d','%s' ] );

        GRB_Database::set_state( $chat_id, 'mafia_lobby' );

        // اعلام به همه + به‌روزرسانی پنل
        $jn = $name !== '' ? $name : 'بازیکن';
        self::broadcast( $room_id, "✅ «" . $jn . "» وارد بازی شد.", null, $chat_id );
        self::refresh_lobby_all( $room_id );
    }

    /* ───────────────────────── بازیِ آنلاین (صفِ خودکار) ───────────────────────── */

    /** صفِ آنلاینِ بازِ فعلی (در حالِ پر شدن) — اگر نباشد می‌سازد */
    private static function get_or_make_matching_room(): int {
        global $wpdb;
        $rid = (int) $wpdb->get_var(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE status='matching' ORDER BY id DESC LIMIT 1"
        );
        if ( $rid > 0 ) return $rid;

        $code = self::gen_code();
        $wpdb->insert( self::rooms_tbl(), [
            'code'       => $code,
            'host'       => '@online',
            'status'     => 'matching',
            'day_no'     => 0,
            'settings'   => wp_json_encode( self::default_settings(), JSON_UNESCAPED_UNICODE ),
            'state'      => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ),
            'updated_at' => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%d','%s','%s','%s','%s' ] );
        return (int) $wpdb->insert_id;
    }

    private static function join_online( string $chat_id ): void {
        global $wpdb;

        // اگر در اتاقِ پایان‌نیافته‌ای است
        $cur = self::current_room_id( $chat_id );
        if ( $cur > 0 ) {
            $room = self::get_room( $cur );
            if ( $room && $room['status'] === 'matching' ) { self::show_matching_to( $cur, $chat_id ); return; }
            if ( $room && $room['status'] === 'lobby' )    { self::show_lobby_to( $cur, $chat_id ); return; }
            if ( $room && $room['status'] !== 'ended' ) {
                GRB_API::send_message_custom( $chat_id, "🎭 شما همین حالا در یک بازیِ در جریان هستید." );
                return;
            }
        }

        $room_id = self::get_or_make_matching_room();

        // ظرفیت پر؟ (نباید پیش بیاید چون با رسیدن به سقف بازی شروع می‌شود)
        if ( count( self::roster( $room_id ) ) >= self::MAX_PLAYERS ) {
            $room_id = self::get_or_make_matching_room();
        }

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id'    => $room_id,
            'chat_id'    => $chat_id,
            'name'       => $name !== '' ? $name : 'بازیکن',
            'role'       => '',
            'alive'      => 1,
            'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s','%d','%s' ] );

        GRB_Database::set_state( $chat_id, 'mafia_lobby' );

        $jn = $name !== '' ? $name : 'بازیکن';
        self::broadcast( $room_id, "🌐 «" . $jn . "» به صفِ آنلاین پیوست.", null, $chat_id );

        $n = count( self::roster( $room_id ) );

        // رسیدن به سقف → شروعِ فوری
        if ( $n >= self::MAX_PLAYERS ) {
            self::start_online( $room_id );
            return;
        }

        // رسیدن به حدِنصاب → آغاز/ریستِ شمارشِ معکوسِ یک‌دقیقه‌ای با هر نفرِ جدید
        $room  = self::get_room( $room_id );
        $state = self::get_state( $room );
        if ( $n >= self::MIN_PLAYERS ) {
            $was_counting = ( (int) ( $state['deadline'] ?? 0 ) > time() );
            // هر بار که کسی اضافه می‌شود، یک دقیقه از نو شروع می‌شود
            self::arm_deadline( $room_id, self::T_MATCH );
            if ( $was_counting ) {
                self::broadcast( $room_id,
                    "🆕 «" . $jn . "» اضافه شد؛ شمارشِ معکوس از نو روی «" . self::fa_num( self::T_MATCH ) . " ثانیه» تنظیم شد.\n"
                  . "👥 اگر کسی دیگر هم برسد دوباره ریست می‌شود (حداکثر " . self::fa_num( self::MAX_PLAYERS ) . " نفر)."
                );
            } else {
                self::broadcast( $room_id,
                    "✅ به حدِنصاب رسیدیم! بازی تا «" . self::fa_num( self::T_MATCH ) . " ثانیه» دیگر به‌صورتِ خودکار شروع می‌شود.\n"
                  . "👥 تا آن زمان هرکس برسد اضافه می‌شود و شمارش از نو تنظیم می‌گردد (حداکثر " . self::fa_num( self::MAX_PLAYERS ) . " نفر)."
                );
            }
        }

        self::refresh_matching_all( $room_id );
    }

    private static function refresh_matching_all( int $room_id ): void {
        foreach ( self::roster( $room_id ) as $p ) {
            self::show_matching_to( $room_id, (string) $p['chat_id'] );
        }
    }

    private static function show_matching_to( int $room_id, string $chat_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'matching' ) { self::show_menu( $chat_id ); return; }
        $players = self::roster( $room_id );
        $n = count( $players );

        $list = '';
        $i = 1;
        foreach ( $players as $p ) {
            $nm = str_replace( array( '(', ')', '«', '»' ), '', (string) $p['name'] );
            $list .= self::fa_num( $i ) . ". " . $nm . "\n";
            $i++;
        }

        $txt = "«🌐 بازیِ آنلاینِ مافیا»\n━━━━━━━━━━━━━━\n"
             . "(👥 بازیکنانِ آماده " . self::fa_num( $n ) . "/" . self::fa_num( self::MAX_PLAYERS ) . ":\n"
             . rtrim( $list, "\n" ) . ")\n\n";

        if ( $n < self::MIN_PLAYERS ) {
            $need = self::MIN_PLAYERS - $n;
            $txt .= "⏳ منتظرِ " . self::fa_num( $need ) . " بازیکنِ دیگر تا رسیدن به حدِنصاب…";
        } else {
            $txt .= "✅ به حدِنصاب رسیده‌ایم؛ بازی به‌زودی به‌صورت خودکار شروع می‌شود.";
        }

        self::send_to( $chat_id, $txt );
    }

    /** ضرب‌الاجلِ صفِ آنلاین رسید */
    private static function matching_deadline( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'matching' ) return;
        $n = count( self::roster( $room_id ) );
        if ( $n >= self::MIN_PLAYERS ) {
            self::start_online( $room_id );
        } else {
            // افتاد زیرِ حدِنصاب — شمارش لغو، منتظرِ بازیکنِ جدید می‌مانیم
            self::clear_deadline( $room_id );
        }
    }

    /** تبدیلِ صفِ آنلاین به بازی و شروع */
    private static function start_online( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'matching' ) return;
        $players = self::roster( $room_id );
        if ( count( $players ) < self::MIN_PLAYERS ) { self::clear_deadline( $room_id ); return; }

        // اولین بازیکن به‌عنوان میزبانِ اسمی (کنترل‌های دستی اختیاری‌اند چون فازها تایمر دارند)
        $host = (string) $players[0]['chat_id'];
        self::update_room( $room_id, [ 'host' => $host, 'status' => 'lobby' ] );
        self::launch_game( $room_id );
    }

    /** پرسشِ تأیید پیش از خروج از بازی */
    private static function confirm_leave( string $chat_id ): void {
        GRB_API::send_message_custom( $chat_id,
            "«🔴 خروج از بازی»\n━━━━━━━━━━━━━━\n"
          . "آیا مطمئنی می‌خواهی بازی را ترک کنی؟",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'mafia:leaveyes', '✅ بله، خروج' ), GRB_API::inline_button( 'mafia:leaveno', '↩️ نه، ادامه' ) ],
            ] )
        );
    }

    private static function leave( string $chat_id, bool $silent = false ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room ) { GRB_Database::set_state( $chat_id, 'idle' ); return; }

        $me = self::player_in( $room_id, $chat_id );
        $myname = $me ? $me['name'] : 'بازیکن';

        // در لابی یا صفِ آنلاین: حذف کامل از بازیکن‌ها
        if ( $room['status'] === 'lobby' || $room['status'] === 'matching' ) {
            global $wpdb;
            $wpdb->delete( self::players_tbl(), [ 'room_id' => $room_id, 'chat_id' => $chat_id ] );
            GRB_Database::set_state( $chat_id, 'idle' );

            // صفِ آنلاین: میزبانِ واقعی ندارد
            if ( $room['status'] === 'matching' ) {
                $remaining = self::roster( $room_id );
                if ( ! $silent ) GRB_Games::open_hub( $chat_id );
                if ( empty( $remaining ) ) { self::destroy_room( $room_id, false ); return; }
                self::broadcast( $room_id, "👋 «" . $myname . "» از صف خارج شد." );
                // اگر زیرِ حدِنصاب افتاد، شمارشِ معکوس لغو شود
                if ( count( $remaining ) < self::MIN_PLAYERS ) self::clear_deadline( $room_id );
                self::refresh_matching_all( $room_id );
                return;
            }

            // اگر میزبان رفت → اتاق لغو
            if ( (string) $room['host'] === (string) $chat_id ) {
                self::broadcast( $room_id, "🚫 میزبان اتاق را ترک کرد؛ بازی لغو شد.", null, $chat_id );
                self::destroy_room( $room_id, true );
                if ( ! $silent ) self::show_menu( $chat_id );
                return;
            }
            if ( ! $silent ) GRB_Games::open_hub( $chat_id );
            self::broadcast( $room_id, "👋 «" . $myname . "» از اتاق خارج شد." );
            self::refresh_lobby_all( $room_id );
            return;
        }

        // در فازِ گپِ پس از بازی: فقط خروج از گپ (نه مرگ، چون بازی تمام شده)
        if ( $room['status'] === 'postgame' ) {
            global $wpdb;
            $wpdb->delete( self::players_tbl(), [ 'room_id' => $room_id, 'chat_id' => $chat_id ] );
            GRB_Database::set_state( $chat_id, 'idle' );
            GRB_API::forget_text_buttons( $chat_id );
            if ( ! $silent ) {
                GRB_API::send_message_custom( $chat_id, "🚪 از گپِ پایانِ بازی خارج شدی.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'mafia:menu', '🎭 بازیِ جدید' ) ], [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ] ] )
                );
            }
            $remaining = self::roster( $room_id );
            if ( empty( $remaining ) ) { self::clear_deadline( $room_id ); self::destroy_room( $room_id, false ); return; }
            self::broadcast( $room_id, "👋 «" . $myname . "» گپ را ترک کرد." );
            return;
        }

        // در میانه‌ی بازی: مرگِ بازیکن
        if ( $me && (int) $me['alive'] === 1 ) {
            self::kill_player( (int) $me['id'] );
            $role = self::role_label( (string) $me['role'] );
            self::broadcast( $room_id, "🚪 «" . $myname . "» بازی را ترک کرد و از دور خارج شد.\n🎭 نقشِ او: " . $role );
        }
        GRB_Database::set_state( $chat_id, 'idle' );
        if ( ! $silent ) GRB_Games::open_hub( $chat_id );

        // شاید با رفتنِ او بازی تمام شده باشد
        $w = self::check_win( $room_id );
        if ( $w ) { self::end_game( $room_id, $w ); return; }
        // اگر فازِ حساسی بود و او کنش‌گر بود، شاید بتوان فاز را بست
        if ( $room['status'] === 'night' )     self::maybe_resolve_night( $room_id );
        if ( $room['status'] === 'vote' )      self::maybe_tally( $room_id );
        if ( $room['status'] === 'finalvote' ) self::maybe_tally_final( $room_id );
        // اگر متهمِ دادگاه خارج شد، دادگاه را ببند و به شب برو
        if ( $room['status'] === 'defense' || $room['status'] === 'finalvote' ) {
            $state = self::get_state( self::get_room( $room_id ) );
            $accused = (int) ( $state['court']['accused'] ?? 0 );
            if ( $me && (int) $me['id'] === $accused ) {
                self::clear_deadline( $room_id );
                self::broadcast( $room_id, "ℹ️ متهم بازی را ترک کرد؛ دادگاه پایان یافت." );
                $w2 = self::check_win( $room_id );
                if ( $w2 ) { self::end_game( $room_id, $w2 ); return; }
                self::begin_night( $room_id );
            }
        }
    }

    private static function cancel_room( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room || (string) $room['host'] !== (string) $chat_id ) {
            GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند اتاق را لغو کند." );
            return;
        }
        self::broadcast( $room_id, "🚫 میزبان بازی را لغو کرد.", null, $chat_id );
        self::destroy_room( $room_id, true );
        GRB_API::send_message_custom( $chat_id, "اتاق لغو شد.", GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'mafia:menu', '🎭 مافیا' ) ] ] ) );
    }

    private static function destroy_room( int $room_id, bool $reset_states = false ): void {
        global $wpdb;
        if ( $reset_states ) {
            foreach ( self::roster( $room_id ) as $p ) {
                GRB_Database::set_state( (string) $p['chat_id'], 'idle' );
            }
        }
        $wpdb->delete( self::players_tbl(), [ 'room_id' => $room_id ] );
        $wpdb->delete( self::rooms_tbl(), [ 'id' => $room_id ] );
    }

    private static function toggle_role( string $chat_id, string $role ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'lobby' ) return;
        if ( (string) $room['host'] !== (string) $chat_id ) {
            GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند نقش‌ها را تنظیم کند." );
            return;
        }
        $valid = [ 'mafia_doctor', 'doctor', 'detective', 'guard', 'sniper' ];
        if ( ! in_array( $role, $valid, true ) ) return;
        $settings = self::get_settings( $room );
        $settings['roles'][ $role ] = empty( $settings['roles'][ $role ] );
        self::save_settings( $room_id, $settings );
        self::show_lobby_to( $room_id, $chat_id );
    }

    private static function refresh_panel( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        self::show_lobby_to( $room_id, $chat_id );
    }

    private static function refresh_lobby_all( int $room_id ): void {
        foreach ( self::roster( $room_id ) as $p ) {
            self::show_lobby_to( $room_id, (string) $p['chat_id'] );
        }
    }

    /** پنلِ لابی برای یک کاربرِ خاص (میزبان نسخه‌ی کامل، بقیه نسخه‌ی ساده) */
    private static function show_lobby_to( int $room_id, string $chat_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $players = self::roster( $room_id );
        $n       = count( $players );
        $is_host = ( (string) $room['host'] === (string) $chat_id );
        $settings = self::get_settings( $room );

        $list = '';
        $i = 1;
        foreach ( $players as $p ) {
            $tag = ( (string) $p['chat_id'] === (string) $room['host'] ) ? ' 👑' : '';
            $nm  = str_replace( array( '(', ')', '«', '»' ), '', (string) $p['name'] );
            $list .= self::fa_num( $i ) . ". " . $nm . $tag . "\n";
            $i++;
        }

        $txt =
            "«🎭 لابیِ مافیا»\n━━━━━━━━━━━━━━\n"
          . "🔢 کدِ اتاق: [" . $room['code'] . "]\n"
          . "(👥 بازیکن‌ها " . self::fa_num( $n ) . "/" . self::fa_num( self::MAX_PLAYERS ) . ":\n"
          . rtrim( $list, "\n" ) . ")\n";

        $r  = $settings['roles'];
        $on = function( $b ) { return $b ? '✅' : '❌'; };
        $txt .= "🧩 نقش‌های فعال:\n"
              . "😈 مافیا (خودکار) · 🧑 شهروند (خودکار)\n"
              . $on($r['doctor'])       . " 🧑‍⚕️ دکتر    "
              . $on($r['detective'])    . " 🕵️ کارآگاه\n"
              . $on($r['guard'])        . " 🛡 نگهبان   "
              . $on($r['sniper'])       . " 🎯 حرفه‌ای\n"
              . $on($r['mafia_doctor']) . " 🩸 دکتر مافیا\n";

        $rows = [];
        if ( $is_host ) {
            $txt .= "\nبرای روشن/خاموش‌کردنِ هر نقش روی آن بزن:";
            $rows[] = [
                GRB_API::inline_button( 'mafia:toggle:doctor',    $on($r['doctor'])    . ' دکتر' ),
                GRB_API::inline_button( 'mafia:toggle:detective', $on($r['detective']) . ' کارآگاه' ),
            ];
            $rows[] = [
                GRB_API::inline_button( 'mafia:toggle:guard',     $on($r['guard'])     . ' نگهبان' ),
                GRB_API::inline_button( 'mafia:toggle:sniper',    $on($r['sniper'])    . ' حرفه‌ای' ),
            ];
            $rows[] = [ GRB_API::inline_button( 'mafia:toggle:mafia_doctor', $on($r['mafia_doctor']) . ' دکتر مافیا' ) ];

            if ( $n >= self::MIN_PLAYERS ) {
                $rows[] = [ GRB_API::inline_button( 'mafia:start', '🚀 شروع بازی' ) ];
            } else {
                $need = self::MIN_PLAYERS - $n;
                $txt .= "\n\n⏳ برای شروع حداقل «" . self::fa_num( self::MIN_PLAYERS ) . "» نفر لازم است (" . self::fa_num( $need ) . " نفرِ دیگر).";
            }
            $rows[] = [ GRB_API::inline_button( 'mafia:cancel', '🚫 لغو اتاق' ) ];
        } else {
            $txt .= "\n⏳ منتظرِ شروعِ بازی توسطِ میزبان بمان…";
            $rows[] = [ GRB_API::inline_button( 'mafia:leave', '🚪 خروج' ) ];
        }

        GRB_API::send_message_custom( $chat_id, $txt, GRB_API::inline_keypad( $rows ) );
    }

    /* ───────────────────────── نقش‌ها ───────────────────────── */

    private static function role_label( string $role ): string {
        switch ( $role ) {
            case 'mafia':        return '😈 مافیا';
            case 'mafia_doctor': return '🩸 دکتر مافیا';
            case 'doctor':       return '🧑‍⚕️ دکتر';
            case 'detective':    return '🕵️ کارآگاه';
            case 'guard':        return '🛡 نگهبان';
            case 'sniper':       return '🎯 حرفه‌ای';
            case 'citizen':      return '🧑 شهروند ساده';
        }
        return '🧑 شهروند';
    }

    private static function role_team( string $role ): string {
        return ( $role === 'mafia' || $role === 'mafia_doctor' ) ? 'mafia' : 'town';
    }

    private static function mafia_count_for( int $n ): int {
        if ( $n <= 6 )  return 1;
        if ( $n <= 9 )  return 2;
        if ( $n <= 12 ) return 3;
        return 4;
    }

    private static function start_game( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'lobby' ) return;
        if ( (string) $room['host'] !== (string) $chat_id ) {
            GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند بازی را شروع کند." );
            return;
        }
        $players = self::roster( $room_id );
        $n = count( $players );
        if ( $n < self::MIN_PLAYERS ) {
            GRB_API::send_message_custom( $chat_id, "برای شروع حداقل «" . self::fa_num( self::MIN_PLAYERS ) . "» نفر لازم است." );
            return;
        }
        self::launch_game( $room_id );
    }

    /** هسته‌ی شروع بازی (مشترک بینِ بازیِ دوستانه و آنلاین) */
    private static function launch_game( int $room_id ): void {
        $players = self::roster( $room_id );

        self::assign_roles( $room_id );

        // اعلام شروع به همه
        $names = array_map( function( $p ) { return $p['name']; }, $players );
        $intro = "🎭 بازیِ مافیا شروع شد!\n\n👥 بازیکنان:\n" . implode( '، ', $names ) . "\n\n🧠 در حالِ تقسیمِ نقش‌ها…";
        self::broadcast( $room_id, $intro );

        self::send_roles( $room_id );

        // فازِ گفت‌وگوی پیش از شب
        self::begin_prenight( $room_id );
    }

    /** فازِ «پیش از شب»: یک دقیقه گفت‌وگوی همگانی، سپس شب آغاز می‌شود */
    private static function begin_prenight( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        self::update_room( $room_id, [ 'status' => 'prenight' ] );

        // ثبتِ زمانِ شروعِ بازی برای محدودیتِ خودکارِ ۲۰ دقیقه‌ای
        $state = self::get_state( self::get_room( $room_id ) );
        $state['started_at'] = time();
        self::save_state( $room_id, $state );

        self::broadcast( $room_id,
            "💬 گفت‌وگوی پیش از شب — «" . self::fa_num( self::T_PRENIGHT ) . " ثانیه»\n━━━━━━━━━━━━━━\n"
          . "همه می‌توانند آزادانه با هم چت کنند تا کمی آشنا شوید.\n"
          . "پس از پایانِ این زمان، شبِ اول به‌صورتِ خودکار آغاز می‌شود."
        );

        self::arm_deadline( $room_id, self::T_PRENIGHT );
    }

    private static function assign_roles( int $room_id ): void {
        global $wpdb;
        $room     = self::get_room( $room_id );
        $settings = self::get_settings( $room );
        $players  = self::roster( $room_id );
        $n        = count( $players );

        $mafia_plain = self::mafia_count_for( $n );

        // ساختِ استخرِ نقش‌ها
        $pool = [];
        // مافیا
        $mafia_team = $mafia_plain;
        if ( ! empty( $settings['roles']['mafia_doctor'] ) ) { $mafia_team++; }
        // اطمینان از اقلیت‌بودنِ مافیا: mafia_team*2 < n
        while ( $mafia_team * 2 >= $n && $mafia_plain > 1 ) {
            $mafia_plain--;
            $mafia_team = $mafia_plain + ( ! empty( $settings['roles']['mafia_doctor'] ) ? 1 : 0 );
        }
        for ( $i = 0; $i < $mafia_plain; $i++ ) $pool[] = 'mafia';
        if ( ! empty( $settings['roles']['mafia_doctor'] ) ) $pool[] = 'mafia_doctor';

        // نقش‌های ویژه‌ی شهر (هرکدام یکی)
        $town_specials = [];
        foreach ( [ 'doctor', 'detective', 'guard', 'sniper' ] as $sp ) {
            if ( ! empty( $settings['roles'][ $sp ] ) ) $town_specials[] = $sp;
        }
        $town_slots = $n - count( $pool );
        // اگر ویژه‌ها بیش از ظرفیتِ شهر بودند، اضافی‌ها حذف می‌شوند
        $town_specials = array_slice( $town_specials, 0, max( 0, $town_slots ) );
        foreach ( $town_specials as $sp ) $pool[] = $sp;

        // بقیه شهروند
        while ( count( $pool ) < $n ) $pool[] = 'citizen';
        $pool = array_slice( $pool, 0, $n );

        // بُر زدن
        shuffle( $pool );
        shuffle( $players );

        foreach ( $players as $idx => $p ) {
            $role = $pool[ $idx ] ?? 'citizen';
            $wpdb->update( self::players_tbl(), [ 'role' => $role, 'alive' => 1 ], [ 'id' => (int) $p['id'] ] );
        }

        // ریست وضعیت
        self::save_state( $room_id, [ 'log' => [] ] );
    }

    private static function send_roles( int $room_id ): void {
        $players = self::roster( $room_id );
        // فهرستِ هم‌تیمی‌های مافیا
        $mafia_names = [];
        foreach ( $players as $p ) {
            if ( self::role_team( (string) $p['role'] ) === 'mafia' ) $mafia_names[] = $p['name'];
        }

        foreach ( $players as $p ) {
            $role = (string) $p['role'];
            $txt  = "🎭 نقشِ شما: " . self::role_label( $role ) . "\n━━━━━━━━━━━━━━\n";
            switch ( $role ) {
                case 'mafia':
                    $txt .= "هر شب همراهِ مافیاها یک نفر را برای حذف انتخاب می‌کنید.\n";
                    break;
                case 'mafia_doctor':
                    $txt .= "شما در تیمِ مافیا هستید و هر شب می‌توانید یک هم‌تیمی را از تیرِ حرفه‌ای نجات دهید.\n";
                    break;
                case 'doctor':
                    $txt .= "هر شب می‌توانید یک نفر را برای نجات از مرگ انتخاب کنید (به هر تعداد بار)، اما «خودتان» را فقط یک‌بار در کلِ بازی می‌توانید نجات دهید.\n";
                    break;
                case 'detective':
                    $txt .= "می‌توانید هویتِ یک نفر را استعلام کنید (مافیا یا شهر). دقت کنید: این قابلیت فقط «۲ بار» در کلِ بازی قابلِ استفاده است.\n";
                    break;
                case 'guard':
                    $txt .= "می‌توانید از یک نفر محافظت کنید تا آن شب نمیرد. این قابلیت فقط «۲ بار» در کلِ بازی قابلِ استفاده است.\n";
                    break;
                case 'sniper':
                    $txt .= "یک شلیک دارید: اگر به مافیا بزنید او می‌میرد، اما اگر به یک شهروند بزنید خودتان می‌میرید! این قابلیت فقط «۲ بار» در کلِ بازی است؛ با احتیاط شلیک کنید.\n";
                    break;
                default:
                    $txt .= "شما نقشِ ویژه‌ای ندارید؛ با بحث و رأیِ درست به شهر کمک کنید.\n";
            }
            if ( self::role_team( $role ) === 'mafia' && count( $mafia_names ) > 0 ) {
                $txt .= "\n😈 هم‌تیمی‌های مافیا: " . implode( '، ', $mafia_names );
            }
            GRB_API::send_message_custom( (string) $p['chat_id'], $txt );
            GRB_Database::set_state( (string) $p['chat_id'], 'mafia_play' );
        }
    }

    /* ───────────────────────── فاز شب ───────────────────────── */

    private static function begin_night( int $room_id ): void {
        $room   = self::get_room( $room_id );
        if ( ! $room ) return;
        $day_no = (int) $room['day_no'] + 1;
        self::update_room( $room_id, [ 'status' => 'night', 'day_no' => $day_no ] );

        $state = self::get_state( self::get_room( $room_id ) );
        $state['night'] = [
            'mafia_votes' => [],
            'sniper'      => null,
            'mdoctor'     => null,
            'doctor'      => null,
            'detective'   => null,
            'guard'       => null,
            'acted'       => [],
        ];
        $state['deadline'] = time() + self::T_NIGHT;
        self::save_state( $room_id, $state );
        self::schedule_tick( $state['deadline'] );

        self::broadcast( $room_id,
            "🌙 شبِ «" . self::fa_num( $day_no ) . "» فرا رسید…\n😴 همه چشم‌ها بسته شود.\n"
          . "⏱ صاحبانِ نقش فقط «" . self::fa_num( self::T_NIGHT ) . " ثانیه» برای اقدام دارند؛ پس از آن خودکار روز می‌شود.\n"
          . "(مافیاها می‌توانند همین‌جا با هم چت کنند.)"
        );
        self::prompt_night_actions( $room_id );
    }

    /* ── محدودیتِ استفاده از قابلیت ── */

    /** نقش‌هایی که قابلیت‌شان محدود به ABILITY_LIMIT بار است (دکتر مستثناست) */
    private static function limited_roles(): array {
        return [ 'detective', 'guard', 'sniper' ];
    }

    /** شمارِ دفعاتی که این بازیکن قابلیتش را به‌کار برده */
    private static function ability_uses( array $state, string $chat_id ): int {
        return (int) ( $state['usage'][ $chat_id ] ?? 0 );
    }

    /** آیا قابلیتِ این نقش/بازیکن تمام شده؟ (دکتر هیچ‌وقت تمام نمی‌شود) */
    private static function role_exhausted( array $state, string $role, string $chat_id ): bool {
        if ( in_array( $role, self::limited_roles(), true ) ) {
            return self::ability_uses( $state, $chat_id ) >= self::ABILITY_LIMIT;
        }
        return false;
    }

    /** آیا دکتر سهمیه‌ی نجاتِ خودش را مصرف کرده؟ */
    private static function doc_self_used( array $state, string $chat_id ): bool {
        return (int) ( $state['doc_self'][ $chat_id ] ?? 0 ) >= self::DOCTOR_SELF_LIMIT;
    }

    private static function prompt_night_actions( int $room_id ): void {
        $alive = self::alive( $room_id );
        $room  = self::get_room( $room_id );
        $state = self::get_state( $room );

        // پاک‌کردنِ نگاشت‌های قدیمی تا چت/اقدامِ شب اشتباه تفسیر نشود
        foreach ( $alive as $p ) GRB_API::forget_text_buttons( (string) $p['chat_id'] );

        foreach ( $alive as $p ) {
            $role = (string) $p['role'];
            $cid  = (string) $p['chat_id'];

            // اگر قابلیتِ نقشِ محدود تمام شده باشد، دکمه‌ای نمی‌گیرد
            if ( self::role_exhausted( $state, $role, $cid ) ) {
                GRB_API::send_message_remove_keypad( $cid,
                    "🌙 شب است… سهمیه‌ی قابلیتِ تو («" . self::role_label( $role ) . "») تمام شده. منتظرِ روز بمان." );
                continue;
            }

            // یادآوریِ سهمیه‌ی باقی‌مانده برای نقش‌های محدود
            $left_note = '';
            if ( in_array( $role, self::limited_roles(), true ) ) {
                $left = self::ABILITY_LIMIT - self::ability_uses( $state, $cid );
                $left_note = "\n♻️ سهمیه‌ی باقی‌مانده: " . self::fa_num( $left ) . " بار";
            }

            switch ( $role ) {
                case 'mafia':
                    $rows = self::target_rows( $room_id, 'town_alive', $cid, false );
                    self::send_keys( $cid, "😈 مافیا، قربانیِ امشب را انتخاب کن:\n(۶۰ ثانیه فرصت داری)", $rows );
                    break;
                case 'mafia_doctor':
                    $rows = self::target_rows( $room_id, 'mafia_alive', '', true );
                    self::send_keys( $cid, "🩸 دکترِ مافیا، یک هم‌تیمی را برای محافظت انتخاب کن:", $rows );
                    break;
                case 'doctor':
                    $rows = self::target_rows( $room_id, 'any_alive', '', true );
                    $self_note = self::doc_self_used( $state, $cid )
                        ? "\n⚠️ سهمیه‌ی نجاتِ خودت تمام شده؛ این بار باید کسِ دیگری را انتخاب کنی."
                        : "\n(می‌توانی خودت را هم انتخاب کنی، اما فقط یک‌بار در کلِ بازی)";
                    self::send_keys( $cid, "🧑‍⚕️ دکتر، یک نفر را برای نجات انتخاب کن:" . $self_note, $rows );
                    break;
                case 'detective':
                    $rows = self::target_rows( $room_id, 'any_alive', $cid, false );
                    self::send_keys( $cid, "🕵️ کارآگاه، هویتِ چه کسی را استعلام می‌کنی؟" . $left_note, $rows );
                    break;
                case 'guard':
                    $rows = self::target_rows( $room_id, 'any_alive', '', true );
                    self::send_keys( $cid, "🛡 نگهبان، از چه کسی محافظت می‌کنی؟" . $left_note, $rows );
                    break;
                case 'sniper':
                    $rows = self::target_rows( $room_id, 'any_alive', $cid, true );
                    self::send_keys( $cid, "🎯 حرفه‌ای، به چه کسی شلیک می‌کنی؟ (با احتیاط!)" . $left_note, $rows );
                    break;
                default:
                    GRB_API::send_message_remove_keypad( $cid, "😴 شب است… تو نقشِ شبانه نداری. منتظرِ روز بمان." );
            }
        }
    }

    /** ردیف‌های دکمه برای هدف‌گیری در شب/رأی (خام؛ هم برای شیشه‌ای هم برای کیبورد) */
    private static function target_rows( int $room_id, string $scope, string $exclude_chat, bool $allow_none ): array {
        $alive = self::alive( $room_id );
        $rows  = [];
        foreach ( $alive as $p ) {
            if ( $exclude_chat !== '' && (string) $p['chat_id'] === (string) $exclude_chat ) continue;
            $team = self::role_team( (string) $p['role'] );
            if ( $scope === 'town_alive'  && $team !== 'town' )  continue;
            if ( $scope === 'mafia_alive' && $team !== 'mafia' ) continue;
            $rows[] = [ GRB_API::inline_button( 'mafia:act:' . (int) $p['id'], $p['name'] ) ];
        }
        if ( $allow_none ) {
            $rows[] = [ GRB_API::inline_button( 'mafia:act:0', '🚫 هیچ‌کس' ) ];
        }
        if ( empty( $rows ) ) {
            $rows[] = [ GRB_API::inline_button( 'mafia:act:0', '🚫 هدفی نیست' ) ];
        }
        return $rows;
    }

    private static function night_action( string $chat_id, int $target_pid ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'night' ) {
            GRB_API::send_message_custom( $chat_id, "الان فازِ شب نیست." );
            return;
        }
        $me = self::player_in( $room_id, $chat_id );
        if ( ! $me || (int) $me['alive'] !== 1 ) return;
        $role  = (string) $me['role'];
        $state = self::get_state( $room );
        if ( empty( $state['night'] ) ) return;

        // اعتبارِ هدف
        $tgt = null;
        if ( $target_pid > 0 ) {
            $tgt = self::player_by_id( $target_pid );
            if ( ! $tgt || (int) $tgt['room_id'] !== $room_id || (int) $tgt['alive'] !== 1 ) {
                GRB_API::send_message_custom( $chat_id, "این هدف معتبر نیست." );
                return;
            }
        }
        $tname = $tgt ? $tgt['name'] : 'هیچ‌کس';

        // ── کنترلِ محدودیتِ قابلیت (پیش از ثبت) ──
        // نقش‌های محدودِ شهر فقط ABILITY_LIMIT بار می‌توانند قابلیت‌شان را به‌کار ببرند
        if ( in_array( $role, self::limited_roles(), true ) && $target_pid > 0 ) {
            if ( self::role_exhausted( $state, $role, $chat_id ) ) {
                self::send_to( $chat_id, "⛔ سهمیه‌ی قابلیتِ تو تمام شده (حداکثر «" . self::fa_num( self::ABILITY_LIMIT ) . "» بار). امشب نمی‌توانی استفاده کنی." );
                return;
            }
        }
        // دکتر می‌تواند هرچندبار استفاده کند، اما خودش را فقط یک‌بار نجات می‌دهد
        $doc_self_now = false;
        if ( $role === 'doctor' && $tgt && (string) $tgt['chat_id'] === (string) $chat_id ) {
            if ( self::doc_self_used( $state, $chat_id ) ) {
                self::send_to( $chat_id, "⛔ تو فقط یک‌بار در کلِ بازی می‌توانی خودت را نجات دهی و این سهمیه را مصرف کرده‌ای. کسِ دیگری را انتخاب کن." );
                return;
            }
            $doc_self_now = true;
        }

        switch ( $role ) {
            case 'mafia':
                if ( ! $tgt ) { GRB_API::send_message_custom( $chat_id, "باید یک نفر را انتخاب کنی." ); return; }
                $state['night']['mafia_votes'][ $chat_id ] = $target_pid;
                self::send_to( $chat_id, "✅ رأیِ تو برای حذف ثبت شد: " . $tname );
                // اطلاع به سایر مافیاها
                self::broadcast_mafia( $room_id, "🗯 «" . $me['name'] . "» به حذفِ «" . $tname . "» رأی داد.", $chat_id );
                break;
            case 'mafia_doctor':
                $state['night']['mdoctor'] = $target_pid > 0 ? $target_pid : null;
                self::send_to( $chat_id, "✅ محافظت ثبت شد: " . $tname );
                break;
            case 'doctor':
                $state['night']['doctor'] = $target_pid > 0 ? $target_pid : null;
                if ( $doc_self_now ) {
                    $state['doc_self'][ $chat_id ] = self::DOCTOR_SELF_LIMIT;
                    self::send_to( $chat_id, "✅ نجاتِ خودت ثبت شد (این تنها باری بود که می‌توانستی خودت را نجات دهی)." );
                } else {
                    self::send_to( $chat_id, "✅ نجات ثبت شد: " . $tname );
                }
                break;
            case 'guard':
                $state['night']['guard'] = $target_pid > 0 ? $target_pid : null;
                self::send_to( $chat_id, "✅ محافظت ثبت شد: " . $tname );
                break;
            case 'sniper':
                $state['night']['sniper'] = $target_pid > 0 ? $target_pid : null;
                self::send_to( $chat_id, $tgt ? ( "✅ شلیک به: " . $tname ) : "✅ تصمیم گرفتی شلیک نکنی." );
                break;
            case 'detective':
                $state['night']['detective'] = $target_pid > 0 ? $target_pid : null;
                if ( $tgt ) {
                    $team = self::role_team( (string) $tgt['role'] );
                    $res  = ( $team === 'mafia' ) ? "😈 مافیا" : "🧑 شهروند (تیمِ شهر)";
                    self::send_to( $chat_id, "🔎 نتیجه‌ی استعلام:\n«" . $tname . "» → " . $res );
                } else {
                    self::send_to( $chat_id, "کسی را استعلام نکردی." );
                }
                break;
            default:
                return;
        }

        // ── ثبتِ مصرفِ قابلیت برای نقش‌های محدود (فقط وقتی هدفِ واقعی انتخاب شده) ──
        if ( in_array( $role, self::limited_roles(), true ) && $target_pid > 0 ) {
            $state['usage'][ $chat_id ] = self::ability_uses( $state, $chat_id ) + 1;
            $left = self::ABILITY_LIMIT - (int) $state['usage'][ $chat_id ];
            if ( $left > 0 ) {
                self::send_to( $chat_id, "♻️ سهمیه‌ی باقی‌مانده‌ی قابلیتت: " . self::fa_num( $left ) . " بار." );
            } else {
                self::send_to( $chat_id, "⛔ این آخرین استفاده‌ات بود؛ دیگر قابلیتت تمام شد." );
            }
        }

        $state['night']['acted'][ $chat_id ] = true;
        self::save_state( $room_id, $state );
        self::maybe_resolve_night( $room_id );
    }

    /** فهرستِ کنش‌گرانِ زنده که باید در شب اقدام کنند */
    private static function night_actors( int $room_id ): array {
        $room  = self::get_room( $room_id );
        $state = self::get_state( $room );
        $out = [];
        foreach ( self::alive( $room_id ) as $p ) {
            $role = (string) $p['role'];
            if ( ! in_array( $role, [ 'mafia','mafia_doctor','doctor','detective','guard','sniper' ], true ) ) continue;
            // نقشِ محدودی که سهمیه‌اش تمام شده، دیگر «کنش‌گرِ لازم» نیست
            if ( self::role_exhausted( $state, $role, (string) $p['chat_id'] ) ) continue;
            $out[] = (string) $p['chat_id'];
        }
        return $out;
    }

    private static function maybe_resolve_night( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'night' ) return;
        $state = self::get_state( $room );
        $acted = isset( $state['night']['acted'] ) ? array_keys( $state['night']['acted'] ) : [];
        $need  = self::night_actors( $room_id );
        $remaining = array_diff( $need, $acted );

        if ( empty( $remaining ) ) {
            self::resolve_night( $room_id );
        }
    }

    private static function host_force( string $chat_id, string $phase ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || (string) $room['host'] !== (string) $chat_id ) {
            GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند این فاز را تمام کند." );
            return;
        }
        if ( $phase === 'prenight' && $room['status'] === 'prenight' ) { self::clear_deadline( $room_id ); self::begin_night( $room_id ); return; }
        if ( $phase === 'night' && $room['status'] === 'night' ) { self::clear_deadline( $room_id ); self::resolve_night( $room_id ); return; }
        if ( $phase === 'vote'  && $room['status'] === 'vote' )  { self::clear_deadline( $room_id ); self::tally_vote( $room_id ); return; }
    }

    private static function resolve_night( int $room_id ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'night' ) return;
        $state = self::get_state( $room );
        $night = $state['night'] ?? [];

        $deaths = [];

        // ۱) قتلِ مافیا (اکثریتِ آرا)
        $mv = isset( $night['mafia_votes'] ) ? array_values( $night['mafia_votes'] ) : [];
        $mafia_target = self::majority_pick( $mv );

        $doc_save   = (int) ( $night['doctor']  ?? 0 );
        $guard_save = (int) ( $night['guard']   ?? 0 );
        $mdoc_save  = (int) ( $night['mdoctor'] ?? 0 );

        $protected = function( $pid ) use ( $doc_save, $guard_save ) {
            return ( $pid === $doc_save || $pid === $guard_save );
        };

        if ( $mafia_target > 0 && ! $protected( $mafia_target ) ) {
            $deaths[ $mafia_target ] = true;
        }

        // ۲) شلیکِ حرفه‌ای
        $sniper_target = (int) ( $night['sniper'] ?? 0 );
        if ( $sniper_target > 0 ) {
            $tgt = self::player_by_id( $sniper_target );
            if ( $tgt && (int) $tgt['alive'] === 1 ) {
                if ( self::role_team( (string) $tgt['role'] ) === 'mafia' ) {
                    // مافیا می‌میرد مگر دکترِ مافیا نجاتش دهد یا محافظت شود
                    if ( $sniper_target !== $mdoc_save && ! $protected( $sniper_target ) ) {
                        $deaths[ $sniper_target ] = true;
                    }
                } else {
                    // خطای حرفه‌ای: خودش می‌میرد (مگر محافظت شود)
                    $sniper_self = self::sniper_player_id( $room_id );
                    if ( $sniper_self > 0 && ! $protected( $sniper_self ) ) {
                        $deaths[ $sniper_self ] = true;
                    }
                }
            }
        }

        // اعمالِ مرگ‌ها
        $dead_names = [];
        foreach ( array_keys( $deaths ) as $pid ) {
            $pl = self::player_by_id( (int) $pid );
            if ( $pl && (int) $pl['alive'] === 1 ) {
                self::kill_player( (int) $pid );
                $dead_names[] = $pl['name'] . " (" . self::role_label( (string) $pl['role'] ) . ")";
            }
        }

        $day_no = (int) $room['day_no'];
        if ( empty( $dead_names ) ) {
            $night_line = "«🌤 دیشب کسی کشته نشد!»";
        } else {
            $night_line = "«💀 دیشب کشته شد:»\n• " . implode( "\n• ", $dead_names );
        }

        // بررسیِ پایان
        $w = self::check_win( $room_id );
        if ( $w ) {
            // اگر بازی همین شب تمام شد، نتیجهٔ شب را جداگانه اعلام کن
            self::broadcast( $room_id, "☀️ روزِ «" . self::fa_num( $day_no ) . "»\n━━━━━━━━━━━━━━\n" . $night_line );
            self::end_game( $room_id, $w );
            return;
        }

        // در غیر این صورت، نتیجهٔ شب درونِ پیامِ روز نمایش داده می‌شود
        self::begin_day( $room_id, $night_line );
    }

    private static function sniper_player_id( int $room_id ): int {
        foreach ( self::alive( $room_id ) as $p ) {
            if ( (string) $p['role'] === 'sniper' ) return (int) $p['id'];
        }
        return 0;
    }

    private static function majority_pick( array $vals ): int {
        $vals = array_filter( array_map( 'intval', $vals ), function( $v ) { return $v > 0; } );
        if ( empty( $vals ) ) return 0;
        $counts = array_count_values( $vals );
        arsort( $counts );
        $top = array_keys( $counts, max( $counts ) );
        return (int) $top[ array_rand( $top ) ];
    }

    private static function kill_player( int $pid ): void {
        global $wpdb;
        $wpdb->update( self::players_tbl(), [ 'alive' => 0 ], [ 'id' => $pid ] );
    }

    /* ───────────────────────── فاز روز و رأی‌گیری ───────────────────────── */

    private static function begin_day( int $room_id, string $night_line = '' ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        self::update_room( $room_id, [ 'status' => 'day' ] );
        $state = self::get_state( $room );
        unset( $state['night'] );
        $state['vote'] = [];
        $state['deadline'] = time() + self::T_DAY;
        self::save_state( $room_id, $state );
        self::schedule_tick( $state['deadline'] );

        $day_no = (int) $room['day_no'];
        $mins   = intdiv( self::T_DAY, 60 );

        $txt = "☀️ روزِ «" . self::fa_num( $day_no ) . "» فرا رسید...\n"
             . "شهر از خواب بیدار شد.\n\n"
             . "(🗣 اکنون زمان گفتگو، تحلیل و پیدا کردن افراد مشکوک است. هر بازیکن می‌تواند نظر خود را بیان کند و دیگران را به چالش بکشد.)\n\n"
             . "⏳«" . self::fa_num( $mins ) . "» دقیقه زمان دارید پس از پایان زمان روز، رأی‌گیری برای حذف یکی از بازیکنان آغاز می‌شود.";
        if ( $night_line !== '' ) {
            $txt .= "\n━━━━━━━━━━━━━━\n" . $night_line;
        }

        // پاک‌سازیِ کیبوردِ شب + اعلامِ روز
        self::broadcast_clear_kp( $room_id, $txt );
    }

    /** نسخه‌ی میزبان: شروعِ دستیِ رأی‌گیری */
    private static function open_vote( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || (string) $room['host'] !== (string) $chat_id ) {
            GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند رأی‌گیری را شروع کند." );
            return;
        }
        if ( $room['status'] !== 'day' ) return;
        self::clear_deadline( $room_id );
        self::do_open_vote( $room_id );
    }

    /** شروعِ رأی‌گیری (مشترک بینِ دستی و تایمر) */
    private static function do_open_vote( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'day' ) return;

        self::update_room( $room_id, [ 'status' => 'vote' ] );
        $state = self::get_state( self::get_room( $room_id ) );
        $state['vote'] = [];
        $state['deadline'] = time() + self::T_VOTE;
        self::save_state( $room_id, $state );
        self::schedule_tick( $state['deadline'] );

        self::broadcast( $room_id,
            "🗳 رأی‌گیری شروع شد! — «" . self::fa_num( self::T_VOTE ) . " ثانیه» فرصت دارید.\n"
          . "هر بازیکنِ زنده یک نفر را برای حذف انتخاب کند."
        );

        foreach ( self::alive( $room_id ) as $p ) {
            $rows = [];
            foreach ( self::alive( $room_id ) as $t ) {
                if ( (string) $t['chat_id'] === (string) $p['chat_id'] ) continue;
                $rows[] = [ GRB_API::inline_button( 'mafia:vote:' . (int) $t['id'], $t['name'] ) ];
            }
            $rows[] = [ GRB_API::inline_button( 'mafia:vote:abstain', '🤚 رأیِ ممتنع' ) ];
            self::send_keys( (string) $p['chat_id'], "🗳 به چه کسی رأی می‌دهی؟", $rows );
        }
    }

    private static function cast_vote( string $chat_id, string $target ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'vote' ) {
            GRB_API::send_message_custom( $chat_id, "🗳 رأی‌گیری پایان یافته است.",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'mafia:leave', '🔴 خروج از بازی' ) ] ] ) );
            return;
        }
        $me = self::player_in( $room_id, $chat_id );
        if ( ! $me || (int) $me['alive'] !== 1 ) return;

        $state = self::get_state( $room );
        if ( $target === 'abstain' ) {
            $state['vote'][ $chat_id ] = 'abstain';
            self::send_to( $chat_id, "🤚 رأیِ ممتنعِ تو ثبت شد." );
        } else {
            $pid = (int) $target;
            $tgt = self::player_by_id( $pid );
            if ( ! $tgt || (int) $tgt['room_id'] !== $room_id || (int) $tgt['alive'] !== 1 ) {
                GRB_API::send_message_custom( $chat_id, "این هدف معتبر نیست." );
                return;
            }
            $state['vote'][ $chat_id ] = $pid;
            self::send_to( $chat_id, "✅ رأیِ تو ثبت شد: " . $tgt['name'] );
            self::broadcast( $room_id, "🗳 «" . $me['name'] . "» رأی داد.", null, $chat_id );
        }
        self::save_state( $room_id, $state );
        self::maybe_tally( $room_id );
    }

    private static function maybe_tally( int $room_id ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'vote' ) return;
        $state = self::get_state( $room );
        $voted = isset( $state['vote'] ) ? array_keys( $state['vote'] ) : [];
        $alive_ids = array_map( function( $p ) { return (string) $p['chat_id']; }, self::alive( $room_id ) );
        if ( empty( array_diff( $alive_ids, $voted ) ) ) {
            self::tally_vote( $room_id );
        }
    }

    private static function tally_vote( int $room_id ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'vote' ) return;
        $state = self::get_state( $room );
        $votes = $state['vote'] ?? [];

        $tally = [];
        foreach ( $votes as $voter => $pid ) {
            if ( $pid === 'abstain' ) continue;
            $pid = (int) $pid;
            if ( $pid <= 0 ) continue;
            $tally[ $pid ] = ( $tally[ $pid ] ?? 0 ) + 1;
        }

        // گزارشِ آرا
        $report = "🗳 نتیجه‌ی رأی‌گیری:\n";
        if ( empty( $tally ) ) {
            $report .= "هیچ رأیِ مؤثری ثبت نشد.";
        } else {
            arsort( $tally );
            foreach ( $tally as $pid => $cnt ) {
                $pl = self::player_by_id( (int) $pid );
                if ( $pl ) $report .= "• " . $pl['name'] . ": " . self::fa_num( $cnt ) . " رأی\n";
            }
        }

        // ── تعیینِ متهم برای دادگاه ──
        // فقط کسی به دادگاه می‌رود که «۲ رأی یا بیشتر» آورده باشد و تنها نفرِ صدرنشین باشد
        $accused = 0;
        if ( ! empty( $tally ) ) {
            $max = max( $tally );
            $top = array_keys( $tally, $max );
            if ( $max < 2 ) {
                $report .= "\nℹ️ هیچ‌کس به حدِنصابِ «۲ رأی» نرسید؛ کسی به دادگاه نرفت و شب آغاز می‌شود.";
            } elseif ( count( $top ) === 1 ) {
                $accused = (int) $top[0];
            } else {
                $report .= "\n⚖️ رأی‌ها بینِ چند نفر مساوی شد؛ کسی به دادگاه نرفت.";
            }
        } else {
            $report .= "\nℹ️ رأیی ثبت نشد؛ کسی به دادگاه نرفت.";
        }

        self::broadcast( $room_id, $report );

        // پس از پایانِ رأی‌گیری، کیبوردِ نام‌ها را با دکمهٔ «خروج از بازی» جایگزین کن
        self::replace_kp_with_leave( $room_id );

        // اگر متهمی هست → دادگاه؛ وگرنه شبِ بعد
        if ( $accused > 0 ) {
            self::begin_defense( $room_id, $accused );
            return;
        }

        // بررسیِ پایان (هرچند بدونِ حذف چیزی تغییر نکرده)
        $w = self::check_win( $room_id );
        if ( $w ) { self::end_game( $room_id, $w ); return; }

        // شبِ بعد
        self::begin_night( $room_id );
    }

    /* ───────────────────────── دادگاه (دفاع + رأیِ نهایی) ───────────────────────── */

    /** آغازِ فازِ دفاع: متهم فرصت می‌یابد از خود دفاع کند */
    private static function begin_defense( int $room_id, int $accused_pid ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $pl = self::player_by_id( $accused_pid );
        if ( ! $pl || (int) $pl['alive'] !== 1 ) { self::begin_night( $room_id ); return; }

        self::update_room( $room_id, [ 'status' => 'defense' ] );
        $state = self::get_state( self::get_room( $room_id ) );
        $state['court']    = [ 'accused' => $accused_pid ];
        $state['finalvote'] = [];
        $state['deadline'] = time() + self::T_DEFENSE;
        self::save_state( $room_id, $state );
        self::schedule_tick( $state['deadline'] );

        // پاک‌سازیِ کیبوردِ رأی‌گیری و اعلامِ دادگاه
        $accused_cid = (string) $pl['chat_id'];

        // پیام برای بقیه: متهم باید از خودش دفاع کند
        self::broadcast_clear_kp( $room_id,
            "⚖️ دادگاهِ شهر\n━━━━━━━━━━━━━━\n"
          . "🔔 «" . $pl['name'] . "» بیشترین رأی را آورد و به دادگاه احضار شد.\n\n"
          . "🗣 اکنون «" . $pl['name'] . "» باید از خودش دفاع کند. «" . self::fa_num( self::T_DEFENSE ) . " ثانیه» به او فرصت داده شده؛ به دفاعش گوش دهید و سپس درباره‌اش رأی می‌دهید.\n\n"
          . "⏱ پس از پایانِ دفاع، رأی‌گیریِ نهایی (اعدام یا بخشش) به‌صورتِ خودکار آغاز می‌شود.",
            $accused_cid
        );

        // پیامِ متفاوت برای خودِ متهم
        GRB_API::forget_text_buttons( $accused_cid );
        GRB_API::send_message_remove_keypad( $accused_cid,
            "⚖️ دادگاهِ شهر — تو احضار شدی!\n━━━━━━━━━━━━━━\n"
          . "🔔 «" . $pl['name'] . "» جان، تو بیشترین رأی را آوردی و به دادگاه احضار شدی.\n\n"
          . "🗣 حالا باید از خودت دفاع کنی! «" . self::fa_num( self::T_DEFENSE ) . " ثانیه» فرصت داری؛ همین‌جا بنویس تا همه دفاعت را بخوانند و قانع شوند.\n\n"
          . "⏱ پس از پایانِ دفاع، رأی‌گیریِ نهایی درباره‌ی سرنوشتِ تو (اعدام یا بخشش) آغاز می‌شود."
        );
    }

    /** آغازِ رأی‌گیریِ نهاییِ دادگاه: اعدام یا بخشش */
    private static function do_open_final_vote( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'defense' ) return;
        $state = self::get_state( $room );
        $accused = (int) ( $state['court']['accused'] ?? 0 );
        $pl = $accused > 0 ? self::player_by_id( $accused ) : null;
        if ( ! $pl || (int) $pl['alive'] !== 1 ) {
            // متهم دیگر زنده نیست → بدونِ رأیِ نهایی به شب می‌رویم
            self::begin_night( $room_id );
            return;
        }

        self::update_room( $room_id, [ 'status' => 'finalvote' ] );
        $state['finalvote'] = [];
        $state['deadline']  = time() + self::T_FINAL;
        self::save_state( $room_id, $state );
        self::schedule_tick( $state['deadline'] );

        self::broadcast( $room_id,
            "🗳 رأی‌گیریِ نهاییِ دادگاه — «" . self::fa_num( self::T_FINAL ) . " ثانیه»\n━━━━━━━━━━━━━━\n"
          . "آیا «" . $pl['name'] . "» اعدام شود یا بخشیده شود؟\n"
          . "اگر اکثریت رأی به «اعدام» بدهند حذف می‌شود؛ در غیر این صورت تبرئه می‌شود و به بازی برمی‌گردد."
        );

        // همه‌ی زنده‌ها جز خودِ متهم رأی می‌دهند
        foreach ( self::alive( $room_id ) as $p ) {
            if ( (int) $p['id'] === $accused ) {
                self::send_to( (string) $p['chat_id'], "⚖️ تو متهمِ این دادگاهی؛ در رأی‌گیریِ نهایی شرکت نمی‌کنی. منتظرِ نتیجه بمان." );
                continue;
            }
            $rows = [
                [ GRB_API::inline_button( 'mafia:fvote:out',  '☠️ اعدام' ) ],
                [ GRB_API::inline_button( 'mafia:fvote:stay', '🕊 بخشش' ) ],
            ];
            self::send_keys( (string) $p['chat_id'], "🗳 رأیِ نهایی درباره‌ی «" . $pl['name'] . "»:", $rows );
        }
    }

    private static function cast_final_vote( string $chat_id, string $choice ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'finalvote' ) { GRB_API::send_message_custom( $chat_id, "الان فازِ رأی‌گیریِ نهایی نیست." ); return; }
        $me = self::player_in( $room_id, $chat_id );
        if ( ! $me || (int) $me['alive'] !== 1 ) return;

        $state   = self::get_state( $room );
        $accused = (int) ( $state['court']['accused'] ?? 0 );
        if ( (int) $me['id'] === $accused ) {
            GRB_API::send_message_custom( $chat_id, "تو متهمی و نمی‌توانی به سرنوشتِ خودت رأی دهی." );
            return;
        }

        $val = ( $choice === 'out' ) ? 'out' : 'stay';
        $state['finalvote'][ $chat_id ] = $val;
        self::save_state( $room_id, $state );
        self::send_to( $chat_id, $val === 'out' ? "☠️ رأیِ تو ثبت شد: اعدام" : "🕊 رأیِ تو ثبت شد: بخشش" );
        self::broadcast( $room_id, "🗳 «" . $me['name'] . "» رأیِ خود را داد.", null, $chat_id );

        self::maybe_tally_final( $room_id );
    }

    private static function maybe_tally_final( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'finalvote' ) return;
        $state   = self::get_state( $room );
        $accused = (int) ( $state['court']['accused'] ?? 0 );
        $voted   = isset( $state['finalvote'] ) ? array_keys( $state['finalvote'] ) : [];
        // واجدانِ شرایطِ رأی = همه‌ی زنده‌ها جز متهم
        $eligible = [];
        foreach ( self::alive( $room_id ) as $p ) {
            if ( (int) $p['id'] === $accused ) continue;
            $eligible[] = (string) $p['chat_id'];
        }
        if ( empty( array_diff( $eligible, $voted ) ) ) {
            self::tally_final_vote( $room_id );
        }
    }

    private static function tally_final_vote( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'finalvote' ) return;
        $state   = self::get_state( $room );
        $accused = (int) ( $state['court']['accused'] ?? 0 );
        $pl = $accused > 0 ? self::player_by_id( $accused ) : null;

        $votes = $state['finalvote'] ?? [];
        $out = 0; $stay = 0;
        foreach ( $votes as $v ) { if ( $v === 'out' ) $out++; else $stay++; }

        // پاک‌سازیِ دادهٔ دادگاه
        unset( $state['court'], $state['finalvote'] );
        self::save_state( $room_id, $state );

        $report = "⚖️ نتیجه‌ی دادگاه:\n☠️ اعدام: " . self::fa_num( $out ) . " رأی\n🕊 بخشش: " . self::fa_num( $stay ) . " رأی\n";

        if ( $pl && (int) $pl['alive'] === 1 && $out > $stay ) {
            self::kill_player( $accused );
            $report .= "\n❌ «" . $pl['name'] . "» با رأیِ دادگاه اعدام شد.\n🎭 نقشِ او: " . self::role_label( (string) $pl['role'] );
        } else {
            $name = $pl ? $pl['name'] : 'متهم';
            $report .= "\n🕊 «" . $name . "» تبرئه شد و به بازی بازگشت. دفاعش کارساز بود!";
        }

        self::broadcast( $room_id, $report );

        // بررسیِ پایان
        $w = self::check_win( $room_id );
        if ( $w ) { self::end_game( $room_id, $w ); return; }

        // شبِ بعد
        self::begin_night( $room_id );
    }

    /* ───────────────────────── پایان بازی ───────────────────────── */

    private static function check_win( int $room_id ): ?string {
        $alive = self::alive( $room_id );
        $mafia = 0; $town = 0;
        foreach ( $alive as $p ) {
            if ( self::role_team( (string) $p['role'] ) === 'mafia' ) $mafia++; else $town++;
        }
        if ( $mafia === 0 ) return 'town';
        if ( $mafia >= $town ) return 'mafia';
        return null;
    }

    private static function end_game( int $room_id, string $winner ): void {
        $room = self::get_room( $room_id );
        if ( $room && $room['status'] === 'postgame' ) return; // قبلاً پایان یافته
        $players = self::roster( $room_id );

        // تفکیکِ بازیکنان به دو تیم (مافیا / شهر) با نمایشِ حذف‌شده‌ها به‌شکلِ /نام/
        $mafia_lines = [];
        $town_lines  = [];
        foreach ( $players as $p ) {
            $role  = (string) $p['role'];
            $team  = self::role_team( $role );
            $dead  = ( (int) $p['alive'] !== 1 );
            $pname = $dead ? ( '/' . $p['name'] . '/' ) : $p['name'];
            $row   = "• " . $pname . " — " . self::role_label( $role );
            if ( $team === 'mafia' ) $mafia_lines[] = $row;
            else                     $town_lines[]  = $row;
        }

        $team_name = ( $winner === 'mafia' ) ? 'مافیا' : 'شهر';

        // آمارِ بازی از روی دادهٔ موجود
        $days     = max( 0, (int) ( $room['day_no'] ?? 0 ) );
        $nights   = $days;
        $duration = self::fa_duration( self::elapsed_secs( (string) ( $room['created_at'] ?? '' ) ) );

        // بدنهٔ مشترکِ نتیجه (برای همه یکسان است) — با Bold «...» و Quote (...)
        $result = "🎉 تیمِ «" . $team_name . "» پیروز شد!\n"
                . "━━━━━━━━━━━━━━\n"
                . "📊 «نتیجهٔ نهایی»:\n\n"
                . "😈 «تیمِ مافیا»:\n" . ( $mafia_lines ? implode( "\n", $mafia_lines ) : '—' ) . "\n\n"
                . "🏙 «تیمِ شهر»:\n"  . ( $town_lines  ? implode( "\n", $town_lines )  : '—' ) . "\n"
                . "━━━━━━━━━━━━━━\n"
                . "🎯 «آمارِ بازی»:\n"
                . "• تعدادِ روزها: " . self::fa_num( $days ) . "\n"
                . "• تعدادِ شب‌ها: " . self::fa_num( $nights ) . "\n"
                . "• مدتِ زمانِ بازی: " . $duration . "\n"
                . "━━━━━━━━━━━━━━\n"
                . "💬 تا «" . self::fa_num( intdiv( self::T_POSTCHAT, 60 ) ) . " دقیقه» می‌توانید همین‌جا با هم گپ بزنید.\n"
                . "هرچه بنویسید برای همه فرستاده می‌شود. اگر نمی‌خواهی گپ بزنی «🚪 خروج» را بزن.";
        $txt = $result;

        // ورود به فازِ گپِ پس از بازی
        self::update_room( $room_id, [ 'status' => 'postgame' ] );
        $state = self::get_state( self::get_room( $room_id ) );
        $state['deadline'] = time() + self::T_POSTCHAT;
        // پاک‌سازیِ دادهٔ فازهای قبلی
        unset( $state['night'], $state['vote'], $state['court'], $state['finalvote'] );
        self::save_state( $room_id, $state );
        self::schedule_tick( $state['deadline'] );

        foreach ( $players as $p ) {
            $cid = (string) $p['chat_id'];
            $won = ( self::role_team( (string) $p['role'] ) === $winner );
            $personal = $won
                ? "🏆 «پایانِ بازیِ مافیا»\n\n(🎉 تبریک! تیمِ تو پیروز شد — آفرین به بازیِ هوشمندانه‌ات)\n━━━━━━━━━━━━━━\n"
                : "💀 «پایانِ بازیِ مافیا»\n\n(💔 این دور را باختی؛ دفعهٔ بعد جبران می‌کنی)\n━━━━━━━━━━━━━━\n";
            GRB_API::forget_text_buttons( $cid );
            GRB_API::send_message_custom( $cid, $personal . $txt . "\n\n🎮 پس از پایانِ گپ می‌توانی بازیِ جدید بزنی.",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'mafia:leave', '🚪 خروج' ) ] ] )
            );
            // در فازِ گپ همچنان «داخلِ بازی» محسوب می‌شوند تا پیام‌ها relay شوند
            GRB_Database::set_state( $cid, 'mafia_play' );
        }
    }

    /** بستنِ نهاییِ اتاق پس از پایانِ گپِ پس از بازی */
    private static function finalize_game( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'postgame' ) return;

        foreach ( self::roster( $room_id ) as $p ) {
            $cid = (string) $p['chat_id'];
            GRB_API::forget_text_buttons( $cid );
            GRB_API::send_message_custom( $cid, "🔚 گپِ پایانِ بازی بسته شد. ممنون که بازی کردی!",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'mafia:menu', '🎭 بازیِ جدید' ) ], [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ] ] )
            );
            GRB_Database::set_state( $cid, 'idle' );
        }
        self::update_room( $room_id, [ 'status' => 'ended' ] );
    }

    /* ───────────────────────── چت/Relay ───────────────────────── */

    /** متنِ آزادِ بازیکن: شب فقط بینِ مافیا، روز همگانی */
    private static function relay_chat( int $room_id, string $chat_id, string $text ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $me = self::player_in( $room_id, $chat_id );
        if ( ! $me ) return;

        // در لابی یا صفِ آنلاین: راهنمایی
        if ( $room['status'] === 'lobby' || $room['status'] === 'matching' ) {
            self::send_to( $chat_id, "⏳ هنوز بازی شروع نشده؛ منتظرِ شروع بمان." );
            return;
        }

        // گپِ پس از پایانِ بازی: همه (زنده و حذف‌شده) می‌توانند چت کنند
        if ( $room['status'] === 'postgame' ) {
            $text = mb_substr( $text, 0, 500, 'UTF-8' );
            self::broadcast( $room_id, "💬 " . $me['name'] . ": " . $text, null, $chat_id );
            return;
        }

        // بازیکنِ حذف‌شده: تماشاگر
        if ( (int) $me['alive'] !== 1 ) {
            self::send_to( $chat_id, "👻 تو از بازی حذف شده‌ای و فقط تماشاگری." );
            return;
        }

        $text = mb_substr( $text, 0, 500, 'UTF-8' );

        // گفت‌وگوی پیش از شب: همگانی
        if ( $room['status'] === 'prenight' ) {
            self::broadcast( $room_id, "💬 " . $me['name'] . ": " . $text, null, $chat_id );
            return;
        }

        if ( $room['status'] === 'night' ) {
            // فقط مافیا می‌تواند شبانه چت کند (بینِ خودشان)
            if ( self::role_team( (string) $me['role'] ) === 'mafia' ) {
                self::broadcast_mafia( $room_id, "🌙😈 " . $me['name'] . ": " . $text, $chat_id );
            } else {
                self::send_to( $chat_id, "🤫 شب است؛ پیامِ تو فرستاده نشد. منتظرِ روز بمان." );
            }
            return;
        }

        // روز، رأی‌گیری، دادگاه و رأیِ نهایی: همگانی
        if ( in_array( $room['status'], [ 'day', 'vote', 'defense', 'finalvote' ], true ) ) {
            self::broadcast( $room_id, "💬 " . $me['name'] . ": " . $text, null, $chat_id );
            return;
        }
    }

    private static function broadcast_mafia( int $room_id, string $text, string $exclude = '' ): void {
        foreach ( self::alive( $room_id ) as $p ) {
            if ( self::role_team( (string) $p['role'] ) !== 'mafia' ) continue;
            if ( $exclude !== '' && (string) $p['chat_id'] === (string) $exclude ) continue;
            self::send_to( (string) $p['chat_id'], $text );
        }
    }

    /* ───────────────────────── ابزارها ───────────────────────── */

    private static function broadcast( int $room_id, string $text, ?array $keypad = null, ?string $exclude = null ): void {
        foreach ( self::roster( $room_id ) as $p ) {
            if ( $exclude !== null && (string) $p['chat_id'] === (string) $exclude ) continue;
            self::send_to( (string) $p['chat_id'], $text, $keypad );
        }
    }

    private static function send_to( string $chat_id, string $text, ?array $keypad = null ): void {
        if ( $keypad ) GRB_API::send_message_custom( $chat_id, $text, $keypad );
        else           GRB_API::send_message_custom( $chat_id, $text );
    }

    private static function gen_code(): string {
        global $wpdb;
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $code = 'MF';
            for ( $i = 0; $i < 5; $i++ ) $code .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . self::rooms_tbl() . " WHERE code=%s LIMIT 1", $code ) );
        } while ( $exists );
        return $code;
    }

    private static function fa_num( $n ): string {
        return strtr( (string) $n, [ '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹','-'=>'-' ] );
    }

    /** ثانیهٔ سپری‌شده از یک زمانِ ذخیره‌شده (با احتسابِ یکسانِ منطقهٔ زمانی) */
    private static function elapsed_secs( string $since_mysql ): int {
        if ( $since_mysql === '' ) return 0;
        $start = strtotime( $since_mysql );
        $now   = strtotime( current_time( 'mysql' ) );
        if ( ! $start || ! $now ) return 0;
        return max( 0, $now - $start );
    }

    /** قالب‌بندیِ مدت‌زمان به فارسی: ثانیه/دقیقه/ساعت */
    private static function fa_duration( int $sec ): string {
        if ( $sec < 60 ) return self::fa_num( $sec ) . ' ثانیه';
        $m = intdiv( $sec, 60 );
        $h = intdiv( $m, 60 );
        $m = $m % 60;
        if ( $h > 0 ) {
            return self::fa_num( $h ) . ' ساعت' . ( $m > 0 ? ' و ' . self::fa_num( $m ) . ' دقیقه' : '' );
        }
        return self::fa_num( $m ) . ' دقیقه';
    }

    /* ───────────────────────── پاک‌سازی ───────────────────────── */

    public static function cron_cleanup(): void {
        global $wpdb;
        // لابی‌های رهاشده‌ی بیش از ۳۰ دقیقه
        $cut1 = gmdate( 'Y-m-d H:i:s', time() - 30 * 60 );
        $stale = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE status='lobby' AND created_at < %s", $cut1
        ) );
        foreach ( (array) $stale as $rid ) self::destroy_room( (int) $rid, true );

        // صف‌های آنلاینِ ناکاملِ قدیمی
        $cutm = gmdate( 'Y-m-d H:i:s', time() - self::ONLINE_TTL );
        $mq = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE status='matching' AND created_at < %s", $cutm
        ) );
        foreach ( (array) $mq as $rid ) self::destroy_room( (int) $rid, true );

        // بازی‌های نیمه‌کاره‌ی بیش از ۶ ساعت
        $cut2 = gmdate( 'Y-m-d H:i:s', time() - 6 * 3600 );
        $old = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE status NOT IN ('ended','lobby') AND updated_at < %s", $cut2
        ) );
        foreach ( (array) $old as $rid ) self::destroy_room( (int) $rid, true );

        // اتاق‌های پایان‌یافته‌ی قدیمی
        $cut3 = gmdate( 'Y-m-d H:i:s', time() - 24 * 3600 );
        $ended = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE status='ended' AND updated_at < %s", $cut3
        ) );
        foreach ( (array) $ended as $rid ) self::destroy_room( (int) $rid, false );
    }
}
