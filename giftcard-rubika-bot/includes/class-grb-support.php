<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * سیستم پشتیبانی ربات روبیکا
 *
 * جریان: FAQ → دسته اصلی → زیردسته → تایپ پیام → تیکت ثبت
 */
class GRB_Support {

    // مارکر دسته‌بندی در ابتدای اولین پیام تیکت
    private const CAT_PREFIX = '[CAT:';
    private const SEP        = "━━━━━━━━━━━━━━━━━━";

    // ─── تعریف دسته‌بندی‌ها ────────────────────────────────────────────────

    private static function get_categories(): array {
        $cats = [
            'vpn'     => [
                'label' => '🔐 سفارشات VPN',
                'subs'  => ['دریافت سرویس','تمدید سرویس','تعویض کانفیگ یا سرور','خرابی کانفیگ','کندی سرعت یا مشکل اتصال','سایر موارد'],
            ],
            'smm'     => [
                'label' => '🌐 خدمات شبکه‌های اجتماعی',
                'subs'  => ['ثبت نشدن سفارش','تأخیر در انجام سفارش','افت یا ریزش خدمات','سوال درباره وضعیت سفارش','درخواست لغو سفارش','سایر موارد'],
            ],
            'finance' => [
                'label' => '💰 امور مالی',
                'subs'  => ['مشکل پرداخت','درخواست استرداد وجه','کد تخفیف و هدایا','سایر موارد'],
            ],
            'other'   => [
                'label' => '📋 سایر موارد',
                'subs'  => ['پرسش قبل از خرید','همکاری و نمایندگی','پیشنهادات و انتقادات','سایر موارد'],
            ],
        ];

        // اگر بخش VPN/کانفیگ غیرفعال باشد، دستهٔ «سفارشات VPN» در تیکت‌ها نمایش داده نمی‌شود.
        if ( ! get_option( 'grb_vpn_features_enabled', 1 ) ) {
            unset( $cats['vpn'] );
        }

        return $cats;
    }

    // ─── هلپرهای فرمت‌بندی ──────────────────────────────────────────────────

    /** استخراج دسته‌بندی از اولین پیام — هر دو فرمت (قدیم و جدید) */
    private static function extract_category( string $text ): string {
        // فرمت جدید: [CAT:🔐 سفارشات VPN › خرابی کانفیگ]
        if ( strpos($text, self::CAT_PREFIX) === 0 ) {
            $end = strpos($text, ']');
            if ( $end !== false )
                return substr($text, strlen(self::CAT_PREFIX), $end - strlen(self::CAT_PREFIX));
        }
        // فرمت قدیم: [🔐 سفارشات VPN] — [خرابی کانفیگ]
        if ( preg_match('/^\[(.+?)\] — \[(.+?)\]/u', $text, $m) )
            return $m[1] . ' › ' . $m[2];
        return '';
    }

    /** حذف پیشوند دسته‌بندی از متن پیام — هر دو فرمت */
    private static function strip_category( string $text ): string {
        // فرمت جدید
        if ( strpos($text, self::CAT_PREFIX) === 0 ) {
            $nl = strpos($text, "\n");
            return $nl !== false ? ltrim(substr($text, $nl)) : $text;
        }
        // فرمت قدیم: [cat] — [sub]\n\ntext
        if ( preg_match('/^\[.+?\] — \[.+?\]\n+(.*)/su', $text, $m) )
            return $m[1];
        return $text;
    }

    /** تاریخ کامل: 2026/06/07 - 02:46 */
    private static function fmt_date( string $dt ): string {
        $date = str_replace('-', '/', substr($dt, 0, 10));
        $time = substr($dt, 11, 5);
        return $date . ' - ' . $time;
    }

    /** زمان با روز: 02:46 - 07ام */
    private static function fmt_time( string $dt ): string {
        $hm  = substr($dt, 11, 5);
        $day = (int)substr($dt, 8, 2);
        return $hm . ' - ' . sprintf('%02d', $day) . 'ام';
    }

    /** ساخت نمایش کامل تیکت */
    private static function build_ticket_view( object $ticket, array $msgs ): string {
        $s = self::SEP;

        // استخراج دسته‌بندی از اولین پیام کاربر
        $cat_str = '';
        foreach ( $msgs as $m ) {
            if ( $m->sender === 'user' ) {
                $cat = self::extract_category($m->message);
                if ( $cat ) $cat_str = "📂 دسته‌بندی:\n{$cat}";
                break;
            }
        }

        // هدر تیکت
        $tuser = class_exists('GRB_Database') ? GRB_Database::get_user( $ticket->chat_id ) : null;
        $tname = ( $tuser && $tuser->first_name ) ? $tuser->first_name : ( ! empty($ticket->user_name) ? $ticket->user_name : 'کاربر' );
        $tun   = ( $tuser && ! empty($tuser->username) ) ? '@' . $tuser->username : 'بدون آیدی';
        $text  = "🎫 تیکت #{$ticket->id}\n{$s}\n";
        $text .= "👤 کاربر: {$tname}\n";
        $text .= "🆔 آیدی: {$tun}\n";
        $text .= "📅 " . self::fmt_date($ticket->created_at);
        if ( $cat_str ) $text .= "\n\n{$cat_str}";
        $text .= "\n\n{$s}";

        // پیام‌ها — جداکننده بین پیام‌هاست نه بعد از آخری
        $parts = [];
        foreach ( $msgs as $m ) {
            $time    = self::fmt_time($m->created_at);
            $content = $m->sender === 'user' ? self::strip_category($m->message) : $m->message;
            if ( ! empty($m->file_id) ) {
                $label   = '📷 عکس پیوست';
                $content = ( $content === '' || $content === '📷 (عکس)' ) ? $label : ( $label . "\n" . $content );
            }
            $who     = $m->sender === 'user' ? '👤 کاربر' : '🎧 پشتیبانی';
            $parts[] = "{$who} | {$time}\n{$content}";
        }

        $text .= "\n\n" . implode("\n\n{$s}\n\n", $parts);

        return $text;
    }

