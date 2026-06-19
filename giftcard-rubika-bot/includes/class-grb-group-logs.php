<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupLogs — ثبت گزارش‌ها (Log)
 *
 * • ثبت حذف پیام‌ها، ورود/خروج اعضا، عملیات مدیران، اخراج/سکوت/بن
 * • تاریخچه‌ی تخلفات کاربران (در جدول violations نگهداری می‌شود)
 * • امکان مشاهده‌ی گزارش‌ها از پنل وردپرس + ارسال زنده به یک چت دلخواه
 */
class GRB_GroupLogs {

    private static function tbl(): string { global $wpdb; return $wpdb->prefix . 'grb_group_logs'; }

    /** ثبت یک رویداد در لاگ گروه */
    public static function add( string $chat_id, string $event, string $user_guid = '', $payload = null ): void {
        if ( class_exists('GRB_GroupSettings') && ! GRB_GroupSettings::is_on( $chat_id, 'log_enabled' ) ) return;

        global $wpdb;
        $wpdb->insert( self::tbl(), [
            'group_chat_id' => $chat_id,
            'event'         => mb_substr( $event, 0, 40 ),
            'user_guid'     => $user_guid,
            'payload'       => is_null( $payload ) ? null : wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ),
            'created_at'    => current_time('mysql'),
        ], ['%s','%s','%s','%s','%s'] );

        // ارسال زنده به چتِ لاگ (اختیاری)
        $log_chat = class_exists('GRB_GroupSettings') ? (string) GRB_GroupSettings::get( $chat_id, 'log_chat', '' ) : '';
        if ( $log_chat !== '' && class_exists('GRB_API') ) {
            $line = self::event_line( $event, $user_guid, is_array($payload) ? $payload : [] );
            GRB_API::send_message_no_keypad( $log_chat, "📋 [{$chat_id}]\n{$line}" );
        }
    }

    /** برچسب فارسی رویدادها */
    public static function event_label( string $event ): string {
        $map = [
            'msg_deleted'    => '🗑 حذف پیام',
            'member_join'    => '➕ ورود عضو',
            'member_leave'   => '➖ خروج عضو',
            'warn'           => '⚠️ اخطار',
            'warn_removed'   => '♻️ حذف اخطار',
            'mute'           => '🔇 سکوت',
            'unmute'         => '🔊 رفع سکوت',
            'ban'            => '⛔️ بن',
            'unban'          => '✅ رفع بن',
            'kick'           => '👢 اخراج',
            'admin_op'       => '🛡 عملیات مدیر',
            'undo'           => '↩️ بازگردانی عملیات',
            'spam_blocked'   => '🚫 حذف اسپم',
            'captcha_pass'   => '🤖 تأیید کپچا',
            'captcha_fail'   => '🤖 رد کپچا',
            'ai_flag'        => '⭐ علامت‌گذاری هوشمند',
            'settings'       => '⚙️ تغییر تنظیمات',
            'purge'          => '🧹 پاکسازی پیام‌ها',
            'pin'            => '📌 پین پیام',
            'lottery'        => '🎉 قرعه‌کشی',
            'rubino_dl'      => '🎬 دانلود روبینو',
        ];
        return $map[ $event ] ?? $event;
    }

    private static function event_line( string $event, string $user_guid, array $payload, string $chat_id = '' ): string {
        $line = self::event_label( $event );
        $resolve = function( string $g ) use ( $chat_id ): string {
            if ( $g === '' ) return '';
            if ( $chat_id !== '' && class_exists('GRB_GroupMembers') ) {
                return GRB_GroupMembers::display_name( $chat_id, $g );
            }
            return $g;
        };
        if ( $user_guid !== '' ) $line .= "\n👤 " . $resolve( $user_guid );
        if ( ! empty( $payload['reason'] ) )   $line .= "\n📝 دلیل: {$payload['reason']}";
        if ( ! empty( $payload['admin'] ) )    $line .= "\n🛡 مدیر: " . $resolve( (string) $payload['admin'] );
        if ( ! empty( $payload['duration'] ) ) $line .= "\n⏱ مدت: {$payload['duration']}";
        if ( ! empty( $payload['detail'] ) )   $line .= "\nℹ️ {$payload['detail']}";
        return $line;
    }

    /** آخرین لاگ‌های یک گروه (برای پنل/دستور) */
    public static function recent( string $chat_id, int $limit = 20, string $event = '' ): array {
        global $wpdb;
        $limit = max( 1, min( 200, $limit ) );
        if ( $event !== '' ) {
            return (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM " . self::tbl() . " WHERE group_chat_id=%s AND event=%s ORDER BY id DESC LIMIT %d",
                $chat_id, $event, $limit
            ) );
        }
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM " . self::tbl() . " WHERE group_chat_id=%s ORDER BY id DESC LIMIT %d",
            $chat_id, $limit
        ) );
    }

    /** خلاصه‌ی متنیِ آخرین گزارش‌ها برای نمایش داخل گروه */
    public static function recent_text( string $chat_id, int $limit = 10 ): string {
        $rows = self::recent( $chat_id, $limit );
        if ( ! $rows ) return "📋 هنوز گزارشی ثبت نشده است.";
        $out = "📋 آخرین گزارش‌های گروه\n━━━━━━━━━━━━━━━━\n";
        foreach ( $rows as $r ) {
            $p = json_decode( (string) $r->payload, true );
            $p = is_array( $p ) ? $p : [];
            $out .= self::event_line( (string) $r->event, (string) $r->user_guid, $p, $chat_id );
            $out .= "\n🕐 {$r->created_at}\n──────────────\n";
        }
        return rtrim( $out, "\n─" );
    }

    /** پاکسازی لاگ‌های قدیمی‌تر از n روز (با کرون روزانه) */
    public static function cleanup( int $days = 60 ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM " . self::tbl() . " WHERE created_at < DATE_SUB(%s, INTERVAL %d DAY)",
            current_time('mysql'), max( 7, $days )
        ) );
        // بافر پیام‌ها هم بیش از ۷ روز لازم نیست
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}grb_group_messages WHERE created_at < DATE_SUB(%s, INTERVAL 7 DAY)",
            current_time('mysql')
        ) );
    }
}
