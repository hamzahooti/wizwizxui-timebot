<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupEvents — رویدادها و مأموریت‌های گروه (بدونِ هوش مصنوعی)
 *
 *  • مأموریت‌های گروهی روزانه (هدفِ پیام) + جایزه‌ی XP   [توگل missions_enabled]
 *  • لیگ هفتگی با ریست خودکار + اعلام برندگان            [توگل weekly_league]
 *  • اعلامِ فعال‌ترین عضوِ روز/هفته                       [توگل top_daily / top_weekly]
 *  • مسابقاتِ زمان‌بندی‌شده (نظرسنجی/کوییز روزانه)         [توگل contests_enabled]
 *
 * اجراهای خودکار:
 *   - تیکِ دقیقه‌ای (grb_gevents_tick) → اجرای مسابقه‌ی زمان‌بندی‌شده در ساعتِ تعیین‌شده
 *   - کارهای روز/هفته از داخلِ GRB_GroupInsights::cron_daily فراخوانی می‌شوند
 */
class GRB_GroupEvents {

    private static function p(): string { global $wpdb; return $wpdb->prefix; }
    private static function t_act(): string  { return self::p() . 'grb_group_activity'; }
    private static function t_mlog(): string { return self::p() . 'grb_group_mission_log'; }

    public static function init(): void {
        add_action( 'grb_gevents_tick', [ __CLASS__, 'tick_contests' ] );
        if ( function_exists('wp_next_scheduled') && ! wp_next_scheduled('grb_gevents_tick') ) {
            wp_schedule_event( time() + 50, 'grb_every_minute', 'grb_gevents_tick' );
        }
    }

    /* ═══════════════════════════════════════════════════════════════
     * ۱۴) مأموریت‌های گروهی  (هدفِ پیامِ روزانه)
     * ═══════════════════════════════════════════════════════════════ */

