<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupAI — امکانات هوشمند گروه
 *
 * • پاسخ هوش مصنوعی: کاربر متن را با * در انتها می‌فرستد → ربات جواب می‌دهد
 * • خلاصه‌سازی پیام‌های طولانی (ریپلای + «خلاصه» یا «خلاصه <متن>»)
 * • ترجمه‌ی متن («ترجمه <متن>» یا ریپلای + «ترجمه [زبان]»)
 * • تولید متن و کپشن («کپشن <موضوع>»)
 * • پاسخ به سؤالات متداول (FAQ قابل تعریف توسط مدیران)
 * • تشخیص زبان پیام‌ها («زبان <متن>» یا ریپلای + «زبان»)
 * • ⭐ هوش مصنوعی ناظر: تشخیص پیام‌های توهین‌آمیز/تبلیغاتی/مشکوک و
 *   علامت‌گذاری یا حذف خودکار آن‌ها
 *
 * از موتور GRB_AI (که در بخش خصوصی ربات فعال است) استفاده می‌کند.
 */
class GRB_GroupAI {

    private static function ready(): bool {
        return class_exists('GRB_AI') && GRB_AI::is_ready();
    }

    private static function ask_simple( string $system, string $user ): string {
        if ( ! self::ready() ) return '';
        $res = GRB_AI::ask( [
            [ 'role' => 'system', 'content' => $system ],
            [ 'role' => 'user',   'content' => $user ],
        ] );
        return ! empty( $res['ok'] ) ? trim( (string) $res['text'] ) : '';
    }

    /* ───────────────────────── پاسخ با * ───────────────────────── */

    /** آیا متن، درخواست هوش مصنوعی است؟ (ستاره در انتها) */
    public static function is_ai_trigger( string $text ): bool {
        $t = rtrim( $text );
        return $t !== '' && mb_substr( $t, -1 ) === '*' && mb_strlen( $t ) >= 3;
    }

