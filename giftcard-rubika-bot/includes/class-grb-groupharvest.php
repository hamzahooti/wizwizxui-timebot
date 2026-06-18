<?php
/**
 * GRB_GroupHarvest — جمع‌آوری لینک گروه‌ها از یک کانال و عضویت مرحله‌ای اکانت سلف
 *
 * جریان:
 *   ۱) کاربر لینک/یوزرنیم کانالی را وارد می‌کند که لینک‌های دعوت گروه‌ها در آن پست شده‌اند.
 *   ۲) اسکریپت پیام‌های آن کانال را می‌خواند و همه‌ی لینک‌های rubika.ir/joing/... را استخراج می‌کند.
 *   ۳) پس از تأیید، اکانت سلف (نه ربات) یک‌به‌یک در گروه‌ها join می‌کند — با فاصله‌ی
 *      زمانی تصادفی برای رعایت محدودیت نرخ پلتفرم؛ هر لحظه قابل توقف است.
 *
 * هم‌خوان با الگوی GRB_GroupCast / GRB_GroupJoin (state در option + کرون tick).
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_GroupHarvest {

    const OPT_CURRENT = 'grb_groupharvest_current';
    const OPT_HISTORY = 'grb_groupharvest_history';
    const OPT_LINKS   = 'grb_groupharvest_links';
    const OPT_JOINED  = 'grb_groupharvest_joined'; // هشِ گروه‌هایی که قبلاً عضو شده‌ایم
    const MAX_HISTORY = 20;
    const MAX_JOINED  = 10000; // سقف نگه‌داریِ سابقه‌ی عضویت
    const MIN_DELAY   = 10;   // کف مجاز فاصله‌ی بین دو عضویت (ثانیه)
    const MAX_DELAY   = 600;  // سقف مجاز
    const HARD_CAP    = 700;  // حداکثر تعداد گروه در یک عملیات
    const ACCT_BATCH          = 10;    // تعداد عضویت با هر اکانت پیش از چرخش به اکانت بعدی
    const PER_ACCT_FAIL_LIMIT = 11;    // خطای پیاپیِ یک اکانت تا کنار گذاشتن و چرخش
    const RESUME_AFTER        = 14400; // فاصله تا شروع خودکار مجدد (ثانیه) = ۴ ساعت
    const MAX_RESUMES         = 3;     // حداکثر تلاش خودکارِ مجدد

    // ─── استخراج لینک‌های گروه از متن ──────────────────────────────────
    /**
     * همه‌ی لینک‌های دعوتِ گروه (rubika.ir/joing/HASH) را از یک متن برمی‌گرداند.
     * @return array<int,string> لینک‌های یکتا (نرمال‌شده با https)
     */
    public static function extract_group_links( string $text ): array {
        $out = [];
        if ( preg_match_all( '~(?:https?://)?rubika\.ir/joing/[A-Za-z0-9]+~i', $text, $m ) ) {
            foreach ( $m[0] as $l ) {
                $l = preg_replace( '~^https?://~i', '', $l );
                $out[] = 'https://' . $l;
            }
        }
        return $out;
    }

    // ─── اسکن کانال و کش کردن لینک‌ها ──────────────────────────────────
    /**
     * @return array{ok:bool,count:int,scanned:int,error:?string}
     */
    public static function scan( string $channel, int $max_messages = 300 ): array {
        if ( ! class_exists('GRB_Rubino') || ! GRB_Rubino::is_logged_in() ) {
            return [ 'ok'=>false, 'count'=>0, 'scanned'=>0, 'error'=>'اکانت روبیکا (روبینو) لاگین نیست' ];
        }
        $channel = trim( $channel );
        if ( $channel === '' ) {
            return [ 'ok'=>false, 'count'=>0, 'scanned'=>0, 'error'=>'لینک/یوزرنیم کانال خالی است' ];
        }

        $r = GRB_Rubino::get_channel_messages( $channel, $max_messages );
        if ( empty($r['ok']) ) {
            return [ 'ok'=>false, 'count'=>0, 'scanned'=>0, 'error'=>$r['error'] ?? 'خطا در خواندن پیام‌های کانال' ];
        }

        // استخراج و یکتا کردن لینک‌ها (بر اساس هش)
        $by_hash = [];
        foreach ( (array) $r['texts'] as $t ) {
            foreach ( self::extract_group_links( (string) $t ) as $link ) {
                $hash = GRB_Rubino::extract_group_hash( $link );
                if ( $hash !== '' && ! isset( $by_hash[ $hash ] ) ) {
                    $by_hash[ $hash ] = $link;
                }
            }
        }

        $links = array_values( $by_hash );
        // حذف گروه‌هایی که قبلاً در آن‌ها عضو شده‌ایم (تا دوباره join نشوند)
        $joined = self::get_joined();
        if ( ! empty( $joined ) ) {
            $links = array_values( array_filter( $links, static function( $l ) use ( $joined ) {
                $h = GRB_Rubino::extract_group_hash( (string) $l );
                return $h !== '' && ! in_array( $h, $joined, true );
            } ) );
        }
        update_option( self::OPT_LINKS, [
            'time'    => time(),
            'channel' => $channel,
            'scanned' => (int) $r['count'],
            'links'   => $links,
        ], false );

        return [ 'ok'=>true, 'count'=>count($links), 'scanned'=>(int)$r['count'], 'error'=>null ];
    }

    public static function get_links(): array {
        $g = get_option( self::OPT_LINKS, [] );
        return is_array( $g ) ? $g : [];
    }

    // ─── سابقه‌ی عضویت (برای جلوگیری از join تکراری) ───────────────────
    public static function get_joined(): array {
        $j = get_option( self::OPT_JOINED, [] );
        return is_array( $j ) ? $j : [];
    }

    public static function get_joined_count(): int {
        return count( self::get_joined() );
    }

    public static function mark_joined( string $hash ): void {
        $hash = trim( $hash );
        if ( $hash === '' ) return;
        $j = self::get_joined();
        if ( in_array( $hash, $j, true ) ) return;
        $j[] = $hash;
        if ( count( $j ) > self::MAX_JOINED ) {
            $j = array_slice( $j, -self::MAX_JOINED );
        }
        update_option( self::OPT_JOINED, $j, false );
    }

    public static function reset_joined(): void {
        delete_option( self::OPT_JOINED );
    }

    /** حذف یک لینک از کشِ اسکن‌شده بر اساس هش (پس از عضویت موفق) */
    public static function remove_link( string $hash ): void {
        $hash = trim( $hash );
        if ( $hash === '' ) return;
        $cache = self::get_links();
        if ( empty( $cache['links'] ) ) return;
        $kept = [];
        foreach ( (array) $cache['links'] as $l ) {
            if ( GRB_Rubino::extract_group_hash( (string) $l ) !== $hash ) {
                $kept[] = (string) $l;
            }
        }
        $cache['links'] = $kept;
        update_option( self::OPT_LINKS, $cache, false );
    }

    // ─── شروع عضویت ────────────────────────────────────────────────────
    /**
     * @param array<string> $links  لینک‌های انتخاب‌شده (باید در کشِ اسکن باشند)
     * @return array{success:bool,message:string,total?:int}
     */
    public static function start( array $links, int $min_delay, int $max_delay ): array {
        $current = self::get_current();
        if ( ! empty( $current ) && in_array( ( $current['status'] ?? '' ), [ 'queued', 'running' ], true ) ) {
            return [ 'success' => false, 'message' => 'یک عملیات در حال اجراست. ابتدا آن را متوقف کنید.' ];
        }
        if ( ! class_exists('GRB_Rubino') || ! GRB_Rubino::is_logged_in() ) {
            return [ 'success' => false, 'message' => 'اکانت روبیکا (روبینو) لاگین نیست.' ];
        }

        // فقط لینک‌هایی که در کشِ اسکن هستند پذیرفته می‌شوند
        $known = [];
        $cache = self::get_links();
        foreach ( ( $cache['links'] ?? [] ) as $l ) {
            $h = GRB_Rubino::extract_group_hash( (string) $l );
            if ( $h !== '' ) { $known[ $h ] = (string) $l; }
        }

        $targets = [];
        $seen    = [];
        foreach ( $links as $l ) {
            $h = GRB_Rubino::extract_group_hash( (string) $l );
            if ( $h === '' || isset($seen[$h]) || ! isset($known[$h]) ) continue;
            $seen[$h] = true;
            $targets[] = [ 'hash' => $h, 'link' => $known[$h] ];
        }

        if ( empty( $targets ) ) {
            return [ 'success' => false, 'message' => 'هیچ لینک معتبری انتخاب نشده است. ابتدا کانال را اسکن کنید.' ];
        }
        if ( count( $targets ) > self::HARD_CAP ) {
            return [ 'success' => false, 'message' => 'تعداد گروه‌ها بیش از حد مجاز است (حداکثر ' . self::HARD_CAP . ').' ];
        }

        $min_delay = max( self::MIN_DELAY, min( self::MAX_DELAY, $min_delay ) );
        $max_delay = max( $min_delay,      min( self::MAX_DELAY, $max_delay ) );

        // استخر اکانت‌ها برای چرخش (همه‌ی سلف‌های ثبت‌شده)
        if ( method_exists( 'GRB_Rubino', 'migrate_legacy_account' ) ) {
            GRB_Rubino::migrate_legacy_account();
        }
        $pool = [];
        foreach ( GRB_Rubino::get_accounts() as $id => $acc ) {
            if ( ! empty( $acc['auth'] ) ) { $pool[] = (string) $id; }
        }
        if ( empty( $pool ) ) {
            $aid = GRB_Rubino::get_active_id();
            if ( $aid !== '' ) { $pool[] = $aid; }
        }
        // اولین اکانت را فعال کن
        if ( ! empty( $pool ) ) { GRB_Rubino::set_active_account( $pool[0] ); }

        $current = [
            'id'              => uniqid( 'gh_', true ),
            'targets'         => $targets,
            'total'           => count( $targets ),
            'joined'          => 0,
            'failed'          => 0,
            'failed_list'     => [],
            'min_delay'       => $min_delay,
            'max_delay'       => $max_delay,
            'accounts'        => $pool,        // استخر اکانت‌ها
            'acct_pos'        => 0,            // اندیس اکانت فعال
            'batch_done'      => 0,            // عضویت‌های موفقِ اکانت فعلی در این بَچ
            'acct_fail'       => [],           // خطای پیاپی به‌تفکیک اکانت
            'exhausted_streak'=> 0,            // چند اکانت پشت‌سرهم خطا داده‌اند
            'resume_count'    => 0,
            'started'         => current_time('mysql'),
            'finished'        => null,
            'status'          => 'queued',
            'last_error'      => '',
        ];
        update_option( self::OPT_CURRENT, $current, false );

        wp_clear_scheduled_hook( 'grb_groupharvest_tick' );
        wp_schedule_single_event( time() + 1, 'grb_groupharvest_tick' );

        return [ 'success' => true, 'message' => 'عملیات آغاز شد', 'total' => count( $targets ) ];
    }

    // ─── یک تیک: عضویت در یک گروه (با چرخش اکانت) و زمان‌بندی تیک بعدی ──
    public static function run_tick(): void {
        $current = self::get_current();
        if ( empty( $current ) || empty( $current['targets'] ) ) return;
        if ( in_array( ( $current['status'] ?? '' ), [ 'done', 'stopped', 'paused_error' ], true ) ) return;

        $current['status'] = 'running';

        // ── انتخاب اکانتِ فعالِ این چرخه ──
        $accounts = array_values( (array) ( $current['accounts'] ?? [] ) );
        $n_acct   = max( 1, count( $accounts ) );
        if ( ! empty( $accounts ) ) {
            $pos       = (int) ( $current['acct_pos'] ?? 0 ) % $n_acct;
            $active_id = (string) $accounts[ $pos ];
            GRB_Rubino::set_active_account( $active_id );
        } else {
            $pos       = 0;
            $active_id = GRB_Rubino::get_active_id();
        }

        $targets = $current['targets'];
        $tg      = array_shift( $targets );

        $r = GRB_Rubino::join_group_by_link( (string) $tg['link'] );

        if ( ! empty( $r['ok'] ) ) {
            $current['joined']           = (int) $current['joined'] + 1;
            $current['batch_done']       = (int) ( $current['batch_done'] ?? 0 ) + 1;
            $current['exhausted_streak'] = 0; // یک اکانت موفق شد → ریست تشخیصِ «همه خطا دادند»
            $af = (array) ( $current['acct_fail'] ?? [] );
            $af[ $active_id ] = 0;
            $current['acct_fail'] = $af;

            self::mark_joined( (string) $tg['hash'] );
            self::remove_link( (string) $tg['hash'] );

            // پیامِ تعریف‌شده با همان اکانتی که عضو شده ارسال شود (نه اکانت بعدیِ چرخش)
            if ( class_exists('GRB_GroupWelcome') && ! empty( $r['guid'] ) ) {
                GRB_GroupWelcome::schedule( (string) $r['guid'], $active_id );
            }

            // چرخش اکانت پس از تکمیل بَچ (هر ACCT_BATCH عضویت موفق)
            if ( (int) $current['batch_done'] >= self::ACCT_BATCH && $n_acct > 1 ) {
                $current['acct_pos']   = ( $pos + 1 ) % $n_acct;
                $current['batch_done'] = 0;
            }
        } else {
            $current['failed']     = (int) $current['failed'] + 1;
            $current['last_error'] = ( $tg['link'] ?? '' ) . ': ' . ( $r['error'] ?? 'نامشخص' );
            $fl   = (array) ( $current['failed_list'] ?? [] );
            $fl[] = [ 'link' => $tg['link'] ?? '', 'error' => $r['error'] ?? 'نامشخص', 'acct' => $active_id ];
            $current['failed_list'] = array_slice( $fl, -50 );

            // خطای پیاپیِ همین اکانت
            $af = (array) ( $current['acct_fail'] ?? [] );
            $af[ $active_id ] = (int) ( $af[ $active_id ] ?? 0 ) + 1;

            if ( $af[ $active_id ] >= self::PER_ACCT_FAIL_LIMIT ) {
                // این اکانت زیادی خطا داد → کنارش بگذار و به اکانت بعدی برو
                $af[ $active_id ]            = 0;
                $current['exhausted_streak'] = (int) ( $current['exhausted_streak'] ?? 0 ) + 1;
                $current['acct_pos']         = ( $pos + 1 ) % $n_acct;
                $current['batch_done']       = 0;

                // فقط اگر «همه‌ی اکانت‌ها» پشت‌سرهم خطا دادند → قطع‌کننده + شروع خودکار مجدد
                if ( (int) $current['exhausted_streak'] >= $n_acct ) {
                    $current['acct_fail'] = $af;
                    $current['targets']   = $targets;
                    self::pause_for_errors( $current );
                    return;
                }
            }
            $current['acct_fail'] = $af;
        }

        $current['targets'] = $targets;

        if ( empty( $targets ) ) {
            $current['status']   = 'done';
            $current['finished'] = current_time('mysql');
            self::archive( $current );
            delete_option( self::OPT_CURRENT );
            return;
        }

        update_option( self::OPT_CURRENT, $current, false );

        $min = (int) ( $current['min_delay'] ?? self::MIN_DELAY );
        $max = (int) ( $current['max_delay'] ?? self::MAX_DELAY );
        try {
            $delay = random_int( $min, max( $min, $max ) );
        } catch ( \Exception $e ) {
            $delay = $min;
        }
        wp_schedule_single_event( time() + max( 1, $delay ), 'grb_groupharvest_tick' );
    }

    // ─── قطع خودکار وقتی همه‌ی اکانت‌ها خطا دادند + زمان‌بندی شروع مجدد ──
    private static function pause_for_errors( array $current ): void {
        $current['status']    = 'paused_error';
        $current['paused_at'] = current_time('mysql');
        update_option( self::OPT_CURRENT, $current, false );
        wp_clear_scheduled_hook( 'grb_groupharvest_tick' );
        wp_clear_scheduled_hook( 'grb_groupharvest_resume' );
        wp_schedule_single_event( time() + self::RESUME_AFTER, 'grb_groupharvest_resume' );
    }

    /**
     * شروع مجددِ عملیاتِ متوقف‌شده (به‌دلیل خطای همه‌ی اکانت‌ها).
     * @param bool $manual اگر دستی باشد، علیه سقف تلاش مجدد حساب نمی‌شود.
     */
    public static function resume( bool $manual = false ): void {
        $current = self::get_current();
        if ( empty( $current ) || ( $current['status'] ?? '' ) !== 'paused_error' ) return;

        wp_clear_scheduled_hook( 'grb_groupharvest_resume' );

        if ( empty( $current['targets'] ) ) {
            $current['status']   = 'done';
            $current['finished'] = current_time('mysql');
            self::archive( $current );
            delete_option( self::OPT_CURRENT );
            return;
        }

        if ( ! $manual ) {
            $rc = (int) ( $current['resume_count'] ?? 0 ) + 1;
            if ( $rc > self::MAX_RESUMES ) {
                $current['status']     = 'stopped';
                $current['finished']   = current_time('mysql');
                $current['last_error'] = 'توقف دائمی پس از ' . self::MAX_RESUMES . ' بار تلاش مجدد (همه‌ی اکانت‌ها خطا دادند)';
                self::archive( $current );
                delete_option( self::OPT_CURRENT );
                return;
            }
            $current['resume_count'] = $rc;
        }

        // فرصت تازه به همه‌ی اکانت‌ها
        $current['exhausted_streak'] = 0;
        $current['acct_fail']        = [];
        $current['status']           = 'running';
        update_option( self::OPT_CURRENT, $current, false );
        wp_schedule_single_event( time() + 1, 'grb_groupharvest_tick' );
    }

    // ─── توقف ──────────────────────────────────────────────────────────
    public static function stop(): array {
        $current = self::get_current();
        if ( empty( $current ) ) {
            return [ 'success' => false, 'message' => 'عملیات فعالی وجود ندارد.' ];
        }
        $current['status']   = 'stopped';
        $current['finished'] = current_time('mysql');
        self::archive( $current );
        delete_option( self::OPT_CURRENT );
        wp_clear_scheduled_hook( 'grb_groupharvest_tick' );
        wp_clear_scheduled_hook( 'grb_groupharvest_resume' );
        return [ 'success' => true, 'message' => 'عملیات متوقف شد.' ];
    }

    // ─── بایگانی ──────────────────────────────────────────────────────
    private static function archive( array $c ): void {
        unset( $c['targets'] );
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
