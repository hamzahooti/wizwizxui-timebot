<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupChat — موتور تشخیص الگوی پیام و تولید پاسخِ سرگرم‌کننده در گروه.
 *
 * بیش از ۱۵۰ الگوی فارسی (سرگرمی، فال، پیشنهاد، احساسات، بازی‌های حرفی و …)
 * را تشخیص می‌دهد و پاسخِ مناسب (تصادفی/طنز) می‌سازد. اگر هیچ الگویی مطابقت
 * نکند رشته‌ی خالی برمی‌گرداند تا جریان‌های بعدی (AI و …) ادامه پیدا کنند.
 *
 * فعال‌سازی per-group:  setting کلید 'smartchat_enabled' (پیش‌فرض ۰)
 * لحنِ طنز:             setting کلید 'smartchat_sass'    (پیش‌فرض ۱)
 */
class GRB_GroupChat {

    /* ───────────────────────── فعال/غیرفعال ───────────────────────── */

    public static function is_enabled( string $chat_id ): bool {
        return GRB_GroupSettings::is_on( $chat_id, 'smartchat_enabled' );
    }

    private static function sass_on( string $chat_id ): bool {
        // پیش‌فرض روشن
        return (int) GRB_GroupSettings::get( $chat_id, 'smartchat_sass', 1 ) === 1;
    }

    /* ───────────────────────── الگوهای سفارشیِ مدیر ───────────────────────── */

    const CP_KEY = 'grb_chat_patterns';   // option سراسری

    /** فهرستِ الگوهای سفارشیِ این گروه: [ ['kw'=>نرمال, 'raw'=>اصل, 'replies'=>[...]], ... ] */
    public static function get_custom( string $chat_id ): array {
        $v = get_option( self::CP_KEY, [] );
        return is_array( $v ) ? $v : [];
    }

    /**
     * افزودن/به‌روزرسانی یک الگو. کلیدواژه با تطبیقِ «شامل بودن» کار می‌کند
     * (حتی اگر متنِ اضافی قبل/بعدِ آن باشد). پاسخ‌ها چندتایی‌اند و یکی تصادفی ارسال می‌شود.
     */
    public static function add_custom( string $chat_id, string $keyword, string $replies_raw ): bool {
        $keyword = trim( $keyword );
        if ( $keyword === '' ) return false;
        $replies = self::parse_replies( $replies_raw );
        if ( ! $replies ) return false;

        $kw_n = self::norm( $keyword );
        if ( $kw_n === '' ) return false;

        $list  = self::get_custom( $chat_id );
        $found = false;
        foreach ( $list as &$row ) {
            if ( ( $row['kw'] ?? '' ) === $kw_n ) {
                $row['raw']     = $keyword;
                $row['replies'] = $replies;
                $found = true;
                break;
            }
        }
        unset( $row );
        if ( ! $found ) {
            $list[] = [ 'kw' => $kw_n, 'raw' => $keyword, 'replies' => $replies ];
        }
        if ( count( $list ) > 500 ) $list = array_slice( $list, -500 );

        update_option( self::CP_KEY, array_values( $list ) );
        return true;
    }

    public static function delete_custom( string $chat_id, int $index ): bool {
        $list = self::get_custom( $chat_id );
        if ( ! isset( $list[ $index ] ) ) return false;
        array_splice( $list, $index, 1 );
        update_option( self::CP_KEY, array_values( $list ) );
        return true;
    }

    /** تجزیه‌ی کادر پاسخ‌ها: هر خط یک پاسخ؛ اگر تک‌خطی بود، با «،» یا «,» جدا می‌شود */
    private static function parse_replies( string $raw ): array {
        $raw = trim( $raw );
        if ( $raw === '' ) return [];
        if ( preg_match( '/[\r\n]/', $raw ) ) {
            $parts = preg_split( '/[\r\n]+/u', $raw );
        } else {
            $parts = preg_split( '/[،,]/u', $raw );
        }
        $out = [];
        foreach ( (array) $parts as $p ) {
            $p = trim( (string) $p );
            if ( $p !== '' ) $out[] = mb_substr( $p, 0, 1000 );
        }
        return array_values( array_unique( $out ) );
    }

    /** تطبیقِ «شامل بودن» کلیدواژه در متنِ نرمال‌شده؛ یک پاسخ تصادفی برمی‌گرداند */
    private static function match_custom( string $chat_id, string $norm_text ): string {
        if ( $norm_text === '' ) return '';
        $list = self::get_custom( $chat_id );
        if ( ! $list ) return '';
        foreach ( $list as $row ) {
            $kw = (string) ( $row['kw'] ?? '' );
            if ( $kw === '' ) continue;
            if ( mb_strpos( $norm_text, $kw ) !== false ) {
                $replies = $row['replies'] ?? [];
                if ( is_array( $replies ) && $replies ) return self::pick( $replies );
            }
        }
        return '';
    }

    /** نسخه‌ی عمومیِ تطبیقِ الگوهای سفارشی (متنِ خام می‌گیرد) — برای استفاده در مسیرِ ریپلای/منشن */
    public static function match_custom_public( string $chat_id, string $raw ): string {
        return self::match_custom( $chat_id, self::norm( $raw ) );
    }

    /* ───────────────── سؤالات بی‌پاسخ (برای تعریفِ جواب از پنل) ───────────────── */

    const UNANS_KEY = 'grb_chat_unanswered'; // option سراسری

    /** ثبتِ پیامی که ربات (در ریپلای/منشن) جوابش را نمی‌دانست */
    public static function log_unanswered( string $chat_id, string $text ): void {
        $text = trim( $text );
        if ( $text === '' || mb_strlen( $text ) > 300 ) return;
        $tn = self::norm( $text );
        if ( $tn === '' || mb_strlen( $tn ) < 2 ) return;

        // اگر قبلاً به‌عنوان الگوی سفارشی تعریف شده، نیازی به ثبت نیست
        foreach ( self::get_custom( $chat_id ) as $row ) {
            $kw = (string) ( $row['kw'] ?? '' );
            if ( $kw !== '' && mb_strpos( $tn, $kw ) !== false ) return;
        }

        $list = self::get_unanswered( $chat_id );
        foreach ( $list as &$row ) {
            if ( ( $row['n'] ?? '' ) === $tn ) {
                $row['c'] = (int) ( $row['c'] ?? 1 ) + 1;
                $row['t'] = time();
                update_option( self::UNANS_KEY, array_values( $list ) );
                return;
            }
        }
        unset( $row );

        $list[] = [ 'q' => mb_substr( $text, 0, 300 ), 'n' => $tn, 'c' => 1, 't' => time() ];
        if ( count( $list ) > 200 ) $list = array_slice( $list, -200 );
        update_option( self::UNANS_KEY, array_values( $list ) );
    }

    public static function get_unanswered( string $chat_id ): array {
        $v = get_option( self::UNANS_KEY, [] );
        return is_array( $v ) ? $v : [];
    }

