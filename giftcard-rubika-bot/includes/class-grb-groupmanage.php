<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupManage — مدیریت حرفه‌ای گروه روبیکا (دیسپچر اصلی)
 *
 * نقطه‌ی ورود همه‌ی پیام‌های گروهی است و ماژول‌های زیر را هماهنگ می‌کند:
 *  GRB_GroupSettings, GRB_GroupLogs, GRB_GroupModeration, GRB_GroupAntiSpam,
 *  GRB_GroupMembers, GRB_GroupEngage, GRB_GroupTools, GRB_GroupAI, GRB_GroupRubino
 *
 * تشخیص نوع چت در روبیکا:
 *   - گروه:   chat_id با "g0" شروع می‌شود
 *   - خصوصی:  chat_id با "b0" شروع می‌شود
 */
class GRB_GroupManage {

    const OPT_ENABLED     = 'grb_gm_enabled';
    const OPT_FUN_ENABLED = 'grb_gm_fun_enabled';
    const OPT_DB_READY    = 'grb_gm_db_ready';

    // الگوها (سازگاری با نسخه‌ی قبلی)
    const URL_REGEX  = '~(?i)\b((?:https?://|www\.)[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)+(?:[/?#][^\s]*)?)~u';
    const USER_REGEX = '#(?<!\w)@[a-zA-Z0-9_]{3,32}(?!\w)#u';

    /* ───────────────────────── راه‌اندازی و جداول ───────────────────────── */

    public static function init(): void {
        self::maybe_install();
        // حذفِ خودکارِ پیام‌های اخطار بعد از چند ثانیه (برای شلوغ‌نشدنِ گروه)
        add_action( 'grb_gm_autodel', [ __CLASS__, 'cron_autodel' ], 10, 2 );
        add_action( 'grb_gm_selfdel', [ __CLASS__, 'cron_selfdel' ], 10, 2 );
    }

    /** هوکِ کرون: حذفِ پیامِ ربات. */
    public static function cron_autodel( $chat_id = '', $message_id = '' ): void {
        $chat_id    = (string) $chat_id;
        $message_id = (string) $message_id;
        if ( $chat_id !== '' && $message_id !== '' && class_exists('GRB_API') ) {
            GRB_API::delete_message( $chat_id, $message_id );
        }
    }

    /** هوکِ کرون: حذفِ پیامی که سلف فرستاده. */
    public static function cron_selfdel( $chat_id = '', $message_id = '' ): void {
        $chat_id    = (string) $chat_id;
        $message_id = (string) $message_id;
        if ( $chat_id !== '' && $message_id !== '' && class_exists('GRB_Rubino') ) {
            GRB_Rubino::delete_group_message( $chat_id, $message_id );
        }
    }

    /** چند ثانیه بعد، پیام‌های اخطار حذف شوند؟ (۰ = خاموش، پیش‌فرض ۱۲ ثانیه) */
    private static function autodel_seconds(): int {
        return (int) get_option( 'grb_gm_autodel_secs', 12 );
    }

    /**
     * مثلِ reply ولی پیام را بعد از چند ثانیه خودکار حذف می‌کند (برای اخطارها).
     * اگر autodel_seconds صفر باشد، پیام حذف نمی‌شود.
     */
    private static function reply_autodel( string $chat_id, string $text, int $seconds = -1 ): void {
        if ( $text === '' || ! class_exists('GRB_API') ) return;
        $res = GRB_API::send_message_no_keypad_reply( $chat_id, $text, '' );
        $mid = '';
        if ( ! empty( $res['ok'] ) && is_array( $res['data'] ?? null ) ) {
            $mid = (string) ( $res['data']['message_id'] ?? ( $res['data']['data']['message_id'] ?? '' ) );
        }
        if ( $mid !== '' && class_exists('GRB_GroupTools') && strpos( $chat_id, 'g0' ) === 0 ) {
            GRB_GroupTools::buffer_message( $chat_id, $mid, 'BOT', mb_substr( $text, 0, 2000 ) );
        }
        if ( $seconds < 0 ) $seconds = self::autodel_seconds();
        if ( $mid !== '' && $seconds > 0 && function_exists('wp_schedule_single_event') ) {
            wp_schedule_single_event( time() + $seconds, 'grb_gm_autodel', [ $chat_id, $mid ] );
        }
    }

    /**
     * ارسالِ پیامِ اخطار — فقط از طرفِ خودِ ربات، بدونِ منشن و بدونِ هیچ نام/آیدی/لینکی.
     * صرفاً همان متنِ قالب (مثلِ «⨵ اخطار ارسال «لینک» …») که خودش بعد از چند ثانیه
     * خودکار حذف می‌شود.
     */
    private static function send_warn( string $chat_id, string $user_guid, string $text ): void {
        if ( $text === '' ) return;
        self::reply_autodel( $chat_id, $text, self::autodel_seconds() );
    }

    public static function is_enabled(): bool {
        return (bool) get_option( self::OPT_ENABLED, 1 );
    }

    /** آیا این گروه قبلاً نصب/فعال شده است؟ */
    public static function is_installed( string $chat_id ): bool {
        return self::get_group( $chat_id ) !== null;
    }

    /**
     * تشخیصِ مقاومِ دستورِ فعال‌سازی — کاراکترهای نامرئی را حذف و فاصله‌ها را نرمال
     * می‌کند. حالت‌های «نصب»/«نصب ربات»/«/نصب» و نیز واژه‌های فعال‌سازی مثل
     * «فعال»، «فعالسازی»، «فعال سازی»، «روشن»، «فعال کن» را می‌پذیرد.
     */
    public static function looks_like_install( string $text ): bool {
        $t = trim( self::strip_invisible( $text ) );
        if ( $t === '' ) return false;
        $t = preg_replace( '/\s+/u', ' ', $t ); // فاصله‌های متعدد → یک فاصله
        // «نصب» و «نصب ...»
        if ( preg_match( '/^نصب(\s.*)?$/u', $t ) ) return true;
        // واژه‌های فعال‌سازیِ دقیق (کلِ پیام باید یکی از این‌ها باشد)
        $exact = [ '/نصب', '/start', 'فعال', 'فعالسازی', 'فعال سازی',
                   'فعال کن', 'فعالش کن', 'روشن', 'روشن کن', 'راه اندازی', 'راه‌اندازی' ];
        // «راه‌اندازی» بعد از حذفِ نیم‌فاصله می‌شود «راهاندازی»
        $exact[] = 'راهاندازی';
        return in_array( $t, $exact, true );
    }

    /** فقط دستورِ صریحِ نصب (برای پاسخِ «از قبل فعال است» در گروه‌های نصب‌شده). */
    public static function is_explicit_install( string $text ): bool {
        $t = trim( self::strip_invisible( $text ) );
        if ( $t === '' ) return false;
        $t = preg_replace( '/\s+/u', ' ', $t );
        return $t === '/نصب' || (bool) preg_match( '/^نصب(\s.*)?$/u', $t );
    }

