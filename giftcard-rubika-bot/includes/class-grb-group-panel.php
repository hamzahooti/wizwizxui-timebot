<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupPanel — پنلِ کاملِ مدیریت گروه در «چت خصوصی» با ربات (v2.82.0)
 *
 * بخش‌ها:
 *   • قابلیت‌های روشن/خاموش (ضداسپم/قفل‌ها، اعضا، ابزار، امتیاز، AI، روبینو، لاگ، بازی‌ها)
 *   • نظارت و اخطار (لیست بن/سکوت، رفع، لغو آخرین اقدام)
 *   • پاسخ خودکار، پایگاه دانش، فیلتر کلمات
 *   • متن‌ها و قوانین، مقادیر عددی (سقف اخطار/فلود/ساعت سکوت)
 *   • تعاملی (نظرسنجی/قرعه‌کشی/پیشنهادها)، دسترسی‌ها (مالک/ادمین)
 *   • آمار، لاگ، پشتیبان/بازیابی/کپی، پیام به گروه، پریست‌ها
 *
 * ورودی‌های متنی از طریق state «gpin:<field>» گرفته می‌شوند (گروه در state_data).
 */
class GRB_GroupPanel {

    const SEL_TTL  = 3600;
    const PER_PAGE = 8;

    /* ───────────────────────── دسته‌های toggle ───────────────────────── */

    private static function categories(): array {
        return [
            'as' => [ '🛡 ضد اسپم و قفل‌ها', [
                'anti_link','anti_username','anti_forward','anti_flood','anti_duplicate',
                'anti_words','anti_phone','anti_ad','suspicious_guard',
                'lock_photo','lock_video','lock_file','lock_sticker','lock_gif','lock_voice',
            ] ],
            'mb' => [ '👥 مدیریت اعضا', [ 'welcome_enabled','leave_enabled','rules_on_join','captcha_enabled' ] ],
            'tl' => [ '🔧 ابزار گروه', [ 'admins_only','quiet_enabled','autoreply_enabled' ] ],
            'xp' => [ '🏆 امتیاز و فعالیت', [ 'xp_enabled','stats_enabled' ] ],
            'ai' => [ '🤖 هوش مصنوعی و دستیار', [
                'ai_enabled','ai_moderator','ai_faq','nl_settings',
                'brain_enabled','brain_web','brain_learn','smartchat_enabled','smartchat_sass',
            ] ],
            'rb' => [ '📥 روبینو دانلودر', [ 'rubino_dl' ] ],
            'gm' => [ '🎮 بازی‌های گروهی', [ 'games_enabled' ] ],
            'lg' => [ '📊 لاگ و گزارش', [ 'log_enabled' ] ],
            'nf' => [ '🆕 قابلیت‌های جدید', [
                'mood_track','tension_alert',
                'weekly_league','top_daily','top_weekly','missions_enabled','contests_enabled',
                'weekly_report','slow_mode','smart_silence','guest_mode','invite_gate','force_join',
            ] ],
        ];
    }

    private static function labels(): array {
        return [
            'anti_link'=>'ضد لینک','anti_username'=>'ضد یوزرنیم','anti_forward'=>'ضد فوروارد',
            'anti_flood'=>'ضد فلود','anti_duplicate'=>'ضد تکراری','anti_words'=>'فیلتر کلمات',
            'anti_phone'=>'ضد شماره','anti_ad'=>'ضد تبلیغ','suspicious_guard'=>'نگهبان مشکوک',
            'lock_photo'=>'قفل عکس','lock_video'=>'قفل ویدیو','lock_file'=>'قفل فایل',
            'lock_sticker'=>'قفل استیکر','lock_gif'=>'قفل گیف','lock_voice'=>'قفل ویس',
            'welcome_enabled'=>'پیام خوش‌آمد','leave_enabled'=>'پیام خروج','rules_on_join'=>'قوانین موقع ورود',
            'captcha_enabled'=>'کپچای عضو جدید','admins_only'=>'حالت فقط مدیران','quiet_enabled'=>'ساعت سکوت',
            'autoreply_enabled'=>'پاسخ خودکار','xp_enabled'=>'امتیاز (XP)','stats_enabled'=>'آمار گروه',
            'ai_enabled'=>'پاسخ هوش مصنوعی (با *)','ai_moderator'=>'ناظر هوشمند','ai_faq'=>'سؤالات متداول',
            'nl_settings'=>'تنظیم با زبان طبیعی','brain_enabled'=>'دستیار ریپلای/منشن','brain_web'=>'جستجوی وب',
            'brain_learn'=>'یادگیری از گروه','smartchat_enabled'=>'پاسخ‌گوی سرگرمی','smartchat_sass'=>'لحن طنز',
            'rubino_dl'=>'دانلودر روبینو','games_enabled'=>'بازی‌های گروهی','log_enabled'=>'ثبت لاگ',
            'mood_track'=>'تحلیل جو گروه','tension_alert'=>'هشدار تنش/دعوا',
            'weekly_league'=>'لیگ هفتگی','top_daily'=>'برترین روز','top_weekly'=>'برترین هفته',
            'missions_enabled'=>'مأموریت روزانه','contests_enabled'=>'مسابقه‌ی زمان‌بندی‌شده',
            'weekly_report'=>'گزارش هفتگی مدیران','slow_mode'=>'حالت بحث (آرام)',
            'smart_silence'=>'سکوت هوشمند','guest_mode'=>'حالت مهمان',
            'invite_gate'=>'دعوت اجباری (نمایشی)',
            'force_join'=>'عضویت اجباری (نمایشی)',
        ];
    }

    /** توضیحِ کوتاهِ کاربردِ هر قابلیت (برای نمایش در زیرپنل) */
    private static function descriptions(): array {
        return [
            'anti_link'         => 'حذفِ پیام‌هایی که شاملِ لینک هستند.',
            'anti_username'     => 'حذفِ پیام‌هایی که یوزرنیم (@…) دارند.',
            'anti_forward'      => 'حذفِ پیام‌های فوروارد‌شده.',
            'anti_flood'        => 'سکوتِ کاربری که پشتِ‌سرهم پیامِ زیاد می‌فرستد.',
            'anti_duplicate'    => 'حذفِ پیامِ تکراریِ یک کاربر در بازه‌ی کوتاه.',
            'anti_words'        => 'حذفِ پیامِ شاملِ «کلماتِ ممنوعه» (از بخشِ فیلتر کلمات).',
            'anti_phone'        => 'حذفِ پیام‌هایی که شماره‌ی تماس دارند.',
            'anti_ad'           => 'حذفِ پیام‌هایی که الگوی تبلیغاتی دارند.',
            'suspicious_guard'  => 'فقط نشانه‌گذاری (نه حذف) عضوِ مشکوک/تازه‌وارد با لینک.',
            'lock_photo'        => 'جلوگیری از ارسالِ عکس.',
            'lock_video'        => 'جلوگیری از ارسالِ ویدیو.',
            'lock_file'         => 'جلوگیری از ارسالِ فایل.',
            'lock_sticker'      => 'جلوگیری از ارسالِ استیکر.',
            'lock_gif'          => 'جلوگیری از ارسالِ گیف.',
            'lock_voice'        => 'جلوگیری از ارسالِ ویس.',
            'welcome_enabled'   => 'ارسالِ پیامِ خوش‌آمد به عضوِ جدید.',
            'leave_enabled'     => 'ارسالِ پیام هنگامِ خروجِ عضو.',
            'rules_on_join'     => 'ارسالِ قوانینِ گروه به عضوِ تازه‌وارد.',
            'captcha_enabled'   => 'تأییدِ انسان‌بودنِ عضوِ جدید پیش از پیام‌دادن.',
            'admins_only'       => 'فقط مدیران اجازه‌ی پیام دارند؛ بقیه حذف می‌شوند.',
            'quiet_enabled'     => 'در «ساعتِ سکوت» پیامِ کاربرانِ عادی حذف می‌شود.',
            'autoreply_enabled' => 'پاسخِ خودکار به کلیدواژه‌های تعریف‌شده.',
            'xp_enabled'        => 'امتیازدهی به فعالیتِ اعضا و رتبه‌بندی.',
            'stats_enabled'     => 'جمع‌آوریِ آمارِ گروه.',
            'ai_enabled'        => 'پاسخِ هوش مصنوعی به پیامِ منتهی به «*».',
            'ai_moderator'      => 'بررسیِ هوشمندِ پیام‌ها و حذفِ مواردِ نامناسب.',
            'ai_faq'            => 'پاسخِ خودکار به سؤالاتِ پرتکرار.',
            'nl_settings'       => 'تغییرِ تنظیمات با جمله‌ی فارسی داخلِ گروه.',
            'brain_enabled'     => 'پاسخِ دستیار هنگامِ ریپلای روی ربات یا منشنِ آن.',
            'brain_web'         => 'اجازه‌ی جستجوی وب برای پاسخ‌های دستیار.',
            'brain_learn'       => 'یادگیریِ پرسش/پاسخ از گفتگوهای گروه.',
            'smartchat_enabled' => 'پاسخ‌گویِ سرگرمی (جوک/فال/بازی‌های حرفی).',
            'smartchat_sass'    => 'افزودنِ لحنِ طنز به پاسخ‌های سرگرمی.',
            'rubino_dl'         => 'دانلودِ خودکارِ پست/استوریِ روبینو از روی لینک.',
            'games_enabled'     => 'فعال‌بودنِ بازی‌های گروهی در این گروه.',
            'log_enabled'       => 'ثبتِ رویدادها (اسپم/اخطار/مدیریت) برای گزارش.',
            'mood_track'        => 'تحلیلِ جوِ گروه از روی کلماتِ پیام‌ها (مثبت/منفی/پرتنش) و نمودارِ ۷ روزه.',
            'tension_alert'     => 'تشخیصِ شروعِ دعوا/تنش و هشدار به مالکِ گروه.',
            'weekly_league'     => 'لیگِ هفتگی؛ جمعه‌ها برترین‌های هفته اعلام می‌شوند.',
            'top_daily'         => 'اعلامِ خودکارِ فعال‌ترین عضوِ روز (شبانه).',
            'top_weekly'        => 'اعلامِ خودکارِ فعال‌ترین‌های هفته (جمعه).',
            'missions_enabled'  => 'مأموریتِ روزانه (مثلاً ارسالِ N پیام) با پاداشِ XP.',
            'contests_enabled'  => 'برگزاریِ خودکارِ نظرسنجی/کوییز در ساعتِ مشخص.',
            'weekly_report'     => 'ارسالِ گزارشِ کاملِ هفتگیِ گروه به مالک (جمعه).',
            'slow_mode'         => 'حالتِ بحث: هر کاربر فقط هر چند ثانیه یک پیام بفرستد.',
            'smart_silence'     => 'هنگامِ اسپمِ شدیدِ گروهی، به‌طور موقت پیام‌ها محدود می‌شود.',
            'guest_mode'        => 'محدودیتِ موقت برای اعضای تازه‌وارد (لینک/رسانه/تعدادِ پیام).',
            'invite_gate'       => 'پیامِ «دعوت از دوستان» را تا چند بار برای هر کاربر نمایش می‌دهد (نمایشی؛ پیام را حذف نمی‌کند) و سپس برداشته می‌شود.',
            'force_join'        => 'پیامِ «عضویت در کانال» را تا چند بار برای هر کاربر نمایش می‌دهد (نمایشی؛ پیام را حذف نمی‌کند) و سپس برداشته می‌شود.',
        ];
    }

