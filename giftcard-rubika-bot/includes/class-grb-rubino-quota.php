<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_RubinoQuota — سیستم سهمیه‌بندی و اشتراک روبینو دانلودر
 *
 * منطق کار:
 *  ۱. هر کاربر در روز X دانلود رایگان دارد (X قابل تنظیم از پنل).
 *  ۲. پس از اتمام سهمیه روزانه، دو راه:
 *     الف) دعوت Y نفر → ۷ روز دانلود نامحدود (Y قابل تنظیم از پنل)
 *     ب) خرید اشتراک ماهانه با زرین‌پال (قیمت قابل تنظیم از پنل)
 *  ۳. اشتراک‌های خریداری‌شده در جدول grb_rubino_subs ذخیره می‌شوند.
 */
class GRB_RubinoQuota {

    // ─── کلیدهای تنظیمات ───────────────────────────────────────────────
    const OPT_DAILY_LIMIT      = 'grb_rubino_daily_limit';       // سهمیه روزانه رایگان
    const OPT_INVITE_COUNT     = 'grb_rubino_invite_for_unlock';  // تعداد دعوت برای آنلاک
    const OPT_INVITE_DAYS      = 'grb_rubino_invite_reward_days'; // روزهای جایزه دعوت
    const OPT_SUB_PRICE        = 'grb_rubino_sub_price';          // قیمت اشتراک (تومان)
    const OPT_SUB_DAYS         = 'grb_rubino_sub_days';           // مدت اشتراک (روز)
    const OPT_SUB_ENABLED      = 'grb_rubino_sub_enabled';        // فعال بودن خرید اشتراک
    const OPT_INVITE_ENABLED   = 'grb_rubino_invite_enabled';     // فعال بودن سیستم دعوت

    // مقادیر پیش‌فرض
    const DEFAULT_DAILY_LIMIT  = 5;
    const DEFAULT_INVITE_COUNT = 3;
    const DEFAULT_INVITE_DAYS  = 7;
    const DEFAULT_SUB_PRICE    = 29000;
    const DEFAULT_SUB_DAYS     = 30;

    // ─── خواندن تنظیمات ────────────────────────────────────────────────

    public static function daily_limit(): int {
        $v = (int) get_option( self::OPT_DAILY_LIMIT, self::DEFAULT_DAILY_LIMIT );
        return $v > 0 ? $v : self::DEFAULT_DAILY_LIMIT;
    }

    public static function invite_count_needed(): int {
        $v = (int) get_option( self::OPT_INVITE_COUNT, self::DEFAULT_INVITE_COUNT );
        return $v > 0 ? $v : self::DEFAULT_INVITE_COUNT;
    }

    public static function invite_reward_days(): int {
        $v = (int) get_option( self::OPT_INVITE_DAYS, self::DEFAULT_INVITE_DAYS );
        return $v > 0 ? $v : self::DEFAULT_INVITE_DAYS;
    }

    public static function sub_price(): int {
        $v = (int) get_option( self::OPT_SUB_PRICE, self::DEFAULT_SUB_PRICE );
        return $v > 0 ? $v : self::DEFAULT_SUB_PRICE;
    }

    public static function sub_days(): int {
        $v = (int) get_option( self::OPT_SUB_DAYS, self::DEFAULT_SUB_DAYS );
        return $v > 0 ? $v : self::DEFAULT_SUB_DAYS;
    }

    public static function sub_enabled(): bool {
        return (bool) get_option( self::OPT_SUB_ENABLED, 1 );
    }

    public static function invite_enabled(): bool {
        // پیش‌فرض: فعال (1). اگر غیرفعال شود، همه کاربران نامحدود می‌شوند.
        return (bool) get_option( self::OPT_INVITE_ENABLED, 1 );
    }

    // ─── شمارش دانلودهای امروز یک کاربر ──────────────────────────────

