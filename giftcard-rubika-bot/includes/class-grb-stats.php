<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_Stats — پنل آمار ادمین داخل ربات
 *
 * منابع داده:
 *   • wp_grb_users      → کاربران ربات (کسانی که /start زدن)
 *   • wp_grb_orders     → نگاشت سفارش به chat_id (سفارش‌های ثبت‌شده از ربات)
 *   • wp_gcs_orders     → سفارش‌های گیفت‌کارت (همه)
 *   • wp_gcs_trial_orders → کانفیگ تست
 *   • wp_grb_referrals  → دعوت‌ها
 */
class GRB_Stats {

    public static function is_admin( string $chat_id ): bool {
        $admins = self::admin_chat_ids();
        return in_array( $chat_id, $admins, true );
    }

    public static function admin_chat_ids(): array {
        $raw = (string) get_option('grb_admin_chat_ids', '');
        if ( ! $raw ) return [];
        $list = array_map( 'trim', explode(',', $raw) );
        return array_values( array_filter( $list ) );
    }

    private static function to_fa( $n ): string {
        return strtr( (string)$n, [
            '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴',
            '5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',
            ','=>'،',
        ]);
    }

    private static function fmt( $n ): string {
        return self::to_fa( number_format( (int)$n ) );
    }

    /**
     * مدت زمان مشخص رو به MySQL DATETIME تبدیل می‌کنه
     */
    private static function since( string $period ): string {
        switch ( $period ) {
            case 'today':
                return date( 'Y-m-d 00:00:00' );
            case 'yesterday':
                return date( 'Y-m-d 00:00:00', strtotime('-1 day') );
            case '7d':
                return date( 'Y-m-d H:i:s', strtotime('-7 days') );
            case '30d':
                return date( 'Y-m-d H:i:s', strtotime('-30 days') );
            default:
                return '1970-01-01 00:00:00';
        }
    }