    public static function delete_unanswered( string $chat_id, int $index ): bool {
        $list = self::get_unanswered( $chat_id );
        if ( ! isset( $list[ $index ] ) ) return false;
        array_splice( $list, $index, 1 );
        update_option( self::UNANS_KEY, array_values( $list ) );
        return true;
    }

    /** حذفِ یک سؤالِ بی‌پاسخ بر اساس متنِ نرمال‌شده (هنگام تعریفِ پاسخ) */
    public static function resolve_unanswered( string $chat_id, string $raw ): void {
        $tn   = self::norm( $raw );
        $list = self::get_unanswered( $chat_id );
        $out  = [];
        foreach ( $list as $row ) {
            if ( ( $row['n'] ?? '' ) !== $tn ) $out[] = $row;
        }
        update_option( self::UNANS_KEY, array_values( $out ) );
    }

    public static function clear_unanswered( string $chat_id ): void {
        update_option( self::UNANS_KEY, [] );
    }

    /* ───────────────── انتخابِ یکی از دو گزینه («یا») ───────────────── */

    /** پاسخِ انتخابِ بین دو گزینه با لحنِ نظرشخصی (و گاهی «از هیچ‌کدام») */
    private static function either_answer( string $a, string $b ): string {
        $a = trim( $a );
        $b = trim( $b );
        if ( $a === '' || $b === '' ) return '';
        // گاهی هیچ‌کدام
        if ( random_int( 1, 5 ) === 1 ) {
            return self::pick( [ 'از هر دوتاش خوشم نمیاد! 😅', 'راستش هیچ‌کدوم 🤷', 'من که از هیچ‌کدوم خوشم نمیاد 😄' ] );
        }
        $choice = self::pick( [ $a, $b ] );
        return self::pick( [
            'به نظر من ' . $choice . ' 🤔',
            'من می‌گم ' . $choice . ' 😎',
            'به نظرم ' . $choice . ' بهتره 👍',
        ] );
    }

    /* ───────────────────────── ابزار ───────────────────────── */

    /** نرمال‌سازی متن فارسی (ارقام، ی/ک، فاصله‌ها، علائم) */
    private static function norm( string $s ): string {
        $s = mb_strtolower( trim( $s ) );
        if ( class_exists('GRB_GroupAntiSpam') ) {
            $s = GRB_GroupAntiSpam::normalize_digits( $s );
        }
        $s = strtr( $s, [ 'ي'=>'ی', 'ك'=>'ک', '‌'=>' ', 'أ'=>'ا', 'إ'=>'ا', 'ۀ'=>'ه' ] );
        $s = str_replace( [ '؟', '?', '!', '،', '.' ], [ '', '', '', '', '' ], $s );
        $s = preg_replace( '/\s+/u', ' ', $s );
        return trim( (string) $s );
    }

    private static function pick( array $a ): string {
        if ( ! $a ) return '';
        return (string) $a[ array_rand( $a ) ];
    }

    /** انتخاب موارد با حرفِ شروعِ مشخص از یک لیست */
    private static function by_letter( array $a, string $letter ): string {
        $letter = trim( $letter );
        if ( $letter === '' ) return self::pick( $a );
        $cand = [];
        foreach ( $a as $w ) {
            if ( mb_substr( $w, 0, 1 ) === $letter ) $cand[] = $w;
        }
        if ( $cand ) return self::pick( $cand );
        return '';
    }

    /* ───────────────────────── ورودی اصلی ───────────────────────── */

