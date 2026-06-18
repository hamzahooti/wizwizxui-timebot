<?php
if ( ! defined('ABSPATH') ) exit;

/**
 * GRB_AI — یکپارچه‌سازی هوش مصنوعی AvalAI (سازگار با OpenAI) در ربات روبیکا.
 * مستندات: https://docs.avalai.ir  | Base URL: https://api.avalai.ir/v1
 */
class GRB_AI {

    const OPT_ENABLED  = 'grb_ai_enabled';
    const OPT_KEY      = 'grb_ai_key';
    const OPT_MODEL    = 'grb_ai_model';
    const OPT_SYSTEM   = 'grb_ai_system';
    const OPT_HISTORY  = 'grb_ai_history';      // تعداد پیام‌های نگه‌داشته‌شده در حافظه گفتگو
    const OPT_DAILY    = 'grb_ai_daily_limit';  // محدودیت پیام روزانه هر کاربر (۰ = نامحدود)
    const OPT_EXTRA_PRICE  = 'grb_ai_extra_price';   // قیمت هر پیامِ مازاد بر سهمیه (تومان)؛ ۰ = غیرفعال
    const OPT_INVITE_BONUS = 'grb_ai_invite_bonus';  // پیام اضافه‌ی روزانه به‌ازای هر دعوتِ تأییدشده؛ ۰ = غیرفعال
    const OPT_PLANS        = 'grb_ai_plans';         // پلن‌های اشتراک (آرایه)
    const OPT_SUBS         = 'grb_ai_subs';          // اشتراک‌های فعال: [ chat_id => expiry_ts ]
    const OPT_FREESUB_DESC = 'grb_ai_freesub_desc';  // توضیحات صفحه‌ی اشتراک رایگان
    const OPT_WELCOME  = 'grb_ai_welcome';
    const API_URL      = 'https://api.avalai.ir/v1/chat/completions';

    public static function init(): void {
        add_action( 'admin_menu', [ __CLASS__, 'admin_menu' ], 22 );
        add_action( 'admin_post_grb_ai_save', [ __CLASS__, 'action_save' ] );
        add_action( 'admin_post_grb_ai_plans_save', [ __CLASS__, 'action_plans_save' ] );
        add_action( 'admin_post_grb_chat_pattern_add', [ __CLASS__, 'action_pattern_add' ] );
        add_action( 'admin_post_grb_chat_pattern_del', [ __CLASS__, 'action_pattern_del' ] );
        add_action( 'admin_post_grb_chat_answer',      [ __CLASS__, 'action_chat_answer' ] );
        add_action( 'admin_post_grb_chat_unans_del',   [ __CLASS__, 'action_unans_del' ] );
        add_action( 'admin_post_grb_chat_unans_clear', [ __CLASS__, 'action_unans_clear' ] );
        add_action( 'init', [ __CLASS__, 'handle_payment_callback' ] );
    }

    /* ───────── تنظیمات ───────── */
    public static function is_enabled(): bool { return (int) get_option( self::OPT_ENABLED, 0 ) === 1; }
    public static function get_key(): string   { return trim( (string) get_option( self::OPT_KEY, '' ) ); }
    public static function get_model(): string {
        $m = trim( (string) get_option( self::OPT_MODEL, '' ) );
        return $m !== '' ? $m : 'gpt-4o-mini';
    }
    public static function get_system(): string {
        $s = trim( (string) get_option( self::OPT_SYSTEM, '' ) );
        return $s !== '' ? $s : 'تو دستیار هوش مصنوعی فارسی‌زبان و مودبِ این ربات هستی. کوتاه، دقیق و مفید پاسخ بده.';
    }
    public static function get_history_limit(): int { return max( 0, (int) get_option( self::OPT_HISTORY, 8 ) ); }
    public static function get_daily_limit(): int   { return max( 0, (int) get_option( self::OPT_DAILY, 0 ) ); }
    public static function get_extra_price(): int    { return max( 0, (int) get_option( self::OPT_EXTRA_PRICE, 0 ) ); }
    public static function get_invite_bonus(): int   { return max( 0, (int) get_option( self::OPT_INVITE_BONUS, 0 ) ); }
    public static function get_welcome(): string {
        $w = trim( (string) get_option( self::OPT_WELCOME, '' ) );
        return $w !== '' ? $w : "🤖 به دستیار هوش مصنوعی خوش آمدید!\n\nسوال خود را بنویسید تا پاسخ بدهم.\nبرای خروج، روی «🚪 پایان گفتگو» بزنید.";
    }
    public static function is_ready(): bool { return self::is_enabled() && self::get_key() !== ''; }

    /**
     * یک درخواست به AvalAI می‌فرستد.
     * @param array $messages آرایه‌ای از [ ['role'=>'system|user|assistant','content'=>'...'], ... ]
     * @return array ['ok'=>bool, 'text'=>string, 'error'=>string]
     */
    public static function ask( array $messages ): array {
        $key = self::get_key();
        if ( $key === '' ) return [ 'ok'=>false, 'text'=>'', 'error'=>'کلید API تنظیم نشده' ];

        $body = [
            'model'       => self::get_model(),
            'messages'    => array_values( $messages ),
            'temperature' => 0.7,
            'max_tokens'  => 1000,
        ];

        $res = wp_remote_post( self::API_URL, [
            'timeout' => 45,
            'headers' => [
                'Authorization' => 'Bearer ' . $key,
                'Content-Type'  => 'application/json',
            ],
            'body'    => wp_json_encode( $body ),
        ]);

        if ( is_wp_error( $res ) ) {
            return [ 'ok'=>false, 'text'=>'', 'error'=>$res->get_error_message() ];
        }

        $code = (int) wp_remote_retrieve_response_code( $res );
        $raw  = (string) wp_remote_retrieve_body( $res );
        $data = json_decode( $raw, true );

        if ( $code < 200 || $code >= 300 ) {
            $err = $data['error']['message'] ?? ( $data['message'] ?? ('HTTP '.$code) );
            return [ 'ok'=>false, 'text'=>'', 'error'=>(string)$err ];
        }

        $text = $data['choices'][0]['message']['content'] ?? '';
        if ( $text === '' ) return [ 'ok'=>false, 'text'=>'', 'error'=>'پاسخ خالی از سرور' ];

        return [ 'ok'=>true, 'text'=>(string)$text, 'error'=>'' ];
    }