    // ─── ورود به بخش پشتیبانی: FAQ اول ─────────────────────────────────────

    public static function show_support_page( string $chat_id ): void {
        $open_ticket = GRB_Database::get_open_ticket( $chat_id );

        if ( $open_ticket ) {
            $msgs      = GRB_Database::get_ticket_messages( (int) $open_ticket->id );
            $msg_count = count( $msgs );
            $text  = "🎧 *پشتیبانی*\n\n";
            $text .= "✅ تیکت فعال شما: *#{$open_ticket->id}*\n";
            $text .= "📅 " . self::fmt_date($open_ticket->created_at) . "\n";
            $text .= "💬 تعداد پیام‌ها: {$msg_count}\n\n";
            $text .= "می‌توانید پیام جدید ارسال کنید یا تیکت را ببندید.";

            $rows = [
                [ GRB_API::inline_button('support:send',         '✉️ ارسال پیام جدید') ],
                [ GRB_API::inline_button('support:history',      '📋 مشاهده تاریخچه') ],
            ];
            $att = self::attachments_count( $msgs );
            if ( $att > 0 ) {
                $rows[] = [ GRB_API::inline_button("support:files:{$open_ticket->id}", "📎 پیوست‌ها ({$att})") ];
            }
            $rows[] = [ GRB_API::inline_button('support:close_confirm','❌ بستن تیکت') ];
            $rows[] = [ GRB_API::inline_button('back:menu',            '🏠 منوی اصلی') ];

            GRB_API::send_message( $chat_id, $text,
                GRB_API::inline_keypad( $rows ),
                null
            );
            return;
        }

        $faq = get_option('grb_faq_message', '');
        if ( ! $faq ) {
            $faq = "❓ *سوالات متداول*\n\n"
                 . "🔹 *چقدر طول می‌کشد سرویس فعال شود؟*\n"
                 . "معمولاً بلافاصله پس از پرداخت فعال می‌شود.\n\n"
                 . "🔹 *کانفیگ وصل نمی‌شود؟*\n"
                 . "ابتدا با اینترنت یا اپراتور دیگری تست کنید، سپس در صورت نیاز تیکت ثبت کنید.\n\n"
                 . "🔹 *سرعت سرویس پایین است؟*\n"
                 . "با اینترنت دیگری تست کنید؛ سرعت به کیفیت اینترنت و اپراتور بستگی دارد.";
        }

        $support_username = get_option('grb_support_username', '');
        if ( $support_username ) $faq .= "\n\n💬 پشتیبانی مستقیم: {$support_username}";

        GRB_API::send_message( $chat_id, $faq,
            GRB_API::inline_keypad([
                [ GRB_API::inline_button('support:new_ticket', '🎫 مشکلم اینجا نیست، ثبت تیکت') ],
                [ GRB_API::inline_button('back:menu',          '🏠 منوی اصلی') ],
            ]),
            null
        );
    }

    // ─── مرحله ۱: انتخاب دسته اصلی ─────────────────────────────────────────

    public static function show_ticket_categories( string $chat_id ): void {
        $open = GRB_Database::get_open_ticket( $chat_id );
        if ( $open ) {
            GRB_API::send_message( $chat_id,
                "⚠️ شما یک تیکت باز (#{$open->id}) دارید.\nلطفاً ابتدا آن را ببندید یا پیام جدید اضافه کنید.",
                GRB_API::inline_keypad([
                    [ GRB_API::inline_button('support:send',         '✉️ پیام به تیکت فعال') ],
                    [ GRB_API::inline_button('support:close_confirm','❌ بستن تیکت فعال') ],
                    [ GRB_API::inline_button('m:support',            '↩️ بازگشت') ],
                ]),
                null
            );
            return;
        }

        $rows = [];
        foreach ( self::get_categories() as $key => $cat ) {
            $rows[] = [ GRB_API::inline_button( 'sup_cat:' . $key, $cat['label'] ) ];
        }
        $rows[] = [ GRB_API::inline_button('m:support', '↩️ بازگشت به پشتیبانی') ];

        GRB_API::send_message( $chat_id,
            "🎫 *ثبت تیکت جدید*\n\nموضوع مشکل شما در کدام دسته قرار می‌گیرد؟",
            GRB_API::inline_keypad($rows), null
        );
    }

