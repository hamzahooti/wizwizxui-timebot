<?php
/**
 * GRB_Games — بازی‌های داخل ربات
 *
 * بازی فعلی: «اسم فامیل»
 *   • آفلاین: بازی با خود ربات (ربات از بانک کلمات بازی می‌کند و عمداً همیشه
 *     همه‌ی خانه‌ها را پر نمی‌کند تا گاهی کاربر برنده شود)
 *   • آنلاین: بازی با دوست (کد دعوت) یا حریف تصادفی (صف انتظار)
 *
 * مکانیک دور:
 *   • یک حرف تصادفی انتخاب می‌شود.
 *   • ربات دسته‌به‌دسته می‌پرسد (اسم، فامیل، حیوان، شهر/کشور، اشیا، خوراکی).
 *   • هر دسته با کلمه‌ای که با همان حرف شروع شود پر می‌شود (یا «رد کردن»).
 *   • آنلاین: اولین نفری که همه را پر کرد و «تمام کردم» زد، دور را می‌بندد.
 *
 * امتیازدهی هر خانه:
 *   • درست و یکتا: ۱۵   • درست ولی تکراری: ۵   • غلط/خالی: ۰
 *   • جریمه: نفری که «تمام کردم» می‌زند، اگر کلمه‌ای با حرفِ دور شروع نشود → −۲
 *
 * نکته‌ی فنی: ربات webhook/polling است و تایمر دقیق پس‌زمینه ندارد؛ پس دور
 * «استپ‌محور» است (همان مکانیک واقعی اسم فامیل).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Games {

    const OPT_ENABLED  = 'grb_games_enabled';
    const OPT_DB_READY = 'grb_games_db_ready';

    /** تعداد دور پیش‌فرض هر بازی */
    private static function total_rounds(): int {
        return (int) get_option( 'grb_games_rounds', 5 );
    }

    /** ترتیب و برچسب دسته‌ها */
    private static function categories(): array {
        return [
            'name'   => 'اسم',
            'family' => 'فامیل',
            'animal' => 'حیوان',
            'place'  => 'شهر یا کشور',
            'object' => 'اشیا',
            'food'   => 'خوراکی',
        ];
    }

    /** حروفی که برای انتخابِ تصادفی استفاده می‌شوند (پوششِ خوبِ بانک) */
    private static function playable_letters(): array {
        return [ 'ا','ب','پ','ت','ج','چ','ح','خ','د','ر','ز','س','ش','ع','ف','ق','ک','گ','ل','م','ن','ه' ];
    }

    /* ───────────────────────── نصب و فعال‌بودن ───────────────────────── */

    public static function is_enabled(): bool {
        return get_option( self::OPT_ENABLED, '1' ) !== '0';
    }

    public static function init(): void {
        if ( get_option( self::OPT_DB_READY ) !== GRB_VERSION ) {
            self::install_tables();
            update_option( self::OPT_DB_READY, GRB_VERSION );
        }
        // پاک‌سازی دوره‌ایِ اتاق‌های رهاشده
        add_action( 'grb_games_cleanup', [ __CLASS__, 'cron_cleanup' ] );
        if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'grb_games_cleanup' ) ) {
            wp_schedule_event( time() + 900, 'hourly', 'grb_games_cleanup' );
        }
    }

    private static function tbl(): string {
        global $wpdb;
        return $wpdb->prefix . 'grb_game_rooms';
    }

    private static function install_tables(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta( "CREATE TABLE IF NOT EXISTS " . self::tbl() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(20) NOT NULL DEFAULT '',
            mode VARCHAR(10) NOT NULL DEFAULT 'p2p',
            status VARCHAR(12) NOT NULL DEFAULT 'waiting',
            host VARCHAR(80) NOT NULL DEFAULT '',
            guest VARCHAR(80) NOT NULL DEFAULT '',
            letter VARCHAR(8) NOT NULL DEFAULT '',
            round_no TINYINT UNSIGNED NOT NULL DEFAULT 0,
            total_rounds TINYINT UNSIGNED NOT NULL DEFAULT 5,
            closed_by VARCHAR(80) NOT NULL DEFAULT '',
            created_at DATETIME DEFAULT NULL,
            updated_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY code (code),
            KEY status_mode (status, mode),
            KEY host (host),
            KEY guest (guest)
        ) {$charset};" );
    }

    /* ───────────────────────── وضعیتِ بازیکن (در user_meta) ───────────── */

    /** خواندنِ وضعیتِ بازیِ یک کاربر (JSON در grb_user_meta با کلید grb_game) */
    private static function get_game( string $chat_id ): ?array {
        $raw = class_exists( 'GRB_Database' ) ? GRB_Database::get_user_meta( $chat_id, 'grb_game' ) : null;
        if ( ! $raw ) return null;
        $d = json_decode( (string) $raw, true );
        return is_array( $d ) ? $d : null;
    }

    private static function set_game( string $chat_id, array $data ): void {
        global $wpdb;
        $json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE );
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}grb_user_meta (chat_id, meta_key, meta_value)
             VALUES (%s, 'grb_game', %s)
             ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
            $chat_id, $json
        ) );
    }

    private static function clear_game( string $chat_id ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}grb_user_meta WHERE chat_id=%s AND meta_key='grb_game'",
            $chat_id
        ) );
        GRB_Database::set_state( $chat_id, 'idle' );
    }

    /* ───────────────────────── نامِ بازیکن ───────────────────────── */

    /** نامِ بازیکن؛ اگر ثبت نشده باشد از پروفایلِ چت دوستانه می‌خواند */
    private static function get_name( string $chat_id ): string {
        $n = class_exists( 'GRB_Database' ) ? (string) GRB_Database::get_user_meta( $chat_id, 'grb_game_name' ) : '';
        $n = trim( $n );
        if ( $n !== '' ) return $n;
        // fallback: نامِ پروفایلِ چت دوستانه (anon_profile)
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

    /** اگر نام داریم اکشن را اجرا کن، وگرنه اول اسم را بپرس و بعد ادامه بده */
    private static function require_name_then( string $chat_id, string $action ): void {
        $name = self::get_name( $chat_id );
        if ( $name !== '' ) { self::run_action( $chat_id, $action ); return; }
        GRB_Database::set_state( $chat_id, 'game_ask_name', [ 'act' => $action ] );
        GRB_API::send_message_custom( $chat_id,
            "👋 قبل از شروعِ بازی، اسمت را بگو:\n(همین اسم در بازی‌ها به حریف نشان داده می‌شود)",
            GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'game:saf', '🔙 بازگشت' ) ] ] )
        );
    }

    /** اجرای اکشنِ معوق پس از گرفتنِ اسم */
    private static function run_action( string $chat_id, string $action ): void {
        if ( $action === 'solo' )     { self::start_solo( $chat_id ); return; }
        if ( $action === 'room_new' ) { self::create_room( $chat_id ); return; }
        if ( $action === 'rand' )     { self::start_random( $chat_id ); return; }
        if ( strpos( $action, 'code:' ) === 0 ) { self::do_join_by_code( $chat_id, substr( $action, 5 ) ); return; }
    }

    /* ───────────────────────── روتر اصلی ───────────────────────── */

    private static function menu_labels(): array {
        return [
            '🎮 بازی‌ها'             => 'menu',
            'بازی‌ها'                => 'menu',
            'بازی ها'                => 'menu',
            '🔤 اسم فامیل'           => 'saf',
            'اسم فامیل'              => 'saf',
            '🤖 با ربات'             => 'solo',
            '🤖 اسم فامیل با ربات'   => 'solo',
            '👥 با دوستان'           => 'friend',
            '👥 اسم فامیل با دوستان' => 'friend',
            '🎲 حریف تصادفی'         => 'rand',
            '🎲 اسم فامیل با حریف تصادفی' => 'rand',
        ];
    }

    public static function maybe_handle( string $chat_id, string $text, string $button_id, array $msg, array $upd, $user, string $display_name ): bool {
        if ( ! self::is_enabled() ) return false;

        $mid = isset( $upd['inline_message'] )
            ? (string) ( $upd['inline_message']['message_id'] ?? $msg['message_id'] ?? '' )
            : '';

        // ۱) ورود به منو + دکمه‌های شیشه‌ایِ بازی
        if ( $button_id === 'm:games' ) { self::show_menu( $chat_id ); return true; }
        if ( strpos( $button_id, 'game:' ) === 0 ) {
            self::handle_button( $chat_id, substr( $button_id, 5 ), $display_name, $mid );
            return true;
        }

        $state = is_object( $user ) ? (string) ( $user->state ?? 'idle' ) : 'idle';
        $t     = trim( $text );

        // ۲) پرسیدنِ اسم در بارِ اول (state-محور)
        if ( $state === 'game_ask_name' ) {
            if ( $t === '🔙 بازگشت' || $t === 'بازگشت' || strpos( $t, '/start' ) === 0 ) {
                GRB_Database::set_state( $chat_id, 'idle' );
                self::show_saf_menu( $chat_id );
                return true;
            }
            if ( $t !== '' ) {
                $name = trim( mb_substr( $t, 0, 30, 'UTF-8' ) );
                if ( mb_strlen( $name, 'UTF-8' ) < 2 ) {
                    GRB_API::send_message_custom( $chat_id, "اسم خیلی کوتاه است؛ یک اسمِ معتبر بفرست:" );
                    return true;
                }
                self::set_name( $chat_id, $name );
                $act = '';
                if ( is_object( $user ) ) {
                    $sd  = GRB_Database::get_state_data( $user );
                    $act = (string) ( $sd['act'] ?? '' );
                }
                GRB_Database::set_state( $chat_id, 'idle' );
                GRB_API::send_message_custom( $chat_id, "✅ خوش اومدی «" . $name . "»!" );
                if ( $act !== '' ) self::run_action( $chat_id, $act );
                else               self::show_saf_menu( $chat_id );
                return true;
            }
            return true;
        }

        // ۳) ورود با کدِ دعوت (state-محور)
        if ( $state === 'game_code' ) {
            if ( $t === '🔴 انصراف' || $t === 'انصراف' || strpos( $t, '/start' ) === 0 ) {
                self::clear_game( $chat_id );
                self::show_menu( $chat_id );
                return true;
            }
            if ( $t !== '' ) { self::join_by_code( $chat_id, $t, $display_name ); return true; }
        }

        // ۳) داخلِ یک دورِ فعال
        if ( $state === 'game_play' ) {
            $game = self::get_game( $chat_id );
            if ( ! $game ) { GRB_Database::set_state( $chat_id, 'idle' ); return false; }

            // /start → خروج نرم از بازی و اجازه‌ی نمایش منوی اصلی
            if ( $t !== '' && strpos( $t, '/start' ) === 0 ) {
                self::quit_game( $chat_id, true );
                return false;
            }
            // برچسب‌های متنیِ داخل بازی
            if ( $t === '🔴 انصراف بازی' || $t === 'انصراف بازی' || $t === '🔴 انصراف' ) { self::quit_game( $chat_id ); return true; }
            if ( $t === '🔙 دسته‌ی قبلی' || $t === 'دسته قبلی' || $t === 'دسته‌ی قبلی' )    { self::prev_category( $chat_id ); return true; }
            if ( $t === '⏭ بلد نیستم' || $t === 'بلد نیستم' || $t === 'رد کردن' )       { self::skip_category( $chat_id, $display_name ); return true; }
            if ( $t === '✅ تمام کردم' )                                                  { self::player_done( $chat_id, $display_name ); return true; }

            // کلیک روی دکمه‌های سایر بخش‌های ربات داخلِ بازی → بی‌اثر + یادآوری
            if ( $button_id !== '' && strpos( $button_id, 'game:' ) !== 0 ) {
                GRB_API::send_message_custom( $chat_id,
                    "🎮 شما در حالِ بازیِ «اسم فامیل» هستید و منوهای ربات موقتاً غیرفعال‌اند.\nبرای خروج «🔴 انصراف بازی» را بزنید.",
                    self::inplay_keypad()
                );
                return true;
            }
            // دستورهای اسلش داخلِ بازی → یادآوری
            if ( $t !== '' && $t[0] === '/' ) {
                GRB_API::send_message_custom( $chat_id,
                    "🎮 الان وسطِ بازی هستید. برای خروج «🔴 انصراف بازی» را بزنید.",
                    self::inplay_keypad()
                );
                return true;
            }
            // متنِ عادی = جوابِ دسته‌ی فعلی
            if ( $t !== '' ) { self::record_answer( $chat_id, $t, $display_name ); return true; }
            return true; // بقیه‌ی موارد را داخل بازی می‌بلعیم
        }

        // ۴) برچسب‌های متنیِ منو (خارج از بازی)
        //     فقط وقتی واقعاً «متنِ آزاد» است (نه دکمه‌ای که button_id دارد)، تا برچسب‌های
        //     عمومیِ اسم فامیل، کلیکِ دکمه‌های بازی‌های دیگر را اشتباهی نقاپد.
        if ( $button_id === '' && $t !== '' ) {
            $ml = self::menu_labels();
            if ( isset( $ml[ $t ] ) ) { self::handle_button( $chat_id, $ml[ $t ], $display_name ); return true; }
            // تشخیصِ خودکارِ کدِ اتاق (مثل SF7K2P9)
            if ( preg_match( '/^SF[-_]?[A-Z0-9]{4,8}$/i', $t ) ) { self::join_by_code( $chat_id, $t, $display_name ); return true; }
        }

        return false;
    }

    private static function handle_button( string $chat_id, string $action, string $display_name, string $mid = '' ): void {
        switch ( $action ) {
            case 'menu':     self::show_menu( $chat_id ); return;
            case 'saf':      self::show_saf_menu( $chat_id ); return;
            case 'solo':     self::require_name_then( $chat_id, 'solo' ); return;
            case 'friend':   self::show_online_menu( $chat_id ); return;
            case 'room_new': self::require_name_then( $chat_id, 'room_new' ); return;
            case 'code':
                GRB_Database::set_state( $chat_id, 'game_code' );
                GRB_API::send_message_custom( $chat_id,
                    "🔢 کدِ اتاقی که از دوستت گرفتی را بفرست:\n(مثل SF7K2P9)",
                    GRB_API::inline_keypad( [ [ GRB_API::inline_button( 'game:saf', '🔙 بازگشت' ) ] ] )
                );
                return;
            case 'rand':     self::require_name_then( $chat_id, 'rand' ); return;
            case 'cancel':   self::cancel_room( $chat_id, $mid ); return;
            case 'prev':     self::prev_category( $chat_id ); return;
            case 'skip':     self::skip_category( $chat_id, $display_name ); return;
            case 'done':     self::player_done( $chat_id, $display_name ); return;
            case 'quit':     self::confirm_quit( $chat_id ); return;
            case 'quityes':  if ( $mid !== '' ) GRB_API::delete_message( $chat_id, $mid ); self::quit_game( $chat_id ); return;
            case 'quitno':   if ( $mid !== '' ) GRB_API::delete_message( $chat_id, $mid ); GRB_API::send_message_custom( $chat_id, "🎮 باشه، به بازی برگشتیم. ادامه بده!" ); return;
            case 'rand_bot': // در صفِ تصادفی: «تا پیدا شدن حریف با ربات بازی کن»
                self::leave_queue( $chat_id );
                self::require_name_then( $chat_id, 'solo' );
                return;
        }
    }

    /* ───────────────────────── منوها ───────────────────────── */

    /** خروجِ امن از هر بازیِ در جریان (در آنلاین، حریف را مطلع و اتاق را می‌بندد) */
    private static function exit_any_game( string $chat_id ): void {
        if ( self::get_game( $chat_id ) ) self::quit_game( $chat_id, true );
        else                              self::clear_game( $chat_id );
    }

    /** افزودنِ یک ردیفِ کیبورد از یک یا دو دکمه (دکمه‌های غیرفعال = null و حذف می‌شوند) */
    private static function add_row( array &$rows, ?array $btn1, ?array $btn2 = null ): void {
        $row = array_values( array_filter( [ $btn1, $btn2 ] ) );
        if ( ! empty( $row ) ) {
            $rows[] = $row;
        }
    }

    /** نمایشِ عمومیِ هابِ بازی‌ها (برای فراخوانی از سایر بازی‌ها هنگام خروج) */
    public static function open_hub( string $chat_id ): void {
        self::show_menu( $chat_id );
    }

    /** هابِ بازی‌ها — فهرستِ بازی‌ها (فعلاً «اسم فامیل») */
    private static function show_menu( string $chat_id ): void {
        self::exit_any_game( $chat_id );

        $btn_saf   = GRB_API::inline_button( 'game:saf',  '🔤 اسم فامیل' );
        $btn_mafia = ( class_exists( 'GRB_Mafia' )      && GRB_Mafia::is_enabled() )      ? GRB_API::inline_button( 'mafia:menu', '🎭 مافیا' )            : null;
        $btn_spy   = ( class_exists( 'GRB_Spy' )        && GRB_Spy::is_enabled() )        ? GRB_API::inline_button( 'spy:menu',   '🕵️ جاسوس' )           : null;
        $btn_magic = ( class_exists( 'GRB_Magic' )      && GRB_Magic::is_enabled() )      ? GRB_API::inline_button( 'magic:menu', '🎩 شعبده‌ی ذهن‌خوانی' ) : null;
        $btn_quiz  = ( class_exists( 'GRB_Quiz' )       && GRB_Quiz::is_enabled() )       ? GRB_API::inline_button( 'quiz:menu',  '🧠 کویز' )             : null;
        $btn_q20   = ( class_exists( 'GRB_Twenty' )     && GRB_Twenty::is_enabled() )     ? GRB_API::inline_button( 'q20:menu',   '🧠 ۲۰ سوالی' )         : null;
        $btn_em    = ( class_exists( 'GRB_Emoji' )      && GRB_Emoji::is_enabled() )      ? GRB_API::inline_button( 'em:menu',    '🎮 حدس ایموجی' )       : null;
        $btn_wb    = ( class_exists( 'GRB_WordBattle' ) && GRB_WordBattle::is_enabled() ) ? GRB_API::inline_button( 'wb:menu',    '⚔️ نبرد کلمات' )       : null;
        $btn_td    = ( class_exists( 'GRB_TruthDare' )  && GRB_TruthDare::is_enabled() )  ? GRB_API::inline_button( 'tdp:menu',   '🎲 جرات و حقیقت' )      : null;

        $rows = [];
        self::add_row( $rows, $btn_saf );             // اسم فامیل — تمام عرض
        self::add_row( $rows, $btn_mafia, $btn_spy );  // مافیا | جاسوس
        self::add_row( $rows, $btn_magic );            // شعبده‌ی ذهن‌خوانی — تمام عرض
        self::add_row( $rows, $btn_quiz, $btn_q20 );   // کویز | ۲۰ سوالی
        self::add_row( $rows, $btn_em, $btn_wb );      // حدس ایموجی | نبرد کلمات
        self::add_row( $rows, $btn_td );               // جرات و حقیقت — تمام عرض

        $rows[] = [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ];
        GRB_API::send_message_custom(
            $chat_id,
            "«🎮 بازی‌ها»\n━━━━━━━━━━━━━━\n"
          . "یکی از بازی‌ها را انتخاب کن:\n\n"
          . "🔤 «اسم فامیل» — تنها با ربات، یا با دوستان و حریفِ تصادفی\n"
          . "🎭 «مافیا» — بازیِ گروهیِ نقش‌محور با دوستان (۵+ نفر)\n"
          . "🕵️ «جاسوس» — کلمهٔ مخفی، توصیفِ نوبتی و پیدا کردنِ جاسوس (۳+ نفر)\n"
          . "⚔️ «نبرد کلمات» — زنجیرهٔ کلمات با موضوعِ انتخابی (دونفره/با ربات)\n"
          . "🎮 «حدس ایموجی» — حدسِ کلمه از روی ایموجی (آفلاین/آنلاین)\n"
          . "🧠 «کویز» — مسابقه‌ی دونفره‌ی دکمه‌ای در ۴ راند\n"
          . "🧠 «۲۰ سوالی» — کلمهٔ مخفی و حدس با ۲۰ سوالِ بله/خیر (با ربات/دوست/تصادفی)\n"
          . "🎩 «شعبده‌ی ذهن‌خوانی» — بازیِ ذهنیِ تک‌نفره\n"
          . "🎲 «جرات و حقیقت» — سؤال یا چالشِ تصادفی (داخل ربات: تک‌نفره | داخل گروه: جمعی)",
            GRB_API::inline_keypad( $rows )
        );
    }

    /** منوی بازیِ «اسم فامیل» */
    private static function show_saf_menu( string $chat_id ): void {
        self::exit_any_game( $chat_id );
        $rows = [
            [ GRB_API::inline_button( 'game:rand',   '🌐 بازی آنلاین' ) ],
            [ GRB_API::inline_button( 'game:friend', '👥 بازی با دوستان' ), GRB_API::inline_button( 'game:solo', '🤖 بازی با ربات' ) ],
            [ GRB_API::inline_button( 'game:menu',   '🔙 بازگشت' ) ],
        ];
        GRB_API::send_message_custom(
            $chat_id,
            "«🔤 اسم فامیل»\n━━━━━━━━━━━━━━\n"
          . "سرعت و اطلاعاتت رو به چالش بکش!\n"
          . "برای هر دسته یک کلمه با حرف مشخص پیدا کن و بیشترین امتیاز رو بگیر:\n"
          . "اسم • فامیل • حیوان • شهر • کشور • اشیا • غذا\n\n"
          . "🤖 «بازی با ربات» — همین‌الان شروع کن\n"
          . "👥 «بازی با دوستان» — آنلاین با دوستت بازی کن\n"
          . "🎲 «حریف تصادفی» — با یک کاربرِ دیگر وصل شو",
            GRB_API::inline_keypad( $rows )
        );
    }

    private static function show_online_menu( string $chat_id ): void {
        $rows = [
            [ GRB_API::inline_button( 'game:room_new', '➕ ساخت اتاق (گرفتنِ کد)' ) ],
            [ GRB_API::inline_button( 'game:code',     '🔢 ورود با کد' ) ],
            [ GRB_API::inline_button( 'game:saf',      '🔙 بازگشت' ) ],
        ];
        GRB_API::send_message_custom(
            $chat_id,
            "«👥 بازی با دوستان»\n━━━━━━━━━━━━━━\n"
          . "یک اتاق بساز تا یک کد بگیری؛ کد را برای دوستت بفرست تا با زدن «ورود با کد» بازی شروع شود.",
            GRB_API::inline_keypad( $rows )
        );
    }

    /* ───────────────────────── حالتِ آفلاین (با ربات) ───────────────── */

    private static function start_solo( string $chat_id ): void {
        $letter = self::pick_letter();
        $game = [
            'mode'   => 'solo',
            'room'   => 0,
            'role'   => '',
            'rounds' => self::total_rounds(),
            'round'  => 1,
            'letter' => $letter,
            'ci'     => 0,
            'ans'    => [],
            'score'  => 0,
            'bot'    => self::bot_card( $letter ),
            'bscore' => 0,
            'done'   => false,
        ];
        self::set_game( $chat_id, $game );
        GRB_Database::set_state( $chat_id, 'game_play' );

        $nm = self::get_name( $chat_id );
        $greet = ( $nm !== '' ) ? ( "👋« " . $nm . " جان»، شروع کنیم؟" ) : "👋 شروع کنیم؟";
        GRB_API::send_message_custom( $chat_id,
            "«🤖 اسم‌فامیل با ربات»\n━━━━━━━━━━━━━━\n"
          . $greet . "\n\n"
          . "(🔤 حرف انتخابی: " . $letter . ")\n\n"
          . "📝 برای هر دسته یک کلمه با این حرف بنویس.\n"
          . "💡 اگر پاسخی به ذهنت نرسید، «بلد نیستم» را ارسال کن."
        );
        self::prompt_category( $chat_id, $game );
    }

    /* ───────────────────────── حالتِ آنلاین: اتاق با دوست ───────────── */

    private static function create_room( string $chat_id ): void {
        global $wpdb;
        // اگر اتاقِ بازِ قبلی دارد، همان را نشان بده
        self::cleanup_user_waiting( $chat_id );
        $code = self::gen_code();
        $wpdb->insert( self::tbl(), [
            'code'         => $code,
            'mode'         => 'p2p',
            'status'       => 'waiting',
            'host'         => $chat_id,
            'guest'        => '',
            'total_rounds' => self::total_rounds(),
            'created_at'   => current_time( 'mysql' ),
            'updated_at'   => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%s','%s','%d','%s','%s' ] );

        GRB_API::send_message_custom( $chat_id,
            "«✅ اتاق ساخته شد»\n━━━━━━━━━━━━━━\n"
          . "این کد را برای دوستت بفرست تا با زدن کد وارد بازی شود:\n\n"
          . "🔢 کد: [" . $code . "]\n\n"
          . "به‌محضِ ورودِ دوستت، بازی برای هر دو شروع می‌شود.",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'game:cancel', '❌ لغو اتاق' ) ],
                [ GRB_API::inline_button( 'game:saf',    '🔙 بازگشت' ) ],
            ] )
        );
    }

    private static function join_by_code( string $chat_id, string $code, string $display_name ): void {
        $norm = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $code ) );
        if ( $norm === '' ) {
            GRB_API::send_message_custom( $chat_id, "کد نامعتبر است. دوباره امتحان کن." );
            return;
        }
        // اول اسم را بگیر، بعد وارد شو
        self::require_name_then( $chat_id, 'code:' . $norm );
    }

    private static function do_join_by_code( string $chat_id, string $code ): void {
        global $wpdb;
        $code = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $code ) );

        $room = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . self::tbl() . " WHERE code=%s AND status='waiting' LIMIT 1",
            $code
        ) );
        if ( ! $room ) {
            GRB_API::send_message_custom( $chat_id,
                "❌ اتاقی با این کد پیدا نشد (یا قبلاً شروع شده).\nدوباره امتحان کن یا یک اتاقِ جدید بساز.",
                GRB_API::inline_keypad( [
                    [ GRB_API::inline_button( 'game:code',     '🔁 ورود با کد' ) ],
                    [ GRB_API::inline_button( 'game:room_new', '➕ ساخت اتاق' ) ],
                    [ GRB_API::inline_button( 'game:saf',      '🔙 بازگشت' ) ],
                ] )
            );
            return;
        }
        if ( (string) $room->host === $chat_id ) {
            GRB_API::send_message_custom( $chat_id, "🙂 این کد متعلق به خودت است؛ منتظر بمان تا دوستت وارد شود." );
            return;
        }

        // ثبتِ مهمان و شروعِ بازی (به‌صورتِ اتمیک)
        $ok = $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl() . " SET guest=%s, status='playing', updated_at=%s
             WHERE id=%d AND status='waiting'",
            $chat_id, current_time( 'mysql' ), (int) $room->id
        ) );
        if ( ! $ok ) {
            GRB_API::send_message_custom( $chat_id, "❌ این اتاق همین‌الان پر/منقضی شد. یک اتاقِ دیگر امتحان کن." );
            return;
        }
        GRB_Database::set_state( $chat_id, 'idle' );
        self::begin_online_game( (int) $room->id );
    }

    private static function cancel_room( string $chat_id, string $mid = '' ): void {
        if ( $mid !== '' ) GRB_API::delete_message( $chat_id, $mid );
        self::cleanup_user_waiting( $chat_id );
        GRB_API::send_message_custom( $chat_id, "✅ اتاق لغو شد." );
        self::show_menu( $chat_id );
    }

    /* ───────────────────────── حالتِ آنلاین: حریفِ تصادفی ───────────── */

    private static function start_random( string $chat_id ): void {
        global $wpdb;
        self::cleanup_stale();

        // یک حریفِ منتظر پیدا کن (اتاقِ random با مهمانِ خالی و میزبانِ غیرِ خودم)
        $room = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . self::tbl() . "
             WHERE status='waiting' AND mode='random' AND guest='' AND host<>%s
             ORDER BY id ASC LIMIT 1",
            $chat_id
        ) );

        if ( $room ) {
            $ok = $wpdb->query( $wpdb->prepare(
                "UPDATE " . self::tbl() . " SET guest=%s, status='playing', updated_at=%s
                 WHERE id=%d AND status='waiting'",
                $chat_id, current_time( 'mysql' ), (int) $room->id
            ) );
            if ( $ok ) {
                GRB_Database::set_state( $chat_id, 'idle' );
                self::begin_online_game( (int) $room->id );
                return;
            }
        }

        // حریفی نبود → خودم در صف می‌مانم
        self::cleanup_user_waiting( $chat_id );
        $wpdb->insert( self::tbl(), [
            'code'         => self::gen_code(),
            'mode'         => 'random',
            'status'       => 'waiting',
            'host'         => $chat_id,
            'guest'        => '',
            'total_rounds' => self::total_rounds(),
            'created_at'   => current_time( 'mysql' ),
            'updated_at'   => current_time( 'mysql' ),
        ], [ '%s','%s','%s','%s','%s','%d','%s','%s' ] );

        GRB_API::send_message_custom( $chat_id,
            "🎲 «در حالِ پیدا کردنِ حریف…»\n━━━━━━━━━━━━━━\n"
          . "تا وقتی یک بازیکنِ دیگر وارد شود، در صف می‌مانی. می‌توانی تا آن موقع با خودِ ربات بازی کنی.",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'game:rand_bot', '🤖 تا پیدا شدنِ حریف، با ربات بازی کن' ) ],
                [ GRB_API::inline_button( 'game:cancel',   '❌ لغو جستجو' ) ],
            ] )
        );
    }

    private static function leave_queue( string $chat_id ): void {
        self::cleanup_user_waiting( $chat_id );
    }

    /* ───────────────────────── شروعِ بازیِ آنلاین ───────────────────── */

    private static function begin_online_game( int $room_id ): void {
        global $wpdb;
        $room = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::tbl() . " WHERE id=%d", $room_id ) );
        if ( ! $room ) return;

        $letter = self::pick_letter();
        $wpdb->update( self::tbl(),
            [ 'letter' => $letter, 'round_no' => 1, 'closed_by' => '', 'updated_at' => current_time( 'mysql' ) ],
            [ 'id' => $room_id ], [ '%s','%d','%s','%s' ], [ '%d' ]
        );

        foreach ( [ 'host' => $room->host, 'guest' => $room->guest ] as $role => $cid ) {
            if ( ! $cid ) continue;
            $opp_cid  = ( $role === 'host' ) ? $room->guest : $room->host;
            $opp_name = self::get_name( (string) $opp_cid );
            if ( $opp_name === '' ) $opp_name = 'حریف';

            self::set_game( $cid, [
                'mode'   => 'online',
                'room'   => $room_id,
                'role'   => $role,
                'rounds' => (int) $room->total_rounds,
                'round'  => 1,
                'letter' => $letter,
                'ci'     => 0,
                'ans'    => [],
                'score'  => 0,
                'done'   => false,
            ] );
            GRB_Database::set_state( $cid, 'game_play' );

            GRB_API::send_message_custom( $cid,
                "🎮 «بازی شروع شد!»\n━━━━━━━━━━━━━━\n"
              . "حریفت: «" . $opp_name . "»\n"
              . "دور «" . self::fa_num( 1 ) . "» از «" . self::fa_num( (int) $room->total_rounds ) . "»\n"
              . "حرفِ این دور: «" . $letter . "»\n\n"
              . "(هر کس زودتر همه را پر کند و «تمام کردم» بزند، دور را می‌بندد.)"
            );
            $g = self::get_game( $cid );
            self::prompt_category( $cid, $g );
        }
    }

    /* ───────────────────────── جریانِ دسته‌به‌دسته ──────────────────── */

    /** پرسیدنِ دسته‌ی فعلیِ یک بازیکن */
    private static function prompt_category( string $chat_id, array $game ): void {
        $cats = self::categories();
        $keys = array_keys( $cats );
        $ci   = (int) $game['ci'];

        if ( $ci >= count( $keys ) ) { // همه‌ی دسته‌ها تمام شد
            self::after_all_categories( $chat_id, $game );
            return;
        }
        $key   = $keys[ $ci ];
        $label = $cats[ $key ];
        $num   = self::fa_num( $ci + 1 );
        $tot   = self::fa_num( count( $keys ) );

        $prev_ans = isset( $game['ans'][ $key ] ) ? trim( (string) $game['ans'][ $key ] ) : '';
        $extra    = ( $prev_ans !== '' ) ? "\n(جوابِ فعلی‌ات: «" . $prev_ans . "» — می‌تونی عوضش کنی)" : '';

        $top = [ GRB_API::inline_button( 'game:skip', '⏭ بلد نیستم' ) ];
        if ( $ci > 0 ) array_unshift( $top, GRB_API::inline_button( 'game:prev', '🔙 دسته‌ی قبلی' ) );

        GRB_API::send_message_custom( $chat_id,
            "«📚 " . $label . "»| " . $num . " از " . $tot . "\n\n"
          . "(🔤 یک «" . $label . "» با حرف «" . $game['letter'] . "» بنویس.)\n\n"
          . "⏱ فرصت پاسخگویی آغاز شد." . $extra,
            GRB_API::inline_keypad( [
                $top,
                [ GRB_API::inline_button( 'game:quit', '🔴 انصراف بازی' ) ],
            ] )
        );
    }

    /** برگشت به دسته‌ی قبلی برای ویرایشِ جواب */
    private static function prev_category( string $chat_id ): void {
        $game = self::get_game( $chat_id );
        if ( ! $game ) { GRB_Database::set_state( $chat_id, 'idle' ); return; }
        $cats = count( self::categories() );
        $ci   = (int) $game['ci'];
        if ( $ci > $cats ) $ci = $cats;
        if ( $ci <= 0 ) {
            GRB_API::send_message_custom( $chat_id, "این اولین دسته است؛ دسته‌ی قبلی‌ای وجود ندارد." );
            self::prompt_category( $chat_id, $game );
            return;
        }
        $game['ci']   = $ci - 1;
        $game['done'] = false;
        self::set_game( $chat_id, $game );
        self::prompt_category( $chat_id, $game );
    }

    /** ثبتِ جوابِ متنیِ دسته‌ی فعلی */
    private static function record_answer( string $chat_id, string $answer, string $display_name ): void {
        $game = self::get_game( $chat_id );
        if ( ! $game ) { GRB_Database::set_state( $chat_id, 'idle' ); return; }

        $cats = self::categories();
        $keys = array_keys( $cats );
        $ci   = (int) $game['ci'];
        if ( $ci >= count( $keys ) ) { self::after_all_categories( $chat_id, $game ); return; }

        $answer = trim( mb_substr( trim( $answer ), 0, 40, 'UTF-8' ) );
        $key    = $keys[ $ci ];

        // هشدارِ مهربان اگر با حرف شروع نشده — ولی ثبت می‌شود (در امتیازدهی ۰ می‌گیرد)
        $valid  = self::valid_answer( $answer, $game['letter'] );
        $game['ans'][ $key ] = $answer;
        $game['ci'] = $ci + 1;
        self::set_game( $chat_id, $game );

        if ( ! $valid ) {
            GRB_API::send_message_custom( $chat_id,
                "⚠️ «" . $answer . "» با حرفِ «" . $game['letter'] . "» شروع نمی‌شود؛ ثبت شد ولی در امتیاز ۰ حساب می‌شود."
            );
        }
        self::prompt_category( $chat_id, $game );
    }

    /** ردِ دسته‌ی فعلی (خالی) */
    private static function skip_category( string $chat_id, string $display_name ): void {
        $game = self::get_game( $chat_id );
        if ( ! $game ) { GRB_Database::set_state( $chat_id, 'idle' ); return; }
        $cats = self::categories();
        $keys = array_keys( $cats );
        $ci   = (int) $game['ci'];
        if ( $ci >= count( $keys ) ) { self::after_all_categories( $chat_id, $game ); return; }
        $game['ans'][ $keys[ $ci ] ] = '';
        $game['ci'] = $ci + 1;
        self::set_game( $chat_id, $game );
        self::prompt_category( $chat_id, $game );
    }

    /** بعد از پرشدنِ همه‌ی دسته‌ها */
    private static function after_all_categories( string $chat_id, array $game ): void {
        if ( $game['mode'] === 'solo' ) {
            self::end_round_solo( $chat_id, $game );
            return;
        }
        // آنلاین: دکمه‌ی «تمام کردم» را نشان بده
        $game['done'] = true;
        self::set_game( $chat_id, $game );
        GRB_API::send_message_custom( $chat_id,
            "✅ همه‌ی دسته‌ها را پر کردی!\nبرای بستنِ دور و دیدنِ نتیجه «تمام کردم» را بزن:",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'game:done', '✅ تمام کردم' ) ],
                [ GRB_API::inline_button( 'game:prev', '🔙 دسته‌ی قبلی' ), GRB_API::inline_button( 'game:quit', '🔴 انصراف بازی' ) ],
            ] )
        );
    }

    /* ───────────────────────── پایانِ دور: آفلاین ──────────────────── */

    private static function end_round_solo( string $chat_id, array $game ): void {
        $cats   = self::categories();
        $letter = $game['letter'];
        $u_ans  = $game['ans'];
        $b_ans  = $game['bot'];

        $u_round = 0; $b_round = 0;
        $lines_u = []; $lines_b = [];

        foreach ( $cats as $key => $label ) {
            $ua = isset( $u_ans[ $key ] ) ? trim( (string) $u_ans[ $key ] ) : '';
            $ba = isset( $b_ans[ $key ] ) ? trim( (string) $b_ans[ $key ] ) : '';

            $u_valid = self::valid_answer( $ua, $letter );
            $b_valid = self::valid_answer( $ba, $letter );
            $dup     = ( $u_valid && $b_valid && self::norm_word( $ua ) === self::norm_word( $ba ) );

            $up = $u_valid ? ( $dup ? 5 : 10 ) : 0;
            $bp = $b_valid ? ( $dup ? 5 : 10 ) : 0;
            $u_round += $up; $b_round += $bp;

            $lines_u[] = "• " . $label . ": " . self::cell( $ua, $up, $u_valid, $dup );
            $lines_b[] = "• " . $label . ": " . self::cell( $ba, $bp, $b_valid, $dup );
        }

        $game['score']  = (int) $game['score']  + $u_round;
        $game['bscore'] = (int) $game['bscore'] + $b_round;

        $uname = self::get_name( $chat_id );
        if ( $uname === '' ) $uname = 'تو';

        $txt  = "🎯 «نتیجه‌ی دور " . self::fa_num( (int) $game['round'] ) . " — حرفِ " . $letter . "»\n";
        $txt .= "━━━━━━━━━━━━━━\n";
        $txt .= "👤 «" . $uname . "»:\n" . implode( "\n", $lines_u ) . "\n";
        $txt .= "امتیازِ این دور: «" . self::fa_num( $u_round ) . "»\n\n";
        $txt .= "🤖 «ربات»:\n" . implode( "\n", $lines_b ) . "\n";
        $txt .= "امتیازِ این دور: «" . self::fa_num( $b_round ) . "»\n";
        $txt .= "━━━━━━━━━━━━━━\n";
        $txt .= "📊 مجموع: «" . $uname . "» «" . self::fa_num( (int) $game['score'] ) . "» — ربات «" . self::fa_num( (int) $game['bscore'] ) . "»";

        GRB_API::send_message_custom( $chat_id, $txt );

        // دورِ بعد یا پایانِ بازی
        if ( (int) $game['round'] >= (int) $game['rounds'] ) {
            self::finish_solo( $chat_id, $game );
            return;
        }
        // آماده‌سازیِ دورِ بعد
        $next = (int) $game['round'] + 1;
        $newL = self::pick_letter();
        $game['round']  = $next;
        $game['letter'] = $newL;
        $game['ci']     = 0;
        $game['ans']    = [];
        $game['bot']    = self::bot_card( $newL );
        $game['done']   = false;
        self::set_game( $chat_id, $game );

        GRB_API::send_message_custom( $chat_id,
            "▶️ «دور " . self::fa_num( $next ) . " از " . self::fa_num( (int) $game['rounds'] ) . "»\n"
          . "حرفِ جدید: «" . $newL . "»"
        );
        self::prompt_category( $chat_id, $game );
    }

    private static function finish_solo( string $chat_id, array $game ): void {
        $u = (int) $game['score']; $b = (int) $game['bscore'];
        if ( $u > $b )      $head = "🏆 «پایانِ بازیِ اسم فامیل»\n\n(🎉 تبریک! تو برنده شدی)\n━━━━━━━━━━━━━━\n";
        elseif ( $u < $b )  $head = "💀 «پایانِ بازیِ اسم فامیل»\n\n(😔 ربات برد؛ دفعهٔ بعد جبران می‌کنی)\n━━━━━━━━━━━━━━\n";
        else                $head = "🏁 «پایانِ بازیِ اسم فامیل»\n\n(🤝 بازی مساوی شد! آفرین)\n━━━━━━━━━━━━━━\n";

        // جدولِ امتیازات (نزولی)
        $board = [
            [ 'name' => 'تو', 'score' => $u ],
            [ 'name' => '🤖 ربات', 'score' => $b ],
        ];
        usort( $board, function( $a, $bb ) { return $bb['score'] <=> $a['score']; } );
        $medals = [ '🥇', '🥈' ];
        $score_block = "📊 «جدولِ امتیازات»:\n\n";
        foreach ( $board as $i => $row ) {
            $score_block .= ( $medals[ $i ] ?? '🏅' ) . " " . $row['name'] . " — " . self::fa_num( (int) $row['score'] ) . "\n";
        }

        GRB_API::send_message_custom( $chat_id,
            $head . $score_block
          . "━━━━━━━━━━━━━━\n"
          . "🎮 «تعدادِ دورها»: " . self::fa_num( (int) $game['rounds'] ),
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'game:solo', '🔁 بازیِ دوباره' ) ],
                [ GRB_API::inline_button( 'game:menu', '🎮 بازی‌ها' ) ],
                [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ],
            ] )
        );
        self::clear_game( $chat_id );
    }

    /* ───────────────────────── پایانِ دور: آنلاین ──────────────────── */

    private static function player_done( string $chat_id, string $display_name ): void {
        global $wpdb;
        $game = self::get_game( $chat_id );
        if ( ! $game || $game['mode'] !== 'online' ) return;

        // باید همه‌ی دسته‌ها پر شده باشد
        if ( (int) $game['ci'] < count( self::categories() ) ) {
            GRB_API::send_message_custom( $chat_id, "هنوز همه‌ی دسته‌ها را پر نکرده‌ای." );
            return;
        }
        $room_id = (int) $game['room'];

        // بستنِ اتمیکِ دور (فقط اولین نفر موفق می‌شود)
        $ok = $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl() . " SET status='scoring', closed_by=%s, updated_at=%s
             WHERE id=%d AND status='playing'",
            $chat_id, current_time( 'mysql' ), $room_id
        ) );
        if ( ! $ok ) {
            // یک نفرِ دیگر زودتر بست؛ منتظر بمان
            GRB_API::send_message_custom( $chat_id, "⏳ حریف زودتر «تمام کردم» را زد؛ نتیجه به‌زودی می‌آید…" );
            return;
        }
        self::score_online_round( $room_id, $chat_id );
    }

    /** امتیازدهیِ یک دورِ آنلاین (توسطِ نفری که دور را بست اجرا می‌شود) */
    private static function score_online_round( int $room_id, string $closer ): void {
        global $wpdb;
        $room = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::tbl() . " WHERE id=%d", $room_id ) );
        if ( ! $room ) return;

        $host = (string) $room->host; $guest = (string) $room->guest;
        $gh = self::get_game( $host );  $gg = self::get_game( $guest );
        if ( ! $gh || ! $gg ) return;

        $cats   = self::categories();
        $letter = (string) $room->letter;

        $h_round = 0; $g_round = 0;
        $lines_h = []; $lines_g = [];
        $h_invalid = 0; $g_invalid = 0;

        foreach ( $cats as $key => $label ) {
            $ha = isset( $gh['ans'][ $key ] ) ? trim( (string) $gh['ans'][ $key ] ) : '';
            $ga = isset( $gg['ans'][ $key ] ) ? trim( (string) $gg['ans'][ $key ] ) : '';

            $h_valid = self::valid_answer( $ha, $letter );
            $g_valid = self::valid_answer( $ga, $letter );
            // کلمه‌ی نوشته‌شده ولی نادرست (برای جریمه‌ی استپ‌زن)
            if ( $ha !== '' && ! $h_valid ) $h_invalid++;
            if ( $ga !== '' && ! $g_valid ) $g_invalid++;

            $dup = ( $h_valid && $g_valid && self::norm_word( $ha ) === self::norm_word( $ga ) );
            $hp  = $h_valid ? ( $dup ? 5 : 10 ) : 0;
            $gp  = $g_valid ? ( $dup ? 5 : 10 ) : 0;
            $h_round += $hp; $g_round += $gp;

            $lines_h[] = "• " . $label . ": " . self::cell( $ha, $hp, $h_valid, $dup );
            $lines_g[] = "• " . $label . ": " . self::cell( $ga, $gp, $g_valid, $dup );
        }

        // جریمه: نفری که دور را بست، به‌ازای هر کلمه‌ی نادرست «-۳»
        $penalty_note_h = ''; $penalty_note_g = '';
        if ( $closer === $host && $h_invalid > 0 ) {
            $pen = 3 * $h_invalid; $h_round -= $pen;
            $penalty_note_h = "\n⚠️ جریمه‌ی «استپ با کلمه‌ی نادرست»: «-" . self::fa_num( $pen ) . "» (" . self::fa_num( $h_invalid ) . " کلمه)";
        }
        if ( $closer === $guest && $g_invalid > 0 ) {
            $pen = 3 * $g_invalid; $g_round -= $pen;
            $penalty_note_g = "\n⚠️ جریمه‌ی «استپ با کلمه‌ی نادرست»: «-" . self::fa_num( $pen ) . "» (" . self::fa_num( $g_invalid ) . " کلمه)";
        }

        $gh['score'] = (int) $gh['score'] + $h_round;
        $gg['score'] = (int) $gg['score'] + $g_round;
        self::set_game( $host, $gh );
        self::set_game( $guest, $gg );

        $h_name = self::get_name( $host );  if ( $h_name === '' ) $h_name = 'بازیکن ۱';
        $g_name = self::get_name( $guest ); if ( $g_name === '' ) $g_name = 'بازیکن ۲';

        // ساخت و ارسالِ نتیجه برای هر بازیکن (از دیدِ خودش)
        self::send_online_result( $host,  $letter, (int) $room->round_no, $lines_h, $lines_g, $h_round, $g_round, (int) $gh['score'], (int) $gg['score'], $penalty_note_h, ( $closer === $host ),  $h_name, $g_name );
        self::send_online_result( $guest, $letter, (int) $room->round_no, $lines_g, $lines_h, $g_round, $h_round, (int) $gg['score'], (int) $gh['score'], $penalty_note_g, ( $closer === $guest ), $g_name, $h_name );

        // دورِ بعد یا پایان
        if ( (int) $room->round_no >= (int) $room->total_rounds ) {
            self::finish_online( $room_id, (int) $gh['score'], (int) $gg['score'] );
            return;
        }
        // آماده‌سازیِ دورِ بعد
        $next = (int) $room->round_no + 1;
        $newL = self::pick_letter();
        $wpdb->update( self::tbl(),
            [ 'status' => 'playing', 'round_no' => $next, 'letter' => $newL, 'closed_by' => '', 'updated_at' => current_time( 'mysql' ) ],
            [ 'id' => $room_id ], [ '%s','%d','%s','%s','%s' ], [ '%d' ]
        );
        foreach ( [ 'host' => $host, 'guest' => $guest ] as $role => $cid ) {
            $g = self::get_game( $cid );
            if ( ! $g ) continue;
            $g['round']  = $next;
            $g['letter'] = $newL;
            $g['ci']     = 0;
            $g['ans']    = [];
            $g['done']   = false;
            self::set_game( $cid, $g );
            GRB_Database::set_state( $cid, 'game_play' );
            GRB_API::send_message_custom( $cid,
                "▶️ «دور " . self::fa_num( $next ) . " از " . self::fa_num( (int) $room->total_rounds ) . "»\n"
              . "حرفِ جدید: «" . $newL . "»"
            );
            self::prompt_category( $cid, $g );
        }
    }

    private static function send_online_result( string $chat_id, string $letter, int $round, array $my_lines, array $opp_lines, int $my_round, int $opp_round, int $my_total, int $opp_total, string $penalty_note, bool $i_closed, string $my_name = 'تو', string $opp_name = 'حریف' ): void {
        $txt  = "🎯 «نتیجه‌ی دور " . self::fa_num( $round ) . " — حرفِ " . $letter . "»\n";
        $txt .= "━━━━━━━━━━━━━━\n";
        if ( $i_closed ) $txt .= "(تو این دور را بستی ✋)\n";
        $txt .= "👤 «" . $my_name . "»:\n" . implode( "\n", $my_lines ) . "\n";
        $txt .= "امتیازِ این دور: «" . self::fa_num( $my_round ) . "»" . $penalty_note . "\n\n";
        $txt .= "🆚 «" . $opp_name . "»:\n" . implode( "\n", $opp_lines ) . "\n";
        $txt .= "امتیازِ این دور: «" . self::fa_num( $opp_round ) . "»\n";
        $txt .= "━━━━━━━━━━━━━━\n";
        $txt .= "📊 مجموع: «" . $my_name . "» «" . self::fa_num( $my_total ) . "» — «" . $opp_name . "» «" . self::fa_num( $opp_total ) . "»";
        GRB_API::send_message_custom( $chat_id, $txt );
    }

    private static function finish_online( int $room_id, int $host_score, int $guest_score ): void {
        global $wpdb;
        $room = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::tbl() . " WHERE id=%d", $room_id ) );
        if ( ! $room ) return;
        $host = (string) $room->host; $guest = (string) $room->guest;

        $h_name = self::get_name( $host );  if ( $h_name === '' ) $h_name = 'بازیکن ۱';
        $g_name = self::get_name( $guest ); if ( $g_name === '' ) $g_name = 'بازیکن ۲';

        $wpdb->update( self::tbl(), [ 'status' => 'finished', 'updated_at' => current_time( 'mysql' ) ], [ 'id' => $room_id ], [ '%s','%s' ], [ '%d' ] );

        $duration = self::fa_duration( self::elapsed_secs( (string) ( $room->created_at ?? '' ) ) );
        $rounds   = (int) ( $room->total_rounds ?? 0 );

        // برای هر طرف از دیدِ خودش
        self::send_final_online( $host,  $host_score,  $guest_score, $h_name, $g_name, $duration, $rounds );
        self::send_final_online( $guest, $guest_score, $host_score,  $g_name, $h_name, $duration, $rounds );

        self::clear_game( $host );
        self::clear_game( $guest );
    }

    private static function send_final_online( string $chat_id, int $me, int $opp, string $my_name = 'تو', string $opp_name = 'حریف', string $duration = '', int $rounds = 0 ): void {
        if ( $me > $opp )      $head = "🏆 «پایانِ بازیِ اسم فامیل»\n\n(🎉 تبریک! تو برنده شدی)\n━━━━━━━━━━━━━━\n";
        elseif ( $me < $opp )  $head = "💀 «پایانِ بازیِ اسم فامیل»\n\n(😔 این بار باختی؛ دفعهٔ بعد جبران می‌کنی)\n━━━━━━━━━━━━━━\n";
        else                   $head = "🏁 «پایانِ بازیِ اسم فامیل»\n\n(🤝 بازی مساوی شد! آفرین)\n━━━━━━━━━━━━━━\n";

        // جدولِ امتیازات (نزولی)
        $board = [
            [ 'name' => $my_name,  'score' => $me ],
            [ 'name' => $opp_name, 'score' => $opp ],
        ];
        usort( $board, function( $a, $b ) { return $b['score'] <=> $a['score']; } );
        $medals = [ '🥇', '🥈' ];
        $score_block = "📊 «جدولِ امتیازات»:\n\n";
        foreach ( $board as $i => $row ) {
            $score_block .= ( $medals[ $i ] ?? '🏅' ) . " " . $row['name'] . " — " . self::fa_num( (int) $row['score'] ) . "\n";
        }

        $txt = $head . $score_block;
        if ( $rounds > 0 || $duration !== '' ) {
            $txt .= "━━━━━━━━━━━━━━\n";
            if ( $rounds > 0 )      $txt .= "🎮 «تعدادِ دورها»: " . self::fa_num( $rounds ) . "\n";
            if ( $duration !== '' ) $txt .= "⏱ «مدتِ زمانِ بازی»: " . $duration . "\n";
        }

        GRB_API::send_message_custom( $chat_id, $txt,
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'game:rand',   '🎲 حریفِ تصادفیِ جدید' ) ],
                [ GRB_API::inline_button( 'game:friend', '👥 بازی با دوستان' ) ],
                [ GRB_API::inline_button( 'game:saf',    '🔤 اسم فامیل' ) ],
            ] )
        );
    }

    /* ───────────────────────── انصراف ───────────────────────── */

    /** پرسشِ تأیید پیش از خروج از بازی */
    private static function confirm_quit( string $chat_id ): void {
        GRB_API::send_message_custom( $chat_id,
            "«🔴 خروج از بازی»\n━━━━━━━━━━━━━━\n"
          . "آیا مطمئنی می‌خواهی بازی را ترک کنی؟",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'game:quityes', '✅ بله، خروج' ), GRB_API::inline_button( 'game:quitno', '↩️ نه، ادامه' ) ],
            ] )
        );
    }

    private static function quit_game( string $chat_id, bool $silent = false ): void {
        global $wpdb;
        $game = self::get_game( $chat_id );

        // اگر بازیِ آنلاین بود، حریف را مطلع کن و اتاق را ببند
        if ( $game && $game['mode'] === 'online' ) {
            $room_id = (int) ( $game['room'] ?? 0 );
            $room = $room_id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::tbl() . " WHERE id=%d", $room_id ) ) : null;
            if ( $room && (string) $room->status !== 'finished' ) {
                $other = ( (string) $room->host === $chat_id ) ? (string) $room->guest : (string) $room->host;
                $wpdb->update( self::tbl(), [ 'status' => 'finished', 'updated_at' => current_time( 'mysql' ) ], [ 'id' => $room_id ], [ '%s','%s' ], [ '%d' ] );
                if ( $other && $other !== $chat_id ) {
                    self::clear_game( $other );
                    GRB_API::send_message_custom( $other,
                        "🚪 حریف بازی را ترک کرد. بازی تمام شد.",
                        GRB_API::inline_keypad( [
                            [ GRB_API::inline_button( 'game:rand', '🎲 حریفِ تصادفیِ جدید' ) ],
                            [ GRB_API::inline_button( 'game:menu', '🎮 بازی‌ها' ) ],
                        ] )
                    );
                }
            }
        }

        self::clear_game( $chat_id );
        if ( ! $silent ) {
            self::show_menu( $chat_id );
        }
    }

    /* ───────────────────────── کیبوردِ داخلِ بازی ──────────────────── */

    private static function inplay_keypad(): array {
        return GRB_API::inline_keypad( [
            [ GRB_API::inline_button( 'game:quit', '🔴 انصراف بازی' ) ],
        ] );
    }

    /* ───────────────────────── بانکِ کلمات / ربات ──────────────────── */

    /** انتخابِ حرفِ تصادفی از حروفِ قابلِ‌بازی */
    private static function pick_letter(): string {
        $letters = self::playable_letters();
        return $letters[ array_rand( $letters ) ];
    }

    /**
     * کارتِ ربات برای یک حرف: برای هر دسته با احتمالِ ~۷۰٪ یک کلمه از بانک
     * انتخاب می‌شود (تا گاهی خانه‌ها خالی بمانند و کاربر بتواند ببرد).
     */
    private static function bot_card( string $letter ): array {
        $bank = self::bank();
        $card = [];
        foreach ( array_keys( self::categories() ) as $key ) {
            $words = $bank[ $key ][ $letter ] ?? [];
            if ( empty( $words ) ) { $card[ $key ] = ''; continue; }
            // ۳۰٪ مواقع خالی می‌گذارد
            if ( mt_rand( 1, 100 ) <= 30 ) { $card[ $key ] = ''; continue; }
            $card[ $key ] = $words[ array_rand( $words ) ];
        }
        return $card;
    }

    /** بانکِ کلماتِ فارسی: [دسته][حرف] => [کلمات] */
    private static function bank(): array {
        static $bank = null;
        if ( $bank !== null ) return $bank;
        $bank = [
            'name' => [
                'ا'=>['آرش','امیر','اکبر','احمد','آرمان','الهام','آناهیتا','اشکان'],
                'ب'=>['بهرام','بابک','بهنام','بنیامین','بهاره','بیتا'],
                'پ'=>['پرویز','پیمان','پارسا','پدرام','پریسا','پگاه'],
                'ت'=>['تهمینه','ترانه','تینا','توحید','تقی'],
                'ج'=>['جمشید','جواد','جلال','جابر'],
                'چ'=>['چنگیز','چیستا'],
                'ح'=>['حسن','حسین','حمید','حامد','حنا'],
                'خ'=>['خسرو','خشایار','خدیجه'],
                'د'=>['داوود','دانیال','داریوش','دلارام','دینا'],
                'ر'=>['رضا','رامین','روح‌الله','رعنا','رویا'],
                'ز'=>['زهرا','زینب','زال','زیبا'],
                'س'=>['سعید','سینا','سهراب','سارا','سمیرا'],
                'ش'=>['شهرام','شایان','شیوا','شراره','شیما'],
                'ع'=>['علی','عباس','عماد','عسل'],
                'ف'=>['فرهاد','فرید','فاطمه','فریبا','فرزانه'],
                'ق'=>['قاسم','قباد','قدسی'],
                'ک'=>['کاوه','کامران','کیان','کیمیا','کتایون'],
                'گ'=>['گلناز','گلشن','گیتا'],
                'ل'=>['لیلا','لادن','لقمان','لاله'],
                'م'=>['محمد','مهدی','مریم','مینا','مونا'],
                'ن'=>['ناصر','نیما','نازنین','نگار','نسرین'],
                'ه'=>['هومن','هادی','هانیه','هستی'],
            ],
            'family' => [
                'ا'=>['احمدی','اکبری','اسدی','امینی','ابراهیمی'],
                'ب'=>['بهرامی','بابایی','براتی','بیگی'],
                'پ'=>['پاکدل','پورمحمد','پناهی','پهلوان'],
                'ت'=>['توکلی','تقوی','تهرانی','ترکی'],
                'ج'=>['جعفری','جلالی','جمالی','جوادی'],
                'چ'=>['چراغی','چاوشی','چوبینه'],
                'ح'=>['حسینی','حیدری','حقیقی','حبیبی'],
                'خ'=>['خانی','خسروی','خلیلی'],
                'د'=>['داوودی','درویش','دلیری','دهقان'],
                'ر'=>['رضایی','رحیمی','رستمی','رمضانی'],
                'ز'=>['زارعی','زمانی','زاهدی','زنگنه'],
                'س'=>['سلطانی','سعیدی','سهرابی','سلیمانی'],
                'ش'=>['شریفی','شاهی','شکوهی','شجاعی'],
                'ع'=>['عباسی','علوی','عظیمی','عزیزی'],
                'ف'=>['فلاحی','فرجی','فتحی','فروغی'],
                'ق'=>['قاسمی','قربانی','قنبری','قادری'],
                'ک'=>['کریمی','کاظمی','کیانی','کرمی'],
                'گ'=>['گلستانی','گودرزی','گرامی'],
                'ل'=>['لطفی','لاجوردی','لشکری'],
                'م'=>['محمدی','موسوی','مرادی','ملکی'],
                'ن'=>['نوری','نجفی','نادری','نیکنام'],
                'ه'=>['هاشمی','همتی','هدایتی'],
            ],
            'animal' => [
                'ا'=>['اسب','الاغ','اردک','آهو','افعی'],
                'ب'=>['ببر','بز','بلبل','بوقلمون','بوزینه'],
                'پ'=>['پلنگ','پروانه','پنگوئن','پشه','پرستو'],
                'ت'=>['تمساح','تشی'],
                'ج'=>['جوجه','جغد','جیرجیرک','جوجه‌تیغی'],
                'چ'=>['چیتا','چلچله','چکاوک'],
                'ح'=>['حلزون','حواصیل'],
                'خ'=>['خرس','خرگوش','خروس','خوک','خفاش'],
                'د'=>['دلفین','دایناسور','دارکوب'],
                'ر'=>['روباه','راسو','رتیل'],
                'ز'=>['زرافه','زنبور','زالو','زاغ'],
                'س'=>['سگ','سنجاب','سوسک','سار','سمندر'],
                'ش'=>['شیر','شتر','شغال','شاهین'],
                'ع'=>['عقاب','عنکبوت','عقرب'],
                'ف'=>['فیل','فاخته','فنچ','فک'],
                'ق'=>['قو','قورباغه','قناری','قرقاول'],
                'ک'=>['کبوتر','کفتار','کرگدن','کبک'],
                'گ'=>['گاو','گرگ','گوزن','گنجشک','گربه'],
                'ل'=>['لاک‌پشت','لک‌لک'],
                'م'=>['موش','مار','میمون','مرغ','مورچه','ماهی'],
                'ن'=>['نهنگ'],
                'ه'=>['هدهد','همستر'],
            ],
            'place' => [
                'ا'=>['اصفهان','اهواز','ایران','آلمان','اردبیل','ارومیه','امارات','اتریش'],
                'ب'=>['بوشهر','بابل','بجنورد','بیرجند','برزیل','بلژیک','بحرین'],
                'پ'=>['پاریس','پاکستان','پرتغال','پاوه'],
                'ت'=>['تهران','تبریز','تایلند','ترکیه','تونس'],
                'ج'=>['جیرفت','جهرم','جاسک','جامائیکا'],
                'چ'=>['چین','چالوس','چابهار','چاد'],
                'ح'=>['حلب'],
                'خ'=>['خرم‌آباد','خوی','خاش','خمین'],
                'د'=>['دزفول','دامغان','دبی','دانمارک','دورود'],
                'ر'=>['رشت','رفسنجان','روسیه','رامسر'],
                'ز'=>['زنجان','زاهدان','زابل','زامبیا','زیمبابوه'],
                'س'=>['سنندج','ساری','سوئد','سوئیس','سمنان','سبزوار'],
                'ش'=>['شیراز','شهرکرد','شوش','شاهرود','شیلی'],
                'ع'=>['عسلویه','عمان','عراق','عربستان'],
                'ف'=>['فردوس','فومن','فرانسه','فنلاند','فسا'],
                'ق'=>['قم','قزوین','قشم','قطر','قبرس','قوچان'],
                'ک'=>['کرمان','کرج','کاشان','کانادا','کره','کیش'],
                'گ'=>['گرگان','گناباد','گرجستان','گناوه'],
                'ل'=>['لندن','لرستان','لاهیجان','لیبی','لبنان','لهستان'],
                'م'=>['مشهد','مراغه','مالزی','مصر','مراکش','ماکو'],
                'ن'=>['نیشابور','نطنز','نروژ','نپال','نجف','نکا'],
                'ه'=>['همدان','هند','هلند','هرات'],
            ],
            'object' => [
                'ا'=>['آینه','اتو','انبر','استکان','اجاق'],
                'ب'=>['بطری','بشقاب','بیل','بالش','بخاری'],
                'پ'=>['پارچ','پنکه','پتو','پله','پریز'],
                'ت'=>['تابه','تخت','تشک','تلویزیون','تابلو'],
                'ج'=>['جارو','جعبه','جامدادی','جوراب'],
                'چ'=>['چاقو','چتر','چراغ','چکش','چنگال','چمدان'],
                'ح'=>['حوله','حلقه'],
                'خ'=>['خط‌کش','خمیر','خنجر'],
                'د'=>['دستکش','دوربین','دفتر','دستمال','دیگ'],
                'ر'=>['رادیو','ریسمان','رنده'],
                'ز'=>['زنبیل','زین','زیرسیگاری'],
                'س'=>['سطل','سینی','ساعت','سماور','سوزن'],
                'ش'=>['شانه','شمع','شیشه','شلوار','شمشیر'],
                'ع'=>['عصا','عینک'],
                'ف'=>['فنجان','فرش','فلاسک','فندک','فرغون'],
                'ق'=>['قاشق','قابلمه','قیچی','قفل','قلم','قمقمه'],
                'ک'=>['کلید','کاسه','کفش','کمد','کتاب','کارد'],
                'گ'=>['گلدان','گیره','گاری','گونی'],
                'ل'=>['لیوان','لامپ','لگن','لباس'],
                'م'=>['میز','مداد','مبل','ملاقه','مسواک','موبایل'],
                'ن'=>['نردبان','نمکدان','نخ','نعلبکی'],
                'ه'=>['هاون','هندزفری'],
            ],
            'food' => [
                'ا'=>['آش','املت','آبگوشت','انار'],
                'ب'=>['برنج','باقالی','بادمجان','بستنی','بادام'],
                'پ'=>['پیتزا','پنیر','پرتقال','پسته','پلو'],
                'ت'=>['ترشی','توت','تمشک'],
                'ج'=>['جوجه‌کباب','جو','جگر'],
                'چ'=>['چای','چغندر','چیپس'],
                'ح'=>['حلوا','حلیم','حمص'],
                'خ'=>['خرما','خیار','خربزه','خورش'],
                'د'=>['دوغ','دلمه','دمنوش'],
                'ر'=>['رشته','ریحان','روغن'],
                'ز'=>['زرشک','زعفران','زیتون','زردآلو'],
                'س'=>['سیب','سمبوسه','سوپ','سالاد','سیر'],
                'ش'=>['شکلات','شربت','شلغم','شیرینی'],
                'ع'=>['عسل','عدس','عناب'],
                'ف'=>['فلافل','فالوده','فندق','فسنجان'],
                'ق'=>['قورمه‌سبزی','قارچ','قهوه','قیمه'],
                'ک'=>['کباب','کاهو','کره','کلوچه','کیوی'],
                'گ'=>['گردو','گلابی','گوجه','گوشت','گیلاس'],
                'ل'=>['لوبیا','لیمو','لواشک','لبو'],
                'م'=>['ماست','ماکارونی','موز','مربا','میگو'],
                'ن'=>['نان','نخود','نارگیل','نعناع'],
                'ه'=>['هویج','هلو','هندوانه'],
            ],
        ];
        return $bank;
    }

    /* ───────────────────────── اعتبارسنجی و نرمال‌سازی ─────────────── */

    private static function norm_char( string $c ): string {
        $map = [ 'آ'=>'ا','أ'=>'ا','إ'=>'ا','ٱ'=>'ا','ي'=>'ی','ك'=>'ک','ۀ'=>'ه','ة'=>'ه','ؤ'=>'و' ];
        return $map[ $c ] ?? $c;
    }

    /** اولین حرفِ معناداریِ یک رشته (با حذفِ علائم و نیم‌فاصله) */
    private static function first_letter( string $s ): string {
        $s = trim( $s );
        $s = preg_replace( '/^[\x{200c}\x{200d}\x{200e}\x{200f}\x{202a}-\x{202e}\s«»\(\)\[\]\.\،\-_]+/u', '', $s );
        if ( $s === '' ) return '';
        return self::norm_char( mb_substr( $s, 0, 1, 'UTF-8' ) );
    }

    /** آیا جواب معتبر است؟ (غیرخالی، حداقل ۲ نویسه، شروع با حرفِ دور) */
    private static function valid_answer( string $ans, string $letter ): bool {
        $ans = trim( $ans );
        if ( mb_strlen( $ans, 'UTF-8' ) < 2 ) return false;
        return self::first_letter( $ans ) === self::norm_char( $letter );
    }

    /** نرمال‌سازی برای تشخیصِ تکراری بودن */
    private static function norm_word( string $w ): string {
        $w = trim( $w );
        $w = preg_replace( '/[\x{200c}\x{200d}\s]+/u', '', $w ); // حذفِ نیم‌فاصله و فاصله
        $w = strtr( $w, [ 'آ'=>'ا','أ'=>'ا','إ'=>'ا','ٱ'=>'ا','ي'=>'ی','ك'=>'ک','ۀ'=>'ه','ة'=>'ه','ؤ'=>'و' ] );
        return $w;
    }

    /* ───────────────────────── کمکی‌های نمایش ──────────────────────── */

    /** نمایشِ یک خانه‌ی جدول: «کلمه ✓/✗ (امتیاز)» */
    private static function cell( string $word, int $points, bool $valid, bool $dup ): string {
        if ( $word === '' ) return "— («" . self::fa_num( 0 ) . "»)";
        if ( ! $valid )      return $word . " ✗ («" . self::fa_num( 0 ) . "»)";
        $tag = $dup ? "تکراری" : "یکتا";
        return $word . " ✓ («" . self::fa_num( $points ) . "» - " . $tag . ")";
    }

    /** تبدیلِ ارقامِ لاتین به فارسی */
    private static function fa_num( $n ): string {
        $s = (string) $n;
        return strtr( $s, [ '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹','-'=>'-' ] );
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

    /** کدِ یکتای اتاق (مثل SF7K2P9) */
    private static function gen_code(): string {
        global $wpdb;
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // بدونِ نویسه‌های گیج‌کننده
        do {
            $code = 'SF';
            for ( $i = 0; $i < 5; $i++ ) $code .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . self::tbl() . " WHERE code=%s LIMIT 1", $code ) );
        } while ( $exists );
        return $code;
    }

    /* ───────────────────────── پاک‌سازی ───────────────────────── */

    /** حذفِ اتاق‌های منتظرِ همین کاربر */
    private static function cleanup_user_waiting( string $chat_id ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM " . self::tbl() . " WHERE host=%s AND status='waiting'",
            $chat_id
        ) );
    }

    /** حذفِ اتاق‌های منتظرِ قدیمی (بیش از ۳۰ دقیقه) و بازی‌های خیلی قدیمی */
    private static function cleanup_stale(): void {
        global $wpdb;
        $cut = gmdate( 'Y-m-d H:i:s', time() - 30 * 60 );
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM " . self::tbl() . " WHERE status='waiting' AND created_at < %s",
            $cut
        ) );
    }

    public static function cron_cleanup(): void {
        global $wpdb;
        self::cleanup_stale();
        // بازی‌های نیمه‌کاره‌ی خیلی قدیمی (بیش از ۶ ساعت) را تمام‌شده کن
        $cut = gmdate( 'Y-m-d H:i:s', time() - 6 * 3600 );
        $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl() . " SET status='finished' WHERE status IN ('playing','scoring') AND updated_at < %s",
            $cut
        ) );
    }
}
