<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * اتصال به هوک‌های افزونه گیفت‌کارت — ارسال خودکار کد به ربات روبیکا
 */
class GRB_Hooks {

    public static function init(): void {
        add_action( 'gcs_order_delivered', [ __CLASS__, 'on_order_delivered' ], 10, 2 );
    }

    /**
     * وقتی سفارش پرداختی تحویل شد، کد را به ربات روبیکا بفرست
     */
    public static function on_order_delivered( $order, string $gift_code ): void {
        if ( ! is_object($order) || ! $gift_code ) return;

        $order_id = (int) $order->id;
        $link     = GRB_Database::get_order_link( $order_id, 'paid' );

        // سعی کن chat_id رو از buyer_phone پیدا کنی (سفارش‌های روبیکا chat_id رو در buyer_phone می‌ذارن)
        $chat_id = '';
        if ( $link && $link->chat_id ) {
            $chat_id = (string) $link->chat_id;
            if ( (int)$link->delivered === 1 ) return;
        } elseif ( ! empty($order->buyer_phone) ) {
            $phone = (string) $order->buyer_phone;
            // chat_id روبیکا alphanumeric هست و طولش > 20 معمولا
            if ( strlen($phone) > 20 && ! preg_match('/^[0-9+]+$/', $phone) ) {
                $chat_id = $phone;
            }
        }

        if ( ! $chat_id ) return;

        // ─── پاک کردن کد تخفیف فعال کاربر (اگه از این سفارش استفاده شده) ───
        if ( ! empty($order->coupon_code) && class_exists('GRB_Bot') ) {
            GRB_Bot::clear_user_coupon( $chat_id );
        }

        $product_title = 'گیفت‌کارت';
        if ( class_exists('GCS_Product') ) {
            $p = GCS_Product::get( (int)$order->product_id );
            if ( $p ) $product_title = (string)$p->title;
        }

        $price_fmt = number_format( (int)$order->amount );
        $ref_id    = $order->ref_id ?? '';

        // از parser یکپارچه استفاده کن — همه فرمت‌ها رو هندل می‌کنه
        $formatted_code = class_exists('GRB_Bot')
            ? GRB_Bot::format_credentials_block( $gift_code )
            : $gift_code;

        $msg  = "🎉 پرداخت موفق — کد شما آماده است!\n\n";
        $msg .= "✅ سفارش با موفقیت ثبت و تحویل داده شد.\n\n";
        $msg .= "🎁 محصول: **{$product_title}**\n";
        $msg .= "💰 مبلغ پرداختی: {$price_fmt} تومان\n";
        $msg .= "🔢 شماره سفارش: #{$order_id}\n";
        if ( $ref_id ) {
            $msg .= "🧾 کد پیگیری: {$ref_id}\n";
        }
        $msg .= "\n━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "🔑 کد اشتراک شما:\n\n";
        $msg .= "{$formatted_code}\n\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        $msg .= "> ⚠️ توجه: برای استفاده، آخرین نسخه اپلیکیشن BlueNetVPN را دانلود کرده و نام کاربری و رمز عبور داده شده رو داخل اپلیکیشن وارد کنید.\n\n";
        $msg .= "[📥 برای دانلود اپلیکیشن اینجا کلیک کنید](https://jasemhooti2.ir/BlueNet.apk)\n\n";
        $msg .= "این کد را ذخیره کنید 🙏\n";
        $msg .= "برای **خرید مجدد** /start بزنید.";

        $res = GRB_API::send_message_formatted( $chat_id, $msg );

        if ( $res['ok'] ) {
            if ( $link ) GRB_Database::mark_order_delivered( $order_id, 'paid' );
            GRB_Database::log( $chat_id, 'out', 'order_delivered', ['order_id'=>$order_id] );

            // اعلان به ادمین‌ها
            self::notify_admins_of_sale( $order, $product_title );
        } else {
            GRB_Database::log( $chat_id, 'out', 'order_deliver_failed', [
                'order_id' => $order_id,
                'error'    => $res['error'] ?? '',
            ]);
        }
    }

    /**
     * اعلان به همه‌ی ادمین‌ها وقتی یه فروش جدید موفق میشه
     */
    private static function notify_admins_of_sale( $order, string $product_title ): void {
        if ( ! class_exists('GRB_Stats') ) return;
        $admins = GRB_Stats::admin_chat_ids();
        if ( empty($admins) ) return;

        $fa_digits = function( $n ) {
            return strtr( (string)$n, [
                '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴',
                '5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',
                ','=>'،',
            ]);
        };

        $amount_fa = $fa_digits( number_format((int)$order->amount) );
        $time_fa   = $fa_digits( date('Y/m/d H:i') );
        $buyer     = $order->buyer_name ?? 'کاربر روبیکا';

        // پیدا کردن chat_id خریدار از grb_orders
        global $wpdb;
        $buyer_chat_id = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT chat_id FROM {$wpdb->prefix}grb_orders WHERE order_id=%d AND order_type='paid' LIMIT 1",
            (int)$order->id
        ));

        $msg  = "💰 فروش جدید!\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        $msg .= "🎁 محصول: {$product_title}\n";
        $msg .= "💵 مبلغ: {$amount_fa} تومان\n";
        $msg .= "👤 خریدار: {$buyer}\n";
        if ( $buyer_chat_id ) {
            $msg .= "🆔 آیدی روبیکا: {$buyer_chat_id}\n";
        }
        $msg .= "🔢 سفارش: #{$order->id}\n";
        $msg .= "📅 زمان: {$time_fa}\n\n";
        $msg .= "برای آمار کامل /admin بزنید.";

        foreach ( $admins as $admin_chat_id ) {
            GRB_API::send_message( $admin_chat_id, $msg );
        }
    }
}