    // ─── مرحله ۲: انتخاب زیردسته ────────────────────────────────────────────

    public static function show_ticket_subcategories( string $chat_id, string $cat_key ): void {
        $cats = self::get_categories();
        if ( ! isset($cats[$cat_key]) ) { self::show_ticket_categories($chat_id); return; }

        $cat  = $cats[$cat_key];
        $rows = [];
        foreach ( $cat['subs'] as $i => $sub ) {
            $rows[] = [ GRB_API::inline_button( "sup_sub:{$cat_key}:{$i}", $sub ) ];
        }
        $rows[] = [ GRB_API::inline_button('support:new_ticket', '↩️ بازگشت به دسته‌ها') ];

        GRB_API::send_message( $chat_id,
            "📂 *{$cat['label']}*\n\nموضوع دقیق‌تر را انتخاب کنید:",
            GRB_API::inline_keypad($rows), null
        );
    }

    // ─── مرحله ۳: شروع تایپ پیام ────────────────────────────────────────────

    public static function start_ticket_with_category( string $chat_id, string $cat_key, int $sub_idx ): void {
        $cats = self::get_categories();
        if ( ! isset($cats[$cat_key]) ) { self::show_ticket_categories($chat_id); return; }

        $cat_label = $cats[$cat_key]['label'];
        $sub_label = $cats[$cat_key]['subs'][$sub_idx] ?? '';
        if ( $sub_label === '' ) { self::show_ticket_subcategories($chat_id, $cat_key); return; }

        GRB_Database::set_state( $chat_id, 'support_typing', [
            'ticket_cat' => $cat_label,
            'ticket_sub' => $sub_label,
        ]);

        GRB_API::send_message( $chat_id,
            "📝 *{$cat_label}*\n📌 {$sub_label}\n\n"
            . "لطفاً مشکل خود را به‌طور کامل شرح دهید.\n"
            . "اطلاعات مرتبط (شماره سفارش و...) را ذکر کنید.\n"
            . "🖼 در صورت نیاز می‌توانید عکس هم ارسال کنید (با یا بدون توضیح).",
            GRB_API::inline_keypad([[ GRB_API::inline_button('support:cancel_typing', '❌ انصراف') ]]),
            null
        );
    }

    // ─── پردازش متن کاربر در حالت support_typing ────────────────────────────

    public static function handle_user_message( string $chat_id, string $display_name, string $text, string $file_id = '' ): void {
        $user   = GRB_Database::get_user( $chat_id );
        $s_data = $user ? GRB_Database::get_state_data( $user ) : [];
        $cat    = is_array($s_data) ? (string)($s_data['ticket_cat'] ?? '') : '';
        $sub    = is_array($s_data) ? (string)($s_data['ticket_sub'] ?? '') : '';

        // اگر فقط عکس بدون متن فرستاده شد، یک متن نگه‌دارنده بگذار تا تیکت خالی نباشد
        $body_text = $text;
        if ( $body_text === '' && $file_id !== '' ) $body_text = '📷 (عکس)';

        // ذخیره دسته‌بندی به‌عنوان پیشوند پارس‌پذیر
        $full_text = $cat !== ''
            ? self::CAT_PREFIX . "{$cat} › {$sub}]\n" . $body_text
            : $body_text;

        $ticket_id = GRB_Database::create_support_ticket( $chat_id, $display_name, $full_text, $file_id );
        if ( ! $ticket_id ) {
            GRB_API::send_message( $chat_id, "❌ خطا در ثبت تیکت. لطفاً دوباره تلاش کنید." );
            return;
        }

        GRB_Database::set_state( $chat_id, 'idle' );

        GRB_API::send_message( $chat_id,
            "✅ تیکت شما با موفقیت ثبت شد.\n\n"
            . "🎫 شماره تیکت: *#{$ticket_id}*\n"
            . ( $cat ? "📂 {$cat} › {$sub}\n" : '' )
            . "\nبه محض پاسخ پشتیبانی، اطلاع داده خواهد شد.",
            GRB_API::inline_keypad([[ GRB_API::inline_button('m:support', '🎧 بازگشت به پشتیبانی') ]]),
            null
        );

        self::notify_admins_new_ticket( $ticket_id, $chat_id, $display_name, $body_text, $cat, $sub, $file_id );
    }

    // ─── ارسال پیام به تیکت موجود ─────────────────────────────────────────────

    public static function start_reply_to_ticket( string $chat_id ): void {
        $open = GRB_Database::get_open_ticket( $chat_id );
        if ( ! $open ) { self::show_support_page($chat_id); return; }

        GRB_Database::set_state( $chat_id, 'support_replying', [ 'ticket_id' => $open->id ] );
        GRB_API::send_message( $chat_id,
            "✉️ پیام خود را برای تیکت *#{$open->id}* بنویسید.\n"
            . "🖼 می‌توانید عکس هم ارسال کنید.\n"
            . "برای لغو «❌ انصراف» بزنید.",
            GRB_API::inline_keypad([[ GRB_API::inline_button('support:cancel_typing','❌ انصراف') ]]),
            null
        );
    }