    /**
     * تلاش برای تطبیق الگو. در صورت موفقیت پاسخ (رشته)، وگرنه '' برمی‌گرداند.
     */
    public static function match( string $chat_id, string $raw ): string {
        $raw = trim( $raw );
        if ( $raw === '' ) return '';

        $t = self::norm( $raw );

        // ════════ الگوهای سفارشیِ مدیر (بالاترین اولویت، بدون محدودیت طول) ════════
        $cp = self::match_custom( $chat_id, $t );
        if ( $cp !== '' ) return $cp;

        // پیام‌های خیلی بلند معمولاً گفتگوی عادی‌اند، نه فرمانِ آماده‌ی سرگرمی
        if ( mb_strlen( $raw ) > 120 ) return '';

        $sass = self::sass_on( $chat_id );

        // ════════ اکوی «بگو …» : هرجا «بگو X» بیاید، همان X را بفرست ════════
        // مثال:  کاربر «بگو عشق منی»  →  ربات «عشق منی»
        if ( preg_match( '/(?:^|\s)بگو\s+(.+)$/su', $raw, $mm ) ) {
            $echo   = trim( (string) $mm[1] );
            $echo_n = self::norm( $echo );
            $skip   = [ 'دیگه', 'چیزی', 'یه چیزی', 'جوابمو', 'جوابمو بده' ];
            // برای جلوگیری از سوءاستفاده، لینک/یوزرنیم/منشن همگانی را اکو نکن
            $bad = preg_match( '~https?://|www\.|@\w|t\.me|join|\.(ir|com|net|org)\b~iu', $echo );
            if ( $echo !== '' && mb_strlen( $echo ) <= 100 && ! in_array( $echo_n, $skip, true ) && ! $bad ) {
                return $echo;
            }
        }

        // ════════ بازی‌های حرفی: «… با حرف x» ════════
        if ( preg_match( '/^(اسم پسر|اسم دختر|اسم|کشور|شهر|حیوان|غذا|رنگ|فیلم|بازی|خواننده) با حرف (\S+)/u', $t, $m ) ) {
            return self::letter_game( $m[1], $m[2] );
        }

        // ════════ شیر یا خط / سنگ کاغذ قیچی / حقیقت یا جرئت ════════
        if ( preg_match( '/^شیر یا خ(ط|ت)/u', $t ) ) {
            return self::pick( ['🦁 شیر اومد!','🪙 خط اومد!'] );
        }
        if ( preg_match( '/سنگ کاغذ قیچی/u', $t ) ) {
            return '✊✋✌️ من می‌زنم: ' . self::pick( ['سنگ ✊','کاغذ ✋','قیچی ✌️'] );
        }
        if ( preg_match( '/حقیقت یا ج(ر|ُر)ئت|حقیقت یا جرات/u', $t ) ) {
            return self::pick( ['🎯 حقیقت!','🔥 جرئت!'] );
        }
        if ( preg_match( '/^(جرئت|جرات) بده/u', $t ) ) return '🔥 جرئت: ' . self::pick( self::dares() );
        if ( preg_match( '/^حقیقت بده/u', $t ) )       return '🎯 حقیقت: ' . self::pick( self::truths() );

        // ════════ درصد / احتمال / شانس ════════
        if ( preg_match( '/^چند درصد (.+)/u', $t, $m ) ) {
            return '📊 به نظرم حدوداً ' . random_int(0,100) . '٪ احتمالش هست که «' . trim($m[1]) . '». ' . ( $sass ? self::sass_tag($chat_id) : '' );
        }
        if ( preg_match( '/^احتمال (.+)/u', $t, $m ) ) {
            return '🎲 احتمالش رو می‌زنم ' . random_int(0,100) . '٪ ' . self::pick(['ولی تضمینی نیست‌ها 😅','شاید بیشتر، شاید کمتر 🤷','به دلت ایمان داشته باش ✨']);
        }
        if ( preg_match( '/^شانس (.+)/u', $t, $m ) || preg_match( '/شانسم چطوره/u', $t ) ) {
            return '🍀 شانست رو می‌زنم ' . random_int(0,100) . '٪';
        }

        // ════════ زمان‌بینی: چه زمانی / چه موقع / کِی (با کسره) ════════
        // نکته: «کی» خالی مبهم است (هم «چه کسی» هم «چه وقتی») پس فقط
        // عبارت‌های صریحِ زمانی را زمان‌بینی می‌کنیم تا با «چه کسی» اشتباه نشود.
        if ( preg_match( '/^(چه زمانی|چه موقع|کِی) /u', $t ) ) {
            return '⏳ به گمونم ' . self::pick( ['همین امروز','فردا','همین هفته','هفته‌ی بعد','تا آخر ماه','یه روز که اصلاً انتظارشو نداری','وقتی که آماده باشی'] ) . '! ' . ( $sass ? self::sass_tag($chat_id) : '' );
        }

        // ════════ اعداد و موارد شانس ════════
        if ( preg_match( '/^(یه )?عدد( تصادفی| بگو| شانس( بده| ?م)?| شانسم)?$/u', $t ) || $t === 'عدد بگو' || preg_match('/^عدد شانس/u',$t) ) {
            return '🎰 عدد: ' . random_int(1,100);
        }
        if ( preg_match( '/رنگ شانس(م| بده)?/u', $t ) )  return '🎨 رنگ شانست: ' . self::pick( self::colors() );
        if ( preg_match( '/روز شانس(م| بده)?/u', $t ) )   return '📅 روز شانست: ' . self::pick( ['شنبه','یک‌شنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنج‌شنبه','جمعه'] );
        if ( preg_match( '/ماه شانس(م| بده)?/u', $t ) )   return '🗓️ ماه شانست: ' . self::pick( ['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'] );
        if ( preg_match( '/حیوان شانس(م| بده)?/u', $t ) ) return '🐾 حیوان شانست: ' . self::pick( self::animals() );

        // ════════ سرگرمی ثابت ════════
        if ( preg_match( '/^(جوک|لطیفه)( بگو| بده)?$/u', $t ) || preg_match('/^بخندونم$/u',$t) || preg_match('/یه تیکه بنداز/u',$t) ) {
            return '😂 ' . self::pick( self::jokes() );
        }
        if ( preg_match( '/^(معما|چیستان)( بگو| بده)?$/u', $t ) ) return '🧩 ' . self::pick( self::riddles() );
        if ( preg_match( '/(فکت|دانستنی)( بگو| بده)?|عجیب ترین فکت|باحال ترین فکت|یه چیز (جالب|عجیب) بگو|یه راز بگو|^راز بگو/u', $t ) ) {
            return '💡 ' . self::pick( self::facts() );
        }
        if ( preg_match( '/^شعر بگو/u', $t ) )    return '📜 ' . self::pick( self::poems() );
        if ( preg_match( '/^داستان بگو/u', $t ) ) return '📖 ' . self::pick( self::stories() );

        // ════════ فال و تعبیر ════════
        if ( preg_match( '/فال حافظ/u', $t ) ) {
            return "🌹 فال حافظ:\n" . self::pick( self::hafez() );
        }
        if ( preg_match( '/فال (بگیر|روزانه|عشق|ثروت|کار|تحصیل)|فالم رو بگیر|شانس امروزم/u', $t ) ) {
            return '🔮 ' . self::pick( self::fortunes() );
        }
        if ( preg_match( '/خواب(م)?( ?ر(و|ا))? تعبیر کن/u', $t ) ) {
            return '😴 خوابتو بگو ببینم… ولی یادت باشه تعبیرِ من فقط برای سرگرمیه! ' . self::pick(['شاید نشونه‌ی یه خبر خوبه ✨','معمولاً یعنی ذهنت شلوغه 🌀','به دلت بد راه نده 🙂']);
        }

        // ════════ عشق ════════
        if ( preg_match( '/(دوستم داره|عاشقمه|ازم خوشش میاد|بهم فکر میکنه|بهم فکر می کنه)\??$/u', $t ) ) {
            return self::pick( ['💖 آره معلومه که دوستت داره!','🤔 شایدم… دلش پیشته ولی روش نمیشه بگه.','💔 راستشو بخوای الان حواسش یه جای دیگه‌ست.','✨ صددرصد! فقط منتظر یه قدم از طرف توئه.','🙈 نمی‌دونم والا، از خودش بپرس راحت‌تری!'] );
        }
        if ( preg_match( '/برمیگرده\??$|برمی گرده\??$/u', $t ) ) {
            return self::pick( ['🔙 آره، فقط کمی صبر کن.','🚪 به احتمال زیاد نه؛ بهتره به خودت برسی.','🤞 اگه قسمت باشه، برمی‌گرده.'] );
        }

        // ════════ «جواب بده» و درخواست‌های خالی (طنز) ════════
        if ( preg_match( '/^(جواب بده|جوابمو بده|جوابمو بده|یه چیزی بگو|چیزی بگو|حرف بزن|بگو دیگه|یه حرفی بزن)$/u', $t ) ) {
            return self::sass($chat_id);
        }

        // ════════ تصمیم‌گیری بله/خیر ════════
        if ( preg_match( '/^آیا /u', $t )
          || preg_match( '/(موافقی|قبول داری|درست میگم|ارزش داره|ارزشش رو داره)\??$/u', $t )
          || preg_match( '/(بخرم|نصب کنم|دانلود کنم|شروع کنم|ادامه بدم|ولش کنم|رو بگیرم|رو انتخاب کنم) ?(یا نه)?\??$/u', $t )
          || preg_match( '/.+ (خوبه|بده|ارزشش رو داره|رو بگیرم|پیشنهاد میدی|توصیه میکنی)\??$/u', $t ) ) {
            $ans = self::pick( ['✅ آره، برو که رفتیم!','❌ نه، بی‌خیالش شو.','🤷 بستگی داره… ولی دلت چی می‌گه؟','👍 آره ارزششو داره.','👎 به نظرم وقتتو نذار روش.','🟡 شاید! یه‌کم بیشتر فکر کن.'] );
            if ( $sass && random_int(1,3) === 1 ) $ans .= ' ' . self::sass_tag($chat_id);
            return trim( $ans );
        }

        // ════════ مقایسه و رتبه‌بندی ════════
        if ( preg_match( '/^کدوم بهتره (.+?) یا (.+)/u', $t, $m )
          || preg_match( '/^بین (.+?) و (.+?) کدوم/u', $t, $m ) ) {
            return '⚖️ من می‌گم «' . trim($m[ random_int(1,2) ]) . '» بهتره. ' . self::pick(['ولی سلیقه‌ایه ها 😎','به نیازت بستگی داره.','تجربه‌ی خودت مهم‌تره!']);
        }
        if ( preg_match( '/^فرق بین (.+?) و (.+)/u', $t, $m ) || preg_match( '/^شباهت (.+?) و (.+)/u', $t, $m ) ) {
            return '🔍 برای مقایسه‌ی دقیقِ «' . trim($m[1]) . '» و «' . trim($m[2]) . '» جمله‌ت رو با یه ⭐ آخرش بفرست تا کامل برات تحلیلش کنم.';
        }
        if ( preg_match( '/^بین (.+?) و (.+)/u', $t, $m ) ) {
            return self::either_answer( $m[1], $m[2] );
        }
        if ( preg_match( '/^مزیت (.+?) نسبت به (.+)/u', $t, $m ) ) {
            return '➕ «' . trim($m[1]) . '» معمولاً از نظر سرعت/راحتی جلوتره؛ ولی برای جزئیات جمله رو با ⭐ بفرست.';
        }
        if ( preg_match( '/^(بهترین (۵|5|۱۰|10)|تاپ) (.+)/u', $t, $m ) ) {
            return '🏆 برای فهرستِ «بهترین‌های ' . trim($m[3]) . '» جمله‌ت رو با یه ⭐ آخرش بفرست تا کاملش کنم.';
        }

        // ════════ «x یا y» عمومی (آخرین اولویتِ یا) ════════
        if ( preg_match( '/^(.{1,40}) یا (.{1,40})$/u', $t, $m ) ) {
            $a = trim($m[1]); $b = trim($m[2]);
            if ( $a !== '' && $b !== '' && $b !== 'نه' ) {
                return self::either_answer( $a, $b );
            }
        }

        // ════════ پیشنهادها: «چی …؟» ════════
        if ( preg_match( '/چی بخورم/u', $t ) )   return '🍽️ پیشنهادم: ' . self::pick( self::foods() );
        if ( preg_match( '/چی بپوشم/u', $t ) )   return '👕 بپوش: ' . self::pick( self::clothes() );
        if ( preg_match( '/کجا برم/u', $t ) )    return '🧭 برو: ' . self::pick( self::places() );
        if ( preg_match( '/چی ببینم/u', $t ) )   return '🎬 ببین: ' . self::pick( array_merge(self::movies(), self::series()) );
        if ( preg_match( '/چی بازی کنم/u', $t ) )return '🎮 بازی کن: ' . self::pick( self::games() );
        if ( preg_match( '/چی گوش کنم/u', $t ) ) return '🎧 گوش بده: ' . self::pick( self::music() );
        if ( preg_match( '/چی یاد بگیرم/u', $t ) )return '📚 یاد بگیر: ' . self::pick( self::skills() );
        if ( preg_match( '/چی کار کنم|چیکار کنم/u', $t ) ) return '🤔 پیشنهادم: ' . self::pick( ['یه قدم بزن و فکراتو جمع کن','یه فیلم خوب ببین','به یه دوست قدیمی زنگ بزن','یه مهارت جدید شروع کن','یه چای بخور و استراحت کن'] );

        // ════════ معرفی‌ها ════════
        if ( preg_match( '/فیلم ترسناک معرفی/u', $t ) ) return '👻 ' . self::pick( self::movies_horror() );
        if ( preg_match( '/فیلم کمدی معرفی/u', $t ) )   return '😆 ' . self::pick( self::movies_comedy() );
        if ( preg_match( '/(فیلم) معرفی کن/u', $t ) )    return '🎬 ' . self::pick( self::movies() );
        if ( preg_match( '/(سریال) معرفی کن/u', $t ) )   return '📺 ' . self::pick( self::series() );
        if ( preg_match( '/(انیمه) معرفی کن/u', $t ) )   return '🌸 ' . self::pick( self::anime() );
        if ( preg_match( '/(آهنگ|موزیک|موسیقی) معرفی کن/u', $t ) ) return '🎵 ' . self::pick( self::music() );
        if ( preg_match( '/(کتاب) معرفی کن/u', $t ) )    return '📚 ' . self::pick( self::books() );
        if ( preg_match( '/(بازی) معرفی کن/u', $t ) )    return '🎮 ' . self::pick( self::games() );
        if ( preg_match( '/(سایت|وبسایت) معرفی کن/u', $t ) ) return '🌐 ' . self::pick( self::sites() );
        if ( preg_match( '/(اپلیکیشن|برنامه|اپ) معرفی کن/u', $t ) ) return '📱 ' . self::pick( self::apps() );

        // ════════ تولیدکننده‌ها ════════
        if ( preg_match( '/^اسم پسر/u', $t ) )  return '👦 ' . self::pick( self::names_boy() );
        if ( preg_match( '/^اسم دختر/u', $t ) ) return '👧 ' . self::pick( self::names_girl() );
        if ( preg_match( '/^اسم بگو|^اسم$/u', $t ) ) return '🔤 ' . self::pick( array_merge(self::names_boy(), self::names_girl()) );
        if ( preg_match( '/(اسم مستعار|لقب) بده/u', $t ) ) return '🏷️ لقبت: ' . self::pick( self::nicknames() );
        if ( preg_match( '/^رنگ بگو/u', $t ) )   return '🎨 ' . self::pick( self::colors() );
        if ( preg_match( '/^کشور بگو/u', $t ) )  return '🌍 ' . self::pick( self::countries() );
        if ( preg_match( '/^شهر بگو/u', $t ) )   return '🏙️ ' . self::pick( self::cities() );
        if ( preg_match( '/^حیوان بگو/u', $t ) ) return '🐾 ' . self::pick( self::animals() );
        if ( preg_match( '/اسم گروه بده/u', $t ) )   return '👥 اسم گروه: ' . self::pick( self::group_names() );
        if ( preg_match( '/اسم کانال بده/u', $t ) )  return '📢 اسم کانال: ' . self::pick( self::channel_names() );
        if ( preg_match( '/(اسم کاربری|یوزرنیم) بده/u', $t ) ) return '🆔 پیشنهاد: @' . self::pick( self::usernames() );
        if ( preg_match( '/رمز بساز/u', $t ) )   return '🔐 رمز پیشنهادی: ' . self::gen_password();
        if ( preg_match( '/کد بساز/u', $t ) )    return '🔢 کد: ' . random_int(100000,999999);

        // ════════ متن‌ساز ════════
        if ( preg_match( '/(انگیزه|انرژی) بده|جمله انگیزشی/u', $t ) ) return '💪 ' . self::pick( self::motivation() );
        if ( preg_match( '/یه جمله قشنگ بگو|نقل قول( بگو)?/u', $t ) ) return '✨ ' . self::pick( self::quotes() );
        if ( preg_match( '/جمله عاشقانه/u', $t ) ) return '❤️ ' . self::pick( self::love_lines() );
        if ( preg_match( '/جمله غمگین/u', $t ) )   return '🥀 ' . self::pick( self::sad_lines() );
        if ( preg_match( '/کپشن بده/u', $t ) )     return '📝 ' . self::pick( self::captions() );
        if ( preg_match( '/بیو بده/u', $t ) )      return '🪪 ' . self::pick( self::bios() );
        if ( preg_match( '/استات(و|ُ)س بده/u', $t ) ) return '💬 ' . self::pick( self::captions() );

        // ════════ احساسات و همدلی ════════
        if ( preg_match( '/^(من )?(ناراحتم|دلم گرفته)/u', $t ) ) return '🫂 ' . self::pick( ['آروم باش، این روزا هم می‌گذره.','من اینجام؛ اگه دوست داری حرف بزن.','یه نفس عمیق بکش، همه‌چی درست میشه.'] );
        if ( preg_match( '/^(من )?خوشحالم/u', $t ) )            return '🎉 ' . self::pick( ['آخ‌جوون! انرژیت قشنگه ✨','ایول! همینطوری بمون 😍','خوشحالیت مبارک!'] );
        if ( preg_match( '/^(من )?عصبانیم/u', $t ) )            return '😮‍💨 ' . self::pick( ['یه لیوان آب بخور و چند تا نفس عمیق بکش.','بذار کمی بگذره، تصمیم تو عصبانیت خوب نیست.','حقته آروم شی؛ یه قدم بزن.'] );
        if ( preg_match( '/^(من )?(خستم|خسته ام)/u', $t ) )     return '😴 ' . self::pick( ['یه استراحت کوتاه بهت میاد.','کارارو زمین بذار، فردا هم روز خداست.','یه چای بخور و چند دقیقه چشماتو ببند.'] );
        if ( preg_match( '/^(من )?استرس دارم/u', $t ) )         return '🧘 ' . self::pick( ['نفس ۴ ثانیه بگیر، ۴ ثانیه نگه‌دار، ۴ ثانیه بده بیرون.','تو از پسش برمیای، یه قدم یه قدم.','بدترین حالت رو بنویس؛ معمولاً اونقدرام ترسناک نیست.'] );
        if ( preg_match( '/^میترسم|^می ترسم/u', $t ) )          return '🤍 ' . self::pick( ['ترس طبیعیه؛ ولی تو قوی‌تری.','کنارتم، باهم رد می‌شیم ازش.'] );
        if ( preg_match( '/^تنهام|^تنها ام/u', $t ) )           return '🫂 من که هستم! بیا یه گپ بزنیم. دوست داری جوک بگم یا فال بگیرم؟';
        if ( preg_match( '/^(خوابم میاد)/u', $t ) )             return '😴 برو یه چرت بزن، دنیا همینجا منتظرته!';
        if ( preg_match( '/بیدارم کن/u', $t ) )                 return '⚡ پاشو پاشو! امروز کلی کار خوب منتظرته 🚀';
        if ( preg_match( '/گرسنمه|گرسنه ام/u', $t ) )           return '🍔 یه چیز خوشمزه بزن! پیشنهادم: ' . self::pick( self::foods() );
        if ( preg_match( '/تشنمه|تشنه ام/u', $t ) )             return '💧 یه لیوان آب بخور، بدنت لازمش داره!';
        if ( preg_match( '/هوا گرمه/u', $t ) )                  return '🥵 آب خنک بخور و کم‌تر بیرون برو.';
        if ( preg_match( '/هوا سرده/u', $t ) )                  return '🧣 لباس گرم بپوش و یه چای داغ بزن!';
        if ( preg_match( '/(حوصله ندارم|بی حوصله ام|سرگرمم کن|بخندون|سوپرایزم کن)/u', $t ) ) {
            return self::pick( ['🎲 بیا بازی کنیم! بنویس «سنگ کاغذ قیچی».','😂 ' . self::pick(self::jokes()),'🧩 ' . self::pick(self::riddles()),'💡 ' . self::pick(self::facts())] );
        }

        // ════════ دعا/آرزو ════════
        if ( preg_match( '/(دعا کن|برام آرزو کن)/u', $t ) ) return '🤲 ' . self::pick( ['امیدوارم هرچی می‌خوای بهش برسی 🌟','الهی همیشه دلت شاد و جیبت پُر باشه 😄','آرزو می‌کنم بهترین اتفاق‌ها برات بیفته ✨'] );
        if ( preg_match( '/موفق میشم|موفق می شم/u', $t ) )  return '🌟 ' . self::pick( ['آره! فقط ادامه بده.','صددرصد، تلاشت جواب می‌ده.','شک نکن، تو ساخته‌شدی برای این!'] );
        if ( preg_match( '/امروز چطوره|فردام چطوره|این هفته چطوره/u', $t ) ) {
            return '🔮 ' . self::pick( ['روز خوبی در انتظارته!','یه‌کم شلوغه ولی نتیجه‌بخش.','عالی می‌گذره اگه لبخند بزنی 😊'] );
        }

        // ════════ نظر/حدس/انتخاب ════════
        if ( preg_match( '/^نظر(ت)? (بده )?درباره (.+)/u', $t, $m ) || preg_match( '/^نظرت (درباره|راجع به) (.+)/u', $t, $m ) ) {
            return '🗣️ راجع به «' . trim(end($m)) . '» نظرم اینه که جالبه؛ برای تحلیلِ دقیق‌تر جمله‌ت رو با ⭐ بفرست.';
        }
        if ( preg_match( '/(نظرت چیه|به نظرت|تو چی فکر میکنی|تو چی فکر می کنی)\??$/u', $t ) ) {
            return self::pick( ['🤔 به نظرم ارزش امتحان کردن داره.','😎 من که می‌گم برو جلو.','🧐 بستگی به هدفت داره؛ بیشتر برام بگو.'] );
        }
        if ( preg_match( '/حدس بزن چند سالمه/u', $t ) )   return '🎂 می‌گم حدوداً ' . random_int(15,40) . ' سالته!';
        if ( preg_match( '/حدس بزن اهل کجام/u', $t ) )    return '📍 حدسم: ' . self::pick( self::cities() );
        if ( preg_match( '/حدس بزن چی فکر میکنم|حدس بزن چی فکر می کنم/u', $t ) ) return '🧠 داری به یه چیزِ خوشمزه فکر می‌کنی، نه؟ 😏';
        if ( preg_match( '/^حدس بزن/u', $t ) )            return '🎯 حدسم اینه: ' . self::pick( ['آره','نه','شاید','حتماً','بعید می‌دونم'] );
        if ( preg_match( '/(انتخاب کن|تصمیم بگیر|کمکم کن انتخاب کنم)/u', $t ) ) {
            return '🤔 اگه گزینه‌هاتو با «یا» بنویسی (مثل: این یا اون) برات یکی‌شو انتخاب می‌کنم!';
        }

        // ════════ بازی/گفتگو ════════
        if ( preg_match( '/(بازی کنیم|یه بازی شروع کن|گفتگو کنیم)/u', $t ) ) {
            return '🎮 بیا شروع کنیم! بنویس «سنگ کاغذ قیچی» یا «حقیقت یا جرئت».';
        }
        if ( preg_match( '/(یه )?سوال (بپرس|سخت بپرس|آسون بپرس)/u', $t ) ) {
            return '❓ ' . self::pick( self::questions() );
        }
        if ( preg_match( '/(چالش بده|^چالش$)/u', $t ) ) return '🏁 چالش: ' . self::pick( self::dares() );

        // ════════ شوخی/روست ════════
        if ( preg_match( '/(مسخره ام کن|مسخرم کن|روست کن|روستم کن)/u', $t ) ) {
            return self::pick( self::roasts() );
        }

        // ════════ سلام/خداحافظی/تشکر ════════
        if ( preg_match( '/^(سلام|های|درود|سلام علیکم)\b/u', $t ) ) {
            return self::pick( ['سلام به روی ماهت! 🌹 چه کمکی ازم برمیاد؟','درود! 😊 خوش اومدی.','سلام سلام! چطوری؟ 👋'] );
        }
        if ( preg_match( '/^(خوبی|چطوری|چه خبر|چطوری\?)/u', $t ) ) {
            return self::pick( ['من که عالی‌ام، ممنون! تو چطوری؟ 😄','مثل همیشه سرحال و آماده‌ی خدمت! 🤖','خبرا دست شماست! 😎 چه کمکی بکنم؟'] );
        }
        if ( preg_match( '/^(خداحافظ|خدافظ|بای|فعلا|فعلاً)\b/u', $t ) ) {
            return self::pick( ['خداحافظ! مراقب خودت باش 🌹','فعلاً! هر وقت خواستی برگرد 😊','بای بای! روز خوبی داشته باشی 👋'] );
        }
        if ( preg_match( '/^شب بخیر/u', $t ) ) return '🌙 شب خوش! خوابای رنگی ببینی ✨';
        if ( preg_match( '/^صبح بخیر/u', $t ) ) return '☀️ صبحت بخیر! یه روز عالی در انتظارته 🌼';
        if ( preg_match( '/^(ممنون|مرسی|تشکر|دمت گرم|مرسیی)\b/u', $t ) ) {
            return self::pick( ['خواهش می‌کنم! 🌹','قابلتو نداشت 😊','همیشه در خدمتم! 🤖'] );
        }
        if ( preg_match( '/^خواهش میکنم|^خواهش می کنم/u', $t ) ) return 'لطف داری! 😄';

        // ════════ کمک ════════
        if ( preg_match( '/^(کمک|راهنما|help)$/u', $t ) ) {
            return self::help_text();
        }

        return '';
    }

