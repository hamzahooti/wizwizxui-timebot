<?php
/**
 * GRB_GroupCast — انتشار مرحله‌ای پیام در گروه‌های منتخبِ اکانت سلف روبیکا
 *
 * منطق:
 *   • گروه‌ها به‌صورت دستی از لیستِ گروه‌هایی که اکانت در آن‌ها عضو است انتخاب می‌شوند
 *   • ارسال در پس‌زمینه با cron انجام می‌شود؛ بین هر دو گروه یک فاصله‌ی زمانی
 *     (تصادفی بین min و max) رعایت می‌شود تا فشار روی API نیاید
 *   • امکان توقف فرآیند، نمایش پیشرفت لحظه‌ای و تاریخچه‌ی ۲۰ کمپین آخر
 *
 * تفاوت با GRB_Broadcast:
 *   GRB_Broadcast به «کاربرانِ» ربات (chat_id) پیام می‌دهد و از Bot API استفاده می‌کند؛
 *   این کلاس پیام را در «گروه‌ها» منتشر می‌کند و از اکانت سلف (GRB_Rubino) بهره می‌برد.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_GroupCast {

    const OPT_CURRENT = 'grb_groupcast_current';
    const OPT_HISTORY = 'grb_groupcast_history';
    const OPT_GROUPS  = 'grb_groupcast_groups';
    const MAX_HISTORY = 20;
    const MIN_DELAY   = 5;    // کف مجاز فاصله‌ی بین دو ارسال (ثانیه)
    const MAX_DELAY   = 300;  // سقف مجاز
    const HARD_CAP    = 200;  // حداکثر تعداد گروه در یک کمپین

    // ─── کشِ لیست گروه‌ها (برای نمایش در فرم) ──────────────────────────
    public static function refresh_groups(): array {
        if ( ! class_exists('GRB_Rubino') || ! GRB_Rubino::is_logged_in() ) {
            return [ 'ok' => false, 'count' => 0, 'error' => 'اکانت روبیکا (روبینو) لاگین نیست' ];
        }
        $groups = GRB_Rubino::get_my_groups();
        update_option( self::OPT_GROUPS, [
            'time'   => time(),
            'groups' => $groups,
        ], false );
        return [ 'ok' => true, 'count' => count( $groups ), 'error' => null ];
    }

    public static function get_groups(): array {
        $g = get_option( self::OPT_GROUPS, [] );
        return is_array( $g ) ? $g : [];
    }

    // ─── شروع کمپین ───────────────────────────────────────────────────
    /**
     * @param string         $message    متن پیام
     * @param array<string>  $guids      guid گروه‌های انتخاب‌شده
     * @param int            $min_delay  حداقل فاصله بین ارسال‌ها (ثانیه)
     * @param int            $max_delay  حداکثر فاصله بین ارسال‌ها (ثانیه)
     * @return array{success:bool,message:string,total?:int}
     */
    public static function start( string $message, array $guids, int $min_delay, int $max_delay ): array {
        $current = self::get_current();
        if ( ! empty( $current ) && in_array( ( $current['status'] ?? '' ), [ 'queued', 'running' ], true ) ) {
            return [ 'success' => false, 'message' => 'یک کمپین در حال اجراست. ابتدا آن را متوقف کنید.' ];
        }
        if ( ! class_exists('GRB_Rubino') || ! GRB_Rubino::is_logged_in() ) {
            return [ 'success' => false, 'message' => 'اکانت روبیکا (روبینو) لاگین نیست.' ];
        }

        $message = trim( $message );
        if ( $message === '' ) {
            return [ 'success' => false, 'message' => 'متن پیام خالی است.' ];
        }
        if ( mb_strlen( $message ) > 4000 ) {
            return [ 'success' => false, 'message' => 'متن پیام بیش از حد مجاز است (حداکثر ۴۰۰۰ کاراکتر).' ];
        }

        // فقط guidهایی پذیرفته می‌شوند که در لیستِ کش‌شده‌ی گروه‌های خودِ کاربر باشند
        $known = [];
        $cache = self::get_groups();
        foreach ( ( $cache['groups'] ?? [] ) as $g ) {
            if ( ! empty( $g['guid'] ) ) {
                $known[ $g['guid'] ] = $g['title'] ?? 'بدون‌نام';
            }
        }

        $targets = [];
        foreach ( array_unique( $guids ) as $guid ) {
            $guid = trim( (string) $guid );
            if ( $guid === '' || ! isset( $known[ $guid ] ) ) continue;
            $targets[] = [ 'guid' => $guid, 'title' => $known[ $guid ] ];
        }

        if ( empty( $targets ) ) {
            return [ 'success' => false, 'message' => 'هیچ گروه معتبری انتخاب نشده است. ابتدا لیست گروه‌ها را به‌روزرسانی کنید.' ];
        }
        if ( count( $targets ) > self::HARD_CAP ) {
            return [ 'success' => false, 'message' => 'تعداد گروه‌ها بیش از حد مجاز است (حداکثر ' . self::HARD_CAP . ').' ];
        }

        $min_delay = max( self::MIN_DELAY, min( self::MAX_DELAY, $min_delay ) );
        $max_delay = max( $min_delay,      min( self::MAX_DELAY, $max_delay ) );

        $current = [
            'id'          => uniqid( 'gc_', true ),
            'message'     => $message,
            'targets'     => $targets,
            'total'       => count( $targets ),
            'sent'        => 0,
            'failed'      => 0,
            'failed_list' => [],
            'min_delay'   => $min_delay,
            'max_delay'   => $max_delay,
            'started'     => current_time('mysql'),
            'finished'    => null,
            'status'      => 'queued',
            'last_error'  => '',
        ];
        update_option( self::OPT_CURRENT, $current, false );

        wp_clear_scheduled_hook( 'grb_groupcast_tick' );
        wp_schedule_single_event( time() + 1, 'grb_groupcast_tick' );

        return [ 'success' => true, 'message' => 'کمپین آغاز شد', 'total' => count( $targets ) ];
    }

    // ─── یک تیک: ارسال به یک گروه و زمان‌بندی تیک بعدی ─────────────────
    public static function run_tick(): void {
        $current = self::get_current();
        if ( empty( $current ) || empty( $current['targets'] ) ) return;
        if ( in_array( ( $current['status'] ?? '' ), [ 'done', 'stopped' ], true ) ) return;

        $current['status'] = 'running';
        $targets = $current['targets'];
        $target  = array_shift( $targets );

        $r = GRB_Rubino::send_group_message( (string) $target['guid'], (string) $current['message'] );
        if ( ! empty( $r['ok'] ) ) {
            $current['sent'] = (int) $current['sent'] + 1;
        } else {
            $current['failed']     = (int) $current['failed'] + 1;
            $current['last_error'] = $target['title'] . ': ' . ( $r['error'] ?? 'نامشخص' );
            $fl   = (array) ( $current['failed_list'] ?? [] );
            $fl[] = [ 'title' => $target['title'], 'error' => $r['error'] ?? 'نامشخص' ];
            $current['failed_list'] = array_slice( $fl, -50 );
        }

        $current['targets'] = $targets;

        // تمام شد؟
        if ( empty( $targets ) ) {
            $current['status']   = 'done';
            $current['finished'] = current_time('mysql');
            self::archive( $current );
            delete_option( self::OPT_CURRENT );
            return;
        }

        update_option( self::OPT_CURRENT, $current, false );

        // زمان‌بندی تیک بعدی با فاصله‌ی تصادفی
        $min = (int) ( $current['min_delay'] ?? self::MIN_DELAY );
        $max = (int) ( $current['max_delay'] ?? self::MAX_DELAY );
        try {
            $delay = random_int( $min, max( $min, $max ) );
        } catch ( \Exception $e ) {
            $delay = $min;
        }
        wp_schedule_single_event( time() + max( 1, $delay ), 'grb_groupcast_tick' );
    }

    // ─── توقف کمپین ───────────────────────────────────────────────────
    public static function stop(): array {
        $current = self::get_current();
        if ( empty( $current ) ) {
            return [ 'success' => false, 'message' => 'کمپین فعالی وجود ندارد.' ];
        }
        $current['status']   = 'stopped';
        $current['finished'] = current_time('mysql');
        self::archive( $current );
        delete_option( self::OPT_CURRENT );
        wp_clear_scheduled_hook( 'grb_groupcast_tick' );
        return [ 'success' => true, 'message' => 'کمپین متوقف شد.' ];
    }

    // ─── بایگانی ──────────────────────────────────────────────────────
    private static function archive( array $c ): void {
        unset( $c['targets'] ); // لیست کامل گروه‌ها را در تاریخچه نگه نمی‌داریم
        $history = get_option( self::OPT_HISTORY, [] );
        if ( ! is_array( $history ) ) $history = [];
        array_unshift( $history, $c );
        if ( count( $history ) > self::MAX_HISTORY ) {
            $history = array_slice( $history, 0, self::MAX_HISTORY );
        }
        update_option( self::OPT_HISTORY, $history, false );
    }

    public static function get_current(): array {
        $c = get_option( self::OPT_CURRENT, [] );
        return is_array( $c ) ? $c : [];
    }

    public static function get_history(): array {
        $h = get_option( self::OPT_HISTORY, [] );
        return is_array( $h ) ? $h : [];
    }
}
