<?php
/**
 * GRB_WordBattle — بازی «نبرد کلمات» (زنجیرهٔ کلمات با موضوعِ انتخابی)
 *
 * بازیِ دونفره؛ هر راند یک «موضوع» انتخاب می‌شود (اسم/شهر/کشور/اشیاء) و
 * بازیکن‌ها نوبتی کلمه می‌گویند به‌طوری‌که هر کلمه با «آخرین حرفِ» کلمهٔ قبلی شروع
 * شود و داخلِ همان موضوع باشد و تکراری نباشد. هرکس قانون را بشکند یا زمانش تمام
 * شود، آن راند را می‌بازد. پس از چند راند، برندهٔ کلی بر اساسِ تعدادِ بردها معلوم می‌شود.
 *
 * حالت‌ها:
 *   • 🤖 با ربات (solo) — همین‌الان شروع کن؛ ربات از بانکِ کلمات بازی می‌کند.
 *   • 👥 با دوستان (friend) — کد بساز و برای دوستت بفرست.
 *   • 🎲 حریف تصادفی (online) — تا پیدا شدنِ یک حریفِ دیگر در صف بمان.
 *
 * مثلِ سایر بازی‌ها relay و استپ‌محور است؛ فازها هم با کنش و هم با تایمرِ پشتیبان جلو می‌روند.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_WordBattle {

    const OPT_ENABLED  = 'grb_wordbattle_enabled';
    const OPT_DB_READY = 'grb_wordbattle_db_ready';

    const T_TURN  = 60;   // مهلتِ هر نوبت برای گفتنِ کلمه (ثانیه)
    const T_MATCH = 45;   // شمارشِ معکوسِ شروعِ آنلاین (در عمل با رسیدنِ نفرِ دوم فوراً شروع می‌شود)
    const ONLINE_TTL = 900;
    const ROUNDS = 2;             // هر بازی دقیقاً ۲ راند
    const TURNS_PER_ROUND = 10;   // هر راند ۱۰ نوبت (کلمه)

    const WORD_MAXLEN = 30;

    /* ───────────────────────── فعال‌بودن و نصب ───────────────────────── */

    public static function is_enabled(): bool {
        return get_option( self::OPT_ENABLED, '1' ) !== '0';
    }

    public static function init(): void {
        if ( get_option( self::OPT_DB_READY ) !== GRB_VERSION ) {
            self::install_tables();
            update_option( self::OPT_DB_READY, GRB_VERSION );
        }
        add_action( 'grb_wb_cleanup', [ __CLASS__, 'cron_cleanup' ] );
        if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'grb_wb_cleanup' ) ) {
            wp_schedule_event( time() + 1200, 'hourly', 'grb_wb_cleanup' );
        }
        add_action( 'grb_wb_tick', [ __CLASS__, 'tick_rooms' ] );
        add_action( 'grb_wbg_tick', [ __CLASS__, 'g_tick' ], 10, 2 );
    }

    private static function rooms_tbl(): string { global $wpdb; return $wpdb->prefix . 'grb_wb_rooms'; }
    private static function players_tbl(): string { global $wpdb; return $wpdb->prefix . 'grb_wb_players'; }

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

    /* ───────────────────────── نامِ بازیکن (مشترک با بازی‌ها) ───────────── */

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
        GRB_Database::set_state( $chat_id, 'wb_name', [ 'act' => $act ] );
        GRB_API::send_message_custom( $chat_id,
            "👋 قبل از شروعِ نبرد کلمات، اسمت را بفرست:\n(همین اسم به حریف نشان داده می‌شود)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'wb:menu', '🔙 بازگشت' ) ] ] )
        );
    }
    private static function run_action( string $chat_id, string $act ): void {
        if ( $act === 'solo' )   { self::start_solo( $chat_id ); return; }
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
    private static function default_settings( string $mode = 'p2p' ): array {
        return [ 'mode' => $mode, 'rounds' => self::ROUNDS ];
    }
    private static function get_settings( array $room ): array {
        $d = json_decode( (string) ( $room['settings'] ?? '' ), true );
        if ( ! is_array( $d ) ) $d = self::default_settings();
        if ( empty( $d['mode'] ) ) $d['mode'] = 'p2p';
        $d['rounds'] = self::ROUNDS; // ثابت: ۲ راند
        return $d;
    }
    private static function save_settings( int $room_id, array $settings ): void {
        self::update_room( $room_id, [ 'settings' => wp_json_encode( $settings, JSON_UNESCAPED_UNICODE ) ] );
    }

    /* ───────────────────────── تایمر/تیک ───────────────────────── */

    private static function schedule_tick( int $deadline ): void {
        if ( ! function_exists( 'wp_schedule_single_event' ) ) return;
        $when = max( time() + 1, $deadline + 1 );
        wp_schedule_single_event( $when, 'grb_wb_tick', [ (int) $deadline ] );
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
        if ( isset( $state['deadline'] ) ) { $state['deadline'] = 0; self::save_state( $room_id, $state ); }
    }

    public static function tick_rooms(): void {
        global $wpdb;
        $now  = time();
        $rows = $wpdb->get_results(
            "SELECT id, status, state FROM " . self::rooms_tbl()
          . " WHERE status IN ('play','matching')", ARRAY_A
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

        if ( $expected === 'matching' ) { self::matching_deadline( $room_id ); return; }
        if ( $expected === 'play' ) {
            // فقط در فازِ زنجیره تایمر معنی دارد
            if ( ( $state['phase'] ?? '' ) === 'chain' ) {
                self::on_timeout( $room_id );
            }
        }
    }

    /* ───────────────────────── کیبوردِ متنی ───────────────────────── */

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
    private static function clear_kp_all( int $room_id ): void {
        foreach ( self::roster( $room_id ) as $p ) {
            GRB_API::forget_text_buttons( (string) $p['chat_id'] );
        }
    }

    /* ───────────────────────── روتر اصلی ───────────────────────── */

    public static function maybe_handle( string $chat_id, string $text, string $button_id, array $msg, array $upd, $user, string $display_name ): bool {
        if ( ! self::is_enabled() ) return false;
        self::tick_rooms();

        if ( $button_id === 'm:wordbattle' || $button_id === 'wb:menu' ) { self::show_menu( $chat_id ); return true; }
        if ( strpos( $button_id, 'wb:' ) === 0 ) {
            self::handle_button( $chat_id, substr( $button_id, 3 ), $display_name );
            return true;
        }

        $state = is_object( $user ) ? (string) ( $user->state ?? 'idle' ) : 'idle';
        $t     = trim( $text );

        if ( $state === 'wb_name' ) {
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

        if ( $state === 'wb_code' ) {
            if ( $t === '🔴 انصراف' || $t === 'انصراف' || strpos( $t, '/start' ) === 0 ) {
                GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return true;
            }
            if ( $t !== '' ) { self::join_by_code( $chat_id, $t, $display_name ); return true; }
            return true;
        }

        if ( $state === 'wb_lobby' || $state === 'wb_play' ) {
            $room_id = self::current_room_id( $chat_id );
            if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); return false; }

            if ( $t !== '' && strpos( $t, '/start' ) === 0 ) { self::leave( $chat_id, true ); return false; }

            if ( $button_id !== '' && strpos( $button_id, 'wb:' ) !== 0 ) {
                GRB_API::send_message_custom( $chat_id,
                    "⚔️ شما داخلِ «نبرد کلمات» هستید و منوهای ربات موقتاً غیرفعال‌اند.\nبرای خروج «🔴 خروج از بازی» را بزنید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'wb:leave', '🔴 خروج از بازی' ) ] ] )
                );
                return true;
            }

            if ( $t !== '' && $t[0] !== '/' && $state === 'wb_play' ) {
                self::handle_play_text( $room_id, $chat_id, $t );
                return true;
            }
            return true;
        }

        if ( $t !== '' ) {
            if ( $t === '⚔️ نبرد کلمات' || $t === 'نبرد کلمات' || $t === 'نبرد' ) { self::show_menu( $chat_id ); return true; }
            if ( preg_match( '/^WB[-_]?[A-Z0-9]{4,8}$/i', $t ) ) { self::join_by_code( $chat_id, $t, $display_name ); return true; }
        }

        return false;
    }

    private static function handle_button( string $chat_id, string $action, string $display_name ): void {
        if ( strpos( $action, 'topic:' ) === 0 ) { self::pick_topic( $chat_id, substr( $action, 6 ) ); return; }

        switch ( $action ) {
            case 'menu':    self::show_menu( $chat_id ); return;
            case 'solo':    self::require_name_then( $chat_id, 'solo' ); return;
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
                GRB_API::send_message_custom( $chat_id, "⚔️ شما در یک بازیِ در جریان هستید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'wb:leave', '🔴 خروج از بازی' ) ] ] ) );
                return;
            }
        }
        $rows = [
            [ GRB_API::inline_button( 'wb:online', '🌐 بازی آنلاین' ) ],
            [ GRB_API::inline_button( 'wb:create', '👥 بازی با دوستان' ), GRB_API::inline_button( 'wb:solo', '🤖 با ربات' ) ],
            [ GRB_API::inline_button( 'wb:rules',  '📖 قوانین' ), GRB_API::inline_button( 'game:menu', '🚪 خروج' ) ],
        ];
        GRB_API::send_message_custom( $chat_id,
            "«⚔️ نبرد کلمات»\n━━━━━━━━━━━━━━\n"
          . "بازیِ دونفرهٔ زنجیرهٔ کلمات با موضوعِ انتخابی!\n"
          . "هر راند یک موضوع انتخاب می‌شود و هر کلمه باید با «آخرین حرفِ» کلمهٔ قبلی شروع شود و در همان موضوع باشد.\n\n"
          . "🤖 «با ربات» — همین‌الان شروع کن\n"
          . "👥 «با دوستان» — کد بساز و بفرست\n"
          . "🎲 «حریف تصادفی» — با یک کاربرِ دیگر وصل شو",
            GRB_API::inline_keypad( $rows )
        );
    }

    private static function show_rules( string $chat_id ): void {
        $txt =
            "«📖 قوانین نبرد کلمات»\n━━━━━━━━━━━━━━\n"
          . "🎯 بازیِ دونفره در چند راند است.\n"
          . "📌 ابتدای هر راند یک «موضوع» انتخاب می‌شود (اسم/شهر/کشور/اشیاء) و موضوع‌ها تکرار نمی‌شوند.\n"
          . "🔗 قانونِ زنجیره: هر کلمه باید با «آخرین حرفِ» کلمهٔ قبلی شروع شود.\n\n"
          . "❌ بازنده‌ی راند کسی است که:\n"
          . "• کلمه‌ای خارج از موضوع بگوید\n"
          . "• با حرفِ اشتباه شروع کند\n"
          . "• کلمهٔ تکراری بگوید\n"
          . "• زمانش تمام شود (" . self::fa_num( self::T_TURN ) . " ثانیه)\n\n"
          . "🏁 در پایانِ هر راند، نفری که نباخته برندهٔ راند است.\n"
          . "🏆 برندهٔ کل: هرکس بیشترین راند را برده باشد.";
        GRB_API::send_message_custom( $chat_id, $txt,
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'wb:menu', '🔙 بازگشت' ) ] ] ) );
    }

    private static function prompt_code( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'wb_code' );
        GRB_API::send_message_custom( $chat_id,
            "🔢 کدِ اتاقی که از دوستت گرفتی را بفرست:\n(مثل WB7K2P9)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'wb:menu', '🔙 بازگشت' ) ] ] ) );
    }

    /* ───────────────────────── حالتِ با ربات (solo) ───────────────────────── */

    private static function start_solo( string $chat_id ): void {
        global $wpdb;
        $rid = self::current_room_id( $chat_id );
        if ( $rid > 0 ) {
            $room = self::get_room( $rid );
            if ( $room && $room['status'] !== 'ended' ) { self::destroy_room( (int) $room['id'], true ); }
        }
        $code = self::gen_code();
        $wpdb->insert( self::rooms_tbl(), [
            'code'       => $code,
            'host'       => $chat_id,
            'status'     => 'lobby',
            'settings'   => wp_json_encode( self::default_settings( 'solo' ), JSON_UNESCAPED_UNICODE ),
            'state'      => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ),
            'updated_at' => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%s','%s','%s','%s' ] );
        $room_id = (int) $wpdb->insert_id;

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id' => $room_id, 'chat_id' => $chat_id,
            'name' => $name !== '' ? $name : 'بازیکن', 'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s' ] );

        GRB_Database::set_state( $chat_id, 'wb_play' );
        self::launch_game( $room_id );
    }

    /* ───────────────────────── لابی (با دوستان) ───────────────────────── */

    private static function create_room( string $chat_id ): void {
        global $wpdb;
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
            'settings'   => wp_json_encode( self::default_settings( 'p2p' ), JSON_UNESCAPED_UNICODE ),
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

        GRB_Database::set_state( $chat_id, 'wb_lobby' );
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
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'wb:join', '🔢 ورود با کد' ) ], [ GRB_API::inline_button( 'wb:menu', '🔙 بازگشت' ) ] ] ) );
            return;
        }
        $room_id = (int) $room['id'];
        if ( $room['status'] !== 'lobby' ) { GRB_API::send_message_custom( $chat_id, "⛔ این بازی شروع شده یا پر است." ); return; }
        if ( self::player_in( $room_id, $chat_id ) ) { GRB_Database::set_state( $chat_id, 'wb_lobby' ); self::show_lobby_to( $room_id, $chat_id ); return; }
        if ( count( self::roster( $room_id ) ) >= 2 ) { GRB_API::send_message_custom( $chat_id, "🚫 این اتاق پر است (نبرد دونفره است)." ); return; }

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id' => $room_id, 'chat_id' => $chat_id,
            'name' => $name !== '' ? $name : 'بازیکن', 'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s' ] );
        GRB_Database::set_state( $chat_id, 'wb_lobby' );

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
        self::show_lobby_to( $room_id, $chat_id );
    }
    private static function cycle_rounds( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'lobby' ) return;
        if ( (string) $room['host'] !== (string) $chat_id ) { GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند تعدادِ راند را تنظیم کند." ); return; }
        $s = self::get_settings( $room );
        $s['rounds'] = $s['rounds'] >= 5 ? 3 : $s['rounds'] + 1; // 3→4→5→3
        self::save_settings( $room_id, $s );
        self::refresh_lobby_all( $room_id );
    }

    private static function show_lobby_to( int $room_id, string $chat_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $players  = self::roster( $room_id );
        $n        = count( $players );
        $is_host  = ( (string) $room['host'] === (string) $chat_id );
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
            "«⚔️ لابیِ نبرد کلمات»\n━━━━━━━━━━━━━━\n"
          . "🔢 کدِ اتاق: [" . $room['code'] . "]\n"
          . "(👥 بازیکن‌ها " . self::fa_num( $n ) . "/۲:\n" . rtrim( $list, "\n" ) . ")\n"
          . "🔁 «" . self::fa_num( self::ROUNDS ) . " راند» × «" . self::fa_num( self::TURNS_PER_ROUND ) . " نوبت»\n";

        $rows = [];
        if ( $is_host ) {
            if ( $n >= 2 ) {
                $rows[] = [ GRB_API::inline_button( 'wb:start', '🚀 شروع بازی' ) ];
            } else {
                $txt .= "\n⏳ منتظرِ ورودِ حریف (کد را برایش بفرست).";
            }
            $rows[] = [ GRB_API::inline_button( 'wb:refresh', '🔄 به‌روزرسانی' ), GRB_API::inline_button( 'wb:cancel', '🚫 لغو اتاق' ) ];
        } else {
            $txt .= "\n⏳ منتظرِ شروعِ بازی توسطِ میزبان بمان…";
            $rows[] = [ GRB_API::inline_button( 'wb:refresh', '🔄 به‌روزرسانی' ), GRB_API::inline_button( 'wb:leave', '🚪 خروج' ) ];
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
            'settings' => wp_json_encode( self::default_settings( 'online' ), JSON_UNESCAPED_UNICODE ),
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
            if ( $room && $room['status'] !== 'ended' ) { GRB_API::send_message_custom( $chat_id, "⚔️ شما همین حالا در یک بازی هستید." ); return; }
        }
        $room_id = self::get_or_make_matching_room();
        if ( count( self::roster( $room_id ) ) >= 2 ) $room_id = self::get_or_make_matching_room();

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id' => $room_id, 'chat_id' => $chat_id,
            'name' => $name !== '' ? $name : 'بازیکن', 'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s' ] );
        GRB_Database::set_state( $chat_id, 'wb_lobby' );

        $jn = $name !== '' ? $name : 'بازیکن';
        self::broadcast( $room_id, "🌐 «" . $jn . "» به صفِ آنلاین پیوست.", null, $chat_id );

        if ( count( self::roster( $room_id ) ) >= 2 ) { self::start_online( $room_id ); return; }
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
        $txt = "«🌐 نبرد کلماتِ آنلاین»\n━━━━━━━━━━━━━━\n"
             . "(👥 بازیکنانِ آماده " . self::fa_num( $n ) . "/۲:\n"
             . rtrim( $list, "\n" ) . ")\n\n"
             . "⏳ منتظرِ یک حریفِ دیگر…";
        self::send_to( $chat_id, $txt, GRB_API::inline_keypad( [
            [ GRB_API::inline_button( 'wb:refresh', '🔄 به‌روزرسانی' ), GRB_API::inline_button( 'wb:leave', '🚪 خروج از صف' ) ],
        ] ) );
    }
    private static function matching_deadline( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'matching' ) return;
        if ( count( self::roster( $room_id ) ) >= 2 ) self::start_online( $room_id );
        else self::clear_deadline( $room_id );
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
        if ( count( self::roster( $room_id ) ) < 2 ) { GRB_API::send_message_custom( $chat_id, "برای شروع باید حریف وارد شود (نبرد دونفره است)." ); return; }
        self::launch_game( $room_id );
    }

    /** نمایندهٔ دو طرفِ بازی: side0 و side1 — هرکدام human یا bot */
    private static function sides( int $room_id ): array {
        $room = self::get_room( $room_id );
        $settings = self::get_settings( $room );
        $players = self::roster( $room_id );
        if ( ( $settings['mode'] ?? 'p2p' ) === 'solo' ) {
            $h = $players[0] ?? null;
            return [
                [ 'kind' => 'human', 'chat_id' => $h ? (string) $h['chat_id'] : '', 'name' => $h ? $h['name'] : 'بازیکن' ],
                [ 'kind' => 'bot',   'chat_id' => '', 'name' => '🤖 ربات' ],
            ];
        }
        // p2p/online: side0 = میزبان، side1 = نفرِ دیگر
        $host = (string) $room['host'];
        $s0 = null; $s1 = null;
        foreach ( $players as $p ) {
            if ( (string) $p['chat_id'] === $host && $s0 === null ) $s0 = $p;
            else $s1 = $p;
        }
        if ( $s0 === null ) $s0 = $players[0] ?? null;
        if ( $s1 === null ) $s1 = $players[1] ?? null;
        return [
            [ 'kind' => 'human', 'chat_id' => $s0 ? (string) $s0['chat_id'] : '', 'name' => $s0 ? $s0['name'] : 'بازیکن ۱' ],
            [ 'kind' => 'human', 'chat_id' => $s1 ? (string) $s1['chat_id'] : '', 'name' => $s1 ? $s1['name'] : 'بازیکن ۲' ],
        ];
    }
    private static function side_index_of( int $room_id, string $chat_id ): int {
        $sides = self::sides( $room_id );
        foreach ( $sides as $i => $s ) {
            if ( $s['kind'] === 'human' && (string) $s['chat_id'] === (string) $chat_id ) return (int) $i;
        }
        return -1;
    }

    private static function launch_game( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $settings = self::get_settings( $room );
        $sides = self::sides( $room_id );

        self::update_room( $room_id, [ 'status' => 'play' ] );
        $state = [
            'mode'      => $settings['mode'],
            'rounds'    => self::ROUNDS,
            'round'     => 0,
            'topics'    => [],   // موضوع‌های مصرف‌شده
            'phase'     => 'choose',
            'chooser'   => 0,
            'topic'     => '',
            'chain'     => [],
            'used'      => [],
            'letter'    => '',
            'turn'      => 0,
            'turn_count'=> 0,
            // آمارِ تجمعیِ کلِ بازی برای تعیینِ بازنده
            'stats'     => [ [ 'valid'=>0, 'wrong'=>0, 'missed'=>0 ], [ 'valid'=>0, 'wrong'=>0, 'missed'=>0 ] ],
            'lines'     => [],
            'board_mid' => new \stdClass(), // map chat_id→message_id (به‌صورت آبجکت در JSON)
            'deadline'  => 0,
        ];
        self::save_state( $room_id, $state );

        // اعلام شروع
        self::broadcast( $room_id,
            "⚔️ نبرد کلمات شروع شد!\n\n"
          . "👤 " . $sides[0]['name'] . "  🆚  " . $sides[1]['name'] . "\n"
          . "🔁 «" . self::fa_num( self::ROUNDS ) . " راند» — هر راند «" . self::fa_num( self::TURNS_PER_ROUND ) . " نوبت»\n"
          . "🔗 هر کلمه باید با آخرین حرفِ کلمهٔ قبلی شروع شود و در موضوعِ راند باشد.\n"
          . "⏱ برای هر نوبت «" . self::fa_num( self::T_TURN ) . " ثانیه» فرصت داری."
        );

        foreach ( self::roster( $room_id ) as $p ) GRB_Database::set_state( (string) $p['chat_id'], 'wb_play' );

        self::begin_round( $room_id );
    }

    /* ───────────────────────── راند: انتخابِ موضوع ───────────────────────── */

    /* ───────────────────────── راند: انتخابِ موضوع ───────────────────────── */

    /** چه side در این راند موضوع را انتخاب می‌کند */
    private static function chooser_for( string $mode, int $round ): int {
        if ( $mode === 'solo' ) return ( $round === 1 ) ? 1 : 0; // راند۱: ربات(side1)، راند۲: بازیکن(side0)
        return ( $round - 1 ) % 2;                               // p2p: راند۱→side0، راند۲→side1
    }

    private static function begin_round( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $round = (int) $state['round'] + 1;

        $state['round']      = $round;
        $state['chooser']    = self::chooser_for( (string) $state['mode'], $round );
        $state['phase']      = 'choose';
        $state['topic']      = '';
        $state['chain']      = [];
        $state['used']       = [];
        $state['letter']     = '';
        $state['turn_count'] = 0;
        $state['lines']      = [];
        $state['board_mid']  = [];
        $state['deadline']   = 0;
        self::save_state( $room_id, $state );

        $sides   = self::sides( $room_id );
        $chooser = (int) $state['chooser'];

        $remaining = self::remaining_topics( (array) $state['topics'] );
        if ( empty( $remaining ) ) { self::end_game( $room_id ); return; }

        self::clear_kp_all( $room_id );
        self::broadcast( $room_id,
            "🎮 راندِ «" . self::fa_num( $round ) . "/" . self::fa_num( self::ROUNDS ) . "»\n"
          . "📌 «" . $sides[ $chooser ]['name'] . "» باید موضوع را انتخاب کند."
        );

        if ( $sides[ $chooser ]['kind'] === 'bot' ) {
            $pick = $remaining[ array_rand( $remaining ) ];
            self::apply_topic( $room_id, $pick );
            return;
        }

        $rows = [];
        foreach ( $remaining as $k ) $rows[] = [ GRB_API::inline_button( 'wb:topic:' . $k, self::topic_label( $k ) ) ];
        $rows[] = [ GRB_API::inline_button( 'wb:leave', '🔴 خروج از بازی' ) ];
        self::send_keys( (string) $sides[ $chooser ]['chat_id'], "📚 یک موضوع انتخاب کن:", $rows );
    }

    private static function pick_topic( string $chat_id, string $topic_key ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        if ( ( $state['phase'] ?? '' ) !== 'choose' ) { self::send_to( $chat_id, "الان زمانِ انتخابِ موضوع نیست." ); return; }
        $side = self::side_index_of( $room_id, $chat_id );
        if ( $side !== (int) $state['chooser'] ) { self::send_to( $chat_id, "الان نوبتِ انتخابِ تو نیست." ); return; }
        if ( ! array_key_exists( $topic_key, self::topics() ) ) return;
        if ( in_array( $topic_key, (array) $state['topics'], true ) ) { self::send_to( $chat_id, "این موضوع قبلاً استفاده شده؛ یکی دیگر انتخاب کن." ); return; }
        GRB_API::forget_text_buttons( $chat_id );
        self::apply_topic( $room_id, $topic_key );
    }

    private static function apply_topic( int $room_id, string $topic_key ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $state['topic']      = $topic_key;
        $state['topics'][]   = $topic_key;
        $state['phase']      = 'chain';
        $state['letter']     = '';                      // کلمهٔ اول: هر کلمه‌ای در موضوع
        $state['turn']       = 1 - (int) $state['chooser']; // نفرِ مقابلِ انتخاب‌کننده شروع می‌کند
        $state['turn_count'] = 0;
        $state['lines']      = [];

        // تابلوی امتیازِ ویرایش‌شونده برای هر بازیکنِ انسان
        $board_mid = [];
        foreach ( self::sides( $room_id ) as $s ) {
            if ( $s['kind'] !== 'human' || $s['chat_id'] === '' ) continue;
            $res = GRB_API::send_message_custom( (string) $s['chat_id'], self::board_text( $state ) );
            $mid = is_array( $res['data'] ?? null ) ? (string) ( $res['data']['message_id'] ?? '' ) : '';
            if ( $mid !== '' ) $board_mid[ (string) $s['chat_id'] ] = $mid;
        }
        $state['board_mid'] = $board_mid;
        self::save_state( $room_id, $state );

        self::prompt_turn( $room_id );
    }

    /* ───────────────────────── تابلوی امتیاز ───────────────────────── */

    private static function topic_plain( string $key ): string {
        $label = self::topic_label( $key );
        $parts = explode( ' ', $label, 2 );
        return isset( $parts[1] ) ? trim( $parts[1] ) : $label;
    }
    private static function board_text( array $state ): string {
        $head = "موضوع " . self::topic_plain( (string) $state['topic'] ) . "\n\n";
        $lines = (array) ( $state['lines'] ?? [] );
        if ( empty( $lines ) ) return $head . "—";
        return $head . implode( "\n", $lines );
    }
    private static function push_line( int $room_id, array &$state, string $name, string $word, string $mark ): void {
        $state['lines'][] = "📢 " . $name . ": " . $word . " " . $mark;
        self::save_state( $room_id, $state );
        $bm = (array) ( $state['board_mid'] ?? [] );
        $txt = self::board_text( $state );
        foreach ( $bm as $cid => $mid ) {
            if ( (string) $mid !== '' ) GRB_API::edit_message( (string) $cid, (string) $mid, $txt );
        }
    }

    /* ───────────────────────── راند: زنجیرهٔ کلمات ───────────────────────── */

    private static function prompt_turn( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        if ( ( $state['phase'] ?? '' ) !== 'chain' ) return;

        if ( (int) $state['turn_count'] >= self::TURNS_PER_ROUND ) { self::round_complete( $room_id ); return; }

        $turn  = (int) $state['turn'];
        $sides = self::sides( $room_id );

        if ( $sides[ $turn ]['kind'] === 'bot' ) {
            self::clear_deadline( $room_id );
            self::bot_move( $room_id );
            return;
        }

        self::arm_deadline( $room_id, self::T_TURN );
        $other  = 1 - $turn;
        $letter = (string) $state['letter'];
        $topic  = (string) $state['topic'];
        $n      = (int) $state['turn_count'] + 1;

        if ( $sides[ $other ]['kind'] === 'human' && $sides[ $other ]['chat_id'] !== '' ) {
            self::send_to( (string) $sides[ $other ]['chat_id'], "⏳ نوبتِ «" . $sides[ $turn ]['name'] . "» است…" );
        }
        $rows = [ [ GRB_API::inline_button( 'wb:leave', '🔴 خروج از بازی' ) ] ];
        $letter_disp = ( $letter === '' ) ? 'آزاد' : $letter;
        self::send_keys( (string) $sides[ $turn ]['chat_id'],
            "«🎯 نوبت شماست! »\n\n"
          . "(🏙 موضوع: " . self::topic_label( $topic ) . "\n"
          . "🔤 حرف آغازین: " . $letter_disp . ")\n\n"
          . "⏱ " . self::fa_num( self::T_TURN ) . " ثانیه فرصت دارید کلمه مناسب را ارسال کنید.",
            $rows
        );
    }

    private static function handle_play_text( int $room_id, string $chat_id, string $text ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        if ( ( $state['phase'] ?? '' ) !== 'chain' ) return;
        $side = self::side_index_of( $room_id, $chat_id );
        if ( $side < 0 ) return;
        if ( $side !== (int) $state['turn'] ) { self::send_to( $chat_id, "⏳ الان نوبتِ تو نیست." ); return; }

        $word = trim( preg_replace( '/\s+/u', ' ', $text ) );
        if ( $word === '' ) return;
        if ( mb_strlen( $word, 'UTF-8' ) > self::WORD_MAXLEN ) { self::send_to( $chat_id, "کلمه خیلی بلند است؛ کوتاه‌تر بنویس." ); return; }

        $sides = self::sides( $room_id );
        $name  = $sides[ $side ]['name'];

        if ( self::validate_word( $state, $word ) !== 'ok' ) {
            // رد شد: ضربدر + پیامِ تأییدنشدن، همان نوبت با زمانِ باقی‌مانده ادامه دارد
            $state['stats'][ $side ]['wrong'] = (int) $state['stats'][ $side ]['wrong'] + 1;
            self::push_line( $room_id, $state, $name, $word, '❌' );
            self::send_to( $chat_id, "🤖 واژه «" . $word . "» مورد تأیید نیست. لطفاً در زمان باقی‌مانده کلمه دیگری ارسال کنید. ⏳" );
            return;
        }

        // تأیید شد: تیک + ثبت و انتقالِ نوبت
        self::clear_deadline( $room_id );
        $state['stats'][ $side ]['valid'] = (int) $state['stats'][ $side ]['valid'] + 1;
        $state['chain'][]    = $word;
        $state['used'][]     = self::nrm( $word );
        $state['letter']     = self::last_letter( $word );
        $state['turn_count'] = (int) $state['turn_count'] + 1;
        $state['turn']       = 1 - $side;
        self::push_line( $room_id, $state, $name, $word, '☑️' ); // ذخیره داخلِ push_line انجام می‌شود

        GRB_API::forget_text_buttons( $chat_id );

        if ( (int) $state['turn_count'] >= self::TURNS_PER_ROUND ) { self::round_complete( $room_id ); return; }
        self::prompt_turn( $room_id );
    }

    /** اعتبارسنجی؛ 'ok' یا دلیل (داخلی) */
    private static function validate_word( array $state, string $word ): string {
        $nw = self::nrm( $word );
        $letter = (string) $state['letter'];
        if ( $letter !== '' && self::first_letter( $word ) !== $letter ) return 'letter';
        if ( in_array( $nw, (array) $state['used'], true ) ) return 'dup';
        $bank = self::topic_words( (string) $state['topic'] );
        $set = [];
        foreach ( $bank as $b ) $set[ self::nrm( $b ) ] = true;
        if ( ! isset( $set[ $nw ] ) ) return 'unknown';
        return 'ok';
    }

    /* ───────────────────────── تایم‌اوتِ نوبت ───────────────────────── */

    private static function on_timeout( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        if ( ( $state['phase'] ?? '' ) !== 'chain' ) return;

        $turn  = (int) $state['turn'];
        $sides = self::sides( $room_id );
        $name  = $sides[ $turn ]['name'];

        $state['stats'][ $turn ]['missed'] = (int) $state['stats'][ $turn ]['missed'] + 1;
        // حرفِ موردنیاز منتقل می‌شود (تغییر نمی‌کند)؛ نوبت عوض و یک نوبت مصرف می‌شود
        $state['turn_count'] = (int) $state['turn_count'] + 1;
        $state['turn']       = 1 - $turn;
        $state['deadline']   = 0;
        self::push_line( $room_id, $state, $name, '—', '⌛' );

        if ( $sides[ $turn ]['kind'] === 'human' && $sides[ $turn ]['chat_id'] !== '' ) {
            GRB_API::forget_text_buttons( (string) $sides[ $turn ]['chat_id'] );
            self::send_to( (string) $sides[ $turn ]['chat_id'], "⌛ مهلت پاسخگویی به اتمام رسید.\nشما در زمان مقرر کلمه‌ای ارسال نکردید." );
        }
        $other = 1 - $turn;
        if ( $sides[ $other ]['kind'] === 'human' && $sides[ $other ]['chat_id'] !== '' ) {
            self::send_to( (string) $sides[ $other ]['chat_id'],
                "⚠️ کاربر نتوانست کلمه‌ای مناسبی پیدا کند\n"
              . "➡️ نوبت به شما منتقل شد\n"
              . "حرفِ «" . (string) $state['letter'] . "»" );
        }

        if ( (int) $state['turn_count'] >= self::TURNS_PER_ROUND ) { self::round_complete( $room_id ); return; }
        self::prompt_turn( $room_id );
    }

    /* ───────────────────────── حرکتِ ربات ───────────────────────── */

    private static function bot_move( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        if ( ( $state['phase'] ?? '' ) !== 'chain' ) return;
        $turn = (int) $state['turn'];

        $letter = (string) $state['letter'];
        $bank   = self::topic_words( (string) $state['topic'] );
        $used   = (array) $state['used'];
        $sides  = self::sides( $room_id );
        $name   = $sides[ $turn ]['name'];

        $cands = [];
        foreach ( $bank as $w ) {
            $nw = self::nrm( $w );
            if ( in_array( $nw, $used, true ) ) continue;
            if ( $letter !== '' && self::first_letter( $w ) !== $letter ) continue;
            $cands[] = $w;
        }

        // شانسِ کوچکِ گیرکردنِ ربات تا بازی برای انسان قابلِ برد بماند
        $bot_fails = empty( $cands ) || ( mt_rand( 1, 100 ) <= 20 );

        if ( $bot_fails ) {
            $state['stats'][ $turn ]['missed'] = (int) $state['stats'][ $turn ]['missed'] + 1;
            $state['turn_count'] = (int) $state['turn_count'] + 1;
            $state['turn']       = 1 - $turn;
            self::push_line( $room_id, $state, $name, '—', '⌛' );
            self::broadcast( $room_id, "🤖 ربات نتوانست کلمه‌ای پیدا کند؛ نوبت منتقل شد (حرفِ «" . $letter . "»)." );
            if ( (int) $state['turn_count'] >= self::TURNS_PER_ROUND ) { self::round_complete( $room_id ); return; }
            self::prompt_turn( $room_id );
            return;
        }

        $word = $cands[ array_rand( $cands ) ];
        $state['stats'][ $turn ]['valid'] = (int) $state['stats'][ $turn ]['valid'] + 1;
        $state['chain'][]    = $word;
        $state['used'][]     = self::nrm( $word );
        $state['letter']     = self::last_letter( $word );
        $state['turn_count'] = (int) $state['turn_count'] + 1;
        $state['turn']       = 1 - $turn;
        self::push_line( $room_id, $state, $name, $word, '☑️' );

        if ( (int) $state['turn_count'] >= self::TURNS_PER_ROUND ) { self::round_complete( $room_id ); return; }
        self::prompt_turn( $room_id );
    }

    /* ───────────────────────── پایانِ راند ───────────────────────── */

    private static function round_complete( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );

        self::clear_deadline( $room_id );
        self::clear_kp_all( $room_id );
        $state['phase'] = 'roundend';
        self::save_state( $room_id, $state );

        $sides = self::sides( $room_id );
        $st    = (array) $state['stats'];
        self::broadcast( $room_id,
            "🏁 پایانِ راندِ «" . self::fa_num( (int) $state['round'] ) . "/" . self::fa_num( self::ROUNDS ) . "»\n━━━━━━━━━━━━━━\n"
          . "📊 امتیازِ تجمعی:\n"
          . "👤 " . $sides[0]['name'] . " — ✅ " . self::fa_num( (int) $st[0]['valid'] ) . " | ❌ " . self::fa_num( (int) $st[0]['wrong'] ) . " | ⌛ " . self::fa_num( (int) $st[0]['missed'] ) . "\n"
          . "👤 " . $sides[1]['name'] . " — ✅ " . self::fa_num( (int) $st[1]['valid'] ) . " | ❌ " . self::fa_num( (int) $st[1]['wrong'] ) . " | ⌛ " . self::fa_num( (int) $st[1]['missed'] )
        );

        if ( (int) $state['round'] >= self::ROUNDS ) { self::end_game( $room_id ); return; }
        self::begin_round( $room_id );
    }

    private static function end_game( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $sides = self::sides( $room_id );
        $st    = (array) ( $state['stats'] ?? [ [ 'valid'=>0,'wrong'=>0,'missed'=>0 ], [ 'valid'=>0,'wrong'=>0,'missed'=>0 ] ] );

        self::clear_kp_all( $room_id );

        $v0 = (int) $st[0]['valid']; $bad0 = (int) $st[0]['wrong'] + (int) $st[0]['missed'];
        $v1 = (int) $st[1]['valid']; $bad1 = (int) $st[1]['wrong'] + (int) $st[1]['missed'];

        // برنده: بیشترین کلمهٔ درست؛ در تساوی، کمترین (غلط+ازدست‌رفته)
        if ( $v0 !== $v1 )        $winner_idx = ( $v0 > $v1 ) ? 0 : 1;
        elseif ( $bad0 !== $bad1 ) $winner_idx = ( $bad0 < $bad1 ) ? 0 : 1;
        else                       $winner_idx = -1;

        $winner_name = ( $winner_idx >= 0 ) ? $sides[ $winner_idx ]['name'] : '—';
        $loser_name  = ( $winner_idx >= 0 ) ? $sides[ 1 - $winner_idx ]['name'] : '—';

        $stat_block =
            "📊 «آمارِ بازی»:\n\n"
          . "👤 " . $sides[0]['name'] . "\n   ✅ درست: " . self::fa_num( $v0 ) . " | ❌ غلط: " . self::fa_num( (int) $st[0]['wrong'] ) . " | ⌛ ازدست‌رفته: " . self::fa_num( (int) $st[0]['missed'] ) . "\n"
          . "👤 " . $sides[1]['name'] . "\n   ✅ درست: " . self::fa_num( $v1 ) . " | ❌ غلط: " . self::fa_num( (int) $st[1]['wrong'] ) . " | ⌛ ازدست‌رفته: " . self::fa_num( (int) $st[1]['missed'] ) . "\n";

        $duration = self::fa_duration( self::elapsed_secs( (string) ( $room['created_at'] ?? '' ) ) );
        $body = $stat_block
              . ( $winner_idx >= 0 ? "\n👑 «برنده»: «" . $winner_name . "»\n💀 «بازنده»: «" . $loser_name . "»\n" : "\n🤝 «نتیجه»: مساوی\n" )
              . "\n⏱ «مدتِ بازی»: " . $duration;

        $rows = [
            [ GRB_API::inline_button( 'wb:menu', '🔁 بازیِ جدید' ) ],
            [ GRB_API::inline_button( 'game:menu', '🚪 خروج' ) ],
        ];
        foreach ( self::roster( $room_id ) as $p ) {
            $cid   = (string) $p['chat_id'];
            $myidx = self::side_index_of( $room_id, $cid );
            if ( $winner_idx === -1 )            $head = "🏁 «پایانِ نبرد کلمات»\n\n(🤝 بازی مساوی شد!)\n━━━━━━━━━━━━━━\n";
            elseif ( $myidx === $winner_idx )    $head = "🏆 «پایانِ نبرد کلمات»\n\n(🎉 تبریک! تو برنده شدی)\n━━━━━━━━━━━━━━\n";
            else                                  $head = "💀 «پایانِ نبرد کلمات»\n\n(💔 این بار باختی؛ دفعهٔ بعد قوی‌تر برگرد)\n━━━━━━━━━━━━━━\n";
            GRB_API::forget_text_buttons( $cid );
            GRB_API::send_message_custom( $cid, $head . $body, GRB_API::inline_keypad( $rows ) );
            GRB_Database::set_state( $cid, 'idle' );
        }
        self::update_room( $room_id, [ 'status' => 'ended' ] );
    }

    /* ───────────────────────── خروج/لغو ───────────────────────── */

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
                [ GRB_API::inline_button( 'wb:leaveyes', '✅ بله، خروج' ), GRB_API::inline_button( 'wb:leaveno', '↩️ نه، ادامه' ) ],
            ] )
        );
    }

    private static function leave( string $chat_id, bool $silent = false ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); if ( ! $silent ) self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room ) { GRB_Database::set_state( $chat_id, 'idle' ); return; }

        $me = self::player_in( $room_id, $chat_id );
        $myname = $me ? $me['name'] : 'بازیکن';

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

        // وسطِ بازی → بازی تمام؛ در حالتِ دونفره حریف برنده می‌شود
        $settings = self::get_settings( $room );
        self::clear_kp_all( $room_id );
        GRB_Database::set_state( $chat_id, 'idle' );

        if ( ( $settings['mode'] ?? 'p2p' ) === 'solo' ) {
            if ( ! $silent ) GRB_Games::open_hub( $chat_id );
            self::update_room( $room_id, [ 'status' => 'ended' ] );
            return;
        }

        foreach ( self::roster( $room_id ) as $p ) {
            GRB_API::forget_text_buttons( (string) $p['chat_id'] );
            if ( (string) $p['chat_id'] === (string) $chat_id ) continue;
            self::send_to( (string) $p['chat_id'],
                "🚪 «" . $myname . "» از بازی خارج شد؛ تو برندهٔ بازی شدی! 🏆",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'wb:menu', '🔁 بازیِ جدید' ) ], [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ] ] )
            );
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

    /* ───────────────────────── موضوع‌ها و بانکِ کلمات ───────────────────────── */

    private static function topics(): array {
        return [
            'name'    => '👤 اسم',
            'city'    => '🏙 شهر',
            'country' => '🌍 کشور',
            'object'  => '📦 اشیاء',
        ];
    }
    private static function topic_label( string $k ): string {
        $t = self::topics();
        return $t[ $k ] ?? $k;
    }
    private static function remaining_topics( array $used ): array {
        $all = array_keys( self::topics() );
        return array_values( array_filter( $all, function( $k ) use ( $used ) { return ! in_array( $k, $used, true ); } ) );
    }

    private static function topic_words( string $k ): array {
        $banks = [
            'name' => [ 'علی','رضا','محمد','سارا','مریم','حسن','حسین','زهرا','فاطمه','نگار','امیر','نیما','مینا','آرش','بابک','کیان','نازنین','یاسر','لیلا','مهدی','سینا','الهام','پریسا','آرمان','شیرین','کامران','نوید','رامین','نسرین','هانیه','یوسف','داود','سامان','تینا','آیدا','بهرام','پویا','شایان','ندا','رویا','نادر','مهسا','بهنام','کاوه','ساغر','رضوان','حمید','وحید','زینب','احسان' ],
            'city' => [ 'تهران','مشهد','شیراز','اصفهان','تبریز','کرج','اهواز','قم','کرمان','رشت','یزد','اراک','ساری','زاهدان','همدان','بندرعباس','کرمانشاه','اردبیل','نوشهر','لندن','پاریس','رم','برلین','مادرید','نیویورک','توکیو','دبی','استانبول','مونیخ','آنکارا','واشنگتن','نجف','فرانکفورت','آمستردام','مسکو','بغداد','قاهره','سئول','پکن','دهلی','بارسلون','میلان','ونیز','اتاوا','سیدنی','گرگان','بوشهر','ایلام','زنجان','سمنان' ],
            'country' => [ 'ایران','آلمان','فرانسه','ژاپن','ایتالیا','اسپانیا','چین','روسیه','ترکیه','هند','کانادا','برزیل','مصر','عراق','عربستان','سوئد','نروژ','هلند','بلژیک','یونان','پرتغال','مکزیک','آرژانتین','استرالیا','اندونزی','تایلند','مالزی','پاکستان','افغانستان','نیجریه','کنیا','مراکش','اتریش','سوئیس','لهستان','مجارستان','دانمارک','فنلاند','کلمبیا','شیلی','عمان','قطر','کویت','اوکراین','رومانی' ],
            'object' => [ 'گوشی','میز','کتاب','صندلی','چراغ','ساعت','کلید','لیوان','بشقاب','قاشق','چنگال','کارد','دفتر','مداد','خودکار','کیف','کفش','لباس','پرده','فرش','تلویزیون','یخچال','جارو','سطل','آینه','شانه','حوله','بالش','پتو','قابلمه','ماهیتابه','چاقو','توپ','عینک','چتر','چمدان','کمد','تخت','مبل','رادیو','دوربین','باتری','قیچی','چسب','نردبان','سینی','کاسه','استکان','نمکدان','جامدادی' ],
        ];
        return $banks[ $k ] ?? [];
    }

    /** انتخابِ کلمهٔ شروع که حرفِ آخرش حداقل یک ادامهٔ ممکن داشته باشد */
    private static function pick_seed( array $bank ): string {
        if ( empty( $bank ) ) return '';
        $shuffled = $bank;
        shuffle( $shuffled );
        foreach ( $shuffled as $w ) {
            $last = self::last_letter( $w );
            foreach ( $bank as $o ) {
                if ( $o === $w ) continue;
                if ( self::first_letter( $o ) === $last ) return $w; // ادامه‌پذیر
            }
        }
        return $shuffled[0];
    }

    /* ───────────────────────── ابزارهای حرف/نرمال‌سازی ───────────────────────── */

    private static function nrm( string $s ): string {
        $s = trim( $s );
        $s = preg_replace( '/\s+/u', '', $s );
        $s = str_replace( [ 'ي','ك','‌','آ','أ','إ','ٱ','ة','ۀ' ], [ 'ی','ک','','ا','ا','ا','ا','ه','ه' ], (string) $s );
        $s = preg_replace( '/[ًٌٍَُِّْ]/u', '', (string) $s ); // اعراب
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
            $code = 'WB';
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

    /* ═══════════════════════ حالتِ گروهی (داخلِ گروه‌های روبیکا) ═══════════════════════
     * ۵ نفر یا بیشتر؛ موضوع خودکار انتخاب می‌شود؛ هر کس در زمانِ مقرر کلمه نفرستد حذف می‌شود؛
     * بازی تا باقی‌ماندنِ تنها یک نفر ادامه دارد (آخرین بازمانده برنده). */

    const GRP_MIN = 5;

    private static function gkey( string $chat_id ): string { return 'grb_wbg_' . $chat_id; }
    private static function gget( string $chat_id ): array {
        $d = get_transient( self::gkey( $chat_id ) );
        return is_array( $d ) ? $d : [];
    }
    private static function gsave( string $chat_id, array $st ): void {
        set_transient( self::gkey( $chat_id ), $st, 2 * HOUR_IN_SECONDS );
    }
    private static function gclear( string $chat_id ): void { delete_transient( self::gkey( $chat_id ) ); }

    private static function gname( string $guid, array $msg, array $upd ): string {
        $n = trim( (string) ( $msg['first_name'] ?? $msg['sender_first_name'] ?? $upd['first_name'] ?? '' ) );
        if ( $n === '' && $guid !== '' ) {
            global $wpdb;
            $tbl = $wpdb->prefix . 'grb_group_members';
            $r = $wpdb->get_var( $wpdb->prepare( "SELECT first_name FROM {$tbl} WHERE user_guid=%s AND first_name<>'' ORDER BY last_seen DESC LIMIT 1", $guid ) );
            if ( $r ) $n = (string) $r;
        }
        $n = trim( strtr( $n, [ '«'=>'','»'=>'' ] ) );
        return $n !== '' ? mb_substr( $n, 0, 40, 'UTF-8' ) : 'بازیکن';
    }

    private static function gmatch( string $a, string $b ): bool {
        if ( $a === '' || $b === '' ) return false;
        if ( $a === $b ) return true;
        return substr( $a, 0, 8 ) === substr( $b, 0, 8 );
    }

    /** ارسالِ پیام به گروه (بدون کیبوردِ پایین) */
    private static function gsend( string $chat_id, string $text, ?array $inline = null ): array {
        list( $clean, $parts ) = GRB_API::parse_custom_format( $text );
        $body = [ 'chat_id' => $chat_id, 'text' => $clean, 'disable_notification' => false ];
        if ( ! empty( $parts ) )  $body['metadata'] = [ 'meta_data_parts' => $parts ];
        if ( $inline )            $body['inline_keypad'] = $inline;
        $res = GRB_API::send_raw( 'sendMessage', $body );
        if ( empty( $res['ok'] ) && ! empty( $parts ) ) { unset( $body['metadata'] ); $res = GRB_API::send_raw( 'sendMessage', $body ); }
        return is_array( $res ) ? $res : [];
    }

    private static function start_triggers(): array {
        return [ 'نبرد کلمات', 'نبرد گروهی', 'بازی نبرد کلمات', 'نبرد کلمات گروهی' ];
    }
    private static function end_triggers(): array {
        return [ 'پایان', 'لغو', 'پایان نبرد', 'پایان بازی', 'لغو نبرد', 'بازی تمام' ];
    }
    private static function join_triggers(): array {
        return [ 'بازی', '+', 'می‌خوام بازی کنم', 'میخوام بازی کنم', 'آماده‌ام', 'آماده ام', 'اماده', 'هستم' ];
    }

    /** هندلرِ گروه — از شاخهٔ g0 در GRB_Bot صدا زده می‌شود */
    public static function handle_group( string $chat_id, string $sender_id, string $text, string $button_id, array $msg, array $upd ): bool {
        if ( ! self::is_enabled() ) return false;
        if ( substr( $chat_id, 0, 2 ) !== 'g0' ) return false;

        // تایم‌اوتِ تنبل (اگر کرون دیر کرد)
        self::g_check_timeout( $chat_id );

        if ( $button_id === 'wbg:join' )  { self::g_add_player( $chat_id, $sender_id, self::gname( $sender_id, $msg, $upd ) ); return true; }
        if ( $button_id === 'wbg:begin' ) { self::g_begin( $chat_id ); return true; }
        if ( $button_id === 'wbg:cancel' ){ self::g_cancel( $chat_id ); return true; }

        $t = trim( $text );
        if ( $t === '' ) return false;

        if ( in_array( $t, self::start_triggers(), true ) ) { self::g_open_lobby( $chat_id ); return true; }
        if ( in_array( $t, self::end_triggers(), true ) ) {
            $st = self::gget( $chat_id );
            if ( ! empty( $st ) ) { self::g_cancel( $chat_id ); return true; }
            return false;
        }
        if ( in_array( $t, self::join_triggers(), true ) ) {
            $st = self::gget( $chat_id );
            if ( ! empty( $st ) && ( $st['phase'] ?? '' ) === 'lobby' ) { self::g_add_player( $chat_id, $sender_id, self::gname( $sender_id, $msg, $upd ) ); return true; }
            return false;
        }
        if ( in_array( $t, [ 'شروع', 'شروع بازی', 'بریم', 'استارت' ], true ) ) {
            $st = self::gget( $chat_id );
            if ( ! empty( $st ) && ( $st['phase'] ?? '' ) === 'lobby' ) { self::g_begin( $chat_id ); return true; }
            return false;
        }

        // در فازِ بازی: کلمهٔ نفرِ نوبت‌دار
        $st = self::gget( $chat_id );
        if ( ! empty( $st ) && ( $st['phase'] ?? '' ) === 'play' ) {
            return self::g_handle_word( $chat_id, $sender_id, $t );
        }
        return false;
    }

    private static function g_open_lobby( string $chat_id ): void {
        self::gsave( $chat_id, [ 'phase' => 'lobby', 'players' => [] ] );
        self::gsend( $chat_id,
            "⚔️ «نبرد کلماتِ گروهی»\n━━━━━━━━━━━━━━\n"
          . "هر کس می‌خواهد بازی کند کلمهٔ «بازی» را بفرستد (حداقل «" . self::fa_num( self::GRP_MIN ) . "» نفر).\n\n"
          . "🔗 نوبتی یک کلمه می‌گویید؛ هر کلمه با آخرین حرفِ کلمهٔ قبلی و در موضوعِ بازی.\n"
          . "⌛ هر کس در «" . self::fa_num( self::T_TURN ) . " ثانیه» کلمه نفرستد «حذف» می‌شود.\n"
          . "🏆 آخرین بازمانده برنده است!\n\n"
          . "▫️ پیوستن: «بازی»   ▫️ شروع: «شروع»   ▫️ پایان: «پایان»"
        );
    }

    private static function g_add_player( string $chat_id, string $guid, string $name ): void {
        if ( $guid === '' ) return;
        $st = self::gget( $chat_id );
        if ( empty( $st ) || ( $st['phase'] ?? '' ) !== 'lobby' ) return;
        $players = (array) ( $st['players'] ?? [] );
        foreach ( array_keys( $players ) as $g ) if ( self::gmatch( (string) $g, $guid ) ) return;
        $players[ $guid ] = $name;
        $st['players'] = $players;
        self::gsave( $chat_id, $st );
        self::gsend( $chat_id, "✅ «" . $name . "» به بازی پیوست. (تعداد: " . self::fa_num( count( $players ) ) . ")" );
    }

    private static function g_cancel( string $chat_id ): void {
        self::gclear( $chat_id );
        self::gsend( $chat_id, "🛑 نبرد کلماتِ گروهی پایان یافت." );
    }

    private static function g_begin( string $chat_id ): void {
        $st = self::gget( $chat_id );
        if ( empty( $st ) || ( $st['phase'] ?? '' ) !== 'lobby' ) return;
        $players = (array) ( $st['players'] ?? [] );
        if ( count( $players ) < self::GRP_MIN ) {
            self::gsend( $chat_id, "⛔ برای شروع حداقل «" . self::fa_num( self::GRP_MIN ) . "» نفر باید اعلامِ آمادگی کنند." );
            return;
        }
        $order = array_keys( $players );
        shuffle( $order );
        $topics = array_keys( self::topics() );
        $topic  = $topics[ array_rand( $topics ) ];

        $st = [
            'phase'    => 'play',
            'players'  => $players,   // guid=>name (فعال‌ها)
            'order'    => $order,
            'turn_idx' => 0,
            'topic'    => $topic,
            'letter'   => '',
            'used'     => [],
            'lines'    => [],
            'board_mid'=> '',
            'deadline' => 0,
            'round_no' => 0,
        ];
        self::gsave( $chat_id, $st );

        $names = implode( '، ', array_values( $players ) );
        self::gsend( $chat_id,
            "🎮 «بازی شروع شد!»\n━━━━━━━━━━━━━━\n"
          . "👥 بازیکنان: " . $names . "\n"
          . "📌 موضوع: " . self::topic_label( $topic ) . "\n"
          . "🔗 کلمهٔ اول هر کلمه‌ای در این موضوع می‌تواند باشد."
        );

        // تابلوی امتیاز
        $res = self::gsend( $chat_id, self::g_board_text( $st ) );
        $mid = is_array( $res['data'] ?? null ) ? (string) ( $res['data']['message_id'] ?? '' ) : '';
        $st['board_mid'] = $mid;
        self::gsave( $chat_id, $st );

        self::g_prompt( $chat_id );
    }

    private static function g_board_text( array $st ): string {
        $head = "موضوع " . self::topic_plain( (string) $st['topic'] ) . "\n\n";
        $lines = (array) ( $st['lines'] ?? [] );
        if ( empty( $lines ) ) return $head . "—";
        // فقط ۱۵ خطِ آخر برای جلوگیری از بلندشدنِ بیش‌ازحد
        if ( count( $lines ) > 15 ) $lines = array_slice( $lines, -15 );
        return $head . implode( "\n", $lines );
    }
    private static function g_push_line( string $chat_id, array &$st, string $name, string $word, string $mark ): void {
        $st['lines'][] = "📢 " . $name . ": " . $word . " " . $mark;
        self::gsave( $chat_id, $st );
        $mid = (string) ( $st['board_mid'] ?? '' );
        if ( $mid !== '' ) GRB_API::edit_message( $chat_id, $mid, self::g_board_text( $st ) );
    }

    private static function g_current_guid( array $st ): string {
        $order = (array) ( $st['order'] ?? [] );
        $idx = (int) ( $st['turn_idx'] ?? 0 );
        if ( empty( $order ) ) return '';
        $idx = $idx % count( $order );
        return (string) $order[ $idx ];
    }

    private static function g_prompt( string $chat_id ): void {
        $st = self::gget( $chat_id );
        if ( empty( $st ) || ( $st['phase'] ?? '' ) !== 'play' ) return;
        $order = (array) ( $st['order'] ?? [] );
        if ( count( $order ) <= 1 ) { self::g_finish( $chat_id ); return; }

        $idx = (int) $st['turn_idx'] % count( $order );
        $st['turn_idx'] = $idx;
        $guid = (string) $order[ $idx ];
        $name = (string) ( $st['players'][ $guid ] ?? 'بازیکن' );
        $letter = (string) $st['letter'];
        $st['deadline'] = time() + self::T_TURN;
        self::gsave( $chat_id, $st );

        // زمان‌بندِ تایم‌اوت
        if ( function_exists( 'wp_schedule_single_event' ) ) {
            wp_schedule_single_event( time() + self::T_TURN + 1, 'grb_wbg_tick', [ $chat_id, (int) $st['deadline'] ] );
        }

        $hint = $letter === ''
            ? "یک کلمه در موضوعِ «" . self::topic_label( (string) $st['topic'] ) . "» بفرست."
            : "کلمه‌ای در موضوعِ «" . self::topic_label( (string) $st['topic'] ) . "» که با حرفِ «" . $letter . "» شروع شود بفرست.";
        self::gsend( $chat_id,
            "🎯 نوبتِ «" . $name . "» است!\n🔗 " . $hint . "\n⏱ «" . self::fa_num( self::T_TURN ) . " ثانیه» فرصت داری.\n"
          . "👥 باقی‌مانده: " . self::fa_num( count( $order ) ) . " نفر"
        );
    }

    private static function g_handle_word( string $chat_id, string $sender_id, string $text ): bool {
        $st = self::gget( $chat_id );
        if ( empty( $st ) || ( $st['phase'] ?? '' ) !== 'play' ) return false;
        $cur = self::g_current_guid( $st );
        if ( ! self::gmatch( $sender_id, $cur ) ) return false; // فقط نفرِ نوبت‌دار

        $word = trim( preg_replace( '/\s+/u', ' ', $text ) );
        if ( $word === '' ) return false;
        if ( mb_strlen( $word, 'UTF-8' ) > self::WORD_MAXLEN ) { self::gsend( $chat_id, "کلمه خیلی بلند است؛ کوتاه‌تر بفرست." ); return true; }

        $name = (string) ( $st['players'][ $cur ] ?? 'بازیکن' );
        $pseudo = [ 'letter' => (string) $st['letter'], 'used' => (array) $st['used'], 'topic' => (string) $st['topic'] ];

        if ( self::validate_word( $pseudo, $word ) !== 'ok' ) {
            self::g_push_line( $chat_id, $st, $name, $word, '❌' );
            self::gsend( $chat_id, "🤖 واژه «" . $word . "» مورد تأیید نیست. لطفاً در زمان باقی‌مانده کلمه دیگری ارسال کنید. ⏳" );
            return true;
        }

        // معتبر → ثبت، حرفِ بعد، نوبتِ بعد
        $st['used'][]   = self::nrm( $word );
        $st['letter']   = self::last_letter( $word );
        self::g_push_line( $chat_id, $st, $name, $word, '☑️' );
        $st = self::gget( $chat_id ); // تازه‌سازی بعد از ذخیره در push_line
        $order = (array) $st['order'];
        $st['turn_idx'] = ( (int) $st['turn_idx'] + 1 ) % max( 1, count( $order ) );
        $st['deadline'] = 0;
        self::gsave( $chat_id, $st );
        self::g_prompt( $chat_id );
        return true;
    }

    /** بررسیِ تایم‌اوت (از کرون یا تنبل) */
    public static function g_tick( string $chat_id, int $deadline = 0 ): void {
        self::g_check_timeout( $chat_id, $deadline );
    }
    private static function g_check_timeout( string $chat_id, int $deadline = 0 ): void {
        $st = self::gget( $chat_id );
        if ( empty( $st ) || ( $st['phase'] ?? '' ) !== 'play' ) return;
        $dl = (int) ( $st['deadline'] ?? 0 );
        if ( $dl <= 0 || $dl > time() ) return;
        if ( $deadline > 0 && $deadline !== $dl ) return; // مربوط به نوبتِ قبلی

        // نفرِ نوبت‌دار حذف می‌شود
        $order = (array) $st['order'];
        if ( count( $order ) <= 1 ) { self::g_finish( $chat_id ); return; }
        $idx  = (int) $st['turn_idx'] % count( $order );
        $guid = (string) $order[ $idx ];
        $name = (string) ( $st['players'][ $guid ] ?? 'بازیکن' );

        self::g_push_line( $chat_id, $st, $name, '—', '⌛' );
        $st = self::gget( $chat_id );
        $order = (array) $st['order'];

        // حذف از لیست
        array_splice( $order, $idx, 1 );
        unset( $st['players'][ $guid ] );
        $st['order'] = $order;
        // حرف منتقل می‌شود؛ turn_idx همان جا می‌ماند (به نفرِ بعدی اشاره می‌کند)
        if ( ! empty( $order ) ) $st['turn_idx'] = $idx % count( $order );
        else $st['turn_idx'] = 0;
        $st['deadline'] = 0;
        self::gsave( $chat_id, $st );

        self::gsend( $chat_id, "⌛ «" . $name . "» در زمان مقرر کلمه‌ای نفرستاد و «حذف» شد!\n👥 باقی‌مانده: " . self::fa_num( count( $order ) ) . " نفر" );

        if ( count( $order ) <= 1 ) { self::g_finish( $chat_id ); return; }
        self::g_prompt( $chat_id );
    }

    private static function g_finish( string $chat_id ): void {
        $st = self::gget( $chat_id );
        self::gclear( $chat_id );
        if ( empty( $st ) ) return;
        $order = (array) ( $st['order'] ?? [] );
        if ( count( $order ) === 1 ) {
            $guid = (string) $order[0];
            $name = (string) ( $st['players'][ $guid ] ?? 'بازیکن' );
            self::gsend( $chat_id, "🏆 «پایانِ نبرد کلمات»\n━━━━━━━━━━━━━━\n🥇 برنده: «" . $name . "»\nتبریک! 🎉" );
        } else {
            self::gsend( $chat_id, "🏁 نبرد کلمات پایان یافت." );
        }
    }

}
