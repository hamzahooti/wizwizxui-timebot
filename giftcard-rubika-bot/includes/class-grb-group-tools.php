<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupTools — ابزارهای مدیریتی
 *
 * • ثبت و نمایش قوانین گروه
 * • پین پیام (با ریپلای)
 * • پاکسازی پیام‌های اخیر («پاکسازی ۵۰»)
 * • پیام زمان‌بندی‌شده («زمانبندی ۳۰ متن…» = ارسال بعد از ۳۰ دقیقه)
 * • پاسخ‌های خودکار («پاسخ خودکار سلام = علیک سلام!»)
 * • قفل گروه در ساعات مشخص (ساعت سکوت) + حالت فقط مدیران
 *
 * (ارسال همگانی به همه‌ی گروه‌ها از قبل با /gcast موجود است.)
 */
class GRB_GroupTools {

    const HOOK_SCHEDULED = 'grb_gm_scheduled_send';

    private static function tbl_msgs(): string { global $wpdb; return $wpdb->prefix . 'grb_group_messages'; }

    /* ───────────────────────── بافر پیام‌ها ───────────────────────── */

    /** ثبت هر پیام برای: پاکسازی، resolve کردن ریپلای و ضد تکرار */
    public static function buffer_message( string $chat_id, string $message_id, string $sender_guid, string $text ): void {
        if ( $message_id === '' ) return;
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO " . self::tbl_msgs() . " (group_chat_id,message_id,sender_guid,text_hash,body,created_at)
             VALUES (%s,%s,%s,%s,%s,%s)",
            $chat_id, $message_id, $sender_guid,
            $text !== '' ? md5( $text ) : '',
            mb_substr( $text, 0, 2000 ),
            current_time('mysql')
        ) );
    }

    /** فرستنده‌ی پیامِ ریپلای‌شده را پیدا کن */
    public static function sender_of( string $chat_id, string $message_id ): string {
        if ( $message_id === '' ) return '';
        global $wpdb;
        return (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT sender_guid FROM " . self::tbl_msgs() . " WHERE group_chat_id=%s AND message_id=%s LIMIT 1",
            $chat_id, $message_id
        ) );
    }

    /** متنِ پیامِ ریپلای‌شده را برگردان */
    public static function text_of( string $chat_id, string $message_id ): string {
        if ( $message_id === '' ) return '';
        global $wpdb;
        return (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT body FROM " . self::tbl_msgs() . " WHERE group_chat_id=%s AND message_id=%s LIMIT 1",
            $chat_id, $message_id
        ) );
    }

    /* ───────────────────────── قوانین ───────────────────────── */

    public static function set_rules( string $chat_id, string $rules ): void {
        GRB_GroupSettings::set( $chat_id, 'rules_text', trim( $rules ) );
    }

    public static function rules_text( string $chat_id ): string {
        $rules = trim( (string) GRB_GroupSettings::get( $chat_id, 'rules_text', '' ) );
        if ( $rules === '' ) return "📜 هنوز قانونی ثبت نشده است.\nمدیران با «تنظیم قوانین <متن>» ثبت کنند.";
        return "📜 قوانین گروه\n━━━━━━━━━━━━━━\n{$rules}";
    }

    /* ───────────────────────── پین پیام ───────────────────────── */

    public static function pin( string $chat_id, string $message_id ): string {
        if ( $message_id === '' ) return "📌 برای پین، روی پیام موردنظر ریپلای کنید و «پین» بفرستید.";
        foreach ( [ 'pinMessage', 'setPinMessage' ] as $method ) {
            $r = GRB_API::send_raw( $method, [ 'chat_id' => $chat_id, 'message_id' => $message_id ] );
            if ( ! empty( $r['ok'] ) ) {
                if ( class_exists('GRB_GroupLogs') ) GRB_GroupLogs::add( $chat_id, 'pin', '', [ 'detail' => $message_id ] );
                return "📌 پیام پین شد.";
            }
        }
        return "❌ پین از طریق API ممکن نشد. مطمئن شوید ربات ادمین با دسترسی پین است.";
    }

    public static function unpin( string $chat_id ): string {
        foreach ( [ 'unpinMessage', 'unsetPinMessage' ] as $method ) {
            $r = GRB_API::send_raw( $method, [ 'chat_id' => $chat_id ] );
            if ( ! empty( $r['ok'] ) ) return "📌 پیام پین‌شده برداشته شد.";
        }
        return "❌ حذف پین از طریق API ممکن نشد.";
    }

    /* ───────────────────────── پاکسازی ───────────────────────── */

    /** حذف n پیام اخیرِ ثبت‌شده در بافر (شامل پیام‌های قدیمی) */
    public static function purge( string $chat_id, int $count, string $admin_guid ): string {
        $count = max( 1, min( 200, $count ) );
        global $wpdb;
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT id, message_id FROM " . self::tbl_msgs() . "
             WHERE group_chat_id=%s ORDER BY id DESC LIMIT %d",
            $chat_id, $count
        ) );
        if ( ! $rows ) return "🧹 پیامی برای پاکسازی در حافظه‌ی ربات نیست.";

        $deleted = 0;
        foreach ( $rows as $r ) {
            $res = GRB_API::delete_message( $chat_id, (string) $r->message_id );
            if ( ! empty( $res['ok'] ) ) $deleted++;
            $wpdb->delete( self::tbl_msgs(), [ 'id' => (int) $r->id ], ['%d'] );
        }
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'purge', $admin_guid, [ 'detail' => "حذف {$deleted} پیام", 'admin' => $admin_guid ] );
        }
        return "🧹 پاکسازی انجام شد: {$deleted} پیام حذف شد.";
    }

    /* ───────────────────────── پیام زمان‌بندی‌شده ───────────────────────── */

    public static function schedule_message( string $chat_id, int $minutes, string $text ): string {
        $minutes = max( 1, min( 7 * 1440, $minutes ) );
        $text    = trim( $text );
        if ( $text === '' ) return "⏰ نحوه استفاده:\nزمانبندی <دقیقه> <متن پیام>";
        wp_schedule_single_event( time() + $minutes * 60, self::HOOK_SCHEDULED, [ $chat_id, $text ] );
        return "⏰ پیام زمان‌بندی شد و " . GRB_GroupModeration::human_duration( $minutes ) . " دیگر ارسال می‌شود.";
    }

    /** کال‌بک کرون */
    public static function send_scheduled( string $chat_id = '', string $text = '' ): void {
        if ( $chat_id === '' || $text === '' || ! class_exists('GRB_API') ) return;
        GRB_API::send_message_no_keypad( $chat_id, "⏰ {$text}" );
    }

    /* ───────────────────────── پاسخ خودکار ───────────────────────── */

    public static function add_autoreply( string $chat_id, string $key, string $answer ): string {
        $key = trim( $key ); $answer = trim( $answer );
        if ( $key === '' || $answer === '' ) return "💬 نحوه استفاده:\nپاسخ خودکار <کلید> = <پاسخ>";
        $rep = (array) GRB_GroupSettings::get( $chat_id, 'auto_replies', [] );
        $rep[ mb_substr( $key, 0, 60 ) ] = mb_substr( $answer, 0, 1000 );
        GRB_GroupSettings::set( $chat_id, 'auto_replies', $rep );
        return "💬 پاسخ خودکار برای «{$key}» ثبت شد.";
    }

    public static function remove_autoreply( string $chat_id, string $key ): string {
        $key = trim( $key );
        $rep = (array) GRB_GroupSettings::get( $chat_id, 'auto_replies', [] );
        if ( ! isset( $rep[ $key ] ) ) return "❌ پاسخ خودکاری برای «{$key}» ثبت نشده.";
        unset( $rep[ $key ] );
        GRB_GroupSettings::set( $chat_id, 'auto_replies', $rep );
        return "✅ پاسخ خودکار «{$key}» حذف شد.";
    }

    public static function autoreplies_text( string $chat_id ): string {
        $rep = (array) GRB_GroupSettings::get( $chat_id, 'auto_replies', [] );
        if ( ! $rep ) return "💬 پاسخ خودکاری ثبت نشده است.";
        $out = "💬 پاسخ‌های خودکار:\n━━━━━━━━━━━━━━\n";
        foreach ( $rep as $k => $v ) $out .= "• {$k} ← " . mb_substr( $v, 0, 60 ) . "\n";
        return rtrim( $out );
    }

    /** اگر متن کاربر با یکی از کلیدها برابر بود، پاسخ بده. خروجی: پاسخ یا '' */
    public static function match_autoreply( string $chat_id, string $text ): string {
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'autoreply_enabled' ) ) return '';
        $rep = (array) GRB_GroupSettings::get( $chat_id, 'auto_replies', [] );
        if ( ! $rep ) return '';
        $t = trim( $text );
        foreach ( $rep as $k => $v ) {
            if ( $t === $k ) return (string) $v;
        }
        return '';
    }

    /* ───────────────────────── ساعت سکوت + فقط مدیران ───────────────────────── */

    /** آیا الان داخل بازه‌ی ساعت سکوت هستیم؟ */
    public static function in_quiet_hours( string $chat_id ): bool {
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'quiet_enabled' ) ) return false;
        $from = (int) GRB_GroupSettings::get( $chat_id, 'quiet_from', 23 );
        $to   = (int) GRB_GroupSettings::get( $chat_id, 'quiet_to', 7 );
        $h    = (int) current_time('G');
        if ( $from === $to ) return false;
        return $from < $to
            ? ( $h >= $from && $h < $to )
            : ( $h >= $from || $h < $to ); // بازه‌ی عبوری از نیمه‌شب
    }

    /** «ساعت سکوت ۲۳-۷» */
    public static function set_quiet_hours( string $chat_id, string $arg ): string {
        $arg = GRB_GroupAntiSpam::normalize_digits( trim( $arg ) );
        if ( ! preg_match( '/^(\d{1,2})\s*[-تا]+\s*(\d{1,2})$/u', $arg, $m ) ) {
            return "🌙 نحوه استفاده:\nساعت سکوت 23-7\n(از ساعت ۲۳ تا ۷ صبح، پیام غیرمدیران حذف می‌شود)";
        }
        $from = max( 0, min( 23, (int) $m[1] ) );
        $to   = max( 0, min( 23, (int) $m[2] ) );
        GRB_GroupSettings::set( $chat_id, 'quiet_from', $from );
        GRB_GroupSettings::set( $chat_id, 'quiet_to', $to );
        GRB_GroupSettings::toggle( $chat_id, 'quiet_enabled', true );
        return "🌙 ساعت سکوت تنظیم شد: از {$from}:00 تا {$to}:00\nدر این بازه فقط مدیران می‌توانند پیام بفرستند.";
    }
}