    /* ───────────────────────── انتخابِ گروه ───────────────────────── */

    private static function sel_key( string $chat_id ): string { return 'grb_gp_sel_' . md5( $chat_id ); }
    private static function set_selected( string $chat_id, string $g ): void { set_transient( self::sel_key($chat_id), $g, self::SEL_TTL ); }
    private static function get_selected( string $chat_id ): string { return (string) get_transient( self::sel_key($chat_id) ); }

    private static function user_groups( string $guid ): array {
        if ( $guid === '' || ! class_exists('GRB_GroupManage') ) return [];
        $out = [];
        foreach ( GRB_GroupManage::all_groups() as $g ) {
            if ( GRB_GroupManage::is_admin_or_owner( $g, $guid ) ) $out[] = $g;
        }
        return $out;
    }

    private static function group_title( object $g ): string {
        $t = trim( (string) ( $g->title ?? '' ) );
        return $t !== '' ? $t : ( 'گروه ' . substr( (string) $g->chat_id, 0, 8 ) );
    }

    private static function require_selected( string $chat_id, string $guid ): ?object {
        $gchat = self::get_selected( $chat_id );
        if ( $gchat === '' ) { self::show_groups( $chat_id, $guid ); return null; }
        $g = GRB_GroupManage::get_group( $gchat );
        if ( ! $g || ! GRB_GroupManage::is_admin_or_owner( $g, $guid ) ) { self::show_groups( $chat_id, $guid ); return null; }
        return $g;
    }

    private static function send( string $chat_id, string $text, array $rows ): void {
        GRB_API::send_message( $chat_id, $text, GRB_API::inline_keypad( $rows ), null );
    }

    private static function btn( string $id, string $label ): array { return GRB_API::inline_button( $id, $label ); }
    private static function nav_row(): array { return [ self::btn('gp:home','⬅️ پنل'), self::btn('gp:exit','↩️ منوی اصلی') ]; }
    private static function cancel_rows(): array { return [ [ self::btn('gp:cancel','❌ انصراف') ] ]; }

    /* ───────────────────────── روتر ───────────────────────── */

    public static function handle( string $chat_id, string $guid, string $button_id ): void {
        if ( ! class_exists('GRB_GroupManage') || ! GRB_GroupManage::is_enabled() ) {
            GRB_API::send_message( $chat_id, "⏳ بخشِ مدیریت گروه در دسترس نیست." );
            return;
        }

        // هر ضربه روی دکمه‌ی شیشه‌ای، حالتِ ورودیِ معلق را پاک می‌کند (پنل بی‌حالت است)
        $u = GRB_Database::get_user( $chat_id );
        if ( $u && strpos( (string) ( $u->state ?? '' ), 'gpin:' ) === 0 ) {
            GRB_Database::set_state( $chat_id, 'idle' );
        }

        if ( $button_id === 'm:group' ) { self::show_groups( $chat_id, $guid ); return; }
        if ( strpos( $button_id, 'gp:' ) !== 0 ) return;
        $r = substr( $button_id, 3 );

        // ناوبریِ پایه
        if ( $r === 'back' )   { self::show_groups( $chat_id, $guid ); return; }
        if ( $r === 'home' || $r === 'cancel' ) { self::show_panel( $chat_id, $guid ); return; }
        if ( $r === 'exit' )   {
            $kb = class_exists('GRB_Bot') ? GRB_Bot::main_reply_keyboard_public( $chat_id ) : null;
            GRB_API::send_message( $chat_id, "✅ از پنلِ مدیریت گروه خارج شدی.", null, $kb );
            return;
        }
        if ( strpos( $r, 'pg:' ) === 0 ) { self::show_groups( $chat_id, $guid, (int) substr($r,3) ); return; }
        if ( strpos( $r, 'o:'  ) === 0 ) { self::open_group( $chat_id, $guid, substr($r,2) ); return; }
        if ( $r === 'status' ) { self::show_status( $chat_id, $guid ); return; }

        // toggleها
        if ( strpos( $r, 'c:' ) === 0 ) { self::show_category( $chat_id, $guid, substr($r,2) ); return; }
        if ( strpos( $r, 't:' ) === 0 ) {
            $p = explode( ':', substr($r,2), 2 );
            if ( count($p) === 2 ) self::do_toggle( $chat_id, $guid, $p[0], $p[1] );
            return;
        }

        // بخش‌های پیشرفته
        if ( $r === 'mod'    || strpos($r,'mod:')    === 0 ) { self::route_mod( $chat_id, $guid, $r ); return; }
        if ( $r === 'ar'     || strpos($r,'ar:')     === 0 ) { self::route_ar( $chat_id, $guid, $r ); return; }
        if ( $r === 'kb'     || strpos($r,'kb:')     === 0 ) { self::route_kb( $chat_id, $guid, $r ); return; }
        if ( $r === 'texts'  || strpos($r,'texts:')  === 0 ) { self::route_texts( $chat_id, $guid, $r ); return; }
        if ( $r === 'words'  || strpos($r,'words:')  === 0 ) { self::route_words( $chat_id, $guid, $r ); return; }
        if ( $r === 'nums'   || strpos($r,'nums:')   === 0 ) { self::route_nums( $chat_id, $guid, $r ); return; }
        if ( $r === 'engage' || strpos($r,'engage:') === 0 ) { self::route_engage( $chat_id, $guid, $r ); return; }
        if ( $r === 'roles'  || strpos($r,'roles:')  === 0 ) { self::route_roles( $chat_id, $guid, $r ); return; }
        if ( $r === 'stats'  || strpos($r,'stats:')  === 0 ) { self::route_stats( $chat_id, $guid, $r ); return; }
        if ( $r === 'ins'    || strpos($r,'ins:')    === 0 ) { self::route_ins( $chat_id, $guid, $r ); return; }
        if ( $r === 'events' || strpos($r,'events:') === 0 ) { self::route_events( $chat_id, $guid, $r ); return; }
        if ( $r === 'invg'   || strpos($r,'invg:')   === 0 ) { self::route_invg( $chat_id, $guid, $r ); return; }
        if ( $r === 'fjoin'  || strpos($r,'fjoin:')  === 0 ) { self::route_fjoin( $chat_id, $guid, $r ); return; }
        if ( $r === 'logs' )   { self::show_logs( $chat_id, $guid ); return; }
        if ( $r === 'backup' || strpos($r,'backup:') === 0 ) { self::route_backup( $chat_id, $guid, $r ); return; }
        if ( $r === 'cast' )   { self::prompt( $chat_id, $guid, 'cast', '📣 پیام به گروه', 'متنی که می‌خوای در گروه ارسال بشه رو بفرست:' ); return; }
        if ( $r === 'preset' || strpos($r,'preset:') === 0 ) { self::route_preset( $chat_id, $guid, $r ); return; }
    }

    /* ───────────────────────── لیست/پنل اصلی ───────────────────────── */

    public static function show_groups( string $chat_id, string $guid, int $page = 0 ): void {
        $groups = self::user_groups( $guid );
        if ( empty( $groups ) ) { self::show_onboarding( $chat_id ); return; }

        $pages = (int) ceil( count($groups) / self::PER_PAGE );
        $page  = max( 0, min( $page, $pages - 1 ) );
        $slice = array_slice( $groups, $page * self::PER_PAGE, self::PER_PAGE );

        $rows = [];
        foreach ( $slice as $g ) $rows[] = [ self::btn( 'gp:o:'.$g->chat_id, '👮 '.self::group_title($g) ) ];
        if ( $pages > 1 ) {
            $nav = [];
            if ( $page > 0 )          $nav[] = self::btn( 'gp:pg:'.($page-1), '◀️ قبلی' );
            if ( $page < $pages - 1 ) $nav[] = self::btn( 'gp:pg:'.($page+1), 'بعدی ▶️' );
            if ( $nav ) $rows[] = $nav;
        }
        $rows[] = [ self::btn('gp:exit','↩️ بازگشت به منوی اصلی') ];

        $head = "👮 مدیریت گروه‌ها\n\nگروهی که می‌خوای مدیریت کنی رو انتخاب کن:";
        if ( $pages > 1 ) $head .= "\n\n📄 صفحه ".($page+1)." از {$pages}";
        self::send( $chat_id, $head, $rows );
    }

    private static function show_onboarding( string $chat_id ): void {
        $text = "👮 مدیریت گروه\n━━━━━━━━━━━━━━━\n"
              . "هنوز گروهی به نامِ تو ثبت نشده. برای فعال‌سازی:\n\n"
              . "۱) ربات رو به گروهت اضافه کن.\n"
              . "۲) ربات رو ادمینِ گروه کن (با دسترسیِ حذف پیام).\n"
              . "۳) داخل گروه کلمه‌ی «نصب» رو بفرست.\n\n"
              . "بعدش گروهت اینجا نمایش داده می‌شه. ✅";
        self::send( $chat_id, $text, [
            [ self::btn('gp:back','🔄 بررسی دوباره') ],
            [ self::btn('gp:exit','↩️ بازگشت به منوی اصلی') ],
        ] );
    }

    private static function open_group( string $chat_id, string $guid, string $gchat ): void {
        $g = GRB_GroupManage::get_group( $gchat );
        if ( ! $g || ! GRB_GroupManage::is_admin_or_owner( $g, $guid ) ) {
            GRB_API::send_message( $chat_id, "⛔️ به این گروه دسترسی نداری." );
            self::show_groups( $chat_id, $guid );
            return;
        }
        self::set_selected( $chat_id, $gchat );
        self::show_panel( $chat_id, $guid );
    }