    /* ───────── محدودیت روزانه + پرداخت/دعوت ───────── */

    private static function fa( $n ): string {
        $s = is_int($n) ? number_format($n) : (string) $n;
        return strtr( $s, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹'] );
    }

    private static function today_key( string $chat_id ): string {
        return 'grb_ai_cnt_' . substr( md5($chat_id), 0, 16 ) . '_' . wp_date('Ymd');
    }

    public static function used_today( string $chat_id ): int {
        return (int) get_transient( self::today_key($chat_id) );
    }

    private static function increment_today( string $chat_id ): void {
        set_transient( self::today_key($chat_id), self::used_today($chat_id) + 1, DAY_IN_SECONDS );
    }

    /** تعداد دعوت‌های تأییدشده‌ی کاربر (برای پاداش سهمیه). */
    public static function confirmed_invites( string $chat_id ): int {
        if ( class_exists('GRB_Referral') && method_exists('GRB_Referral','count_confirmed') ) {
            return (int) GRB_Referral::count_confirmed( $chat_id );
        }
        return 0;
    }

    /** سهمیه‌ی رایگانِ مؤثرِ روزانه = پایه + (دعوت‌های تأییدشده × پاداش هر دعوت). */
    public static function effective_free_limit( string $chat_id ): int {
        $base = self::get_daily_limit();
        if ( $base <= 0 ) return 0; // ۰ = نامحدود (سیستم سهمیه خاموش)
        return $base + self::confirmed_invites($chat_id) * self::get_invite_bonus();
    }

    /**
     * یک پیام را «مصرف» می‌کند: اگر در سهمیه‌ی رایگان باشد، می‌شمارد و اجازه می‌دهد؛
     * در غیر این صورت در صورت تنظیم قیمت، هزینه را از کیف پول کسر می‌کند.
     *
     * @return array{allowed:bool,mode:string,charged:int,...}
     *   mode = unlimited | free | paid | blocked
     */
    public static function consume( string $chat_id ): array {
        // اشتراک فعال → نامحدود
        if ( self::has_active_sub( $chat_id ) ) {
            return [ 'allowed'=>true, 'mode'=>'sub', 'charged'=>0 ];
        }

        $base = self::get_daily_limit();
        if ( $base <= 0 ) {
            return [ 'allowed'=>true, 'mode'=>'unlimited', 'charged'=>0 ];
        }

        $free_limit = self::effective_free_limit( $chat_id );
        $used       = self::used_today( $chat_id );

        if ( $used < $free_limit ) {
            self::increment_today( $chat_id );
            return [ 'allowed'=>true, 'mode'=>'free', 'charged'=>0,
                     'remaining_free'=>max(0, $free_limit - $used - 1) ];
        }

        // سهمیه‌ی رایگان تمام شد → تلاش برای پرداخت از کیف پول
        $price = self::get_extra_price();
        if ( $price > 0 && class_exists('GRB_Wallet') ) {
            $bal = (int) GRB_Wallet::get_balance( $chat_id );
            if ( $bal >= $price ) {
                $res = GRB_Wallet::debit( $chat_id, $price, 'ai_message', [ 'note'=>'گفتگوی هوش مصنوعی' ] );
                if ( ! empty($res['success']) ) {
                    self::increment_today( $chat_id );
                    return [ 'allowed'=>true, 'mode'=>'paid', 'charged'=>$price,
                             'balance'=>(int)($res['balance'] ?? 0) ];
                }
            }
        }

        return [ 'allowed'=>false, 'mode'=>'blocked', 'charged'=>0,
                 'free_limit'=>$free_limit, 'price'=>$price ];
    }

    /** پیامی که هنگام اتمام سهمیه به کاربر نشان داده می‌شود (متن سرتیتر؛ دکمه‌ها در ربات اضافه می‌شوند). */
    public static function limit_message( string $chat_id, array $d = [] ): string {
        $free  = (int) ( $d['free_limit'] ?? self::effective_free_limit($chat_id) );
        $price = (int) ( $d['price'] ?? self::get_extra_price() );

        $msg = "⚠️ **سهمیه‌ی رایگانِ** امروزِ شما **(" . self::fa($free) . " پیام)** به اتمام رسید. برای ادامه، یکی از گزینه‌های زیر را انتخاب کنید:";
        if ( $price > 0 ) {
            $bal = class_exists('GRB_Wallet') ? (int) GRB_Wallet::get_balance($chat_id) : 0;
            $msg .= "\n\n💳 هر پیامِ اضافه: " . self::fa($price) . " تومان — موجودی شما: " . self::fa($bal) . " تومان\n";
            if ( $bal < $price ) {
                $msg .= "موجودی کافی نیست؛ می‌توانید کیف پول را شارژ کنید یا اشتراک بگیرید.\n";
            }
        }
        return $msg;
    }

    /* ───────── پلن‌های اشتراک ───────── */
    public static function get_plans( bool $only_enabled = false ): array {
        $p = get_option( self::OPT_PLANS, [] );
        if ( ! is_array($p) ) $p = [];
        if ( $only_enabled ) {
            $p = array_values( array_filter( $p, function( $x ) { return ! empty( $x['enabled'] ); } ) );
        }
        return $p;
    }

    public static function get_plan( string $id ): ?array {
        foreach ( self::get_plans() as $p ) {
            if ( (string) ( $p['id'] ?? '' ) === $id ) return $p;
        }
        return null;
    }

    public static function save_plans( array $plans ): void {
        update_option( self::OPT_PLANS, array_values( $plans ), false );
    }

    public static function has_plans(): bool {
        return ! empty( self::get_plans( true ) );
    }

    public static function get_freesub_desc(): string {
        return trim( (string) get_option( self::OPT_FREESUB_DESC, '' ) );
    }

    /* ───────── اشتراک کاربر ───────── */
    private static function subs(): array {
        $s = get_option( self::OPT_SUBS, [] );
        return is_array($s) ? $s : [];
    }

    public static function sub_expiry( string $chat_id ): int {
        return (int) ( self::subs()[ $chat_id ] ?? 0 );
    }

    public static function has_active_sub( string $chat_id ): bool {
        return self::sub_expiry( $chat_id ) > time();
    }

    /** اشتراک را به‌اندازه‌ی $days روز تمدید می‌کند (از زمان فعلی یا انتهای اشتراک موجود). */
    public static function grant_sub( string $chat_id, int $days ): int {
        $days = max( 1, $days );
        $s    = self::subs();
        $base = max( time(), (int) ( $s[ $chat_id ] ?? 0 ) );
        $expiry = $base + $days * DAY_IN_SECONDS;
        $s[ $chat_id ] = $expiry;
        update_option( self::OPT_SUBS, $s, false );
        return $expiry;
    }

    /* ───────── درگاه پرداخت (Zarinpal) ───────── */
    const OPT_PENDING_PAY = 'grb_ai_pending_pay';
    const OPT_DONE_PAY    = 'grb_ai_done_pay';

    /**
     * ساخت لینک پرداخت برای خرید یک پلن از طریق درگاه.
     * @return array{ok:bool,url?:string,error?:string}
     */
    public static function create_payment( string $chat_id, string $plan_id, string $phone = '' ): array {
        $plan = self::get_plan( $plan_id );
        if ( ! $plan || empty( $plan['enabled'] ) ) {
            return [ 'ok'=>false, 'error'=>'پلن نامعتبر است' ];
        }
        if ( ! class_exists('GCS_Payment') ) {
            return [ 'ok'=>false, 'error'=>'درگاه پرداخت در دسترس نیست' ];
        }
        $price = (int) ( $plan['price'] ?? 0 );
        $days  = max( 1, (int) ( $plan['days'] ?? 30 ) );
        $title = (string) ( $plan['title'] ?? 'اشتراک' );
        if ( $price <= 0 ) {
            return [ 'ok'=>false, 'error'=>'این پلن رایگان است' ];
        }

        $callback = add_query_arg([
            'grb_ai_pay' => '1',
            'chat_id'    => $chat_id,
        ], home_url('/') );

        $desc = "اشتراک هوش مصنوعی: {$title} ({$days} روز)";
        $res  = GCS_Payment::request( $price, $desc, '', $phone, $callback );
        if ( isset( $res['error'] ) ) {
            return [ 'ok'=>false, 'error'=>$res['error'] ];
        }
        $authority = (string) ( $res['authority'] ?? '' );
        if ( $authority === '' ) {
            return [ 'ok'=>false, 'error'=>'دریافت Authority از درگاه ناموفق بود' ];
        }

        // نگاشت authority → پلن (تا callback بداند کدام پلن را فعال کند)
        $pend = get_option( self::OPT_PENDING_PAY, [] );
        if ( ! is_array($pend) ) $pend = [];
        $pend[ $authority ] = [
            'chat_id' => $chat_id,
            'plan_id' => $plan_id,
            'price'   => $price,
            'days'    => $days,
            'title'   => $title,
            'created' => time(),
        ];
        if ( count($pend) > 500 ) $pend = array_slice( $pend, -500, null, true );
        update_option( self::OPT_PENDING_PAY, $pend, false );

        if ( class_exists('GRB_Database') ) {
            GRB_Database::log( $chat_id, 'out', 'ai_pay_init', [ 'authority'=>$authority, 'price'=>$price, 'days'=>$days ] );
        }

        return [ 'ok'=>true, 'url'=>GCS_Payment::gateway_url( $authority ) ];
    }

    /**
     * تأیید پرداخت در callback درگاه.
     * @return array{ok:bool,ref_id?:string,days?:int,price?:int,title?:string,chat_id?:string,error?:string}
     */
    public static function verify_payment( string $authority, string $status, string $chat_id ): array {
        if ( $status !== 'OK' ) {
            return [ 'ok'=>false, 'error'=>'پرداخت لغو شد' ];
        }
        if ( ! class_exists('GCS_Payment') ) {
            return [ 'ok'=>false, 'error'=>'درگاه در دسترس نیست' ];
        }

        $pend = get_option( self::OPT_PENDING_PAY, [] );
        if ( ! is_array($pend) ) $pend = [];
        $rec = $pend[ $authority ] ?? null;
        if ( ! $rec ) {
            return [ 'ok'=>false, 'error'=>'تراکنش یافت نشد یا منقضی شده است' ];
        }

        // ضدِ تأییدِ دوباره
        $done = get_option( self::OPT_DONE_PAY, [] );
        if ( ! is_array($done) ) $done = [];
        if ( in_array( $authority, $done, true ) ) {
            return [ 'ok'=>false, 'error'=>'این پرداخت قبلاً تأیید شده است' ];
        }

        $price  = (int) ( $rec['price'] ?? 0 );
        $days   = max( 1, (int) ( $rec['days'] ?? 30 ) );
        $title  = (string) ( $rec['title'] ?? 'اشتراک' );
        $target = (string) ( $rec['chat_id'] ?? $chat_id );

        $res = GCS_Payment::verify( $price, $authority );
        if ( isset( $res['error'] ) ) {
            if ( class_exists('GRB_Database') ) {
                GRB_Database::log( $target, 'in', 'ai_pay_fail', [ 'authority'=>$authority, 'error'=>$res['error'] ] );
            }
            return [ 'ok'=>false, 'error'=>$res['error'] ];
        }
        $ref = (string) ( $res['ref_id'] ?? $authority );

        self::grant_sub( $target, $days );

        unset( $pend[ $authority ] );
        update_option( self::OPT_PENDING_PAY, $pend, false );
        $done[] = $authority;
        if ( count($done) > 1000 ) $done = array_slice( $done, -1000 );
        update_option( self::OPT_DONE_PAY, $done, false );

        if ( class_exists('GRB_Database') ) {
            GRB_Database::log( $target, 'in', 'ai_pay_ok', [ 'authority'=>$authority, 'ref'=>$ref, 'days'=>$days ] );
        }

        return [ 'ok'=>true, 'ref_id'=>$ref, 'days'=>$days, 'price'=>$price, 'title'=>$title, 'chat_id'=>$target ];
    }

    /** هندلر callback زرین‌پال: /?grb_ai_pay=1&chat_id=...&Authority=...&Status=... */
    public static function handle_payment_callback(): void {
        if ( empty( $_GET['grb_ai_pay'] ) ) return;

        $chat_id   = sanitize_text_field( $_GET['chat_id'] ?? '' );
        $authority = sanitize_text_field( $_GET['Authority'] ?? '' );
        $status    = sanitize_text_field( $_GET['Status'] ?? 'NOK' );
        if ( ! $chat_id || ! $authority ) {
            wp_die( 'پارامترهای نامعتبر', 'خطا', [ 'response' => 400 ] );
        }

        $res = self::verify_payment( $authority, $status, $chat_id );

        if ( ! empty( $res['ok'] ) ) {
            $days  = (int) $res['days'];
            $price = number_format( (int) $res['price'] );
            $title = (string) $res['title'];
            $ref   = (string) $res['ref_id'];

            if ( class_exists('GRB_API') ) {
                GRB_API::send_message( $chat_id,
                    "✅ پرداخت موفق! اشتراک «{$title}» فعال شد.\n\n"
                  . "مبلغ: {$price} تومان\n"
                  . "مدت: {$days} روز\n"
                  . "کد پیگیری: {$ref}\n\n"
                  . "🤖 اکنون گفتگوی نامحدود با هوش مصنوعی فعال است."
                );
            }
            self::render_pay_page( true, "اشتراک «{$title}» فعال شد", $days, $price, $ref, '' );
        } else {
            if ( class_exists('GRB_API') && $status !== 'OK' ) {
                GRB_API::send_message( $chat_id,
                    "❌ پرداخت لغو یا ناموفق بود.\nدر صورت کسر مبلغ، تا ۷۲ ساعت بازمی‌گردد."
                );
            }
            self::render_pay_page( false, $res['error'] ?? 'پرداخت ناموفق بود', 0, '', '', $res['error'] ?? '' );
        }
        exit;
    }

    private static function render_pay_page( bool $ok, string $title, int $days, string $price, string $ref, string $err ): void {
        $bg   = $ok ? '#f0fdf4' : '#fef2f2';
        $col  = $ok ? '#16a34a' : '#dc2626';
        $icon = $ok ? '✅' : '❌';
        ?><!DOCTYPE html>
<html lang="fa" dir="rtl"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $ok ? 'پرداخت موفق' : 'پرداخت ناموفق' ?></title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:Tahoma,sans-serif;background:<?= $bg ?>;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px}
.card{background:#fff;border-radius:16px;padding:40px 32px;max-width:420px;width:100%;text-align:center;box-shadow:0 4px 24px rgba(0,0,0,.1)}
.icon{font-size:64px;margin-bottom:20px}
h1{color:<?= $col ?>;font-size:22px;margin-bottom:12px}
.info{background:<?= $bg ?>;border-radius:10px;padding:16px;margin:20px 0;text-align:right;line-height:2.2;color:#374151;font-size:14px}
.ref{font-family:monospace;font-size:13px;color:#6b7280;margin-top:12px}
.err{color:#6b7280;font-size:14px;margin:16px 0}
</style></head><body>
<div class="card">
  <div class="icon"><?= $icon ?></div>
  <h1><?= $ok ? 'پرداخت موفق!' : 'پرداخت ناموفق' ?></h1>
  <?php if ( $ok ): ?>
    <div class="info">
      <div>🤖 <?= esc_html($title) ?></div>
      <div>💰 مبلغ: <?= esc_html($price) ?> تومان</div>
      <div>📅 مدت: <?= esc_html($days) ?> روز</div>
    </div>
    <div class="ref">کد پیگیری: <?= esc_html($ref) ?></div>
    <p style="margin-top:16px;color:#6b7280;font-size:13px">اشتراک شما فعال شد. به ربات برگردید.</p>
  <?php else: ?>
    <p class="err"><?= esc_html($err ?: $title) ?></p>
    <p style="color:#9ca3af;font-size:13px">به ربات برگردید و دوباره تلاش کنید.</p>
  <?php endif; ?>
</div></body></html><?php
    }

    /** نگه‌داشته‌شده برای سازگاری — معادل consume()['allowed']. */
    public static function check_and_count( string $chat_id ): bool {
        $d = self::consume( $chat_id );
        return ! empty( $d['allowed'] );
    }

    /* ───────── پنل ادمین ───────── */
    public static function admin_menu(): void {
        add_submenu_page(
            'grb-settings',
            'هوش مصنوعی',
            '🤖 هوش مصنوعی',
            'manage_options',
            'grb-ai',
            [ __CLASS__, 'render_settings_page' ]
        );
    }

    public static function render_settings_page(): void {
        if ( ! current_user_can('manage_options') ) return;
        $enabled = self::is_enabled();
        $key     = (string) get_option( self::OPT_KEY, '' );
        $model   = self::get_model();
        $system  = self::get_system();
        $history = self::get_history_limit();
        $daily   = self::get_daily_limit();
        $extra_price  = self::get_extra_price();
        $invite_bonus = self::get_invite_bonus();
        $freesub_desc = (string) get_option( self::OPT_FREESUB_DESC, '' );
        $plans        = self::get_plans();
        $welcome = self::get_welcome();
        $notice  = isset($_GET['msg']) ? sanitize_text_field( wp_unslash($_GET['msg']) ) : '';
        ?>
        <div class="wrap" dir="rtl" style="max-width:760px">
            <h1>🤖 دستیار هوش مصنوعی (AvalAI)</h1>
            <?php if ( $notice ): ?>
                <div class="notice notice-success"><p><?php echo esc_html($notice); ?></p></div>
            <?php endif; ?>
            <p class="description">با اتصال به سرویس <b>AvalAI</b> (سازگار با OpenAI)، کاربران می‌توانند داخل ربات با هوش مصنوعی گفتگو کنند. کلید API را از پنل avalai.ir دریافت کنید.</p>

            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                <?php wp_nonce_field('grb_ai_save','grb_ai_nonce'); ?>
                <input type="hidden" name="action" value="grb_ai_save">
                <table class="form-table">
                    <tr>
                        <th>فعال‌سازی</th>
                        <td><label><input type="checkbox" name="enabled" value="1" <?php checked($enabled); ?>> نمایش دکمه «🤖 هوش مصنوعی» در منوی ربات</label></td>
                    </tr>
                    <tr>
                        <th>کلید API (AvalAI)</th>
                        <td><input type="text" name="key" value="<?php echo esc_attr($key); ?>" dir="ltr" class="regular-text" placeholder="aa-..." style="width:100%"></td>
                    </tr>
                    <tr>
                        <th>مدل</th>
                        <td>
                            <input type="text" name="model" value="<?php echo esc_attr($model); ?>" dir="ltr" class="regular-text" placeholder="gpt-4o-mini">
                            <p class="description">مثال: <code>gpt-4o-mini</code> ، <code>gpt-4o</code> ، <code>gpt-4.1-mini</code> ، یا مدل‌های دیگرِ موجود در AvalAI.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>دستور سیستمی (شخصیت)</th>
                        <td><textarea name="system" rows="3" class="large-text" dir="rtl"><?php echo esc_textarea($system); ?></textarea>
                            <p class="description">رفتار و لحن دستیار را تعیین می‌کند.</p></td>
                    </tr>
                    <tr>
                        <th>پیام خوش‌آمد</th>
                        <td><textarea name="welcome" rows="3" class="large-text" dir="rtl"><?php echo esc_textarea($welcome); ?></textarea></td>
                    </tr>
                    <tr>
                        <th>حافظه‌ی گفتگو</th>
                        <td><input type="number" name="history" value="<?php echo (int)$history; ?>" min="0" max="30" style="width:90px"> پیام آخر
                            <p class="description">چند پیام آخر برای حفظ زمینه‌ی گفتگو به مدل ارسال شود (۰ = بدون حافظه).</p></td>
                    </tr>
                    <tr>
                        <th>محدودیت روزانه هر کاربر</th>
                        <td><input type="number" name="daily" value="<?php echo (int)$daily; ?>" min="0" style="width:90px"> پیام رایگان در روز
                            <p class="description">۰ یعنی نامحدود (سیستم سهمیه خاموش). برای کنترل هزینه، یک عدد بگذارید.</p></td>
                    </tr>
                    <tr>
                        <th>قیمت هر پیامِ مازاد</th>
                        <td><input type="number" name="extra_price" value="<?php echo (int)$extra_price; ?>" min="0" step="500" style="width:120px"> تومان
                            <p class="description">پس از اتمام سهمیه‌ی رایگان، هر پیام به این مبلغ از «کیف پول» کاربر کسر می‌شود. ۰ = پرداخت غیرفعال.</p></td>
                    </tr>
                    <tr>
                        <th>پاداش هر دعوت</th>
                        <td><input type="number" name="invite_bonus" value="<?php echo (int)$invite_bonus; ?>" min="0" style="width:90px"> پیام در روز به‌ازای هر دعوتِ تأییدشده
                            <p class="description">سهمیه‌ی رایگانِ روزانه = محدودیت پایه + (دعوت‌های تأییدشده × این عدد). ۰ = پاداش دعوت غیرفعال. (نیازمند فعال‌بودن سیستم دعوت)</p></td>
                    </tr>
                    <tr>
                        <th>توضیحات «اشتراک رایگان»</th>
                        <td><textarea name="freesub_desc" rows="3" class="large-text" dir="rtl" placeholder="متنی که در صفحه‌ی دریافت اشتراک رایگان (دعوت دوستان) نمایش داده می‌شود..."><?php echo esc_textarea($freesub_desc); ?></textarea>
                            <p class="description">وقتی کاربر روی «🎁 اشتراک رایگان» بزند، این توضیح به همراه کد دعوت او نمایش داده می‌شود.</p></td>
                    </tr>
                </table>
                <p><button class="button button-primary button-large">💾 ذخیره تنظیمات</button></p>
            </form>

            <hr style="margin:28px 0">

            <h2>🛒 پلن‌های اشتراک هوش مصنوعی</h2>
            <p class="description">پلن‌هایی که پس از اتمام سهمیه به کاربر نمایش داده می‌شوند. قیمت از «کیف پول» کاربر کسر می‌شود و اشتراک به‌مدت تعیین‌شده فعال می‌گردد (در طول اشتراک، گفتگو نامحدود است).</p>

            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                <?php wp_nonce_field('grb_ai_plans_save','grb_ai_plans_nonce'); ?>
                <input type="hidden" name="action" value="grb_ai_plans_save">
                <table class="widefat striped" id="grb-plans-table" style="margin-top:10px;border-radius:8px;overflow:hidden">
                    <thead>
                        <tr>
                            <th style="width:22%">عنوان</th>
                            <th style="width:16%">قیمت (تومان)</th>
                            <th style="width:12%">مدت (روز)</th>
                            <th>توضیحات</th>
                            <th style="width:8%;text-align:center">فعال</th>
                            <th style="width:8%"></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                    if ( empty($plans) ) {
                        // یک ردیف نمونه‌ی خالی برای شروع
                        $plans = [ [ 'id'=>'', 'title'=>'', 'desc'=>'', 'price'=>0, 'days'=>30, 'enabled'=>1 ] ];
                    }
                    foreach ( $plans as $p ):
                        $pen = ! empty($p['enabled']);
                    ?>
                        <tr class="grb-plan-row">
                            <td>
                                <input type="hidden" name="id[]" value="<?php echo esc_attr($p['id'] ?? ''); ?>">
                                <input type="text" name="title[]" value="<?php echo esc_attr($p['title'] ?? ''); ?>" placeholder="مثلاً اشتراک یک‌ماهه" style="width:100%">
                            </td>
                            <td><input type="number" name="price[]" value="<?php echo (int)($p['price'] ?? 0); ?>" min="0" step="500" style="width:110px"></td>
                            <td><input type="number" name="days[]" value="<?php echo (int)($p['days'] ?? 30); ?>" min="1" style="width:70px"></td>
                            <td><input type="text" name="desc[]" value="<?php echo esc_attr($p['desc'] ?? ''); ?>" placeholder="توضیحات این پلن" style="width:100%"></td>
                            <td style="text-align:center">
                                <input type="hidden" name="en[]" value="<?php echo $pen ? '1' : '0'; ?>" class="grb-en">
                                <input type="checkbox" class="grb-en-cb" <?php checked($pen); ?>>
                            </td>
                            <td><button type="button" class="button grb-plan-del">حذف</button></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p style="margin-top:10px">
                    <button type="button" class="button" id="grb-plan-add">➕ افزودن پلن</button>
                    <button class="button button-primary" style="margin-right:8px">💾 ذخیره پلن‌ها</button>
                </p>
            </form>

            <script>
            (function(){
                var table = document.getElementById('grb-plans-table');
                function wire(row){
                    var cb = row.querySelector('.grb-en-cb');
                    var hidden = row.querySelector('.grb-en');
                    if (cb && hidden){ cb.addEventListener('change', function(){ hidden.value = cb.checked ? '1' : '0'; }); }
                    var del = row.querySelector('.grb-plan-del');
                    if (del){ del.addEventListener('click', function(){
                        if (table.querySelectorAll('.grb-plan-row').length > 1) { row.remove(); }
                        else { row.querySelectorAll('input[type=text],input[type=number]').forEach(function(i){ i.value=''; }); }
                    }); }
                }
                table.querySelectorAll('.grb-plan-row').forEach(wire);
                document.getElementById('grb-plan-add').addEventListener('click', function(){
                    var tb = table.querySelector('tbody');
                    var first = table.querySelector('.grb-plan-row');
                    var row = first.cloneNode(true);
                    row.querySelectorAll('input').forEach(function(i){
                        if (i.type==='checkbox'){ i.checked=true; }
                        else if (i.classList.contains('grb-en')){ i.value='1'; }
                        else if (i.name==='days[]'){ i.value='30'; }
                        else if (i.name==='price[]'){ i.value='0'; }
                        else { i.value=''; }
                    });
                    tb.appendChild(row);
                    wire(row);
                });
            })();
            </script>

            <hr style="margin:28px 0">

            <h2>🤖 سیستم پاسخ‌گوی الگویی (گروه‌ها)</h2>
            <p class="description">الگوهای دلخواه برای پاسخ‌دهیِ ربات در گروه‌ها. اگر پیامِ کاربر شاملِ «کلیدواژه» باشد (حتی با متنِ اضافه قبل/بعدش)، ربات یکی از پاسخ‌ها را به‌صورت تصادفی و در قالب ریپلای می‌فرستد. این الگوها برای همه‌ی گروه‌ها اعمال می‌شوند.</p>

            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                <?php wp_nonce_field('grb_chat_pattern_add','grb_chat_nonce'); ?>
                <input type="hidden" name="action" value="grb_chat_pattern_add">
                <table class="form-table" style="max-width:820px">
                    <tr><th style="width:200px">پیام کاربر (کلیدواژه)</th>
                        <td><input type="text" name="cp_kw" class="large-text" placeholder="مثال: جواب بده" required></td></tr>
                    <tr><th>پاسخ‌های ربات</th>
                        <td><textarea name="cp_replies" rows="5" class="large-text" placeholder="هر پاسخ را در یک خط بنویسید (یا با «،» جدا کنید):&#10;هان میخوای چی بگم&#10;چی میخوای&#10;خسته شدم از بس جواب دادم" required></textarea>
                            <p class="description">هر بار یکی از این پاسخ‌ها تصادفی فرستاده می‌شود. کلیدواژه‌ی تکراری، پاسخ‌های قبلی‌اش را جایگزین می‌کند.</p></td></tr>
                </table>
                <p><button class="button button-primary">➕ ثبت الگو</button></p>
            </form>

            <?php $patterns = GRB_GroupChat::get_custom(''); ?>
            <h3>📋 الگوهای ثبت‌شده (<?php echo count($patterns); ?>)</h3>
            <?php if ( empty($patterns) ): ?>
                <p>هنوز الگویی تعریف نشده است.</p>
            <?php else: ?>
                <table class="widefat striped"><thead><tr><th style="width:50px">#</th><th>کلیدواژه</th><th>پاسخ‌ها</th><th style="width:70px"></th></tr></thead><tbody>
                <?php foreach ( $patterns as $i => $row ):
                    $kw = (string) ( $row['raw'] ?? ($row['kw'] ?? '') );
                    $replies = is_array($row['replies'] ?? null) ? $row['replies'] : [];
                    $rtxt = esc_html( implode('  •  ', array_map(function($r){ return mb_substr((string)$r,0,50); }, array_slice($replies,0,8))) );
                    if ( count($replies) > 8 ) $rtxt .= ' …';
                ?>
                    <tr><td><?php echo (int)$i+1; ?></td>
                        <td><strong><?php echo esc_html($kw); ?></strong></td>
                        <td><?php echo $rtxt; ?> <span style="color:#888">(<?php echo count($replies); ?> پاسخ)</span></td>
                        <td><form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>" onsubmit="return confirm('این الگو حذف شود؟')">
                            <?php wp_nonce_field('grb_chat_pattern_del','grb_chat_nonce'); ?>
                            <input type="hidden" name="action" value="grb_chat_pattern_del">
                            <input type="hidden" name="cp_index" value="<?php echo (int)$i; ?>">
                            <button class="button button-small">حذف</button>
                        </form></td></tr>
                <?php endforeach; ?>
                </tbody></table>
            <?php endif; ?>

            <hr style="margin:28px 0">

            <?php $unans = GRB_GroupChat::get_unanswered(''); ?>
            <h2>❓ پاسخ به ریپلای‌های بی‌جواب (<?php echo count($unans); ?>)</h2>
            <p class="description">پیام‌هایی که کاربران با ریپلای روی ربات پرسیده‌اند و ربات جوابشان را نمی‌دانست. برای هرکدام پاسخ تعریف کنید تا از این به بعد همان را بدهد.</p>
            <?php if ( empty($unans) ): ?>
                <p>فعلاً سؤال بی‌پاسخی ثبت نشده است.</p>
            <?php else: ?>
                <table class="widefat striped"><thead><tr><th style="width:60px">دفعات</th><th>پیام کاربر</th><th>تعریف پاسخ‌ها</th><th style="width:60px"></th></tr></thead><tbody>
                <?php foreach ( $unans as $i => $row ):
                    $q = (string) ( $row['q'] ?? '' ); $c = (int) ( $row['c'] ?? 1 );
                ?>
                    <tr><td><?php echo $c; ?>×</td>
                        <td><strong><?php echo esc_html($q); ?></strong></td>
                        <td><form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                            <?php wp_nonce_field('grb_chat_answer','grb_chat_nonce'); ?>
                            <input type="hidden" name="action" value="grb_chat_answer">
                            <input type="hidden" name="cp_kw" value="<?php echo esc_attr($q); ?>">
                            <textarea name="cp_replies" rows="2" class="large-text" placeholder="هر پاسخ در یک خط (یا با «،»)..." required></textarea>
                            <button class="button button-primary button-small" style="margin-top:5px">تعریف پاسخ</button>
                        </form></td>
                        <td><form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>" onsubmit="return confirm('حذف شود؟')">
                            <?php wp_nonce_field('grb_chat_unans_del','grb_chat_nonce'); ?>
                            <input type="hidden" name="action" value="grb_chat_unans_del">
                            <input type="hidden" name="unans_index" value="<?php echo (int)$i; ?>">
                            <button class="button button-small">حذف</button>
                        </form></td></tr>
                <?php endforeach; ?>
                </tbody></table>
                <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>" onsubmit="return confirm('همه پاک شوند؟')" style="margin-top:8px">
                    <?php wp_nonce_field('grb_chat_unans_clear','grb_chat_nonce'); ?>
                    <input type="hidden" name="action" value="grb_chat_unans_clear">
                    <button class="button button-secondary">پاک‌کردن همه</button>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    public static function action_save(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_ai_save','grb_ai_nonce');

        update_option( self::OPT_ENABLED, isset($_POST['enabled']) ? 1 : 0 );
        update_option( self::OPT_KEY,     sanitize_text_field( wp_unslash($_POST['key'] ?? '') ) );
        update_option( self::OPT_MODEL,   sanitize_text_field( wp_unslash($_POST['model'] ?? '') ) );
        update_option( self::OPT_SYSTEM,  sanitize_textarea_field( wp_unslash($_POST['system'] ?? '') ) );
        update_option( self::OPT_WELCOME, sanitize_textarea_field( wp_unslash($_POST['welcome'] ?? '') ) );
        update_option( self::OPT_HISTORY, max(0, min(30, (int)($_POST['history'] ?? 8))) );
        update_option( self::OPT_DAILY,   max(0, (int)($_POST['daily'] ?? 0)) );
        update_option( self::OPT_EXTRA_PRICE,  max(0, (int)($_POST['extra_price'] ?? 0)) );
        update_option( self::OPT_INVITE_BONUS, max(0, (int)($_POST['invite_bonus'] ?? 0)) );
        update_option( self::OPT_FREESUB_DESC, sanitize_textarea_field( wp_unslash($_POST['freesub_desc'] ?? '') ) );

        wp_safe_redirect( add_query_arg(['msg'=>'تنظیمات ذخیره شد.'], admin_url('admin.php?page=grb-ai')) );
        exit;
    }

    /* ───────── سیستم الگوی سفارشی و سؤالات بی‌پاسخ (سراسری) ───────── */

    private static function chat_back( string $msg ): void {
        wp_safe_redirect( add_query_arg(['msg'=>$msg], admin_url('admin.php?page=grb-ai')) );
        exit;
    }

    public static function action_pattern_add(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_chat_pattern_add','grb_chat_nonce');
        $ok = class_exists('GRB_GroupChat') && GRB_GroupChat::add_custom( '',
            sanitize_text_field( wp_unslash($_POST['cp_kw'] ?? '') ),
            sanitize_textarea_field( wp_unslash($_POST['cp_replies'] ?? '') )
        );
        self::chat_back( $ok ? 'الگو ثبت شد.' : 'کلیدواژه یا پاسخ نامعتبر بود.' );
    }

    public static function action_pattern_del(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_chat_pattern_del','grb_chat_nonce');
        if ( class_exists('GRB_GroupChat') ) GRB_GroupChat::delete_custom( '', (int)($_POST['cp_index'] ?? -1) );
        self::chat_back( 'الگو حذف شد.' );
    }

    public static function action_chat_answer(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_chat_answer','grb_chat_nonce');
        $kw = sanitize_text_field( wp_unslash($_POST['cp_kw'] ?? '') );
        $ok = class_exists('GRB_GroupChat') && GRB_GroupChat::add_custom( '', $kw,
            sanitize_textarea_field( wp_unslash($_POST['cp_replies'] ?? '') )
        );
        if ( $ok && class_exists('GRB_GroupChat') ) GRB_GroupChat::resolve_unanswered( '', $kw );
        self::chat_back( $ok ? 'پاسخ‌ها تعریف شد.' : 'پاسخ نامعتبر بود.' );
    }

    public static function action_unans_del(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_chat_unans_del','grb_chat_nonce');
        if ( class_exists('GRB_GroupChat') ) GRB_GroupChat::delete_unanswered( '', (int)($_POST['unans_index'] ?? -1) );
        self::chat_back( 'سؤال بی‌پاسخ حذف شد.' );
    }

    public static function action_unans_clear(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_chat_unans_clear','grb_chat_nonce');
        if ( class_exists('GRB_GroupChat') ) GRB_GroupChat::clear_unanswered( '' );
        self::chat_back( 'همه‌ی سؤالات بی‌پاسخ پاک شد.' );
    }

    public static function action_plans_save(): void {
        if ( ! current_user_can('manage_options') ) wp_die('access denied');
        check_admin_referer('grb_ai_plans_save','grb_ai_plans_nonce');

        $titles = (array) ($_POST['title'] ?? []);
        $prices = (array) ($_POST['price'] ?? []);
        $days   = (array) ($_POST['days']  ?? []);
        $descs  = (array) ($_POST['desc']  ?? []);
        $ids    = (array) ($_POST['id']    ?? []);
        $ens    = (array) ($_POST['en']    ?? []);

        $n = count( $titles );
        $plans = [];
        for ( $i = 0; $i < $n; $i++ ) {
            $title = sanitize_text_field( wp_unslash( $titles[$i] ?? '' ) );
            $price = max( 0, (int) ( $prices[$i] ?? 0 ) );
            $d     = max( 1, (int) ( $days[$i] ?? 30 ) );
            $desc  = sanitize_textarea_field( wp_unslash( $descs[$i] ?? '' ) );
            $id    = sanitize_text_field( $ids[$i] ?? '' );
            $en    = ( (string) ( $ens[$i] ?? '0' ) ) === '1';

            // ردیف کاملاً خالی را نادیده بگیر
            if ( $title === '' && $desc === '' && $price === 0 ) continue;
            if ( $id === '' ) $id = substr( md5( uniqid('plan', true) ), 0, 10 );

            $plans[] = [
                'id'      => $id,
                'title'   => $title !== '' ? $title : 'اشتراک',
                'desc'    => $desc,
                'price'   => $price,
                'days'    => $d,
                'enabled' => $en ? 1 : 0,
            ];
        }
        self::save_plans( $plans );

        wp_safe_redirect( add_query_arg(['msg'=>'پلن‌ها ذخیره شد.'], admin_url('admin.php?page=grb-ai')) );
        exit;
    }
}
