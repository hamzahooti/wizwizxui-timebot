<?php
/**
 * GRB_Quiz — بازی «کویز» دونفره‌ی دکمه‌ای داخل ربات روبیکا
 *
 * مدل اجرا: مانندِ مافیا کاملاً مبتنی بر چتِ خصوصی (relay) و «تایمرمحور» است.
 * دو بازیکن (با کد یا حریفِ تصادفیِ آنلاین) روبه‌روی هم قرار می‌گیرند.
 *
 * ساختار:
 *   • ۴ راند · هر راند یک «موضوع» · هر راند ۴ سؤالِ چهارگزینه‌ای (جمعاً ۱۶ سؤال)
 *   • انتخابِ موضوع به‌نوبت: راند۱→بازیکن۱، راند۲→بازیکن۲، راند۳→بازیکن۱، راند۴→بازیکن۲
 *   • موضوع‌ها در طولِ بازی تکرار نمی‌شوند
 *   • پاسخ فقط با دکمه (A/B/C/D) · هر سؤال تایمر دارد
 *   • امتیاز: پاسخِ درست +۱۰ · پاسخِ درستِ سریع +۱۵ · پاسخِ غلط ۰
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Quiz {

    const OPT_ENABLED  = 'grb_quiz_enabled';
    const OPT_DB_READY = 'grb_quiz_db_ready';

    const PLAYERS   = 2;   // بازیِ دونفره
    const ROUNDS    = 4;   // تعداد راند
    const PER_ROUND = 4;   // سؤال در هر راند

    // ── زمان‌بندیِ فازها (ثانیه) ──
    const T_TOPIC    = 60;  // مهلتِ انتخابِ موضوع
    const T_QUESTION = 120; // مهلتِ پاسخ به هر سؤال
    const T_REVEAL   = 4;   // مکثِ نمایشِ پاسخِ درست پیش از سؤالِ بعد
    const SPEED_SECS = 8;   // اگر زودتر از این پاسخِ درست بدهد، امتیازِ سرعت می‌گیرد
    const ONLINE_TTL = 900; // عمرِ مجازِ صفِ آنلاینِ ناکامل (ثانیه)

    const PTS_CORRECT = 10;
    const PTS_FAST    = 15;

    /* ───────────────────────── فعال‌بودن و نصب ───────────────────────── */

    public static function is_enabled(): bool {
        return get_option( self::OPT_ENABLED, '1' ) !== '0';
    }

    public static function init(): void {
        if ( get_option( self::OPT_DB_READY ) !== GRB_VERSION ) {
            self::install_tables();
            update_option( self::OPT_DB_READY, GRB_VERSION );
        }
        add_action( 'grb_quiz_cleanup', [ __CLASS__, 'cron_cleanup' ] );
        if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'grb_quiz_cleanup' ) ) {
            wp_schedule_event( time() + 1300, 'hourly', 'grb_quiz_cleanup' );
        }
        add_action( 'grb_quiz_tick', [ __CLASS__, 'tick_rooms' ] );
    }

    private static function rooms_tbl(): string {
        global $wpdb; return $wpdb->prefix . 'grb_quiz_rooms';
    }
    private static function players_tbl(): string {
        global $wpdb; return $wpdb->prefix . 'grb_quiz_players';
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
            round_no TINYINT UNSIGNED NOT NULL DEFAULT 0,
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
            score INT NOT NULL DEFAULT 0,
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

    private static function require_name_then( string $chat_id, string $act ): void {
        $name = self::get_name( $chat_id );
        if ( $name !== '' ) { self::run_action( $chat_id, $act ); return; }
        GRB_Database::set_state( $chat_id, 'quiz_name', [ 'act' => $act ] );
        GRB_API::send_message_custom( $chat_id,
            "👋 قبل از شروعِ کویز، اسمت را بفرست:\n(همین اسم به حریف نشان داده می‌شود)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'quiz:menu', '🔙 بازگشت' ) ] ] )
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
    private static function default_settings(): array {
        return [ 'speed_bonus' => true ];
    }
    private static function get_settings( array $room ): array {
        $d = json_decode( (string) ( $room['settings'] ?? '' ), true );
        if ( ! is_array( $d ) ) $d = self::default_settings();
        return $d;
    }

    /* ───────────────────────── تایمر/تیکِ فازها ───────────────────────── */

    private static function schedule_tick( int $deadline ): void {
        if ( ! function_exists( 'wp_schedule_single_event' ) ) return;
        $when = max( time() + 1, $deadline + 1 );
        wp_schedule_single_event( $when, 'grb_quiz_tick', [ (int) $deadline ] );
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
          . " WHERE status IN ('topic','question','reveal','matching')", ARRAY_A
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

        switch ( $expected ) {
            case 'topic':    self::auto_pick_topic( $room_id );  break;
            case 'question': self::resolve_question( $room_id ); break;
            case 'reveal':   self::after_reveal( $room_id );     break;
            case 'matching': self::matching_deadline( $room_id ); break;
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

    private static function broadcast_clear_kp( int $room_id, string $text ): void {
        foreach ( self::roster( $room_id ) as $p ) {
            GRB_API::forget_text_buttons( (string) $p['chat_id'] );
            GRB_API::send_message_remove_keypad( (string) $p['chat_id'], $text );
        }
    }

    /* ───────────────────────── روتر اصلی ───────────────────────── */

    public static function maybe_handle( string $chat_id, string $text, string $button_id, array $msg, array $upd, $user, string $display_name ): bool {
        if ( ! self::is_enabled() ) return false;

        self::tick_rooms();

        if ( $button_id === 'm:quiz' || $button_id === 'quiz:menu' ) { self::show_menu( $chat_id ); return true; }
        if ( strpos( $button_id, 'quiz:' ) === 0 ) {
            self::handle_button( $chat_id, substr( $button_id, 5 ), $display_name );
            return true;
        }

        $state = is_object( $user ) ? (string) ( $user->state ?? 'idle' ) : 'idle';
        $t     = trim( $text );

        // گرفتنِ نام
        if ( $state === 'quiz_name' ) {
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
        if ( $state === 'quiz_code' ) {
            if ( $t === '🔴 انصراف' || $t === 'انصراف' || strpos( $t, '/start' ) === 0 ) {
                GRB_Database::set_state( $chat_id, 'idle' );
                self::show_menu( $chat_id );
                return true;
            }
            if ( $t !== '' ) { self::join_by_code( $chat_id, $t, $display_name ); return true; }
            return true;
        }

        // داخلِ لابی/صف/بازی
        if ( $state === 'quiz_lobby' || $state === 'quiz_play' ) {
            $room_id = self::current_room_id( $chat_id );
            if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); return false; }

            if ( $t !== '' && strpos( $t, '/start' ) === 0 ) {
                self::leave( $chat_id, true );
                return false;
            }

            // کلیک روی دکمه‌های دیگرِ ربات → بی‌اثر + یادآوری
            if ( $button_id !== '' && strpos( $button_id, 'quiz:' ) !== 0 ) {
                GRB_API::send_message_custom( $chat_id,
                    "🧠 شما داخل بازیِ «کویز» هستید و منوهای ربات موقتاً غیرفعال‌اند.\nبرای خروج «🔴 خروج از بازی» را بزنید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'quiz:leave', '🔴 خروج از بازی' ) ] ] )
                );
                return true;
            }

            // متنِ آزاد در حینِ بازی: یادآوریِ پاسخ با دکمه
            if ( $t !== '' && $t[0] !== '/' ) {
                $room = self::get_room( $room_id );
                if ( $room && $room['status'] === 'question' ) {
                    self::send_to( $chat_id, "✋ برای پاسخ، روی یکی از دکمه‌های A/B/C/D بزن." );
                } elseif ( $room && $room['status'] === 'topic' ) {
                    self::send_to( $chat_id, "⏳ منتظرِ انتخابِ موضوع بمان." );
                } else {
                    self::send_to( $chat_id, "⏳ منتظر بمان…" );
                }
                return true;
            }
            return true;
        }

        // برچسب‌های متنیِ منو
        if ( $t !== '' ) {
            if ( $t === '🧠 کویز' || $t === 'کویز' ) { self::show_menu( $chat_id ); return true; }
            if ( preg_match( '/^QZ[-_]?[A-Z0-9]{4,8}$/i', $t ) ) { self::join_by_code( $chat_id, $t, $display_name ); return true; }
        }

        return false;
    }

    private static function handle_button( string $chat_id, string $action, string $display_name ): void {
        if ( strpos( $action, 'topic:' ) === 0 ) { self::choose_topic( $chat_id, substr( $action, 6 ) ); return; }
        if ( strpos( $action, 'ans:' ) === 0 ) {
            $rest = substr( $action, 4 ); // "<qid>:<idx>" یا (قالبِ قدیمی) "<idx>"
            if ( strpos( $rest, ':' ) !== false ) {
                list( $qid_s, $idx_s ) = explode( ':', $rest, 2 );
                self::answer( $chat_id, (int) $idx_s, (int) $qid_s );
            } else {
                self::answer( $chat_id, (int) $rest, -1 );
            }
            return;
        }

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
                    "🧠 شما در یک بازیِ کویز در جریان هستید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'quiz:leave', '🔴 خروج از بازی' ) ] ] )
                );
                return;
            }
        }
        $rows = [
            [ GRB_API::inline_button( 'quiz:online', '🌐 بازی آنلاین' ) ],
            [ GRB_API::inline_button( 'quiz:create', '👥 بازی با دوستان' ), GRB_API::inline_button( 'quiz:join', '🔢 ورود با کد' ) ],
            [ GRB_API::inline_button( 'quiz:rules',  '📖 قوانین' ), GRB_API::inline_button( 'game:menu', '🚪 خروج' ) ],
        ];
        GRB_API::send_message_custom( $chat_id,
            "«🧠 بازی کویز»\n━━━━━━━━━━━━━━\n"
          . "یک مسابقه‌ی دونفره‌ی دکمه‌ای:\n"
          . "🎯 «" . self::fa_num( self::ROUNDS ) . " راند» · هر راند یک موضوع · هر راند «" . self::fa_num( self::PER_ROUND ) . " سؤالِ» چهارگزینه‌ای.\n\n"
          . "هر راند یک نفر موضوع را انتخاب می‌کند و هر دو به سؤال‌ها پاسخ می‌دهید.\n"
          . "پاسخِ درست +" . self::fa_num( self::PTS_CORRECT ) . " · پاسخِ درستِ سریع +" . self::fa_num( self::PTS_FAST ) . " · پاسخِ غلط ۰\n\n"
          . "🌐 «حریفِ تصادفی» — منتظر بمان تا یک نفر پیدا شود\n"
          . "➕ «ساخت بازی» — کد بساز و برای دوستت بفرست\n"
          . "🔢 «ورود با کد» — به بازیِ یک دوست بپیوند",
            GRB_API::inline_keypad( $rows )
        );
    }

    private static function show_rules( string $chat_id ): void {
        $txt =
            "«📖 قوانین کویز»\n━━━━━━━━━━━━━━\n"
          . "👥 دو بازیکن روبه‌روی هم.\n"
          . "🎯 «" . self::fa_num( self::ROUNDS ) . " راند» · هر راند یک «موضوع» · هر راند «" . self::fa_num( self::PER_ROUND ) . " سؤال» (جمعاً " . self::fa_num( self::ROUNDS * self::PER_ROUND ) . " سؤال).\n\n"
          . "🔁 انتخابِ موضوع به‌نوبت:\n"
          . "• راند ۱ → بازیکن ۱\n• راند ۲ → بازیکن ۲\n• راند ۳ → بازیکن ۱\n• راند ۴ → بازیکن ۲\n"
          . "موضوع‌ها تکرار نمی‌شوند.\n\n"
          . "❓ هر سؤال ۴ گزینه (A/B/C/D) دارد و فقط با دکمه پاسخ داده می‌شود؛ برای هر سؤال «" . self::fa_num( self::T_QUESTION ) . " ثانیه» وقت دارید.\n\n"
          . "🎯 امتیازدهی:\n• پاسخِ درست: +" . self::fa_num( self::PTS_CORRECT ) . "\n• پاسخِ درستِ سریع (زیر " . self::fa_num( self::SPEED_SECS ) . " ثانیه): +" . self::fa_num( self::PTS_FAST ) . "\n• پاسخِ غلط: ۰\n\n"
          . "🏁 پس از ۴ راند، مجموعِ امتیازها حساب و برنده اعلام می‌شود.";
        GRB_API::send_message_custom( $chat_id, $txt,
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'quiz:menu', '🔙 بازگشت' ) ] ] )
        );
    }

    private static function prompt_code( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'quiz_code' );
        GRB_API::send_message_custom( $chat_id,
            "🔢 کدِ بازی‌ای که از دوستت گرفتی را بفرست:\n(مثل QZ7K2P9)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'quiz:menu', '🔙 بازگشت' ) ] ] )
        );
    }

    /* ───────────────────────── لابی / ساخت / ورود ───────────────────────── */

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
            'round_no'   => 0,
            'settings'   => wp_json_encode( self::default_settings(), JSON_UNESCAPED_UNICODE ),
            'state'      => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ),
            'updated_at' => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%d','%s','%s','%s','%s' ] );
        $room_id = (int) $wpdb->insert_id;

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id'    => $room_id,
            'chat_id'    => $chat_id,
            'name'       => $name !== '' ? $name : 'بازیکن ۱',
            'score'      => 0,
            'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%d','%s' ] );

        GRB_Database::set_state( $chat_id, 'quiz_lobby' );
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
            GRB_API::send_message_custom( $chat_id, "❌ بازی‌ای با این کد پیدا نشد. کد را بررسی کن.",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'quiz:join', '🔢 ورود با کد' ) ], [ GRB_API::inline_button( 'quiz:menu', '🔙 بازگشت' ) ] ] ) );
            return;
        }
        $room_id = (int) $room['id'];

        if ( $room['status'] !== 'lobby' ) {
            GRB_API::send_message_custom( $chat_id, "⛔ این بازی شروع شده یا پر است و دیگر نمی‌توان وارد شد." );
            return;
        }
        if ( self::player_in( $room_id, $chat_id ) ) {
            GRB_Database::set_state( $chat_id, 'quiz_lobby' );
            self::show_lobby_to( $room_id, $chat_id );
            return;
        }
        if ( count( self::roster( $room_id ) ) >= self::PLAYERS ) {
            GRB_API::send_message_custom( $chat_id, "🚫 این بازی پر است (فقط «" . self::fa_num( self::PLAYERS ) . "» نفر)." );
            return;
        }

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id'    => $room_id,
            'chat_id'    => $chat_id,
            'name'       => $name !== '' ? $name : 'بازیکن ۲',
            'score'      => 0,
            'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%d','%s' ] );

        GRB_Database::set_state( $chat_id, 'quiz_lobby' );

        $jn = $name !== '' ? $name : 'بازیکن ۲';
        self::broadcast( $room_id, "✅ «" . $jn . "» وارد بازی شد.", null, $chat_id );
        self::refresh_lobby_all( $room_id );

        // با کاملِ شدنِ دو نفر، بازی خودکار شروع می‌شود
        if ( count( self::roster( $room_id ) ) >= self::PLAYERS ) {
            self::launch_game( $room_id );
        }
    }

    /* ───────────────────────── بازیِ آنلاین (صفِ خودکار) ───────────────────────── */

    private static function get_or_make_matching_room(): int {
        global $wpdb;
        $rid = (int) $wpdb->get_var(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE status='matching' ORDER BY id DESC LIMIT 1"
        );
        if ( $rid > 0 && count( self::roster( $rid ) ) < self::PLAYERS ) return $rid;

        $code = self::gen_code();
        $wpdb->insert( self::rooms_tbl(), [
            'code'       => $code,
            'host'       => '@online',
            'status'     => 'matching',
            'round_no'   => 0,
            'settings'   => wp_json_encode( self::default_settings(), JSON_UNESCAPED_UNICODE ),
            'state'      => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ),
            'updated_at' => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%d','%s','%s','%s','%s' ] );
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
                GRB_API::send_message_custom( $chat_id, "🧠 شما همین حالا در یک بازیِ در جریان هستید." );
                return;
            }
        }

        $room_id = self::get_or_make_matching_room();

        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [
            'room_id'    => $room_id,
            'chat_id'    => $chat_id,
            'name'       => $name !== '' ? $name : 'بازیکن',
            'score'      => 0,
            'created_at' => current_time( 'mysql' ),
        ], [ '%d','%s','%s','%d','%s' ] );

        GRB_Database::set_state( $chat_id, 'quiz_lobby' );

        $jn = $name !== '' ? $name : 'بازیکن';
        self::broadcast( $room_id, "🌐 «" . $jn . "» به صفِ آنلاین پیوست.", null, $chat_id );

        // با کاملِ شدنِ دو نفر، بازی خودکار شروع می‌شود
        if ( count( self::roster( $room_id ) ) >= self::PLAYERS ) {
            self::start_online( $room_id );
            return;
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
        foreach ( $players as $p ) { $nm = str_replace( array( '(', ')', '«', '»' ), '', (string) $p['name'] ); $list .= self::fa_num( $i ) . ". " . $nm . "\n"; $i++; }
        $txt = "«🌐 جستجوی حریفِ آنلاین»\n━━━━━━━━━━━━━━\n"
             . "(👥 بازیکنانِ آماده " . self::fa_num( $n ) . "/" . self::fa_num( self::PLAYERS ) . ":\n"
             . rtrim( $list, "\n" ) . ")\n\n"
             . "⏳ منتظرِ پیدا شدنِ یک حریف بمان…";
        self::send_to( $chat_id, $txt, GRB_API::inline_keypad( [
            [ GRB_API::inline_button( 'quiz:refresh', '🔄 به‌روزرسانی' ), GRB_API::inline_button( 'quiz:leave', '🚪 خروج از صف' ) ],
        ] ) );
    }

    private static function matching_deadline( int $room_id ): void {
        // صفِ آنلاینِ دونفره تایمر ندارد؛ این صرفاً برای ایمنی است
        self::clear_deadline( $room_id );
    }

    private static function start_online( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'matching' ) return;
        $players = self::roster( $room_id );
        if ( count( $players ) < self::PLAYERS ) { self::clear_deadline( $room_id ); return; }
        $host = (string) $players[0]['chat_id'];
        self::update_room( $room_id, [ 'host' => $host, 'status' => 'lobby' ] );
        self::launch_game( $room_id );
    }

    /* ───────────────────────── خروج / لغو ───────────────────────── */

    /** پرسشِ تأیید پیش از خروج از بازی */
    private static function confirm_leave( string $chat_id ): void {
        GRB_API::send_message_custom( $chat_id,
            "«🔴 خروج از بازی»\n━━━━━━━━━━━━━━\n"
          . "آیا مطمئنی می‌خواهی بازی را ترک کنی؟",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'quiz:leaveyes', '✅ بله، خروج' ), GRB_API::inline_button( 'quiz:leaveno', '↩️ نه، ادامه' ) ],
            ] )
        );
    }

    private static function leave( string $chat_id, bool $silent = false ): void {
        global $wpdb;
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room ) { GRB_Database::set_state( $chat_id, 'idle' ); return; }

        $me = self::player_in( $room_id, $chat_id );
        $myname = $me ? $me['name'] : 'بازیکن';

        // در لابی یا صفِ آنلاین: حذفِ کامل
        if ( $room['status'] === 'lobby' || $room['status'] === 'matching' ) {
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
                self::broadcast( $room_id, "🚫 سازنده‌ی بازی خارج شد؛ بازی لغو شد.", null, $chat_id );
                self::destroy_room( $room_id, true );
                if ( ! $silent ) self::show_menu( $chat_id );
                return;
            }
            if ( ! $silent ) GRB_Games::open_hub( $chat_id );
            self::broadcast( $room_id, "👋 «" . $myname . "» از بازی خارج شد." );
            self::refresh_lobby_all( $room_id );
            return;
        }

        // در میانه‌ی بازی: بازی پایان می‌یابد و حریف برنده می‌شود
        if ( ! $silent ) GRB_Games::open_hub( $chat_id );
        GRB_Database::set_state( $chat_id, 'idle' );
        $others = [];
        foreach ( self::roster( $room_id ) as $p ) {
            if ( (string) $p['chat_id'] !== (string) $chat_id ) $others[] = (string) $p['chat_id'];
        }
        self::clear_deadline( $room_id );
        $winner = ! empty( $others ) ? $others[0] : null;
        self::broadcast( $room_id, "🚪 «" . $myname . "» بازی را ترک کرد.", null, $chat_id );
        self::end_game( $room_id, $winner );
    }

    private static function cancel_room( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room || (string) $room['host'] !== (string) $chat_id ) {
            GRB_API::send_message_custom( $chat_id, "فقط سازنده‌ی بازی می‌تواند آن را لغو کند." );
            return;
        }
        self::broadcast( $room_id, "🚫 سازنده بازی را لغو کرد.", null, $chat_id );
        self::destroy_room( $room_id, true );
        GRB_API::send_message_custom( $chat_id, "بازی لغو شد.", GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'quiz:menu', '🧠 کویز' ) ] ] ) );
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

    private static function refresh_panel( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( $room && $room['status'] === 'matching' ) { self::show_matching_to( $room_id, $chat_id ); return; }
        self::show_lobby_to( $room_id, $chat_id );
    }

    private static function refresh_lobby_all( int $room_id ): void {
        foreach ( self::roster( $room_id ) as $p ) {
            self::show_lobby_to( $room_id, (string) $p['chat_id'] );
        }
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
            $tag = ( (string) $p['chat_id'] === (string) $room['host'] ) ? ' 👑' : '';
            $nm  = str_replace( array( '(', ')', '«', '»' ), '', (string) $p['name'] );
            $list .= self::fa_num( $i ) . ". " . $nm . $tag . "\n";
            $i++;
        }

        $txt =
            "«🧠 لابیِ کویز»\n━━━━━━━━━━━━━━\n"
          . "🔢 کدِ بازی: [" . $room['code'] . "]\n"
          . "(👥 بازیکن‌ها " . self::fa_num( $n ) . "/" . self::fa_num( self::PLAYERS ) . ":\n"
          . rtrim( $list, "\n" ) . ")\n";

        $rows = [];
        if ( $n < self::PLAYERS ) {
            $txt .= "📨 کدِ بالا را برای دوستت بفرست تا وارد شود؛ با ورودِ نفرِ دوم بازی خودکار شروع می‌شود.";
            if ( $is_host ) {
                $rows[] = [ GRB_API::inline_button( 'quiz:refresh', '🔄 به‌روزرسانی' ), GRB_API::inline_button( 'quiz:cancel', '🚫 لغو بازی' ) ];
            } else {
                $rows[] = [ GRB_API::inline_button( 'quiz:refresh', '🔄 به‌روزرسانی' ), GRB_API::inline_button( 'quiz:leave', '🚪 خروج' ) ];
            }
        } else {
            $txt .= "✅ هر دو بازیکن آماده‌اند؛ بازی در حالِ شروع است…";
            $rows[] = [ GRB_API::inline_button( 'quiz:refresh', '🔄 به‌روزرسانی' ) ];
        }

        GRB_API::send_message_custom( $chat_id, $txt, GRB_API::inline_keypad( $rows ) );
    }

    private static function start_game( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'lobby' ) return;
        if ( count( self::roster( $room_id ) ) < self::PLAYERS ) {
            GRB_API::send_message_custom( $chat_id, "برای شروع باید «" . self::fa_num( self::PLAYERS ) . "» نفر باشید." );
            return;
        }
        self::launch_game( $room_id );
    }

    /* ───────────────────────── موتورِ بازی ───────────────────────── */

    /** هسته‌ی شروع بازی (مشترک بینِ کد و آنلاین) */
    private static function launch_game( int $room_id ): void {
        $players = self::roster( $room_id );
        if ( count( $players ) < self::PLAYERS ) return;

        $order   = [];
        $totals  = [];
        foreach ( $players as $p ) { $order[] = (string) $p['chat_id']; $totals[ (string) $p['chat_id'] ] = 0; }

        $state = [
            'order'       => $order,
            'totals'      => $totals,
            'round'       => 1,
            'used_topics' => [],
            'current'     => [],
            'deadline'    => 0,
        ];
        self::save_state( $room_id, $state );

        $p1 = $players[0]['name']; $p2 = $players[1]['name'];
        foreach ( $players as $p ) GRB_Database::set_state( (string) $p['chat_id'], 'quiz_play' );

        self::broadcast( $room_id,
            "🧠 بازیِ کویز شروع شد!\n━━━━━━━━━━━━━━\n"
          . "👤 بازیکن ۱: " . $p1 . "\n👤 بازیکن ۲: " . $p2 . "\n\n"
          . "🎯 «" . self::fa_num( self::ROUNDS ) . " راند» × «" . self::fa_num( self::PER_ROUND ) . " سؤال». موفق باشید!"
        );

        self::begin_round( $room_id );
    }

    /** آغازِ یک راند: انتخابِ موضوع توسطِ نفرِ نوبت‌دار */
    private static function begin_round( int $room_id ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $round = (int) ( $state['round'] ?? 1 );

        if ( $round > self::ROUNDS ) { self::end_game( $room_id ); return; }

        $order   = $state['order'] ?? [];
        if ( count( $order ) < self::PLAYERS ) { self::end_game( $room_id ); return; }

        // راندِ فرد → بازیکن ۱، راندِ زوج → بازیکن ۲
        $chooser = ( $round % 2 === 1 ) ? $order[0] : $order[1];
        $chooser_player = self::player_in( $room_id, $chooser );
        $chooser_name   = $chooser_player ? $chooser_player['name'] : 'بازیکن';

        self::update_room( $room_id, [ 'status' => 'topic', 'round_no' => $round ] );
        $state['current'] = [ 'chooser' => $chooser ];
        self::save_state( $room_id, $state );
        self::arm_deadline( $room_id, self::T_TOPIC );

        $avail = self::available_topics( $state );

        // پیام به نفرِ انتخاب‌کننده با دکمه‌های موضوع
        $rows = [];
        foreach ( $avail as $key ) {
            $rows[] = [ GRB_API::inline_button( 'quiz:topic:' . $key, self::topic_label( $key ) ) ];
        }
        self::send_keys( $chooser,
            "🎯 راندِ «" . self::fa_num( $round ) . "» از «" . self::fa_num( self::ROUNDS ) . "»\n"
          . "نوبتِ توست؛ یک موضوع انتخاب کن:\n(اگر در «" . self::fa_num( self::T_TOPIC ) . " ثانیه» انتخاب نکنی، خودکار یکی انتخاب می‌شود)",
            $rows
        );

        // پیام به نفرِ دیگر
        foreach ( self::roster( $room_id ) as $p ) {
            if ( (string) $p['chat_id'] === (string) $chooser ) continue;
            GRB_API::forget_text_buttons( (string) $p['chat_id'] );
            GRB_API::send_message_remove_keypad( (string) $p['chat_id'],
                "🎯 راندِ «" . self::fa_num( $round ) . "» — «" . $chooser_name . "» در حالِ انتخابِ موضوع است…" );
        }
    }

    private static function available_topics( array $state ): array {
        $used = $state['used_topics'] ?? [];
        $all  = array_keys( self::topics() );
        $out  = [];
        foreach ( $all as $k ) { if ( ! in_array( $k, $used, true ) ) $out[] = $k; }
        return $out;
    }

    private static function choose_topic( string $chat_id, string $key ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'topic' ) { GRB_API::send_message_custom( $chat_id, "الان زمانِ انتخابِ موضوع نیست." ); return; }
        $state = self::get_state( $room );
        $chooser = (string) ( $state['current']['chooser'] ?? '' );
        if ( (string) $chat_id !== $chooser ) { GRB_API::send_message_custom( $chat_id, "⏳ این راند نوبتِ حریف است که موضوع را انتخاب کند." ); return; }
        if ( ! isset( self::topics()[ $key ] ) ) { GRB_API::send_message_custom( $chat_id, "این موضوع معتبر نیست." ); return; }
        if ( in_array( $key, $state['used_topics'] ?? [], true ) ) { GRB_API::send_message_custom( $chat_id, "این موضوع قبلاً استفاده شده؛ یکی دیگر انتخاب کن." ); return; }
        self::clear_deadline( $room_id );
        self::start_round_with_topic( $room_id, $key, false );
    }

    private static function auto_pick_topic( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'topic' ) return;
        $state = self::get_state( $room );
        $avail = self::available_topics( $state );
        if ( empty( $avail ) ) { self::end_game( $room_id ); return; }
        $key = $avail[ array_rand( $avail ) ];
        self::start_round_with_topic( $room_id, $key, true );
    }

    /** انتخابِ موضوعِ راند → آماده‌سازیِ ۴ سؤال و آغازِ سؤالِ اول */
    private static function start_round_with_topic( int $room_id, string $key, bool $auto ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $round = (int) ( $state['round'] ?? 1 );

        // انتخابِ ۴ سؤالِ تصادفی از بانک
        $bank = self::question_bank();
        $pool = $bank[ $key ] ?? [];
        shuffle( $pool );
        $picked = array_slice( $pool, 0, self::PER_ROUND );
        // اگر بانک کمتر از حدِنیاز بود، با تکرار پر نشود؛ همان تعداد
        $questions = [];
        foreach ( $picked as $q ) {
            $questions[] = [ 'q' => $q['q'], 'o' => $q['o'], 'a' => (int) $q['a'] ];
        }

        $state['used_topics'][] = $key;
        $state['current'] = [
            'topic'        => $key,
            'questions'    => $questions,
            'qno'          => 0,
            'answers'      => [],
            'q_start'      => 0,
            'resolved'     => -1,
            'round_correct'=> [],
            'round_pts'    => [],
        ];
        foreach ( ( $state['order'] ?? [] ) as $cid ) {
            $state['current']['round_correct'][ $cid ] = 0;
            $state['current']['round_pts'][ $cid ]     = 0;
        }
        self::save_state( $room_id, $state );

        $tag = $auto ? " (خودکار انتخاب شد)" : "";
        self::broadcast_clear_kp( $room_id,
            "📚 راندِ «" . self::fa_num( $round ) . "» — موضوع: " . self::topic_label( $key ) . $tag . "\n"
          . "آماده شو؛ «" . self::fa_num( self::PER_ROUND ) . " سؤال» در راه است…"
        );

        self::begin_question( $room_id, 0 );
    }

    private static function begin_question( int $room_id, int $qno ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $cur   = $state['current'] ?? [];
        $questions = $cur['questions'] ?? [];
        if ( ! isset( $questions[ $qno ] ) ) { self::end_round( $room_id ); return; }

        $cur['qno']      = $qno;
        $cur['qid']      = ( (int) ( $state['round'] ?? 1 ) - 1 ) * self::PER_ROUND + $qno; // شناسهٔ یکتای سؤال در کلِ بازی
        $cur['answers']  = [];
        $cur['q_start']  = time();
        $cur['resolved'] = -1;
        $state['current'] = $cur;
        self::update_room( $room_id, [ 'status' => 'question' ] );
        $state['deadline'] = time() + self::T_QUESTION;
        self::save_state( $room_id, $state );
        self::schedule_tick( $state['deadline'] );

        $round = (int) ( $state['round'] ?? 1 );
        $q     = $questions[ $qno ];
        $circ  = [ '①', '②', '③', '④' ];

        // بولدِ تو‌در‌تو پشتیبانی نمی‌شود؛ «» داخلِ متنِ سؤال را به گیومهٔ معمولی تبدیل می‌کنیم
        $qtext = str_replace( array( '«', '»' ), array( '“', '”' ), (string) $q['q'] );

        $body = "«🏆 مسابقه: Quiz»\n"
              . "«🌿 دسته: " . self::topic_label( (string) $cur['topic'] ) . "»\n\n"
              . "(❓ سؤال " . self::fa_num( $qno + 1 ) . " از " . self::fa_num( self::PER_ROUND ) . " ⏱ " . self::fa_num( self::T_QUESTION ) . " ثانیه فرصت)\n"
              . "━━━━━━━━━━━━━━\n"
              . "«" . $qtext . "»\n";
        foreach ( $q['o'] as $i => $opt ) {
            $body .= "\n" . ( $circ[ $i ] ?? ( $i + 1 ) ) . " " . $opt;
        }

        $rows = [];
        $qid  = (int) ( $cur['qid'] ?? 0 );
        foreach ( $q['o'] as $i => $opt ) {
            $rows[] = [ GRB_API::inline_button( 'quiz:ans:' . $qid . ':' . $i, ( $circ[ $i ] ?? ( $i + 1 ) ) . ' ' . $opt ) ];
        }

        foreach ( self::roster( $room_id ) as $p ) {
            self::send_keys( (string) $p['chat_id'], $body, $rows );
        }
    }

    private static function answer( string $chat_id, int $idx, int $qid = -1 ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) return;
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'question' ) { GRB_API::send_message_custom( $chat_id, "الان زمانِ پاسخ نیست." ); return; }
        $me = self::player_in( $room_id, $chat_id );
        if ( ! $me ) return;
        $state = self::get_state( $room );
        $cur   = $state['current'] ?? [];
        if ( empty( $cur['questions'] ) ) return;
        $qno = (int) ( $cur['qno'] ?? 0 );
        $q   = $cur['questions'][ $qno ] ?? null;
        if ( ! $q ) return;

        // اعتبارسنجیِ شناسهٔ سؤال: کلیک روی دکمه‌های سؤالِ قبلی هیچ تأثیری نداشته باشد
        $cur_qid = (int) ( $cur['qid'] ?? ( ( (int) ( $state['round'] ?? 1 ) - 1 ) * self::PER_ROUND + $qno ) );
        if ( $qid >= 0 && $qid !== $cur_qid ) return; // دکمهٔ سؤالِ قبلی — نادیده گرفته شود

        if ( isset( $cur['answers'][ $chat_id ] ) ) { GRB_API::send_message_custom( $chat_id, "✋ قبلاً به این سؤال پاسخ داده‌ای." ); return; }
        if ( $idx < 0 || $idx > 3 ) return;

        $elapsed  = max( 0, time() - (int) ( $cur['q_start'] ?? time() ) );
        $correct  = ( $idx === (int) $q['a'] );
        $settings = self::get_settings( $room );
        $fast     = ( ! empty( $settings['speed_bonus'] ) && $elapsed <= self::SPEED_SECS );
        $pts      = $correct ? ( $fast ? self::PTS_FAST : self::PTS_CORRECT ) : 0;

        $cur['answers'][ $chat_id ] = [ 'choice' => $idx, 'correct' => $correct, 'pts' => $pts, 't' => $elapsed ];
        $state['current'] = $cur;
        self::save_state( $room_id, $state );

        self::send_to( $chat_id, "✅ پاسخت ثبت شد. منتظرِ حریف/پایانِ زمان بمان…" );

        self::maybe_resolve_question( $room_id );
    }

    private static function maybe_resolve_question( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'question' ) return;
        $state = self::get_state( $room );
        $cur   = $state['current'] ?? [];
        $answers = $cur['answers'] ?? [];
        if ( count( $answers ) >= count( self::roster( $room_id ) ) ) {
            self::resolve_question( $room_id );
        }
    }

    private static function resolve_question( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'question' ) return;
        $state = self::get_state( $room );
        $cur   = $state['current'] ?? [];
        $qno   = (int) ( $cur['qno'] ?? 0 );
        if ( (int) ( $cur['resolved'] ?? -1 ) === $qno ) return; // ضدِ اجرای دوباره
        $cur['resolved'] = $qno;

        self::clear_deadline( $room_id );

        $q       = $cur['questions'][ $qno ] ?? null;
        if ( ! $q ) { $state['current'] = $cur; self::save_state( $room_id, $state ); self::end_round( $room_id ); return; }
        $ans_idx  = (int) $q['a'];
        $circ     = [ '①', '②', '③', '④' ];
        $ans_text = str_replace( array( '«', '»' ), array( '“', '”' ), (string) $q['o'][ $ans_idx ] );

        $report = "📝 پاسخِ درست: «" . $ans_text . "»\n━━━━━━━━━━━━━━\n";

        $lines = '';
        foreach ( self::roster( $room_id ) as $p ) {
            $cid = (string) $p['chat_id'];
            $nm  = str_replace( array( '(', ')', '«', '»' ), '', (string) $p['name'] );
            $a   = $cur['answers'][ $cid ] ?? null;
            if ( $a === null ) {
                $lines .= "👤 " . $nm . ": ⏰ بی‌پاسخ ۰\n";
            } else {
                $choice = (int) $a['choice'];
                $mark   = $a['correct'] ? "✅ درست" : "❌ غلط";
                $pts    = (int) $a['pts'];
                $bonus  = ( $a['correct'] && $pts === self::PTS_FAST ) ? " ⚡سریع" : "";
                $lines .= "👤 " . $nm . ": " . ( $circ[ $choice ] ?? '' ) . " — " . $mark . $bonus . " +" . self::fa_num( $pts ) . "\n";

                // به‌روزرسانیِ مجموع‌ها و آمارِ راند
                $state['totals'][ $cid ] = (int) ( $state['totals'][ $cid ] ?? 0 ) + $pts;
                if ( $a['correct'] ) {
                    $cur['round_correct'][ $cid ] = (int) ( $cur['round_correct'][ $cid ] ?? 0 ) + 1;
                    $state['totals_correct'][ $cid ] = (int) ( $state['totals_correct'][ $cid ] ?? 0 ) + 1;
                }
                $cur['round_pts'][ $cid ] = (int) ( $cur['round_pts'][ $cid ] ?? 0 ) + $pts;
            }
        }
        $report .= "(" . rtrim( $lines, "\n" ) . ")\n";

        $state['current'] = $cur;
        self::save_state( $room_id, $state );

        // نمایشِ پاسخِ درست، سپس بلافاصله سؤالِ بعد/پایانِ راند.
        // قبلاً این مرحله پشتِ یک تایمرِ کرونی (T_REVEAL) بود و چون در فازِ نمایش
        // هیچ وبهوکی نمی‌آمد، کرونِ نامطمئنِ وردپرس باعثِ تأخیرِ طولانی می‌شد.
        self::clear_deadline( $room_id );
        self::update_room( $room_id, [ 'status' => 'reveal' ] );
        self::broadcast( $room_id, $report );
        self::after_reveal( $room_id );
    }

    private static function after_reveal( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'reveal' ) return;
        $state = self::get_state( $room );
        $cur   = $state['current'] ?? [];
        $qno   = (int) ( $cur['qno'] ?? 0 );
        if ( $qno + 1 < self::PER_ROUND ) {
            self::begin_question( $room_id, $qno + 1 );
        } else {
            self::end_round( $room_id );
        }
    }

    private static function end_round( int $room_id ): void {
        $room  = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $cur   = $state['current'] ?? [];
        $round = (int) ( $state['round'] ?? 1 );

        $lines = "🏁 پایانِ راندِ «" . self::fa_num( $round ) . "» — موضوع: " . self::topic_label( (string) ( $cur['topic'] ?? '' ) ) . "\n━━━━━━━━━━━━━━\n";
        foreach ( self::roster( $room_id ) as $p ) {
            $cid = (string) $p['chat_id'];
            $c   = (int) ( $cur['round_correct'][ $cid ] ?? 0 );
            $rp  = (int) ( $cur['round_pts'][ $cid ] ?? 0 );
            $tot = (int) ( $state['totals'][ $cid ] ?? 0 );
            $lines .= "👤 " . $p['name'] . ": " . self::fa_num( $c ) . " درست (+" . self::fa_num( $rp ) . ") · مجموع: " . self::fa_num( $tot ) . "\n";
            // ذخیره‌ی مجموع روی ردیفِ بازیکن
            global $wpdb;
            $wpdb->update( self::players_tbl(), [ 'score' => $tot ], [ 'id' => (int) $p['id'] ] );
        }
        self::broadcast( $room_id, $lines );

        // راندِ بعد
        $state['round']   = $round + 1;
        $state['current'] = [];
        self::save_state( $room_id, $state );

        if ( $state['round'] > self::ROUNDS ) {
            self::end_game( $room_id );
        } else {
            self::begin_round( $room_id );
        }
    }

    /* ───────────────────────── پایان بازی ───────────────────────── */

    private static function end_game( int $room_id, ?string $forced_winner = null ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] === 'ended' ) return;
        $players = self::roster( $room_id );
        $state   = self::get_state( $room );
        $totals  = $state['totals'] ?? [];

        // تعیینِ برنده
        $winner_cid = $forced_winner;
        if ( $winner_cid === null ) {
            $best = null; $best_score = -1; $tie = false;
            foreach ( $players as $p ) {
                $cid = (string) $p['chat_id'];
                $s = (int) ( $totals[ $cid ] ?? 0 );
                if ( $s > $best_score ) { $best_score = $s; $best = $cid; $tie = false; }
                elseif ( $s === $best_score ) { $tie = true; }
            }
            $winner_cid = $tie ? null : $best;
        }

        // نامِ برنده (MVP)
        $winner_name = '—';
        if ( $winner_cid !== null ) {
            $wp = self::player_in( $room_id, $winner_cid );
            $winner_name = $wp ? $wp['name'] : 'برنده';
        }

        // جدولِ امتیازات (نزولی، با مدال)
        $ranked = $players;
        usort( $ranked, function( $a, $b ) use ( $totals ) {
            return (int) ( $totals[ (string) $b['chat_id'] ] ?? 0 ) <=> (int) ( $totals[ (string) $a['chat_id'] ] ?? 0 );
        } );
        $medals = [ '🥇', '🥈', '🥉' ];
        $score_block = "📊 «جدولِ امتیازات»:\n\n";
        foreach ( $ranked as $i => $p ) {
            $cid    = (string) $p['chat_id'];
            $medal  = $medals[ $i ] ?? '🏅';
            $score_block .= $medal . " " . $p['name'] . " — " . self::fa_num( (int) ( $totals[ $cid ] ?? 0 ) ) . "\n";
        }

        // موضوعاتِ انتخاب‌شده در هر راند
        $used = $state['used_topics'] ?? [];
        $topic_block = "";
        if ( ! empty( $used ) ) {
            $topic_block = "\n📚 «موضوعاتِ انتخاب‌شده»:\n";
            foreach ( $used as $idx => $key ) {
                $topic_block .= "• راندِ " . self::fa_num( $idx + 1 ) . ": " . self::topic_label( (string) $key ) . "\n";
            }
        }

        // عملکردِ بازیکنان (تعدادِ پاسخِ صحیح)
        $correct = $state['totals_correct'] ?? [];
        $perf_block = "\n📝 «عملکردِ بازیکنان»:\n";
        foreach ( $players as $p ) {
            $cid = (string) $p['chat_id'];
            $perf_block .= "• " . $p['name'] . " — " . self::fa_num( (int) ( $correct[ $cid ] ?? 0 ) ) . " پاسخِ صحیح\n";
        }

        $duration = self::fa_duration( self::elapsed_secs( (string) ( $room['created_at'] ?? '' ) ) );

        // بدنهٔ مشترکِ نتیجه — با Bold «...» و Quote (...)
        $body = $score_block
              . $topic_block
              . $perf_block
              . "\n👑 «بهترین بازیکن»:\n«" . $winner_name . "»\n"
              . "\n⏱ «مدتِ زمانِ بازی»:\n" . $duration;

        foreach ( $players as $p ) {
            $cid = (string) $p['chat_id'];
            $is_winner = ( $winner_cid !== null && $cid === (string) $winner_cid );

            if ( $winner_cid === null ) {
                $head = "🏁 «پایانِ بازیِ کویز»\n\n(🤝 بازی مساوی شد! آفرین به هر دو)\n━━━━━━━━━━━━━━\n";
            } elseif ( $is_winner ) {
                $head = "🏆 «پایانِ بازیِ کویز»\n\n(🎉 تبریک! تو برندهٔ این بازی شدی)\n━━━━━━━━━━━━━━\n";
            } else {
                $head = "💀 «پایانِ بازیِ کویز»\n\n(😔 این بار برنده نشدی؛ دفعهٔ بعد قوی‌تر برگرد)\n━━━━━━━━━━━━━━\n";
            }

            GRB_API::forget_text_buttons( $cid );
            GRB_API::send_message_custom( $cid, $head . $body,
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'quiz:menu', '🧠 بازیِ جدید' ) ], [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ] ] )
            );
            GRB_Database::set_state( $cid, 'idle' );
        }
        self::update_room( $room_id, [ 'status' => 'ended' ] );
    }

    /* ───────────────────────── موضوع‌ها و بانکِ سؤال ───────────────────────── */

    private static function topics(): array {
        return [
            'general'  => '🧠 اطلاعات عمومی',
            'history'  => '📜 تاریخ',
            'sports'   => '🏅 ورزش',
            'football' => '⚽ فوتبال',
            'movies'   => '🎬 فیلم و سریال',
            'nature'   => '🌿 طبیعت و جاندار',
            'math'     => '🔢 ریاضی و هوش',
            'english'  => '🔤 زبان انگلیسی',
            'games'    => '🎮 بازی‌های ویدئویی',
        ];
    }

    private static function topic_label( string $key ): string {
        return self::topics()[ $key ] ?? $key;
    }

    /** بانکِ سؤال‌ها — هر موضوع چند سؤال دارد و در هر راند ۴تا تصادفی انتخاب می‌شود */
    private static function question_bank(): array {
        return [
            'general' => [
                [ 'q'=>'پایتختِ ژاپن کدام شهر است؟', 'o'=>['توکیو','پکن','سئول','بانکوک'], 'a'=>0 ],
                [ 'q'=>'بزرگ‌ترین اقیانوسِ جهان کدام است؟', 'o'=>['اطلس','آرام','هند','منجمدِ شمالی'], 'a'=>1 ],
                [ 'q'=>'کدام سیاره به «سیاره‌ی سرخ» معروف است؟', 'o'=>['زهره','مریخ','مشتری','زحل'], 'a'=>1 ],
                [ 'q'=>'واحدِ پولِ رسمیِ ایران چیست؟', 'o'=>['ریال','دلار','یورو','درهم'], 'a'=>0 ],
                [ 'q'=>'نمادِ شیمیاییِ O مربوط به کدام عنصر است؟', 'o'=>['طلا','اکسیژن','آهن','نقره'], 'a'=>1 ],
                [ 'q'=>'بلندترین قله‌ی جهان کدام است؟', 'o'=>['کِی‌۲','اورست','دماوند','مون‌بلان'], 'a'=>1 ],
                [ 'q'=>'جهان چند قاره دارد؟', 'o'=>['۵','۶','۷','۸'], 'a'=>2 ],
                [ 'q'=>'پایتختِ فرانسه کدام شهر است؟', 'o'=>['لندن','پاریس','رم','مادرید'], 'a'=>1 ],
            ],
            'history' => [
                [ 'q'=>'انقلابِ مشروطه‌ی ایران در چه سالی (شمسی) به پیروزی رسید؟', 'o'=>['۱۲۸۵','۱۲۹۹','۱۳۲۰','۱۳۵۷'], 'a'=>0 ],
                [ 'q'=>'اهرامِ بزرگ در کدام کشور قرار دارند؟', 'o'=>['مصر','عراق','یونان','ایتالیا'], 'a'=>0 ],
                [ 'q'=>'جنگِ جهانیِ دوم در چه سالی پایان یافت؟', 'o'=>['۱۹۱۸','۱۹۳۹','۱۹۴۵','۱۹۵۰'], 'a'=>2 ],
                [ 'q'=>'کوروشِ بزرگ بنیان‌گذارِ کدام سلسله بود؟', 'o'=>['هخامنشی','ساسانی','اشکانی','صفوی'], 'a'=>0 ],
                [ 'q'=>'تختِ جمشید به دستورِ کدام پادشاه بنا شد؟', 'o'=>['کوروش','داریوش','خشایارشا','اردشیر'], 'a'=>1 ],
                [ 'q'=>'اولین انسانی که روی ماه قدم گذاشت که بود؟', 'o'=>['یوری گاگارین','نیل آرمسترانگ','باز آلدرین','مایکل کالینز'], 'a'=>1 ],
                [ 'q'=>'شاه‌عباسِ صفوی کدام شهر را پایتخت کرد؟', 'o'=>['تبریز','اصفهان','شیراز','مشهد'], 'a'=>1 ],
                [ 'q'=>'دیوارِ بزرگِ چین در کدام کشور است؟', 'o'=>['ژاپن','چین','مغولستان','هند'], 'a'=>1 ],
            ],
            'sports' => [
                [ 'q'=>'بازی‌های المپیک هر چند سال یک‌بار برگزار می‌شود؟', 'o'=>['۲','۳','۴','۵'], 'a'=>2 ],
                [ 'q'=>'در بسکتبال هر تیم چند بازیکن در زمین دارد؟', 'o'=>['۵','۶','۷','۱۱'], 'a'=>0 ],
                [ 'q'=>'«اسلالوم» مربوط به کدام رشته‌ی ورزشی است؟', 'o'=>['شنا','اسکی','دو','وزنه‌برداری'], 'a'=>1 ],
                [ 'q'=>'در والیبال هر تیم چند بازیکن در زمین دارد؟', 'o'=>['۵','۶','۷','۹'], 'a'=>1 ],
                [ 'q'=>'رشته‌ی «کاراته» از کدام کشور آمده است؟', 'o'=>['چین','ژاپن','کره','تایلند'], 'a'=>1 ],
                [ 'q'=>'مسافتِ دوِ ماراتن تقریباً چند کیلومتر است؟', 'o'=>['۲۱','۳۰','۴۲','۵۰'], 'a'=>2 ],
                [ 'q'=>'در شطرنج کدام مهره به شکلِ L حرکت می‌کند؟', 'o'=>['رخ','فیل','اسب','وزیر'], 'a'=>2 ],
                [ 'q'=>'در تنیس امتیازِ صفر چه نامیده می‌شود؟', 'o'=>['Love','Deuce','Ace','Set'], 'a'=>0 ],
            ],
            'football' => [
                [ 'q'=>'جامِ جهانیِ فوتبال هر چند سال یک‌بار برگزار می‌شود؟', 'o'=>['۲','۳','۴','۵'], 'a'=>2 ],
                [ 'q'=>'هر تیمِ فوتبال در زمین چند بازیکن دارد؟', 'o'=>['۹','۱۰','۱۱','۱۲'], 'a'=>2 ],
                [ 'q'=>'کدام کشور بیشترین قهرمانیِ جامِ جهانی را دارد؟', 'o'=>['آلمان','برزیل','آرژانتین','ایتالیا'], 'a'=>1 ],
                [ 'q'=>'لیونل مسی اهلِ کدام کشور است؟', 'o'=>['برزیل','آرژانتین','پرتغال','اسپانیا'], 'a'=>1 ],
                [ 'q'=>'کریستیانو رونالدو اهلِ کدام کشور است؟', 'o'=>['اسپانیا','پرتغال','برزیل','فرانسه'], 'a'=>1 ],
                [ 'q'=>'یک نیمه‌ی فوتبال چند دقیقه است؟', 'o'=>['۳۰','۴۵','۶۰','۹۰'], 'a'=>1 ],
                [ 'q'=>'جامِ جهانیِ ۲۰۲۲ در کدام کشور برگزار شد؟', 'o'=>['روسیه','قطر','برزیل','آلمان'], 'a'=>1 ],
                [ 'q'=>'کدام کارت به معنیِ اخراجِ بازیکن است؟', 'o'=>['زرد','قرمز','آبی','سبز'], 'a'=>1 ],
            ],
            'movies' => [
                [ 'q'=>'شخصیتِ «جک اسپارو» در کدام فیلم است؟', 'o'=>['اربابِ حلقه‌ها','دزدانِ دریاییِ کارائیب','هری پاتر','ماتریکس'], 'a'=>1 ],
                [ 'q'=>'کارگردانِ فیلمِ «تایتانیک» کیست؟', 'o'=>['استیون اسپیلبرگ','جیمز کامرون','کریستوفر نولان','اسکورسیزی'], 'a'=>1 ],
                [ 'q'=>'شعارِ خاندانِ استارک در «بازیِ تاج‌وتخت» چیست؟', 'o'=>['زمستان در راه است','آتش و خون','بشنو مرا','خانواده، وظیفه'], 'a'=>0 ],
                [ 'q'=>'«آیرون‌من» جزوِ کدام دنیای سینمایی است؟', 'o'=>['DC','مارول','پیکسار','دیزنی'], 'a'=>1 ],
                [ 'q'=>'انیمیشنِ «شیرشاه» محصولِ کدام کمپانی است؟', 'o'=>['دیزنی','وارنر','یونیورسال','سونی'], 'a'=>0 ],
                [ 'q'=>'بازیگرِ نقشِ «هری پاتر» چه کسی بود؟', 'o'=>['دنیل ردکلیف','الایژا وود','تام هالند','رابرت پتینسون'], 'a'=>0 ],
                [ 'q'=>'فیلمِ «ماتریکس» بیشتر در چه ژانری است؟', 'o'=>['کمدی','علمی‌تخیلی','ترسناک','مستند'], 'a'=>1 ],
                [ 'q'=>'«جوکر» دشمنِ کدام ابرقهرمان است؟', 'o'=>['سوپرمن','بتمن','اسپایدرمن','فلش'], 'a'=>1 ],
            ],
            'nature' => [
                [ 'q'=>'بزرگ‌ترین جانورِ روی زمین کدام است؟', 'o'=>['فیل','نهنگِ آبی','کرگدن','زرافه'], 'a'=>1 ],
                [ 'q'=>'سریع‌ترین جانورِ خشکی کدام است؟', 'o'=>['شیر','یوزپلنگ','اسب','آهو'], 'a'=>1 ],
                [ 'q'=>'بلندترین جانورِ جهان کدام است؟', 'o'=>['فیل','زرافه','شترمرغ','اسب'], 'a'=>1 ],
                [ 'q'=>'زنبورِ عسل چه چیزی تولید می‌کند؟', 'o'=>['ابریشم','عسل','شیر','نخ'], 'a'=>1 ],
                [ 'q'=>'کدام پرنده نمی‌تواند پرواز کند؟', 'o'=>['عقاب','پنگوئن','کبوتر','طوطی'], 'a'=>1 ],
                [ 'q'=>'شُش‌های انسان برای چه کاری هستند؟', 'o'=>['گوارش','تنفس','پمپاژِ خون','تفکر'], 'a'=>1 ],
                [ 'q'=>'گیاهان با کدام فرآیند غذا می‌سازند؟', 'o'=>['تنفس','فتوسنتز','تخمیر','هضم'], 'a'=>1 ],
                [ 'q'=>'کدام جانور «پادشاهِ جنگل» نامیده می‌شود؟', 'o'=>['ببر','شیر','پلنگ','گرگ'], 'a'=>1 ],
            ],
            'math' => [
                [ 'q'=>'۱۲ × ۸ = ؟', 'o'=>['۸۶','۹۶','۱۰۸','۸۸'], 'a'=>1 ],
                [ 'q'=>'۱۵ + ۲۷ = ؟', 'o'=>['۴۰','۴۲','۴۴','۳۲'], 'a'=>1 ],
                [ 'q'=>'۱۰۰ ÷ ۴ = ؟', 'o'=>['۲۰','۲۵','۴۰','۵۰'], 'a'=>1 ],
                [ 'q'=>'مجذورِ عددِ ۹ چند است؟', 'o'=>['۱۸','۸۱','۹۹','۷۲'], 'a'=>1 ],
                [ 'q'=>'عددِ بعدی در دنباله‌ی ۲، ۴، ۸، ۱۶، … چیست؟', 'o'=>['۲۰','۲۴','۳۲','۳۶'], 'a'=>2 ],
                [ 'q'=>'۷ × ۷ = ؟', 'o'=>['۴۲','۴۹','۵۶','۳۶'], 'a'=>1 ],
                [ 'q'=>'نصفِ عددِ ۵۰ چند است؟', 'o'=>['۲۰','۲۵','۳۰','۱۰۰'], 'a'=>1 ],
                [ 'q'=>'یک ساعت چند دقیقه است؟', 'o'=>['۳۰','۶۰','۹۰','۱۲۰'], 'a'=>1 ],
            ],
            'english' => [
                [ 'q'=>'معنیِ کلمه‌ی "Apple" چیست؟', 'o'=>['سیب','پرتقال','موز','انگور'], 'a'=>0 ],
                [ 'q'=>'معنیِ کلمه‌ی "Book" چیست؟', 'o'=>['دفتر','کتاب','قلم','میز'], 'a'=>1 ],
                [ 'q'=>'جمعِ کلمه‌ی "child" کدام است؟', 'o'=>['childs','children','childes','child'], 'a'=>1 ],
                [ 'q'=>'معنیِ کلمه‌ی "Happy" چیست؟', 'o'=>['غمگین','خوشحال','عصبانی','خسته'], 'a'=>1 ],
                [ 'q'=>'گذشته‌ی فعلِ "Run" کدام است؟', 'o'=>['runed','ran','running','runs'], 'a'=>1 ],
                [ 'q'=>'معنیِ کلمه‌ی "Water" چیست؟', 'o'=>['آب','آتش','باد','خاک'], 'a'=>0 ],
                [ 'q'=>'متضادِ کلمه‌ی "Big" کدام است؟', 'o'=>['Large','Small','Tall','Wide'], 'a'=>1 ],
                [ 'q'=>'معنیِ کلمه‌ی "Friend" چیست؟', 'o'=>['دشمن','دوست','همسایه','معلم'], 'a'=>1 ],
            ],
            'games' => [
                [ 'q'=>'شخصیتِ «ماریو» متعلق به کدام شرکت است؟', 'o'=>['سونی','نینتندو','مایکروسافت','سگا'], 'a'=>1 ],
                [ 'q'=>'در «ماینکرفت» بلوک‌ها بیشتر چه شکلی هستند؟', 'o'=>['کروی','مکعبی','هرمی','استوانه‌ای'], 'a'=>1 ],
                [ 'q'=>'کنسولِ «پلی‌استیشن» محصولِ کدام شرکت است؟', 'o'=>['سونی','نینتندو','مایکروسافت','اپل'], 'a'=>0 ],
                [ 'q'=>'کنسولِ «ایکس‌باکس» محصولِ کدام شرکت است؟', 'o'=>['سونی','نینتندو','مایکروسافت','سگا'], 'a'=>2 ],
                [ 'q'=>'در بازیِ «پک‌من» شخصیتِ اصلی چه چیزی می‌خورد؟', 'o'=>['سکه','نقطه','میوه','ستاره'], 'a'=>1 ],
                [ 'q'=>'بازیِ «فورتنایت» بیشتر در چه سبکی است؟', 'o'=>['مسابقه‌ای','بتل‌رویال','ورزشی','پازل'], 'a'=>1 ],
                [ 'q'=>'شخصیتِ «سونیک» چه جانوری است؟', 'o'=>['روباه','جوجه‌تیغی','سگ','گربه'], 'a'=>1 ],
                [ 'q'=>'در بازیِ «GTA» بازیکن بیشتر چه می‌کند؟', 'o'=>['آشپزی','رانندگی و ماجراجویی','کشاورزی','ساخت‌وساز'], 'a'=>1 ],
            ],
        ];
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
            $code = 'QZ';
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
        // لابی/صف‌های رهاشده‌ی بیش از ۳۰ دقیقه
        $cut1 = gmdate( 'Y-m-d H:i:s', time() - 30 * 60 );
        $stale = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE status IN ('lobby','matching') AND created_at < %s", $cut1
        ) );
        foreach ( (array) $stale as $rid ) self::destroy_room( (int) $rid, true );

        // بازی‌های نیمه‌کاره‌ی بیش از ۲ ساعت
        $cut2 = gmdate( 'Y-m-d H:i:s', time() - 2 * 3600 );
        $old = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM " . self::rooms_tbl() . " WHERE status NOT IN ('ended','lobby','matching') AND updated_at < %s", $cut2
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
