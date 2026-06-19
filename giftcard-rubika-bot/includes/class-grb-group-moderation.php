<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupModeration — مدیریت کاربران
 *
 * • بن دائمی و موقت + سکوت (Mute) موقت با زمان قابل تنظیم
 * • سیستم اخطار با تعداد مجاز قابل تنظیم + ثبت دلیل
 * • سوابق تخلفات هر کاربر (و بین همه‌ی گروه‌ها)
 * • لیست کاربران مسدودشده + رفع محدودیت
 * • بازگردانی آخرین عملیات مدیر («لغو عملیات»)
 *
 * نکته‌ی فنی: Bot API روبیکا متد رسمیِ banChatMember را در همه‌ی نسخه‌ها ندارد؛
 * بنابراین ابتدا API را امتحان می‌کنیم و در هر صورت «بن نرم» (حذف خودکار همه‌ی
 * پیام‌های کاربر) را هم در دیتابیس فعال می‌کنیم تا محدودیت قطعا اعمال شود.
 */
class GRB_GroupModeration {

    private static function tbl_v(): string { global $wpdb; return $wpdb->prefix . 'grb_group_violations'; }
    private static function tbl_r(): string { global $wpdb; return $wpdb->prefix . 'grb_group_restrictions'; }
    private static function tbl_a(): string { global $wpdb; return $wpdb->prefix . 'grb_group_actions'; }

    /* ───────────────────────── محدودیت‌ها (mute/ban) ───────────────────────── */