    public static function show_panel( string $chat_id, string $guid ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $title = self::group_title( $g );
        $owner = GRB_GroupManage::is_owner( $g, $guid );

        $rows = [
            [ self::btn('gp:c:as','🛡 ضد اسپم/قفل'), self::btn('gp:c:mb','👥 اعضا') ],
            [ self::btn('gp:mod','👮 نظارت و اخطار'), self::btn('gp:c:tl','🔧 ابزار') ],
            [ self::btn('gp:c:xp','🏆 امتیاز'), self::btn('gp:c:ai','🤖 هوش مصنوعی') ],
            [ self::btn('gp:c:rb','📥 روبینو'), self::btn('gp:c:gm','🎮 بازی‌ها') ],
            [ self::btn('gp:ar','💬 پاسخ خودکار'), self::btn('gp:kb','🧠 پایگاه دانش') ],
            [ self::btn('gp:texts','📝 متن‌ها/قوانین'), self::btn('gp:words','🚫 فیلتر کلمات') ],
            [ self::btn('gp:nums','🔢 مقادیر عددی'), self::btn('gp:engage','🎯 تعاملی') ],
            [ self::btn('gp:stats','📊 آمار'), self::btn('gp:logs','🧾 لاگ') ],
            [ self::btn('gp:ins','📈 تحلیل پیشرفته'), self::btn('gp:events','🎯 رویداد/مأموریت') ],
            [ self::btn('gp:c:nf','🆕 قابلیت‌های جدید'), self::btn('gp:invg','👥 دعوت اجباری (نمایشی)') ],
            [ self::btn('gp:fjoin','📢 عضویت اجباری (نمایشی)') ],
            [ self::btn('gp:backup','💾 پشتیبان/کپی'), self::btn('gp:cast','📣 پیام به گروه') ],
            [ self::btn('gp:preset','⚙️ پریست‌ها'), self::btn('gp:c:lg','📋 لاگ روشن/خاموش') ],
        ];
        if ( $owner ) $rows[] = [ self::btn('gp:roles','👑 دسترسی‌ها (مالک‌ها/ادمین‌ها)') ];
        $rows[] = [ self::btn('gp:status','📋 وضعیت کامل') ];
        $rows[] = [ self::btn('gp:back','🔁 گروه دیگر'), self::btn('gp:exit','↩️ منوی اصلی') ];

        $text = "👮 مدیریت گروه: «{$title}»\n━━━━━━━━━━━━━━━\nیک بخش رو انتخاب کن.";
        self::send( $chat_id, $text, $rows );
    }

    /* ───────────────────────── toggleها ───────────────────────── */

    private static function show_category( string $chat_id, string $guid, string $cat ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $cats = self::categories();
        if ( ! isset( $cats[$cat] ) ) { self::show_panel($chat_id,$guid); return; }
        [ $clabel, $features ] = $cats[$cat];
        $labels = self::labels(); $descs = self::descriptions(); $gc = (string) $g->chat_id;

        $rows = []; $buf = []; $lines = [];
        foreach ( $features as $f ) {
            $on   = GRB_GroupSettings::is_on($gc,$f);
            $mark = $on ? '✅' : '⬜️';
            $lbl  = $labels[$f] ?? $f;
            $lines[] = "{$mark} {$lbl}\n     └ ".( $descs[$f] ?? '' );
            $buf[] = self::btn( 'gp:t:'.$cat.':'.$f, $mark.' '.$lbl );
            if ( count($buf) === 2 ) { $rows[] = $buf; $buf = []; }
        }
        if ( $buf ) $rows[] = $buf;
        $rows[] = self::nav_row();

        $text = "{$clabel}\n━━━━━━━━━━━━━━━\n"
              . implode( "\n", $lines )
              . "\n━━━━━━━━━━━━━━━\n✅ روشن  ⬜️ خاموش — روی هر دکمه بزن تا تغییر کند.";
        self::send( $chat_id, $text, $rows );
    }

    private static function do_toggle( string $chat_id, string $guid, string $cat, string $feat ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $cats = self::categories();
        if ( ! isset($cats[$cat]) || ! in_array($feat,$cats[$cat][1],true) ) { self::show_panel($chat_id,$guid); return; }
        $gc = (string) $g->chat_id;
        $now = GRB_GroupSettings::is_on($gc,$feat);
        GRB_GroupSettings::toggle($gc,$feat,! $now);
        // 🆕 هنگامِ روشن‌کردنِ «اجبارِ دعوت»، زمانِ فعال‌شدن ثبت می‌شود تا «فقط تازه‌واردها» درست عمل کند
        if ( $feat === 'invite_gate' && ! $now ) {
            GRB_GroupSettings::set( $gc, 'invite_gate_since', current_time('mysql') );
        }
        self::log($gc,$guid,'panel_toggle',['key'=>$feat,'value'=>$now?0:1]);
        self::show_category( $chat_id, $guid, $cat );
    }

    /* ───────────────────────── نظارت و اخطار ───────────────────────── */

    private static function route_mod( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $gc = (string) $g->chat_id;

        if ( strpos($r,'mod:unban:') === 0 ) {
            GRB_GroupModeration::lift( $gc, substr($r,10), 'ban', $guid );
            self::toast( $chat_id, "✅ بن برداشته شد." );
            self::mod_list( $chat_id, $guid, 'ban' ); return;
        }
        if ( strpos($r,'mod:unmute:') === 0 ) {
            GRB_GroupModeration::lift( $gc, substr($r,11), 'mute', $guid );
            self::toast( $chat_id, "✅ سکوت برداشته شد." );
            self::mod_list( $chat_id, $guid, 'mute' ); return;
        }
        if ( $r === 'mod:banlist' )  { self::mod_list( $chat_id, $guid, 'ban' ); return; }
        if ( $r === 'mod:mutelist' ) { self::mod_list( $chat_id, $guid, 'mute' ); return; }
        if ( $r === 'mod:undo' ) {
            $msg = GRB_GroupModeration::undo_last( $gc, $guid );
            self::send( $chat_id, $msg !== '' ? $msg : "چیزی برای لغو نبود.", [ self::nav_row() ] );
            return;
        }
        if ( $r === 'mod:purge' ) { self::prompt($chat_id,$guid,'purge','🧹 پاکسازی پیام‌ها','تعدادِ آخرین پیام‌هایی که باید پاک بشن رو بفرست (مثلاً 10).'); return; }
        if ( $r === 'mod:pin' )   { self::prompt($chat_id,$guid,'pin','📌 پین پیام','شناسه‌ی پیامی که می‌خوای پین بشه رو بفرست.'); return; }
        // منوی نظارت
        self::send( $chat_id, "👮 نظارت و اخطار\n━━━━━━━━━━━━━━━\nیک گزینه رو انتخاب کن:", [
            [ self::btn('gp:mod:banlist','🚷 لیست بن‌شده‌ها'), self::btn('gp:mod:mutelist','🤐 لیست سکوت‌شده‌ها') ],
            [ self::btn('gp:mod:purge','🧹 پاکسازی پیام‌ها'), self::btn('gp:mod:pin','📌 پین پیام') ],
            [ self::btn('gp:mod:undo','↩️ لغوِ آخرین اقدام') ],
            self::nav_row(),
        ] );
    }

    private static function mod_list( string $chat_id, string $guid, string $type ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $gc = (string) $g->chat_id;
        $list = GRB_GroupModeration::list_restricted( $gc, $type );
        $title = $type === 'ban' ? '🚷 بن‌شده‌ها' : '🤐 سکوت‌شده‌ها';
        $rows = [];
        if ( empty($list) ) {
            $text = "{$title}\n━━━━━━━━━━━━━━━\nموردی نیست.";
        } else {
            $text = "{$title}\n━━━━━━━━━━━━━━━\nبرای رفع، روی دکمه‌ی هر کاربر بزن:";
            foreach ( $list as $row ) {
                $tg  = (string) ( $row->user_guid ?? '' );
                if ( $tg === '' ) continue;
                $rsn = trim( (string) ( $row->reason ?? '' ) );
                $lbl = '✖️ ' . substr($tg,0,14) . ( $rsn !== '' ? ' — '.mb_substr($rsn,0,20) : '' );
                $act = $type === 'ban' ? 'gp:mod:unban:' : 'gp:mod:unmute:';
                $rows[] = [ self::btn( $act.$tg, $lbl ) ];
            }
        }
        $rows[] = self::nav_row();
        self::send( $chat_id, $text, $rows );
    }

    /* ───────────────────────── پاسخ خودکار ───────────────────────── */

    private static function route_ar( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        if ( $r === 'ar:add' ) { self::prompt($chat_id,$guid,'autoreply_add','💬 افزودن پاسخ خودکار','به شکلِ «کلید = جواب» بفرست.\nمثال: سلام = درود بر شما 🌹'); return; }
        if ( $r === 'ar:del' ) { self::prompt($chat_id,$guid,'autoreply_del','🗑 حذف پاسخ خودکار','کلیدی که می‌خوای حذف بشه رو بفرست.'); return; }
        $txt = GRB_GroupTools::autoreplies_text( (string)$g->chat_id );
        self::send( $chat_id, "💬 پاسخ‌های خودکار\n━━━━━━━━━━━━━━━\n".($txt ?: 'موردی ثبت نشده.'), [
            [ self::btn('gp:ar:add','➕ افزودن'), self::btn('gp:ar:del','🗑 حذف') ],
            self::nav_row(),
        ] );
    }

    /* ───────────────────────── پایگاه دانش ───────────────────────── */

    private static function route_kb( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        if ( $r === 'kb:add' ) { self::prompt($chat_id,$guid,'kb_add','🧠 افزودن دانش','به شکلِ «سؤال = جواب» بفرست.'); return; }
        $txt = GRB_GroupBrain::kb_text();
        self::send( $chat_id, "🧠 پایگاه دانش (سراسری)\n━━━━━━━━━━━━━━━\n".( $txt ?: 'موردی نیست.' ), [
            [ self::btn('gp:kb:add','➕ افزودن دانش') ],
            self::nav_row(),
        ] );
    }

    /* ───────────────────────── متن‌ها و قوانین ───────────────────────── */

