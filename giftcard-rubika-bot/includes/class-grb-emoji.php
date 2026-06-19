<?php
/**
 * GRB_Emoji — بازی «حدس کلمه از روی ایموجی»
 *
 * دو حالت:
 *   • 👤 آفلاین (Solo): تمرینی و تک‌نفره؛ انتخابِ سطح (آسان/متوسط/سخت) یا حالتِ
 *     «مرحله‌ای» (آسان←متوسط←سخت). امتیاز، رکوردِ شخصی و ستاره دارد.
 *   • 👥 آنلاین (PvP): دونفرهٔ رقابتی با حریفِ تصادفی یا با کد؛ هر سؤال ایموجیِ
 *     مشترک با تایمر، و هر چه سریع‌تر جوابِ درست بدهی امتیازِ بیشتری می‌گیری.
 *
 * آفلاین در user_meta نگه‌داری می‌شود (بدون نیاز به اتاق)؛ آنلاین مثلِ سایر
 * بازی‌ها relay و استپ‌محور است (اتاق/بازیکن + تایمرِ پشتیبان).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Emoji {

    const OPT_ENABLED  = 'grb_emoji_enabled';
    const OPT_DB_READY = 'grb_emoji_db_ready';

    const SOLO_Q   = 8;   // تعداد سؤالِ هر اجرای تک‌سطح
    const STAGE_Q  = 5;   // تعداد سؤالِ هر مرحله در حالتِ مرحله‌ای
    const PVP_Q    = 12;  // تعداد سؤالِ بازیِ آنلاین
    const T_Q      = 45;  // مهلتِ هر سؤالِ آنلاین (ثانیه)
    const ONLINE_TTL = 900;

    /* ───────────────────────── فعال‌بودن و نصب ───────────────────────── */

    public static function is_enabled(): bool {
        return get_option( self::OPT_ENABLED, '1' ) !== '0';
    }
    public static function init(): void {
        if ( get_option( self::OPT_DB_READY ) !== GRB_VERSION ) {
            self::install_tables();
            update_option( self::OPT_DB_READY, GRB_VERSION );
        }
        add_action( 'grb_emoji_cleanup', [ __CLASS__, 'cron_cleanup' ] );
        if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'grb_emoji_cleanup' ) ) {
            wp_schedule_event( time() + 1200, 'hourly', 'grb_emoji_cleanup' );
        }
        add_action( 'grb_emoji_tick', [ __CLASS__, 'tick_rooms' ] );
        add_action( 'grb_emg_tick', [ __CLASS__, 'eg_tick' ], 10, 2 );
    }

    private static function rooms_tbl(): string { global $wpdb; return $wpdb->prefix . 'grb_emoji_rooms'; }
    private static function players_tbl(): string { global $wpdb; return $wpdb->prefix . 'grb_emoji_players'; }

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

    /* ───────────────────────── نام/متا ───────────────────────── */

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
             VALUES (%s, 'grb_game_name', %s) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
            $chat_id, $name
        ) );
    }

    private static function meta_get( string $chat_id, string $key ): ?array {
        $raw = class_exists( 'GRB_Database' ) ? GRB_Database::get_user_meta( $chat_id, $key ) : null;
        if ( ! $raw ) return null;
        $d = json_decode( (string) $raw, true );
        return is_array( $d ) ? $d : null;
    }
    private static function meta_set( string $chat_id, string $key, array $data ): void {
        global $wpdb;
        $json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE );
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}grb_user_meta (chat_id, meta_key, meta_value)
             VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
            $chat_id, $key, $json
        ) );
    }
    private static function meta_del( string $chat_id, string $key ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}grb_user_meta WHERE chat_id=%s AND meta_key=%s", $chat_id, $key
        ) );
    }

    /* ───────────────────────── روتر اصلی ───────────────────────── */

    public static function maybe_handle( string $chat_id, string $text, string $button_id, array $msg, array $upd, $user, string $display_name ): bool {
        if ( ! self::is_enabled() ) return false;
        self::tick_rooms();

        if ( $button_id === 'm:emoji' || $button_id === 'em:menu' ) { self::show_menu( $chat_id ); return true; }
        if ( strpos( $button_id, 'em:' ) === 0 ) {
            self::handle_button( $chat_id, substr( $button_id, 3 ), $display_name );
            return true;
        }

        $state = is_object( $user ) ? (string) ( $user->state ?? 'idle' ) : 'idle';
        $t     = trim( $text );

        // گرفتنِ نام (برای آنلاین)
        if ( $state === 'emoji_name' ) {
            if ( $t === '🔙 بازگشت' || $t === 'بازگشت' || strpos( $t, '/start' ) === 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return true; }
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

        if ( $state === 'emoji_code' ) {
            if ( $t === '🔴 انصراف' || $t === 'انصراف' || strpos( $t, '/start' ) === 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return true; }
            if ( $t !== '' ) { self::join_by_code( $chat_id, $t ); return true; }
            return true;
        }

        // آفلاین در حال بازی
        if ( $state === 'emoji_play' ) {
            if ( $t !== '' && strpos( $t, '/start' ) === 0 ) { self::clear_solo( $chat_id ); return false; }
            if ( $button_id !== '' && strpos( $button_id, 'em:' ) !== 0 ) {
                GRB_API::send_message_custom( $chat_id,
                    "🎮 شما در حالِ «حدس ایموجی» هستید.\nبرای خروج «🔴 خروج» را بزنید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'em:quit', '🔴 خروج' ) ] ] ) );
                return true;
            }
            if ( $t !== '' && $t[0] !== '/' ) { self::solo_answer( $chat_id, $t ); return true; }
            return true;
        }

        // آنلاین: لابی/بازی
        if ( $state === 'emoji_lobby' || $state === 'emoji_pvp' ) {
            $room_id = self::current_room_id( $chat_id );
            if ( $room_id <= 0 ) { GRB_Database::set_state( $chat_id, 'idle' ); return false; }
            if ( $t !== '' && strpos( $t, '/start' ) === 0 ) { self::leave( $chat_id, true ); return false; }
            if ( $button_id !== '' && strpos( $button_id, 'em:' ) !== 0 ) {
                GRB_API::send_message_custom( $chat_id,
                    "🎮 شما داخلِ بازیِ آنلاینِ «حدس ایموجی» هستید.\nبرای خروج «🔴 خروج از بازی» را بزنید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'em:leave', '🔴 خروج از بازی' ) ] ] ) );
                return true;
            }
            if ( $t !== '' && $t[0] !== '/' && $state === 'emoji_pvp' ) { self::pvp_answer( $room_id, $chat_id, $t ); return true; }
            return true;
        }

        if ( $t !== '' ) {
            if ( $t === '🎮 حدس ایموجی' || $t === 'حدس ایموجی' ) { self::show_menu( $chat_id ); return true; }
            if ( preg_match( '/^EM[-_]?[A-Z0-9]{4,8}$/i', $t ) ) { self::join_by_code( $chat_id, $t ); return true; }
        }
        return false;
    }

    private static function handle_button( string $chat_id, string $action, string $display_name ): void {
        if ( strpos( $action, 'diff:' ) === 0 ) { self::start_solo( $chat_id, substr( $action, 5 ) ); return; }
        switch ( $action ) {
            case 'menu':    self::show_menu( $chat_id ); return;
            case 'solo':    self::show_solo_menu( $chat_id ); return;
            case 'online':  self::show_online_menu( $chat_id ); return;
            case 'records': self::show_records( $chat_id ); return;
            case 'help':    self::show_help( $chat_id ); return;
            case 'skip':    self::solo_skip( $chat_id ); return;
            case 'quit':    self::confirm_quit( $chat_id ); return;
            case 'quityes': self::clear_solo( $chat_id, true ); return;
            case 'quitno':  GRB_API::send_message_custom( $chat_id, "🎮 باشه، به بازی ادامه بده!" ); return;
            case 'rand':    self::require_name_then( $chat_id, 'online' ); return;
            case 'create':  self::require_name_then( $chat_id, 'create' ); return;
            case 'join':    self::prompt_code( $chat_id ); return;
            case 'cancel':  self::cancel_room( $chat_id ); return;
            case 'leave':    self::confirm_leave( $chat_id ); return;
            case 'leaveyes': self::leave( $chat_id ); return;
            case 'leaveno':  GRB_API::send_message_custom( $chat_id, "🎮 باشه، به بازی برگشتیم. ادامه بده!" ); return;
            case 'refresh': self::refresh_panel( $chat_id ); return;
            case 'start':   self::start_pvp_host( $chat_id ); return;
        }
    }

    private static function require_name_then( string $chat_id, string $act ): void {
        $name = self::get_name( $chat_id );
        if ( $name !== '' ) { self::run_action( $chat_id, $act ); return; }
        GRB_Database::set_state( $chat_id, 'emoji_name', [ 'act' => $act ] );
        GRB_API::send_message_custom( $chat_id,
            "👋 قبل از بازیِ آنلاین، اسمت را بفرست:\n(به حریف نشان داده می‌شود)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'em:menu', '🔙 بازگشت' ) ] ] ) );
    }
    private static function run_action( string $chat_id, string $act ): void {
        if ( $act === 'online' ) { self::join_online( $chat_id ); return; }
        if ( $act === 'create' ) { self::create_room( $chat_id ); return; }
        if ( strpos( $act, 'join:' ) === 0 ) { self::do_join( $chat_id, substr( $act, 5 ) ); return; }
        self::show_menu( $chat_id );
    }

    /* ───────────────────────── منوها ───────────────────────── */

    private static function show_menu( string $chat_id ): void {
        $rid = self::current_room_id( $chat_id );
        if ( $rid > 0 ) {
            $room = self::get_room( $rid );
            if ( $room && $room['status'] === 'lobby' )    { self::show_lobby_to( $rid, $chat_id ); return; }
            if ( $room && $room['status'] === 'matching' ) { self::show_matching_to( $rid, $chat_id ); return; }
            if ( $room && $room['status'] !== 'ended' ) {
                GRB_API::send_message_custom( $chat_id, "🎮 شما در یک بازیِ آنلاین هستید.",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'em:leave', '🔴 خروج از بازی' ) ] ] ) );
                return;
            }
        }
        $rows = [
            [ GRB_API::inline_button( 'em:online',  '🌐 بازی آنلاین' ), GRB_API::inline_button( 'em:solo', '👤 بازی آفلاین' ) ],
            [ GRB_API::inline_button( 'em:records', '🏆 رکوردها' ), GRB_API::inline_button( 'em:help', '📜 راهنما' ) ],
            [ GRB_API::inline_button( 'game:menu',  '🚪 خروج' ) ],
        ];
        GRB_API::send_message_custom( $chat_id,
            "«🎮 حدس ایموجی»\n━━━━━━━━━━━━━━\n"
          . "از روی ترکیبِ ایموجی‌ها کلمه/اسم را حدس بزن!\n\n"
          . "👤 «آفلاین» — تمرینی، با سطح‌بندی و رکوردِ شخصی\n"
          . "👥 «آنلاین» — رقابتِ دونفرهٔ زنده با تایمر",
            GRB_API::inline_keypad( $rows )
        );
    }

    private static function show_solo_menu( string $chat_id ): void {
        $rows = [
            [ GRB_API::inline_button( 'em:diff:easy',   '🟢 آسان' ) ],
            [ GRB_API::inline_button( 'em:diff:medium', '🟡 متوسط' ) ],
            [ GRB_API::inline_button( 'em:diff:hard',   '🔴 سخت' ) ],
            [ GRB_API::inline_button( 'em:diff:staged', '🪜 مرحله‌ای (آسان←متوسط←سخت)' ) ],
            [ GRB_API::inline_button( 'em:menu',        '🔙 بازگشت' ) ],
        ];
        GRB_API::send_message_custom( $chat_id,
            "«👤 بازی آفلاین»\n━━━━━━━━━━━━━━\n"
          . "یک سطح را انتخاب کن:\n"
          . "🟢 آسان · 🟡 متوسط · 🔴 سخت\n"
          . "🪜 «مرحله‌ای» = هر سه سطح پشتِ‌سرِ هم با باز شدنِ مرحله‌ها",
            GRB_API::inline_keypad( $rows )
        );
    }

    private static function show_online_menu( string $chat_id ): void {
        $rows = [
            [ GRB_API::inline_button( 'em:rand',   '🎲 حریف تصادفی' ) ],
            [ GRB_API::inline_button( 'em:create', '👥 بازی با دوستان' ) ],
            [ GRB_API::inline_button( 'em:join',   '🔢 ورود با کد' ) ],
            [ GRB_API::inline_button( 'em:menu',   '🔙 بازگشت' ) ],
        ];
        GRB_API::send_message_custom( $chat_id,
            "«👥 بازی آنلاین (PvP)»\n━━━━━━━━━━━━━━\n"
          . "دونفرهٔ رقابتی؛ هر سؤال ایموجیِ مشترک با تایمرِ «" . self::fa_num( self::T_Q ) . " ثانیه».\n"
          . "هر چه سریع‌تر جوابِ درست بدهی، امتیازِ بیشتری می‌گیری.\n\n"
          . "🎲 «حریف تصادفی» — تا پیدا شدنِ حریف صبر کن\n"
          . "➕ «ساخت بازی» — کد بساز و بفرست",
            GRB_API::inline_keypad( $rows )
        );
    }

    private static function show_help( string $chat_id ): void {
        $txt =
            "«📜 راهنمای حدس ایموجی»\n━━━━━━━━━━━━━━\n"
          . "🧩 یک ترکیبِ ایموجی نشان داده می‌شود و تو باید کلمه/اسمِ مرتبط را حدس بزنی.\n"
          . "مثال: «🍎📱» → «اپل»\n\n"
          . "👤 آفلاین:\n"
          . "• سطح‌ها: آسان/متوسط/سخت یا مرحله‌ای\n"
          . "• هر جوابِ درست = +۱۰ امتیاز؛ غلط = ۰ (جوابِ درست نشان داده می‌شود)\n"
          . "• رکوردِ شخصی و ⭐ ذخیره می‌شود\n\n"
          . "👥 آنلاین:\n"
          . "• دو نفر، تایمرِ مشترکِ «" . self::fa_num( self::T_Q ) . " ثانیه» در هر سؤال\n"
          . "• هر چه سریع‌تر جواب بدهی امتیازِ بیشتری می‌گیری؛ نفری که در زمان جواب ندهد امتیازی نمی‌گیرد. در پایان نفرِ با امتیازِ بیشتر می‌برد\n\n"
          . "💡 جواب‌ها به فارسی یا انگلیسی پذیرفته می‌شوند.";
        GRB_API::send_message_custom( $chat_id, $txt,
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'em:menu', '🔙 بازگشت' ) ] ] ) );
    }

    private static function show_records( string $chat_id ): void {
        $rec = self::meta_get( $chat_id, 'grb_emoji_rec' ) ?? [];
        $best   = (int) ( $rec['best']   ?? 0 );
        $easy   = (int) ( $rec['easy']   ?? 0 );
        $medium = (int) ( $rec['medium'] ?? 0 );
        $hard   = (int) ( $rec['hard']   ?? 0 );
        $staged = (int) ( $rec['staged'] ?? 0 );
        $stars  = (int) ( $rec['stars']  ?? 0 );
        $stage_unlocked = (int) ( $rec['stage_unlocked'] ?? 1 );

        $txt =
            "«🏆 رکوردهای تو»\n━━━━━━━━━━━━━━\n"
          . "⭐ بهترین امتیازِ کل: " . self::fa_num( $best ) . "\n"
          . "🌟 بیشترین ستاره در یک اجرا: " . str_repeat( '⭐', max( 0, min( 3, $stars ) ) ) . ( $stars > 0 ? '' : '—' ) . "\n\n"
          . "🟢 آسان: " . self::fa_num( $easy ) . "\n"
          . "🟡 متوسط: " . self::fa_num( $medium ) . "\n"
          . "🔴 سخت: " . self::fa_num( $hard ) . "\n"
          . "🪜 مرحله‌ای: " . self::fa_num( $staged ) . "\n"
          . "🏅 بالاترین مرحلهٔ بازشده: " . self::fa_num( $stage_unlocked );
        GRB_API::send_message_custom( $chat_id, $txt,
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'em:solo', '🎮 شروع بازی' ) ], [ GRB_API::inline_button( 'em:menu', '🔙 بازگشت' ) ] ] ) );
    }

    /* ───────────────────────── آفلاین (Solo) ───────────────────────── */

    private static function start_solo( string $chat_id, string $diff ): void {
        $valid = [ 'easy', 'medium', 'hard', 'staged' ];
        if ( ! in_array( $diff, $valid, true ) ) { self::show_solo_menu( $chat_id ); return; }

        if ( $diff === 'staged' ) {
            $stage_diffs = [ 'easy', 'medium', 'hard' ];
            $qs = self::sample( 'easy', self::STAGE_Q );
            $game = [
                'mode'   => 'staged',
                'stages' => $stage_diffs,
                'stage'  => 0,
                'qs'     => $qs,
                'qi'     => 0,
                'correct'=> 0,
                'wrong'  => 0,
                'score'  => 0,
            ];
        } else {
            $qs = self::sample( $diff, self::SOLO_Q );
            $game = [
                'mode'    => 'single',
                'diff'    => $diff,
                'qs'      => $qs,
                'qi'      => 0,
                'correct' => 0,
                'wrong'   => 0,
                'score'   => 0,
            ];
        }
        self::meta_set( $chat_id, 'grb_emoji', $game );
        GRB_Database::set_state( $chat_id, 'emoji_play' );

        $label = $diff === 'staged' ? '🪜 مرحله‌ای' : self::diff_label( $diff );
        GRB_API::send_message_custom( $chat_id, "🎮 بازیِ آفلاین — سطح: " . $label . "\nآماده باش!" );
        if ( $diff === 'staged' ) {
            GRB_API::send_message_custom( $chat_id, "🏁 مرحلهٔ ۱ — 🟢 آسان" );
        }
        self::send_question( $chat_id );
    }

    private static function send_question( string $chat_id ): void {
        $game = self::meta_get( $chat_id, 'grb_emoji' );
        if ( ! $game ) { GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return; }
        $qs = (array) $game['qs'];
        $qi = (int) $game['qi'];
        if ( $qi >= count( $qs ) ) { self::next_stage_or_end( $chat_id ); return; }

        $q = $qs[ $qi ];
        $emoji = (string) ( $q['e'] ?? '' );

        if ( ( $game['mode'] ?? '' ) === 'staged' ) {
            $stage = (int) $game['stage'];
            $head = "🧠 مرحلهٔ " . self::fa_num( $stage + 1 ) . " — سؤالِ " . self::fa_num( $qi + 1 ) . "/" . self::fa_num( count( $qs ) );
        } else {
            $head = "🧠 سؤالِ " . self::fa_num( $qi + 1 ) . "/" . self::fa_num( count( $qs ) ) . " — " . self::diff_label( (string) $game['diff'] );
        }

        $rows = [
            [ GRB_API::inline_button( 'em:skip', '⏭ رد کردن' ) ],
            [ GRB_API::inline_button( 'em:quit', '🔴 خروج' ) ],
        ];
        GRB_API::send_message_custom( $chat_id,
            $head . "\n━━━━━━━━━━━━━━\n\n      " . $emoji . "\n\n💬 جوابت را بنویس:",
            GRB_API::inline_keypad( $rows )
        );
    }

    private static function solo_answer( string $chat_id, string $answer ): void {
        $game = self::meta_get( $chat_id, 'grb_emoji' );
        if ( ! $game ) { GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return; }
        $qs = (array) $game['qs'];
        $qi = (int) $game['qi'];
        if ( $qi >= count( $qs ) ) { self::next_stage_or_end( $chat_id ); return; }
        $q = $qs[ $qi ];

        if ( self::match_answer( $answer, (array) ( $q['a'] ?? [] ) ) ) {
            $game['correct'] = (int) $game['correct'] + 1;
            $game['score']   = (int) $game['score'] + 10;
            GRB_API::send_message_custom( $chat_id, "✅ درست بود! +۱۰\n(" . $q['e'] . " = «" . self::primary( $q ) . "»)" );
        } else {
            $game['wrong'] = (int) $game['wrong'] + 1;
            GRB_API::send_message_custom( $chat_id, "❌ نه! جوابِ درست: «" . self::primary( $q ) . "»" );
        }
        $game['qi'] = $qi + 1;
        self::meta_set( $chat_id, 'grb_emoji', $game );
        self::send_question( $chat_id );
    }

    private static function solo_skip( string $chat_id ): void {
        $game = self::meta_get( $chat_id, 'grb_emoji' );
        if ( ! $game ) { GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return; }
        $qs = (array) $game['qs'];
        $qi = (int) $game['qi'];
        if ( $qi < count( $qs ) ) {
            $q = $qs[ $qi ];
            $game['wrong'] = (int) $game['wrong'] + 1;
            GRB_API::send_message_custom( $chat_id, "⏭ رد شد. جوابِ درست: «" . self::primary( $q ) . "»" );
            $game['qi'] = $qi + 1;
            self::meta_set( $chat_id, 'grb_emoji', $game );
        }
        self::send_question( $chat_id );
    }

    private static function next_stage_or_end( string $chat_id ): void {
        $game = self::meta_get( $chat_id, 'grb_emoji' );
        if ( ! $game ) { GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return; }

        if ( ( $game['mode'] ?? '' ) === 'staged' ) {
            $stage = (int) $game['stage'];
            $stages = (array) $game['stages'];
            if ( $stage + 1 < count( $stages ) ) {
                $stage++;
                $game['stage'] = $stage;
                $game['qs'] = self::sample( (string) $stages[ $stage ], self::STAGE_Q );
                $game['qi'] = 0;
                self::meta_set( $chat_id, 'grb_emoji', $game );

                // ثبتِ بازشدنِ مرحله در رکورد
                $rec = self::meta_get( $chat_id, 'grb_emoji_rec' ) ?? [];
                if ( (int) ( $rec['stage_unlocked'] ?? 1 ) < $stage + 1 ) { $rec['stage_unlocked'] = $stage + 1; self::meta_set( $chat_id, 'grb_emoji_rec', $rec ); }

                $label = self::diff_label( (string) $stages[ $stage ] );
                GRB_API::send_message_custom( $chat_id, "🏅 مرحلهٔ " . self::fa_num( $stage + 1 ) . " باز شد! — " . $label );
                self::send_question( $chat_id );
                return;
            }
        }
        self::finish_solo( $chat_id );
    }

    private static function finish_solo( string $chat_id ): void {
        $game = self::meta_get( $chat_id, 'grb_emoji' );
        if ( ! $game ) { GRB_Database::set_state( $chat_id, 'idle' ); self::show_menu( $chat_id ); return; }
        $correct = (int) $game['correct'];
        $wrong   = (int) $game['wrong'];
        $score   = (int) $game['score'];
        $total   = $correct + $wrong;
        $stars   = self::stars_for( $correct, max( 1, $total ) );

        // به‌روزرسانیِ رکورد
        $rec = self::meta_get( $chat_id, 'grb_emoji_rec' ) ?? [];
        if ( $score > (int) ( $rec['best'] ?? 0 ) )   $rec['best']  = $score;
        if ( $stars > (int) ( $rec['stars'] ?? 0 ) )  $rec['stars'] = $stars;
        $mode = (string) ( $game['mode'] ?? 'single' );
        if ( $mode === 'staged' ) {
            if ( $score > (int) ( $rec['staged'] ?? 0 ) ) $rec['staged'] = $score;
        } else {
            $d = (string) ( $game['diff'] ?? 'easy' );
            if ( $score > (int) ( $rec[ $d ] ?? 0 ) ) $rec[ $d ] = $score;
        }
        self::meta_set( $chat_id, 'grb_emoji_rec', $rec );

        self::meta_del( $chat_id, 'grb_emoji' );
        GRB_Database::set_state( $chat_id, 'idle' );

        $best = (int) $rec['best'];
        $new_record = ( $score >= $best && $score > 0 );
        $did_well   = ( $new_record || $correct >= max( 1, $wrong ) );

        $head = $did_well
            ? "🏆 «پایانِ بازیِ حدس ایموجی»\n\n(🎉 آفرین! بازیِ خوبی انجام دادی)\n━━━━━━━━━━━━━━\n"
            : "🧩 «پایانِ بازیِ حدس ایموجی»\n\n(💪 این بار کمی سخت بود؛ دفعهٔ بعد بهتر می‌شوی)\n━━━━━━━━━━━━━━\n";

        $txt = $head
          . "🎯 «آمارِ بازی»:\n"
          . "• تعدادِ مراحل: " . self::fa_num( $total ) . "\n"
          . "• پاسخِ صحیح: " . self::fa_num( $correct ) . "\n"
          . "• پاسخِ اشتباه: " . self::fa_num( $wrong ) . "\n"
          . "━━━━━━━━━━━━━━\n"
          . "⭐ «امتیاز»: " . self::fa_num( $score ) . "\n"
          . "🌟 «ستاره»: " . ( $stars > 0 ? str_repeat( '⭐', $stars ) : '—' ) . "\n"
          . ( $new_record ? "\n🎉 «رکوردِ جدید»!" : "\n🥇 بهترین رکوردِ تو: " . self::fa_num( $best ) );

        $rows = [
            [ GRB_API::inline_button( 'em:solo',    '🔁 بازیِ دوباره' ) ],
            [ GRB_API::inline_button( 'em:records', '🏆 رکوردها' ), GRB_API::inline_button( 'em:menu', '🔙 منو' ) ],
        ];
        GRB_API::send_message_custom( $chat_id, $txt, GRB_API::inline_keypad( $rows ) );
    }

    private static function clear_solo( string $chat_id, bool $announce = false ): void {
        self::meta_del( $chat_id, 'grb_emoji' );
        GRB_Database::set_state( $chat_id, 'idle' );
        if ( $announce ) self::show_menu( $chat_id );
    }

    /* ───────────────────────── آنلاین (PvP) — اتاق/بازیکن ───────────────────────── */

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
             WHERE p.chat_id=%s AND r.status <> 'ended' ORDER BY p.room_id DESC LIMIT 1",
            $chat_id
        ) );
        return (int) $id;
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

    private static function schedule_tick( int $deadline ): void {
        if ( ! function_exists( 'wp_schedule_single_event' ) ) return;
        $when = max( time() + 1, $deadline + 1 );
        wp_schedule_single_event( $when, 'grb_emoji_tick', [ (int) $deadline ] );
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
        $now = time();
        $rows = $wpdb->get_results( "SELECT id, status, state FROM " . self::rooms_tbl() . " WHERE status IN ('play','matching')", ARRAY_A );
        foreach ( (array) $rows as $r ) {
            $st = json_decode( (string) $r['state'], true );
            $dl = is_array( $st ) ? (int) ( $st['deadline'] ?? 0 ) : 0;
            if ( $dl > 0 && $dl <= $now ) self::advance_phase( (int) $r['id'], (string) $r['status'] );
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
        if ( $expected === 'matching' ) { if ( count( self::roster( $room_id ) ) >= 2 ) self::start_pvp( $room_id ); else self::clear_deadline( $room_id ); return; }
        if ( $expected === 'play' ) self::pvp_timeout( $room_id );
    }

    private static function send_keys( string $chat_id, string $text, array $rows ): void {
        $inline = GRB_API::inline_keypad( $rows );
        $chatkb = GRB_API::chat_keypad( $rows );
        $map = [];
        foreach ( $rows as $row ) foreach ( $row as $b ) {
            $lbl = (string) ( $b['button_text'] ?? '' ); $id = (string) ( $b['id'] ?? '' );
            if ( $lbl !== '' && $id !== '' ) $map[ $lbl ] = $id;
        }
        GRB_API::send_message_custom( $chat_id, $text, $inline, $chatkb );
        GRB_API::remember_text_buttons( $chat_id, $map );
    }
    private static function clear_kp_all( int $room_id ): void {
        foreach ( self::roster( $room_id ) as $p ) GRB_API::forget_text_buttons( (string) $p['chat_id'] );
    }

    private static function gen_code(): string {
        global $wpdb;
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $code = 'EM';
            for ( $i = 0; $i < 5; $i++ ) $code .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . self::rooms_tbl() . " WHERE code=%s LIMIT 1", $code ) );
        } while ( $exists );
        return $code;
    }

    private static function prompt_code( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'emoji_code' );
        GRB_API::send_message_custom( $chat_id, "🔢 کدِ اتاق را بفرست:\n(مثل EM7K2P9)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'em:menu', '🔙 بازگشت' ) ] ] ) );
    }
    private static function join_by_code( string $chat_id, string $code ): void {
        $norm = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $code ) );
        if ( $norm === '' ) { GRB_API::send_message_custom( $chat_id, "کد نامعتبر است." ); return; }
        self::require_name_then( $chat_id, 'join:' . $norm );
    }

    private static function create_room( string $chat_id ): void {
        global $wpdb;
        $rid = self::current_room_id( $chat_id );
        if ( $rid > 0 ) { $room = self::get_room( $rid ); if ( $room && $room['status'] === 'lobby' ) { self::show_lobby_to( $rid, $chat_id ); return; } }
        $code = self::gen_code();
        $wpdb->insert( self::rooms_tbl(), [
            'code' => $code, 'host' => $chat_id, 'status' => 'lobby',
            'settings' => wp_json_encode( [ 'mode' => 'p2p' ], JSON_UNESCAPED_UNICODE ),
            'state' => wp_json_encode( [], JSON_UNESCAPED_UNICODE ),
            'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%s','%s','%s','%s' ] );
        $room_id = (int) $wpdb->insert_id;
        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [ 'room_id' => $room_id, 'chat_id' => $chat_id, 'name' => $name !== '' ? $name : 'میزبان', 'created_at' => current_time( 'mysql' ) ], [ '%d','%s','%s','%s' ] );
        GRB_Database::set_state( $chat_id, 'emoji_lobby' );
        self::show_lobby_to( $room_id, $chat_id );
    }
    private static function do_join( string $chat_id, string $code ): void {
        global $wpdb;
        $room = self::get_room_by_code( $code );
        if ( ! $room ) { GRB_API::send_message_custom( $chat_id, "❌ اتاقی با این کد پیدا نشد.", GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'em:join', '🔢 ورود با کد' ) ], [ GRB_API::inline_button( 'em:menu', '🔙 بازگشت' ) ] ] ) ); return; }
        $room_id = (int) $room['id'];
        if ( $room['status'] !== 'lobby' ) { GRB_API::send_message_custom( $chat_id, "⛔ این بازی شروع شده یا پر است." ); return; }
        if ( self::player_in( $room_id, $chat_id ) ) { GRB_Database::set_state( $chat_id, 'emoji_lobby' ); self::show_lobby_to( $room_id, $chat_id ); return; }
        if ( count( self::roster( $room_id ) ) >= 2 ) { GRB_API::send_message_custom( $chat_id, "🚫 این اتاق پر است." ); return; }
        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [ 'room_id' => $room_id, 'chat_id' => $chat_id, 'name' => $name !== '' ? $name : 'بازیکن', 'created_at' => current_time( 'mysql' ) ], [ '%d','%s','%s','%s' ] );
        GRB_Database::set_state( $chat_id, 'emoji_lobby' );
        $jn = $name !== '' ? $name : 'بازیکن';
        self::broadcast( $room_id, "✅ «" . $jn . "» وارد بازی شد.", null, $chat_id );
        self::refresh_lobby_all( $room_id );
    }
    private static function refresh_lobby_all( int $room_id ): void { foreach ( self::roster( $room_id ) as $p ) self::show_lobby_to( $room_id, (string) $p['chat_id'] ); }
    private static function refresh_panel( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( $room && $room['status'] === 'matching' ) { self::show_matching_to( $room_id, $chat_id ); return; }
        self::show_lobby_to( $room_id, $chat_id );
    }

    private static function show_lobby_to( int $room_id, string $chat_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $players = self::roster( $room_id );
        $n = count( $players );
        $is_host = ( (string) $room['host'] === (string) $chat_id );
        $list = '';
        $i = 1;
        foreach ( $players as $p ) { $tag = ( (string) $p['chat_id'] === (string) $room['host'] ) ? ' 👑' : ''; $nm = str_replace( array( '(', ')', '«', '»' ), '', (string) $p['name'] ); $list .= self::fa_num( $i ) . ". " . $nm . $tag . "\n"; $i++; }
        $txt = "«👥 لابیِ حدس ایموجی»\n━━━━━━━━━━━━━━\n🔢 کدِ اتاق: [" . $room['code'] . "]\n(👥 بازیکن‌ها " . self::fa_num( $n ) . "/۲:\n" . rtrim( $list, "\n" ) . ")";
        $rows = [];
        if ( $is_host ) {
            if ( $n >= 2 ) $rows[] = [ GRB_API::inline_button( 'em:start', '🚀 شروع بازی' ) ];
            else           $txt .= "\n⏳ منتظرِ ورودِ حریف (کد را برایش بفرست).";
            $rows[] = [ GRB_API::inline_button( 'em:refresh', '🔄 به‌روزرسانی' ), GRB_API::inline_button( 'em:cancel', '🚫 لغو اتاق' ) ];
        } else {
            $txt .= "\n⏳ منتظرِ شروعِ بازی توسطِ میزبان بمان…";
            $rows[] = [ GRB_API::inline_button( 'em:refresh', '🔄 به‌روزرسانی' ), GRB_API::inline_button( 'em:leave', '🚪 خروج' ) ];
        }
        GRB_API::send_message_custom( $chat_id, $txt, GRB_API::inline_keypad( $rows ) );
    }

    private static function get_or_make_matching_room(): int {
        global $wpdb;
        $rid = (int) $wpdb->get_var( "SELECT id FROM " . self::rooms_tbl() . " WHERE status='matching' ORDER BY id DESC LIMIT 1" );
        if ( $rid > 0 ) return $rid;
        $code = self::gen_code();
        $wpdb->insert( self::rooms_tbl(), [ 'code' => $code, 'host' => '@online', 'status' => 'matching', 'settings' => wp_json_encode( [ 'mode' => 'online' ], JSON_UNESCAPED_UNICODE ), 'state' => wp_json_encode( [], JSON_UNESCAPED_UNICODE ), 'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ], [ '%s','%s','%s','%s','%s','%s','%s' ] );
        return (int) $wpdb->insert_id;
    }
    private static function join_online( string $chat_id ): void {
        global $wpdb;
        $cur = self::current_room_id( $chat_id );
        if ( $cur > 0 ) {
            $room = self::get_room( $cur );
            if ( $room && $room['status'] === 'matching' ) { self::show_matching_to( $cur, $chat_id ); return; }
            if ( $room && $room['status'] === 'lobby' )    { self::show_lobby_to( $cur, $chat_id ); return; }
            if ( $room && $room['status'] !== 'ended' ) { GRB_API::send_message_custom( $chat_id, "🎮 شما همین حالا در یک بازی هستید." ); return; }
        }
        $room_id = self::get_or_make_matching_room();
        if ( count( self::roster( $room_id ) ) >= 2 ) $room_id = self::get_or_make_matching_room();
        $name = self::get_name( $chat_id );
        $wpdb->insert( self::players_tbl(), [ 'room_id' => $room_id, 'chat_id' => $chat_id, 'name' => $name !== '' ? $name : 'بازیکن', 'created_at' => current_time( 'mysql' ) ], [ '%d','%s','%s','%s' ] );
        GRB_Database::set_state( $chat_id, 'emoji_lobby' );
        $jn = $name !== '' ? $name : 'بازیکن';
        self::broadcast( $room_id, "🌐 «" . $jn . "» به صفِ آنلاین پیوست.", null, $chat_id );
        if ( count( self::roster( $room_id ) ) >= 2 ) { self::start_pvp( $room_id ); return; }
        self::refresh_matching_all( $room_id );
    }
    private static function refresh_matching_all( int $room_id ): void { foreach ( self::roster( $room_id ) as $p ) self::show_matching_to( $room_id, (string) $p['chat_id'] ); }
    private static function show_matching_to( int $room_id, string $chat_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'matching' ) { self::show_menu( $chat_id ); return; }
        $players = self::roster( $room_id );
        $n = count( $players );
        $list = '';
        $i = 1;
        foreach ( $players as $p ) { $nm = str_replace( array( '(', ')', '«', '»' ), '', (string) $p['name'] ); $list .= self::fa_num( $i ) . ". " . $nm . "\n"; $i++; }
        $txt = "«🌐 حدس ایموجیِ آنلاین»\n━━━━━━━━━━━━━━\n(👥 بازیکنانِ آماده " . self::fa_num( $n ) . "/۲:\n" . rtrim( $list, "\n" ) . ")\n\n⏳ منتظرِ یک حریفِ دیگر…";
        self::send_to( $chat_id, $txt, GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'em:refresh', '🔄 به‌روزرسانی' ), GRB_API::inline_button( 'em:leave', '🚪 خروج از صف' ) ] ] ) );
    }

    private static function start_pvp_host( string $chat_id ): void {
        $room_id = self::current_room_id( $chat_id );
        if ( $room_id <= 0 ) { self::show_menu( $chat_id ); return; }
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'lobby' ) return;
        if ( (string) $room['host'] !== (string) $chat_id ) { GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند شروع کند." ); return; }
        if ( count( self::roster( $room_id ) ) < 2 ) { GRB_API::send_message_custom( $chat_id, "باید حریف وارد شود." ); return; }
        self::start_pvp( $room_id );
    }

    /** دو طرفِ آنلاین: side0=میزبان، side1=دیگری */
    private static function sides( int $room_id ): array {
        $room = self::get_room( $room_id );
        $players = self::roster( $room_id );
        $host = (string) ( $room['host'] ?? '' );
        $s0 = null; $s1 = null;
        foreach ( $players as $p ) {
            if ( (string) $p['chat_id'] === $host && $s0 === null ) $s0 = $p; else $s1 = $p;
        }
        if ( $s0 === null ) $s0 = $players[0] ?? null;
        if ( $s1 === null ) $s1 = $players[1] ?? null;
        return [
            [ 'chat_id' => $s0 ? (string) $s0['chat_id'] : '', 'name' => $s0 ? $s0['name'] : 'بازیکن ۱' ],
            [ 'chat_id' => $s1 ? (string) $s1['chat_id'] : '', 'name' => $s1 ? $s1['name'] : 'بازیکن ۲' ],
        ];
    }
    private static function side_index_of( int $room_id, string $chat_id ): int {
        $s = self::sides( $room_id );
        if ( (string) $s[0]['chat_id'] === (string) $chat_id ) return 0;
        if ( (string) $s[1]['chat_id'] === (string) $chat_id ) return 1;
        return -1;
    }

    private static function start_pvp( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || ! in_array( $room['status'], [ 'lobby', 'matching' ], true ) ) return;
        $players = self::roster( $room_id );
        if ( count( $players ) < 2 ) return;
        if ( $room['status'] === 'matching' ) self::update_room( $room_id, [ 'host' => (string) $players[0]['chat_id'] ] );

        $qs = self::sample( 'mix', self::PVP_Q );
        $state = [ 'qs' => $qs, 'qi' => 0, 'scores' => [ 0, 0 ], 'correct' => [ 0, 0 ], 'solved' => [], 'q_start' => 0, 'deadline' => 0 ];
        self::update_room( $room_id, [ 'status' => 'play' ] );
        self::save_state( $room_id, $state );

        $sides = self::sides( $room_id );
        foreach ( self::roster( $room_id ) as $p ) GRB_Database::set_state( (string) $p['chat_id'], 'emoji_pvp' );
        self::broadcast( $room_id,
            "«🎮 بازیِ آنلاین شروع شد!»\n"
          . "(👤 " . $sides[0]['name'] . "  🆚  " . $sides[1]['name'] . ")\n"
          . "🧩 " . self::fa_num( self::PVP_Q ) . " سؤال · هر سؤال " . self::fa_num( self::T_Q ) . " ثانیه\n"
          . "⚡ هر چه سریع‌تر جوابِ درست بدهی، امتیازِ بیشتری می‌گیری!"
        );
        self::pvp_send_q( $room_id );
    }

    private static function pvp_send_q( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        $qs = (array) $state['qs'];
        $qi = (int) $state['qi'];
        if ( $qi >= count( $qs ) ) { self::pvp_end( $room_id ); return; }
        $state['solved']  = [];
        $state['q_start'] = time();
        self::save_state( $room_id, $state );
        self::arm_deadline( $room_id, self::T_Q );

        $q = $qs[ $qi ];
        $txt = "«🎯 مرحله " . self::fa_num( $qi + 1 ) . "/" . self::fa_num( count( $qs ) ) . "»\n"
             . "(" . (string) $q['e'] . ")\n"
             . "⚡ سریع باشید!\n"
             . "⏳ " . self::fa_num( self::T_Q ) . " ثانیه زمان دارید - سریع‌ترین بازیکن بیشترین امتیاز را می‌گیرد.";
        $rows = [ [ GRB_API::inline_button( 'em:leave', '🔴 خروج از بازی' ) ] ];
        foreach ( self::roster( $room_id ) as $p ) self::send_keys( (string) $p['chat_id'], $txt, $rows );
    }

    private static function pvp_answer( int $room_id, string $chat_id, string $text ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        $side  = self::side_index_of( $room_id, $chat_id );
        if ( $side < 0 ) return;

        $solved = (array) ( $state['solved'] ?? [] );
        // اگر همین بازیکن قبلاً جوابِ درست داده، منتظرِ حریف یا سؤالِ بعد بماند
        if ( in_array( $side, $solved, true ) ) {
            self::send_to( $chat_id, "✅ تو جوابِ این سؤال را زده‌ای؛ منتظرِ حریف یا سؤالِ بعد باش." );
            return;
        }

        $qs = (array) $state['qs'];
        $qi = (int) $state['qi'];
        if ( $qi >= count( $qs ) ) return;
        $q = $qs[ $qi ];

        if ( ! self::match_answer( $text, (array) ( $q['a'] ?? [] ) ) ) {
            self::send_to( $chat_id, "❌ نه! دوباره امتحان کن…" );
            return;
        }

        // درست — امتیاز بر اساسِ سرعتِ پاسخ (هر چه سریع‌تر، بیشتر)
        $elapsed = max( 0, time() - (int) ( $state['q_start'] ?? time() ) );
        $pts     = self::speed_points( $elapsed );

        $state['scores'][ $side ]  = (int) $state['scores'][ $side ] + $pts;
        $state['correct'][ $side ] = (int) ( $state['correct'][ $side ] ?? 0 ) + 1;
        $solved[]        = $side;
        $state['solved'] = $solved;

        $sides = self::sides( $room_id );

        // اگر همهٔ بازیکنان جواب داده‌اند → پایانِ این سؤال و رفتن به بعدی
        if ( count( $solved ) >= count( self::roster( $room_id ) ) ) {
            $state['qi'] = $qi + 1;
            self::save_state( $room_id, $state );
            self::clear_deadline( $room_id );
            self::clear_kp_all( $room_id );
            self::broadcast( $room_id,
                "✅ «" . $sides[ $side ]['name'] . "» هم درست گفت (+" . self::fa_num( $pts ) . " امتیاز)\n"
              . "🔑 جوابِ درست: «" . self::primary( $q ) . "»\n"
              . "📊 " . $sides[0]['name'] . " " . self::fa_num( (int) $state['scores'][0] ) . " — " . self::fa_num( (int) $state['scores'][1] ) . " " . $sides[1]['name']
            );
            self::pvp_send_q( $room_id );
            return;
        }

        // هنوز حریف فرصت دارد — امتیازِ این نفر ثبت شد، تایمر ادامه دارد (جواب لو نمی‌رود)
        self::save_state( $room_id, $state );
        self::broadcast( $room_id,
            "✅ «" . $sides[ $side ]['name'] . "» درست گفت (+" . self::fa_num( $pts ) . " امتیاز)\n"
          . "⏳ حریف تا پایانِ زمان فرصت دارد جواب بدهد…\n"
          . "📊 " . $sides[0]['name'] . " " . self::fa_num( (int) $state['scores'][0] ) . " — " . self::fa_num( (int) $state['scores'][1] ) . " " . $sides[1]['name']
        );
    }

    /** امتیاز بر اساسِ سرعتِ پاسخ: بیشینه ۱۰ (آنی)، کمینه ۲ (لحظهٔ آخر) */
    private static function speed_points( int $elapsed ): int {
        $t = (int) self::T_Q;
        if ( $t <= 0 ) return 10;
        $elapsed   = max( 0, min( $elapsed, $t ) );
        $remaining = $t - $elapsed;
        $pts       = (int) round( 10 * $remaining / $t );
        return max( 2, $pts );
    }

    private static function pvp_timeout( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room || $room['status'] !== 'play' ) return;
        $state = self::get_state( $room );
        $qs = (array) $state['qs'];
        $qi = (int) $state['qi'];
        if ( $qi >= count( $qs ) ) { self::pvp_end( $room_id ); return; }
        $q = $qs[ $qi ];
        $solved = (array) ( $state['solved'] ?? [] );
        $state['qi'] = $qi + 1;
        self::save_state( $room_id, $state );
        self::clear_kp_all( $room_id );
        $note = ( count( $solved ) > 0 )
            ? "⏱ زمانِ این سؤال تمام شد."
            : "⏱ زمان تمام شد! کسی جواب نداد.";
        self::broadcast( $room_id, $note . "\n🔑 جوابِ درست: «" . self::primary( $q ) . "»" );
        self::pvp_send_q( $room_id );
    }

    private static function pvp_end( int $room_id ): void {
        $room = self::get_room( $room_id );
        if ( ! $room ) return;
        $state = self::get_state( $room );
        $sides = self::sides( $room_id );
        self::clear_kp_all( $room_id );
        $sc = (array) ( $state['scores'] ?? [ 0, 0 ] );
        $s0 = (int) ( $sc[0] ?? 0 );
        $s1 = (int) ( $sc[1] ?? 0 );
        $winner_idx  = ( $s0 > $s1 ) ? 0 : ( ( $s1 > $s0 ) ? 1 : -1 );
        $winner_name = ( $winner_idx >= 0 ) ? $sides[ $winner_idx ]['name'] : '—';

        // جدولِ امتیازات (نزولی)
        $board = [
            [ 'name' => $sides[0]['name'], 'score' => $s0 ],
            [ 'name' => $sides[1]['name'], 'score' => $s1 ],
        ];
        usort( $board, function( $a, $b ) { return $b['score'] <=> $a['score']; } );
        $medals = [ '🥇', '🥈' ];
        $score_block = "📊 «جدولِ امتیازات»:\n\n";
        foreach ( $board as $i => $b ) {
            $score_block .= ( $medals[ $i ] ?? '🏅' ) . " " . $b['name'] . " — " . self::fa_num( (int) $b['score'] ) . "\n";
        }

        $duration = self::fa_duration( self::elapsed_secs( (string) ( $room['created_at'] ?? '' ) ) );

        $cor = (array) ( $state['correct'] ?? [ 0, 0 ] );
        $c0  = (int) ( $cor[0] ?? 0 );
        $c1  = (int) ( $cor[1] ?? 0 );

        // بدنهٔ مشترکِ نتیجه
        $body = $score_block
              . "\n🎯 «آمارِ بازی»:\n"
              . "• تعدادِ مراحل: " . self::fa_num( self::PVP_Q ) . "\n"
              . "• " . $sides[0]['name'] . ": " . self::fa_num( $c0 ) . " پاسخِ صحیح\n"
              . "• " . $sides[1]['name'] . ": " . self::fa_num( $c1 ) . " پاسخِ صحیح\n"
              . "━━━━━━━━━━━━━━\n"
              . "👑 «بهترین بازیکن»:\n«" . $winner_name . "»\n"
              . "\n⏱ «مدتِ زمانِ بازی»:\n" . $duration;

        $rows = [ [ GRB_API::inline_button( 'em:online', '🔁 بازیِ جدید' ) ], [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ] ];
        foreach ( self::roster( $room_id ) as $p ) {
            $cid   = (string) $p['chat_id'];
            $myidx = self::side_index_of( $room_id, $cid );
            if ( $winner_idx === -1 ) {
                $head = "🏁 «پایانِ بازیِ حدس ایموجی»\n\n(🤝 بازی مساوی شد! آفرین به هر دو)\n━━━━━━━━━━━━━━\n";
            } elseif ( $myidx === $winner_idx ) {
                $head = "🏆 «پایانِ بازیِ حدس ایموجی»\n\n(🎉 تبریک! تو برندهٔ این بازی شدی)\n━━━━━━━━━━━━━━\n";
            } else {
                $head = "💀 «پایانِ بازیِ حدس ایموجی»\n\n(😔 این بار برنده نشدی؛ دفعهٔ بعد قوی‌تر برگرد)\n━━━━━━━━━━━━━━\n";
            }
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
        if ( (string) $room['host'] !== (string) $chat_id ) { GRB_API::send_message_custom( $chat_id, "فقط میزبان می‌تواند لغو کند." ); return; }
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
                [ GRB_API::inline_button( 'em:leaveyes', '✅ بله، خروج' ), GRB_API::inline_button( 'em:leaveno', '↩️ نه، ادامه' ) ],
            ] )
        );
    }

    /** پرسشِ تأیید پیش از خروج از بازیِ تک‌نفره */
    private static function confirm_quit( string $chat_id ): void {
        GRB_API::send_message_custom( $chat_id,
            "«🔴 خروج از بازی»\n━━━━━━━━━━━━━━\n"
          . "آیا مطمئنی می‌خواهی بازی را ترک کنی؟",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'em:quityes', '✅ بله، خروج' ), GRB_API::inline_button( 'em:quitno', '↩️ نه، ادامه' ) ],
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
                $rem = self::roster( $room_id );
                if ( empty( $rem ) ) { self::destroy_room( $room_id, false ); return; }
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

        // وسطِ بازی → حریف برنده، بازی تمام
        self::clear_kp_all( $room_id );
        GRB_Database::set_state( $chat_id, 'idle' );
        foreach ( self::roster( $room_id ) as $p ) {
            GRB_API::forget_text_buttons( (string) $p['chat_id'] );
            if ( (string) $p['chat_id'] === (string) $chat_id ) continue;
            self::send_to( (string) $p['chat_id'], "🚪 «" . $myname . "» از بازی خارج شد؛ تو برنده شدی! 🏆",
                GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'em:online', '🔁 بازیِ جدید' ) ], [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ] ] ) );
            GRB_Database::set_state( (string) $p['chat_id'], 'idle' );
        }
        if ( ! $silent ) GRB_Games::open_hub( $chat_id );
        self::update_room( $room_id, [ 'status' => 'ended' ] );
    }

    private static function destroy_room( int $room_id, bool $reset_states = false ): void {
        global $wpdb;
        if ( $reset_states ) foreach ( self::roster( $room_id ) as $p ) GRB_Database::set_state( (string) $p['chat_id'], 'idle' );
        $wpdb->delete( self::players_tbl(), [ 'room_id' => $room_id ] );
        $wpdb->delete( self::rooms_tbl(), [ 'id' => $room_id ] );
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

    /* ───────────────────────── سؤالات / منطق مشترک ───────────────────────── */

    private static function diff_label( string $d ): string {
        if ( $d === 'easy' )   return '🟢 آسان';
        if ( $d === 'medium' ) return '🟡 متوسط';
        if ( $d === 'hard' )   return '🔴 سخت';
        return $d;
    }

    /** بانکِ سؤالات؛ هر سؤال [ 'e' => ایموجی، 'a' => [پاسخ‌های پذیرفته] ] (اولی پاسخِ اصلی) */
    private static function bank( string $diff ): array {
        $easy = [
            [ 'e' => '🍎📱', 'a' => [ 'اپل', 'apple' ] ],
            [ 'e' => '🕷️🧑', 'a' => [ 'مرد عنکبوتی', 'اسپایدرمن', 'spiderman', 'spider-man' ] ],
            [ 'e' => '🦇🧑', 'a' => [ 'بتمن', 'batman' ] ],
            [ 'e' => '🦁👑', 'a' => [ 'شیرشاه', 'شیر شاه', 'lion king' ] ],
            [ 'e' => '⛄', 'a' => [ 'آدم برفی', 'ادم برفی', 'snowman' ] ],
            [ 'e' => '⭐🐟', 'a' => [ 'ستاره دریایی', 'starfish' ] ],
            [ 'e' => '🌻', 'a' => [ 'آفتابگردان', 'آفتاب گردان', 'sunflower' ] ],
            [ 'e' => '🚓🚨', 'a' => [ 'پلیس', 'police' ] ],
            [ 'e' => '🎂🎉', 'a' => [ 'تولد', 'جشن تولد', 'birthday' ] ],
            [ 'e' => '🌍', 'a' => [ 'کره زمین', 'زمین', 'earth' ] ],
            [ 'e' => '🚒🔥', 'a' => [ 'آتش نشانی', 'آتش‌نشانی', 'اتش نشانی', 'fire truck' ] ],
            [ 'e' => '⚽', 'a' => [ 'فوتبال', 'football', 'soccer' ] ],
            [ 'e' => '🌧️☂️', 'a' => [ 'باران', 'rain' ] ],
            [ 'e' => '🐝🍯', 'a' => [ 'عسل', 'honey', 'زنبور عسل' ] ],
            [ 'e' => '🎄🎁', 'a' => [ 'کریسمس', 'christmas' ] ],
        ];
        $medium = [
            [ 'e' => '🚗⚡', 'a' => [ 'ماشین برقی', 'خودرو برقی', 'تسلا', 'tesla' ] ],
            [ 'e' => '🌊🏄', 'a' => [ 'موج سواری', 'موج‌سواری', 'surfing', 'surf' ] ],
            [ 'e' => '🧛🩸', 'a' => [ 'خون آشام', 'خون‌آشام', 'دراکولا', 'vampire', 'dracula' ] ],
            [ 'e' => '🍕🇮🇹', 'a' => [ 'پیتزا', 'pizza' ] ],
            [ 'e' => '🐍🪜', 'a' => [ 'مار و پله', 'مارپله', 'snakes and ladders' ] ],
            [ 'e' => '🧙‍♂️💍', 'a' => [ 'ارباب حلقه ها', 'ارباب حلقه‌ها', 'lord of the rings' ] ],
            [ 'e' => '🦖🏞️', 'a' => [ 'پارک ژوراسیک', 'jurassic park' ] ],
            [ 'e' => '❄️👸', 'a' => [ 'فروزن', 'frozen', 'السا', 'elsa' ] ],
            [ 'e' => '🏴‍☠️⚓', 'a' => [ 'دزد دریایی', 'دزدان دریایی', 'pirate' ] ],
            [ 'e' => '🌋', 'a' => [ 'آتشفشان', 'volcano' ] ],
            [ 'e' => '🎩🐰', 'a' => [ 'شعبده', 'شعبده باز', 'جادوگر', 'magician' ] ],
            [ 'e' => '🪐🚀', 'a' => [ 'فضا', 'space' ] ],
            [ 'e' => '🦷🧚', 'a' => [ 'پری دندان', 'tooth fairy' ] ],
            [ 'e' => '🎸🤘', 'a' => [ 'راک', 'موسیقی راک', 'rock' ] ],
            [ 'e' => '🕰️⏳', 'a' => [ 'زمان', 'time' ] ],
        ];
        $hard = [
            [ 'e' => '🧠⚡', 'a' => [ 'طوفان فکری', 'بارش فکری', 'brainstorm' ] ],
            [ 'e' => '🦋🌀', 'a' => [ 'اثر پروانه ای', 'اثر پروانه‌ای', 'butterfly effect' ] ],
            [ 'e' => '🧬🔬', 'a' => [ 'ژنتیک', 'دی ان ای', 'dna', 'genetics' ] ],
            [ 'e' => '🌡️🌍', 'a' => [ 'گرمایش زمین', 'گرمایش جهانی', 'global warming' ] ],
            [ 'e' => '⚖️📜', 'a' => [ 'عدالت', 'قانون', 'justice', 'law' ] ],
            [ 'e' => '🧊🚢', 'a' => [ 'تایتانیک', 'titanic' ] ],
            [ 'e' => '♟️👑', 'a' => [ 'شطرنج', 'کیش و مات', 'chess' ] ],
            [ 'e' => '🔭✨', 'a' => [ 'نجوم', 'ستاره شناسی', 'astronomy' ] ],
            [ 'e' => '🦠🌍', 'a' => [ 'پاندمی', 'همه گیری', 'همه‌گیری', 'pandemic' ] ],
            [ 'e' => '💡🧠', 'a' => [ 'ایده', 'نبوغ', 'idea' ] ],
            [ 'e' => '🌪️🏠', 'a' => [ 'گردباد', 'طوفان', 'tornado' ] ],
            [ 'e' => '🧩🧠', 'a' => [ 'معما', 'پازل', 'puzzle' ] ],
            [ 'e' => '🌌🚀', 'a' => [ 'کهکشان', 'galaxy' ] ],
            [ 'e' => '🤖🧠', 'a' => [ 'هوش مصنوعی', 'ai', 'artificial intelligence' ] ],
            [ 'e' => '🕊️🌍', 'a' => [ 'صلح', 'صلح جهانی', 'peace' ] ],
        ];
        if ( $diff === 'easy' )   return $easy;
        if ( $diff === 'medium' ) return $medium;
        if ( $diff === 'hard' )   return $hard;
        return array_merge( $easy, $medium, $hard ); // mix
    }

    /** نمونه‌گیریِ تصادفیِ n سؤال از سطحِ موردنظر */
    private static function sample( string $diff, int $n ): array {
        $bank = self::bank( $diff );
        shuffle( $bank );
        return array_slice( $bank, 0, min( $n, count( $bank ) ) );
    }

    private static function primary( array $q ): string {
        $a = (array) ( $q['a'] ?? [] );
        return $a ? (string) $a[0] : '';
    }

    private static function match_answer( string $given, array $answers ): bool {
        $g = self::nrm( $given );
        if ( $g === '' ) return false;
        foreach ( $answers as $a ) {
            if ( self::nrm( (string) $a ) === $g ) return true;
        }
        return false;
    }

    private static function nrm( string $s ): string {
        $s = trim( $s );
        $s = preg_replace( '/^(the|a|an)\s+/i', '', $s );
        $s = preg_replace( '/\s+/u', '', $s );
        $s = str_replace( [ 'ي','ك','‌','آ','أ','إ','ٱ','ة','ۀ' ], [ 'ی','ک','','ا','ا','ا','ا','ه','ه' ], (string) $s );
        $s = preg_replace( '/[ًٌٍَُِّْ]/u', '', (string) $s );
        return mb_strtolower( (string) $s, 'UTF-8' );
    }

    private static function stars_for( int $correct, int $total ): int {
        if ( $total <= 0 ) return 0;
        $r = $correct / $total;
        if ( $r >= 0.9 ) return 3;
        if ( $r >= 0.6 ) return 2;
        if ( $r >= 0.3 ) return 1;
        return 0;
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

    /* ═══════════════════════ حالتِ گروهی (حدس ایموجیِ مسابقه‌ای) ═══════════════════════
     * با «حدس ایموجی» در گروه شروع می‌شود؛ ربات معما می‌گذارد و هرکه زودتر درست بگوید
     * امتیاز می‌گیرد. بعد از چند معما، نفرِ با بیشترین امتیاز برنده است. کاملاً متنی. */

    const EG_ROUNDS = 7;
    const EG_TURN   = 45;

    private static function egkey( string $chat_id ): string { return 'grb_emg_' . $chat_id; }
    private static function egget( string $chat_id ): array {
        $d = get_transient( self::egkey( $chat_id ) );
        return is_array( $d ) ? $d : [];
    }
    private static function egsave( string $chat_id, array $st ): void {
        set_transient( self::egkey( $chat_id ), $st, 2 * HOUR_IN_SECONDS );
    }
    private static function egclear( string $chat_id ): void { delete_transient( self::egkey( $chat_id ) ); }

    private static function eg_name( string $guid, array $msg, array $upd ): string {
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

    private static function eg_send( string $chat_id, string $text ): array {
        list( $clean, $parts ) = GRB_API::parse_custom_format( $text );
        $body = [ 'chat_id' => $chat_id, 'text' => $clean, 'disable_notification' => false ];
        if ( ! empty( $parts ) ) $body['metadata'] = [ 'meta_data_parts' => $parts ];
        $res = GRB_API::send_raw( 'sendMessage', $body );
        if ( empty( $res['ok'] ) && ! empty( $parts ) ) { unset( $body['metadata'] ); $res = GRB_API::send_raw( 'sendMessage', $body ); }
        return is_array( $res ) ? $res : [];
    }

    /** هندلرِ گروه — از شاخهٔ g0 در GRB_Bot صدا زده می‌شود */
    public static function handle_group( string $chat_id, string $sender_id, string $text, string $button_id, array $msg, array $upd ): bool {
        if ( ! self::is_enabled() ) return false;
        if ( substr( $chat_id, 0, 2 ) !== 'g0' ) return false;

        self::eg_check_timeout( $chat_id );

        $t = trim( $text );
        if ( $t === '' ) return false;

        if ( in_array( $t, [ 'حدس ایموجی', 'حدس‌ایموجی', 'بازی ایموجی', 'ایموجی گروهی' ], true ) ) {
            $st = self::egget( $chat_id );
            if ( ! empty( $st ) ) { self::eg_send( $chat_id, "🎮 یک بازیِ حدس ایموجی همین حالا در جریان است!" ); return true; }
            self::eg_start( $chat_id );
            return true;
        }

        $st = self::egget( $chat_id );
        if ( empty( $st ) || ( $st['phase'] ?? '' ) !== 'play' ) return false;

        if ( in_array( $t, [ 'پایان', 'پایان بازی', 'لغو', 'بسه' ], true ) ) { self::eg_finish( $chat_id, true ); return true; }

        // هر پیامِ دیگری یک حدس است
        return self::eg_guess( $chat_id, $sender_id, self::eg_name( $sender_id, $msg, $upd ), $t );
    }

    private static function eg_start( string $chat_id ): void {
        $bank = self::bank( 'mix' );
        shuffle( $bank );
        $qs = array_slice( $bank, 0, self::EG_ROUNDS );
        if ( count( $qs ) < 1 ) { self::eg_send( $chat_id, "بانکِ معما خالی است." ); return; }

        $st = [
            'phase'    => 'play',
            'qs'       => array_values( $qs ),
            'qi'       => 0,
            'scores'   => [],   // guid => pts
            'names'    => [],   // guid => name
            'answered' => false,
            'deadline' => 0,
        ];
        self::egsave( $chat_id, $st );

        self::eg_send( $chat_id,
            "🎮 «حدس ایموجیِ گروهی»\n━━━━━━━━━━━━━━\n"
          . "من چند معمای ایموجی می‌گذارم؛ هرکه زودتر جوابِ درست را «تایپ» کند امتیاز می‌گیرد!\n"
          . "📦 تعدادِ معماها: " . self::fa_num( count( $qs ) ) . "  |  ⏱ هر معما " . self::fa_num( self::EG_TURN ) . " ثانیه\n"
          . "🛑 برای توقف «پایان» را بفرستید."
        );
        self::eg_post( $chat_id );
    }

    private static function eg_post( string $chat_id ): void {
        $st = self::egget( $chat_id );
        if ( empty( $st ) || ( $st['phase'] ?? '' ) !== 'play' ) return;
        $qs = (array) $st['qs'];
        $qi = (int) $st['qi'];
        if ( $qi >= count( $qs ) ) { self::eg_finish( $chat_id, false ); return; }

        $st['answered'] = false;
        $st['deadline'] = time() + self::EG_TURN;
        self::egsave( $chat_id, $st );
        if ( function_exists( 'wp_schedule_single_event' ) ) {
            wp_schedule_single_event( time() + self::EG_TURN + 1, 'grb_emg_tick', [ $chat_id, (int) $st['deadline'] ] );
        }

        $q = $qs[ $qi ];
        self::eg_send( $chat_id,
            "🧩 معمای «" . self::fa_num( $qi + 1 ) . "/" . self::fa_num( count( $qs ) ) . "»\n\n"
          . (string) ( $q['e'] ?? '' ) . "\n\n"
          . "❓ این چیست؟ جوابت را تایپ کن!"
        );
    }

    private static function eg_guess( string $chat_id, string $guid, string $name, string $text ): bool {
        $st = self::egget( $chat_id );
        if ( empty( $st ) || ( $st['phase'] ?? '' ) !== 'play' ) return false;
        if ( ! empty( $st['answered'] ) ) return false;
        $qs = (array) $st['qs'];
        $qi = (int) $st['qi'];
        if ( $qi >= count( $qs ) ) return false;
        $q = $qs[ $qi ];

        if ( ! self::match_answer( $text, (array) ( $q['a'] ?? [] ) ) ) {
            return false; // حدسِ غلط → سکوت (تا گروه شلوغ نشود)
        }

        // درست — اولین نفر امتیاز می‌گیرد
        $st['answered'] = true;
        $scores = (array) $st['scores'];
        $names  = (array) $st['names'];
        $scores[ $guid ] = (int) ( $scores[ $guid ] ?? 0 ) + 1;
        $names[ $guid ]  = $name;
        $st['scores'] = $scores;
        $st['names']  = $names;
        $st['qi']     = $qi + 1;
        $st['deadline'] = 0;
        self::egsave( $chat_id, $st );

        self::eg_send( $chat_id,
            "✅ «" . $name . "» درست گفت: «" . self::primary( $q ) . "» (+۱)\n"
          . "🏅 امتیازِ " . $name . ": " . self::fa_num( (int) $scores[ $guid ] )
        );
        self::eg_post( $chat_id );
        return true;
    }

    public static function eg_tick( string $chat_id, int $deadline = 0 ): void {
        self::eg_check_timeout( $chat_id, $deadline );
    }
    private static function eg_check_timeout( string $chat_id, int $deadline = 0 ): void {
        $st = self::egget( $chat_id );
        if ( empty( $st ) || ( $st['phase'] ?? '' ) !== 'play' ) return;
        if ( ! empty( $st['answered'] ) ) return;
        $dl = (int) ( $st['deadline'] ?? 0 );
        if ( $dl <= 0 || $dl > time() ) return;
        if ( $deadline > 0 && $deadline !== $dl ) return;

        $qs = (array) $st['qs'];
        $qi = (int) $st['qi'];
        $q  = $qs[ $qi ] ?? null;
        $st['answered'] = true;
        $st['qi']       = $qi + 1;
        $st['deadline'] = 0;
        self::egsave( $chat_id, $st );

        if ( $q ) self::eg_send( $chat_id, "⌛ وقت تمام شد! کسی نتوانست. جواب: «" . self::primary( $q ) . "»" );
        self::eg_post( $chat_id );
    }

    private static function eg_finish( string $chat_id, bool $aborted ): void {
        $st = self::egget( $chat_id );
        self::egclear( $chat_id );
        if ( empty( $st ) ) return;
        $scores = (array) ( $st['scores'] ?? [] );
        $names  = (array) ( $st['names'] ?? [] );

        if ( empty( $scores ) ) {
            self::eg_send( $chat_id, $aborted ? "🛑 بازیِ حدس ایموجی متوقف شد." : "🏁 بازی تمام شد؛ کسی امتیازی نگرفت!" );
            return;
        }
        arsort( $scores );
        $medals = [ '🥇', '🥈', '🥉' ];
        $lines = ''; $i = 0; $winner = '';
        foreach ( $scores as $guid => $pts ) {
            $nm = (string) ( $names[ $guid ] ?? 'بازیکن' );
            if ( $i === 0 ) $winner = $nm;
            $lines .= ( $medals[ $i ] ?? '🏅' ) . " " . $nm . " — " . self::fa_num( (int) $pts ) . " امتیاز\n";
            $i++;
        }
        self::eg_send( $chat_id,
            "🏁 «پایانِ حدس ایموجی»\n━━━━━━━━━━━━━━\n"
          . $lines . "\n"
          . "🏆 برنده: «" . $winner . "» تبریک! 🎉"
        );
    }

}