    public static function handle_user_reply( string $chat_id, string $display_name, string $text, int $ticket_id, string $file_id = '' ): void {
        $ticket = GRB_Database::get_ticket( $ticket_id );
        if ( ! $ticket || $ticket->chat_id !== $chat_id ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            GRB_API::send_message( $chat_id, "❌ تیکت یافت نشد." );
            return;
        }
        if ( $ticket->status === 'closed' ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            GRB_API::send_message( $chat_id,
                "⚠️ این تیکت بسته شده است. برای مشکل جدید یک تیکت جدید باز کنید.",
                GRB_API::inline_keypad([[ GRB_API::inline_button('m:support','🎧 پشتیبانی') ]]),
                null
            );
            return;
        }

        $body_text = $text;
        if ( $body_text === '' && $file_id !== '' ) $body_text = '📷 (عکس)';

        GRB_Database::add_support_message( $ticket_id, 'user', $body_text, $file_id );
        GRB_Database::touch_ticket( $ticket_id );
        GRB_Database::set_state( $chat_id, 'idle' );

        GRB_API::send_message( $chat_id,
            "✅ پیام شما به تیکت *#{$ticket_id}* اضافه شد.",
            GRB_API::inline_keypad([[ GRB_API::inline_button('m:support','🎧 بازگشت به پشتیبانی') ]]),
            null
        );

        self::notify_admins_new_message( $ticket_id, $chat_id, $display_name, $body_text, $file_id );
    }

    // ─── تاریخچه تیکت (کاربر) ───────────────────────────────────────────────

    public static function show_ticket_history( string $chat_id ): void {
        $ticket = GRB_Database::get_open_ticket( $chat_id );
        if ( ! $ticket ) { self::show_support_page($chat_id); return; }

        $msgs = GRB_Database::get_ticket_messages( (int) $ticket->id );
        if ( empty($msgs) ) {
            GRB_API::send_message( $chat_id, "📋 تاریخچه‌ای برای این تیکت وجود ندارد." );
            return;
        }

        $rows = [
            [ GRB_API::inline_button('support:send', '✉️ ارسال پیام جدید') ],
            [ GRB_API::inline_button('m:support',    '🔙 بازگشت') ],
        ];
        $att = self::attachments_count( $msgs );
        if ( $att > 0 ) {
            array_unshift( $rows, [ GRB_API::inline_button("support:files:{$ticket->id}", "📎 پیوست‌ها ({$att})") ] );
        }

        GRB_API::send_message( $chat_id,
            self::build_ticket_view( $ticket, $msgs ),
            GRB_API::inline_keypad( $rows ),
            null
        );
    }

    // ─── بستن تیکت ──────────────────────────────────────────────────────────

    public static function confirm_close_ticket( string $chat_id ): void {
        $ticket = GRB_Database::get_open_ticket( $chat_id );
        if ( ! $ticket ) { self::show_support_page($chat_id); return; }

        GRB_API::send_message( $chat_id,
            "آیا مطمئن هستید که می‌خواهید تیکت *#{$ticket->id}* را ببندید؟",
            GRB_API::inline_keypad([
                [ GRB_API::inline_button('support:close_do','✅ بله، ببند') ],
                [ GRB_API::inline_button('m:support',       '❌ نه، برگرد') ],
            ]),
            null
        );
    }

    public static function do_close_ticket( string $chat_id ): void {
        $ticket = GRB_Database::get_open_ticket( $chat_id );
        if ( ! $ticket ) { self::show_support_page($chat_id); return; }

        GRB_Database::close_ticket( (int) $ticket->id );
        GRB_API::send_message( $chat_id,
            "🔒 تیکت *#{$ticket->id}* بسته شد.\nبرای مشکل جدید می‌توانید تیکت جدید باز کنید.",
            GRB_API::inline_keypad([[ GRB_API::inline_button('m:support','🎧 پشتیبانی') ]]),
            null
        );
    }

    // ─── پنل ادمین: داشبورد تیکت‌ها ───────────────────────────────────────────

    private const PAGE_SIZE     = 6;    // تعداد تیکت در هر صفحه
    private const OVERDUE_HOURS  = 48;  // آستانهٔ «بی‌پاسخ» = ۲ روز

    /** تبدیل ارقام لاتین به فارسی */
    private static function fa( $n ): string {
        return strtr( (string) $n, [
            '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴',
            '5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',
        ]);
    }

    /** برچسب دسته‌ها */
    private static function cat_meta(): array {
        return [
            'open'       => '📬 تیکت‌های باز',
            'answered'   => '💬 تیکت‌های پاسخ‌داده‌شده',
            'closed'     => '🔒 تیکت‌های بسته',
            'unanswered' => '↩️ بی‌پاسخ',
        ];
    }