    private static function route_texts( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $gc = (string)$g->chat_id;

        if ( $r === 'texts:welcome' ) { self::prompt($chat_id,$guid,'welcome_text','👋 متن خوش‌آمد','متنِ خوش‌آمد رو بفرست.\nمتغیرها: {name} {group} {count}\n'.self::fmt_hint()); return; }
        if ( $r === 'texts:leave' )   { self::prompt($chat_id,$guid,'leave_text','🚪 متن خروج','متنِ پیامِ خروج رو بفرست.\nمتغیر: {name}\n'.self::fmt_hint()); return; }
        if ( $r === 'texts:rules' )   { self::prompt($chat_id,$guid,'rules_text','📜 متن قوانین','متنِ قوانینِ گروه رو بفرست.\n'.self::fmt_hint()); return; }
        if ( $r === 'texts:wimg' )    { self::prompt($chat_id,$guid,'welcome_image','🖼 تصویر خوش‌آمد','یک عکس بفرست تا همراهِ پیامِ خوش‌آمد ارسال بشه.\n(برای حذفِ تصویر، کلمه‌ی «حذف» رو بفرست.)'); return; }

        // فهرستِ پیشرفته‌ی متن‌ها (از روی رجیستریِ GRB_GroupTexts، خودکار)
        if ( $r === 'texts:more' && class_exists('GRB_GroupTexts') ) {
            $rows = [];
            foreach ( GRB_GroupTexts::cats() as $cat => $catLabel ) {
                $line = [];
                foreach ( GRB_GroupTexts::registry() as $key => $info ) {
                    if ( ( $info[3] ?? '' ) !== $cat ) continue;
                    $line[] = self::btn( 'gp:texts:e:'.$key, $info[0] );
                    if ( count( $line ) === 2 ) { $rows[] = $line; $line = []; }
                }
                if ( $line ) $rows[] = $line;
            }
            $rows[] = [ self::btn('gp:texts','⬅️ بازگشت') ];
            $rows[] = self::nav_row();
            self::send( $chat_id, "✏️ متن‌های پیشرفته\n━━━━━━━━━━━━━━━\nهر پیامی که ربات در گروه می‌فرستد را می‌توانی اینجا تغییر بدهی. روی هرکدام بزن، متنِ جدید را بفرست.\nبرای بازگردانی به پیش‌فرض، کلمه‌ی «پیش‌فرض» را بفرست.", $rows );
            return;
        }
        // ویرایشِ یک کلیدِ مشخص از رجیستری: gp:texts:e:<key>
        if ( strpos( $r, 'texts:e:' ) === 0 && class_exists('GRB_GroupTexts') ) {
            $key = substr( $r, strlen('texts:e:') );
            if ( ! GRB_GroupTexts::is_valid( $key ) ) { self::route_texts($chat_id,$guid,'texts:more'); return; }
            $cur  = (string) GRB_GroupSettings::get( $gc, $key, '' );
            $def  = GRB_GroupTexts::default_of( $key );
            $hint = "متنِ جدید را بفرست.\n";
            $vh   = GRB_GroupTexts::vars_hint( $key );
            if ( $vh !== '' ) $hint .= $vh . "\n";
            $hint .= "— پیش‌فرض:\n" . $def . "\n";
            if ( trim( $cur ) !== '' ) $hint .= "— فعلی:\n" . $cur . "\n";
            $hint .= "(برای بازگردانی به پیش‌فرض، «پیش‌فرض» را بفرست.)";
            self::prompt( $chat_id, $guid, 'gt:'.$key, GRB_GroupTexts::label( $key ), $hint );
            return;
        }

        $w = mb_substr( (string) GRB_GroupSettings::get($gc,'welcome_text',''), 0, 40 );
        $l = mb_substr( (string) GRB_GroupSettings::get($gc,'leave_text',''), 0, 40 );
        $ru= mb_substr( (string) GRB_GroupSettings::get($gc,'rules_text',''), 0, 40 );
        $wi= (string) GRB_GroupSettings::get($gc,'welcome_file_id','') !== '' ? 'دارد ✅' : 'ندارد';
        self::send( $chat_id,
            "📝 متن‌ها و قوانین\n━━━━━━━━━━━━━━━\n"
          . "👋 خوش‌آمد: ".($w!==''?$w.'…':'—')."\n"
          . "🖼 تصویر خوش‌آمد: ".$wi."\n"
          . "🚪 خروج: ".($l!==''?$l.'…':'—')."\n"
          . "📜 قوانین: ".($ru!==''?$ru.'…':'—')."\n"
          . "✏️ سایرِ متن‌ها (اخطار، تأیید دستورات، خطاها) از دکمه‌ی پایین قابلِ‌تنظیم‌اند.",
            [
                [ self::btn('gp:texts:welcome','✏️ خوش‌آمد'), self::btn('gp:texts:wimg','🖼 تصویر خوش‌آمد') ],
                [ self::btn('gp:texts:leave','✏️ خروج'), self::btn('gp:texts:rules','✏️ قوانین') ],
                [ self::btn('gp:texts:more','✏️ متن‌های پیشرفته (اخطار/دستورات/خطاها)') ],
                self::nav_row(),
            ] );
    }

    /* ───────────────────────── فیلتر کلمات ───────────────────────── */

    private static function route_words( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        if ( $r === 'words:add' ) { self::prompt($chat_id,$guid,'word_add','➕ افزودن کلمه','کلمه‌ی ممنوعه رو بفرست.'); return; }
        if ( $r === 'words:del' ) { self::prompt($chat_id,$guid,'word_del','🗑 حذف کلمه','کلمه‌ای که می‌خوای حذف بشه رو بفرست.'); return; }
        $txt = GRB_GroupAntiSpam::list_words_text( (string)$g->chat_id );
        $on  = GRB_GroupSettings::is_on((string)$g->chat_id,'anti_words') ? '✅ فعال' : '⬜️ غیرفعال';
        self::send( $chat_id, "🚫 فیلتر کلمات ({$on})\n━━━━━━━━━━━━━━━\n".($txt ?: 'کلمه‌ای ثبت نشده.')."\n\nℹ️ برای اثرگذاری، «فیلتر کلمات» در بخشِ ضد اسپم باید روشن باشه.", [
            [ self::btn('gp:words:add','➕ افزودن'), self::btn('gp:words:del','🗑 حذف') ],
            self::nav_row(),
        ] );
    }

    /* ───────────────────────── مقادیر عددی ───────────────────────── */

    private static function route_nums( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $gc = (string)$g->chat_id;

        if ( $r === 'nums:warnaction' ) {
            $cur = (string) GRB_GroupSettings::get($gc,'warn_action','mute');
            GRB_GroupSettings::set($gc,'warn_action', $cur === 'mute' ? 'ban' : 'mute');
            self::route_nums( $chat_id, $guid, 'nums' ); return;
        }
        $map = [
            'nums:warn_limit'   => ['warn_limit','🚦 سقفِ اخطار','عددِ سقفِ اخطار (مثلاً 3) رو بفرست.'],
            'nums:warn_mute'    => ['warn_mute_minutes','⏲ مدتِ سکوتِ اخطار (دقیقه)','عدد به دقیقه بفرست.'],
            'nums:flood_count'  => ['flood_count','🌊 فلود: تعدادِ پیام','عدد بفرست.'],
            'nums:flood_seconds'=> ['flood_seconds','🌊 فلود: بازه (ثانیه)','عدد به ثانیه بفرست.'],
            'nums:flood_mute'   => ['flood_mute_minutes','🌊 مدتِ سکوتِ فلود (دقیقه)','عدد به دقیقه بفرست.'],
            'nums:dup'          => ['dup_window','🔁 پنجره‌ی تکراری (ثانیه)','عدد به ثانیه بفرست.'],
        ];
        if ( isset($map[$r]) ) { self::prompt($chat_id,$guid,$map[$r][0],$map[$r][1],$map[$r][2]); return; }
        if ( $r === 'nums:quiet' ) { self::prompt($chat_id,$guid,'quiet','🌙 ساعتِ سکوت','بازه رو به شکلِ «23-7» بفرست.'); return; }

        $wa = (string) GRB_GroupSettings::get($gc,'warn_action','mute');
        $text = "🔢 مقادیر عددی\n━━━━━━━━━━━━━━━\n"
              . "🚦 سقف اخطار: ".(int)GRB_GroupSettings::get($gc,'warn_limit',3)."\n"
              . "⚖️ اقدام پس از اخطار: ".($wa==='ban'?'بن':'سکوت')."\n"
              . "⏲ سکوتِ اخطار: ".(int)GRB_GroupSettings::get($gc,'warn_mute_minutes',60)." دقیقه\n"
              . "🌊 فلود: ".(int)GRB_GroupSettings::get($gc,'flood_count',5)." پیام در "
                          .(int)GRB_GroupSettings::get($gc,'flood_seconds',10)." ثانیه (سکوت "
                          .(int)GRB_GroupSettings::get($gc,'flood_mute_minutes',10)." دقیقه)\n"
              . "🔁 پنجره‌ی تکراری: ".(int)GRB_GroupSettings::get($gc,'dup_window',60)." ثانیه\n"
              . "🌙 ساعت سکوت: ".(int)GRB_GroupSettings::get($gc,'quiet_from',23)."-".(int)GRB_GroupSettings::get($gc,'quiet_to',7);
        self::send( $chat_id, $text, [
            [ self::btn('gp:nums:warn_limit','🚦 سقف اخطار'), self::btn('gp:nums:warnaction','⚖️ اقدام: '.($wa==='ban'?'بن':'سکوت')) ],
            [ self::btn('gp:nums:warn_mute','⏲ سکوت اخطار'), self::btn('gp:nums:dup','🔁 پنجره تکراری') ],
            [ self::btn('gp:nums:flood_count','🌊 تعداد فلود'), self::btn('gp:nums:flood_seconds','🌊 ثانیه فلود') ],
            [ self::btn('gp:nums:flood_mute','🌊 سکوت فلود'), self::btn('gp:nums:quiet','🌙 ساعت سکوت') ],
            self::nav_row(),
        ] );
    }

    /* ───────────────────────── تعاملی ───────────────────────── */

    private static function route_engage( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $gc = (string)$g->chat_id;
        if ( $r === 'engage:poll' )     { self::prompt($chat_id,$guid,'poll','📊 نظرسنجی','به شکلِ «سؤال | گزینه۱ | گزینه۲ | …» بفرست.'); return; }
        if ( $r === 'engage:lotstart' ) { self::prompt($chat_id,$guid,'lotstart','🎁 شروع قرعه‌کشی','عنوانِ جایزه رو بفرست.'); return; }
        if ( $r === 'engage:lotend' )   {
            $msg = GRB_GroupEngage::lottery_finish( $gc );
            if ( trim($msg) !== '' ) GRB_API::send_message( $gc, $msg );
            self::send( $chat_id, "🎁 قرعه‌کشی پایان یافت؛ نتیجه در گروه اعلام شد.", [ self::nav_row() ] );
            return;
        }
        if ( $r === 'engage:suggest' )  {
            self::send( $chat_id, "💡 پیشنهادها\n━━━━━━━━━━━━━━━\n".GRB_GroupEngage::suggestions_text($gc), [ self::nav_row() ] );
            return;
        }
        self::send( $chat_id, "🎯 تعاملی\n━━━━━━━━━━━━━━━\nانتخاب کن:", [
            [ self::btn('gp:engage:poll','📊 ساخت نظرسنجی') ],
            [ self::btn('gp:engage:lotstart','🎁 شروع قرعه‌کشی'), self::btn('gp:engage:lotend','🏁 پایان قرعه‌کشی') ],
            [ self::btn('gp:engage:suggest','💡 پیشنهادها') ],
            self::nav_row(),
        ] );
    }