    /* ───────────────────────── لحنِ طنز ───────────────────────── */

    private static function sass( string $chat_id ): string {
        if ( ! self::sass_on( $chat_id ) ) {
            return 'بله؟ 🙂 چه کمکی ازم برمیاد؟';
        }
        return self::pick( self::sass_lines() );
    }

    private static function sass_tag( string $chat_id ): string {
        if ( ! self::sass_on( $chat_id ) ) return '';
        return self::pick( [ '😏', '😄', '😎', 'ولی جدی نگیرها 😅', 'شایدم برعکس 🤷', 'به دلت ایمان داشته باش ✨', '😂' ] );
    }

    private static function sass_lines(): array {
        return [
            'هان؟ چی می‌خوای بگم آخه 😑',
            'بله بفرما، در خدمتم… ولی یه‌کم تعارف کن 😏',
            'خسته شدم از بس جواب دادم، بذار یه نفسی بکشم 😩',
            'ولکن بابا، حوصله ندارم الان 🥱',
            'چی بگم والا، خودتم می‌دونی جوابو 🤷',
            'بیا برو حوصله‌ی کص‌شعر ندارم 😂',
            'باز تو شروع کردی؟ 😆 خب بپرس دیگه!',
            'منتظر یه سؤالِ درست‌وحسابی‌ام، این چی بود؟ 🧐',
            'جانم؟ گوشام تیزه، فقط واضح‌تر بگو 👂',
        ];
    }

