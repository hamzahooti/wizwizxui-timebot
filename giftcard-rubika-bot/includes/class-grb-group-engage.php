<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupEngage — رتبه‌بندی، آمار و امکانات تعاملی
 *
 * 🏆 امتیازدهی بر اساس فعالیت + سطح‌بندی (XP) + جدول برترین‌ها
 *    (روزانه/هفتگی/ماهانه/کل) + عنوان‌های اختصاصی
 * 📊 آمار گروه: تعداد اعضا، کاربران فعال، ساعات اوج، روند رشد، سلامت
 * 🎉 نظرسنجی، پیشنهادات اعضا، قرعه‌کشی
 */
class GRB_GroupEngage {

    private static function tbl_act(): string  { global $wpdb; return $wpdb->prefix . 'grb_group_activity'; }
    private static function tbl_hour(): string { global $wpdb; return $wpdb->prefix . 'grb_group_hours'; }
    private static function tbl_mem(): string  { global $wpdb; return $wpdb->prefix . 'grb_group_members'; }

    /* ───────────────────────── ثبت فعالیت + XP ───────────────────────── */

    /** برای هر پیام عادی کاربر صدا زده می‌شود */
    public static function track( string $chat_id, string $user_guid, string $text ): void {
        if ( ! class_exists('GRB_GroupSettings') ) return;
        $xp_on    = GRB_GroupSettings::is_on( $chat_id, 'xp_enabled' );
        $stats_on = GRB_GroupSettings::is_on( $chat_id, 'stats_enabled' );
        if ( ! $xp_on && ! $stats_on ) return;

        global $wpdb;
        $day  = current_time('Y-m-d');
        $hour = (int) current_time('G');

        // XP: پیام کوتاه ۱ امتیاز، بلند ۲، خیلی بلند ۳
        $len = mb_strlen( $text );
        $xp  = $xp_on ? ( $len >= 200 ? 3 : ( $len >= 50 ? 2 : 1 ) ) : 0;

        $wpdb->query( $wpdb->prepare(
            "INSERT INTO " . self::tbl_act() . " (group_chat_id,user_guid,day,msg_count,xp)
             VALUES (%s,%s,%s,1,%d)
             ON DUPLICATE KEY UPDATE msg_count=msg_count+1, xp=xp+%d",
            $chat_id, $user_guid, $day, $xp, $xp
        ) );

        if ( $stats_on ) {
            $wpdb->query( $wpdb->prepare(
                "INSERT INTO " . self::tbl_hour() . " (group_chat_id,day,hour,msg_count)
                 VALUES (%s,%s,%d,1)
                 ON DUPLICATE KEY UPDATE msg_count=msg_count+1",
                $chat_id, $day, $hour
            ) );
        }
    }

