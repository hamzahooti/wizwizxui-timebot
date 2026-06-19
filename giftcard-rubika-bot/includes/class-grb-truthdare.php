<?php
/**
 * GRB_TruthDare — بازیِ گروهیِ «حقیقت یا جرات» با اعلامِ آمادگی
 *
 * جریان:
 *   • با فرستادنِ «حقیقت یا جرات» در گروه، مرحلهٔ «ثبت‌نام» باز می‌شود.
 *   • هر کس می‌خواهد بازی کند روی «می‌خوام بازی کنم» می‌زند (یا همان را تایپ می‌کند).
 *   • با «شروعِ بازی»، فقط از بینِ همان داوطلب‌ها یک نفر تصادفی انتخاب می‌شود.
 *   • ربات از او می‌پرسد «حقیقت یا جرات؟»؛ «حقیقت» → سؤالِ تصادفی، «جرات» → چالشِ تصادفی.
 *   • با «نفرِ بعدی» دوباره از بینِ داوطلب‌ها یک نفر انتخاب می‌شود.
 *
 * بدونِ جدولِ اختصاصی؛ لیستِ داوطلب‌ها و نفرِ نوبت‌دار در transient نگه‌داری می‌شوند.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_TruthDare {

    const OPT_ENABLED = 'grb_td_enabled';

    const OPT_DB_READY = 'grb_td_db_ready';
    const MIN_PLAYERS  = 2;
    const MAX_PLAYERS  = 10;
    const T_MATCH      = 60;   // شمارشِ معکوسِ شروعِ بازیِ آنلاین پس از حدِنصاب

    public static function is_enabled(): bool {
        return get_option( self::OPT_ENABLED, '1' ) !== '0';
    }

    public static function init(): void {
        if ( get_option( self::OPT_DB_READY ) !== GRB_VERSION ) {
            self::install_tables();
            update_option( self::OPT_DB_READY, GRB_VERSION );
        }
        add_action( 'grb_td_tick', [ __CLASS__, 'tick_rooms' ] );
        if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'grb_td_cleanup' ) ) {
            wp_schedule_event( time() + 1200, 'hourly', 'grb_td_cleanup' );
        }
        add_action( 'grb_td_cleanup', [ __CLASS__, 'cron_cleanup' ] );
    }

    private static function rooms_tbl(): string   { global $wpdb; return $wpdb->prefix . 'grb_td_rooms'; }
    private static function players_tbl(): string { global $wpdb; return $wpdb->prefix . 'grb_td_players'; }

    private static function install_tables(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta( "CREATE TABLE IF NOT EXISTS " . self::rooms_tbl() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(20) NOT NULL DEFAULT '',
            host VARCHAR(80) NOT NULL DEFAULT '',
            status VARCHAR(16) NOT NULL DEFAULT 'lobby',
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

    public static function cron_cleanup(): void {
        global $wpdb;
        // اتاق‌های قدیمیِ بی‌استفاده (بیش از ۶ ساعت) را پاک کن
        $old = (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE updated_at < %s",
            gmdate( 'Y-m-d H:i:s', time() - 6 * 3600 )
        ) );
        foreach ( $old as $rid ) self::destroy_room( (int) $rid, true );
    }

    /* ───────────────────────── کلیدهای متنی ───────────────────────── */

    private static function start_triggers(): array {
        return [ 'حقیقت یا جرات', 'جرات یا حقیقت', 'بازی حقیقت یا جرات', 'حقیقت جرات', 'جرات حقیقت' ];
    }
    private static function join_triggers(): array {
        return [ 'بازی', '+', 'می‌خوام بازی کنم', 'میخوام بازی کنم', 'می خوام بازی کنم', 'میخوام بازی', 'آماده‌ام', 'آماده ام', 'آمادهام', 'اماده', 'آماده', 'هستم' ];
    }
    private static function end_triggers(): array {
        return [ 'پایان', 'لغو', 'پایان بازی', 'پایان حقیقت یا جرات', 'تمام بازی', 'بازی تمام', 'لغو بازی' ];
    }

    /* ───────────────────────── حالتِ نشست (transient) ───────────────────────── */

    private static function players_key( string $chat_id ): string { return 'grb_td_players_' . $chat_id; }
    private static function target_key( string $chat_id ): string  { return 'grb_td_target_'  . $chat_id; }

    private static function session_open( string $chat_id ): bool {
        return get_transient( self::players_key( $chat_id ) ) !== false;
    }
    private static function get_players( string $chat_id ): array {
        $p = get_transient( self::players_key( $chat_id ) );
        return is_array( $p ) ? $p : [];
    }
    private static function save_players( string $chat_id, array $players ): void {
        set_transient( self::players_key( $chat_id ), $players, 6 * HOUR_IN_SECONDS );
    }

    /* ───────────────────────── هندلرِ گروه ───────────────────────── */

    public static function handle_group( string $chat_id, string $sender_id, string $text, string $button_id, array $msg, array $upd ): bool {
        if ( ! self::is_enabled() ) return false;
        if ( substr( $chat_id, 0, 2 ) !== 'g0' ) return false;

        // ─── کلیکِ دکمه‌ها (اگر کلاینت پشتیبانی کند) ───
        if ( $button_id === 'td:join' )   { self::add_player( $chat_id, $sender_id, self::sender_name( $sender_id, $msg, $upd ) ); return true; }
        if ( $button_id === 'td:begin' )  { self::begin_game( $chat_id ); return true; }
        if ( $button_id === 'td:cancel' ) { self::cancel_game( $chat_id ); return true; }
        if ( $button_id === 'td:next' )   { self::start_round( $chat_id ); return true; }
        if ( $button_id === 'td:truth' || $button_id === 'td:dare' ) {
            return self::on_choice( $chat_id, $sender_id, $button_id === 'td:truth' ? 'truth' : 'dare' );
        }

        $t = trim( $text );
        if ( $t === '' ) return false;

        // ─── شروعِ ثبت‌نام ───
        if ( in_array( $t, self::start_triggers(), true ) ) { self::open_lobby( $chat_id ); return true; }

        // ─── پایان ───
        if ( in_array( $t, self::end_triggers(), true ) ) {
            if ( self::session_open( $chat_id ) || get_transient( self::target_key( $chat_id ) ) !== false ) {
                self::cancel_game( $chat_id ); return true;
            }
            return false;
        }

        // ─── در جریانِ دور: انتخابِ «حقیقت» یا «جرات» توسطِ نفرِ نوبت‌دار ───
        $target = get_transient( self::target_key( $chat_id ) );
        if ( $target !== false && $target !== '' ) {
            if ( $t === 'حقیقت' || $t === '🟢 حقیقت' ) return self::on_choice( $chat_id, $sender_id, 'truth' );
            if ( $t === 'جرات' || $t === 'جرأت' || $t === '🔴 جرات' ) return self::on_choice( $chat_id, $sender_id, 'dare' );
        }

        // ─── نفرِ بعدی ───
        if ( in_array( $t, self::next_triggers(), true ) ) {
            if ( self::session_open( $chat_id ) ) { self::start_round( $chat_id ); return true; }
            return false;
        }

        // ─── شروعِ بازی ───
        if ( in_array( $t, self::begin_triggers(), true ) ) {
            if ( self::session_open( $chat_id ) ) { self::begin_game( $chat_id ); return true; }
            return false;
        }

        // ─── اعلامِ آمادگی ───
        if ( in_array( $t, self::join_triggers(), true ) ) {
            if ( self::session_open( $chat_id ) ) {
                self::add_player( $chat_id, $sender_id, self::sender_name( $sender_id, $msg, $upd ) );
                return true;
            }
            return false;
        }

        return false;
    }

    private static function begin_triggers(): array { return [ 'شروع', 'شروع بازی', 'بریم', 'استارت' ]; }
    private static function next_triggers(): array  { return [ 'بعدی', 'نفر بعدی', 'نفر بعد', 'بعدی!' ]; }

    /* ═══════════════════════ نسخهٔ داخلِ ربات (چت خصوصی) ═══════════════════════ */

    public static function maybe_handle( string $chat_id, string $text, string $button_id, array $msg, array $upd, $user, string $display_name ): bool {
        if ( ! self::is_enabled() ) return false;

        self::tick_rooms(); // پشتیبانِ کرونِ صفِ آنلاین

        // ─── دکمه‌ها ───
        if ( $button_id === 'm:td' || $button_id === 'tdp:menu' ) { self::show_private_menu( $chat_id ); return true; }
        if ( strpos( $button_id, 'tdp:' ) === 0 ) {
            self::handle_button( $chat_id, substr( $button_id, 4 ), $display_name );
            return true;
        }

        $state = is_object( $user ) ? (string) ( $user->state ?? 'idle' ) : 'idle';
        $t     = trim( $text );

        // ─── گرفتنِ نام ───
        if ( $state === 'tdp_name' ) {
            if ( $t === '🔙 بازگشت' || $t === 'بازگشت' || strpos( $t, '/start' ) === 0 ) {
                GRB_Database::set_state( $chat_id, 'idle' ); self::show_private_menu( $chat_id ); return true;
            }
            if ( $t !== '' ) {
                if ( mb_strlen( $t, 'UTF-8' ) < 2 ) { GRB_API::send_message_custom( $chat_id, "اسم خیلی کوتاه است؛ یک اسمِ معتبر بفرست:" ); return true; }
                self::set_name( $chat_id, $t );
                $act = '';
                if ( is_object( $user ) ) { $sd = GRB_Database::get_state_data( $user ); $act = (string) ( $sd['act'] ?? '' ); }
                GRB_Database::set_state( $chat_id, 'idle' );
                if ( $act !== '' ) self::run_action( $chat_id, $act ); else self::show_private_menu( $chat_id );
                return true;
            }
            return true;
        }

        // ─── ورود با کد ───
        if ( $state === 'tdp_code' ) {
            if ( $t === '🔙 بازگشت' || $t === 'بازگشت' || strpos( $t, '/start' ) === 0 ) {
                GRB_Database::set_state( $chat_id, 'idle' ); self::show_private_menu( $chat_id ); return true;
            }
            if ( $t !== '' ) { self::do_join_code( $chat_id, $t ); return true; }
            return true;
        }

        // ─── نوبتِ پاسخ‌دادن (حقیقت/جرات) ───
        if ( $state === 'tdp_turn' ) {
            if ( $t !== '' ) { self::submit_answer( $chat_id, $t ); return true; }
            return true;
        }

        // ─── تریگرِ متنی برای بازکردنِ منو ───
        if ( $button_id === '' && $t !== '' && in_array( $t, self::start_triggers(), true ) ) {
            self::show_private_menu( $chat_id );
            return true;
        }

        return false;
    }

    private static function handle_button( string $chat_id, string $action, string $display_name ): void {
        switch ( $action ) {
            case 'menu':     self::show_private_menu( $chat_id ); return;
            case 'solo':     self::show_solo_menu( $chat_id ); return;
            case 'truth':    self::private_card( $chat_id, 'truth' ); return;
            case 'dare':     self::private_card( $chat_id, 'dare' ); return;
            case 'online':   self::require_name_then( $chat_id, 'online' ); return;
            case 'create':   self::require_name_then( $chat_id, 'create' ); return;
            case 'join':     self::prompt_code( $chat_id ); return;
            case 'start':    self::host_start( $chat_id ); return;
            case 'cancel':   self::cancel_room( $chat_id ); return;
            case 'leave':    self::confirm_leave( $chat_id ); return;
            case 'leaveyes': self::leave( $chat_id ); return;
            case 'leaveno':  GRB_API::send_message_custom( $chat_id, "🎮 باشه، به بازی برگشتیم!" ); return;
            case 'refresh':  self::refresh_panel( $chat_id ); return;
            case 'mtruth':   self::on_mchoice( $chat_id, 'truth' ); return;
            case 'mdare':    self::on_mchoice( $chat_id, 'dare' ); return;
            case 'next':     self::next_round_btn( $chat_id ); return;
            case 'end':      self::end_game_btn( $chat_id ); return;
        }
    }

    /* ───────────────────────── منوها ───────────────────────── */

    private static function show_private_menu( string $chat_id ): void {
        // اگر در اتاق/بازی است، پنل مربوطه را نشان بده
        $rid = self::current_room_id( $chat_id );
        if ( $rid > 0 ) {
            $room = self::get_room( $rid );
            if ( $room && $room['status'] === 'lobby' )    { self::show_lobby_to( $rid, $chat_id ); return; }
            if ( $room && $room['status'] === 'matching' ) { self::show_matching_to( $rid, $chat_id ); return; }
            if ( $room && $room['status'] === 'playing' ) {
                GRB_API::send_message_custom( $chat_id, "🎲 شما در یک بازیِ در جریان هستید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'tdp:leave', '🔴 خروج از بازی' ) ] ] ) );
                return;
            }
        }
        GRB_API::send_message_custom( $chat_id,
            "«🎲 جرات و حقیقت»\n━━━━━━━━━━━━━━\n"
          . "یک نفر انتخاب می‌شود و باید «حقیقت» بگوید یا «جرات» را انجام دهد!\n\n"
          . "🌐 «بازی آنلاین» — با غریبه‌ها؛ منتظر بمان تا هم‌بازی پیدا شود\n"
          . "👥 «بازی با دوستان» — کد بساز و برای دوستانت بفرست\n"
          . "🎯 «تک‌نفره» — فقط برای خودت سؤال/چالش بگیر",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'tdp:online', '🌐 بازی آنلاین' ) ],
                [ GRB_API::inline_button( 'tdp:create', '👥 بازی با دوستان' ), GRB_API::inline_button( 'tdp:join', '🔢 ورود با کد' ) ],
                [ GRB_API::inline_button( 'tdp:solo',   '🎯 تک‌نفره' ) ],
                [ GRB_API::inline_button( 'game:menu',  '🚪 خروج' ) ],
            ] )
        );
    }

    private static function show_solo_menu( string $chat_id ): void {
        GRB_API::send_message_custom( $chat_id,
            "🎯 «جرات و حقیقتِ تک‌نفره»\n━━━━━━━━━━━━━━\n"
          . "یکی را انتخاب کن:\n\n"
          . "🟢 «حقیقت» — یک سؤالِ تصادفی\n"
          . "🔴 «جرات» — یک چالشِ تصادفی",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'tdp:truth', '🟢 حقیقت' ), GRB_API::inline_button( 'tdp:dare', '🔴 جرات' ) ],
                [ GRB_API::inline_button( 'tdp:menu', '🔙 بازگشت' ) ],
            ] )
        );
    }

    private static function private_card( string $chat_id, string $kind ): void {
        if ( $kind === 'truth' ) {
            $q    = self::pick( self::truths() );
            $body = "🟢 «حقیقت»\n━━━━━━━━━━━━━━\n❓ " . $q . "\n\nصادقانه جواب بده! 😇";
        } else {
            $q    = self::pick( self::dares() );
            $body = "🔴 «جرات»\n━━━━━━━━━━━━━━\n🎯 " . $q . "\n\nانجامش بده و ثابت کن جراتِشو داری! 💪";
        }
        GRB_API::send_message_custom( $chat_id, $body, GRB_API::inline_keypad( [
            [ GRB_API::inline_button( 'tdp:truth', '🟢 حقیقت دیگر' ), GRB_API::inline_button( 'tdp:dare', '🔴 جرات دیگر' ) ],
            [ GRB_API::inline_button( 'tdp:menu', '🔙 بازگشت' ) ],
        ] ) );
    }

    /* ───────────────────────── نام ───────────────────────── */

    private static function get_name( string $chat_id ): string {
        $n = class_exists( 'GRB_Database' ) ? (string) GRB_Database::get_user_meta( $chat_id, 'grb_game_name' ) : '';
        return trim( $n );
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
        if ( self::get_name( $chat_id ) !== '' ) { self::run_action( $chat_id, $act ); return; }
        GRB_Database::set_state( $chat_id, 'tdp_name', [ 'act' => $act ] );
        GRB_API::send_message_custom( $chat_id,
            "👋 قبل از شروع، اسمت را بفرست:\n(همین اسم به بقیه‌ی بازیکن‌ها نشان داده می‌شود)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'tdp:menu', '🔙 بازگشت' ) ] ] )
        );
    }
    private static function run_action( string $chat_id, string $act ): void {
        if ( $act === 'create' ) { self::create_room( $chat_id ); return; }
        if ( $act === 'online' ) { self::join_online( $chat_id ); return; }
        if ( strpos( $act, 'join:' ) === 0 ) { self::do_join( $chat_id, substr( $act, 5 ) ); return; }
        self::show_private_menu( $chat_id );
    }

    /* ───────────────────────── دسترسی به اتاق ───────────────────────── */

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
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT p.room_id FROM " . self::players_tbl() . " p
             JOIN " . self::rooms_tbl() . " r ON r.id = p.room_id
             WHERE p.chat_id=%s AND r.status <> 'ended' ORDER BY p.room_id DESC LIMIT 1",
            $chat_id
        ) );
    }
    private static function roster( int $room_id ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM " . self::players_tbl() . " WHERE room_id=%d ORDER BY id ASC", $room_id ), ARRAY_A );
        return is_array( $rows ) ? $rows : [];
    }
    private static function player_in( int $room_id, string $chat_id ): ?array {
        foreach ( self::roster( $room_id ) as $p ) if ( (string) $p['chat_id'] === (string) $chat_id ) return $p;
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

    /* ───────────────────────── بازیِ با دوستان (کد) ───────────────────────── */

    private static function create_room( string $chat_id ): void {
        global $wpdb;
        $rid = self::current_room_id( $chat_id );
        if ( $rid > 0 ) {
            $room = self::get_room( $rid );
            if ( $room && $room['status'] === 'lobby' ) { self::show_lobby_to( $rid, $chat_id ); return; }
        }
        $code = self::gen_code();
        $wpdb->insert( self::rooms_tbl(), [
            'code' => $code, 'host' => $chat_id, 'status' => 'lobby',
            'state' => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%s','%s','%s' ] );
        $room_id = (int) $wpdb->insert_id;
        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id' => $room_id, 'chat_id' => $chat_id, 'name' => $name !== '' ? $name : 'میزبان',
            'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s' ] );
        GRB_Database::set_state( $chat_id, 'tdp_lobby' );
        self::show_lobby_to( $room_id, $chat_id );
    }

    private static function prompt_code( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'tdp_code' );
        GRB_API::send_message_custom( $chat_id,
            "🔢 کدِ اتاقی که از میزبان گرفتی را بفرست:\n(مثل TD7K2P9)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'tdp:menu', '🔙 بازگشت' ) ] ] )
        );
    }
    private static function do_join_code( string $chat_id, string $code ): void {
        $norm = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $code ) );
        if ( $norm === '' ) { GRB_API::send_message_custom( $chat_id, "کد نامعتبر است. دوباره امتحان کن." ); return; }
        self::require_name_then( $chat_id, 'join:' . $norm );
    }
    private static function do_join( string $chat_id, string $code ): void {
        global $wpdb;
        $room = self::get_room_by_code( $code );
        if ( ! $room ) {
            GRB_API::send_message_custom( $chat_id, "❌ اتاقی با این کد پیدا نشد.",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'tdp:join', '🔢 ورود با کد' ) ], [ GRB_API::inline_button( 'tdp:menu', '🔙 بازگشت' ) ] ] ) );
            return;
        }
        $room_id = (int) $room['id'];
        if ( $room['status'] !== 'lobby' ) { GRB_API::send_message_custom( $chat_id, "⛔ این بازی شروع شده و دیگر نمی‌توان وارد شد." ); return; }
        if ( self::player_in( $room_id, $chat_id ) ) { GRB_Database::set_state( $chat_id, 'tdp_lobby' ); self::show_lobby_to( $room_id, $chat_id ); return; }
        if ( count( self::roster( $room_id ) ) >= self::MAX_PLAYERS ) { GRB_API::send_message_custom( $chat_id, "🚫 ظرفیتِ اتاق پر است." ); return; }

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id' => $room_id, 'chat_id' => $chat_id, 'name' => $name !== '' ? $name : 'بازیکن',
            'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s' ] );
        GRB_Database::set_state( $chat_id, 'tdp_lobby' );
        self::broadcast( $room_id, "✅ «" . ( $name !== '' ? $name : 'بازیکن' ) . "» وارد بازی شد.", null, $chat_id );
        self::refresh_lobby_all( $room_id );
    }

    private static function refresh_lobby_all( int $room_id ): void {
        foreach ( self::roster( $room_id ) as $p ) self::show_lobby_to( $room_id, (string) $p['chat_id'] );
    }
    private static function show_lobby_to( int $room_id, string $chat_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $players = self::roster( $room_id );
        $n = count( $players );
        $is_host = ( (string) $room['host'] === (string) $chat_id );
        $list = ''; $i = 1;
        foreach ( $players as $p ) {
            $tag = ( (string) $p['chat_id'] === (string) $room['host'] ) ? ' 👑' : '';
            $list .= self::fa_num( $i ) . ". " . $p['name'] . $tag . "\n"; $i++;
        }
        $txt = "«🎲 لابیِ جرات و حقیقت»\n━━━━━━━━━━━━━━\n"
             . "🔢 کدِ اتاق: [" . $room['code'] . "]\n"
             . "👥 بازیکن‌ها (" . self::fa_num( $n ) . "/" . self::fa_num( self::MAX_PLAYERS ) . "):\n" . $list . "\n";
        $rows = [];
        if ( $is_host ) {
            if ( $n >= self::MIN_PLAYERS ) $rows[] = [ GRB_API::inline_button( 'tdp:start', '🚀 شروع بازی' ) ];
            else $txt .= "⏳ برای شروع حداقل «" . self::fa_num( self::MIN_PLAYERS ) . "» نفر لازم است.\n";
            $rows[] = [ GRB_API::inline_button( 'tdp:cancel', '🚫 لغو اتاق' ) ];
        } else {
            $txt .= "⏳ منتظرِ شروعِ بازی توسطِ میزبان بمان…";
            $rows[] = [ GRB_API::inline_button( 'tdp:leave', '🚪 خروج' ) ];
        }
        GRB_API::send_message_custom( $chat_id, $txt, GRB_API::inline_keypad( $rows ) );
    }

    private static function host_start( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_private_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'lobby' ) return;
        if ( (string) $room['host'] !== (string) $chat_id ) { GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند بازی را شروع کند." ); return; }
        if ( count( self::roster( $room_id ) ) < self::MIN_PLAYERS ) { GRB_API::send_message_custom( $chat_id, "حداقل «" . self::fa_num( self::MIN_PLAYERS ) . "» نفر لازم است." ); return; }
        self::launch_game( $room_id );
    }
    private static function cancel_room( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_private_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room ) { GRB_Database::set_state( $chat_id, 'idle' ); return; }
        if ( $room['status'] !== 'lobby' ) { GRB_API::send_message_custom( $chat_id, "این اتاق قابلِ لغو نیست." ); return; }
        if ( (string) $room['host'] !== (string) $chat_id ) { GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند اتاق را لغو کند." ); return; }
        self::broadcast( $room_id, "🚫 میزبان اتاق را لغو کرد.", null, $chat_id );
        self::destroy_room( $room_id, true );
        self::open_hub_safe( $chat_id );
    }

    /* ───────────────────────── بازیِ آنلاین (صف) ───────────────────────── */

    private static function get_or_make_matching_room(): int {
        global $wpdb;
        $rid = (int) $wpdb->get_var( "SELECT id FROM " . self::rooms_tbl() . " WHERE status='matching' ORDER BY id DESC LIMIT 1" );
        if ( $rid > 0 ) return $rid;
        $code = self::gen_code();
        $wpdb->insert( self::rooms_tbl(), [
            'code' => $code, 'host' => '@online', 'status' => 'matching',
            'state' => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%s','%s','%s' ] );
        return (int) $wpdb->insert_id;
    }
    private static function join_online( string $chat_id ): void {
        global $wpdb;
        $cur = self::current_room_id( $chat_id );
        if ( $cur > 0 ) {
            $room = self::get_room( $cur );
            if ( $room && $room['status'] === 'matching' ) { self::show_matching_to( $cur, $chat_id ); return; }
            if ( $room && $room['status'] === 'lobby' )    { self::show_lobby_to( $cur, $chat_id ); return; }
            if ( $room && $room['status'] !== 'ended' ) { GRB_API::send_message_custom( $chat_id, "🎲 شما همین حالا در یک بازی هستید." ); return; }
        }
        $room_id = self::get_or_make_matching_room();
        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id' => $room_id, 'chat_id' => $chat_id, 'name' => $name !== '' ? $name : 'بازیکن',
            'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s' ] );
        GRB_Database::set_state( $chat_id, 'tdp_lobby' );
        $jn = $name !== '' ? $name : 'بازیکن';
        self::broadcast( $room_id, "🌐 «" . $jn . "» به صفِ آنلاین پیوست.", null, $chat_id );

        $n = count( self::roster( $room_id ) );
        if ( $n >= self::MAX_PLAYERS ) { self::start_online( $room_id ); return; }
        if ( $n >= self::MIN_PLAYERS ) {
            self::arm_deadline( $room_id, self::T_MATCH );
            self::broadcast( $room_id, "✅ به حدِنصاب رسیدیم! بازی تا «" . self::fa_num( self::T_MATCH ) . " ثانیه» دیگر شروع می‌شود." );
        }
        self::refresh_matching_all( $room_id );
    }
    private static function refresh_matching_all( int $room_id ): void {
        foreach ( self::roster( $room_id ) as $p ) self::show_matching_to( $room_id, (string) $p['chat_id'] );
    }
    private static function show_matching_to( int $room_id, string $chat_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'matching' ) { self::show_private_menu( $chat_id ); return; }
        $players = self::roster( $room_id ); $n = count( $players );
        $list = ''; $i = 1;
        foreach ( $players as $p ) { $list .= self::fa_num( $i ) . ". " . $p['name'] . "\n"; $i++; }
        $txt = "«🌐 بازیِ آنلاینِ جرات و حقیقت»\n━━━━━━━━━━━━━━\n"
             . "👥 بازیکنانِ آماده (" . self::fa_num( $n ) . "/" . self::fa_num( self::MAX_PLAYERS ) . "):\n" . $list . "\n";
        if ( $n < self::MIN_PLAYERS ) $txt .= "⏳ منتظرِ هم‌بازی…";
        else $txt .= "✅ به‌زودی به‌صورت خودکار شروع می‌شود.";
        self::send_to( $chat_id, $txt, GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'tdp:leave', '🚪 خروج از صف' ) ] ] ) );
    }
    private static function start_online( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'matching' ) return;
        $players = self::roster( $room_id );
        if ( count( $players ) < self::MIN_PLAYERS ) { self::clear_deadline( $room_id ); return; }
        self::update_room( $room_id, [ 'host' => (string) $players[0]['chat_id'] ] );
        self::launch_game( $room_id );
    }

    /* ─── تایمرِ صف ─── */
    private static function arm_deadline( int $room_id, int $secs ): void {
        $room = self::get_room( $room_id ); if ( ! $room ) return;
        $state = self::get_state( $room ); $dl = time() + $secs; $state['deadline'] = $dl;
        self::save_state( $room_id, $state );
        if ( function_exists( 'wp_schedule_single_event' ) ) wp_schedule_single_event( max( time() + 1, $dl + 1 ), 'grb_td_tick', [ (int) $dl ] );
    }
    private static function clear_deadline( int $room_id ): void {
        $room = self::get_room( $room_id ); if ( ! $room ) return;
        $state = self::get_state( $room );
        if ( isset( $state['deadline'] ) ) { $state['deadline'] = 0; self::save_state( $room_id, $state ); }
    }
    public static function tick_rooms(): void {
        global $wpdb;
        $now = time();
        $rows = $wpdb->get_results( "SELECT id, state FROM " . self::rooms_tbl() . " WHERE status='matching'", ARRAY_A );
        foreach ( (array) $rows as $r ) {
            $st = json_decode( (string) $r['state'], true );
            $dl = is_array( $st ) ? (int) ( $st['deadline'] ?? 0 ) : 0;
            if ( $dl > 0 && $dl <= $now ) {
                $rid = (int) $r['id'];
                if ( count( self::roster( $rid ) ) >= self::MIN_PLAYERS ) self::start_online( $rid );
                else self::clear_deadline( $rid );
            }
        }
    }

    /* ───────────────────────── گردشِ بازی ───────────────────────── */

    private static function launch_game( int $room_id ): void {
        self::update_room( $room_id, [ 'status' => 'playing' ] );
        foreach ( self::roster( $room_id ) as $p ) GRB_Database::set_state( (string) $p['chat_id'], 'tdp_play' );
        self::broadcast( $room_id, "🎮 «بازی شروع شد!»\nهر دور یک نفر انتخاب می‌شود تا حقیقت بگوید یا جرات کند." );
        self::mp_start_round( $room_id );
    }
    private static function mp_start_round( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'playing' ) return;
        $players = self::roster( $room_id );
        if ( count( $players ) < self::MIN_PLAYERS ) { self::finish_game( $room_id, "👥 بازیکنانِ کافی نماند؛ بازی پایان یافت." ); return; }

        $idx    = random_int( 0, count( $players ) - 1 );
        $target = (string) $players[ $idx ]['chat_id'];
        $tname  = (string) $players[ $idx ]['name'];

        $state = self::get_state( $room );
        $state['target'] = $target;
        $state['phase']  = 'choose';
        self::save_state( $room_id, $state );

        foreach ( $players as $p ) {
            $cid = (string) $p['chat_id'];
            GRB_Database::set_state( $cid, 'tdp_play' );
            if ( $cid === $target ) {
                self::send_to( $cid, "🎯 «نوبتِ توست!»\n━━━━━━━━━━━━━━\nحقیقت می‌گی یا جرات؟ 😏",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'tdp:mtruth', '🟢 حقیقت' ), GRB_API::inline_button( 'tdp:mdare', '🔴 جرات' ) ] ] ) );
            } else {
                self::send_to( $cid, "🎯 نوبتِ «" . $tname . "» است…\n⏳ منتظر بمان تا انتخاب کند." );
            }
        }
    }
    private static function on_mchoice( string $chat_id, string $kind ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'playing' ) return;
        $state = self::get_state( $room );
        if ( (string) ( $state['target'] ?? '' ) !== (string) $chat_id ) return; // فقط نفرِ نوبت‌دار
        if ( ( $state['phase'] ?? '' ) !== 'choose' ) return;

        $prompt = $kind === 'truth' ? self::pick( self::truths() ) : self::pick( self::dares() );
        $state['phase']  = 'answer';
        $state['kind']   = $kind;
        $state['prompt'] = $prompt;
        self::save_state( $room_id, $state );

        $me = self::player_in( $room_id, $chat_id );
        $myname = $me ? (string) $me['name'] : 'بازیکن';
        GRB_Database::set_state( $chat_id, 'tdp_turn' );

        if ( $kind === 'truth' ) {
            self::send_to( $chat_id, "🟢 «حقیقت»\n━━━━━━━━━━━━━━\n❓ " . $prompt . "\n\n✍️ جوابت را بنویس و بفرست تا برای همه نمایش داده شود." );
            self::broadcast( $room_id, "🟢 «" . $myname . "» حقیقت را انتخاب کرد:\n❓ " . $prompt . "\n⏳ منتظرِ پاسخ…", null, $chat_id );
        } else {
            self::send_to( $chat_id, "🔴 «جرات»\n━━━━━━━━━━━━━━\n🎯 " . $prompt . "\n\n✍️ بعد از انجامش، یک توضیح/گزارش بنویس و بفرست." );
            self::broadcast( $room_id, "🔴 «" . $myname . "» جرات را انتخاب کرد:\n🎯 " . $prompt . "\n⏳ منتظرِ گزارش…", null, $chat_id );
        }
    }
    private static function submit_answer( string $chat_id, string $text ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'playing' ) { GRB_Database::set_state( $chat_id, 'idle' ); return; }
        $state = self::get_state( $room );
        if ( (string) ( $state['target'] ?? '' ) !== (string) $chat_id || ( $state['phase'] ?? '' ) !== 'answer' ) {
            GRB_Database::set_state( $chat_id, 'tdp_play' ); return;
        }
        $me = self::player_in( $room_id, $chat_id );
        $myname = $me ? (string) $me['name'] : 'بازیکن';
        $kind = (string) ( $state['kind'] ?? 'truth' );

        // پاکسازیِ فاز
        $state['phase'] = 'done';
        self::save_state( $room_id, $state );
        GRB_Database::set_state( $chat_id, 'tdp_play' );

        $head = $kind === 'truth' ? "💬 «" . $myname . "» پاسخ داد:" : "✅ «" . $myname . "» انجام داد:";
        self::broadcast( $room_id, $head . "\n" . $text, GRB_API::inline_keypad( [
            [ GRB_API::inline_button( 'tdp:next', '🎲 نفرِ بعدی' ) ],
            [ GRB_API::inline_button( 'tdp:end', '🛑 پایانِ بازی' ) ],
        ] ) );
    }
    private static function next_round_btn( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_private_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'playing' ) return;
        self::mp_start_round( $room_id );
    }
    private static function end_game_btn( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_private_menu( $chat_id ); return; }
        self::finish_game( $room_id, "🛑 بازی پایان یافت. ممنون که بازی کردی!" );
    }
    private static function finish_game( int $room_id, string $msg ): void {
        $players = self::roster( $room_id );
        self::update_room( $room_id, [ 'status' => 'ended' ] );
        foreach ( $players as $p ) {
            $cid = (string) $p['chat_id'];
            GRB_Database::set_state( $cid, 'idle' );
            self::send_to( $cid, $msg );
            self::open_hub_safe( $cid );
        }
        self::destroy_room( $room_id, false );
    }

    /* ───────────────────────── خروج ───────────────────────── */

    private static function confirm_leave( string $chat_id ): void {
        GRB_API::send_message_custom( $chat_id,
            "«🔴 خروج از بازی»\n━━━━━━━━━━━━━━\nمطمئنی می‌خواهی بازی را ترک کنی؟",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'tdp:leaveyes', '✅ بله، خروج' ), GRB_API::inline_button( 'tdp:leaveno', '↩️ نه، ادامه' ) ] ] )
        );
    }
    private static function leave( string $chat_id, bool $silent = false ): void {
        global $wpdb;
        $room_id = self::current_room_id( $chat_id );
        GRB_Database::set_state( $chat_id, 'idle' );
        if ( $room_id <= 0 ) { if ( ! $silent ) self::open_hub_safe( $chat_id ); return; }
        $room = self::get_room( $room_id );
        $me = self::player_in( $room_id, $chat_id );
        $myname = $me ? (string) $me['name'] : 'بازیکن';

        $wpdb->delete( self::players_tbl(), [ 'room_id' => $room_id, 'chat_id' => $chat_id ] );
        if ( ! $silent ) self::open_hub_safe( $chat_id );

        if ( ! $room ) return;

        $remaining = self::roster( $room_id );
        if ( empty( $remaining ) ) { self::destroy_room( $room_id, false ); return; }

        // اگر نفرِ نوبت‌دار رفت، دور را از نو بچین
        $state = self::get_state( $room );
        $was_target = ( (string) ( $state['target'] ?? '' ) === (string) $chat_id );

        if ( $room['status'] === 'playing' ) {
            self::broadcast( $room_id, "👋 «" . $myname . "» از بازی خارج شد." );
            if ( count( $remaining ) < self::MIN_PLAYERS ) { self::finish_game( $room_id, "👥 بازیکنانِ کافی نماند؛ بازی پایان یافت." ); return; }
            if ( $was_target ) self::mp_start_round( $room_id );
            return;
        }

        // لابی/صف
        self::broadcast( $room_id, "👋 «" . $myname . "» خارج شد." );
        if ( $room['status'] === 'lobby' && (string) $room['host'] === (string) $chat_id ) {
            self::broadcast( $room_id, "🚫 میزبان رفت؛ اتاق لغو شد." );
            self::destroy_room( $room_id, true );
            return;
        }
        if ( $room['status'] === 'matching' ) self::refresh_matching_all( $room_id );
        else self::refresh_lobby_all( $room_id );
    }
    private static function refresh_panel( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_private_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( $room && $room['status'] === 'matching' ) { self::show_matching_to( $room_id, $chat_id ); return; }
        if ( $room && $room['status'] === 'lobby' )    { self::show_lobby_to( $room_id, $chat_id ); return; }
        self::show_private_menu( $chat_id );
    }
    private static function destroy_room( int $room_id, bool $reset_states = false ): void {
        global $wpdb;
        if ( $reset_states ) foreach ( self::roster( $room_id ) as $p ) GRB_Database::set_state( (string) $p['chat_id'], 'idle' );
        $wpdb->delete( self::players_tbl(), [ 'room_id' => $room_id ] );
        $wpdb->delete( self::rooms_tbl(), [ 'id' => $room_id ] );
    }

    /* ───────────────────────── ابزارها ───────────────────────── */

    private static function open_hub_safe( string $chat_id ): void {
        if ( class_exists( 'GRB_Games' ) ) GRB_Games::open_hub( $chat_id );
        else self::show_private_menu( $chat_id );
    }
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
            $code = 'TD';
            for ( $i = 0; $i < 5; $i++ ) $code .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . self::rooms_tbl() . " WHERE code=%s LIMIT 1", $code ) );
        } while ( $exists );
        return $code;
    }

    private static function open_lobby( string $chat_id ): void {
        self::save_players( $chat_id, [] );                 // شروعِ یک نشستِ تازه
        delete_transient( self::target_key( $chat_id ) );

        self::send( $chat_id,
            "🎯 «حقیقت یا جرات»\n━━━━━━━━━━━━━━\n"
          . "بازی شروع شد! هر کس می‌خواهد بازی کند، کلمهٔ «بازی» را بفرستد.\n\n"
          . "▫️ پیوستن: «بازی» یا «می‌خوام بازی کنم»\n"
          . "▫️ وقتی همه آماده شدند، یک نفر «شروع» را بفرستد.\n"
          . "▫️ پایان: «پایان»"
        );
    }

    private static function add_player( string $chat_id, string $guid, string $name ): void {
        if ( $guid === '' ) return;

        // اگر هنوز نشستی باز نشده، یک نشستِ تازه باز کن
        if ( ! self::session_open( $chat_id ) ) {
            self::save_players( $chat_id, [] );
        }

        $players = self::get_players( $chat_id );

        // جلوگیری از ثبتِ تکراری
        foreach ( array_keys( $players ) as $g ) {
            if ( self::guid_match( (string) $g, $guid ) ) return;
        }

        $name = self::clean_name( $name );
        if ( $name === '' ) $name = 'بازیکن';

        $players[ $guid ] = $name;
        self::save_players( $chat_id, $players );

        self::send( $chat_id, "✅ «" . $name . "» به بازی پیوست. (تعدادِ بازیکنان: " . self::fa_num( count( $players ) ) . ")" );
    }

    private static function begin_game( string $chat_id ): void {
        $players = self::get_players( $chat_id );
        if ( count( $players ) < 2 ) {
            self::send( $chat_id,
                "⛔ برای شروع، حداقل «۲ نفر» باید اعلامِ آمادگی کنند.\n"
              . "با «می‌خوام بازی کنم» به بازی بپیوندید."
            );
            return;
        }

        $names = implode( '، ', array_values( $players ) );
        self::send( $chat_id,
            "🎮 «بازی شروع شد»\n━━━━━━━━━━━━━━\n"
          . "👥 بازیکنان: " . $names . "\n\n"
          . "حالا قرعه می‌اندازم… 🎲"
        );
        self::start_round( $chat_id );
    }

    private static function cancel_game( string $chat_id ): void {
        delete_transient( self::players_key( $chat_id ) );
        delete_transient( self::target_key( $chat_id ) );
        self::send( $chat_id, "🛑 بازیِ «حقیقت یا جرات» پایان یافت.\nبرای بازیِ دوباره «حقیقت یا جرات» را بفرستید." );
    }

    /* ───────────────────────── دور ───────────────────────── */

    private static function start_round( string $chat_id ): void {
        $players = self::get_players( $chat_id );
        if ( count( $players ) < 1 ) {
            self::send( $chat_id, "ℹ️ هنوز کسی اعلامِ آمادگی نکرده. «حقیقت یا جرات» را بفرستید تا ثبت‌نام شروع شود." );
            return;
        }

        $guid = (string) array_rand( $players );
        $name = (string) $players[ $guid ];
        set_transient( self::target_key( $chat_id ), $guid, 6 * HOUR_IN_SECONDS );

        self::send( $chat_id,
            "🎯 «نوبتِ بازی»\n━━━━━━━━━━━━━━\n"
          . "👤 نوبتِ «" . $name . "» است!\n\n"
          . "حقیقت رو می‌گی یا جراتِت رو نشون می‌دی؟ 😏\n"
          . "«" . $name . "» باید یکی از این دو را بفرستد:\n"
          . "🟢 «حقیقت»   یا   🔴 «جرات»\n"
          . "(فقط همین نفر می‌تواند انتخاب کند)"
        );
    }

    private static function on_choice( string $chat_id, string $sender_id, string $kind ): bool {
        $target = (string) get_transient( self::target_key( $chat_id ) );
        if ( $target === '' ) return true;                       // دوری در جریان نیست
        if ( ! self::guid_match( $sender_id, $target ) ) return true; // کلیکِ غیرِ نوبت‌دار نادیده گرفته می‌شود

        delete_transient( self::target_key( $chat_id ) );

        if ( $kind === 'truth' ) {
            $q    = self::pick( self::truths() );
            $body = "🟢 «حقیقت»\n━━━━━━━━━━━━━━\n❓ " . $q . "\n\nصادقانه جواب بده! 😇";
        } else {
            $q    = self::pick( self::dares() );
            $body = "🔴 «جرات»\n━━━━━━━━━━━━━━\n🎯 " . $q . "\n\nانجامش بده و ثابت کن جراتِشو داری! 💪";
        }

        self::send( $chat_id, $body . "\n\n▫️ بعد از جواب: «بعدی» برای نفرِ بعد — «پایان» برای اتمام." );

        return true;
    }

    /* ───────────────────────── نامِ فرستنده ───────────────────────── */

    private static function sender_name( string $guid, array $msg, array $upd ): string {
        $n = trim( (string) ( $msg['first_name'] ?? $msg['sender_first_name'] ?? $upd['first_name'] ?? '' ) );

        if ( $n === '' && $guid !== '' ) {
            global $wpdb;
            $tbl = $wpdb->prefix . 'grb_group_members';
            $r   = $wpdb->get_var( $wpdb->prepare(
                "SELECT first_name FROM {$tbl} WHERE user_guid=%s AND first_name<>'' ORDER BY last_seen DESC LIMIT 1",
                $guid
            ) );
            if ( $r ) $n = (string) $r;
        }

        return $n;
    }

    /* ───────────────────────── کمک‌ها ───────────────────────── */

    /** نامِ نمایشی را از نشانه‌های فرمت پاک می‌کند تا متنِ خروجی به‌هم نریزد */
    private static function clean_name( string $name ): string {
        $name = trim( $name );
        $name = strtr( $name, [ '«'=>'', '»'=>'', '('=>'', ')'=>'', '{'=>'', '}'=>'', '['=>'', ']'=>'' ] );
        return mb_substr( $name, 0, 60, 'UTF-8' );
    }

    /** تطبیقِ شناسه‌ها (با احتیاطِ ۸ کاراکترِ اولِ روبیکا) */
    private static function guid_match( string $a, string $b ): bool {
        if ( $a === '' || $b === '' ) return false;
        if ( $a === $b ) return true;
        return substr( $a, 0, 8 ) === substr( $b, 0, 8 );
    }

    private static function pick( array $arr ): string {
        if ( empty( $arr ) ) return '';
        return (string) $arr[ array_rand( $arr ) ];
    }

    private static function fa_num( $n ): string {
        return strtr( (string) $n, [ '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹' ] );
    }

    /* ───────── ارسال (با فرمت + دکمهٔ شیشه‌ای، بدونِ کیبوردِ پایین) ───────── */

    private static function send( string $chat_id, string $text, ?array $inline = null ): void {
        list( $clean, $parts ) = GRB_API::parse_custom_format( $text );
        $body = [
            'chat_id'              => $chat_id,
            'text'                 => $clean,
            'disable_notification' => false,
        ];
        if ( ! empty( $parts ) ) $body['metadata'] = [ 'meta_data_parts' => $parts ];
        if ( $inline )           $body['inline_keypad'] = $inline;

        $res = GRB_API::send_raw( 'sendMessage', $body );
        if ( empty( $res['ok'] ) && ! empty( $parts ) ) {
            unset( $body['metadata'] );
            GRB_API::send_raw( 'sendMessage', $body );
        }
    }

    /* ───────────────────────── بانکِ سؤال (حقیقت) ───────────────────────── */

    private static function truths(): array {
        return [
            'آخرین باری که دروغ گفتی کِی بود و دربارهٔ چی بود؟',
            'بزرگ‌ترین ترسِ زندگی‌ات چیست؟',
            'یک رازِ کوچک که تا حالا به کسی نگفتی بگو.',
            'خجالت‌آورترین لحظهٔ زندگی‌ات چه بود؟',
            'اگر یک روز نامرئی می‌شدی اولین کاری که می‌کردی چه بود؟',
            'بدترین عادتِ خودت چیست؟',
            'آخرین باری که گریه کردی برای چی بود؟',
            'یک چیز که دوست داری در خودت تغییر بدهی چیست؟',
            'بزرگ‌ترین آرزویت چیست؟',
            'تا حالا چیزی دزدیده‌ای؟ هرچند کوچک.',
            'اگر فقط یک نفر در این گروه را می‌توانستی نگه داری، کی بود؟',
            'بیشترین پولی که تا حالا یک‌جا خرج کرده‌ای برای چی بود؟',
            'یک کاری که از انجامش پشیمانی چیست؟',
            'تا حالا عاشق شده‌ای؟ راستش را بگو.',
            'اگر می‌توانستی به گذشته برگردی کدام تصمیمت را عوض می‌کردی؟',
            'مسخره‌ترین چیزی که از آن می‌ترسی چیست؟',
            'آخرین باری که خیلی خندیدی برای چه بود؟',
            'چه چیزی در موردِ خودت را دوست داری بقیه بدانند؟',
            'بزرگ‌ترین دستاوردی که بهش افتخار می‌کنی چیست؟',
            'اگر یک میلیارد تومان داشتی اولین خریدت چه بود؟',
            'یک عادت در دیگران که اعصابت را خرد می‌کند چیست؟',
            'تا حالا شده وانمود کنی حالت خوب است در حالی که نبود؟',
            'کدام آهنگ را بیشتر از همه گوش می‌دهی؟',
            'یک استعدادِ پنهان که کسی ازش خبر ندارد چیست؟',
            'اگر اسمت را می‌توانستی عوض کنی چه می‌گذاشتی؟',
        ];
    }

    /* ───────────────────────── بانکِ چالش (جرات) ───────────────────────── */

    private static function dares(): array {
        return [
            'یک پیامِ صوتیِ ۱۰ ثانیه‌ای بفرست و یک آهنگ بخوان.',
            'یک عکس از کارِ همین لحظه‌ات بفرست.',
            'یک جملهٔ خنده‌دار به زبانِ یک شخصیتِ کارتونی بگو.',
            'به آخرین نفری که باهاش چت کردی بگو سلام و اسکرین بفرست.',
            'یک ادای صدای حیوان ضبط کن و بفرست.',
            'پنج تا ایموجی بفرست که حالِ الانت را نشان بدهد.',
            'یک شعر یا ترانهٔ کوتاه فی‌البداهه بساز و بنویس.',
            'عکسِ پروفایلت را برای ۱۰ دقیقه به یک ایموجی تغییر بده.',
            'یک خاطرهٔ بامزه از دوران مدرسه تعریف کن.',
            'به یکی از اعضای گروه یک تعریفِ صادقانه بگو.',
            'یک لطیفه بگو؛ اگر کسی نخندید یک لطیفهٔ دیگر!',
            'سه کلمه بگو که خودت را باهاشان توصیف می‌کنی.',
            'یک عکس از نزدیک‌ترین شیء سمتِ راستت بفرست.',
            'با چشمِ بسته یک جمله تایپ کن و همان‌طور که شد بفرست.',
            'یک تقلید از طرزِ حرف زدنِ یک نفر معروف بنویس.',
            'یک پیامِ انگیزشی برای کلِ گروه بنویس.',
            'اسم سه نفر را بگو که بهشان اعتماد داری.',
            'یک عکسِ خنده‌دار از گالری‌ات بفرست.',
            'یک کارِ خوب که این هفته انجام دادی را تعریف کن.',
            'یک حقیقتِ علمیِ جالب که می‌دانی برای گروه بنویس.',
            'تا ده بشمار ولی به‌جای عددها ایموجی بفرست.',
            'یک نقاشیِ سادهٔ ایموجی بکش؛ مثلاً با چند ایموجی یک صورت بساز.',
            'یک جملهٔ تبلیغاتی برای خودت بنویس انگار یک محصولی!',
            'یک صدای زنگِ گوشی‌ات را با دهان تقلید کن و ضبط بفرست.',
            'یک کلمه را بگو و بقیه باید حدس بزنند چرا انتخابش کردی.',
        ];
    }
}
