<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupInsights — تحلیل و آمار پیشرفته‌ی گروه (بدونِ هوش مصنوعی)
 *
 * همه‌ی محاسبات بر پایه‌ی شمارش/آمارِ قطعی است (نه مدلِ زبانی):
 *  • تحلیل جو گروه (کلمات مثبت/منفی + نشانه‌های تنش)         [توگل mood_track]
 *  • تشخیص دعوا/تنش (سرعت پیام + نشانه‌های پرخاش) + هشدار     [توگل tension_alert]
 *  • امتیاز اعتماد اعضا (Trust Score 0..100)                  [نمایشی — بدون توگل]
 *  • درصد مشارکت اعضا                                          [نمایشی]
 *  • اعضای غیرفعال ۷/۱۴/۳۰ روز                                 [نمایشی]
 *  • پیشنهاد ارتقای اعضای فعال                                 [نمایشی]
 *  • گزارش فعالیت یک کاربر                                     [نمایشی]
 *  • ساعات/روزهای شلوغ گروه                                    [نمایشی]
 *  • پیش‌بینی رشد/افت فعالیت (روند خطی)                         [نمایشی]
 *  • مقایسه‌ی هفته‌ها/ماه                                        [نمایشی]
 *  • گزارش هفتگی خودکار به مدیران                               [توگل weekly_report]
 *
 * بخش‌های «نمایشی» فقط روی داده‌ی موجود (activity/hours/members/violations)
 * محاسبه می‌شوند و نیازی به فعال‌سازی ندارند.
 */
class GRB_GroupInsights {

    private static function p(): string { global $wpdb; return $wpdb->prefix; }
    private static function t_act():  string { return self::p() . 'grb_group_activity'; }
    private static function t_hour(): string { return self::p() . 'grb_group_hours'; }
    private static function t_mem():  string { return self::p() . 'grb_group_members'; }
    private static function t_vio():  string { return self::p() . 'grb_group_violations'; }
    private static function t_mood(): string { return self::p() . 'grb_group_mood'; }

    /* ───────────────────────── راه‌اندازی (cron گزارش هفتگی روی cron روزانه) ───────────────────────── */

    public static function init(): void {
        add_action( 'grb_ginsights_daily', [ __CLASS__, 'cron_daily' ] );
        if ( function_exists('wp_next_scheduled') && ! wp_next_scheduled('grb_ginsights_daily') ) {
            // هر شب حوالی ۲۳:۴۰ به وقتِ سایت
            $ts = strtotime( 'today 23:40' );
            if ( $ts <= time() ) $ts += DAY_IN_SECONDS;
            wp_schedule_event( $ts, 'daily', 'grb_ginsights_daily' );
        }
    }

    /* ───────────────────────── کمک‌متدها ───────────────────────── */

