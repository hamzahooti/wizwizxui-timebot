<?php
/**
 * GRB_GroupTexts — رجیستریِ متمرکزِ متن‌های مدیریت گروه.
 *
 * همه‌ی پیام‌هایی که ربات در گروه می‌فرستد اینجا با یک «کلید»، برچسب، متنِ
 * پیش‌فرض و متغیرهای مجاز تعریف می‌شوند. هر متن برای هر گروه جداگانه از طریقِ
 * پنلِ ربات قابلِ‌تنظیم است؛ اگر تنظیم نشده باشد، متنِ پیش‌فرض استفاده می‌شود.
 *
 * این طراحی باعث می‌شود افزودنِ متنِ جدیدِ قابلِ‌ویرایش فقط با اضافه‌کردنِ یک
 * ردیف به registry() ممکن باشد و پنل خودکار آن را نشان دهد.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_GroupTexts {

    /**
     * key => [ برچسب, متنِ پیش‌فرض, [متغیرها], دسته ]
     */
    public static function registry(): array {
        return [
            // ── اخطار ──
            'warn_text'        => [ '⨵ متن اخطار', '⨵ اخطار ارسال «{reason}» در این گروه مجاز نیست. ↺ <{count}/{limit}>', [ 'reason','count','limit' ], 'warn' ],
            'warn_ban_text'    => [ '⛔️ بن (سقف اخطار)', '⛔️ کاربر به دلیل تکمیل اخطارها بن شد.', [], 'warn' ],
            'warn_mute_text'   => [ '🔇 سکوت (سقف اخطار)', '🔇 کاربر به مدت {duration} سکوت شد.', [ 'duration' ], 'warn' ],

            // ── تأییدِ دستورات ──
            'ban_ok'           => [ '🚫 تأیید بن', "🚫 کاربر بن شد.\n⏱ مدت: {duration}\n📝 دلیل: {reason}", [ 'duration','reason' ], 'mod' ],
            'unban_ok'         => [ '✅ رفع بن', '✅ بن کاربر برداشته شد.', [], 'mod' ],
            'mute_ok'          => [ '🤐 تأیید سکوت', "🤐 کاربر در حالت سکوت قرار گرفت.\n⏱ مدت: {duration}\n📝 دلیل: {reason}", [ 'duration','reason' ], 'mod' ],
            'unmute_ok'        => [ '✅ رفع سکوت', '✅ سکوت کاربر برداشته شد.', [], 'mod' ],
            'warn_removed_ok'  => [ '✅ حذف اخطار', '✅ آخرین اخطار کاربر حذف شد.', [], 'mod' ],
            'nickname_ok'      => [ '🏷 ثبت لقب', '🏷 لقب «{title}» برای کاربر ثبت شد.', [ 'title' ], 'mod' ],
            'spam_mute_notice' => [ '🤐 سکوت ضداسپم', '🤐 به دلیل «{reason}»، کاربر به مدت {duration} در حالت سکوت قرار گرفت.', [ 'reason','duration' ], 'mod' ],

            // ── خطاها ──
            'err_no_target'      => [ '❌ هدف نامشخص', '❌ هدف مشخص نیست. روی پیامِ کاربر ریپلای کنید یا شناسه بدهید.', [], 'err' ],
            'err_admin_protected'=> [ '⛔️ محافظتِ مدیر', '⛔️ نمی‌توان روی مدیرِ گروه این کار را انجام داد.', [], 'err' ],
        ];
    }

    /** دسته‌ها برای نمایشِ مرتب در پنل. */
    public static function cats(): array {
        return [
            'warn' => '⨵ متن‌های اخطار',
            'mod'  => '👮 تأیید دستورات',
            'err'  => '❌ پیام‌های خطا',
        ];
    }

    /**
     * متنِ نهاییِ یک کلید را برمی‌گرداند (تنظیمِ گروه یا پیش‌فرض) با جایگذاریِ متغیرها.
     *
     * @param array $vars نگاشتِ نام‌متغیر => مقدار، مثلاً [ 'reason' => 'لینک' ]
     */
    public static function get( string $chat_id, string $key, array $vars = [] ): string {
        $reg = self::registry();
        $def = isset( $reg[ $key ] ) ? (string) $reg[ $key ][1] : '';

        $tpl = '';
        if ( class_exists( 'GRB_GroupSettings' ) ) {
            $tpl = (string) GRB_GroupSettings::get( $chat_id, $key, '' );
        }
        if ( trim( $tpl ) === '' ) $tpl = $def;

        if ( $vars ) {
            $rep = [];
            foreach ( $vars as $k => $v ) $rep[ '{' . $k . '}' ] = (string) $v;
            $tpl = strtr( $tpl, $rep );
        }
        return $tpl;
    }

    public static function label( string $key ): string {
        $reg = self::registry();
        return isset( $reg[ $key ] ) ? (string) $reg[ $key ][0] : $key;
    }

    public static function default_of( string $key ): string {
        $reg = self::registry();
        return isset( $reg[ $key ] ) ? (string) $reg[ $key ][1] : '';
    }

    public static function vars_of( string $key ): array {
        $reg = self::registry();
        return isset( $reg[ $key ] ) ? (array) $reg[ $key ][2] : [];
    }

    public static function is_valid( string $key ): bool {
        $reg = self::registry();
        return isset( $reg[ $key ] );
    }

    /** متنِ راهنمای متغیرها برای نمایش در حینِ ویرایش. */
    public static function vars_hint( string $key ): string {
        $vars = self::vars_of( $key );
        if ( ! $vars ) return '';
        return 'متغیرهای مجاز: ' . implode( ' ', array_map( function( $v ) { return '{' . $v . '}'; }, $vars ) );
    }
}
