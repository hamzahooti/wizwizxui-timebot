<?php
/**
 * GRB_Spy — بازی «جاسوس» (توصیفی نوبتی) داخلِ ربات روبیکا
 *
 * مدلِ اجرا: کاملاً مبتنی بر چتِ خصوصی (relay) — مثلِ مافیا. هیچ گروهِ واقعی
 * لازم نیست؛ میزبان اتاق می‌سازد و کد می‌گیرد، بقیه با کد وارد می‌شوند و همه‌چیز
 * با پیامِ خصوصی برای تک‌تکِ بازیکن‌ها هدایت می‌شود. بازیِ آنلاین (صفِ خودکار) هم دارد.
 *
 * منطقِ بازی:
 *   ۱) یک «کلمهٔ مخفی» از بانکِ کلمات انتخاب می‌شود (مثلاً دریا 🌊).
 *   ۲) یک نفر به‌صورتِ تصادفی «جاسوس» می‌شود؛ بقیه «شهروند».
 *   ۳) شهروندها کلمه را می‌بینند؛ جاسوس کلمه را نمی‌داند.
 *   ۴) فازِ توصیفِ نوبتی: هر نفر در نوبتِ خود فقط «یک توصیفِ کوتاه» می‌نویسد.
 *      شهروند نباید خودِ کلمه را بگوید؛ جاسوس باید بلوف بزند تا لو نرود.
 *   ۵) رأی‌گیری: همه حدس می‌زنند جاسوس کیست.
 *   ۶) نتیجه:
 *      • اگر جاسوس لو برود (بیشترین رأی را بیاورد) → یک فرصتِ حدسِ کلمه دارد؛
 *        اگر درست حدس بزند «جاسوس» می‌برد، وگرنه «شهروندها» می‌برند.
 *      • اگر جاسوس لو نرود (اشتباه رأی دهند/مساوی شود) → «جاسوس» می‌برد.
 *
 * نکتهٔ فنی: ربات webhook/polling است و تایمر دقیق ندارد؛ پس بازی «استپ‌محور»
 * است و فازها هم با کاملِ شدنِ کنش‌ها و هم با تایمرِ پشتیبان (cron/tick) جلو می‌روند.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Spy {

    const OPT_ENABLED  = 'grb_spy_enabled';
    const OPT_DB_READY = 'grb_spy_db_ready';

    const MIN_PLAYERS = 3;
    const MAX_PLAYERS = 12;

    // ── زمان‌بندیِ فازها (ثانیه) ──
    const T_TURN  = 120;  // مهلتِ هر نفر برای توصیفِ نوبتش
    const T_VOTE  = 60;   // مهلتِ رأی‌گیری
    const T_GUESS = 45;   // مهلتِ حدسِ کلمه توسطِ جاسوس
    const T_MATCH = 60;   // شمارشِ معکوسِ شروعِ بازیِ آنلاین پس از حدِنصاب
    const ONLINE_TTL = 900;

    const DESC_MAXLEN = 60; // حداکثر طولِ یک توصیف

    /* ───────────────────────── فعال‌بودن و نصب ───────────────────────── */

    public static function is_enabled(): bool {
        return get_option( self::OPT_ENABLED, '1' ) !== '0';
    }

    public static function init(): void {
        if ( get_option( self::OPT_DB_READY ) !== GRB_VERSION ) {
            self::install_tables();
            update_option( self::OPT_DB_READY, GRB_VERSION );
        }
        add_action( 'grb_spy_cleanup', [ __CLASS__, 'cron_cleanup' ] );
        if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'grb_spy_cleanup' ) ) {
            wp_schedule_event( time() + 1200, 'hourly', 'grb_spy_cleanup' );
        }
        add_action( 'grb_spy_tick', [ __CLASS__, 'tick_rooms' ] );
    }

    private static function rooms_tbl(): string {
        global $wpdb; return $wpdb->prefix . 'grb_spy_rooms';
    }
    private static function players_tbl(): string {
        global $wpdb; return $wpdb->prefix . 'grb_spy_players';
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
            role VARCHAR(16) NOT NULL DEFAULT '',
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
        GRB_Database::set_state( $chat_id, 'spy_name', [ 'act' => $act ] );
        GRB_API::send_message_custom( $chat_id,
            "👋 قبل از شروعِ بازیِ جاسوس، اسمت را بفرست:\n(همین اسم به بقیه‌ی بازیکن‌ها نشان داده می‌شود)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'spy:menu', '🔙 بازگشت' ) ] ] )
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
    private static function default_settings(): array {
        return [ 'rounds' => 2 ];
    }
    private static function get_settings( array $room ): array {
        $d = json_decode( (string) ( $room['settings'] ?? '' ), true );
        if ( ! is_array( $d ) ) $d = self::default_settings();
        $r = (int) ( $d['rounds'] ?? 2 );
        if ( $r < 1 || $r > 3 ) $r = 2;
        $d['rounds'] = $r;
        return $d;
    }
    private static function save_settings( int $room_id, array $settings ): void {
        self::update_room( $room_id, [ 'settings' => wp_json_encode( $settings, JSON_UNESCAPED_UNICODE ) ] );
    }

    /* ───────────────────────── تایمر/تیکِ فازها ───────────────────────── */

    private static function schedule_tick( int $deadline ): void {
        if ( ! function_exists( 'wp_schedule_single_event' ) ) return;
        $when = max( time() + 1, $deadline + 1 );
        wp_schedule_single_event( $when, 'grb_spy_tick', [ (int) $deadline ] );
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
        if ( isset( $state['deadline'] ) ) {
            $state['deadline'] = 0;
            self::save_state( $room_id, $state );
        }
    }

    public static function tick_rooms(): void {
        global $wpdb;
        $now  = time();
        $rows = $wpdb->get_results(
            "SELECT id, status, state FROM " . self::rooms_tbl()
          . " WHERE status IN ('describe','vote','guess','matching')", ARRAY_A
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

        // قفلِ سبک
        $state['deadline'] = 0;
        self::save_state( $room_id, $state );

        switch ( $expected ) {
            case 'describe': self::pass_turn( $room_id, true );        break;
            case 'vote':     self::tally_vote( $room_id );             break;
            case 'guess':    self::resolve_guess( $room_id, null );    break;
            case 'matching': self::matching_deadline( $room_id );      break;
        }
    }

    /* ───────────────────────── کیبوردِ متنی (reply keyboard) ───────────────────────── */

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

    private static function clear_kp_all( int $room_id, ?string $exclude = null ): void {
        foreach ( self::roster( $room_id ) as $p ) {
            if ( $exclude !== null && (string) $p['chat_id'] === (string) $exclude ) continue;
            GRB_API::forget_text_buttons( (string) $p['chat_id'] );
        }
    }

    /* ───────────────────────── روتر اصلی ───────────────────────── */

    public static function maybe_handle( string $chat_id, string $text, string $button_id, array $msg, array $upd, $user, string $display_name ): bool {
        if ( ! self::is_enabled() ) return false;

        // تیکِ زمان‌بندی روی هر پیامِ جاسوس (پشتیبانِ کرون)
        self::tick_rooms();

        $mid = isset( $upd['inline_message'] )
            ? (string) ( $upd['inline_message']['message_id'] ?? $msg['message_id'] ?? '' )
            : '';

        // دکمه‌های جاسوس
        if ( $button_id === 'm:spy' || $button_id === 'spy:menu' ) { self::show_menu( $chat_id ); return true; }
        if ( strpos( $button_id, 'spy:' ) === 0 ) {
            self::handle_button( $chat_id, substr( $button_id, 4 ), $display_name, $mid );
            return true;
        }

        $state = is_object( $user ) ? (string) ( $user->state ?? 'idle' ) : 'idle';
        $t     = trim( $text );

        // گرفتنِ نام
        if ( $state === 'spy_name' ) {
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
        if ( $state === 'spy_code' ) {
            if ( $t === '🔴 انصراف' || $t === 'انصراف' || strpos( $t, '/start' ) === 0 ) {
                GRB_Database::set_state( $chat_id, 'idle' );
                self::show_menu( $chat_id );
                return true;
            }
            if ( $t !== '' ) { self::join_by_code( $chat_id, $t, $display_name ); return true; }
            return true;
        }

        // داخلِ لابی یا بازی
        if ( $state === 'spy_lobby' || $state === 'spy_play' ) {
            $room_id = self::current_room_id( $chat_id );
            if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); return false; }

            // /start → خروج نرم
            if ( $t !== '' && strpos( $t, '/start' ) === 0 ) {
                self::leave( $chat_id, true );
                return false;
            }

            // کلیک روی دکمه‌های دیگرِ ربات → بی‌اثر + یادآوری
            if ( $button_id !== '' && strpos( $button_id, 'spy:' ) !== 0 ) {
                GRB_API::send_message_custom( $chat_id,
                    "🕵️ شما داخلِ بازیِ «جاسوس» هستید و منوهای ربات موقتاً غیرفعال‌اند.\nبرای خروج «🔴 خروج از بازی» را بزنید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'spy:leave', '🔴 خروج از بازی' ) ] ] )
                );
                return true;
            }

            // متنِ آزاد در فازِ توصیف → توصیفِ نوبت (فقط بازیکنِ نوبت‌دار)
            if ( $t !== '' && $t[0] !== '/' && $state === 'spy_play' ) {
                self::handle_play_text( $room_id, $chat_id, $t );
                return true;
            }
            return true;
        }

        // برچسب‌های متنیِ منو
        if ( $t !== '' ) {
            if ( $t === '🕵️ جاسوس' || $t === 'جاسوس' || $t === 'بازی جاسوس' ) { self::show_menu( $chat_id ); return true; }
            if ( preg_match( '/^SP[-_]?[A-Z0-9]{4,8}$/i', $t ) ) { self::join_by_code( $chat_id, $t, $display_name ); return true; }
        }

        return false;
    }

    private static function handle_button( string $chat_id, string $action, string $display_name, string $mid = '' ): void {
        if ( strpos( $action, 'vote:' ) === 0 )  { self::cast_vote( $chat_id, substr( $action, 5 ) ); return; }
        if ( strpos( $action, 'guess:' ) === 0 ) { self::cast_guess( $chat_id, (int) substr( $action, 6 ) ); return; }

        switch ( $action ) {
            case 'menu':    self::show_menu( $chat_id ); return;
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
            case 'rounds':  self::cycle_rounds( $chat_id ); return;
            case 'pass':    self::host_pass( $chat_id ); return;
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
                GRB_API::send_message_custom( $chat_id,
                    "🕵️ شما در یک بازیِ در جریان هستید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'spy:leave', '🔴 خروج از بازی' ) ] ] )
                );
                return;
            }
        }
        $rows = [
            [ GRB_API::inline_button( 'spy:online', '🌐 بازی آنلاین' ) ],
            [ GRB_API::inline_button( 'spy:create', '👥 بازی با دوستان' ), GRB_API::inline_button( 'spy:join', '🔢 ورود با کد' ) ],
            [ GRB_API::inline_button( 'spy:rules',  '📖 قوانین' ), GRB_API::inline_button( 'game:menu', '🚪 خروج' ) ],
        ];
        GRB_API::send_message_custom( $chat_id,
            "«🕵️ بازی جاسوس»\n━━━━━━━━━━━━━━\n"
          . "یک کلمهٔ مخفی انتخاب می‌شود و یک نفر «جاسوس» می‌شود.\n"
          . "همه جز جاسوس کلمه را می‌بینند؛ بعد نوبتی یک توصیفِ کوتاه می‌گویید.\n"
          . "جاسوس باید بلوف بزند تا لو نرود و بقیه باید او را پیدا کنند!\n\n"
          . "👥 از «" . self::fa_num( self::MIN_PLAYERS ) . "» تا «" . self::fa_num( self::MAX_PLAYERS ) . "» نفر\n\n"
          . "🌐 «بازی آنلاین» — بدونِ دعوت؛ منتظر بمان تا هم‌بازی پیدا شود\n"
          . "➕ «ساخت بازی» — کد بساز و برای دوستانت بفرست\n"
          . "🔢 «ورود با کد» — به اتاقِ یک دوست بپیوند",
            GRB_API::inline_keypad( $rows )
        );
    }

    private static function show_rules( string $chat_id ): void {
        $txt =
            "«📖 قوانین جاسوس»\n━━━━━━━━━━━━━━\n"
          . "🔑 یک «کلمهٔ مخفی» انتخاب می‌شود (مثلاً دریا 🌊).\n"
          . "🕵️ یک نفر تصادفی «جاسوس» می‌شود و کلمه را نمی‌بیند؛ بقیه «شهروند» کلمه را می‌بینند.\n\n"
          . "🔁 فازِ توصیفِ نوبتی:\n"
          . "• هر نفر در نوبتِ خود فقط «یک توصیفِ کوتاه» می‌نویسد.\n"
          . "• شهروند نباید خودِ کلمه را مستقیم بگوید.\n"
          . "• توصیف نباید بلند یا تکراری باشد.\n"
          . "• جاسوس کلمه را نمی‌داند؛ باید با شنیدنِ توصیف‌ها بلوف بزند.\n\n"
          . "🗳 رأی‌گیری:\n"
          . "• در پایان، همه حدس می‌زنند جاسوس کیست.\n\n"
          . "🏁 نتیجه:\n"
          . "• اگر جاسوس بیشترین رأی را بیاورد (لو برود) یک فرصتِ حدسِ کلمه دارد؛\n"
          . "  اگر کلمه را درست حدس بزند «جاسوس» می‌برد، وگرنه «شهروندها» می‌برند.\n"
          . "• اگر جاسوس لو نرود (رأی اشتباه/مساوی) → «جاسوس» می‌برد.\n\n"
          . "⏱ همهٔ فازها با تایمر به‌صورتِ خودکار جلو می‌روند.";
        GRB_API::send_message_custom( $chat_id, $txt,
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'spy:menu', '🔙 بازگشت' ) ] ] )
        );
    }

    private static function prompt_code( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'spy_code' );
        GRB_API::send_message_custom( $chat_id,
            "🔢 کدِ اتاقی که از میزبان گرفتی را بفرست:\n(مثل SP7K2P9)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'spy:menu', '🔙 بازگشت' ) ] ] )
        );
    }

    /* ───────────────────────── لابی ───────────────────────── */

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
            'settings'   => wp_json_encode( self::default_settings(), JSON_UNESCAPED_UNICODE ),
            'state'      => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ),
            'updated_at' => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%s','%s','%s','%s' ] );
        $room_id = (int) $wpdb->insert_id;

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id'    => $room_id,
            'chat_id'    => $chat_id,
            'name'       => $name !== '' ? $name : 'میزبان',
            'role'       => '',
            'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s','%s' ] );

        GRB_Database::set_state( $chat_id, 'spy_lobby' );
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
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'spy:join', '🔢 ورود با کد' ) ], [ GRB_API::inline_button( 'spy:menu', '🔙 بازگشت' ) ] ] ) );
            return;
        }
        $room_id = (int) $room['id'];

        if ( $room['status'] !== 'lobby' ) {
            GRB_API::send_message_custom( $chat_id, "⛔ این بازی شروع شده و دیگر نمی‌توان وارد شد." );
            return;
        }
        if ( self::player_in( $room_id, $chat_id ) ) {
            GRB_Database::set_state( $chat_id, 'spy_lobby' );
            self::show_lobby_to( $room_id, $chat_id );
            return;
        }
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
            'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s','%s' ] );

        GRB_Database::set_state( $chat_id, 'spy_lobby' );

        $jn = $name !== '' ? $name : 'بازیکن';
        self::broadcast( $room_id, "✅ «" . $jn . "» وارد بازی شد.", null, $chat_id );
        self::refresh_lobby_all( $room_id );
    }

    private static function refresh_lobby_all( int $room_id ): void {
        foreach ( self::roster( $room_id ) as $p ) {
            self::show_lobby_to( $room_id, (string) $p['chat_id'] );
        }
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
        if ( (string) $room['host'] !== (string) $chat_id ) {
            GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند تعدادِ دورها را تنظیم کند." );
            return;
        }
        $settings = self::get_settings( $room );
        $settings['rounds'] = ( $settings['rounds'] % 3 ) + 1; // 1→2→3→1
        self::save_settings( $room_id, $settings );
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
            "«🕵️ لابیِ جاسوس»\n━━━━━━━━━━━━━━\n"
          . "🔢 کدِ اتاق: [" . $room['code'] . "]\n"
          . "(👥 بازیکن‌ها " . self::fa_num( $n ) . "/" . self::fa_num( self::MAX_PLAYERS ) . ":\n"
          . rtrim( $list, "\n" ) . ")\n"
          . "🔁 تعدادِ دورِ توصیف: «" . self::fa_num( $settings['rounds'] ) . "» (هر نفر در هر دور یک توصیف)\n";

        $rows = [];
        if ( $is_host ) {
            $rows[] = [ GRB_API::inline_button( 'spy:rounds', '🔁 تغییرِ تعدادِ دور (' . self::fa_num( $settings['rounds'] ) . ')' ) ];
            if ( $n >= self::MIN_PLAYERS ) {
                $rows[] = [ GRB_API::inline_button( 'spy:start', '🚀 شروع بازی' ) ];
            } else {
                $need = self::MIN_PLAYERS - $n;
                $txt .= "\n⏳ برای شروع حداقل «" . self::fa_num( self::MIN_PLAYERS ) . "» نفر لازم است (" . self::fa_num( $need ) . " نفرِ دیگر).";
            }
            $rows[] = [ GRB_API::inline_button( 'spy:cancel', '🚫 لغو اتاق' ) ];
        } else {
            $txt .= "\n⏳ منتظرِ شروعِ بازی توسطِ میزبان بمان…";
            $rows[] = [ GRB_API::inline_button( 'spy:leave', '🚪 خروج' ) ];
        }

        GRB_API::send_message_custom( $chat_id, $txt, GRB_API::inline_keypad( $rows ) );
    }

    /* ───────────────────────── بازیِ آنلاین (صفِ خودکار) ───────────────────────── */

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
            'settings'   => wp_json_encode( self::default_settings(), JSON_UNESCAPED_UNICODE ),
            'state'      => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ),
            'updated_at' => current_time( 'mysql' ),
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
            if ( $room && $room['status'] !== 'ended' ) {
                GRB_API::send_message_custom( $chat_id, "🕵️ شما همین حالا در یک بازیِ در جریان هستید." );
                return;
            }
        }

        $room_id = self::get_or_make_matching_room();
        if ( count( self::roster( $room_id ) ) >= self::MAX_PLAYERS ) {
            $room_id = self::get_or_make_matching_room();
        }

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id'    => $room_id,
            'chat_id'    => $chat_id,
            'name'       => $name !== '' ? $name : 'بازیکن',
            'role'       => '',
            'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%s','%s' ] );

        GRB_Database::set_state( $chat_id, 'spy_lobby' );

        $jn = $name !== '' ? $name : 'بازیکن';
        self::broadcast( $room_id, "🌐 «" . $jn . "» به صفِ آنلاین پیوست.", null, $chat_id );

        $n = count( self::roster( $room_id ) );

        if ( $n >= self::MAX_PLAYERS ) {
            self::start_online( $room_id );
            return;
        }

        $room  = self::get_room( $room_id );
        $state = self::get_state( $room );
        if ( $n >= self::MIN_PLAYERS ) {
            $was_counting = ( (int) ( $state['deadline'] ?? 0 ) > time() );
            self::arm_deadline( $room_id, self::T_MATCH );
            if ( $was_counting ) {
                self::broadcast( $room_id,
                    "🆕 «" . $jn . "» اضافه شد؛ شمارشِ معکوس از نو روی «" . self::fa_num( self::T_MATCH ) . " ثانیه» تنظیم شد."
                );
            } else {
                self::broadcast( $room_id,
                    "✅ به حدِنصاب رسیدیم! بازی تا «" . self::fa_num( self::T_MATCH ) . " ثانیه» دیگر به‌صورتِ خودکار شروع می‌شود.\n"
                  . "👥 تا آن زمان هرکس برسد اضافه می‌شود (حداکثر " . self::fa_num( self::MAX_PLAYERS ) . " نفر)."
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

        $txt = "«🌐 بازیِ آنلاینِ جاسوس»\n━━━━━━━━━━━━━━\n"
             . "(👥 بازیکنانِ آماده " . self::fa_num( $n ) . "/" . self::fa_num( self::MAX_PLAYERS ) . ":\n"
             . rtrim( $list, "\n" ) . ")\n\n";
        if ( $n < self::MIN_PLAYERS ) {
            $need = self::MIN_PLAYERS - $n;
            $txt .= "⏳ منتظرِ " . self::fa_num( $need ) . " بازیکنِ دیگر تا رسیدن به حدِنصاب…";
        } else {
            $txt .= "✅ به حدِنصاب رسیده‌ایم؛ بازی به‌زودی به‌صورت خودکار شروع می‌شود.";
        }

        self::send_to( $chat_id, $txt, GRB_API::inline_keypad( [
            [ GRB_API::inline_button( 'spy:leave', '🚪 خروج از صف' ) ],
        ] ) );
    }

    private static function matching_deadline( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'matching' ) return;
        $n = count( self::roster( $room_id ) );
        if ( $n >= self::MIN_PLAYERS ) {
            self::start_online( $room_id );
        } else {
            self::clear_deadline( $room_id );
        }
    }

    private static function start_online( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'matching' ) return;
        $players = self::roster( $room_id );
        if ( count( $players ) < self::MIN_PLAYERS ) { self::clear_deadline( $room_id ); return; }

        $host = (string) $players[0]['chat_id'];
        self::update_room( $room_id, [ 'host' => $host, 'status' => 'lobby' ] );
        self::launch_game( $room_id );
    }

    /* ───────────────────────── شروعِ بازی ───────────────────────── */

    private static function start_game( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'lobby' ) return;
        if ( (string) $room['host'] !== (string) $chat_id ) {
            GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند بازی را شروع کند." );
            return;
        }
        if ( count( self::roster( $room_id ) ) < self::MIN_PLAYERS ) {
            GRB_API::send_message_custom( $chat_id, "برای شروع حداقل «" . self::fa_num( self::MIN_PLAYERS ) . "» نفر لازم است." );
            return;
        }
        self::launch_game( $room_id );
    }

    private static function launch_game( int $room_id ): void {
        global $wpdb;
        $players = self::roster( $room_id );
        $n = count( $players );
        if ( $n < self::MIN_PLAYERS ) { self::clear_deadline( $room_id ); return; }

        // انتخابِ کلمه و دستهٔ آن
        list( $word, $cat_key, $cat_label, $decoys ) = self::pick_word();

        // انتخابِ جاسوسِ تصادفی
        $spy_idx = random_int( 0, $n - 1 );
        $spy_pid = (int) $players[ $spy_idx ]['id'];
        foreach ( $players as $idx => $p ) {
            $role = ( (int) $p['id'] === $spy_pid ) ? 'spy' : 'citizen';
            $wpdb->update( self::players_tbl(), [ 'role' => $role ], [ 'id' => (int) $p['id'] ] );
        }

        // ترتیبِ نوبت‌ها (بُر زده)
        $order = array_map( function( $p ) { return (int) $p['id']; }, $players );
        shuffle( $order );

        $settings = self::get_settings( self::get_room( $room_id ) );

        $state = [
            'word'      => $word,
            'cat'       => $cat_label,
            'cat_key'   => $cat_key,
            'spy'       => $spy_pid,
            'order'     => $order,
            'turn'      => 0,
            'round'     => 1,
            'rounds'    => (int) $settings['rounds'],
            'descs'     => [],   // [ ['pid'=>, 'name'=>, 'text'=>] ]
            'vote'      => [],
            'deadline'  => 0,
            'guess_opts'=> [],
        ];
        self::update_room( $room_id, [ 'status' => 'describe' ] );
        self::save_state( $room_id, $state );

        // اعلامِ شروع + ترتیبِ نوبت‌ها
        $names = array_map( function( $p ) { return $p['name']; }, $players );
        $order_names = [];
        foreach ( $order as $pid ) {
            $pl = self::player_by_id( (int) $pid );
            if ( $pl ) $order_names[] = $pl['name'];
        }
        $intro = "🕵️ بازیِ جاسوس شروع شد!\n\n👥 بازیکنان:\n" . implode( '، ', $names )
               . "\n\n🔢 ترتیبِ نوبت:\n" . implode( ' ← ', $order_names )
               . "\n\n🤫 در حالِ توزیعِ نقش‌ها و کلمهٔ مخفی…";
        self::broadcast( $room_id, $intro );

        // ثبتِ گزینه‌های حدسِ کلمه برای فازِ حدس (کلمهٔ واقعی + چند طعمه)
        $opts = $decoys;
        $opts[] = $word;
        $opts = array_values( array_unique( $opts ) );
        shuffle( $opts );
        $state = self::get_state( self::get_room( $room_id ) );
        $state['guess_opts'] = $opts;
        self::save_state( $room_id, $state );

        // پیامِ نقش به هر بازیکن
        foreach ( $players as $p ) {
            GRB_Database::set_state( (string) $p['chat_id'], 'spy_play' );
            if ( (int) $p['id'] === $spy_pid ) {
                self::send_to( (string) $p['chat_id'],
                    "🤫 نقشِ تو: «جاسوس»\n━━━━━━━━━━━━━━\n"
                  . "❌ تو کلمه را نمی‌دانی!\n"
                  . "🎯 با شنیدنِ توصیف‌های بقیه سعی کن بفهمی کلمه چیست و خودت هم یک توصیفِ مبهم بگو تا لو نروی.\n"
                  . "دستهٔ کلمه: «" . $cat_label . "»"
                );
            } else {
                self::send_to( (string) $p['chat_id'],
                    "👤 شما «شهروند» هستید\n━━━━━━━━━━━━━━\n"
                  . "📂 دسته‌بندی: " . $cat_label . "\n"
                  . "(🔑 واژه مخفی: " . $word . ")\n\n"
                  . "🎙 در نوبتت یک توصیفِ کوتاه بگو که کلمه را لو ندهد و همچین نشان دهد تو جاسوس نیستی.\n"
                  . "⚠️ خودِ کلمه را مستقیم نگو!"
                );
            }
        }

        self::prompt_turn( $room_id );
    }

    /* ───────────────────────── فازِ توصیفِ نوبتی ───────────────────────── */

    private static function prompt_turn( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'describe' ) return;
        $state = self::get_state( $room );
        $order = (array) ( $state['order'] ?? [] );
        $turn  = (int) ( $state['turn'] ?? 0 );

        if ( ! isset( $order[ $turn ] ) ) { self::begin_vote( $room_id ); return; }
        $cur_pid = (int) $order[ $turn ];
        $cur = self::player_by_id( $cur_pid );
        if ( ! $cur ) { self::advance_turn( $room_id ); return; }

        $round  = (int) ( $state['round'] ?? 1 );
        $rounds = (int) ( $state['rounds'] ?? 1 );

        self::arm_deadline( $room_id, self::T_TURN );

        // اعلام به همه که نوبتِ چه کسی است
        self::clear_kp_all( $room_id, (string) $cur['chat_id'] );
        self::broadcast( $room_id,
            "🎙 دورِ «" . self::fa_num( $round ) . "/" . self::fa_num( $rounds ) . "» — نوبتِ «" . $cur['name'] . "» است.\n"
          . "⏱ تا «" . self::fa_num( self::T_TURN ) . " ثانیه» فرصت دارد یک توصیفِ کوتاه بنویسد.",
            null, (string) $cur['chat_id']
        );

        // پیامِ ویژه برای بازیکنِ نوبت‌دار
        $rows = [ [ GRB_API::inline_button( 'spy:pass', '⏭ رد کردنِ نوبت' ) ], [ GRB_API::inline_button( 'spy:leave', '🔴 خروج از بازی' ) ] ];
        $is_spy = ( (int) $cur['id'] === (int) $state['spy'] );
        $tail = $is_spy
            ? "🤫 یادت باشد تو جاسوسی؛ سرنخی مبهم بنویس تا لو نروی."
            : "⚠️ خودِ کلمه را ننویسید.\n⏳ کوتاه، طبیعی و هوشمندانه پاسخ دهید.";
        self::send_keys( (string) $cur['chat_id'],
            "«🎙 نوبت شماست!»\n\n"
          . "(💭 یک سرنخ کوتاه و یک‌جمله‌ای بنویسید. سرنخ باید به کلمه مرتبط باشد، اما آن را فاش نکند)\n\n"
          . $tail,
            $rows
        );
    }

    private static function handle_play_text( int $room_id, string $chat_id, string $text ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;

        // فقط در فازِ توصیف، متن معنا دارد
        if ( $room['status'] !== 'describe' ) {
            self::send_to( $chat_id,
                $room['status'] === 'vote'  ? "🗳 الان فازِ رأی‌گیری است؛ از دکمه‌ها استفاده کن."
              : ( $room['status'] === 'guess' ? "⏳ منتظرِ حدسِ جاسوس هستیم." : "⏳ صبر کن…" )
            );
            return;
        }

        $state = self::get_state( $room );
        $order = (array) ( $state['order'] ?? [] );
        $turn  = (int) ( $state['turn'] ?? 0 );
        $cur_pid = isset( $order[ $turn ] ) ? (int) $order[ $turn ] : 0;
        $me = self::player_in( $room_id, $chat_id );
        if ( ! $me ) return;

        if ( (int) $me['id'] !== $cur_pid ) {
            self::send_to( $chat_id, "⏳ الان نوبتِ تو نیست؛ منتظر بمان." );
            return;
        }

        // اعتبارسنجیِ توصیف
        $desc = trim( preg_replace( '/\s+/u', ' ', $text ) );
        if ( mb_strlen( $desc, 'UTF-8' ) > self::DESC_MAXLEN ) {
            self::send_to( $chat_id, "✂️ توصیفت خیلی بلند است؛ کوتاه‌تر و در حدِ یک جمله بگو (حداکثر " . self::fa_num( self::DESC_MAXLEN ) . " نویسه)." );
            return;
        }
        // شهروند نباید خودِ کلمه را بگوید
        if ( (int) $me['id'] !== (int) $state['spy'] ) {
            $w = self::norm( (string) $state['word'] );
            if ( $w !== '' && mb_strpos( self::norm( $desc ), $w ) !== false ) {
                self::send_to( $chat_id, "🚫 نباید خودِ کلمه را مستقیم بگویی! یک توصیفِ غیرمستقیم بنویس." );
                return;
            }
        }
        // توصیفِ تکراری ممنوع
        foreach ( (array) ( $state['descs'] ?? [] ) as $d ) {
            if ( self::norm( (string) ( $d['text'] ?? '' ) ) === self::norm( $desc ) && $desc !== '' ) {
                self::send_to( $chat_id, "🔁 این توصیف قبلاً گفته شده؛ یک چیزِ تازه بگو." );
                return;
            }
        }

        $state['descs'][] = [ 'pid' => (int) $me['id'], 'name' => $me['name'], 'text' => $desc ];
        self::save_state( $room_id, $state );

        GRB_API::forget_text_buttons( $chat_id );
        self::send_to( $chat_id, "✅ توصیفت ثبت شد." );
        self::broadcast( $room_id, "🗣 «" . $me['name'] . "»: " . $desc );

        self::advance_turn( $room_id );
    }

    /** میزبان یا بازیکنِ نوبت‌دار نوبت را رد می‌کند (دکمه) */
    private static function host_pass( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'describe' ) return;
        $state = self::get_state( $room );
        $order = (array) ( $state['order'] ?? [] );
        $turn  = (int) ( $state['turn'] ?? 0 );
        $cur_pid = isset( $order[ $turn ] ) ? (int) $order[ $turn ] : 0;
        $me = self::player_in( $room_id, $chat_id );
        if ( ! $me || (int) $me['id'] !== $cur_pid ) {
            self::send_to( $chat_id, "⏳ الان نوبتِ تو نیست." );
            return;
        }
        GRB_API::forget_text_buttons( $chat_id );
        self::pass_turn( $room_id, false );
    }

    private static function pass_turn( int $room_id, bool $by_timeout ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'describe' ) return;
        $state = self::get_state( $room );
        $order = (array) ( $state['order'] ?? [] );
        $turn  = (int) ( $state['turn'] ?? 0 );
        $cur_pid = isset( $order[ $turn ] ) ? (int) $order[ $turn ] : 0;
        $cur = self::player_by_id( $cur_pid );
        $name = $cur ? $cur['name'] : 'بازیکن';

        $state['descs'][] = [ 'pid' => $cur_pid, 'name' => $name, 'text' => '—' ];
        self::save_state( $room_id, $state );

        self::broadcast( $room_id, ( $by_timeout ? "⏱ زمانِ «" : "⏭ «" ) . $name . "» " . ( $by_timeout ? "تمام شد؛ نوبتش رد شد." : "نوبتش را رد کرد." ) );
        self::advance_turn( $room_id );
    }

    private static function advance_turn( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'describe' ) return;
        $state = self::get_state( $room );
        $order  = (array) ( $state['order'] ?? [] );
        $turn   = (int) ( $state['turn'] ?? 0 ) + 1;
        $round  = (int) ( $state['round'] ?? 1 );
        $rounds = (int) ( $state['rounds'] ?? 1 );

        if ( $turn >= count( $order ) ) {
            $turn = 0;
            $round++;
        }

        if ( $round > $rounds ) {
            self::begin_vote( $room_id );
            return;
        }

        $state['turn']  = $turn;
        $state['round'] = $round;
        self::save_state( $room_id, $state );
        self::prompt_turn( $room_id );
    }

    /* ───────────────────────── رأی‌گیری ───────────────────────── */

    private static function begin_vote( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        self::clear_kp_all( $room_id );
        self::update_room( $room_id, [ 'status' => 'vote' ] );
        $state = self::get_state( self::get_room( $room_id ) );
        $state['vote'] = [];
        $state['deadline'] = time() + self::T_VOTE;
        self::save_state( $room_id, $state );
        self::schedule_tick( $state['deadline'] );

        self::broadcast( $room_id,
            "🗳 مرحلهٔ رأی‌گیری!\n━━━━━━━━━━━━━━\n"
          . "به نظرت چه کسی جاسوس است؟ «" . self::fa_num( self::T_VOTE ) . " ثانیه» فرصت داری."
        );

        $players = self::roster( $room_id );
        foreach ( $players as $p ) {
            $rows = [];
            foreach ( $players as $t ) {
                if ( (string) $t['chat_id'] === (string) $p['chat_id'] ) continue;
                $rows[] = [ GRB_API::inline_button( 'spy:vote:' . (int) $t['id'], $t['name'] ) ];
            }
            self::send_keys( (string) $p['chat_id'], "🗳 جاسوس کیست؟", $rows );
        }
    }

    private static function cast_vote( string $chat_id, string $target ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'vote' ) { GRB_API::send_message_custom( $chat_id, "الان فازِ رأی‌گیری نیست." ); return; }
        $me = self::player_in( $room_id, $chat_id );
        if ( ! $me ) return;

        $pid = (int) $target;
        $tgt = self::player_by_id( $pid );
        if ( ! $tgt || (int) $tgt['room_id'] !== $room_id ) {
            GRB_API::send_message_custom( $chat_id, "این هدف معتبر نیست." );
            return;
        }
        $state = self::get_state( $room );
        $state['vote'][ $chat_id ] = $pid;
        self::save_state( $room_id, $state );

        GRB_API::forget_text_buttons( $chat_id );
        self::send_to( $chat_id, "✅ رأیِ تو ثبت شد: " . $tgt['name'] );
        self::broadcast( $room_id, "🗳 «" . $me['name'] . "» رأی داد.", null, $chat_id );

        self::maybe_tally( $room_id );
    }

    private static function maybe_tally( int $room_id ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'vote' ) return;
        $state = self::get_state( $room );
        $voted = isset( $state['vote'] ) ? array_keys( $state['vote'] ) : [];
        $all_ids = array_map( function( $p ) { return (string) $p['chat_id']; }, self::roster( $room_id ) );
        if ( empty( array_diff( $all_ids, $voted ) ) ) {
            self::tally_vote( $room_id );
        }
    }

    private static function tally_vote( int $room_id ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'vote' ) return;
        $state = self::get_state( $room );
        $votes = (array) ( $state['vote'] ?? [] );
        $spy_pid = (int) ( $state['spy'] ?? 0 );

        $tally = [];
        foreach ( $votes as $voter => $pid ) {
            $pid = (int) $pid;
            if ( $pid <= 0 ) continue;
            $tally[ $pid ] = ( $tally[ $pid ] ?? 0 ) + 1;
        }

        $report = "🗳 نتیجهٔ رأی‌گیری:\n";
        if ( empty( $tally ) ) {
            $report .= "هیچ رأیی ثبت نشد.";
        } else {
            arsort( $tally );
            foreach ( $tally as $pid => $cnt ) {
                $pl = self::player_by_id( (int) $pid );
                if ( $pl ) $report .= "• " . $pl['name'] . ": " . self::fa_num( $cnt ) . " رأی\n";
            }
        }
        self::broadcast( $room_id, $report );

        // تعیینِ متهمِ صدرنشین (تک‌نفره)
        $accused = 0;
        if ( ! empty( $tally ) ) {
            $max = max( $tally );
            $top = array_keys( $tally, $max );
            if ( count( $top ) === 1 ) $accused = (int) $top[0];
        }

        if ( $accused === $spy_pid && $accused > 0 ) {
            // جاسوس لو رفت → فرصتِ حدسِ کلمه
            self::begin_guess( $room_id );
            return;
        }

        // جاسوس لو نرفت → جاسوس می‌برد
        $reason = ( $accused > 0 )
            ? "شهروندها به نفرِ اشتباه رأی دادند."
            : "رأی‌ها به اجماع نرسید.";
        self::end_game( $room_id, 'spy', "🕵️ جاسوس لو نرفت! " . $reason );
    }

    /* ───────────────────────── حدسِ کلمه توسطِ جاسوس ───────────────────────── */

    private static function begin_guess( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $spy = self::player_by_id( (int) ( $state['spy'] ?? 0 ) );
        if ( ! $spy ) { self::end_game( $room_id, 'citizen', "جاسوس در دسترس نیست." ); return; }

        self::clear_kp_all( $room_id );
        self::update_room( $room_id, [ 'status' => 'guess' ] );
        $state['deadline'] = time() + self::T_GUESS;
        self::save_state( $room_id, $state );
        self::schedule_tick( $state['deadline'] );

        self::broadcast( $room_id,
            "😮 جاسوس لو رفت! جاسوس «" . $spy['name'] . "» بود.\n"
          . "🎯 حالا «" . $spy['name'] . "» یک فرصت دارد کلمه را حدس بزند؛ اگر درست بگوید باز هم می‌برد!\n"
          . "⏱ تا «" . self::fa_num( self::T_GUESS ) . " ثانیه».",
            null, (string) $spy['chat_id']
        );

        $opts = (array) ( $state['guess_opts'] ?? [] );
        $rows = [];
        foreach ( $opts as $i => $w ) {
            $rows[] = [ GRB_API::inline_button( 'spy:guess:' . (int) $i, (string) $w ) ];
        }
        self::send_keys( (string) $spy['chat_id'],
            "🎯 تو لو رفتی! حالا حدس بزن کلمهٔ مخفی کدام بود:",
            $rows
        );
    }

    private static function cast_guess( string $chat_id, int $idx ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'guess' ) { GRB_API::send_message_custom( $chat_id, "الان فازِ حدس نیست." ); return; }
        $state = self::get_state( $room );
        $spy = self::player_by_id( (int) ( $state['spy'] ?? 0 ) );
        if ( ! $spy || (string) $spy['chat_id'] !== (string) $chat_id ) {
            GRB_API::send_message_custom( $chat_id, "فقط جاسوس می‌تواند حدس بزند." );
            return;
        }
        $opts = (array) ( $state['guess_opts'] ?? [] );
        $picked = isset( $opts[ $idx ] ) ? (string) $opts[ $idx ] : '';
        GRB_API::forget_text_buttons( $chat_id );
        self::resolve_guess( $room_id, $picked );
    }

    /** $picked === null یعنی مهلت تمام شد (حدس ثبت نشد) */
    private static function resolve_guess( int $room_id, ?string $picked ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'guess' ) return;
        $state = self::get_state( $room );
        $word = (string) ( $state['word'] ?? '' );
        $spy  = self::player_by_id( (int) ( $state['spy'] ?? 0 ) );
        $spy_name = $spy ? $spy['name'] : 'جاسوس';

        if ( $picked === null ) {
            self::end_game( $room_id, 'citizen', "⏱ جاسوس «" . $spy_name . "» به‌موقع حدس نزد." );
            return;
        }
        if ( self::norm( $picked ) === self::norm( $word ) ) {
            self::end_game( $room_id, 'spy', "🎯 جاسوس «" . $spy_name . "» با وجودِ لو رفتن، کلمه را درست حدس زد!" );
        } else {
            self::end_game( $room_id, 'citizen', "❌ جاسوس «" . $spy_name . "» اشتباه حدس زد (گفت: «" . $picked . "»)." );
        }
    }

    /* ───────────────────────── پایانِ بازی ───────────────────────── */

    private static function end_game( int $room_id, string $winner, string $detail ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $word = (string) ( $state['word'] ?? '' );
        $spy_pid = (int) ( $state['spy'] ?? 0 );
        $spy  = self::player_by_id( $spy_pid );
        $spy_name = $spy ? $spy['name'] : '—';

        self::clear_kp_all( $room_id );

        $team_name = ( $winner === 'spy' ) ? 'تیمِ جاسوس' : 'تیمِ شهروندها';

        // فهرستِ نقش‌ها
        $role_lines = [];
        foreach ( self::roster( $room_id ) as $p ) {
            $is_spy = ( (int) $p['id'] === $spy_pid );
            $role_lines[] = "• " . $p['name'] . " — " . ( $is_spy ? "🕵️ جاسوس" : "🧑 شهروند" );
        }

        $duration = self::fa_duration( self::elapsed_secs( (string) ( $room['created_at'] ?? '' ) ) );

        // بلوکِ نتیجهٔ مشترک — با Bold «...» و Quote (...)
        $result = "🎉 «" . $team_name . "» پیروز شد!\n"
                . "━━━━━━━━━━━━━━\n"
                . ( $detail !== '' ? $detail . "\n\n" : "" )
                . "🔍 «نقش‌ها»:\n" . implode( "\n", $role_lines ) . "\n"
                . "━━━━━━━━━━━━━━\n"
                . "📝 «کلمهٔ بازی»:\n" . $word . "\n\n"
                . "🤫 «جاسوس»:\n" . $spy_name . "\n\n"
                . "⏱ «مدتِ زمانِ بازی»:\n" . $duration;

        $rows = [
            [ GRB_API::inline_button( 'spy:menu', '🔁 بازیِ جدید' ) ],
            [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ],
        ];

        foreach ( self::roster( $room_id ) as $p ) {
            $my_team = ( (int) $p['id'] === $spy_pid ) ? 'spy' : 'citizen';
            $won     = ( $my_team === $winner );
            $banner  = $won
                ? "🏆 «پایانِ بازیِ جاسوس»\n\n(🎉 تبریک! تو برندهٔ این بازی شدی)\n━━━━━━━━━━━━━━\n"
                : "💀 «پایانِ بازیِ جاسوس»\n\n(🥀 این دور را واگذار کردی؛ دفعهٔ بعد جبران کن)\n━━━━━━━━━━━━━━\n";
            GRB_API::forget_text_buttons( (string) $p['chat_id'] );
            GRB_API::send_message_custom( (string) $p['chat_id'], $banner . $result, GRB_API::inline_keypad( $rows ) );
            GRB_Database::set_state( (string) $p['chat_id'], 'idle' );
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
                [ GRB_API::inline_button( 'spy:leaveyes', '✅ بله، خروج' ), GRB_API::inline_button( 'spy:leaveno', '↩️ نه، ادامه' ) ],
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

        // لابی یا صفِ آنلاین: حذفِ ساده
        if ( $room['status'] === 'lobby' || $room['status'] === 'matching' ) {
            global $wpdb;
            $wpdb->delete( self::players_tbl(), [ 'room_id' => $room_id, 'chat_id' => $chat_id ] );
            GRB_Database::set_state( $chat_id, 'idle' );

            if ( $room['status'] === 'matching' ) {
                if ( ! $silent ) GRB_Games::open_hub( $chat_id );
                $remaining = self::roster( $room_id );
                if ( empty( $remaining ) ) { self::destroy_room( $room_id, false ); return; }
                self::broadcast( $room_id, "👋 «" . $myname . "» از صف خارج شد." );
                if ( count( $remaining ) < self::MIN_PLAYERS ) self::clear_deadline( $room_id );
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

        if ( $room['status'] === 'ended' ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            if ( ! $silent ) self::show_menu( $chat_id );
            return;
        }

        // وسطِ بازی (describe/vote/guess): خروجِ یک نفر بازی را به‌هم می‌زند → بازی لغو می‌شود
        global $wpdb;
        self::clear_kp_all( $room_id );
        $state = self::get_state( $room );
        $word = (string) ( $state['word'] ?? '' );
        $spy  = self::player_by_id( (int) ( $state['spy'] ?? 0 ) );
        $spy_name = $spy ? $spy['name'] : '—';

        foreach ( self::roster( $room_id ) as $p ) {
            GRB_API::forget_text_buttons( (string) $p['chat_id'] );
            if ( (string) $p['chat_id'] === (string) $chat_id ) continue;
            self::send_to( (string) $p['chat_id'],
                "🚪 «" . $myname . "» از بازی خارج شد و بازی نیمه‌کاره ماند.\n"
              . "🤫 جاسوس: «" . $spy_name . "» · 🔑 کلمه: «" . $word . "»",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'spy:menu', '🔁 بازیِ جدید' ) ], [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ] ] )
            );
            GRB_Database::set_state( (string) $p['chat_id'], 'idle' );
        }
        GRB_Database::set_state( $chat_id, 'idle' );
        if ( ! $silent ) {
            GRB_Games::open_hub( $chat_id );
        }
        self::update_room( $room_id, [ 'status' => 'ended' ] );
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

    /* ───────────────────────── بانکِ کلمات ───────────────────────── */

    private static function word_bank(): array {
        return [
            'nature'   => [ 'label' => '🌿 طبیعت',  'words' => [ 'دریا','کوه','جنگل','رودخانه','بیابان','آبشار','دریاچه','جزیره','ساحل','آسمان','ستاره','ماه','خورشید','برف','باران','رنگین‌کمان','غار','چشمه' ] ],
            'animal'   => [ 'label' => '🐾 حیوانات', 'words' => [ 'شیر','فیل','گرگ','روباه','خرگوش','اسب','گربه','سگ','عقاب','مار','نهنگ','پروانه','زنبور','لاک‌پشت','پنگوئن','کانگورو','جغد','دلفین' ] ],
            'object'   => [ 'label' => '📦 اشیا',    'words' => [ 'گوشی','ماشین','ساعت','کتاب','صندلی','چتر','کلید','آینه','دوربین','لپ‌تاپ','یخچال','تلویزیون','چراغ','قیچی','چکش','کفش','عینک','چمدان' ] ],
            'food'     => [ 'label' => '🍔 خوراکی',  'words' => [ 'پیتزا','برگر','کباب','قرمه‌سبزی','بستنی','شکلات','هندوانه','چای','قهوه','نان','سیب','پرتقال','ماکارونی','سالاد','عسل','پنیر','کیک','آبمیوه' ] ],
            'place'    => [ 'label' => '🏙 مکان',    'words' => [ 'مدرسه','بیمارستان','فرودگاه','رستوران','پارک','کتابخانه','ورزشگاه','سینما','بازار','موزه','مسجد','هتل','کارخانه','ایستگاه','پل','برج' ] ],
            'abstract' => [ 'label' => '💭 مفاهیم',  'words' => [ 'آزادی','دوستی','عشق','ترس','امید','زمان','خواب','موسیقی','سکوت','شادی','صبر','اعتماد','خاطره','رویا','عدالت','آرامش' ] ],
        ];
    }

    /** انتخابِ تصادفیِ کلمه؛ خروجی: [word, cat_key, cat_label, decoys[]] */
    private static function pick_word(): array {
        $bank = self::word_bank();
        $keys = array_keys( $bank );
        $cat_key = $keys[ random_int( 0, count( $keys ) - 1 ) ];
        $words = $bank[ $cat_key ]['words'];
        $word  = $words[ random_int( 0, count( $words ) - 1 ) ];
        $label = $bank[ $cat_key ]['label'];

        // طعمه‌ها از همان دسته
        $pool = array_values( array_filter( $words, function( $w ) use ( $word ) { return $w !== $word; } ) );
        shuffle( $pool );
        $decoys = array_slice( $pool, 0, 3 );
        // در صورتِ کمبود، از دسته‌های دیگر پُر کن
        if ( count( $decoys ) < 3 ) {
            $extra = [];
            foreach ( $bank as $k => $c ) {
                if ( $k === $cat_key ) continue;
                foreach ( $c['words'] as $w ) $extra[] = $w;
            }
            shuffle( $extra );
            foreach ( $extra as $w ) {
                if ( count( $decoys ) >= 3 ) break;
                if ( $w !== $word && ! in_array( $w, $decoys, true ) ) $decoys[] = $w;
            }
        }
        return [ $word, $cat_key, $label, $decoys ];
    }

    /** نرمال‌سازی برای مقایسهٔ کلمه/توصیف (حذفِ فاصله‌ها و یکسان‌سازیِ ی/ک) */
    private static function norm( string $s ): string {
        $s = trim( $s );
        $s = preg_replace( '/\s+/u', '', $s );
        $s = str_replace( [ 'ي','ك','‌' ], [ 'ی','ک','' ], (string) $s );
        return mb_strtolower( (string) $s, 'UTF-8' );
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
            $code = 'SP';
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
        $cut1 = gmdate( 'Y-m-d H:i:s', time() - 30 * 60 );
        $stale = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE status='lobby' AND created_at < %s", $cut1
        ) );
        foreach ( (array) $stale as $rid ) self::destroy_room( (int) $rid, true );

        $cutm = gmdate( 'Y-m-d H:i:s', time() - self::ONLINE_TTL );
        $mq = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE status='matching' AND created_at < %s", $cutm
        ) );
        foreach ( (array) $mq as $rid ) self::destroy_room( (int) $rid, true );

        $cut2 = gmdate( 'Y-m-d H:i:s', time() - 3 * 3600 );
        $old = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE status NOT IN ('ended','lobby') AND updated_at < %s", $cut2
        ) );
        foreach ( (array) $old as $rid ) self::destroy_room( (int) $rid, true );

        $cut3 = gmdate( 'Y-m-d H:i:s', time() - 24 * 3600 );
        $ended = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE status='ended' AND updated_at < %s", $cut3
        ) );
        foreach ( (array) $ended as $rid ) self::destroy_room( (int) $rid, false );
    }
}