    /**
     * آمار خلاصه (تابلوی اصلی پنل ادمین)
     */
    public static function summary(): array {
        global $wpdb;

        $users         = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}grb_users");
        $users_today   = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_users WHERE created_at >= %s",
            self::since('today')
        ));
        $users_7d      = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_users WHERE created_at >= %s",
            self::since('7d')
        ));

        // سفارش‌های پولی موفق
        $paid_total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             WHERE m.order_type='paid' AND o.status='paid'"
        );
        $paid_today = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             WHERE m.order_type='paid' AND o.status='paid' AND o.created_at >= %s",
            self::since('today')
        ));
        $paid_7d = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             WHERE m.order_type='paid' AND o.status='paid' AND o.created_at >= %s",
            self::since('7d')
        ));
        $paid_30d = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             WHERE m.order_type='paid' AND o.status='paid' AND o.created_at >= %s",
            self::since('30d')
        ));

        // مجموع درآمد از ربات
        $revenue_total = (int) $wpdb->get_var(
            "SELECT COALESCE(SUM(o.amount), 0) FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             WHERE m.order_type='paid' AND o.status='paid'"
        );
        $revenue_today = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(o.amount), 0) FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             WHERE m.order_type='paid' AND o.status='paid' AND o.created_at >= %s",
            self::since('today')
        ));
        $revenue_7d = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(o.amount), 0) FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             WHERE m.order_type='paid' AND o.status='paid' AND o.created_at >= %s",
            self::since('7d')
        ));
        $revenue_30d = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(o.amount), 0) FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             WHERE m.order_type='paid' AND o.status='paid' AND o.created_at >= %s",
            self::since('30d')
        ));

        // سفارش‌های ناموفق/در انتظار از ربات
        $pending = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             WHERE m.order_type='paid' AND o.status='pending'"
        );
        $failed = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             WHERE m.order_type='paid' AND o.status='failed'"
        );

        // کانفیگ‌های تست
        $trial_total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders WHERE order_type='trial' AND delivered=1"
        );
        $trial_today = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders WHERE order_type='trial' AND delivered=1 AND created_at >= %s",
            self::since('today')
        ));
        $trial_7d = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders WHERE order_type='trial' AND delivered=1 AND created_at >= %s",
            self::since('7d')
        ));

        // موجودی کلی (اگه دسترسی داریم)
        $stock_paid  = 0;
        $stock_trial = 0;
        if ( class_exists('GCS_Inventory') ) {
            try {
                $trial_stats = GCS_Inventory::trial_stats();
                $stock_trial = (int)( $trial_stats['available'] ?? 0 );
            } catch ( \Throwable $e ) {}
            try {
                if ( method_exists('GCS_Product', 'get_all_active') && method_exists('GCS_Product', 'get_all_stocks') ) {
                    $products = GCS_Product::get_all_active();
                    $ids      = array_map('intval', array_column( $products, 'id' ));
                    if ( $ids ) {
                        $stocks      = GCS_Product::get_all_stocks( $ids );
                        $stock_paid  = (int) array_sum( $stocks );
                    }
                }
            } catch ( \Throwable $e ) {}
        }

        // رفرال
        $ref_stats = ['total_invites'=>0,'pending_invites'=>0,'confirmed_invites'=>0,'total_rewards'=>0];
        if ( class_exists('GRB_Referral') ) {
            try { $ref_stats = GRB_Referral::admin_stats(); } catch ( \Throwable $e ) {}
        }

        return [
            'users'         => compact('users','users_today','users_7d'),
            'paid'          => compact('paid_total','paid_today','paid_7d','paid_30d','pending','failed'),
            'revenue'       => [
                'total'  => $revenue_total,
                'today'  => $revenue_today,
                '7d'     => $revenue_7d,
                '30d'    => $revenue_30d,
            ],
            'trial'         => compact('trial_total','trial_today','trial_7d'),
            'stock'         => ['paid'=>$stock_paid, 'trial'=>$stock_trial],
            'referral'      => $ref_stats,
        ];
    }

    /**
     * تبدیل خلاصه به یک متن فرمت‌بندی شده برای ارسال در ربات
     */
    public static function format_summary_message(): string {
        $s = self::summary();

        $msg  = "📊 پنل آمار ربات\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";

        $msg .= "👥 کاربران ربات\n";
        $msg .= "🔸 کل کاربران: " . self::fmt($s['users']['users']) . " نفر\n";
        $msg .= "🔸 امروز: " . self::fmt($s['users']['users_today']) . " نفر جدید\n";
        $msg .= "🔸 ۷ روز گذشته: " . self::fmt($s['users']['users_7d']) . " نفر جدید\n\n";

        $msg .= "💰 فروش موفق\n";
        $msg .= "✅ کل: " . self::fmt($s['paid']['paid_total']) . " سفارش\n";
        $msg .= "🔸 امروز: " . self::fmt($s['paid']['paid_today']) . " سفارش\n";
        $msg .= "🔸 ۷ روز گذشته: " . self::fmt($s['paid']['paid_7d']) . " سفارش\n";
        $msg .= "🔸 ۳۰ روز گذشته: " . self::fmt($s['paid']['paid_30d']) . " سفارش\n";
        if ( $s['paid']['pending'] > 0 ) {
            $msg .= "⏳ در انتظار پرداخت: " . self::fmt($s['paid']['pending']) . "\n";
        }
        if ( $s['paid']['failed'] > 0 ) {
            $msg .= "❌ ناموفق: " . self::fmt($s['paid']['failed']) . "\n";
        }
        $msg .= "\n";

        $msg .= "💵 درآمد از ربات\n";
        $msg .= "🔸 کل: " . self::fmt($s['revenue']['total']) . " تومان\n";
        $msg .= "🔸 امروز: " . self::fmt($s['revenue']['today']) . " تومان\n";
        $msg .= "🔸 ۷ روز گذشته: " . self::fmt($s['revenue']['7d']) . " تومان\n";
        $msg .= "🔸 ۳۰ روز گذشته: " . self::fmt($s['revenue']['30d']) . " تومان\n\n";

        $msg .= "🧪 کانفیگ تست رایگان\n";
        $msg .= "🔸 کل تحویل‌شده: " . self::fmt($s['trial']['trial_total']) . "\n";
        $msg .= "🔸 امروز: " . self::fmt($s['trial']['trial_today']) . "\n";
        $msg .= "🔸 ۷ روز گذشته: " . self::fmt($s['trial']['trial_7d']) . "\n\n";

        $msg .= "📦 موجودی فعلی\n";
        $msg .= "🔸 محصولات پولی: " . self::fmt($s['stock']['paid']) . " عدد\n";
        $msg .= "🔸 کانفیگ تست: " . self::fmt($s['stock']['trial']) . " عدد\n\n";

        if ( ($s['referral']['total_invites'] ?? 0) > 0 ) {
            $msg .= "🎁 دعوت دوستان\n";
            $msg .= "🔸 کل دعوت‌ها: " . self::fmt($s['referral']['total_invites']) . "\n";
            $msg .= "✅ تأییدشده: " . self::fmt($s['referral']['confirmed_invites']) . "\n";
            $msg .= "⏳ در انتظار: " . self::fmt($s['referral']['pending_invites']) . "\n";
            $msg .= "🎁 جایزه‌های توزیع‌شده: " . self::fmt($s['referral']['total_rewards']) . "\n\n";
        }

        $msg .= "━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "🕐 به‌روزرسانی: " . self::to_fa( date('Y/m/d H:i') );

        return $msg;
    }

    /**
     * پربازدیدترین محصولات (به ترتیب تعداد فروش)
     */
    public static function top_products( int $limit = 10 ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.title, COUNT(*) as cnt, SUM(o.amount) as revenue
             FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             LEFT JOIN {$wpdb->prefix}gcs_products p ON p.id = o.product_id
             WHERE m.order_type='paid' AND o.status='paid'
             GROUP BY o.product_id, p.title
             ORDER BY cnt DESC
             LIMIT %d",
            $limit
        ));
        return $rows ?: [];
    }

    public static function format_top_products(): string {
        $rows = self::top_products( 10 );
        if ( empty($rows) ) {
            return "📊 پرفروش‌ترین محصولات\n\nهنوز فروشی ثبت نشده.";
        }

        $msg = "🏆 پرفروش‌ترین محصولات ربات\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        $i = 1;
        foreach ( $rows as $r ) {
            $title = $r->title ?: 'محصول حذف شده';
            $msg  .= "{$i}) {$title}\n";
            $msg  .= "    🔸 تعداد فروش: " . self::fmt($r->cnt) . "\n";
            $msg  .= "    💰 درآمد: " . self::fmt($r->revenue) . " تومان\n\n";
            $i++;
        }
        return $msg;
    }

    /**
     * آخرین خریدها
     */
    public static function recent_purchases( int $limit = 10 ): array {
        global $wpdb;
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT o.id, o.amount, o.created_at, o.buyer_name, p.title, m.chat_id
             FROM {$wpdb->prefix}grb_orders m
             JOIN {$wpdb->prefix}gcs_orders o ON o.id = m.order_id
             LEFT JOIN {$wpdb->prefix}gcs_products p ON p.id = o.product_id
             WHERE m.order_type='paid' AND o.status='paid'
             ORDER BY o.created_at DESC
             LIMIT %d",
            $limit
        ));
    }

    public static function format_recent_purchases(): string {
        $rows = self::recent_purchases( 10 );
        if ( empty($rows) ) {
            return "🛒 آخرین خریدها\n\nهنوز خریدی ثبت نشده.";
        }

        $msg = "🛒 آخرین ۱۰ خرید موفق\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        foreach ( $rows as $r ) {
            $title  = $r->title ?: 'محصول حذف شده';
            $buyer  = $r->buyer_name ?: 'کاربر روبیکا';
            $amount = self::fmt( $r->amount );
            $date   = self::to_fa( date('Y/m/d H:i', strtotime($r->created_at)) );
            $chat_short = $r->chat_id ? substr($r->chat_id, 0, 12) . '...' : '—';
            $msg .= "🔹 #{$r->id} — {$title}\n";
            $msg .= "    👤 {$buyer}\n";
            if ( $r->chat_id ) {
                $msg .= "    🆔 {$chat_short}\n";
            }
            $msg .= "    💰 {$amount} تومان\n";
            $msg .= "    📅 {$date}\n\n";
        }
        return $msg;
    }

    /**
     * آخرین کاربرانی که /start زدن
     */
    public static function recent_users( int $limit = 15 ): array {
        global $wpdb;
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT chat_id, first_name, created_at
             FROM {$wpdb->prefix}grb_users
             ORDER BY created_at DESC
             LIMIT %d",
            $limit
        ));
    }

    public static function format_recent_users(): string {
        $rows = self::recent_users( 15 );
        if ( empty($rows) ) {
            return "👥 کاربران اخیر\n\nهنوز کاربری ثبت نشده.";
        }

        $msg = "👥 ۱۵ کاربر اخیر ربات\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        $i = 1;
        foreach ( $rows as $r ) {
            $name = $r->first_name ?: 'کاربر بدون نام';
            $i_fa = self::to_fa( (string) $i );
            $date = self::to_fa( date('Y/m/d H:i', strtotime($r->created_at)) );
            $msg .= "{$i_fa}) 👤 {$name}\n";
            $msg .= "    🆔 {$r->chat_id}\n";
            $msg .= "    📅 {$date}\n\n";
            $i++;
        }
        return $msg;
    }

    /**
     * آخرین کاربرانی که کانفیگ تست گرفتن
     */
    public static function recent_trials( int $limit = 10 ): array {
        global $wpdb;
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT t.id, t.buyer_name, t.buyer_phone AS chat_id, t.created_at
             FROM {$wpdb->prefix}gcs_trial_orders t
             JOIN {$wpdb->prefix}grb_orders m ON m.order_id = t.id AND m.order_type='trial'
             WHERE t.status='delivered'
             ORDER BY t.created_at DESC
             LIMIT %d",
            $limit
        ));
    }

    /**
     * گزارش فروش خدمات SMM
     */
    public static function service_sales_report( int $days = 30 ): array {
        global $wpdb;
        $tbl = $wpdb->prefix . 'grb_service_orders';
        if ( $wpdb->get_var("SHOW TABLES LIKE '{$tbl}'") !== $tbl ) return [];
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT service_name, COUNT(*) AS cnt, SUM(amount) AS revenue
             FROM {$tbl}
             WHERE payment_status = 'paid'
               AND created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)
             GROUP BY service_name
             ORDER BY revenue DESC
             LIMIT 15",
            $days
        ) );
    }

    public static function format_service_sales_report( int $days = 30 ): string {
        global $wpdb;
        $tbl = $wpdb->prefix . 'grb_service_orders';

        if ( $wpdb->get_var("SHOW TABLES LIKE '{$tbl}'") !== $tbl ) {
            return "📊 گزارش فروش خدمات\n\nماژول خدمات SMM فعال یا نصب نشده است.";
        }

        $days_fa  = self::to_fa( (string) $days );

        // جمع کل
        $totals = $wpdb->get_row( $wpdb->prepare(
            "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS revenue
             FROM {$tbl}
             WHERE payment_status='paid'
               AND created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days
        ) );

        $rows = self::service_sales_report( $days );

        if ( empty($rows) && ( ! $totals || $totals->cnt == 0 ) ) {
            return "📊 گزارش فروش خدمات ({$days_fa} روز اخیر)\n\nهنوز فروشی ثبت نشده.";
        }

        $msg  = "📊 گزارش فروش خدمات\n";
        $msg .= "📅 {$days_fa} روز اخیر\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        $msg .= "🔢 تعداد کل سفارش: " . self::to_fa( self::fmt( $totals->cnt ) ) . "\n";
        $msg .= "💰 درآمد کل: " . self::to_fa( self::fmt( $totals->revenue ) ) . " تومان\n\n";

        if ( ! empty($rows) ) {
            $msg .= "📋 برترین خدمات:\n";
            $msg .= "──────────────────\n";
            $i = 1;
            foreach ( $rows as $r ) {
                $name = $r->service_name ?: 'خدمت بدون نام';
                $i_fa = self::to_fa( (string) $i );
                $msg .= "{$i_fa}) {$name}\n";
                $msg .= "    🔸 سفارش: " . self::to_fa( self::fmt( $r->cnt ) ) . "\n";
                $msg .= "    💰 درآمد: " . self::to_fa( self::fmt( $r->revenue ) ) . " تومان\n\n";
                $i++;
            }
        }

        return rtrim($msg);
    }
}
