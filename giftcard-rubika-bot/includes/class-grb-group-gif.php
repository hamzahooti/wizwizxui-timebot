<?php
/**
 * GRB_GroupGif — ساختِ گیفِ متحرک از روی متنِ کاربر، داخلِ گروه
 *
 * کاربر در گروه می‌نویسد: «گیف <متن>» (یا روی یک پیام ریپلای می‌کند و «گیف» می‌فرستد)
 * و ربات یک گیفِ متحرکِ رنگی با همان متن می‌سازد و در گروه ارسال می‌کند.
 *
 * • شکل‌دهیِ کاملِ فارسی/عربی (اتصالِ حروف + ترتیبِ راست‌به‌چپ) — بدونِ نیاز به افزونه‌ی جانبی.
 * • انکودرِ داخلیِ گیفِ متحرک (ادغامِ فریم‌های GD) — بدونِ نیاز به Imagick/ffmpeg.
 * • فقط به GD با پشتیبانیِ FreeType و GIF نیاز دارد (روی اکثرِ هاست‌های وردپرس موجود است).
 *
 * تنظیمات: کلیدِ بولیِ gif_enabled (پیش‌فرض روشن). روشن/خاموش با «گیف روشن / گیف خاموش».
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_GroupGif {

    /** اندازه‌ی بوم (مربع، برای نمایشِ خوب در چت) */
    const W = 512;
    const H = 512;
    /** تعداد فریم و فاصله‌ی هر فریم (صدم‌ثانیه) */
    const FRAMES = 14;
    const DELAY  = 8;          // ~80ms → روان (برای حالتِ GIF)
    const FPS    = 12;         // نرخِ فریمِ خروجیِ MP4
    /** حداکثر طولِ متن */
    const MAX_LEN = 120;
    /** کول‌داونِ هر کاربر (ثانیه) برای جلوگیری از اسپم */
    const COOLDOWN = 12;

    /* ───────────────────────── ورودیِ گروه ───────────────────────── */

    /** آیا قابلیتِ ساختِ گیف برای این گروه روشن است؟ (پیش‌فرض روشن) */
    public static function is_enabled( string $chat_id ): bool {
        if ( ! class_exists( 'GRB_GroupSettings' ) ) return true;
        return (int) GRB_GroupSettings::get( $chat_id, 'gif_enabled', 1 ) === 1;
    }

    /** آیا سرور توانِ ساختِ گیف را دارد؟ (GD + FreeType + GIF) */
    public static function server_ready(): bool {
        if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagettftext' ) ) return false;
        if ( ! function_exists( 'gd_info' ) ) return false;
        $i = gd_info();
        return ! empty( $i['FreeType Support'] ) && ! empty( $i['GIF Create Support'] );
    }

    /**
     * پردازشِ درخواستِ ساختِ گیف در گروه.
     *
     * @param string $chat_id   شناسه‌ی گروه
     * @param string $sender    شناسه‌ی فرستنده (برای کول‌داون/لاگ)
     * @param string $logical   متنِ منطقیِ موردِ نظر (پس از حذفِ کلمه‌ی «گیف»)
     * @param string $reply_to  شناسه‌ی پیام برای ریپلایِ خروجی (اختیاری)
     */
    public static function handle( string $chat_id, string $sender, string $logical, string $reply_to = '' ): void {
        if ( ! class_exists( 'GRB_API' ) ) return;

        if ( ! self::is_enabled( $chat_id ) ) {
            GRB_API::send_message_no_keypad_reply( $chat_id,
                "🎬 ساختِ گیف خاموش است. مدیرِ گروه با دستورِ «گیف روشن» می‌تواند فعالش کند.", $reply_to );
            return;
        }

        $logical = trim( preg_replace( '/\s+/u', ' ', (string) $logical ) );
        if ( $logical === '' ) {
            GRB_API::send_message_no_keypad_reply( $chat_id,
                "🎬 ساختِ گیف از متن\n━━━━━━━━━━━━━━\nبنویس: «گیف <متن>»\nمثال: گیف خوبی\nیا روی یک پیام ریپلای کن و «گیف» بفرست.", $reply_to );
            return;
        }
        if ( mb_strlen( $logical ) > self::MAX_LEN ) {
            $logical = mb_substr( $logical, 0, self::MAX_LEN );
        }

        // کول‌داونِ هر کاربر
        $ck = 'grb_gif_cd_' . substr( md5( $chat_id . '|' . $sender ), 0, 20 );
        if ( get_transient( $ck ) ) {
            GRB_API::send_message_no_keypad_reply( $chat_id,
                "⏳ کمی صبر کن، چند لحظه‌ی دیگر دوباره گیف بساز.", $reply_to );
            return;
        }
        set_transient( $ck, 1, self::COOLDOWN );

        if ( ! self::server_ready() ) {
            GRB_API::send_message_no_keypad_reply( $chat_id,
                "❌ ساختِ گیف روی این سرور ممکن نیست (افزونه‌ی GD با پشتیبانیِ متن/گیف نصب نیست).", $reply_to );
            return;
        }

        // پیامِ وضعیت (ریپلای روی پیامِ کاربر)
        GRB_API::send_message_no_keypad_reply( $chat_id, "🎬 در حال ساخت گیف...", $reply_to );

        // ساختِ مدیا: ترجیحاً MP4 (روبیکا فقط MP4 را متحرک نمایش می‌دهد)، در غیرِ این صورت GIF
        $media = self::make_media( $logical );
        if ( empty( $media['ok'] ) ) {
            GRB_API::send_message_no_keypad_reply( $chat_id,
                "❌ ساختِ گیف ناموفق بود: " . ( $media['error'] ?? 'نامشخص' ), $reply_to );
            return;
        }

        // ارسال با امتحانِ ترتیبیِ نوع‌ها (روبیکا برای انیمیشن نوعِ Gif/Video را می‌خواهد)
        $sent = false;
        $errs = [];
        foreach ( $media['try_types'] as $type ) {
            $out = GRB_API::send_media_from_bytes( $chat_id, $media['bytes'], $media['file_name'], $type, '', false, $reply_to );
            if ( ! empty( $out['ok'] ) ) { $sent = true; break; }
            $errs[] = $type . ': ' . ( $out['error'] ?? 'نامشخص' );
        }

        // اگر مدیای متحرک (MP4) ارسال نشد، به‌صورتِ عکسِ متن برگرد تا دستِ‌کم چیزی ارسال شود
        if ( ! $sent && ( $media['fmt'] ?? '' ) === 'mp4' ) {
            $gif = self::make_gif_bytes( $logical );
            if ( ! empty( $gif['ok'] ) ) {
                foreach ( [ 'Gif', 'Image' ] as $type ) {
                    $out = GRB_API::send_media_from_bytes( $chat_id, $gif['bytes'], 'grb_gif_' . time() . '.gif', $type, '', false, $reply_to );
                    if ( ! empty( $out['ok'] ) ) { $sent = true; break; }
                    $errs[] = 'gif/' . $type . ': ' . ( $out['error'] ?? 'نامشخص' );
                }
            }
        }

        if ( ! $sent ) {
            $detail = $errs ? "\n\n🔎 جزئیاتِ فنی (برای پشتیبانی):\n" . implode( "\n", array_slice( $errs, 0, 4 ) ) : '';
            GRB_API::send_message_no_keypad_reply( $chat_id,
                "❌ ارسالِ گیف ناموفق بود. لطفاً چند لحظه بعد دوباره تلاش کن." . $detail, $reply_to );
            return;
        }

        if ( class_exists( 'GRB_GroupLogs' ) ) {
            GRB_GroupLogs::add( $chat_id, 'gif_made', $sender, [
                'text' => mb_substr( $logical, 0, 80 ),
                'fmt'  => $media['fmt'] ?? '',
            ] );
        }
    }

    /**
     * ساختِ بهترین مدیای ممکن برای انیمیشن.
     * اگر ffmpeg در دسترس باشد → MP4 (H.264) که روبیکا واقعاً متحرک نمایش می‌دهد.
     * در غیرِ این صورت → GIFِ متحرک (روی برخی کلاینت‌ها ممکن است ثابت دیده شود).
     *
     * خروجی: ['ok'=>bool,'bytes'=>string,'file_name'=>string,'try_types'=>string[],'fmt'=>string,'error'=>string]
     */
    public static function make_media( string $logical ): array {
        // مسیرِ MP4 (متحرکِ واقعی روی روبیکا)
        if ( self::ffmpeg_ready() ) {
            $mp4 = self::make_mp4_bytes( $logical );
            if ( ! empty( $mp4['ok'] ) ) {
                return [
                    'ok'        => true,
                    'bytes'     => $mp4['bytes'],
                    'file_name' => 'grb_gif_' . time() . '.mp4',
                    'try_types' => [ 'Gif', 'Video', 'File' ],
                    'fmt'       => 'mp4',
                    'error'     => '',
                ];
            }
        }

        // مسیرِ GIF (جایگزین)
        $gif = self::make_gif_bytes( $logical );
        if ( ! empty( $gif['ok'] ) ) {
            return [
                'ok'        => true,
                'bytes'     => $gif['bytes'],
                'file_name' => 'grb_gif_' . time() . '.gif',
                'try_types' => [ 'Gif', 'Image' ],
                'fmt'       => 'gif',
                'error'     => '',
            ];
        }
        return [ 'ok' => false, 'bytes' => '', 'file_name' => '', 'try_types' => [], 'fmt' => '', 'error' => $gif['error'] ?? 'ساختِ مدیا ناموفق بود' ];
    }

    /* ───────────────────────── موتورِ ساختِ گیف ───────────────────────── */

    /** آماده‌سازیِ مشترک: فونت، اندازه، خطوطِ شکل‌داده‌شده، پالت */
    private static function prepare( string $logical ): array {
        $font = self::font_path();
        if ( $font === '' ) return [ 'ok' => false, 'error' => 'فونتِ فارسی یافت نشد' ];

        $len  = mb_strlen( $logical );
        $size = $len <= 6 ? 78.0 : ( $len <= 14 ? 56.0 : ( $len <= 28 ? 44.0 : ( $len <= 60 ? 34.0 : 26.0 ) ) );

        $lines = self::wrap_lines( $logical, $font, $size, self::W - 70 );
        if ( ! $lines ) return [ 'ok' => false, 'error' => 'متنِ معتبری برای ساخت نبود' ];

        $guard = 0;
        while ( count( $lines ) * $size * 1.55 > self::H - 60 && $size > 18 && $guard < 8 ) {
            $size -= 6;
            $lines = self::wrap_lines( $logical, $font, $size, self::W - 70 );
            $guard++;
        }

        return [ 'ok' => true, 'font' => $font, 'size' => $size, 'lines' => $lines, 'palette' => self::pick_palette( $logical ) ];
    }

    /** ساختِ GIFِ متحرک. خروجی: ['ok'=>bool, 'bytes'=>string, 'error'=>string] */
    public static function make_gif_bytes( string $logical ): array {
        $p = self::prepare( $logical );
        if ( empty( $p['ok'] ) ) return [ 'ok' => false, 'bytes' => '', 'error' => $p['error'] ];

        $frames = [];
        $delays = [];
        for ( $f = 0; $f < self::FRAMES; $f++ ) {
            $im = self::render_frame( $p['lines'], $p['font'], $p['size'], $f / self::FRAMES, $p['palette'] );
            if ( ! $im ) return [ 'ok' => false, 'bytes' => '', 'error' => 'خطا در ساختِ فریم' ];
            imagetruecolortopalette( $im, true, 255 );
            ob_start();
            imagegif( $im );
            $frames[] = ob_get_clean();
            imagedestroy( $im );
            $delays[] = self::DELAY;
        }

        $gif = self::encode_animated( $frames, $delays, 0 );
        if ( $gif === '' ) return [ 'ok' => false, 'bytes' => '', 'error' => 'انکودِ گیف ناموفق بود' ];
        return [ 'ok' => true, 'bytes' => $gif, 'error' => '' ];
    }

    /** ساختِ MP4 (H.264) با ffmpeg — روبیکا این را به‌صورتِ متحرک نمایش می‌دهد. */
    public static function make_mp4_bytes( string $logical ): array {
        $p = self::prepare( $logical );
        if ( empty( $p['ok'] ) ) return [ 'ok' => false, 'bytes' => '', 'error' => $p['error'] ];

        $bin = self::find_ffmpeg();
        if ( $bin === '' ) return [ 'ok' => false, 'bytes' => '', 'error' => 'ffmpeg در دسترس نیست' ];

        // پوشه‌ی موقت
        $dir = self::tmp_base() . '/grbgif_' . uniqid( '', true );
        if ( ! @mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) {
            return [ 'ok' => false, 'bytes' => '', 'error' => 'ساختِ پوشه‌ی موقت ناموفق بود' ];
        }

        $bytes = '';
        $err   = '';
        try {
            // رندرِ فریم‌ها به PNG
            for ( $f = 0; $f < self::FRAMES; $f++ ) {
                $im = self::render_frame( $p['lines'], $p['font'], $p['size'], $f / self::FRAMES, $p['palette'] );
                if ( ! $im ) { $err = 'خطا در ساختِ فریم'; break; }
                imagepng( $im, sprintf( '%s/f_%03d.png', $dir, $f ) );
                imagedestroy( $im );
            }

            if ( $err === '' ) {
                $out = $dir . '/out.mp4';
                // -pix_fmt yuv420p برای سازگاریِ پخش‌کننده‌ها؛ ابعاد زوج هستند (512×512)
                $cmd = escapeshellarg( $bin )
                     . ' -y -framerate ' . (int) self::FPS
                     . ' -i ' . escapeshellarg( $dir . '/f_%03d.png' )
                     . ' -vf format=yuv420p -movflags +faststart -an '
                     . escapeshellarg( $out )
                     . ' 2>' . escapeshellarg( $dir . '/log.txt' );
                @exec( $cmd, $o, $rc );
                if ( $rc === 0 && is_file( $out ) && filesize( $out ) > 0 ) {
                    $bytes = (string) file_get_contents( $out );
                } else {
                    $err = 'انکودِ MP4 ناموفق بود';
                }
            }
        } catch ( \Throwable $e ) {
            $err = $e->getMessage();
        } finally {
            self::rrmdir( $dir );
        }

        if ( $bytes === '' ) return [ 'ok' => false, 'bytes' => '', 'error' => $err !== '' ? $err : 'MP4 ساخته نشد' ];
        return [ 'ok' => true, 'bytes' => $bytes, 'error' => '' ];
    }

    /* ───────────────────────── کمک‌کارهای ffmpeg/موقت ───────────────────────── */

    /** آیا exec و ffmpeg هر دو در دسترس‌اند؟ */
    public static function ffmpeg_ready(): bool {
        return self::exec_available() && self::find_ffmpeg() !== '';
    }

    private static function exec_available(): bool {
        if ( ! function_exists( 'exec' ) ) return false;
        $disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
        return ! in_array( 'exec', $disabled, true );
    }

    /** یافتنِ مسیرِ باینریِ ffmpeg (با کش) */
    private static function find_ffmpeg(): string {
        static $cached = null;
        if ( $cached !== null ) return $cached;

        // امکانِ تنظیمِ دستی توسطِ مدیر: define('GRB_FFMPEG_PATH', '/usr/bin/ffmpeg')
        if ( defined( 'GRB_FFMPEG_PATH' ) && is_file( GRB_FFMPEG_PATH ) ) {
            return $cached = GRB_FFMPEG_PATH;
        }
        if ( ! self::exec_available() ) return $cached = '';

        // مسیرهای متداول
        foreach ( [ '/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/opt/bin/ffmpeg', '/opt/homebrew/bin/ffmpeg' ] as $cand ) {
            if ( is_file( $cand ) && is_executable( $cand ) ) return $cached = $cand;
        }
        // جست‌وجو با which
        $which = @shell_exec( 'command -v ffmpeg 2>/dev/null' );
        $which = is_string( $which ) ? trim( $which ) : '';
        if ( $which !== '' && is_file( $which ) ) return $cached = $which;

        return $cached = '';
    }

    /** ریشه‌ی پوشه‌ی موقت */
    private static function tmp_base(): string {
        if ( function_exists( 'get_temp_dir' ) ) return rtrim( get_temp_dir(), '/\\' );
        return rtrim( sys_get_temp_dir(), '/\\' );
    }

    /** حذفِ بازگشتیِ پوشه‌ی موقت */
    private static function rrmdir( string $dir ): void {
        if ( ! is_dir( $dir ) ) return;
        foreach ( (array) glob( $dir . '/*' ) as $f ) {
            if ( is_file( $f ) ) @unlink( $f );
        }
        @rmdir( $dir );
    }

    /** مسیرِ فونتِ فارسی (Bold ترجیح دارد) */
    private static function font_path(): string {
        $base = defined( 'GRB_PATH' ) ? GRB_PATH : ( __DIR__ . '/../' );
        foreach ( [ 'Vazirmatn-Bold.ttf', 'Vazirmatn-Medium.ttf' ] as $f ) {
            $p = $base . 'assets/fonts/' . $f;
            if ( is_file( $p ) ) return $p;
        }
        return '';
    }

    /** انتخابِ پالتِ رنگ بر اساسِ متن (هر متن، رنگِ متفاوت) */
    private static function pick_palette( string $seed ): array {
        $sets = [
            [ [120,80,220],  [40,150,235],  [235,80,160],  [255,160,40] ],   // بنفش‌آبی‌صورتی
            [ [16,160,140],  [30,110,190],  [70,200,180],  [20,90,150]  ],   // فیروزه‌ای
            [ [230,70,90],   [250,150,40],  [200,40,120],  [255,120,70] ],   // گرم/آتشین
            [ [60,90,200],   [120,60,200],  [40,180,210],  [90,70,230]  ],   // نیلی
            [ [25,135,80],   [120,180,40],  [200,180,40],  [40,160,120] ],   // سبز/طلایی
            [ [40,50,80],    [90,60,160],   [200,60,150],  [60,120,200] ],   // شب‌رنگ
        ];
        $idx = abs( crc32( $seed ) ) % count( $sets );
        return $sets[ $idx ];
    }

    /* ───────────────────────── شکل‌دهیِ متنِ فارسی/عربی ───────────────────────── */

    private static function forms_table(): array {
        return [
            'ا'=>[0xFE8D,0xFE8E], 'آ'=>[0xFE81,0xFE82], 'أ'=>[0xFE83,0xFE84],
            'إ'=>[0xFE87,0xFE88], 'ٱ'=>[0xFE8D,0xFE8E],
            'ب'=>[0xFE8F,0xFE90,0xFE91,0xFE92], 'پ'=>[0xFB56,0xFB57,0xFB58,0xFB59],
            'ت'=>[0xFE95,0xFE96,0xFE97,0xFE98], 'ث'=>[0xFE99,0xFE9A,0xFE9B,0xFE9C],
            'ج'=>[0xFE9D,0xFE9E,0xFE9F,0xFEA0], 'چ'=>[0xFB7A,0xFB7B,0xFB7C,0xFB7D],
            'ح'=>[0xFEA1,0xFEA2,0xFEA3,0xFEA4], 'خ'=>[0xFEA5,0xFEA6,0xFEA7,0xFEA8],
            'د'=>[0xFEA9,0xFEAA], 'ذ'=>[0xFEAB,0xFEAC], 'ر'=>[0xFEAD,0xFEAE],
            'ز'=>[0xFEAF,0xFEB0], 'ژ'=>[0xFB8A,0xFB8B],
            'س'=>[0xFEB1,0xFEB2,0xFEB3,0xFEB4], 'ش'=>[0xFEB5,0xFEB6,0xFEB7,0xFEB8],
            'ص'=>[0xFEB9,0xFEBA,0xFEBB,0xFEBC], 'ض'=>[0xFEBD,0xFEBE,0xFEBF,0xFEC0],
            'ط'=>[0xFEC1,0xFEC2,0xFEC3,0xFEC4], 'ظ'=>[0xFEC5,0xFEC6,0xFEC7,0xFEC8],
            'ع'=>[0xFEC9,0xFECA,0xFECB,0xFECC], 'غ'=>[0xFECD,0xFECE,0xFECF,0xFED0],
            'ف'=>[0xFED1,0xFED2,0xFED3,0xFED4], 'ق'=>[0xFED5,0xFED6,0xFED7,0xFED8],
            'ک'=>[0xFB8E,0xFB8F,0xFB90,0xFB91], 'ك'=>[0xFED9,0xFEDA,0xFEDB,0xFEDC],
            'گ'=>[0xFB92,0xFB93,0xFB94,0xFB95],
            'ل'=>[0xFEDD,0xFEDE,0xFEDF,0xFEE0], 'م'=>[0xFEE1,0xFEE2,0xFEE3,0xFEE4],
            'ن'=>[0xFEE5,0xFEE6,0xFEE7,0xFEE8], 'ه'=>[0xFEE9,0xFEEA,0xFEEB,0xFEEC],
            'و'=>[0xFEED,0xFEEE], 'ؤ'=>[0xFE85,0xFE86],
            'ی'=>[0xFBFC,0xFBFD,0xFBFE,0xFBFF], 'ي'=>[0xFEF1,0xFEF2,0xFEF3,0xFEF4],
            'ئ'=>[0xFE89,0xFE8A,0xFE8B,0xFE8C], 'ى'=>[0xFEEF,0xFEF0],
            'ة'=>[0xFE93,0xFE94], 'ء'=>[0xFE80],
        ];
    }

    private static function lamalef(): array {
        return [
            'ا'=>[0xFEFB,0xFEFC], 'آ'=>[0xFEF5,0xFEF6],
            'أ'=>[0xFEF7,0xFEF8], 'إ'=>[0xFEF9,0xFEFA],
        ];
    }

    private static function is_arabic_letter( string $ch ): bool {
        return isset( self::forms_table()[ $ch ] );
    }

    /** آیا این حرف به حرفِ بعدی (در ترتیبِ منطقی) می‌چسبد؟ (یعنی ۴-فرمی است) */
    private static function joins_next( string $ch ): bool {
        $t = self::forms_table();
        return isset( $t[ $ch ] ) && count( $t[ $ch ] ) === 4;
    }

    /** تبدیلِ رشته‌ی منطقی به رشته‌ی بصری (آماده برای imagettftext) */
    public static function shape( string $text ): string {
        if ( $text === '' ) return '';
        $chars   = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
        $n       = count( $chars );
        $table   = self::forms_table();
        $lamalef = self::lamalef();

        $out = [];
        $i   = 0;
        while ( $i < $n ) {
            $ch = $chars[ $i ];

            // ترکیبِ لام-الف → یک گلیف
            if ( $ch === 'ل' && $i + 1 < $n && isset( $lamalef[ $chars[ $i + 1 ] ] ) ) {
                $prev_joins = self::joins_next( $i > 0 ? $chars[ $i - 1 ] : '' );
                $pair  = $lamalef[ $chars[ $i + 1 ] ];
                $glyph = $prev_joins ? $pair[1] : $pair[0];
                $out[] = [ 'rtl', self::cp( $glyph ) ];
                $i += 2;
                continue;
            }

            if ( isset( $table[ $ch ] ) ) {
                $forms      = $table[ $ch ];
                $prev       = $i > 0 ? $chars[ $i - 1 ] : '';
                $next       = $i + 1 < $n ? $chars[ $i + 1 ] : '';
                $prev_joins = self::joins_next( $prev );
                $this_joins = ( count( $forms ) === 4 ) && self::is_arabic_letter( $next );

                if ( $prev_joins && $this_joins )       $glyph = $forms[3] ?? $forms[1]; // medial
                elseif ( $prev_joins && ! $this_joins ) $glyph = $forms[1];               // final
                elseif ( ! $prev_joins && $this_joins ) $glyph = $forms[2] ?? $forms[0];  // initial
                else                                     $glyph = $forms[0];               // isolated

                $out[] = [ 'rtl', self::cp( $glyph ) ];
                $i++;
                continue;
            }

            // فاصله/علائمِ خنثی → جهتِ پایه (RTL)
            if ( preg_match( '/^[\s؟،؛«»…ـ]$/u', $ch ) ) {
                $out[] = [ 'rtl', $ch ];
                $i++;
                continue;
            }

            // عدد/لاتین/سایر → LTR (ترتیبِ داخلی حفظ می‌شود)
            $out[] = [ 'ltr', $ch ];
            $i++;
        }

        return self::reorder_rtl( $out );
    }

    /** بازچینیِ بصریِ RTL با حفظِ ترتیبِ داخلیِ دنباله‌های LTR */
    private static function reorder_rtl( array $tokens ): string {
        $result  = '';
        $ltr_buf = [];
        $flush   = function() use ( &$ltr_buf, &$result ) {
            if ( ! $ltr_buf ) return;
            $result  = implode( '', $ltr_buf ) . $result;
            $ltr_buf = [];
        };
        foreach ( $tokens as $tok ) {
            if ( $tok[0] === 'ltr' ) {
                $ltr_buf[] = $tok[1];
            } else {
                $flush();
                $result = $tok[1] . $result;
            }
        }
        $flush();
        return $result;
    }

    /** codepoint → UTF-8 (بدونِ توابعِ منسوخ) */
    private static function cp( int $code ): string {
        if ( $code <= 0x7F )   return chr( $code );
        if ( $code <= 0x7FF )  return chr( 0xC0 | ( $code >> 6 ) ) . chr( 0x80 | ( $code & 0x3F ) );
        if ( $code <= 0xFFFF ) return chr( 0xE0 | ( $code >> 12 ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
        return chr( 0xF0 | ( $code >> 18 ) ) . chr( 0x80 | ( ( $code >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
    }

    /** شکستنِ متن به خطوطی که در عرضِ مشخص جا شوند؛ خروجی: خطوطِ شکل‌داده‌شده */
    public static function wrap_lines( string $logical, string $font, float $size, int $max_width ): array {
        $logical = trim( preg_replace( '/\s+/u', ' ', $logical ) );
        if ( $logical === '' ) return [];
        $words = explode( ' ', $logical );
        $lines = [];
        $cur   = '';
        foreach ( $words as $w ) {
            if ( $w === '' ) continue;
            $try    = $cur === '' ? $w : ( $cur . ' ' . $w );
            $bb     = imagettfbbox( $size, 0, $font, self::shape( $try ) );
            $width  = abs( $bb[2] - $bb[0] );
            if ( $width <= $max_width || $cur === '' ) {
                $cur = $try;
            } else {
                $lines[] = $cur;
                $cur     = $w;
            }
        }
        if ( $cur !== '' ) $lines[] = $cur;
        // محدودیتِ تعدادِ خطوط
        $lines = array_slice( $lines, 0, 6 );
        return array_map( [ __CLASS__, 'shape' ], $lines );
    }

    /* ───────────────────────── ساختِ فریم ───────────────────────── */

    private static function render_frame( array $shaped_lines, string $font, float $size, float $t, array $palette ) {
        $W = self::W; $H = self::H;
        $im = imagecreatetruecolor( $W, $H );
        if ( ! $im ) return null;

        // گرادیانِ عمودیِ متحرک
        [ $c1, $c2 ] = self::gradient_colors( $palette, $t );
        for ( $y = 0; $y < $H; $y++ ) {
            $r  = $y / max( 1, $H - 1 );
            $rr = (int) round( $c1[0] + ( $c2[0] - $c1[0] ) * $r );
            $gg = (int) round( $c1[1] + ( $c2[1] - $c1[1] ) * $r );
            $bb = (int) round( $c1[2] + ( $c2[2] - $c1[2] ) * $r );
            $col = imagecolorallocate( $im, self::clamp( $rr ), self::clamp( $gg ), self::clamp( $bb ) );
            imagefilledrectangle( $im, 0, $y, $W, $y, $col );
        }

        // حباب‌های نورِ متحرک
        $spots = [ [0.2,0.25,90], [0.8,0.35,70], [0.5,0.8,110], [0.85,0.78,60] ];
        foreach ( $spots as $k => $s ) {
            $cx  = (int) round( $W * $s[0] + 30 * sin( ( $t + $k * 0.2 ) * 2 * M_PI ) );
            $cy  = (int) round( $H * $s[1] + 24 * cos( ( $t + $k * 0.3 ) * 2 * M_PI ) );
            $col = imagecolorallocatealpha( $im, 255, 255, 255, 112 );
            imagefilledellipse( $im, $cx, $cy, (int) $s[2], (int) $s[2], $col );
        }

        // متنِ وسط‌چین با سایه و پالسِ ملایم
        $line_h  = (int) round( $size * 1.55 );
        $total_h = $line_h * max( 1, count( $shaped_lines ) );
        $start_y = (int) round( ( $H - $total_h ) / 2 + $size );

        $pulse      = self::clamp( (int) round( 235 + 20 * sin( $t * 2 * M_PI ) ), 205, 255 );
        $text_col   = imagecolorallocate( $im, $pulse, $pulse, $pulse );
        $shadow_col = imagecolorallocatealpha( $im, 0, 0, 0, 55 );

        $y = $start_y;
        foreach ( $shaped_lines as $line ) {
            $bb = imagettfbbox( $size, 0, $font, $line );
            $tw = abs( $bb[2] - $bb[0] );
            $x  = (int) round( ( $W - $tw ) / 2 );
            imagettftext( $im, $size, 0, $x + 2, $y + 2, $shadow_col, $font, $line );
            imagettftext( $im, $size, 0, $x, $y, $text_col, $font, $line );
            $y += $line_h;
        }

        return $im;
    }

    private static function gradient_colors( array $palette, float $t ): array {
        $n   = count( $palette );
        $pos = $t * $n;
        $i   = (int) floor( $pos ) % $n;
        $j   = ( $i + 1 ) % $n;
        $f   = $pos - floor( $pos );
        $a   = $palette[ $i ];
        $b   = $palette[ $j ];
        $mix = function( $x, $y ) use ( $f ) { return $x + ( $y - $x ) * $f; };
        $top = [ $mix($a[0],$b[0]), $mix($a[1],$b[1]), $mix($a[2],$b[2]) ];
        $bot = [ $top[0]*0.45, $top[1]*0.45, $top[2]*0.55 ];
        return [ $top, $bot ];
    }

    private static function clamp( int $v, int $min = 0, int $max = 255 ): int {
        return max( $min, min( $max, $v ) );
    }

    /* ───────────────────────── انکودرِ گیفِ متحرک ───────────────────────── */
    // ادغامِ چند GIFِ تک‌فریمیِ GD در یک گیفِ متحرکِ GIF89a.

    public static function encode_animated( array $frames, array $delays, int $loop = 0 ): string {
        if ( ! $frames ) return '';
        $first = $frames[0];
        if ( strlen( $first ) < 13 ) return '';

        $out = 'GIF89a';

        // Logical Screen Descriptor + Global Color Table از فریمِ اول
        $lsd      = substr( $first, 6, 7 );
        $packed   = ord( $lsd[4] );
        $gct_flag = ( $packed & 0x80 ) ? 1 : 0;
        $gct_size = 2 << ( $packed & 0x07 );
        $gct      = $gct_flag ? substr( $first, 13, 3 * $gct_size ) : '';

        $out .= $lsd . $gct;

        // NETSCAPE2.0 → حلقه
        $out .= "\x21\xFF\x0B" . 'NETSCAPE2.0' . "\x03\x01"
              . chr( $loop & 0xFF ) . chr( ( $loop >> 8 ) & 0xFF ) . "\x00";

        foreach ( $frames as $idx => $bin ) {
            $delay = isset( $delays[ $idx ] ) ? max( 2, (int) $delays[ $idx ] ) : 10;
            $len   = strlen( $bin );
            $off   = 13 + ( $gct_flag ? 3 * $gct_size : 0 );

            $img_block   = '';
            $transparent = -1;

            while ( $off < $len ) {
                $sep = ord( $bin[ $off ] );
                if ( $sep === 0x21 ) {              // Extension
                    $label = ord( $bin[ $off + 1 ] );
                    if ( $label === 0xF9 ) {        // Graphic Control → شفافیت
                        $bsize = ord( $bin[ $off + 2 ] );
                        $gce   = substr( $bin, $off + 3, $bsize );
                        if ( strlen( $gce ) >= 4 && ( ord( $gce[0] ) & 0x01 ) ) {
                            $transparent = ord( $gce[3] );
                        }
                        $off += 3 + $bsize;
                        while ( $off < $len && ord( $bin[ $off ] ) !== 0x00 ) { $off += 1 + ord( $bin[ $off ] ); }
                        $off += 1;
                    } else {                         // پرشِ سایرِ اکستنشن‌ها
                        $off += 2;
                        while ( $off < $len && ord( $bin[ $off ] ) !== 0x00 ) { $off += 1 + ord( $bin[ $off ] ); }
                        $off += 1;
                    }
                } elseif ( $sep === 0x2C ) {         // Image Descriptor
                    $ipacked  = ord( $bin[ $off + 9 ] );
                    $lct_flag = ( $ipacked & 0x80 ) ? 1 : 0;
                    $lct_size = 2 << ( $ipacked & 0x07 );
                    $p = $off + 10 + ( $lct_flag ? 3 * $lct_size : 0 );
                    $p += 1;                          // LZW min code size
                    while ( $p < $len && ord( $bin[ $p ] ) !== 0x00 ) { $p += 1 + ord( $bin[ $p ] ); }
                    $p += 1;                          // terminator
                    $img_block = substr( $bin, $off, $p - $off );
                    break;
                } elseif ( $sep === 0x3B ) {
                    break;
                } else {
                    $off++;
                }
            }

            if ( $img_block === '' ) continue;

            $tflag  = $transparent >= 0 ? 0x01 : 0x00;
            $tindex = $transparent >= 0 ? $transparent : 0;
            $gce    = "\x21\xF9\x04" . chr( $tflag )
                    . chr( $delay & 0xFF ) . chr( ( $delay >> 8 ) & 0xFF )
                    . chr( $tindex ) . "\x00";

            $out .= $gce . $img_block;
        }

        $out .= "\x3B";
        return $out;
    }
}
