<?php
/**
 * بازی «۲۰ سوالی» (20 Questions)
 * ──────────────────────────────────────────────────────────────────────────
 * حالت‌ها:
 *   🤖 با ربات        — ربات یک جوابِ مخفی برمی‌دارد و به سوال‌های بله/خیرِ شما پاسخ می‌دهد (نیازمندِ ماژولِ هوش مصنوعی)
 *   👥 با دوست (کد)   — یک نفر «انتخاب‌کننده» و نفرِ دیگر «حدس‌زن» می‌شود
 *   🎲 حریف تصادفی    — با یک کاربرِ آنلاینِ دیگر جفت می‌شوی
 *
 * منطق:  ساخت بازی → تقسیم نقش → ثبت جوابِ مخفی → پرسش‌وپاسخ (بله/خیر) → حدسِ نهایی → پایان
 * شرطِ برد:  حدسِ درست  |  شرطِ باخت:  تمام‌شدنِ ۲۰ سوال
 *
 * این کلاس از همان زیرساختِ بازیِ «نبرد کلمات» الهام گرفته (اتاق/بازیکن/تیک/کرون).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Twenty {

    const OPT_ENABLED  = 'grb_q20_enabled';
    const OPT_DB_READY = 'grb_q20_db_ready';

    const MAX_Q      = 20;   // حداکثرِ سوال
    const HINTS      = 3;    // تعداد راهنمایی در هر بازی
    const TURN_TTL   = 180;  // مهلتِ بی‌فعالیتی هر نوبت (ثانیه) — برای پاک‌سازیِ بازی‌های رهاشده
    const ONLINE_TTL = 900;  // عمرِ صفِ آنلاین
    const WORD_MAXLEN = 40;

    const PTS_FAST = 100;    // برد در کمتر از ۱۰ سوال
    const PTS_SLOW = 50;     // برد تا ۲۰ سوال
    const PTS_STUMP = 30;    // جایزهٔ انتخاب‌کننده وقتی حریف نتواند حدس بزند

    /* ───────────────────────── فعال‌بودن و نصب ───────────────────────── */

    public static function is_enabled(): bool {
        return get_option( self::OPT_ENABLED, '1' ) !== '0';
    }

    /** آیا حالتِ «با ربات» در دسترس است؟ (نیازمندِ ماژولِ هوش مصنوعیِ آمادهٔ پاسخ‌گویی) */
    private static function bot_available(): bool {
        return class_exists( 'GRB_AI' ) && method_exists( 'GRB_AI', 'is_ready' ) && GRB_AI::is_ready();
    }

    public static function init(): void {
        if ( get_option( self::OPT_DB_READY ) !== GRB_VERSION ) {
            self::install_tables();
            update_option( self::OPT_DB_READY, GRB_VERSION );
        }
        add_action( 'grb_q20_cleanup', [ __CLASS__, 'cron_cleanup' ] );
        if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'grb_q20_cleanup' ) ) {
            wp_schedule_event( time() + 1200, 'hourly', 'grb_q20_cleanup' );
        }
        add_action( 'grb_q20_tick', [ __CLASS__, 'tick_rooms' ] );
    }

    private static function rooms_tbl(): string   { global $wpdb; return $wpdb->prefix . 'grb_q20_rooms'; }
    private static function players_tbl(): string { global $wpdb; return $wpdb->prefix . 'grb_q20_players'; }

    private static function install_tables(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta( "CREATE TABLE IF NOT EXISTS " . self::rooms_tbl() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(20) NOT NULL DEFAULT '',
            host VARCHAR(80) NOT NULL DEFAULT '',
            status VARCHAR(16) NOT NULL DEFAULT 'lobby',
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
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY room_user (room_id, chat_id),
            KEY chat_id (chat_id),
            KEY room_id (room_id)
        ) {$charset};" );
    }

    /* ───────────────────────── نامِ بازیکن (مشترک با سایرِ بازی‌ها) ───────── */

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
    private static function require_name_then( string $chat_id, string $act ): void {
        $name = self::get_name( $chat_id );
        if ( $name !== '' ) { self::run_action( $chat_id, $act ); return; }
        GRB_Database::set_state( $chat_id, 'q20_name', [ 'act' => $act ] );
        GRB_API::send_message_custom( $chat_id,
            "👋 قبل از شروعِ «۲۰ سوالی»، اسمت را بفرست:\n(همین اسم به حریف نشان داده می‌شود)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:menu', '🔙 بازگشت' ) ] ] )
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
    private static function player_in( int $room_id, string $chat_id ): ?array {
        foreach ( self::roster( $room_id ) as $p ) {
            if ( (string) $p['chat_id'] === (string) $chat_id ) return $p;
        }
        return null;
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
        if ( ! is_array( $d ) ) $d = [ 'mode' => 'p2p' ];
        if ( empty( $d['mode'] ) ) $d['mode'] = 'p2p';
        return $d;
    }
    private static function save_settings( int $room_id, array $settings ): void {
        self::update_room( $room_id, [ 'settings' => wp_json_encode( $settings, JSON_UNESCAPED_UNICODE ) ] );
    }

    /* ───────────────────────── تایمر/تیک ───────────────────────── */

    private static function schedule_tick( int $deadline ): void {
        if ( ! function_exists( 'wp_schedule_single_event' ) ) return;
        $when = max( time() + 1, $deadline + 1 );
        wp_schedule_single_event( $when, 'grb_q20_tick', [ (int) $deadline ] );
    }
    private static function arm_deadline( int $room_id, int $secs ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $dl = time() + $secs;
        $state['deadline'] = $dl;
        self::save_state( $room_id, $state );
        self::schedule_tick( $dl );
    }
    private static function clear_deadline( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        if ( ! empty( $state['deadline'] ) ) { $state['deadline'] = 0; self::save_state( $room_id, $state ); }
    }

    public static function tick_rooms(): void {
        global $wpdb;
        $now  = time();
        $rows = $wpdb->get_results(
            "SELECT id, status, state FROM " . self::rooms_tbl() . " WHERE status IN ('play','matching')", ARRAY_A
        );
        foreach ( (array) $rows as $r ) {
            $st = json_decode( (string) $r['state'], true );
            $dl = is_array( $st ) ? (int) ( $st['deadline'] ?? 0 ) : 0;
            if ( $dl > 0 && $dl <= $now ) {
                self::advance_phase( (int) $r['id'], (string) $r['status'] );
            }
        }
    }
    private static function advance_phase( int $room_id, string $expected ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== $expected ) return;
        $state = self::get_state( $room );
        $dl = (int) ( $state['deadline'] ?? 0 );
        if ( $dl === 0 || $dl > time() ) return;
        $state['deadline'] = 0;
        self::save_state( $room_id, $state );

        if ( $expected === 'matching' ) {
            if ( count( self::roster( $room_id ) ) >= 2 ) self::start_online( $room_id );
            return;
        }
        // وسطِ بازی، بی‌فعالیتیِ طولانی → پایانِ تمیز
        self::timeout_end( $room_id );
    }

    /* ───────────────────────── روتر اصلی ───────────────────────── */

    public static function maybe_handle( string $chat_id, string $text, string $button_id, array $msg, array $upd, $user, string $display_name ): bool {
        if ( ! self::is_enabled() ) return false;
        self::tick_rooms();

        if ( $button_id === 'm:twenty' || $button_id === 'q20:menu' ) { self::show_menu( $chat_id ); return true; }
        if ( strpos( $button_id, 'q20:' ) === 0 ) {
            self::handle_button( $chat_id, substr( $button_id, 4 ), $display_name );
            return true;
        }

        $state = is_object( $user ) ? (string) ( $user->state ?? 'idle' ) : 'idle';
        $t     = trim( $text );

        if ( $state === 'q20_name' ) {
            if ( $t === '🔙 بازگشت' || $t === 'بازگشت' || strpos( $t, '/start' ) === 0 ) {
                GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return true;
            }
            if ( $t !== '' ) {
                if ( mb_strlen( $t, 'UTF-8' ) < 2 ) { GRB_API::send_message_custom( $chat_id, "اسم خیلی کوتاه است؛ یک اسمِ معتبر بفرست:" ); return true; }
                self::set_name( $chat_id, $t );
                $act = '';
                if ( is_object( $user ) ) { $sd = GRB_Database::get_state_data( $user ); $act = (string) ( $sd['act'] ?? '' ); }
                GRB_Database::set_state( $chat_id, 'idle' );
                if ( $act !== '' ) self::run_action( $chat_id, $act );
                else               self::show_menu( $chat_id );
                return true;
            }
            return true;
        }

        if ( $state === 'q20_code' ) {
            if ( $t === '🔴 انصراف' || $t === 'انصراف' || strpos( $t, '/start' ) === 0 ) {
                GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return true;
            }
            if ( $t !== '' ) { self::join_by_code( $chat_id, $t, $display_name ); return true; }
            return true;
        }

        if ( $state === 'q20_setword' ) {
            if ( strpos( $t, '/start' ) === 0 ) { self::leave( $chat_id, true ); return false; }
            if ( $t !== '' ) { self::set_secret_word( $chat_id, $t ); return true; }
            return true;
        }

        if ( $state === 'q20_guess' ) {
            if ( strpos( $t, '/start' ) === 0 ) { self::leave( $chat_id, true ); return false; }
            if ( $t !== '' ) { self::handle_final_guess( $chat_id, $t ); return true; }
            return true;
        }

        if ( $state === 'q20_lobby' || $state === 'q20_play' ) {
            $room_id = self::current_room_id( $chat_id );
            if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); return false; }

            if ( $t !== '' && strpos( $t, '/start' ) === 0 ) { self::leave( $chat_id, true ); return false; }

            // دکمه‌های نامربوطِ سایرِ منوها در حینِ بازی مصرف می‌شوند تا کاربر گیج نشود
            if ( $button_id !== '' && strpos( $button_id, 'q20:' ) !== 0 ) {
                GRB_API::send_message_custom( $chat_id,
                    "🧠 شما داخلِ «۲۰ سوالی» هستید و منوهای ربات موقتاً غیرفعال‌اند.\nبرای خروج «🔴 خروج از بازی» را بزنید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ] ] )
                );
                return true;
            }

            if ( $t !== '' && $t[0] !== '/' && $state === 'q20_play' ) {
                self::handle_play_text( $chat_id, $t );
                return true;
            }
            return true;
        }

        if ( $t !== '' ) {
            if ( $t === '🧠 ۲۰ سوالی' || $t === '۲۰ سوالی' || $t === '20 سوالی' || $t === 'بیست سوالی' ) { self::show_menu( $chat_id ); return true; }
            if ( preg_match( '/^Q20[-_]?[A-Z0-9]{4,8}$/i', $t ) ) { self::join_by_code( $chat_id, $t, $display_name ); return true; }
        }

        return false;
    }

    private static function handle_button( string $chat_id, string $action, string $display_name ): void {
        if ( strpos( $action, 'cat:' )  === 0 ) { self::pick_category( $chat_id, substr( $action, 4 ) ); return; }
        if ( strpos( $action, 'scat:' ) === 0 ) { self::start_solo_cat( $chat_id, substr( $action, 5 ) ); return; }
        if ( strpos( $action, 'ans:' )  === 0 ) { self::setter_answer( $chat_id, substr( $action, 4 ) ); return; }

        switch ( $action ) {
            case 'menu':    self::show_menu( $chat_id ); return;
            case 'solo':    self::start_solo( $chat_id ); return;
            case 'create':  self::require_name_then( $chat_id, 'create' ); return;
            case 'join':    self::prompt_code( $chat_id ); return;
            case 'online':  self::require_name_then( $chat_id, 'online' ); return;
            case 'rules':   self::show_rules( $chat_id ); return;
            case 'cancel':  self::cancel_room( $chat_id ); return;
            case 'leave':    self::confirm_leave( $chat_id ); return;
            case 'leaveyes': self::leave( $chat_id ); return;
            case 'leaveno':  GRB_API::send_message_custom( $chat_id, "🎮 باشه، به بازی برگشتیم. ادامه بده!" ); return;
            case 'refresh': self::refresh_panel( $chat_id ); return;
            case 'start':   self::start_game( $chat_id ); return;
            case 'final':   self::prompt_final( $chat_id ); return;
            case 'hint':    self::give_hint( $chat_id ); return;
        }
    }

    /* ───────────────────────── منو و قواعد ───────────────────────── */

    private static function show_menu( string $chat_id ): void {
        $rid = self::current_room_id( $chat_id );
        if ( $rid > 0 ) {
            $room = self::get_room( $rid );
            if ( $room && $room['status'] === 'lobby' )    { self::show_lobby_to( $rid, $chat_id ); return; }
            if ( $room && $room['status'] === 'matching' ) { self::show_matching_to( $rid, $chat_id ); return; }
            if ( $room && $room['status'] !== 'ended' ) {
                GRB_API::send_message_custom( $chat_id, "🧠 شما در یک بازیِ در جریان هستید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ] ] ) );
                return;
            }
        }
        $rows = [];
        $rows[] = [ GRB_API::inline_button( 'q20:online', '🌐 بازی آنلاین' ) ];
        if ( self::bot_available() ) {
            $rows[] = [ GRB_API::inline_button( 'q20:create', '👥 بازی با دوستان' ), GRB_API::inline_button( 'q20:solo', '🤖 با ربات' ) ];
        } else {
            $rows[] = [ GRB_API::inline_button( 'q20:create', '👥 بازی با دوستان' ) ];
        }
        $rows[] = [ GRB_API::inline_button( 'q20:rules', '📖 قوانین' ), GRB_API::inline_button( 'game:menu', '🚪 خروج' ) ];

        $bot_line = self::bot_available()
            ? "🤖 «با ربات» — ربات یک جواب برمی‌دارد و تو حدس می‌زنی\n"
            : "";

        GRB_API::send_message_custom( $chat_id,
            "«🧠 ۲۰ سوالی»\n━━━━━━━━━━━━━━\n"
          . "یک نفر «انتخاب‌کننده» می‌شود و یک کلمهٔ مخفی برمی‌دارد؛ نفرِ دیگر «حدس‌زن» است و با حداکثر "
          . self::fa_num( self::MAX_Q ) . " سوالِ بله/خیر باید آن را پیدا کند.\n\n"
          . $bot_line
          . "👥 «با دوست» — کد بساز و برای دوستت بفرست\n"
          . "🎲 «حریف تصادفی» — با یک کاربرِ دیگر وصل شو",
            GRB_API::inline_keypad( $rows )
        );
    }

    private static function show_rules( string $chat_id ): void {
        $txt =
            "«📖 قوانین ۲۰ سوالی»\n━━━━━━━━━━━━━━\n"
          . "🎭 دو نقش وجود دارد:\n"
          . "• «انتخاب‌کننده» یک کلمه از یک دسته (حیوان/شخصیت/مکان/شیء) برمی‌دارد و مخفی نگه می‌دارد.\n"
          . "• «حدس‌زن» فقط سوالِ بله/خیر می‌پرسد.\n\n"
          . "❓ هر سوال باید طوری باشد که جوابش «بله»، «خیر» یا «شاید» باشد.\n"
          . "🔢 حداکثر «" . self::fa_num( self::MAX_Q ) . "» سوال.\n"
          . "💡 «" . self::fa_num( self::HINTS ) . "» راهنمایی در هر بازی.\n"
          . "🎯 برای حدسِ نهایی، دکمهٔ «حدسِ نهایی» را بزن و کلمه را بفرست.\n\n"
          . "🏆 برد: حدسِ درست پیش از تمام‌شدنِ سوال‌ها.\n"
          . "❌ باخت: تمام‌شدنِ " . self::fa_num( self::MAX_Q ) . " سوال بدونِ حدسِ درست.\n\n"
          . "⚡ امتیاز:\n"
          . "• برد در کمتر از " . self::fa_num( 10 ) . " سوال → +" . self::fa_num( self::PTS_FAST ) . "\n"
          . "• برد تا " . self::fa_num( self::MAX_Q ) . " سوال → +" . self::fa_num( self::PTS_SLOW ) . "\n"
          . "• باخت → " . self::fa_num( 0 );
        GRB_API::send_message_custom( $chat_id, $txt,
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:menu', '🔙 بازگشت' ) ] ] ) );
    }

    private static function prompt_code( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'q20_code' );
        GRB_API::send_message_custom( $chat_id,
            "🔢 کدِ اتاقی که از دوستت گرفتی را بفرست:\n(مثل Q207K2P9)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:menu', '🔙 بازگشت' ) ] ] ) );
    }

    /* ───────────────────────── حالتِ با ربات (solo) ───────────────────────── */

    private static function start_solo( string $chat_id ): void {
        if ( ! self::bot_available() ) {
            GRB_API::send_message_custom( $chat_id,
                "🤖 حالتِ «با ربات» در حالِ حاضر در دسترس نیست (نیازمندِ فعال‌بودنِ ماژولِ هوش مصنوعی).\n"
              . "می‌توانی «👥 با دوست» یا «🎲 حریف تصادفی» را امتحان کنی.",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:menu', '🔙 بازگشت' ) ] ] ) );
            return;
        }
        $cur = self::current_room_id( $chat_id );
        if ( $cur > 0 ) {
            $room = self::get_room( $cur );
            if ( $room && $room['status'] !== 'ended' ) { GRB_API::send_message_custom( $chat_id, "🧠 شما همین حالا در یک بازی هستید." ); return; }
        }
        $rows = [];
        foreach ( self::categories() as $key => $label ) {
            $rows[] = [ GRB_API::inline_button( 'q20:scat:' . $key, $label ) ];
        }
        $rows[] = [ GRB_API::inline_button( 'q20:scat:any', '🎲 دستهٔ تصادفی' ) ];
        $rows[] = [ GRB_API::inline_button( 'q20:menu', '🔙 بازگشت' ) ];
        GRB_API::send_message_custom( $chat_id,
            "«🤖 ۲۰ سوالی با ربات»\n━━━━━━━━━━━━━━\n"
          . "یک دسته انتخاب کن؛ ربات یک کلمهٔ مخفی از همان دسته برمی‌دارد و تو با سوال‌های بله/خیر حدس می‌زنی:",
            GRB_API::inline_keypad( $rows ) );
    }

    private static function start_solo_cat( string $chat_id, string $cat_key ): void {
        global $wpdb;
        if ( ! self::bot_available() ) { self::start_solo( $chat_id ); return; }

        $cats = array_keys( self::categories() );
        if ( $cat_key === 'any' || ! in_array( $cat_key, $cats, true ) ) {
            $cat_key = $cats[ array_rand( $cats ) ];
        }
        $word = self::pick_solo_word( $cat_key );
        if ( $word === '' ) { self::start_solo( $chat_id ); return; }

        $name = self::get_name( $chat_id );
        if ( $name === '' ) $name = 'بازیکن';

        $code = self::gen_code();
        $wpdb->insert( self::rooms_tbl(), [
            'code' => $code, 'host' => $chat_id, 'status' => 'play',
            'settings' => wp_json_encode( [ 'mode' => 'solo' ], JSON_UNESCAPED_UNICODE ),
            'state' => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%s','%s','%s','%s' ] );
        $room_id = (int) $wpdb->insert_id;
        $wpdb->insert( self::players_tbl(), [
            'room_id' => $room_id, 'chat_id' => $chat_id, 'name' => $name, 'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s' ] );

        $state = [
            'mode'     => 'solo',
            'setter'   => '',          // ربات
            'guesser'  => $chat_id,
            'category' => $cat_key,
            'answer'   => $word,
            'qcount'   => 0,
            'hints'    => 0,
            'phase'    => 'ask',
            'pending'  => '',
            'deadline' => 0,
        ];
        self::save_state( $room_id, $state );
        GRB_Database::set_state( $chat_id, 'q20_play' );

        GRB_API::send_message_custom( $chat_id,
            "🎮 «۲۰ سوالی» شروع شد!\n\n"
          . "🤖 ربات یک کلمهٔ مخفی از دستهٔ «" . self::category_label( $cat_key ) . "» برداشت.\n"
          . "🤫 جواب ثبت شد — حالا تو سوالِ بله/خیر بپرس." );
        self::prompt_ask( $room_id );
    }

    /* ───────────────────────── با دوست (کد) ───────────────────────── */

    private static function create_room( string $chat_id ): void {
        global $wpdb;
        $rid = self::current_room_id( $chat_id );
        if ( $rid > 0 ) {
            $room = self::get_room( $rid );
            if ( $room && $room['status'] === 'lobby' ) { self::show_lobby_to( $rid, $chat_id ); return; }
            if ( $room && $room['status'] !== 'ended' ) { GRB_API::send_message_custom( $chat_id, "🧠 شما همین حالا در یک بازی هستید." ); return; }
        }
        $code = self::gen_code();
        $wpdb->insert( self::rooms_tbl(), [
            'code'       => $code,
            'host'       => $chat_id,
            'status'     => 'lobby',
            'settings'   => wp_json_encode( [ 'mode' => 'p2p' ], JSON_UNESCAPED_UNICODE ),
            'state'      => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ),
            'updated_at' => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%s','%s','%s','%s' ] );
        $room_id = (int) $wpdb->insert_id;

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id' => $room_id, 'chat_id' => $chat_id,
            'name' => $name !== '' ? $name : 'میزبان', 'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s' ] );

        GRB_Database::set_state( $chat_id, 'q20_lobby' );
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
            GRB_API::send_message_custom( $chat_id, "❌ اتاقی با این کد پیدا نشد.",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:join', '🔢 ورود با کد' ) ], [ GRB_API::inline_button( 'q20:menu', '🔙 بازگشت' ) ] ] ) );
            return;
        }
        $room_id = (int) $room['id'];
        if ( $room['status'] !== 'lobby' ) { GRB_API::send_message_custom( $chat_id, "⛔ این بازی شروع شده یا پر است." ); return; }
        if ( self::player_in( $room_id, $chat_id ) ) { GRB_Database::set_state( $chat_id, 'q20_lobby' ); self::show_lobby_to( $room_id, $chat_id ); return; }
        if ( count( self::roster( $room_id ) ) >= 2 ) { GRB_API::send_message_custom( $chat_id, "🚫 این اتاق پر است (بازیِ دونفره است)." ); return; }

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id' => $room_id, 'chat_id' => $chat_id,
            'name' => $name !== '' ? $name : 'بازیکن', 'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s' ] );
        GRB_Database::set_state( $chat_id, 'q20_lobby' );

        $jn = $name !== '' ? $name : 'بازیکن';
        self::broadcast( $room_id, "✅ «" . $jn . "» وارد بازی شد.", null, $chat_id );
        self::refresh_lobby_all( $room_id );
    }

    private static function refresh_lobby_all( int $room_id ): void {
        foreach ( self::roster( $room_id ) as $p ) self::show_lobby_to( $room_id, (string) $p['chat_id'] );
    }
    private static function refresh_panel( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( $room && $room['status'] === 'matching' ) { self::show_matching_to( $room_id, $chat_id ); return; }
        if ( $room && $room['status'] === 'play' )     { self::resend_play_panel( $room_id, $chat_id ); return; }
        self::show_lobby_to( $room_id, $chat_id );
    }

    private static function show_lobby_to( int $room_id, string $chat_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $players = self::roster( $room_id );
        $n       = count( $players );
        $is_host = ( (string) $room['host'] === (string) $chat_id );

        $list = '';
        $i = 1;
        foreach ( $players as $p ) {
            $tag = ( (string) $p['chat_id'] === (string) $room['host'] ) ? ' 👑 انتخاب‌کننده' : ' — حدس‌زن';
            $nm  = str_replace( array( '(', ')', '«', '»' ), '', (string) $p['name'] );
            $list .= self::fa_num( $i ) . ". " . $nm . $tag . "\n";
            $i++;
        }
        $txt =
            "«🧠 لابیِ ۲۰ سوالی»\n━━━━━━━━━━━━━━\n"
          . "🔢 کدِ اتاق: [" . $room['code'] . "]\n"
          . "(👥 بازیکن‌ها " . self::fa_num( $n ) . "/۲:\n" . rtrim( $list, "\n" ) . ")\n"
          . "👑 میزبان «انتخاب‌کننده» است و کلمهٔ مخفی را برمی‌دارد؛ نفرِ دیگر «حدس‌زن» می‌شود.\n";

        $rows = [];
        if ( $is_host ) {
            if ( $n >= 2 ) {
                $rows[] = [ GRB_API::inline_button( 'q20:start', '🚀 شروع بازی' ) ];
            } else {
                $txt .= "\n⏳ منتظرِ ورودِ حریف (کد را برایش بفرست).";
            }
            $rows[] = [ GRB_API::inline_button( 'q20:refresh', '🔄 به‌روزرسانی' ), GRB_API::inline_button( 'q20:cancel', '🚫 لغو اتاق' ) ];
        } else {
            $txt .= "\n⏳ منتظرِ شروعِ بازی توسطِ میزبان بمان…";
            $rows[] = [ GRB_API::inline_button( 'q20:refresh', '🔄 به‌روزرسانی' ), GRB_API::inline_button( 'q20:leave', '🚪 خروج' ) ];
        }
        GRB_API::send_message_custom( $chat_id, $txt, GRB_API::inline_keypad( $rows ) );
    }

    /* ───────────────────────── حریفِ تصادفی (آنلاین) ───────────────────────── */

    private static function get_or_make_matching_room(): int {
        global $wpdb;
        $rid = (int) $wpdb->get_var( "SELECT id FROM " . self::rooms_tbl() . " WHERE status='matching' ORDER BY id DESC LIMIT 1" );
        if ( $rid > 0 ) return $rid;
        $code = self::gen_code();
        $wpdb->insert( self::rooms_tbl(), [
            'code' => $code, 'host' => '@online', 'status' => 'matching',
            'settings' => wp_json_encode( [ 'mode' => 'online' ], JSON_UNESCAPED_UNICODE ),
            'state' => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%s','%s','%s','%s' ] );
        return (int) $wpdb->insert_id;
    }

    private static function join_online( string $chat_id ): void {
        global $wpdb;
        $cur = self::current_room_id( $chat_id );
        if ( $cur > 0 ) {
            $room = self::get_room( $cur );
            if ( $room && $room['status'] === 'matching' ) { self::show_matching_to( $cur, $chat_id ); return; }
            if ( $room && $room['status'] === 'lobby' )    { self::show_lobby_to( $cur, $chat_id ); return; }
            if ( $room && $room['status'] !== 'ended' ) { GRB_API::send_message_custom( $chat_id, "🧠 شما همین حالا در یک بازی هستید." ); return; }
        }
        $room_id = self::get_or_make_matching_room();
        if ( count( self::roster( $room_id ) ) >= 2 ) $room_id = self::get_or_make_matching_room();

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id' => $room_id, 'chat_id' => $chat_id,
            'name' => $name !== '' ? $name : 'بازیکن', 'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s' ] );
        GRB_Database::set_state( $chat_id, 'q20_lobby' );

        $jn = $name !== '' ? $name : 'بازیکن';
        self::broadcast( $room_id, "🌐 «" . $jn . "» به صفِ آنلاین پیوست.", null, $chat_id );

        if ( count( self::roster( $room_id ) ) >= 2 ) { self::start_online( $room_id ); return; }
        self::arm_deadline( $room_id, self::ONLINE_TTL );
        self::refresh_matching_all( $room_id );
    }

    private static function refresh_matching_all( int $room_id ): void {
        foreach ( self::roster( $room_id ) as $p ) self::show_matching_to( $room_id, (string) $p['chat_id'] );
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
        $txt = "«🌐 ۲۰ سوالیِ آنلاین»\n━━━━━━━━━━━━━━\n"
             . "(👥 بازیکنانِ آماده " . self::fa_num( $n ) . "/۲:\n"
             . rtrim( $list, "\n" ) . ")\n\n"
             . "⏳ منتظرِ یک حریفِ دیگر…";
        self::send_to( $chat_id, $txt, GRB_API::inline_keypad( [
            [ GRB_API::inline_button( 'q20:refresh', '🔄 به‌روزرسانی' ), GRB_API::inline_button( 'q20:leave', '🚪 خروج از صف' ) ],
        ] ) );
    }
    private static function start_online( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'matching' ) return;
        $players = self::roster( $room_id );
        if ( count( $players ) < 2 ) { self::clear_deadline( $room_id ); return; }
        self::update_room( $room_id, [ 'host' => (string) $players[0]['chat_id'], 'status' => 'lobby' ] );
        self::launch_game( $room_id );
    }

    /* ───────────────────────── شروعِ بازی ───────────────────────── */

    private static function start_game( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'lobby' ) return;
        if ( (string) $room['host'] !== (string) $chat_id ) { GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند بازی را شروع کند." ); return; }
        if ( count( self::roster( $room_id ) ) < 2 ) { GRB_API::send_message_custom( $chat_id, "برای شروع باید حریف وارد شود (بازیِ دونفره است)." ); return; }
        self::launch_game( $room_id );
    }

    /** آغازِ بازیِ دونفره: تقسیمِ نقش و رفتن به مرحلهٔ انتخابِ کلمه */
    private static function launch_game( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $players = self::roster( $room_id );
        if ( count( $players ) < 2 ) return;

        $setter  = (string) $room['host'];
        $guesser = '';
        foreach ( $players as $p ) {
            if ( (string) $p['chat_id'] !== $setter ) { $guesser = (string) $p['chat_id']; break; }
        }
        if ( $guesser === '' ) { $guesser = (string) ( $players[1]['chat_id'] ?? '' ); }

        $setter_name  = self::name_of( $room_id, $setter );
        $guesser_name = self::name_of( $room_id, $guesser );

        self::update_room( $room_id, [ 'status' => 'play' ] );
        $state = [
            'mode'     => self::get_settings( $room )['mode'] ?? 'p2p',
            'setter'   => $setter,
            'guesser'  => $guesser,
            'category' => '',
            'answer'   => '',
            'qcount'   => 0,
            'hints'    => 0,
            'phase'    => 'pick',
            'pending'  => '',
            'deadline' => 0,
        ];
        self::save_state( $room_id, $state );

        foreach ( $players as $p ) GRB_Database::set_state( (string) $p['chat_id'], 'q20_play' );

        // اعلامِ تقسیمِ نقش به هر دو
        self::send_to( $setter,
            "🎮 «۲۰ سوالی» شروع شد!\n\n"
          . "👤 " . $setter_name . " = «انتخاب‌کننده» 👑\n"
          . "👤 " . $guesser_name . " = «حدس‌زن»\n\n"
          . "🎯 حالا یک دسته انتخاب کن:" );
        self::send_to( $guesser,
            "🎮 «۲۰ سوالی» شروع شد!\n\n"
          . "👤 " . $setter_name . " = «انتخاب‌کننده» 👑\n"
          . "👤 " . $guesser_name . " = «حدس‌زن» (تو)\n\n"
          . "⏳ حریف در حالِ انتخابِ کلمهٔ مخفی است…",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ] ] ) );

        self::prompt_category( $room_id );
        self::arm_deadline( $room_id, self::TURN_TTL );
    }

    /** نمایشِ دکمه‌های دسته به انتخاب‌کننده */
    private static function prompt_category( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state  = self::get_state( $room );
        $setter = (string) ( $state['setter'] ?? '' );
        if ( $setter === '' ) return;

        $rows = [];
        foreach ( self::categories() as $key => $label ) {
            $rows[] = [ GRB_API::inline_button( 'q20:cat:' . $key, $label ) ];
        }
        $rows[] = [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ];
        self::send_to( $setter,
            "یک دسته برای کلمهٔ مخفی انتخاب کن:\n"
          . "🐶 حیوان / 🎬 شخصیت / 🌍 مکان / 📦 شیء",
            GRB_API::inline_keypad( $rows ) );
    }

    /** انتخاب‌کننده دسته را انتخاب کرد → از او می‌خواهیم کلمه را بفرستد */
    private static function pick_category( string $chat_id, string $cat_key ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        $room  = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        if ( ( $state['phase'] ?? '' ) !== 'pick' ) return;
        if ( (string) ( $state['setter'] ?? '' ) !== (string) $chat_id ) {
            GRB_API::send_message_custom( $chat_id, "فقط «انتخاب‌کننده» می‌تواند دسته را انتخاب کند." );
            return;
        }
        if ( ! array_key_exists( $cat_key, self::categories() ) ) return;

        $state['category'] = $cat_key;
        $state['phase']    = 'word';
        self::save_state( $room_id, $state );
        GRB_Database::set_state( $chat_id, 'q20_setword' );

        self::send_to( $chat_id,
            "✍️ دستهٔ «" . self::category_label( $cat_key ) . "» انتخاب شد.\n\n"
          . "حالا کلمهٔ مخفی را بفرست (فقط حریف نباید ببیند):\n"
          . "مثلاً: سگ 🐶",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ] ] ) );
        self::arm_deadline( $room_id, self::TURN_TTL );
    }

    /** انتخاب‌کننده کلمهٔ مخفی را فرستاد */
    private static function set_secret_word( string $chat_id, string $word ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return; }
        $room  = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        if ( ( $state['phase'] ?? '' ) !== 'word' ) return;
        if ( (string) ( $state['setter'] ?? '' ) !== (string) $chat_id ) return;

        $word = trim( mb_substr( trim( $word ), 0, self::WORD_MAXLEN, 'UTF-8' ) );
        if ( mb_strlen( $word, 'UTF-8' ) < 1 ) { self::send_to( $chat_id, "کلمه نامعتبر است؛ دوباره بفرست:" ); return; }

        $state['answer'] = $word;
        $state['phase']  = 'ask';
        $state['pending']= '';
        self::save_state( $room_id, $state );
        GRB_Database::set_state( $chat_id, 'q20_play' );

        $cat = self::category_label( (string) $state['category'] );
        self::send_to( $chat_id,
            "🤫 جواب ثبت شد!\n"
          . "دستهٔ «" . $cat . "» — حالا منتظر بمان تا حریف سوال بپرسد. وقتی سوالش رسید، با دکمه‌ها پاسخ بده.",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ] ] ) );

        // حدس‌زن را مطلع کن که شروع کند
        $guesser = (string) ( $state['guesser'] ?? '' );
        self::send_to( $guesser,
            "🤫 حریف کلمهٔ مخفی را از دستهٔ «" . $cat . "» انتخاب کرد.\n"
          . "حالا نوبتِ توست — سوالِ بله/خیر بپرس!" );
        self::prompt_ask( $room_id );
        self::arm_deadline( $room_id, self::TURN_TTL );
    }

    /* ───────────────────────── پرسش‌وپاسخ ───────────────────────── */

    /** پنلِ حدس‌زن: راهنمای نوبت + دکمه‌های حدسِ نهایی/راهنمایی/خروج */
    private static function prompt_ask( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state   = self::get_state( $room );
        $guesser = (string) ( $state['guesser'] ?? '' );
        if ( $guesser === '' ) return;

        $q    = (int) ( $state['qcount'] ?? 0 );
        $rem  = max( 0, self::MAX_Q - $q );
        $hints_left = max( 0, self::HINTS - (int) ( $state['hints'] ?? 0 ) );
        $cat  = self::category_label( (string) ( $state['category'] ?? '' ) );

        $txt = "❓ سوالِ بله/خیرت را بنویس و بفرست.\n"
             . "📂 دسته: «" . $cat . "»\n"
             . "📊 سوالِ بعدی: " . self::fa_num( $q + 1 ) . " از " . self::fa_num( self::MAX_Q )
             . "  (باقی‌مانده: " . self::fa_num( $rem ) . ")\n"
             . "💡 راهنماییِ باقی‌مانده: " . self::fa_num( $hints_left );

        $rows = [
            [ GRB_API::inline_button( 'q20:final', '🎯 حدسِ نهایی' ) ],
        ];
        if ( $hints_left > 0 ) {
            $rows[] = [ GRB_API::inline_button( 'q20:hint', '💡 راهنمایی (' . self::fa_num( $hints_left ) . ')' ) ];
        }
        $rows[] = [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ];
        self::send_to( $guesser, $txt, GRB_API::inline_keypad( $rows ) );
    }

    /** بازفرستادنِ پنلِ مناسب بعد از «به‌روزرسانی» در حینِ بازی */
    private static function resend_play_panel( int $room_id, string $chat_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $phase = (string) ( $state['phase'] ?? '' );
        $is_setter = ( (string) ( $state['setter'] ?? '' ) === (string) $chat_id );

        if ( $is_setter ) {
            if ( $phase === 'answer' && ! empty( $state['pending'] ) ) { self::ask_setter( $room_id ); return; }
            self::send_to( $chat_id, "⏳ منتظرِ سوالِ حریف بمان…",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ] ] ) );
            return;
        }
        // حدس‌زن
        if ( $phase === 'answer' ) {
            self::send_to( $chat_id, "⏳ منتظرِ پاسخِ حریف به سوالت بمان…",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ] ] ) );
            return;
        }
        self::prompt_ask( $room_id );
    }

    /** متنِ بازیکن در حالتِ q20_play */
    private static function handle_play_text( string $chat_id, string $text ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); return; }
        $room  = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        $phase = (string) ( $state['phase'] ?? '' );

        $is_setter  = ( (string) ( $state['setter'] ?? '' )  === (string) $chat_id );
        $is_guesser = ( (string) ( $state['guesser'] ?? '' ) === (string) $chat_id );

        if ( $is_setter ) {
            if ( $phase === 'answer' ) {
                self::send_to( $chat_id, "برای پاسخ‌دادن از دکمه‌های «✔️ بله / ❌ خیر / 🤷 شاید» استفاده کن.",
                    self::answer_keypad() );
            } else {
                self::send_to( $chat_id, "⏳ نوبتِ توست که فقط پاسخ بدهی؛ منتظرِ سوالِ حریف بمان." );
            }
            return;
        }

        if ( $is_guesser ) {
            if ( $phase !== 'ask' ) {
                self::send_to( $chat_id, "⏳ صبر کن تا حریف به سوالِ قبلی پاسخ دهد." );
                return;
            }
            self::submit_question( $room_id, $chat_id, $text );
            return;
        }
    }

    /** حدس‌زن یک سوال پرسید */
    private static function submit_question( int $room_id, string $chat_id, string $question ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );

        $question = trim( mb_substr( trim( $question ), 0, 200, 'UTF-8' ) );
        if ( $question === '' ) return;

        if ( ( $state['mode'] ?? 'p2p' ) === 'solo' ) {
            // ربات پاسخ می‌دهد
            $ans = self::bot_answer( $state, $question );
            $state['qcount'] = (int) ( $state['qcount'] ?? 0 ) + 1;
            self::save_state( $room_id, $state );
            $qn = self::fa_num( (int) $state['qcount'] );
            self::send_to( $chat_id,
                "❓ سوالِ " . $qn . ": " . $question . "\n"
              . "🤖 پاسخ: " . self::ans_label( $ans ) );
            self::after_answer( $room_id );
            return;
        }

        // دونفره: سوال به انتخاب‌کننده می‌رود
        $state['phase']   = 'answer';
        $state['pending'] = $question;
        self::save_state( $room_id, $state );

        self::send_to( $chat_id, "📨 سوالت برای حریف ارسال شد؛ منتظرِ پاسخ بمان…",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ] ] ) );
        self::ask_setter( $room_id );
        self::arm_deadline( $room_id, self::TURN_TTL );
    }

    /** نمایشِ سوالِ معلق به انتخاب‌کننده همراهِ دکمه‌های پاسخ */
    private static function ask_setter( int $room_id ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room ) return;
        $state  = self::get_state( $room );
        $setter = (string) ( $state['setter'] ?? '' );
        if ( $setter === '' ) return;
        $q      = (int) ( $state['qcount'] ?? 0 );
        $pend   = (string) ( $state['pending'] ?? '' );

        self::send_to( $setter,
            "❓ سوالِ حریف (سوالِ " . self::fa_num( $q + 1 ) . " از " . self::fa_num( self::MAX_Q ) . "):\n"
          . "«" . $pend . "»\n\n"
          . "🤔 جوابِ مخفی: «" . (string) ( $state['answer'] ?? '' ) . "»\n"
          . "پاسخ بده:",
            self::answer_keypad() );
    }

    private static function answer_keypad(): array {
        return GRB_API::inline_keypad( [
            [
                GRB_API::inline_button( 'q20:ans:yes', '✔️ بله' ),
                GRB_API::inline_button( 'q20:ans:no',  '❌ خیر' ),
                GRB_API::inline_button( 'q20:ans:maybe', '🤷 شاید' ),
            ],
            [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ],
        ] );
    }

    /** انتخاب‌کننده پاسخِ بله/خیر/شاید را زد */
    private static function setter_answer( string $chat_id, string $ans ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room  = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        if ( ( $state['phase'] ?? '' ) !== 'answer' ) { self::send_to( $chat_id, "الان سوالی برای پاسخ‌دادن نیست." ); return; }
        if ( (string) ( $state['setter'] ?? '' ) !== (string) $chat_id ) return;
        if ( ! in_array( $ans, [ 'yes','no','maybe' ], true ) ) return;

        $pend = (string) ( $state['pending'] ?? '' );
        $state['qcount']  = (int) ( $state['qcount'] ?? 0 ) + 1;
        $state['phase']   = 'ask';
        $state['pending'] = '';
        self::save_state( $room_id, $state );

        $qn = self::fa_num( (int) $state['qcount'] );
        // به انتخاب‌کننده تأیید بده
        self::send_to( $chat_id, "✅ پاسخت ثبت شد: " . self::ans_label( $ans ),
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ] ] ) );
        // به حدس‌زن پاسخ را بده
        $guesser = (string) ( $state['guesser'] ?? '' );
        self::send_to( $guesser,
            "❓ سوالِ " . $qn . ": " . $pend . "\n"
          . "💬 پاسخ: " . self::ans_label( $ans ) );

        self::after_answer( $room_id );
    }

    /** بعد از هر پاسخ: بررسیِ پایان (۲۰ سوال) یا ادامهٔ نوبتِ حدس‌زن */
    private static function after_answer( int $room_id ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $q     = (int) ( $state['qcount'] ?? 0 );

        if ( $q >= self::MAX_Q ) { self::lose_game( $room_id ); return; }
        self::prompt_ask( $room_id );
        self::arm_deadline( $room_id, self::TURN_TTL );
    }

    /* ───────────────────────── راهنمایی ───────────────────────── */

    private static function give_hint( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room  = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        if ( (string) ( $state['guesser'] ?? '' ) !== (string) $chat_id ) return;
        if ( ( $state['phase'] ?? '' ) !== 'ask' ) { self::send_to( $chat_id, "⏳ راهنمایی فقط در نوبتِ خودت ممکن است." ); return; }

        $used = (int) ( $state['hints'] ?? 0 );
        if ( $used >= self::HINTS ) { self::send_to( $chat_id, "💡 راهنمایی‌هایت تمام شده است." ); self::prompt_ask( $room_id ); return; }

        $answer = (string) ( $state['answer'] ?? '' );
        $hint   = self::build_hint( $answer, $used );
        $state['hints'] = $used + 1;
        self::save_state( $room_id, $state );

        $left = self::HINTS - (int) $state['hints'];
        self::send_to( $chat_id,
            "💡 راهنمایی " . self::fa_num( $used + 1 ) . ":\n" . $hint
          . "\n\n(راهنماییِ باقی‌مانده: " . self::fa_num( $left ) . ")" );
        // در دونفره به انتخاب‌کننده هم اطلاع بده
        if ( ( $state['mode'] ?? 'p2p' ) !== 'solo' ) {
            $setter = (string) ( $state['setter'] ?? '' );
            self::send_to( $setter, "💡 حریف یک راهنمایی گرفت (باقی‌مانده: " . self::fa_num( $left ) . ")." );
        }
        self::prompt_ask( $room_id );
        self::arm_deadline( $room_id, self::TURN_TTL );
    }

    /** نردبانِ راهنمایی: حرفِ اول → تعداد حروف → حرفِ آخر */
    private static function build_hint( string $answer, int $idx ): string {
        $clean = trim( $answer );
        $len   = mb_strlen( preg_replace( '/\s+/u', '', $clean ), 'UTF-8' );
        $first = self::first_letter( $clean );
        $last  = self::last_letter( $clean );

        switch ( $idx ) {
            case 0: return "🔤 حرفِ اول: «" . ( $first !== '' ? $first : '—' ) . "»";
            case 1: return "📏 تعدادِ حروف: " . self::fa_num( $len );
            default: return "🧩 حرفِ آخر: «" . ( $last !== '' ? $last : '—' ) . "»";
        }
    }

    /* ───────────────────────── حدسِ نهایی ───────────────────────── */

    private static function prompt_final( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room  = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        if ( (string) ( $state['guesser'] ?? '' ) !== (string) $chat_id ) {
            self::send_to( $chat_id, "فقط «حدس‌زن» می‌تواند حدسِ نهایی بزند." ); return;
        }
        if ( ( $state['phase'] ?? '' ) !== 'ask' ) { self::send_to( $chat_id, "⏳ صبر کن تا نوبتت برسد." ); return; }

        GRB_Database::set_state( $chat_id, 'q20_guess' );
        self::send_to( $chat_id,
            "🎯 کلمه‌ای که حدس می‌زنی را بفرست:\n(اگر درست باشد، می‌بری! اگر اشتباه باشد، یک سوال از سهمیه‌ات کم می‌شود)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:leave', '🔴 خروج از بازی' ) ] ] ) );
    }

    private static function handle_final_guess( string $chat_id, string $guess ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return; }
        $room  = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) { GRB_Database::set_state( $chat_id, 'q20_play' ); return; }
        $state = self::get_state( $room );
        if ( (string) ( $state['guesser'] ?? '' ) !== (string) $chat_id ) { GRB_Database::set_state( $chat_id, 'q20_play' ); return; }

        GRB_Database::set_state( $chat_id, 'q20_play' );

        $answer = (string) ( $state['answer'] ?? '' );
        $guess  = trim( $guess );

        if ( self::nrm( $guess ) !== '' && self::nrm( $guess ) === self::nrm( $answer ) ) {
            self::win_game( $room_id );
            return;
        }

        // حدسِ اشتباه → یک سوال مصرف می‌شود
        $state['qcount'] = (int) ( $state['qcount'] ?? 0 ) + 1;
        self::save_state( $room_id, $state );

        self::send_to( $chat_id, "❌ حدست («" . $guess . "») درست نبود.", null );
        if ( ( $state['mode'] ?? 'p2p' ) !== 'solo' ) {
            $setter = (string) ( $state['setter'] ?? '' );
            self::send_to( $setter, "🎯 حریف حدس زد «" . $guess . "» — اشتباه بود!" );
        }
        self::after_answer( $room_id );
    }

    /* ───────────────────────── پایان بازی ───────────────────────── */

    private static function win_game( int $room_id ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room ) return;
        $state   = self::get_state( $room );
        $answer  = (string) ( $state['answer'] ?? '' );
        $q       = (int) ( $state['qcount'] ?? 0 );
        $guesser = (string) ( $state['guesser'] ?? '' );
        $setter  = (string) ( $state['setter'] ?? '' );

        $asked = $q + 1; // این حدسِ برنده هم یک تلاش است
        $pts   = ( $asked < 10 ) ? self::PTS_FAST : self::PTS_SLOW;
        $total = self::add_score( $guesser, $pts, true );

        self::clear_deadline( $room_id );
        self::update_room( $room_id, [ 'status' => 'ended' ] );
        foreach ( self::roster( $room_id ) as $p ) GRB_Database::set_state( (string) $p['chat_id'], 'idle' );

        $duration = self::fa_duration( self::elapsed_secs( (string) ( $room['created_at'] ?? '' ) ) );

        $win_txt =
            "🏆 «پایانِ بازیِ بیست سوالی»\n\n"
          . "(🎉 تبریک! جواب را پیدا کردی)\n"
          . "━━━━━━━━━━━━━━\n"
          . "❓ «کلمهٔ مخفی»:\n" . $answer . "\n\n"
          . "🎯 «سوالاتِ مصرف‌شده»:\n" . self::fa_num( $asked ) . " از " . self::fa_num( self::MAX_Q ) . "\n\n"
          . "⚡ «امتیازِ این بازی»: +" . self::fa_num( $pts ) . "\n"
          . "🏆 «مجموعِ امتیازت»: " . self::fa_num( $total ) . "\n\n"
          . "⏱ «مدتِ زمانِ بازی»:\n" . $duration;
        self::send_to( $guesser, $win_txt, GRB_API::inline_keypad( [
            [ GRB_API::inline_button( 'q20:menu', '🔁 بازیِ جدید' ) ],
            [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ],
        ] ) );

        if ( ( $state['mode'] ?? 'p2p' ) !== 'solo' && $setter !== '' ) {
            self::add_score( $setter, 0, false ); // فقط شمارشِ بازی
            self::send_to( $setter,
                "🤝 «پایانِ بازیِ بیست سوالی»\n\n"
              . "(حریفت جواب را پیدا کرد)\n"
              . "━━━━━━━━━━━━━━\n"
              . "❓ «کلمهٔ مخفی»:\n" . $answer . "\n\n"
              . "🎯 «سوالاتِ حریف»: " . self::fa_num( $asked ) . " از " . self::fa_num( self::MAX_Q ) . "\n\n"
              . "⏱ «مدتِ زمانِ بازی»:\n" . $duration,
                GRB_API::inline_keypad( [
                    [ GRB_API::inline_button( 'q20:menu', '🔁 بازیِ جدید' ) ],
                    [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ],
                ] ) );
        }
    }

    private static function lose_game( int $room_id ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room ) return;
        $state   = self::get_state( $room );
        $answer  = (string) ( $state['answer'] ?? '' );
        $guesser = (string) ( $state['guesser'] ?? '' );
        $setter  = (string) ( $state['setter'] ?? '' );

        self::clear_deadline( $room_id );
        self::update_room( $room_id, [ 'status' => 'ended' ] );
        foreach ( self::roster( $room_id ) as $p ) GRB_Database::set_state( (string) $p['chat_id'], 'idle' );

        self::add_score( $guesser, 0, false ); // شمارشِ بازی (بدون امتیاز)

        $duration = self::fa_duration( self::elapsed_secs( (string) ( $room['created_at'] ?? '' ) ) );

        self::send_to( $guesser,
            "💀 «پایانِ بازیِ بیست سوالی»\n\n"
          . "(😔 موفق به پیدا کردنِ پاسخ نشدی)\n"
          . "━━━━━━━━━━━━━━\n"
          . "✅ «جوابِ صحیح»:\n" . $answer . "\n\n"
          . "🎯 «سوالاتِ مصرف‌شده»:\n" . self::fa_num( self::MAX_Q ) . " از " . self::fa_num( self::MAX_Q ) . "\n\n"
          . "⏱ «مدتِ زمانِ بازی»:\n" . $duration,
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'q20:menu', '🔁 بازیِ دوباره' ) ],
                [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ],
            ] ) );

        if ( ( $state['mode'] ?? 'p2p' ) !== 'solo' && $setter !== '' ) {
            $total = self::add_score( $setter, self::PTS_STUMP, true );
            self::send_to( $setter,
                "🏆 «پایانِ بازیِ بیست سوالی»\n\n"
              . "(😎 آفرین! حریف نتوانست کلمه را حدس بزند)\n"
              . "━━━━━━━━━━━━━━\n"
              . "❓ «کلمه»:\n" . $answer . "\n\n"
              . "⚡ «جایزهٔ انتخاب‌کننده»: +" . self::fa_num( self::PTS_STUMP ) . "\n"
              . "🏆 «مجموعِ امتیازت»: " . self::fa_num( $total ) . "\n\n"
              . "⏱ «مدتِ زمانِ بازی»:\n" . $duration,
                GRB_API::inline_keypad( [
                    [ GRB_API::inline_button( 'q20:menu', '🔁 بازیِ دوباره' ) ],
                    [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ],
                ] ) );
        }
    }

    /** پایان به‌خاطر بی‌فعالیتیِ طولانی */
    private static function timeout_end( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state  = self::get_state( $room );
        $answer = (string) ( $state['answer'] ?? '' );
        self::clear_deadline( $room_id );
        self::update_room( $room_id, [ 'status' => 'ended' ] );

        $msg = "⏱ بازی به‌خاطرِ بی‌فعالیتی پایان یافت."
             . ( $answer !== '' ? "\n✅ جواب: " . $answer : '' );
        foreach ( self::roster( $room_id ) as $p ) {
            GRB_Database::set_state( (string) $p['chat_id'], 'idle' );
            self::send_to( (string) $p['chat_id'], $msg, GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'q20:menu', '🧠 ۲۰ سوالی' ) ],
                [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ],
            ] ) );
        }
    }

    /* ───────────────────────── لغو / خروج ───────────────────────── */

    private static function cancel_room( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room ) { GRB_Database::set_state( $chat_id, 'idle' ); return; }
        if ( $room['status'] !== 'lobby' ) { GRB_API::send_message_custom( $chat_id, "این اتاق قابلِ لغو نیست." ); return; }
        if ( (string) $room['host'] !== (string) $chat_id ) { GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند اتاق را لغو کند." ); return; }
        self::broadcast( $room_id, "🚫 میزبان اتاق را لغو کرد.", null, $chat_id );
        self::destroy_room( $room_id, true );
        self::show_menu( $chat_id );
    }

    /** پرسشِ تأیید پیش از خروج از بازی */
    private static function confirm_leave( string $chat_id ): void {
        GRB_API::send_message_custom( $chat_id,
            "«🔴 خروج از بازی»\n━━━━━━━━━━━━━━\n"
          . "آیا مطمئنی می‌خواهی بازی را ترک کنی؟",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'q20:leaveyes', '✅ بله، خروج' ), GRB_API::inline_button( 'q20:leaveno', '↩️ نه، ادامه' ) ],
            ] )
        );
    }

    private static function leave( string $chat_id, bool $silent = false ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); if ( ! $silent ) self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room ) { GRB_Database::set_state( $chat_id, 'idle' ); return; }

        $me     = self::player_in( $room_id, $chat_id );
        $myname = $me ? $me['name'] : 'بازیکن';

        // لابی یا صفِ آنلاین
        if ( $room['status'] === 'lobby' || $room['status'] === 'matching' ) {
            global $wpdb;
            $wpdb->delete( self::players_tbl(), [ 'room_id' => $room_id, 'chat_id' => $chat_id ] );
            GRB_Database::set_state( $chat_id, 'idle' );

            if ( $room['status'] === 'matching' ) {
                if ( ! $silent ) GRB_Games::open_hub( $chat_id );
                $remaining = self::roster( $room_id );
                if ( empty( $remaining ) ) { self::destroy_room( $room_id, false ); return; }
                self::broadcast( $room_id, "👋 «" . $myname . "» از صف خارج شد." );
                self::refresh_matching_all( $room_id );
                return;
            }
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

        if ( $room['status'] === 'ended' ) { GRB_Database::set_state( $chat_id, 'idle' ); if ( ! $silent ) self::show_menu( $chat_id ); return; }

        // وسطِ بازی
        $state  = self::get_state( $room );
        $answer = (string) ( $state['answer'] ?? '' );
        self::clear_deadline( $room_id );
        GRB_Database::set_state( $chat_id, 'idle' );

        if ( ( $state['mode'] ?? 'p2p' ) === 'solo' ) {
            if ( ! $silent ) GRB_Games::open_hub( $chat_id );
            self::update_room( $room_id, [ 'status' => 'ended' ] );
            return;
        }

        // دونفره → حریف برنده می‌شود
        foreach ( self::roster( $room_id ) as $p ) {
            if ( (string) $p['chat_id'] === (string) $chat_id ) continue;
            self::send_to( (string) $p['chat_id'],
                "🚪 «" . $myname . "» از بازی خارج شد؛ بازی پایان یافت."
              . ( $answer !== '' ? "\n✅ جواب: " . $answer : '' ),
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'q20:menu', '🔁 بازیِ جدید' ) ], [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ] ] ) );
            GRB_Database::set_state( (string) $p['chat_id'], 'idle' );
        }
        if ( ! $silent ) GRB_Games::open_hub( $chat_id );
        self::update_room( $room_id, [ 'status' => 'ended' ] );
    }

    private static function destroy_room( int $room_id, bool $reset_states = false ): void {
        global $wpdb;
        if ( $reset_states ) {
            foreach ( self::roster( $room_id ) as $p ) GRB_Database::set_state( (string) $p['chat_id'], 'idle' );
        }
        $wpdb->delete( self::players_tbl(), [ 'room_id' => $room_id ] );
        $wpdb->delete( self::rooms_tbl(), [ 'id' => $room_id ] );
    }

    /* ───────────────────────── پاسخِ ربات (هوش مصنوعی) ───────────────────────── */

    private static function bot_answer( array $state, string $question ): string {
        if ( ! self::bot_available() ) return 'maybe';
        $answer = (string) ( $state['answer'] ?? '' );
        $cat    = self::category_label( (string) ( $state['category'] ?? '' ) );

        $sys = "تو نگه‌دارندهٔ جوابِ بازیِ «۲۰ سوالی» هستی. "
             . "جوابِ مخفی این است: «" . $answer . "» (دستهٔ «" . $cat . "»). "
             . "بازیکن یک سوالِ بله/خیر می‌پرسد. "
             . "فقط و فقط با یکی از این سه کلمه پاسخ بده: «بله» یا «خیر» یا «شاید». "
             . "هیچ توضیح یا کلمهٔ اضافه‌ای ننویس. اگر سوال نامرتبط یا مبهم بود «شاید» بگو. "
             . "هرگز خودِ جواب را لو نده.";

        $res = GRB_AI::ask( [
            [ 'role' => 'system',  'content' => $sys ],
            [ 'role' => 'user',    'content' => $question ],
        ] );

        if ( empty( $res['ok'] ) ) return 'maybe';
        $t = trim( (string) ( $res['text'] ?? '' ) );
        return self::parse_yesno( $t );
    }

    private static function parse_yesno( string $t ): string {
        $t = self::nrm( $t );
        if ( $t === '' ) return 'maybe';
        // «خیر/نه/نخیر» را قبل از «بله» چک می‌کنیم تا «بله، نه» اشتباه نشود
        if ( mb_strpos( $t, 'نخیر' ) !== false || mb_strpos( $t, 'خیر' ) !== false ) return 'no';
        if ( mb_strpos( $t, 'بله' ) !== false || mb_strpos( $t, 'اره' ) !== false || mb_strpos( $t, 'بعله' ) !== false || mb_strpos( $t, 'درسته' ) !== false ) return 'yes';
        if ( $t === 'نه' || mb_strpos( $t, 'نه ' ) === 0 ) return 'no';
        if ( mb_strpos( $t, 'شاید' ) !== false || mb_strpos( $t, 'نمیدانم' ) !== false || mb_strpos( $t, 'نامشخص' ) !== false ) return 'maybe';
        return 'maybe';
    }

    private static function ans_label( string $a ): string {
        if ( $a === 'yes' ) return 'بله ✔️';
        if ( $a === 'no' )  return 'خیر ❌';
        return 'شاید 🤷';
    }

    /* ───────────────────────── دسته‌ها و بانکِ کلماتِ ربات ───────────────────────── */

    private static function categories(): array {
        return [
            'animal'    => '🐶 حیوان',
            'character' => '🎬 شخصیت',
            'place'     => '🌍 مکان',
            'object'    => '📦 شیء',
        ];
    }
    private static function category_label( string $k ): string {
        $c = self::categories();
        return $c[ $k ] ?? $k;
    }

    private static function solo_bank( string $k ): array {
        $banks = [
            'animal' => [ 'سگ','گربه','اسب','شیر','فیل','زرافه','خرگوش','پلنگ','گرگ','روباه','خرس','میمون','کانگورو','پنگوئن','دلفین','نهنگ','کوسه','عقاب','طاووس','مار','لاک‌پشت','کرگدن','شتر','گوزن','جغد','گاو','گوسفند','بز','مرغ','خروس','اردک','کبوتر','زنبور','پروانه','مورچه','عنکبوت','قورباغه','خفاش','سنجاب','موش' ],
            'character' => [ 'کوروش','فردوسی','حافظ','مولانا','سعدی','اینشتین','ادیسون','نیوتن','گالیله','شکسپیر','ناپلئون','گاندی','مسی','رونالدو','علی دایی','علی کریمی','بتمن','سوپرمن','اسپایدرمن','هری پاتر','شرلوک هلمز','رابین هود','سیندرلا','علاءالدین','پینوکیو' ],
            'place' => [ 'تهران','اصفهان','شیراز','مشهد','تبریز','پاریس','لندن','رم','نیویورک','توکیو','دبی','استانبول','برج ایفل','تخت جمشید','اهرام مصر','دیوار چین','کوه دماوند','دریای خزر','کویر لوت','برج میلاد','مسجد جامع','جنگل','بیابان','قطب شمال','ساحل دریا' ],
            'object' => [ 'گوشی','تلویزیون','یخچال','ماشین','دوچرخه','موتور','ساعت','عینک','چتر','کتاب','مداد','خودکار','توپ','گیتار','پیانو','چاقو','قاشق','چنگال','صندلی','میز','لپ‌تاپ','هدفون','دوربین','کلید','کفش','کلاه','چمدان','جاروبرقی','مایکروویو','آینه' ],
        ];
        return $banks[ $k ] ?? [];
    }
    private static function pick_solo_word( string $k ): string {
        $bank = self::solo_bank( $k );
        if ( empty( $bank ) ) return '';
        return (string) $bank[ array_rand( $bank ) ];
    }

    /* ───────────────────────── امتیاز ───────────────────────── */

    /** افزودنِ امتیاز و شمارشِ بازی؛ خروجی: مجموعِ امتیازِ به‌روز شده */
    private static function add_score( string $chat_id, int $pts, bool $is_win ): int {
        if ( $chat_id === '' ) return 0;
        $score = (int) self::meta_get( $chat_id, 'grb_q20_score' );
        $wins  = (int) self::meta_get( $chat_id, 'grb_q20_wins' );
        $plays = (int) self::meta_get( $chat_id, 'grb_q20_plays' );

        $score += max( 0, $pts );
        $plays += 1;
        if ( $is_win && $pts > 0 ) $wins += 1;

        self::meta_set( $chat_id, 'grb_q20_score', (string) $score );
        self::meta_set( $chat_id, 'grb_q20_wins',  (string) $wins );
        self::meta_set( $chat_id, 'grb_q20_plays', (string) $plays );
        return $score;
    }
    private static function meta_get( string $chat_id, string $key ): string {
        return class_exists( 'GRB_Database' ) ? (string) GRB_Database::get_user_meta( $chat_id, $key ) : '';
    }
    private static function meta_set( string $chat_id, string $key, string $val ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}grb_user_meta (chat_id, meta_key, meta_value)
             VALUES (%s, %s, %s)
             ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
            $chat_id, $key, $val
        ) );
    }

    /* ───────────────────────── ابزارهای حرف/نرمال‌سازی ───────────────────────── */

    private static function nrm( string $s ): string {
        $s = trim( $s );
        $s = preg_replace( '/\s+/u', '', $s );
        $s = str_replace( [ 'ي','ك','‌','آ','أ','إ','ٱ','ة','ۀ' ], [ 'ی','ک','','ا','ا','ا','ا','ه','ه' ], (string) $s );
        $s = preg_replace( '/[ًٌٍَُِّْ]/u', '', (string) $s );
        return mb_strtolower( (string) $s, 'UTF-8' );
    }
    private static function first_letter( string $s ): string {
        $n = self::nrm( $s );
        return $n === '' ? '' : mb_substr( $n, 0, 1, 'UTF-8' );
    }
    private static function last_letter( string $s ): string {
        $n = self::nrm( $s );
        return $n === '' ? '' : mb_substr( $n, -1, 1, 'UTF-8' );
    }

    /* ───────────────────────── ابزارهای عمومی ───────────────────────── */

    private static function name_of( int $room_id, string $chat_id ): string {
        $p = self::player_in( $room_id, $chat_id );
        if ( $p && trim( (string) $p['name'] ) !== '' ) return (string) $p['name'];
        $n = self::get_name( $chat_id );
        return $n !== '' ? $n : 'بازیکن';
    }
    private static function broadcast( int $room_id, string $text, ?array $keypad = null, ?string $exclude = null ): void {
        foreach ( self::roster( $room_id ) as $p ) {
            if ( $exclude !== null && (string) $p['chat_id'] === (string) $exclude ) continue;
            self::send_to( (string) $p['chat_id'], $text, $keypad );
        }
    }
    private static function send_to( string $chat_id, string $text, ?array $keypad = null ): void {
        if ( $chat_id === '' ) return;
        if ( $keypad ) GRB_API::send_message_custom( $chat_id, $text, $keypad );
        else           GRB_API::send_message_custom( $chat_id, $text );
    }
    private static function gen_code(): string {
        global $wpdb;
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $code = 'Q20';
            for ( $i = 0; $i < 5; $i++ ) $code .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . self::rooms_tbl() . " WHERE code=%s LIMIT 1", $code ) );
        } while ( $exists );
        return $code;
    }
    private static function fa_num( $n ): string {
        return strtr( (string) $n, [ '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹','-'=>'-' ] );
    }

    private static function elapsed_secs( string $since_mysql ): int {
        if ( $since_mysql === '' ) return 0;
        $start = strtotime( $since_mysql );
        $now   = strtotime( current_time( 'mysql' ) );
        if ( ! $start || ! $now ) return 0;
        return max( 0, $now - $start );
    }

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
        $cut1 = gmdate( 'Y-m-d H:i:s', time() - 30 * 60 );
        foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM " . self::rooms_tbl() . " WHERE status='lobby' AND created_at < %s", $cut1 ) ) as $rid ) self::destroy_room( (int) $rid, true );

        $cutm = gmdate( 'Y-m-d H:i:s', time() - self::ONLINE_TTL );
        foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM " . self::rooms_tbl() . " WHERE status='matching' AND created_at < %s", $cutm ) ) as $rid ) self::destroy_room( (int) $rid, true );

        $cut2 = gmdate( 'Y-m-d H:i:s', time() - 3 * 3600 );
        foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM " . self::rooms_tbl() . " WHERE status NOT IN ('ended','lobby') AND updated_at < %s", $cut2 ) ) as $rid ) self::destroy_room( (int) $rid, true );

        $cut3 = gmdate( 'Y-m-d H:i:s', time() - 24 * 3600 );
        foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM " . self::rooms_tbl() . " WHERE status='ended' AND updated_at < %s", $cut3 ) ) as $rid ) self::destroy_room( (int) $rid, false );
    }
}
