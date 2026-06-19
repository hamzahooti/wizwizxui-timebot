<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * مدیریت وب‌هوک روبیکا
 *
 * مسیر REST:  /wp-json/giftcard-rubika/v1/webhook/<SECRET>
 *
 * SECRET یک رشته تصادفی است که در تنظیمات ذخیره می‌شود و در URL وب‌هوک قرار می‌گیرد
 * تا فقط درخواست‌های واقعی روبیکا پذیرفته شوند.
 */
class GRB_Webhook {

    public static function init(): void {
        static $done = false;
        if ( $done ) return;          // جلوگیری از ثبتِ دوباره‌ی هوک
        $done = true;
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function register_routes(): void {
        register_rest_route( GRB_REST_NS, '/webhook/(?P<secret>[a-zA-Z0-9]+)', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'handle' ],
            'permission_callback' => '__return_true',
            'args'                => [
                'secret' => [ 'required' => true ],
            ],
        ]);

        // اندپوینت تست سلامت + تشخیصِ وب‌هوک (GET)
        // با باز کردنِ این URL در مرورگر می‌توان فهمید وب‌هوک زنده است یا ربات روی polling افتاده.
        register_rest_route( GRB_REST_NS, '/health', [
            'methods'             => 'GET',
            'callback'            => function() {
                $last_hit = (int) get_option( 'grb_webhook_last_hit', 0 );
                $secret   = (string) get_option( 'grb_webhook_secret', '' );
                return [
                    'ok'                  => true,
                    'version'             => GRB_VERSION,
                    'time'                => current_time( 'mysql' ),
                    // ── تشخیصِ وب‌هوک ──
                    'webhook_secret_set'  => $secret !== '',
                    'webhook_registered'  => (string) get_option( 'grb_webhook_method_used', '' ) !== '',
                    'webhook_method'      => (string) get_option( 'grb_webhook_method_used', '' ),
                    'webhook_last_status' => (string) get_option( 'grb_webhook_last_status', '' ),
                    'webhook_last_hit'    => $last_hit ? gmdate( 'c', $last_hit ) : null,
                    'webhook_seconds_ago' => $last_hit ? ( time() - $last_hit ) : null,
                    'webhook_alive'       => $last_hit ? ( ( time() - $last_hit ) < 600 ) : false,
                    'polling_enabled'     => (bool) get_option( 'grb_polling_enabled', 0 ),
                ];
            },
            'permission_callback' => '__return_true',
        ]);
    }

    public static function handle( WP_REST_Request $req ) {
        $secret = (string) $req['secret'];
        $expected = (string) get_option('grb_webhook_secret', '');

        // 🆕 ردیابیِ تشخیصی: ثبتِ زمانِ هر POSTِ دریافتی از روبیکا تا در پنل
        // معلوم شود واقعاً وب‌هوک زنده است یا ربات روی polling افتاده.
        update_option( 'grb_webhook_last_hit', time(), false );

        if ( ! $expected || ! hash_equals( $expected, $secret ) ) {
            update_option( 'grb_webhook_last_status', 'unauthorized', false );
            GRB_Database::log( null, 'in', 'webhook_unauthorized', $secret );
            return new WP_REST_Response(['ok'=>false], 403);
        }
        update_option( 'grb_webhook_last_status', 'ok', false );

        $body = $req->get_json_params();
        if ( ! is_array($body) ) {
            $body = json_decode( $req->get_body(), true ) ?: [];
        }

        // ─── پاسخِ فوریِ ۲۰۰ به روبیکا، سپس پردازش در پس‌زمینه ───
        // روبیکا آپدیت‌ها را پشتِ‌سرِ هم می‌فرستد و تا وقتی ۲۰۰ِ آپدیتِ قبلی
        // را نگیرد، آپدیتِ بعدی را نمی‌فرستد. اگر پردازش (حذفِ لینک، ارسالِ
        // پاسخ، تماسِ هوش مصنوعی و …) همان‌جا انجام شود، در گروهِ شلوغ
        // آپدیت‌ها صف می‌بندند و ربات با تأخیر واکنش نشان می‌دهد.
        // با بستنِ اتصال پیش از پردازش، روبیکا بی‌درنگ آپدیتِ بعدی را می‌فرستد
        // و تشخیص تقریباً بی‌تأخیر می‌شود (بدون نیاز به polling).
        if ( self::ack_and_close() ) {
            try {
                GRB_Bot::handle_update( $body );
            } catch ( Throwable $e ) {
                GRB_Database::log( null, 'in', 'webhook_exception', $e->getMessage() );
            }
            exit; // از خروجیِ دوباره‌ی REST جلوگیری کن
        }

        // فالبک (mod_php و …): اتصال را نمی‌توان زودهنگام بست → همان‌جا پردازش کن
        try {
            GRB_Bot::handle_update( $body );
        } catch ( Throwable $e ) {
            GRB_Database::log( null, 'in', 'webhook_exception', $e->getMessage() );
        }

        return new WP_REST_Response(['ok'=>true], 200);
    }

    /**
     * پاسخِ ۲۰۰ را بلافاصله برای روبیکا ارسال و اتصال را می‌بندد تا
     * پردازش در پس‌زمینه‌ی همان worker ادامه یابد.
     * خروجی true یعنی اتصال بسته شد و باید بعد از پردازش exit کنیم.
     */
    private static function ack_and_close(): bool {
        if ( headers_sent() ) return false;
        if ( ! function_exists( 'fastcgi_finish_request' ) && ! function_exists( 'litespeed_finish_request' ) ) {
            return false; // امکانِ بستنِ زودهنگام نیست
        }

        // پردازش پس‌زمینه نباید با قطعِ اتصالِ کلاینت متوقف شود
        ignore_user_abort( true );
        @set_time_limit( 30 );

        $payload = '{"ok":true}';
        status_header( 200 );
        nocache_headers();
        header( 'Content-Type: application/json; charset=utf-8' );
        header( 'Content-Length: ' . strlen( $payload ) );
        header( 'Connection: close' );
        echo $payload;

        // تمامِ بافرهای خروجی را خالی کن تا بدنه واقعاً به کلاینت برسد
        while ( ob_get_level() > 0 ) { @ob_end_flush(); }
        @flush();

        if ( function_exists( 'fastcgi_finish_request' ) ) {
            fastcgi_finish_request();   // PHP-FPM
        } elseif ( function_exists( 'litespeed_finish_request' ) ) {
            litespeed_finish_request(); // LiteSpeed
        }
        return true;
    }

    /**
     * URL کامل وب‌هوک برای ثبت در روبیکا
     */
    public static function get_webhook_url(): string {
        $secret = (string) get_option('grb_webhook_secret', '');
        if ( ! $secret ) return '';
        return rest_url( GRB_REST_NS . '/webhook/' . $secret );
    }
}
