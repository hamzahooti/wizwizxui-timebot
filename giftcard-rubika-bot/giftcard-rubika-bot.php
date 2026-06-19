<?php
/**
 * Plugin Name:  Giftcard Rubika Bot
 * Description:  ربات روبیکا برای فروشگاه گیفت‌کارت — کاربر داخل روبیکا خرید می‌زنه و کد به‌صورت خودکار براش ارسال میشه
 * Version:      3.07.2
 * Author:       acdcfan.com
 * Text Domain:  giftcard-rubika-bot
 * Requires PHP: 7.4
 *
 * این افزونه به افزونه «فروشگاه گیفت‌کارت» (giftcard-shop) وابسته است.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'GRB_VERSION',  '3.07.2' );
define( 'GRB_PATH',     plugin_dir_path( __FILE__ ) );
define( 'GRB_URL',      plugin_dir_url( __FILE__ ) );
define( 'GRB_REST_NS',  'giftcard-rubika/v1' );

foreach ( [
    'class-grb-database',
    'class-grb-support',
    'class-grb-api',
    'class-grb-wallet',
    'class-grb-rubino',
    'class-grb-rubino-quota',
    'class-grb-rubino-payment',
    'class-grb-instagram',
    'class-grb-services',
    'class-grb-pricing',
    'class-grb-unsuspend',
    'class-grb-vnumber',
    'class-grb-channellock',
    'class-grb-referral',
    'class-grb-referral-plus',
    'class-grb-stats',
    'class-grb-broadcast',
    'class-grb-groupcast',
    'class-grb-groupjoin',
    'class-grb-groupharvest',
    'class-grb-groupwelcome',
    'class-grb-group-settings',
    'class-grb-group-texts',
    'class-grb-group-logs',
    'class-grb-group-moderation',
    'class-grb-group-antispam',
    'class-grb-group-members',
    'class-grb-group-engage',
    'class-grb-group-insights',
    'class-grb-group-events',
    'class-grb-group-modes',
    'class-grb-group-tools',
    'class-grb-group-ai',
    'class-grb-group-brain',
    'class-grb-group-chat',
    'class-grb-group-rubino',
    'class-grb-group-gif',
    'class-grb-groupmanage',
    'class-grb-group-panel',
    'class-grb-channel-panel',
    'class-grb-anonchat',
    'class-grb-games',
    'class-grb-mafia',
    'class-grb-spy',
    'class-grb-wordbattle',
    'class-grb-emoji',
    'class-grb-quiz',
    'class-grb-twenty',
    'class-grb-magic',
    'class-grb-truthdare',
    'class-grb-ai',
    'class-grb-bot',
    'class-grb-webhook',
    'class-grb-hooks',
    'class-grb-admin',
    'class-grb-admin-groups',
    'class-grb-admin-ui',
] as $file ) {
    require_once GRB_PATH . "includes/{$file}.php";
}

register_activation_hook( __FILE__, [ 'GRB_Database', 'install' ] );

// 🆕 ثبتِ وب‌هوک باید همیشه و مستقل از افزونه‌ی گیفت‌کارت (GCS) انجام شود.
// در غیر این صورت اگر GCS لحظه‌ای لود نشده باشد، callbackِ اصلیِ plugins_loaded
// زودهنگام return می‌کند و مسیرِ REST وب‌هوک هرگز register نمی‌شود؛ نتیجه‌اش این است که
// POSTهای روبیکا ۴۰۴ می‌گیرند، به ربات نمی‌رسند و ربات روی polling (با تأخیر) می‌افتد.
// این بلاک مسیرِ وب‌هوک/health را زودتر و بدونِ هیچ وابستگی ثبت می‌کند.
add_action( 'plugins_loaded', function() {
    if ( class_exists( 'GRB_Webhook' ) ) {
        GRB_Webhook::init();
    }
}, 1 );

add_action( 'plugins_loaded', function() {
    // اطمینان از وجود افزونه گیفت‌کارت
    if ( ! class_exists( 'GCS_Order' ) || ! class_exists( 'GCS_Product' ) ) {
        add_action( 'admin_notices', function() {
            echo '<div class="notice notice-error"><p><b>ربات روبیکا گیفت‌کارت:</b> ابتدا افزونه «فروشگاه گیفت‌کارت» را نصب و فعال کنید.</p></div>';
        });
        return;
    }

    // ارتقاء جداول هنگام نصب نسخه جدید
    if ( get_option('grb_db_version') !== GRB_VERSION ) {
        GRB_Database::install();
        update_option( 'grb_db_version', GRB_VERSION );
    }

    GRB_Admin::init();
    if ( class_exists( 'GRB_Admin_UI' ) ) {
        GRB_Admin_UI::init();
    }
    GRB_Webhook::init();
    GRB_RubinoPayment::init();
    GRB_Hooks::init();

    // نرمال‌سازی بازگشت درگاه‌های زیبال/آقای پرداخت به فرمت زرین‌پالی
    if ( class_exists( 'GCS_Payment' ) ) {
        add_action( 'init', [ 'GCS_Payment', 'normalize_callback' ], 0 );
    }

    // مدیریت گروه (Bot API) — ساخت جداول در صورت نیاز
    if ( class_exists( 'GRB_GroupManage' ) ) {
        GRB_GroupManage::init();
    }
    // ماژول‌های حرفه‌ای مدیریت گروه
    if ( class_exists( 'GRB_GroupSettings' ) ) {
        GRB_GroupSettings::init();
    }
    // 🆕 ماژول‌های جدیدِ مدیریت گروه (تحلیل/رویداد) — ثبتِ cron
    if ( class_exists( 'GRB_GroupInsights' ) ) {
        GRB_GroupInsights::init();
    }
    if ( class_exists( 'GRB_GroupEvents' ) ) {
        GRB_GroupEvents::init();
    }
    if ( class_exists( 'GRB_AdminGroups' ) ) {
        GRB_AdminGroups::init();
    }
    // چت ناشناس کاربران — ساخت جداول در صورت نیاز
    if ( class_exists( 'GRB_AnonChat' ) ) {
        GRB_AnonChat::init();
    }
    // بازی‌ها (اسم فامیل) — ساخت جداول در صورت نیاز
    if ( class_exists( 'GRB_Games' ) ) {
        GRB_Games::init();
    }
    // بازی مافیا — ساخت جداول در صورت نیاز
    if ( class_exists( 'GRB_Mafia' ) ) {
        GRB_Mafia::init();
    }
    // بازی جاسوس — ساخت جداول در صورت نیاز
    if ( class_exists( 'GRB_Spy' ) ) {
        GRB_Spy::init();
    }
    // بازی نبرد کلمات — ساخت جداول در صورت نیاز
    if ( class_exists( 'GRB_WordBattle' ) ) {
        GRB_WordBattle::init();
    }
    // بازی حدس ایموجی — ساخت جداول در صورت نیاز
    if ( class_exists( 'GRB_Emoji' ) ) {
        GRB_Emoji::init();
    }
    // بازی کویز — ساخت جداول در صورت نیاز
    if ( class_exists( 'GRB_Quiz' ) ) {
        GRB_Quiz::init();
    }
    // بازی ۲۰ سوالی — ساخت جداول در صورت نیاز
    if ( class_exists( 'GRB_Twenty' ) ) {
        GRB_Twenty::init();
    }
    // بازی شعبده‌ی ذهن‌خوانی — بدونِ جدول
    if ( class_exists( 'GRB_Magic' ) ) {
        GRB_Magic::init();
    }
    // بازی گروهیِ حقیقت یا جرات — بدونِ جدول
    if ( class_exists( 'GRB_TruthDare' ) ) {
        GRB_TruthDare::init();
    }
    if ( class_exists('GRB_Services') ) {
        GRB_Services::init();
    }
    if ( class_exists('GRB_Referral_Plus') ) {
        GRB_Referral_Plus::init();
    }
    if ( class_exists('GRB_AI') ) {
        GRB_AI::init();
    }

    // ─── ثبت hookهای کارت‌به‌کارت برای ربات روبیکا ─────────────────────
    // وقتی ادمین در پنل گیفت‌کارت یک رسید را تأیید/رد می‌کند،
    // ربات روبیکا باید نتیجه را به کاربر اطلاع دهد
    if ( method_exists('GRB_Bot', 'on_manual_payment_approved') ) {
        add_action( 'gcs_manual_payment_approved', [ 'GRB_Bot', 'on_manual_payment_approved' ], 10, 3 );
    }
    if ( method_exists('GRB_Bot', 'on_manual_payment_rejected') ) {
        add_action( 'gcs_manual_payment_rejected', [ 'GRB_Bot', 'on_manual_payment_rejected' ], 10, 2 );
    }
}, 11 ); // بعد از پلاگین گیفت‌کارت (که 10 هست) اجرا بشه

// ─── تیک کمپین پیام انبوه — اجرا با cron ──────────────────────────────
add_action( 'grb_broadcast_tick', [ 'GRB_Broadcast', 'run_tick' ] );

// ─── تیک انتشار در گروه‌ها — اجرا با cron ──────────────────────────────
add_action( 'grb_groupcast_tick', [ 'GRB_GroupCast', 'run_tick' ] );

// ─── تیک افزودن حساب/ربات به گروه‌ها — اجرا با cron ────────────────────
add_action( 'grb_groupjoin_tick', [ 'GRB_GroupJoin', 'run_tick' ] );

// ─── تیک پیوستن سلف به گروه‌ها از روی لینک‌های کانال — اجرا با cron ─────
add_action( 'grb_groupharvest_tick', [ 'GRB_GroupHarvest', 'run_tick' ] );
add_action( 'grb_groupharvest_resume', [ 'GRB_GroupHarvest', 'resume' ] );

// ─── ارسال پیام خوش‌آمد با تأخیر پس از عضویت — اجرا با cron ─────────────
add_action( 'grb_groupwelcome_send', [ 'GRB_GroupWelcome', 'send' ], 10, 2 );

// ─── چت ناشناس: پیشنهاد هوش مصنوعی پس از ۵ دقیقه انتظار در صف — cron ────
add_action( 'grb_anon_ai_offer', [ 'GRB_AnonChat', 'ai_offer_tick' ], 10, 1 );

// ─── پیام زمان‌بندی‌شده‌ی گروه («زمانبندی <دقیقه> <متن>») ────────────────
add_action( 'grb_gm_scheduled_send', [ 'GRB_GroupTools', 'send_scheduled' ], 10, 2 );

// ─── تیک روزانه‌ی مدیریت گروه: تبریک تولد + پاکسازی گزارش‌های قدیمی ──────
add_action( 'grb_gm_daily_tick', function() {
    if ( class_exists('GRB_GroupMembers') ) GRB_GroupMembers::birthday_tick();
    if ( class_exists('GRB_GroupLogs') )    GRB_GroupLogs::cleanup();
} );
add_action( 'init', function() {
    if ( ! wp_next_scheduled( 'grb_gm_daily_tick' ) ) {
        wp_schedule_event( time() + 1800, 'daily', 'grb_gm_daily_tick' );
    }
} );

// به‌روزرسانی خودکارِ روزانه‌ی کش اعضای کانال (برای عضویت اجباری در کانال‌های بزرگ)
add_action( 'init', function() {
    if ( ! wp_next_scheduled('grb_rubino_refresh_members_cron') ) {
        wp_schedule_event( time() + 3600, 'twicedaily', 'grb_rubino_refresh_members_cron' );
    }
});
add_action( 'grb_rubino_refresh_members_cron', function() {
    if ( class_exists('GRB_Rubino') && GRB_Rubino::is_enabled() && GRB_Rubino::is_logged_in() ) {
        GRB_Rubino::refresh_all_caches();
    }
});

// حذف خودکار پیوست‌های پشتیبانی پس از ۷۲ ساعت (تمیز نگه‌داشتن دیتابیس)
add_action( 'init', function() {
    if ( ! wp_next_scheduled('grb_support_purge_cron') ) {
        wp_schedule_event( time() + 600, 'hourly', 'grb_support_purge_cron' );
    }
});
add_action( 'grb_support_purge_cron', function() {
    if ( class_exists('GRB_Database') ) {
        GRB_Database::purge_old_support_attachments( 72 );
    }
});

// ─── hookهای کارت‌به‌کارت — اعلان به کاربر روبیکا هنگام تأیید/رد ───
add_action( 'gcs_manual_payment_approved', [ 'GRB_Bot', 'on_manual_payment_approved' ], 10, 3 );
add_action( 'gcs_manual_payment_rejected', [ 'GRB_Bot', 'on_manual_payment_rejected' ], 10, 2 );

// آزاد کردن جدول grb_orders هم وقتی پلاگین گیفت‌کارت trialها رو آزاد می‌کنه
add_action( 'gcs_trial_released', function( $id ) {
    global $wpdb;
    // مقدار buyer_phone اون trial رو پیدا کن (که chat_id روبیکا هست)
    $chat_id = $wpdb->get_var( $wpdb->prepare(
        "SELECT buyer_phone FROM {$wpdb->prefix}gcs_trial_orders WHERE id=%d",
        (int)$id
    ));
    if ( $chat_id ) {
        $wpdb->update(
            $wpdb->prefix . 'grb_orders',
            ['delivered' => 0],
            ['chat_id' => $chat_id, 'order_type' => 'trial', 'delivered' => 1],
            ['%d'],
            ['%s', '%s', '%d']
        );
    }
}, 10, 1 );

add_action( 'gcs_trial_released_all', function() {
    global $wpdb;
    // همه trialهای delivered در grb_orders رو reset کن
    $wpdb->query(
        "UPDATE {$wpdb->prefix}grb_orders
         SET delivered=0
         WHERE order_type='trial' AND delivered=1"
    );
});

// ─── interval cron یک‌دقیقه‌ای — باید زود ثبت بشه نه فقط در admin ──────────
add_filter( 'cron_schedules', function( $s ) {
    $s['grb_every_minute'] = [ 'interval' => 60, 'display' => 'هر دقیقه (ربات روبیکا)' ];
    return $s;
});

// ─── Callback پرداخت آنلاین شماره مجازی ───────────────────────────────
add_action( 'template_redirect', function() {
    if ( empty($_GET['grb_vnumber_cb']) ) return;

    $request_id = (int) ( $_GET['rid'] ?? 0 );
    $chat_id    = sanitize_text_field( rawurldecode( $_GET['cid'] ?? '' ) );
    $status     = sanitize_text_field( $_GET['Status'] ?? '' );
    $authority  = sanitize_text_field( $_GET['Authority'] ?? '' );

    if ( ! $request_id || ! $chat_id || ! $authority ) {
        wp_die('پارامترهای ناقص', 'خطا', ['response' => 400]);
    }

    $req = GRB_Vnumber::get( $request_id );
    if ( ! $req ) {
        wp_die('درخواست یافت نشد', 'خطا', ['response' => 404]);
    }

    if ( $req->payment_status === 'paid' ) {
        echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="utf-8"><title>قبلاً پرداخت شده</title></head><body><div style="font-family:Tahoma;text-align:center;padding:60px"><h2>ℹ️ این درخواست قبلاً پرداخت شده</h2></div></body></html>';
        exit;
    }

    if ( strtoupper($status) !== 'OK' ) {
        GRB_Vnumber::update( $request_id, ['status' => 'cancelled'] );
        GRB_API::send_message( $chat_id, "❌ پرداخت لغو شد. درخواست #{$request_id} لغو گردید." );
        echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="utf-8"><title>پرداخت لغو شد</title></head><body><div style="font-family:Tahoma;text-align:center;padding:60px"><h2>❌ پرداخت لغو شد</h2><p>به ربات بازگردید.</p></div></body></html>';
        exit;
    }

    $verify = GCS_Payment::verify( (int)$req->amount, $authority );
    if ( ! empty($verify['error']) ) {
        GRB_Vnumber::update( $request_id, ['status' => 'cancelled'] );
        GRB_API::send_message( $chat_id, "❌ تأیید پرداخت ناموفق بود: {$verify['error']}" );
        wp_die('خطا در تأیید پرداخت', 'خطا', ['response' => 200]);
    }

    $ref_id = (string)( $verify['ref_id'] ?? '' );
    GRB_Vnumber::set_paid( $request_id, 'online', [
        'authority' => $authority,
        'ref_id'    => $ref_id,
    ]);

    GRB_Bot::send_vnumber_success( $chat_id, $request_id, (int)$req->amount, 'online' );
    GRB_Bot::notify_admin_new_vnumber( $request_id );

    $amount_fmt = number_format( (int)$req->amount );
    echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="utf-8"><title>پرداخت موفق</title>';
    echo '<style>body{font-family:Tahoma;background:#f0fdf4;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}.box{background:#fff;padding:40px;border-radius:16px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.1);max-width:400px}.ic{font-size:64px}h1{color:#15803d}p{color:#475569;line-height:1.8}.amt{font-size:22px;color:#16a34a;font-weight:800;margin:14px 0}</style>';
    echo '</head><body><div class="box">';
    echo '<div class="ic">✅</div>';
    echo '<h1>پرداخت موفق</h1>';
    echo "<p>درخواست شماره مجازی <strong>#{$request_id}</strong> ثبت شد</p>";
    echo "<div class=\"amt\">{$amount_fmt} تومان</div>";
    echo "<p style=\"font-size:13px;color:#94a3b8\">کد پیگیری: {$ref_id}</p>";
    echo "<p>به ربات روبیکا بازگردید.</p>";
    echo '</div></body></html>';
    exit;
});

// ─── Callback پرداخت آنلاین رفع تعلیق روبیکا ──────────────────────────
add_action( 'template_redirect', function() {
    if ( empty($_GET['grb_unsuspend_cb']) ) return;

    $request_id = (int) ( $_GET['rid'] ?? 0 );
    $chat_id    = sanitize_text_field( rawurldecode( $_GET['cid'] ?? '' ) );
    $status     = sanitize_text_field( $_GET['Status'] ?? '' );
    $authority  = sanitize_text_field( $_GET['Authority'] ?? '' );

    if ( ! $request_id || ! $chat_id || ! $authority ) {
        wp_die('پارامترهای ناقص', 'خطا', ['response' => 400]);
    }

    $req = GRB_Unsuspend::get( $request_id );
    if ( ! $req ) {
        wp_die('درخواست یافت نشد', 'خطا', ['response' => 404]);
    }

    // اگه قبلاً پرداخت شده
    if ( $req->payment_status === 'paid' ) {
        echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="utf-8"><title>قبلاً پرداخت شده</title></head><body><div style="font-family:Tahoma;text-align:center;padding:60px"><h2>ℹ️ این درخواست قبلاً پرداخت شده</h2></div></body></html>';
        exit;
    }

    if ( strtoupper($status) !== 'OK' ) {
        GRB_Unsuspend::update( $request_id, ['status' => 'cancelled'] );
        GRB_API::send_message( $chat_id, "❌ پرداخت لغو شد. درخواست #{$request_id} لغو گردید." );
        echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="utf-8"><title>پرداخت لغو شد</title></head><body><div style="font-family:Tahoma;text-align:center;padding:60px"><h2>❌ پرداخت لغو شد</h2><p>به ربات بازگردید.</p></div></body></html>';
        exit;
    }

    $verify = GCS_Payment::verify( (int)$req->amount, $authority );
    if ( ! empty($verify['error']) ) {
        GRB_Unsuspend::update( $request_id, ['status' => 'cancelled'] );
        GRB_API::send_message( $chat_id, "❌ تأیید پرداخت ناموفق بود: {$verify['error']}" );
        wp_die('خطا در تأیید پرداخت', 'خطا', ['response' => 200]);
    }

    $ref_id = (string)( $verify['ref_id'] ?? '' );
    GRB_Unsuspend::set_paid( $request_id, 'online', [
        'authority' => $authority,
        'ref_id'    => $ref_id,
    ]);

    GRB_Bot::send_unsuspend_success( $chat_id, $request_id, (int)$req->amount, 'online' );
    GRB_Bot::notify_admin_new_unsuspend( $request_id );

    $amount_fmt = number_format( (int)$req->amount );
    echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="utf-8"><title>پرداخت موفق</title>';
    echo '<style>body{font-family:Tahoma;background:#f0fdf4;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}.box{background:#fff;padding:40px;border-radius:16px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.1);max-width:400px}.ic{font-size:64px}h1{color:#15803d}p{color:#475569;line-height:1.8}.amt{font-size:22px;color:#16a34a;font-weight:800;margin:14px 0}</style>';
    echo '</head><body><div class="box">';
    echo '<div class="ic">✅</div>';
    echo '<h1>پرداخت موفق</h1>';
    echo "<p>درخواست رفع تعلیق <strong>#{$request_id}</strong> ثبت شد</p>";
    echo "<div class=\"amt\">{$amount_fmt} تومان</div>";
    echo "<p style=\"font-size:13px;color:#94a3b8\">کد پیگیری: {$ref_id}</p>";
    echo "<p>به ربات روبیکا بازگردید برای پیگیری.</p>";
    echo '</div></body></html>';
    exit;
});

// ─── Callback خرید عمده آنلاین (بعد از بازگشت از زرین‌پال) ───────────────
add_action( 'template_redirect', function() {
    if ( empty($_GET['grb_bulk_cb']) ) return;

    $authority = sanitize_text_field( $_GET['Authority'] ?? '' );
    $status    = sanitize_text_field( $_GET['Status'] ?? '' );
    $chat_id   = sanitize_text_field( rawurldecode( $_GET['cid'] ?? '' ) );
    $product_id = (int) ( $_GET['pid'] ?? 0 );
    $quantity  = (int) ( $_GET['qty'] ?? 0 );

    if ( ! $authority || ! $chat_id || ! $product_id || $quantity < 1 ) {
        wp_die('پارامترهای ناقص', 'خطا', ['response' => 400]);
    }

    if ( strtoupper($status) !== 'OK' ) {
        GRB_API::send_message( $chat_id, "❌ پرداخت لغو شد." );
        echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="utf-8"><title>پرداخت لغو شد</title></head><body><div style="font-family:Tahoma;text-align:center;padding:60px"><h2>❌ پرداخت لغو شد</h2><p>به ربات بازگردید.</p></div></body></html>';
        exit;
    }

    if ( ! class_exists('GCS_Payment') || ! class_exists('GCS_Product') ) {
        wp_die('سیستم در دسترس نیست', 'خطا', ['response' => 500]);
    }

    $product = GCS_Product::get( $product_id );
    if ( ! $product ) {
        wp_die('محصول یافت نشد', 'خطا', ['response' => 404]);
    }

    $calc = GRB_Pricing::calculate( $chat_id, (int)$product->price, $quantity );
    $final_price = $calc['final_price'];

    $verify = GCS_Payment::verify( $final_price, $authority );
    if ( ! empty($verify['error']) ) {
        GRB_API::send_message( $chat_id, "❌ پرداخت ناموفق: {$verify['error']}" );
        echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="utf-8"><title>پرداخت ناموفق</title></head><body><div style="font-family:Tahoma;text-align:center;padding:60px"><h2>❌ پرداخت ناموفق</h2></div></body></html>';
        exit;
    }

    $ref_id = (string)($verify['ref_id'] ?? '');

    // چک موجودی نهایی
    $stock = GCS_Product::get_stock( $product_id );
    $effective_qty = min( $quantity, $stock );

    if ( $effective_qty < $quantity ) {
        GRB_API::send_message( $chat_id,
            "⚠️ متأسفانه قبل از پردازش، موجودی کاهش یافت.\n"
          . "از {$quantity} عدد درخواست شده، فقط {$effective_qty} عدد در دسترس بود.\n"
          . "تفاوت مبلغ به‌زودی به کیف پول شما برگشت داده می‌شود."
        );
        // برگشت تفاوت به کیف پول
        $unit_final = (int) round( $final_price / $quantity );
        $refund = ( $quantity - $effective_qty ) * $unit_final;
        if ( $refund > 0 ) {
            GRB_Wallet::credit( $chat_id, $refund, 'refund', [
                'note'      => "بازگشت تفاوت خرید عمده — کاهش موجودی",
                'ref_id'    => $ref_id,
            ]);
        }
    }

    // ساخت سفارش‌ها و تحویل کدها
    $codes = [];
    $unit_final = (int) round( $final_price / $quantity );
    for ( $i = 1; $i <= $effective_qty; $i++ ) {
        $order_id = GCS_Order::create([
            'user_id'     => 0,
            'product_id'  => $product_id,
            'buyer_name'  => $chat_id,
            'buyer_email' => '',
            'buyer_phone' => $chat_id,
            'amount'      => $unit_final,
            'source' => 'rubika',
        ]);
        if ( ! $order_id ) continue;

        if ( class_exists('GRB_Database') && method_exists('GRB_Database', 'link_order') ) {
            GRB_Database::link_order( $order_id, $chat_id, 'paid' );
        }

        $order = GCS_Order::get( $order_id );
        $order->ref_id = "{$ref_id}:{$i}";
        $result = GCS_Delivery::deliver( $order );

        if ( ! empty($result['success']) && ! empty($result['code']) ) {
            $codes[] = $result['code'];
            if ( method_exists('GRB_Database', 'mark_order_delivered') ) {
                GRB_Database::mark_order_delivered( $order_id, 'paid' );
            }
        }
    }

    // تحویل
    $calc['quantity'] = $effective_qty; // به‌روز
    GRB_Bot::send_bulk_delivery_message( $chat_id, $product, $codes, $calc, 'online' );

    // صفحه موفقیت
    $delivered = count($codes);
    echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="utf-8"><title>پرداخت موفق</title>';
    echo '<style>body{font-family:Tahoma;background:#f0fdf4;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}.box{background:#fff;padding:40px;border-radius:16px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.1);max-width:420px}.ic{font-size:64px}h1{color:#15803d}p{color:#475569;line-height:1.8}.amt{font-size:22px;color:#16a34a;font-weight:800;margin:14px 0}</style>';
    echo '</head><body><div class="box">';
    echo '<div class="ic">🎉</div>';
    echo '<h1>پرداخت موفق</h1>';
    echo "<p><strong>{$delivered} عدد کانفیگ</strong> به ربات روبیکا ارسال شد</p>";
    echo "<div class=\"amt\">" . number_format($final_price) . " تومان</div>";
    echo "<p style=\"font-size:13px;color:#94a3b8\">کد پیگیری: {$ref_id}</p>";
    echo "<p>به ربات روبیکا بازگردید.</p>";
    echo '</div></body></html>';
    exit;
});

// ─── Callback شارژ کیف پول (بعد از بازگشت از زرین‌پال) ─────────────────
add_action( 'template_redirect', function() {
    if ( empty($_GET['grb_wallet_cb']) ) return;

    $authority = sanitize_text_field( $_GET['Authority'] ?? '' );
    $status    = sanitize_text_field( $_GET['Status'] ?? '' );
    $chat_id   = sanitize_text_field( rawurldecode( $_GET['cid'] ?? '' ) );

    if ( ! $authority || ! $chat_id ) {
        wp_die('پارامترهای ناقص', 'خطا', ['response' => 400]);
    }

    $tx = GRB_Wallet::get_pending_by_authority( $authority );
    if ( ! $tx ) {
        wp_die('تراکنش یافت نشد یا قبلاً پردازش شده', 'خطا', ['response' => 404]);
    }

    // اگه کاربر لغو کرد
    if ( strtoupper($status) !== 'OK' ) {
        GRB_Wallet::fail_deposit( (int) $tx->id );
        GRB_API::send_message( $chat_id,
            "❌ *پرداخت لغو شد*\n\n"
          . "مبلغ: " . number_format((int)$tx->amount) . " تومان\n\n"
          . "اگر مشکلی پیش آمده، می‌توانید دوباره تلاش کنید."
        );
        wp_redirect( home_url('/') );
        exit;
    }

    // تأیید با زرین‌پال
    if ( ! class_exists('GCS_Payment') ) {
        wp_die('درگاه پرداخت در دسترس نیست', 'خطا', ['response' => 500]);
    }

    $verify = GCS_Payment::verify( (int)$tx->amount, $authority );

    if ( ! empty($verify['error']) ) {
        GRB_Wallet::fail_deposit( (int) $tx->id );
        GRB_API::send_message( $chat_id,
            "❌ *پرداخت ناموفق*\n\n"
          . "خطا: {$verify['error']}\n\n"
          . "اگر مبلغی کسر شده، طی ۷۲ ساعت بازگردانده می‌شود."
        );
        wp_redirect( home_url('/') );
        exit;
    }

    // موفق — موجودی رو افزایش بده
    $ref_id = (string) ($verify['ref_id'] ?? '');
    GRB_Wallet::complete_deposit( (int) $tx->id, $ref_id );

    $new_balance = GRB_Wallet::get_balance( $chat_id );

    GRB_API::send_message( $chat_id,
        "✅ *شارژ موفقیت‌آمیز بود!*\n\n"
      . "💰 مبلغ شارژ: " . number_format((int)$tx->amount) . " تومان\n"
      . "🧾 کد پیگیری: {$ref_id}\n\n"
      . "💎 موجودی فعلی شما: *" . number_format($new_balance) . " تومان*\n\n"
      . "ممنون از خریدتان 🙏"
    );

    // نمایش صفحه موفقیت ساده
    $amount_fmt = number_format((int)$tx->amount);
    $balance_fmt = number_format($new_balance);
    echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="utf-8"><title>پرداخت موفق</title>';
    echo '<style>body{font-family:Tahoma;background:#f0fdf4;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}.box{background:#fff;padding:40px;border-radius:16px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.1);max-width:400px}.ic{font-size:64px}h1{color:#15803d}.amt{font-size:24px;color:#16a34a;font-weight:800;margin:20px 0}p{color:#475569;line-height:1.8}</style>';
    echo '</head><body><div class="box">';
    echo '<div class="ic">✅</div>';
    echo '<h1>پرداخت موفق</h1>';
    echo "<div class=\"amt\">{$amount_fmt} تومان</div>";
    echo "<p>کیف پول شما شارژ شد</p>";
    echo "<p><strong>موجودی فعلی: {$balance_fmt} تومان</strong></p>";
    echo "<p style=\"margin-top:30px;font-size:13px;color:#94a3b8\">کد پیگیری: {$ref_id}</p>";
    echo "<p style=\"font-size:13px\">می‌توانید به ربات روبیکا بازگردید.</p>";
    echo '</div></body></html>';
    exit;
});

// ─── REST endpoint برای trigger خارجی cron (در صورتی که wp-cron کار نکنه) ──
add_action( 'rest_api_init', function() {
    register_rest_route( GRB_REST_NS, '/cron/(?P<secret>[a-zA-Z0-9]+)', [
        'methods'             => [ 'GET', 'POST' ],
        'callback'            => function( $req ) {
            $secret   = (string) $req['secret'];
            $expected = (string) get_option('grb_webhook_secret', '');
            if ( ! $expected || ! hash_equals( $expected, $secret ) ) {
                return new WP_REST_Response(['ok'=>false, 'error'=>'unauthorized'], 403);
            }
            if ( ! class_exists('GRB_Admin') ) {
                return new WP_REST_Response(['ok'=>false, 'error'=>'plugin not loaded'], 500);
            }
            @set_time_limit( 30 );
            $count = GRB_Admin::do_polling( 25 );
            return new WP_REST_Response(['ok'=>true, 'processed'=>$count, 'time'=>current_time('mysql')], 200);
        },
        'permission_callback' => '__return_true',
    ]);

    // ─── endpoint Loopback ───
    // این endpoint توسط خود سایت صدا زده می‌شه و یه حلقه‌ی polling دائمی می‌سازه
    // هر بار اجرا شدنش، در پایان دوباره خودش رو trigger می‌کنه
    register_rest_route( GRB_REST_NS, '/loop/(?P<secret>[a-zA-Z0-9]+)', [
        'methods'             => [ 'GET', 'POST' ],
        'callback'            => function( $req ) {
            $secret   = (string) $req['secret'];
            $expected = (string) get_option('grb_webhook_secret', '');
            if ( ! $expected || ! hash_equals( $expected, $secret ) ) {
                return new WP_REST_Response(['ok'=>false, 'error'=>'unauthorized'], 403);
            }
            if ( ! class_exists('GRB_Admin') ) {
                return new WP_REST_Response(['ok'=>false, 'error'=>'plugin not loaded'], 500);
            }

            // فوراً جواب بده و در background ادامه بده تا client رو معطل نکنیم
            // این روش (fastcgi_finish_request) کلاس کار رو می‌کنه:
            // client پاسخ HTTP رو می‌گیره ولی PHP در پس‌زمینه ادامه می‌ده
            fastcgi_finish_request_if_possible();

            GRB_Admin::run_loopback();
            return new WP_REST_Response(['ok'=>true], 200);
        },
        'permission_callback' => '__return_true',
    ]);

    // ─── endpoint فقط‌خواندنیِ کانفیگِ خط سریع (برای دیمنِ پایتون) ──
    // قفل‌های هر گروه + مالک + لیستِ مدیران را می‌دهد تا دیمنِ بیرونی بتواند
    // لینک/یوزرنیم/فوروارد را آنی حذف کند و با تنظیماتِ پنل سینک بماند.
    register_rest_route( GRB_REST_NS, '/fastlane-config/(?P<secret>[a-zA-Z0-9]+)', [
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => function( $req ) {
            $secret   = (string) $req['secret'];
            $expected = (string) get_option('grb_webhook_secret', '');
            if ( ! $expected || ! hash_equals( $expected, $secret ) ) {
                return new WP_REST_Response(['ok'=>false, 'error'=>'unauthorized'], 403);
            }
            global $wpdb; $p = $wpdb->prefix;
            $groups = [];
            $rows = $wpdb->get_results(
                "SELECT chat_id, owner_guid, link_lock, username_lock, forward_lock FROM {$p}grb_groups"
            );
            foreach ( (array) $rows as $g ) {
                $cid  = (string) $g->chat_id;
                $anti = [ 'anti_link'=>false, 'anti_username'=>false, 'anti_forward'=>false ];
                $srows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT skey, svalue FROM {$p}grb_group_settings
                     WHERE group_chat_id=%s AND skey IN ('anti_link','anti_username','anti_forward')",
                    $cid
                ), ARRAY_A );
                foreach ( (array) $srows as $sr ) {
                    if ( (int) json_decode( (string) $sr['svalue'], true ) === 1 && isset( $anti[ $sr['skey'] ] ) ) {
                        $anti[ $sr['skey'] ] = true;
                    }
                }
                $adm = $wpdb->get_col( $wpdb->prepare(
                    "SELECT user_guid FROM {$p}grb_group_roles
                     WHERE group_chat_id=%s AND role IN ('admin','owner')",
                    $cid
                ) );
                $groups[ $cid ] = [
                    'link'     => ( (int) $g->link_lock === 1 )     || $anti['anti_link'],
                    'username' => ( (int) $g->username_lock === 1 ) || $anti['anti_username'],
                    'forward'  => ( (int) $g->forward_lock === 1 )  || $anti['anti_forward'],
                    'owner'    => (string) $g->owner_guid,
                    'admins'   => array_values( array_unique( array_map( 'strval', (array) $adm ) ) ),
                ];
            }
            return new WP_REST_Response([
                'ok'     => true,
                'groups' => $groups,
                'time'   => current_time('mysql'),
            ], 200);
        },
    ]);

    // ─── endpoint عمومی ping ──
    register_rest_route( GRB_REST_NS, '/ping', [
        'methods'             => 'GET',
        'callback'            => function() {
            if ( ! get_option('grb_polling_enabled', 0) ) {
                return new WP_REST_Response(['ok'=>true, 'polling'=>false], 200);
            }
            $last = (int) get_option('grb_ping_last', 0);
            if ( time() - $last < 2 ) {
                return new WP_REST_Response(['ok'=>true, 'skipped'=>true], 200);
            }
            update_option('grb_ping_last', time());
            @set_time_limit( 30 );
            $count = GRB_Admin::do_polling( 15 );
            return new WP_REST_Response(['ok'=>true, 'processed'=>$count], 200);
        },
        'permission_callback' => '__return_true',
    ]);
});

// helper: fastcgi_finish_request اگه موجود باشه
if ( ! function_exists('fastcgi_finish_request_if_possible') ) {
    function fastcgi_finish_request_if_possible() {
        if ( function_exists('fastcgi_finish_request') ) {
            @fastcgi_finish_request();
        } elseif ( function_exists('litespeed_finish_request') ) {
            @litespeed_finish_request();
        }
    }
}

// ─── در footer سایت یه JS کوچک تزریق کن که هر ۵ ثانیه ping بزنه ──
// این کار polling رو زنده نگه می‌داره تا وقتی که کسی تو سایت هست
add_action( 'wp_footer', function() {
    if ( ! get_option('grb_polling_enabled', 0) ) return;
    if ( ! get_option('grb_frontend_ping', 1) ) return; // قابل خاموش‌شدن

    $ping_url = rest_url( GRB_REST_NS . '/ping' );
    ?>
    <script>
    (function() {
        var url = <?php echo wp_json_encode($ping_url); ?>;
        function ping() {
            try {
                fetch(url, { method:'GET', credentials:'omit', cache:'no-store' })
                    .catch(function(){});
            } catch(e) {}
        }
        // اولین ping بعد از ۱ ثانیه، بعد هر ۵ ثانیه
        setTimeout(ping, 1000);
        setInterval(ping, 5000);
    })();
    </script>
    <?php
}, 99 );

// همچنین در پیشخوان وردپرس
add_action( 'admin_footer', function() {
    if ( ! get_option('grb_polling_enabled', 0) ) return;
    if ( ! get_option('grb_frontend_ping', 1) ) return;

    $ping_url = rest_url( GRB_REST_NS . '/ping' );
    ?>
    <script>
    (function() {
        var url = <?php echo wp_json_encode($ping_url); ?>;
        function ping() {
            try {
                fetch(url, { method:'GET', credentials:'omit', cache:'no-store' })
                    .catch(function(){});
            } catch(e) {}
        }
        setTimeout(ping, 1000);
        setInterval(ping, 5000);
    })();
    </script>
    <?php
}, 99 );