    /* ───────────────────────── بازی حرفی ───────────────────────── */

    private static function letter_game( string $cat, string $letter ): string {
        $letter = mb_substr( trim( $letter ), 0, 1 );
        switch ( $cat ) {
            case 'اسم پسر': $pool = self::names_boy();  $emo='👦'; break;
            case 'اسم دختر':$pool = self::names_girl(); $emo='👧'; break;
            case 'اسم':     $pool = array_merge(self::names_boy(),self::names_girl()); $emo='🔤'; break;
            case 'کشور':    $pool = self::countries();  $emo='🌍'; break;
            case 'شهر':     $pool = self::cities();     $emo='🏙️'; break;
            case 'حیوان':   $pool = self::animals();    $emo='🐾'; break;
            case 'غذا':     $pool = self::foods();      $emo='🍽️'; break;
            case 'رنگ':     $pool = self::colors();     $emo='🎨'; break;
            case 'فیلم':    $pool = self::movies();     $emo='🎬'; break;
            case 'بازی':    $pool = self::games();      $emo='🎮'; break;
            case 'خواننده': $pool = self::singers();    $emo='🎤'; break;
            default:        $pool = []; $emo='🔤';
        }
        $hit = self::by_letter( $pool, $letter );
        if ( $hit !== '' ) return "{$emo} با حرف «{$letter}»: {$hit}";
        return "🤔 با حرف «{$letter}» چیزی به ذهنم نرسید، تو بگو یاد بگیرم!";
    }