    /** داشبورد اصلی — با شمارندهٔ هر دسته */
    public static function show_admin_dashboard( string $chat_id ): void {
        $st = GRB_Database::ticket_stats( self::OVERDUE_HOURS );
        $s  = self::SEP;

        $text  = "🎫 *مدیریت تیکت‌های پشتیبانی*\n{$s}\n\n";
        $text .= "📬 باز (منتظر پاسخ): "  . self::fa($st['open'])       . "\n";
        $text .= "💬 پاسخ‌داده‌شده: "      . self::fa($st['answered'])   . "\n";
        $text .= "↩️ بی‌پاسخ (+۲ روز): "   . self::fa($st['unanswered']) . "\n";
        $text .= "🔒 بسته‌شده: "          . self::fa($st['closed'])     . "\n\n";
        $text .= "بخش موردنظر را انتخاب کنید:";

        $rows = [
            [ GRB_API::inline_button('support:cat:open:1',       '📬 تیکت‌های باز (' . self::fa($st['open']) . ')') ],
            [ GRB_API::inline_button('support:cat:answered:1',   '💬 پاسخ‌داده‌شده (' . self::fa($st['answered']) . ')') ],
            [ GRB_API::inline_button('support:cat:unanswered:1', '↩️ بی‌پاسخ (' . self::fa($st['unanswered']) . ')') ],
            [ GRB_API::inline_button('support:cat:closed:1',     '🔒 بسته‌شده (' . self::fa($st['closed']) . ')') ],
            [ GRB_API::inline_button('support:stats',            '📊 آمار تیکت‌ها') ],
            [ GRB_API::inline_button('admin:summary',            '🔙 پنل ادمین') ],
        ];

        GRB_API::send_message( $chat_id, $text, GRB_API::inline_keypad($rows), null );
    }

    /** سازگاری با کد قبلی — هدایت به داشبورد */
    public static function show_admin_tickets( string $chat_id ): void {
        self::show_admin_dashboard( $chat_id );
    }

    // ─── پنل ادمین: لیست صفحه‌بندی‌شدهٔ یک دسته ───────────────────────────────

    public static function show_admin_category( string $chat_id, string $category, int $page = 1 ): void {
        $meta = self::cat_meta();
        if ( ! isset($meta[$category]) ) { self::show_admin_dashboard($chat_id); return; }

        $label = $meta[$category];
        $total = GRB_Database::count_admin_tickets_by_category( $category, self::OVERDUE_HOURS );

        if ( $total === 0 ) {
            GRB_API::send_message( $chat_id,
                "{$label}\n" . self::SEP . "\n\nموردی یافت نشد.",
                GRB_API::inline_keypad([
                    [ GRB_API::inline_button('support:admin_list', '🎫 داشبورد تیکت‌ها') ],
                ]),
                null
            );
            return;
        }

        $pages  = (int) ceil( $total / self::PAGE_SIZE );
        $page   = max( 1, min( $page, $pages ) );
        $offset = ( $page - 1 ) * self::PAGE_SIZE;

        $tickets = GRB_Database::get_admin_tickets_by_category( $category, self::PAGE_SIZE, $offset, self::OVERDUE_HOURS );

        $text  = "{$label}\n";
        $text .= "تعداد کل: " . self::fa($total) . " | صفحه " . self::fa($page) . " از " . self::fa($pages) . "\n";
        $text .= self::SEP . "\n\n";

        $rows = [];
        foreach ( $tickets as $t ) {
            $preview = self::strip_category( (string)$t->last_message );
            $preview = trim( mb_substr( $preview, 0, 50 ) );
            $cat     = self::extract_category( (string)$t->last_message );
            $cat_tag = $cat ? " [{$cat}]" : '';

            // نشانگر وضعیت بر اساس دسته
            $flag = '';
            if ( $category === 'open' )            $flag = '🟡 منتظر پاسخ شما';
            elseif ( $category === 'unanswered' )  $flag = '🔴 بیش از ۲ روز بی‌پاسخ';
            elseif ( $category === 'answered' )    $flag = '🟢 پاسخ داده‌اید';

            $text .= "🎫 *#{$t->id}*{$cat_tag}\n";
            $text .= "👤 {$t->user_name} | 📅 " . self::fmt_date($t->updated_at) . "\n";
            if ( $flag ) $text .= "{$flag}\n";
            $text .= "💬 {$preview}…\n\n";

            $rows[] = [ GRB_API::inline_button( "support:admin_view:{$t->id}", "📩 #{$t->id} — {$t->user_name}" ) ];
        }

        // ردیف ناوبری صفحه
        $nav = [];
        if ( $page > 1 )      $nav[] = GRB_API::inline_button( "support:cat:{$category}:" . ($page - 1), '⬅️ قبلی' );
        if ( $page < $pages ) $nav[] = GRB_API::inline_button( "support:cat:{$category}:" . ($page + 1), 'بعدی ➡️' );
        if ( $nav ) $rows[] = $nav;

        $rows[] = [ GRB_API::inline_button('support:admin_list', '🎫 داشبورد تیکت‌ها') ];

        GRB_API::send_message( $chat_id, $text, GRB_API::inline_keypad($rows), null );
    }

    // ─── پنل ادمین: آمار تیکت‌ها ───────────────────────────────────────────────