    /* ───────────────────────── دسترسی‌ها (فقط مالک) ───────────────────────── */

    private static function route_roles( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        if ( ! GRB_GroupManage::is_owner( $g, $guid ) ) {
            self::send( $chat_id, "⛔️ تغییرِ دسترسی‌ها فقط برای مالکِ گروه است.", [ self::nav_row() ] );
            return;
        }
        if ( $r === 'roles:addadmin' ) { self::prompt($chat_id,$guid,'role_add_admin','➕ افزودن ادمین','شناسه یا یوزرنیمِ کاربر رو بفرست.'); return; }
        if ( $r === 'roles:deladmin' ) { self::prompt($chat_id,$guid,'role_del_admin','🗑 حذف ادمین','شناسه یا یوزرنیمِ ادمین رو بفرست.'); return; }
        if ( $r === 'roles:addowner' ) { self::prompt($chat_id,$guid,'role_add_owner','➕ افزودن مالک','شناسه یا یوزرنیمِ کاربر رو بفرست.'); return; }
        if ( $r === 'roles:delowner' ) { self::prompt($chat_id,$guid,'role_del_owner','🗑 حذف مالک','شناسه یا یوزرنیمِ مالک رو بفرست.'); return; }

        $gc = (string)$g->chat_id;
        $owners = GRB_GroupManage::panel_list_roles( $gc, 'owner' );
        $admins = GRB_GroupManage::panel_list_roles( $gc, 'admin' );
        $fmt = function( array $a ) { return $a ? implode("\n", array_map( function($x){ return '• '.substr((string)$x,0,18); }, $a )) : '—'; };
        self::send( $chat_id,
            "👑 دسترسی‌ها\n━━━━━━━━━━━━━━━\n👑 مالک‌ها:\n".$fmt($owners)."\n\n🛡 ادمین‌ها:\n".$fmt($admins),
            [
                [ self::btn('gp:roles:addadmin','➕ ادمین'), self::btn('gp:roles:deladmin','🗑 ادمین') ],
                [ self::btn('gp:roles:addowner','➕ مالک'), self::btn('gp:roles:delowner','🗑 مالک') ],
                self::nav_row(),
            ] );
    }

    /* ───────────────────────── آمار ───────────────────────── */

    private static function route_stats( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $gc = (string)$g->chat_id;
        if ( strpos($r,'stats:lb:') === 0 ) {
            $period = substr($r,9);
            self::send( $chat_id, GRB_GroupEngage::leaderboard_text($gc,$period), [ self::stats_back_row(), self::nav_row() ] );
            return;
        }
        if ( $r === 'stats:inactive' ) {
            self::send( $chat_id, GRB_GroupMembers::inactive_text($gc,7), [ self::stats_back_row(), self::nav_row() ] );
            return;
        }
        self::send( $chat_id, "📊 آمار گروه\n━━━━━━━━━━━━━━━\n".GRB_GroupEngage::stats_text($gc), [
            [ self::btn('gp:stats:lb:day','🏆 روز'), self::btn('gp:stats:lb:week','🏆 هفته'), self::btn('gp:stats:lb:month','🏆 ماه') ],
            [ self::btn('gp:stats:lb:all','🏆 کل'), self::btn('gp:stats:inactive','😴 غیرفعال‌ها') ],
            self::nav_row(),
        ] );
    }
    private static function stats_back_row(): array { return [ self::btn('gp:stats','⬅️ آمار') ]; }

    /* ───────────────────────── تحلیل پیشرفته (قابلیت‌های جدید) ───────────────────────── */

    private static function route_ins( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $gc = (string)$g->chat_id;
        if ( ! class_exists('GRB_GroupInsights') ) {
            self::send( $chat_id, "⏳ بخشِ تحلیل در دسترس نیست.", [ self::nav_row() ] ); return;
        }
        $ins_back = [ self::btn('gp:ins','⬅️ تحلیل') ];

        if ( $r === 'ins:mood' )    { self::send($chat_id, GRB_GroupInsights::mood_text($gc), [ $ins_back, self::nav_row() ]); return; }
        if ( $r === 'ins:trust' )   { self::send($chat_id, GRB_GroupInsights::trust_top_text($gc), [ $ins_back, self::nav_row() ]); return; }
        if ( $r === 'ins:part' )    { self::send($chat_id, GRB_GroupInsights::participation_text($gc), [ $ins_back, self::nav_row() ]); return; }
        if ( $r === 'ins:inactive' ){ self::send($chat_id, GRB_GroupInsights::inactive_text($gc), [ $ins_back, self::nav_row() ]); return; }
        if ( $r === 'ins:promo' )   { self::send($chat_id, GRB_GroupInsights::promotion_text($gc), [ $ins_back, self::nav_row() ]); return; }
        if ( $r === 'ins:busy' )    { self::send($chat_id, GRB_GroupInsights::busy_text($gc), [ $ins_back, self::nav_row() ]); return; }
        if ( $r === 'ins:predict' ) { self::send($chat_id, GRB_GroupInsights::prediction_text($gc), [ $ins_back, self::nav_row() ]); return; }
        if ( $r === 'ins:compare' ) { self::send($chat_id, GRB_GroupInsights::compare_text($gc), [ $ins_back, self::nav_row() ]); return; }
        if ( $r === 'ins:report' )  { self::send($chat_id, GRB_GroupInsights::weekly_report_text($gc), [ $ins_back, self::nav_row() ]); return; }
        if ( $r === 'ins:user' )    { self::prompt($chat_id,$guid,'ins_user','👤 گزارشِ کاربر','شناسه یا یوزرنیمِ کاربر رو بفرست.'); return; }

        self::send( $chat_id,
            "📈 تحلیل پیشرفته\n━━━━━━━━━━━━━━━\nگزارش‌های آماری همیشه در دسترس‌اند (نیازی به فعال‌سازی ندارند).\nیک گزارش انتخاب کن:",
            [
                [ self::btn('gp:ins:mood','🎭 جو گروه'), self::btn('gp:ins:trust','🤝 اعتماد') ],
                [ self::btn('gp:ins:part','📊 مشارکت'), self::btn('gp:ins:inactive','😴 غیرفعال‌ها') ],
                [ self::btn('gp:ins:promo','⬆️ پیشنهادِ ارتقا'), self::btn('gp:ins:busy','🕐 ساعاتِ شلوغ') ],
                [ self::btn('gp:ins:predict','🔮 پیش‌بینیِ رشد'), self::btn('gp:ins:compare','📅 مقایسه‌ی هفته‌ها') ],
                [ self::btn('gp:ins:user','👤 گزارشِ یک کاربر'), self::btn('gp:ins:report','🗒 گزارشِ هفتگی') ],
                self::nav_row(),
            ] );
    }

    /* ───────────────────────── رویداد/مأموریت (قابلیت‌های جدید) ───────────────────────── */

    private static function route_events( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $gc = (string)$g->chat_id;
        $ev_back = [ self::btn('gp:events','⬅️ رویدادها') ];

        if ( $r === 'events:mission' && class_exists('GRB_GroupEvents') ) {
            self::send($chat_id, GRB_GroupEvents::mission_text($gc), [ $ev_back, self::nav_row() ]); return;
        }
        if ( $r === 'events:league' && class_exists('GRB_GroupEvents') ) {
            self::send($chat_id, GRB_GroupEvents::league_text($gc), [ $ev_back, self::nav_row() ]); return;
        }
        if ( $r === 'events:contest' && class_exists('GRB_GroupEvents') ) {
            self::send($chat_id, GRB_GroupEvents::contest_text($gc), [ $ev_back, self::nav_row() ]); return;
        }

        // تنظیماتِ عددی/متنی
        $map = [
            'events:set_chour'   => ['contest_hour','🕐 ساعتِ مسابقه','ساعتِ شبانه‌روز (۰ تا ۲۳) رو بفرست؛ مثلاً 21.'],
            'events:set_mtarget' => ['mission_msg_target','🎯 هدفِ مأموریتِ پیام','تعدادِ پیامِ موردِ نیازِ مأموریت رو بفرست؛ مثلاً 100.'],
            'events:set_mreward' => ['mission_reward_xp','🎁 پاداشِ مأموریت (XP)','مقدارِ XP پاداش رو بفرست؛ مثلاً 50.'],
            'events:set_slow'    => ['slow_seconds','⏱ فاصله‌ی حالتِ بحث (ثانیه)','عدد به ثانیه بفرست؛ مثلاً 60.'],
            'events:set_guesth'  => ['guest_hours','🕓 مدتِ حالتِ مهمان (ساعت)','عدد به ساعت بفرست؛ مثلاً 24.'],
            'events:set_silence' => ['silence_threshold','🔇 آستانه‌ی سکوتِ هوشمند','تعدادِ پیام در ۳۰ ثانیه برای فعال‌شدن؛ مثلاً 25.'],
        ];
        if ( isset($map[$r]) ) { self::prompt($chat_id,$guid,$map[$r][0],$map[$r][1],$map[$r][2]); return; }
        if ( $r === 'events:cq_add' )  { self::prompt($chat_id,$guid,'contest_q_add','➕ سؤالِ مسابقه','به شکلِ «سؤال | گزینه۱ | گزینه۲ | …» بفرست.'); return; }
        if ( $r === 'events:cq_clear' ) {
            GRB_GroupSettings::set($gc,'contest_questions',[]);
            self::toast($chat_id,"✅ سؤال‌های مسابقه پاک شدند.");
            self::route_events($chat_id,$guid,'events'); return;
        }

        $chour  = (int) GRB_GroupSettings::get($gc,'contest_hour',21);
        $mtar   = (int) GRB_GroupSettings::get($gc,'mission_msg_target',100);
        $mrew   = (int) GRB_GroupSettings::get($gc,'mission_reward_xp',50);
        $slow   = (int) GRB_GroupSettings::get($gc,'slow_seconds',60);
        $gh     = (int) GRB_GroupSettings::get($gc,'guest_hours',24);
        $sil    = (int) GRB_GroupSettings::get($gc,'silence_threshold',25);
        $cq     = GRB_GroupSettings::get($gc,'contest_questions',[]);
        $cqn    = is_array($cq) ? count($cq) : 0;

        $text = "🎯 رویداد/مأموریت\n━━━━━━━━━━━━━━━\n"
              . "🕐 ساعتِ مسابقه: {$chour}\n"
              . "🎯 هدفِ مأموریتِ پیام: {$mtar}  (پاداش {$mrew} XP)\n"
              . "⏱ فاصله‌ی حالتِ بحث: {$slow} ثانیه\n"
              . "🕓 مدتِ حالتِ مهمان: {$gh} ساعت\n"
              . "🔇 آستانه‌ی سکوتِ هوشمند: {$sil} پیام/۳۰ث\n"
              . "🗂 سؤال‌های سفارشیِ مسابقه: {$cqn}\n"
              . "━━━━━━━━━━━━━━━\n"
              . "ℹ️ خودِ قابلیت‌ها (لیگ/مأموریت/مسابقه/حالت‌ها) را از «🆕 قابلیت‌های جدید» روشن/خاموش کن.";
        self::send( $chat_id, $text, [
            [ self::btn('gp:events:mission','🎖 وضعیتِ مأموریت'), self::btn('gp:events:league','🏆 لیگِ هفته') ],
            [ self::btn('gp:events:contest','❓ مسابقه') ],
            [ self::btn('gp:events:set_chour','🕐 ساعتِ مسابقه'), self::btn('gp:events:set_mtarget','🎯 هدفِ مأموریت') ],
            [ self::btn('gp:events:set_mreward','🎁 پاداشِ مأموریت'), self::btn('gp:events:set_slow','⏱ فاصله‌ی بحث') ],
            [ self::btn('gp:events:set_guesth','🕓 مدتِ مهمان'), self::btn('gp:events:set_silence','🔇 آستانه‌ی سکوت') ],
            [ self::btn('gp:events:cq_add','➕ سؤالِ مسابقه'), self::btn('gp:events:cq_clear','🗑 پاکسازیِ سؤال‌ها') ],
            self::nav_row(),
        ] );
    }