    /* ───────────────────────── داده‌ها ───────────────────────── */

    private static function names_boy(): array { return ['علی','محمد','رضا','امیر','حسین','مهدی','سینا','آرش','کاوه','بهنام','پارسا','سامان','نیما','کیان','بردیا','هومن','فرزاد','شایان','آرمان','دانیال']; }
    private static function names_girl(): array { return ['زهرا','فاطمه','مریم','سارا','نگار','الهام','نازنین','ترانه','رویا','شیما','پریسا','مینا','یاسمن','هانیه','کیمیا','بهار','ستاره','گلناز','آیدا','دریا']; }
    private static function nicknames(): array { return ['پلنگ صورتی','قهرمان','کاپیتان','استاد','شوالیه','افسانه','بادیگارد','نابغه','شاه‌دزد','جادوگر']; }
    private static function colors(): array { return ['قرمز','آبی','سبز','زرد','بنفش','نارنجی','صورتی','مشکی','سفید','طلایی','فیروزه‌ای','سرمه‌ای','یشمی','کرم']; }
    private static function countries(): array { return ['ایران','آلمان','فرانسه','ژاپن','کانادا','برزیل','استرالیا','ترکیه','ایتالیا','سوئد','نروژ','هند','چین','مصر','اسپانیا','کره جنوبی']; }
    private static function cities(): array { return ['تهران','اصفهان','شیراز','مشهد','تبریز','یزد','کرمان','رشت','اهواز','کرج','قم','همدان','ساری','بندرعباس','زنجان']; }
    private static function animals(): array { return ['شیر','ببر','پلنگ','گرگ','روباه','خرس','فیل','زرافه','پنگوئن','دلفین','عقاب','جغد','گربه','سگ','اسب','آهو','کانگورو']; }
    private static function foods(): array { return ['قورمه‌سبزی','قیمه','کباب کوبیده','جوجه‌کباب','زرشک‌پلو با مرغ','میرزاقاسمی','کشک بادمجان','پیتزا','لازانیا','همبرگر','سوشی','فلافل','عدس‌پلو','باقالی‌پلو','ماکارونی']; }
    private static function clothes(): array { return ['یه تیشرت ساده با شلوار جین','هودی راحت','پیراهن رسمی','لباس اسپرت روشن','یه ست تیره و شیک','مانتو با شال هم‌رنگ']; }
    private static function places(): array { return ['پارک نزدیک خونه','کافه‌ی دنج','کتابخونه','کوه و طبیعت','سینما','یه رستوران جدید','بازار محلی','کنار دریا یا رودخونه']; }
    private static function singers(): array { return ['محسن یگانه','رضا صادقی','ابی','گوگوش','سیروان','هایده','معین','شادمهر','بنیامین','زانیار']; }