    public static function show_admin_ticket_stats( string $chat_id ): void {
        $st = GRB_Database::ticket_stats( self::OVERDUE_HOURS );
        $s  = self::SEP;

        $text  = "📊 *آمار تیکت‌های پشتیبانی*\n{$s}\n\n";
        $text .= "📨 کل تیکت‌ها: "     . self::fa($st['total'])      . "\n";
        $text .= "🟢 باز (مجموع): "    . self::fa($st['open_total']) . "\n";
        $text .= "{$s}\n";
        $text .= "📬 منتظر پاسخ شما: " . self::fa($st['open'])       . "\n";
        $text .= "💬 پاسخ‌داده‌شده: "   . self::fa($st['answered'])   . "\n";
        $text .= "↩️ بی‌پاسخ (+۲ روز): " . self::fa($st['unanswered']) . "\n";
        $text .= "🔒 بسته‌شده: "       . self::fa($st['closed'])     . "\n";
        $text .= "{$s}\n";
        $text .= "🆕 تیکت‌های امروز: "  . self::fa($st['today'])      . "\n";
        $text .= "📅 ۷ روز اخیر: "      . self::fa($st['week']);

        GRB_API::send_message( $chat_id, $text,
            GRB_API::inline_keypad([
                [ GRB_API::inline_button('support:cat:unanswered:1', '↩️ رسیدگی به بی‌پاسخ‌ها') ],
                [ GRB_API::inline_button('support:admin_list',       '🎫 داشبورد تیکت‌ها') ],
            ]),
            null
        );
    }

    // ─── پنل ادمین: مشاهده و پاسخ به تیکت ──────────────────────────────────

    public static function admin_view_ticket( string $admin_chat_id, int $ticket_id ): void {
        $ticket = GRB_Database::get_ticket( $ticket_id );
        if ( ! $ticket ) { GRB_API::send_message( $admin_chat_id, "❌ تیکت یافت نشد." ); return; }

        $msgs = GRB_Database::get_ticket_messages( $ticket_id );

        $rows = [
            [ GRB_API::inline_button("support:admin_reply:{$ticket_id}", '✏️ پاسخ دادن') ],
            [ GRB_API::inline_button("support:admin_close:{$ticket_id}", '🔒 بستن تیکت') ],
            [ GRB_API::inline_button('support:admin_list',               '🎫 داشبورد تیکت‌ها') ],
        ];
        $att = self::attachments_count( $msgs );
        if ( $att > 0 ) {
            array_unshift( $rows, [ GRB_API::inline_button("support:files:{$ticket_id}", "📎 پیوست‌ها ({$att})") ] );
        }

        GRB_API::send_message( $admin_chat_id,
            self::build_ticket_view( $ticket, $msgs ),
            GRB_API::inline_keypad( $rows ),
            null
        );
    }

    // ─── پنل ادمین: شروع تایپ پاسخ ──────────────────────────────────────────

    public static function admin_start_reply( string $admin_chat_id, int $ticket_id ): void {
        $ticket = GRB_Database::get_ticket( $ticket_id );
        if ( ! $ticket ) { GRB_API::send_message( $admin_chat_id, "❌ تیکت یافت نشد." ); return; }

        GRB_Database::set_state( $admin_chat_id, 'support_admin_reply', [ 'ticket_id' => $ticket_id ] );
        GRB_API::send_message( $admin_chat_id,
            "✏️ پاسخ خود را برای تیکت *#{$ticket_id}* (کاربر: {$ticket->user_name}) بنویسید:\n"
            . "🖼 می‌توانید عکس هم بفرستید (با یا بدون کپشن).\n\n"
            . "🎨 نشانه‌های قالب‌بندی:\n"
            . "«متن» بولد | (متن) نقل‌قول | [متن] کپی | {آدرس|متن} لینک\n\n"
            . "برای لغو «❌ انصراف» بزنید.",
            GRB_API::inline_keypad([[ GRB_API::inline_button("support:admin_cancel_reply:{$ticket_id}",'❌ انصراف') ]]),
            null
        );
    }

    // ─── پنل ادمین: پردازش متن پاسخ ────────────────────────────────────────

    public static function admin_handle_reply( string $admin_chat_id, string $text, int $ticket_id, string $file_id = '' ): void {
        $ticket = GRB_Database::get_ticket( $ticket_id );
        if ( ! $ticket ) {
            GRB_Database::set_state( $admin_chat_id, 'idle' );
            GRB_API::send_message( $admin_chat_id, "❌ تیکت یافت نشد." );
            return;
        }

        $body_text = $text;
        if ( $body_text === '' && $file_id !== '' ) $body_text = '📷 (عکس)';

        GRB_Database::add_support_message( $ticket_id, 'admin', $body_text, $file_id );
        GRB_Database::touch_ticket( $ticket_id );
        GRB_Database::set_state( $admin_chat_id, 'idle' );

        $footer = "می‌توانید از بخش «🎧 پشتیبانی» پاسخ دهید یا تیکت را ببندید.";

        if ( $file_id !== '' ) {
            // عکس پاسخ پشتیبانی: سرتیتر + عکس با کپشن (نشانه‌های قالب‌بندی روی کپشن اعمال می‌شوند)
            GRB_API::send_message( $ticket->chat_id, "🎧 *پاسخ پشتیبانی — تیکت #{$ticket_id}*" );
            $caption = ( $text !== '' ) ? ( $text . "\n\n" . $footer ) : $footer;
            self::send_photo_safe( $ticket->chat_id, $file_id, $caption, true );
        } else {
            // پاسخ متنی با نشانه‌های سفارشی: «بولد» (نقل‌قول) [کپی] {آدرس|متن}
            GRB_API::send_message_custom( $ticket->chat_id,
                "🎧 *پاسخ پشتیبانی — تیکت #{$ticket_id}*\n\n"
                . $text . "\n\n"
                . $footer
            );
        }

        GRB_API::send_message( $admin_chat_id,
            "✅ پاسخ به تیکت #{$ticket_id} ارسال شد.",
            GRB_API::inline_keypad([
                [ GRB_API::inline_button("support:admin_view:{$ticket_id}", '📋 مشاهده تیکت') ],
                [ GRB_API::inline_button('support:admin_list',               '🎫 داشبورد تیکت‌ها') ],
            ]),
            null
        );
    }