    /* ───────────────────────── دعوت اجباری (نمایشی) ───────────────────────── */

    private static function route_invg( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $gc = (string)$g->chat_id;

        if ( $r === 'invg:scope' ) {
            $cur = (string) GRB_GroupSettings::get($gc,'invite_gate_scope','new');
            GRB_GroupSettings::set($gc,'invite_gate_scope', $cur === 'all' ? 'new' : 'all');
            self::route_invg($chat_id,$guid,'invg'); return;
        }
        if ( $r === 'invg:count' )    { self::prompt($chat_id,$guid,'invg_count','🔢 تعدادِ دفعاتِ نمایش','پیامِ دعوت چند بار برای هر کاربر نمایش داده شود؟ بعد از آن محدودیت برداشته می‌شود.\nعدد بفرست؛ مثلاً 2.'); return; }
        if ( $r === 'invg:text' )     { self::prompt($chat_id,$guid,'invg_text','📝 متنِ سفارشیِ پیام','متنِ دلخواهت رو بفرست. می‌تونی از {name} (نامِ کاربر) استفاده کنی.\nبرای بازگشت به متنِ پیش‌فرض، بنویس: حذف'); return; }
        if ( $r === 'invg:reset' )    { self::prompt($chat_id,$guid,'invg_reset','♻️ نمایشِ دوباره به یک کاربر','شناسه یا یوزرنیمِ کاربر رو بفرست تا شمارنده‌اش صفر شود و پیام دوباره برایش نمایش داده شود.'); return; }
        if ( $r === 'invg:resetall' ) {
            $n = class_exists('GRB_GroupMembers') ? GRB_GroupMembers::reset_invg_shown_all($gc) : 0;
            self::toast($chat_id,"♻️ شمارنده‌ی نمایش برای {$n} کاربر صفر شد.");
            self::route_invg($chat_id,$guid,'invg'); return;
        }

        $on    = GRB_GroupSettings::is_on($gc,'invite_gate') ? '✅ فعال' : '⬜️ غیرفعال';
        $count = (int) GRB_GroupSettings::get($gc,'invite_gate_count',2);
        $scope = (string) GRB_GroupSettings::get($gc,'invite_gate_scope','new');
        $scope_fa = $scope === 'all' ? 'همه‌ی اعضای غیرمدیر' : 'فقط تازه‌واردها';
        $hasTxt= trim((string) GRB_GroupSettings::get($gc,'invite_gate_text','')) !== '';
        $txt_fa = $hasTxt ? 'سفارشی' : 'پیش‌فرض';

        $text = "👥 دعوت اجباری (نمایشی) ({$on})\n━━━━━━━━━━━━━━━\n"
              . "🔢 دفعاتِ نمایش برای هر کاربر: {$count}\n"
              . "🎯 دامنه: {$scope_fa}\n"
              . "📝 متنِ پیام: {$txt_fa}\n"
              . "━━━━━━━━━━━━━━━\n"
              . "ℹ️ روبیکا رویدادِ افزودنِ عضو را قابل‌اتکا نمی‌فرستد؛ پس این حالت فقط «نمایشی» است:\n"
              . "• وقتی کاربر پیام می‌دهد، پیامِ دعوت برایش ارسال می‌شود (پیامِ خودش حذف نمی‌شود).\n"
              . "• این کار تا «{$count} بار» برای هر کاربر تکرار می‌شود؛ سپس محدودیت برداشته می‌شود.\n"
              . "• «فقط تازه‌واردها» یعنی اعضایی که پیش از روشن‌کردنِ قانون در گروه بوده‌اند معاف‌اند.\n"
              . "• روشن/خاموش‌کردنِ خودِ قابلیت از «🆕 قابلیت‌های جدید».";
        self::send( $chat_id, $text, [
            [ self::btn('gp:invg:count','🔢 دفعاتِ نمایش'), self::btn('gp:invg:scope','🎯 دامنه: '.($scope==='all'?'همه':'تازه‌وارد')) ],
            [ self::btn('gp:invg:text','📝 متنِ پیام') ],
            [ self::btn('gp:invg:reset','♻️ نمایشِ دوباره به کاربر'), self::btn('gp:invg:resetall','🔄 صفرکردنِ همه') ],
            self::nav_row(),
        ] );
    }

    /* ───────────────────────── 🆕 عضویت اجباری (نمایشی) ───────────────────────── */

    private static function route_fjoin( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $gc = (string)$g->chat_id;

        if ( $r === 'fjoin:count' ) {
            self::prompt($chat_id,$guid,'fjoin_count','🔢 تعدادِ دفعاتِ نمایش','پیامِ عضویت چند بار برای هر کاربر نمایش داده شود؟ بعد از آن محدودیت برداشته می‌شود.\nعدد بفرست؛ مثلاً 2.');
            return;
        }
        if ( $r === 'fjoin:chan' ) {
            self::prompt($chat_id,$guid,'fjoin_chan','🔗 کانالِ عضویت','یوزرنیم یا لینکِ کانال رو بفرست (مثلاً @mychannel یا https://rubika.ir/mychannel).\nبرای حذف، بنویس: حذف');
            return;
        }
        if ( $r === 'fjoin:text' ) {
            self::prompt($chat_id,$guid,'fjoin_text','📝 متنِ سفارشیِ پیام','متنِ دلخواهت رو بفرست. می‌تونی از {name} (نامِ کاربر) و {channel} (لینکِ کانال) استفاده کنی.\nبرای بازگشت به متنِ پیش‌فرض، بنویس: حذف');
            return;
        }
        if ( $r === 'fjoin:reset' ) {
            self::prompt($chat_id,$guid,'fjoin_reset','♻️ نمایشِ دوباره به یک کاربر','شناسه یا یوزرنیمِ کاربر رو بفرست تا شمارنده‌اش صفر شود و پیام دوباره برایش نمایش داده شود.');
            return;
        }
        if ( $r === 'fjoin:resetall' ) {
            $n = class_exists('GRB_GroupMembers') ? GRB_GroupMembers::reset_force_shown_all($gc) : 0;
            self::toast($chat_id,"♻️ شمارنده‌ی نمایش برای {$n} کاربر صفر شد.");
            self::route_fjoin($chat_id,$guid,'fjoin'); return;
        }

        $on    = GRB_GroupSettings::is_on($gc,'force_join') ? '✅ فعال' : '⬜️ غیرفعال';
        $count = (int) GRB_GroupSettings::get($gc,'force_join_count',2);
        $chan  = trim((string) GRB_GroupSettings::get($gc,'force_join_channel',''));
        $hasTxt= trim((string) GRB_GroupSettings::get($gc,'force_join_text','')) !== '';
        $chan_fa = $chan !== '' ? $chan : '— تنظیم نشده —';
        $txt_fa  = $hasTxt ? 'سفارشی' : 'پیش‌فرض';

        $text = "📢 عضویت اجباری (نمایشی) ({$on})\n━━━━━━━━━━━━━━━\n"
              . "🔢 دفعاتِ نمایش برای هر کاربر: {$count}\n"
              . "🔗 کانال: {$chan_fa}\n"
              . "📝 متنِ پیام: {$txt_fa}\n"
              . "━━━━━━━━━━━━━━━\n"
              . "ℹ️ روبیکا امکانِ بررسیِ واقعیِ عضویت را برای ربات ندارد؛ پس این حالت فقط «نمایشی» است:\n"
              . "• وقتی کاربر پیام می‌دهد، پیامِ عضویت برایش ارسال می‌شود (پیامِ خودش حذف نمی‌شود).\n"
              . "• این کار تا «{$count} بار» برای هر کاربر تکرار می‌شود.\n"
              . "• پس از آن دیگر چیزی نمایش داده نمی‌شود و محدودیت برداشته می‌شود.\n"
              . "• روشن/خاموش‌کردنِ خودِ قابلیت از «🆕 قابلیت‌های جدید».";
        self::send( $chat_id, $text, [
            [ self::btn('gp:fjoin:count','🔢 دفعاتِ نمایش'), self::btn('gp:fjoin:chan','🔗 کانال') ],
            [ self::btn('gp:fjoin:text','📝 متنِ پیام') ],
            [ self::btn('gp:fjoin:reset','♻️ نمایشِ دوباره به کاربر'), self::btn('gp:fjoin:resetall','🔄 صفرکردنِ همه') ],
            self::nav_row(),
        ] );
    }

    /* ───────────────────────── لاگ ───────────────────────── */

    private static function show_logs( string $chat_id, string $guid ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $txt = GRB_GroupLogs::recent_text( (string)$g->chat_id, 15 );
        self::send( $chat_id, "🧾 لاگ گروه\n━━━━━━━━━━━━━━━\n".( trim($txt)!==''?$txt:'رویدادی ثبت نشده.' ), [ self::nav_row() ] );
    }

    /* ───────────────────────── پشتیبان/کپی ───────────────────────── */