    /** در هر پیامِ عضوِ عادی صدا زده می‌شود */
    public static function on_message( string $chat_id, string $guid, string $text ): void {
        if ( ! class_exists('GRB_GroupSettings') ) return;
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'missions_enabled' ) ) return;
        if ( $guid === '' ) return;

        $target = (int) GRB_GroupSettings::get( $chat_id, 'mission_msg_target', 100 );
        if ( $target <= 0 ) return;

        // پیامِ امروزِ کاربر
        global $wpdb;
        $day = current_time('Y-m-d');
        $cnt = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT msg_count FROM " . self::t_act() . " WHERE group_chat_id=%s AND user_guid=%s AND day=%s",
            $chat_id, $guid, $day ) );
        if ( $cnt < $target ) return;

        // جلوگیری از اعطای تکراری در همان روز
        $exists = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::t_mlog() . " WHERE group_chat_id=%s AND user_guid=%s AND day=%s AND kind=%s",
            $chat_id, $guid, $day, 'daily_msg' ) );
        if ( $exists > 0 ) return;

        $reward = (int) GRB_GroupSettings::get( $chat_id, 'mission_reward_xp', 50 );
        $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO " . self::t_mlog() . " (group_chat_id,user_guid,day,kind,created_at)
             VALUES (%s,%s,%s,%s,%s)",
            $chat_id, $guid, $day, 'daily_msg', current_time('mysql') ) );
        // اعطای XP (همان جدولِ فعالیت)
        $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::t_act() . " SET xp = xp + %d WHERE group_chat_id=%s AND user_guid=%s AND day=%s",
            $reward, $chat_id, $guid, $day ) );

        $name = class_exists('GRB_GroupInsights') ? GRB_GroupInsights::name( $chat_id, $guid ) : substr( $guid, 0, 12 );
        if ( class_exists('GRB_API') ) {
            GRB_API::send_message( $chat_id,
                "🎯 مأموریتِ روزانه انجام شد!\n👤 {$name} با ارسالِ {$target} پیام، 🎁 {$reward} امتیازِ XP گرفت. آفرین! 🏅" );
        }
    }

    public static function mission_text( string $chat_id ): string {
        $on = GRB_GroupSettings::is_on( $chat_id, 'missions_enabled' );
        $target = (int) GRB_GroupSettings::get( $chat_id, 'mission_msg_target', 100 );
        $reward = (int) GRB_GroupSettings::get( $chat_id, 'mission_reward_xp', 50 );
        $head = $on ? '✅ فعال' : '⬜️ غیرفعال';

        global $wpdb;
        $day = current_time('Y-m-d');
        $done = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::t_mlog() . " WHERE group_chat_id=%s AND day=%s AND kind=%s",
            $chat_id, $day, 'daily_msg' ) );

        return "🎯 مأموریتِ گروهی ({$head})\n━━━━━━━━━━━━━━━\n"
             . "📨 مأموریتِ امروز: ارسالِ {$target} پیام\n"
             . "🎁 جایزه: {$reward} امتیازِ XP\n"
             . "🏅 انجام‌دهندگانِ امروز: {$done} نفر\n\n"
             . "ℹ️ مقدارِ هدف/جایزه از «تنظیماتِ رویدادها» قابل تغییر است.";
    }

    /* ═══════════════════════════════════════════════════════════════
     * ۱۲) لیگ هفتگی   |  ۱۳) فعال‌ترین عضوِ روز/هفته
     * ═══════════════════════════════════════════════════════════════ */

    public static function league_text( string $chat_id ): string {
        $on  = GRB_GroupSettings::is_on( $chat_id, 'weekly_league' ) ? '✅ فعال' : '⬜️ غیرفعال';
        $lb  = class_exists('GRB_GroupEngage') ? GRB_GroupEngage::leaderboard_text( $chat_id, 'week' ) : '';
        return "🏆 لیگ هفتگی ({$on})\n━━━━━━━━━━━━━━━\n"
             . ( trim($lb) !== '' ? $lb : 'هنوز فعالیتی این هفته ثبت نشده.' )
             . "\n\nℹ️ هر جمعه شب برندگانِ هفته در گروه اعلام و لیگِ جدید آغاز می‌شود.";
    }

    /** پایانِ هفته: اعلامِ برندگان (با cron جمعه‌شب) */
    public static function league_close( string $chat_id ): void {
        if ( ! class_exists('GRB_GroupEngage') || ! class_exists('GRB_API') ) return;
        // جلوگیری از اعلانِ تکراری در همان هفته
        $week_key = current_time('o') . '-' . current_time('W');
        if ( GRB_GroupSettings::get( $chat_id, 'league_last_week', '' ) === $week_key ) return;
        GRB_GroupSettings::set( $chat_id, 'league_last_week', $week_key );

        $lb = GRB_GroupEngage::leaderboard_text( $chat_id, 'week' );
        $lines = array_slice( explode( "\n", $lb ), 2, 3 );
        $top = trim( implode( "\n", $lines ) );
        if ( $top === '' ) return;
        GRB_API::send_message( $chat_id,
            "🏁 پایانِ لیگِ این هفته!\n━━━━━━━━━━━━━━━\n🥇 برترین‌های هفته:\n{$top}\n\n"
          . "تبریک به برندگان! 🎉 لیگِ جدید از همین حالا شروع شد — موفق باشید." );
    }

    /** اعلامِ فعال‌ترین عضو ($period = day|week) */
    public static function announce_top( string $chat_id, string $period ): void {
        if ( ! class_exists('GRB_GroupEngage') || ! class_exists('GRB_API') ) return;
        $key = 'top_last_' . $period;
        $stamp = $period === 'day' ? current_time('Y-m-d') : ( current_time('o') . '-' . current_time('W') );
        if ( GRB_GroupSettings::get( $chat_id, $key, '' ) === $stamp ) return;
        GRB_GroupSettings::set( $chat_id, $key, $stamp );

        $lb = GRB_GroupEngage::leaderboard_text( $chat_id, $period );
        $lines = array_slice( explode( "\n", $lb ), 2, 3 );
        $top = trim( implode( "\n", $lines ) );
        if ( $top === '' ) return;
        $title = $period === 'day' ? 'فعال‌ترین‌های امروز ☀️' : 'فعال‌ترین‌های این هفته 📅';
        GRB_API::send_message( $chat_id, "🌟 {$title}\n━━━━━━━━━━━━━━━\n{$top}\n\nدستِ همگی درد نکنه! 🙌" );
    }

    /* ═══════════════════════════════════════════════════════════════
     * ۱۱) مسابقاتِ زمان‌بندی‌شده  (نظرسنجی/کوییزِ روزانه via sendPoll)
     * ═══════════════════════════════════════════════════════════════ */

    /** بانکِ پیش‌فرضِ سوالاتِ سرگرمی (فرمت: «سوال | گزینه | گزینه | …») */
    private static function default_bank(): array {
        return [
            'کدوم فصلِ سال رو بیشتر دوست داری؟ | بهار | تابستان | پاییز | زمستان',
            'بهترین زمانِ روز برای کار/درس؟ | صبح زود | ظهر | عصر | شب',
            'چای یا قهوه؟ | چای | قهوه | هیچ‌کدوم | جفتش',
            'تعطیلاتِ ایده‌آل؟ | دریا | کوه | شهرگردی | خونه‌موندن',
            'بیشتر اهلِ کدومی؟ | کتاب | فیلم | بازی | موسیقی',
            'صبحونه‌ی محبوبت؟ | نون‌پنیر | املت | عسل‌وکره | چیزی نمی‌خورم',
            'اگه یه ابرقدرت داشتی؟ | پرواز | نامرئی‌شدن | تله‌پورت | ذهن‌خوانی',
            'بیشتر کجا فعالی؟ | صبح‌ها | بعدازظهر | شب‌ها | همه‌ی روز',
        ];
    }

    private static function pick_question( string $chat_id ): array {
        $custom = (array) GRB_GroupSettings::get( $chat_id, 'contest_questions', [] );
        $bank = ! empty( $custom ) ? $custom : self::default_bank();
        $raw = $bank[ array_rand( $bank ) ];
        $parts = array_values( array_filter( array_map( 'trim', explode( '|', (string) $raw ) ), 'strlen' ) );
        if ( count( $parts ) < 3 ) return [];
        $q = array_shift( $parts );
        return [ 'q' => $q, 'options' => array_slice( $parts, 0, 10 ) ];
    }

    /** تیکِ دقیقه‌ای: مسابقه را در ساعتِ تعیین‌شده اجرا می‌کند */
    public static function tick_contests(): void {
        if ( ! class_exists('GRB_GroupManage') || ! class_exists('GRB_API') ) return;
        $hour = (int) current_time('G');
        $day  = current_time('Y-m-d');

        foreach ( GRB_GroupManage::all_groups() as $g ) {
            $gc = (string) ( $g->chat_id ?? '' );
            if ( $gc === '' ) continue;
            if ( ! GRB_GroupSettings::is_on( $gc, 'contests_enabled' ) ) continue;

            $want = (int) GRB_GroupSettings::get( $gc, 'contest_hour', 21 );
            if ( $hour !== $want ) continue;

            // یک‌بار در روز
            $done_key = 'grb_contest_' . substr( md5( $gc ), 0, 16 ) . '_' . $day;
            if ( get_transient( $done_key ) ) continue;
            set_transient( $done_key, 1, DAY_IN_SECONDS );

            $qa = self::pick_question( $gc );
            if ( empty( $qa ) ) continue;

            GRB_API::send_message( $gc, "🎯 مسابقه‌ی امروز شروع شد!\nبه نظرسنجیِ زیر رأی بده 👇" );
            GRB_API::send_raw( 'sendPoll', [
                'chat_id'      => $gc,
                'question'     => $qa['q'],
                'options'      => $qa['options'],
                'is_anonymous' => false,
            ] );
            if ( class_exists('GRB_GroupLogs') ) {
                GRB_GroupLogs::add( $gc, 'contest', '', [ 'q' => mb_substr( $qa['q'], 0, 120 ) ] );
            }
        }
    }

    public static function contest_text( string $chat_id ): string {
        $on   = GRB_GroupSettings::is_on( $chat_id, 'contests_enabled' ) ? '✅ فعال' : '⬜️ غیرفعال';
        $hour = (int) GRB_GroupSettings::get( $chat_id, 'contest_hour', 21 );
        $custom = (array) GRB_GroupSettings::get( $chat_id, 'contest_questions', [] );
        return "🎲 مسابقه‌ی زمان‌بندی‌شده ({$on})\n━━━━━━━━━━━━━━━\n"
             . sprintf( "⏰ ساعتِ اجرا: هر روز %02d:00\n", $hour )
             . "❓ سوالاتِ سفارشی: " . count( $custom ) . " مورد\n"
             . ( empty( $custom ) ? "(در صورتِ نبودِ سوالِ سفارشی، از بانکِ پیش‌فرض استفاده می‌شود)\n" : "" )
             . "\nℹ️ هر روز در ساعتِ تعیین‌شده یک نظرسنجیِ مسابقه‌ای در گروه ارسال می‌شود.";
    }
}