    public static function count_today( string $chat_id ): int {
        global $wpdb;
        $table = $wpdb->prefix . 'grb_rubino_downloads';
        $today = current_time( 'Y-m-d' );
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE chat_id=%s AND status='success' AND DATE(created_at)=%s",
            $chat_id, $today
        ));
    }

    // ─── چک اشتراک فعال ────────────────────────────────────────────────

    /**
     * @return array ['active'=>bool, 'expires_at'=>string|null, 'source'=>'sub'|'invite'|null]
     */
    public static function get_active_sub( string $chat_id ): array {
        global $wpdb;
        $table = $wpdb->prefix . 'grb_rubino_subs';
        $now   = current_time( 'mysql' );

        // اشتراک خریداری‌شده
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE chat_id=%s AND source='sub' AND expires_at > %s
             ORDER BY expires_at DESC LIMIT 1",
            $chat_id, $now
        ));
        if ( $row ) {
            return [ 'active'=>true, 'expires_at'=>$row->expires_at, 'source'=>'sub' ];
        }

        // اشتراک دعوت
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE chat_id=%s AND source='invite' AND expires_at > %s
             ORDER BY expires_at DESC LIMIT 1",
            $chat_id, $now
        ));
        if ( $row ) {
            return [ 'active'=>true, 'expires_at'=>$row->expires_at, 'source'=>'invite' ];
        }

        return [ 'active'=>false, 'expires_at'=>null, 'source'=>null ];
    }

    // ─── وضعیت دانلود برای یک کاربر ──────────────────────────────────

    /**
     * برمی‌گردونه:
     *  allowed     → آیا می‌تونه الان دانلود کنه؟
     *  remaining   → چند دانلود تا آخر روز مونده (برای کاربر رایگان)
     *  has_sub     → اشتراک دارد؟
     *  sub_source  → 'sub' | 'invite' | null
     *  sub_expires → تاریخ انقضا
     *  today_count → دانلودهای امروز
     *  daily_limit → سهمیه روزانه
     */
    public static function check( string $chat_id ): array {
        $limit = self::daily_limit();

        // اگر سیستم دعوت/اشتراک غیرفعال باشد → همه کاربران نامحدود هستند
        if ( ! self::invite_enabled() ) {
            return [
                'allowed'     => true,
                'remaining'   => 9999,
                'has_sub'     => true,
                'sub_source'  => 'free',
                'sub_expires' => null,
                'today_count' => self::count_today( $chat_id ),
                'daily_limit' => $limit,
                'unlimited_mode' => true,
            ];
        }

        // اشتراک فعال داره → نامحدود
        $sub = self::get_active_sub( $chat_id );
        if ( $sub['active'] ) {
            return [
                'allowed'     => true,
                'remaining'   => 9999,
                'has_sub'     => true,
                'sub_source'  => $sub['source'],
                'sub_expires' => $sub['expires_at'],
                'today_count' => self::count_today( $chat_id ),
                'daily_limit' => $limit,
            ];
        }

        // چک سهمیه روزانه
        $today = self::count_today( $chat_id );
        $remaining = max( 0, $limit - $today );

        return [
            'allowed'     => $remaining > 0,
            'remaining'   => $remaining,
            'has_sub'     => false,
            'sub_source'  => null,
            'sub_expires' => null,
            'today_count' => $today,
            'daily_limit' => $limit,
        ];
    }

    // ─── افزودن اشتراک (دعوت یا خرید) ─────────────────────────────────

    /**
     * @param string $source  'sub' | 'invite'
     * @param int    $days    تعداد روز
     * @param string $ref     مرجع (ref_id زرین‌پال یا invite_code)
     */
    public static function grant_sub( string $chat_id, string $source, int $days, string $ref = '' ): bool {
        global $wpdb;
        $table = $wpdb->prefix . 'grb_rubino_subs';

        // تاریخ انقضا: از الان + $days روز
        $expires = gmdate( 'Y-m-d H:i:s', strtotime( current_time('mysql') ) + $days * DAY_IN_SECONDS );

        $ok = $wpdb->insert( $table, [
            'chat_id'    => $chat_id,
            'source'     => $source,
            'days'       => $days,
            'expires_at' => $expires,
            'ref'        => mb_substr( $ref, 0, 128 ),
            'created_at' => current_time('mysql'),
        ], ['%s','%s','%d','%s','%s','%s'] );

        GRB_Database::log( $chat_id, 'in', 'rubino_sub_granted', [
            'source'  => $source,
            'days'    => $days,
            'expires' => $expires,
            'ref'     => $ref,
        ]);

        return (bool) $ok;
    }

    // ─── بررسی دعوت‌های کافی برای آنلاک ──────────────────────────────

    /**
     * چند دعوت تأییدشده‌ای که هنوز برای روبینو استفاده نشده‌اند دارد.
     * هر بار که آنلاک می‌شه، یک رکورد "used_invite" در grb_rubino_subs ثبت می‌شه.
     */
    public static function available_invite_unlocks( string $chat_id ): int {
        $confirmed     = GRB_Referral::count_confirmed( $chat_id );
        $needed        = self::invite_count_needed();
        if ( $needed <= 0 || $confirmed <= 0 ) return 0;

        // چند بار قبلاً آنلاک کرده
        global $wpdb;
        $used = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_rubino_subs
             WHERE chat_id=%s AND source='invite'",
            $chat_id
        ));

        // چند آنلاک ممکنه
        $possible = (int) floor( $confirmed / $needed );
        return max( 0, $possible - $used );
    }

    // ─── پیام وضعیت برای کاربر ────────────────────────────────────────

    public static function status_message( string $chat_id ): string {
        $q   = self::check( $chat_id );

        // حالت نامحدود رایگان (سیستم دعوت غیرفعال)
        if ( ! empty( $q['unlimited_mode'] ) ) {
            return "✅ روبینو دانلودر در حال حاضر برای همه کاربران رایگان و نامحدود است.";
        }

        $inv = self::available_invite_unlocks( $chat_id );

        if ( $q['has_sub'] ) {
            $src  = $q['sub_source'] === 'sub' ? 'خرید اشتراک' : 'دعوت دوستان';
            $exp  = $q['sub_expires'] ? ' تا ' . substr($q['sub_expires'], 0, 10) : '';
            return "✅ اشتراک روبینو فعال ({$src}){$exp}\nدانلود نامحدود دارید.";
        }

        $limit   = $q['daily_limit'];
        $today   = $q['today_count'];
        $remain  = $q['remaining'];
        $price   = number_format( self::sub_price() ) . ' تومان';
        $inv_cnt = self::invite_count_needed();
        $inv_day = self::invite_reward_days();

        $lines = [];
        $lines[] = "📊 وضعیت دانلود روبینو:";
        $lines[] = "دانلود امروز: {$today} از {$limit}";
        $lines[] = "باقی‌مانده: {$remain} دانلود";

        if ( $remain <= 0 ) {
            $lines[] = "\n⛔ سهمیه روزانه تمام شده است.";
        }

        if ( $inv > 0 ) {
            $lines[] = "\n🎁 {$inv} آنلاک دعوت آماده دارید! دکمه «🎁 آنلاک با دعوت» را بزنید.";
        } else {
            $lines[] = "\n🔓 راه‌های آنلاک:";
            $lines[] = "• دعوت {$inv_cnt} نفر → {$inv_day} روز نامحدود";
            $lines[] = "• خرید اشتراک ماهانه → {$price}";
        }

        return implode("\n", $lines);
    }

    // ─── ساخت لینک پرداخت زرین‌پال ────────────────────────────────────

    /**
     * یک تراکنش pending می‌سازه و لینک پرداخت برمی‌گردونه.
     * @return array ['ok'=>bool, 'url'=>string, 'error'=>string|null]
     */
    public static function create_payment( string $chat_id, string $phone = '' ): array {
        if ( ! self::sub_enabled() ) {
            return [ 'ok'=>false, 'error'=>'خرید اشتراک در حال حاضر غیرفعال است' ];
        }

        if ( ! class_exists('GCS_Payment') ) {
            return [ 'ok'=>false, 'error'=>'درگاه پرداخت در دسترس نیست' ];
        }

        $price = self::sub_price();
        $days  = self::sub_days();

        // callback URL
        $callback = add_query_arg( [
            'grb_rubino_pay' => '1',
            'chat_id'        => $chat_id,
        ], home_url('/') );

        $desc = "اشتراک {$days} روزه روبینو دانلودر";

        $res = GCS_Payment::request(
            $price,
            $desc,
            '',       // email
            $phone,
            $callback
        );

        if ( isset($res['error']) ) {
            return [ 'ok'=>false, 'error'=>$res['error'] ];
        }

        $authority = $res['authority'];

        // ذخیره pending در دیتابیس
        global $wpdb;
        $wpdb->insert( $wpdb->prefix . 'grb_rubino_subs', [
            'chat_id'    => $chat_id,
            'source'     => 'pending',
            'days'       => $days,
            'expires_at' => current_time('mysql'), // بعداً آپدیت می‌شه
            'ref'        => $authority,
            'created_at' => current_time('mysql'),
        ], ['%s','%s','%d','%s','%s','%s'] );

        GRB_Database::log( $chat_id, 'out', 'rubino_pay_init', [
            'authority' => $authority,
            'price'     => $price,
            'days'      => $days,
        ]);

        return [
            'ok'  => true,
            'url' => GCS_Payment::gateway_url( $authority ),
        ];
    }

    // ─── تأیید پرداخت (در callback زرین‌پال) ─────────────────────────

    /**
     * @return array ['ok'=>bool, 'chat_id'=>string, 'ref_id'=>string, 'error'=>string|null]
     */
    public static function verify_payment( string $authority, string $status, string $chat_id ): array {
        if ( $status !== 'OK' ) {
            GRB_Database::log( $chat_id, 'in', 'rubino_pay_cancel', [
                'authority' => $authority,
                'status'    => $status,
            ]);
            return [ 'ok'=>false, 'error'=>'پرداخت لغو شد' ];
        }

        if ( ! class_exists('GCS_Payment') ) {
            return [ 'ok'=>false, 'error'=>'کلاس زرین‌پال پیدا نشد' ];
        }

        $price = self::sub_price();
        $days  = self::sub_days();

        // چک تکراری‌بودن (already_verified)
        global $wpdb;
        $already = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}grb_rubino_subs
             WHERE ref=%s AND source='sub' LIMIT 1",
            $authority
        ));
        if ( $already ) {
            return [ 'ok'=>false, 'error'=>'این پرداخت قبلاً تأیید شده است' ];
        }

        $res = GCS_Payment::verify( $price, $authority );

        if ( isset($res['error']) ) {
            GRB_Database::log( $chat_id, 'in', 'rubino_pay_fail', [
                'authority' => $authority,
                'error'     => $res['error'],
            ]);
            return [ 'ok'=>false, 'error'=>$res['error'] ];
        }

        $ref_id = $res['ref_id'] ?? $authority;

        // پاک کردن pending قبلی
        $wpdb->delete( $wpdb->prefix . 'grb_rubino_subs', [
            'chat_id' => $chat_id,
            'source'  => 'pending',
            'ref'     => $authority,
        ], ['%s','%s','%s'] );

        // ثبت اشتراک واقعی
        self::grant_sub( $chat_id, 'sub', $days, $ref_id );

        GRB_Database::log( $chat_id, 'in', 'rubino_pay_ok', [
            'ref_id'    => $ref_id,
            'authority' => $authority,
            'days'      => $days,
        ]);

        return [ 'ok'=>true, 'chat_id'=>$chat_id, 'ref_id'=>$ref_id ];
    }

    // ─── آنلاک با دعوت ────────────────────────────────────────────────

    /**
     * @return array ['ok'=>bool, 'days'=>int, 'error'=>string|null]
     */
    public static function unlock_with_invite( string $chat_id ): array {
        $available = self::available_invite_unlocks( $chat_id );
        if ( $available <= 0 ) {
            $needed = self::invite_count_needed();
            $confirmed = GRB_Referral::count_confirmed( $chat_id );
            return [
                'ok'    => false,
                'error' => "دعوت کافی ندارید. {$confirmed} نفر دعوت تأییدشده دارید؛ برای آنلاک به {$needed} نفر نیاز دارید.",
            ];
        }

        $days = self::invite_reward_days();
        self::grant_sub( $chat_id, 'invite', $days, 'referral' );

        return [ 'ok'=>true, 'days'=>$days ];
    }

    // ─── آمار اشتراک‌ها برای پنل ادمین ───────────────────────────────

    public static function admin_stats(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'grb_rubino_subs';
        $now   = current_time('mysql');

        return [
            'active_sub'    => (int) $wpdb->get_var(
                $wpdb->prepare("SELECT COUNT(DISTINCT chat_id) FROM {$table} WHERE source='sub' AND expires_at>%s", $now)
            ),
            'active_invite' => (int) $wpdb->get_var(
                $wpdb->prepare("SELECT COUNT(DISTINCT chat_id) FROM {$table} WHERE source='invite' AND expires_at>%s", $now)
            ),
            'total_paid'    => (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$table} WHERE source='sub'"
            ),
            'total_invite'  => (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$table} WHERE source='invite'"
            ),
        ];
    }

    /**
     * لیست اشتراک‌ها برای پنل ادمین
     */
    public static function list_subs( int $limit = 50, string $filter = 'all' ): array {
        global $wpdb;
        $table = $wpdb->prefix . 'grb_rubino_subs';
        $now   = current_time('mysql');

        $where = "WHERE source != 'pending'";
        if ( $filter === 'active' )  $where .= " AND expires_at > '{$now}'";
        if ( $filter === 'expired' ) $where .= " AND expires_at <= '{$now}'";
        if ( $filter === 'sub' )     $where .= " AND source='sub'";
        if ( $filter === 'invite' )  $where .= " AND source='invite'";

        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} {$where} ORDER BY id DESC LIMIT %d",
            $limit
        ));
    }
}