    // ─── پنل ادمین: بستن تیکت ───────────────────────────────────────────────

    public static function admin_close_ticket( string $admin_chat_id, int $ticket_id ): void {
        $ticket = GRB_Database::get_ticket( $ticket_id );
        if ( ! $ticket ) { GRB_API::send_message( $admin_chat_id, "❌ تیکت یافت نشد." ); return; }

        GRB_Database::close_ticket( $ticket_id );

        GRB_API::send_message( $ticket->chat_id,
            "🔒 تیکت پشتیبانی *#{$ticket_id}* بسته شد.\n\nامیدواریم مشکل شما حل شده باشد. برای مشکل جدید می‌توانید تیکت جدید باز کنید."
        );

        GRB_API::send_message( $admin_chat_id,
            "✅ تیکت #{$ticket_id} بسته شد.",
            GRB_API::inline_keypad( self::admin_back_rows() ), null
        );
    }

    // ─── اطلاع رسانی به ادمین‌ها ────────────────────────────────────────────

    private static function notify_admins_new_ticket( int $ticket_id, string $chat_id, string $display_name, string $text, string $cat = '', string $sub = '', string $file_id = '' ): void {
        if ( ! class_exists('GRB_Stats') ) return;
        $admins  = GRB_Stats::admin_chat_ids();
        $s       = self::SEP;
        $preview = mb_substr( $text, 0, 200 );

        $tuser = class_exists('GRB_Database') ? GRB_Database::get_user( $chat_id ) : null;
        $tun   = ( $tuser && ! empty($tuser->username) ) ? '@' . $tuser->username : 'بدون آیدی';

        $msg  = "🆕 *تیکت پشتیبانی جدید*\n{$s}\n";
        $msg .= "🎫 شماره: *#{$ticket_id}*\n";
        $msg .= "👤 کاربر: {$display_name}\n";
        $msg .= "🆔 آیدی: {$tun}\n";
        if ( $cat ) $msg .= "📂 {$cat} › {$sub}\n";
        if ( $file_id !== '' ) $msg .= "📷 دارای عکس پیوست\n";
        if ( class_exists('GRB_AnonChat') ) {
            $pb = GRB_AnonChat::admin_profile_block( $chat_id );
            if ( $pb !== '' ) $msg .= "\n{$pb}\n";
        }
        $msg .= "\n📝 پیام:\n{$preview}";

        $keyboard = GRB_API::inline_keypad([
            [ GRB_API::inline_button("support:admin_view:{$ticket_id}", '📩 مشاهده و پاسخ') ],
        ]);

        // اگر عکس دارد، عکس را هم برای ادمین‌ها بفرست
        if ( $file_id !== '' ) {
            self::push_photo_to_admins( $admins, $file_id, '📷 عکس کاربر — تیکت #' . $ticket_id );
        }

        foreach ( $admins as $admin_id ) {
            GRB_API::send_message( $admin_id, $msg, $keyboard, null );
        }
    }

    private static function notify_admins_new_message( int $ticket_id, string $chat_id, string $display_name, string $text, string $file_id = '' ): void {
        if ( ! class_exists('GRB_Stats') ) return;
        $admins  = GRB_Stats::admin_chat_ids();
        $preview = mb_substr( $text, 0, 200 );

        $tuser = class_exists('GRB_Database') ? GRB_Database::get_user( $chat_id ) : null;
        $tun   = ( $tuser && ! empty($tuser->username) ) ? '@' . $tuser->username : 'بدون آیدی';

        $msg  = "💬 *پیام جدید در تیکت #{$ticket_id}*\n";
        $msg .= "👤 {$display_name} (🆔 {$tun})\n";
        if ( $file_id !== '' ) $msg .= "📷 دارای عکس پیوست\n";
        if ( class_exists('GRB_AnonChat') ) {
            $pb = GRB_AnonChat::admin_profile_block( $chat_id );
            if ( $pb !== '' ) $msg .= "\n{$pb}\n";
        }
        $msg .= "\n📝 {$preview}";

        $keyboard = GRB_API::inline_keypad([
            [ GRB_API::inline_button("support:admin_view:{$ticket_id}", '📩 مشاهده و پاسخ') ],
        ]);

        if ( $file_id !== '' ) {
            self::push_photo_to_admins( $admins, $file_id, '📷 عکس کاربر — تیکت #' . $ticket_id );
        }

        foreach ( $admins as $admin_id ) {
            GRB_API::send_message( $admin_id, $msg, $keyboard, null );
        }
    }