    /** پاسخ هوش مصنوعی به پیام گروهی با حافظه‌ی کوتاه گروه */
    public static function answer( string $chat_id, string $sender_id, string $text ): string {
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'ai_enabled' ) ) return '';
        if ( ! self::ready() ) {
            return "🤖 هوش مصنوعی هنوز در پنل فعال/تنظیم نشده است.";
        }

        $question = trim( rtrim( trim( $text ), '*' ) );
        if ( $question === '' ) return '';

        // حافظه‌ی کوتاه گفت‌وگوی گروهی (۶ تبادل اخیر)
        $hkey    = 'grb_gai_h_' . substr( md5( $chat_id ), 0, 18 );
        $history = get_transient( $hkey );
        $history = is_array( $history ) ? $history : [];

        $messages   = [];
        $messages[] = [ 'role' => 'system', 'content' =>
            "تو دستیار هوشمند یک گروه روبیکا هستی. کوتاه، مفید و فارسی پاسخ بده. "
          . "از پاسخ‌های خیلی طولانی پرهیز کن مگر لازم باشد." ];
        foreach ( array_slice( $history, -12 ) as $h ) $messages[] = $h;
        $messages[] = [ 'role' => 'user', 'content' => $question ];

        $res = GRB_AI::ask( $messages );
        if ( empty( $res['ok'] ) ) {
            return "🤖 خطا در دریافت پاسخ: " . ( $res['error'] ?? 'نامشخص' );
        }
        $answer = trim( (string) $res['text'] );

        $history[] = [ 'role' => 'user',      'content' => mb_substr( $question, 0, 800 ) ];
        $history[] = [ 'role' => 'assistant', 'content' => mb_substr( $answer,   0, 800 ) ];
        set_transient( $hkey, array_slice( $history, -12 ), 30 * MINUTE_IN_SECONDS );

        return "🤖 {$answer}";
    }

    /* ───────────────────────── خلاصه / ترجمه / کپشن / زبان ───────────────────────── */

    public static function summarize( string $text ): string {
        $text = trim( $text );
        if ( mb_strlen( $text ) < 80 ) return "📄 متن آن‌قدر طولانی نیست که نیاز به خلاصه داشته باشد.";
        $out = self::ask_simple(
            "متن زیر را به فارسی و در حداکثر ۳-۴ جمله خلاصه کن. فقط خلاصه را بنویس.",
            $text
        );
        return $out !== '' ? "📄 خلاصه:\n{$out}" : "❌ خلاصه‌سازی ممکن نشد.";
    }

    public static function translate( string $text, string $target = '' ): string {
        $text = trim( $text );
        if ( $text === '' ) return "🌐 نحوه استفاده:\nترجمه <متن>\nیا روی پیامی ریپلای کنید و بنویسید «ترجمه» یا «ترجمه انگلیسی».";
        $target = trim( $target );
        if ( $target === '' ) {
            $target = preg_match( '/\p{Arabic}/u', $text ) ? 'انگلیسی' : 'فارسی';
        }
        $out = self::ask_simple(
            "متن کاربر را به زبان «{$target}» ترجمه کن. فقط ترجمه را بنویس، بدون توضیح اضافه.",
            $text
        );
        return $out !== '' ? "🌐 ترجمه ({$target}):\n{$out}" : "❌ ترجمه ممکن نشد.";
    }

    public static function caption( string $topic ): string {
        $topic = trim( $topic );
        if ( $topic === '' ) return "✍️ نحوه استفاده:\nکپشن <موضوع>\nمثال: کپشن فروش ویژه گیفت‌کارت";
        $out = self::ask_simple(
            "یک کپشن جذاب فارسی برای شبکه‌های اجتماعی درباره‌ی موضوع کاربر بنویس. "
          . "کوتاه (حداکثر ۴ خط)، با ۲-۳ ایموجی مناسب و در صورت تناسب چند هشتگ در انتها.",
            $topic
        );
        return $out !== '' ? "✍️ {$out}" : "❌ تولید کپشن ممکن نشد.";
    }

    public static function detect_language( string $text ): string {
        $text = trim( $text );
        if ( $text === '' ) return "🔤 متنی برای تشخیص زبان ارسال نشده.";
        $out = self::ask_simple(
            "زبان متن کاربر را تشخیص بده. فقط نام زبان را به فارسی بنویس (مثلاً: فارسی، انگلیسی، عربی).",
            mb_substr( $text, 0, 400 )
        );
        return $out !== '' ? "🔤 زبان این متن: {$out}" : "❌ تشخیص زبان ممکن نشد.";
    }

    /* ───────────────────────── سؤالات متداول (FAQ) ───────────────────────── */

    public static function add_faq( string $chat_id, string $q, string $a ): string {
        $q = trim( $q ); $a = trim( $a );
        if ( $q === '' || $a === '' ) return "❓ نحوه استفاده:\nافزودن سوال <سؤال> = <پاسخ>";
        $faq = (array) GRB_GroupSettings::get( $chat_id, 'faq', [] );
        $faq[] = [ 'q' => mb_substr( $q, 0, 200 ), 'a' => mb_substr( $a, 0, 1000 ) ];
        GRB_GroupSettings::set( $chat_id, 'faq', array_slice( $faq, -50 ) );
        return "❓ سؤال متداول ثبت شد.";
    }

    public static function faq_text( string $chat_id ): string {
        $faq = (array) GRB_GroupSettings::get( $chat_id, 'faq', [] );
        if ( ! $faq ) return "❓ سؤال متداولی ثبت نشده است.";
        $out = "❓ سؤالات متداول:\n━━━━━━━━━━━━━━\n";
        foreach ( $faq as $i => $f ) $out .= ( $i + 1 ) . ". {$f['q']}\n";
        $out .= "\nسؤال خود را بپرسید تا اگر مشابه بود، خودکار پاسخ داده شود.";
        return $out;
    }

    /**
     * اگر پیام کاربر شبیه یکی از سؤالات متداول بود، پاسخ بده.
     * ابتدا تطبیق ساده‌ی متنی، سپس (در صورت فعال بودن AI) تطبیق هوشمند.
     */
    public static function match_faq( string $chat_id, string $text ): string {
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'ai_faq' ) ) return '';
        $faq = (array) GRB_GroupSettings::get( $chat_id, 'faq', [] );
        if ( ! $faq ) return '';

        $t = mb_strtolower( trim( $text ) );
        if ( mb_strlen( $t ) < 4 || mb_strlen( $t ) > 200 ) return '';
        // فقط برای پیام‌های پرسشی هزینه‌ی بررسی بده
        $looks_question = ( mb_strpos( $t, '؟' ) !== false || mb_strpos( $t, '?' ) !== false
            || preg_match( '/^(چطور|چگونه|چرا|کی|کجا|چیه|چیست|آیا|قیمت|هزینه|ساعت)/u', $t ) );
        if ( ! $looks_question ) return '';

        // ۱) تطبیق متنی ساده
        foreach ( $faq as $f ) {
            $q = mb_strtolower( (string) $f['q'] );
            similar_text( $t, $q, $pct );
            if ( $pct >= 70 || mb_strpos( $t, $q ) !== false || mb_strpos( $q, $t ) !== false ) {
                return "❓ {$f['a']}";
            }
        }

        // ۲) تطبیق هوشمند (فقط اگر AI آماده است)
        if ( self::ready() && count( $faq ) <= 30 ) {
            $list = '';
            foreach ( $faq as $i => $f ) $list .= ( $i + 1 ) . ") {$f['q']}\n";
            $out = self::ask_simple(
                "فهرستی از سؤالات متداول داری:\n{$list}\n"
              . "اگر پیام کاربر دقیقاً هم‌معنیِ یکی از این سؤالات است فقط شماره‌ی آن را بنویس؛ "
              . "در غیر این صورت فقط بنویس 0.",
                $text
            );
            $idx = (int) GRB_GroupAntiSpam::normalize_digits( $out );
            if ( $idx >= 1 && isset( $faq[ $idx - 1 ] ) ) {
                return "❓ " . $faq[ $idx - 1 ]['a'];
            }
        }
        return '';
    }

    /* ───────────────────────── ⭐ هوش مصنوعی ناظر ───────────────────────── */

    /**
     * بررسی هوشمند پیام؛ خروجی:
     *  ['action'=>'ok'|'flag'|'delete', 'reason'=>string]
     *
     * برای کنترل هزینه: فقط پیام‌های متنی ۱۰ تا ۱۰۰۰ کاراکتری بررسی می‌شوند و
     * نتیجه‌ی هر hash پیام برای ۱ ساعت کش می‌شود.
     */
    public static function moderate( string $chat_id, string $text ): array {
        $ok = [ 'action' => 'ok', 'reason' => '' ];
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'ai_moderator' ) ) return $ok;
        if ( ! self::ready() ) return $ok;

        $text = trim( $text );
        $len  = mb_strlen( $text );
        if ( $len < 10 || $len > 1000 ) return $ok;

        $ckey   = 'grb_gmod_' . substr( md5( $text ), 0, 20 );
        $cached = get_transient( $ckey );
        if ( is_array( $cached ) ) return $cached;

        $out = self::ask_simple(
            "تو ناظر یک گروه فارسی‌زبان هستی. پیام کاربر را بررسی کن و فقط یکی از این سه کلمه را بنویس:\n"
          . "DELETE — اگر پیام حاوی توهین/فحاشی شدید، محتوای جنسی صریح یا تبلیغ آشکار (دعوت به کانال/خرید فالوور/کسب درآمد) است.\n"
          . "FLAG — اگر پیام مشکوک است (توهین خفیف، احتمال کلاهبرداری، نیمه‌تبلیغاتی) و بهتر است مدیر ببیند.\n"
          . "OK — در غیر این صورت.",
            $text
        );
        $out = strtoupper( trim( $out ) );

        $result = $ok;
        if ( strpos( $out, 'DELETE' ) === 0 )    $result = [ 'action' => 'delete', 'reason' => 'محتوای نامناسب/تبلیغاتی (تشخیص هوشمند)' ];
        elseif ( strpos( $out, 'FLAG' ) === 0 )  $result = [ 'action' => 'flag',   'reason' => 'پیام مشکوک (تشخیص هوشمند)' ];

        set_transient( $ckey, $result, HOUR_IN_SECONDS );
        return $result;
    }
}