    /** حذفِ کاراکترهای نامرئیِ رایج که تطبیقِ متن را خراب می‌کنند. */
    private static function strip_invisible( string $s ): string {
        // ZWNJ, ZWJ, LRM, RLM, embeddings/overrides, BOM, و فاصله‌های غیرعادی
        $s = preg_replace( '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $s );
        $s = str_replace( "\xC2\xA0", ' ', (string) $s ); // NBSP → space
        return (string) $s;
    }

    public static function fun_enabled(): bool {
        return (bool) get_option( self::OPT_FUN_ENABLED, 1 );
    }

    public static function maybe_install(): void {
        if ( get_option( self::OPT_DB_READY ) === GRB_VERSION ) return;
        self::install_tables();
        update_option( self::OPT_DB_READY, GRB_VERSION, false );
    }

    public static function install_tables(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_groups (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id VARCHAR(80) NOT NULL,
            title VARCHAR(255) DEFAULT '',
            owner_guid VARCHAR(80) DEFAULT '',
            link_lock TINYINT(1) NOT NULL DEFAULT 0,
            username_lock TINYINT(1) NOT NULL DEFAULT 0,
            forward_lock TINYINT(1) NOT NULL DEFAULT 0,
            fun_enabled TINYINT(1) NOT NULL DEFAULT 1,
            installed_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY chat_id (chat_id)
        ) {$charset};");

        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_group_roles (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_chat_id VARCHAR(80) NOT NULL,
            user_guid VARCHAR(80) NOT NULL,
            role VARCHAR(20) NOT NULL DEFAULT 'admin',
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_role (group_chat_id, user_guid, role),
            KEY group_chat_id (group_chat_id)
        ) {$charset};");
    }

    /* ───────────────────────── دسترسی به دیتابیس ───────────────────────── */

    private static function tbl_groups(): string { global $wpdb; return $wpdb->prefix . 'grb_groups'; }
    private static function tbl_roles(): string  { global $wpdb; return $wpdb->prefix . 'grb_group_roles'; }

    public static function get_group( string $chat_id ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . self::tbl_groups() . " WHERE chat_id=%s LIMIT 1", $chat_id
        ) );
    }

    public static function all_groups(): array {
        global $wpdb;
        return (array) $wpdb->get_results( "SELECT * FROM " . self::tbl_groups() . " ORDER BY id DESC" );
    }

    private static function set_lock( string $chat_id, string $column, int $value ): void {
        global $wpdb;
        $allowed = [ 'link_lock', 'username_lock', 'forward_lock', 'fun_enabled' ];
        if ( ! in_array( $column, $allowed, true ) ) return;
        $wpdb->update( self::tbl_groups(), [ $column => $value ], [ 'chat_id' => $chat_id ], ['%d'], ['%s'] );
    }

    private static function has_role( string $group_chat_id, string $user_guid, string $role ): bool {
        if ( $user_guid === '' ) return false;
        global $wpdb;
        $id = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . self::tbl_roles() . " WHERE group_chat_id=%s AND user_guid=%s AND role=%s LIMIT 1",
            $group_chat_id, $user_guid, $role
        ) );
        return (bool) $id;
    }

    private static function add_role( string $group_chat_id, string $user_guid, string $role ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO " . self::tbl_roles() . " (group_chat_id,user_guid,role,created_at) VALUES (%s,%s,%s,%s)",
            $group_chat_id, $user_guid, $role, current_time('mysql')
        ) );
    }

    private static function remove_role( string $group_chat_id, string $user_guid, string $role ): bool {
        global $wpdb;
        $n = $wpdb->query( $wpdb->prepare(
            "DELETE FROM " . self::tbl_roles() . " WHERE group_chat_id=%s AND user_guid=%s AND role=%s",
            $group_chat_id, $user_guid, $role
        ) );
        return $n > 0;
    }

    private static function list_roles( string $group_chat_id, string $role ): array {
        global $wpdb;
        return $wpdb->get_col( $wpdb->prepare(
            "SELECT user_guid FROM " . self::tbl_roles() . " WHERE group_chat_id=%s AND role=%s ORDER BY id ASC",
            $group_chat_id, $role
        ) );
    }

    /* ── wrapperهای عمومی برای پنلِ مدیریت (چت خصوصی) ── */
    public static function panel_list_roles( string $group_chat_id, string $role ): array {
        return self::list_roles( $group_chat_id, $role );
    }
    public static function panel_grant_role( string $group_chat_id, string $user_guid, string $role ): void {
        if ( $user_guid !== '' && in_array( $role, [ 'owner', 'admin' ], true ) ) {
            self::add_role( $group_chat_id, $user_guid, $role );
            self::notify_owner( $group_chat_id, ( $role === 'owner' ? "👑 یک مالکِ جدید از پنل اضافه شد: " : "🛡 یک ادمینِ جدید از پنل اضافه شد: " ) . substr( $user_guid, 0, 18 ) );
        }
    }
    public static function panel_revoke_role( string $group_chat_id, string $user_guid, string $role ): bool {
        if ( $user_guid === '' || ! in_array( $role, [ 'owner', 'admin' ], true ) ) return false;
        return self::remove_role( $group_chat_id, $user_guid, $role );
    }

    /**
     * اعلان به مالکِ گروه در چت خصوصی (best-effort).
     * $cooldown_secs > 0 → جلوگیری از اسپمِ اعلان با همان $cooldown_key.
     */
    public static function notify_owner( string $group_chat_id, string $text, string $cooldown_key = '', int $cooldown_secs = 0 ): void {
        if ( ! class_exists('GRB_API') ) return;
        $g = self::get_group( $group_chat_id );
        if ( ! $g ) return;
        $owner = (string) ( $g->owner_guid ?? '' );
        if ( $owner === '' ) return;
        if ( $cooldown_secs > 0 && $cooldown_key !== '' ) {
            $tk = 'grb_notif_' . substr( md5( $group_chat_id . '|' . $cooldown_key ), 0, 20 );
            if ( get_transient( $tk ) ) return;
            set_transient( $tk, 1, $cooldown_secs );
        }
        $title = trim( (string) ( $g->title ?? '' ) );
        $head  = $title !== '' ? "🔔 گروه «{$title}»\n" : "🔔 اعلان گروه\n";
        GRB_API::send_message_no_keypad( $owner, $head . $text );
    }

    /* ───────────────────────── کمک‌متدهای دسترسی ───────────────────────── */

    public static function is_primary_owner( object $group, string $sender_guid ): bool {
        return $sender_guid !== '' && (string) $group->owner_guid === $sender_guid;
    }

    public static function is_owner( object $group, string $sender_guid ): bool {
        return self::is_primary_owner( $group, $sender_guid )
            || self::has_role( $group->chat_id, $sender_guid, 'owner' );
    }

    public static function is_admin_or_owner( object $group, string $sender_guid ): bool {
        return self::is_owner( $group, $sender_guid )
            || self::has_role( $group->chat_id, $sender_guid, 'admin' );
    }

    /** تلاش برای یافتنِ guidِ کاربر از روی @یوزرنیم یا آیدی متنی */
    public static function resolve_target_guid( string $identifier ): string {
        $identifier = trim( $identifier );
        if ( $identifier === '' ) return '';

        if ( preg_match('/^[a-z]0[A-Za-z0-9]+$/', $identifier) ) {
            return $identifier;
        }

        $username = ltrim( $identifier, '@' );
        if ( $username !== '' ) {
            global $wpdb;
            $t = $wpdb->prefix . 'grb_users';
            $guid = $wpdb->get_var( $wpdb->prepare(
                "SELECT sender_id FROM {$t} WHERE username=%s AND sender_id<>'' LIMIT 1", $username
            ) );
            if ( $guid ) return (string) $guid;
        }

        return $identifier;
    }

    /**
     * هدف یک دستور مدیریتی را تعیین می‌کند:
     *  - اگر دستور روی ریپلای زده شده، فرستنده‌ی پیامِ ریپلای‌شده هدف است
     *  - وگرنه اولین توکنِ آرگومان‌ها شناسه/یوزرنیم هدف است
     * خروجی: [target_guid, بقیه‌ی آرگومان‌ها]
     */
    private static function resolve_cmd_target( string $chat_id, string $args, string $reply_to ): array {
        $args = trim( $args );
        if ( $reply_to !== '' && class_exists('GRB_GroupTools') ) {
            $t = GRB_GroupTools::sender_of( $chat_id, $reply_to );
            if ( $t !== '' ) return [ $t, $args ];
        }
        if ( $args === '' ) return [ '', '' ];
        $parts = preg_split( '/\s+/u', $args, 2 );
        $tok   = $parts[0];
        // فقط شناسه (u0…/b0…)، @یوزرنیم یا عدد را به‌عنوان هدف بپذیر تا جملات عادی
        // (مثل «بن بست») به‌اشتباه دستور تلقی نشوند
        if ( ! preg_match('/^[a-z]0[A-Za-z0-9]+$/', $tok) && $tok[0] !== '@' && ! ctype_digit( $tok ) ) {
            return [ '', $args ];
        }
        $target = self::resolve_target_guid( $tok );
        return [ $target, trim( $parts[1] ?? '' ) ];
    }

    /** جداکردن «مدت» از ابتدای رشته؛ خروجی: [دقیقه, باقی‌مانده (=دلیل)] */
    private static function extract_duration( string $s ): array {
        $s = trim( $s );
        if ( $s === '' ) return [ 0, '' ];
        $norm = GRB_GroupAntiSpam::normalize_digits( $s );
        if ( preg_match( '/^(\d+)\s*(دقیقه|دقيقه|ساعت|روز|هفته|min|m|h|hour|d|day|w)?\b\s*(.*)$/us', $norm, $mm ) ) {
            $dur = trim( $mm[1] . ( $mm[2] ?? '' ) );
            $min = GRB_GroupModeration::parse_duration( $dur );
            return [ $min, trim( $mm[3] ?? '' ) ];
        }
        return [ 0, $s ];
    }

    /* ───────────────────────── ارسال پاسخ ───────────────────────── */

    private static function reply( string $chat_id, string $text, string $reply_to_message_id = '' ): void {
        if ( $text !== '' && class_exists('GRB_API') ) {
            $res = GRB_API::send_message_no_keypad_reply( $chat_id, $text, $reply_to_message_id );
            // پیام خروجی ربات را بافر کن تا «ریپلای روی پیام ربات» قابل تشخیص باشد
            if ( ! empty( $res['ok'] ) && class_exists('GRB_GroupTools') && strpos( $chat_id, 'g0' ) === 0 ) {
                $mid = '';
                if ( is_array( $res['data'] ?? null ) ) {
                    $mid = (string) ( $res['data']['message_id'] ?? ( $res['data']['data']['message_id'] ?? '' ) );
                }
                if ( $mid !== '' ) {
                    GRB_GroupTools::buffer_message( $chat_id, $mid, 'BOT', mb_substr( $text, 0, 2000 ) );
                }
            }
        }
    }

    /**
     * مثل reply() اما شناسه‌ی پیامِ ارسالیِ ربات را برمی‌گرداند (یا '' در صورت خطا).
     * برای گره‌زدنِ «آموزشِ پاسخ» به پیامِ راهنماییِ ربات استفاده می‌شود.
     */
    private static function reply_return_id( string $chat_id, string $text, string $reply_to_message_id = '' ): string {
        if ( $text === '' || ! class_exists('GRB_API') ) return '';
        $res = GRB_API::send_message_no_keypad_reply( $chat_id, $text, $reply_to_message_id );
        if ( empty( $res['ok'] ) ) return '';
        $mid = '';
        if ( is_array( $res['data'] ?? null ) ) {
            $mid = (string) ( $res['data']['message_id'] ?? ( $res['data']['data']['message_id'] ?? '' ) );
        }
        if ( $mid !== '' && class_exists('GRB_GroupTools') && strpos( $chat_id, 'g0' ) === 0 ) {
            GRB_GroupTools::buffer_message( $chat_id, $mid, 'BOT', mb_substr( $text, 0, 2000 ) );
        }
        return $mid;
    }

    /* ───────────────────────── ورودیِ آپدیتِ گروه ───────────────────────── */

    /**
     * نقطه‌ی ورود برای پیام‌های گروه (chat_id با g0).
     * اگر آپدیت را مصرف کرد true برمی‌گرداند تا handle_update متوقف شود.
     */
    public static function handle_group_update( array $upd, string $chat_id ): bool {
        if ( ! self::is_enabled() ) return false;

        $msg        = $upd['new_message'] ?? $upd['updated_message'] ?? [];
        $msg        = is_array($msg) ? $msg : [];

        // ─── نرمال‌سازی: بسته به نسخه‌ی Rubika، فایل/فوروارد/استیکر ممکن است در محلِ دیگری باشد ───
        if ( empty( $msg['file_inline'] ) ) {
            $alt = $upd['file_inline'] ?? $msg['file'] ?? $upd['file'] ?? null;
            if ( is_array( $alt ) ) $msg['file_inline'] = $alt;
        }
        if ( empty( $msg['forwarded_from'] ) && ! empty( $upd['forwarded_from'] ) ) {
            $msg['forwarded_from'] = $upd['forwarded_from'];
        }
        if ( empty( $msg['sticker'] ) && ! empty( $upd['sticker'] ) ) {
            $msg['sticker'] = $upd['sticker'];
        }
        $text       = trim( (string)( $msg['text'] ?? $upd['text'] ?? '' ) );
        $sender_id  = (string)( $msg['sender_id'] ?? $upd['sender_id']
                              ?? $msg['author_object_guid'] ?? $upd['author_object_guid']
                              ?? $msg['author_guid'] ?? '' );
        $message_id = (string)( $msg['message_id'] ?? $upd['message_id'] ?? '' );
        $reply_to   = (string)( $msg['reply_to_message_id'] ?? $upd['reply_to_message_id'] ?? '' );
        $is_forward = ! empty( $msg['forwarded_from'] ) || ! empty( $msg['forwarded_no_link'] )
                   || ! empty( $upd['forwarded_from'] );

        $group = self::get_group( $chat_id );

        // ─── رویداد ورود/خروج عضو (ممکن است بدون فرستنده باشد) ───
        if ( $group && class_exists('GRB_GroupMembers') ) {
            $ev = GRB_GroupMembers::detect_event( $upd, $msg );
            if ( ! empty( $ev['type'] ) ) {
                if ( $ev['type'] === 'join' )  GRB_GroupMembers::on_join( $chat_id, $ev['guids'], $ev['names'], $ev['actor'] ?? '' );
                if ( $ev['type'] === 'leave' ) GRB_GroupMembers::on_leave( $chat_id, $ev['guids'], $ev['names'] );
                return true;
            }
        }

        // پیام‌های بدون فرستنده (سیستمی/خود ربات) را نادیده بگیر
        if ( $sender_id === '' ) {
            // تشخیصی: ساختارِ رویدادِ سیستمیِ ناشناخته را برای حلِ «خروج» ثبت کن (با کول‌داون)
            if ( $group && class_exists('GRB_GroupLogs') ) {
                $dbg_key = 'grb_sysdbg_' . substr( md5( $chat_id ), 0, 16 );
                if ( ! get_transient( $dbg_key ) ) {
                    set_transient( $dbg_key, 1, 20 );
                    $keys = array_keys( is_array($upd) ? $upd : [] );
                    $snip = function_exists('wp_json_encode') ? wp_json_encode( array_slice( $upd, 0, 12 ) ) : '';
                    GRB_GroupLogs::add( $chat_id, 'sys_update', '', [
                        'keys' => implode( ',', $keys ),
                        'raw'  => mb_substr( (string) $snip, 0, 900 ),
                    ] );
                }
            }
            return false;
        }

        // ─── دستور فعال‌سازی (نصب/فعال/فعالسازی/…) ───
        if ( self::looks_like_install( $text ) ) {
            if ( ! $group ) {
                self::cmd_install( $chat_id, $sender_id, $group );
                return true;
            }
            // گروه از قبل نصب است: فقط دستورِ صریحِ «نصب» پاسخ بدهد تا واژه‌های
            // عمومی (مثل «فعال») در گفت‌وگوی عادی مزاحم نشوند.
            if ( self::is_explicit_install( $text ) ) {
                self::reply( $chat_id, "✅ ربات از قبل در این گروه فعال است." );
                return true;
            }
            // واژه‌ی عمومی در گروهِ فعال → مثل پیامِ عادی ادامه یابد
        }

        // اگر گروه نصب نشده، ربات در این گروه کاری نمی‌کند
        if ( ! $group ) return false;

        $privileged = self::is_admin_or_owner( $group, $sender_id );
        $owner      = self::is_owner( $group, $sender_id );

        // ─────────────────────────────────────────────────────────────────
        // ⚡ حذفِ فوریِ تخلف‌ها (لینک/یوزرنیم/فوروارد/مدیا/اسپم/قفل‌ها)
        // این بلوک عمداً پیش از هر کارِ دیگری اجرا می‌شود (خوش‌آمدِ عضو جدید،
        // یادآوریِ عضویتِ اجباری، تعامل، یادگیری، ناظرِ هوشمند و …) تا «اولین
        // و تنها» اقدامِ شبکه‌ایِ ربات روی پیامِ متخلف، خودِ حذف باشد.
        // قبلاً این کارها (که هرکدام یک sendMessage بودند) جلوتر از حذف اجرا
        // می‌شدند و حذفِ لینک را چند ثانیه عقب می‌انداختند. منطقِ تشخیص اینجا
        // فقط regex/transient است و هیچ تماسِ شبکه‌ای ندارد.
        if ( ! $privileged && $message_id !== '' ) {
            // (۱) ضداسپمِ پیشرفته
            $spam = GRB_GroupAntiSpam::check( $chat_id, $sender_id, $text, $msg );
            if ( ! empty( $spam['violated'] ) ) {
                GRB_API::delete_message( $chat_id, $message_id );
                $reason = (string) ( $spam['reason'] ?? 'اسپم' );
                GRB_GroupModeration::record_violation( $chat_id, $sender_id, 'spam', $reason, 'bot' );
                GRB_GroupLogs::add( $chat_id, 'spam_blocked', $sender_id, [ 'reason' => $reason ] );

                // اعلانِ موجِ اسپم به مالک (بیش از ۵ مورد در ۶۰ ثانیه)
                $wave_key = 'grb_spamwave_' . substr( md5( $chat_id ), 0, 16 );
                $wave = (int) get_transient( $wave_key ) + 1;
                set_transient( $wave_key, $wave, 60 );
                if ( $wave >= 5 ) {
                    self::notify_owner( $chat_id, "⚠️ موجِ اسپم در گروه شناسایی شد ({$wave} مورد در یک دقیقه). بهتره موقتاً «حالت فقط مدیران» رو روشن کنی.", 'spamwave', 300 );
                }

                if ( ! empty( $spam['mute_minutes'] ) ) {
                    GRB_GroupModeration::restrict( $chat_id, $sender_id, 'mute', (int) $spam['mute_minutes'], $reason, 'bot' );
                    self::reply( $chat_id, GRB_GroupTexts::get( $chat_id, 'spam_mute_notice', [ 'reason' => $reason, 'duration' => GRB_GroupModeration::human_duration( (int) $spam['mute_minutes'] ) ] ) );
                } elseif ( ! empty( $spam['warn'] ) ) {
                    self::send_warn( $chat_id, $sender_id, GRB_GroupModeration::warn( $chat_id, $sender_id, $reason, 'bot' ) );
                }
                return true;
            }

            // (۲) قفل‌های پایه (سازگاری با نسخه‌ی قبلی): لینک/یوزرنیم/فوروارد
            $lock_violated = false;
            if ( (int) $group->forward_lock === 1 && $is_forward )               $lock_violated = true;
            elseif ( (int) $group->link_lock === 1 && $text !== '' && preg_match( self::URL_REGEX, $text ) ) $lock_violated = true;
            elseif ( (int) $group->username_lock === 1 && $text !== '' && preg_match( self::USER_REGEX, $text ) ) $lock_violated = true;
            if ( $lock_violated ) {
                GRB_API::delete_message( $chat_id, $message_id );
                GRB_GroupLogs::add( $chat_id, 'msg_deleted', $sender_id, [ 'reason' => 'قفل گروه' ] );
                return true;
            }
        }
        // ─────────────────────────────────────────────────────────────────

        // ─── ثبت پیام (بافر/عضو/امتیاز) ───
        if ( $message_id !== '' ) {
            GRB_GroupTools::buffer_message( $chat_id, $message_id, $sender_id, $text );
        }
        $member_name = trim( (string) ( $msg['first_name'] ?? $msg['sender_first_name'] ?? '' ) );
        // روبیکا نامِ فرستنده را در آپدیتِ گروه نمی‌فرستد؛ پس اگر خالی بود و سلف
        // لاگین باشد، نامش را از API مسنجر (getUserInfo) می‌گیریم و ذخیره می‌کنیم.
        if ( $member_name === '' && class_exists( 'GRB_GroupMembers' ) ) {
            $member_name = GRB_GroupMembers::ensure_name( $chat_id, $sender_id );
        }
        // راهِ مطمئنِ خوش‌آمد/قوانین: عضوی که برای «اولین بار» پیام می‌دهد
        // (چون روبیکا رویدادِ ورود را قابل‌اتکا به وب‌هوک نمی‌فرستد).
        $is_first_seen = class_exists('GRB_GroupMembers') && ! GRB_GroupMembers::is_known( $chat_id, $sender_id );
        GRB_GroupMembers::touch( $chat_id, $sender_id, $member_name );
        if ( $is_first_seen ) {
            GRB_GroupMembers::on_first_seen( $chat_id, $sender_id, $member_name, $message_id );
        }
        GRB_GroupEngage::track( $chat_id, $sender_id, $text );
        if ( class_exists('GRB_GroupBrain') ) {
            GRB_GroupBrain::learn_from_message( $chat_id, $sender_id, $text, $reply_to );
        }
        // 🆕 تحلیل جو/تنش + پیشرفتِ مأموریت‌ها (هر کدام داخلاً با توگل گِیت می‌شوند)
        if ( class_exists('GRB_GroupInsights') ) {
            GRB_GroupInsights::observe( $chat_id, $sender_id, $text, $msg, $privileged );
        }
        if ( class_exists('GRB_GroupEvents') ) {
            GRB_GroupEvents::on_message( $chat_id, $sender_id, $text );
        }

        // ─── کپچای عضو جدید ───
        $cg = GRB_GroupMembers::captcha_gate( $chat_id, $sender_id, $text );
        if ( $cg === 'blocked' ) {
            if ( $message_id !== '' ) GRB_API::delete_message( $chat_id, $message_id );
            return true;
        }
        if ( $cg === 'pass' ) return true;

        // ─── اعمال محدودیت‌ها (سکوت/بن نرم) ───
        if ( ! $privileged ) {
            $r = GRB_GroupModeration::active_restriction( $chat_id, $sender_id );
            if ( $r ) {
                if ( $message_id !== '' ) GRB_API::delete_message( $chat_id, $message_id );
                return true;
            }
        }

        // ─── حالت «فقط مدیران» و «ساعت سکوت» ───
        if ( ! $privileged ) {
            if ( GRB_GroupSettings::is_on( $chat_id, 'admins_only' ) || GRB_GroupTools::in_quiet_hours( $chat_id ) ) {
                if ( $message_id !== '' ) GRB_API::delete_message( $chat_id, $message_id );
                return true;
            }
        }

        // ─── حالت بحث / سکوت هوشمند / حالت مهمان (قابلیت‌های جدید) ───
        if ( ! $privileged && class_exists( 'GRB_GroupModes' ) ) {
            if ( GRB_GroupModes::gate( $chat_id, $sender_id, $text, $msg, $message_id ) ) {
                return true;
            }
        }

        // ─── 🆕 عضویت اجباری (نمایشی) — فقط یادآوری؛ پیام را حذف/مسدود نمی‌کند ───
        if ( ! $privileged && class_exists( 'GRB_GroupModes' ) ) {
            GRB_GroupModes::force_join_notice( $chat_id, $sender_id, $message_id );
            GRB_GroupModes::invite_gate_notice( $chat_id, $sender_id, $message_id );
        }

        // ─── دانلودر روبینو: قبل از ضداسپم تا منطقِ معافیت/اعلان درست اعمال شود ───
        // اگر پیام شاملِ لینکِ پست/استوری/پیجِ روبینو باشد (نه لینکِ دعوتِ گروه/کانال):
        if ( $text !== '' && class_exists('GRB_GroupRubino') && GRB_GroupRubino::looks_like_download_link( $text ) ) {
            if ( GRB_GroupRubino::is_dl_enabled( $chat_id ) ) {
                // ✅ روشن → معاف از ضدلینک (چون اینجا قبل از ضداسپم هندل و return می‌شود) و دانلود
                GRB_GroupRubino::handle( $chat_id, $sender_id, $text );
                return true;
            }
            // ❌ خاموش → معافیت غیرفعال است: اعلان + حذفِ فوریِ پیام (کاربر عادی)
            if ( ! $privileged && $message_id !== '' ) {
                GRB_API::delete_message( $chat_id, $message_id );
            }
            self::reply( $chat_id, "⚠️ دانلودر روبینو خاموش است. لطفاً از مدیرِ گروه بخواهید با دستور «روبینو روشن» فعالش کند." );
            return true;
        }

        // ─── تشخیص حساب مشکوک (بدون حذف؛ فقط ثبت و اعلام به مدیران) ───
        // حذفِ لینک/اسپم/قفل‌ها پیش‌تر و فوری در بالای تابع انجام شده است؛
        // این بخش فقط حساب‌های مشکوک را علامت می‌زند (نیازمندِ رکوردِ عضو است،
        // برای همین بعد از touch/on_first_seen می‌ماند).
        if ( ! $privileged && $message_id !== '' ) {
            $sus = GRB_GroupAntiSpam::suspicious_reason( $chat_id, $sender_id, $text );
            if ( $sus !== '' ) {
                GRB_GroupLogs::add( $chat_id, 'ai_flag', $sender_id, [ 'reason' => $sus, 'kind' => 'suspicious' ] );
            }
        }

        // ─── دستورات متنی ───
        if ( $text !== '' ) {
            $handled = self::handle_commands( $group, $chat_id, $sender_id, $text, $message_id, $reply_to, $privileged, $owner );
            if ( $handled ) return true;
        }

        // ─── سرگرمی (سازگاری با نسخه قبلی) ───
        if ( self::fun_enabled() && (int) $group->fun_enabled === 1 && $text !== '' ) {
            if ( $text === 'جوک' )  { self::cmd_joke( $chat_id ); return true; }
            if ( $text === 'چالش' ) { self::cmd_challenge( $chat_id, $message_id ); return true; }
        }

        // ─── جریان‌های غیر دستوری ───
        if ( $text !== '' ) {

            // دستیار هوشمند: ریپلای روی پیام ربات یا منشن ربات → پاسخ خودکار
            if ( class_exists('GRB_GroupBrain') && GRB_GroupBrain::is_trigger( $chat_id, $text, $reply_to ) ) {

                // (۱) الگوهای سفارشیِ مدیر (مستقل از روشن/خاموش بودنِ چت)
                if ( class_exists('GRB_GroupChat') ) {
                    $cp = GRB_GroupChat::match_custom_public( $chat_id, $text );
                    if ( $cp !== '' ) { self::reply( $chat_id, $cp, $message_id ); return true; }
                }

                // (۲) پاسخِ شناخته‌شده (شخصی/یادگرفته/پایگاه دانش)
                $known = GRB_GroupBrain::lookup_known( $chat_id, $sender_id, $text, $reply_to );
                if ( $known !== '' ) { self::reply( $chat_id, $known, $message_id ); return true; }

                // (۳) پاسخِ پیش‌فرضِ مدیر (اگر تنظیم شده باشد)
                $noai_default = trim( (string) GRB_GroupSettings::get( $chat_id, 'brain_noai_reply', '' ) );
                if ( $noai_default !== '' ) { self::reply( $chat_id, $noai_default, $message_id ); return true; }

                // (۴) هوش مصنوعی (فقط اگر مدیر فعالش کرده باشد)
                if ( GRB_GroupSettings::is_on( $chat_id, 'ai_enabled' ) ) {
                    $ans = GRB_GroupBrain::answer( $chat_id, $sender_id, $text, $reply_to );
                    if ( $ans !== '' ) self::reply( $chat_id, $ans, $message_id );
                    return true;
                }

                // (۵) جواب را نمی‌داند و AI خاموش است → هیچ واکنشی نشان نده،
                //     ولی پیامِ بی‌پاسخ را برای تعریفِ جواب در پنل ثبت کن.
                if ( class_exists('GRB_GroupChat') ) {
                    GRB_GroupChat::log_unanswered( $chat_id, $text );
                }
                return true;
            }

            // پاسخ هوش مصنوعی: پیامِ منتهی به «*» → روی پیامِ همان کاربر ریپلای بزن
            // فقط وقتی مدیرِ گروه هوش مصنوعی را فعال کرده باشد.
            if ( GRB_GroupSettings::is_on( $chat_id, 'ai_enabled' ) && GRB_GroupAI::is_ai_trigger( $text ) ) {
                self::reply( $chat_id, GRB_GroupAI::answer( $chat_id, $sender_id, $text ), $message_id );
                return true;
            }

            // (دانلودر روبینو پیش‌تر و قبل از ضداسپم پردازش می‌شود)

            // پاسخ خودکار
            $auto = GRB_GroupTools::match_autoreply( $chat_id, $text );
            if ( $auto !== '' ) { self::reply( $chat_id, $auto ); return true; }

            // پاسخ به سؤالات پرتکرار (FAQ)
            $faq = GRB_GroupAI::match_faq( $chat_id, $text );
            if ( $faq !== '' ) { self::reply( $chat_id, $faq ); return true; }

            // پاسخ‌گوی هوشمندِ الگویی (جوک/فال/پیشنهاد/بازی‌های حرفی و …)
            if ( class_exists('GRB_GroupChat') && GRB_GroupChat::is_enabled( $chat_id ) ) {
                $sc = GRB_GroupChat::match( $chat_id, $text );
                if ( $sc !== '' ) { self::reply( $chat_id, $sc, $message_id ); return true; }
            }

            // ناظر هوشمند (AI Moderator)
            if ( ! $privileged && $message_id !== '' ) {
                $mod = GRB_GroupAI::moderate( $chat_id, $text );
                if ( $mod['action'] === 'delete' ) {
                    GRB_API::delete_message( $chat_id, $message_id );
                    GRB_GroupModeration::record_violation( $chat_id, $sender_id, 'spam', 'ناظر هوشمند: ' . $mod['reason'], 'ai' );
                    GRB_GroupLogs::add( $chat_id, 'ai_flag', $sender_id, [ 'action' => 'delete', 'reason' => $mod['reason'] ] );
                    return true;
                }
                if ( $mod['action'] === 'flag' ) {
                    GRB_GroupLogs::add( $chat_id, 'ai_flag', $sender_id, [ 'action' => 'flag', 'reason' => $mod['reason'] ] );
                }
            }

            // واکنش فان به نام ربات
            if ( self::fun_enabled() && (int) $group->fun_enabled === 1 && preg_match('/(?:بات|ربات|نیون)/u', $text) ) {
                self::reply( $chat_id, self::random_response() );
                return true;
            }
        }

        return false; // چیزی مصرف نشد
    }

    /* ───────────────────────── مسیریابی دستورات ───────────────────────── */

    private static function handle_commands( object $group, string $chat_id, string $sender_id, string $text, string $message_id, string $reply_to, bool $privileged, bool $owner ): bool {

        $deny_admin = "⛔️ این دستور فقط برای مدیران گروه است.";
        $deny_owner = "⛔️ این دستور فقط برای مالک گروه است.";

        /* ── دستورات قفل قدیمی (فقط مالک) ── */
        $lock_cmds = [
            'قفل لینک'         => ['link_lock', 1],
            'باز کردن لینک'    => ['link_lock', 0],
            'قفل یوزرنیم'      => ['username_lock', 1],
            'باز کردن یوزرنیم' => ['username_lock', 0],
            'قفل فروارد'       => ['forward_lock', 1],
            'باز کردن فروارد'  => ['forward_lock', 0],
        ];
        if ( isset( $lock_cmds[ $text ] ) ) {
            [ $col, $val ] = $lock_cmds[ $text ];
            self::cmd_toggle_lock( $group, $sender_id, $col, $val );
            return true;
        }

        /* ── مدیریت نقش‌ها (فقط مالک) ── */
        if ( preg_match('/^افزودن (مالک|ادمین)\s+(\S+)$/u', $text, $m) ) {
            self::cmd_add_role( $group, $sender_id, $m[2], $m[1] === 'مالک' ? 'owner' : 'admin' );
            return true;
        }
        if ( preg_match('/^حذف (مالک|ادمین)\s+(\S+)$/u', $text, $m) ) {
            self::cmd_remove_role( $group, $sender_id, $m[2], $m[1] === 'مالک' ? 'owner' : 'admin' );
            return true;
        }

        /* ── پاسخ‌گوی هوشمند الگویی (فقط مدیران) ── */
        $sc_cmds = [
            'چت روشن'   => ['smartchat_enabled', 1, '🤖 پاسخ‌گوی هوشمند روشن شد. حالا به جوک/فال/پیشنهاد و … جواب می‌دم.'],
            'چت فعال'   => ['smartchat_enabled', 1, '🤖 پاسخ‌گوی هوشمند روشن شد. حالا به جوک/فال/پیشنهاد و … جواب می‌دم.'],
            'چت خاموش'  => ['smartchat_enabled', 0, '🤖 پاسخ‌گوی هوشمند خاموش شد.'],
            'چت غیرفعال'=> ['smartchat_enabled', 0, '🤖 پاسخ‌گوی هوشمند خاموش شد.'],
            'طنز روشن'  => ['smartchat_sass', 1, '😏 لحنِ طنز روشن شد.'],
            'طنز خاموش' => ['smartchat_sass', 0, '🙂 لحنِ طنز خاموش شد؛ جدی‌تر جواب می‌دم.'],
            'هوش روشن'  => ['ai_enabled', 1, '🧠 هوش مصنوعی روشن شد. حالا با ⭐ یا منشن، پاسخ هوشمند می‌دم.'],
            'هوش فعال'  => ['ai_enabled', 1, '🧠 هوش مصنوعی روشن شد. حالا با ⭐ یا منشن، پاسخ هوشمند می‌دم.'],
            'هوش خاموش' => ['ai_enabled', 0, '🧠 هوش مصنوعی خاموش شد.'],
            'هوش غیرفعال'=> ['ai_enabled', 0, '🧠 هوش مصنوعی خاموش شد.'],
            'روبینو روشن'  => ['rubino_dl', 1, '📥 دانلودر روبینو روشن شد. حالا با فرستادنِ لینک پست/استوری/پیج، دانلود می‌کنم.'],
            'روبینو فعال'  => ['rubino_dl', 1, '📥 دانلودر روبینو روشن شد. حالا با فرستادنِ لینک پست/استوری/پیج، دانلود می‌کنم.'],
            'روبینو خاموش' => ['rubino_dl', 0, '📥 دانلودر روبینو خاموش شد.'],
            'روبینو غیرفعال'=> ['rubino_dl', 0, '📥 دانلودر روبینو خاموش شد.'],
            'گیف روشن'   => ['gif_enabled', 1, '🎬 ساختِ گیف روشن شد. حالا با «گیف <متن>» برای کاربران گیف می‌سازم.'],
            'گیف فعال'   => ['gif_enabled', 1, '🎬 ساختِ گیف روشن شد. حالا با «گیف <متن>» برای کاربران گیف می‌سازم.'],
            'گیف خاموش'  => ['gif_enabled', 0, '🎬 ساختِ گیف خاموش شد.'],
            'گیف غیرفعال'=> ['gif_enabled', 0, '🎬 ساختِ گیف خاموش شد.'],
        ];
        if ( isset( $sc_cmds[ $text ] ) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            [ $key, $val, $ok ] = $sc_cmds[ $text ];
            GRB_GroupSettings::set( $chat_id, $key, $val );
            self::reply( $chat_id, $ok );
            return true;
        }

        /* ── اطلاعاتی (همه) ── */
        if ( $text === 'شناسه من' ) { self::reply( $chat_id, "🆔 شناسه شما:\n{$sender_id}" ); return true; }
        // اتصالِ سلف به گروه (فقط مالک): «اتصال سلف <لینکِ گروه>»
        if ( preg_match( '/^اتصال سلف\s+(\S+)/u', $text, $mj ) ) {
            if ( ! $owner ) { self::reply( $chat_id, '⛔️ این دستور فقط برای مالکِ گروه است.' ); return true; }
            if ( ! class_exists('GRB_Rubino') || ! GRB_Rubino::is_logged_in() ) {
                self::reply( $chat_id, '⛔️ اکانتِ سلف لاگین نیست. اول از پنلِ افزونه آن را وصل کن.' );
                return true;
            }
            $r = GRB_Rubino::join_group_by_link( $mj[1] );
            if ( ! empty( $r['ok'] ) ) {
                delete_option( 'grb_group_guid_map' );          // نگاشتِ گروه‌ها دوباره ساخته شود
                delete_transient( 'grb_gmcores_' . substr( md5( (string) ( $r['guid'] ?? '' ) ), 0, 18 ) );
                self::reply( $chat_id, "✅ اکانتِ سلف عضوِ این گروه شد.\nاز این به بعد نامِ اعضا به‌جای شناسه نمایش داده می‌شود." );
            } else {
                self::reply( $chat_id, "❌ عضوشدنِ سلف ناموفق بود: " . ( $r['error'] ?? 'نامشخص' ) );
            }
            return true;
        }
        // تشخیصِ نام (فقط مالک): روی پیامِ یک عضو ریپلای کن و «تست نام» را بزن، یا «تست نام <شناسه>»
        if ( $text === 'تست نام' || preg_match( '/^تست نام\s+(\S+)$/u', $text, $mtn ) ) {
            if ( ! $owner ) { self::reply( $chat_id, '⛔️ این دستور فقط برای مالکِ گروه است.' ); return true; }
            $target = isset( $mtn[1] ) ? $mtn[1] : '';
            if ( $target === '' && $reply_to !== '' && class_exists('GRB_GroupTools') ) {
                $target = GRB_GroupTools::sender_of( $chat_id, $reply_to );
            }
            if ( $target === '' ) $target = $sender_id;
            $report = class_exists('GRB_Rubino')
                ? GRB_Rubino::debug_group_name( $chat_id, $target )
                : 'کلاسِ سلف در دسترس نیست.';
            self::reply( $chat_id, $report );
            return true;
        }
        if ( $text === 'راهنما' )   { self::reply( $chat_id, self::help_text() ); return true; }
        if ( $text === 'قوانین' )   { self::reply( $chat_id, GRB_GroupTools::rules_text( $chat_id ) ); return true; }
        if ( $text === 'وضعیت' )    { self::cmd_status( $group, $sender_id ); return true; }

        /* ── XP و رتبه‌بندی (همه) ── */
        if ( $text === 'امتیاز من' ) { self::reply( $chat_id, GRB_GroupEngage::my_rank_text( $chat_id, $sender_id ) ); return true; }
        if ( preg_match('/^برترین(?:‌|\s)?ها(?:\s+(روز|هفته|ماه))?$/u', $text, $m) ) {
            $map = [ 'روز' => 'day', 'هفته' => 'week', 'ماه' => 'month' ];
            self::reply( $chat_id, GRB_GroupEngage::leaderboard_text( $chat_id, $map[ $m[1] ?? '' ] ?? 'all' ) );
            return true;
        }

        /* ── تعاملی (همه) ── */
        if ( $text === 'شرکت' ) { self::reply( $chat_id, GRB_GroupEngage::lottery_join( $chat_id, $sender_id ) ); return true; }
        if ( preg_match('/^پیشنهاد\s+(.+)$/us', $text, $m) ) {
            self::reply( $chat_id, GRB_GroupEngage::add_suggestion( $chat_id, $sender_id, trim($m[1]) ) );
            return true;
        }
        if ( preg_match('~^تولد من\s+([0-9۰-۹]{1,2}\s*/\s*[0-9۰-۹]{1,2})$~u', $text, $m) ) {
            $d  = str_replace( ' ', '', GRB_GroupAntiSpam::normalize_digits( $m[1] ) );
            $ok = GRB_GroupMembers::set_birthday( $chat_id, $sender_id, $d );
            self::reply( $chat_id, $ok ? "🎂 تاریخ تولد شما ثبت شد: {$d}" : "❌ فرمت تاریخ درست نیست. مثال: تولد من 03/21" );
            return true;
        }

        /* ── هوش مصنوعی (همه؛ گِیت داخلی ai_enabled) ── */
        if ( $text === 'خلاصه' && $reply_to !== '' ) {
            $body = GRB_GroupTools::text_of( $chat_id, $reply_to );
            self::reply( $chat_id, $body !== '' ? GRB_GroupAI::summarize( $body ) : "❌ متن پیام ریپلای‌شده در دسترس نیست." );
            return true;
        }
        if ( $text === 'ترجمه' && $reply_to !== '' ) {
            $body = GRB_GroupTools::text_of( $chat_id, $reply_to );
            self::reply( $chat_id, $body !== '' ? GRB_GroupAI::translate( $body ) : "❌ متن پیام ریپلای‌شده در دسترس نیست." );
            return true;
        }
        if ( preg_match('/^ترجمه\s+(.+)$/us', $text, $m) ) { self::reply( $chat_id, GRB_GroupAI::translate( trim($m[1]) ) ); return true; }
        if ( preg_match('/^کپشن\s+(.+)$/us', $text, $m) )  { self::reply( $chat_id, GRB_GroupAI::caption( trim($m[1]) ) ); return true; }
        if ( $text === 'زبان' && $reply_to !== '' ) {
            $body = GRB_GroupTools::text_of( $chat_id, $reply_to );
            self::reply( $chat_id, $body !== '' ? GRB_GroupAI::detect_language( $body ) : "❌ متن پیام ریپلای‌شده در دسترس نیست." );
            return true;
        }
        if ( preg_match('/^زبان\s+(.+)$/us', $text, $m) )  { self::reply( $chat_id, GRB_GroupAI::detect_language( trim($m[1]) ) ); return true; }
        if ( $text === 'لیست سوالات' || $text === 'لیست سؤالات' ) { self::reply( $chat_id, GRB_GroupAI::faq_text( $chat_id ) ); return true; }

        /* ── ساختِ گیف از متن (همه؛ گِیتِ gif_enabled + کول‌داون داخلِ هندلر) ── */
        if ( class_exists('GRB_GroupGif') && preg_match('/^(?:گیف|ساخت گیف|گیف ساز)(?:\s+(.+))?$/us', $text, $m) ) {
            $arg = trim( $m[1] ?? '' );
            if ( $arg === '' && $reply_to !== '' && class_exists('GRB_GroupTools') ) {
                $arg = GRB_GroupTools::text_of( $chat_id, $reply_to );
            }
            GRB_GroupGif::handle( $chat_id, $sender_id, $arg, $message_id );
            return true;
        }

        /* از اینجا به بعد همه‌ی دستورات نیاز به سطح ادمین/مالک دارند */

        /* ── مدیریت کاربران (ادمین+) ── */
        if ( preg_match('/^بن(?:\s+(.*))?$/us', $text, $m) ) {
            [ $target, $rest ] = self::resolve_cmd_target( $chat_id, trim($m[1] ?? ''), $reply_to );
            if ( $target === '' && ! $privileged ) return false; // جمله‌ی عادی (مثل «بن بست»)
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            if ( $target === '' ) { self::reply( $chat_id, "❌ هدف مشخص نیست. روی پیام کاربر ریپلای کنید یا شناسه بدهید:\nبن <شناسه> [مدت] [دلیل]" ); return true; }
            if ( self::is_admin_or_owner( $group, $target ) ) { self::reply( $chat_id, GRB_GroupTexts::get( $chat_id, 'err_admin_protected' ) ); return true; }
            [ $minutes, $reason ] = self::extract_duration( $rest );
            $reason = $reason !== '' ? $reason : 'بدون دلیل';
            GRB_GroupModeration::restrict( $chat_id, $target, 'ban', $minutes, $reason, $sender_id );
            self::reply( $chat_id, GRB_GroupTexts::get( $chat_id, 'ban_ok', [ 'duration' => GRB_GroupModeration::human_duration( $minutes ), 'reason' => $reason ] ) );
            return true;
        }
        if ( preg_match('/^(?:حذف بن|آنبن)(?:\s+(.*))?$/us', $text, $m) ) {
            [ $target ] = self::resolve_cmd_target( $chat_id, trim($m[1] ?? ''), $reply_to );
            if ( $target === '' && ! $privileged ) return false;
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            if ( $target === '' ) { self::reply( $chat_id, GRB_GroupTexts::get( $chat_id, 'err_no_target' ) ); return true; }
            $ok = GRB_GroupModeration::lift( $chat_id, $target, 'ban', $sender_id );
            self::reply( $chat_id, $ok ? GRB_GroupTexts::get( $chat_id, 'unban_ok' ) : "ℹ️ این کاربر بن فعالی ندارد." );
            return true;
        }
        if ( preg_match('/^سکوت(?:\s+(.*))?$/us', $text, $m) ) {
            [ $target, $rest ] = self::resolve_cmd_target( $chat_id, trim($m[1] ?? ''), $reply_to );
            if ( $target === '' && ! $privileged ) return false;
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            if ( $target === '' ) { self::reply( $chat_id, "❌ هدف مشخص نیست. مثال:\nسکوت <شناسه> 30 دقیقه [دلیل] (یا روی پیام ریپلای کنید)" ); return true; }
            if ( self::is_admin_or_owner( $group, $target ) ) { self::reply( $chat_id, GRB_GroupTexts::get( $chat_id, 'err_admin_protected' ) ); return true; }
            [ $minutes, $reason ] = self::extract_duration( $rest );
            if ( $minutes <= 0 ) $minutes = (int) GRB_GroupSettings::get( $chat_id, 'warn_mute_minutes', 60 );
            $reason = $reason !== '' ? $reason : 'بدون دلیل';
            GRB_GroupModeration::restrict( $chat_id, $target, 'mute', $minutes, $reason, $sender_id );
            self::reply( $chat_id, GRB_GroupTexts::get( $chat_id, 'mute_ok', [ 'duration' => GRB_GroupModeration::human_duration( $minutes ), 'reason' => $reason ] ) );
            return true;
        }
        if ( preg_match('/^حذف سکوت(?:\s+(.*))?$/us', $text, $m) ) {
            [ $target ] = self::resolve_cmd_target( $chat_id, trim($m[1] ?? ''), $reply_to );
            if ( $target === '' && ! $privileged ) return false;
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            if ( $target === '' ) { self::reply( $chat_id, GRB_GroupTexts::get( $chat_id, 'err_no_target' ) ); return true; }
            $ok = GRB_GroupModeration::lift( $chat_id, $target, 'mute', $sender_id );
            self::reply( $chat_id, $ok ? GRB_GroupTexts::get( $chat_id, 'unmute_ok' ) : "ℹ️ این کاربر سکوت فعالی ندارد." );
            return true;
        }
        if ( preg_match('/^اخطار(?:\s+(.*))?$/us', $text, $m) ) {
            [ $target, $reason ] = self::resolve_cmd_target( $chat_id, trim($m[1] ?? ''), $reply_to );
            if ( $target === '' && ! $privileged ) return false;
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            if ( $target === '' ) { self::reply( $chat_id, "❌ هدف مشخص نیست. روی پیام کاربر ریپلای کنید یا:\nاخطار <شناسه> [دلیل]" ); return true; }
            if ( self::is_admin_or_owner( $group, $target ) ) { self::reply( $chat_id, GRB_GroupTexts::get( $chat_id, 'err_admin_protected' ) ); return true; }
            $reason = $reason !== '' ? $reason : 'بدون دلیل';
            self::send_warn( $chat_id, $target, GRB_GroupModeration::warn( $chat_id, $target, $reason, $sender_id ) );
            return true;
        }
        if ( preg_match('/^حذف اخطار(?:\s+(.*))?$/us', $text, $m) ) {
            [ $target ] = self::resolve_cmd_target( $chat_id, trim($m[1] ?? ''), $reply_to );
            if ( $target === '' && ! $privileged ) return false;
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            if ( $target === '' ) { self::reply( $chat_id, GRB_GroupTexts::get( $chat_id, 'err_no_target' ) ); return true; }
            $ok = GRB_GroupModeration::remove_last_warn( $chat_id, $target, $sender_id );
            self::reply( $chat_id, $ok ? GRB_GroupTexts::get( $chat_id, 'warn_removed_ok' ) : "ℹ️ این کاربر اخطاری ندارد." );
            return true;
        }
        if ( preg_match('/^سوابق(?:\s+(.*))?$/us', $text, $m) ) {
            [ $target ] = self::resolve_cmd_target( $chat_id, trim($m[1] ?? ''), $reply_to );
            if ( $target === '' && ! $privileged ) return false;
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            if ( $target === '' ) { self::reply( $chat_id, GRB_GroupTexts::get( $chat_id, 'err_no_target' ) ); return true; }
            self::reply( $chat_id, GRB_GroupModeration::history_text( $chat_id, $target ) );
            return true;
        }
        if ( $text === 'لیست بن' ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, self::restricted_list_text( $chat_id ) );
            return true;
        }
        if ( $text === 'لغو عملیات' ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupModeration::undo_last( $chat_id, $sender_id ) );
            return true;
        }

        /* ── کلمات ممنوعه (ادمین+) ── */
        if ( preg_match('/^افزودن کلمه\s+(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            $ok = GRB_GroupAntiSpam::add_word( $chat_id, trim($m[1]) );
            self::reply( $chat_id, $ok ? "✅ کلمه به فهرست ممنوعه‌ها اضافه شد." : "ℹ️ این کلمه از قبل در فهرست هست." );
            return true;
        }
        if ( preg_match('/^حذف کلمه\s+(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            $ok = GRB_GroupAntiSpam::remove_word( $chat_id, trim($m[1]) );
            self::reply( $chat_id, $ok ? "✅ کلمه از فهرست حذف شد." : "❌ این کلمه در فهرست نبود." );
            return true;
        }
        if ( $text === 'لیست کلمات' ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupAntiSpam::list_words_text( $chat_id ) );
            return true;
        }

        /* ── خوشامد/خروج/قوانین (ادمین+) ── */
        if ( preg_match('/^تنظیم خوشامد\s+(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            GRB_GroupSettings::set( $chat_id, 'welcome_text', trim($m[1]) );
            GRB_GroupSettings::toggle( $chat_id, 'welcome_enabled', true );
            self::reply( $chat_id, "✅ پیام خوشامد ثبت و فعال شد.\nمتغیرها: {name} {group} {count}" );
            return true;
        }
        if ( preg_match('/^تنظیم پیام خروج\s+(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            GRB_GroupSettings::set( $chat_id, 'leave_text', trim($m[1]) );
            GRB_GroupSettings::toggle( $chat_id, 'leave_enabled', true );
            self::reply( $chat_id, "✅ پیام خروج ثبت و فعال شد. متغیر: {name}" );
            return true;
        }
        if ( preg_match('/^تنظیم قوانین\s+(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            GRB_GroupTools::set_rules( $chat_id, $m[1] );
            self::reply( $chat_id, "✅ قوانین گروه ثبت شد. برای نمایش: «قوانین»" );
            return true;
        }

        /* ── ابزارهای مدیریتی (ادمین+) ── */
        if ( preg_match('/^پاکسازی\s+([0-9۰-۹]+)$/u', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            $n = (int) GRB_GroupAntiSpam::normalize_digits( $m[1] );
            self::reply( $chat_id, GRB_GroupTools::purge( $chat_id, $n, $sender_id ) );
            return true;
        }
        if ( $text === 'پین' ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            if ( $reply_to === '' ) { self::reply( $chat_id, "❌ روی پیام موردنظر ریپلای کنید و «پین» بفرستید." ); return true; }
            self::reply( $chat_id, GRB_GroupTools::pin( $chat_id, $reply_to ) );
            return true;
        }
        if ( $text === 'حذف پین' ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupTools::unpin( $chat_id ) );
            return true;
        }
        if ( preg_match('/^ساعت سکوت\s+(.+)$/u', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupTools::set_quiet_hours( $chat_id, trim($m[1]) ) );
            return true;
        }
        if ( $text === 'حذف ساعت سکوت' ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            GRB_GroupSettings::toggle( $chat_id, 'quiet_enabled', false );
            self::reply( $chat_id, "✅ ساعت سکوت غیرفعال شد." );
            return true;
        }
        if ( preg_match('/^پاسخ خودکار\s+(.+?)\s*=\s*(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupTools::add_autoreply( $chat_id, trim($m[1]), trim($m[2]) ) );
            return true;
        }
        if ( preg_match('/^حذف پاسخ\s+(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupTools::remove_autoreply( $chat_id, trim($m[1]) ) );
            return true;
        }
        if ( $text === 'لیست پاسخ‌ها' || $text === 'لیست پاسخ ها' ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupTools::autoreplies_text( $chat_id ) );
            return true;
        }
        if ( preg_match('/^زمانبندی\s+([0-9۰-۹]+)\s+(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            $min = (int) GRB_GroupAntiSpam::normalize_digits( $m[1] );
            self::reply( $chat_id, GRB_GroupTools::schedule_message( $chat_id, $min, trim($m[2]) ) );
            return true;
        }

        /* ── آمار و اعضا (ادمین+) ── */
        if ( $text === 'آمار' ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupEngage::stats_text( $chat_id ) );
            return true;
        }
        if ( $text === 'کاربران غیرفعال' ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupMembers::inactive_text( $chat_id ) );
            return true;
        }
        if ( $text === 'گزارش‌ها' || $text === 'گزارش ها' ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupLogs::recent_text( $chat_id ) );
            return true;
        }
        if ( preg_match('/^نظرسنجی\s+(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupEngage::create_poll( $chat_id, trim($m[1]) ) );
            return true;
        }
        if ( $text === 'لیست پیشنهادها' ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupEngage::suggestions_text( $chat_id ) );
            return true;
        }
        if ( preg_match('/^قرعه(?:‌|\s)?کشی شروع\s+(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupEngage::lottery_start( $chat_id, trim($m[1]) ) );
            return true;
        }
        if ( preg_match('/^قرعه(?:‌|\s)?کشی پایان$/u', $text) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupEngage::lottery_finish( $chat_id ) );
            return true;
        }
        if ( preg_match('/^تنظیم لقب\s+(.*)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            [ $target, $title ] = self::resolve_cmd_target( $chat_id, trim($m[1]), $reply_to );
            if ( $target === '' || $title === '' ) { self::reply( $chat_id, "❌ مثال: تنظیم لقب <شناسه> قهرمان گروه (یا ریپلای + لقب)" ); return true; }
            GRB_GroupEngage::set_title( $chat_id, $target, $title );
            self::reply( $chat_id, GRB_GroupTexts::get( $chat_id, 'nickname_ok', [ 'title' => $title ] ) );
            return true;
        }
        if ( preg_match('/^افزودن سوال\s+(.+?)\s*=\s*(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupAI::add_faq( $chat_id, trim($m[1]), trim($m[2]) ) );
            return true;
        }

        /* ── پایگاه دانش سراسری (ادمین+) ── */
        if ( $text === 'دانش' || $text === 'لیست دانش' ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupBrain::kb_text() );
            return true;
        }
        if ( preg_match('/^افزودن دانش\s+(.+?)\s*=\s*(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            $id = GRB_GroupBrain::kb_add( trim($m[1]), trim($m[2]), 'admin', $chat_id );
            self::reply( $chat_id, $id ? "🧠 دانش #{$id} ثبت شد و در همه‌ی گروه‌ها استفاده می‌شود." : "❌ سؤال یا پاسخ نامعتبر است." );
            return true;
        }
        if ( preg_match('/^حذف دانش\s+#?([0-9۰-۹]+)$/u', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            $ok = GRB_GroupBrain::kb_delete( (int) GRB_GroupAntiSpam::normalize_digits( $m[1] ) );
            self::reply( $chat_id, $ok ? "✅ دانش حذف شد." : "❌ شماره‌ی دانش پیدا نشد." );
            return true;
        }
        if ( preg_match('/^جستجو دانش\s+(.+)$/us', $text, $m) ) {
            if ( ! $privileged ) { self::reply( $chat_id, $deny_admin ); return true; }
            self::reply( $chat_id, GRB_GroupBrain::kb_text( trim($m[1]) ) );
            return true;
        }
        if ( $text === 'فراموش کن' ) {
            if ( ! $owner ) { self::reply( $chat_id, $deny_owner ); return true; }
            $n = GRB_GroupBrain::forget_group( $chat_id );
            self::reply( $chat_id, "🧹 {$n} مورد از داده‌های یادگرفته‌شده‌ی این گروه (اصطلاحات + دانش‌های خودکار) پاک شد.\nدانش‌های ثبت‌شده توسط مدیران دست‌نخورده ماندند." );
            return true;
        }

        /* ── تنظیمات حرفه‌ای (فقط مالک) ── */
        if ( $text === 'تنظیمات' ) {
            if ( ! $owner ) { self::reply( $chat_id, $deny_owner ); return true; }
            self::reply( $chat_id, GRB_GroupSettings::status_text( $chat_id ) );
            return true;
        }
        if ( $text === 'پشتیبان‌گیری' || $text === 'پشتیبان گیری' ) {
            if ( ! $owner ) { self::reply( $chat_id, $deny_owner ); return true; }
            self::reply( $chat_id, "💾 کد پشتیبان تنظیمات گروه (برای بازیابی، آن را با دستور «بازیابی» بفرستید):\n\n" . GRB_GroupSettings::export( $chat_id ) );
            return true;
        }
        if ( preg_match('/^بازیابی\s+(GRBGS:\S+)$/u', $text, $m) ) {
            if ( ! $owner ) { self::reply( $chat_id, $deny_owner ); return true; }
            $ok = GRB_GroupSettings::import( $chat_id, $m[1] );
            self::reply( $chat_id, $ok ? "✅ تنظیمات با موفقیت بازیابی شد." : "❌ کد پشتیبان نامعتبر است." );
            return true;
        }
        if ( preg_match('/^انتقال تنظیمات\s+(g0\S+)$/u', $text, $m) ) {
            if ( ! $owner ) { self::reply( $chat_id, $deny_owner ); return true; }
            $dest = self::get_group( $m[1] );
            if ( ! $dest || ! self::is_owner( $dest, $sender_id ) ) {
                self::reply( $chat_id, "⛔️ گروه مقصد یافت نشد یا شما مالک آن نیستید." );
                return true;
            }
            $ok = GRB_GroupSettings::copy_to( $chat_id, $m[1] );
            self::reply( $chat_id, $ok ? "✅ تنظیمات به گروه مقصد منتقل شد." : "❌ انتقال انجام نشد." );
            return true;
        }
        if ( preg_match('/^تنظیم گروه گزارش\s+(\S+)$/u', $text, $m) ) {
            if ( ! $owner ) { self::reply( $chat_id, $deny_owner ); return true; }
            GRB_GroupSettings::set( $chat_id, 'log_chat', $m[1] );
            GRB_GroupSettings::toggle( $chat_id, 'log_enabled', true );
            self::reply( $chat_id, "✅ گزارش‌های زنده به این چت ارسال می‌شوند: {$m[1]}" );
            return true;
        }

        /* ── تنظیمات با زبان طبیعی (فقط مالک) — «ضد لینک فعال شود» ── */
        if ( $owner && GRB_GroupSettings::is_on( $chat_id, 'nl_settings' ) ) {
            $nl = GRB_GroupSettings::try_natural_language( $chat_id, $text );
            if ( $nl !== null ) { self::reply( $chat_id, $nl ); return true; }
        }

        return false;
    }

    /** متن فهرست کاربران محدودشده */
    private static function restricted_list_text( string $chat_id ): string {
        $rows = GRB_GroupModeration::list_restricted( $chat_id );
        if ( empty( $rows ) ) return "✅ هیچ کاربر بن/سکوت‌شده‌ای وجود ندارد.";
        $out = "🚫 کاربران محدودشده\n━━━━━━━━━━━━━━\n";
        foreach ( $rows as $r ) {
            $icon = $r->rtype === 'ban' ? '🚫 بن' : '🤐 سکوت';
            $exp  = $r->expires_at ? ( 'تا ' . $r->expires_at ) : 'دائمی';
            $who  = class_exists('GRB_GroupMembers') ? GRB_GroupMembers::display_name( $chat_id, (string) $r->user_guid ) : (string) $r->user_guid;
            $out .= "{$icon} | {$who}\n⏱ {$exp}" . ( $r->reason ? " | 📝 {$r->reason}" : '' ) . "\n\n";
        }
        $out .= "برای رفع: «حذف بن <شناسه>» یا «حذف سکوت <شناسه>»";
        return $out;
    }

    /* ───────────────────────── دستورات پایه ───────────────────────── */

    private static function cmd_install( string $chat_id, string $sender_id, ?object $group ): void {
        if ( $group ) {
            self::reply( $chat_id, "✅ ربات از قبل در این گروه فعال است." );
            return;
        }
        $title = self::fetch_group_title( $chat_id );
        global $wpdb;
        $wpdb->insert( self::tbl_groups(), [
            'chat_id'      => $chat_id,
            'title'        => $title,
            'owner_guid'   => $sender_id,
            'installed_at' => current_time('mysql'),
        ], ['%s','%s','%s','%s'] );

        self::add_role( $chat_id, $sender_id, 'owner' );

        if ( class_exists('GRB_Database') ) {
            GRB_Database::log( $chat_id, 'in', 'group_install', [ 'owner' => $sender_id ] );
        }
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'admin_op', $sender_id, [ 'op' => 'install' ] );
        }

        self::reply( $chat_id,
            "🤖 ربات با موفقیت در این گروه نصب شد!\n\n"
          . "شما به‌عنوان مالک اصلی ثبت شدید.\n"
          . "برای دیدن دستورات «راهنما» را بفرستید.\n\n"
          . "⚠️ مطمئن شوید ربات را ادمین گروه با دسترسی حذف پیام کرده‌اید."
        );

        // اطلاع به ادمینِ ربات + راهنمای عضو کردنِ اکانتِ سلف برای نمایشِ نام‌ها
        self::notify_bot_admins_new_group( $chat_id, $title );
    }

    /** هنگام نصب در گروهِ جدید، به ادمین(های) ربات خبر بده و راهنمای اتصالِ سلف بده. */
    private static function notify_bot_admins_new_group( string $chat_id, string $title ): void {
        if ( ! class_exists('GRB_Stats') || ! class_exists('GRB_API') ) return;
        $admins = GRB_Stats::admin_chat_ids();
        if ( empty( $admins ) ) return;

        $self_in = false;
        if ( class_exists('GRB_Rubino') && GRB_Rubino::is_logged_in() ) {
            $self_in = GRB_Rubino::resolve_messenger_group_guid( $chat_id ) !== '';
        }

        $msg  = "🤖 ربات در یک گروهِ جدید نصب شد!\n";
        $msg .= "━━━━━━━━━━━━━━\n";
        $msg .= "📛 گروه: " . ( $title !== '' ? $title : '(بدون عنوان)' ) . "\n";
        $msg .= "🆔 {$chat_id}\n";
        $msg .= "━━━━━━━━━━━━━━\n";
        if ( $self_in ) {
            $msg .= "✅ اکانتِ سلف از قبل عضوِ این گروه است؛ نامِ اعضا نمایش داده می‌شود.";
        } else {
            $msg .= "ℹ️ برای نمایشِ نامِ اعضا، اکانتِ سلف باید عضوِ این گروه باشد.\n"
                  . "لینکِ دعوتِ گروه را داخلِ همان گروه با این دستور بفرست:\n"
                  . "«اتصال سلف <لینکِ گروه>»\n"
                  . "تا اکانتِ سلف خودکار عضو شود. (در غیرِ این صورت به‌جای نام، «کاربر عزیز» نوشته می‌شود.)";
        }
        foreach ( $admins as $a ) {
            $a = (string) $a;
            if ( $a !== '' ) GRB_API::send_message( $a, $msg );
        }
    }

    private static function cmd_toggle_lock( object $group, string $sender_id, string $col, int $val ): void {
        if ( ! self::is_owner( $group, $sender_id ) ) {
            self::reply( $group->chat_id, "⛔️ فقط مالک گروه می‌تواند قفل‌ها را تغییر دهد." );
            return;
        }
        $current = (int) $group->{$col};
        if ( $current === $val ) {
            $name = self::lock_label( $col );
            self::reply( $group->chat_id, $val ? "🔒 {$name} از قبل فعال است." : "🔓 {$name} از قبل غیرفعال است." );
            return;
        }
        self::set_lock( $group->chat_id, $col, $val );
        $name = self::lock_label( $col );
        self::reply( $group->chat_id, $val ? "🔒 {$name} فعال شد." : "🔓 {$name} غیرفعال شد." );
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $group->chat_id, 'settings', $sender_id, [ 'lock' => $col, 'value' => $val ] );
        }
    }

    private static function cmd_add_role( object $group, string $sender_id, string $identifier, string $role ): void {
        if ( ! self::is_owner( $group, $sender_id ) ) {
            self::reply( $group->chat_id, "⛔️ فقط مالک گروه می‌تواند نقش اضافه کند." );
            return;
        }
        $target = self::resolve_target_guid( $identifier );
        if ( $target === '' ) {
            self::reply( $group->chat_id, "❌ کاربر یافت نشد." );
            return;
        }
        if ( self::has_role( $group->chat_id, $target, $role ) ) {
            self::reply( $group->chat_id, $role === 'owner' ? "ℹ️ این کاربر از قبل مالک است." : "ℹ️ این کاربر از قبل ادمین است." );
            return;
        }
        self::add_role( $group->chat_id, $target, $role );
        self::reply( $group->chat_id, $role === 'owner' ? "👑 مالک جدید اضافه شد." : "🛡 ادمین جدید اضافه شد." );
        self::notify_owner( $group->chat_id, ( $role === 'owner' ? "👑 یک مالکِ جدید اضافه شد: " : "🛡 یک ادمینِ جدید اضافه شد: " ) . substr( $target, 0, 18 ) );
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $group->chat_id, 'admin_op', $sender_id, [ 'op' => 'add_role', 'role' => $role, 'target' => $target ] );
        }
    }

    private static function cmd_remove_role( object $group, string $sender_id, string $identifier, string $role ): void {
        if ( ! self::is_owner( $group, $sender_id ) ) {
            self::reply( $group->chat_id, "⛔️ فقط مالک گروه می‌تواند نقش حذف کند." );
            return;
        }
        $target = self::resolve_target_guid( $identifier );
        if ( $target === '' ) {
            self::reply( $group->chat_id, "❌ کاربر یافت نشد." );
            return;
        }
        if ( $role === 'owner' && self::is_primary_owner( $group, $target ) ) {
            self::reply( $group->chat_id, "⛔️ مالک اصلی گروه قابل حذف نیست." );
            return;
        }
        if ( ! self::has_role( $group->chat_id, $target, $role ) ) {
            self::reply( $group->chat_id, $role === 'owner' ? "ℹ️ این کاربر مالک نیست." : "ℹ️ این کاربر ادمین نیست." );
            return;
        }
        if ( self::remove_role( $group->chat_id, $target, $role ) ) {
            self::reply( $group->chat_id, $role === 'owner' ? "✅ مالک حذف شد." : "✅ ادمین حذف شد." );
            if ( class_exists('GRB_GroupLogs') ) {
                GRB_GroupLogs::add( $group->chat_id, 'admin_op', $sender_id, [ 'op' => 'remove_role', 'role' => $role, 'target' => $target ] );
            }
        } else {
            self::reply( $group->chat_id, "❌ خطا در حذف نقش." );
        }
    }

    private static function cmd_status( object $group, string $sender_id ): void {
        if ( ! self::is_admin_or_owner( $group, $sender_id ) ) {
            self::reply( $group->chat_id, "⛔️ فقط مالک یا ادمین می‌تواند وضعیت را ببیند." );
            return;
        }
        $on  = '✅ فعال';
        $off = '❌ غیرفعال';
        $owners = self::list_roles( $group->chat_id, 'owner' );
        $admins = self::list_roles( $group->chat_id, 'admin' );

        $primary = (string) $group->owner_guid;
        $extra_owners = array_values( array_filter( $owners, function( $g ) use ( $primary ) { return $g !== $primary; } ) );

        $owner_line = $primary !== '' ? $primary : 'نامشخص';
        $extra_txt  = $extra_owners ? implode( "\n", $extra_owners ) : '—';
        $admin_txt  = $admins ? implode( "\n", $admins ) : '—';

        $msg  = "📊 وضعیت گروه\n";
        $msg .= "━━━━━━━━━━━━━━\n";
        $msg .= "🔗 قفل لینک: "    . ( (int)$group->link_lock     ? $on : $off ) . "\n";
        $msg .= "🆔 قفل یوزرنیم: " . ( (int)$group->username_lock ? $on : $off ) . "\n";
        $msg .= "↪️ قفل فروارد: "  . ( (int)$group->forward_lock  ? $on : $off ) . "\n";
        $msg .= "━━━━━━━━━━━━━━\n";
        $msg .= "👑 مالک اصلی:\n{$owner_line}\n\n";
        $msg .= "👑 مالک‌های دیگر:\n{$extra_txt}\n\n";
        $msg .= "🛡 ادمین‌ها:\n{$admin_txt}\n\n";
        $msg .= "برای دیدن تنظیمات حرفه‌ای: «تنظیمات»";
        self::reply( $group->chat_id, $msg );
    }

    /* ───────────────────────── سرگرمی ───────────────────────── */

    private static function cmd_joke( string $chat_id ): void {
        $joke = '';
        $res = wp_remote_get( 'https://shython-apis.liara.run/joke/random', [ 'timeout' => 8 ] );
        if ( ! is_wp_error( $res ) ) {
            $data = json_decode( wp_remote_retrieve_body( $res ), true );
            if ( is_array( $data ) && ! empty( $data['text'] ) ) {
                $joke = (string) $data['text'];
            }
        }
        if ( $joke === '' ) {
            $jokes = [
                'به یارو میگن چرا انقدر آروم رانندگی می‌کنی؟ میگه آخه بنزین گرونه، می‌ترسم زود تموم شه!',
                'معلم: جمع دو و دو چند می‌شه؟ شاگرد: همون چهارتایی که دیروز گفتید آقا، عوض که نشده!',
                'دکتر گفت روزی سه لیتر آب بخور؛ حالا مثل ماهی شدم فقط شنا بلد نیستم!',
                'به دوستم گفتم بیا بریم ورزش؛ گفت باشه فردا. الان سه ساله که فرداست!',
                'یارو رفته بانک وام بگیره، بانک ازش ضامن خواست؛ ضامنش اومد اونم وام خواست!',
            ];
            $joke = $jokes[ array_rand( $jokes ) ];
        }
        self::reply( $chat_id, "😂 {$joke}" );
    }

    private static function cmd_challenge( string $chat_id, string $reply_to = '' ): void {
        $q = self::questions();
        $item = $q[ array_rand( $q ) ];
        $body = [
            'chat_id'              => $chat_id,
            'question'             => $item['q'],
            'options'              => $item['o'],
            'type'                 => 'Quiz',
            'correct_option_index' => (int) $item['c'],
            'is_anonymous'         => false,
            'disable_notification' => false,
        ];
        if ( $reply_to !== '' ) {
            $body['reply_to_message_id'] = $reply_to;
        }
        $res = GRB_API::send_raw( 'sendPoll', $body );
        if ( empty( $res['ok'] ) ) {
            unset( $body['reply_to_message_id'] );
            GRB_API::send_raw( 'sendPoll', $body );
        }
    }

    private static function questions(): array {
        return [
            [ 'q' => 'پایتخت ایران کدام است؟',            'o' => ['تهران','اصفهان','شیراز','مشهد'],        'c' => 0 ],
            [ 'q' => 'بلندترین قله ایران کدام است؟',       'o' => ['دماوند','سبلان','علم‌کوه','تفتان'],      'c' => 0 ],
            [ 'q' => 'حاصل ۷ × ۸ چند است؟',               'o' => ['54','56','58','64'],                    'c' => 1 ],
            [ 'q' => 'بزرگ‌ترین سیاره منظومه شمسی؟',       'o' => ['زمین','مشتری','زحل','مریخ'],            'c' => 1 ],
            [ 'q' => 'کدام دریا شورترین است؟',             'o' => ['دریای خزر','دریای سرخ','بحرالمیت','دریای سیاه'], 'c' => 2 ],
            [ 'q' => 'سراینده شاهنامه کیست؟',              'o' => ['حافظ','سعدی','فردوسی','مولوی'],          'c' => 2 ],
            [ 'q' => 'آب در چند درجه می‌جوشد؟ (سطح دریا)', 'o' => ['90','100','110','120'],                 'c' => 1 ],
            [ 'q' => 'کوچک‌ترین عدد اول کدام است؟',        'o' => ['0','1','2','3'],                        'c' => 2 ],
        ];
    }

    private static function random_response(): string {
        $r = [
            'سلام! چی از من می‌خوای؟ 😄',
            'جونم؟ اینجام، گوش می‌دم! 👂',
            'بله بله! بگو ببینم چیکار کنم 😎',
            'قربونت، در خدمتم 😉',
            'ماموریت چیه رئیس؟ 💼',
            'آماده‌ام، بگو! 💪',
        ];
        return $r[ array_rand( $r ) ];
    }

    /* ───────────────────────── دستور ادمینِ افزونه (چت خصوصی) ───────────────────────── */

    public static function maybe_admin_command( string $chat_id, string $text, string $sender_id ): bool {
        if ( ! self::is_enabled() ) return false;
        if ( strpos( $text, '/gcast' ) !== 0 ) return false;

        if ( ! class_exists('GRB_Stats') || ! GRB_Stats::is_admin( $chat_id ) ) {
            self::reply( $chat_id, "⛔️ این دستور فقط برای ادمین است." );
            return true;
        }

        $payload = trim( substr( $text, strlen('/gcast') ) );
        if ( $payload === '' ) {
            self::reply( $chat_id, "نحوه استفاده:\n/gcast متن پیام شما" );
            return true;
        }

        global $wpdb;
        $group_ids = $wpdb->get_col( "SELECT chat_id FROM " . self::tbl_groups() );
        if ( empty( $group_ids ) ) {
            self::reply( $chat_id, "هیچ گروهی برای ارسال یافت نشد." );
            return true;
        }

        $sent = 0; $failed = 0;
        foreach ( $group_ids as $gid ) {
            $r = GRB_API::send_message_no_keypad( $gid, $payload );
            if ( ! empty( $r['ok'] ) ) $sent++; else $failed++;
        }

        self::reply( $chat_id, "📢 ارسال شد.\n✅ موفق: {$sent}\n❌ ناموفق: {$failed}" );
        if ( class_exists('GRB_Database') ) {
            GRB_Database::log( $chat_id, 'out', 'group_gcast', [ 'sent' => $sent, 'failed' => $failed ] );
        }
        return true;
    }

    /* ───────────────────────── ابزارها ───────────────────────── */

    private static function lock_label( string $col ): string {
        switch ( $col ) {
            case 'link_lock':     return 'قفل لینک';
            case 'username_lock': return 'قفل یوزرنیم';
            case 'forward_lock':  return 'قفل فروارد';
            default:              return 'قفل';
        }
    }

    private static function fetch_group_title( string $chat_id ): string {
        if ( ! class_exists('GRB_API') ) return '';
        $res = GRB_API::send_raw( 'getChat', [ 'chat_id' => $chat_id ] );
        if ( ! empty( $res['ok'] ) && is_array( $res['data'] ) ) {
            $chat = $res['data']['chat'] ?? $res['data'];
            $title = $chat['title'] ?? ( $chat['group']['group_title'] ?? '' );
            if ( $title ) return mb_substr( (string) $title, 0, 255 );
        }
        return '';
    }

    private static function help_text(): string {
        return
            "📖 راهنمای مدیریت حرفه‌ای گروه\n"
          . "━━━━━━━━━━━━━━━━━━━━\n"
          . "👮 مدیریت کاربران (ادمین — با ریپلای یا شناسه):\n"
          . "• بن [مدت] [دلیل] / حذف بن\n"
          . "• سکوت [مدت] [دلیل] / حذف سکوت\n"
          . "• اخطار [دلیل] / حذف اخطار\n"
          . "• سوابق — سوابق تخلفات (در همه گروه‌ها)\n"
          . "• لیست بن / لغو عملیات (بازگردانی آخرین اقدام)\n\n"
          . "🛡 ضداسپم:\n"
          . "• افزودن کلمه <متن> / حذف کلمه <متن> / لیست کلمات\n"
          . "• قفل لینک/یوزرنیم/فروارد (+ باز کردن …)\n"
          . "• بقیه‌ی قفل‌ها (عکس، ویدیو، فایل، استیکر و…) از «تنظیمات» یا با زبان طبیعی\n\n"
          . "👋 اعضای جدید:\n"
          . "• تنظیم خوشامد <متن> — متغیرها: {name} {group} {count}\n"
          . "• تنظیم پیام خروج <متن>\n"
          . "• تنظیم قوانین <متن> / قوانین\n"
          . "• کپچا و قوانین خودکار: از «تنظیمات»\n\n"
          . "🧰 ابزارها (ادمین):\n"
          . "• پاکسازی <تعداد> / پین (ریپلای) / حذف پین\n"
          . "• ساعت سکوت 23-7 / حذف ساعت سکوت\n"
          . "• پاسخ خودکار <کلید> = <جواب> / حذف پاسخ <کلید> / لیست پاسخ‌ها\n"
          . "• زمانبندی <دقیقه> <متن>\n\n"
          . "🏆 امتیاز و آمار:\n"
          . "• امتیاز من / برترین‌ها [روز|هفته|ماه]\n"
          . "• تنظیم لقب (ادمین) / آمار (ادمین) / کاربران غیرفعال (ادمین)\n\n"
          . "🎯 تعاملی:\n"
          . "• نظرسنجی سؤال | گزینه۱ | گزینه۲ (ادمین)\n"
          . "• پیشنهاد <متن> / لیست پیشنهادها (ادمین)\n"
          . "• قرعه‌کشی شروع <جایزه> / شرکت / قرعه‌کشی پایان\n"
          . "• تولد من 03/21\n\n"
          . "🤖 هوش مصنوعی:\n"
          . "• ریپلای روی پیام ربات یا منشن @ربات → پاسخ خودکار (با جستجوی وب)\n"
          . "• پیام + «*» در انتها → پاسخ هوشمند\n"
          . "• خلاصه (ریپلای) / ترجمه / کپشن <موضوع> / زبان\n"
          . "• افزودن سوال <سؤال> = <پاسخ> (ادمین) / لیست سوالات\n\n"
          . "🧠 پایگاه دانش (سراسری — ادمین):\n"
          . "• دانش — نمایش دانش‌ها\n"
          . "• افزودن دانش <سؤال> = <پاسخ> / حذف دانش <شماره>\n"
          . "• جستجو دانش <متن> / فراموش کن (مالک — پاک‌کردن یادگیری گروه)\n\n"
          . "⬇️ دانلودر روبینو در گروه:\n"
          . "• لینک پست/پیج روبینو + کلمه «دانلود»\n\n"
          . "🎬 ساختِ گیف از متن (همه):\n"
          . "• گیف <متن> — ساختِ گیفِ متحرک با همان متن (مثال: گیف خوبی)\n"
          . "• روی یک پیام ریپلای کن و «گیف» بفرست\n"
          . "• گیف روشن / گیف خاموش (مدیر)\n\n"
          . "⚙️ تنظیمات (مالک):\n"
          . "• تنظیمات — نمایش همه‌ی قابلیت‌ها\n"
          . "• تغییر با زبان طبیعی: «ضد لینک فعال شود»\n"
          . "• پشتیبان‌گیری / بازیابی <کد> / انتقال تنظیمات <شناسه گروه>\n"
          . "• گزارش‌ها / تنظیم گروه گزارش <شناسه>\n\n"
          . "👑 دسترسی (مالک):\n"
          . "• افزودن/حذف مالک <شناسه> • افزودن/حذف ادمین <شناسه>\n"
          . "• وضعیت / شناسه من\n\n"
          . "🎮 سرگرمی: جوک / چالش\n\n"
          . "برای فعال‌سازی، یک مالک باید «نصب» را بفرستد و ربات را ادمین گروه (با دسترسی حذف پیام) کند.";
    }
}
