<?php
/**
 * GRB_Magic — بازیِ «شعبده‌ی حدسِ عدد / ذهن‌خوانی»
 *
 * بازیِ تک‌نفره و مرحله‌ای: کاربر یک عددِ دلخواه در ذهن می‌گیرد، چند گامِ ریاضی
 * را اجرا می‌کند و در پایان ربات «نتیجه‌ی ثابت و از پیش معلوم» را اعلام می‌کند.
 *
 * نکته‌ی فنی: کاملاً بدونِ دیتابیس و بدونِ state — موقعیتِ هر گام داخلِ خودِ
 * button_id حمل می‌شود (مثلاً magic:step:t4:2)، پس بازی سبک و بی‌حالت است.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Magic {

    const OPT_ENABLED = 'grb_magic_enabled';

    public static function is_enabled(): bool {
        return get_option( self::OPT_ENABLED, '1' ) !== '0';
    }

    public static function init(): void {
        // این بازی نه جدول می‌خواهد نه کرون؛ init صرفاً برای یکدستی است.
    }

    /* ───────────────────────── روتر ───────────────────────── */

    public static function maybe_handle( string $chat_id, string $text, string $button_id, array $msg, array $upd, $user, string $display_name ): bool {
        if ( ! self::is_enabled() ) return false;

        if ( $button_id === 'm:magic' || $button_id === 'magic:menu' ) { self::show_menu( $chat_id ); return true; }
        if ( strpos( $button_id, 'magic:' ) === 0 ) {
            self::handle( $chat_id, substr( $button_id, 6 ) );
            return true;
        }

        $t = trim( $text );
        if ( $t === '🎩 شعبده' || $t === 'شعبده' || $t === '🎩 ذهن‌خوانی' ) { self::show_menu( $chat_id ); return true; }

        return false;
    }

    private static function handle( string $chat_id, string $action ): void {
        if ( $action === 'menu' ) { self::show_menu( $chat_id ); return; }
        if ( $action === 'rules' ) { self::show_menu( $chat_id ); return; }

        if ( $action === 'play' || $action === 'rand' ) {
            self::start_trick( $chat_id, self::pick_trick( $chat_id ) );
            return;
        }

        $parts = explode( ':', $action );
        $cmd   = $parts[0] ?? '';

        if ( $cmd === 'trick' && isset( $parts[1] ) ) { self::start_trick( $chat_id, $parts[1] ); return; }
        if ( $cmd === 'step'  && isset( $parts[1], $parts[2] ) ) { self::show_step( $chat_id, $parts[1], (int) $parts[2] ); return; }
        if ( $cmd === 'reveal' && isset( $parts[1] ) ) { self::reveal( $chat_id, $parts[1] ); return; }

        self::show_menu( $chat_id );
    }

    /* ───────────────────────── منو ───────────────────────── */

    private static function show_menu( string $chat_id ): void {
        GRB_API::send_message_custom( $chat_id,
            "«🎩 شعبده‌ی ذهن‌خوانی»\n━━━━━━━━━━━━━━\n"
          . "یک عدد در ذهنت می‌گیری، چند گامِ ساده را انجام می‌دهی و من عددِ نهایی‌ات را «حدس» می‌زنم! 😮\n\n"
          . "هر وقت آماده بودی، دکمهٔ زیر را بزن.",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'magic:play', '🔮 ذهنم را بخوان' ) ],
                [ GRB_API::inline_button( 'game:menu',  '🚪 خروج' ) ],
            ] )
        );
    }

    /** انتخابِ یک ترفندِ تصادفی که با ترفندِ دفعهٔ قبل فرق داشته باشد */
    private static function pick_trick( string $chat_id ): string {
        $keys = array_keys( self::tricks() );
        if ( empty( $keys ) ) return '';

        $last = (string) get_transient( 'grb_magic_last_' . $chat_id );
        $pool = $keys;
        if ( $last !== '' && count( $keys ) > 1 ) {
            $pool = array_values( array_filter( $keys, function( $k ) use ( $last ) { return $k !== $last; } ) );
            if ( empty( $pool ) ) $pool = $keys;
        }

        $key = $pool[ array_rand( $pool ) ];
        set_transient( 'grb_magic_last_' . $chat_id, $key, DAY_IN_SECONDS );
        return $key;
    }

    /* ───────────────────────── جریانِ ترفند ───────────────────────── */

    private static function start_trick( string $chat_id, string $key ): void {
        $tr = self::tricks()[ $key ] ?? null;
        if ( ! $tr ) { self::show_menu( $chat_id ); return; }

        GRB_API::send_message_custom( $chat_id,
            "🎩 «شعبده‌ی ذهن‌خوانی»\n━━━━━━━━━━━━━━\n"
          . "👁️ " . $tr['range'] . " در ذهنت انتخاب کن.\n"
          . "🤫 به هیچ‌کس نگو… فقط در ذهنت نگه‌ دار.\n\n"
          . "هر وقت آماده بودی, بزن «شروع».",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'magic:step:' . $key . ':0', '➡️ شروع' ) ],
                [ GRB_API::inline_button( 'magic:menu', '🔙 بازگشت' ) ],
            ] )
        );
    }

    private static function show_step( string $chat_id, string $key, int $n ): void {
        $tr = self::tricks()[ $key ] ?? null;
        if ( ! $tr ) { self::show_menu( $chat_id ); return; }
        $steps = $tr['steps'];
        $total = count( $steps );

        if ( $n < 0 ) $n = 0;
        if ( $n >= $total ) { self::reveal( $chat_id, $key ); return; }

        $icon = $steps[ $n ]['icon'] ?? '✨';
        $text = $steps[ $n ]['text'] ?? '';

        $body = "🎩 «شعبده‌ی ذهن‌خوانی»\n"
              . "گامِ «" . self::fa_num( $n + 1 ) . "» از «" . self::fa_num( $total ) . "»\n"
              . "━━━━━━━━━━━━━━\n"
              . $icon . " " . $text;

        $last = ( $n + 1 >= $total );
        $next_btn = $last
            ? GRB_API::inline_button( 'magic:reveal:' . $key, '🔮 ذهنم را بخوان' )
            : GRB_API::inline_button( 'magic:step:' . $key . ':' . ( $n + 1 ), '➡️ گامِ بعد' );

        GRB_API::send_message_custom( $chat_id, $body, GRB_API::inline_keypad( [
            [ $next_btn ],
            [ GRB_API::inline_button( 'magic:menu', '🔙 بازگشت' ) ],
        ] ) );
    }

    private static function reveal( string $chat_id, string $key ): void {
        $tr = self::tricks()[ $key ] ?? null;
        if ( ! $tr ) { self::show_menu( $chat_id ); return; }
        $res = self::fa_num( (int) $tr['result'] );

        // افکتِ تعلیق: ابتدا «در حالِ خواندنِ ذهن…»
        GRB_API::send_message_custom( $chat_id, "🔮 آرام باش… دارم ذهنت را می‌خوانم…\n👁️ چیزی می‌بینم…" );

        // سپس نتیجه‌ی نهایی با لحنِ شعبده‌ای
        $finale = $tr['finale'] ?? "عددِ نهاییِ تو …";
        GRB_API::send_message_custom( $chat_id,
            "🎩✨ نتیجه:\n━━━━━━━━━━━━━━\n"
          . $finale . "\n\n"
          . "➡️ عددِ تو الان باید باشد: « " . $res . " » 😮\n\n"
          . "حدسم درست بود؟ 😏",
            GRB_API::inline_keypad( [
                [ GRB_API::inline_button( 'magic:play', '🔁 دوباره بازی' ) ],
                [ GRB_API::inline_button( 'back:menu', '🏠 منوی اصلی' ) ],
            ] )
        );
    }

    /* ───────────────────────── ترفندها ───────────────────────── */

    /**
     * هر ترفند: عنوان، بازه‌ی پیشنهادی، گام‌ها، و «نتیجه‌ی ثابت».
     * فرمول طوری طراحی شده که عددِ اولیه (x) حذف و نتیجه ثابت شود.
     */
    private static function tricks(): array {
        return [
            // x·2 +8 ÷2 −x = 4
            't4' => [
                'title'  => 'ترفندِ کلاسیک',
                'range'  => 'یک عددِ دلخواه بینِ ۱ تا ۳۰',
                'result' => 4,
                'finale' => "🔍 هرچه عددت بود مهم نیست؛ من فقط یک عدد می‌بینم!",
                'steps'  => [
                    [ 'icon'=>'✖️', 'text'=>'عددت را ۲ برابر کن.' ],
                    [ 'icon'=>'➕', 'text'=>'به نتیجه ۸ واحد اضافه کن.' ],
                    [ 'icon'=>'➗', 'text'=>'حالا تقسیم بر ۲ کن.' ],
                    [ 'icon'=>'➖', 'text'=>'عددِ اولیه‌ای که انتخاب کردی را از نتیجه کم کن.' ],
                ],
            ],
            // x·3 +6 ÷3 −x = 2
            't2' => [
                'title'  => 'ترفندِ سه‌گانه',
                'range'  => 'یک عددِ دلخواه بینِ ۱ تا ۵۰',
                'result' => 2,
                'finale' => "🌀 عددت در مسیرِ محاسبه گم شد… ولی نتیجه پیشِ من است!",
                'steps'  => [
                    [ 'icon'=>'✖️', 'text'=>'عددت را در ۳ ضرب کن.' ],
                    [ 'icon'=>'➕', 'text'=>'۶ واحد به آن اضافه کن.' ],
                    [ 'icon'=>'➗', 'text'=>'تقسیم بر ۳ کن.' ],
                    [ 'icon'=>'➖', 'text'=>'عددِ اولیه را از نتیجه کم کن.' ],
                ],
            ],
            // x·2 +14 ÷2 −x = 7
            't7' => [
                'title'  => 'ترفندِ هفت',
                'range'  => 'یک عددِ دلخواه بینِ ۱ تا ۴۰',
                'result' => 7,
                'finale' => "🎴 ذهنت روشن است… عدد دارد ظاهر می‌شود…",
                'steps'  => [
                    [ 'icon'=>'✖️', 'text'=>'عددت را ۲ برابر کن.' ],
                    [ 'icon'=>'➕', 'text'=>'۱۴ واحد به آن اضافه کن.' ],
                    [ 'icon'=>'➗', 'text'=>'تقسیم بر ۲ کن.' ],
                    [ 'icon'=>'➖', 'text'=>'عددِ اولیه را از نتیجه کم کن.' ],
                ],
            ],
            // (x+5)·2 −4 ÷2 −x = 3
            't3' => [
                'title'  => 'ترفندِ پنج‌گام',
                'range'  => 'یک عددِ دلخواه بینِ ۱ تا ۲۰',
                'result' => 3,
                'finale' => "🪄 پنج گام کافی بود تا ذهنت برایم باز شود…",
                'steps'  => [
                    [ 'icon'=>'➕', 'text'=>'به عددت ۵ واحد اضافه کن.' ],
                    [ 'icon'=>'✖️', 'text'=>'نتیجه را ۲ برابر کن.' ],
                    [ 'icon'=>'➖', 'text'=>'۴ واحد از آن کم کن.' ],
                    [ 'icon'=>'➗', 'text'=>'تقسیم بر ۲ کن.' ],
                    [ 'icon'=>'➖', 'text'=>'عددِ اولیه را از نتیجه کم کن.' ],
                ],
            ],
            // x·4 +20 ÷4 −x = 5
            't5' => [
                'title'  => 'ترفندِ چهارضرب',
                'range'  => 'یک عددِ دلخواه بینِ ۱ تا ۲۵',
                'result' => 5,
                'finale' => "🔮 هر عددی که بود، همگی به یک نقطه رسیدند…",
                'steps'  => [
                    [ 'icon'=>'✖️', 'text'=>'عددت را در ۴ ضرب کن.' ],
                    [ 'icon'=>'➕', 'text'=>'۲۰ واحد به آن اضافه کن.' ],
                    [ 'icon'=>'➗', 'text'=>'تقسیم بر ۴ کن.' ],
                    [ 'icon'=>'➖', 'text'=>'عددِ اولیه را از نتیجه کم کن.' ],
                ],
            ],
        ];
    }

    /* ───────────────────────── ابزار ───────────────────────── */

    private static function fa_num( $n ): string {
        return strtr( (string) $n, [ '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹' ] );
    }
}