    /** آیا کاربر هم‌اکنون محدودیت فعالی دارد؟ خروجی: null یا ردیف محدودیت */
    public static function active_restriction( string $chat_id, string $user_guid ): ?object {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . self::tbl_r() . "
             WHERE group_chat_id=%s AND user_guid=%s AND active=1
             ORDER BY id DESC LIMIT 1",
            $chat_id, $user_guid
        ) );
        if ( ! $row ) return null;

        // انقضای خودکار
        if ( $row->expires_at !== null && strtotime( $row->expires_at ) <= strtotime( current_time('mysql') ) ) {
            $wpdb->update( self::tbl_r(), [ 'active' => 0 ], [ 'id' => $row->id ], ['%d'], ['%d'] );
            return null;
        }
        return $row;
    }

    public static function restrict( string $chat_id, string $user_guid, string $type, int $minutes, string $reason, string $admin_guid ): int {
        global $wpdb;
        // محدودیت قبلی همان نوع را غیرفعال کن
        $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl_r() . " SET active=0 WHERE group_chat_id=%s AND user_guid=%s AND rtype=%s AND active=1",
            $chat_id, $user_guid, $type
        ) );

        $expires = $minutes > 0
            ? gmdate( 'Y-m-d H:i:s', strtotime( current_time('mysql') ) + $minutes * 60 )
            : null;

        $wpdb->insert( self::tbl_r(), [
            'group_chat_id' => $chat_id,
            'user_guid'     => $user_guid,
            'rtype'         => $type,
            'reason'        => mb_substr( $reason, 0, 500 ),
            'admin_guid'    => $admin_guid,
            'expires_at'    => $expires,
            'active'        => 1,
            'created_at'    => current_time('mysql'),
        ] );
        $rid = (int) $wpdb->insert_id;

        self::record_violation( $chat_id, $user_guid, $type, $reason, $admin_guid );
        self::record_action( $chat_id, $admin_guid, $type, $user_guid, [ 'rid' => $rid, 'minutes' => $minutes, 'reason' => $reason ] );

        if ( $type === 'ban' ) {
            // تلاش برای بن واقعی از طریق API (در صورت پشتیبانی)
            if ( class_exists('GRB_API') ) {
                GRB_API::send_raw( 'banChatMember', [ 'chat_id' => $chat_id, 'user_id' => $user_guid ] );
            }
        }

        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, $type, $user_guid, [
                'reason'   => $reason,
                'admin'    => $admin_guid,
                'duration' => $minutes > 0 ? self::human_duration( $minutes ) : 'دائمی',
            ] );
        }
        return $rid;
    }

    public static function lift( string $chat_id, string $user_guid, string $type, string $admin_guid ): bool {
        global $wpdb;
        $n = $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl_r() . " SET active=0 WHERE group_chat_id=%s AND user_guid=%s AND rtype=%s AND active=1",
            $chat_id, $user_guid, $type
        ) );
        if ( $type === 'ban' && class_exists('GRB_API') ) {
            GRB_API::send_raw( 'unbanChatMember', [ 'chat_id' => $chat_id, 'user_id' => $user_guid ] );
        }
        if ( $n > 0 ) {
            self::record_action( $chat_id, $admin_guid, 'un' . $type, $user_guid, [] );
            if ( class_exists('GRB_GroupLogs') ) {
                GRB_GroupLogs::add( $chat_id, $type === 'ban' ? 'unban' : 'unmute', $user_guid, [ 'admin' => $admin_guid ] );
            }
        }
        return $n > 0;
    }

    /** فهرست کاربران مسدود/سکوت‌شده‌ی فعال */
    public static function list_restricted( string $chat_id, string $type = '' ): array {
        global $wpdb;
        $now = current_time('mysql');
        if ( $type !== '' ) {
            return (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM " . self::tbl_r() . "
                 WHERE group_chat_id=%s AND rtype=%s AND active=1 AND (expires_at IS NULL OR expires_at > %s)
                 ORDER BY id DESC LIMIT 50",
                $chat_id, $type, $now
            ) );
        }
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM " . self::tbl_r() . "
             WHERE group_chat_id=%s AND active=1 AND (expires_at IS NULL OR expires_at > %s)
             ORDER BY id DESC LIMIT 50",
            $chat_id, $now
        ) );
    }

    /* ───────────────────────── اخطارها ───────────────────────── */

    public static function warn_count( string $chat_id, string $user_guid ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::tbl_v() . " WHERE group_chat_id=%s AND user_guid=%s AND vtype='warn'",
            $chat_id, $user_guid
        ) );
    }

    /**
     * ثبت اخطار؛ اگر به سقف رسید، اقدام خودکار (mute/ban) انجام می‌شود.
     * خروجی: متن نتیجه برای ارسال در گروه.
     */
    public static function warn( string $chat_id, string $user_guid, string $reason, string $admin_guid ): string {
        self::record_violation( $chat_id, $user_guid, 'warn', $reason, $admin_guid );
        self::record_action( $chat_id, $admin_guid, 'warn', $user_guid, [ 'reason' => $reason ] );
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'warn', $user_guid, [ 'reason' => $reason, 'admin' => $admin_guid ] );
        }

        $count = self::warn_count( $chat_id, $user_guid );
        $limit = (int) GRB_GroupSettings::get( $chat_id, 'warn_limit', 3 );
        $r     = $reason !== '' ? $reason : 'تخلف';

        $msg = GRB_GroupTexts::get( $chat_id, 'warn_text', [ 'reason' => $r, 'count' => $count, 'limit' => $limit ] );

        if ( $count >= $limit ) {
            self::clear_warns( $chat_id, $user_guid );
            $action = (string) GRB_GroupSettings::get( $chat_id, 'warn_action', 'mute' );
            if ( $action === 'ban' ) {
                self::restrict( $chat_id, $user_guid, 'ban', 0, "رسیدن به سقف اخطار ({$limit})", 'bot' );
                $msg .= "\n" . GRB_GroupTexts::get( $chat_id, 'warn_ban_text' );
            } else {
                $m = max( 5, (int) GRB_GroupSettings::get( $chat_id, 'warn_mute_minutes', 60 ) );
                self::restrict( $chat_id, $user_guid, 'mute', $m, "رسیدن به سقف اخطار ({$limit})", 'bot' );
                $msg .= "\n" . GRB_GroupTexts::get( $chat_id, 'warn_mute_text', [ 'duration' => self::human_duration( $m ) ] );
            }
        }
        return $msg;
    }

    public static function remove_last_warn( string $chat_id, string $user_guid, string $admin_guid ): bool {
        global $wpdb;
        $id = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . self::tbl_v() . " WHERE group_chat_id=%s AND user_guid=%s AND vtype='warn' ORDER BY id DESC LIMIT 1",
            $chat_id, $user_guid
        ) );
        if ( ! $id ) return false;
        $wpdb->delete( self::tbl_v(), [ 'id' => (int) $id ], ['%d'] );
        self::record_action( $chat_id, $admin_guid, 'warn_removed', $user_guid, [] );
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'warn_removed', $user_guid, [ 'admin' => $admin_guid ] );
        }
        return true;
    }

    public static function clear_warns( string $chat_id, string $user_guid ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM " . self::tbl_v() . " WHERE group_chat_id=%s AND user_guid=%s AND vtype='warn'",
            $chat_id, $user_guid
        ) );
    }

    /* ───────────────────────── تخلفات و سوابق ───────────────────────── */

    public static function record_violation( string $chat_id, string $user_guid, string $type, string $reason, string $admin_guid ): void {
        global $wpdb;
        $wpdb->insert( self::tbl_v(), [
            'group_chat_id' => $chat_id,
            'user_guid'     => $user_guid,
            'vtype'         => $type,
            'reason'        => mb_substr( $reason, 0, 500 ),
            'admin_guid'    => $admin_guid,
            'created_at'    => current_time('mysql'),
        ] );
    }

    /** سوابق تخلف یک کاربر در این گروه + خلاصه‌ی بین‌گروهی */
    public static function history_text( string $chat_id, string $user_guid ): string {
        global $wpdb;
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM " . self::tbl_v() . " WHERE group_chat_id=%s AND user_guid=%s ORDER BY id DESC LIMIT 15",
            $chat_id, $user_guid
        ) );

        // ⭐ سابقه‌ی بین‌گروهی: همه‌ی گروه‌هایی که از این ربات استفاده می‌کنند
        $global = (array) $wpdb->get_row( $wpdb->prepare(
            "SELECT COUNT(*) AS total, COUNT(DISTINCT group_chat_id) AS groups_cnt,
                    SUM(vtype='ban') AS bans, SUM(vtype='mute') AS mutes, SUM(vtype='warn') AS warns,
                    SUM(vtype='spam') AS spams
             FROM " . self::tbl_v() . " WHERE user_guid=%s",
            $user_guid
        ), ARRAY_A );

        $labels = [ 'warn'=>'⚠️ اخطار', 'mute'=>'🔇 سکوت', 'ban'=>'⛔️ بن', 'spam'=>'🚫 اسپم', 'kick'=>'👢 اخراج' ];

        $who_h = class_exists('GRB_GroupMembers') ? GRB_GroupMembers::display_name( $chat_id, $user_guid ) : $user_guid;
        $out  = "📂 سوابق کاربر\n👤 {$who_h}\n━━━━━━━━━━━━━━━━\n";
        $out .= "🌐 سابقه‌ی کلی (همه‌ی گروه‌ها): " . (int)($global['total'] ?? 0) . " تخلف در " . (int)($global['groups_cnt'] ?? 0) . " گروه\n";
        $out .= "⛔️ بن: " . (int)($global['bans'] ?? 0) . " | 🔇 سکوت: " . (int)($global['mutes'] ?? 0)
              . " | ⚠️ اخطار: " . (int)($global['warns'] ?? 0) . " | 🚫 اسپم: " . (int)($global['spams'] ?? 0) . "\n";
        $risk = (int)($global['total'] ?? 0);
        if ( $risk >= 10 )      $out .= "🔴 سطح خطر: بالا\n";
        elseif ( $risk >= 4 )   $out .= "🟡 سطح خطر: متوسط\n";
        else                    $out .= "🟢 سطح خطر: پایین\n";
        $out .= "━━━━━━━━━━━━━━━━\n📋 آخرین تخلفات در این گروه:\n";

        if ( ! $rows ) {
            $out .= "— سابقه‌ای در این گروه ندارد.";
        } else {
            foreach ( $rows as $r ) {
                $l = $labels[ $r->vtype ] ?? $r->vtype;
                $out .= "{$l}";
                if ( $r->reason !== '' ) $out .= " — {$r->reason}";
                $out .= "\n🕐 {$r->created_at}\n";
            }
        }
        return rtrim( $out );
    }

    /* ───────────────────────── لاگ عملیات مدیران + Undo ───────────────────────── */

    public static function record_action( string $chat_id, string $admin_guid, string $action, string $target_guid, array $payload ): void {
        global $wpdb;
        $wpdb->insert( self::tbl_a(), [
            'group_chat_id' => $chat_id,
            'admin_guid'    => $admin_guid,
            'action'        => $action,
            'target_guid'   => $target_guid,
            'payload'       => wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ),
            'undone'        => 0,
            'created_at'    => current_time('mysql'),
        ] );
    }

    /**
     * ⭐ بازگردانی آخرین عملیاتِ قابل‌بازگشتِ همین مدیر («لغو عملیات»).
     * خروجی: متن نتیجه.
     */
    public static function undo_last( string $chat_id, string $admin_guid ): string {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . self::tbl_a() . "
             WHERE group_chat_id=%s AND admin_guid=%s AND undone=0
               AND action IN ('ban','mute','warn')
             ORDER BY id DESC LIMIT 1",
            $chat_id, $admin_guid
        ) );
        if ( ! $row ) return "↩️ عملیات قابل بازگشتی پیدا نشد.";

        $target = (string) $row->target_guid;
        $done   = '';
        switch ( $row->action ) {
            case 'ban':
                self::lift( $chat_id, $target, 'ban', $admin_guid );
                $done = "بنِ کاربر {$target} برداشته شد.";
                break;
            case 'mute':
                self::lift( $chat_id, $target, 'mute', $admin_guid );
                $done = "سکوتِ کاربر {$target} برداشته شد.";
                break;
            case 'warn':
                self::remove_last_warn( $chat_id, $target, $admin_guid );
                $done = "آخرین اخطارِ کاربر {$target} حذف شد.";
                break;
        }
        $wpdb->update( self::tbl_a(), [ 'undone' => 1 ], [ 'id' => $row->id ], ['%d'], ['%d'] );
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'undo', $target, [ 'admin' => $admin_guid, 'detail' => $row->action ] );
        }
        return "↩️ بازگردانی انجام شد:\n{$done}";
    }

    /* ───────────────────────── ابزار ───────────────────────── */

    /** تبدیل «۱۰دقیقه / 2ساعت / 1روز / 30» به دقیقه؛ 0 = دائمی/نامعتبر */
    public static function parse_duration( string $s ): int {
        $s = trim( strtr( $s, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9'] ) );
        if ( $s === '' ) return 0;
        if ( preg_match('/^(\d+)\s*(دقیقه|دقيقه|min|m)$/u', $s, $m) ) return (int) $m[1];
        if ( preg_match('/^(\d+)\s*(ساعت|h|hour)/u', $s, $m) ) return (int) $m[1] * 60;
        if ( preg_match('/^(\d+)\s*(روز|d|day)/u',  $s, $m) ) return (int) $m[1] * 1440;
        if ( preg_match('/^(\d+)\s*(هفته|w)/u',     $s, $m) ) return (int) $m[1] * 10080;
        if ( preg_match('/^(\d+)$/', $s, $m) )                return (int) $m[1]; // عدد خالی = دقیقه
        return 0;
    }

    public static function human_duration( int $minutes ): string {
        if ( $minutes <= 0 ) return 'دائمی';
        if ( $minutes < 60 )    return $minutes . ' دقیقه';
        if ( $minutes < 1440 )  return round( $minutes / 60 ) . ' ساعت';
        return round( $minutes / 1440 ) . ' روز';
    }
}