    public static function name( string $chat_id, string $guid ): string {
        global $wpdb;
        $n = $wpdb->get_var( $wpdb->prepare(
            "SELECT first_name FROM " . self::t_mem() . " WHERE group_chat_id=%s AND user_guid=%s LIMIT 1",
            $chat_id, $guid
        ) );
        if ( $n !== null && $n !== '' ) return (string) $n;
        return class_exists('GRB_GroupMembers') ? GRB_GroupMembers::display_name( $chat_id, $guid ) : substr( $guid, 0, 12 );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  ۱) تحلیل جو گروه  +  ۲) تشخیص دعوا/تنش   (observe در هر پیام)
     * ═══════════════════════════════════════════════════════════════ */

    private static function pos_words(): array {
        return [ 'ممنون','مرسی','تشکر','سپاس','عالی','خوب','قشنگ','زیبا','دوست','آفرین','خوشحال',
                 'عشق','گلم','جانم','لایک','حرف نداری','دمت گرم','خداقوت','به‌به','بهبه','👍','❤️','😍','🌹','🙏','😂','🥰' ];
    }
    private static function neg_words(): array {
        return [ 'بد','افتضاح','زشت','متنفر','حالم بهم','ناراحت','خسته شدم','گریه','بدبخت','مزخرف',
                 'چرت','کلافه','👎','💔','😡','😠','😤','😭' ];
    }
    /** نشانه‌های پرخاش/تنش (بدون فهرستِ فحش؛ تمرکز روی الگوها) */
    private static function conflict_words(): array {
        return [ 'خفه','اسکل','احمق','بی‌شعور','بیشعور','دعوا','بزن','گمشو','گم شو','چرت نگو','ببند','عوضی' ];
    }

    /** برمی‌گرداند: ['pos'=>bool,'neg'=>bool,'conflict'=>bool] */
    private static function classify( string $text ): array {
        $t = ' ' . mb_strtolower( $text ) . ' ';
        $pos = $neg = $con = false;
        foreach ( self::pos_words() as $w )      { if ( mb_stripos( $t, $w ) !== false ) { $pos = true; break; } }
        foreach ( self::neg_words() as $w )      { if ( mb_stripos( $t, $w ) !== false ) { $neg = true; break; } }
        foreach ( self::conflict_words() as $w ) { if ( mb_stripos( $t, $w ) !== false ) { $con = true; break; } }
        // نشانه‌های پرخاش بر پایه‌ی الگو: علامت‌های تعجبِ پیاپی، حروفِ کشیده
        if ( preg_match( '/[!؟?]{3,}/u', $text ) ) $con = true;
        return [ 'pos' => $pos, 'neg' => $neg, 'conflict' => $con ];
    }

    /** در هر پیامِ عضوِ عادی صدا زده می‌شود (از داخلِ pipeline). */
    public static function observe( string $chat_id, string $guid, string $text, array $msg = [], bool $privileged = false ): void {
        if ( ! class_exists('GRB_GroupSettings') ) return;
        $mood_on    = GRB_GroupSettings::is_on( $chat_id, 'mood_track' );
        $tension_on = GRB_GroupSettings::is_on( $chat_id, 'tension_alert' );
        if ( ! $mood_on && ! $tension_on ) return;
        if ( $text === '' ) return;

        $c = self::classify( $text );

        if ( $mood_on ) {
            global $wpdb;
            $day = current_time('Y-m-d');
            $wpdb->query( $wpdb->prepare(
                "INSERT INTO " . self::t_mood() . " (group_chat_id,day,msg,pos,neg,conflict)
                 VALUES (%s,%s,1,%d,%d,%d)
                 ON DUPLICATE KEY UPDATE msg=msg+1, pos=pos+%d, neg=neg+%d, conflict=conflict+%d",
                $chat_id, $day, (int)$c['pos'], (int)$c['neg'], (int)$c['conflict'],
                (int)$c['pos'], (int)$c['neg'], (int)$c['conflict']
            ) );
        }

        if ( $tension_on ) self::tension_window( $chat_id, $c['conflict'] );
    }

    /** پنجره‌ی لغزانِ ۳۰ ثانیه‌ای برای تشخیص دعوا (سرعت + پرخاش) */
    private static function tension_window( string $chat_id, bool $is_conflict ): void {
        $h = substr( md5( $chat_id ), 0, 16 );
        $rk = 'grb_tens_r_' . $h;   // تعداد کلِ پیام در پنجره
        $ck = 'grb_tens_c_' . $h;   // تعداد پیامِ پرخاش‌گونه در پنجره
        $rate = (int) get_transient( $rk ) + 1;
        set_transient( $rk, $rate, 30 );
        $con  = (int) get_transient( $ck ) + ( $is_conflict ? 1 : 0 );
        set_transient( $ck, $con, 30 );

        // شرط دعوا: حداقل ۱۲ پیام در ۳۰ ثانیه و حداقل ۳ نشانه‌ی پرخاش
        if ( $rate >= 12 && $con >= 3 ) {
            if ( class_exists('GRB_GroupLogs') ) {
                GRB_GroupLogs::add( $chat_id, 'tension', '', [ 'rate' => $rate, 'conflict' => $con ] );
            }
            if ( class_exists('GRB_GroupManage') ) {
                GRB_GroupManage::notify_owner(
                    $chat_id,
                    "⚠️ احتمالِ بحث/تنش در گروه شناسایی شد.\n"
                  . "🔸 سرعت: حدود {$rate} پیام در ۳۰ ثانیه\n"
                  . "🔸 نشانه‌های پرخاش: {$con}\n"
                  . "می‌تونی موقتاً «حالت بحث» یا «فقط مدیران» رو روشن کنی.",
                    'tension', 300
                );
            }
            // ریست تا اعلانِ بعدی پشتِ‌سرهم نباشد
            delete_transient( $ck );
        }
    }

    public static function mood_label( int $pos, int $neg, int $con, int $msg ): array {
        if ( $msg <= 0 ) return [ '🟦', 'بدون داده' ];
        $pr = $pos / max( 1, $msg );
        $nr = $neg / max( 1, $msg );
        $cr = $con / max( 1, $msg );
        if ( $cr >= 0.12 )                 return [ '🔴', 'پرتنش' ];
        if ( $nr >= 0.10 && $nr > $pr )    return [ '🟠', 'منفی' ];
        if ( $pr >= 0.12 )                 return [ '🟢', 'مثبت' ];
        return [ '🟡', 'عادی' ];
    }

    public static function mood_text( string $chat_id ): string {
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'mood_track' ) ) {
            return "🧭 تحلیل جو گروه\n━━━━━━━━━━━━━━━\n"
                 . "این قابلیت خاموش است. برای فعال‌سازی به بخشِ «🆕 قابلیت‌های جدید» برو و «تحلیل جو گروه» رو روشن کن.\n"
                 . "از لحظه‌ی روشن‌شدن، جوِ گروه ثبت و تحلیل می‌شود.";
        }
        global $wpdb;
        $today = (array) $wpdb->get_row( $wpdb->prepare(
            "SELECT msg,pos,neg,conflict FROM " . self::t_mood() . " WHERE group_chat_id=%s AND day=%s",
            $chat_id, current_time('Y-m-d')
        ), ARRAY_A );
        $m = (int)($today['msg'] ?? 0); $p = (int)($today['pos'] ?? 0);
        $n = (int)($today['neg'] ?? 0); $c = (int)($today['conflict'] ?? 0);
        [ $emoji, $label ] = self::mood_label( $p, $n, $c, $m );

        // نمودارِ متنیِ ۷ روز
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT day,msg,pos,neg,conflict FROM " . self::t_mood() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 6 DAY)
             ORDER BY day ASC",
            $chat_id, current_time('Y-m-d')
        ) );
        $chart = '';
        foreach ( $rows as $r ) {
            [ $e ] = self::mood_label( (int)$r->pos, (int)$r->neg, (int)$r->conflict, (int)$r->msg );
            $chart .= $e;
        }
        if ( $chart === '' ) $chart = '—';

        return "🧭 تحلیل جو گروه\n━━━━━━━━━━━━━━━\n"
             . "وضعیت امروز: {$emoji} {$label}\n"
             . "💬 پیام: {$m} | 🟢 مثبت: {$p} | 🟠 منفی: {$n} | 🔴 پرخاش: {$c}\n"
             . "━━━━━━━━━━━━━━━\n"
             . "📅 روند ۷ روز اخیر:\n{$chart}\n"
             . "(هر ایموجی = جوِ یک روز)";
    }

    /* ═══════════════════════════════════════════════════════════════
     *  ۵) امتیاز اعتماد (Trust Score 0..100)
     * ═══════════════════════════════════════════════════════════════ */

    public static function trust_score( string $chat_id, string $guid ): int {
        global $wpdb;
        $mem = $wpdb->get_row( $wpdb->prepare(
            "SELECT joined_at,last_seen,captcha_pending,suspicious FROM " . self::t_mem() . "
             WHERE group_chat_id=%s AND user_guid=%s LIMIT 1", $chat_id, $guid
        ) );

        $msgs = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(msg_count),0) FROM " . self::t_act() . " WHERE group_chat_id=%s AND user_guid=%s",
            $chat_id, $guid ) );
        $active_days = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT day) FROM " . self::t_act() . " WHERE group_chat_id=%s AND user_guid=%s",
            $chat_id, $guid ) );
        $violations = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::t_vio() . " WHERE group_chat_id=%s AND user_guid=%s",
            $chat_id, $guid ) );
        $xp = class_exists('GRB_GroupEngage') ? GRB_GroupEngage::total_xp( $chat_id, $guid ) : 0;
        $level = class_exists('GRB_GroupEngage') ? GRB_GroupEngage::level_of( $xp )['level'] : 1;

        $age_days = 0;
        if ( $mem && ! empty( $mem->joined_at ) ) {
            $age_days = max( 0, (int) floor( ( time() - strtotime( (string)$mem->joined_at ) ) / DAY_IN_SECONDS ) );
        }

        $score  = 0.0;
        $score += min( $age_days / 30, 1 ) * 20;     // قدمت تا ۲۰
        $score += min( $msgs / 500, 1 ) * 25;        // پیام تا ۲۵
        $score += min( $active_days / 30, 1 ) * 15;  // روزهای فعال تا ۱۵
        $score += min( $level / 20, 1 ) * 20;        // سطح تا ۲۰
        $score += 10;                                // پایه‌ی اعتماد
        if ( $mem && (int)$mem->captcha_pending === 0 ) $score += 5; // عبور از کپچا/شناخته‌شده
        $score -= $violations * 6;                   // هر تخلف ۶-
        if ( $mem && (int)$mem->suspicious === 1 )   $score -= 20;

        return (int) max( 0, min( 100, round( $score ) ) );
    }

    private static function trust_badge( int $s ): string {
        if ( $s >= 80 ) return '🟢 بسیار قابل‌اعتماد';
        if ( $s >= 55 ) return '🟢 قابل‌اعتماد';
        if ( $s >= 35 ) return '🟡 متوسط';
        if ( $s >= 15 ) return '🟠 کم';
        return '🔴 ناشناخته/مشکوک';
    }

    public static function trust_top_text( string $chat_id ): string {
        global $wpdb;
        $guids = (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT user_guid FROM " . self::t_act() . " WHERE group_chat_id=%s
             GROUP BY user_guid ORDER BY SUM(msg_count) DESC LIMIT 30", $chat_id ) );
        if ( ! $guids ) return "🤝 امتیاز اعتماد\n━━━━━━━━━━━━━━━\nهنوز داده‌ی کافی نیست.";

        $list = [];
        foreach ( $guids as $g ) $list[] = [ 'g' => $g, 's' => self::trust_score( $chat_id, $g ) ];
        usort( $list, function( $a, $b ) { return $b['s'] <=> $a['s']; } );
        $list = array_slice( $list, 0, 12 );

        $out = "🤝 امتیاز اعتمادِ اعضا (Trust Score)\n━━━━━━━━━━━━━━━\n";
        $i = 1;
        foreach ( $list as $r ) {
            $bar_len = 10;
            $f = (int) round( $r['s'] / 100 * $bar_len );
            $bar = str_repeat( '▰', max(0,$f) ) . str_repeat( '▱', max(0,$bar_len-$f) );
            $out .= sprintf( "%d. %s\n   %s %d/100\n", $i, self::name( $chat_id, $r['g'] ), $bar, $r['s'] );
            $i++;
        }
        return rtrim( $out );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  ۷) درصد مشارکت اعضا   |  ۶) غیرفعال‌ها ۷/۱۴/۳۰
     * ═══════════════════════════════════════════════════════════════ */

    public static function participation_text( string $chat_id ): string {
        global $wpdb;
        $now = current_time('Y-m-d');
        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(msg_count),0) FROM " . self::t_act() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 30 DAY)", $chat_id, $now ) );
        if ( $total <= 0 ) return "📈 درصد مشارکت\n━━━━━━━━━━━━━━━\nهنوز فعالیتی ثبت نشده.";

        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT user_guid, SUM(msg_count) AS c FROM " . self::t_act() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 30 DAY)
             GROUP BY user_guid ORDER BY c DESC LIMIT 12", $chat_id, $now ) );

        $out = "📈 درصد مشارکت (۳۰ روز اخیر)\n━━━━━━━━━━━━━━━\n";
        foreach ( $rows as $r ) {
            $pct = round( (int)$r->c / $total * 100, 1 );
            $out .= "• " . self::name( $chat_id, (string)$r->user_guid ) . " — {$pct}٪ ({$r->c} پیام)\n";
        }
        return rtrim( $out );
    }

    public static function inactive_text( string $chat_id ): string {
        global $wpdb;
        $now = current_time('mysql');
        $count = function( $days ) use ( $wpdb, $chat_id, $now ) {
            return (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM " . self::t_mem() . "
                 WHERE group_chat_id=%s AND (last_seen IS NULL OR last_seen < DATE_SUB(%s, INTERVAL %d DAY))",
                $chat_id, $now, $days ) );
        };
        $d7 = $count(7); $d14 = $count(14); $d30 = $count(30);

        $sample = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT user_guid, first_name, last_seen FROM " . self::t_mem() . "
             WHERE group_chat_id=%s AND (last_seen IS NULL OR last_seen < DATE_SUB(%s, INTERVAL 7 DAY))
             ORDER BY last_seen ASC LIMIT 12", $chat_id, $now ) );

        $out = "😴 اعضای غیرفعال\n━━━━━━━━━━━━━━━\n"
             . "🔸 بیش از ۷ روز: {$d7}\n"
             . "🔸 بیش از ۱۴ روز: {$d14}\n"
             . "🔸 بیش از ۳۰ روز: {$d30}\n";
        if ( $sample ) {
            $out .= "━━━━━━━━━━━━━━━\nنمونه (قدیمی‌ترین‌ها):\n";
            foreach ( $sample as $r ) {
                $n = ( $r->first_name !== null && $r->first_name !== '' ) ? $r->first_name : self::name( $chat_id, (string)$r->user_guid );
                $out .= "• {$n} — آخرین فعالیت: " . ( $r->last_seen ?: 'نامشخص' ) . "\n";
            }
        }
        return rtrim( $out );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  ۸) پیشنهاد ارتقای اعضای فعال
     * ═══════════════════════════════════════════════════════════════ */

    public static function promotion_text( string $chat_id ): string {
        global $wpdb;
        $now = current_time('Y-m-d');
        $cands = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT user_guid, SUM(msg_count) AS c, COUNT(DISTINCT day) AS d
             FROM " . self::t_act() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 14 DAY)
             GROUP BY user_guid HAVING d >= 5 AND c >= 50
             ORDER BY c DESC LIMIT 30", $chat_id, $now ) );
        if ( ! $cands ) return "⭐ پیشنهاد ارتقا\n━━━━━━━━━━━━━━━\nفعلاً عضوی با شرایطِ ارتقا پیدا نشد (نیاز به فعالیتِ مستمرِ ۲ هفته).";

        $picked = [];
        foreach ( $cands as $r ) {
            $g  = (string) $r->user_guid;
            $ts = self::trust_score( $chat_id, $g );
            $vi = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM " . self::t_vio() . " WHERE group_chat_id=%s AND user_guid=%s", $chat_id, $g ) );
            if ( $ts >= 55 && $vi <= 1 ) {
                $picked[] = [ 'g' => $g, 's' => $ts, 'c' => (int)$r->c, 'd' => (int)$r->d, 'v' => $vi ];
            }
        }
        if ( ! $picked ) return "⭐ پیشنهاد ارتقا\n━━━━━━━━━━━━━━━\nعضوی با اعتمادِ کافی و تخلفِ کم پیدا نشد.";
        usort( $picked, function( $a, $b ) { return $b['s'] <=> $a['s']; } );
        $picked = array_slice( $picked, 0, 8 );

        $out = "⭐ پیشنهادِ ارتقا به ادمین/عضوِ ویژه\n━━━━━━━━━━━━━━━\n"
             . "این اعضا فعالیتِ مستمر و اعتمادِ بالا دارند:\n\n";
        $i = 1;
        foreach ( $picked as $r ) {
            $out .= sprintf(
                "%d. %s\n   🤝 اعتماد: %d/100 | 💬 ۲هفته: %d پیام در %d روز | ⚠️ تخلف: %d\n",
                $i, self::name( $chat_id, $r['g'] ), $r['s'], $r['c'], $r['d'], $r['v']
            );
            $i++;
        }
        $out .= "\nℹ️ برای اعطای نقش، از بخشِ «دسترسی‌ها» استفاده کن.";
        return rtrim( $out );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  ۹) گزارش فعالیت یک کاربر
     * ═══════════════════════════════════════════════════════════════ */

    public static function user_report_text( string $chat_id, string $guid ): string {
        if ( $guid === '' ) return "گزارشِ کاربر — شناسه‌ی معتبر بفرست.";
        global $wpdb;
        $now = current_time('Y-m-d');

        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(msg_count),0) FROM " . self::t_act() . " WHERE group_chat_id=%s AND user_guid=%s",
            $chat_id, $guid ) );
        $week = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(msg_count),0) FROM " . self::t_act() . "
             WHERE group_chat_id=%s AND user_guid=%s AND day >= DATE_SUB(%s, INTERVAL 7 DAY)",
            $chat_id, $guid, $now ) );
        $days = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT day) FROM " . self::t_act() . " WHERE group_chat_id=%s AND user_guid=%s",
            $chat_id, $guid ) );
        $warns = class_exists('GRB_GroupModeration') ? GRB_GroupModeration::warn_count( $chat_id, $guid ) : 0;
        $vio = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::t_vio() . " WHERE group_chat_id=%s AND user_guid=%s", $chat_id, $guid ) );
        $xp = class_exists('GRB_GroupEngage') ? GRB_GroupEngage::total_xp( $chat_id, $guid ) : 0;
        $lvl = class_exists('GRB_GroupEngage') ? GRB_GroupEngage::level_of( $xp )['level'] : 1;
        $mem = $wpdb->get_row( $wpdb->prepare(
            "SELECT joined_at,last_seen FROM " . self::t_mem() . " WHERE group_chat_id=%s AND user_guid=%s LIMIT 1",
            $chat_id, $guid ) );
        $ts = self::trust_score( $chat_id, $guid );
        $invites = class_exists('GRB_GroupMembers') ? GRB_GroupMembers::get_invites( $chat_id, $guid ) : 0;

        // پرتکرارترین ساعت‌های فعالیتِ این کاربر نداریم (hours سراسری است) — صرفِ‌نظر
        return "👤 گزارش فعالیتِ کاربر\n━━━━━━━━━━━━━━━\n"
             . "🔹 " . self::name( $chat_id, $guid ) . " (" . substr( $guid, 0, 14 ) . ")\n"
             . "💬 پیام کل: {$total} | این هفته: {$week}\n"
             . "📆 روزهای فعال: {$days}\n"
             . "⭐ XP: {$xp} (سطح {$lvl})\n"
             . "⚠️ اخطار: {$warns} | تخلف: {$vio}\n"
             . "👥 دعوت‌های ثبت‌شده: {$invites}\n"
             . "🤝 امتیاز اعتماد: {$ts}/100 — " . self::trust_badge( $ts ) . "\n"
             . "🕓 عضویت: " . ( $mem->joined_at ?? 'نامشخص' ) . "\n"
             . "👁 آخرین فعالیت: " . ( $mem->last_seen ?? 'نامشخص' );
    }

    /* ═══════════════════════════════════════════════════════════════
     * ۱۰) ساعات/روزهای شلوغ گروه
     * ═══════════════════════════════════════════════════════════════ */

    public static function busy_text( string $chat_id ): string {
        global $wpdb;
        $now = current_time('Y-m-d');

        $hours = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT hour, SUM(msg_count) AS c FROM " . self::t_hour() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 14 DAY)
             GROUP BY hour ORDER BY c DESC", $chat_id, $now ) );
        if ( ! $hours ) return "⏰ ساعات شلوغ\n━━━━━━━━━━━━━━━\nهنوز داده‌ای نیست. (نیاز به فعال‌بودنِ «آمار»)";

        $top = array_slice( $hours, 0, 3 );
        $top_txt = implode( '، ', array_map( function( $h ) { return sprintf( '%02d:00 (%d)', (int)$h->hour, (int)$h->c ); }, $top ) );

        // روزهای هفته
        $dows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT DAYOFWEEK(day) AS dw, SUM(msg_count) AS c FROM " . self::t_hour() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 30 DAY)
             GROUP BY dw ORDER BY c DESC", $chat_id, $now ) );
        // DAYOFWEEK: 1=یکشنبه ... 7=شنبه
        $fa_dow = [ 1=>'یکشنبه',2=>'دوشنبه',3=>'سه‌شنبه',4=>'چهارشنبه',5=>'پنجشنبه',6=>'جمعه',7=>'شنبه' ];
        $dow_txt = '—';
        if ( $dows ) {
            $best = $dows[0];
            $dow_txt = ( $fa_dow[ (int)$best->dw ] ?? '?' ) . " ({$best->c} پیام)";
        }

        // میانگین روزانه (۱۴ روز)
        $sum14 = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(msg_count),0) FROM " . self::t_act() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 14 DAY)", $chat_id, $now ) );
        $avg = round( $sum14 / 14 );

        // نمودارِ ساده‌ی ساعتی (۲۴ ساعت با بلوک)
        $by_hour = array_fill( 0, 24, 0 );
        foreach ( $hours as $h ) $by_hour[ (int)$h->hour ] = (int)$h->c;
        $max = max( 1, max( $by_hour ) );
        $blocks = [ '▁','▂','▃','▄','▅','▆','▇','█' ];
        $chart = '';
        foreach ( $by_hour as $v ) {
            $idx = (int) round( $v / $max * 7 );
            $chart .= $blocks[ $idx ];
        }

        return "⏰ ساعات و روزهای شلوغ\n━━━━━━━━━━━━━━━\n"
             . "🔥 شلوغ‌ترین ساعت‌ها (۱۴روز): {$top_txt}\n"
             . "📅 شلوغ‌ترین روزِ هفته (۳۰روز): {$dow_txt}\n"
             . "📊 میانگین پیامِ روزانه: {$avg}\n"
             . "━━━━━━━━━━━━━━━\n"
             . "نمودارِ ساعتی (۰ تا ۲۳):\n{$chart}";
    }

    /* ═══════════════════════════════════════════════════════════════
     * ۱۵) پیش‌بینی رشد/افت  (روندِ خطی روی ۱۴ روزِ اخیر — بدونِ AI)
     * ═══════════════════════════════════════════════════════════════ */

    public static function prediction_text( string $chat_id ): string {
        global $wpdb;
        $now = current_time('Y-m-d');
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT day, SUM(msg_count) AS c FROM " . self::t_act() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 13 DAY)
             GROUP BY day ORDER BY day ASC", $chat_id, $now ) );
        if ( count( $rows ) < 4 ) return "🔮 پیش‌بینی روند\n━━━━━━━━━━━━━━━\nبرای پیش‌بینی، حداقل چند روز داده لازم است.";

        // پرکردنِ روزهای خالی با ۰ و آماده‌سازیِ سری
        $map = [];
        foreach ( $rows as $r ) $map[ $r->day ] = (int)$r->c;
        $series = [];
        for ( $i = 13; $i >= 0; $i-- ) {
            $d = date( 'Y-m-d', strtotime( $now . " -{$i} day" ) );
            $series[] = $map[ $d ] ?? 0;
        }
        $n = count( $series );

        // رگرسیونِ خطیِ ساده: y = a + b*x
        $sx = $sy = $sxy = $sxx = 0;
        foreach ( $series as $x => $y ) { $sx += $x; $sy += $y; $sxy += $x*$y; $sxx += $x*$x; }
        $denom = ( $n * $sxx - $sx * $sx );
        $b = $denom != 0 ? ( $n * $sxy - $sx * $sy ) / $denom : 0;
        $a = ( $sy - $b * $sx ) / $n;

        $avg_now  = array_sum( array_slice( $series, -7 ) ) / 7;
        // میانگینِ پیش‌بینیِ هفته‌ی آینده
        $fut = 0;
        for ( $k = $n; $k < $n + 7; $k++ ) $fut += max( 0, $a + $b * $k );
        $avg_fut = $fut / 7;

        $delta = $avg_now > 0 ? round( ( $avg_fut - $avg_now ) / $avg_now * 100 ) : 0;
        if ( $b > 0.5 )       $trend = "📈 روند صعودی — احتمالِ رشد";
        elseif ( $b < -0.5 )  $trend = "📉 روند نزولی — احتمالِ افت";
        else                  $trend = "➖ تقریباً ثابت";

        return "🔮 پیش‌بینی روندِ فعالیت\n━━━━━━━━━━━━━━━\n"
             . "📊 میانگینِ پیامِ روزانه (هفته‌ی جاری): " . round( $avg_now ) . "\n"
             . "🔭 پیش‌بینیِ هفته‌ی آینده: ~" . round( $avg_fut ) . " پیام/روز\n"
             . "📈 تغییرِ موردِانتظار: " . ( $delta >= 0 ? "+{$delta}" : $delta ) . "٪\n"
             . "{$trend}\n"
             . "ℹ️ این پیش‌بینی بر پایه‌ی روندِ ساده‌ی ۱۴ روزِ اخیر است.";
    }

    /* ═══════════════════════════════════════════════════════════════
     * ۱۶) مقایسه‌ی هفته‌ها/ماه
     * ═══════════════════════════════════════════════════════════════ */

    private static function range_stats( string $chat_id, int $from_days, int $to_days ): array {
        global $wpdb;
        $now = current_time('Y-m-d');
        // بازه: [now-from_days , now-to_days)
        $msgs = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(msg_count),0) FROM " . self::t_act() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL %d DAY) AND day < DATE_SUB(%s, INTERVAL %d DAY)",
            $chat_id, $now, $from_days, $now, $to_days ) );
        $users = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT user_guid) FROM " . self::t_act() . "
             WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL %d DAY) AND day < DATE_SUB(%s, INTERVAL %d DAY)",
            $chat_id, $now, $from_days, $now, $to_days ) );
        return [ 'msgs' => $msgs, 'users' => $users ];
    }

    private static function pct( int $a, int $b ): string {
        if ( $b <= 0 ) return $a > 0 ? '📈 جدید' : '—';
        $d = round( ( $a - $b ) / $b * 100 );
        return $d > 0 ? "📈 +{$d}٪" : ( $d < 0 ? "📉 {$d}٪" : '➖ بدون تغییر' );
    }

    public static function compare_text( string $chat_id ): string {
        $this_w = self::range_stats( $chat_id, 7, 0 );
        $last_w = self::range_stats( $chat_id, 14, 7 );
        $this_m = self::range_stats( $chat_id, 30, 0 );
        $last_m = self::range_stats( $chat_id, 60, 30 );

        return "📊 مقایسه‌ی دوره‌ها\n━━━━━━━━━━━━━━━\n"
             . "🗓 این هفته:\n"
             . "   💬 {$this_w['msgs']} پیام | 👥 {$this_w['users']} کاربرِ فعال\n"
             . "🗓 هفته‌ی قبل:\n"
             . "   💬 {$last_w['msgs']} پیام | 👥 {$last_w['users']} کاربرِ فعال\n"
             . "   پیام: " . self::pct( $this_w['msgs'], $last_w['msgs'] )
             . " | کاربر: " . self::pct( $this_w['users'], $last_w['users'] ) . "\n"
             . "━━━━━━━━━━━━━━━\n"
             . "📆 این ماه (۳۰ روز): 💬 {$this_m['msgs']} | 👥 {$this_m['users']}\n"
             . "📆 ماه قبل: 💬 {$last_m['msgs']} | 👥 {$last_m['users']}\n"
             . "   پیام: " . self::pct( $this_m['msgs'], $last_m['msgs'] )
             . " | کاربر: " . self::pct( $this_m['users'], $last_m['users'] );
    }

    /* ═══════════════════════════════════════════════════════════════
     * ۱۸) گزارش هفتگی مدیران
     * ═══════════════════════════════════════════════════════════════ */

    public static function weekly_report_text( string $chat_id ): string {
        global $wpdb;
        $now = current_time('Y-m-d');
        $members = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::t_mem() . " WHERE group_chat_id=%s", $chat_id ) );
        $tw = self::range_stats( $chat_id, 7, 0 );
        $lw = self::range_stats( $chat_id, 14, 7 );
        $new_w = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::t_mem() . " WHERE group_chat_id=%s AND joined_at >= DATE_SUB(%s, INTERVAL 7 DAY)",
            $chat_id, current_time('mysql') ) );
        $vio_w = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::t_vio() . " WHERE group_chat_id=%s AND created_at >= DATE_SUB(%s, INTERVAL 7 DAY)",
            $chat_id, current_time('mysql') ) );
        $inactive7 = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::t_mem() . "
             WHERE group_chat_id=%s AND (last_seen IS NULL OR last_seen < DATE_SUB(%s, INTERVAL 7 DAY))",
            $chat_id, current_time('mysql') ) );

        $top = class_exists('GRB_GroupEngage') ? GRB_GroupEngage::leaderboard_text( $chat_id, 'week' ) : '';
        // فقط ۳ خطِ اولِ جدول
        $top_lines = array_slice( explode( "\n", $top ), 2, 3 );
        $top_short = trim( implode( "\n", $top_lines ) );

        $out = "📋 گزارش هفتگیِ گروه\n━━━━━━━━━━━━━━━\n"
             . "👥 اعضای ثبت‌شده: {$members}\n"
             . "💬 پیامِ این هفته: {$tw['msgs']} (" . self::pct( $tw['msgs'], $lw['msgs'] ) . ")\n"
             . "🔥 کاربرِ فعال: {$tw['users']} (" . self::pct( $tw['users'], $lw['users'] ) . ")\n"
             . "➕ عضوِ جدید: {$new_w}\n"
             . "😴 غیرفعالِ ۷روز: {$inactive7}\n"
             . "⚠️ تخلفاتِ ثبت‌شده: {$vio_w}\n";
        if ( GRB_GroupSettings::is_on( $chat_id, 'mood_track' ) ) {
            $md = (array) $wpdb->get_row( $wpdb->prepare(
                "SELECT SUM(msg) m,SUM(pos) p,SUM(neg) n,SUM(conflict) c FROM " . self::t_mood() . "
                 WHERE group_chat_id=%s AND day >= DATE_SUB(%s, INTERVAL 7 DAY)", $chat_id, $now ), ARRAY_A );
            [ $e, $lbl ] = self::mood_label( (int)($md['p']??0), (int)($md['n']??0), (int)($md['c']??0), (int)($md['m']??0) );
            $out .= "🧭 جوِ کلیِ هفته: {$e} {$lbl}\n";
        }
        if ( $top_short !== '' ) $out .= "━━━━━━━━━━━━━━━\n🏆 برترین‌های هفته:\n{$top_short}\n";
        return rtrim( $out );
    }

    /* ───────────────────────── cron روزانه (+ کارهای هفتگیِ جمعه‌شب) ───────────────────────── */

    public static function cron_daily(): void {
        if ( ! class_exists('GRB_GroupManage') ) return;
        $is_friday = ( (int) current_time('w') === 5 ); // 5 = جمعه
        foreach ( GRB_GroupManage::all_groups() as $g ) {
            $gc = (string) ( $g->chat_id ?? '' );
            if ( $gc === '' ) continue;

            if ( class_exists('GRB_GroupEvents') ) {
                if ( GRB_GroupSettings::is_on( $gc, 'top_daily' ) )  GRB_GroupEvents::announce_top( $gc, 'day' );
                if ( $is_friday ) {
                    if ( GRB_GroupSettings::is_on( $gc, 'top_weekly' ) )   GRB_GroupEvents::announce_top( $gc, 'week' );
                    if ( GRB_GroupSettings::is_on( $gc, 'weekly_league' ) ) GRB_GroupEvents::league_close( $gc );
                }
            }

            if ( $is_friday && GRB_GroupSettings::is_on( $gc, 'weekly_report' ) ) {
                GRB_GroupManage::notify_owner( $gc, self::weekly_report_text( $gc ), 'weekly_report', 6 * HOUR_IN_SECONDS );
            }
        }
    }
}
