<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_RubinoPayment — مدیریت callback زرین‌پال برای اشتراک روبینو
 *
 * URL callback مثل: /?grb_rubino_pay=1&chat_id=XXXXX
 * زرین‌پال Authority و Status رو به این URL اضافه می‌کنه
 */
class GRB_RubinoPayment {

    public static function init(): void {
        add_action( 'init', [ __CLASS__, 'handle_callback' ] );
    }

    public static function handle_callback(): void {
        if ( empty($_GET['grb_rubino_pay']) ) return;

        $chat_id   = sanitize_text_field( $_GET['chat_id'] ?? '' );
        $authority = sanitize_text_field( $_GET['Authority'] ?? '' );
        $status    = sanitize_text_field( $_GET['Status'] ?? 'NOK' );

        if ( ! $chat_id || ! $authority ) {
            wp_die( 'پارامترهای نامعتبر', 'خطا', [ 'response' => 400 ] );
        }

        if ( ! class_exists('GRB_RubinoQuota') ) {
            wp_die( 'سیستم اشتراک در دسترس نیست', 'خطا', [ 'response' => 500 ] );
        }

        $result = GRB_RubinoQuota::verify_payment( $authority, $status, $chat_id );

        if ( $result['ok'] ) {
            $ref_id = $result['ref_id'];
            $days   = GRB_RubinoQuota::sub_days();
            $price  = number_format( GRB_RubinoQuota::sub_price() );

            // ارسال پیام تأیید به ربات
            if ( class_exists('GRB_API') ) {
                GRB_API::send_message( $chat_id,
                    "✅ پرداخت موفق! اشتراک روبینو فعال شد.\\n\\n"
                  . "📋 جزئیات:\\n"
                  . "مبلغ پرداختی: {$price} تومان\\n"
                  . "مدت اشتراک: {$days} روز\\n"
                  . "کد پیگیری: {$ref_id}\\n\\n"
                  . "🎬 می‌توانید پست‌های روبینو را بدون محدودیت دانلود کنید."
                );
            }

            // صفحه تأیید
            self::render_success_page( $ref_id, $days, $price );
        } else {
            $err = $result['error'] ?? 'پرداخت ناموفق بود';

            // ارسال پیام خطا به ربات
            if ( class_exists('GRB_API') && $status !== 'OK' ) {
                GRB_API::send_message( $chat_id,
                    "❌ پرداخت لغو یا ناموفق بود.\\n\\n"
                  . "در صورت کسر مبلغ، وجه تا ۷۲ ساعت به حساب شما برمی‌گردد.\\n"
                  . "در صورت نیاز با پشتیبانی تماس بگیرید."
                );
            }

            self::render_fail_page( $err );
        }

        exit;
    }

    private static function render_success_page( string $ref_id, int $days, string $price ): void {
        ?><!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>پرداخت موفق</title>
<style>
  *{box-sizing:border-box;margin:0;padding:0}
  body{font-family:Tahoma,sans-serif;background:#f0fdf4;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px}
  .card{background:#fff;border-radius:16px;padding:40px 32px;max-width:420px;width:100%;text-align:center;box-shadow:0 4px 24px rgba(0,0,0,.1)}
  .icon{font-size:64px;margin-bottom:20px}
  h1{color:#16a34a;font-size:22px;margin-bottom:12px}
  .info{background:#f0fdf4;border-radius:10px;padding:16px;margin:20px 0;text-align:right;line-height:2.2;color:#374151;font-size:14px}
  .ref{font-family:monospace;font-size:13px;color:#6b7280;margin-top:12px}
  .btn{display:inline-block;background:#16a34a;color:#fff;padding:12px 28px;border-radius:10px;text-decoration:none;font-size:15px;margin-top:20px}
</style>
</head>
<body>
<div class="card">
  <div class="icon">✅</div>
  <h1>پرداخت موفق!</h1>
  <div class="info">
    <div>💰 مبلغ: <?= esc_html($price) ?> تومان</div>
    <div>📅 مدت اشتراک: <?= esc_html($days) ?> روز</div>
    <div>🎬 دانلود نامحدود از روبینو</div>
  </div>
  <div class="ref">کد پیگیری: <?= esc_html($ref_id) ?></div>
  <p style="margin-top:16px;color:#6b7280;font-size:13px">اشتراک شما فعال شد. به ربات برگردید.</p>
</div>
</body>
</html><?php
    }

    private static function render_fail_page( string $err ): void {
        ?><!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>پرداخت ناموفق</title>
<style>
  *{box-sizing:border-box;margin:0;padding:0}
  body{font-family:Tahoma,sans-serif;background:#fef2f2;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px}
  .card{background:#fff;border-radius:16px;padding:40px 32px;max-width:420px;width:100%;text-align:center;box-shadow:0 4px 24px rgba(0,0,0,.1)}
  .icon{font-size:64px;margin-bottom:20px}
  h1{color:#dc2626;font-size:22px;margin-bottom:12px}
  .err{color:#6b7280;font-size:14px;margin:16px 0}
</style>
</head>
<body>
<div class="card">
  <div class="icon">❌</div>
  <h1>پرداخت ناموفق</h1>
  <p class="err"><?= esc_html($err) ?></p>
  <p style="color:#9ca3af;font-size:13px">به ربات برگردید و دوباره تلاش کنید.</p>
</div>
</body>
</html><?php
    }
}
