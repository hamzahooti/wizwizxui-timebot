<?php
/**
 * GRB_Pricing — محاسبه قیمت با تخفیف کاربر + تخفیف عمده
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Pricing {

    const OPTION_BULK_TIERS    = 'grb_bulk_tiers';
    const OPTION_COMBINE_MODE  = 'grb_discount_combine_mode'; // 'add' یا 'max'

    /**
     * جدول پیش‌فرض تخفیف عمده — قابل تنظیم در پنل ادمین
     * فرمت: [ [min_qty, percent], ... ] مرتب بر اساس min_qty صعودی
     */
    public static function default_bulk_tiers(): array {
        return [
            [1,  0],
            [5,  5],
            [10, 10],
            [20, 15],
            [50, 20],
        ];
    }

    /**
     * گرفتن جدول تخفیف عمده از تنظیمات
     */
    public static function get_bulk_tiers(): array {
        $saved = get_option( self::OPTION_BULK_TIERS, '' );
        if ( ! $saved ) return self::default_bulk_tiers();

        $decoded = json_decode( $saved, true );
        if ( ! is_array($decoded) || empty($decoded) ) return self::default_bulk_tiers();

        // ولیدیشن
        $tiers = [];
        foreach ( $decoded as $row ) {
            if ( ! is_array($row) || count($row) < 2 ) continue;
            $qty = max(1, (int)$row[0]);
            $pct = max(0, min(99, (int)$row[1]));
            $tiers[] = [$qty, $pct];
        }
        if ( empty($tiers) ) return self::default_bulk_tiers();

        // مرتب‌سازی بر اساس min_qty
        usort( $tiers, function($a, $b){ return $a[0] - $b[0]; });
        return $tiers;
    }

    public static function save_bulk_tiers( array $tiers ): bool {
        $clean = [];
        foreach ( $tiers as $row ) {
            if ( ! is_array($row) || count($row) < 2 ) continue;
            $qty = max(1, (int)$row[0]);
            $pct = max(0, min(99, (int)$row[1]));
            $clean[] = [$qty, $pct];
        }
        if ( empty($clean) ) return false;
        usort( $clean, function($a, $b){ return $a[0] - $b[0]; });
        update_option( self::OPTION_BULK_TIERS, wp_json_encode( $clean ) );
        return true;
    }

    /**
     * حالت ترکیب تخفیف کاربر و عمده: add (جمع) یا max (بزرگ‌تر)
     */
    public static function get_combine_mode(): string {
        $m = get_option( self::OPTION_COMBINE_MODE, 'add' );
        return in_array($m, ['add','max'], true) ? $m : 'add';
    }

    /**
     * گرفتن درصد تخفیف یک کاربر از جدول grb_users
     */
    public static function get_user_discount( string $chat_id ): int {
        global $wpdb;
        $val = $wpdb->get_var( $wpdb->prepare(
            "SELECT discount_percent FROM {$wpdb->prefix}grb_users WHERE chat_id=%s LIMIT 1",
            $chat_id
        ));
        return max(0, min(99, (int) $val));
    }

    /**
     * تنظیم درصد تخفیف کاربر (توسط ادمین)
     */
    public static function set_user_discount( string $chat_id, int $percent ): bool {
        global $wpdb;
        $percent = max(0, min(99, $percent));

        // اطمینان از وجود کاربر — اگه نبود، بسازش
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT chat_id FROM {$wpdb->prefix}grb_users WHERE chat_id=%s LIMIT 1",
            $chat_id
        ));
        if ( ! $exists ) {
            $wpdb->insert( $wpdb->prefix . 'grb_users', [
                'chat_id'          => $chat_id,
                'discount_percent' => $percent,
            ]);
            return true;
        }

        $r = $wpdb->update(
            $wpdb->prefix . 'grb_users',
            ['discount_percent' => $percent],
            ['chat_id' => $chat_id],
            ['%d'],
            ['%s']
        );
        return $r !== false;
    }

    /**
     * درصد تخفیف عمده بر اساس تعداد
     */
    public static function bulk_percent_for( int $quantity ): int {
        if ( $quantity <= 0 ) return 0;
        $tiers = self::get_bulk_tiers();
        $applied = 0;
        foreach ( $tiers as [$min_qty, $pct] ) {
            if ( $quantity >= $min_qty ) $applied = $pct;
        }
        return $applied;
    }

    /**
     * محاسبه قیمت نهایی برای یک کاربر و تعداد مشخص
     *
     * @return array{
     *   unit_price: int,
     *   quantity: int,
     *   subtotal: int,
     *   user_discount: int,        // %
     *   bulk_discount: int,        // %
     *   total_discount: int,       // %
     *   discount_amount: int,      // تومان
     *   final_price: int,          // تومان
     * }
     */
    public static function calculate( string $chat_id, int $unit_price, int $quantity ): array {
        $unit_price = max(0, $unit_price);
        $quantity   = max(1, $quantity);
        $subtotal   = $unit_price * $quantity;

        $user_pct = self::get_user_discount( $chat_id );
        $bulk_pct = self::bulk_percent_for( $quantity );

        $combine = self::get_combine_mode();
        if ( $combine === 'max' ) {
            $total_pct = max( $user_pct, $bulk_pct );
        } else {
            // add — ولی محدود به ۹۹٪
            $total_pct = min( 99, $user_pct + $bulk_pct );
        }

        $discount_amount = (int) round( $subtotal * $total_pct / 100 );
        $final_price     = max( 0, $subtotal - $discount_amount );

        return [
            'unit_price'      => $unit_price,
            'quantity'        => $quantity,
            'subtotal'        => $subtotal,
            'user_discount'   => $user_pct,
            'bulk_discount'   => $bulk_pct,
            'total_discount'  => $total_pct,
            'discount_amount' => $discount_amount,
            'final_price'     => $final_price,
        ];
    }

    /**
     * فرمت کردن جدول تخفیف عمده برای نمایش به کاربر
     */
    public static function format_bulk_tiers_text(): string {
        $tiers = self::get_bulk_tiers();
        $out = '';
        $count = count($tiers);
        foreach ( $tiers as $i => [$min_qty, $pct] ) {
            $next = $tiers[$i+1] ?? null;
            $range = $next ? "{$min_qty} تا " . ($next[0] - 1) : "{$min_qty} به بالا";
            $pct_text = $pct > 0 ? "{$pct}٪ تخفیف" : 'بدون تخفیف';
            $out .= "• {$range} عدد: {$pct_text}\n";
        }
        return $out;
    }
}
