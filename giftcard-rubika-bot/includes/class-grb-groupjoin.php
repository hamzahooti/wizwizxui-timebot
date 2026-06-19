<?php
/**
 * GRB_GroupJoin — افزودن مرحله‌ای یک حساب/ربات به گروه‌های منتخبِ اکانت سلف
 *
 * منطق (هم‌خوان با GRB_GroupCast):
 *   • فقط گروه‌هایی فهرست می‌شوند که اکانت سلف در آن‌ها «مدیر/مالک» است
 *     (یعنی مجوز افزودن عضو دارد) — از GRB_Rubino::get_admin_groups().
 *   • کاربر یک حساب/ربات هدف و چند گروه را انتخاب و «تأیید» می‌کند.
 *   • افزودن در پس‌زمینه با cron انجام می‌شود؛ بین هر دو گروه یک فاصله‌ی
 *     زمانی تصادفی (بین min و max) رعایت می‌شود تا محدودیت نرخ پلتفرم نقض نشود.
 *   • امکان توقف فرآیند، نمایش پیشرفت لحظه‌ای و تاریخچه‌ی ۲۰ عملیات آخر.
 *
 * تفاوت با GRB_GroupCast:
 *   GroupCast «پیام» در گروه‌ها منتشر می‌کند؛ این کلاس یک «عضو» (حساب/ربات)
 *   به گروه‌ها اضافه می‌کند.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_GroupJoin {

    const OPT_CURRENT = 'grb_groupjoin_current';
    const OPT_HISTORY = 'grb_groupjoin_history';
    const OPT_GROUPS  = 'grb_groupjoin_groups';
    const MAX_HISTORY = 20;
    const MIN_DELAY   = 8;    // کف مجاز فاصله‌ی بین دو افزودن (ثانیه)
    const MAX_DELAY   = 300;  // سقف مجاز
    const HARD_CAP    = 50;   // حداکثر تعداد گروه در یک عملیات

    // ─── کشِ لیست گروه‌های مدیریتی (برای نمایش در فرم) ──────────────────
    public static function refresh_groups(): array {
        if ( ! class_exists('GRB_Rubino') || ! GRB_Rubino::is_logged_in() ) {
            return [ 'ok' => false, 'count' => 0, 'error' => 'اکانت روبیکا (روبینو) لاگین نیست' ];
        }
        $groups = GRB_Rubino::get_admin_groups();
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

    // ─── شروع عملیات افزودن ────────────────────────────────────────────
    /**
     * @param string         $target_guid  guid حساب/ربات هدف
     * @param string         $target_label برچسب نمایشی هدف (username یا نام)
     * @param array<string>  $guids        guid گروه‌های انتخاب‌شده
     * @param int            $min_delay    حداقل فاصله بین افزودن‌ها (ثانیه)
     * @param int            $max_delay    حداکثر فاصله بین افزودن‌ها (ثانیه)
     * @return array{success:bool,message:string,total?:int}
     */
    public static function start( string $target_guid, string $target_label, array $guids, int $min_delay, int $max_delay ): array {
        $current = self::get_current();
        if ( ! empty( $current ) && in_array( ( $current['status'] ?? '' ), [ 'queued', 'running' ], true ) ) {
            return [ 'success' => false, 'message' => 'یک عملیات در حال اجراست. ابتدا آن را متوقف کنید.' ];
        }
        if ( ! class_exists('GRB_Rubino') || ! GRB_Rubino::is_logged_in() ) {
            return [ 'success' => false, 'message' => 'اکانت روبیکا (روبینو) لاگین نیست.' ];
        }

        $target_guid  = trim( $target_guid );
        $target_label = trim( $target_label ) ?: $target_guid;
        if ( $target_guid === '' ) {
            return [ 'success' => false, 'message' => 'حساب/ربات هدف مشخص نشده است.' ];
        }

        // فقط guidهایی پذیرفته می‌شوند که در لیستِ کش‌شده‌ی گروه‌های مدیریتی باشند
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
            // جلوگیری از افزودن هدف به خودِ گروهِ هدف (در صورت تطابق guid)
            if ( $guid === $target_guid ) continue;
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
            'id'           => uniqid( 'gj_', true ),
            'target_guid'  => $target_guid,
            'target_label' => $target_label,
            'targets'      => $targets,
            'total'        => count( $targets ),
            'added'        => 0,
            'failed'       => 0,
            'failed_list'  => [],
            'min_delay'    => $min_delay,
            'max_delay'    => $max_delay,
            'started'      => current_time('mysql'),
            'finished'     => null,
            'status'       => 'queued',
            'last_error'   => '',
        ];
        update_option( self::OPT_CURRENT, $current, false );

        wp_clear_scheduled_hook( 'grb_groupjoin_tick' );
        wp_schedule_single_event( time() + 1, 'grb_groupjoin_tick' );

        return [ 'success' => true, 'message' => 'عملیات آغاز شد', 'total' => count( $targets ) ];
    }

    // ─── یک تیک: افزودن به یک گروه و زمان‌بندی تیک بعدی ────────────────
    public static function run_tick(): void {
        $current = self::get_current();
        if ( empty( $current ) || empty( $current['targets'] ) ) return;
        if ( in_array( ( $current['status'] ?? '' ), [ 'done', 'stopped' ], true ) ) return;

        $current['status'] = 'running';
        $targets = $current['targets'];
        $group   = array_shift( $targets );

        $r = GRB_Rubino::add_group_members(
            (string) $group['guid'],
            [ (string) $current['target_guid'] ]
        );
        if ( ! empty( $r['ok'] ) ) {
            $current['added'] = (int) $current['added'] + 1;
        } else {
            $current['failed']     = (int) $current['failed'] + 1;
            $current['last_error'] = $group['title'] . ': ' . ( $r['error'] ?? 'نامشخص' );
            $fl   = (array) ( $current['failed_list'] ?? [] );
            $fl[] = [ 'title' => $group['title'], 'error' => $r['error'] ?? 'نامشخص' ];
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
        wp_schedule_single_event( time() + max( 1, $delay ), 'grb_groupjoin_tick' );
    }

    // ─── توقف عملیات ───────────────────────────────────────────────────
    public static function stop(): array {
        $current = self::get_current();
        if ( empty( $current ) ) {
            return [ 'success' => false, 'message' => 'عملیات فعالی وجود ندارد.' ];
        }
        $current['status']   = 'stopped';
        $current['finished'] = current_time('mysql');
        self::archive( $current );
        delete_option( self::OPT_CURRENT );
        wp_clear_scheduled_hook( 'grb_groupjoin_tick' );
        return [ 'success' => true, 'message' => 'عملیات متوقف شد.' ];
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