    private static function group_names(): array { return ['دورهمی رفقا 🤝','جمع باحالا 😎','کلوپ شبانه 🌙','خانواده‌ی گرم ❤️','اتاق فکر 🧠','گپ بی‌انتها 💬']; }
    private static function channel_names(): array { return ['دنیای فناوری 💻','نکته‌های طلایی ✨','کافه کتاب 📚','اخبار داغ 🔥','آرامش ذهن 🧘','سرگرمی بی‌نهایت 🎉']; }
    private static function usernames(): array { return ['nightowl','blue_sky','silent_storm','code_master','star_hunter','golden_eagle','pixel_wave','lone_wolf']; }

    private static function jokes(): array {
        return [
            'به یارو میگن چرا آروم رانندگی می‌کنی؟ میگه بنزین گرونه، می‌ترسم زود تموم شه!',
            'معلم: جمع دو و دو چنده؟ شاگرد: همون چهارتایی که دیروز گفتید، عوض که نشده!',
            'به دوستم گفتم بریم ورزش؛ گفت باشه فردا. سه ساله که فرداست!',
            'دکتر گفت روزی سه لیتر آب بخور؛ حالا مثل ماهی شدم فقط شنا بلد نیستم!',
            'رفتم وام بگیرم، ضامن خواستن؛ ضامنم اومد اونم وام خواست!',
        ];
    }
    private static function riddles(): array {
        return [
            'آن چیست که هرچه بیشتر برداری بزرگ‌تر می‌شود؟ (پاسخ: چاله)',
            'چه چیزی پر از سوراخ است ولی آب نگه می‌دارد؟ (پاسخ: اسفنج)',
            'چه چیزی همیشه جلوی توست ولی دیده نمی‌شود؟ (پاسخ: آینده)',
            'چه چیزی هرچه بیشتر بخوری گرسنه‌تر می‌شوی؟ (پاسخ: حرص!)',
            'چیزی که می‌شکنی بدون آنکه لمسش کنی؟ (پاسخ: قول)',
        ];
    }
    private static function facts(): array {
        return [
            'عسل تنها غذایی است که خراب نمی‌شود؛ عسلِ ۳۰۰۰ ساله هم خوراکی است!',
            'قلب میگو در سرش قرار دارد.',
            'هشت‌پا سه قلب دارد.',
            'موزها از نظر گیاه‌شناسی نوعی توت محسوب می‌شوند.',
            'نور خورشید حدود ۸ دقیقه طول می‌کشد تا به زمین برسد.',
            'زنبورها می‌توانند چهره‌ی انسان‌ها را تشخیص دهند.',
        ];
    }
    private static function poems(): array {
        // ابیات کلاسیک (مالکیت عمومی)
        return [
            'بنی‌آدم اعضای یک پیکرند / که در آفرینش ز یک گوهرند — سعدی',
            'توانا بود هر که دانا بود / ز دانش دل پیر برنا بود — فردوسی',
            'مزن بر سرِ ناتوان دستِ زور / که روزی به پایش درافتی چو مور — سعدی',
            'هر که در این بزم مقرب‌تر است / جامِ بلا بیشترش می‌دهند — عطار',
        ];
    }
    private static function hafez(): array {
        // ابیاتِ حافظ (مالکیت عمومی)
        return [
            'الا یا ایها الساقی ادر کأساً و ناولها 🍷\nتفسیر: گشایش و خبرِ خوش در راه است؛ صبور باش.',
            'رسید مژده که ایام غم نخواهد ماند ✨\nتفسیر: روزهای سخت تمام می‌شود، امید داشته باش.',
            'یوسف گم‌گشته بازآید به کنعان غم مخور 🌙\nتفسیر: آنچه از دست رفته بازمی‌گردد؛ ناامید نشو.',
            'دلا مَنال ز بیداد و جور یار که یار 🌹\nتفسیر: کمی صبر، نتیجه‌ی خوبی در انتظارت است.',
        ];
    }
    private static function stories(): array {
        return [
            'روزی روباهی به خوشه‌ی انگوری رسید که دستش به آن نمی‌رسید. هرچه پرید نشد؛ آخر گفت «اصلاً ترش است!» و رفت. نتیجه: گاهی برای آرامشِ خودمان چیزی را که نداریم کوچک می‌کنیم.',
            'مورچه‌ای تمام تابستان غذا ذخیره کرد و زنجره تمام تابستان آواز خواند. زمستان که رسید، مورچه گرم و سیر بود. نتیجه: امروزِ کوچک، فردای بزرگ می‌سازد.',
            'پادشاهی از خواب آشفته‌ای ترسید؛ خردمندی گفت «این نیز بگذرد». همان جمله بعدها در روزِ شادی هم آرامش‌بخشش شد. نتیجه: هیچ حالی ماندگار نیست.',
        ];
    }
    private static function fortunes(): array {
        return [
            'امروز روزِ شروعِ یه کارِ خوبه؛ تعللش نکن!',
            'یه خبرِ خوش از راه دور بهت می‌رسه.',
            'بختت بازه، فقط باید یه قدم برداری.',
            'یه آشناییِ تازه در انتظارته.',
            'پولی که منتظرش بودی نزدیکه؛ صبور باش.',
            'دلت می‌خواد یه تغییر بدی؛ همین حالا وقتشه.',
        ];
    }
    private static function motivation(): array {
        return [
            'هر روزِ سخت، تو رو به یه نسخه‌ی قوی‌تر از خودت نزدیک‌تر می‌کنه.',
            'شروع کن، حتی اگه ناقص؛ ادامه‌ش راه رو نشونت می‌ده.',
            'تنها رقیبِ واقعیت، دیروزِ خودته.',
            'تو از چیزی که فکر می‌کنی قوی‌تری.',
            'موفقیت جمعِ تلاش‌های کوچیکِ تکرارشده‌ست.',
        ];
    }
    private static function quotes(): array {
        return [
            'بزرگ‌ترین خطر، بی‌حرکت ماندن از ترسِ اشتباه است.',
            'زندگی همان چیزی است که در حال ساختنش هستی، نه آنچه برایت پیش می‌آید.',
            'آرامش، قدرتی است که در سکوت رشد می‌کند.',
            'هر پایان، آغازی پنهان است.',
        ];
    }
    private static function love_lines(): array {
        return [
            'با تو حتی سکوت هم قشنگ‌ترین آهنگِ دنیاست.',
            'دلم را که می‌گردم، همه‌جا اسم توست.',
            'تو آن لبخندی هستی که روزم را روشن می‌کند.',
        ];
    }
    private static function sad_lines(): array {
        return [
            'بعضی دلتنگی‌ها را باید بی‌صدا تحمل کرد.',
            'گاهی آدم در شلوغی، تنهاترین آدمِ دنیاست.',
            'رفتنت را پذیرفتم، اما جای خالی‌ات نه.',
        ];
    }
    private static function captions(): array {
        return [
            'لبخند بزن، برازنده‌ترین چیزیه که می‌پوشی 😊',
            'خودت باش، بقیه‌ش رزرو شده‌ست 😎',
            'هر روز یه فرصتِ تازه‌ست 🌅',
            'کم‌حرف، پُرکار 💪',
            'زندگی کوتاهه، قهوه‌تو بخور و بخند ☕',
        ];
    }
    private static function bios(): array {
        return ['ساده ولی خاص ✨','در حال ساختنِ نسخه‌ی بهترِ خودم 🚀','عاشقِ چای و سکوت ☕','رویاپرداز با کفش‌های واقعی 👟','اینجا فقط حقیقت 🤍']; }