    // ─── هلپرهای عکس ────────────────────────────────────────────────────────

    /**
     * ارسال مقاومِ یک عکس به یک چت.
     * روش مطمئن: ابتدا فایل را دانلود و دوباره آپلود می‌کند تا گیرنده حتماً عکس را ببیند
     * (ارسال مستقیم با file_id بین دو چت در روبیکا گاهی رندر نمی‌شود).
     * اگر دانلود ناموفق بود، به ارسال مستقیم با file_id برمی‌گردد.
     * $custom_format=true یعنی نشانه‌های «» () [] {} روی کپشن اعمال شوند.
     */
    private static function send_photo_safe( string $chat_id, string $file_id, string $caption = '', bool $custom_format = false ): bool {
        if ( $file_id === '' ) return false;

        // روش مطمئن: دانلود و آپلود دوباره
        $finfo = GRB_API::get_file( $file_id );
        $url   = $finfo['data']['file_url'] ?? $finfo['data']['download_url'] ?? $finfo['data']['url'] ?? '';
        if ( ! empty($finfo['ok']) && $url ) {
            $dl = GRB_API::download_file( $url );
            if ( ! empty($dl['ok']) ) {
                $ext = $dl['ext'] ?: 'jpg';
                $r   = GRB_API::send_media_from_bytes( $chat_id, $dl['bytes'], "support.{$ext}", 'Image', $caption, $custom_format );
                if ( ! empty($r['ok']) ) return true;
            }
        }

        // fallback: ارسال مستقیم با file_id
        $r2 = GRB_API::send_file( $chat_id, $file_id, $caption, null, $custom_format );
        return ! empty($r2['ok']);
    }

    /** یک عکس را با دانلودِ یک‌باره برای چند ادمین می‌فرستد (روش مطمئن: آپلود دوباره). */
    private static function push_photo_to_admins( array $admins, string $file_id, string $caption = '' ): void {
        if ( $file_id === '' || empty($admins) ) return;

        // یک‌بار دانلود کن
        $dl_bytes = ''; $dl_ext = 'jpg';
        $finfo = GRB_API::get_file( $file_id );
        $url   = $finfo['data']['file_url'] ?? $finfo['data']['download_url'] ?? $finfo['data']['url'] ?? '';
        if ( ! empty($finfo['ok']) && $url ) {
            $dl = GRB_API::download_file( $url );
            if ( ! empty($dl['ok']) ) { $dl_bytes = $dl['bytes']; $dl_ext = $dl['ext'] ?: 'jpg'; }
        }

        foreach ( $admins as $admin_id ) {
            if ( $dl_bytes !== '' ) {
                $r = GRB_API::send_media_from_bytes( $admin_id, $dl_bytes, "support.{$dl_ext}", 'Image', $caption );
                if ( ! empty($r['ok']) ) continue;
            }
            // fallback: file_id مستقیم
            GRB_API::send_file( $admin_id, $file_id, $caption );
        }
    }

    /** تعداد پیام‌های دارای عکس پیوست در یک تیکت */
    private static function attachments_count( array $msgs ): int {
        $n = 0;
        foreach ( $msgs as $m ) {
            if ( ! empty($m->file_id) ) $n++;
        }
        return $n;
    }

    /**
     * همهٔ عکس‌های پیوستِ یک تیکت را برای درخواست‌کننده می‌فرستد.
     * دسترسی: ادمین به هر تیکت، کاربر فقط به تیکت خودش.
     */
    public static function send_ticket_attachments( string $requester_chat_id, int $ticket_id ): void {
        $ticket = GRB_Database::get_ticket( $ticket_id );
        if ( ! $ticket ) {
            GRB_API::send_message( $requester_chat_id, "❌ تیکت یافت نشد." );
            return;
        }

        $is_admin = class_exists('GRB_Stats') && GRB_Stats::is_admin( $requester_chat_id );
        if ( ! $is_admin && (string) $ticket->chat_id !== (string) $requester_chat_id ) {
            GRB_API::send_message( $requester_chat_id, "⛔️ دسترسی به این تیکت مجاز نیست." );
            return;
        }

        $msgs = GRB_Database::get_ticket_messages( $ticket_id );
        $sent = 0;
        foreach ( $msgs as $m ) {
            if ( empty($m->file_id) ) continue;
            $who = ( $m->sender === 'user' ) ? '👤 کاربر' : '🎧 پشتیبانی';
            if ( self::send_photo_safe( $requester_chat_id, (string) $m->file_id, "📷 پیوست تیکت #{$ticket_id} — {$who}" ) ) {
                $sent++;
            }
        }

        if ( $sent === 0 ) {
            GRB_API::send_message( $requester_chat_id, "📎 پیوستی برای این تیکت یافت نشد یا قابل ارسال نبود." );
        }
    }

    // ─── هلپرها ─────────────────────────────────────────────────────────────

    private static function admin_back_rows(): array {
        return [
            [ GRB_API::inline_button('support:admin_list','🎫 داشبورد تیکت‌ها') ],
            [ GRB_API::inline_button('admin:summary',     '🔙 پنل ادمین') ],
        ];
    }
}