    private static function route_backup( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $gc = (string)$g->chat_id;
        if ( $r === 'backup:export' ) {
            $code = GRB_GroupSettings::export( $gc );
            self::send( $chat_id, "💾 کدِ پشتیبانِ این گروه:\n\n{$code}\n\nبرای بازیابی در گروهِ دیگر، این کد رو نگه دار.", [ self::nav_row() ] );
            return;
        }
        if ( $r === 'backup:import' ) { self::prompt($chat_id,$guid,'import','♻️ بازیابی تنظیمات','کدِ پشتیبان (که با GRBGS: شروع می‌شه) رو بفرست.'); return; }
        if ( $r === 'backup:copy' )   { self::prompt($chat_id,$guid,'copy','📤 کپی به گروهِ دیگر','شناسه‌ی گروهِ مقصد (g0...) رو بفرست. باید مدیرِ آن باشی.'); return; }
        self::send( $chat_id, "💾 پشتیبان و کپی\n━━━━━━━━━━━━━━━\nانتخاب کن:", [
            [ self::btn('gp:backup:export','📥 گرفتن کدِ پشتیبان') ],
            [ self::btn('gp:backup:import','♻️ بازیابی با کد') ],
            [ self::btn('gp:backup:copy','📤 کپی به گروهِ دیگر') ],
            self::nav_row(),
        ] );
    }

    /* ───────────────────────── پریست‌ها ───────────────────────── */

    private static function route_preset( string $chat_id, string $guid, string $r ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $gc = (string)$g->chat_id;
        $bundle = [ 'anti_link','anti_forward','anti_flood','anti_duplicate','anti_ad','suspicious_guard','captcha_enabled' ];
        if ( $r === 'preset:strict' ) {
            foreach ( $bundle as $f ) GRB_GroupSettings::toggle($gc,$f,true);
            self::log($gc,$guid,'preset',['mode'=>'strict']);
            self::send( $chat_id, "🛡 حالتِ سخت‌گیرانه فعال شد.\nضد لینک/فوروارد/فلود/تکراری/تبلیغ، نگهبان مشکوک و کپچا روشن شدند.", [ [ self::btn('gp:home','⬅️ پنل') ] ] );
            return;
        }
        if ( $r === 'preset:relax' ) {
            foreach ( $bundle as $f ) GRB_GroupSettings::toggle($gc,$f,false);
            self::log($gc,$guid,'preset',['mode'=>'relax']);
            self::send( $chat_id, "🌿 حالتِ آزاد فعال شد (محدودیت‌های اصلی خاموش شدند).", [ [ self::btn('gp:home','⬅️ پنل') ] ] );
            return;
        }
        self::send( $chat_id, "⚙️ پریست‌ها\n━━━━━━━━━━━━━━━\nبا یک ضربه چند قابلیت رو با هم تنظیم کن:", [
            [ self::btn('gp:preset:strict','🛡 حالتِ سخت‌گیرانه') ],
            [ self::btn('gp:preset:relax','🌿 حالتِ آزاد') ],
            self::nav_row(),
        ] );
    }

    /* ───────────────────────── وضعیت کامل ───────────────────────── */

    private static function show_status( string $chat_id, string $guid ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        $s = GRB_GroupSettings::status_text( (string)$g->chat_id );
        self::send( $chat_id, "📋 وضعیت گروه «".self::group_title($g)."»\n━━━━━━━━━━━━━━━\n".( trim($s)!==''?$s:'—' ), [ self::nav_row() ] );
    }

    /* ───────────────────────── جریانِ ورودیِ متنی ───────────────────────── */

    private static function prompt( string $chat_id, string $guid, string $field, string $title, string $hint ): void {
        $g = self::require_selected( $chat_id, $guid );
        if ( ! $g ) return;
        GRB_Database::set_state( $chat_id, 'gpin:'.$field, [ 'g' => (string)$g->chat_id ] );
        self::send( $chat_id, "{$title}\n━━━━━━━━━━━━━━━\n{$hint}", self::cancel_rows() );
    }