    private static function movies(): array { return ['Inception','Interstellar','The Prestige','Fight Club','The Matrix','Forrest Gump','جدایی نادر از سیمین','about elly','The Dark Knight','Whiplash']; }
    private static function movies_horror(): array { return ['The Conjuring','Hereditary','It','A Quiet Place','The Babadook','Sinister','Insidious']; }
    private static function movies_comedy(): array { return ['The Mask','Mr. Bean','Dumb and Dumber','اخراجی‌ها','مارمولک','The Grand Budapest Hotel','Superbad']; }
    private static function series(): array { return ['Breaking Bad','Game of Thrones','Dark','Sherlock','Friends','Money Heist','Peaky Blinders','The Office','شهرزاد']; }
    private static function anime(): array { return ['Attack on Titan','Death Note','One Piece','Naruto','Fullmetal Alchemist','Demon Slayer','Jujutsu Kaisen','Hunter x Hunter']; }
    private static function music(): array { return ['یه آهنگ آروم از محسن یگانه','پلی‌لیست لو-فای برای تمرکز','یه ترک شاد برای انرژی صبح','آهنگ‌های بی‌کلام پیانو','یه آلبوم قدیمی که دوسش داری']; }
    private static function books(): array { return ['کیمیاگر — پائولو کوئلیو','ملت عشق — الیف شافاک','صد سال تنهایی','بیشعوری','شازده کوچولو','قلعه حیوانات','انسان در جستجوی معنا','بادبادک‌باز']; }
    private static function games(): array { return ['The Witcher 3','GTA V','Minecraft','Elden Ring','FIFA','Among Us','Hollow Knight','Stardew Valley','Clash of Clans']; }
    private static function sites(): array { return ['Wikipedia برای یادگیری','Coursera برای دوره‌ها','GitHub برای کد','Canva برای طراحی','Duolingo برای زبان']; }
    private static function apps(): array { return ['Notion برای یادداشت','Forest برای تمرکز','Anki برای حفظ کردن','Spotify برای موسیقی','Habitica برای عادت‌سازی']; }

    private static function dares(): array { return ['یه ویس بفرست و بگو «دوستتون دارم»!','عکس آخرین چیزی که خوردی رو بفرست.','یه جمله به زبون انگلیسی بگو.','۵ ثانیه ادای حیوون موردعلاقه‌تو دربیار 😄','اسم کسی که الان بهش فکر می‌کنی رو بگو!']; }
    private static function truths(): array { return ['بزرگ‌ترین ترست چیه؟','آخرین باری که گریه کردی کِی بود؟','بزرگ‌ترین آرزوت چیه؟','یه رازی که به کسی نگفتی؟','اگه یه روز نامرئی می‌شدی چیکار می‌کردی؟']; }
    private static function roasts(): array {
        return [
            'تو انقدر بامزه‌ای که آینه‌ها هم بهت می‌خندن 😄 (شوخی کردم، عشقی!)',
            'مغزت مثل مرورگرِ بازه: ۲۰ تا تب باز، هیچ‌کدوم لود نشده 😆',
            'تو اون آدمی هستی که حتی GPS هم می‌گه «نمی‌دونم کجا می‌خوای بری» 🤣',
            'استعدادت تو پیدا کردنِ دردسر فوق‌العاده‌ست! 😂 (به دل نگیر)',
        ];
    }
    private static function questions(): array {
        return [
            'اگه یه میلیارد داشتی، اولین کارت چی بود؟',
            'دوست داری کجای دنیا زندگی کنی؟',
            'بهترین خاطره‌ی کودکیت چیه؟',
            'اگه می‌تونستی یه ابرقدرت داشته باشی، چی بود؟',
            'آخرین چیزی که خیلی خوشحالت کرد چی بود؟',
        ];
    }

    private static function gen_password(): string {
        $set = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789@#$%';
        $out = '';
        $len = strlen( $set );
        for ( $i = 0; $i < 12; $i++ ) $out .= $set[ random_int( 0, $len - 1 ) ];
        return $out;
    }

    private static function help_text(): string {
        return "🤖 چندتا از کارایی که بلدم:\n"
             . "• جوک بگو / معما بگو / فکت بگو / شعر بگو\n"
             . "• فال بگیر / فال حافظ\n"
             . "• عدد بگو / شیر یا خط / سنگ کاغذ قیچی / حقیقت یا جرئت\n"
             . "• فیلم/سریال/کتاب/بازی/آهنگ معرفی کن\n"
             . "• اسم پسر با حرف الف (بازی‌های حرفی)\n"
             . "• چی بخورم؟ / کجا برم؟ / چی ببینم؟\n"
             . "• انگیزه بده / نقل قول بگو / کپشن بده\n"
             . "• «این یا اون» تا برات انتخاب کنم!";
    }
}
