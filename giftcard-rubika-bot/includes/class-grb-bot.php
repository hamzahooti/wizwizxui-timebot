<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * ربات ثبت سفارش روبیکا — بازنویسی با همان قابلیت‌ها و متن‌های ربات بله
 *
 * منوی reply:
 *   🛒 ثبت سفارش / 📦 پیگیری سفارش / 🧪 کانفیگ رایگان
 *   🎁 دعوت دوستان / 🎧 پشتیبانی
 */
class GRB_Bot {

    /**
     * فهرست همه‌ی دکمه‌های منوی اصلی به‌همراه برچسب و شرطِ در دسترس بودن.
     * کلید = آی‌دی دکمه، مقدار = ['label'=>برچسب, 'available'=>bool]
     * این فهرست هم در ساختِ کیبورد و هم در ویرایشگرِ چیدمانِ پنل ادمین استفاده می‌شود.
     */
    public static function menu_button_catalog(): array {
        $rubino_on = class_exists('GRB_Rubino')   && GRB_Rubino::is_enabled() && GRB_Rubino::is_logged_in();
        $ai_on     = class_exists('GRB_AI')       && GRB_AI::is_ready();
        $anon_on   = class_exists('GRB_AnonChat') && GRB_AnonChat::is_enabled();
        $games_on  = class_exists('GRB_Games')    && GRB_Games::is_enabled();
        $group_on  = class_exists('GRB_GroupManage') && GRB_GroupManage::is_enabled();
        $chan_on   = class_exists('GRB_ChannelPanel');
        $ref_on    = class_exists('GRB_Referral') && GRB_Referral::is_enabled();

        return [
            'm:games'    => [ 'label' => '🎮 بازی‌ها',        'available' => $games_on  ],
            'm:rubino'   => [ 'label' => '🎬 روبینو دانلودر', 'available' => $rubino_on ],
            'm:ai'       => [ 'label' => '🤖 هوش مصنوعی',     'available' => $ai_on     ],
            'm:anon'     => [ 'label' => '🎭 چت ناشناس',      'available' => $anon_on   ],
            'm:chmgr'    => [ 'label' => '📢 مدیریت کانال',   'available' => $chan_on   ],
            'm:group'    => [ 'label' => '👮 مدیریت گروه',    'available' => $group_on  ],
            'm:shop'     => [ 'label' => '🛒 سفارش جدید',     'available' => true       ],
            'm:trial'    => [ 'label' => '🧪 کانفیگ رایگان',  'available' => true       ],
            'm:referral' => [ 'label' => '🎁 هدایا و دعوت',   'available' => $ref_on    ],
            'm:wallet'   => [ 'label' => '💰 کیف پول',        'available' => true       ],
            'm:support'  => [ 'label' => '📞 پشتیبانی',       'available' => true       ],
            'm:orders'   => [ 'label' => '📦 سفارشات',        'available' => true       ],
            'm:other'    => [ 'label' => '⚙️ سایر خدمات',     'available' => true       ],
        ];
    }

    /** چیدمانِ پیش‌فرضِ منوی اصلی (وقتی ادمین هنوز چیزی ذخیره نکرده). */
    public static function default_main_menu_layout(): array {
        return [
            [ 'm:games' ],               // بازی‌ها — تمام عرض
            [ 'm:rubino', 'm:ai' ],       // روبینو دانلودر | هوش مصنوعی
            [ 'm:anon' ],                 // چت ناشناس — تمام عرض
            [ 'm:chmgr', 'm:group' ],     // مدیریت کانال | مدیریت گروه
            [ 'm:shop' ],                 // ثبت سفارش — تمام عرض
            [ 'm:trial' ],                // کانفیگ رایگان — تمام عرض
            [ 'm:referral', 'm:wallet' ], // هدایا و دعوت | کیف پول
            [ 'm:support', 'm:orders' ],  // پشتیبانی | سفارشات من
            [ 'm:other' ],                // سایر خدمات — تمام عرض
        ];
    }

    /**
     * چیدمانِ منوی اصلی را از تنظیمات می‌خواند. اگر چیزی ذخیره نشده باشد،
     * چیدمانِ پیش‌فرض برگردانده می‌شود. دکمه‌هایی که در فهرست هستند ولی در
     * چیدمانِ ذخیره‌شده نیامده‌اند (مثلاً قابلیتی که بعداً اضافه شده) به‌صورت
     * خودکار در ردیف‌های تک‌دکمه‌ایِ انتها اضافه می‌شوند تا گم نشوند.
     */
    public static function get_main_menu_layout(): array {
        $json   = get_option( 'grb_main_menu_layout', '' );
        $layout = [];

        if ( ! empty( $json ) ) {
            $decoded = json_decode( $json, true );
            if ( is_array( $decoded ) ) {
                foreach ( $decoded as $row ) {
                    if ( ! is_array( $row ) ) continue;
                    $clean = array_values( array_filter( array_map( 'strval', $row ) ) );
                    if ( $clean ) $layout[] = $clean;
                }
            }
        }

        if ( empty( $layout ) ) {
            return self::default_main_menu_layout();
        }

        // دکمه‌های شناخته‌شده‌ای که در چیدمان نیستند را به انتها اضافه کن
        $known   = array_keys( self::menu_button_catalog() );
        $present = [];
        foreach ( $layout as $row ) {
            foreach ( $row as $k ) $present[ $k ] = true;
        }
        foreach ( $known as $k ) {
            if ( empty( $present[ $k ] ) ) $layout[] = [ $k ];
        }

        return $layout;
    }

    private static function main_reply_keyboard( string $chat_id = '' ): array {
        $rows    = [];
        $hidden  = self::get_hidden_buttons();
        $catalog = self::menu_button_catalog();
        $layout  = self::get_main_menu_layout();

        foreach ( $layout as $row_keys ) {
            $row = [];
            foreach ( $row_keys as $key ) {
                if ( ! isset( $catalog[ $key ] ) )        continue; // دکمه‌ی ناشناس
                if ( in_array( $key, $hidden, true ) )    continue; // پنهان‌شده توسط ادمین
                if ( empty( $catalog[ $key ]['available'] ) ) continue; // قابلیت غیرفعال
                $row[] = GRB_API::inline_button( $key, $catalog[ $key ]['label'] );
            }
            if ( ! empty( $row ) ) $rows[] = $row; // ردیف‌های خالی حذف می‌شوند
        }

        // دکمه ادمین (فقط برای ادمین) — همیشه در انتها
        if ( $chat_id && class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
            $rows[] = [ GRB_API::inline_button('admin:summary', '👨‍💼 پنل ادمین') ];
        }

        return GRB_API::chat_keypad( $rows );
    }

    /** منوی «سایر خدمات» */
    private static function show_other_services( string $chat_id ): void {
        $rows   = [];
        $hidden = self::get_hidden_buttons();

        // دانلود اپ
        if ( ! in_array('m:download', $hidden, true) ) {
            $rows[] = [ GRB_API::inline_button('m:download', '📱 دانلود اپ') ];
        }

        // سوالات متداول
        if ( ! in_array('m:faq', $hidden, true) ) {
            $rows[] = [ GRB_API::inline_button('m:faq', '❓ سوالات متداول') ];
        }

        // کانال اطلاع‌رسانی
        $content = get_option('gcs_content', []);
        if ( ! empty($content['channel_url']) && ! in_array('m:channel', $hidden, true) ) {
            $rows[] = [ GRB_API::inline_button('m:channel', '📢 کانال اطلاع‌رسانی') ];
        }

        // اینستاگرام دانلودر
        if ( class_exists('GRB_Instagram') && GRB_Instagram::is_enabled() ) {
            $rows[] = [ GRB_API::inline_button('m:instagram', '📸 اینستاگرام دانلودر') ];
        }

        // مزاحم‌یاب (بررسی شماره در تلگرام/واتساپ)
        if ( get_option('grb_numlookup_enabled', 1) && ! in_array('m:numlookup', $hidden, true) ) {
            $rows[] = [ GRB_API::inline_button('m:numlookup', '🔎 مزاحم‌یاب') ];
        }

        // نمایندگی
        if ( is_array($content) && ! empty($content['reseller_enabled']) && ! empty($content['reseller_url']) ) {
            $label = $content['reseller_label'] ?? '🤝 دریافت نمایندگی';
            $rows[] = [ GRB_API::inline_button('m:reseller', $label) ];
        }

        // بازگشت
        $rows[] = [ GRB_API::inline_button('back:menu', '↩️ بازگشت') ];

        GRB_API::send_message(
            $chat_id,
            "⚙️ سایر خدمات\n\nیکی از گزینه‌های زیر را انتخاب کنید:",
            null,
            GRB_API::chat_keypad( $rows )
        );
    }

    /** دسترسی عمومی به کیبورد منوی اصلی برای ماژول‌های جانبی */
    public static function main_reply_keyboard_public( string $chat_id = '' ): array {
        return self::main_reply_keyboard( $chat_id );
    }

    /**
     * استخراج نام کاربری و رمز عبور از کد گیفت‌کارت
     *
     * فرمت‌های پشتیبانی شده:
     *   • "نام کاربری:user24 | رمز عبور:1119"   ← فرمت کامل بله
     *   • "نام کاربری: user24 | رمز عبور: 1119" ← با فاصله
     *   • "user24:1119"                           ← فرمت ساده
     *   • "user24 | 1119"                         ← با pipe
     *   • هر چیز دیگری                            ← به‌عنوان کد خام برمی‌گرده
     *
     * @return array ['username' => string, 'password' => string, 'raw' => string]
     *   اگه password خالی باشه، یعنی نتونستیم parse کنیم → raw استفاده کنید
     */
    public static function parse_credentials( string $code ): array {
        $code = trim( $code );
        $result = ['username' => '', 'password' => '', 'raw' => $code];

        if ( $code === '' ) return $result;

        // اگه کانفیگ ویتوری بود، اصلاً پارس نکن
        if ( preg_match('#^(vless|vmess|trojan|ss|ssr|hysteria|hy2|tuic)://#i', $code) ) {
            return $result;
        }

        // ─── حالت ۱: حاوی | (pipe) ───
        if ( strpos($code, '|') !== false ) {
            $segments = array_map( 'trim', explode('|', $code) );

            $u = ''; $p = '';
            foreach ( $segments as $seg ) {
                $seg_low = mb_strtolower( $seg );
                // حذف پیشوندهای labelی
                $seg_clean = preg_replace(
                    '/^(?:نام\s*کاربری|user(?:name)?|login|account)\s*[:：]\s*/iu',
                    '',
                    $seg
                );
                if ( $seg_clean !== $seg ) {
                    $u = trim( $seg_clean );
                    continue;
                }
                $seg_clean = preg_replace(
                    '/^(?:رمز\s*(?:عبور)?|پسورد|password|pass|pwd)\s*[:：]\s*/iu',
                    '',
                    $seg
                );
                if ( $seg_clean !== $seg ) {
                    $p = trim( $seg_clean );
                    continue;
                }
                // اگه label نداشت، اولی رو username، دومی رو password بذار
                if ( $u === '' ) $u = $seg;
                elseif ( $p === '' ) $p = $seg;
            }

            if ( $u !== '' && $p !== '' ) {
                $result['username'] = $u;
                $result['password'] = $p;
                return $result;
            }
        }

        // ─── حالت ۲: ساده با : ───
        // ابتدا چک کن labelی نباشه (مثل "username:" در ابتدا)
        if ( preg_match('/^(?:نام\s*کاربری|user(?:name)?|login)\s*[:：]\s*(.+?)\s*\n+\s*(?:رمز\s*(?:عبور)?|password|pass)\s*[:：]\s*(.+)$/isu', $code, $m) ) {
            $result['username'] = trim( $m[1] );
            $result['password'] = trim( $m[2] );
            return $result;
        }

        // فقط user:pass
        if ( strpos($code, ':') !== false && strpos($code, "\n") === false ) {
            $parts = explode( ':', $code, 2 );
            if ( count($parts) === 2 ) {
                $u = trim( $parts[0] );
                $p = trim( $parts[1] );
                if ( $u !== '' && $p !== '' && strlen($u) < 100 ) {
                    $result['username'] = $u;
                    $result['password'] = $p;
                    return $result;
                }
            }
        }

        return $result;
    }

    /**
     * ساخت متن نمایش credentials (دو خط جدا یا کد خام)
     */
    public static function format_credentials_block( string $code ): string {
        // اگه کانفیگ ویتوری (vless/vmess/trojan/ss) هست، فقط خود لینک رو برگردون
        $trimmed = trim($code);
        if ( preg_match('#^(vless|vmess|trojan|ss|ssr|hysteria|hy2|tuic)://#i', $trimmed) ) {
            return $trimmed;
        }
        $c = self::parse_credentials( $code );
        if ( $c['username'] !== '' && $c['password'] !== '' ) {
            return "**نام کاربری**: `{$c['username']}`\n\n**رمز عبور**: `{$c['password']}`";
        }
        return $c['raw'];
    }

    public static function deliver_referral_reward( string $chat_id, string $code, string $title ): void {
        $creds = self::format_credentials_block( $code );
        $msg  = "{$title}\n\n━━━━━━━━━━━━━━━━━━━━\n🔑 کد شما:\n\n{$creds}\n\n━━━━━━━━━━━━━━━━━━━━\n\n📥 برای استفاده، آخرین نسخه اپلیکیشن را دانلود و این مشخصات را وارد کنید.";
        GRB_API::send_message( $chat_id, $msg );
    }

    public static function notify_commission( string $chat_id, int $amount, int $percent ): void {
        $a = self::to_fa_digits( number_format($amount) );
        $p = self::to_fa_digits( (string)$percent );
        GRB_API::send_message( $chat_id, "💰 *کمیسیون دعوت*\n\nیکی از زیرمجموعه‌های شما خرید کرد!\n🎁 *{$a} تومان* ({$p}٪) به کیف پول شما اضافه شد." );
    }

    public static function notify_lottery_winner( string $chat_id, string $prize_desc, int $points ): void {
        $pts = self::to_fa_digits( (string)$points );
        $msg = "🎊🎉 *تبریک! شما برنده قرعه‌کشی ویژه شدید!*\n\n";
        if ( $prize_desc !== '' ) $msg .= "🏆 جایزه: {$prize_desc}\n";
        $msg .= "⭐ امتیاز شما: {$pts}\n\nبرای دریافت جایزه با پشتیبانی در تماس باشید.";
        GRB_API::send_message( $chat_id, $msg );
    }

    private static function to_fa_digits( string $str ): string {
        return strtr( $str, [
            '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴',
            '5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',
        ]);
    }

    /**
     * یوزرنیمِ (@username) کاربر را برای نمایش در اعلان‌های ادمین پیدا می‌کند —
     * از طریق «سلف» (روبینو) و عضویتِ کاربر در کانال. نتیجه ۱۲ ساعت کش می‌شود
     * (چه پیدا بشه چه نشه) تا جستجوی سنگینِ اعضا تکرار نشه.
     * اگر پیدا نشد، رشته‌ی خالی برمی‌گرداند.
     */
    private static function resolve_user_username( string $chat_id, string $sender_id = '' ): string {
        if ( ! class_exists('GRB_Rubino') || ! GRB_Rubino::is_enabled() || ! GRB_Rubino::is_logged_in() ) {
            return '';
        }
        $guid = $sender_id !== '' ? $sender_id : $chat_id;
        if ( $guid === '' ) return '';

        $ck     = 'grb_uname4_' . substr( md5($guid), 0, 16 );
        $cached = get_transient( $ck );

        if ( is_string($cached) ) {
            // از کش (چه پیدا شده چه نشده)
            $u = ( $cached === '__none__' ) ? '' : $cached;
        } else {
            // تازه پیدا کن و کش کن
            $u = GRB_Rubino::resolve_username( $guid );
            set_transient( $ck, ( $u === '' ? '__none__' : $u ), ( $u === '' ? HOUR_IN_SECONDS : 12 * HOUR_IN_SECONDS ) );
        }

        // ⚠️ مهم: حتی اگه از کش اومد هم در دیتابیس ذخیره کن (قبلاً اینجا بخاطر return زودهنگام انجام نمی‌شد)
        if ( $u !== '' && $chat_id !== '' ) {
            $cur = GRB_Database::get_user( $chat_id );
            $bare = ltrim( $u, '@' );
            if ( ! $cur || (string)( $cur->username ?? '' ) !== $bare ) {
                GRB_Database::upsert_user( $chat_id, [ 'username' => $bare ] );
            }
        }
        return $u;
    }

    /**
     * اگر یوزرنیمِ این کاربر هنوز در دیتابیس ثبت نشده، یک‌بار تلاش می‌کند آن را پیدا و ذخیره کند.
     */
    private static function ensure_username_recorded( string $chat_id, string $sender_id, ?object $known_user = null ): void {
        if ( ! class_exists('GRB_Rubino') || ! GRB_Rubino::is_enabled() || ! GRB_Rubino::is_logged_in() ) return;
        $user = $known_user ?: GRB_Database::get_user( $chat_id );
        if ( $user && ! empty( $user->username ) ) return; // قبلاً ثبت شده
        // resolve_user_username خودش (با کش) پیدا و در DB ذخیره می‌کنه
        self::resolve_user_username( $chat_id, $sender_id );
    }

    private static function normalize_digits( string $s ): string {
        $s = strtr( $s, [
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4',
            '۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4',
            '٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
        ]);
        return preg_replace('/\D+/', '', $s);
    }

    private static function normalize_text( string $s ): string {
        $s = preg_replace('/[\x{1F000}-\x{1FFFF}]/u', '', $s);
        $s = preg_replace('/[\x{2600}-\x{27BF}]/u', '', $s);
        $s = preg_replace('/[\x{FE00}-\x{FE0F}]/u', '', $s);
        $s = preg_replace('/[\x{200B}-\x{200F}]/u', '', $s);
        $s = preg_replace('/[\x{202A}-\x{202E}]/u', '', $s);
        $s = preg_replace('/[\x{2060}-\x{2069}]/u', '', $s);
        $s = preg_replace('/\s+/u', ' ', $s);
        return mb_strtolower( trim($s) );
    }

    private static function text_to_button_id( string $text ): string {
        $needle = self::normalize_text( $text );
        if ( ! $needle ) return '';

        $map = [
            '/start'              => '__cmd_start',
            'start'               => '__cmd_start',
            'شروع'                => '__cmd_start',
            '/menu'               => '__cmd_start',
            'منو'                 => '__cmd_start',
            // ادمین
            '/admin'              => '__cmd_admin',
            '/stats'              => '__cmd_admin',
            // منو
            'ثبت سفارش'           => 'm:shop',
            'سفارش جدید'          => 'm:shop',
            'خرید'                => 'm:shop',
            'فروشگاه'             => 'm:shop',
            'خرید مجدد'           => 'm:shop',
            'خرید VPN'            => 'm:shop:vpn',
            'خدمات شبکه‌های اجتماعی' => 'm:shop:smm',
            'شماره مجازی'         => 'm:shop:vnumber',
            'رفع تعلیق'           => 'm:shop:unsuspend',
            'کانفیگ رایگان'       => 'm:shop:trial',
            'پیگیری سفارش'        => 'm:orders',
            'سفارش‌های من'        => 'm:orders',
            'سفارش های من'        => 'm:orders',
            'سفارشات من'          => 'm:orders',
            'سفارشات'             => 'm:orders',
            'پیگیری کانفیگ'       => 'm:orders:vpn',
            'پیگیری خدمات'        => 'm:orders:smm',
            'سایر خدمات'          => 'm:other',
            '⚙️ سایر خدمات'       => 'm:other',
            'کانفیگ رایگان'       => 'm:trial',
            'کانفیگ تست رایگان'   => 'm:trial',
            'کانفیگ تست'          => 'm:trial',
            'تست رایگان'          => 'm:trial',
            '🎬 دانلود از روبینو'  => 'm:rubino',
            'دانلود از روبینو'     => 'm:rubino',
            'روبینو'              => 'm:rubino',
            'روبینو دانلودر'       => 'm:rubino',
            '📸 دانلود از اینستاگرام' => 'm:instagram',
            'دانلود از اینستاگرام'    => 'm:instagram',
            'اینستاگرام'              => 'm:instagram',
            'instagram'               => 'm:instagram',
            '🚀 خدمات شبکه‌های اجتماعی' => 'm:services',
            'خدمات شبکه‌های اجتماعی'    => 'm:services',
            'خدمات'                    => 'm:services',
            'فالوور'                   => 'm:services',
            'لایک'                     => 'm:services',
            'ویو'                      => 'm:services',
            'بازدید'                   => 'm:services',
            'ممبر'                     => 'm:services',
            '📦 پیگیری سفارش‌های خدمات'  => 'm:myorders',
            'پیگیری سفارش'              => 'm:myorders',
            'سفارش‌های من'              => 'm:myorders',
            'سفارشهای من'               => 'm:myorders',
            '❌ انصراف'            => 'rubino:cancel',
            'دعوت دوستان'         => 'm:referral',
            'هدایا و دعوت'        => 'm:referral',
            '🎁 هدایا و دعوت'     => 'm:referral',
            'دعوت'                => 'm:referral',
            'ثبت کد دعوت'         => 'enter_invite_code',
            'کد دعوت دارم'        => 'enter_invite_code',
            'وارد کردن کد دعوت'   => 'enter_invite_code',
            'انصراف'              => 'cancel_invite_code',
            'پشتیبانی'            => 'm:support',
            '📞 پشتیبانی'          => 'm:support',
            'تماس با ما'          => 'm:support',
            'راهنما'              => 'm:support',
            'help'                => 'm:support',
            '/help'               => 'm:support',
            'کیف پول'             => 'm:wallet',
            '💰 کیف پول'           => 'm:wallet',
            'موجودی'              => 'm:wallet',
            '🤖 هوش مصنوعی'        => 'm:ai',
            '🎭 چت ناشناس'         => 'm:anon',
            'چت ناشناس'            => 'm:anon',
            '🎮 بازی‌ها'           => 'm:games',
            'بازی‌ها'              => 'm:games',
            'بازی ها'              => 'm:games',
            'بازی'                 => 'm:games',
            '👮 مدیریت گروه'        => 'm:group',
            'مدیریت گروه'           => 'm:group',
            'مدیریت گروه‌ها'        => 'm:group',
            'مدیریت گروه ها'        => 'm:group',
            '📢 مدیریت کانال'       => 'm:chmgr',
            'مدیریت کانال'          => 'm:chmgr',
            'مدیریت کانال‌ها'       => 'm:chmgr',
            'مدیریت کانال ها'       => 'm:chmgr',
            'هوش مصنوعی'           => 'm:ai',
            '📱 دانلود اپلیکیشن'   => 'm:download',
            'دانلود اپلیکیشن'      => 'm:download',
            'دانلود'              => 'm:download',
            '❓ سوالات متداول'      => 'm:faq',
            'سوالات متداول'        => 'm:faq',
            'سوال متداول'          => 'm:faq',
            'faq'                 => 'm:faq',
            // کد تخفیف
            '🎟 کد تخفیف'         => 'm:coupon',
            'کد تخفیف'            => 'm:coupon',
            'تخفیف'               => 'm:coupon',
            'کوپن'                => 'm:coupon',
            'حذف کد تخفیف'        => 'm:coupon_clear',
            '/uncoupon'           => 'm:coupon_clear',
            '🔓 رفع تعلیق روبیکا'   => 'm:unsuspend',
            'رفع تعلیق روبیکا'      => 'm:unsuspend',
            'رفع تعلیق'           => 'm:unsuspend',
            'تعلیق'               => 'm:unsuspend',
            '📱 خرید شماره مجازی روبیکا' => 'm:vnumber',
            '📱 شماره مجازی'        => 'm:vnumber',
            'خرید شماره مجازی'      => 'm:vnumber',
            'شماره مجازی'          => 'm:vnumber',
            'شماره'               => 'm:vnumber',
            'شارژ'                => 'wallet:topup',
            '💳 شارژ کیف پول'      => 'wallet:topup',
            '📋 تاریخچه تراکنش‌ها' => 'wallet:history',
            '↩️ بازگشت به کیف پول' => 'm:wallet',
            '۵۰ هزار تومان'        => 'wallet:amount:50000',
            '۱۰۰ هزار تومان'       => 'wallet:amount:100000',
            '۲۰۰ هزار تومان'       => 'wallet:amount:200000',
            '۵۰۰ هزار تومان'       => 'wallet:amount:500000',
            '✏️ مبلغ دلخواه'       => 'wallet:custom',
            '↩️ بازگشت به منو'     => 'back:menu',
            '🏠 منوی اصلی'         => 'back:menu',
            // دکمه‌های پنل ادمین
            'آمار کلی'            => 'admin:summary',
            'پرفروش‌ترین'         => 'admin:top',
            'پرفروش ترین'         => 'admin:top',
            'گزارش فروش خدمات'    => 'admin:service_report',
            'بستن پنل ادمین'      => 'admin:close',
            // خرید
            'تأیید خرید'          => 'buy:current',
            'تایید خرید'          => 'buy:current',
            'خرید این گیفت‌کارت'  => 'buy:current',
            'خرید این گیفت کارت'  => 'buy:current',
            'پرداخت و خرید'       => 'buy:current',
            'پرداخت'              => 'buy:current',
            'بازگشت به لیست محصولات' => 'back:shop',
            'بازگشت به لیست'      => 'back:shop',
            'لیست محصولات'        => 'back:shop',
            'بازگشت'              => 'back:menu',
            'منوی اصلی'           => 'back:menu',
        ];

        foreach ( $map as $key => $btn ) {
            if ( $needle === self::normalize_text( $key ) ) {
                return $btn;
            }
        }

        // Pattern matching برای دکمه‌های دینامیک (شامل قیمت یا اطلاعات متغیر)
        // مثال: «💎 پرداخت از کیف پول — 500,000 تومان»
        if ( mb_strpos($text, 'پرداخت از کیف پول') !== false ) {
            // pid رو از state می‌خونیم (last_viewed_product)
            return 'wpay:current';
        }
        if ( mb_strpos($text, 'تأیید و پرداخت') !== false || mb_strpos($text, 'تایید و پرداخت') !== false ) {
            return 'wpay_confirm:current';
        }

        return '';
    }

    /**
     * ارسال اعلان به همه ادمین‌ها (به‌جز خود فرستنده اگه ادمین باشه)
     */
    private static function notify_admins( string $message, string $exclude_chat_id = '' ): void {
        if ( ! class_exists('GRB_Stats') ) return;
        $admins = GRB_Stats::admin_chat_ids();
        foreach ( $admins as $admin_chat_id ) {
            if ( $admin_chat_id === $exclude_chat_id ) continue;
            GRB_API::send_message( $admin_chat_id, $message );
        }
    }

    // ─── روبینو دانلودر ──────────────────────────────────────────────────

    private static function show_rubino_intro( string $chat_id ): void {
        if ( ! class_exists('GRB_Rubino') || ! GRB_Rubino::is_enabled() ) {
            GRB_API::send_message( $chat_id, "⏳ این بخش در حال حاضر در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        if ( ! GRB_Rubino::is_logged_in() ) {
            GRB_API::send_message( $chat_id, "⏳ سرویس دانلود روبینو موقتاً غیرفعال است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $quota_line = '';
        if ( class_exists('GRB_RubinoQuota') ) {
            $q = GRB_RubinoQuota::check( $chat_id );
            if ( $q['has_sub'] ) {
                $quota_line = "\n**✅ اشتراک فعال — دانلود نامحدود**";
            } else {
                $quota_line = "\n📊 دانلود امروز: {$q['today_count']} از {$q['daily_limit']} (باقی: {$q['remaining']})";
            }
        }

        $msg = "**🎬 دانلود از روبینو**\n"
             . "━━━━━━━━━━━━━━━━━━━━"
             . $quota_line
             . "\n\n"
             . "یکی از گزینه‌های زیر را انتخاب کنید:";

        $rows = [
            [
                GRB_API::inline_button('rubino:post',   '📥 دانلود پست'),
                GRB_API::inline_button('rubino:story',  '📖 دانلود استوری'),
            ],
            [ GRB_API::inline_button('rubino:status',  '📊 وضعیت سهمیه') ],
            [ GRB_API::inline_button('rubino:cancel',  '❌ انصراف') ],
        ];

        GRB_API::send_message_formatted( $chat_id, $msg, GRB_API::inline_keypad( $rows ), null );
    }

    /**
     * نمایش پیام سهمیه تمام‌شده با دکمه‌های آنلاک
     */
    private static function show_rubino_quota_exceeded( string $chat_id ): void {
        if ( ! class_exists('GRB_RubinoQuota') ) return;

        // اگر سیستم دعوت/اشتراک خاموش باشد، این تابع نباید صدا زده شود
        // چون در check() همه allowed=true هستند، اما به احتیاط:
        if ( ! GRB_RubinoQuota::invite_enabled() ) {
            GRB_API::send_message( $chat_id, "✅ روبینو دانلودر در حال حاضر برای همه کاربران رایگان و نامحدود است." );
            return;
        }

        $q       = GRB_RubinoQuota::check( $chat_id );
        $inv_avail = GRB_RubinoQuota::available_invite_unlocks( $chat_id );
        $limit   = $q['daily_limit'];
        $inv_cnt = GRB_RubinoQuota::invite_count_needed();
        $inv_day = GRB_RubinoQuota::invite_reward_days();
        $price   = number_format( GRB_RubinoQuota::sub_price() );

        $msg = "⛔ سهمیه روزانه رایگان ({$limit} دانلود) تمام شد.\n\n"
             . "🔓 برای ادامه:\n\n";

        if ( $inv_avail > 0 ) {
            $msg .= "🎁 {$inv_avail} آنلاک دعوت آماده دارید!\n";
            $msg .= "   روی «🎁 آنلاک با دعوت» بزنید.\n\n";
        } else {
            $confirmed = GRB_Referral::count_confirmed( $chat_id );
            $msg .= "👥 دعوت دوستان: {$inv_cnt} نفر → {$inv_day} روز نامحدود\n"
                  . "   ({$confirmed} نفر دعوت تأییدشده دارید)\n\n";
        }

        if ( GRB_RubinoQuota::sub_enabled() ) {
            $days = GRB_RubinoQuota::sub_days();
            $msg .= "💳 خرید اشتراک {$days} روزه: {$price} تومان\n";
        }

        $rows = [];
        if ( $inv_avail > 0 ) {
            $rows[] = [ GRB_API::inline_button('rubino:invite_unlock', '🎁 آنلاک با دعوت') ];
        }
        $rows[] = [ GRB_API::inline_button('rubino:my_invite', '🔗 دعوت دوستان') ];
        if ( GRB_RubinoQuota::sub_enabled() ) {
            $rows[] = [ GRB_API::inline_button('rubino:buy_sub', '💳 خرید اشتراک') ];
        }
        $rows[] = [ GRB_API::inline_button('rubino:cancel', '❌ انصراف') ];

        GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    /**
     * نمایش وضعیت کامل سهمیه و اشتراک
     */
    private static function show_rubino_status( string $chat_id ): void {
        if ( ! class_exists('GRB_RubinoQuota') ) {
            GRB_API::send_message( $chat_id, "⚠️ سیستم سهمیه‌بندی فعال نیست." );
            return;
        }

        $msg = GRB_RubinoQuota::status_message( $chat_id );

        $rows = [];

        // اگر سیستم دعوت/اشتراک فعال باشد، دکمه‌های مربوطه نشان داده شوند
        if ( GRB_RubinoQuota::invite_enabled() ) {
            $inv_avail = GRB_RubinoQuota::available_invite_unlocks( $chat_id );
            if ( $inv_avail > 0 ) {
                $rows[] = [ GRB_API::inline_button('rubino:invite_unlock', '🎁 آنلاک با دعوت') ];
            }
            $rows[] = [ GRB_API::inline_button('rubino:my_invite', '🔗 دعوت دوستان') ];
            if ( GRB_RubinoQuota::sub_enabled() ) {
                $rows[] = [ GRB_API::inline_button('rubino:buy_sub', '💳 خرید اشتراک') ];
            }
        }

        $rows[] = [ GRB_API::inline_button('rubino:cancel', '❌ بازگشت') ];

        GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    private static function show_rubino_post_prompt( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'awaiting_rubino_post_link' );

        $msg = "**📥 دانلود پست روبینو**\n"
             . "━━━━━━━━━━━━━━━━━━━━\n\n"
             . "لینک پست را بفرستید:\n"
             . "مثال:\n"
             . " (https://rubika.ir/post/XXXX)";

        $kb = GRB_API::chat_keypad([
            [ GRB_API::inline_button('rubino:cancel', '❌ انصراف') ],
        ]);

        GRB_API::send_message_formatted( $chat_id, $msg, null, $kb );
    }

    /* ───────── مزاحم‌یاب (بررسی شماره در تلگرام/واتساپ) ───────── */

    /** نمایش پیام درخواست شماره برای مزاحم‌یاب */
    private static function show_numlookup_prompt( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'awaiting_lookup_phone' );

        $msg = "**🔎 مزاحم‌یاب**\n"
             . "━━━━━━━━━━━━━━━━━━━━\n\n"
             . "شماره موردنظر را بفرستید تا اطلاعات زیر نمایش داده شود:\n\n"
             . "• 📡 اپراتور شماره\n"
             . "• 🚨 تعداد گزارش مزاحم از کاربران\n"
             . "• 🔗 لینک بررسی در GetContact\n\n"
             . "مثال:\n"
             . "`09123456789`  یا  `+989123456789`";

        $kb = GRB_API::chat_keypad([
            [ GRB_API::inline_button('numlookup:cancel', '❌ انصراف') ],
        ]);

        GRB_API::send_message_formatted( $chat_id, $msg, null, $kb );
    }

    /** تشخیص اپراتور از روی شماره بین‌المللی (بدون +) */
    private static function iran_operator( string $phone ): string {
        if ( strpos( $phone, '98' ) !== 0 ) return '';
        $p = substr( $phone, 2, 3 );
        $mci      = ['910','911','912','913','914','915','916','917','918','919','990','991','992','993','994'];
        $irancell = ['900','901','902','903','904','905','930','933','935','936','937','938','939','941'];
        $rightel  = ['920','921','922','923','932'];
        if ( in_array( $p, $mci,      true ) ) return 'همراه اول 📶';
        if ( in_array( $p, $irancell, true ) ) return 'ایرانسل 📶';
        if ( in_array( $p, $rightel,  true ) ) return 'رایتل 📶';
        return '';
    }

    /** جدول گزارش‌های اسپم داخلی */
    private static function spam_table(): string {
        global $wpdb; return $wpdb->prefix . 'grb_spam_numbers';
    }

    public static function maybe_install_spam_table(): void {
        if ( get_option('grb_spam_db_ready') === '1' ) return;
        global $wpdb;
        $c = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( "CREATE TABLE IF NOT EXISTS " . self::spam_table() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            phone VARCHAR(20) NOT NULL DEFAULT '',
            reporter_chat_id VARCHAR(64) NOT NULL DEFAULT '',
            spam_type VARCHAR(50) NOT NULL DEFAULT 'مزاحم',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY phone (phone),
            UNIQUE KEY one_report (phone, reporter_chat_id)
        ) $c;" );
        update_option( 'grb_spam_db_ready', '1' );
    }

    /** تعداد گزارش‌های اسپم یک شماره */
    private static function spam_report_count( string $phone ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::spam_table() . " WHERE phone=%s", $phone
        ));
    }

    /** ثبت گزارش مزاحم توسط کاربر */
    private static function spam_report_add( string $phone, string $chat_id ): bool {
        global $wpdb;
        $r = $wpdb->insert( self::spam_table(), [
            'phone'           => $phone,
            'reporter_chat_id'=> $chat_id,
            'spam_type'       => 'مزاحم',
            'created_at'      => current_time('mysql'),
        ]);
        return $r !== false;
    }

    /**
     * نرمال‌سازی شماره به فرمت بین‌المللی بدون «+» (مناسب لینک‌های t.me / wa.me).
     * اعداد فارسی/عربی به لاتین تبدیل می‌شوند، فاصله/خط‌تیره/پرانتز حذف می‌شود،
     * و شماره‌های داخلیِ ایران (۰…) به ۹۸… تبدیل می‌شوند.
     * در صورت نامعتبر بودن، رشته‌ی خالی برمی‌گرداند.
     */
    private static function normalize_phone( string $raw ): string {
        // تبدیل ارقام فارسی و عربی به لاتین
        $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
        $ar = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $en = ['0','1','2','3','4','5','6','7','8','9'];
        $s  = str_replace( $fa, $en, $raw );
        $s  = str_replace( $ar, $en, $s );

        // آیا با + شروع شده؟ (پیش‌شماره‌ی بین‌المللی)
        $has_plus = ( strpos( trim($s), '+' ) === 0 );

        // فقط رقم‌ها را نگه دار
        $digits = preg_replace( '/\D+/', '', $s );
        if ( $digits === '' ) return '';

        // حذف 00 ابتدایی (فرمت بین‌المللی جایگزین +)
        if ( strpos( $digits, '00' ) === 0 ) {
            $digits   = substr( $digits, 2 );
            $has_plus = true;
        }
        if ( $digits === '' ) return '';

        // اگر کاربر شماره را با + یا 00 وارد کرده، همان را به‌عنوان بین‌المللی می‌پذیریم
        if ( $has_plus ) {
            return ( strlen( $digits ) >= 8 && strlen( $digits ) <= 15 ) ? $digits : '';
        }

        // شماره‌ی داخلیِ ایران: 09xxxxxxxxx → 989xxxxxxxxx
        if ( strpos( $digits, '0' ) === 0 ) {
            $digits = '98' . ltrim( $digits, '0' );
        } elseif ( strlen( $digits ) === 10 && strpos( $digits, '9' ) === 0 ) {
            // 9xxxxxxxxx (بدون صفر) → 989xxxxxxxxx
            $digits = '98' . $digits;
        }

        return ( strlen( $digits ) >= 8 && strlen( $digits ) <= 15 ) ? $digits : '';
    }

    /** پردازش شماره‌ی واردشده و ارسال لینک تلگرام/واتساپ */
    /**
     * جستجوی شماره در Truecaller API
     * installationId (Bearer token) از تنظیمات grb_truecaller_token خوانده می‌شود.
     *
     * @return array{ok:bool, name:string, city:string, country:string, email:string, spam_score:int, spam_type:string, error:string}
     */
    private static function call_truecaller_api( string $phone_digits ): array {
        $token = trim( (string) get_option( 'grb_truecaller_token', '' ) );
        if ( $token === '' ) {
            return [ 'ok' => false, 'name'=>'', 'city'=>'', 'country'=>'', 'email'=>'', 'spam_score'=>0, 'spam_type'=>'', 'error' => 'توکن تنظیم نشده' ];
        }

        $country_code = 'IR';
        if ( strpos( $phone_digits, '98' ) === 0 )      $country_code = 'IR';
        elseif ( strpos( $phone_digits, '1' ) === 0 )   $country_code = 'US';
        elseif ( strpos( $phone_digits, '44' ) === 0 )  $country_code = 'GB';
        elseif ( strpos( $phone_digits, '91' ) === 0 )  $country_code = 'IN';
        elseif ( strpos( $phone_digits, '971' ) === 0 ) $country_code = 'AE';
        elseif ( strpos( $phone_digits, '90' ) === 0 )  $country_code = 'TR';

        $url = 'https://search5-noneu.truecaller.com/v2/search?' . http_build_query([
            'q'           => $phone_digits,
            'type'        => '4',
            'countryCode' => $country_code,
            'locAddr'     => '',
            'placement'   => 'SEARCHRESULTS,HISTORY,DETAILS',
            'encoding'    => 'json',
        ]);

        $res = wp_remote_get( $url, [
            'timeout' => 15,
            'headers' => [
                'content-type'    => 'application/json; charset=UTF-8',
                'accept-encoding' => 'gzip',
                'user-agent'      => 'Truecaller/11.75.5 (Android;10)',
                'Authorization'   => 'Bearer ' . $token,
            ],
        ]);

        if ( is_wp_error( $res ) ) {
            return [ 'ok'=>false, 'name'=>'', 'city'=>'', 'country'=>'', 'email'=>'', 'spam_score'=>0, 'spam_type'=>'', 'error' => $res->get_error_message() ];
        }

        $code = (int) wp_remote_retrieve_response_code( $res );
        $data = json_decode( wp_remote_retrieve_body( $res ), true );

        if ( $code !== 200 || ! is_array( $data ) ) {
            return [ 'ok'=>false, 'name'=>'', 'city'=>'', 'country'=>'', 'email'=>'', 'spam_score'=>0, 'spam_type'=>'', 'error' => 'کد HTTP: ' . $code ];
        }

        $entries = $data['data'] ?? [];
        if ( ! is_array( $entries ) || empty( $entries ) ) {
            return [ 'ok'=>false, 'name'=>'', 'city'=>'', 'country'=>'', 'email'=>'', 'spam_score'=>0, 'spam_type'=>'', 'error' => 'اطلاعاتی یافت نشد' ];
        }

        $entry      = $entries[0];
        $name       = (string) ( $entry['name'] ?? '' );
        $addresses  = $entry['addresses'] ?? [];
        $addr       = is_array($addresses) && ! empty($addresses) ? $addresses[0] : [];
        $city       = (string) ( $addr['city'] ?? '' );
        $country    = (string) ( $addr['countryCode'] ?? '' );
        $email      = '';
        foreach ( (array) ( $entry['internetAddresses'] ?? [] ) as $ia ) {
            if ( ( $ia['service'] ?? '' ) === 'email' ) { $email = (string) ( $ia['id'] ?? '' ); break; }
        }
        $spam_score = (int) ( $entry['spamInfo']['spamScore'] ?? 0 );
        $spam_type  = (string) ( $entry['spamInfo']['spamType'] ?? '' );

        return [ 'ok'=>true, 'name'=>$name, 'city'=>$city, 'country'=>$country, 'email'=>$email, 'spam_score'=>$spam_score, 'spam_type'=>$spam_type, 'error'=>'' ];
    }

    private static function handle_numlookup( string $chat_id, string $text ): void {
        GRB_Database::set_state( $chat_id, 'idle' );

        $text  = trim( (string) $text );
        $phone = self::normalize_phone( $text );

        if ( $phone === '' ) {
            GRB_API::send_message_formatted(
                $chat_id,
                "❌ شماره معتبر نیست.\nلطفاً شماره را به‌صورت صحیح وارد کنید؛ مثال:\n`09123456789`  یا  `+989123456789`",
                GRB_API::inline_keypad([
                    [ GRB_API::inline_button('m:numlookup', '🔁 تلاش دوباره') ],
                    [ GRB_API::inline_button('back:menu', '↩️ منوی اصلی') ],
                ]),
                null
            );
            return;
        }

        self::maybe_install_spam_table();

        $tg           = 'https://t.me/+' . $phone;
        $wa           = 'https://wa.me/' . $phone;
        $gc           = 'https://www.getcontact.com/en/search?phone_number=%2B' . $phone;
        $operator     = self::iran_operator( $phone );
        $report_count = self::spam_report_count( $phone );

        // نتیجه Truecaller (اختیاری — فقط اگه توکن تنظیم شده)
        $tc_info = '';
        $tc = self::call_truecaller_api( $phone );
        if ( $tc['ok'] && $tc['name'] !== '' ) {
            $tc_info .= "👤 **نام (Truecaller):** {$tc['name']}\n";
            if ( $tc['city'] )    $tc_info .= "📍 **شهر:** {$tc['city']}\n";
            if ( $tc['country'] ) $tc_info .= "🌍 **کشور:** {$tc['country']}\n";
            $sc = $tc['spam_score'];
            if ( $sc >= 70 )      $tc_info .= "🚨 **اسپم Truecaller:** {$sc}/100\n";
            elseif ( $sc >= 30 )  $tc_info .= "⚠️ **اسپم احتمالی:** {$sc}/100\n";
        }

        // وضعیت اسپم داخلی
        if ( $report_count >= 10 ) {
            $spam_status = "🚨 **مزاحم شناخته‌شده** ({$report_count} گزارش)";
        } elseif ( $report_count >= 3 ) {
            $spam_status = "⚠️ **احتمال مزاحم** ({$report_count} گزارش)";
        } elseif ( $report_count >= 1 ) {
            $spam_status = "🟡 {$report_count} گزارش مزاحم";
        } else {
            $spam_status = "✅ گزارشی ثبت نشده";
        }

        $msg = "**🔎 نتیجه‌ی بررسی شماره**\n"
             . "━━━━━━━━━━━━━━━━━━━━\n\n"
             . "📱 **شماره:** `+{$phone}`\n";
        if ( $operator ) $msg .= "📡 **اپراتور:** {$operator}\n";
        $msg .= $tc_info;
        $msg .= "\n🗂 **وضعیت مزاحم:** {$spam_status}\n";

        $report_btn  = GRB_API::inline_button( 'numlookup:report:' . $phone, '🚨 گزارش مزاحم' );
        $other_btn   = GRB_API::inline_button( 'm:numlookup', '🔎 شماره دیگر' );
        $back_btn    = GRB_API::inline_button( 'back:menu', '↩️ منوی اصلی' );

        $kb = GRB_API::inline_keypad([
            [ $report_btn ],
            [ $other_btn, $back_btn ],
        ]);

        GRB_API::send_message_formatted( $chat_id, $msg, null, null );
        GRB_API::send_quoted_links(
            $chat_id,
            [
                [ 'label' => '🔍 بررسی در GetContact', 'url' => $gc ],
                [ 'label' => '📲 صفحه تلگرام شماره',   'url' => $tg ],
                [ 'label' => '💬 صفحه واتساپ شماره',   'url' => $wa ],
            ],
            $kb,
            null,
            '',
            'برای مشاهده لینک‌ها، قندشکن را روشن کنید.'
        );
    }

    private static function handle_numlookup_report( string $chat_id, string $phone ): void {
        self::maybe_install_spam_table();
        $added = self::spam_report_add( $phone, $chat_id );
        $count = self::spam_report_count( $phone );

        if ( $added ) {
            $msg = "✅ گزارش شما برای شماره `+{$phone}` ثبت شد.\n"
                 . "مجموع گزارش‌ها: **{$count} نفر**\n\nممنون از کمک شما!";
        } else {
            $msg = "⚠️ شما قبلاً این شماره را گزارش داده‌اید.\n"
                 . "مجموع گزارش‌ها: **{$count} نفر**";
        }

        GRB_API::send_message_formatted(
            $chat_id, $msg,
            GRB_API::inline_keypad([
                [ GRB_API::inline_button('m:numlookup', '🔎 بررسی شماره دیگر') ],
                [ GRB_API::inline_button('back:menu', '↩️ منوی اصلی') ],
            ]),
            null
        );
    }

    private static function show_rubino_story_prompt( string $chat_id ): void {
        // بررسی سهمیه قبل از پرسیدن یوزرنیم
        if ( class_exists('GRB_RubinoQuota') ) {
            $quota = GRB_RubinoQuota::check( $chat_id );
            if ( empty($quota['allowed']) ) {
                self::show_rubino_quota_exceeded( $chat_id );
                return;
            }
        }

        GRB_Database::set_state( $chat_id, 'awaiting_rubino_story_username' );

        $msg = "**📖 دانلود استوری روبینو**\n"
             . "━━━━━━━━━━━━━━━━━━━━\n\n"
             . "یوزرنیم یا لینک پیج را بفرستید:\n"
             . "مثال:\n"
             . " @username\n"
             . " یا https://rubika.ir/username";

        $kb = GRB_API::chat_keypad([
            [ GRB_API::inline_button('rubino:cancel', '❌ انصراف') ],
        ]);

        GRB_API::send_message_formatted( $chat_id, $msg, null, $kb );
    }

    // ─── کمک‌رسان‌های روبینو دانلودر (چرخش بین سلف‌ها + قفل درخواست تکراری) ───

    /**
     * یک عملیات دریافت (پست/استوری) را با چرخش بین «همه‌ی سلف‌ها» اجرا می‌کند.
     * با اکانت فعالِ فعلی شروع می‌کند؛ اگر خطا داد یا چیزی پیدا نشد، سلفِ بعدی را
     * امتحان می‌کند و همین‌طور ادامه می‌دهد تا یکی موفق شود یا همه‌ی سلف‌ها تمام شوند.
     * در پایان، اکانتِ فعالِ اولیه بازگردانده می‌شود (مدیا از CDN دانلود می‌شود و به
     * نشستن همان اکانت نیازی ندارد).
     *
     * @param callable $fetch function(): array — با اکانت فعالِ جاری اجرا و آرایه‌ای با کلید ok و media برمی‌گرداند
     * @return array نتیجه‌ی موفق، یا آخرین نتیجه‌ی ناموفق
     */
    private static function rubino_try_all_selfs( callable $fetch ): array {
        if ( ! class_exists('GRB_Rubino') ) {
            return $fetch();
        }
        return GRB_Rubino::try_all_accounts( $fetch );
    }

    /** نرمال‌سازیِ لینک/ورودی برای کلیدِ قفلِ درخواست تکراری */
    private static function rubino_link_key( string $chat_id, string $input ): string {
        $norm = mb_strtolower( trim( $input ) );
        $norm = preg_replace( '~^https?://~i', '', $norm );
        $norm = rtrim( (string) $norm, '/' );
        return 'grb_rubino_inflight_' . substr( md5( $chat_id . '|' . $norm ), 0, 24 );
    }

    /**
     * تلاش برای گرفتنِ قفلِ «درخواست در حال انجام» برای یک کاربر و یک لینک.
     * @return bool true اگر قفل گرفته شد (می‌توان ادامه داد)، false اگر همین لینک از قبل در حال پردازش است
     */
    private static function rubino_acquire_lock( string $chat_id, string $input ): bool {
        $key = self::rubino_link_key( $chat_id, $input );
        if ( get_transient( $key ) ) {
            return false; // درخواست قبلیِ همین لینک هنوز در حال انجام است
        }
        // TTL ایمنی تا در صورت قطع‌شدنِ پردازش، قفل برای همیشه باقی نماند
        set_transient( $key, 1, 3 * MINUTE_IN_SECONDS );
        return true;
    }

    /** آزادسازیِ قفلِ درخواست */
    private static function rubino_release_lock( string $chat_id, string $input ): void {
        delete_transient( self::rubino_link_key( $chat_id, $input ) );
    }

    private static function handle_rubino_post( string $chat_id, string $text, string $first_name ): void {
        $text = trim( $text );

        if ( ! GRB_Rubino::looks_like_rubino_link( $text ) ) {
            GRB_API::send_message( $chat_id,
                "❌ لینک معتبر نیست.\n\n"
              . "لینک پست روبینو را بفرستید (مثل https://rubika.ir/post/XXXX)\n\n"
              . "یا «❌ انصراف» را بزنید."
            );
            return;
        }

        // ─── بررسی سهمیه دانلود ────────────────────────────────────────
        if ( class_exists('GRB_RubinoQuota') ) {
            $quota = GRB_RubinoQuota::check( $chat_id );
            if ( ! $quota['allowed'] ) {
                self::show_rubino_quota_exceeded( $chat_id );
                return;
            }
        }

        // ─── رد درخواست تکراری: همین لینک از همین کاربر در حال پردازش است ───
        if ( ! self::rubino_acquire_lock( $chat_id, $text ) ) {
            GRB_API::send_message( $chat_id,
                "⏳ درخواست قبلی شما برای همین لینک هنوز در حال انجام است.\n"
              . "لطفاً تا اتمام آن صبر کنید."
            );
            return;
        }

        try {
            GRB_API::send_message( $chat_id, "⏳ در حال دریافت پست از روبینو... لطفاً چند لحظه صبر کنید." );

            // تلاش با همه‌ی سلف‌ها: اگر سلف اول خطا داد، با سلف بعدی دوباره چک می‌شود
            $post = self::rubino_try_all_selfs( static function () use ( $text ) {
                return GRB_Rubino::get_post_by_share_link( $text );
            } );

            if ( empty( $post['ok'] ) || empty( $post['media'] ) ) {
                $err = $post['error'] ?? 'خطای نامشخص';
                GRB_API::send_message( $chat_id,
                    "❌ نتوانستم این پست را دریافت کنم.\n\n"
                  . "دلیل: {$err}\n\n"
                  . "ممکن است لینک خصوصی باشد یا منقضی شده باشد. لینک دیگری بفرستید یا «❌ انصراف» را بزنید."
                );
                self::notify_admins( "⚠️ خطای روبینو دانلودر (پست)\nکاربر: {$chat_id}\nلینک: {$text}\nخطا: {$err}", $chat_id );
                return;
            }

            $media   = $post['media'] ?? [];
            $caption = trim( (string)( $post['caption'] ?? '' ) );

            self::send_rubino_media( $chat_id, $media, $caption, 'پست', $text );
        } finally {
            // در هر صورت قفل آزاد شود تا درخواست‌های بعدیِ همین لینک ممکن باشد
            self::rubino_release_lock( $chat_id, $text );
        }
    }

    /**
     * دانلود و ارسال استوری‌های یک پیج
     */
    private static function handle_rubino_story( string $chat_id, string $text, string $first_name ): void {
        $text = trim( $text );

        if ( ! GRB_Rubino::looks_like_profile( $text ) ) {
            GRB_API::send_message( $chat_id,
                "❌ ورودی معتبر نیست.\n\n"
              . "یوزرنیم یا لینک پیج روبینو را بفرستید (مثل @username یا https://rubika.ir/username)\n\n"
              . "یا «❌ انصراف» را بزنید."
            );
            return;
        }

        // ─── بررسی سهمیه دانلود ────────────────────────────────────────
        if ( class_exists('GRB_RubinoQuota') ) {
            $quota = GRB_RubinoQuota::check( $chat_id );
            if ( ! $quota['allowed'] ) {
                self::show_rubino_quota_exceeded( $chat_id );
                return;
            }
        }

        // ─── رد درخواست تکراری: همین ورودی از همین کاربر در حال پردازش است ───
        if ( ! self::rubino_acquire_lock( $chat_id, $text ) ) {
            GRB_API::send_message( $chat_id,
                "⏳ درخواست قبلی شما برای همین لینک هنوز در حال انجام است.\n"
              . "لطفاً تا اتمام آن صبر کنید."
            );
            return;
        }

        try {
            GRB_API::send_message( $chat_id, "⏳ در حال دریافت استوری‌های این پیج... ممکن است کمی طول بکشد." );

            // تلاش با همه‌ی سلف‌ها: اگر سلف اول خطا داد، با سلف بعدی دوباره چک می‌شود
            $result = self::rubino_try_all_selfs( static function () use ( $text ) {
                return GRB_Rubino::get_stories( $text );
            } );

            if ( empty( $result['ok'] ) || empty( $result['media'] ) ) {
                $err = $result['error'] ?? 'خطای نامشخص';
                GRB_API::send_message( $chat_id,
                    "❌ نتوانستم استوری‌ها را دریافت کنم.\n\n"
                  . "دلیل: {$err}\n\n"
                  . "یوزرنیم دیگری بفرستید یا «❌ انصراف» را بزنید."
                );
                self::notify_admins( "⚠️ خطای روبینو دانلودر (استوری)\nکاربر: {$chat_id}\nورودی: {$text}\nخطا: {$err}", $chat_id );
                return;
            }

            $media = $result['media'] ?? [];
            $name  = trim( (string)( $result['name'] ?? '' ) );
            $cap   = $name ? "📖 استوری‌های پیج {$name}" : '';

            self::send_rubino_media( $chat_id, $media, $cap, 'استوری', $text );
        } finally {
            self::rubino_release_lock( $chat_id, $text );
        }
    }

    /**
     * فرستادن آرایه‌ی مدیا (مشترک بین پست و استوری)
     */
    private static function send_rubino_media( string $chat_id, array $media, string $caption, string $label, string $source_link = '' ): void {
        $total = count( $media );
        if ( $total === 0 ) {
            GRB_API::send_message( $chat_id, "❌ مدیایی برای دانلود پیدا نشد.", null, self::main_reply_keyboard( $chat_id ) );
            GRB_Database::set_state( $chat_id, 'idle' );
            return;
        }

        $sent = 0;
        $i = 0;
        foreach ( $media as $item ) {
            $i++;
            $url      = $item['url'] ?? '';
            $is_video = ( $item['type'] ?? 'image' ) === 'video';
            if ( ! $url ) continue;

            $dl = GRB_API::download_file( $url );
            if ( empty($dl['ok']) ) {
                // یک بار دیگر تلاش کن (CDN روبینو گاهی نوسانی است)
                usleep( 400000 );
                $dl = GRB_API::download_file( $url );
            }
            if ( empty($dl['ok']) ) {
                GRB_Database::log( $chat_id, 'out', 'rubino_dl_fail', [ 'url'=>$url, 'err'=>$dl['error'] ?? '' ] );
                continue;
            }

            $ext       = $is_video ? 'mp4' : ( $dl['ext'] ?? 'jpg' );
            $file_name = 'rubino_' . time() . "_{$i}." . $ext;
            $type      = $is_video ? 'Video' : 'Image';

            $cap = ( $sent === 0 && $caption !== '' ) ? $caption : '';

            $res = GRB_API::send_media_from_bytes( $chat_id, $dl['bytes'], $file_name, $type, $cap );
            if ( ! empty($res['ok']) ) {
                $sent++;
            } else {
                GRB_Database::log( $chat_id, 'out', 'rubino_send_fail', [ 'err'=>$res['error'] ?? '' ] );
            }
        }

        GRB_Database::set_state( $chat_id, 'idle' );

        $dl_type = ( $label === 'استوری' ) ? 'story' : 'post';
        if ( $sent === 0 ) {
            GRB_API::send_message( $chat_id,
                "❌ متأسفانه ارسال {$label} ناموفق بود. لطفاً بعداً دوباره تلاش کنید.",
                null, self::main_reply_keyboard( $chat_id )
            );
            // ثبت دانلود ناموفق
            if ( $source_link && class_exists('GRB_Database') ) {
                GRB_Database::log_rubino_download( $chat_id, $source_link, $dl_type, 0, 'failed' );
            }
        } else {
            $extra = ( $sent < $total ) ? "\n\n({$sent} از {$total} فایل ارسال شد)" : '';
            GRB_API::send_message( $chat_id,
                "✅ دانلود {$label} انجام شد!{$extra}",
                null, self::main_reply_keyboard( $chat_id )
            );
            // ثبت دانلود موفق
            if ( $source_link && class_exists('GRB_Database') ) {
                GRB_Database::log_rubino_download( $chat_id, $source_link, $dl_type, $sent, 'success' );
            }
        }
    }


    // ─── اینستاگرام دانلودر ──────────────────────────────────────────────────

    /**
     * نمایش منوی اصلی اینستاگرام دانلودر
     */
    private static function show_instagram_intro( string $chat_id ): void {
        if ( ! class_exists('GRB_Instagram') || ! GRB_Instagram::is_enabled() ) {
            GRB_API::send_message( $chat_id, "⏳ این بخش در حال حاضر در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        if ( ! GRB_Instagram::has_api_key() ) {
            GRB_API::send_message( $chat_id, "⏳ سرویس دانلود اینستاگرام موقتاً غیرفعال است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        // بررسی سهمیه (اگر تنظیم شده باشد از سهمیه روبینو استفاده کنه)
        if ( GRB_Instagram::use_rubino_quota() && class_exists('GRB_RubinoQuota') ) {
            $q = GRB_RubinoQuota::check( $chat_id );
            if ( ! $q['allowed'] ) {
                self::show_rubino_quota_exceeded( $chat_id );
                return;
            }
        }

        $msg = "📸 دانلود از اینستاگرام\n"
             . "━━━━━━━━━━━━━━━━━━━━\n\n"
             . "یکی از گزینه‌های زیر را انتخاب کنید:\n\n"
             . "📎 لینک → پست، ریلز\n"
             . "📖 استوری → استوری‌های فعال یک پیج\n"
             . "🏷 هایلایت → هایلایت‌های یک پیج\n"
             . "👤 پروفایل → عکس پروفایل HD";

        $rows = [
            [
                GRB_API::inline_button('instagram:link',      '📎 لینک پست / ریلز'),
                GRB_API::inline_button('instagram:story',     '📖 استوری'),
            ],
            [
                GRB_API::inline_button('instagram:highlight', '🏷 هایلایت'),
                GRB_API::inline_button('instagram:profile',   '👤 عکس پروفایل'),
            ],
            [ GRB_API::inline_button('instagram:cancel', '❌ انصراف') ],
        ];

        GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    /**
     * درخواست لینک از کاربر (پست / ریلز)
     */
    private static function instagram_prompt_link( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'awaiting_instagram_link' );
        $msg = "📎 دانلود پست یا ریلز اینستاگرام\n"
             . "━━━━━━━━━━━━━━━━━━━━\n\n"
             . "لینک پست یا ریلز را بفرستید:\n"
             . "مثال:\n"
             . " https://www.instagram.com/p/XXXXXX/\n"
             . " https://www.instagram.com/reel/XXXXXX/";
        GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad([
            [ GRB_API::inline_button('instagram:cancel', '❌ انصراف') ],
        ]), null);
    }

    /**
     * درخواست یوزرنیم برای استوری / هایلایت / پروفایل
     */
    private static function instagram_prompt_username( string $chat_id, string $mode ): void {
        $labels = [
            'story'     => ['📖 استوری', 'awaiting_instagram_story_username'],
            'highlight' => ['🏷 هایلایت', 'awaiting_instagram_highlight_username'],
            'profile'   => ['👤 عکس پروفایل', 'awaiting_instagram_profile_username'],
        ];
        [ $label, $state ] = $labels[$mode] ?? ['دانلود', 'idle'];
        GRB_Database::set_state( $chat_id, $state );
        GRB_API::send_message( $chat_id,
            "{$label} اینستاگرام\n"
          . "━━━━━━━━━━━━━━━━━━━━\n\n"
          . "یوزرنیم پیج اینستاگرام را بفرستید:\n"
          . "مثال: nationalgeographic یا @natgeo",
            GRB_API::inline_keypad([
                [ GRB_API::inline_button('instagram:cancel', '❌ انصراف') ],
            ]), null
        );
    }

    /**
     * پردازش لینک اینستاگرام (پست / ریلز)
     */
    private static function handle_instagram_link( string $chat_id, string $url ): void {
        if ( ! class_exists('GRB_Instagram') || ! GRB_Instagram::is_enabled() ) return;

        // بررسی سهمیه
        if ( GRB_Instagram::use_rubino_quota() && class_exists('GRB_RubinoQuota') ) {
            $q = GRB_RubinoQuota::check( $chat_id );
            if ( ! $q['allowed'] ) {
                self::show_rubino_quota_exceeded( $chat_id );
                return;
            }
        }

        if ( ! GRB_Instagram::looks_like_instagram_link( $url ) ) {
            GRB_API::send_message( $chat_id,
                "❌ لینک نامعتبر است.\n\nلینک باید از instagram.com باشد.\nمثال: https://www.instagram.com/p/XXXXXX/",
                GRB_API::inline_keypad([[ GRB_API::inline_button('instagram:cancel','❌ انصراف') ]]), null
            );
            return;
        }

        GRB_Database::set_state( $chat_id, 'idle' );
        GRB_API::send_message( $chat_id, "⏳ در حال دانلود از اینستاگرام... لطفاً صبر کنید." );

        $result = GRB_Instagram::download_by_url( $url );
        if ( empty($result['ok']) ) {
            GRB_API::send_message( $chat_id,
                "❌ دانلود ناموفق بود.\n\nدلیل: " . ($result['error'] ?? 'خطای نامشخص') . "\n\n"
              . "مطمئن شوید لینک معتبر است و پست عمومی باشد.",
                null, self::main_reply_keyboard($chat_id)
            );
            return;
        }

        $label = GRB_Instagram::detect_link_type($url) === 'reel' ? 'ریلز' : 'پست';
        self::send_instagram_media( $chat_id, $result['media'], "📸 {$label} اینستاگرام", $url );
    }

    /**
     * پردازش یوزرنیم برای استوری
     */
    private static function handle_instagram_story_username( string $chat_id, string $username ): void {
        if ( ! class_exists('GRB_Instagram') ) return;

        // بررسی سهمیه
        if ( GRB_Instagram::use_rubino_quota() && class_exists('GRB_RubinoQuota') ) {
            $q = GRB_RubinoQuota::check( $chat_id );
            if ( ! $q['allowed'] ) { self::show_rubino_quota_exceeded( $chat_id ); return; }
        }

        GRB_Database::set_state( $chat_id, 'idle' );
        GRB_API::send_message( $chat_id, "⏳ در حال دریافت استوری‌ها..." );

        $result = GRB_Instagram::download_stories( $username );
        if ( empty($result['ok']) ) {
            GRB_API::send_message( $chat_id,
                "❌ " . ($result['error'] ?? 'خطای نامشخص'),
                null, self::main_reply_keyboard($chat_id)
            );
            return;
        }
        $uname = ltrim( trim($username), '@' );
        self::send_instagram_media( $chat_id, $result['media'], "📖 استوری‌های @{$uname}", $username );
    }

    /**
     * پردازش یوزرنیم برای هایلایت — ابتدا لیست هایلایت‌ها را نمایش می‌دهد
     */
    private static function handle_instagram_highlight_username( string $chat_id, string $username ): void {
        if ( ! class_exists('GRB_Instagram') ) return;

        GRB_Database::set_state( $chat_id, 'idle' );
        GRB_API::send_message( $chat_id, "⏳ در حال دریافت لیست هایلایت‌ها..." );

        $result = GRB_Instagram::get_highlight_list( $username );
        if ( empty($result['ok']) ) {
            GRB_API::send_message( $chat_id,
                "❌ " . ($result['error'] ?? 'خطای نامشخص'),
                null, self::main_reply_keyboard($chat_id)
            );
            return;
        }

        $highlights = $result['highlights'];
        $uname      = ltrim( trim($username), '@' );

        // نمایش لیست هایلایت‌ها به‌صورت دکمه
        $msg  = "🏷 هایلایت‌های @{$uname}\n\nکدام هایلایت را می‌خواهید دانلود کنید؟";
        $rows = [];
        foreach ( $highlights as $h ) {
            $rows[] = [ GRB_API::inline_button( 'instagram:hl:' . $h['id'], '🏷 ' . mb_substr($h['title'],0,20) ) ];
        }
        $rows[] = [ GRB_API::inline_button('instagram:cancel', '❌ انصراف') ];

        // ذخیره یوزرنیم در transient برای مرحله بعد
        set_transient( "grb_ig_hl_user_{$chat_id}", $uname, 5 * MINUTE_IN_SECONDS );
        GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    /**
     * پردازش یوزرنیم برای عکس پروفایل
     */
    private static function handle_instagram_profile_username( string $chat_id, string $username ): void {
        if ( ! class_exists('GRB_Instagram') ) return;

        // بررسی سهمیه
        if ( GRB_Instagram::use_rubino_quota() && class_exists('GRB_RubinoQuota') ) {
            $q = GRB_RubinoQuota::check( $chat_id );
            if ( ! $q['allowed'] ) { self::show_rubino_quota_exceeded( $chat_id ); return; }
        }

        GRB_Database::set_state( $chat_id, 'idle' );
        GRB_API::send_message( $chat_id, "⏳ در حال دریافت عکس پروفایل..." );

        $result = GRB_Instagram::download_profile_pic( $username );
        if ( empty($result['ok']) ) {
            GRB_API::send_message( $chat_id,
                "❌ " . ($result['error'] ?? 'خطای نامشخص'),
                null, self::main_reply_keyboard($chat_id)
            );
            return;
        }
        $uname = ltrim( trim($username), '@' );
        self::send_instagram_media( $chat_id, $result['media'], "👤 عکس پروفایل @{$uname}", $username );
    }

    /**
     * ارسال مدیای اینستاگرام به کاربر (مشترک بین همه انواع)
     */
    private static function send_instagram_media( string $chat_id, array $media, string $caption, string $source = '' ): void {
        $total = count($media);
        if ( $total === 0 ) {
            GRB_API::send_message( $chat_id, "❌ محتوایی برای دانلود پیدا نشد.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $sent = 0;
        foreach ( $media as $i => $item ) {
            $url      = $item['url'] ?? '';
            $is_video = ( $item['type'] ?? 'image' ) === 'video';
            if ( ! $url ) continue;

            $dl = GRB_API::download_file( $url );
            if ( empty($dl['ok']) ) {
                GRB_Database::log( $chat_id, 'out', 'instagram_dl_fail', [ 'url'=>$url, 'err'=>$dl['error']??'' ] );
                continue;
            }

            $ext       = $is_video ? 'mp4' : ( $dl['ext'] ?? 'jpg' );
            $file_name = 'instagram_' . time() . '_' . ($i+1) . '.' . $ext;
            $type      = $is_video ? 'Video' : 'Image';
            $cap       = ( $sent === 0 && $caption !== '' ) ? $caption : '';

            $res = GRB_API::send_media_from_bytes( $chat_id, $dl['bytes'], $file_name, $type, $cap );
            if ( ! empty($res['ok']) ) {
                $sent++;
                // ثبت در سهمیه روبینو (هر بار ارسال = یک دانلود)
                if ( GRB_Instagram::use_rubino_quota() && class_exists('GRB_Database') ) {
                    GRB_Database::log_rubino_download( $chat_id, $source ?: 'instagram', 'instagram', 1, 'success' );
                }
            }
        }

        if ( $sent === 0 ) {
            GRB_API::send_message( $chat_id, "❌ ارسال ناموفق بود. لطفاً بعداً دوباره تلاش کنید.", null, self::main_reply_keyboard($chat_id) );
        } else {
            $extra = ( $sent < $total ) ? "\n\n({$sent} از {$total} فایل ارسال شد)" : '';
            GRB_API::send_message( $chat_id, "✅ دانلود از اینستاگرام انجام شد!{$extra}", null, self::main_reply_keyboard($chat_id) );
        }
    }


    /**
     * بررسی عضویت کاربر در کانال هنگام کلیک روی «✅ عضو شدم».
     *
     * - اگه روبینو (سلف‌بات) متصل باشه: عضویت «واقعاً» با لیست اعضای کانال چک می‌شه
     *   (sender_id کاربر = همون u0 guid که در لیست اعضا هست).
     * - اگه روبینو متصل نباشه: به تأیید دستی دو مرحله‌ای (اعتمادی) برمی‌گرده.
     */
    /**
     * عضویت کاربر در همه‌ی کانال‌ها رو دوباره چک می‌کنه (برای تشخیص ترکِ کانال).
     * @return array|null لیست کانال‌هایی که عضو نیست (خالی=عضو همه)؛ null یعنی چک ممکن نشد.
     */
    private static function recheck_membership( string $sender_id, string $chat_id = '' ): ?array {
        $channels = GRB_ChannelLock::get_channels();
        if ( empty($channels) ) return [];

        $missing   = [];
        $had_error = false;
        $resolved  = '';
        foreach ( $channels as $ch ) {
            $r = GRB_Rubino::is_member( $sender_id, $ch['username'] );
            if ( ! empty($r['ok']) ) {
                if ( empty($r['is_member']) ) {
                    $missing[] = $ch;
                } elseif ( $resolved === '' && ! empty($r['name']) ) {
                    $resolved = (string) $r['name'];
                }
            } else {
                $had_error = true;
            }
        }

        // backfill: اگر نام واقعی پیدا شد، برای کاربر ذخیره کن (برای اعضای قدیمی)
        if ( $resolved !== '' && $chat_id !== '' ) {
            GRB_Database::upsert_user( $chat_id, [ 'first_name' => mb_substr($resolved, 0, 100) ] );
        }

        // اگه حتی یک کانال با خطا چک شد، محتاطانه null برمی‌گردونیم تا کاربر بی‌دلیل قفل نشه
        return $had_error ? null : $missing;
    }

    private static function process_channel_join_check( string $chat_id, string $sender_id, string $first_name ): void {
        $channels = GRB_ChannelLock::get_channels();

        // چیزی برای چک نیست → تأیید
        if ( empty($channels) ) {
            GRB_ChannelLock::mark_user_verified( $chat_id );
            self::after_unlock_action( $chat_id, $first_name );
            return;
        }

        $can_verify = $sender_id !== ''
            && class_exists('GRB_Rubino')
            && GRB_Rubino::is_enabled()
            && GRB_Rubino::is_logged_in();

        // ─── بررسی واقعی با سلف‌بات (باید عضو همه‌ی کانال‌ها باشه) ───
        if ( $can_verify ) {
            $missing   = [];
            $had_error = false;
            $resolved  = '';   // نام واقعیِ کاربر از لیست اعضای کانال
            foreach ( $channels as $ch ) {
                $r = GRB_Rubino::is_member( $sender_id, $ch['username'] );
                if ( ! empty($r['ok']) ) {
                    if ( empty($r['is_member']) ) {
                        $missing[] = $ch;
                    } elseif ( $resolved === '' && ! empty($r['name']) ) {
                        $resolved = (string) $r['name'];
                    }
                } else {
                    $had_error = true;
                }
            }

            GRB_Database::log( $chat_id, 'in', 'chlock_verify', [
                'sender_id' => $sender_id,
                'channels'  => count($channels),
                'missing'   => count($missing),
                'had_error' => $had_error,
                'name'      => $resolved,
            ]);

            // عضو همه → تأیید
            if ( ! $had_error && empty($missing) ) {
                // اگر از مسیر کش نام نیامد، یک‌بار جستجوی زنده کن (کش را دور می‌زند)
                if ( $resolved === '' ) {
                    $resolved = GRB_Rubino::resolve_user_name( $sender_id );
                }
                // نامِ واقعی را (اگر پیدا شد) ذخیره کن تا در خوش‌آمد و همه‌جا استفاده شود
                if ( $resolved !== '' ) {
                    GRB_Database::upsert_user( $chat_id, [ 'first_name' => mb_substr($resolved, 0, 100) ] );
                    $first_name = $resolved;
                }
                GRB_ChannelLock::mark_user_verified( $chat_id );
                self::after_unlock_action( $chat_id, $first_name );
                return;
            }
            // در بعضی کانال‌ها عضو نیست → فقط همون‌ها رو نشون بده
            if ( ! empty($missing) ) {
                GRB_ChannelLock::send_not_member_message( $chat_id, $missing );
                return;
            }
            // خطای موقت در بررسی
            GRB_API::send_message( $chat_id,
                "⏳ الان نتونستم عضویتت رو بررسی کنم. چند لحظه دیگه دوباره روی «✅ عضو شدم» بزن.",
                GRB_API::inline_keypad([ [ GRB_API::inline_button('chlock:check', '✅ عضو شدم') ] ]), null
            );
            return;
        }

        // ─── fallback: تأیید دومرحله‌ای (وقتی روبینو لاگین نیست) ───
        if ( ! GRB_ChannelLock::has_first_check( $chat_id ) ) {
            GRB_ChannelLock::mark_first_check( $chat_id );
            GRB_ChannelLock::send_confirm_message( $chat_id );
            return;
        }
        GRB_ChannelLock::mark_user_verified( $chat_id );
        self::after_unlock_action( $chat_id, $first_name );
    }

    /**
     * بعد از باز شدن قفل: پیام خوش‌آمد + ادامه بر اساس دامنه‌ی قفل.
     * - دامنه‌ی 'trial' → مستقیم روند کانفیگ رایگان.
     * - دامنه‌ی 'all'   → منوی اصلی (کاربر خودش هر بخشی خواست می‌ره).
     */
    private static function after_unlock_action( string $chat_id, string $first_name ): void {
        GRB_API::send_message( $chat_id,
            "✅ عضویت شما تأیید شد!\n\nخوش آمدید 🎉",
            null, self::main_reply_keyboard( $chat_id )
        );

        if ( GRB_ChannelLock::get_scope() === 'trial' ) {
            self::handle_trial_request( $chat_id, $first_name );
        } else {
            self::show_main_menu( $chat_id, $first_name );
        }
    }


    public static function handle_update( array $update ): void {
        $upd = $update;
        if ( isset($upd['update']) && is_array($upd['update']) ) {
            $upd = $upd['update'];
        }

        // لاگِ کاملِ آپدیتِ خام فقط در «حالتِ دیباگ» (پیش‌فرض خاموش) نوشته می‌شود؛
        // چون روی هر پیام یک رکوردِ سنگین در دیتابیس می‌نویسد و در گروه‌های شلوغ
        // کندی می‌آورد. ترانزینتِ آخرین آپدیت (برای تشخیصِ زنده‌بودنِ وب‌هوک)
        // سبک است و همیشه به‌روزرسانی می‌شود.
        if ( get_option('grb_debug_log_updates', 0) ) {
            GRB_Database::log( null, 'in', 'raw_update', $upd );
        }
        set_transient('grb_last_update', $upd, HOUR_IN_SECONDS);

        $chat_id    = (string)( $upd['chat_id'] ?? $upd['new_message']['chat_id'] ?? $upd['inline_message']['chat_id'] ?? '' );
        $msg        = $upd['new_message'] ?? $upd['updated_message'] ?? $upd['inline_message'] ?? [];
        $msg        = is_array($msg) ? $msg : [];

        if ( ! $chat_id ) {
            GRB_Database::log( null, 'in', 'skip_no_chat_id', $upd );
            return;
        }

        $text       = trim( (string)( $msg['text'] ?? $upd['text'] ?? '' ) );
        $button_id  = (string)( $msg['aux_data']['button_id'] ?? $upd['aux_data']['button_id'] ?? '' );
        $sender_id  = (string)( $msg['sender_id'] ?? $upd['sender_id'] ?? '' );
        $message_id = (string)( $msg['message_id'] ?? $upd['message_id'] ?? '' );
        $first_name = trim( (string)( $msg['first_name'] ?? $msg['sender_first_name'] ?? $upd['first_name'] ?? '' ) );

        // فقط کلیک از دکمه شیشه‌ای → message_id متعلق به پیام رباته (قابل حذف)
        $edit_mid = isset($upd['inline_message']) ? $message_id : '';

        // ─── deduplication: جلوگیری از پردازش دوباره‌ی یک آپدیت تکراری ───
        // برای کلیک شیشه‌ای، یک پیام بارها کلیک می‌شه؛ پس کلید شامل button_id و پنجره کوتاه‌تره
        if ( $message_id ) {
            $is_inline_click = isset($upd['inline_message']);
            $dedup_key = 'grb_seen_' . substr( md5($message_id . '|' . $button_id), 0, 16 );
            $dedup_ttl = $is_inline_click ? 4 : 60;
            if ( get_transient($dedup_key) ) {
                GRB_Database::log( $chat_id, 'in', 'duplicate_skipped', [
                    'message_id' => $message_id,
                    'button'     => $button_id,
                ]);
                return;
            }
            set_transient( $dedup_key, 1, $dedup_ttl );
        }

        // ─── مدیریت گروه: آپدیت‌های گروه (g0) جدا از مسیر خصوصی پردازش می‌شوند ───
        if ( class_exists('GRB_GroupManage') && GRB_GroupManage::is_enabled() ) {
            if ( substr( $chat_id, 0, 2 ) === 'g0' ) {
                // نصبِ سریع: اگر گروه هنوز نصب نشده و کاربر «نصب» فرستاده، قبل از
                // هندلرهای بازی پردازش کن تا هیچ‌چیز جلوی شناساییِ «نصب» را نگیرد.
                if ( $sender_id !== '' && GRB_GroupManage::looks_like_install( $text ) && ! GRB_GroupManage::is_installed( $chat_id ) ) {
                    GRB_GroupManage::handle_group_update( $upd, $chat_id );
                    return;
                }
                // بازی‌های گروهی فقط اگر برای این گروه فعال باشند
                $games_on = ! class_exists('GRB_GroupSettings') || GRB_GroupSettings::is_on( $chat_id, 'games_enabled' );
                // بازی گروهیِ حقیقت یا جرات (شاملِ کلیکِ دکمه‌های شیشه‌ای در گروه)
                if ( $games_on && class_exists('GRB_TruthDare') && GRB_TruthDare::is_enabled() ) {
                    if ( GRB_TruthDare::handle_group( $chat_id, $sender_id, $text, $button_id, $msg, $upd ) ) {
                        return;
                    }
                }
                // بازی گروهیِ نبرد کلمات
                if ( $games_on && class_exists('GRB_WordBattle') && GRB_WordBattle::is_enabled() ) {
                    if ( GRB_WordBattle::handle_group( $chat_id, $sender_id, $text, $button_id, $msg, $upd ) ) {
                        return;
                    }
                }
                // بازی گروهیِ حدس ایموجی
                if ( $games_on && class_exists('GRB_Emoji') && GRB_Emoji::is_enabled() ) {
                    if ( GRB_Emoji::handle_group( $chat_id, $sender_id, $text, $button_id, $msg, $upd ) ) {
                        return;
                    }
                }
                if ( GRB_GroupManage::handle_group_update( $upd, $chat_id ) ) {
                    return;
                }
                // پیام گروهی که دستور/قفل نبود → نیازی به ادامه‌ی منطقِ چت خصوصی نیست
                return;
            }
            // دستور ادمینِ /gcast در چت خصوصی
            if ( $text !== '' && GRB_GroupManage::maybe_admin_command( $chat_id, $text, $sender_id ) ) {
                return;
            }
        }

        if ( ! $button_id && $text ) {
            $mapped = self::text_to_button_id( $text );
            // اگه در نگاشتِ ثابت پیدا نشد، نگاشتِ پویای حالت دکمه‌های متنی رو چک کن
            if ( ! $mapped ) $mapped = GRB_API::lookup_text_button( $chat_id, $text );
            if ( $mapped ) $button_id = $mapped;
        }

        GRB_Database::log( $chat_id, 'in', $button_id ? 'button' : 'text', [
            'text'=>$text, 'button'=>$button_id,
        ]);

        // قبل از upsert چک کن کاربر کاملاً جدید هست یا نه (برای اعلان به ادمین)
        $existing_user = GRB_Database::get_user( $chat_id );
        $is_brand_new  = ! $existing_user;

        $data_update = [
            'sender_id'   => $sender_id,
            'last_msg_id' => $message_id,
        ];
        if ( $first_name ) $data_update['first_name'] = $first_name;
        GRB_Database::upsert_user( $chat_id, $data_update );

        // یوزرنیمِ کاربر را (اگر هنوز ثبت نشده) یک‌بار پیدا و ذخیره کن
        self::ensure_username_recorded( $chat_id, $sender_id, $existing_user );

        $user = GRB_Database::get_user( $chat_id );
        if ( ! $user ) return;

        $display_name = $user->first_name ?: 'کاربر';

        // ─── نامِ واقعی را اگر نداریم، یک‌بار (با کول‌داون) از سلف‌بات بگیر ───
        // برای کاربرانی که قبلاً ثبت شده‌اند ولی نامشان «کاربر» مانده (مثلاً عضو قدیمیِ کش‌شده).
        if ( ( $user->first_name === '' || $user->first_name === null || $user->first_name === 'کاربر' )
             && $sender_id !== ''
             && class_exists('GRB_Rubino') && GRB_Rubino::is_enabled() && GRB_Rubino::is_logged_in() ) {
            $nm_cooldown = 'grb_nameres_' . substr( md5($chat_id), 0, 16 );
            if ( ! get_transient($nm_cooldown) ) {
                set_transient( $nm_cooldown, 1, 6 * HOUR_IN_SECONDS );
                $nm = GRB_Rubino::resolve_user_name( $sender_id );
                if ( $nm !== '' ) {
                    GRB_Database::upsert_user( $chat_id, [ 'first_name' => mb_substr($nm, 0, 100) ] );
                    $user->first_name = $nm;
                    $display_name     = $nm;
                }
            }
        }

        // اعلان به ادمین: کاربر جدید
        if ( $is_brand_new && get_option('grb_notify_new_user', 0) ) {
            $time    = wp_date('H:i');
            $uname   = self::resolve_user_username( $chat_id, $sender_id );
            $id_line = $uname !== '' ? $uname : 'بدون آیدی';
            self::notify_admins(
                "🆕 کاربر جدید در ربات!\n"
              . "━━━━━━━━━━━━━━━━━━━━\n"
              . "👤 نام: {$display_name}\n"
              . "🆔 آیدی: {$id_line}\n"
              . "📅 زمان: {$time}",
                $chat_id // به خود کاربر نفرست (اگه ادمین باشه)
            );
        }

        // ─── 🔒 قفل کانال (عضویت اجباری) ───────────────────────────────
        // فقط هنگام کلیک روی «دریافت تست رایگان» فعال می‌شه.
        // اگه روبینو (سلف‌بات) متصل باشه، عضویت «واقعاً» با لیست اعضای کانال
        // بررسی می‌شه؛ در غیر این صورت به تأیید دستی (اعتمادی) برمی‌گرده.
        if ( class_exists('GRB_ChannelLock') && GRB_ChannelLock::is_enabled() ) {
            $verified = GRB_ChannelLock::is_user_verified( $chat_id );

            // ─── بازبینیِ دوره‌ای: کسی که قبلاً تأیید شده ولی الان کانال رو ترک کرده ───
            if ( $verified
                 && GRB_ChannelLock::is_recheck_enabled()
                 && $sender_id !== ''
                 && class_exists('GRB_Rubino') && GRB_Rubino::is_enabled() && GRB_Rubino::is_logged_in() ) {

                $vat = GRB_ChannelLock::get_verified_at( $chat_id );
                if ( time() - $vat >= GRB_ChannelLock::get_recheck_interval() ) {
                    $missing = self::recheck_membership( $sender_id, $chat_id );
                    if ( is_array($missing) ) {
                        if ( empty($missing) ) {
                            // هنوز عضو همه‌ست → تمدیدِ تأیید
                            GRB_ChannelLock::mark_user_verified( $chat_id );
                            // نامِ تازه‌ای که شاید در recheck ذخیره شده را بازخوانی کن
                            $u2 = GRB_Database::get_user( $chat_id );
                            if ( $u2 && ! empty($u2->first_name) ) $display_name = $u2->first_name;
                        } else {
                            // کانال رو ترک کرده → تأیید پاک و پیام
                            GRB_ChannelLock::clear_user_verified( $chat_id );
                            $verified = false;
                            GRB_ChannelLock::send_left_channel_message( $chat_id, $missing );
                            if ( GRB_ChannelLock::get_scope() === 'all' ) {
                                return;
                            }
                        }
                    }
                    // اگه چک با خطا روبرو شد (null)، کاری نمی‌کنیم تا کاربر بی‌دلیل قفل نشه
                }
            }

            // تشخیص لمسِ دکمه «عضو شدم»: چون chat_keypad به‌صورت متن برمی‌گرده،
            // علاوه بر button_id، متنِ نرمال‌شده رو هم چک می‌کنیم (وگرنه دکمه کار نمی‌کرد)
            $norm_text   = self::normalize_text( $text );
            $is_join_tap = ( $button_id === 'chlock:check' )
                        || ( $norm_text !== '' && mb_strpos( $norm_text, 'عضو شدم' ) !== false );

            if ( ! $verified && $is_join_tap ) {
                self::process_channel_join_check( $chat_id, $sender_id, $first_name );
                return;
            }

            // نمایش پیام قفل برای کاربرِ تأییدنشده
            if ( ! $verified ) {
                if ( GRB_ChannelLock::get_scope() === 'all' ) {
                    // قفل سراسری: تا عضو نشه هیچ بخشی از ربات کار نمی‌کنه
                    GRB_ChannelLock::send_lock_message( $chat_id );
                    return;
                }
                // قفل فقط روی دکمه‌ی کانفیگ رایگان
                if ( $button_id === 'm:trial' ) {
                    GRB_ChannelLock::send_lock_message( $chat_id );
                    return;
                }
            }
        }

        // /admin یا /stats — فقط برای ادمین‌ها
        if ( $button_id === '__cmd_admin' || $text === '/admin' || $text === '/stats' ) {
            if ( class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                self::show_admin_panel( $chat_id );
                return;
            }
            // اگه ادمین نیست، رفتار عادی (منوی اصلی)
            self::show_main_menu( $chat_id, $display_name );
            return;
        }

        // /start با payload رفرال
        // ─── 🎭 چت ناشناس: اگر کاربر در گفتگو/ویزارد ناشناس است، اینجا مصرف می‌شود ───
        if ( class_exists('GRB_AnonChat') && GRB_AnonChat::is_enabled() ) {
            if ( GRB_AnonChat::maybe_handle( $chat_id, $text, $button_id, $msg, $upd, $user, $display_name ) ) {
                return;
            }
        }

        // ─── 🎭 بازی مافیا: اگر کاربر در لابی/بازیِ مافیا است، اینجا مصرف می‌شود ───
        if ( class_exists('GRB_Mafia') && GRB_Mafia::is_enabled() ) {
            if ( GRB_Mafia::maybe_handle( $chat_id, $text, $button_id, $msg, $upd, $user, $display_name ) ) {
                return;
            }
        }

        // ─── 🕵️ بازی جاسوس: اگر کاربر در لابی/بازیِ جاسوس است، اینجا مصرف می‌شود ───
        if ( class_exists('GRB_Spy') && GRB_Spy::is_enabled() ) {
            if ( GRB_Spy::maybe_handle( $chat_id, $text, $button_id, $msg, $upd, $user, $display_name ) ) {
                return;
            }
        }

        // ─── ⚔️ بازی نبرد کلمات: اگر کاربر در لابی/بازیِ نبرد است، اینجا مصرف می‌شود ───
        if ( class_exists('GRB_WordBattle') && GRB_WordBattle::is_enabled() ) {
            if ( GRB_WordBattle::maybe_handle( $chat_id, $text, $button_id, $msg, $upd, $user, $display_name ) ) {
                return;
            }
        }

        // ─── 🎮 بازی حدس ایموجی: اگر کاربر در منو/بازیِ ایموجی است، اینجا مصرف می‌شود ───
        if ( class_exists('GRB_Emoji') && GRB_Emoji::is_enabled() ) {
            if ( GRB_Emoji::maybe_handle( $chat_id, $text, $button_id, $msg, $upd, $user, $display_name ) ) {
                return;
            }
        }

        // ─── 🧠 بازی کویز: اگر کاربر در لابی/بازیِ کویز است، اینجا مصرف می‌شود ───
        if ( class_exists('GRB_Quiz') && GRB_Quiz::is_enabled() ) {
            if ( GRB_Quiz::maybe_handle( $chat_id, $text, $button_id, $msg, $upd, $user, $display_name ) ) {
                return;
            }
        }

        // ─── 🧠 بازی ۲۰ سوالی: اگر کاربر در منو/لابی/بازیِ ۲۰ سوالی است، اینجا مصرف می‌شود ───
        if ( class_exists('GRB_Twenty') && GRB_Twenty::is_enabled() ) {
            if ( GRB_Twenty::maybe_handle( $chat_id, $text, $button_id, $msg, $upd, $user, $display_name ) ) {
                return;
            }
        }

        // ─── 🎩 شعبده‌ی ذهن‌خوانی: بازیِ تک‌نفره‌ی دکمه‌ای ───
        if ( class_exists('GRB_Magic') && GRB_Magic::is_enabled() ) {
            if ( GRB_Magic::maybe_handle( $chat_id, $text, $button_id, $msg, $upd, $user, $display_name ) ) {
                return;
            }
        }

        // ─── 🎲 جرات و حقیقت (نسخهٔ داخلِ ربات): تک‌نفره ───
        if ( class_exists('GRB_TruthDare') && GRB_TruthDare::is_enabled() ) {
            if ( GRB_TruthDare::maybe_handle( $chat_id, $text, $button_id, $msg, $upd, $user, $display_name ) ) {
                return;
            }
        }

        // ─── 🎮 اسم فامیل: آخر از همهٔ بازی‌ها بررسی می‌شود تا برچسب‌های عمومیِ
        //     آن (مثل «با ربات»/«حریف تصادفی») کلیکِ بازی‌های دیگر را نقاپد ───
        if ( class_exists('GRB_Games') && GRB_Games::is_enabled() ) {
            if ( GRB_Games::maybe_handle( $chat_id, $text, $button_id, $msg, $upd, $user, $display_name ) ) {
                return;
            }
        }

        // ─── /coupon CODE — اعمال کد تخفیف ───
        if ( strpos($text, '/coupon') === 0 ) {
            $code = trim( substr($text, 7) );  // بعد از /coupon
            self::handle_coupon_command( $chat_id, $code, $display_name );
            return;
        }

        // ─── /uncoupon — حذف کد تخفیف ───
        if ( $text === '/uncoupon' ) {
            self::handle_uncoupon_command( $chat_id );
            return;
        }

        if ( $button_id === '__cmd_start' || strpos($text, '/start') === 0 ) {
            // ۱) ابتدا سعی کن payload رفرال رو از /start بگیری
            //    (روبیکا فعلاً پشتیبانی نمی‌کنه ولی برای آینده باقی می‌مونه)
            if ( class_exists('GRB_Referral') && GRB_Referral::is_enabled() ) {
                $code = GRB_Referral::parse_start_payload( $text );
                if ( $code && ! GRB_Referral::user_has_referrer( $chat_id ) ) {
                    $result = GRB_Referral::register_invite_by_code( $code, $chat_id, $display_name );
                    if ( ! empty($result['success']) ) {
                        GRB_API::send_message( $chat_id,
                            "🎉 به ربات خوش آمدید!\n\n"
                          . "شما از طریق دعوت یکی از دوستان وارد شده‌اید. "
                          . "برای فعال‌سازی دعوت او، کافیست یک کانفیگ تست رایگان دریافت کنید 🧪"
                        );
                        GRB_Database::set_state( $chat_id, 'idle' );
                        self::show_main_menu( $chat_id, $display_name );
                        return;
                    }
                }
            }

            GRB_Database::set_state( $chat_id, 'idle' );

            // ۲) چک کن کاربر تازه‌ست (هیچ سفارش/تست/رفرالی نداره)
            $is_new_user = self::is_new_user( $chat_id );

            if ( $is_new_user && class_exists('GRB_Referral') && GRB_Referral::is_enabled() ) {
                // برای کاربر تازه، اول می‌پرسیم کد دعوت داره یا نه
                self::ask_about_invite_code( $chat_id, $display_name );
                return;
            }

            self::show_main_menu( $chat_id, $display_name );
            return;
        }

        if ( $button_id ) {
            // دکمه‌ی لینک در حالت متنی: URL رو به‌صورت پیام قابل‌کلیک می‌فرستیم
            if ( strpos( $button_id, '__link:' ) === 0 ) {
                $url = substr( $button_id, 7 );
                if ( $url !== '' ) GRB_API::send_message( $chat_id, "🔗 {$url}" );
                return;
            }
            self::handle_button( $user, $button_id, $display_name, $edit_mid );
            return;
        }

        // ─── چک عکس قبل از هر چیز دیگه ───
        // اگه کاربر در حالت awaiting_manual_receipt هست و عکس فرستاده،
        // باید قبل از چک text === '' این رو پردازش کنیم
        // (چون پیام عکس بدون caption، text خالی داره و بقیه‌ی منطق skip میشه)
        $msg_state = $user->state ?: 'idle';

        // ─── ورودیِ متنیِ پنلِ مدیریت گروه (چت خصوصی؛ شامل تصویر خوش‌آمد) ───
        if ( strpos( $msg_state, 'gpin:' ) === 0 && class_exists('GRB_GroupPanel') ) {
            GRB_GroupPanel::handle_input( $chat_id, (string) ( $user->sender_id ?? '' ), $text, $msg, $upd );
            return;
        }

        // ─── ورودیِ پنلِ کانال (شامل متن، رسانه و فوروارد) ───
        if ( strpos( $msg_state, 'chin:' ) === 0 && class_exists('GRB_ChannelPanel') ) {
            GRB_ChannelPanel::handle_input( $chat_id, (string) ( $user->sender_id ?? '' ), $text, $msg, $upd );
            return;
        }

        if ( $msg_state === 'awaiting_manual_receipt' ) {
            // بسته به نسخه‌ی Rubika API، file_inline ممکنه در محل‌های مختلف باشه
            $file_inline = $msg['file_inline']
                ?? $upd['file_inline']
                ?? $msg['file']
                ?? $upd['file']
                ?? null;

            // log برای دیباگ
            GRB_Database::log( $chat_id, 'in', 'photo_check', [
                'has_file_inline' => ! empty($file_inline),
                'file_inline_keys' => is_array($file_inline) ? array_keys($file_inline) : null,
                'msg_keys' => is_array($msg) ? array_keys($msg) : null,
            ]);

            if ( is_array($file_inline) && ! empty($file_inline['file_id']) ) {
                $data = GRB_Database::get_state_data( $user );
                $product_id = (int)( $data['manual_product_id'] ?? 0 );
                if ( ! $product_id ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    self::show_main_menu( $chat_id, $display_name );
                    return;
                }
                $file_id = (string) $file_inline['file_id'];
                $caption = trim( (string)( $msg['text'] ?? '' ) );
                self::handle_receipt_photo_submission( $chat_id, $file_id, $caption, $display_name, $product_id, $message_id );
                return;
            }
        }

        // عکس رسیدِ شارژ کیف پول (کارت‌به‌کارت)
        if ( $msg_state === 'awaiting_wallet_receipt' ) {
            $file_inline = $msg['file_inline'] ?? $upd['file_inline'] ?? $msg['file'] ?? $upd['file'] ?? null;
            if ( is_array($file_inline) && ! empty($file_inline['file_id']) ) {
                $data   = GRB_Database::get_state_data( $user );
                $amount = (int)( $data['wallet_topup_amount'] ?? 0 );
                $file_id = (string) $file_inline['file_id'];
                $caption = trim( (string)( $msg['text'] ?? '' ) );
                self::handle_wallet_receipt( $chat_id, $amount, $display_name, $file_id, $caption, $message_id );
                return;
            }
        }

        // عکس رسید خرید اشتراک هوش مصنوعی (کارت‌به‌کارت)
        if ( $msg_state === 'awaiting_ai_receipt' ) {
            $file_inline = $msg['file_inline'] ?? $upd['file_inline'] ?? $msg['file'] ?? $upd['file'] ?? null;
            if ( is_array($file_inline) && ! empty($file_inline['file_id']) ) {
                $data    = GRB_Database::get_state_data( $user );
                $file_id = (string) $file_inline['file_id'];
                $caption = trim( (string)( $msg['text'] ?? '' ) );
                self::handle_ai_card_receipt( $chat_id, $display_name, $file_id, $caption, $data, $message_id );
                return;
            }
        }

        // عکس برای پیام همگانی/تکی ادمین (ممکن است کپشن داشته باشد یا نه)
        if ( ( $msg_state === 'admin_broadcast_text' || $msg_state === 'admin_single_text' )
             && class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
            $file_inline = $msg['file_inline'] ?? $upd['file_inline'] ?? $msg['file'] ?? $upd['file'] ?? null;
            if ( is_array($file_inline) && ! empty($file_inline['file_id']) ) {
                $file_id = (string) $file_inline['file_id'];
                $caption = trim( (string)( $msg['text'] ?? '' ) );
                if ( $msg_state === 'admin_broadcast_text' ) {
                    self::admin_process_broadcast_text( $chat_id, $caption, $file_id );
                } else {
                    self::admin_process_single_text( $chat_id, $caption, $file_id );
                }
                return;
            }
        }

        // عکس در حالت‌های پشتیبانی (کاربر یا ادمین می‌توانند عکس بفرستند)
        if ( in_array( $msg_state, [ 'support_typing', 'support_replying', 'support_admin_reply' ], true )
             && class_exists('GRB_Support') ) {
            $file_inline = $msg['file_inline'] ?? $upd['file_inline'] ?? $msg['file'] ?? $upd['file'] ?? null;
            if ( is_array($file_inline) && ! empty($file_inline['file_id']) ) {
                $file_id = (string) $file_inline['file_id'];
                $caption = trim( (string)( $msg['text'] ?? '' ) );

                if ( $msg_state === 'support_typing' ) {
                    GRB_Support::handle_user_message( $chat_id, $display_name, $caption, $file_id );
                } elseif ( $msg_state === 'support_replying' ) {
                    $s_data    = GRB_Database::get_state_data( $user );
                    $ticket_id = (int) ( $s_data['ticket_id'] ?? 0 );
                    if ( $ticket_id ) {
                        GRB_Support::handle_user_reply( $chat_id, $display_name, $caption, $ticket_id, $file_id );
                    } else {
                        GRB_Database::set_state( $chat_id, 'idle' );
                    }
                } else { // support_admin_reply
                    $s_data    = GRB_Database::get_state_data( $user );
                    $ticket_id = (int) ( $s_data['ticket_id'] ?? 0 );
                    if ( $ticket_id && class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                        GRB_Support::admin_handle_reply( $chat_id, $caption, $ticket_id, $file_id );
                    } else {
                        GRB_Database::set_state( $chat_id, 'idle' );
                    }
                }
                return;
            }
        }

        if ( $text !== '' ) {
            $state = $user->state ?: 'idle';

            // ─── حالت‌های ارسال پیام ادمین ───
            // فقط ادمین می‌تونه این state ها رو داشته باشه ولی برای امنیت چک می‌کنیم
            if ( $state === 'admin_reject_reason' ) {
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    $data = GRB_Database::get_state_data( $user );
                    $pid  = (int) ( $data['reject_payment_id'] ?? 0 );
                    if ( $pid > 0 ) {
                        self::admin_manual_reject_finalize( $chat_id, $pid, $text );
                    } else {
                        GRB_Database::set_state( $chat_id, 'idle' );
                        self::show_main_menu( $chat_id, $display_name );
                    }
                } else {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    self::show_main_menu( $chat_id, $display_name );
                }
                return;
            }
            if ( $state === 'admin_broadcast_text' ) {
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    self::admin_process_broadcast_text( $chat_id, $text );
                } else {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    self::show_main_menu( $chat_id, $display_name );
                }
                return;
            }
            if ( $state === 'admin_single_target' ) {
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    self::admin_process_single_target( $chat_id, $text );
                } else {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    self::show_main_menu( $chat_id, $display_name );
                }
                return;
            }
            if ( $state === 'admin_find_user' ) {
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    self::admin_process_find_user( $chat_id, $text );
                } else {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    self::show_main_menu( $chat_id, $display_name );
                }
                return;
            }
            if ( $state === 'admin_charge_find' ) {
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    self::admin_charge_find_user( $chat_id, $text );
                } else {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    self::show_main_menu( $chat_id, $display_name );
                }
                return;
            }
            if ( $state === 'admin_charge_amount' ) {
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    self::admin_charge_apply( $chat_id, $text );
                } else {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    self::show_main_menu( $chat_id, $display_name );
                }
                return;
            }
            if ( $state === 'admin_single_text' ) {
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    self::admin_process_single_text( $chat_id, $text );
                } else {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    self::show_main_menu( $chat_id, $display_name );
                }
                return;
            }
            // در حالت admin_send_confirm، فقط دکمه‌ها کار می‌کنن
            // متن آزاد رو نادیده بگیر و یادآوری کن
            if ( $state === 'admin_send_confirm' ) {
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    GRB_API::send_message( $chat_id,
                        "⚠️ لطفاً روی یکی از دکمه‌های «✅ ارسال» یا «❌ لغو» بزنید.",
                        null, self::admin_confirm_keyboard()
                    );
                } else {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    self::show_main_menu( $chat_id, $display_name );
                }
                return;
            }

            // اگه منتظر کد تخفیف هستیم
            if ( $state === 'awaiting_coupon_code' ) {
                $state_data = GRB_Database::get_state_data( $user );
                $pid = (int) ( $state_data['product_id'] ?? 0 );
                GRB_Database::set_state( $chat_id, '' );
                self::handle_coupon_command( $chat_id, $text, $display_name, $pid );
                return;
            }

            // اگه منتظر کد دعوت هستیم
            if ( $state === 'awaiting_invite_code' ) {
                self::process_invite_code( $chat_id, $text, $display_name );
                return;
            }

            // مزاحم‌یاب — منتظر شماره تلفن
            if ( $state === 'awaiting_lookup_phone' ) {
                self::handle_numlookup( $chat_id, $text );
                return;
            }

            // گفتگو با هوش مصنوعی
            if ( $state === 'ai_chat' ) {
                if ( $text === '🚪 پایان گفتگو' || $text === 'پایان گفتگو' || $text === '❌ انصراف' ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    GRB_API::send_message( $chat_id, "✅ گفتگو با هوش مصنوعی پایان یافت.", null, self::main_reply_keyboard($chat_id) );
                    return;
                }
                self::ai_handle_message( $chat_id, $text );
                return;
            }

            // اگه منتظر مبلغ شارژ کیف پول هستیم
            if ( $state === 'awaiting_wallet_amount' ) {
                self::handle_wallet_amount_input( $chat_id, $text, $display_name );
                return;
            }

            // اگه منتظر رسیدِ کارت‌به‌کارتِ شارژ کیف پول هستیم (متن — بدون عکس)
            if ( $state === 'awaiting_wallet_receipt' ) {
                if ( $text === '❌ انصراف' || $text === 'انصراف' || $text === '❌ انصراف از کارت‌به‌کارت' ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    self::show_main_menu( $chat_id, $display_name );
                    return;
                }
                $data   = GRB_Database::get_state_data( $user );
                $amount = (int)( $data['wallet_topup_amount'] ?? 0 );
                self::handle_wallet_receipt( $chat_id, $amount, $display_name, '', $text, $message_id );
                return;
            }

            // اگه منتظر تعداد خرید عمده هستیم
            if ( $state === 'awaiting_bulk_quantity' ) {
                self::handle_bulk_quantity_input( $chat_id, $text, $display_name );
                return;
            }

            // اگه منتظر لینک پست روبینو هستیم
            if ( $state === 'awaiting_rubino_post_link' || $state === 'awaiting_rubino_link' ) {
                if ( $text === '❌ انصراف' || $text === 'انصراف' ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    GRB_API::send_message( $chat_id, "✓ لغو شد.", null, self::main_reply_keyboard( $chat_id ) );
                    return;
                }
                self::handle_rubino_post( $chat_id, $text, $display_name );
                return;
            }

            // اگه منتظر یوزرنیم پیج برای استوری روبینو هستیم
            if ( $state === 'awaiting_rubino_story_username' ) {
                if ( $text === '❌ انصراف' || $text === 'انصراف' ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    GRB_API::send_message( $chat_id, "✓ لغو شد.", null, self::main_reply_keyboard( $chat_id ) );
                    return;
                }
                self::handle_rubino_story( $chat_id, $text, $display_name );
                return;
            }

            // auto-detect لینک پست روبینو در هر صفحه‌ای
            if ( class_exists('GRB_Rubino') && GRB_Rubino::is_enabled() && GRB_Rubino::is_logged_in()
                 && GRB_Rubino::looks_like_rubino_link( $text ) ) {
                self::handle_rubino_post( $chat_id, $text, $display_name );
                return;
            }

            // auto-detect لینک پروفایل/پیج روبیکا → دانلود استوری
            // مثال: https://rubika.ir/page/Sos6769an یا https://rubika.ir/username
            if ( class_exists('GRB_Rubino') && GRB_Rubino::is_enabled() && GRB_Rubino::is_logged_in()
                 && stripos( $text, 'rubika.ir/' ) !== false
                 && GRB_Rubino::looks_like_profile( $text ) ) {
                self::handle_rubino_story( $chat_id, $text, $display_name );
                return;
            }

            // ─── اینستاگرام دانلودر ───
            if ( $state === 'awaiting_instagram_link' ) {
                if ( $text === '❌ انصراف' || $text === 'انصراف' ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    GRB_API::send_message( $chat_id, "✓ لغو شد.", null, self::main_reply_keyboard($chat_id) );
                    return;
                }
                self::handle_instagram_link( $chat_id, $text );
                return;
            }
            if ( $state === 'awaiting_instagram_story_username' ) {
                if ( $text === '❌ انصراف' || $text === 'انصراف' ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    GRB_API::send_message( $chat_id, "✓ لغو شد.", null, self::main_reply_keyboard($chat_id) );
                    return;
                }
                self::handle_instagram_story_username( $chat_id, $text );
                return;
            }
            if ( $state === 'awaiting_instagram_highlight_username' ) {
                if ( $text === '❌ انصراف' || $text === 'انصراف' ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    GRB_API::send_message( $chat_id, "✓ لغو شد.", null, self::main_reply_keyboard($chat_id) );
                    return;
                }
                self::handle_instagram_highlight_username( $chat_id, $text );
                return;
            }
            if ( $state === 'awaiting_instagram_profile_username' ) {
                if ( $text === '❌ انصراف' || $text === 'انصراف' ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    GRB_API::send_message( $chat_id, "✓ لغو شد.", null, self::main_reply_keyboard($chat_id) );
                    return;
                }
                self::handle_instagram_profile_username( $chat_id, $text );
                return;
            }

            // auto-detect لینک اینستاگرام در هر صفحه‌ای
            if ( class_exists('GRB_Instagram') && GRB_Instagram::is_enabled()
                 && GRB_Instagram::looks_like_instagram_link( $text ) ) {
                self::handle_instagram_link( $chat_id, $text );
                return;
            }

            // ─── مراحل رفع تعلیق ───
            if ( $state === 'unsus_phone' )    { self::unsuspend_step_phone( $chat_id, $text ); return; }
            if ( $state === 'unsus_username' ) { self::unsuspend_step_username( $chat_id, $text ); return; }
            if ( $state === 'unsus_date' )     { self::unsuspend_step_date( $chat_id, $text ); return; }
            if ( $state === 'unsus_reason' )   { self::unsuspend_step_reason( $chat_id, $text ); return; }
            if ( $state === 'unsus_contact' )  { self::unsuspend_step_contact( $chat_id, $text, $display_name ); return; }

            // ─── شماره مجازی ───
            if ( $state === 'vnum_contact' )   { self::vnumber_step_contact( $chat_id, $text, $display_name ); return; }

            if ( $state === 'svc_link' && class_exists('GRB_Services') ) { GRB_Services::handle_link_input( $chat_id, $text, $display_name ); return; }
            if ( $state === 'svc_qty'  && class_exists('GRB_Services') ) { GRB_Services::handle_qty_input( $chat_id, $text, $display_name ); return; }

            // ─── حالت‌های پشتیبانی ───
            if ( $state === 'support_typing' ) {
                if ( class_exists('GRB_Support') ) {
                    GRB_Support::handle_user_message( $chat_id, $display_name, $text );
                } else {
                    GRB_Database::set_state( $chat_id, 'idle' );
                }
                return;
            }
            if ( $state === 'support_replying' ) {
                $s_data    = GRB_Database::get_state_data( $user );
                $ticket_id = (int) ( $s_data['ticket_id'] ?? 0 );
                if ( $ticket_id && class_exists('GRB_Support') ) {
                    GRB_Support::handle_user_reply( $chat_id, $display_name, $text, $ticket_id );
                } else {
                    GRB_Database::set_state( $chat_id, 'idle' );
                }
                return;
            }
            if ( $state === 'support_admin_reply' ) {
                $s_data    = GRB_Database::get_state_data( $user );
                $ticket_id = (int) ( $s_data['ticket_id'] ?? 0 );
                if ( $ticket_id && class_exists('GRB_Support') && class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    GRB_Support::admin_handle_reply( $chat_id, $text, $ticket_id );
                } else {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    self::show_main_menu( $chat_id, $display_name );
                }
                return;
            }

            // اگه منتظر رسید کارت‌به‌کارت هستیم
            if ( $state === 'awaiting_manual_receipt' ) {
                if ( $text === '❌ انصراف از کارت‌به‌کارت' ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    GRB_API::send_message( $chat_id, "✓ کارت‌به‌کارت لغو شد.", null, self::main_reply_keyboard() );
                    return;
                }
                $data = GRB_Database::get_state_data( $user );
                $product_id = (int)( $data['manual_product_id'] ?? 0 );
                if ( ! $product_id ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    self::show_main_menu( $chat_id, $display_name );
                    return;
                }

                // ─── بررسی اینکه کاربر عکس فرستاده یا متن ───
                // در روبیکا، پیام عکس داخل file_inline قرار می‌گیره
                $file_inline = $msg['file_inline'] ?? $upd['file_inline'] ?? null;
                if ( is_array($file_inline) && ! empty($file_inline['file_id']) ) {
                    $file_id = (string) $file_inline['file_id'];
                    $caption = trim( (string)( $msg['text'] ?? '' ) );
                    self::handle_receipt_photo_submission( $chat_id, $file_id, $caption, $display_name, $product_id );
                    return;
                }

                self::handle_receipt_submission( $chat_id, $text, $display_name, $product_id );
                return;
            }

            // اگه منتظر رسید اشتراک هوش مصنوعی (کارت‌به‌کارت) هستیم
            if ( $state === 'awaiting_ai_receipt' ) {
                if ( $text === '❌ انصراف از کارت‌به‌کارت' ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    GRB_API::send_message( $chat_id, "✓ کارت‌به‌کارت لغو شد.", null, self::main_reply_keyboard($chat_id) );
                    return;
                }
                $data = GRB_Database::get_state_data( $user );
                $file_inline = $msg['file_inline'] ?? $upd['file_inline'] ?? null;
                if ( is_array($file_inline) && ! empty($file_inline['file_id']) ) {
                    $file_id = (string) $file_inline['file_id'];
                    $caption = trim( (string)( $msg['text'] ?? '' ) );
                    self::handle_ai_card_receipt( $chat_id, $display_name, $file_id, $caption, $data, $message_id );
                    return;
                }
                // متن رسید (بدون عکس)
                self::handle_ai_card_receipt( $chat_id, $display_name, '', $text, $data, '' );
                return;
            }

            // اگه کاربر تازه و در حالت انتخاب «کد دعوت دارم/ندارم»
            if ( $state === 'awaiting_invite_choice' ) {
                // اگه متن داره و شبیه کد دعوت هست، خودکار پردازش کن
                $detected = self::detect_invite_code_in_text( $text );
                if ( $detected ) {
                    self::process_invite_code( $chat_id, $detected, $display_name );
                    return;
                }
                // وگرنه برو منوی اصلی
                GRB_Database::set_state( $chat_id, 'idle' );
                self::show_main_menu( $chat_id, $display_name );
                return;
            }

            $data = GRB_Database::get_state_data( $user );

            // تطبیق دقیق برچسب دکمه‌ی سرویس (پشتیبان اگر کلیک به‌صورت متن برسد)
            $label_map = isset($data['shop_label_map']) && is_array($data['shop_label_map']) ? $data['shop_label_map'] : [];
            $norm_text = self::normalize_text( $text );
            if ( $norm_text !== '' && isset($label_map[$norm_text]) && $label_map[$norm_text] ) {
                self::show_product_detail( $chat_id, (int)$label_map[$norm_text], $display_name );
                return;
            }

            $digit_text = self::normalize_digits( $text );
            if ( ctype_digit($digit_text) ) {
                $map  = isset($data['shop_idx_map']) && is_array($data['shop_idx_map']) ? $data['shop_idx_map'] : [];
                $idx  = (int) $digit_text;
                if ( isset($map[$idx]) && $map[$idx] ) {
                    self::show_product_detail( $chat_id, (int)$map[$idx], $display_name );
                    return;
                }
            }

            if ( mb_strpos($text, 'تومان') !== false ) {
                $product = self::find_product_by_label( $text );
                if ( $product ) {
                    self::show_product_detail( $chat_id, (int)$product->id, $display_name );
                    return;
                }
            }

            // ─── auto-detect کد دعوت در متن آزاد (گزینه ۳) ───
            // اگه کاربر تازه‌ست و متنی شامل کد دعوت فرستاد
            // (مثلاً متن تبلیغاتی فوروارد شده)، خودکار ثبت کن
            if ( class_exists('GRB_Referral')
                 && GRB_Referral::is_enabled()
                 && ! GRB_Referral::user_has_referrer( $chat_id )
                 && self::is_new_user( $chat_id ) ) {
                $detected = self::detect_invite_code_in_text( $text );
                if ( $detected ) {
                    self::process_invite_code( $chat_id, $detected, $display_name );
                    return;
                }
            }

            // ─── ورودیِ ناشناخته ───
            // قبلاً هر متنِ بی‌ربط کاربر را به منوی اصلی برمی‌گرداند (ریستِ ناخواسته).
            // حالا فقط کاربرِ کاملاً تازه به منوی اصلی هدایت می‌شود؛ بقیه در همان صفحه می‌مانند
            // و بازگشت به منوی اصلی فقط با دکمهٔ «🏠 منوی اصلی» یا /start انجام می‌شود.
            if ( $is_brand_new ) {
                self::show_main_menu( $chat_id, $display_name );
            } else {
                GRB_API::send_message_custom( $chat_id,
                    "🤔 متوجهِ پیامت نشدم.\n"
                  . "از دکمه‌های همین صفحه استفاده کن. برای بازگشت به منوی اصلی «🏠 منوی اصلی» را بزن یا /start بفرست."
                );
            }
        }
    }

    /**
     * پردازش کد دعوتی که کاربر وارد کرده
     */
    private static function process_invite_code( string $chat_id, string $input, string $display_name ): void {
        // اول سعی کن کد رو از متن آزاد (شاید کاربر کل پیام تبلیغاتی رو فرستاده) استخراج کن
        $code = self::detect_invite_code_in_text( $input );
        if ( ! $code ) {
            // وگرنه فرض کن خود متن کد است — normalize کن
            $code = strtoupper( preg_replace('/[^A-Z0-9]/i', '', $input) );
        }

        // پاک کردن state
        GRB_Database::set_state( $chat_id, 'idle' );

        if ( strlen($code) < 4 || strlen($code) > 12 ) {
            GRB_API::send_message( $chat_id,
                "❌ کد دعوت نامعتبر است\n\nکد دعوت باید بین ۴ تا ۱۲ کاراکتر باشد.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        if ( ! class_exists('GRB_Referral') || ! GRB_Referral::is_enabled() ) {
            self::show_main_menu( $chat_id, $display_name );
            return;
        }

        // چک کن قبلاً ثبت نکرده باشه
        if ( GRB_Referral::user_has_referrer( $chat_id ) ) {
            GRB_API::send_message( $chat_id,
                "ℹ️ شما قبلاً یک کد دعوت ثبت کرده‌اید و نمی‌توانید مجدداً ثبت کنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        // پیدا کردن دعوت‌کننده
        $referrer_id = GRB_Referral::find_user_by_code( $code );

        if ( ! $referrer_id ) {
            GRB_API::send_message( $chat_id,
                "❌ کد دعوت یافت نشد\n\n"
              . "کد {$code} معتبر نیست. لطفاً مطمئن شوید کد رو درست وارد کرده‌اید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        if ( $referrer_id === $chat_id ) {
            GRB_API::send_message( $chat_id,
                "❌ نمی‌توانید کد دعوت خود را وارد کنید!",
                null, self::main_reply_keyboard()
            );
            return;
        }

        // ثبت دعوت
        $result = GRB_Referral::register_invite( $referrer_id, $chat_id, $display_name );

        if ( ! empty($result['success']) ) {
            GRB_API::send_message( $chat_id,
                "✅ کد دعوت با موفقیت ثبت شد!\n\n"
              . "🎁 دوست شما در صورت دریافت کانفیگ تست شما، به جایزه‌اش نزدیک‌تر می‌شود.\n\n"
              . "💡 برای فعال‌سازی دعوت او، حالا روی 🧪 کانفیگ رایگان بزنید.",
                null, self::main_reply_keyboard()
            );
        } else {
            $msg = "❌ خطا در ثبت کد دعوت.";
            if ( ($result['message'] ?? '') === 'already_invited' ) {
                $msg = "ℹ️ شما قبلاً کد دعوت دیگری ثبت کرده‌اید.";
            }
            GRB_API::send_message( $chat_id, $msg, null, self::main_reply_keyboard() );
        }
    }

    private static function handle_button( object $user, string $button_id, string $first_name, string $message_id = '' ): void {
        $chat_id = $user->chat_id;

        // ─── دکمه‌های پنل ادمین (فقط برای ادمین‌ها) ──────────────────────
        if ( strpos($button_id, 'admin:') === 0 ) {
            if ( ! class_exists('GRB_Stats') || ! GRB_Stats::is_admin( $chat_id ) ) {
                self::show_main_menu( $chat_id, $first_name );
                return;
            }
            $sub = substr( $button_id, 6 );
            switch ( $sub ) {
                case 'summary':
                    self::show_admin_panel( $chat_id );
                    return;
                case 'top':
                    GRB_API::send_message( $chat_id,
                        GRB_Stats::format_top_products(),
                        null,
                        self::admin_reply_keyboard()
                    );
                    return;
                case 'service_report':
                    GRB_API::send_message( $chat_id,
                        GRB_Stats::format_service_sales_report(),
                        null,
                        self::admin_reply_keyboard()
                    );
                    return;
                case 'broadcast':
                    self::admin_prompt_broadcast( $chat_id );
                    return;
                case 'single':
                    self::admin_prompt_single( $chat_id );
                    return;
                case 'find_user':
                    self::admin_prompt_find_user( $chat_id );
                    return;
                case 'wallet_charge':
                    self::admin_prompt_charge( $chat_id );
                    return;
                case 'receipts':
                    self::admin_show_receipts( $chat_id );
                    return;
                case 'cancel_send':
                    GRB_Database::set_state( $chat_id, 'idle' );
                    GRB_API::send_message( $chat_id,
                        "❌ ارسال لغو شد.",
                        null, self::admin_reply_keyboard()
                    );
                    return;
                case 'confirm_send':
                    self::admin_execute_send( $chat_id );
                    return;
                case 'rubino_stats':
                    self::show_rubino_stats( $chat_id );
                    return;
                case 'close':
                    GRB_API::send_message( $chat_id,
                        "پنل ادمین بسته شد. برای ورود مجدد /admin بزنید.",
                        null, self::main_reply_keyboard()
                    );
                    return;
            }
        }

        switch ( true ) {
            // ─── پنلِ مدیریت گروه (چت خصوصی) ───
            case $button_id === 'm:group':
            case strpos( $button_id, 'gp:' ) === 0:
                if ( class_exists('GRB_GroupPanel') ) {
                    GRB_GroupPanel::handle( $chat_id, (string) ( $user->sender_id ?? '' ), $button_id );
                }
                return;

            // ─── پنلِ مدیریت/انتشارِ کانال (چت خصوصی) ───
            case $button_id === 'm:chmgr':
            case strpos( $button_id, 'ch:' ) === 0:
                if ( class_exists('GRB_ChannelPanel') ) {
                    GRB_ChannelPanel::handle( $chat_id, (string) ( $user->sender_id ?? '' ), $button_id );
                }
                return;

            case $button_id === 'm:shop':
                self::show_shop_menu( $chat_id, $first_name );
                return;
            case $button_id === 'm:shop:vpn':
                self::show_product_list( $chat_id, $first_name );
                return;
            case $button_id === 'm:shop:smm':
                if ( class_exists('GRB_Services') && GRB_Services::is_enabled() ) {
                    GRB_Services::show_intro( $chat_id );
                } else {
                    GRB_API::send_message( $chat_id, "⏳ این بخش در حال حاضر در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
                }
                return;
            case $button_id === 'm:shop:smm_rubika':
                if ( class_exists('GRB_Services') && GRB_Services::is_enabled() ) {
                    GRB_Services::show_intro_platform( $chat_id, 'rubika' );
                } else {
                    GRB_API::send_message( $chat_id, "⏳ این بخش در حال حاضر در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
                }
                return;
            case $button_id === 'm:shop:smm_other':
                if ( class_exists('GRB_Services') && GRB_Services::is_enabled() ) {
                    GRB_Services::show_intro_platform( $chat_id, 'other' );
                } else {
                    GRB_API::send_message( $chat_id, "⏳ این بخش در حال حاضر در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
                }
                return;
            case $button_id === 'm:shop:vnumber':
                if ( class_exists('GRB_Vnumber') && GRB_Vnumber::is_enabled() ) {
                    self::show_vnumber_intro( $chat_id );
                } else {
                    GRB_API::send_message( $chat_id, "⏳ این بخش در حال حاضر در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
                }
                return;
            case $button_id === 'm:shop:unsuspend':
                if ( class_exists('GRB_Unsuspend') && GRB_Unsuspend::is_enabled() ) {
                    self::show_unsuspend_intro( $chat_id );
                } else {
                    GRB_API::send_message( $chat_id, "⏳ این بخش در حال حاضر در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
                }
                return;
            case $button_id === 'm:shop:trial':
                self::handle_trial_request( $chat_id, $first_name );
                return;
            case $button_id === 'm:orders':
                self::show_orders_menu( $chat_id );
                return;
            case $button_id === 'm:orders:vpn':
                self::show_my_orders( $chat_id );
                return;
            case $button_id === 'm:orders:smm':
                if ( class_exists('GRB_Services') ) {
                    GRB_Services::show_my_orders( $chat_id );
                } else {
                    GRB_API::send_message( $chat_id, "⏳ این بخش در حال حاضر در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
                }
                return;
            case $button_id === 'm:other':
                self::show_other_services( $chat_id );
                return;
            case $button_id === 'm:coupon':
                self::show_coupon_prompt( $chat_id, 0 );
                return;
            case strpos($button_id, 'coupon:') === 0:
                $pid = (int) substr( $button_id, 7 );
                self::show_coupon_prompt( $chat_id, $pid );
                return;
            case $button_id === 'm:coupon_clear':
                self::handle_uncoupon_command( $chat_id );
                return;
            case $button_id === 'm:trial':
                self::handle_trial_request( $chat_id, $first_name );
                return;
            case $button_id === 'm:rubino':
                self::show_rubino_intro( $chat_id );
                return;
            case $button_id === 'm:numlookup':
                self::show_numlookup_prompt( $chat_id );
                return;
            case $button_id === 'numlookup:cancel':
                GRB_Database::set_state( $chat_id, 'idle' );
                GRB_API::send_message( $chat_id, "✓ لغو شد.", null, self::main_reply_keyboard( $chat_id ) );
                return;
            case strpos( $button_id, 'numlookup:report:' ) === 0:
                $rphone = substr( $button_id, strlen('numlookup:report:') );
                self::handle_numlookup_report( $chat_id, $rphone );
                return;
            case $button_id === 'rubino:post':
                self::show_rubino_post_prompt( $chat_id );
                return;
            case $button_id === 'rubino:story':
                self::show_rubino_story_prompt( $chat_id );
                return;
            case $button_id === 'rubino:status':
                self::show_rubino_status( $chat_id );
                return;
            case $button_id === 'rubino:invite_unlock':
                if ( class_exists('GRB_RubinoQuota') ) {
                    $res = GRB_RubinoQuota::unlock_with_invite( $chat_id );
                    if ( $res['ok'] ) {
                        $days = $res['days'];
                        GRB_API::send_message( $chat_id,
                            "🎉 آنلاک موفق!\n\n"
                          . "✅ {$days} روز دانلود نامحدود فعال شد.\n"
                          . "می‌توانید پست‌های روبینو را بدون محدودیت دانلود کنید.",
                            null, self::main_reply_keyboard($chat_id)
                        );
                    } else {
                        GRB_API::send_message( $chat_id,
                            "❌ آنلاک ناموفق\n\n" . ($res['error'] ?? 'خطای نامشخص'),
                            null, self::main_reply_keyboard($chat_id)
                        );
                    }
                }
                return;
            case $button_id === 'rubino:my_invite':
                // نمایش لینک و کد دعوت
                if ( class_exists('GRB_Referral') && class_exists('GRB_RubinoQuota') ) {
                    $stats   = GRB_Referral::user_stats( $chat_id );
                    $inv_cnt = GRB_RubinoQuota::invite_count_needed();
                    $inv_day = GRB_RubinoQuota::invite_reward_days();
                    $code    = $stats['invite_code'];
                    $link    = $stats['bot_link'];
                    $conf    = $stats['confirmed'];
                    $need    = max( 0, $inv_cnt - ( $conf % $inv_cnt ) );
                    $msg  = "🔗 دعوت دوستان به روبینو دانلودر\n";
                    $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
                    $msg .= "کد دعوت شما: 🎫 {$code}\n";
                    if ( $link ) $msg .= "لینک ربات: {$link}\n";
                    $msg .= "\nدوستان شما پس از ورود به ربات کد دعوت را وارد کنند.\n\n";
                    $msg .= "📊 دعوت‌های تأییدشده: {$conf}\n";
                    $msg .= "هر {$inv_cnt} دعوت → {$inv_day} روز نامحدود\n";
                    if ( $conf > 0 ) {
                        $msg .= "تا آنلاک بعدی: {$need} دعوت دیگر";
                    }
                    GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad([
                        [ GRB_API::inline_button('rubino:cancel', '🔙 بازگشت') ],
                    ]), null);
                }
                return;
            case $button_id === 'rubino:buy_sub':
                if ( class_exists('GRB_RubinoQuota') && GRB_RubinoQuota::sub_enabled() ) {
                    $price = number_format( GRB_RubinoQuota::sub_price() );
                    $days  = GRB_RubinoQuota::sub_days();
                    $msg   = "💳 خرید اشتراک روبینو دانلودر\n"
                           . "━━━━━━━━━━━━━━━━━━━━\n\n"
                           . "✅ {$days} روز دانلود نامحدود\n"
                           . "💰 قیمت: {$price} تومان\n\n"
                           . "برای دریافت لینک پرداخت، دکمه زیر را بزنید:";
                    GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad([
                        [ GRB_API::inline_button('rubino:pay_confirm', '💳 پرداخت') ],
                        [ GRB_API::inline_button('rubino:cancel', '❌ انصراف') ],
                    ]), null);
                }
                return;
            case $button_id === 'rubino:pay_confirm':
                if ( class_exists('GRB_RubinoQuota') && GRB_RubinoQuota::sub_enabled() ) {
                    GRB_API::send_message( $chat_id, "⏳ در حال ایجاد لینک پرداخت..." );
                    // گرفتن شماره موبایل کاربر (اگه داره)
                    $phone = (string) GRB_Database::get_user_meta( $chat_id, 'phone' );
                    $res = GRB_RubinoQuota::create_payment( $chat_id, $phone );
                    if ( $res['ok'] ) {
                        $url   = $res['url'];
                        $price = number_format( GRB_RubinoQuota::sub_price() );
                        $days  = GRB_RubinoQuota::sub_days();
                        GRB_API::send_message( $chat_id,
                            "💳 لینک پرداخت آماده است:\n\n"
                          . "مبلغ: {$price} تومان\n"
                          . "مدت: {$days} روز\n\n"
                          . $url . "\n\n"
                          . "پس از پرداخت موفق، اشتراک به‌صورت خودکار فعال می‌شود."
                        );
                    } else {
                        GRB_API::send_message( $chat_id,
                            "❌ خطا در ایجاد لینک پرداخت:\n" . ($res['error'] ?? 'خطای نامشخص'),
                            null, self::main_reply_keyboard($chat_id)
                        );
                    }
                }
                return;
            case $button_id === 'rubino:cancel':
                GRB_Database::set_state( $chat_id, 'idle' );
                GRB_API::send_message( $chat_id, "✓ لغو شد.", null, self::main_reply_keyboard( $chat_id ) );
                return;
            case $button_id === 'm:support':
                if ( class_exists('GRB_Support') ) {
                    GRB_Support::show_support_page( $chat_id );
                } else {
                    self::show_support( $chat_id );
                }
                return;

            // ─── دکمه‌های پشتیبانی ───
            case $button_id === 'support:new':
            case $button_id === 'support:new_ticket':
                if ( class_exists('GRB_Support') ) GRB_Support::show_ticket_categories( $chat_id );
                return;
            case $button_id === 'support:send':
                if ( class_exists('GRB_Support') ) GRB_Support::start_reply_to_ticket( $chat_id );
                return;
            case $button_id === 'support:history':
                if ( class_exists('GRB_Support') ) GRB_Support::show_ticket_history( $chat_id );
                return;
            case $button_id === 'support:close_confirm':
                if ( class_exists('GRB_Support') ) GRB_Support::confirm_close_ticket( $chat_id );
                return;
            case $button_id === 'support:close_do':
                if ( class_exists('GRB_Support') ) GRB_Support::do_close_ticket( $chat_id );
                return;
            case $button_id === 'support:cancel_typing':
                GRB_Database::set_state( $chat_id, 'idle' );
                if ( class_exists('GRB_Support') ) {
                    GRB_Support::show_support_page( $chat_id );
                } else {
                    self::show_support( $chat_id );
                }
                return;
            case $button_id === 'support:admin_list':
                if ( class_exists('GRB_Support') && class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    GRB_Support::show_admin_dashboard( $chat_id );
                }
                return;
            case strpos($button_id, 'support:cat:') === 0: {
                // support:cat:{category}:{page}
                $rest     = substr($button_id, strlen('support:cat:'));
                $parts    = explode(':', $rest);
                $category = $parts[0] ?? '';
                $page     = isset($parts[1]) ? max(1, (int)$parts[1]) : 1;
                if ( $category !== '' && class_exists('GRB_Support') && class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    GRB_Support::show_admin_category( $chat_id, $category, $page );
                }
                return;
            }
            case $button_id === 'support:stats':
                if ( class_exists('GRB_Support') && class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    GRB_Support::show_admin_ticket_stats( $chat_id );
                }
                return;
            case strpos($button_id, 'support:files:') === 0: {
                $tid = (int) substr($button_id, strlen('support:files:'));
                if ( $tid && class_exists('GRB_Support') ) {
                    GRB_Support::send_ticket_attachments( $chat_id, $tid );
                }
                return;
            }
            case strpos($button_id, 'support:admin_view:') === 0: {
                $tid = (int) substr($button_id, strlen('support:admin_view:'));
                if ( $tid && class_exists('GRB_Support') && class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    GRB_Support::admin_view_ticket( $chat_id, $tid );
                }
                return;
            }
            case strpos($button_id, 'support:admin_reply:') === 0: {
                $tid = (int) substr($button_id, strlen('support:admin_reply:'));
                if ( $tid && class_exists('GRB_Support') && class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    GRB_Support::admin_start_reply( $chat_id, $tid );
                }
                return;
            }
            case strpos($button_id, 'support:admin_close:') === 0: {
                $tid = (int) substr($button_id, strlen('support:admin_close:'));
                if ( $tid && class_exists('GRB_Support') && class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    GRB_Support::admin_close_ticket( $chat_id, $tid );
                }
                return;
            }
            case strpos($button_id, 'support:admin_cancel_reply:') === 0: {
                $tid = (int) substr($button_id, strlen('support:admin_cancel_reply:'));
                GRB_Database::set_state( $chat_id, 'idle' );
                if ( $tid && class_exists('GRB_Support') && class_exists('GRB_Stats') && GRB_Stats::is_admin( $chat_id ) ) {
                    GRB_Support::admin_view_ticket( $chat_id, $tid );
                }
                return;
            }
            // ─── دسته‌بندی تیکت پشتیبانی ───
            case strpos($button_id, 'sup_cat:') === 0:
                if ( class_exists('GRB_Support') ) GRB_Support::show_ticket_subcategories( $chat_id, substr($button_id, 8) );
                return;
            case strpos($button_id, 'sup_sub:') === 0: {
                $parts   = explode(':', substr($button_id, 8), 2);
                $cat_key = $parts[0] ?? '';
                $sub_idx = (int)($parts[1] ?? 0);
                if ( class_exists('GRB_Support') ) GRB_Support::start_ticket_with_category( $chat_id, $cat_key, $sub_idx );
                return;
            }

            case $button_id === 'm:referral':
                self::show_referral_panel( $chat_id, $first_name );
                return;
            case $button_id === 'rp:wheel':
                self::handle_wheel_spin( $chat_id );
                return;
            case $button_id === 'rp:rank':
                self::show_monthly_rank( $chat_id );
                return;
            case $button_id === 'rp:record':
                self::show_personal_record( $chat_id );
                return;
            case $button_id === 'rp:tired':
                self::show_tired_choice( $chat_id );
                return;
            case $button_id === 'rp:tired:credit':
                self::handle_tired_claim( $chat_id, 'credit' );
                return;
            case $button_id === 'm:reseller':
                self::show_reseller( $chat_id );
                return;
            case $button_id === 'm:instagram':
                self::show_instagram_intro( $chat_id );
                return;
            case $button_id === 'instagram:link':
                self::instagram_prompt_link( $chat_id );
                return;
            case $button_id === 'instagram:story':
                self::instagram_prompt_username( $chat_id, 'story' );
                return;
            case $button_id === 'instagram:highlight':
                self::instagram_prompt_username( $chat_id, 'highlight' );
                return;
            case $button_id === 'instagram:profile':
                self::instagram_prompt_username( $chat_id, 'profile' );
                return;
            case $button_id === 'instagram:cancel':
                GRB_Database::set_state( $chat_id, 'idle' );
                GRB_API::send_message( $chat_id, "✓ لغو شد.", null, self::main_reply_keyboard($chat_id) );
                return;
            case $button_id === 'm:channel':
                $content_opt = get_option('gcs_content', []);
                if ( ! empty($content_opt['channel_url']) ) {
                    GRB_API::send_message(
                        $chat_id,
                        "📢 کانال اطلاع‌رسانی ما:\n\n" . $content_opt['channel_url'],
                        null, self::main_reply_keyboard($chat_id)
                    );
                } else {
                    GRB_API::send_message( $chat_id, "⏳ کانال اطلاع‌رسانی هنوز تنظیم نشده.", null, self::main_reply_keyboard($chat_id) );
                }
                return;
            case $button_id === 'm:download':
                self::show_download( $chat_id );
                return;
            case $button_id === 'app:download':
                self::send_download_links( $chat_id );
                return;
            case $button_id === 'm:faq':
                self::show_faq( $chat_id );
                return;
            case $button_id === 'm:unsuspend':
                self::show_unsuspend_intro( $chat_id );
                return;
            case $button_id === 'unsus:start':
                self::start_unsuspend_flow( $chat_id );
                return;
            case $button_id === 'unsus:cancel':
                self::cancel_unsuspend_flow( $chat_id );
                return;
            case $button_id === 'unsus:pay_wallet':
                self::unsuspend_pay_wallet( $chat_id );
                return;
            case $button_id === 'unsus:pay_online':
                self::unsuspend_pay_online( $chat_id );
                return;
            case $button_id === 'unsus:pay_manual':
                self::unsuspend_pay_manual( $chat_id );
                return;
            case $button_id === 'm:services':
                if ( class_exists('GRB_Services') ) GRB_Services::show_intro( $chat_id, $message_id );
                return;
            case $button_id === 'm:myorders':
                if ( class_exists('GRB_Services') ) GRB_Services::show_my_orders( $chat_id );
                return;
            case strpos($button_id, 'svc_track:') === 0:
                if ( class_exists('GRB_Services') ) GRB_Services::track_order( $chat_id, (int) substr($button_id, 10) );
                return;
            case $button_id === 'svc_report':
                if ( class_exists('GRB_Services') ) GRB_Services::show_admin_report( $chat_id );
                return;
            case strpos($button_id, 'svc_cat:') === 0:
                if ( class_exists('GRB_Services') ) GRB_Services::show_category( $chat_id, (int) substr($button_id, 8), $message_id );
                return;
            case strpos($button_id, 'svc_buy:') === 0:
                if ( class_exists('GRB_Services') ) GRB_Services::start_order( $chat_id, (int) substr($button_id, 8) );
                return;
            case strpos($button_id, 'svc:') === 0:
                if ( class_exists('GRB_Services') ) GRB_Services::show_service( $chat_id, (int) substr($button_id, 4) );
                return;
            case $button_id === 'svc_pw':
                if ( class_exists('GRB_Services') ) GRB_Services::pay_wallet( $chat_id );
                return;
            case $button_id === 'svc_po':
                if ( class_exists('GRB_Services') ) GRB_Services::pay_online( $chat_id );
                return;
            case $button_id === 'svc_pm':
                if ( class_exists('GRB_Services') ) GRB_Services::pay_manual( $chat_id );
                return;
            case $button_id === 'svc_cancel':
                if ( class_exists('GRB_Services') ) GRB_Services::cancel_flow( $chat_id );
                return;
            case $button_id === 'm:vnumber':
                self::show_vnumber_intro( $chat_id );
                return;
            case $button_id === 'vnum:start':
                self::start_vnumber_flow( $chat_id );
                return;
            case $button_id === 'vnum:cancel':
                self::cancel_vnumber_flow( $chat_id );
                return;
            case $button_id === 'vnum:pay_wallet':
                self::vnumber_pay_wallet( $chat_id );
                return;
            case $button_id === 'vnum:pay_online':
                self::vnumber_pay_online( $chat_id );
                return;
            case $button_id === 'vnum:pay_manual':
                self::vnumber_pay_manual( $chat_id );
                return;
            case $button_id === 'm:ai':
                self::ai_start( $chat_id );
                return;
            case $button_id === 'ai:end':
                GRB_Database::set_state( $chat_id, 'idle' );
                GRB_API::send_message( $chat_id, "✅ گفتگو با هوش مصنوعی پایان یافت.", null, self::main_reply_keyboard($chat_id) );
                return;
            case $button_id === 'ai:plans':
                self::ai_show_plans( $chat_id );
                return;
            case strpos( $button_id, 'ai:buy:' ) === 0:
                self::ai_show_plan_pay( $chat_id, substr( $button_id, strlen('ai:buy:') ) );
                return;
            case strpos( $button_id, 'ai:wallet:' ) === 0:
                self::ai_buy_plan_wallet( $chat_id, substr( $button_id, strlen('ai:wallet:') ) );
                return;
            case strpos( $button_id, 'ai:gw:' ) === 0:
                self::ai_buy_plan_gateway( $chat_id, substr( $button_id, strlen('ai:gw:') ) );
                return;
            case strpos( $button_id, 'ai:card:' ) === 0:
                self::ai_buy_plan_card( $chat_id, substr( $button_id, strlen('ai:card:') ) );
                return;
            case $button_id === 'ai:freesub':
                self::ai_show_freesub( $chat_id );
                return;
            case $button_id === 'ai:cancel':
                GRB_Database::set_state( $chat_id, 'idle' );
                GRB_API::send_message( $chat_id, "✓ لغو شد.", null, self::main_reply_keyboard( $chat_id ) );
                return;
            case $button_id === 'm:wallet':
                self::show_wallet( $chat_id );
                return;
            case $button_id === 'wallet:topup':
                self::show_wallet_topup_options( $chat_id );
                return;
            case $button_id === 'wallet:history':
                self::show_wallet_history( $chat_id );
                return;
            case strpos($button_id, 'wallet:amount:') === 0:
                $amount = (int) substr($button_id, 14);
                self::initiate_wallet_topup( $chat_id, $amount, $first_name );
                return;
            case $button_id === 'wallet:custom':
                GRB_Database::set_state( $chat_id, 'awaiting_wallet_amount' );
                GRB_API::send_message( $chat_id,
                    "💰 *شارژ با مبلغ دلخواه*\n\n"
                  . "مبلغ مورد نظر را به تومان وارد کنید (حداقل ۱۰,۰۰۰ تومان):\n\n"
                  . "مثال: 50000",
                    null,
                    GRB_API::chat_keypad([
                        [ GRB_API::inline_button('back:menu', '↩️ انصراف') ],
                    ])
                );
                return;
            case strpos($button_id, 'wtopup_online:') === 0:
                self::wallet_topup_online( $chat_id, (int) substr($button_id, 14), $first_name );
                return;
            case strpos($button_id, 'wtopup_card:') === 0:
                self::wallet_topup_card_info( $chat_id, (int) substr($button_id, 12) );
                return;
            case strpos($button_id, 'auser:') === 0:
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin($chat_id) ) {
                    self::admin_show_user_details( $chat_id, substr($button_id, 6) );
                }
                return;
            case strpos($button_id, 'acharge:') === 0:
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin($chat_id) ) {
                    self::admin_charge_pick( $chat_id, substr($button_id, 8) );
                }
                return;
            case strpos($button_id, 'wok:') === 0:
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin($chat_id) ) {
                    self::admin_wallet_approve( $chat_id, (int) substr($button_id, 4) );
                }
                return;
            case strpos($button_id, 'wno:') === 0:
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin($chat_id) ) {
                    self::admin_wallet_reject( $chat_id, (int) substr($button_id, 4) );
                }
                return;
            case strpos($button_id, 'mpok:') === 0:
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin($chat_id) ) {
                    self::admin_manual_approve( $chat_id, (int) substr($button_id, 5) );
                }
                return;
            case strpos($button_id, 'mpnoskip:') === 0:
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin($chat_id) ) {
                    self::admin_manual_reject_finalize( $chat_id, (int) substr($button_id, 9), '' );
                }
                return;
            case strpos($button_id, 'mpnocancel:') === 0:
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin($chat_id) ) {
                    GRB_Database::set_state( $chat_id, 'idle' );
                    GRB_API::send_message( $chat_id, "↩️ رد رسید #" . (int) substr($button_id, 11) . " لغو شد. رسید همچنان در انتظار است.", null, self::main_reply_keyboard($chat_id) );
                }
                return;
            case strpos($button_id, 'mpno:') === 0:
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin($chat_id) ) {
                    self::admin_manual_reject( $chat_id, (int) substr($button_id, 5) );
                }
                return;
            case strpos($button_id, 'aiok:') === 0:
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin($chat_id) ) {
                    self::admin_ai_card_approve( $chat_id, (int) substr($button_id, 5) );
                }
                return;
            case strpos($button_id, 'aino:') === 0:
                if ( class_exists('GRB_Stats') && GRB_Stats::is_admin($chat_id) ) {
                    self::admin_ai_card_reject( $chat_id, (int) substr($button_id, 5) );
                }
                return;
            case $button_id === 'enter_invite_code':
                self::prompt_for_invite_code( $chat_id );
                return;
            case $button_id === 'skip_invite_code':
                GRB_Database::set_state( $chat_id, 'idle' );
                self::show_main_menu( $chat_id, $first_name );
                return;
            case $button_id === 'cancel_invite_code':
                GRB_Database::set_state( $chat_id, 'idle' );
                self::show_main_menu( $chat_id, $first_name );
                return;
            case $button_id === 'back:menu':
                self::show_main_menu( $chat_id, $first_name );
                return;
            case $button_id === 'back:shop':
                self::show_product_list( $chat_id, $first_name );
                return;
            case $button_id === 'cancel:manual':
                GRB_Database::set_state( $chat_id, 'idle' );
                GRB_API::send_message( $chat_id, "✓ کارت‌به‌کارت لغو شد.", null, self::main_reply_keyboard() );
                return;
            case strpos($button_id, 'instagram:hl:') === 0: {
                $highlight_id = substr( $button_id, strlen('instagram:hl:') );
                if ( ! $highlight_id ) return;

                // بررسی سهمیه
                if ( class_exists('GRB_Instagram') && GRB_Instagram::use_rubino_quota() && class_exists('GRB_RubinoQuota') ) {
                    $q = GRB_RubinoQuota::check( $chat_id );
                    if ( ! $q['allowed'] ) { self::show_rubino_quota_exceeded( $chat_id ); return; }
                }

                GRB_API::send_message( $chat_id, "⏳ در حال دانلود هایلایت..." );
                $result = GRB_Instagram::download_highlight( $highlight_id );
                if ( empty($result['ok']) ) {
                    GRB_API::send_message( $chat_id,
                        "❌ " . ($result['error'] ?? 'خطای نامشخص'),
                        null, self::main_reply_keyboard($chat_id)
                    );
                    return;
                }
                $uname = (string) get_transient( "grb_ig_hl_user_{$chat_id}" );
                $cap   = $uname ? "🏷 هایلایت @{$uname}" : '🏷 هایلایت اینستاگرام';
                self::send_instagram_media( $chat_id, $result['media'], $cap, $highlight_id );
                return;
            }
            case strpos($button_id, 'pidx:') === 0:
                $idx  = (int) substr( $button_id, 5 );
                $data = GRB_Database::get_state_data( $user );
                $map  = isset($data['shop_idx_map']) && is_array($data['shop_idx_map']) ? $data['shop_idx_map'] : [];
                $pid  = isset($map[$idx]) ? (int)$map[$idx] : 0;
                if ( ! $pid ) {
                    self::show_product_list( $chat_id, $first_name );
                    return;
                }
                self::show_product_detail( $chat_id, $pid, $first_name );
                return;
            case strpos($button_id, 'p:') === 0:
                self::show_product_detail( $chat_id, (int) substr( $button_id, 2 ), $first_name );
                return;
            case $button_id === 'back:orders':
                self::show_my_orders( $chat_id );
                return;
            case strpos($button_id, 'ord:') === 0:
                self::show_order_detail( $chat_id, (int) substr($button_id, 4) );
                return;
            case strpos($button_id, 'tord:') === 0:
                self::show_order_detail( $chat_id, (int) substr($button_id, 5), true );
                return;
            case strpos($button_id, 'buy:') === 0:
                $param = substr( $button_id, 4 );
                if ( $param === 'current' ) {
                    $data = GRB_Database::get_state_data( $user );
                    $pid  = (int)( $data['last_viewed_product'] ?? 0 );
                    if ( ! $pid ) {
                        self::show_product_list( $chat_id, $first_name );
                        return;
                    }
                    self::initiate_purchase( $chat_id, $pid, $first_name );
                    return;
                }
                self::initiate_purchase( $chat_id, (int)$param, $first_name );
                return;
            case strpos($button_id, 'manual:') === 0:
                self::show_manual_payment_info( $chat_id, (int) substr( $button_id, 7 ), $first_name );
                return;
            case strpos($button_id, 'wpay:') === 0:
                $param = substr($button_id, 5);
                if ( $param === 'current' ) {
                    $data = GRB_Database::get_state_data( $user );
                    $pid  = (int) ( $data['last_viewed_product'] ?? 0 );
                    if ( ! $pid ) {
                        self::show_product_list( $chat_id, $first_name );
                        return;
                    }
                    self::wallet_purchase( $chat_id, $pid, $first_name );
                    return;
                }
                self::wallet_purchase( $chat_id, (int)$param, $first_name );
                return;
            case strpos($button_id, 'wpay_confirm:') === 0:
                $param = substr($button_id, 13);
                if ( $param === 'current' ) {
                    $data = GRB_Database::get_state_data( $user );
                    $pid  = (int) ( $data['last_viewed_product'] ?? 0 );
                    if ( ! $pid ) {
                        self::show_product_list( $chat_id, $first_name );
                        return;
                    }
                    self::wallet_purchase_confirm( $chat_id, $pid, $first_name );
                    return;
                }
                self::wallet_purchase_confirm( $chat_id, (int)$param, $first_name );
                return;
            case strpos($button_id, 'bulk:') === 0:
                $param = substr($button_id, 5);
                if ( $param === 'current' ) {
                    $data = GRB_Database::get_state_data( $user );
                    $pid  = (int) ( $data['last_viewed_product'] ?? 0 );
                    if ( ! $pid ) { self::show_product_list( $chat_id, $first_name ); return; }
                    self::show_bulk_quantity_prompt( $chat_id, $pid, $first_name );
                    return;
                }
                self::show_bulk_quantity_prompt( $chat_id, (int)$param, $first_name );
                return;
            case strpos($button_id, 'bulk_pay_w:') === 0:
                // پرداخت عمده از کیف پول
                $pid = (int) substr($button_id, 11);
                self::bulk_pay_wallet( $chat_id, $pid, $first_name );
                return;
            case strpos($button_id, 'bulk_pay_z:') === 0:
                // پرداخت عمده آنلاین
                $pid = (int) substr($button_id, 11);
                self::bulk_pay_online( $chat_id, $pid, $first_name );
                return;
        }

        self::show_main_menu( $chat_id, $first_name );
    }

    /**
     * چک می‌کنه کاربر تازه‌ست (هیچ سفارش/تست/رفرالی نداره)
     */
    private static function is_new_user( string $chat_id ): bool {
        if ( ! class_exists('GRB_Referral') || ! GRB_Referral::is_enabled() ) return false;
        if ( GRB_Referral::user_has_referrer( $chat_id ) ) return false;

        global $wpdb;
        $has_trial = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}gcs_trial_orders WHERE buyer_phone=%s LIMIT 1",
            $chat_id
        ));
        if ( $has_trial ) return false;

        $has_order = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}gcs_orders WHERE buyer_phone=%s LIMIT 1",
            $chat_id
        ));
        if ( $has_order ) return false;

        return true;
    }

    /**
     * از کاربر تازه می‌پرسه آیا کد دعوت دارد
     */
    private static function ask_about_invite_code( string $chat_id, string $first_name ): void {
        GRB_Database::set_state( $chat_id, 'awaiting_invite_choice' );

        $rows = [
            [ GRB_API::inline_button('enter_invite_code', '🎁 بله، کد دعوت دارم') ],
            [ GRB_API::inline_button('skip_invite_code',  '➡️ ادامه بدون کد') ],
        ];

        GRB_API::send_message( $chat_id,
            "👋 سلام {$first_name} عزیز!\n\n"
          . "🎉 به ربات فروشگاه خوش آمدید\n\n"
          . "آیا دوستی شما را به ربات دعوت کرده و کد دعوت ۶ حرفی او را دارید؟\n\n"
          . "💡 اگر بله، با وارد کردن کد، دوست شما به جایزه‌اش نزدیک‌تر می‌شود.",
            null,
            GRB_API::chat_keypad($rows)
        );
    }

    /**
     * تلاش برای پیدا کردن کد دعوت در متن آزاد
     * مثلاً اگه کاربر بدون درخواست، یه پیام مثل
     * "🎁 با کد ABC123 وارد ربات شو..." بفرسته (متن فوروارد شده)
     * می‌تونیم خودکار کد رو ببینیم.
     */
    private static function detect_invite_code_in_text( string $text ): string {
        if ( ! class_exists('GRB_Referral') ) return '';

        // الگوهای رایج: "کد: ABC123" یا "کد دعوت ABC123" یا فقط ABC123 خالی
        $patterns = [
            '/کد\s*(?:دعوت)?\s*[:：]?\s*([A-Z0-9]{6,8})\b/iu',
            '/code\s*[:：]?\s*([A-Z0-9]{6,8})\b/iu',
        ];

        foreach ( $patterns as $p ) {
            if ( preg_match( $p, $text, $m ) ) {
                return strtoupper( $m[1] );
            }
        }

        // اگه کل متن فقط یه کد ۶ حرفی بود
        $clean = strtoupper( trim($text) );
        if ( preg_match('/^[A-Z0-9]{6,8}$/', $clean) ) {
            return $clean;
        }

        return '';
    }

    /**
     * درخواست از کاربر برای وارد کردن کد دعوت
     */
    private static function prompt_for_invite_code( string $chat_id ): void {
        if ( class_exists('GRB_Referral') && GRB_Referral::user_has_referrer( $chat_id ) ) {
            GRB_API::send_message( $chat_id,
                "ℹ️ شما قبلاً یک کد دعوت ثبت کرده‌اید و نمی‌توانید مجدداً ثبت کنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        GRB_Database::set_state( $chat_id, 'awaiting_invite_code' );

        $rows = [
            [ GRB_API::inline_button('cancel_invite_code', '❌ انصراف') ],
        ];

        GRB_API::send_message( $chat_id,
            "🎁 وارد کردن کد دعوت دوست\n\n"
          . "کد دعوت ۶ حرفی دوستتان را وارد کنید:\n\n"
          . "مثال: ABC123\n\n"
          . "💡 می‌توانید کل متن تبلیغاتی دوستتان را هم بفرستید — کد به‌صورت خودکار شناسایی می‌شود.",
            GRB_API::inline_keypad($rows), null
        );
    }
    // ─── پنل ادمین ────────────────────────────────────────────────────────

    private static function admin_reply_keyboard(): array {
        $hidden = self::get_hidden_buttons();

        $rows = [
            [ GRB_API::inline_button('admin:summary', '📊 آمار کلی') ],
            [ GRB_API::inline_button('admin:top',    '🏆 پرفروش‌ترین') ],
        ];

        // گزارش فروش خدمات — اگه پنهان نشده
        if ( ! in_array('admin:service_report', $hidden, true) ) {
            $rows[] = [ GRB_API::inline_button('admin:service_report', '📊 گزارش فروش خدمات') ];
        }

        $rows[] = [
            GRB_API::inline_button('admin:broadcast', '📢 پیام همگانی'),
            GRB_API::inline_button('admin:single',    '💬 پیام تکی'),
        ];
        $rows[] = [ GRB_API::inline_button('admin:find_user', '🔍 جستجوی کاربر') ];
        $rows[] = [ GRB_API::inline_button('admin:wallet_charge', '💳 شارژ کیف پول کاربر') ];
        $rows[] = [ GRB_API::inline_button('admin:receipts', '🧾 رسیدهای در انتظار') ];
        $rows[] = [ GRB_API::inline_button('support:admin_list', '🎫 تیکت‌های پشتیبانی') ];

        // دکمه روبینو فقط اگه فعال باشه نمایش داده می‌شه
        if ( class_exists('GRB_Rubino') && GRB_Rubino::is_enabled() ) {
            $rows[] = [ GRB_API::inline_button('admin:rubino_stats', '🎬 آمار روبینو دانلودر') ];
        }

        $rows[] = [ GRB_API::inline_button('admin:close', '❌ بستن پنل ادمین') ];
        return GRB_API::chat_keypad( $rows );
    }

    /**
     * لیست دکمه‌های پنهان‌شده از wp_options
     * @return string[]
     */
    private static function get_hidden_buttons(): array {
        $val = get_option('grb_hidden_bot_buttons', '');
        if ( empty($val) ) return [];
        return array_filter( array_map('trim', explode(',', $val)) );
    }

    /**
     * صفحه‌کلید ساده برای حالت‌های ارسال پیام — فقط لغو
     */
    private static function admin_cancel_keyboard(): array {
        return GRB_API::chat_keypad([
            [ GRB_API::inline_button('admin:cancel_send', '❌ لغو') ],
        ]);
    }

    /**
     * صفحه‌کلید تأیید نهایی ارسال
     */
    private static function admin_confirm_keyboard(): array {
        return GRB_API::chat_keypad([
            [ GRB_API::inline_button('admin:confirm_send', '✅ ارسال') ],
            [ GRB_API::inline_button('admin:cancel_send',  '❌ لغو') ],
        ]);
    }

    private static function show_rubino_stats( string $chat_id ): void {
        if ( ! class_exists('GRB_Database') ) {
            GRB_API::send_message( $chat_id, '❌ ماژول دیتابیس در دسترس نیست.', null, self::admin_reply_keyboard() );
            return;
        }

        $s = GRB_Database::get_rubino_download_stats();

        $today     = (int)( $s['today']        ?? 0 );
        $yesterday = (int)( $s['yesterday']    ?? 0 );
        $total     = (int)( $s['total']        ?? 0 );
        $failed    = (int)( $s['failed']       ?? 0 );
        $users     = (int)( $s['unique_users'] ?? 0 );

        $t = self::to_fa_digits( (string) $today );
        $y = self::to_fa_digits( (string) $yesterday );
        $a = self::to_fa_digits( (string) $total );
        $f = self::to_fa_digits( (string) $failed );
        $u = self::to_fa_digits( (string) $users );

        // آخرین ۵ لینک دانلود‌شده
        $history = GRB_Database::get_rubino_download_history( 5, 'all' );
        $recent_links = '';
        if ( ! empty($history) ) {
            $recent_links = "

🔗 آخرین لینک‌های دانلود:
";
            foreach ( $history as $i => $row ) {
                $num   = self::to_fa_digits( (string)( $i + 1 ) );
                $type  = $row->type === 'story' ? '📖' : '📸';
                $link  = (string) $row->link;
                // نمایش کوتاه لینک
                $short = mb_strlen($link) > 50 ? mb_substr($link, 0, 50) . '…' : $link;
                $date  = mb_substr( (string)$row->created_at, 5, 11 ); // MM-DD HH:MM
                $recent_links .= "{$num}. {$type} {$short}
    🕐 {$date}
";
            }
        }

        $msg  = "🎬 آمار روبینو دانلودر
";
        $msg .= "━━━━━━━━━━━━━━━━━━━━

";
        $msg .= "📅 دانلودهای امروز: {$t}
";
        $msg .= "📅 دانلودهای دیروز: {$y}
";
        $msg .= "📦 کل دانلودها: {$a}
";
        $msg .= "❌ دانلودهای ناموفق: {$f}
";
        $msg .= "👥 کاربران یکتا: {$u}";
        $msg .= $recent_links;

        GRB_API::send_message( $chat_id, $msg, null, self::admin_reply_keyboard() );
    }

    public static function show_admin_panel( string $chat_id ): void {
        if ( ! class_exists('GRB_Stats') ) {
            GRB_API::send_message( $chat_id, "❌ ماژول آمار در دسترس نیست.", null, self::main_reply_keyboard() );
            return;
        }
        GRB_API::send_message(
            $chat_id,
            GRB_Stats::format_summary_message(),
            null,
            self::admin_reply_keyboard()
        );
    }

    // ─── ارسال پیام همگانی و تکی ──────────────────────────────────────────

    /**
     * مرحله ۱ همگانی: ادمین روی «📢 پیام همگانی» زد → ازش متن می‌خوایم
     */
    private static function admin_prompt_broadcast( string $chat_id ): void {
        global $wpdb;
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}grb_users");
        $total_fa = self::to_fa_digits( (string) $total );

        GRB_Database::set_state( $chat_id, 'admin_broadcast_text' );

        GRB_API::send_message( $chat_id,
            "📢 ارسال پیام همگانی\n"
          . "━━━━━━━━━━━━━━━━━━━━\n\n"
          . "متن پیامی که می‌خواهید برای *تمام {$total_fa} کاربر ربات* ارسال شود را بفرستید.\n\n"
          . "🖼 می‌توانید به‌جای متن، یک *عکس* (با کپشن دلخواه) هم بفرستید.\n\n"
          . "✏️ قالب‌بندی:\n"
          . "• برای *بولد*: متن را بین دو ستاره بگذارید → **متن پررنگ**\n"
          . "• برای نقل‌قول: ابتدای خط یک علامت بزرگ‌تر بگذارید → > متن نقل‌قول\n"
          . "• لینک: [نوشته](https://example.com)\n\n"
          . "برای انصراف، روی دکمه «❌ لغو» بزنید.",
            null,
            self::admin_cancel_keyboard()
        );
    }

    /**
     * مرحله ۱ تکی: ادمین روی «💬 پیام تکی» زد → ازش chat_id کاربر می‌خوایم
     */
    private static function admin_prompt_single( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'admin_single_target' );

        GRB_API::send_message( $chat_id,
            "💬 ارسال پیام تکی\n"
          . "━━━━━━━━━━━━━━━━━━━━\n\n"
          . "کاربرِ موردنظر را با یکی از این‌ها وارد کنید:\n"
          . "• آیدی روبیکا (chat_id)\n"
          . "• یوزرنیم (مثلاً @username)\n"
          . "• نام کاربر\n\n"
          . "مثال: b0Gqgxj0dJl05654a61efe31772a35af\n"
          . "یا: @hamzeh_hooti\n\n"
          . "برای انصراف، روی دکمه «❌ لغو» بزنید.",
            null,
            self::admin_cancel_keyboard()
        );
    }

    /**
     * 🔍 جستجوی کاربر: ادمین روی دکمه زد → ورودی می‌خوایم
     */
    private static function admin_prompt_find_user( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'admin_find_user' );
        GRB_API::send_message( $chat_id,
            "🔍 جستجوی کاربر\n"
          . "━━━━━━━━━━━━━━━━━━━━\n\n"
          . "نام، یوزرنیم (@username) یا آیدی (chat_id) کاربر را بفرستید:\n\n"
          . "برای انصراف، روی «❌ لغو» بزنید.",
            null,
            self::admin_cancel_keyboard()
        );
    }

    /**
     * نتیجه‌ی جستجوی کاربر را نمایش می‌دهد (نام + یوزرنیم + chat_id).
     */
    private static function admin_process_find_user( string $chat_id, string $query ): void {
        $query = trim( $query );
        if ( mb_strlen( $query ) < 2 ) {
            GRB_API::send_message( $chat_id,
                "⚠️ حداقل ۲ کاراکتر وارد کنید.",
                null, self::admin_cancel_keyboard()
            );
            return;
        }

        $matches = GRB_Database::find_users( $query, 10 );
        if ( empty($matches) ) {
            GRB_API::send_message( $chat_id,
                "❌ کاربری با «{$query}» پیدا نشد.\nدوباره امتحان کنید یا «❌ لغو» را بزنید.",
                null, self::admin_cancel_keyboard()
            );
            return;
        }

        $cnt = self::to_fa_digits( (string) count($matches) );
        $out = "🔍 نتیجه‌ی جستجو ({$cnt} کاربر)\n"
             . "━━━━━━━━━━━━━━━━━━━━\n\n";
        $btns = [];
        foreach ( $matches as $i => $m ) {
            $num = self::to_fa_digits( (string)( $i + 1 ) );
            $nm  = $m->first_name ? $m->first_name : 'بی‌نام';
            $un  = ! empty($m->username) ? '@' . $m->username : '— (بدون آیدی)';
            $reg = $m->created_at ? mb_substr( (string) $m->created_at, 0, 10 ) : '';
            $out .= "{$num}. 👤 {$nm}\n";
            $out .= "    🆔 آیدی: {$un}\n";
            $out .= "    🔑 chat_id: `{$m->chat_id}`\n";
            if ( $reg !== '' ) $out .= "    📅 عضویت: {$reg}\n";
            $out .= "\n";
            $btns[] = [ GRB_API::inline_button( 'auser:' . $m->chat_id, "👁 جزئیات: {$nm}" ) ];
        }
        $out .= "💡 برای دیدن خریدها، پرداخت‌ها و موجودی هر کاربر، روی «👁 جزئیات» بزنید.";

        GRB_Database::set_state( $chat_id, 'idle' );
        GRB_API::send_message_formatted( $chat_id, $out, GRB_API::inline_keypad( $btns ), null );
    }

    /** نمایش جزئیات کامل یک کاربر: موجودی، تراکنش‌های تأییدشده و سفارش‌های تحویل‌شده. */
    private static function admin_show_user_details( string $chat_id, string $target ): void {
        $target = trim( $target );
        $u = GRB_Database::get_user( $target );
        if ( ! $u ) {
            GRB_API::send_message( $chat_id, "❌ کاربر یافت نشد.", null, self::admin_reply_keyboard() );
            return;
        }

        $name = $u->first_name ? $u->first_name : 'بی‌نام';
        $un   = ! empty($u->username) ? '@' . $u->username : 'بدون آیدی';
        $reg  = $u->created_at ? mb_substr( (string) $u->created_at, 0, 16 ) : '—';
        $bal  = class_exists('GRB_Wallet') ? (int) GRB_Wallet::get_balance( $target ) : 0;

        $out  = "👤 *پروفایل کاربر*\n";
        $out .= "━━━━━━━━━━━━━━━━━━━━\n";
        $out .= "نام: {$name}\n";
        $out .= "آیدی: {$un}\n";
        $out .= "chat_id: `{$target}`\n";
        $out .= "📅 عضویت: {$reg}\n";
        $out .= "👛 موجودی کیف پول: " . self::to_fa_digits( number_format($bal) ) . " تومان\n";

        if ( class_exists('GRB_AI') && method_exists('GRB_AI','has_active_sub') && GRB_AI::has_active_sub($target) ) {
            $out .= "🤖 اشتراک هوش مصنوعی فعال تا: " . wp_date('Y/m/d', GRB_AI::sub_expiry($target)) . "\n";
        }

        // تراکنش‌های تأییدشده (پرداخت‌ها و خریدها)
        $txs = class_exists('GRB_Wallet') ? GRB_Wallet::get_transactions( $target, 15 ) : [];
        $out .= "\n💳 *پرداخت‌ها و تراکنش‌های تأییدشده* (" . self::to_fa_digits((string)count($txs)) . "):\n";
        if ( empty($txs) ) {
            $out .= "— موردی ثبت نشده\n";
        } else {
            foreach ( $txs as $t ) {
                $amt  = (int) $t->amount;
                $sign = $amt >= 0 ? '➕' : '➖';
                $lbl  = self::tx_label( (string) $t->tx_type );
                $amtf = self::to_fa_digits( number_format( abs($amt) ) );
                $date = mb_substr( (string) ( $t->completed_at ?: ( $t->created_at ?? '' ) ), 0, 16 );
                $out .= "{$sign} {$lbl}: {$amtf} ت — {$date}\n";
            }
        }

        // سفارش‌های تحویل‌شده (تأییدشده)
        if ( method_exists('GRB_Database','get_delivered_orders') ) {
            $orders = GRB_Database::get_delivered_orders( $target, 15 );
            $ocnt   = method_exists('GRB_Database','count_delivered_orders') ? GRB_Database::count_delivered_orders($target) : count($orders);
            $out .= "\n📦 *سفارش‌های تحویل‌شده* (" . self::to_fa_digits((string)$ocnt) . "):\n";
            if ( empty($orders) ) {
                $out .= "— موردی ثبت نشده\n";
            } else {
                foreach ( $orders as $o ) {
                    $otype = ($o->order_type === 'trial') ? 'رایگان' : 'خرید';
                    $od    = mb_substr( (string) $o->created_at, 0, 16 );
                    $out .= "✅ {$otype} #{$o->order_id} — {$od}\n";
                }
            }
        }

        $kb = GRB_API::inline_keypad([
            [ GRB_API::inline_button( 'acharge:' . $target, '💳 شارژ کیف پول این کاربر' ) ],
        ]);
        GRB_API::send_message_formatted( $chat_id, $out, $kb, null );
    }

    /** برچسب فارسی نوع تراکنش کیف پول. */
    private static function tx_label( string $type ): string {
        $map = [
            'deposit'      => 'شارژ',
            'admin_topup'  => 'شارژ توسط ادمین',
            'admin_adjust' => 'اصلاح ادمین',
            'refund'       => 'بازگشت وجه',
            'referral'     => 'پاداش دعوت',
            'bonus'        => 'پاداش',
            'purchase'     => 'خرید',
            'order'        => 'خرید',
            'ai_sub'       => 'اشتراک هوش مصنوعی',
            'ai_message'   => 'پیام هوش مصنوعی',
        ];
        return $map[ $type ] ?? $type;
    }

    // ─── شارژ کیف پول کاربر توسط ادمین ──────────────────────────────────
    private static function admin_prompt_charge( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'admin_charge_find' );
        GRB_API::send_message( $chat_id,
            "💳 شارژ کیف پول کاربر\n"
          . "━━━━━━━━━━━━━━━━━━━━\n\n"
          . "نام، یوزرنیم (@username) یا chat_id کاربر را بفرستید:\n\n"
          . "برای انصراف، روی «❌ لغو» بزنید.",
            null, self::admin_cancel_keyboard()
        );
    }

    private static function admin_charge_find_user( string $chat_id, string $query ): void {
        $query = trim( $query );
        if ( mb_strlen( $query ) < 2 ) {
            GRB_API::send_message( $chat_id, "⚠️ حداقل ۲ کاراکتر وارد کنید.", null, self::admin_cancel_keyboard() );
            return;
        }
        $matches = GRB_Database::find_users( $query, 10 );
        if ( empty($matches) ) {
            GRB_API::send_message( $chat_id, "❌ کاربری با «{$query}» پیدا نشد.\nدوباره امتحان کنید یا «❌ لغو» را بزنید.", null, self::admin_cancel_keyboard() );
            return;
        }
        $out  = "👥 کاربر موردنظر را برای شارژ انتخاب کنید:\n━━━━━━━━━━━━━━━━━━━━\n\n";
        $btns = [];
        foreach ( $matches as $i => $m ) {
            $num = self::to_fa_digits( (string)( $i + 1 ) );
            $nm  = $m->first_name ? $m->first_name : 'بی‌نام';
            $un  = ! empty($m->username) ? '@' . $m->username : 'بدون آیدی';
            $bal = class_exists('GRB_Wallet') ? self::to_fa_digits( number_format( (int) GRB_Wallet::get_balance($m->chat_id) ) ) : '۰';
            $out .= "{$num}. 👤 {$nm} ({$un}) — 👛 {$bal} ت\n";
            $btns[] = [ GRB_API::inline_button( 'acharge:' . $m->chat_id, "💳 {$nm}" ) ];
        }
        $btns[] = [ GRB_API::inline_button('admin:cancel_send', '❌ لغو') ];
        GRB_API::send_message_formatted( $chat_id, $out, GRB_API::inline_keypad( $btns ), null );
    }

    /** انتخاب کاربر برای شارژ → پرسیدن مبلغ. */
    private static function admin_charge_pick( string $chat_id, string $target ): void {
        $target = trim( $target );
        $u  = GRB_Database::get_user( $target );
        $nm = ( $u && $u->first_name ) ? $u->first_name : $target;
        GRB_Database::set_state( $chat_id, 'admin_charge_amount', [ 'charge_target' => $target, 'charge_name' => $nm ] );
        $bal = class_exists('GRB_Wallet') ? self::to_fa_digits( number_format( (int) GRB_Wallet::get_balance($target) ) ) : '۰';
        GRB_API::send_message_formatted( $chat_id,
            "💳 شارژ کیف پول «{$nm}»\n"
          . "موجودی فعلی: {$bal} تومان\n\n"
          . "مبلغِ افزایش (تومان) را بفرستید. مثلاً: 50000\n\n"
          . "برای انصراف «❌ لغو» را بزنید.",
            null, self::admin_cancel_keyboard()
        );
    }

    /** اعمال شارژ روی کیف پول کاربر. */
    private static function admin_charge_apply( string $chat_id, string $text ): void {
        $u  = GRB_Database::get_user( $chat_id );
        $sd = $u ? GRB_Database::get_state_data( $u ) : [];
        $target = (string) ( $sd['charge_target'] ?? '' );
        $nm     = (string) ( $sd['charge_name'] ?? $target );

        if ( $target === '' ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            GRB_API::send_message( $chat_id, "❌ کاربر مشخص نیست. دوباره از «💳 شارژ کیف پول کاربر» شروع کنید.", null, self::admin_reply_keyboard() );
            return;
        }

        $raw = str_replace( [',', '،', ' '], '', self::normalize_digits( trim($text) ) );
        if ( ! preg_match('/^\d{1,12}$/', $raw) ) {
            GRB_API::send_message( $chat_id, "⚠️ مبلغ نامعتبر است. فقط عدد (به تومان) بفرستید. مثلاً: 50000", null, self::admin_cancel_keyboard() );
            return;
        }
        $amount = (int) $raw;
        if ( $amount <= 0 ) {
            GRB_API::send_message( $chat_id, "⚠️ مبلغ باید بزرگ‌تر از صفر باشد.", null, self::admin_cancel_keyboard() );
            return;
        }

        if ( ! class_exists('GRB_Wallet') ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            GRB_API::send_message( $chat_id, "❌ کیف پول در دسترس نیست.", null, self::admin_reply_keyboard() );
            return;
        }

        GRB_Wallet::credit( $target, $amount, 'admin_topup', [ 'note' => 'شارژ دستی توسط ادمین' ] );
        $newbal = (int) GRB_Wallet::get_balance( $target );

        GRB_Database::set_state( $chat_id, 'idle' );
        $amtf = self::to_fa_digits( number_format($amount) );
        $balf = self::to_fa_digits( number_format($newbal) );

        GRB_API::send_message_formatted( $chat_id,
            "✅ {$amtf} تومان به کیف پول «{$nm}» اضافه شد.\n👛 موجودی جدید: {$balf} تومان",
            null, self::admin_reply_keyboard()
        );
        GRB_API::send_message( $target,
            "➕ کیف پول شما توسط مدیریت {$amtf} تومان شارژ شد.\n👛 موجودی جدید: {$balf} تومان",
            null, self::main_reply_keyboard( $target )
        );
    }

    /** نمایش رسیدهای در انتظار تأیید (شارژ کیف پول + خرید کارت‌به‌کارت). */
    private static function admin_show_receipts( string $chat_id ): void {
        global $wpdb;
        $wrows = $wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options}
             WHERE option_name LIKE 'grb_wtopup_pending_%' ORDER BY option_id DESC LIMIT 30"
        ) ?: [];
        $mrows = $wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options}
             WHERE option_name LIKE 'grb_mp_pending_%' ORDER BY option_id DESC LIMIT 30"
        ) ?: [];

        if ( empty($wrows) && empty($mrows) ) {
            GRB_API::send_message( $chat_id,
                "🧾 رسیدهای در انتظار\n━━━━━━━━━━━━━━━━━━━━\n\n✅ در حال حاضر رسیدِ در انتظاری وجود ندارد.",
                null, self::admin_reply_keyboard()
            );
            return;
        }

        $wc = self::to_fa_digits( (string) count($wrows) );
        $mc = self::to_fa_digits( (string) count($mrows) );
        GRB_API::send_message( $chat_id,
            "🧾 *رسیدهای در انتظار تأیید*\n━━━━━━━━━━━━━━━━━━━━\n"
          . "💰 شارژ کیف پول: {$wc}\n💵 خرید کارت‌به‌کارت: {$mc}\n\n"
          . "هر رسید را با دکمه‌های زیرش تأیید یا رد کنید 👇",
            null, self::admin_reply_keyboard()
        );

        foreach ( $wrows as $r ) {
            $pid = (int) substr( $r->option_name, strlen('grb_wtopup_pending_') );
            $d   = maybe_unserialize( $r->option_value );
            if ( ! is_array($d) ) continue;
            $amt  = self::to_fa_digits( number_format( (int)($d['amount'] ?? 0) ) );
            $nm   = $d['name'] ?? '—';
            $tcid = $d['chat_id'] ?? '';
            $date = ! empty($d['ts']) ? wp_date('Y/m/d H:i', (int)$d['ts']) : '';
            $txt  = "💰 شارژ کیف پول #W{$pid}\n👤 {$nm}\n🔑 `{$tcid}`\n💵 {$amt} تومان\n🕔 {$date}";
            GRB_API::send_message_formatted( $chat_id, $txt, GRB_API::inline_keypad([
                [ GRB_API::inline_button( "wok:{$pid}", '✅ تأیید' ), GRB_API::inline_button( "wno:{$pid}", '❌ رد' ) ],
            ]), null );
        }

        foreach ( $mrows as $r ) {
            $pid = (int) substr( $r->option_name, strlen('grb_mp_pending_') );
            $d   = maybe_unserialize( $r->option_value );
            if ( ! is_array($d) ) continue;
            $amt   = self::to_fa_digits( number_format( (int)($d['amount'] ?? 0) ) );
            $nm    = $d['name'] ?? '—';
            $tcid  = $d['chat_id'] ?? '';
            $title = $d['title'] ?? '';
            $date  = ! empty($d['ts']) ? wp_date('Y/m/d H:i', (int)$d['ts']) : '';
            $txt   = "💵 رسید خرید #{$pid}\n🎁 {$title}\n👤 {$nm}\n🔑 `{$tcid}`\n💰 {$amt} تومان\n🕔 {$date}";
            GRB_API::send_message_formatted( $chat_id, $txt, GRB_API::inline_keypad([
                [ GRB_API::inline_button( "mpok:{$pid}", '✅ تأیید' ), GRB_API::inline_button( "mpno:{$pid}", '❌ رد' ) ],
            ]), null );
        }
    }

    /**
     * مرحله ۲ همگانی: متن دریافت شد → نمایش پیش‌نمایش و تأیید
     */
    private static function admin_process_broadcast_text( string $chat_id, string $text, string $photo = '' ): void {
        if ( strlen($text) > 3000 ) {
            GRB_API::send_message( $chat_id,
                "⚠️ متن خیلی طولانی است (حداکثر ۳۰۰۰ کاراکتر).\nدوباره بفرستید یا لغو کنید.",
                null, self::admin_cancel_keyboard()
            );
            return;
        }
        if ( $text === '' && $photo === '' ) {
            GRB_API::send_message( $chat_id,
                "⚠️ متن یا عکسی دریافت نشد. دوباره بفرستید یا لغو کنید.",
                null, self::admin_cancel_keyboard()
            );
            return;
        }

        global $wpdb;
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}grb_users");
        $total_fa = self::to_fa_digits( (string) $total );

        // ذخیره متن در state_data
        $user = GRB_Database::get_user( $chat_id );
        $sd = GRB_Database::get_state_data( $user );
        $sd['admin_send_type']  = 'broadcast';
        $sd['admin_send_text']  = $text;
        $sd['admin_send_photo'] = $photo;
        GRB_Database::set_state( $chat_id, 'admin_send_confirm', $sd );

        $photo_line = $photo !== '' ? "🖼 *این پیام شامل یک عکس است*\n\n" : '';
        $body = $text !== '' ? ( mb_strlen($text) > 500 ? mb_substr($text, 0, 500) . '...' : $text ) : '(بدون متن — فقط عکس)';

        GRB_API::send_message_formatted( $chat_id,
            "📋 پیش‌نمایش پیام همگانی\n"
          . "━━━━━━━━━━━━━━━━━━━━\n\n"
          . "🎯 گیرندگان: *{$total_fa}* کاربر\n\n"
          . $photo_line
          . "📝 متن/کپشن پیام:\n"
          . "━━━━━━━━━━━━━━━━━━━━\n"
          . "{$body}\n"
          . "━━━━━━━━━━━━━━━━━━━━\n\n"
          . "آیا از ارسال این پیام به همه کاربران مطمئن هستید؟\n\n"
          . "⚠️ این عمل قابل بازگشت نیست.",
            null,
            self::admin_confirm_keyboard()
        );
    }

    /**
     * مرحله ۲ تکی (الف): chat_id دریافت شد → از متن می‌خوایم
     */
    private static function admin_process_single_target( string $chat_id, string $target ): void {
        $target = trim( $target );
        if ( $target === '' ) {
            GRB_API::send_message( $chat_id,
                "❌ ورودی خالی است. آیدی، یوزرنیم یا نام کاربر را وارد کنید.",
                null, self::admin_cancel_keyboard()
            );
            return;
        }

        // ۱) تطبیق دقیق با chat_id
        $target_user = GRB_Database::get_user( $target );

        // ۲) اگه chat_id نبود، با یوزرنیم/نام جستجو کن
        if ( ! $target_user ) {
            $matches = GRB_Database::find_users( $target, 10 );

            if ( count($matches) === 1 ) {
                $target_user = $matches[0];
                $target      = $target_user->chat_id;
            } elseif ( count($matches) > 1 ) {
                $list = "🔎 چند کاربر پیدا شد. آیدیِ دقیقِ یکی را کپی و ارسال کنید:\n"
                      . "━━━━━━━━━━━━━━━━━━━━\n\n";
                foreach ( $matches as $i => $m ) {
                    $num = self::to_fa_digits( (string)( $i + 1 ) );
                    $nm  = $m->first_name ? $m->first_name : 'بی‌نام';
                    $un  = ! empty($m->username) ? '@' . $m->username : '—';
                    $list .= "{$num}. 👤 {$nm}  |  🆔آیدی: {$un}\n`{$m->chat_id}`\n\n";
                }
                GRB_API::send_message( $chat_id, $list, null, self::admin_cancel_keyboard() );
                return; // در همین state می‌مونیم تا ادمین chat_id رو بفرسته
            } else {
                // هیچ کاربری پیدا نشد
                if ( strlen($target) < 20 ) {
                    GRB_API::send_message( $chat_id,
                        "⚠️ کاربری با این نام/یوزرنیم پیدا نشد.\n"
                      . "اگر مطمئنید، آیدیِ کاملِ روبیکا (chat_id) را بفرستید یا «❌ لغو» بزنید.",
                        null, self::admin_cancel_keyboard()
                    );
                    return;
                }
                // طولانیه → احتمالاً یک chat_id معتبره که هنوز /start نزده؛ اجازه بده ادامه بده
                GRB_API::send_message( $chat_id,
                    "⚠️ این آیدی در ربات ثبت نشده، ولی اگر معتبر باشد پیام ارسال می‌شود.",
                    null, self::admin_cancel_keyboard()
                );
            }
        }

        $user = GRB_Database::get_user( $chat_id );
        $sd = GRB_Database::get_state_data( $user );
        $sd['admin_send_type']        = 'single';
        $sd['admin_send_target']      = $target;
        $sd['admin_target_name']      = $target_user ? ( $target_user->first_name ?: 'کاربر' ) : 'ناشناخته';
        $sd['admin_target_username']  = ( $target_user && ! empty($target_user->username) ) ? $target_user->username : '';
        GRB_Database::set_state( $chat_id, 'admin_single_text', $sd );

        $target_name = $sd['admin_target_name'];
        $target_un   = $sd['admin_target_username'] !== '' ? '@' . $sd['admin_target_username'] : '—';

        GRB_API::send_message( $chat_id,
            "💬 ارسال پیام تکی\n"
          . "━━━━━━━━━━━━━━━━━━━━\n\n"
          . "🎯 گیرنده: {$target_name}\n"
          . "🆔 آیدی: {$target_un}\n"
          . "🔑 chat_id: {$target}\n\n"
          . "حالا متن پیام را وارد کنید (یا یک *عکس* با کپشن دلخواه بفرستید).\n"
          . "✏️ بولد: **متن** • نقل‌قول: ابتدای خط > • لینک: [نوشته](https://...)",
            null,
            self::admin_cancel_keyboard()
        );
    }

    /**
     * مرحله ۲ تکی (ب): متن دریافت شد → نمایش پیش‌نمایش و تأیید
     */
    private static function admin_process_single_text( string $chat_id, string $text, string $photo = '' ): void {
        if ( strlen($text) > 3000 ) {
            GRB_API::send_message( $chat_id,
                "⚠️ متن خیلی طولانی است (حداکثر ۳۰۰۰ کاراکتر).\nدوباره بفرستید یا لغو کنید.",
                null, self::admin_cancel_keyboard()
            );
            return;
        }
        if ( $text === '' && $photo === '' ) {
            GRB_API::send_message( $chat_id,
                "⚠️ متن یا عکسی دریافت نشد. دوباره بفرستید یا لغو کنید.",
                null, self::admin_cancel_keyboard()
            );
            return;
        }

        $user = GRB_Database::get_user( $chat_id );
        $sd = GRB_Database::get_state_data( $user );
        $sd['admin_send_text']  = $text;
        $sd['admin_send_photo'] = $photo;
        GRB_Database::set_state( $chat_id, 'admin_send_confirm', $sd );

        $target      = $sd['admin_send_target']  ?? '';
        $target_name = $sd['admin_target_name']  ?? 'کاربر';

        $photo_line = $photo !== '' ? "🖼 *این پیام شامل یک عکس است*\n\n" : '';
        $body = $text !== '' ? ( mb_strlen($text) > 500 ? mb_substr($text, 0, 500) . '...' : $text ) : '(بدون متن — فقط عکس)';

        GRB_API::send_message_formatted( $chat_id,
            "📋 پیش‌نمایش پیام تکی\n"
          . "━━━━━━━━━━━━━━━━━━━━\n\n"
          . "🎯 گیرنده: {$target_name}\n"
          . "🆔 آیدی: {$target}\n\n"
          . $photo_line
          . "📝 متن/کپشن پیام:\n"
          . "━━━━━━━━━━━━━━━━━━━━\n"
          . "{$body}\n"
          . "━━━━━━━━━━━━━━━━━━━━\n\n"
          . "آیا از ارسال این پیام مطمئن هستید؟",
            null,
            self::admin_confirm_keyboard()
        );
    }

    /**
     * مرحله ۳: ارسال نهایی (همگانی یا تکی)
     */
    private static function admin_execute_send( string $chat_id ): void {
        $user = GRB_Database::get_user( $chat_id );
        if ( ! $user ) return;
        $sd = GRB_Database::get_state_data( $user );

        $type  = $sd['admin_send_type'] ?? '';
        $text  = (string) ( $sd['admin_send_text'] ?? '' );
        $photo = (string) ( $sd['admin_send_photo'] ?? '' );

        if ( $text === '' && $photo === '' ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            GRB_API::send_message( $chat_id,
                "❌ متن یا عکسی برای ارسال یافت نشد.",
                null, self::admin_reply_keyboard()
            );
            return;
        }

        // پاک کردن state قبل از شروع
        GRB_Database::set_state( $chat_id, 'idle' );

        if ( $type === 'single' ) {
            $target = (string) ( $sd['admin_send_target'] ?? '' );
            if ( ! $target ) {
                GRB_API::send_message( $chat_id, "❌ آیدی گیرنده یافت نشد.", null, self::admin_reply_keyboard() );
                return;
            }

            // ارسال
            if ( $photo !== '' ) {
                $cache = [];
                $res = self::admin_send_media( $target, $photo, $text, $cache );
            } else {
                $res = GRB_API::send_message_custom( $target, $text );
            }

            if ( $res['ok'] ?? false ) {
                GRB_API::send_message( $chat_id,
                    "✅ پیام با موفقیت ارسال شد به:\n🆔 {$target}",
                    null, self::admin_reply_keyboard()
                );
            } else {
                $err = $res['error'] ?? 'خطای ناشناخته';
                GRB_API::send_message( $chat_id,
                    "❌ ارسال ناموفق بود.\nخطا: {$err}",
                    null, self::admin_reply_keyboard()
                );
            }
            return;
        }

        if ( $type === 'broadcast' ) {
            // اعلام شروع
            global $wpdb;
            $recipients = $wpdb->get_col("SELECT chat_id FROM {$wpdb->prefix}grb_users");
            $total = count( $recipients );
            $total_fa = self::to_fa_digits( (string) $total );

            GRB_API::send_message( $chat_id,
                "🚀 ارسال همگانی شروع شد...\n"
              . "🎯 تعداد گیرندگان: {$total_fa}\n\n"
              . "این فرایند چند دقیقه طول می‌کشد. لطفاً صبر کنید.\n"
              . "نتیجه نهایی به شما اطلاع داده می‌شود.",
                null, self::admin_reply_keyboard()
            );

            // اجرای ارسال در همین درخواست
            // برای جلوگیری از timeout، حداکثر زمان اجرا رو افزایش می‌دیم
            @set_time_limit( 600 );
            @ignore_user_abort( true );

            $success = 0;
            $failed  = 0;
            $started = time();
            $cache   = []; // کش بایت‌های عکس (فقط یک‌بار دانلود می‌شود)

            foreach ( $recipients as $recipient_id ) {
                if ( $photo !== '' ) {
                    $res = self::admin_send_media( $recipient_id, $photo, $text, $cache );
                } else {
                    $res = GRB_API::send_message_custom( $recipient_id, $text );
                }
                if ( $res['ok'] ?? false ) {
                    $success++;
                } else {
                    $failed++;
                }
                // پاوز کوچک بین هر پیام تا rate limit نخوریم (۲۰ پیام در ثانیه)
                usleep( 50_000 ); // ۵۰ میلی‌ثانیه

                // محافظت در برابر اجرای خیلی طولانی
                if ( time() - $started > 580 ) {
                    GRB_API::send_message( $chat_id,
                        "⚠️ زمان اجرا تموم شد.\n"
                      . "✅ ارسال شده: " . self::to_fa_digits( (string) $success ) . "\n"
                      . "❌ ناموفق: " . self::to_fa_digits( (string) $failed ) . "\n"
                      . "⏸️ باقی‌مانده: " . self::to_fa_digits( (string) ($total - $success - $failed) ),
                        null, self::admin_reply_keyboard()
                    );
                    return;
                }
            }

            $success_fa = self::to_fa_digits( (string) $success );
            $failed_fa  = self::to_fa_digits( (string) $failed );
            $time_fa    = self::to_fa_digits( (string) (time() - $started) );

            GRB_API::send_message( $chat_id,
                "✅ ارسال همگانی تکمیل شد\n"
              . "━━━━━━━━━━━━━━━━━━━━\n\n"
              . "✅ ارسال موفق: {$success_fa} نفر\n"
              . "❌ ناموفق: {$failed_fa} نفر\n"
              . "⏱️ زمان: {$time_fa} ثانیه",
                null, self::admin_reply_keyboard()
            );
            return;
        }

        GRB_API::send_message( $chat_id, "❌ نوع ارسال نامشخص.", null, self::admin_reply_keyboard() );
    }

    /**
     * ارسال یک عکس به یک گیرنده.
     * اول با file_id تلاش می‌کند؛ اگر نشد، یک‌بار بایت‌ها را دانلود و کش می‌کند
     * و برای بقیه‌ی گیرنده‌ها از همان بایت‌ها استفاده می‌کند.
     *
     * @param array $cache کش مشترک بین فراخوانی‌ها (با reference پاس داده می‌شود)
     */
    private static function admin_send_media( string $recipient, string $file_id, string $caption, array &$cache ): array {
        // اگر بایت‌ها از قبل کش شده، مستقیم از همان استفاده کن
        if ( ! empty( $cache['bytes'] ) ) {
            return GRB_API::send_media_from_bytes( $recipient, $cache['bytes'], 'photo.' . ( $cache['ext'] ?? 'jpg' ), 'Image', $caption, true );
        }

        // تلاش اول: ارسال با همان file_id (کپشن با نشانه‌های سفارشی فرمت می‌شود)
        $r = GRB_API::send_file( $recipient, $file_id, $caption, null, true );
        if ( ! empty( $r['ok'] ) ) {
            return $r;
        }

        // fallback: یک‌بار دانلود و کش
        if ( empty( $cache['tried_dl'] ) ) {
            $cache['tried_dl'] = true;
            $finfo = GRB_API::get_file( $file_id );
            $url   = $finfo['data']['file_url'] ?? $finfo['data']['download_url'] ?? $finfo['data']['url'] ?? '';
            if ( ! empty( $finfo['ok'] ) && $url ) {
                $dl = GRB_API::download_file( $url );
                if ( ! empty( $dl['ok'] ) ) {
                    $cache['bytes'] = $dl['bytes'];
                    $cache['ext']   = $dl['ext'] ?: 'jpg';
                }
            }
        }

        if ( ! empty( $cache['bytes'] ) ) {
            return GRB_API::send_media_from_bytes( $recipient, $cache['bytes'], 'photo.' . $cache['ext'], 'Image', $caption, true );
        }

        return $r; // هر دو روش ناموفق
    }

    public static function show_main_menu( string $chat_id, string $first_name, bool $is_new_user = false ): void {
        $name = trim( (string) $first_name );
        if ( $name === '' ) $name = 'کاربر';

        $link = 'https://Rubika.ir/Bluegard';

        $l1   = "✨ سلام {$name} عزیز!";
        $l2   = "به خانواده Bluegard خوش اومدی 💙";
        $l3   = "اینجا می‌تونی به مجموعه‌ای از خدمات کاربردی دسترسی داشته باشی:";
        $l4   = "🎮 بازی و سرگرمی 🤖 هوش مصنوعی 📲\n"
              . "🛍️ خدمات مجازی  📥 روبینو دانلودر🛡️ \n"
              . "🛃رفع تعلیق حساب👮مدیریت حرفه‌ای‌گروه🎲";
        $l5   = "━━━━━━━━━━━━━━━";
        $l6   = "💡 همه خدمات مورد نیازت فقط با چند کلیک در دسترسه. ⚡ سریع، ساده و با پشتیبانی فعال";
        $l7   = "━━━━━━━━━━━━━━━";
        $l8   = "🔥 Bluegard | همراه همیشگی شما";

        $plain = "{$l1}\n\n{$l2}\n\n{$l3}\n\n{$l4}\n\n{$l5}\n{$l6}\n{$l7}\n\n{$l8}";

        // offset بر اساسِ موقعیتِ بایتیِ واقعی → طولِ UTF-16 (مطمئن‌تر از محاسبه‌ی دستی)
        $off_at = function ( $byte_pos ) use ( $plain ) {
            return GRB_API::utf16_length( substr( $plain, 0, (int) $byte_pos ) );
        };

        // l1: نامِ کاربر → Bold (دقیقاً بعد از «✨ سلام »)
        $off_name = GRB_API::utf16_length( "✨ سلام " );
        $len_name = GRB_API::utf16_length( $name );

        // l2: «Bluegard» اول → Link
        $pos_b1 = strpos( $plain, 'Bluegard' );        // اولین Bluegard (خطِ ۲)
        $off_b1 = $off_at( $pos_b1 );
        $len_b  = GRB_API::utf16_length( 'Bluegard' );

        // l4: لیستِ خدمات → Quote
        $pos_q  = strpos( $plain, $l4 );
        $off_q  = $off_at( $pos_q );
        $len_q  = GRB_API::utf16_length( $l4 );

        // l8: «Bluegard» آخر → Bold + Link
        $pos_b2 = strrpos( $plain, 'Bluegard' );       // آخرین Bluegard (خطِ ۸)
        $off_b2 = $off_at( $pos_b2 );

        $parts = [
            // اسم کاربر: Bold
            [ 'type' => 'Bold', 'from_index' => $off_name, 'length' => $len_name ],
            // Bluegard اول: Link
            [
                'type'       => 'Link',
                'from_index' => $off_b1,
                'length'     => $len_b,
                'link_url'   => $link,
                'link'       => [ 'type' => 'hyperlink', 'hyperlink_data' => [ 'url' => $link ] ],
            ],
            // لیست خدمات: Quote
            [ 'type' => 'Quote', 'from_index' => $off_q, 'length' => $len_q ],
            // Bluegard آخر: Bold
            [ 'type' => 'Bold',  'from_index' => $off_b2, 'length' => $len_b ],
            // Bluegard آخر: Link
            [
                'type'       => 'Link',
                'from_index' => $off_b2,
                'length'     => $len_b,
                'link_url'   => $link,
                'link'       => [ 'type' => 'hyperlink', 'hyperlink_data' => [ 'url' => $link ] ],
            ],
        ];

        $kb   = self::main_reply_keyboard( $chat_id );
        $body = [
            'chat_id'              => $chat_id,
            'text'                 => $plain,
            'disable_notification' => false,
            'metadata'             => [ 'meta_data_parts' => $parts ],
        ];
        if ( $kb ) {
            $body['chat_keypad']      = $kb;
            $body['chat_keypad_type'] = 'New';
        }
        GRB_API::send_raw( 'sendMessage', $body );
    }

    /** زیرمنوی «سفارش جدید» */
    private static function show_shop_menu( string $chat_id, string $first_name ): void {
        $smm_on       = class_exists('GRB_Services')  && GRB_Services::is_enabled();
        $vnumber_on   = class_exists('GRB_Vnumber')   && GRB_Vnumber::is_enabled();
        $unsuspend_on = class_exists('GRB_Unsuspend') && GRB_Unsuspend::is_enabled();

        // چک کن آیا دسته‌های روبیکا وجود دارن
        $has_rubika = $smm_on && count( GRB_Services::get_categories_by_platform('rubika') ) > 0;
        $has_other  = $smm_on && count( GRB_Services::get_categories_by_platform('other')  ) > 0;

        $hidden = self::get_hidden_buttons();
        $rows   = [];

        // ردیف ۱: خرید VPN — تمام عرض
        if ( ! in_array('m:shop:vpn', $hidden, true) ) {
            $rows[] = [ GRB_API::inline_button('m:shop:vpn', '🔐 خرید VPN') ];
        }

        // ردیف ۲: خدمات روبیکا | خدمات سایر شبکه‌ها
        if ( ! in_array('m:shop:smm', $hidden, true) ) {
            if ( $has_rubika && $has_other ) {
                $rows[] = [
                    GRB_API::inline_button('m:shop:smm_rubika', '📱 خدمات روبیکا'),
                    GRB_API::inline_button('m:shop:smm_other',  '🌐 سایر شبکه‌ها'),
                ];
            } elseif ( $has_rubika ) {
                $rows[] = [ GRB_API::inline_button('m:shop:smm_rubika', '📱 خدمات روبیکا') ];
            } elseif ( $has_other ) {
                $rows[] = [ GRB_API::inline_button('m:shop:smm_other', '🌐 خدمات شبکه‌های اجتماعی') ];
            } elseif ( $smm_on ) {
                $rows[] = [ GRB_API::inline_button('m:shop:smm', '🚀 خدمات شبکه‌های اجتماعی') ];
            }
        }

        // ردیف ۳: کانفیگ رایگان — تمام عرض
        if ( ! in_array('m:shop:trial', $hidden, true) ) {
            $rows[] = [ GRB_API::inline_button('m:shop:trial', '🧪 کانفیگ رایگان') ];
        }

        // ردیف ۴: شماره مجازی | رفع تعلیق روبیکا
        $vnum_hide = in_array('m:shop:vnumber', $hidden, true);
        $unsus_hide = in_array('m:shop:unsuspend', $hidden, true);
        if ( $vnumber_on && $unsuspend_on ) {
            $row4 = [];
            if ( ! $vnum_hide )  $row4[] = GRB_API::inline_button('m:shop:vnumber',   '📱 شماره مجازی');
            if ( ! $unsus_hide ) $row4[] = GRB_API::inline_button('m:shop:unsuspend', '🔓 رفع تعلیق روبیکا');
            if ( ! empty($row4) ) $rows[] = $row4;
        } elseif ( $vnumber_on && ! $vnum_hide ) {
            $rows[] = [ GRB_API::inline_button('m:shop:vnumber', '📱 شماره مجازی') ];
        } elseif ( $unsuspend_on && ! $unsus_hide ) {
            $rows[] = [ GRB_API::inline_button('m:shop:unsuspend', '🔓 رفع تعلیق روبیکا') ];
        }

        // بازگشت
        $rows[] = [ GRB_API::inline_button('back:menu', '↩️ بازگشت') ];

        // این منو همیشه شیشه‌ای (inline) نمایش داده می‌شه — حتی در حالت دکمه‌های متنی
        GRB_API::send_message(
            $chat_id,
            "🛒 سفارش جدید\n\nچه نوع سرویسی می‌خواهید سفارش دهید؟",
            GRB_API::inline_keypad( $rows ),
            null,
            true
        );
    }

    /** زیرمنوی «سفارشات من» */
    private static function show_orders_menu( string $chat_id ): void {
        $rows = [];

        // پیگیری کانفیگ (VPN)
        $rows[] = [ GRB_API::inline_button('m:orders:vpn', '🔐 پیگیری کانفیگ') ];

        // پیگیری خدمات شبکه‌های اجتماعی
        if ( class_exists('GRB_Services') && GRB_Services::is_enabled() ) {
            $rows[] = [ GRB_API::inline_button('m:orders:smm', '🚀 پیگیری خدمات') ];
        }

        // بازگشت
        $rows[] = [ GRB_API::inline_button('back:menu', '↩️ بازگشت') ];

        GRB_API::send_message(
            $chat_id,
            "📦 سفارشات

کدام سفارش‌ها را می‌خواهید پیگیری کنید؟",
            null,
            GRB_API::chat_keypad( $rows )
        );
    }

        private static function show_product_list( string $chat_id, string $first_name ): void {
        if ( ! class_exists('GCS_Product') ) {
            GRB_API::send_message( $chat_id, "❌ افزونه فروشگاه فعال نیست.", null, self::main_reply_keyboard() );
            return;
        }

        $products = GCS_Product::get_all_active();
        if ( empty($products) ) {
            GRB_API::send_message( $chat_id,
                "🛒 *فروشگاه گیفت‌کارت*\n\nدر حال حاضر محصولی موجود نیست.\nبعداً مراجعه کنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        $product_ids = array_column( $products, 'id' );
        $stocks      = GCS_Product::get_all_stocks( array_map('intval', $product_ids) );

        $available = [];
        foreach ( $products as $p ) {
            if ( ((int)( $stocks[(int)$p->id] ?? 0 )) > 0 ) {
                $available[] = $p;
            }
        }

        if ( empty($available) ) {
            GRB_API::send_message( $chat_id,
                "🛒 *فروشگاه گیفت‌کارت*\n\nموجودی همه محصولات تمام شده.\nبعداً مراجعه کنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        $available = array_slice( $available, 0, 20 );

        $msg = "🛍️ *سلام {$first_name} عزیز!*\n\n"
             . "به فروشگاه گیفت‌کارت خوش آمدید.\n"
             . "روی سرویس مورد نظرت بزن 👇";

        // ─── دکمه‌های شیشه‌ای (inline) — هر سرویس یک دکمه ───
        $idx_map     = [];
        $label_map   = [];
        $inline_rows = [];
        $i = 1;
        foreach ( $available as $p ) {
            $price = number_format( (int)$p->price );
            $label = "🎁 {$p->title} — {$price} تومان";
            $inline_rows[] = [ GRB_API::inline_button( 'p:' . (int)$p->id, $label ) ];
            $idx_map[ $i ] = (int) $p->id;
            $label_map[ self::normalize_text( $label ) ] = (int) $p->id;
            $i++;
        }
        $inline_rows[] = [ GRB_API::inline_button('back:menu', '🏠 منوی اصلی') ];

        // نقشه‌ها در state ذخیره می‌شن (پشتیبان: تطبیق برچسب + تایپ عدد)
        $user = GRB_Database::get_user( $chat_id );
        if ( $user ) {
            $sd = GRB_Database::get_state_data( $user );
            $sd['shop_idx_map']   = $idx_map;
            $sd['shop_label_map'] = $label_map;
            $sd['shop_shown_at']  = time();
            GRB_Database::set_state( $chat_id, 'idle', $sd );
        }

        GRB_API::send_message(
            $chat_id,
            $msg,
            GRB_API::inline_keypad( $inline_rows ),
            self::main_reply_keyboard( $chat_id )
        );
    }

    private static function find_product_by_label( string $label ): ?object {
        $label_norm = self::normalize_text( $label );
        if ( ! $label_norm ) return null;

        $products = GCS_Product::get_all_active();
        foreach ( $products as $p ) {
            $title_norm = self::normalize_text( (string) $p->title );
            if ( ! $title_norm ) continue;
            if ( mb_strpos( $label_norm, $title_norm ) !== false ) {
                return $p;
            }
        }
        return null;
    }

    public static function show_product_detail( string $chat_id, int $product_id, string $first_name = '' ): void {
        $product = GCS_Product::get( $product_id );

        if ( ! $product || ! $product->is_active ) {
            GRB_API::send_message( $chat_id, "❌ محصول یافت نشد.", null, self::main_reply_keyboard() );
            return;
        }

        $stock = GCS_Product::get_stock( $product_id );
        if ( $stock <= 0 ) {
            GRB_API::send_message( $chat_id,
                "❌ متأسفانه موجودی *{$product->title}* تمام شده است.\n\n"
              . "برای دیدن سایر محصولات /start بزنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        $user = GRB_Database::get_user( $chat_id );
        if ( $user ) {
            $sd = GRB_Database::get_state_data( $user );
            $sd['last_viewed_product'] = $product_id;
            GRB_Database::set_state( $chat_id, 'idle', $sd );
        }

        $price_fmt = number_format( (int)$product->price );
        $desc      = ( $product->description ) ? "\n\n> 📝 {$product->description}" : '';

        // موجودی کیف پول کاربر
        $wallet_balance = GRB_Wallet::get_balance( $chat_id );
        $product_price  = (int) $product->price;
        $has_enough     = $wallet_balance >= $product_price;
        $balance_fmt    = number_format( $wallet_balance );

        // تخفیف کاربر
        $user_discount = class_exists('GRB_Pricing') ? GRB_Pricing::get_user_discount( $chat_id ) : 0;

        $text = "🎁 **{$product->title}**{$desc}\n\n"
              . "💰 قیمت: **{$price_fmt} تومان**\n"
              . "📦 وضعیت موجودی: ✅ موجود\n";

        if ( $user_discount > 0 ) {
            $discounted_unit = (int) round( $product_price * (100 - $user_discount) / 100 );
            $disc_fmt = number_format( $discounted_unit );
            $text .= "🎉 تخفیف ویژه شما: *{$user_discount}٪*\n";
            $text .= "💎 قیمت برای شما: *{$disc_fmt} تومان*\n";
        }

        if ( $wallet_balance > 0 ) {
            $text .= "💎 موجودی کیف پول: *{$balance_fmt} تومان*\n";
        }

        // قیمت پایه پس از تخفیف کاربر
        $base_after_user_disc = $user_discount > 0
            ? (int) round( $product_price * (100 - $user_discount) / 100 )
            : $product_price;

        // ─── چک کد تخفیف فعال کاربر ───
        $effective_price = $base_after_user_disc;
        $active_coupon   = self::get_user_coupon_code( $chat_id );
        $coupon_check    = null;
        if ( $active_coupon !== '' ) {
            $coupon_check = self::check_coupon_for_product( $active_coupon, $product_id, $base_after_user_disc, $chat_id );
            if ( $coupon_check['valid'] ) {
                $effective_price = (int) $coupon_check['final_price'];
                $text .= "\n🎟 *کد تخفیف فعال: {$active_coupon}*\n";
                $text .= "💸 {$coupon_check['discount_text']}\n";
                $text .= "✨ قیمت نهایی: *" . number_format($effective_price) . " تومان*\n";
            } else {
                $text .= "\n⚠️ کد تخفیف «{$active_coupon}» قابل اعمال نیست:\n";
                $text .= "_{$coupon_check['error']}_\n";
                $text .= "برای حذف: /uncoupon\n";
            }
        }

        $text .= "\nروش پرداخت را انتخاب کنید:";

        $rows = [];

        // ─── پرداخت از کیف پول (در صورت کفایت موجودی) ───
        if ( $wallet_balance >= $effective_price ) {
            $rows[] = [ GRB_API::inline_button( 'wpay:'.$product_id, "💎 پرداخت از کیف پول — " . number_format($effective_price) . " تومان" ) ];
        }

        // ─── پرداخت آنلاین ───
        $rows[] = [ GRB_API::inline_button( 'buy:'.$product_id, "💳 پرداخت آنلاین — " . number_format($effective_price) . " تومان" ) ];

        // ─── خرید عمده + کد تخفیف ───
        $rows[] = [
            GRB_API::inline_button( 'bulk:'.$product_id, "🛒 خرید عمده" ),
            GRB_API::inline_button( 'coupon:'.$product_id, "🎟 کد تخفیف" ),
        ];

        // ─── کارت‌به‌کارت (در صورت فعال بودن) ───
        if ( class_exists('GCS_Manual_Payment') && GCS_Manual_Payment::is_enabled() ) {
            $rows[] = [ GRB_API::inline_button( 'manual:'.$product_id, '💵 کارت‌به‌کارت' ) ];
        }

        $rows[] = [ GRB_API::inline_button( 'back:shop', '↩️ بازگشت به لیست' ) ];
        $rows[] = [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ];

        GRB_API::send_message_formatted( $chat_id, $text, GRB_API::inline_keypad($rows), null );
    }

    private static function initiate_purchase( string $chat_id, int $product_id, string $first_name ): void {
        if ( ! class_exists('GCS_Order') || ! class_exists('GCS_Payment') ) {
            GRB_API::send_message( $chat_id, "❌ سیستم پرداخت در دسترس نیست.", null, self::main_reply_keyboard() );
            return;
        }

        $product = GCS_Product::get( $product_id );
        if ( ! $product || ! $product->is_active ) {
            GRB_API::send_message( $chat_id, "❌ خطا: محصول یافت نشد.", null, self::main_reply_keyboard() );
            return;
        }

        $stock = GCS_Product::get_stock( $product_id );
        if ( $stock <= 0 ) {
            GRB_API::send_message( $chat_id,
                "❌ متأسفانه موجودی تمام شد.\n\nلطفاً /start بزنید و محصول دیگری انتخاب کنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        // ─── محاسبه قیمت نهایی (تخفیف کاربر + کد تخفیف) ───
        $user_discount = class_exists('GRB_Pricing') ? GRB_Pricing::get_user_discount( $chat_id ) : 0;
        $base_price = $user_discount > 0
            ? (int) round( $product->price * (100 - $user_discount) / 100 )
            : (int) $product->price;

        // اعمال کد تخفیف اگه فعاله
        $final_amount    = $base_price;
        $coupon_discount = 0;
        $coupon_code     = '';
        $active_coupon = self::get_user_coupon_code( $chat_id );
        if ( $active_coupon !== '' ) {
            $check = self::check_coupon_for_product( $active_coupon, $product_id, $base_price, $chat_id );
            if ( $check['valid'] ) {
                $final_amount    = (int) $check['final_price'];
                $coupon_discount = (int) $check['discount_amount'];
                $coupon_code     = $active_coupon;
            }
        }

        $order_id = GCS_Order::create([
            'user_id'         => 0,
            'product_id'      => $product_id,
            'buyer_name'      => $first_name ?: 'کاربر روبیکا',
            'buyer_email'     => '',
            'buyer_phone'     => $chat_id,
            'amount'          => $final_amount,
            'source' => 'rubika',
            'coupon_code'     => $coupon_code,
            'coupon_discount' => $coupon_discount,
        ]);

        if ( ! $order_id ) {
            GRB_API::send_message( $chat_id,
                "❌ خطا در ثبت سفارش. لطفاً دوباره امتحان کنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        GRB_Database::link_order( $order_id, $chat_id, 'paid' );

        $callback_url = self::build_callback_url( $order_id, $chat_id );

        $description = "خرید {$product->title} — سفارش #{$order_id}" . ($coupon_code ? " (کد {$coupon_code})" : '');
        $result      = GCS_Payment::request(
            $final_amount,
            $description,
            '',
            '',
            $callback_url
        );

        if ( ! empty($result['error']) ) {
            GCS_Order::mark_failed( $order_id );
            GRB_API::send_message( $chat_id,
                "❌ خطا در ایجاد لینک پرداخت:\n_{$result['error']}_\n\nلطفاً دوباره امتحان کنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        $authority = $result['authority'];
        GCS_Order::set_authority( $order_id, $authority );
        $pay_url    = GCS_Payment::gateway_url( $authority );
        $price_fmt  = number_format( $final_amount );
        $orig_fmt   = number_format( (int)$product->price );

        // ─── پیام تأیید سفارش با Bold + Quote + Link دستی ───
        $label_pay  = '💳 برای پرداخت آنلاین کلیک کنید';

        // خط‌های ثابت متن (plain)
        $l_title    = '✅ سفارش شما ثبت شد!';
        $l_product  = "🎁 محصول:\n{$product->title}";
        $l_price    = "💰 مبلغ:\n{$price_fmt} تومان";
        $l_order    = "🔢 شماره سفارش: #{$order_id}";
        $l_sep      = '━━━━━━━━━━━━━━━━━━━━';
        $l_linkhead = '🔗 لینک پرداخت:';
        $l_footer1  = '⏱️ این لینک ۳۰ دقیقه اعتبار دارد.';
        $l_footer2  = 'پس از پرداخت موفق، کد گیفت‌کارت همین‌جا برایتان ارسال می‌شود 🎉';

        // اگه تخفیف داره خط قیمت رو override کن
        if ( $coupon_code !== '' || $user_discount > 0 ) {
            $l_price = "💰 مبلغ اصلی: {$orig_fmt} تومان";
            if ( $user_discount > 0 ) {
                $l_price .= "\n🎉 تخفیف کاربر: {$user_discount}٪";
            }
            if ( $coupon_code !== '' ) {
                $l_price .= "\n🎟 کد تخفیف: {$coupon_code} (-" . number_format($coupon_discount) . " تومان)";
            }
            $l_price .= "\n✨ مبلغ نهایی: {$price_fmt} تومان";
        }

        $plain_text = "{$l_title}\n\n{$l_product}\n{$l_price}\n{$l_order}\n\n{$l_sep}\n{$l_linkhead}\n{$label_pay}\n\n{$l_footer1}\n{$l_footer2}";

        // محاسبه offset‌های UTF-16
        $off_title     = 0;
        $len_title     = GRB_API::utf16_length( $l_title );

        $off_product_val = $len_title + 2  // \n\n
                         + GRB_API::utf16_length( "🎁 محصول:\n" );
        $len_product_val = GRB_API::utf16_length( $product->title );

        // offset شروع مقدار قیمت (بعد از «💰 مبلغ:»)
        $price_label     = '💰 مبلغ:';
        $off_price_block = $off_product_val + $len_product_val + 1  // \n بعد از عنوان محصول
                         + GRB_API::utf16_length( $price_label ) + 1; // \n بعد از «💰 مبلغ:»
        $len_price_block = GRB_API::utf16_length( "{$price_fmt} تومان" );

        $off_label = $off_price_block + $len_price_block + 1  // \n
                   + GRB_API::utf16_length( $l_order ) + 2    // \n\n
                   + GRB_API::utf16_length( $l_sep ) + 1      // \n
                   + GRB_API::utf16_length( $l_linkhead ) + 1; // \n
        $len_label = GRB_API::utf16_length( $label_pay );

        $parts_order = [
            // Bold روی «سفارش شما ثبت شد!»
            [ 'type' => 'Bold',  'from_index' => $off_title,     'length' => $len_title ],
            // Quote روی نام محصول
            [ 'type' => 'Quote', 'from_index' => $off_product_val, 'length' => $len_product_val ],
            // Quote روی مبلغ
            [ 'type' => 'Quote', 'from_index' => $off_price_block, 'length' => $len_price_block ],
            // Quote + Bold + Link روی دکمه پرداخت
            [ 'type' => 'Quote', 'from_index' => $off_label,     'length' => $len_label ],
            [ 'type' => 'Bold',  'from_index' => $off_label,     'length' => $len_label ],
            [
                'type'       => 'Link',
                'from_index' => $off_label,
                'length'     => $len_label,
                'link_url'   => $pay_url,
                'link'       => [ 'type' => 'hyperlink', 'hyperlink_data' => [ 'url' => $pay_url ] ],
            ],
        ];

        $kb     = self::main_reply_keyboard();
        $body_o = [
            'chat_id'              => $chat_id,
            'text'                 => $plain_text,
            'disable_notification' => false,
            'metadata'             => [ 'meta_data_parts' => $parts_order ],
        ];
        if ( $kb ) {
            $body_o['chat_keypad']      = $kb;
            $body_o['chat_keypad_type'] = 'New';
        }
        $res_o = GRB_API::send_raw( 'sendMessage', $body_o );
        if ( ! $res_o['ok'] ) {
            unset( $body_o['metadata'] );
            GRB_API::send_raw( 'sendMessage', $body_o );
        }
    }


    /**
     * ارسال پیام لینک پرداخت برای شماره مجازی و رفع تعلیق
     * bold+quote روی مبلغ، bold+quote+link روی دکمه پرداخت
     */
    private static function send_service_payment_message(
        string $chat_id,
        int    $request_id,
        int    $price,
        string $pay_url,
        string $footer_text
    ): void {
        $label_pay  = '💳 برای پرداخت آنلاین کلیک کنید';
        $price_fmt  = number_format( $price );

        $l_title    = '✅ لینک پرداخت آماده شد';
        $l_req      = "🔢 شماره درخواست: #{$request_id}";
        $l_price_lbl = '💰 مبلغ:';
        $l_price_val = "{$price_fmt} تومان";
        $l_sep       = '━━━━━━━━━━━━━━━━━━━━';
        $l_linkhead  = '🔗 لینک پرداخت:';
        $l_footer1   = '⏱️ این لینک ۳۰ دقیقه اعتبار دارد.';

        $plain_text = "{$l_title}\n\n{$l_req}\n{$l_price_lbl} {$l_price_val}\n\n{$l_sep}\n{$l_linkhead}\n{$label_pay}\n\n{$l_footer1}\n{$footer_text}";

        // محاسبه offset‌های UTF-16
        $off_title    = 0;
        $len_title    = GRB_API::utf16_length( $l_title );

        // مبلغ: بعد از «🔢 ... \n💰 مبلغ: »
        $off_price_val = $len_title + 2
                       + GRB_API::utf16_length( $l_req ) + 1
                       + GRB_API::utf16_length( $l_price_lbl ) + 1;  // فاصله
        $len_price_val = GRB_API::utf16_length( $l_price_val );

        // دکمه پرداخت: بعد از مبلغ + sep + linkhead
        $off_label = $off_price_val + $len_price_val + 2  // \n\n
                   + GRB_API::utf16_length( $l_sep ) + 1
                   + GRB_API::utf16_length( $l_linkhead ) + 1;
        $len_label = GRB_API::utf16_length( $label_pay );

        $parts = [
            [ 'type' => 'Bold',  'from_index' => $off_title,     'length' => $len_title ],
            [ 'type' => 'Bold',  'from_index' => $off_price_val,  'length' => $len_price_val ],
            [ 'type' => 'Quote', 'from_index' => $off_label,     'length' => $len_label ],
            [ 'type' => 'Bold',  'from_index' => $off_label,     'length' => $len_label ],
            [
                'type'       => 'Link',
                'from_index' => $off_label,
                'length'     => $len_label,
                'link_url'   => $pay_url,
                'link'       => [ 'type' => 'hyperlink', 'hyperlink_data' => [ 'url' => $pay_url ] ],
            ],
        ];

        $kb     = self::main_reply_keyboard( $chat_id );
        $body   = [
            'chat_id'              => $chat_id,
            'text'                 => $plain_text,
            'disable_notification' => false,
            'metadata'             => [ 'meta_data_parts' => $parts ],
        ];
        if ( $kb ) {
            $body['chat_keypad']      = $kb;
            $body['chat_keypad_type'] = 'New';
        }
        $res = GRB_API::send_raw( 'sendMessage', $body );
        if ( ! $res['ok'] ) {
            unset( $body['metadata'] );
            GRB_API::send_raw( 'sendMessage', $body );
        }
    }

    private static function build_callback_url( int $order_id, string $chat_id ): string {
        $page_id = (int) get_option('gcs_shop_page_id');
        $url     = $page_id ? get_permalink( $page_id ) : home_url('/');
        if ( ! $url ) $url = home_url('/');
        return add_query_arg([
            'gcs_callback' => 1,
            'order_id'     => $order_id,
            'grb_cid'      => rawurlencode( $chat_id ),
        ], $url );
    }

    public static function show_my_orders( string $chat_id ): void {
        global $wpdb;

        $paid_orders = [];
        $trial_orders = [];

        if ( class_exists('GCS_Order') ) {
            $paid_orders = $wpdb->get_results( $wpdb->prepare(
                "SELECT o.*, p.title as product_title
                 FROM {$wpdb->prefix}gcs_orders o
                 LEFT JOIN {$wpdb->prefix}gcs_products p ON p.id = o.product_id
                 WHERE o.buyer_phone = %s
                 ORDER BY o.created_at DESC
                 LIMIT 10",
                $chat_id
            ));
        }

        if ( class_exists('GCS_TrialOrder') ) {
            $trial_orders = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}gcs_trial_orders
                 WHERE buyer_phone = %s
                 ORDER BY created_at DESC
                 LIMIT 5",
                $chat_id
            ));
        }

        if ( empty($paid_orders) && empty($trial_orders) ) {
            GRB_API::send_message( $chat_id,
                "📦 *سفارشات شما*\n\nهنوز سفارشی ثبت نکرده‌اید.\n\nبرای خرید روی 🛒 *ثبت سفارش* بزنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        $text = "📦 *سفارشات شما*\n\nروی هر سفارش بزنید تا جزئیات را ببینید:";

        $inline_rows = [];

        if ( ! empty($paid_orders) ) {
            foreach ( $paid_orders as $o ) {
                $st_icon = ['paid'=>'✅','pending'=>'⏳','failed'=>'❌'][$o->status] ?? '•';
                $product = mb_substr( $o->product_title ?: 'محصول', 0, 22 );
                $inline_rows[] = [ GRB_API::inline_button( 'ord:' . (int)$o->id, "{$st_icon} سفارش #{$o->id} — {$product}" ) ];
            }
        }

        if ( ! empty($trial_orders) ) {
            foreach ( $trial_orders as $o ) {
                $st_icon = $o->status === 'delivered' ? '✅' : '❌';
                $inline_rows[] = [ GRB_API::inline_button( 'tord:' . (int)$o->id, "{$st_icon} کانفیگ تست #{$o->id}" ) ];
            }
        }

        $inline_rows[] = [ GRB_API::inline_button('back:menu', '🏠 منوی اصلی') ];

        GRB_API::send_message( $chat_id, $text, GRB_API::inline_keypad($inline_rows), self::main_reply_keyboard() );
    }

    /** جزئیات یک سفارش خاص */
    public static function show_order_detail( string $chat_id, int $order_id, bool $is_trial = false ): void {
        global $wpdb;

        if ( $is_trial ) {
            if ( ! class_exists('GCS_TrialOrder') ) {
                GRB_API::send_message( $chat_id, "❌ اطلاعات سفارش یافت نشد.", null, self::main_reply_keyboard() );
                return;
            }
            $o = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}gcs_trial_orders WHERE id=%d AND buyer_phone=%s",
                $order_id, $chat_id
            ));
            if ( ! $o ) {
                GRB_API::send_message( $chat_id, "❌ سفارش یافت نشد.", null, self::main_reply_keyboard() );
                return;
            }
            $st_icon = $o->status === 'delivered' ? '✅' : '❌';
            $st_text = $o->status === 'delivered' ? 'تحویل داده شد' : 'ناموفق';
            $date    = wp_date('Y/m/d H:i', strtotime($o->created_at));
            $text    = "🧪 *کانفیگ تست #{$o->id}*\n\n";
            $text   .= "{$st_icon} وضعیت: {$st_text}\n";
            $text   .= "📅 تاریخ: {$date}\n";
            if ( $o->status === 'delivered' && ! empty($o->gift_code) ) {
                $text .= "\n🔑 *کد کانفیگ:*\n`{$o->gift_code}`";
            }
        } else {
            if ( ! class_exists('GCS_Order') ) {
                GRB_API::send_message( $chat_id, "❌ اطلاعات سفارش یافت نشد.", null, self::main_reply_keyboard() );
                return;
            }
            $o = $wpdb->get_row( $wpdb->prepare(
                "SELECT o.*, p.title as product_title
                 FROM {$wpdb->prefix}gcs_orders o
                 LEFT JOIN {$wpdb->prefix}gcs_products p ON p.id = o.product_id
                 WHERE o.id=%d AND o.buyer_phone=%s",
                $order_id, $chat_id
            ));
            if ( ! $o ) {
                GRB_API::send_message( $chat_id, "❌ سفارش یافت نشد.", null, self::main_reply_keyboard() );
                return;
            }
            $st_icon = ['paid'=>'✅','pending'=>'⏳','failed'=>'❌'][$o->status] ?? '•';
            $st_text = ['paid'=>'پرداخت موفق','pending'=>'در انتظار تأیید','failed'=>'ناموفق'][$o->status] ?? $o->status;
            $product = $o->product_title ?: 'محصول حذف شده';
            $amount  = number_format( (int)$o->amount );
            $date    = wp_date('Y/m/d H:i', strtotime($o->created_at));
            $text    = "🛒 *سفارش #{$o->id}*\n\n";
            $text   .= "📦 محصول: {$product}\n";
            $text   .= "💰 مبلغ: {$amount} تومان\n";
            $text   .= "{$st_icon} وضعیت: {$st_text}\n";
            $text   .= "📅 تاریخ: {$date}\n";
            if ( $o->status === 'paid' && ! empty($o->gift_code) ) {
                $text .= "\n🔑 *کد محصول:*\n`{$o->gift_code}`";
            }
        }

        $rows = [
            [ GRB_API::inline_button('back:orders', '🔙 بازگشت به سفارشات') ],
            [ GRB_API::inline_button('back:menu',   '🏠 منوی اصلی') ],
        ];
        GRB_API::send_message( $chat_id, $text, GRB_API::inline_keypad($rows), self::main_reply_keyboard() );
    }

    // ─── خرید عمده ───────────────────────────────────────────────────────

    private static function show_bulk_quantity_prompt( string $chat_id, int $product_id, string $first_name ): void {
        if ( ! class_exists('GCS_Product') ) {
            GRB_API::send_message( $chat_id, "❌ سیستم خرید در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $product = GCS_Product::get( $product_id );
        if ( ! $product || ! $product->is_active ) {
            GRB_API::send_message( $chat_id, "❌ محصول یافت نشد.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $stock = GCS_Product::get_stock( $product_id );
        if ( $stock <= 0 ) {
            GRB_API::send_message( $chat_id, "❌ موجودی این محصول تمام شده است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        // ذخیره product_id در state
        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        $sd['bulk_product_id'] = $product_id;
        GRB_Database::set_state( $chat_id, 'awaiting_bulk_quantity', $sd );

        $price = (int) $product->price;
        $tiers_text = GRB_Pricing::format_bulk_tiers_text();
        $user_discount = GRB_Pricing::get_user_discount( $chat_id );

        $msg  = "🛒 *خرید عمده — {$product->title}*\n\n";
        $msg .= "💰 قیمت تک: " . number_format($price) . " تومان\n";
        $msg .= "📦 موجودی فعلی: {$stock} عدد\n\n";
        $msg .= "─────────────────\n";
        $msg .= "📊 *تخفیف عمده بر اساس تعداد:*\n";
        $msg .= $tiers_text . "\n";
        if ( $user_discount > 0 ) {
            $msg .= "🎉 شما {$user_discount}٪ تخفیف ویژه دارید که با تخفیف عمده جمع می‌شود.\n\n";
        }
        $msg .= "─────────────────\n\n";
        $msg .= "تعداد مورد نظر را وارد کنید (حداکثر {$stock}):";

        GRB_API::send_message( $chat_id, $msg, null,
            GRB_API::chat_keypad([
                [ GRB_API::inline_button('p:'.$product_id, '❌ انصراف') ],
            ])
        );
    }

    /**
     * هندلر state: کاربر داره تعداد عمده رو وارد می‌کنه
     */
    public static function handle_bulk_quantity_input( string $chat_id, string $text, string $first_name ): void {
        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        $product_id = (int) ( $sd['bulk_product_id'] ?? 0 );

        if ( ! $product_id ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            self::show_product_list( $chat_id, $first_name );
            return;
        }

        $quantity = (int) preg_replace('/[^\d]/', '', $text);
        if ( $quantity < 1 ) {
            GRB_API::send_message( $chat_id, "❌ تعداد نامعتبر. عدد مثبت وارد کنید.", null,
                GRB_API::chat_keypad([
                    [ GRB_API::inline_button('p:'.$product_id, '❌ انصراف') ],
                ])
            );
            return;
        }

        $product = GCS_Product::get( $product_id );
        if ( ! $product ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            GRB_API::send_message( $chat_id, "❌ محصول یافت نشد.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $stock = GCS_Product::get_stock( $product_id );
        if ( $quantity > $stock ) {
            GRB_API::send_message( $chat_id,
                "❌ موجودی کافی نیست. فقط {$stock} عدد در دسترس است.\n\nلطفاً تعداد کمتری وارد کنید:",
                null,
                GRB_API::chat_keypad([
                    [ GRB_API::inline_button('p:'.$product_id, '❌ انصراف') ],
                ])
            );
            return;
        }

        // ذخیره quantity در state
        $sd['bulk_quantity'] = $quantity;
        GRB_Database::set_state( $chat_id, 'idle', $sd );

        // محاسبه قیمت
        $unit_price = (int) $product->price;
        $calc = GRB_Pricing::calculate( $chat_id, $unit_price, $quantity );

        $wallet_balance = GRB_Wallet::get_balance( $chat_id );

        $msg  = "🛒 *خلاصه خرید عمده*\n\n";
        $msg .= "🎁 محصول: *{$product->title}*\n";
        $msg .= "📦 تعداد: *{$quantity} عدد*\n\n";
        $msg .= "─────────────────\n";
        $msg .= "💰 قیمت تک: " . number_format($calc['unit_price']) . " تومان\n";
        $msg .= "💵 جمع کل: " . number_format($calc['subtotal']) . " تومان\n";

        if ( $calc['user_discount'] > 0 ) {
            $msg .= "🎉 تخفیف ویژه شما: {$calc['user_discount']}٪\n";
        }
        if ( $calc['bulk_discount'] > 0 ) {
            $msg .= "📊 تخفیف عمده: {$calc['bulk_discount']}٪\n";
        }
        if ( $calc['total_discount'] > 0 ) {
            $msg .= "🔻 مجموع تخفیف: {$calc['total_discount']}٪ ("
                  . number_format($calc['discount_amount']) . " تومان)\n";
        }

        $msg .= "─────────────────\n";
        $msg .= "💳 *مبلغ نهایی: " . number_format($calc['final_price']) . " تومان*\n\n";
        $msg .= "💎 موجودی کیف پول: " . number_format($wallet_balance) . " تومان\n\n";
        $msg .= "روش پرداخت را انتخاب کنید:";

        $rows = [];
        if ( $wallet_balance >= $calc['final_price'] ) {
            $rows[] = [ GRB_API::inline_button('bulk_pay_w:'.$product_id, '💎 پرداخت از کیف پول') ];
        }
        $rows[] = [ GRB_API::inline_button('bulk_pay_z:'.$product_id, '💳 پرداخت آنلاین') ];
        $rows[] = [ GRB_API::inline_button('p:'.$product_id, '❌ انصراف') ];

        GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    /**
     * پرداخت عمده از کیف پول
     */
    private static function bulk_pay_wallet( string $chat_id, int $product_id, string $first_name ): void {
        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        $quantity = (int) ( $sd['bulk_quantity'] ?? 0 );

        if ( $quantity < 1 ) {
            GRB_API::send_message( $chat_id, "❌ تعداد نامعتبر. لطفاً دوباره شروع کنید.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $product = GCS_Product::get( $product_id );
        if ( ! $product ) {
            GRB_API::send_message( $chat_id, "❌ محصول یافت نشد.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $stock = GCS_Product::get_stock( $product_id );
        if ( $stock < $quantity ) {
            GRB_API::send_message( $chat_id, "❌ موجودی کافی نیست. الان فقط {$stock} عدد موجود است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $calc = GRB_Pricing::calculate( $chat_id, (int)$product->price, $quantity );
        $final_price = $calc['final_price'];

        // کم کردن از کیف پول
        $debit = GRB_Wallet::debit( $chat_id, $final_price, 'purchase', [
            'note' => "خرید عمده — {$quantity}× {$product->title}",
        ]);
        if ( empty($debit['success']) ) {
            GRB_API::send_message( $chat_id, "❌ موجودی کیف پول کافی نیست.", null,
                GRB_API::chat_keypad([
                    [ GRB_API::inline_button('wallet:topup', '💳 شارژ کیف پول') ],
                ])
            );
            return;
        }

        // ساخت N سفارش و تحویل کدها
        $codes = [];
        $order_ids = [];
        $unit_final = (int) round( $final_price / $quantity );

        for ( $i = 1; $i <= $quantity; $i++ ) {
            $order_id = GCS_Order::create([
                'user_id'     => 0,
                'product_id'  => $product_id,
                'buyer_name'  => $first_name,
                'buyer_email' => '',
                'buyer_phone' => $chat_id,
                'amount'      => $unit_final,
                'source' => 'rubika',
            ]);

            if ( ! $order_id ) {
                // بازگشت پول و خروج
                $refund_amount = $final_price - ( count($order_ids) * $unit_final );
                if ( $refund_amount > 0 ) {
                    GRB_Wallet::credit( $chat_id, $refund_amount, 'refund', ['note' => 'بازگشت — خطا در ساخت سفارش عمده']);
                }
                break;
            }

            // پیوند با روبیکا
            if ( class_exists('GRB_Database') && method_exists('GRB_Database', 'link_order') ) {
                GRB_Database::link_order( $order_id, $chat_id, 'paid' );
            }

            $order = GCS_Order::get( $order_id );
            $order->ref_id = "wallet_bulk:{$debit['tx_id']}:{$i}";
            $result = GCS_Delivery::deliver( $order );

            if ( ! empty($result['success']) && ! empty($result['code']) ) {
                $codes[] = $result['code'];
                $order_ids[] = $order_id;
                // علامت‌گذاری delivered در روبیکا
                if ( method_exists('GRB_Database', 'mark_order_delivered') ) {
                    GRB_Database::mark_order_delivered( $order_id, 'paid' );
                }
            } else {
                // یه واحد ناموفق — بازگشت پول معادل و ادامه
                GRB_Wallet::credit( $chat_id, $unit_final, 'refund', [
                    'order_id' => $order_id,
                    'note'     => 'بازگشت یک واحد — خطا در تحویل کانفیگ',
                ]);
            }
        }

        // پاک کردن state
        unset($sd['bulk_product_id'], $sd['bulk_quantity']);
        GRB_Database::set_state( $chat_id, 'idle', $sd );

        self::send_bulk_delivery_message( $chat_id, $product, $codes, $calc, 'wallet' );
    }

    /**
     * شروع پرداخت عمده آنلاین (زرین‌پال)
     */
    private static function bulk_pay_online( string $chat_id, int $product_id, string $first_name ): void {
        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        $quantity = (int) ( $sd['bulk_quantity'] ?? 0 );

        if ( $quantity < 1 ) {
            GRB_API::send_message( $chat_id, "❌ تعداد نامعتبر. لطفاً دوباره شروع کنید.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $product = GCS_Product::get( $product_id );
        if ( ! $product ) {
            GRB_API::send_message( $chat_id, "❌ محصول یافت نشد.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $stock = GCS_Product::get_stock( $product_id );
        if ( $stock < $quantity ) {
            GRB_API::send_message( $chat_id, "❌ موجودی کافی نیست. الان فقط {$stock} عدد موجود است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $calc = GRB_Pricing::calculate( $chat_id, (int)$product->price, $quantity );
        $final_price = $calc['final_price'];

        // callback URL مخصوص خرید عمده
        $callback_url = add_query_arg([
            'grb_bulk_cb' => '1',
            'cid'         => rawurlencode($chat_id),
            'pid'         => $product_id,
            'qty'         => $quantity,
        ], home_url('/'));

        if ( ! class_exists('GCS_Payment') ) {
            GRB_API::send_message( $chat_id, "❌ درگاه پرداخت در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $description = "خرید عمده — {$quantity}× {$product->title}";
        $result = GCS_Payment::request( $final_price, $description, '', '', $callback_url );

        if ( ! empty($result['error']) ) {
            GRB_API::send_message( $chat_id,
                "❌ خطا در ایجاد لینک پرداخت:\n_{$result['error']}_",
                null, self::main_reply_keyboard($chat_id)
            );
            return;
        }

        $authority = $result['authority'];

        // ذخیره اطلاعات خرید در state تا callback بفهمه
        $sd['bulk_authority'] = $authority;
        $sd['bulk_final_price'] = $final_price;
        GRB_Database::set_state( $chat_id, 'idle', $sd );

        $pay_url = GCS_Payment::gateway_url( $authority );

        $msg  = "✅ *لینک پرداخت آماده شد*\n\n";
        $msg .= "🎁 محصول: {$product->title}\n";
        $msg .= "📦 تعداد: {$quantity} عدد\n";
        $msg .= "💰 مبلغ نهایی: *" . number_format($final_price) . " تومان*\n\n";
        $msg .= "برای پرداخت روی لینک زیر بزنید:\n\n";
        $msg .= $pay_url . "\n\n";
        $msg .= "⏱️ این لینک ۳۰ دقیقه اعتبار دارد.\n";
        $msg .= "پس از پرداخت، تمام کانفیگ‌ها همین‌جا ارسال می‌شوند.";

        GRB_API::send_message( $chat_id, $msg, null, self::main_reply_keyboard($chat_id) );
    }

    /**
     * تحویل کانفیگ‌های عمده — همه در یک پیام
     */
    public static function send_bulk_delivery_message( string $chat_id, $product, array $codes, array $calc, string $method ): void {
        $quantity = $calc['quantity'];
        $delivered = count($codes);
        $title = is_object($product) ? $product->title : 'محصول';

        $msg  = "🎉 *خرید عمده موفق!*\n\n";
        $msg .= "🎁 محصول: *{$title}*\n";
        $msg .= "📦 تعداد سفارش: {$quantity} عدد\n";
        $msg .= "✅ تعداد تحویل‌شده: *{$delivered} عدد*\n";

        if ( $calc['total_discount'] > 0 ) {
            $msg .= "🔻 تخفیف: {$calc['total_discount']}٪\n";
        }

        $msg .= "💰 مبلغ پرداختی: " . number_format($calc['final_price']) . " تومان\n";

        if ( $method === 'wallet' ) {
            $new_balance = GRB_Wallet::get_balance( $chat_id );
            $msg .= "💎 موجودی باقی‌مانده: " . number_format($new_balance) . " تومان\n";
        }

        $msg .= "\n━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "🔑 *کانفیگ‌های شما:*\n\n";

        foreach ( $codes as $i => $code ) {
            $n = $i + 1;
            $formatted = self::format_credentials_block( $code );
            $msg .= "━━━ کانفیگ #{$n} ━━━\n";
            $msg .= "{$formatted}\n\n";
        }

        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        $msg .= "این کانفیگ‌ها را با دقت ذخیره کنید 🙏";

        // اگه پیام خیلی بزرگ بود، روبیکا ممکنه قبول نکنه — می‌شکنیم
        if ( mb_strlen($msg) > 3500 ) {
            // ارسال هدر + خلاصه
            $header = "🎉 *خرید عمده موفق — {$delivered} عدد {$title}*\n\n"
                    . "💰 مبلغ پرداختی: " . number_format($calc['final_price']) . " تومان\n\n"
                    . "کانفیگ‌ها در پیام‌های بعدی ارسال می‌شوند 👇";
            GRB_API::send_message( $chat_id, $header, null, self::main_reply_keyboard($chat_id) );

            // ارسال کانفیگ‌ها به‌صورت چنک
            $chunk_size = 5;
            for ( $start = 0; $start < $delivered; $start += $chunk_size ) {
                $end = min($start + $chunk_size, $delivered);
                $chunk_msg = '';
                for ( $i = $start; $i < $end; $i++ ) {
                    $n = $i + 1;
                    $formatted = self::format_credentials_block( $codes[$i] );
                    $chunk_msg .= "━━━ کانفیگ #{$n} ━━━\n{$formatted}\n\n";
                }
                GRB_API::send_message( $chat_id, $chunk_msg, null, self::main_reply_keyboard($chat_id) );
                usleep( 200000 ); // کمی صبر برای جلوگیری از rate limit
            }
            return;
        }

        GRB_API::send_message( $chat_id, $msg, null, self::main_reply_keyboard($chat_id) );
    }

    // ─── سرویس شماره مجازی روبیکا ────────────────────────────────────────

    private static function show_vnumber_intro( string $chat_id ): void {
        if ( ! GRB_Vnumber::is_enabled() ) {
            GRB_API::send_message( $chat_id, "⏳ این سرویس در حال حاضر غیرفعال است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $price = GRB_Vnumber::get_price();
        $price_fmt = number_format( $price );

        $msg  = "📱 **خرید شماره مجازی روبیکا**\n\n";
        $msg .= "با استفاده از این سرویس، یک شماره مجازی ایرانی فعال برای ثبت‌نام و ساخت اکانت روبیکا دریافت می‌کنید.\n\n";
        $msg .= "> ✨ ویژگی‌ها:\n";
        $msg .= "> • شماره ایرانی معتبر و فعال\n";
        $msg .= "> • مناسب ساخت اکانت جدید روبیکا\n";
        $msg .= "> • تحویل سریع و خودکار\n";
        $msg .= "> • بدون نیاز به سیم‌کارت اضافه\n\n";
        $msg .= "🛡️ ضمانت سرویس:\n";
        $msg .= "**در صورت عدم دریافت کد یا کار نکردن شماره، مبلغ به‌صورت کامل بازگردانده می‌شود.**\n\n";
        $msg .= "📝 اطلاعات موردنیاز:\n";
        $msg .= "فقط آیدی روبیکای شما جهت ارسال شماره\n\n";
        $msg .= "─────────────────\n";
        $msg .= "💰 هزینه سرویس: **{$price_fmt}** تومان\n";
        $msg .= "─────────────────\n\n";
        $msg .= "آماده‌اید؟";

        $rows = [
            [ GRB_API::inline_button('vnum:start',  '✅ ثبت درخواست') ],
            [ GRB_API::inline_button('vnum:cancel', '❌ بازگشت') ],
        ];

        GRB_API::send_message_formatted( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    private static function start_vnumber_flow( string $chat_id ): void {
        if ( ! GRB_Vnumber::is_enabled() ) {
            GRB_API::send_message( $chat_id, "⏳ این سرویس در حال حاضر غیرفعال است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        GRB_Database::set_state( $chat_id, 'vnum_contact', ['vnum' => []] );

        $msg  = "📱 *درخواست شماره مجازی روبیکا*\n\n";
        $msg .= "📞 لطفاً *آیدی روبیکای* خودتان را برای ارسال شماره وارد کنید:\n\n";
        $msg .= "مثال: @your_id";

        GRB_API::send_message( $chat_id, $msg, null,
            GRB_API::chat_keypad([
                [ GRB_API::inline_button('vnum:cancel', '❌ انصراف') ],
            ])
        );
    }

    private static function cancel_vnumber_flow( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'idle' );
        GRB_API::send_message( $chat_id, "✓ درخواست لغو شد.", null, self::main_reply_keyboard($chat_id) );
    }

    private static function vnumber_get_data( string $chat_id ): array {
        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        return is_array( $sd['vnum'] ?? null ) ? $sd['vnum'] : [];
    }

    private static function vnumber_step_contact( string $chat_id, string $text, string $display_name ): void {
        $c = trim( $text );
        if ( mb_strlen($c) < 2 ) {
            GRB_API::send_message( $chat_id, "❌ آیدی نامعتبر. دوباره وارد کنید." );
            return;
        }
        $data = self::vnumber_get_data( $chat_id );
        $data['contact_id'] = $c;
        $data['user_name']  = $display_name;

        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        $sd['vnum'] = $data;
        GRB_Database::set_state( $chat_id, 'vnum_pay', $sd );

        self::show_vnumber_summary( $chat_id );
    }

    private static function show_vnumber_summary( string $chat_id ): void {
        $data = self::vnumber_get_data( $chat_id );
        $price = GRB_Vnumber::get_price();
        $wallet = GRB_Wallet::get_balance( $chat_id );

        $msg  = "📋 *خلاصه درخواست شماره مجازی*\n\n";
        $msg .= "📞 آیدی شما: " . ($data['contact_id'] ?? '-') . "\n";
        $msg .= "\n─────────────────\n";
        $msg .= "💰 مبلغ: *" . number_format($price) . " تومان*\n";
        $msg .= "💎 موجودی کیف پول: " . number_format($wallet) . " تومان\n";
        $msg .= "─────────────────\n\n";
        $msg .= "روش پرداخت را انتخاب کنید:";

        $rows = [];
        if ( $wallet >= $price ) {
            $rows[] = [ GRB_API::inline_button('vnum:pay_wallet', '💎 پرداخت از کیف پول') ];
        }
        $rows[] = [ GRB_API::inline_button('vnum:pay_online', '💳 پرداخت آنلاین') ];
        if ( GRB_Vnumber::is_manual_enabled() && GRB_Vnumber::get_card_number() ) {
            $rows[] = [ GRB_API::inline_button('vnum:pay_manual', '💵 کارت‌به‌کارت') ];
        }
        $rows[] = [ GRB_API::inline_button('vnum:cancel', '❌ انصراف') ];

        GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    private static function vnumber_pay_wallet( string $chat_id ): void {
        $data = self::vnumber_get_data( $chat_id );
        if ( empty($data['contact_id']) ) {
            GRB_API::send_message( $chat_id, "❌ اطلاعات یافت نشد. لطفاً از اول شروع کنید.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        $price = GRB_Vnumber::get_price();

        $debit = GRB_Wallet::debit( $chat_id, $price, 'purchase', [
            'note' => 'سرویس شماره مجازی روبیکا',
        ]);
        if ( empty($debit['success']) ) {
            GRB_API::send_message( $chat_id, "❌ موجودی کیف پول کافی نیست.", null,
                GRB_API::chat_keypad([
                    [ GRB_API::inline_button('wallet:topup', '💳 شارژ کیف پول') ],
                    [ GRB_API::inline_button('m:vnumber', '↩️ بازگشت') ],
                ])
            );
            return;
        }

        $data['amount'] = $price;
        $request_id = GRB_Vnumber::create_request( $chat_id, array_merge($data, [
            'payment_method' => 'wallet',
        ]));
        GRB_Vnumber::set_paid( $request_id, 'wallet', [
            'wallet_tx_id' => $debit['tx_id'],
        ]);

        GRB_Database::set_state( $chat_id, 'idle' );

        self::send_vnumber_success( $chat_id, $request_id, $price, 'wallet' );
        self::notify_admin_new_vnumber( $request_id );
    }

    private static function vnumber_pay_online( string $chat_id ): void {
        $data = self::vnumber_get_data( $chat_id );
        if ( empty($data['contact_id']) ) {
            GRB_API::send_message( $chat_id, "❌ اطلاعات یافت نشد. لطفاً از اول شروع کنید.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        if ( ! class_exists('GCS_Payment') ) {
            GRB_API::send_message( $chat_id, "❌ درگاه پرداخت در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $price = GRB_Vnumber::get_price();
        $data['amount'] = $price;

        $request_id = GRB_Vnumber::create_request( $chat_id, array_merge($data, [
            'payment_method' => 'online',
        ]));

        $callback_url = add_query_arg([
            'grb_vnumber_cb' => '1',
            'rid'            => $request_id,
            'cid'            => rawurlencode($chat_id),
        ], home_url('/'));

        $description = "شماره مجازی روبیکا — #{$request_id}";
        $result = GCS_Payment::request( $price, $description, '', '', $callback_url );

        if ( ! empty($result['error']) ) {
            GRB_API::send_message( $chat_id, "❌ خطا در ایجاد لینک پرداخت:\n{$result['error']}", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $authority = $result['authority'];
        GRB_Vnumber::update( $request_id, ['authority' => $authority] );

        GRB_Database::set_state( $chat_id, 'idle' );

        $pay_url = GCS_Payment::gateway_url( $authority );

        self::send_service_payment_message(
            $chat_id,
            $request_id,
            $price,
            $pay_url,
            'پس از پرداخت موفق، حدود 24 الی 48 ساعت زمان خواهد برد در صورتی که این زمان بیشتر شد تیکت ارسال فرمایید 🎉'
        );
    }

    private static function vnumber_pay_manual( string $chat_id ): void {
        if ( ! GRB_Vnumber::is_manual_enabled() ) {
            GRB_API::send_message( $chat_id, "❌ پرداخت کارت‌به‌کارت فعال نیست.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $data = self::vnumber_get_data( $chat_id );
        if ( empty($data['contact_id']) ) {
            GRB_API::send_message( $chat_id, "❌ اطلاعات یافت نشد. لطفاً از اول شروع کنید.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $price  = GRB_Vnumber::get_price();
        $card   = GRB_Vnumber::get_card_number();
        $holder = GRB_Vnumber::get_card_holder();

        if ( ! $card ) {
            GRB_API::send_message( $chat_id, "❌ شماره کارت تنظیم نشده است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $data['amount'] = $price;
        $request_id = GRB_Vnumber::create_request( $chat_id, array_merge($data, [
            'payment_method' => 'manual',
        ]));

        GRB_Database::set_state( $chat_id, 'idle' );

        $msg  = "💵 *پرداخت کارت‌به‌کارت*\n\n";
        $msg .= "🔢 شماره درخواست: #{$request_id}\n";
        $msg .= "💰 مبلغ: *" . number_format($price) . " تومان*\n\n";
        $msg .= "─────────────────\n";
        $msg .= "💳 شماره کارت:\n{$card}\n";
        if ( $holder ) $msg .= "👤 صاحب کارت: {$holder}\n";
        $msg .= "─────────────────\n\n";
        $msg .= "پس از واریز، رسید را به آیدی پشتیبانی ارسال کنید و شماره درخواست (#{$request_id}) را ذکر کنید.\n\n";
        $msg .= "درخواست شما پس از تأیید پرداخت، توسط ادمین پیگیری خواهد شد.";

        GRB_API::send_message( $chat_id, $msg, null, self::main_reply_keyboard($chat_id) );

        self::notify_admin_new_vnumber( $request_id );
    }

    public static function send_vnumber_success( string $chat_id, int $request_id, int $price, string $method ): void {
        $method_text = [
            'wallet' => '💎 کیف پول',
            'online' => '💳 آنلاین',
            'manual' => '💵 کارت‌به‌کارت',
        ][$method] ?? $method;

        $msg  = "✅ *درخواست شما ثبت شد*\n\n";
        $msg .= "🔢 شماره درخواست: *#{$request_id}*\n";
        $msg .= "💰 مبلغ پرداختی: " . number_format($price) . " تومان\n";
        $msg .= "💳 روش پرداخت: {$method_text}\n\n";
        $msg .= "📱 شماره مجازی شما به‌زودی از طریق همین ربات ارسال می‌شود.\n\n";
        $msg .= "🛡️ در صورت کار نکردن شماره، مبلغ به‌صورت کامل بازگردانده می‌شود.";

        GRB_API::send_message( $chat_id, $msg, null, self::main_reply_keyboard($chat_id) );
    }

    public static function notify_admin_new_vnumber( int $request_id ): void {
        $req = GRB_Vnumber::get( $request_id );
        if ( ! $req ) return;

        $admin_chat = get_option('grb_admin_chat_id', '');
        if ( ! $admin_chat ) return;

        $price = number_format( (int)$req->amount );
        $method_text = [
            'wallet' => '💎 کیف پول',
            'online' => '💳 آنلاین (زرین‌پال)',
            'manual' => '💵 کارت‌به‌کارت (در انتظار رسید)',
        ][$req->payment_method] ?? $req->payment_method;

        $paid_text = $req->payment_status === 'paid' ? '✅ پرداخت شده' : '⏳ منتظر پرداخت';

        $msg  = "📱 *درخواست جدید شماره مجازی — #{$req->id}*\n\n";
        $msg .= "👤 کاربر: " . ($req->user_name ?: '-') . "\n";
        $msg .= "🆔 chat_id: `{$req->chat_id}`\n";
        $msg .= "📞 آیدی پیگیری: {$req->contact_id}\n\n";
        $msg .= "─── پرداخت ───\n";
        $msg .= "💰 مبلغ: {$price} تومان\n";
        $msg .= "💳 روش: {$method_text}\n";
        $msg .= "🔖 وضعیت: {$paid_text}\n\n";
        $msg .= "برای مدیریت به پنل ادمین → «📱 شماره مجازی» مراجعه کنید.";

        GRB_API::send_message( $admin_chat, $msg );
    }

    // ─── سرویس رفع تعلیق روبیکا ──────────────────────────────────────────

    private static function show_unsuspend_intro( string $chat_id ): void {
        if ( ! GRB_Unsuspend::is_enabled() ) {
            GRB_API::send_message( $chat_id, "⏳ این سرویس در حال حاضر غیرفعال است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $price = GRB_Unsuspend::get_price();
        $price_fmt = number_format( $price );

        $msg  = "🔓 **سرویس رفع تعلیق اکانت روبیکا**\n\n";
        $msg .= "اگر اکانت روبیکای شما تعلیق شده، می‌توانیم در رفع تعلیق آن کمک کنیم.\n\n";
        $msg .= "> 📋 نحوه کار:\n";
        $msg .= "> • اطلاعات اکانت را وارد می‌کنید\n";
        $msg .= "> • مبلغ را پرداخت می‌کنید\n";
        $msg .= "> • درخواست شما به‌صورت دستی پیگیری می‌شود\n";
        $msg .= "> • طی ۲۴ تا ۷۲ ساعت نتیجه را همین‌جا اطلاع می‌دهیم\n\n";
        $msg .= "🛡️ ضمانت:\n";
        $msg .= "**در صورت عدم موفقیت، تمام مبلغ به کیف پول شما بازگردانده می‌شود.**\n\n";
        $msg .= "📝 اطلاعات لازم:\n";
        $msg .= "1️⃣ شماره موبایل اکانت تعلیق‌شده\n";
        $msg .= "2️⃣ نام کاربری اکانت\n";
        $msg .= "3️⃣ تاریخ تقریبی تعلیق\n";
        $msg .= "4️⃣ علت تعلیق (طبق پیام روبیکا)\n";
        $msg .= "5️⃣ آیدی روبیکای شما برای پیگیری\n\n";
        $msg .= "─────────────────\n";
        $msg .= "💰 هزینه سرویس: **{$price_fmt}** تومان\n";
        $msg .= "─────────────────\n\n";
        $msg .= "آماده‌اید؟";

        $rows = [
            [ GRB_API::inline_button('unsus:start',  '✅ ثبت درخواست') ],
            [ GRB_API::inline_button('unsus:cancel', '❌ بازگشت') ],
        ];

        GRB_API::send_message_formatted( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    private static function start_unsuspend_flow( string $chat_id ): void {
        if ( ! GRB_Unsuspend::is_enabled() ) {
            GRB_API::send_message( $chat_id, "⏳ این سرویس در حال حاضر غیرفعال است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        // ست state و پاک کردن داده‌های قبلی
        GRB_Database::set_state( $chat_id, 'unsus_phone', [
            'unsus' => [],
        ]);

        $msg  = "🔓 *مرحله ۱ از ۵*\n\n";
        $msg .= "📱 لطفاً *شماره موبایل* اکانت تعلیق‌شده را وارد کنید:\n\n";
        $msg .= "مثال: 09123456789";

        GRB_API::send_message( $chat_id, $msg, null,
            GRB_API::chat_keypad([
                [ GRB_API::inline_button('unsus:cancel', '❌ انصراف') ],
            ])
        );
    }

    private static function cancel_unsuspend_flow( string $chat_id ): void {
        GRB_Database::set_state( $chat_id, 'idle' );
        GRB_API::send_message( $chat_id, "✓ درخواست لغو شد.", null, self::main_reply_keyboard($chat_id) );
    }

    private static function unsuspend_get_data( string $chat_id ): array {
        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        return is_array( $sd['unsus'] ?? null ) ? $sd['unsus'] : [];
    }

    private static function unsuspend_save_data( string $chat_id, array $data, string $next_state ): void {
        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        $sd['unsus'] = $data;
        GRB_Database::set_state( $chat_id, $next_state, $sd );
    }

    private static function unsuspend_step_phone( string $chat_id, string $text ): void {
        $phone = trim( $text );
        if ( mb_strlen($phone) < 10 || ! preg_match('/^[\d\s\+\-]+$/u', $phone) ) {
            GRB_API::send_message( $chat_id, "❌ شماره نامعتبر. لطفاً شماره موبایل صحیح وارد کنید." );
            return;
        }
        $data = self::unsuspend_get_data( $chat_id );
        $data['target_phone'] = $phone;
        self::unsuspend_save_data( $chat_id, $data, 'unsus_username' );

        $msg  = "✅ شماره ذخیره شد.\n\n";
        $msg .= "🔓 *مرحله ۲ از ۵*\n\n";
        $msg .= "👤 لطفاً *نام کاربری* اکانت روبیکا را وارد کنید:\n\n";
        $msg .= "مثال: @username یا username";
        GRB_API::send_message( $chat_id, $msg, null,
            GRB_API::chat_keypad([[ GRB_API::inline_button('unsus:cancel', '❌ انصراف') ]])
        );
    }

    private static function unsuspend_step_username( string $chat_id, string $text ): void {
        $u = trim( $text );
        if ( mb_strlen($u) < 2 ) {
            GRB_API::send_message( $chat_id, "❌ نام کاربری بسیار کوتاه است. دوباره وارد کنید." );
            return;
        }
        $data = self::unsuspend_get_data( $chat_id );
        $data['target_username'] = $u;
        self::unsuspend_save_data( $chat_id, $data, 'unsus_date' );

        $msg  = "✅ نام کاربری ذخیره شد.\n\n";
        $msg .= "🔓 *مرحله ۳ از ۵*\n\n";
        $msg .= "📅 لطفاً *تاریخ تقریبی تعلیق* را وارد کنید:\n\n";
        $msg .= "مثال: ۱۴۰۳/۰۲/۱۵ یا «هفته پیش» یا «دیروز»";
        GRB_API::send_message( $chat_id, $msg, null,
            GRB_API::chat_keypad([[ GRB_API::inline_button('unsus:cancel', '❌ انصراف') ]])
        );
    }

    private static function unsuspend_step_date( string $chat_id, string $text ): void {
        $d = trim( $text );
        if ( mb_strlen($d) < 2 ) {
            GRB_API::send_message( $chat_id, "❌ ورودی نامعتبر. دوباره وارد کنید." );
            return;
        }
        $data = self::unsuspend_get_data( $chat_id );
        $data['suspended_at'] = $d;
        self::unsuspend_save_data( $chat_id, $data, 'unsus_reason' );

        $msg  = "✅ تاریخ ذخیره شد.\n\n";
        $msg .= "🔓 *مرحله ۴ از ۵*\n\n";
        $msg .= "📝 لطفاً *علت تعلیق* را وارد کنید (طبق پیام روبیکا):\n\n";
        $msg .= "مثال: اسپم، گزارش کاربران، تخلف قوانین، ...";
        GRB_API::send_message( $chat_id, $msg, null,
            GRB_API::chat_keypad([[ GRB_API::inline_button('unsus:cancel', '❌ انصراف') ]])
        );
    }

    private static function unsuspend_step_reason( string $chat_id, string $text ): void {
        $r = trim( $text );
        if ( mb_strlen($r) < 2 ) {
            GRB_API::send_message( $chat_id, "❌ ورودی نامعتبر. دوباره وارد کنید." );
            return;
        }
        $data = self::unsuspend_get_data( $chat_id );
        $data['reason'] = $r;
        self::unsuspend_save_data( $chat_id, $data, 'unsus_contact' );

        $msg  = "✅ علت تعلیق ذخیره شد.\n\n";
        $msg .= "🔓 *مرحله ۵ از ۵* (آخر)\n\n";
        $msg .= "📞 لطفاً *آیدی روبیکا* خودتان را برای پیگیری وارد کنید:\n\n";
        $msg .= "مثال: @your_id";
        GRB_API::send_message( $chat_id, $msg, null,
            GRB_API::chat_keypad([[ GRB_API::inline_button('unsus:cancel', '❌ انصراف') ]])
        );
    }

    private static function unsuspend_step_contact( string $chat_id, string $text, string $display_name ): void {
        $c = trim( $text );
        if ( mb_strlen($c) < 2 ) {
            GRB_API::send_message( $chat_id, "❌ آیدی نامعتبر. دوباره وارد کنید." );
            return;
        }
        $data = self::unsuspend_get_data( $chat_id );
        $data['contact_id'] = $c;
        $data['user_name']  = $display_name;
        // state رو idle نمی‌کنیم — می‌ذاریم تا کاربر روش پرداخت رو انتخاب کنه
        // ولی state_data باید نگه‌داشته بشه برای فلوی پرداخت
        $user = GRB_Database::get_user( $chat_id );
        $sd = $user ? GRB_Database::get_state_data( $user ) : [];
        $sd['unsus'] = $data;
        GRB_Database::set_state( $chat_id, 'unsus_pay', $sd );

        self::show_unsuspend_summary( $chat_id );
    }

    private static function show_unsuspend_summary( string $chat_id ): void {
        $data = self::unsuspend_get_data( $chat_id );
        $price = GRB_Unsuspend::get_price();
        $wallet = GRB_Wallet::get_balance( $chat_id );

        $msg  = "📋 *خلاصه درخواست رفع تعلیق*\n\n";
        $msg .= "📱 شماره: " . ($data['target_phone'] ?? '-') . "\n";
        $msg .= "👤 نام کاربری: " . ($data['target_username'] ?? '-') . "\n";
        $msg .= "📅 تاریخ تعلیق: " . ($data['suspended_at'] ?? '-') . "\n";
        $msg .= "📝 علت: " . ($data['reason'] ?? '-') . "\n";
        $msg .= "📞 آیدی شما: " . ($data['contact_id'] ?? '-') . "\n";
        $msg .= "\n─────────────────\n";
        $msg .= "💰 مبلغ: *" . number_format($price) . " تومان*\n";
        $msg .= "💎 موجودی کیف پول: " . number_format($wallet) . " تومان\n";
        $msg .= "─────────────────\n\n";
        $msg .= "روش پرداخت را انتخاب کنید:";

        $rows = [];
        if ( $wallet >= $price ) {
            $rows[] = [ GRB_API::inline_button('unsus:pay_wallet', '💎 پرداخت از کیف پول') ];
        }
        $rows[] = [ GRB_API::inline_button('unsus:pay_online', '💳 پرداخت آنلاین') ];
        if ( GRB_Unsuspend::is_manual_enabled() && GRB_Unsuspend::get_card_number() ) {
            $rows[] = [ GRB_API::inline_button('unsus:pay_manual', '💵 کارت‌به‌کارت') ];
        }
        $rows[] = [ GRB_API::inline_button('unsus:cancel', '❌ انصراف') ];

        GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    private static function unsuspend_pay_wallet( string $chat_id ): void {
        $data = self::unsuspend_get_data( $chat_id );
        if ( empty($data['target_phone']) ) {
            GRB_API::send_message( $chat_id, "❌ اطلاعات یافت نشد. لطفاً از اول شروع کنید.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        $price = GRB_Unsuspend::get_price();

        $debit = GRB_Wallet::debit( $chat_id, $price, 'purchase', [
            'note' => 'سرویس رفع تعلیق روبیکا',
        ]);
        if ( empty($debit['success']) ) {
            GRB_API::send_message( $chat_id, "❌ موجودی کیف پول کافی نیست.", null,
                GRB_API::chat_keypad([
                    [ GRB_API::inline_button('wallet:topup', '💳 شارژ کیف پول') ],
                    [ GRB_API::inline_button('m:unsuspend', '↩️ بازگشت') ],
                ])
            );
            return;
        }

        $data['amount'] = $price;
        $request_id = GRB_Unsuspend::create_request( $chat_id, array_merge($data, [
            'payment_method' => 'wallet',
        ]));
        GRB_Unsuspend::set_paid( $request_id, 'wallet', [
            'wallet_tx_id' => $debit['tx_id'],
        ]);

        // پاک کردن state
        GRB_Database::set_state( $chat_id, 'idle' );

        self::send_unsuspend_success( $chat_id, $request_id, $price, 'wallet' );
        self::notify_admin_new_unsuspend( $request_id );
    }

    private static function unsuspend_pay_online( string $chat_id ): void {
        $data = self::unsuspend_get_data( $chat_id );
        if ( empty($data['target_phone']) ) {
            GRB_API::send_message( $chat_id, "❌ اطلاعات یافت نشد. لطفاً از اول شروع کنید.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        if ( ! class_exists('GCS_Payment') ) {
            GRB_API::send_message( $chat_id, "❌ درگاه پرداخت در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $price = GRB_Unsuspend::get_price();
        $data['amount'] = $price;

        // ساخت درخواست با وضعیت pending/pending
        $request_id = GRB_Unsuspend::create_request( $chat_id, array_merge($data, [
            'payment_method' => 'online',
        ]));

        $callback_url = add_query_arg([
            'grb_unsuspend_cb' => '1',
            'rid'              => $request_id,
            'cid'              => rawurlencode($chat_id),
        ], home_url('/'));

        $description = "رفع تعلیق روبیکا — #{$request_id}";
        $result = GCS_Payment::request( $price, $description, '', '', $callback_url );

        if ( ! empty($result['error']) ) {
            GRB_API::send_message( $chat_id, "❌ خطا در ایجاد لینک پرداخت:\n{$result['error']}", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $authority = $result['authority'];
        GRB_Unsuspend::update( $request_id, ['authority' => $authority] );

        // پاک کردن state
        GRB_Database::set_state( $chat_id, 'idle' );

        $pay_url = GCS_Payment::gateway_url( $authority );

        self::send_service_payment_message(
            $chat_id,
            $request_id,
            $price,
            $pay_url,
            'پس از پرداخت موفق، پروسه رفع تعلیق شروع می‌شود و حدود 24 الی 48 ساعت زمان خواهد برد 🎉'
        );
    }

    private static function unsuspend_pay_manual( string $chat_id ): void {
        if ( ! GRB_Unsuspend::is_manual_enabled() ) {
            GRB_API::send_message( $chat_id, "❌ پرداخت کارت‌به‌کارت فعال نیست.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $data = self::unsuspend_get_data( $chat_id );
        if ( empty($data['target_phone']) ) {
            GRB_API::send_message( $chat_id, "❌ اطلاعات یافت نشد. لطفاً از اول شروع کنید.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $price = GRB_Unsuspend::get_price();
        $card   = GRB_Unsuspend::get_card_number();
        $holder = GRB_Unsuspend::get_card_holder();

        if ( ! $card ) {
            GRB_API::send_message( $chat_id, "❌ شماره کارت تنظیم نشده است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $data['amount'] = $price;
        $request_id = GRB_Unsuspend::create_request( $chat_id, array_merge($data, [
            'payment_method' => 'manual',
        ]));

        // پاک کردن state
        GRB_Database::set_state( $chat_id, 'idle' );

        $msg  = "💵 *پرداخت کارت‌به‌کارت*\n\n";
        $msg .= "🔢 شماره درخواست: #{$request_id}\n";
        $msg .= "💰 مبلغ: *" . number_format($price) . " تومان*\n\n";
        $msg .= "─────────────────\n";
        $msg .= "💳 شماره کارت:\n{$card}\n";
        if ( $holder ) $msg .= "👤 صاحب کارت: {$holder}\n";
        $msg .= "─────────────────\n\n";
        $msg .= "پس از واریز، رسید را به آیدی پشتیبانی ارسال کنید و شماره درخواست (#{$request_id}) را ذکر کنید.\n\n";
        $msg .= "درخواست شما پس از تأیید پرداخت، توسط ادمین پیگیری خواهد شد.";

        GRB_API::send_message( $chat_id, $msg, null, self::main_reply_keyboard($chat_id) );

        // اطلاع به ادمین
        self::notify_admin_new_unsuspend( $request_id );
    }

    /**
     * پیام موفقیت بعد از پرداخت (کیف پول یا آنلاین)
     */
    public static function send_unsuspend_success( string $chat_id, int $request_id, int $price, string $method ): void {
        $method_text = [
            'wallet' => '💎 کیف پول',
            'online' => '💳 آنلاین',
            'manual' => '💵 کارت‌به‌کارت',
        ][$method] ?? $method;

        $msg  = "✅ *درخواست شما ثبت شد*\n\n";
        $msg .= "🔢 شماره درخواست: *#{$request_id}*\n";
        $msg .= "💰 مبلغ پرداختی: " . number_format($price) . " تومان\n";
        $msg .= "💳 روش پرداخت: {$method_text}\n\n";
        $msg .= "📞 درخواست شما به ادمین ارجاع داده شد و به‌صورت دستی پیگیری می‌شود.\n";
        $msg .= "⏱️ معمولاً نتیجه طی *۲۴ تا ۷۲ ساعت* اعلام می‌شود.\n\n";
        $msg .= "🛡️ در صورت عدم موفقیت، تمام مبلغ به *کیف پول* شما بازگردانده می‌شود.\n\n";
        $msg .= "نتیجه از طریق همین ربات اطلاع داده خواهد شد.";

        GRB_API::send_message( $chat_id, $msg, null, self::main_reply_keyboard($chat_id) );
    }

    /**
     * اطلاع به ادمین درباره درخواست جدید
     */
    public static function notify_admin_new_unsuspend( int $request_id ): void {
        $req = GRB_Unsuspend::get( $request_id );
        if ( ! $req ) return;

        $admin_chat = get_option('grb_admin_chat_id', '');
        if ( ! $admin_chat ) return;

        $price = number_format( (int)$req->amount );
        $method_text = [
            'wallet' => '💎 کیف پول',
            'online' => '💳 آنلاین (زرین‌پال)',
            'manual' => '💵 کارت‌به‌کارت (در انتظار رسید)',
        ][$req->payment_method] ?? $req->payment_method;

        $paid_text = $req->payment_status === 'paid' ? '✅ پرداخت شده' : '⏳ منتظر پرداخت';

        $msg  = "🔓 *درخواست جدید رفع تعلیق — #{$req->id}*\n\n";
        $msg .= "👤 کاربر: " . ($req->user_name ?: '-') . "\n";
        $msg .= "🆔 chat_id: `{$req->chat_id}`\n\n";
        $msg .= "─── اطلاعات اکانت ───\n";
        $msg .= "📱 شماره: {$req->target_phone}\n";
        $msg .= "👤 نام کاربری: {$req->target_username}\n";
        $msg .= "📅 تاریخ تعلیق: {$req->suspended_at}\n";
        $msg .= "📝 علت: {$req->reason}\n";
        $msg .= "📞 آیدی پیگیری: {$req->contact_id}\n\n";
        $msg .= "─── پرداخت ───\n";
        $msg .= "💰 مبلغ: {$price} تومان\n";
        $msg .= "💳 روش: {$method_text}\n";
        $msg .= "🔖 وضعیت: {$paid_text}\n\n";
        $msg .= "برای مدیریت به پنل ادمین → «🔓 درخواست‌های رفع تعلیق» مراجعه کنید.";

        GRB_API::send_message( $admin_chat, $msg );
    }

    // ─── کیف پول ─────────────────────────────────────────────────────────

    /**
     * نمایش صفحه تأیید پرداخت از کیف پول
     */
    private static function wallet_purchase( string $chat_id, int $product_id, string $first_name ): void {
        if ( ! class_exists('GCS_Product') ) {
            GRB_API::send_message( $chat_id, "❌ سیستم خرید در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $product = GCS_Product::get( $product_id );
        if ( ! $product || ! $product->is_active ) {
            GRB_API::send_message( $chat_id, "❌ محصول یافت نشد.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $stock = GCS_Product::get_stock( $product_id );
        if ( $stock <= 0 ) {
            GRB_API::send_message( $chat_id,
                "❌ متأسفانه موجودی این محصول تمام شده است.",
                null, self::main_reply_keyboard($chat_id)
            );
            return;
        }

        $price = (int) $product->price;
        $balance = GRB_Wallet::get_balance( $chat_id );

        if ( $balance < $price ) {
            $short = $price - $balance;
            GRB_API::send_message( $chat_id,
                "❌ *موجودی کافی نیست*\n\n"
              . "💰 قیمت محصول: " . number_format($price) . " تومان\n"
              . "💎 موجودی شما: " . number_format($balance) . " تومان\n"
              . "🔻 کمبود: " . number_format($short) . " تومان\n\n"
              . "می‌توانید کیف پول را شارژ کنید یا از روش‌های دیگر استفاده کنید.",
                null,
                GRB_API::chat_keypad([
                    [ GRB_API::inline_button('wallet:topup', '💳 شارژ کیف پول') ],
                    [ GRB_API::inline_button('p:'.$product_id, '↩️ بازگشت به محصول') ],
                ])
            );
            return;
        }

        $remaining = $balance - $price;
        $msg  = "💎 *تأیید پرداخت از کیف پول*\n\n";
        $msg .= "🎁 محصول: *{$product->title}*\n";
        $msg .= "💰 قیمت: " . number_format($price) . " تومان\n";
        $msg .= "─────────────────\n";
        $msg .= "💎 موجودی فعلی: " . number_format($balance) . " تومان\n";
        $msg .= "💎 موجودی پس از خرید: " . number_format($remaining) . " تومان\n\n";
        $msg .= "آیا تأیید می‌کنید؟";

        GRB_API::send_message( $chat_id, $msg, null,
            GRB_API::chat_keypad([
                [ GRB_API::inline_button('wpay_confirm:'.$product_id, '✅ تأیید و پرداخت') ],
                [ GRB_API::inline_button('p:'.$product_id, '❌ انصراف') ],
            ])
        );
    }

    /**
     * تأیید نهایی — کم کردن از کیف پول، ساخت سفارش، تحویل کد
     */
    private static function wallet_purchase_confirm( string $chat_id, int $product_id, string $first_name ): void {
        if ( ! class_exists('GCS_Order') || ! class_exists('GCS_Delivery') || ! class_exists('GCS_Product') ) {
            GRB_API::send_message( $chat_id, "❌ سیستم خرید در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $product = GCS_Product::get( $product_id );
        if ( ! $product || ! $product->is_active ) {
            GRB_API::send_message( $chat_id, "❌ محصول یافت نشد.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $stock = GCS_Product::get_stock( $product_id );
        if ( $stock <= 0 ) {
            GRB_API::send_message( $chat_id, "❌ موجودی این محصول تمام شد.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        // محاسبه قیمت با تخفیف کاربر
        $user_discount = class_exists('GRB_Pricing') ? GRB_Pricing::get_user_discount( $chat_id ) : 0;
        $base_price = $user_discount > 0
            ? (int) round( $product->price * (100 - $user_discount) / 100 )
            : (int) $product->price;

        // اعمال کد تخفیف
        $price           = $base_price;
        $coupon_discount = 0;
        $coupon_code     = '';
        $active_coupon = self::get_user_coupon_code( $chat_id );
        if ( $active_coupon !== '' ) {
            $check = self::check_coupon_for_product( $active_coupon, $product_id, $base_price, $chat_id );
            if ( $check['valid'] ) {
                $price           = (int) $check['final_price'];
                $coupon_discount = (int) $check['discount_amount'];
                $coupon_code     = $active_coupon;
            }
        }

        // کم کردن از کیف پول (با چک کفایت همزمان)
        $debit = GRB_Wallet::debit( $chat_id, $price, 'purchase', [
            'note' => "خرید محصول #{$product_id}: {$product->title}" . ($coupon_code ? " (کد {$coupon_code})" : ''),
        ]);

        if ( empty($debit['success']) ) {
            GRB_API::send_message( $chat_id,
                "❌ خطا در پرداخت: " . ($debit['msg'] ?? 'موجودی کافی نیست'),
                null,
                GRB_API::chat_keypad([
                    [ GRB_API::inline_button('wallet:topup', '💳 شارژ کیف پول') ],
                    [ GRB_API::inline_button('back:menu', '🏠 منوی اصلی') ],
                ])
            );
            return;
        }

        // ساخت سفارش paid
        $order_id = GCS_Order::create([
            'user_id'         => 0,
            'product_id'      => $product_id,
            'buyer_name'      => $first_name,
            'buyer_email'     => '',
            'buyer_phone'     => $chat_id,
            'amount'          => $price,
            'source' => 'rubika',
            'coupon_code'     => $coupon_code,
            'coupon_discount' => $coupon_discount,
        ]);

        if ( ! $order_id ) {
            // اگه ساخت سفارش failed شد، پول رو برگردون
            GRB_Wallet::credit( $chat_id, $price, 'refund', [
                'note' => "بازگشت — خطا در ساخت سفارش",
            ]);
            GRB_API::send_message( $chat_id, "❌ خطا در ثبت سفارش. مبلغ به کیف پول برگشت داده شد.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        // به‌روزرسانی tx با order_id
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'grb_wallet_tx',
            ['order_id' => $order_id],
            ['id' => $debit['tx_id']]
        );

        // ثبت پیوند با روبیکا (تا on_order_delivered بفهمه از کجا اومده)
        if ( class_exists('GRB_Database') && method_exists('GRB_Database', 'link_order') ) {
            GRB_Database::link_order( $order_id, $chat_id, 'paid' );
        }

        // تحویل کد
        $order = GCS_Order::get( $order_id );
        // ست کردن ref_id (در deliver به‌عنوان ref_id در سفارش نهایی استفاده می‌شه)
        $order->ref_id = 'wallet:' . $debit['tx_id'];
        $result = GCS_Delivery::deliver( $order );

        if ( empty($result['success']) ) {
            // بازگشت پول
            GRB_Wallet::credit( $chat_id, $price, 'refund', [
                'order_id' => $order_id,
                'note'     => "بازگشت — خطا در تحویل کد",
            ]);
            GRB_API::send_message( $chat_id,
                "❌ متأسفانه در تحویل کد خطایی رخ داد. مبلغ به کیف پول شما برگشت داده شد.\n"
              . "موجودی فعلی: " . number_format( GRB_Wallet::get_balance($chat_id) ) . " تومان",
                null, self::main_reply_keyboard($chat_id)
            );
            return;
        }

        // ─── ثبت استفاده از کد تخفیف و پاک کردن کد فعال ───
        if ( $coupon_code !== '' && class_exists('GCS_Coupon') ) {
            $coupon = GCS_Coupon::get_by_code( $coupon_code );
            if ( $coupon ) {
                GCS_Coupon::record_use(
                    (int) $coupon->id,
                    (int) $order_id,
                    $chat_id,
                    '',
                    $coupon_discount
                );
            }
            self::clear_user_coupon( $chat_id );
        }

        // پیام کوتاه از طرف کیف پول — پیام اصلی تحویل کد توسط hook gcs_order_delivered فرستاده می‌شه
        $new_balance = GRB_Wallet::get_balance( $chat_id );
        $msg  = "✅ *پرداخت از کیف پول انجام شد*\n\n";
        $msg .= "💰 مبلغ: " . number_format($price) . " تومان\n";
        $msg .= "💎 موجودی باقی‌مانده: " . number_format($new_balance) . " تومان\n\n";
        $msg .= "کد اشتراک در پیام بعدی ارسال خواهد شد...";

        GRB_API::send_message( $chat_id, $msg, null, self::main_reply_keyboard($chat_id) );
    }

    private static function show_wallet( string $chat_id ): void {
        $balance = GRB_Wallet::get_balance( $chat_id );
        $balance_fmt = number_format( $balance );

        $msg  = "💰 *کیف پول شما*\n\n";
        $msg .= "موجودی فعلی:\n";
        $msg .= "💎 **{$balance_fmt} تومان**\n\n";
        $msg .= "─────────────────\n";
        $msg .= "می‌توانید با شارژ کیف پول، خرید سریع‌تر انجام دهید\n";
        $msg .= "و از تخفیف‌های ویژه بهره‌مند شوید 🎁";

        $rows = [
            [ GRB_API::inline_button('wallet:topup', '💳 شارژ کیف پول') ],
            [ GRB_API::inline_button('wallet:history', '📋 تاریخچه تراکنش‌ها') ],
            [ GRB_API::inline_button('back:menu', '↩️ بازگشت به منو') ],
        ];

        GRB_API::send_message_formatted( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    private static function show_wallet_topup_options( string $chat_id ): void {
        $msg  = "💳 *شارژ کیف پول*\n\n";
        $msg .= "مبلغ مورد نظر برای شارژ را انتخاب کنید:";

        $rows = [
            [
                GRB_API::inline_button('wallet:amount:50000',  '۵۰ هزار تومان'),
                GRB_API::inline_button('wallet:amount:100000', '۱۰۰ هزار تومان'),
            ],
            [
                GRB_API::inline_button('wallet:amount:200000', '۲۰۰ هزار تومان'),
                GRB_API::inline_button('wallet:amount:500000', '۵۰۰ هزار تومان'),
            ],
            [ GRB_API::inline_button('wallet:custom', '✏️ مبلغ دلخواه') ],
            [ GRB_API::inline_button('m:wallet', '↩️ بازگشت') ],
        ];

        GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    private static function initiate_wallet_topup( string $chat_id, int $amount, string $first_name ): void {
        if ( $amount < 10000 ) {
            GRB_API::send_message( $chat_id, "❌ حداقل مبلغ شارژ ۱۰,۰۰۰ تومان است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        // اگه کارت‌به‌کارت فعال و شماره کارت تنظیم شده باشه، انتخاب روش پرداخت
        $manual_on = class_exists('GCS_Manual_Payment') && GCS_Manual_Payment::is_enabled();
        $card = '';
        if ( $manual_on && method_exists('GCS_Manual_Payment','get_settings') ) {
            $s = GCS_Manual_Payment::get_settings();
            $card = trim( (string)( $s['card_number'] ?? '' ) );
        }

        if ( $manual_on && $card !== '' ) {
            $amt_fmt = number_format( $amount );
            $kb = GRB_API::inline_keypad([
                [ GRB_API::inline_button( "wtopup_online:{$amount}", '💳 پرداخت آنلاین' ) ],
                [ GRB_API::inline_button( "wtopup_card:{$amount}",   '💵 کارت‌به‌کارت' ) ],
                [ GRB_API::inline_button( 'm:wallet', '↩️ بازگشت' ) ],
            ]);
            GRB_API::send_message_formatted( $chat_id,
                "💰 شارژ کیف پول\n\nمبلغ: **{$amt_fmt} تومان**\n\nروش پرداخت را انتخاب کنید:",
                $kb, null, true
            );
            return;
        }

        // در غیر این صورت مستقیم آنلاین
        self::wallet_topup_online( $chat_id, $amount, $first_name );
    }

    private static function wallet_topup_online( string $chat_id, int $amount, string $first_name ): void {
        if ( $amount < 10000 ) {
            GRB_API::send_message( $chat_id, "❌ حداقل مبلغ شارژ ۱۰,۰۰۰ تومان است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        // ساخت callback URL
        $callback_url = add_query_arg([
            'grb_wallet_cb' => '1',
            'cid'           => rawurlencode($chat_id),
        ], home_url('/'));

        if ( ! class_exists('GCS_Payment') ) {
            GRB_API::send_message( $chat_id, "❌ درگاه پرداخت در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $description = "شارژ کیف پول — {$chat_id}";
        $result = GCS_Payment::request( $amount, $description, '', '', $callback_url );

        if ( ! empty($result['error']) ) {
            GRB_API::send_message( $chat_id,
                "❌ خطا در ایجاد لینک پرداخت:\n_{$result['error']}_\n\nلطفاً دوباره تلاش کنید.",
                null, self::main_reply_keyboard($chat_id)
            );
            return;
        }

        $authority = $result['authority'];
        GRB_Wallet::start_deposit( $chat_id, $amount, $authority );

        $pay_url = GCS_Payment::gateway_url( $authority );
        $amount_fmt = number_format($amount);

        // ساخت پیام با Bold + Link + Quote روی متن پرداخت
        // متن کامل پیام (plain):
        $label      = "💳 پرداخت آنلاین کلیک کنید";
        $line1      = "✅ درخواست شارژ ثبت شد";
        $line2      = "💰 مبلغ: {$amount_fmt} تومان";
        $line3      = "برای پرداخت روی لینک زیر بزنید:";
        $line5      = "⏱️ این لینک ۳۰ دقیقه اعتبار دارد.";
        $line6      = "پس از پرداخت موفق، موجودی کیف پول شما به‌روزرسانی می‌شود.";

        $plain_text = "{$line1}\n\n{$line2}\n\n{$line3}\n\n{$label}\n\n{$line5}\n{$line6}";

        // محاسبه offset‌های UTF-16
        $off_line1   = 0;
        $len_line1   = GRB_API::utf16_length( $line1 );

        $off_line2   = $len_line1 + 2; // \n\n
        $len_line2_amount = GRB_API::utf16_length( "💰 مبلغ: " );
        $off_amount  = $off_line2 + $len_line2_amount;
        $len_amount  = GRB_API::utf16_length( "{$amount_fmt} تومان" );

        $off_label   = $off_line2 + GRB_API::utf16_length( $line2 ) + 2 // \n\n
                     + GRB_API::utf16_length( $line3 ) + 2; // \n\n
        $len_label   = GRB_API::utf16_length( $label );

        $parts = [
            // Bold روی «درخواست شارژ ثبت شد»
            [ 'type' => 'Bold', 'from_index' => $off_line1, 'length' => $len_line1 ],
            // Bold روی مبلغ
            [ 'type' => 'Bold', 'from_index' => $off_amount, 'length' => $len_amount ],
            // Quote روی خط لینک
            [ 'type' => 'Quote', 'from_index' => $off_label, 'length' => $len_label ],
            // Bold روی متن لینک
            [ 'type' => 'Bold', 'from_index' => $off_label, 'length' => $len_label ],
            // Link روی متن لینک
            [
                'type'       => 'Link',
                'from_index' => $off_label,
                'length'     => $len_label,
                'link_url'   => $pay_url,
                'link'       => [ 'type' => 'hyperlink', 'hyperlink_data' => [ 'url' => $pay_url ] ],
            ],
        ];

        $body = [
            'chat_id'              => $chat_id,
            'text'                 => $plain_text,
            'disable_notification' => false,
            'metadata'             => [ 'meta_data_parts' => $parts ],
        ];
        $result = GRB_API::send_raw( 'sendMessage', $body );
        // fallback بدون metadata اگه خطا گرفت
        if ( ! $result['ok'] ) {
            unset( $body['metadata'] );
            GRB_API::send_raw( 'sendMessage', $body );
        }
    }

    /** نمایش اطلاعات کارت برای شارژ کیف پول + درخواست رسید */
    private static function wallet_topup_card_info( string $chat_id, int $amount ): void {
        if ( $amount < 10000 ) {
            GRB_API::send_message( $chat_id, "❌ حداقل مبلغ شارژ ۱۰,۰۰۰ تومان است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        if ( ! class_exists('GCS_Manual_Payment') || ! GCS_Manual_Payment::is_enabled() ) {
            GRB_API::send_message( $chat_id, "❌ پرداخت کارت‌به‌کارت غیرفعال است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        $s = method_exists('GCS_Manual_Payment','get_settings') ? GCS_Manual_Payment::get_settings() : [];
        $card   = trim( (string)( $s['card_number'] ?? '' ) );
        $holder = trim( (string)( $s['card_holder'] ?? '' ) );
        $bank   = trim( (string)( $s['bank_name'] ?? '' ) );
        if ( $card === '' ) {
            GRB_API::send_message( $chat_id, "❌ شماره کارت تنظیم نشده است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        // ذخیره‌ی مبلغ در state
        $user = GRB_Database::get_user( $chat_id );
        $sd   = GRB_Database::get_state_data( $user );
        $sd['wallet_topup_amount'] = $amount;
        GRB_Database::set_state( $chat_id, 'awaiting_wallet_receipt', $sd );

        $amt_fmt = number_format( $amount );
        $msg  = "💵 **شارژ کیف پول — کارت‌به‌کارت**\n\n";
        $msg .= "مبلغ زیر را به کارت واریز کرده و عکس رسید را همین‌جا ارسال فرمایید.\n";
        $msg .= "پس از تأیید، موجودی کیف پول شما شارژ می‌شود.\n\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "**💰 مبلغ: {$amt_fmt} تومان**\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        $msg .= "💳 شماره کارت:\n`{$card}`\n";
        if ( $holder !== '' ) $msg .= "👤 به نام: **{$holder}**\n";
        if ( $bank !== '' )   $msg .= "🏦 بانک: {$bank}\n";
        $msg .= "\n━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "> 📩 بعد از واریز، عکس رسید را همین‌جا ارسال فرمایید 📷 (یا متن رسید را بفرستید).\n\n";
        $msg .= "منتظر عکس یا پیام شما هستیم...";

        $cancel_kb = GRB_API::chat_keypad([
            [ GRB_API::inline_button('cancel:manual', '❌ انصراف از کارت‌به‌کارت') ],
        ]);
        GRB_API::send_message_formatted( $chat_id, $msg, null, $cancel_kb );
    }

    /** دریافت رسیدِ شارژ کیف پول (عکس یا متن) → اعلان به ادمین با دکمه‌های تأیید/رد */
    private static function handle_wallet_receipt( string $chat_id, int $amount, string $first_name, string $file_id = '', string $caption = '', string $message_id = '' ): void {
        if ( $amount < 10000 ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            GRB_API::send_message( $chat_id, "❌ مبلغ نامعتبر است. دوباره از «شارژ کیف پول» اقدام کنید.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        // شناسه‌ی یکتا برای این درخواست
        $pid = (int) get_option( 'grb_wtopup_seq', 1000 ) + 1;
        update_option( 'grb_wtopup_seq', $pid, false );
        update_option( 'grb_wtopup_pending_' . $pid, [
            'chat_id' => $chat_id,
            'amount'  => $amount,
            'name'    => $first_name,
            'ts'      => time(),
        ], false );

        GRB_Database::set_state( $chat_id, 'idle' );

        $amt_fmt = number_format( $amount );
        GRB_API::send_message( $chat_id,
            "✅ *رسید شارژ شما ثبت شد*\n\n"
          . "🔖 شماره: `#W{$pid}`\n"
          . "💰 مبلغ: **{$amt_fmt} تومان**\n\n"
          . "⏳ پس از تأیید ادمین، موجودی کیف پول شما شارژ می‌شود. 🙏",
            null, self::main_reply_keyboard($chat_id)
        );

        $u          = GRB_Database::get_user( $chat_id );
        $uname_line = ( $u && ! empty($u->username) ) ? '@' . $u->username : 'بدون آیدی';
        $detail =
            "💰 رسید شارژ کیف پول (کارت‌به‌کارت)\n"
          . "🔖 شماره: #W{$pid}\n"
          . "💰 مبلغ: {$amt_fmt} تومان\n"
          . "👤 کاربر: {$first_name}\n"
          . "🆔 آیدی: {$uname_line}\n"
          . ( $caption !== '' ? "📝 توضیح کاربر: {$caption}\n" : '' )
          . "\nبرای تأیید یا رد، یکی از دکمه‌های زیر را بزنید 👇";

        $action_kb = GRB_API::inline_keypad([
            [
                GRB_API::inline_button( "wok:{$pid}", '✅ تأیید شارژ' ),
                GRB_API::inline_button( "wno:{$pid}", '❌ رد شارژ' ),
            ],
        ]);

        self::forward_receipt_to_admins( $file_id, $message_id, $chat_id, $detail, $action_kb );
    }

    /** تأیید شارژ کیف پول از داخل ربات */
    private static function admin_wallet_approve( string $chat_id, int $pid ): void {
        $key  = 'grb_wtopup_pending_' . $pid;
        $data = get_option( $key, null );
        if ( ! is_array($data) ) {
            GRB_API::send_message( $chat_id, "⚠️ این درخواست شارژ قبلاً رسیدگی شده یا منقضی شده است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        delete_option( $key );

        $buyer  = (string) ( $data['chat_id'] ?? '' );
        $amount = (int) ( $data['amount'] ?? 0 );
        if ( $buyer === '' || $amount <= 0 ) {
            GRB_API::send_message( $chat_id, "❌ اطلاعات این درخواست نامعتبر است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $new_balance = GRB_Wallet::credit( $buyer, $amount, 'deposit', [ 'note' => "شارژ کارت‌به‌کارت #W{$pid} (تأیید ادمین)" ] );
        $amt_fmt = number_format( $amount );
        $bal_fmt = number_format( (int) $new_balance );

        GRB_API::send_message( $buyer,
            "✅ *شارژ کیف پول تأیید شد*\n\n"
          . "💰 مبلغ شارژ: **{$amt_fmt} تومان**\n"
          . "👛 موجودی جدید: **{$bal_fmt} تومان**",
            null, self::main_reply_keyboard($buyer)
        );
        GRB_API::send_message( $chat_id,
            "✅ شارژ #W{$pid} تأیید شد و {$amt_fmt} تومان به کیف پول کاربر اضافه شد.",
            null, self::main_reply_keyboard($chat_id)
        );
    }

    /** رد شارژ کیف پول از داخل ربات */
    private static function admin_wallet_reject( string $chat_id, int $pid ): void {
        $key  = 'grb_wtopup_pending_' . $pid;
        $data = get_option( $key, null );
        if ( ! is_array($data) ) {
            GRB_API::send_message( $chat_id, "⚠️ این درخواست شارژ قبلاً رسیدگی شده یا منقضی شده است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        delete_option( $key );

        $buyer = (string) ( $data['chat_id'] ?? '' );
        if ( $buyer !== '' ) {
            GRB_API::send_message( $buyer,
                "❌ متأسفانه رسید شارژ شما (#W{$pid}) تأیید نشد. اگر مبلغ را واریز کرده‌اید و فکر می‌کنید اشتباه شده لطفاً از طریق پشتیبانی با ما در تماس باشید.",
                null, self::main_reply_keyboard($buyer)
            );
        }
        GRB_API::send_message( $chat_id, "❌ شارژ #W{$pid} رد شد و به کاربر اطلاع داده شد.", null, self::main_reply_keyboard($chat_id) );
    }

    /** فوروارد عکس رسید به ادمین‌ها + ارسال پیام اطلاعات با دکمه‌های اقدام (عمومی) */
    private static function forward_receipt_to_admins( string $file_id, string $message_id, string $from_chat_id, string $detail_text, array $action_kb ): void {
        $admin_ids = array_filter( array_map('trim', explode(',', (string) get_option('grb_admin_chat_ids', ''))) );

        $dl_done = false; $dl_bytes = ''; $dl_ext = 'jpg';
        $ensure_download = function() use ( &$dl_done, &$dl_bytes, &$dl_ext, $file_id ) {
            if ( $dl_done || $file_id === '' ) { $dl_done = true; return; }
            $dl_done = true;
            $finfo   = GRB_API::get_file( $file_id );
            $url     = $finfo['data']['file_url'] ?? $finfo['data']['download_url'] ?? $finfo['data']['url'] ?? '';
            if ( ! empty($finfo['ok']) && $url ) {
                $dl = GRB_API::download_file( $url );
                if ( ! empty($dl['ok']) ) { $dl_bytes = $dl['bytes']; $dl_ext = $dl['ext'] ?: 'jpg'; }
            }
        };

        foreach ( $admin_ids as $admin_id ) {
            $sent = false;
            if ( $message_id !== '' ) {
                $r = GRB_API::forward_message( $from_chat_id, $message_id, $admin_id );
                if ( ! empty($r['ok']) ) $sent = true;
            }
            if ( ! $sent && $file_id !== '' ) {
                $r = GRB_API::send_file( $admin_id, $file_id, "📷 رسید" );
                if ( ! empty($r['ok']) ) $sent = true;
            }
            if ( ! $sent && $file_id !== '' ) {
                $ensure_download();
                if ( $dl_bytes !== '' ) {
                    $r = GRB_API::send_media_from_bytes( $admin_id, $dl_bytes, "receipt.{$dl_ext}", 'Image', "📷 رسید" );
                    if ( ! empty($r['ok']) ) $sent = true;
                }
            }
            // پیام اطلاعات + دکمه‌ها (شیشه‌ای اجباری)
            GRB_API::send_message( $admin_id, $detail_text, $action_kb, null, true );
        }
    }

    /* ───────── دستیار هوش مصنوعی (AvalAI) ───────── */

    /** ورود به گفتگوی هوش مصنوعی از ماژول‌های دیگر (مثل چت ناشناس) */
    public static function start_ai_chat( string $chat_id ): void {
        self::ai_start( $chat_id );
    }

    private static function ai_start( string $chat_id ): void {
        if ( ! class_exists('GRB_AI') || ! GRB_AI::is_ready() ) {
            GRB_API::send_message( $chat_id, "❌ دستیار هوش مصنوعی در حال حاضر در دسترس نیست.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        // شروع جلسه‌ی گفتگو با حافظه‌ی خالی
        GRB_Database::set_state( $chat_id, 'ai_chat', [ 'ai_history' => [] ] );

        $kb = GRB_API::chat_keypad([
            [ GRB_API::inline_button('ai:end', '🚪 پایان گفتگو') ],
        ]);
        GRB_API::send_message_formatted( $chat_id, GRB_AI::get_welcome(), null, $kb );
    }

    private static function ai_handle_message( string $chat_id, string $text ): void {
        if ( ! class_exists('GRB_AI') || ! GRB_AI::is_ready() ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            GRB_API::send_message( $chat_id, "❌ دستیار هوش مصنوعی غیرفعال شد.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        $text = trim( $text );
        if ( $text === '' ) return;

        // محدودیت روزانه / پرداخت / دعوت
        $decision = GRB_AI::consume( $chat_id );
        if ( empty( $decision['allowed'] ) ) {
            self::ai_send_limit( $chat_id, $decision );
            return;
        }

        $user    = GRB_Database::get_user( $chat_id );
        $sd      = GRB_Database::get_state_data( $user );
        $history = isset($sd['ai_history']) && is_array($sd['ai_history']) ? $sd['ai_history'] : [];

        // پیام کاربر را به تاریخچه اضافه کن
        $history[] = [ 'role' => 'user', 'content' => $text ];

        // فقط N پیام آخر را نگه دار
        $limit = GRB_AI::get_history_limit();
        $trimmed = $limit > 0 ? array_slice( $history, -$limit ) : [ end($history) ];

        // ساخت پیام‌ها: system + تاریخچه
        $messages = array_merge(
            [ [ 'role' => 'system', 'content' => GRB_AI::get_system() ] ],
            $trimmed
        );

        $resp = GRB_AI::ask( $messages );

        if ( empty($resp['ok']) ) {
            GRB_Database::log( $chat_id, 'out', 'ai_error', [ 'error' => $resp['error'] ?? '' ] );
            GRB_API::send_message( $chat_id, "❌ خطا در ارتباط با هوش مصنوعی. لطفاً دوباره تلاش کنید." );
            return;
        }

        $reply = $resp['text'];

        // پاسخ را به تاریخچه اضافه و ذخیره کن
        $history[] = [ 'role' => 'assistant', 'content' => $reply ];
        if ( $limit > 0 ) $history = array_slice( $history, -$limit );
        $sd['ai_history'] = $history;
        GRB_Database::set_state( $chat_id, 'ai_chat', $sd );

        GRB_API::send_message_formatted( $chat_id, $reply, null, null );

        // اگر این پیام از کیف پول هزینه شد، یک اطلاع کوتاه بده
        if ( ($decision['mode'] ?? '') === 'paid' && (int)($decision['charged'] ?? 0) > 0 ) {
            $charged = number_format( (int) $decision['charged'] );
            $bal     = number_format( (int) ($decision['balance'] ?? 0) );
            GRB_API::send_message( $chat_id, "💳 {$charged} تومان بابت این پیام از کیف پول کسر شد. موجودی: {$bal} تومان" );
        }
    }

    /** پس از اتمام سهمیه: نمایش دکمه‌های خرید اشتراک / اشتراک رایگان. */
    private static function ai_send_limit( string $chat_id, array $decision ): void {
        $rows = [];
        if ( class_exists('GRB_AI') && GRB_AI::has_plans() ) {
            $rows[] = [ GRB_API::inline_button('ai:plans', '🛒 خرید اشتراک') ];
        }
        if ( class_exists('GRB_Referral') && GRB_Referral::is_enabled() && class_exists('GRB_AI') && GRB_AI::get_invite_bonus() > 0 ) {
            $rows[] = [ GRB_API::inline_button('ai:freesub', '🎁 اشتراک رایگان') ];
        }

        if ( empty( $rows ) ) {
            GRB_API::send_message( $chat_id, "⚠️ سهمیه‌ی امروزِ گفتگوی شما با هوش مصنوعی تمام شد. فردا دوباره امتحان کنید." );
            return;
        }

        $rows[] = [ GRB_API::inline_button('ai:end', '🚪 پایان گفتگو') ];
        GRB_API::send_message_formatted(
            $chat_id,
            GRB_AI::limit_message( $chat_id, $decision ),
            GRB_API::inline_keypad( $rows ),
            null
        );
    }

    /** فهرست پلن‌های اشتراک هوش مصنوعی. */
    private static function ai_show_plans( string $chat_id ): void {
        $plans = class_exists('GRB_AI') ? GRB_AI::get_plans( true ) : [];
        if ( empty( $plans ) ) {
            GRB_API::send_message( $chat_id, "در حال حاضر پلنی برای خرید موجود نیست." );
            return;
        }

        $msg  = "🛒 **پلن‌های اشتراک هوش مصنوعی**\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        $rows = [];
        foreach ( $plans as $p ) {
            $title = (string) ( $p['title'] ?? 'اشتراک' );
            $price = number_format( (int) ( $p['price'] ?? 0 ) );
            $days  = (int) ( $p['days'] ?? 0 );
            $desc  = trim( (string) ( $p['desc'] ?? '' ) );

            $msg .= "• **{$title} — {$price} تومان" . ( $days ? " / {$days} روز**" : "**" ) . "\n";
            if ( $desc !== '' ) $msg .= "> {$desc}\n";
            $msg .= "\n";

            $rows[] = [ GRB_API::inline_button( 'ai:buy:' . $p['id'], "خرید: {$title} ({$price} ت)" ) ];
        }
        $rows[] = [ GRB_API::inline_button('ai:cancel', '❌ انصراف') ];

        GRB_API::send_message_formatted( $chat_id, $msg, GRB_API::inline_keypad( $rows ), null );
    }

    /** پس از انتخاب یک پلن: انتخاب روش پرداخت (کیف پول یا درگاه). */
    private static function ai_show_plan_pay( string $chat_id, string $plan_id ): void {
        $plan = class_exists('GRB_AI') ? GRB_AI::get_plan( $plan_id ) : null;
        if ( ! $plan || empty( $plan['enabled'] ) ) {
            GRB_API::send_message( $chat_id, "❌ این پلن دیگر در دسترس نیست." );
            return;
        }
        $price = (int) ( $plan['price'] ?? 0 );
        $days  = max( 1, (int) ( $plan['days'] ?? 30 ) );
        $title = (string) ( $plan['title'] ?? 'اشتراک' );

        // پلن رایگان → فعال‌سازی مستقیم
        if ( $price <= 0 ) {
            self::ai_grant_and_confirm( $chat_id, $plan_id );
            return;
        }

        $msg  = "🧾 **{$title}**\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "قیمت: **" . number_format($price) . "** تومان\n";
        $msg .= "مدت: **{$days}** روز\n";
        $desc = trim( (string) ( $plan['desc'] ?? '' ) );
        if ( $desc !== '' ) $msg .= "\n> {$desc}\n";

        $rows = [];
        if ( class_exists('GRB_Wallet') && (int) GRB_Wallet::get_balance( $chat_id ) >= $price ) {
            $rows[] = [ GRB_API::inline_button( 'ai:wallet:' . $plan_id, '💼 پرداخت از کیف پول' ) ];
        }
        if ( class_exists('GCS_Payment') ) {
            $rows[] = [ GRB_API::inline_button( 'ai:gw:' . $plan_id, '💳 پرداخت با درگاه' ) ];
        }
        if ( class_exists('GCS_Manual_Payment') && GCS_Manual_Payment::is_enabled() ) {
            $s_card = method_exists('GCS_Manual_Payment','get_settings') ? GCS_Manual_Payment::get_settings() : [];
            if ( ! empty( trim( (string)( $s_card['card_number'] ?? '' ) ) ) ) {
                $rows[] = [ GRB_API::inline_button( 'ai:card:' . $plan_id, '💵 پرداخت کارت‌به‌کارت' ) ];
            }
        }
        $rows[] = [ GRB_API::inline_button('ai:plans', '↩️ بازگشت به پلن‌ها') ];

        if ( count( $rows ) === 1 ) { // فقط دکمه‌ی بازگشت → روش پرداختی نیست
            GRB_API::send_message( $chat_id, "❌ در حال حاضر روش پرداختی در دسترس نیست." );
            return;
        }

        $msg .= "\nروش پرداخت را انتخاب کنید:";
        GRB_API::send_message_formatted( $chat_id, $msg, GRB_API::inline_keypad( $rows ), null );
    }

    /** خرید پلن از طریق درگاه پرداخت (Zarinpal). */
    private static function ai_buy_plan_gateway( string $chat_id, string $plan_id ): void {
        if ( ! class_exists('GRB_AI') || ! class_exists('GCS_Payment') ) {
            GRB_API::send_message( $chat_id, "❌ درگاه پرداخت در دسترس نیست." );
            return;
        }
        GRB_API::send_message( $chat_id, "⏳ در حال ایجاد لینک پرداخت..." );

        $phone = class_exists('GRB_Database') ? (string) GRB_Database::get_user_meta( $chat_id, 'phone' ) : '';
        $res   = GRB_AI::create_payment( $chat_id, $plan_id, $phone );

        if ( empty( $res['ok'] ) ) {
            GRB_API::send_message( $chat_id, "❌ خطا در ایجاد لینک پرداخت:\n" . ( $res['error'] ?? 'نامشخص' ) );
            return;
        }
        $pay_url   = $res['url'];
        $l_head    = '💳 لینک پرداخت آماده است:';
        $l_btn     = 'برای پرداخت آنلاین اینجا کلیک کنید';
        $l_expire  = '⏱️ این لینک ۳۰ دقیقه اعتبار دارد.';
        $l_footer  = 'پس از پرداخت موفق، اشتراک به صورت خودکار فعال خواهد شد.';

        $plain_text = "{$l_head}\n\n{$l_btn}\n\n{$l_expire}\n{$l_footer}";

        $off_head = 0;
        $len_head = GRB_API::utf16_length( $l_head );

        $off_btn  = $len_head + 2; // \n\n
        $len_btn  = GRB_API::utf16_length( $l_btn );

        $parts = [
            [ 'type' => 'Bold',  'from_index' => $off_head, 'length' => $len_head ],
            [ 'type' => 'Bold',  'from_index' => $off_btn,  'length' => $len_btn ],
            [ 'type' => 'Quote', 'from_index' => $off_btn,  'length' => $len_btn ],
            [
                'type'       => 'Link',
                'from_index' => $off_btn,
                'length'     => $len_btn,
                'link_url'   => $pay_url,
                'link'       => [ 'type' => 'hyperlink', 'hyperlink_data' => [ 'url' => $pay_url ] ],
            ],
        ];

        GRB_API::send_raw( 'sendMessage', [
            'chat_id'              => $chat_id,
            'text'                 => $plain_text,
            'disable_notification' => false,
            'metadata'             => [ 'meta_data_parts' => $parts ],
        ] );
    }

    /** نمایش اطلاعات کارت برای خرید اشتراک هوش مصنوعی. */
    private static function ai_buy_plan_card( string $chat_id, string $plan_id ): void {
        if ( ! class_exists('GCS_Manual_Payment') || ! GCS_Manual_Payment::is_enabled() ) {
            GRB_API::send_message( $chat_id, "❌ پرداخت کارت‌به‌کارت در حال حاضر غیرفعال است." );
            return;
        }
        $plan = class_exists('GRB_AI') ? GRB_AI::get_plan( $plan_id ) : null;
        if ( ! $plan || empty( $plan['enabled'] ) ) {
            GRB_API::send_message( $chat_id, "❌ این پلن دیگر در دسترس نیست." );
            return;
        }
        $s      = method_exists('GCS_Manual_Payment','get_settings') ? GCS_Manual_Payment::get_settings() : [];
        $card   = trim( (string)( $s['card_number'] ?? '' ) );
        $holder = trim( (string)( $s['card_holder'] ?? '' ) );
        $bank   = trim( (string)( $s['bank_name']   ?? '' ) );
        if ( $card === '' ) {
            GRB_API::send_message( $chat_id, "❌ شماره کارت تنظیم نشده است. لطفاً به پشتیبانی اطلاع دهید." );
            return;
        }

        $title    = (string) ( $plan['title'] ?? 'اشتراک' );
        $price    = (int)    ( $plan['price'] ?? 0 );
        $days     = (int)    ( $plan['days']  ?? 0 );
        $price_fmt = number_format( $price );

        // ذخیره اطلاعات پلن در state
        GRB_Database::set_state( $chat_id, 'awaiting_ai_receipt', [
            'ai_plan_id'    => $plan_id,
            'ai_plan_title' => $title,
            'ai_plan_price' => $price,
            'ai_plan_days'  => $days,
        ]);

        $msg  = "💵 **پرداخت کارت‌به‌کارت — اشتراک هوش مصنوعی**\n\n";
        $msg .= "مبلغ زیر را به کارت واریز کنید و عکس رسید را همین‌جا ارسال فرمایید.\n";
        $msg .= "پس از تأیید، اشتراک به صورت خودکار فعال خواهد شد.\n\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "🤖 **پلن: {$title}**\n";
        $msg .= "💰 **مبلغ: {$price_fmt} تومان**\n";
        if ( $days > 0 ) $msg .= "📅 **مدت: {$days} روز**\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        $msg .= "💳 شماره کارت:\n`{$card}`\n";
        if ( $holder !== '' ) $msg .= "👤 به نام: **{$holder}**\n";
        if ( $bank   !== '' ) $msg .= "🏦 بانک: {$bank}\n";
        $msg .= "\n━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "> 📩 بعد از واریز، عکس رسید را همین‌جا ارسال فرمایید 📷 (یا متن رسید را بفرستید).\n\n";
        $msg .= "منتظر عکس یا پیام شما هستیم...";

        $cancel_kb = GRB_API::chat_keypad([
            [ GRB_API::inline_button('cancel:manual', '❌ انصراف از کارت‌به‌کارت') ],
        ]);
        GRB_API::send_message_formatted( $chat_id, $msg, null, $cancel_kb );
    }

    /** پردازش رسید کارت‌به‌کارت برای خرید اشتراک هوش مصنوعی. */
    private static function handle_ai_card_receipt( string $chat_id, string $first_name, string $file_id, string $caption, array $data, string $message_id = '' ): void {
        $plan_id    = (string) ( $data['ai_plan_id']    ?? '' );
        $plan_title = (string) ( $data['ai_plan_title'] ?? 'اشتراک' );
        $plan_price = (int)    ( $data['ai_plan_price'] ?? 0 );
        $plan_days  = (int)    ( $data['ai_plan_days']  ?? 0 );

        if ( $plan_id === '' ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            self::show_main_menu( $chat_id, $first_name );
            return;
        }

        // شماره یکتا برای این رسید
        $pid = (int) get_option( 'grb_ai_card_seq', 2000 ) + 1;
        update_option( 'grb_ai_card_seq', $pid, false );
        update_option( 'grb_ai_card_pending_' . $pid, [
            'chat_id'    => $chat_id,
            'plan_id'    => $plan_id,
            'plan_title' => $plan_title,
            'plan_price' => $plan_price,
            'plan_days'  => $plan_days,
            'name'       => $first_name,
            'ts'         => time(),
        ], false );

        GRB_Database::set_state( $chat_id, 'idle' );

        $price_fmt = number_format( $plan_price );
        GRB_API::send_message( $chat_id,
            "✅ *رسید شما با موفقیت ثبت شد*\n\n"
          . "🔖 *شماره رسید:* `#AI{$pid}`\n"
          . "🤖 *پلن:* {$plan_title}\n"
          . "💰 *مبلغ:* **{$price_fmt} تومان**\n\n"
          . "━━━━━━━━━━━━━━━━━━━━\n"
          . "⏳ منتظر تأیید ادمین باشید.\n"
          . "به‌محض تأیید، اشتراک هوش مصنوعی شما فعال خواهد شد. 🙏",
            null, self::main_reply_keyboard($chat_id)
        );

        $u          = GRB_Database::get_user( $chat_id );
        $uname_line = ( $u && ! empty($u->username) ) ? '@' . $u->username : 'بدون آیدی';
        $admin_caption =
            "🤖 رسید خرید اشتراک هوش مصنوعی (کارت‌به‌کارت)\n"
          . "🔖 شماره: #AI{$pid}\n"
          . "🤖 پلن: {$plan_title}\n"
          . "💰 مبلغ: {$price_fmt} تومان\n"
          . "👤 کاربر: {$first_name}\n"
          . "🆔 آیدی: {$uname_line}\n"
          . ( $caption !== '' ? "📝 توضیح کاربر: {$caption}\n" : '' )
          . "\nبرای تأیید یا رد، یکی از دکمه‌های زیر را بزنید 👇";

        $action_kb = GRB_API::inline_keypad([
            [
                GRB_API::inline_button( "aiok:{$pid}", '✅ تأیید اشتراک' ),
                GRB_API::inline_button( "aino:{$pid}", '❌ رد رسید' ),
            ],
        ]);

        self::forward_receipt_to_admins( $file_id, $message_id, $chat_id, $admin_caption, $action_kb );
    }

    /** تأیید رسید اشتراک هوش مصنوعی توسط ادمین → فعال‌سازی پلن. */
    private static function admin_ai_card_approve( string $chat_id, int $pid ): void {
        $key  = 'grb_ai_card_pending_' . $pid;
        $data = get_option( $key, null );
        if ( ! is_array($data) ) {
            GRB_API::send_message( $chat_id, "⚠️ رسید #AI{$pid} قبلاً رسیدگی شده یا منقضی شده است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        delete_option( $key );

        $buyer      = (string) ( $data['chat_id']    ?? '' );
        $plan_id    = (string) ( $data['plan_id']    ?? '' );
        $plan_title = (string) ( $data['plan_title'] ?? 'اشتراک' );
        $plan_days  = (int)    ( $data['plan_days']  ?? 30 );
        $plan_price = (int)    ( $data['plan_price'] ?? 0 );

        if ( $buyer === '' || $plan_id === '' ) {
            GRB_API::send_message( $chat_id, "❌ اطلاعات این رسید نامعتبر است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        $days   = max( 1, $plan_days );
        $expiry = class_exists('GRB_AI') ? GRB_AI::grant_sub( $buyer, $days ) : 0;
        $date   = $expiry ? wp_date( 'Y/m/d', $expiry ) : '—';
        $price_fmt = number_format( $plan_price );

        GRB_Database::set_state( $buyer, 'ai_chat', [ 'ai_history' => [] ] );
        GRB_API::send_message_formatted( $buyer,
            "✅ **اشتراک هوش مصنوعی فعال شد!**\n\n"
          . "🤖 پلن: **{$plan_title}**\n"
          . "📅 اعتبار تا: **{$date}**\n\n"
          . "اکنون می‌توانید بدون محدودیت با هوش مصنوعی گفتگو کنید. 🤖",
            GRB_API::inline_keypad([
                [ GRB_API::inline_button('ai:end', '🚪 پایان گفتگو') ],
            ]), null
        );
        GRB_API::send_message( $chat_id,
            "✅ رسید #AI{$pid} تأیید شد و اشتراک «{$plan_title}» برای کاربر فعال شد.",
            null, self::main_reply_keyboard($chat_id)
        );
    }

    /** رد رسید اشتراک هوش مصنوعی توسط ادمین → اطلاع به کاربر. */
    private static function admin_ai_card_reject( string $chat_id, int $pid ): void {
        $key  = 'grb_ai_card_pending_' . $pid;
        $data = get_option( $key, null );
        if ( ! is_array($data) ) {
            GRB_API::send_message( $chat_id, "⚠️ رسید #AI{$pid} قبلاً رسیدگی شده یا منقضی شده است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        delete_option( $key );

        $buyer = (string) ( $data['chat_id'] ?? '' );
        if ( $buyer !== '' ) {
            GRB_API::send_message( $buyer,
                "❌ متأسفانه رسید پرداخت شما (#AI{$pid}) تأیید نشد. اگر مبلغ را واریز کرده‌اید و فکر می‌کنید اشتباه شده لطفاً از طریق پشتیبانی با ما در تماس باشید.",
                null, self::main_reply_keyboard($buyer)
            );
        }
        GRB_API::send_message( $chat_id,
            "❌ رسید #AI{$pid} رد شد و به کاربر اطلاع داده شد.",
            null, self::main_reply_keyboard($chat_id)
        );
    }
    private static function ai_grant_and_confirm( string $chat_id, string $plan_id ): void {
        $plan = class_exists('GRB_AI') ? GRB_AI::get_plan( $plan_id ) : null;
        if ( ! $plan ) {
            GRB_API::send_message( $chat_id, "❌ پلن نامعتبر است." );
            return;
        }
        $days  = max( 1, (int) ( $plan['days'] ?? 30 ) );
        $title = (string) ( $plan['title'] ?? 'اشتراک' );
        $expiry = GRB_AI::grant_sub( $chat_id, $days );
        $date   = wp_date( 'Y/m/d', $expiry );

        GRB_Database::set_state( $chat_id, 'ai_chat', [ 'ai_history' => [] ] );
        GRB_API::send_message_formatted( $chat_id,
            "✅ اشتراک «{$title}» فعال شد!\n"
          . "اعتبار تا: {$date}\n"
          . "اکنون می‌توانید بدون محدودیت با هوش مصنوعی گفتگو کنید. 🤖",
            GRB_API::inline_keypad([
                [ GRB_API::inline_button('ai:end', '🚪 پایان گفتگو') ],
            ]), null );
    }

    /** خرید یک پلن از طریق کیف پول و فعال‌سازی اشتراک. */
    private static function ai_buy_plan_wallet( string $chat_id, string $plan_id ): void {
        $plan = class_exists('GRB_AI') ? GRB_AI::get_plan( $plan_id ) : null;
        if ( ! $plan || empty( $plan['enabled'] ) ) {
            GRB_API::send_message( $chat_id, "❌ این پلن دیگر در دسترس نیست." );
            return;
        }
        $price = (int) ( $plan['price'] ?? 0 );
        $days  = max( 1, (int) ( $plan['days'] ?? 30 ) );
        $title = (string) ( $plan['title'] ?? 'اشتراک' );

        if ( ! class_exists('GRB_Wallet') ) {
            GRB_API::send_message( $chat_id, "❌ کیف پول در دسترس نیست." );
            return;
        }

        $bal = (int) GRB_Wallet::get_balance( $chat_id );
        if ( $price > 0 && $bal < $price ) {
            $need = number_format( $price - $bal );
            GRB_API::send_message( $chat_id,
                "❌ موجودی کیف پول کافی نیست.\n"
              . "قیمت پلن: " . number_format($price) . " تومان\n"
              . "موجودی شما: " . number_format($bal) . " تومان\n"
              . "کسری: {$need} تومان",
                GRB_API::inline_keypad([
                    [ GRB_API::inline_button('m:wallet', '💰 شارژ کیف پول') ],
                    [ GRB_API::inline_button('ai:plans', '↩️ بازگشت به پلن‌ها') ],
                ]), null );
            return;
        }

        if ( $price > 0 ) {
            $res = GRB_Wallet::debit( $chat_id, $price, 'ai_sub', [ 'note' => 'اشتراک هوش مصنوعی: ' . $title ] );
            if ( empty( $res['success'] ) ) {
                GRB_API::send_message( $chat_id, "❌ خطا در کسر از کیف پول. دوباره تلاش کنید." );
                return;
            }
        }

        $expiry = GRB_AI::grant_sub( $chat_id, $days );
        $date   = wp_date( 'Y/m/d', $expiry );

        // برگشت به حالت گفتگو تا کاربر بتواند ادامه دهد
        GRB_Database::set_state( $chat_id, 'ai_chat', [ 'ai_history' => [] ] );
        GRB_API::send_message_formatted( $chat_id,
            "✅ اشتراک «{$title}» فعال شد!\n"
          . "اعتبار تا: {$date}\n"
          . "اکنون می‌توانید بدون محدودیت با هوش مصنوعی گفتگو کنید. 🤖",
            GRB_API::inline_keypad([
                [ GRB_API::inline_button('ai:end', '🚪 پایان گفتگو') ],
            ]), null );
    }

    /** صفحه‌ی دریافت اشتراک رایگان (کد دعوت + توضیحات). */
    private static function ai_show_freesub( string $chat_id ): void {
        if ( ! class_exists('GRB_Referral') || ! GRB_Referral::is_enabled() ) {
            GRB_API::send_message( $chat_id, "در حال حاضر دریافت اشتراک رایگان فعال نیست." );
            return;
        }
        $stats = GRB_Referral::user_stats( $chat_id );
        $code  = (string) ( $stats['invite_code'] ?? '' );
        $link  = (string) ( $stats['bot_link'] ?? '' );
        $conf  = (int) ( $stats['confirmed'] ?? 0 );
        $bonus = class_exists('GRB_AI') ? GRB_AI::get_invite_bonus() : 0;
        $desc  = class_exists('GRB_AI') ? GRB_AI::get_freesub_desc() : '';

        $msg  = "🎁 **اشتراک رایگان با دعوت دوستان**\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        if ( $desc !== '' ) $msg .= $desc . "\n\n";
        if ( $bonus > 0 ) $msg .= "با دعوت دوستانت، هر دعوتِ تأییدشده برای تو **+{$bonus} پیام رایگان روزانه** اضافه می‌کند.\n\n";
        $msg .= "👥 تعداد دعوت‌های تأییدشده شما: **{$conf}**\n\n";
        if ( $code ) $msg .= "🎫 کد دعوت شما:\n`{$code}`\n\n";
        if ( $link ) $msg .= "🤖 لینک ربات:\n`{$link}`\n\n";
        $msg .= "دوستانت پس از ورود به ربات، کافی است کد دعوتت را وارد کنند تا پاداش به حساب تو اضافه شود.";

        GRB_API::send_message_formatted( $chat_id, $msg, GRB_API::inline_keypad([
            [ GRB_API::inline_button('ai:end', '🚪 پایان گفتگو') ],
        ]), null );
    }

    private static function show_wallet_history( string $chat_id ): void {
        $txs = GRB_Wallet::get_transactions( $chat_id, 15 );
        $balance = GRB_Wallet::get_balance( $chat_id );

        $msg  = "📋 *تاریخچه تراکنش‌ها*\n\n";
        $msg .= "موجودی فعلی: " . number_format($balance) . " تومان\n";
        $msg .= "─────────────────\n\n";

        if ( empty($txs) ) {
            $msg .= "هیچ تراکنشی یافت نشد.";
        } else {
            $type_labels = [
                'deposit'       => '💳 شارژ',
                'purchase'      => '🛒 خرید',
                'refund'        => '↩️ بازگشت',
                'admin_adjust'  => '⚙️ تنظیم ادمین',
            ];
            foreach ( $txs as $tx ) {
                $label  = $type_labels[$tx->tx_type] ?? $tx->tx_type;
                $amount = (int) $tx->amount;
                $sign   = $amount > 0 ? '+' : '';
                $amount_fmt = $sign . number_format($amount);
                $date   = mb_substr( $tx->created_at, 0, 16 );
                $msg .= "{$label}\n";
                $msg .= "  {$amount_fmt} تومان — {$date}\n";
                if ( $tx->ref_id ) $msg .= "  پیگیری: {$tx->ref_id}\n";
                $msg .= "\n";
            }
        }

        $rows = [
            [ GRB_API::inline_button('m:wallet', '↩️ بازگشت به کیف پول') ],
        ];

        GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    /**
     * هندلر state: کاربر داره مبلغ دلخواه شارژ رو وارد می‌کنه
     */
    public static function handle_wallet_amount_input( string $chat_id, string $text, string $first_name ): void {
        $amount = (int) preg_replace('/[^\d]/', '', $text);
        if ( $amount < 10000 ) {
            GRB_API::send_message( $chat_id,
                "❌ مبلغ نامعتبر است. حداقل ۱۰,۰۰۰ تومان وارد کنید.\n\nلطفاً دوباره وارد کنید یا انصراف بدهید:",
                null,
                GRB_API::chat_keypad([
                    [ GRB_API::inline_button('back:menu', '↩️ انصراف') ],
                ])
            );
            return;
        }
        if ( $amount > 50000000 ) {
            GRB_API::send_message( $chat_id,
                "❌ حداکثر مبلغ شارژ ۵۰ میلیون تومان است.",
                null, self::main_reply_keyboard($chat_id)
            );
            return;
        }
        GRB_Database::set_state( $chat_id, 'idle' );
        self::initiate_wallet_topup( $chat_id, $amount, $first_name );
    }

    private static function show_faq( string $chat_id ): void {
        $msg = get_option('grb_faq_message', '');
        if ( ! $msg ) {
            $msg  = "❓ *سوالات متداول*\n\n";
            $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";

            $msg .= "⚙️ *آیا می‌توانم داخل پنل کاربری، حجم، زمان یا سرورها را مدیریت کنم؟*\n\n";
            $msg .= "✔️ بله، در پنل کاربری می‌توانید سرورها را تغییر دهید، حجم و زمان باقی‌مانده را مشاهده کنید و اشتراک خود را مدیریت نمایید.\n\n";

            $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";

            $msg .= "📈 *آیا برای ترید (بایننس، کریپتو) مناسب است؟*\n\n";
            $msg .= "✔️ بله، سرویس ما برای ترید و معاملات ارز دیجیتال بهینه‌سازی شده و دارای سرورهای کم‌لگ و پایدار است.\n\n";

            $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";

            $msg .= "🔒 *VPN اطلاعات من را مخفی می‌کند؟ ISP یا دولت می‌تواند فعالیت‌های من را ببیند؟*\n\n";
            $msg .= "✔️ بدون شک مخفی خواهد بود، زیرا با اتصال به IP، VPN واقعی شما مخفی می‌شود و فعالیت‌هایتان از دید ISP و نهادهای نظارتی پنهان می‌ماند. ما سیاست عدم ثبت لاگ (No-Log) داریم.\n\n";

            $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";

            $msg .= "📶 *آیا این کانفیگ‌ها برای تمامی اپراتورها مناسب هستند؟*\n\n";
            $msg .= "✔️ بله، سرویس روی تمام اپراتورهای موبایل و اینترنت ثابت خانگی تست و بهینه‌سازی شده است.\n\n";

            $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";

            $msg .= "🛡️ *آیا کانفیگ‌ها تضمینی و همیشه متصل هستند؟*\n\n";
            $msg .= "✔️ بله تضمینی هستند، اما به دلیل غیرقابل پیش‌بینی بودن وضعیت اینترنت کشور، امکان قطعی چند ساعت وجود دارد. در صورتی که قطعی از ۷۲ ساعت عبور کند و نتوانیم مشکل را برطرف کنیم، می‌توانید با ارسال درخواست بازگشت وجه از طریق پشتیبانی، هزینه سفارش خود را دریافت نمایید.\n\n";

            $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";

            $msg .= "🌍 *سرورها در مولتی لوکیشن هستند یا تک سرور؟*\n\n";
            $msg .= "✔️ سرورهای ما در چندین کشور مختلف (مولتی لوکیشن) قرار دارند و کاربران می‌توانند سرور دلخواه خود را انتخاب کنند.\n\n";

            $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";

            $msg .= "📱 *روی چه دستگاه‌ها و سیستم‌عامل‌هایی کار می‌کند؟*\n\n";
            $msg .= "✔️ سرویس ما در حال حاضر فقط از طریق گوشی‌های اندروید قابل استفاده است، اما به زودی سرویس‌های ویژه آیفون و ویندوز نیز اضافه خواهند شد.\n\n";

            $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";

            $msg .= "💰 *آیا ضمانت بازگشت وجه دارید؟*\n\n";
            $msg .= "✔️ بله، ضمانت بازگشت وجه ۱ روزه داریم. در صورت عدم اتصال یا رضایت، می‌توانید از طریق بخش پشتیبانی درخواست بازپرداخت دهید.\n\n";

            $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";

            $msg .= "💬 اگر سوال دیگری دارید، روی «🎧 پشتیبانی» بزنید.";
        }
        GRB_API::send_message( $chat_id, $msg, null, self::main_reply_keyboard($chat_id) );
    }

    private static function show_download( string $chat_id ): void {
        $intro = get_option('grb_download_message', '');
        if ( ! $intro ) {
            $intro = "📱 برای استفاده اشتراک آخرین نسخه اپلیکیشن BlueNetV.P.N را از لینک زیر دانلود کرده و نام کاربری و رمز عبور داده شده رو داخل اپلیکیشن وارد کنید.";
        }
        $btn_rows = [
            [ GRB_API::inline_button('app:download', '📲 دانلود اپلیکیشن') ],
        ];
        GRB_API::send_message( $chat_id, $intro, GRB_API::inline_keypad($btn_rows), self::main_reply_keyboard($chat_id) );
    }

    private static function send_download_links( string $chat_id ): void {
        $links = get_option('grb_download_link_message', '');
        if ( ! $links ) {
            $links = "📲 *لینک دانلود مستقیم:*\nhttps://jasemhooti2.ir/BlueNet.apk\n\n📚 *آموزش استفاده:*\nhttps://www.instacell.ir/help.html 🌐";
        }
        GRB_API::send_message( $chat_id, $links, null, self::main_reply_keyboard($chat_id) );
    }

    private static function show_reseller( string $chat_id ): void {
        $content = get_option('gcs_content', []);
        $url   = is_array($content) && ! empty($content['reseller_url']) ? $content['reseller_url'] : '';

        if ( ! $url ) {
            GRB_API::send_message( $chat_id, '⏳ دکمه نمایندگی در حال حاضر تنظیم نشده است.', null, self::main_reply_keyboard() );
            return;
        }

        $msg  = "🤝 درخواست نمایندگی\n\n";
        $msg .= "برای ثبت درخواست و دریافت نمایندگی به آیدی زیر پیام دهید:\n\n";
        $msg .= $url;

        GRB_API::send_message( $chat_id, $msg, null, self::main_reply_keyboard() );
    }

    private static function show_support( string $chat_id ): void {
        $support_text = get_option('grb_support_message', '');
        if ( ! $support_text ) {
            $support_username = get_option('grb_support_username', '');
            $support_text =
                "🎧 *پشتیبانی*\n\n"
              . "در صورت بروز هرگونه مشکل یا سوال، می‌توانید با ما در ارتباط باشید:\n\n"
              . "📨 از طریق همین ربات پیام بدهید\n"
              . "🌐 یا به سایت ما مراجعه کنید.\n\n"
              . "⏰ ساعات پاسخگویی: ۹ صبح تا ۱۲ شب";
            if ( $support_username ) {
                $support_text .= "\n\n💬 پشتیبانی: {$support_username}";
            }
        }
        GRB_API::send_message( $chat_id, $support_text, null, self::main_reply_keyboard() );
    }

    private static function show_referral_panel( string $chat_id, string $first_name ): void {
        if ( ! class_exists('GRB_Referral') || ! GRB_Referral::is_enabled() ) {
            GRB_API::send_message( $chat_id,
                "❌ سیستم دعوت دوستان در حال حاضر فعال نیست.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        $stats       = GRB_Referral::user_stats( $chat_id );
        $invite_code = $stats['invite_code'];
        $bot_link    = $stats['bot_link'];

        if ( ! $bot_link ) {
            GRB_API::send_message( $chat_id,
                "⚠️ *تنظیم نام ربات*\n\nمدیر سایت هنوز نام کاربری ربات را در تنظیمات وارد نکرده. لطفاً به مدیر اطلاع دهید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        $threshold = $stats['threshold'];
        $confirmed = $stats['confirmed'];
        $rewards   = $stats['rewards'];

        $progress = $confirmed % $threshold;
        $remaining = $threshold - $progress;

        $filled = str_repeat('●', $progress);
        $empty  = str_repeat('○', $threshold - $progress);
        $bar = $filled . $empty;

        $threshold_fa = self::to_fa_digits( (string) $threshold );
        $confirmed_fa = self::to_fa_digits( (string) $confirmed );
        $rewards_fa   = self::to_fa_digits( (string) $rewards );
        $progress_fa  = self::to_fa_digits( (string) $progress );
        $remaining_fa = self::to_fa_digits( (string) $remaining );

        $vpn_on = (bool) get_option( 'grb_vpn_features_enabled', 1 );

        if ( $vpn_on ) {
            $header =
                "🔥 **دعوت کن، ۵ گیگ کانفیگ هدیه بگیر!**\n\n"
              . "فقط **{$threshold_fa} نفر** رو به ربات دعوت کن؛ وقتی اونا کد دعوتت رو ثبت کنن و کانفیگ تست دریافت کنن، یک کانفیگ اختصاصی **۵ گیگ** هدیه می‌گیری 🎁\n\n";
        } else {
            // متن جایگزین — بدون اشاره به VPN/کانفیگ، مربوط به سایر امکانات ربات
            $header = get_option( 'grb_referral_intro_alt', '' );
            if ( $header ) {
                $header = rtrim( strtr( $header, [ '{threshold}' => $threshold_fa ] ) ) . "\n\n";
            } else {
                $header =
                    "🎁 **دوستانت رو دعوت کن و جایزه بگیر!**\n\n"
                  . "فقط **{$threshold_fa} نفر** رو به ربات دعوت کن؛ با هر دعوت موفق، شانس گردونهٔ شانس، امتیاز و اعتبار کیف پول دریافت می‌کنی 🎉\n\n";
            }
        }

        $text =
            $header
          . "🎫 **کد دعوت:**\n`{$invite_code}`\n\n"
          . "🔗 **ربات:**\n`{$bot_link}`\n\n"
          . "━━━━━━━━━━━━━━━━━━━━\n"
          . "📊 **آمار شما:**\n\n"
          . "✅ دعوت‌های تأییدشده: **{$confirmed_fa}** نفر\n"
          . "🎁 جایزه‌های دریافتی: **{$rewards_fa}** عدد\n\n"
          . "📈 **تا دریافت جایزه بعدی:**\n"
          . "{$bar} **({$progress_fa}/{$threshold_fa})**\n\n";

        // نوار پیشرفت به سمت کانفیگ نامحدود (سیستم پیشرفته)
        if ( $vpn_on && class_exists('GRB_Referral_Plus') && GRB_Referral_Plus::is_enabled() ) {
            $cap = GRB_Referral_Plus::unlimited_count();
            $cur = min( $confirmed, $cap );
            $pct = $cap > 0 ? (int) round( $cur / $cap * 100 ) : 0;
            $blocks = (int) round( $pct / 10 );
            $pbar = str_repeat('█', $blocks) . str_repeat('░', 10 - $blocks);
            $cur_fa = self::to_fa_digits( (string)$cur );
            $cap_fa = self::to_fa_digits( (string)$cap );
            $pct_fa = self::to_fa_digits( (string)$pct );
            $text .= "\n━━━━━━━━━━━━━━━━━━━━\n";
            $text .= "♾️ **مسیر کانفیگ نامحدود:**\n";
            $text .= "{$pbar} {$pct_fa}٪\n";
            $text .= "{$cur_fa} از **{$cap_fa}** نفر دعوت شده‌اند.\n";
        }

        if ( $remaining > 0 && $remaining < $threshold ) {
            $text .= "فقط **{$remaining_fa} نفر** دیگر دعوت کنید 🚀\n";
        } elseif ( $progress === 0 && $rewards === 0 ) {
            $text .= "فقط **{$threshold_fa} نفر** دعوت کنید 🚀\n";
        } elseif ( $progress === 0 && $rewards > 0 ) {
            $text .= "برای جایزه بعدی، **{$threshold_fa} نفر** دیگر دعوت کنید 🚀\n";
        }

        // ساخت دکمه‌ها: اگه هنوز رفرال نداره، دکمه «ثبت کد دعوت» نشون بده
        $rows = [];
        if ( ! GRB_Referral::user_has_referrer( $chat_id ) ) {
            $rows[] = [ GRB_API::inline_button('enter_invite_code', '🎫 من کد دعوت دارم') ];
        }
        if ( class_exists('GRB_Referral_Plus') && GRB_Referral_Plus::is_enabled() ) {
            $prow = GRB_Referral_Plus::get_row( $chat_id );
            $spins = (int)$prow->spins_available;
            $spin_label = $spins > 0 ? '🎡 گردونه شانس (' . self::to_fa_digits((string)$spins) . ')' : '🎡 گردونه شانس';
            $rows[] = [ GRB_API::inline_button('rp:wheel', $spin_label) ];
            $rows[] = [
                GRB_API::inline_button('rp:rank',   '🏆 رتبه‌بندی ماهانه'),
                GRB_API::inline_button('rp:record', '📊 رکورد من'),
            ];
            $cf = GRB_Referral::count_confirmed( $chat_id );
            if ( $cf >= 1 && $cf < GRB_Referral_Plus::unlimited_count() ) {
                $rows[] = [ GRB_API::inline_button('rp:tired', '😩 خسته شدم، جایزه فعلی رو بده') ];
            }
        }
        $rows[] = [ GRB_API::inline_button('back:menu', '🏠 منوی اصلی') ];

        GRB_API::send_message_formatted( $chat_id, $text, GRB_API::inline_keypad($rows), null );

        // پیام تبلیغاتی برای فوروارد
        if ( $vpn_on ) {
            $promo_template = get_option('grb_referral_promo', '');
            if ( ! $promo_template ) {
                $promo_template =
                    "🔥 هنوز داری برای V.P.N پول زیاد میدی و آخرشم قطعی می‌خوری؟!\n\n"
                  . "یه ربات تو روبیکا پیدا کردم که هم تست رایگان میده، هم کانــفیـگ‌هاش واقعاً پرسرعت و بدون قطعیه 👀\n\n"
                  . "🎁 با کد دعوت من کانفیگ تست رایگان بگیر!\n"
                  . "🎫 کد دعوت: `{code}`\n\n"
                  . "✅ اتصـال پایدار و بدون قطعی\n"
                  . "🌍 چندین لوکیشـن فعال\n"
                  . "⚡ سرعت عالی روی همه اپراتورها\n"
                  . "🎮 مناسب گیم، استریم و دانلود\n"
                  . "🛡 کیفیت بالا + فعال‌سازی فوری\n\n"
                  . "💥 قبل خریـد هم می‌تونی رایگان تستش کنی!\n\n"
                  . "👇 ورود به ربات:\n"
                  . "`{link}`\n\n"
                  . "بعد از /start روی «🎁 دعوت دوستان» → «🎫 ثبت کد دعوت» بزن و کد `{code}` رو وارد کن.";
            }
        } else {
            // متن تبلیغاتی جایگزین — بدون اشاره به VPN/کانفیگ، معرفی سایر امکانات ربات
            $promo_template = get_option('grb_referral_promo_alt', '');
            if ( ! $promo_template ) {
                $promo_template =
                    "🤖 یه ربات باحال تو روبیکا پیدا کردم، حتماً امتحانش کن!\n\n"
                  . "🎮 کلی بازی گروهی و دونفره (مافیا، جاسوس، نبرد کلمات، حدس ایموجی و...)\n"
                  . "💬 چت ناشناس و گفتگو با هوش مصنوعی\n"
                  . "🎬 دانلود استوری و پست روبینو\n"
                  . "🎡 گردونهٔ شانس و جایزهٔ روزانه\n\n"
                  . "🎫 با کد دعوت من وارد شو: `{code}`\n\n"
                  . "👇 ورود به ربات:\n"
                  . "`{link}`\n\n"
                  . "بعد از /start روی «🎁 دعوت دوستان» → «🎫 ثبت کد دعوت» بزن و کد `{code}` رو وارد کن.";
            }
        }

        $promo_text = strtr( $promo_template, [
            '{threshold}' => $threshold_fa,
            '{link}'      => $bot_link,
            '{code}'      => $invite_code,
        ]);

        GRB_API::send_message_formatted( $chat_id, $promo_text );
    }

    /* ═══════════════════════════════════════════════════════════════
       سیستم دعوت پیشرفته — نمایش‌ها
    ═══════════════════════════════════════════════════════════════ */

    /** گردونه شانس */
    private static function handle_wheel_spin( string $chat_id ): void {
        if ( ! class_exists('GRB_Referral_Plus') || ! GRB_Referral_Plus::is_enabled() ) return;

        $res = GRB_Referral_Plus::spin_wheel( $chat_id );

        if ( empty($res['ok']) ) {
            $err = $res['error'] ?? '';
            if ( $err === 'no_spins' ) {
                GRB_API::send_message( $chat_id,
                    "🎡 *گردونه شانس*\n\nشما شانسی برای چرخاندن ندارید.\n"
                  . "با دعوت هر دوست، یک شانس گردونه می‌گیرید! 🎁",
                    null, self::referral_back_keypad()
                );
            } elseif ( $err === 'no_prizes' ) {
                GRB_API::send_message( $chat_id,
                    "🎡 گردونه در حال حاضر جایزه‌ای ندارد. بعداً امتحان کنید.",
                    null, self::referral_back_keypad()
                );
            }
            return;
        }

        $prize = $res['prize'];
        $row   = GRB_Referral_Plus::get_row( $chat_id );
        $left  = self::to_fa_digits( (string)(int)$row->spins_available );

        if ( $prize->type === 'none' ) {
            $msg = "🎡 گردونه چرخید...\n\n😔 این بار شانس نیاوردید!\n\nشانس‌های باقیمانده: {$left}";
        } else {
            $msg = "🎡 گردونه چرخید...\n\n🎉 *تبریک!* شما برنده شدید:\n\n🎁 *{$prize->title}*\n\n";
            if ( $prize->type === 'credit' ) {
                $msg .= "💰 " . self::to_fa_digits(number_format((int)$prize->amount)) . " تومان به کیف پول شما اضافه شد.\n\n";
            } elseif ( $prize->type === 'config' ) {
                $msg .= "♾️ کانفیگ شما در پیام جداگانه ارسال شد.\n\n";
            } elseif ( $prize->type === 'points' ) {
                $msg .= "⭐ " . self::to_fa_digits((string)(int)$prize->amount) . " امتیاز اضافه شد.\n\n";
            } elseif ( $prize->type === 'spin' ) {
                $msg .= "🎡 " . self::to_fa_digits((string)(int)$prize->amount) . " شانس اضافه گرفتید!\n\n";
            }
            $msg .= "شانس‌های باقیمانده: {$left}";
        }

        $rows = [];
        if ( (int)$row->spins_available > 0 ) {
            $rows[] = [ GRB_API::inline_button('rp:wheel', '🎡 چرخاندن دوباره') ];
        }
        $rows[] = [ GRB_API::inline_button('m:referral', '↩️ بازگشت') ];
        GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    /** رتبه‌بندی ماهانه */
    private static function show_monthly_rank( string $chat_id ): void {
        if ( ! class_exists('GRB_Referral_Plus') ) return;

        $board = GRB_Referral_Plus::monthly_leaderboard( 5 );
        $mine  = GRB_Referral_Plus::user_monthly_rank( $chat_id );

        $medals = ['🥇','🥈','🥉','🏅','🎖️'];
        $msg = "🏆 **رتبه‌بندی ماهانه دعوت**\n\n";
        if ( ! $board ) {
            $msg .= "هنوز کسی این ماه دعوتی ثبت نکرده. شما اولین باشید! 🚀\n\n";
        } else {
            foreach ( $board as $i => $b ) {
                $medal = $medals[$i] ?? ('🔹' . self::to_fa_digits((string)($i+1)));
                $name  = '';
                if ( class_exists('GRB_Database') ) {
                    $u = GRB_Database::get_user( $b->referrer_id );
                    $name = $u && $u->first_name ? $u->first_name : 'کاربر';
                }
                $cnt = self::to_fa_digits( (string)(int)$b->total );
                $msg .= "{$medal} {$name} — **{$cnt}** دعوت\n";
            }
            $msg .= "\n";
        }

        $msg .= "━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "📍 رتبه شما این ماه: **" . self::to_fa_digits((string)$mine['rank']) . "**";
        $msg .= " (با " . self::to_fa_digits((string)$mine['count']) . " دعوت)\n";
        $msg .= "\n🎁 **جوایز نفرات برتر:**";

        // ─── جوایز به‌صورت دکمه شیشه‌ای — مستقیم از پنل ادمین خوانده می‌شن ───
        $prizes      = GRB_Referral_Plus::rank_prizes();
        $inline_rows = [];
        foreach ( $prizes as $i => $pr ) {
            if ( trim((string)$pr) === '' ) continue;
            $rank_fa       = self::to_fa_digits( (string)($i+1) );
            $inline_rows[] = [ GRB_API::inline_button( 'rp:rank', "{$medals[$i]} نفر {$rank_fa}: {$pr}" ) ];
        }

        GRB_API::send_message_formatted( $chat_id, $msg, GRB_API::inline_keypad($inline_rows), self::referral_back_keypad() );
    }

    /** رکورد شخصی */
    private static function show_personal_record( string $chat_id ): void {
        if ( ! class_exists('GRB_Referral_Plus') ) return;

        $row   = GRB_Referral_Plus::get_row( $chat_id );
        $total = class_exists('GRB_Referral') ? GRB_Referral::count_confirmed( $chat_id ) : 0;

        $best_day  = self::to_fa_digits( (string)(int)$row->best_day );
        $best_week = self::to_fa_digits( (string)(int)$row->best_week );
        $total_fa  = self::to_fa_digits( (string)$total );
        $points_fa = self::to_fa_digits( (string)(int)$row->points );
        $comm_fa   = self::to_fa_digits( number_format((int)$row->commission_total) );

        $msg  = "📊 *رکورد شخصی شما*\n\n";
        $msg .= "🔥 بیشترین دعوت یک روز: *{$best_day}* نفر\n";
        $msg .= "📅 بیشترین دعوت یک هفته: *{$best_week}* نفر\n";
        $msg .= "👥 کل دعوت‌های تأییدشده: *{$total_fa}* نفر\n\n";
        $msg .= "⭐ امتیاز قرعه‌کشی: *{$points_fa}*\n";
        $msg .= "💰 مجموع کمیسیون دریافتی: *{$comm_fa}* تومان";

        GRB_API::send_message( $chat_id, $msg, null, self::referral_back_keypad() );
    }

    /** دریافت اعتبار «خسته شدم» — فقط اعتبار به‌ازای دعوت‌ها */
    private static function show_tired_choice( string $chat_id ): void {
        if ( ! class_exists('GRB_Referral_Plus') ) return;

        $confirmed = class_exists('GRB_Referral') ? GRB_Referral::count_confirmed( $chat_id ) : 0;
        $per       = GRB_Referral_Plus::tired_credit_per_invite();
        $total     = $confirmed * $per;
        $confirmed_fa = self::to_fa_digits( (string)$confirmed );
        $per_fa       = self::to_fa_digits( number_format($per) );
        $total_fa     = self::to_fa_digits( number_format($total) );

        $msg  = "😩 *دریافت اعتبار*\n\n";
        $msg .= "👥 دعوت‌های تأییدشده شما: *{$confirmed_fa}* نفر\n";
        $msg .= "💰 اعتبار قابل دریافت: *{$total_fa} تومان*\n";
        $msg .= "(به ازای هر دعوت {$per_fa} تومان)\n\n";
        $msg .= "⚠️ این اعتبار فقط *یک‌بار* قابل دریافت است.\n";
        $msg .= "پس از دریافت، شمارنده دعوت‌ها صفر می‌شود.";

        $rows = [
            [ GRB_API::inline_button('rp:tired:credit', "✅ دریافت {$total_fa} تومان اعتبار") ],
            [ GRB_API::inline_button('m:referral', '↩️ انصراف') ],
        ];
        GRB_API::send_message( $chat_id, $msg, GRB_API::inline_keypad($rows), null );
    }

    /** اجرای دریافت اعتبار «خسته شدم» */
    private static function handle_tired_claim( string $chat_id, string $choice ): void {
        if ( ! class_exists('GRB_Referral_Plus') ) return;

        $res = GRB_Referral_Plus::claim_tired( $chat_id, 'credit' );
        if ( empty($res['ok']) ) {
            $err = $res['error'] ?? '';
            $txt = "❌ امکان دریافت اعتبار نیست.";
            if ( $err === 'already_claimed' ) $txt = "⚠️ شما قبلاً این اعتبار را دریافت کرده‌اید.";
            elseif ( $err === 'no_invites' )  $txt = "❌ ابتدا باید حداقل یک دعوت موفق داشته باشید.";
            GRB_API::send_message( $chat_id, $txt, null, self::referral_back_keypad() );
            return;
        }

        $invites_fa = self::to_fa_digits( (string)(int)($res['invites'] ?? 0) );
        $amount     = self::to_fa_digits( number_format((int)$res['amount']) );
        GRB_API::send_message( $chat_id,
            "✅ *اعتبار دریافت شد!*\n\n"
          . "💰 {$amount} تومان (بابت {$invites_fa} دعوت) به کیف پول شما اضافه شد.\n\n"
          . "🔄 شمارنده دعوت‌های شما صفر شد و می‌توانید از نو شروع کنید!",
            null, self::referral_back_keypad()
        );
    }

    private static function referral_back_keypad(): array {
        return GRB_API::chat_keypad([
            [ GRB_API::inline_button('m:referral', '↩️ بازگشت به دعوت') ],
            [ GRB_API::inline_button('back:menu', '🏠 منوی اصلی') ],
        ]);
    }

    private static function handle_trial_request( string $chat_id, string $first_name ): void {

        if ( ! class_exists('GCS_Inventory') || ! class_exists('GCS_TrialOrder') ) {
            GRB_API::send_message( $chat_id,
                "❌ *سرویس در دسترس نیست*\n\nافزونه فروشگاه فعال نیست.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        if ( ! get_option('grb_trial_enabled', 1) ) {
            GRB_API::send_message( $chat_id,
                "❌ کانفیگ تست در حال حاضر غیرفعال است.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        // ─── قفل سراسری برای این کاربر — جلوگیری از تحویل دوبل ───
        // اگه کاربر چند بار سریع پشت سر هم بزنه، فقط اولی پردازش بشه
        global $wpdb;
        $lock_name = 'grb_trial_' . substr( md5($chat_id), 0, 24 );
        $got_lock  = $wpdb->get_var( $wpdb->prepare( "SELECT GET_LOCK(%s, 0)", $lock_name ) );
        if ( $got_lock !== '1' ) {
            GRB_API::send_message( $chat_id,
                "⏳ درخواست شما در حال پردازش است. لطفاً چند ثانیه صبر کنید...",
                null, self::main_reply_keyboard()
            );
            return;
        }

        try {
            self::handle_trial_request_locked( $chat_id, $first_name );
        } finally {
            $wpdb->get_var( $wpdb->prepare( "SELECT RELEASE_LOCK(%s)", $lock_name ) );
        }
    }

    private static function handle_trial_request_locked( string $chat_id, string $first_name ): void {
        $trial_stats = GCS_Inventory::trial_stats();
        if ( ($trial_stats['available'] ?? 0) <= 0 ) {
            GRB_API::send_message( $chat_id,
                "❌ *کانفیگ تست موجود نیست.*\n\nموجودی تمام شده. لطفاً بعداً مراجعه کنید.\n\n"
              . "برای خرید محصولات پولی /start بزنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        // ─── بررسی اینکه آیا این chat_id قبلاً کانفیگ تست گرفته یا نه ───
        // به جای GCS_TrialOrder::phone_has_trial() که normalize_phone می‌کنه
        // و chat_id روبیکا رو خراب می‌کنه، مستقیم در دیتابیس چک می‌کنیم.
        // از دو منبع چک می‌کنیم:
        //   ۱) wp_gcs_trial_orders با buyer_phone = chat_id
        //   ۲) wp_grb_orders با order_type='trial' و delivered=1
        global $wpdb;
        try {
            $already_in_gcs = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}gcs_trial_orders
                 WHERE buyer_phone=%s AND status='delivered'",
                $chat_id
            ));
            $already_in_grb = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders
                 WHERE chat_id=%s AND order_type='trial' AND delivered=1",
                $chat_id
            ));
            $already = ( $already_in_gcs + $already_in_grb ) > 0;
        } catch ( \Throwable $e ) {
            GRB_Database::log( $chat_id, 'in', 'trial_check_error', $e->getMessage() );
            GRB_API::send_message( $chat_id, "⚠️ خطا در بررسی سابقه. لطفاً دقایقی دیگر تلاش کنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        if ( $already ) {
            GRB_API::send_message( $chat_id,
                "⚠️ شما قبلاً کانفیگ تست دریافت کرده‌اید.\n\n"
              . "هر حساب روبیکا فقط یک‌بار می‌تواند کانفیگ تست رایگان دریافت کند.\n\n"
              . "برای کانفیگ رایگان بیشتر می‌توانید از طریق دکمه دعوت دوستان اقدام فرمایید\n\n"
              . "برای خرید نسخه کامل /start بزنید. 🛒",
                null, self::main_reply_keyboard()
            );
            return;
        }

        $wpdb->last_error = '';

        try {
            $order_id = GCS_TrialOrder::create([
                'user_id'     => 0,
                'buyer_name'  => $first_name ?: 'کاربر روبیکا',
                'buyer_email' => '',
                'buyer_phone' => $chat_id,
                'source' => 'rubika',
                'device_fp'   => 'rubika:' . $chat_id,
                'buyer_ip'    => '0.0.0.0',
            ]);
        } catch ( \Throwable $e ) {
            GRB_Database::log( $chat_id, 'in', 'trial_create_exception', $e->getMessage() );
            GRB_API::send_message( $chat_id,
                "❌ *خطای داخلی در ثبت درخواست*\n\nخطا: `" . substr( $e->getMessage(), 0, 200 ) . "`",
                null, self::main_reply_keyboard()
            );
            return;
        }

        if ( ! $order_id ) {
            $db_error = $wpdb->last_error ?: 'خطای نامشخص';
            GRB_Database::log( $chat_id, 'in', 'trial_create_failed', $db_error );
            GRB_API::send_message( $chat_id,
                "❌ *خطا در ثبت درخواست*\n\nعلت فنی: `" . substr( $db_error, 0, 200 ) . "`",
                null, self::main_reply_keyboard()
            );
            return;
        }

        GRB_Database::link_order( $order_id, $chat_id, 'trial' );

        try {
            $code_row = GCS_Inventory::pop_trial_code( $order_id );
        } catch ( \Throwable $e ) {
            GCS_TrialOrder::mark_failed( $order_id );
            GRB_API::send_message( $chat_id,
                "❌ *خطا در تحویل کد*\n\nخطا: `" . substr( $e->getMessage(), 0, 200 ) . "`",
                null, self::main_reply_keyboard()
            );
            return;
        }

        if ( ! $code_row ) {
            GCS_TrialOrder::mark_failed( $order_id );
            GRB_API::send_message( $chat_id,
                "❌ *کانفیگ تست تمام شد.*\n\nمتأسفانه موجودی در این لحظه تمام شد.\nلطفاً بعداً دوباره امتحان کنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        GCS_TrialOrder::mark_delivered( $order_id, $code_row->code, (int)$code_row->id );
        GRB_Database::mark_order_delivered( $order_id, 'trial' );

        $trial_order = GCS_TrialOrder::get( $order_id );
        if ( $trial_order ) {
            do_action( 'gcs_trial_delivered', $trial_order, $code_row->code );
        }

        $creds_block = self::format_credentials_block( $code_row->code );

        $msg  = "🎉 کانفیگ تست رایگان شما آماده است!\n\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "🔑 کد کانفیگ تست:\n\n";
        $msg .= "{$creds_block}\n\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        $msg .= "> ⚠️ توجه: برای استفاده، آخرین نسخه اپلیکیشن BlueNetVPN را دانلود کرده و نام کاربری و رمز عبور داده شده رو داخل اپلیکیشن وارد کنید.\n\n";
        $msg .= "[📥 برای دانلود اپلیکیشن اینجا کلیک کنید](https://jasemhooti2.ir/BlueNet.apk)\n\n";
        $msg .= "هر حساب فقط **یک‌بار** کانفیگ تست رایگان دریافت می‌کند.\n\n";
        $msg .= "برای **خرید نسخه کامل** /start بزنید. 🛒";

        GRB_API::send_message_formatted( $chat_id, $msg, null, self::main_reply_keyboard() );

        // اعلان به ادمین: کانفیگ تست جدید تحویل داده شد
        if ( get_option('grb_notify_new_trial', 0) ) {
            $time    = wp_date('H:i');
            $user    = GRB_Database::get_user( $chat_id );
            $name    = $user && $user->first_name ? $user->first_name : 'کاربر روبیکا';
            $sid     = ( $user && ! empty($user->sender_id) ) ? (string) $user->sender_id : '';
            $uname   = self::resolve_user_username( $chat_id, $sid );
            $id_line = $uname !== '' ? $uname : 'بدون آیدی';
            self::notify_admins(
                "🧪 کانفیگ تست جدید تحویل داده شد\n"
              . "━━━━━━━━━━━━━━━━━━━━\n"
              . "👤 کاربر: {$name}\n"
              . "🆔 آیدی: {$id_line}\n"
              . "📅 زمان: {$time}",
                $chat_id
            );
        }

        self::process_referral_confirmation( $chat_id );
    }

    private static function process_referral_confirmation( string $invited_id ): void {
        if ( ! class_exists('GRB_Referral') || ! GRB_Referral::is_enabled() ) return;

        $result = GRB_Referral::confirm_invite( $invited_id );
        if ( empty($result['success']) ) return;

        $referrer_id = $result['referrer_id'];
        $confirmed   = $result['confirmed_count'];
        $threshold   = $result['threshold'];

        // ─── سیستم دعوت پیشرفته ───
        if ( class_exists('GRB_Referral_Plus') && GRB_Referral_Plus::is_enabled() ) {
            $plus = GRB_Referral_Plus::on_invite_confirmed( $referrer_id, $confirmed );
            if ( ! empty($plus) ) {
                $extra = "\n";
                if ( ! empty($plus['points']) ) $extra .= "⭐ +" . self::to_fa_digits((string)$plus['points']) . " امتیاز\n";
                if ( ! empty($plus['spins']) )  $extra .= "🎡 +" . self::to_fa_digits((string)$plus['spins']) . " شانس گردونه\n";
                if ( ! empty($plus['rubino']) ) $extra .= "🎬 اشتراک روبینو " . self::to_fa_digits((string)$plus['rubino']) . " روزه فعال شد!\n";
                if ( ! empty($plus['unlimited']) ) $extra .= "♾️ کانفیگ نامحدود برای شما ارسال شد!\n";
                if ( trim($extra) !== '' ) {
                    GRB_API::send_message( $referrer_id, "🎁 *پاداش‌های دعوت:*\n" . $extra );
                }
            }
        }
        $remaining_for_next = $threshold - ( $confirmed % $threshold );
        if ( $remaining_for_next === $threshold ) $remaining_for_next = 0;

        $confirmed_fa = self::to_fa_digits( (string) $confirmed );
        $remaining_fa = self::to_fa_digits( (string) $remaining_for_next );

        $notification =
            "🎉 *تبریک! یک دعوت جدید تأیید شد*\n\n"
          . "یکی از دوستانی که شما دعوت کردید، تازه کانفیگ تست رایگان گرفت.\n\n"
          . "✅ تعداد دعوت‌های تأیید شده: *{$confirmed_fa}*\n";

        if ( $remaining_for_next > 0 ) {
            $notification .= "🎯 *{$remaining_fa}* نفر دیگر تا جایزه بعدی\n";
        }

        GRB_API::send_message( $referrer_id, $notification );

        if ( empty($result['reached_threshold']) ) return;

        if ( ! class_exists('GCS_Inventory') ) return;
        $stats = GCS_Inventory::referral_stats();
        if ( ($stats['available'] ?? 0) <= 0 ) {
            // اگه مخزن رفرال خالیه، از مخزن تست استفاده کن
            $trial_stats = GCS_Inventory::trial_stats();
            if ( ($trial_stats['available'] ?? 0) <= 0 ) {
                GRB_API::send_message( $referrer_id,
                    "🎁 *شما واجد شرایط جایزه شدید!*\n\n"
                  . "متأسفانه در حال حاضر موجودی کانفیگ جایزه تمام شده. به‌محض شارژ مجدد، جایزه شما ارسال خواهد شد."
                );
                wp_mail( get_option('admin_email'),
                    '[رفرال روبیکا] موجودی برای پاداش رفرال کافی نیست',
                    "کاربر {$referrer_id} واجد شرایط جایزه شد ولی موجودی مخزن رفرال و مخزن تست هر دو صفر است."
                );
                return;
            }
            $use_referral_pool = false;
        } else {
            $use_referral_pool = true;
        }

        $reward_order_id = GCS_TrialOrder::create([
            'user_id'     => 0,
            'buyer_name'  => 'پاداش رفرال روبیکا',
            'buyer_email' => '',
            'buyer_phone' => $referrer_id . '_grb_reward_' . $result['next_tier'],
            'source' => 'rubika',
            'device_fp'   => 'rubika_reward',
            'buyer_ip'    => '0.0.0.0',
        ]);

        if ( ! $reward_order_id ) return;

        $code_row = $use_referral_pool
            ? GCS_Inventory::pop_referral_code( $reward_order_id )
            : GCS_Inventory::pop_trial_code( $reward_order_id );

        if ( ! $code_row ) {
            GCS_TrialOrder::mark_failed( $reward_order_id );
            return;
        }

        GCS_TrialOrder::mark_delivered( $reward_order_id, $code_row->code, (int)$code_row->id );
        GRB_Referral::record_reward( $referrer_id, $result['next_tier'], $code_row->code, (int)$code_row->id );

        $threshold_fa = self::to_fa_digits( (string) $threshold );

        // استخراج credentials با parser یکپارچه
        $creds_block = self::format_credentials_block( $code_row->code );

        $reward_msg  = "🎁🎉 جایزه شما آماده است!\n\n";
        $reward_msg .= "تبریک! شما {$threshold_fa} نفر دعوت کردید و یک کانفیگ رایگان دریافت کردید.\n";
        $reward_msg .= "━━━━━━━━━━━━━━━━━━━━\n";
        $reward_msg .= "🔑 کد کانفیگ جایزه:\n\n";
        $reward_msg .= "{$creds_block}\n";
        $reward_msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        $reward_msg .= "⚠️ توجه: برای استفاده اشتراک آخرین نسخه اپلیکیشن BlueNetV.P.N را از لینک زیر دانلود کرده و نام کاربری و رمز عبور داده شده رو داخل اپلیکیشن وارد کنید.\n\n";
        $reward_msg .= "🌐 لینک دانلود مستقیم\n";
        $reward_msg .= "https://jasemhooti2.ir/BlueNet.apk\n\n";
        $reward_msg .= "🚀 با دعوت {$threshold_fa} نفر دیگر، جایزه بعدی شما هم آماده می‌شود!\n\n";
        $reward_msg .= "برای خرید نسخه کامل /start بزنید. 🛒";

        GRB_API::send_message( $referrer_id, $reward_msg );
    }

    // ═══════════════════════════════════════════════════════════════════
    // کارت‌به‌کارت
    // ═══════════════════════════════════════════════════════════════════

    // ─── نمایش اطلاعات کارت و راهنما ───────────────────────────────────
    public static function show_manual_payment_info( string $chat_id, int $product_id, string $first_name ): void {
        if ( ! class_exists('GCS_Manual_Payment') || ! GCS_Manual_Payment::is_enabled() ) {
            GRB_API::send_message( $chat_id, "❌ پرداخت کارت‌به‌کارت در حال حاضر غیرفعال است.", null, self::main_reply_keyboard() );
            return;
        }

        $product = GCS_Product::get( $product_id );
        if ( ! $product ) {
            GRB_API::send_message( $chat_id, "❌ محصول یافت نشد.", null, self::main_reply_keyboard() );
            return;
        }

        $s = GCS_Manual_Payment::get_settings();
        if ( ! $s['card_number'] ) {
            GRB_API::send_message( $chat_id, "❌ شماره کارت توسط مدیر تنظیم نشده. لطفاً به مدیر اطلاع دهید.", null, self::main_reply_keyboard() );
            return;
        }

        // ذخیره product_id در state
        GRB_Database::set_state( $chat_id, 'awaiting_manual_receipt', [
            'manual_product_id' => $product_id,
        ]);

        $price = number_format( (int) $product->price );

        $msg  = "💵 **روش پرداخت کارت‌به‌کارت**\n\n";
        $msg .= "مبلغ را به کارت زیر واریز کنید و عکس رسید را برای ما ارسال فرمایید.\n";
        $msg .= "پس از تأیید مبلغ، کانفیگ شما ارسال می‌شود.\n\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "**🎁 محصول: {$product->title}**\n";
        $msg .= "**💰 مبلغ: {$price} تومان**\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━\n\n";
        $msg .= "💳 شماره کارت:\n";
        $msg .= "`{$s['card_number']}`\n";
        if ( $s['card_holder'] ) $msg .= "👤 به نام: **{$s['card_holder']}**\n";
        if ( $s['bank_name'] )   $msg .= "🏦 بانک: {$s['bank_name']}\n";
        $msg .= "\n━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "> 📩 بعد از واریز، عکس رسید را همین‌جا ارسال فرمایید 📷 همچنین می‌توانید بجای عکس، متن رسید را هم به‌صورت کامل بفرستید.\n\n";
        $msg .= "منتظر عکس یا پیام شما هستیم...";

        // کیبورد ویژه: فقط انصراف
        $cancel_kb = GRB_API::chat_keypad([
            [ GRB_API::inline_button('cancel:manual', '❌ انصراف از کارت‌به‌کارت') ],
        ]);

        GRB_API::send_message_formatted( $chat_id, $msg, null, $cancel_kb );
    }

    // ─── ثبت رسید کاربر ────────────────────────────────────────────────
    // ─── پردازش عکس رسید کارت‌به‌کارت (روبیکا) ─────────────────────────
    public static function handle_receipt_photo_submission( string $chat_id, string $file_id, string $caption, string $first_name, int $product_id, string $message_id = '' ): void {
        if ( ! class_exists('GCS_Manual_Payment') || ! GCS_Manual_Payment::is_enabled() ) {
            GRB_API::send_message( $chat_id, "❌ پرداخت کارت‌به‌کارت غیرفعال است.", null, self::main_reply_keyboard() );
            GRB_Database::set_state( $chat_id, 'idle' );
            return;
        }
        if ( $file_id === '' ) {
            GRB_API::send_message( $chat_id, "❌ خطا در دریافت عکس. لطفاً دوباره بفرستید." );
            return;
        }

        $product = GCS_Product::get( $product_id );
        if ( ! $product ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            GRB_API::send_message( $chat_id, "❌ محصول دیگر در دسترس نیست.", null, self::main_reply_keyboard() );
            return;
        }

        // کد پیگیری از caption (اختیاری)
        $caption  = trim( $caption );
        $tracking = '';
        if ( $caption !== '' && preg_match('/\b(\d{6,20})\b/u', self::normalize_digits($caption), $m) ) {
            $tracking = $m[1];
        }

        $receipt_text = ( $caption !== '' ? $caption : '(عکس رسید بدون متن)' ) . "\n[📷 عکس رسید توسط کاربر ارسال شد]";

        $payment_id = GCS_Manual_Payment::create([
            'product_id'    => $product_id,
            'amount'        => (int) $product->price,
            'buyer_name'    => $first_name,
            'buyer_phone'   => $chat_id,
            'source'        => 'rubika',
            'receipt_text'  => $receipt_text,
            'tracking_code' => $tracking,
        ]);

        GRB_Database::set_state( $chat_id, 'idle' );

        if ( ! $payment_id ) {
            GRB_API::send_message( $chat_id, "❌ خطا در ثبت رسید. لطفاً دوباره تلاش کنید.", null, self::main_reply_keyboard() );
            return;
        }

        $price = number_format( (int) $product->price );

        // پیام موفقیت به کاربر
        GRB_API::send_message( $chat_id,
            "✅ *رسید شما با موفقیت ثبت شد*\n\n"
          . "🔖 *شماره رسید:* `#{$payment_id}`\n"
          . "🎁 *محصول:* {$product->title}\n"
          . "💰 *مبلغ:* {$price} تومان\n\n"
          . "━━━━━━━━━━━━━━━━━━━━\n"
          . "⏳ منتظر تأیید ادمین باشید.\n"
          . "به‌محض تأیید، کانفیگ شما از طریق همین ربات ارسال خواهد شد. 🙏",
            null, self::main_reply_keyboard()
        );

        // یوزرنیم از دیتابیس (اگه ثبت شده)
        $u          = GRB_Database::get_user( $chat_id );
        $uname_line = ( $u && ! empty($u->username) ) ? '@' . $u->username : 'بدون آیدی';

        $admin_caption =
            "💵 رسید کارت‌به‌کارت جدید (عکس)\n"
          . "🔖 شماره: #{$payment_id}\n"
          . "🎁 محصول: {$product->title}\n"
          . "💰 مبلغ: {$price} تومان\n"
          . "👤 کاربر: {$first_name}\n"
          . "🆔 آیدی: {$uname_line}\n"
          . ( $tracking ? "🔢 کد پیگیری: {$tracking}\n" : '' )
          . ( $caption !== '' ? "📝 توضیح کاربر: {$caption}\n" : '' )
          . "\nبرای تأیید یا رد، یکی از دکمه‌های زیر را بزنید 👇";

        // ذخیره‌ی اطلاعات این رسید تا دکمه‌های تأیید/رد خودکفا باشن
        update_option( 'grb_mp_pending_' . $payment_id, [
            'product_id' => $product_id,
            'chat_id'    => $chat_id,
            'name'       => $first_name,
            'amount'     => (int) $product->price,
            'title'      => $product->title,
            'ts'         => time(),
        ], false );

        // دکمه‌های شیشه‌ای تأیید/رد (در یک عرض، کنار هم)
        $action_kb = GRB_API::inline_keypad([
            [
                GRB_API::inline_button( "mpok:{$payment_id}", '✅ تأیید رسید' ),
                GRB_API::inline_button( "mpno:{$payment_id}", '❌ رد رسید' ),
            ],
        ]);

        // فوروارد عکس به ادمین‌ها — اول forwardMessage (که می‌دونیم کار می‌کنه)، بعد روش‌های پشتیبان
        $admin_ids = array_filter( array_map('trim', explode(',', (string) get_option('grb_admin_chat_ids', ''))) );

        // عکس فقط در صورت نیاز (روش پشتیبان) دانلود می‌شه — نه همیشه
        $dl_done = false; $dl_bytes = ''; $dl_ext = 'jpg';
        $ensure_download = function() use ( &$dl_done, &$dl_bytes, &$dl_ext, $file_id ) {
            if ( $dl_done ) return;
            $dl_done = true;
            $finfo   = GRB_API::get_file( $file_id );
            $url     = $finfo['data']['file_url'] ?? $finfo['data']['download_url'] ?? $finfo['data']['url'] ?? '';
            if ( ! empty($finfo['ok']) && $url ) {
                $dl = GRB_API::download_file( $url );
                if ( ! empty($dl['ok']) ) { $dl_bytes = $dl['bytes']; $dl_ext = $dl['ext'] ?: 'jpg'; }
            }
        };

        $photo_caption = "📷 رسید کارت‌به‌کارت #{$payment_id}";

        foreach ( $admin_ids as $admin_id ) {
            $sent   = false;
            $method = '';

            // روش ۱: forwardMessage (روشِ اصلی)
            if ( $message_id !== '' ) {
                $r1 = GRB_API::forward_message( $chat_id, $message_id, $admin_id );
                if ( ! empty($r1['ok']) ) { $sent = true; $method = 'forward'; }
            }

            // روش ۲ (پشتیبان): ارسال مستقیم با file_id
            if ( ! $sent ) {
                $r2 = GRB_API::send_file( $admin_id, $file_id, $photo_caption );
                if ( ! empty($r2['ok']) ) { $sent = true; $method = 'file_id'; }
            }

            // روش ۳ (پشتیبان): دانلود + آپلودِ مجدد
            if ( ! $sent ) {
                $ensure_download();
                if ( $dl_bytes !== '' ) {
                    $r3 = GRB_API::send_media_from_bytes( $admin_id, $dl_bytes, "receipt_{$payment_id}.{$dl_ext}", 'Image', $photo_caption );
                    if ( ! empty($r3['ok']) ) { $sent = true; $method = 'reupload'; }
                }
            }

            GRB_Database::log( $admin_id, 'out', 'receipt_photo_forward', [
                'sent'   => $sent,
                'method' => $method,
            ]);

            // پیامِ اطلاعات + دکمه‌های شیشه‌ای تأیید/رد (همیشه ارسال می‌شه؛ شیشه‌ای اجباری)
            $caption_to_send = $admin_caption;
            if ( ! $sent ) {
                $caption_to_send .= "\n\n⚠️ عکس رسید قابل نمایش نبود؛ کاربر می‌تواند کد پیگیری را هم به‌صورت متن بفرستد.";
            }
            GRB_API::send_message( $admin_id, $caption_to_send, $action_kb, null, true );

            unset( $r1, $r2, $r3 );
        }
    }

    /**
     * تأیید رسید کارت‌به‌کارت از داخل ربات → تحویل کانفیگ به کاربر
     */
    private static function admin_manual_approve( string $chat_id, int $payment_id ): void {
        $key  = 'grb_mp_pending_' . $payment_id;
        $data = get_option( $key, null );
        if ( ! is_array($data) ) {
            GRB_API::send_message( $chat_id, "⚠️ رسید #{$payment_id} قبلاً رسیدگی شده یا منقضی شده است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        delete_option( $key ); // جلوگیری از تأیید/رد دوباره

        $buyer      = (string) ( $data['chat_id'] ?? '' );
        $product_id = (int) ( $data['product_id'] ?? 0 );
        $buyer_name = (string) ( $data['name'] ?? 'کاربر روبیکا' );
        $amount     = (int) ( $data['amount'] ?? 0 );
        $title      = (string) ( $data['title'] ?? '' );

        $ok = self::deliver_manual_config( $buyer, $product_id, $buyer_name, $amount );

        if ( $ok ) {
            // به‌روزرسانیِ best-effort وضعیتِ رسید در افزونه‌ی اصلی (فقط متدهای صرفاً وضعیتی)
            if ( class_exists('GCS_Manual_Payment') ) {
                foreach ( ['set_status','update_status','mark_status'] as $mth ) {
                    if ( method_exists('GCS_Manual_Payment', $mth) ) {
                        try { GCS_Manual_Payment::$mth( $payment_id, 'approved' ); } catch ( \Throwable $e ) {}
                        break;
                    }
                }
            }
            GRB_API::send_message( $chat_id,
                "✅ رسید #{$payment_id} تأیید شد و کانفیگ «{$title}» برای کاربر ارسال شد.",
                null, self::main_reply_keyboard($chat_id)
            );
        } else {
            // اگه تحویل نشد، رکورد pending رو برگردون تا دوباره قابل تأیید باشه
            update_option( $key, $data, false );
            GRB_API::send_message( $chat_id,
                "❌ خطا در تحویل کانفیگ (احتمالاً موجودی کد تمام شده). رسید همچنان در حالت انتظار است.",
                null, self::main_reply_keyboard($chat_id)
            );
        }
    }

    /**
     * رد رسید کارت‌به‌کارت از داخل ربات → اطلاع به کاربر
     */
    private static function admin_manual_reject( string $chat_id, int $payment_id ): void {
        $key  = 'grb_mp_pending_' . $payment_id;
        $data = get_option( $key, null );
        if ( ! is_array($data) ) {
            GRB_API::send_message( $chat_id, "⚠️ رسید #{$payment_id} قبلاً رسیدگی شده یا منقضی شده است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }

        // به‌جای رد فوری، از ادمین دلیل رد را می‌پرسیم.
        // رسید همچنان pending می‌ماند تا دلیل ثبت شود.
        GRB_Database::set_state( $chat_id, 'admin_reject_reason', [ 'reject_payment_id' => $payment_id ] );

        $skip_kb = GRB_API::inline_keypad([
            [ GRB_API::inline_button( "mpnoskip:{$payment_id}", '⏭ رد بدون ذکر دلیل' ) ],
            [ GRB_API::inline_button( "mpnocancel:{$payment_id}", '↩️ انصراف' ) ],
        ]);

        GRB_API::send_message( $chat_id,
            "✍️ *دلیل رد رسید #{$payment_id} را بنویسید*\n\n"
          . "متن دلیل را همین‌جا ارسال کنید تا برای کاربر فرستاده شود.\n"
          . "اگر نمی‌خواهید دلیلی بنویسید، روی دکمهٔ زیر بزنید.",
            $skip_kb, null, true
        );
    }

    /**
     * نهایی‌سازی رد رسید کارت‌به‌کارت + اطلاع به کاربر (با یا بدون دلیل).
     */
    private static function admin_manual_reject_finalize( string $chat_id, int $payment_id, string $reason = '' ): void {
        $key  = 'grb_mp_pending_' . $payment_id;
        $data = get_option( $key, null );

        // state ادمین را در هر صورت پاک کن
        if ( $user = GRB_Database::get_user( $chat_id ) ) {
            if ( ( $user->state ?? '' ) === 'admin_reject_reason' ) {
                GRB_Database::set_state( $chat_id, 'idle' );
            }
        }

        if ( ! is_array($data) ) {
            GRB_API::send_message( $chat_id, "⚠️ رسید #{$payment_id} قبلاً رسیدگی شده یا منقضی شده است.", null, self::main_reply_keyboard($chat_id) );
            return;
        }
        delete_option( $key );

        $reason = trim( $reason );

        // به‌روزرسانیِ best-effort وضعیتِ رسید در افزونه‌ی اصلی
        if ( class_exists('GCS_Manual_Payment') ) {
            foreach ( ['set_status','update_status','mark_status'] as $mth ) {
                if ( method_exists('GCS_Manual_Payment', $mth) ) {
                    try { GCS_Manual_Payment::$mth( $payment_id, 'rejected' ); } catch ( \Throwable $e ) {}
                    break;
                }
            }
        }

        $buyer = (string) ( $data['chat_id'] ?? '' );
        if ( $buyer !== '' ) {
            $reason_block = $reason !== '' ? "\n\n📝 *علت رد:*\n{$reason}" : '';
            GRB_API::send_message( $buyer,
                "❌ متأسفانه رسید پرداخت شما (#{$payment_id}) تأیید نشد."
              . $reason_block
              . "\n\nاگر مبلغ را واریز کرده‌اید و فکر می‌کنید اشتباه شده، لطفاً از طریق پشتیبانی با ما در تماس باشید.",
                null, self::main_reply_keyboard($buyer)
            );
        }

        $admin_reason_line = $reason !== '' ? "\n📝 دلیل ارسال‌شده: {$reason}" : "\n(بدون ذکر دلیل)";
        GRB_API::send_message( $chat_id,
            "❌ رسید #{$payment_id} رد شد و به کاربر اطلاع داده شد." . $admin_reason_line,
            null, self::main_reply_keyboard($chat_id)
        );
    }

    /**
     * تحویل کانفیگ برای یک پرداختِ تأییدشده (مثل مسیر خرید با کیف پول).
     * پیام کانفیگ به‌صورت خودکار توسط هوک gcs_order_delivered به کاربر ارسال می‌شه.
     */
    private static function deliver_manual_config( string $buyer_chat_id, int $product_id, string $buyer_name, int $amount ): bool {
        if ( $buyer_chat_id === '' || ! $product_id ) return false;
        if ( ! class_exists('GCS_Order') || ! class_exists('GCS_Delivery') ) return false;

        $order_id = GCS_Order::create([
            'user_id'     => 0,
            'product_id'  => $product_id,
            'buyer_name'  => $buyer_name ?: 'کاربر روبیکا',
            'buyer_email' => '',
            'buyer_phone' => $buyer_chat_id,
            'amount'      => $amount,
            'source'      => 'rubika',
        ]);
        if ( ! $order_id ) return false;

        if ( class_exists('GRB_Database') && method_exists('GRB_Database', 'link_order') ) {
            GRB_Database::link_order( $order_id, $buyer_chat_id, 'paid' );
        }

        $order = GCS_Order::get( $order_id );
        if ( ! $order ) return false;
        $order->ref_id = 'manual:' . $order_id;
        $result = GCS_Delivery::deliver( $order );

        if ( ! empty($result['success']) ) {
            if ( method_exists('GRB_Database', 'mark_order_delivered') ) {
                GRB_Database::mark_order_delivered( $order_id, 'paid' );
            }
            return true;
        }
        return false;
    }

    public static function handle_receipt_photo_submission_DISABLED( string $chat_id, string $file_id, string $caption, string $first_name, int $product_id ): void {
        if ( ! class_exists('GCS_Manual_Payment') || ! GCS_Manual_Payment::is_enabled() ) {
            GRB_API::send_message( $chat_id, "❌ پرداخت کارت‌به‌کارت غیرفعال است.", null, self::main_reply_keyboard() );
            GRB_Database::set_state( $chat_id, 'idle' );
            return;
        }
        if ( ! $file_id ) {
            GRB_API::send_message( $chat_id, "❌ خطا در دریافت عکس. لطفاً دوباره بفرستید." );
            return;
        }

        $product = GCS_Product::get( $product_id );
        if ( ! $product ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            GRB_API::send_message( $chat_id, "❌ محصول دیگر در دسترس نیست.", null, self::main_reply_keyboard() );
            return;
        }

        // ۱) درخواست URL تازه از API روبیکا
        $fileinfo = GRB_API::get_file( $file_id );
        $file_url = $fileinfo['data']['file_url'] ?? $fileinfo['data']['download_url'] ?? $fileinfo['data']['url'] ?? '';
        if ( empty($fileinfo['ok']) || ! $file_url ) {
            // اگه getFile fail شد، حداقل file_id رو نگه می‌داریم تا بعداً قابل بازیابی باشه
            $image_url = 'rubika-file-id:' . $file_id;
        } else {
            // ۲) دانلود فایل با cURL خام — wp_remote_get گاهی به‌خاطر تنظیمات WP
            // درست header ها رو نمی‌فرسته، پس از cURL مستقیم استفاده می‌کنیم
            $bytes = false;
            $ct    = '';
            if ( function_exists('curl_init') ) {
                $ch = curl_init( $file_url );
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS      => 5,
                    CURLOPT_TIMEOUT        => 30,
                    CURLOPT_CONNECTTIMEOUT => 15,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                    CURLOPT_ENCODING       => '', // gzip/deflate
                    CURLOPT_HTTPHEADER     => [
                        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                        'Accept: image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8',
                        'Accept-Language: fa-IR,fa;q=0.9,en-US;q=0.8,en;q=0.7',
                        'Accept-Encoding: gzip, deflate, br',
                        'Referer: https://web.rubika.ir/',
                        'Origin: https://web.rubika.ir',
                        'Sec-Fetch-Dest: image',
                        'Sec-Fetch-Mode: no-cors',
                        'Sec-Fetch-Site: same-site',
                    ],
                ]);
                $bytes = curl_exec($ch);
                $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $ct = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
                $curl_err = curl_error($ch);
                curl_close($ch);

                if ( $bytes === false || $http_code !== 200 ) {
                    if ( class_exists('GRB_Database') ) {
                        GRB_Database::log( $chat_id, 'in', 'photo_download_fail', [
                            'http_code' => $http_code,
                            'curl_err'  => $curl_err,
                            'url_host'  => parse_url($file_url, PHP_URL_HOST),
                        ]);
                    }
                    $bytes = false;
                }
            }

            if ( $bytes === false ) {
                // fallback به wp_remote_get
                $res = wp_remote_get( $file_url, [
                    'timeout' => 30,
                    'redirection' => 5,
                    'sslverify' => false,
                    'headers' => [
                        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                        'Accept' => 'image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8',
                        'Accept-Language' => 'fa-IR,fa;q=0.9,en;q=0.8',
                        'Referer' => 'https://web.rubika.ir/',
                    ],
                ]);
                if ( ! is_wp_error($res) && wp_remote_retrieve_response_code($res) === 200 ) {
                    $bytes = wp_remote_retrieve_body($res);
                    $ct = wp_remote_retrieve_header($res, 'content-type');
                }
            }

            if ( $bytes === false || $bytes === '' ) {
                // دانلود کامل fail شد — file_id رو نگه می‌داریم
                $image_url = 'rubika-file-id:' . $file_id;
            } else {
                // ۳) ذخیره روی سرور وردپرس
                $ext = 'jpg';
                if ( strpos($ct, 'png') !== false ) $ext = 'png';
                elseif ( strpos($ct, 'webp') !== false ) $ext = 'webp';

                $saved_url = GCS_Manual_Payment::save_receipt_image_bytes( $bytes, $ext );
                $image_url = $saved_url ?: ('rubika-file-id:' . $file_id);
            }
        }

        // ۴) استخراج کد پیگیری از caption
        $tracking = '';
        if ( $caption ) {
            $normalized = self::normalize_digits( $caption );
            if ( preg_match('/\b(\d{6,20})\b/u', $normalized, $m) ) {
                $tracking = $m[1];
            }
        }

        // ۵) ساخت رکورد manual_payment
        $payment_id = GCS_Manual_Payment::create([
            'product_id'        => $product_id,
            'amount'            => (int) $product->price,
            'buyer_name'        => $first_name,
            'buyer_phone'       => $chat_id,
            'source' => 'rubika',
            'receipt_text'      => $caption ?: 'کاربر فقط عکس فرستاد',
            'receipt_image_url' => $image_url,
            'tracking_code'     => $tracking,
        ]);

        GRB_Database::set_state( $chat_id, 'idle' );

        if ( ! $payment_id ) {
            GRB_API::send_message( $chat_id,
                "❌ خطا در ثبت رسید. لطفاً دوباره تلاش کنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        // ۶) اعلان به کاربر
        $price = number_format( (int) $product->price );
        GRB_API::send_message( $chat_id,
            "✅ *رسید عکسی شما با موفقیت ثبت شد*\n\n"
          . "🔖 *شماره رسید:* `#{$payment_id}`\n"
          . "🎁 *محصول:* {$product->title}\n"
          . "💰 *مبلغ:* {$price} تومان\n"
          . "🖼 *عکس رسید:* ذخیره شد\n\n"
          . "━━━━━━━━━━━━━━━━━━━━\n"
          . "⏳ منتظر تأیید ادمین باشید.\n"
          . "به‌محض تأیید، کانفیگ شما از طریق همین ربات ارسال خواهد شد. 🙏\n\n"
          . "_معمولاً تا چند ساعت طول می‌کشد._",
            null, self::main_reply_keyboard()
        );

        // ۷) اعلان به ادمین‌ها
        $admin_ids = (string) get_option('grb_admin_chat_ids', '');
        if ( $admin_ids ) {
            $admin_msg =
                "🖼 *رسید کارت‌به‌کارت جدید (روبیکا - با عکس)*\n\n"
              . "🔖 *شماره:* #{$payment_id}\n"
              . "🎁 *محصول:* {$product->title}\n"
              . "💰 *مبلغ:* {$price} تومان\n"
              . "👤 *کاربر:* {$first_name} (`{$chat_id}`)\n"
              . ( $tracking ? "🔢 *کد پیگیری:* `{$tracking}`\n" : '' )
              . ( $caption ? "\n📝 *کپشن:* {$caption}\n" : '' )
              . "\n🖼 عکس رسید: {$image_url}\n\n"
              . "برای تأیید/رد به پنل ادمین مراجعه کنید.";
            foreach ( array_filter( array_map('trim', explode(',', $admin_ids)) ) as $admin_id ) {
                GRB_API::send_message_no_keypad( $admin_id, $admin_msg );
            }
        }
    }

    public static function handle_receipt_submission( string $chat_id, string $receipt_text, string $first_name, int $product_id ): void {
        if ( ! class_exists('GCS_Manual_Payment') ) return;

        $product = GCS_Product::get( $product_id );
        if ( ! $product ) {
            GRB_Database::set_state( $chat_id, 'idle' );
            GRB_API::send_message( $chat_id, "❌ محصول دیگر در دسترس نیست.", null, self::main_reply_keyboard() );
            return;
        }

        // استخراج کد پیگیری از متن
        $tracking = '';
        $normalized = self::normalize_digits( $receipt_text );
        if ( preg_match('/\b(\d{6,20})\b/u', $normalized, $m) ) {
            $tracking = $m[1];
        }

        $payment_id = GCS_Manual_Payment::create([
            'product_id'    => $product_id,
            'amount'        => (int) $product->price,
            'buyer_name'    => $first_name,
            'buyer_phone'   => $chat_id,
            'source' => 'rubika',
            'receipt_text'  => $receipt_text,
            'tracking_code' => $tracking,
        ]);

        // پاک کردن state
        GRB_Database::set_state( $chat_id, 'idle' );

        if ( ! $payment_id ) {
            GRB_API::send_message( $chat_id,
                "❌ خطا در ثبت رسید. لطفاً دوباره تلاش کنید.",
                null, self::main_reply_keyboard()
            );
            return;
        }

        // پیام موفقیت به کاربر
        $price = number_format( (int) $product->price );
        GRB_API::send_message( $chat_id,
            "✅ *رسید شما با موفقیت ثبت شد*\n\n"
          . "🔖 *شماره رسید:* `#{$payment_id}`\n"
          . "🎁 *محصول:* {$product->title}\n"
          . "💰 *مبلغ:* {$price} تومان\n\n"
          . "━━━━━━━━━━━━━━━━━━━━\n"
          . "⏳ منتظر تأیید ادمین باشید.\n"
          . "به‌محض تأیید، کانفیگ شما از طریق همین ربات ارسال خواهد شد. 🙏\n\n"
          . "_معمولاً تا چند ساعت طول می‌کشد._",
            null, self::main_reply_keyboard()
        );

        // ذخیره‌ی اطلاعات این رسید تا دکمه‌های تأیید/رد خودکفا باشن (مثل مسیر عکس)
        update_option( 'grb_mp_pending_' . $payment_id, [
            'product_id' => $product_id,
            'chat_id'    => $chat_id,
            'name'       => $first_name,
            'amount'     => (int) $product->price,
            'title'      => $product->title,
            'ts'         => time(),
        ], false );

        // یوزرنیم از دیتابیس (اگه ثبت شده)
        $u          = GRB_Database::get_user( $chat_id );
        $uname_line = ( $u && ! empty($u->username) ) ? '@' . $u->username : 'بدون آیدی';

        // دکمه‌های شیشه‌ای تأیید/رد — همان دکمه‌های مسیر عکس
        $action_kb = GRB_API::inline_keypad([
            [
                GRB_API::inline_button( "mpok:{$payment_id}", '✅ تأیید رسید' ),
                GRB_API::inline_button( "mpno:{$payment_id}", '❌ رد رسید' ),
            ],
        ]);

        // اعلان به ادمین‌ها همراه دکمه‌های اقدام
        $admin_ids = (string) get_option('grb_admin_chat_ids', '');
        if ( $admin_ids ) {
            $admin_msg =
                "💵 رسید کارت‌به‌کارت جدید (متنی)\n"
              . "🔖 شماره: #{$payment_id}\n"
              . "🎁 محصول: {$product->title}\n"
              . "💰 مبلغ: {$price} تومان\n"
              . "👤 کاربر: {$first_name}\n"
              . "🆔 آیدی: {$uname_line}\n"
              . ( $tracking ? "🔢 کد پیگیری: {$tracking}\n" : '' )
              . "\n📝 متن رسید:\n{$receipt_text}\n\n"
              . "برای تأیید یا رد، یکی از دکمه‌های زیر را بزنید 👇";
            foreach ( array_filter( array_map('trim', explode(',', $admin_ids)) ) as $admin_id ) {
                GRB_API::send_message( $admin_id, $admin_msg, $action_kb, null, true );
            }
        }
    }

    // ─── ادمین رسید را تأیید کرد (از hook اجرا می‌شود) ──────────────────
    public static function on_manual_payment_approved( $payment, $order_id, $gift_code ): void {
        if ( ! $payment || empty($payment->buyer_phone) ) return;
        if ( ($payment->source ?? '') !== 'rubika' ) return;

        $chat_id = (string) $payment->buyer_phone;
        $price   = number_format( (int) $payment->amount );

        GRB_API::send_message( $chat_id,
            "🎉 *پرداخت شما تأیید شد!*\n\n"
          . "🔖 شماره رسید: `#{$payment->id}`\n"
          . "💰 مبلغ: {$price} تومان\n\n"
          . "━━━━━━━━━━━━━━━━━━━━\n"
          . "🔑 *کد کانفیگ شما:*\n\n"
          . "`{$gift_code}`\n"
          . "━━━━━━━━━━━━━━━━━━━━\n\n"
          . "ممنون از خریدتان 🙏",
            null, self::main_reply_keyboard()
        );
    }

    // ─── ادمین رسید را رد کرد ──────────────────────────────────────────
    public static function on_manual_payment_rejected( $payment, $reason ): void {
        if ( ! $payment || empty($payment->buyer_phone) ) return;
        if ( ($payment->source ?? '') !== 'rubika' ) return;

        $chat_id = (string) $payment->buyer_phone;
        $reason_text = $reason ? "\n\n📝 *علت:* {$reason}" : '';

        GRB_API::send_message( $chat_id,
            "❌ *رسید شما رد شد*\n\n"
          . "🔖 شماره رسید: `#{$payment->id}`"
          . $reason_text
          . "\n\nاگر فکر می‌کنید اشتباه شده، با پشتیبانی تماس بگیرید.",
            null, self::main_reply_keyboard()
        );
    }

    /**
     * نمایش پرامپت برای دریافت کد تخفیف
     * $product_id اختیاری — اگه از صفحه محصول اومده، بعد از اعمال کد، به همون محصول برمی‌گرده
     */
    public static function show_coupon_prompt( string $chat_id, int $product_id = 0 ): void {
        $current = self::get_user_coupon_code( $chat_id );

        $text = "🎟 *کد تخفیف*\n\n";
        if ( $current !== '' ) {
            $text .= "✅ کد فعال شما: `{$current}`\n\n";
            $text .= "این کد در خرید بعدی شما خودکار اعمال می‌شه.\n\n";
            $text .= "برای جایگزینی، کد جدید رو در پیام بعدی بفرست.\n";
            $text .= "برای حذف، روی «❌ حذف کد» بزن.";
        } else {
            $text .= "کد تخفیف خود را در پیام بعدی برای ربات ارسال کنید.\n\n";
            $text .= "مثال: `BLUE20`\n\n";
            $text .= "_کد فقط با حروف انگلیسی بزرگ، عدد و خط تیره._";
        }

        // ذخیره state با product_id (تا بعد از کد به محصول برگرده)
        GRB_Database::set_state( $chat_id, 'awaiting_coupon_code', ['product_id' => $product_id] );

        $rows = [];
        if ( $current !== '' ) {
            $rows[] = [ GRB_API::inline_button('m:coupon_clear', '❌ حذف کد فعلی') ];
        }
        if ( $product_id > 0 ) {
            $rows[] = [ GRB_API::inline_button('p:'.$product_id, '↩️ بازگشت به محصول') ];
        } else {
            $rows[] = [ GRB_API::inline_button('back:menu', '↩️ بازگشت به منو') ];
        }

        GRB_API::send_message( $chat_id, $text, GRB_API::inline_keypad($rows), null );
    }

    // ═══════════════════════════════════════════════════════════════════════
    //                          کد تخفیف (Coupon) — v5
    // ═══════════════════════════════════════════════════════════════════════
    //
    // طراحی ساده:
    //   - کاربر دستور /coupon CODE رو می‌فرسته
    //   - ربات اعتبارسنجی می‌کنه
    //   - اگه ok، کد در grb_user_meta ذخیره می‌شه (به همه محصولات اعمال می‌شه)
    //   - در show_product_detail و initiate_purchase و wallet_purchase خودکار اعمال می‌شه
    //   - بعد از پرداخت موفق، کد پاک می‌شه و record_use ست می‌شه

    /**
     * دریافت کد تخفیف ذخیره‌شده برای این chat_id (بدون اعتبارسنجی)
     */
    public static function get_user_coupon_code( string $chat_id ): string {
        global $wpdb;
        $val = $wpdb->get_var( $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->prefix}grb_user_meta
             WHERE chat_id=%s AND meta_key='active_coupon' LIMIT 1",
            $chat_id
        ));
        return (string) ($val ?: '');
    }

    /**
     * ذخیره کد تخفیف برای کاربر
     */
    public static function save_user_coupon( string $chat_id, string $code ): void {
        global $wpdb;
        $code = strtoupper( trim($code) );
        $table = $wpdb->prefix . 'grb_user_meta';
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE chat_id=%s AND meta_key='active_coupon' LIMIT 1",
            $chat_id
        ));
        if ( $exists ) {
            $wpdb->update( $table,
                ['meta_value' => $code, 'updated_at' => current_time('mysql')],
                ['id' => (int)$exists]
            );
        } else {
            $wpdb->insert( $table, [
                'chat_id'    => $chat_id,
                'meta_key'   => 'active_coupon',
                'meta_value' => $code,
            ]);
        }
    }

    /**
     * پاک کردن کد تخفیف کاربر
     */
    public static function clear_user_coupon( string $chat_id ): void {
        global $wpdb;
        $wpdb->delete( $wpdb->prefix . 'grb_user_meta',
            ['chat_id' => $chat_id, 'meta_key' => 'active_coupon']
        );
    }

    /**
     * اعتبارسنجی کد برای یه محصول مشخص و برگشت اطلاعات تخفیف
     * @return array {'valid':bool, 'error':string, 'discount_amount':int, 'final_price':int, 'discount_text':string}
     */
    public static function check_coupon_for_product( string $code, int $product_id, int $base_price, string $chat_id ): array {
        if ( ! class_exists('GCS_Coupon') ) {
            return ['valid' => false, 'error' => 'سیستم کد تخفیف فعال نیست'];
        }
        $check = GCS_Coupon::validate( $code, $product_id, $base_price, $chat_id, '' );
        if ( ! $check['valid'] ) {
            return ['valid' => false, 'error' => $check['error']];
        }
        $disc_text = $check['coupon']->discount_type === 'percent'
            ? "{$check['coupon']->discount_value}٪ تخفیف"
            : number_format( $check['coupon']->discount_value ) . ' تومان تخفیف';
        return [
            'valid'           => true,
            'error'           => '',
            'discount_amount' => (int) $check['discount_amount'],
            'final_price'     => (int) $check['final_price'],
            'discount_text'   => $disc_text,
        ];
    }

    /**
     * پردازش دستور /coupon یا "کد تخفیف CODE"
     * اگه product_id ست شده، بعد از اعمال، مستقیم به صفحه محصول می‌ره
     */
    public static function handle_coupon_command( string $chat_id, string $code, string $first_name, int $product_id = 0 ): void {
        $code = preg_replace('/[^A-Za-z0-9_\-]/', '', $code);
        $code = strtoupper( trim($code) );

        if ( $code === '' ) {
            GRB_API::send_message( $chat_id,
                "🎟 *کد تخفیف*\n\n"
              . "برای استفاده از کد تخفیف، این دستور رو بفرست:\n"
              . "`/coupon CODE`\n\n"
              . "مثال: `/coupon BLUE20`\n\n"
              . "بعد از اعمال، در همه خرید‌هات تا زمان استفاده اعمال می‌شه."
            );
            return;
        }

        if ( ! class_exists('GCS_Coupon') ) {
            GRB_API::send_message( $chat_id, "❌ سیستم کد تخفیف در دسترس نیست." );
            return;
        }

        // اعتبارسنجی کد بدون product_id خاص (با ۰)
        $coupon = GCS_Coupon::get_by_code( $code );
        if ( ! $coupon ) {
            GRB_API::send_message( $chat_id, "❌ کد «{$code}» نامعتبر است." );
            if ( $product_id > 0 ) self::show_product_detail( $chat_id, $product_id, $first_name );
            return;
        }
        if ( (int)$coupon->is_active !== 1 ) {
            GRB_API::send_message( $chat_id, "❌ این کد غیرفعال است." );
            if ( $product_id > 0 ) self::show_product_detail( $chat_id, $product_id, $first_name );
            return;
        }
        if ( $coupon->expires_at && strtotime($coupon->expires_at) < time() ) {
            GRB_API::send_message( $chat_id, "❌ تاریخ انقضای این کد گذشته است." );
            if ( $product_id > 0 ) self::show_product_detail( $chat_id, $product_id, $first_name );
            return;
        }
        if ( (int)$coupon->max_uses > 0 && (int)$coupon->used_count >= (int)$coupon->max_uses ) {
            GRB_API::send_message( $chat_id, "❌ سقف استفاده از این کد پر شده است." );
            if ( $product_id > 0 ) self::show_product_detail( $chat_id, $product_id, $first_name );
            return;
        }
        if ( (int)$coupon->one_per_user === 1 && GCS_Coupon::has_user_used( (int)$coupon->id, $chat_id, '' ) ) {
            GRB_API::send_message( $chat_id, "❌ شما قبلاً از این کد استفاده کرده‌اید." );
            if ( $product_id > 0 ) self::show_product_detail( $chat_id, $product_id, $first_name );
            return;
        }

        // اگه product_id ست شده، چک کن کد برای این محصول کار می‌کنه
        if ( $product_id > 0 && (int)$coupon->product_id > 0 && (int)$coupon->product_id !== $product_id ) {
            $other_p = GCS_Product::get( (int)$coupon->product_id );
            $other_name = $other_p ? $other_p->title : "محصول #{$coupon->product_id}";
            GRB_API::send_message( $chat_id,
                "❌ این کد فقط برای محصول «{$other_name}» قابل استفاده است، نه این محصول."
            );
            self::show_product_detail( $chat_id, $product_id, $first_name );
            return;
        }

        // ذخیره کد برای کاربر
        self::save_user_coupon( $chat_id, $code );

        // اگه از صفحه محصول اومده، مستقیم به همون صفحه برگرد
        if ( $product_id > 0 ) {
            // یه پیام کوتاه تأیید
            $disc_text = $coupon->discount_type === 'percent'
                ? "{$coupon->discount_value}٪"
                : number_format( $coupon->discount_value ) . " تومان";
            GRB_API::send_message( $chat_id, "✅ کد «{$code}» اعمال شد ({$disc_text} تخفیف)" );
            // نمایش صفحه محصول با قیمت جدید
            self::show_product_detail( $chat_id, $product_id, $first_name );
            return;
        }

        // پیام کامل (وقتی از منو یا /coupon اومده)
        $disc_text = $coupon->discount_type === 'percent'
            ? "{$coupon->discount_value}٪"
            : number_format( $coupon->discount_value ) . " تومان";

        $product_note = '';
        if ( (int)$coupon->product_id > 0 ) {
            $p = GCS_Product::get( (int)$coupon->product_id );
            $name = $p ? $p->title : "محصول #{$coupon->product_id}";
            $product_note = "\n⚠️ این کد فقط برای محصول «{$name}» قابل استفاده است.";
        }

        GRB_API::send_message( $chat_id,
            "✅ *کد تخفیف ذخیره شد*\n\n"
          . "🎟 کد: `{$code}`\n"
          . "💸 تخفیف: *{$disc_text}*"
          . $product_note
          . "\n\nحالا یه محصول از /start انتخاب کن. هنگام خرید، تخفیف خودکار اعمال می‌شه.\n\n"
          . "برای حذف کد: /uncoupon"
        );
    }

    /**
     * حذف کد تخفیف فعال
     */
    public static function handle_uncoupon_command( string $chat_id ): void {
        $current = self::get_user_coupon_code( $chat_id );
        if ( $current === '' ) {
            GRB_API::send_message( $chat_id, "📭 شما کد تخفیف فعالی ندارید." );
            return;
        }
        self::clear_user_coupon( $chat_id );
        GRB_API::send_message( $chat_id, "✓ کد «{$current}» حذف شد." );
    }
}