    public static function handle_input( string $chat_id, string $guid, string $text, $msg = null, $upd = null ): void {
        $user = GRB_Database::get_user( $chat_id );
        if ( ! $user ) return;
        $state = (string) ( $user->state ?? '' );
        if ( strpos($state,'gpin:') !== 0 ) return;
        $field = substr( $state, 5 );
        $data  = GRB_Database::get_state_data( $user );
        $gc    = (string) ( $data['g'] ?? self::get_selected($chat_id) );
        $msg   = is_array( $msg ) ? $msg : [];
        $upd   = is_array( $upd ) ? $upd : [];

        // پایانِ حالتِ ورودی در هر صورت
        GRB_Database::set_state( $chat_id, 'idle' );

        $g = $gc !== '' ? GRB_GroupManage::get_group( $gc ) : null;
        if ( ! $g || ! GRB_GroupManage::is_admin_or_owner( $g, $guid ) ) {
            self::show_groups( $chat_id, $guid );
            return;
        }
        self::set_selected( $chat_id, $gc );
        $text = trim( $text );

        // ویرایشِ متن‌های رجیستری (gt:<key>) — قبل از switch
        if ( strpos( $field, 'gt:' ) === 0 && class_exists('GRB_GroupTexts') ) {
            $key = substr( $field, 3 );
            if ( GRB_GroupTexts::is_valid( $key ) ) {
                if ( in_array( $text, [ 'پیش‌فرض','پیشفرض','حذف','پاک','default' ], true ) ) {
                    GRB_GroupSettings::set( $gc, $key, '' );
                    self::toast( $chat_id, "✅ به متنِ پیش‌فرض بازگردانده شد." );
                } elseif ( $text === '' ) {
                    self::toast( $chat_id, "⚠️ متن خالی بود." );
                } else {
                    GRB_GroupSettings::set( $gc, $key, $text );
                    self::toast( $chat_id, "✅ متن ذخیره شد." );
                }
                self::route_texts( $chat_id, $guid, 'texts:more' );
                return;
            }
        }

        switch ( $field ) {

            case 'welcome_image':
                if ( in_array( $text, [ 'حذف', 'خالی', 'پاک' ], true ) ) {
                    GRB_GroupSettings::set($gc,'welcome_file_id','');
                    self::toast($chat_id,"✅ تصویر خوش‌آمد حذف شد.");
                    self::route_texts($chat_id,$guid,'texts'); return;
                }
                $fi  = $msg['file_inline'] ?? $upd['file_inline'] ?? $msg['file'] ?? $upd['file'] ?? null;
                $fid = is_array($fi) ? (string)($fi['file_id'] ?? '') : '';
                if ( $fid === '' ) { self::toast($chat_id,"⚠️ عکسی پیدا نشد. یک عکس بفرست (یا «حذف»)."); self::route_texts($chat_id,$guid,'texts'); return; }
                GRB_GroupSettings::set($gc,'welcome_file_id',$fid);
                self::toast($chat_id,"✅ تصویر خوش‌آمد ذخیره شد.");
                self::route_texts($chat_id,$guid,'texts'); return;

            case 'purge':
                $n = (int) preg_replace('/\D+/','', self::fa2en($text));
                if ( $n <= 0 ) { self::send($chat_id,"⚠️ عددِ معتبر بفرست.",[self::nav_row()]); return; }
                $res = class_exists('GRB_GroupTools') ? GRB_GroupTools::purge($gc,$n,$guid) : '';
                self::send($chat_id, $res !== '' ? $res : "🧹 پاکسازی انجام شد.", [ self::nav_row() ]);
                return;

            case 'pin':
                $mid = trim( self::fa2en($text) );
                if ( $mid === '' ) { self::send($chat_id,"⚠️ شناسه‌ی پیام را بفرست.",[self::nav_row()]); return; }
                $res = class_exists('GRB_GroupTools') ? GRB_GroupTools::pin($gc,$mid) : '';
                self::send($chat_id, $res !== '' ? $res : "📌 پیام پین شد.", [ self::nav_row() ]);
                return;

            case 'autoreply_add':
                $p = array_map('trim', explode('=', $text, 2));
                if ( count($p) === 2 && $p[0] !== '' && $p[1] !== '' ) {
                    GRB_GroupTools::add_autoreply($gc,$p[0],$p[1]);
                    self::toast($chat_id,"✅ پاسخ خودکار ثبت شد.");
                } else self::toast($chat_id,"⚠️ فرمت درست نبود. «کلید = جواب».");
                self::route_ar($chat_id,$guid,'ar'); return;

            case 'autoreply_del':
                GRB_GroupTools::remove_autoreply($gc,$text);
                self::toast($chat_id,"✅ در صورت وجود، حذف شد.");
                self::route_ar($chat_id,$guid,'ar'); return;

            case 'kb_add':
                $p = array_map('trim', explode('=', $text, 2));
                if ( count($p) === 2 && $p[0] !== '' && $p[1] !== '' ) {
                    GRB_GroupBrain::kb_add($p[0],$p[1],'panel',$gc);
                    self::toast($chat_id,"✅ دانش افزوده شد.");
                } else self::toast($chat_id,"⚠️ فرمت درست نبود. «سؤال = جواب».");
                self::route_kb($chat_id,$guid,'kb'); return;

            case 'welcome_text':
                if ( $text === '' ) { self::toast($chat_id,"⚠️ متن خالی بود."); self::route_texts($chat_id,$guid,'texts'); return; }
                GRB_GroupSettings::set($gc,'welcome_text',$text);
                self::toast($chat_id,"✅ متن خوش‌آمد ذخیره شد.");
                self::route_texts($chat_id,$guid,'texts'); return;

            case 'leave_text':
                if ( $text === '' ) { self::toast($chat_id,"⚠️ متن خالی بود."); self::route_texts($chat_id,$guid,'texts'); return; }
                GRB_GroupSettings::set($gc,'leave_text',$text);
                self::toast($chat_id,"✅ متن خروج ذخیره شد.");
                self::route_texts($chat_id,$guid,'texts'); return;

            case 'rules_text':
                if ( $text === '' ) { self::toast($chat_id,"⚠️ متن خالی بود."); self::route_texts($chat_id,$guid,'texts'); return; }
                GRB_GroupTools::set_rules($gc,$text);
                self::toast($chat_id,"✅ قوانین ذخیره شد.");
                self::route_texts($chat_id,$guid,'texts'); return;

            case 'word_add':
                GRB_GroupAntiSpam::add_word($gc,$text);
                self::toast($chat_id,"✅ کلمه افزوده شد.");
                self::route_words($chat_id,$guid,'words'); return;

            case 'word_del':
                GRB_GroupAntiSpam::remove_word($gc,$text);
                self::toast($chat_id,"✅ در صورت وجود، حذف شد.");
                self::route_words($chat_id,$guid,'words'); return;

            case 'warn_limit':
            case 'warn_mute_minutes':
            case 'flood_count':
            case 'flood_seconds':
            case 'flood_mute_minutes':
            case 'dup_window':
                $n = (int) preg_replace('/\D+/','', self::fa2en($text));
                if ( $n < 0 ) $n = 0;
                GRB_GroupSettings::set($gc,$field,$n);
                self::toast($chat_id,"✅ مقدار روی {$n} تنظیم شد.");
                self::route_nums($chat_id,$guid,'nums'); return;

            case 'quiet':
                $res = GRB_GroupTools::set_quiet_hours($gc, self::fa2en($text));
                self::toast($chat_id, $res !== '' ? $res : "✅ ساعت سکوت تنظیم شد.");
                self::route_nums($chat_id,$guid,'nums'); return;

            case 'poll':
                $err = GRB_GroupEngage::create_poll($gc, $text);
                self::send($chat_id, $err !== '' ? $err : "✅ نظرسنجی در گروه ساخته شد.", [ self::nav_row() ]);
                return;

            case 'lotstart':
                $msg = GRB_GroupEngage::lottery_start($gc, $text);
                if ( trim($msg) !== '' ) GRB_API::send_message($gc,$msg);
                self::send($chat_id, "🎁 قرعه‌کشی با جایزه‌ی «{$text}» در گروه شروع شد.", [ self::nav_row() ]);
                return;

            case 'role_add_admin':
            case 'role_add_owner':
            case 'role_del_admin':
            case 'role_del_owner':
                if ( ! GRB_GroupManage::is_owner($g,$guid) ) { self::send($chat_id,"⛔️ فقط مالک.",[self::nav_row()]); return; }
                $target = GRB_GroupManage::resolve_target_guid($text);
                $role   = ( strpos($field,'owner') !== false ) ? 'owner' : 'admin';
                if ( $target === '' ) { self::toast($chat_id,"⚠️ کاربر پیدا نشد."); self::route_roles($chat_id,$guid,'roles'); return; }
                if ( strpos($field,'add') !== false ) {
                    GRB_GroupManage::panel_grant_role($gc,$target,$role);
                    self::toast($chat_id,"✅ نقشِ ".($role==='owner'?'مالک':'ادمین')." اعطا شد.");
                } else {
                    GRB_GroupManage::panel_revoke_role($gc,$target,$role);
                    self::toast($chat_id,"✅ نقش حذف شد.");
                }
                self::route_roles($chat_id,$guid,'roles'); return;

            case 'import':
                $ok = GRB_GroupSettings::import($gc, $text);
                self::send($chat_id, $ok ? "✅ تنظیمات بازیابی شد." : "❌ کدِ پشتیبان نامعتبر بود.", [ self::nav_row() ]);
                return;

            case 'copy':
                $dest = trim( self::fa2en($text) );
                $dg = GRB_GroupManage::get_group($dest);
                if ( ! $dg || ! GRB_GroupManage::is_admin_or_owner($dg,$guid) ) {
                    self::send($chat_id,"⛔️ گروهِ مقصد پیدا نشد یا مدیرش نیستی.",[ self::nav_row() ]); return;
                }
                $ok = GRB_GroupSettings::copy_to($gc,$dest);
                self::send($chat_id, $ok ? "✅ تنظیمات به گروهِ مقصد کپی شد." : "❌ کپی ناموفق بود.", [ self::nav_row() ]);
                return;

            case 'cast':
                GRB_API::send_message($gc, $text);
                self::send($chat_id, "📣 پیام در گروه ارسال شد.", [ self::nav_row() ]);
                return;

            case 'ins_user':
                $target = GRB_GroupManage::resolve_target_guid($text);
                if ( $target === '' ) { self::toast($chat_id,"⚠️ کاربر پیدا نشد."); self::route_ins($chat_id,$guid,'ins'); return; }
                $rep = class_exists('GRB_GroupInsights') ? GRB_GroupInsights::user_report_text($gc,$target) : '';
                self::send($chat_id, $rep !== '' ? $rep : "گزارشی برای این کاربر یافت نشد.", [ [ self::btn('gp:ins','⬅️ تحلیل') ], self::nav_row() ]);
                return;

            case 'contest_hour':
                $n = (int) preg_replace('/\D+/','', self::fa2en($text));
                if ( $n < 0 ) $n = 0; if ( $n > 23 ) $n = 23;
                GRB_GroupSettings::set($gc,'contest_hour',$n);
                self::toast($chat_id,"✅ ساعتِ مسابقه روی {$n} تنظیم شد.");
                self::route_events($chat_id,$guid,'events'); return;

            case 'mission_msg_target':
            case 'mission_reward_xp':
            case 'slow_seconds':
            case 'guest_hours':
            case 'silence_threshold':
                $n = (int) preg_replace('/\D+/','', self::fa2en($text));
                if ( $n < 0 ) $n = 0;
                GRB_GroupSettings::set($gc,$field,$n);
                self::toast($chat_id,"✅ مقدار روی {$n} تنظیم شد.");
                self::route_events($chat_id,$guid,'events'); return;

            case 'contest_q_add':
                $parts = array_values( array_filter( array_map('trim', explode('|', $text) ), function($x){ return $x !== ''; } ) );
                if ( count($parts) < 3 ) {
                    self::toast($chat_id,"⚠️ حداقل یک سؤال و دو گزینه لازم است. «سؤال | گزینه۱ | گزینه۲».");
                    self::route_events($chat_id,$guid,'events'); return;
                }
                $cq = GRB_GroupSettings::get($gc,'contest_questions',[]);
                if ( ! is_array($cq) ) $cq = [];
                $cq[] = implode( ' | ', array_slice($parts,0,11) ); // سؤال + حداکثر ۱۰ گزینه، هم‌فرمت با بانکِ پیش‌فرض
                GRB_GroupSettings::set($gc,'contest_questions',$cq);
                self::toast($chat_id,"✅ سؤالِ مسابقه افزوده شد (مجموع: ".count($cq).").");
                self::route_events($chat_id,$guid,'events'); return;

            case 'invg_count':
                $n = (int) preg_replace('/\D+/','', self::fa2en($text));
                if ( $n < 1 ) $n = 1;
                GRB_GroupSettings::set($gc,'invite_gate_count',$n);
                self::toast($chat_id,"✅ دفعاتِ نمایش روی {$n} تنظیم شد.");
                self::route_invg($chat_id,$guid,'invg'); return;

            case 'invg_text':
                if ( in_array( $text, [ 'حذف','خالی','پاک' ], true ) ) {
                    GRB_GroupSettings::set($gc,'invite_gate_text','');
                    self::toast($chat_id,"✅ به متنِ پیش‌فرض بازگشت.");
                    self::route_invg($chat_id,$guid,'invg'); return;
                }
                GRB_GroupSettings::set($gc,'invite_gate_text',$text);
                self::toast($chat_id,"✅ متنِ سفارشی ذخیره شد.");
                self::route_invg($chat_id,$guid,'invg'); return;

            case 'invg_reset':
                $target = GRB_GroupManage::resolve_target_guid($text);
                if ( $target === '' ) { self::toast($chat_id,"⚠️ کاربر پیدا نشد."); self::route_invg($chat_id,$guid,'invg'); return; }
                if ( class_exists('GRB_GroupMembers') ) GRB_GroupMembers::set_invg_shown($gc,$target,0);
                self::toast($chat_id,"♻️ شمارنده‌ی کاربر صفر شد؛ پیام دوباره نمایش داده می‌شود.");
                self::route_invg($chat_id,$guid,'invg'); return;

            case 'fjoin_count':
                $n = (int) preg_replace('/\D+/','', self::fa2en($text));
                if ( $n < 1 ) $n = 1;
                GRB_GroupSettings::set($gc,'force_join_count',$n);
                self::toast($chat_id,"✅ دفعاتِ نمایش روی {$n} تنظیم شد.");
                self::route_fjoin($chat_id,$guid,'fjoin'); return;

            case 'fjoin_chan':
                if ( in_array( $text, [ 'حذف','خالی','پاک' ], true ) ) {
                    GRB_GroupSettings::set($gc,'force_join_channel','');
                    self::toast($chat_id,"✅ کانال حذف شد.");
                    self::route_fjoin($chat_id,$guid,'fjoin'); return;
                }
                GRB_GroupSettings::set($gc,'force_join_channel',$text);
                self::toast($chat_id,"✅ کانالِ عضویت ذخیره شد.");
                self::route_fjoin($chat_id,$guid,'fjoin'); return;

            case 'fjoin_text':
                if ( in_array( $text, [ 'حذف','خالی','پاک' ], true ) ) {
                    GRB_GroupSettings::set($gc,'force_join_text','');
                    self::toast($chat_id,"✅ به متنِ پیش‌فرض بازگشت.");
                    self::route_fjoin($chat_id,$guid,'fjoin'); return;
                }
                GRB_GroupSettings::set($gc,'force_join_text',$text);
                self::toast($chat_id,"✅ متنِ سفارشی ذخیره شد.");
                self::route_fjoin($chat_id,$guid,'fjoin'); return;

            case 'fjoin_reset':
                $target = GRB_GroupManage::resolve_target_guid($text);
                if ( $target === '' ) { self::toast($chat_id,"⚠️ کاربر پیدا نشد."); self::route_fjoin($chat_id,$guid,'fjoin'); return; }
                if ( class_exists('GRB_GroupMembers') ) GRB_GroupMembers::set_force_shown($gc,$target,0);
                self::toast($chat_id,"♻️ شمارنده‌ی کاربر صفر شد؛ پیام دوباره نمایش داده می‌شود.");
                self::route_fjoin($chat_id,$guid,'fjoin'); return;

            default:
                self::show_panel($chat_id,$guid);
                return;
        }
    }

    /* ───────────────────────── کمک‌متدها ───────────────────────── */

    private static function toast( string $chat_id, string $text ): void {
        GRB_API::send_message( $chat_id, $text );
    }

    private static function log( string $gc, string $guid, string $op, array $extra = [] ): void {
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $gc, 'admin_op', $guid, array_merge( [ 'op' => $op ], $extra ) );
        }
    }

    /** تبدیل ارقامِ فارسی/عربی به انگلیسی */
    /** راهنمای نشانه‌های قالب‌بندیِ سفارشی */
    private static function fmt_hint(): string {
        return "🎨 قالب‌بندی:\n«متن» = پررنگ\n(متن) = نقل‌قول\n[متن] = تک‌فاصله/مونو\n{آدرس|متن} = لینک‌دار";
    }

    private static function fa2en( string $s ): string {
        $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $en = ['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9'];
        return str_replace( $fa, $en, $s );
    }
}