    public static function total_xp( string $chat_id, string $user_guid ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(xp),0) FROM " . self::tbl_act() . " WHERE group_chat_id=%s AND user_guid=%s",
            $chat_id, $user_guid
        ) );
    }

    /** سطح از روی XP: هر سطح = 100×سطح XP بیشتر */
    public static function level_of( int $xp ): array {
        $level = 1; $need = 100; $acc = 0;
        while ( $xp >= $acc + $need && $level < 99 ) {
            $acc  += $need;
            $level++;
            $need = $level * 100;
        }
        return [ 'level' => $level, 'current' => $xp - $acc, 'need' => $need ];
    }

    public static function my_rank_text( string $chat_id, string $user_guid ): string {
        $xp = self::total_xp( $chat_id, $user_guid );
        $l  = self::level_of( $xp );
        $titles = (array) GRB_GroupSettings::get( $chat_id, 'titles', [] );
        $title  = isset( $titles[ $user_guid ] ) ? "\n🎖 عنوان: {$titles[$user_guid]}" : '';

        $bar_len = 10;
        $filled  = $l['need'] > 0 ? (int) round( $l['current'] / $l['need'] * $bar_len ) : 0;
        $bar     = str_repeat( '▰', max(0,min($bar_len,$filled)) ) . str_repeat( '▱', max(0,$bar_len - $filled) );

        return "🏆 امتیاز شما\n"
             . "━━━━━━━━━━━━━━\n"
             . "⭐ XP کل: {$xp}\n"
             . "📶 سطح: {$l['level']}\n"
             . "{$bar}  ({$l['current']}/{$l['need']})"
             . $title;
    }

    /** جدول برترین‌ها: period ∈ day|week|month|all */
    public static function leaderboard_text( string $chat_id, string $period = 'all' ): string {
        global $wpdb;
        $where = "group_chat_id=%s";
        $args  = [ $chat_id ];
        $label = 'کل';
        $now   = current_time('Y-m-d');

        if ( $period === 'day' )   { $where .= " AND day=%s";                                  $args[] = $now; $label = 'امروز'; }
        if ( $period === 'week' )  { $where .= " AND day >= DATE_SUB(%s, INTERVAL 7 DAY)";     $args[] = $now; $label = 'هفته'; }
        if ( $period === 'month' ) { $where .= " AND day >= DATE_SUB(%s, INTERVAL 30 DAY)";    $args[] = $now; $label = 'ماه'; }

        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT user_guid, SUM(xp) AS xp, SUM(msg_count) AS cnt
             FROM " . self::tbl_act() . " WHERE {$where}
             GROUP BY user_guid ORDER BY xp DESC LIMIT 10",
            $args
        ) );
        if ( ! $rows ) return "🏆 هنوز فعالیتی برای رتبه‌بندی ثبت نشده است.";

        $titles = (array) GRB_GroupSettings::get( $chat_id, 'titles', [] );
        $medals = [ '🥇', '🥈', '🥉' ];
        $out = "🏆 برترین‌های {$label}\n━━━━━━━━━━━━━━\n";
        $i = 0;
        foreach ( $rows as $r ) {
            $m    = $medals[ $i ] ?? sprintf( '%d.', $i + 1 );
            $name = self::display_name( $chat_id, (string) $r->user_guid );
            $t    = isset( $titles[ $r->user_guid ] ) ? " «{$titles[$r->user_guid]}»" : '';
            $lvl  = self::level_of( (int) $r->xp )['level'];
            $out .= "{$m} {$name}{$t} — ⭐{$r->xp} (سطح {$lvl})\n";
            $i++;
        }
        return rtrim( $out );
    }

    public static function set_title( string $chat_id, string $user_guid, string $title ): void {
        $titles = (array) GRB_GroupSettings::get( $chat_id, 'titles', [] );
        $title  = trim( $title );
        if ( $title === '' ) unset( $titles[ $user_guid ] );
        else $titles[ $user_guid ] = mb_substr( $title, 0, 40 );
        GRB_GroupSettings::set( $chat_id, 'titles', $titles );
    }

    private static function display_name( string $chat_id, string $guid ): string {
        global $wpdb;
        $n = $wpdb->get_var( $wpdb->prepare(
            "SELECT first_name FROM " . self::tbl_mem() . " WHERE group_chat_id=%s AND user_guid=%s LIMIT 1",
            $chat_id, $guid
        ) );
        if ( $n !== null && $n !== '' ) return (string) $n;
        return class_exists('GRB_GroupMembers') ? GRB_GroupMembers::display_name( $chat_id, $guid ) : $guid;
    }

    /* ───────────────────────── آمار و تحلیل گروه ───────────────────────── */

    public static function stats_text( string $chat_id ): string {
        global $wpdb;
        $now = current_time('Y-m-d');

        $members = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::tbl_mem() . " WHERE group_chat_id=%s", $chat_id ) );

        $active_today = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT user_guid) FROM " . self::tbl_act() . " WHERE group_chat_id=%s AND day=%s",
            $chat_id, $now ) );

        $active_week = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT user_guid) FROM " . self::tbl_act() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 7 DAY)",
            $chat_id, $now ) );

        $msgs_today = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(msg_count),0) FROM " . self::tbl_act() . " WHERE group_chat_id=%s AND day=%s",
            $chat_id, $now ) );

        $msgs_week = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(msg_count),0) FROM " . self::tbl_act() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 7 DAY)",
            $chat_id, $now ) );

        $msgs_prev_week = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(msg_count),0) FROM " . self::tbl_act() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 14 DAY) AND day < DATE_SUB(%s, INTERVAL 7 DAY)",
            $chat_id, $now, $now ) );

        // ساعات اوج (۷ روز اخیر)
        $peaks = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT hour, SUM(msg_count) AS c FROM " . self::tbl_hour() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 7 DAY)
             GROUP BY hour ORDER BY c DESC LIMIT 3",
            $chat_id, $now ) );
        $peak_txt = $peaks
            ? implode( '، ', array_map( function( $p ) { return sprintf( '%02d:00', (int) $p->hour ); }, $peaks ) )
            : '—';

        // عضوهای جدید این هفته (روند رشد)
        $new_week = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::tbl_mem() . "
             WHERE group_chat_id=%s AND joined_at >= DATE_SUB(%s, INTERVAL 7 DAY)",
            $chat_id, current_time('mysql') ) );

        // تحلیل سلامت
        $trend = $msgs_prev_week > 0 ? round( ( $msgs_week - $msgs_prev_week ) / $msgs_prev_week * 100 ) : 0;
        $trend_txt = $trend > 0 ? "📈 +{$trend}%" : ( $trend < 0 ? "📉 {$trend}%" : "➖ بدون تغییر" );
        $ratio = $members > 0 ? $active_week / $members : 0;
        if     ( $ratio >= 0.4 && $trend >= 0 ) $health = "🟢 عالی — گروه فعال و در حال رشد";
        elseif ( $ratio >= 0.15 )               $health = "🟡 متوسط — جای رشد دارد";
        else                                    $health = "🔴 کم‌تحرک — نیاز به فعال‌سازی اعضا";

        return "📊 آمار و تحلیل گروه\n"
             . "━━━━━━━━━━━━━━━━\n"
             . "👥 اعضای ثبت‌شده: {$members}\n"
             . "🔥 فعال امروز: {$active_today} | فعال این هفته: {$active_week}\n"
             . "💬 پیام امروز: {$msgs_today} | این هفته: {$msgs_week}\n"
             . "📈 روند نسبت به هفته‌ی قبل: {$trend_txt}\n"
             . "⏰ ساعات اوج فعالیت: {$peak_txt}\n"
             . "➕ عضو جدید این هفته: {$new_week}\n"
             . "━━━━━━━━━━━━━━━━\n"
             . "🏥 سلامت گروه: {$health}";
    }

    /* ───────────────────────── نظرسنجی ───────────────────────── */

    /** «نظرسنجی سوال | گزینه۱ | گزینه۲ | …» */
    public static function create_poll( string $chat_id, string $args ): string {
        $parts = array_values( array_filter( array_map( 'trim', explode( '|', $args ) ), 'strlen' ) );
        if ( count( $parts ) < 3 ) {
            return "📊 ساخت نظرسنجی:\nنظرسنجی سوال | گزینه۱ | گزینه۲ | ...\n(حداقل ۲ گزینه)";
        }
        $question = array_shift( $parts );
        $options  = array_slice( $parts, 0, 10 );

        $res = GRB_API::send_raw( 'sendPoll', [
            'chat_id'      => $chat_id,
            'question'     => $question,
            'options'      => $options,
            'is_anonymous' => false,
        ] );
        return ! empty( $res['ok'] ) ? '' : "❌ خطا در ساخت نظرسنجی.";
    }

    /* ───────────────────────── پیشنهادات اعضا ───────────────────────── */

    public static function add_suggestion( string $chat_id, string $user_guid, string $text ): string {
        $text = trim( $text );
        if ( $text === '' ) return "💡 نحوه استفاده:\nپیشنهاد <متن پیشنهاد شما>";
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'suggestion', $user_guid, [ 'detail' => mb_substr( $text, 0, 400 ) ] );
        }
        return "💡 پیشنهاد شما ثبت شد و برای مدیران قابل مشاهده است. متشکریم! 🙏";
    }

    public static function suggestions_text( string $chat_id ): string {
        if ( ! class_exists('GRB_GroupLogs') ) return '';
        $rows = GRB_GroupLogs::recent( $chat_id, 10, 'suggestion' );
        if ( ! $rows ) return "💡 پیشنهادی ثبت نشده است.";
        $out = "💡 آخرین پیشنهادهای اعضا:\n━━━━━━━━━━━━━━\n";
        foreach ( $rows as $r ) {
            $p = json_decode( (string) $r->payload, true );
            $who = class_exists('GRB_GroupMembers') ? GRB_GroupMembers::display_name( $chat_id, (string) $r->user_guid ) : (string) $r->user_guid;
            $out .= "• " . ( $p['detail'] ?? '' ) . "\n  👤 {$who} — {$r->created_at}\n";
        }
        return rtrim( $out );
    }

    /* ───────────────────────── قرعه‌کشی ───────────────────────── */

    public static function lottery_start( string $chat_id, string $prize ): string {
        $prize = trim( $prize );
        if ( $prize === '' ) $prize = 'جایزه‌ی ویژه';
        GRB_GroupSettings::set( $chat_id, 'lottery', [ 'active' => true, 'prize' => $prize, 'users' => [] ] );
        if ( class_exists('GRB_GroupLogs') ) GRB_GroupLogs::add( $chat_id, 'lottery', '', [ 'detail' => "شروع: {$prize}" ] );
        return "🎉 قرعه‌کشی شروع شد!\n🎁 جایزه: {$prize}\n\nبرای شرکت، کلمه‌ی «شرکت» را بفرستید.";
    }

    public static function lottery_join( string $chat_id, string $user_guid ): string {
        $lot = GRB_GroupSettings::get( $chat_id, 'lottery', null );
        if ( ! is_array( $lot ) || empty( $lot['active'] ) ) return ''; // قرعه‌کشی فعالی نیست
        $users = (array) ( $lot['users'] ?? [] );
        if ( in_array( $user_guid, $users, true ) ) return "🎟 شما قبلاً در قرعه‌کشی شرکت کرده‌اید.";
        $users[] = $user_guid;
        $lot['users'] = $users;
        GRB_GroupSettings::set( $chat_id, 'lottery', $lot );
        return "🎟 شرکت شما ثبت شد! (تعداد شرکت‌کنندگان: " . count( $users ) . ")";
    }

    public static function lottery_finish( string $chat_id ): string {
        $lot = GRB_GroupSettings::get( $chat_id, 'lottery', null );
        if ( ! is_array( $lot ) || empty( $lot['active'] ) ) return "🎉 قرعه‌کشی فعالی وجود ندارد.";
        $users = (array) ( $lot['users'] ?? [] );
        GRB_GroupSettings::set( $chat_id, 'lottery', [ 'active' => false, 'prize' => $lot['prize'] ?? '', 'users' => [] ] );

        if ( ! $users ) return "🎉 قرعه‌کشی بدون شرکت‌کننده پایان یافت.";
        $winner = $users[ random_int( 0, count( $users ) - 1 ) ];
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'lottery', $winner, [ 'detail' => 'برنده — ' . ( $lot['prize'] ?? '' ) ] );
        }
        return "🎊 قرعه‌کشی پایان یافت!\n"
             . "🎁 جایزه: " . ( $lot['prize'] ?? '—' ) . "\n"
             . "👥 شرکت‌کنندگان: " . count( $users ) . " نفر\n\n"
             . "🏆 برنده: {$winner}\nتبریک! 🎉";
    }
}
