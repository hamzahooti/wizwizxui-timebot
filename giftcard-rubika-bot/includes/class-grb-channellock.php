<?php
/**
 * GRB_ChannelLock — قفل کانال برای ربات روبیکا
 * کاربر باید قبل از استفاده از ربات، عضو کانال بشه.
 * تأیید با دکمه دستی توسط خود کاربر.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_ChannelLock {

    const OPT_ENABLED       = 'grb_chlock_enabled';
    const OPT_CHANNEL_LINK  = 'grb_chlock_channel_link';
    const OPT_CHANNEL_NAME  = 'grb_chlock_channel_name';
    const OPT_CHANNELS      = 'grb_chlock_channels';   // چند کانال (هر خط یک کانال)
    const OPT_MESSAGE       = 'grb_chlock_message';
    const OPT_SCOPE         = 'grb_chlock_scope';   // 'all' (کل ربات) | 'trial' (فقط دکمه تست)
    const OPT_RECHECK_HOURS = 'grb_chlock_recheck_hours'; // بازه‌ی بازبینی مجدد (ساعت)؛ 0=غیرفعال
    const META_VERIFIED     = 'grb_chlock_verified';
    const META_FIRST_CHECK  = 'grb_chlock_first_check';

    public static function is_enabled(): bool {
        return (int) get_option( self::OPT_ENABLED, 0 ) === 1;
    }

    /**
     * از ورودی (یوزرنیم / @یوزرنیم / لینک) فقط یوزرنیمِ خالص رو بیرون می‌کشه.
     */
    public static function extract_username( string $s ): string {
        $s = trim( $s );
        if ( $s === '' ) return '';
        $s = preg_replace( '~^https?://~i', '', $s );
        $s = preg_replace( '~^(www\.)?rubika\.ir/~i', '', $s );
        $s = ltrim( $s, '@/' );
        $parts = preg_split( '~[/\s?]~', $s );
        return $parts[0] ?? $s;
    }

    /**
     * لیست کانال‌های قفل. هر آیتم: ['username'=>..., 'link'=>...]
     * با تنظیم قدیمیِ تک‌کاناله هم سازگاره.
     */
    public static function get_channels(): array {
        $raw   = trim( (string) get_option( self::OPT_CHANNELS, '' ) );
        $items = $raw !== '' ? preg_split( '/[\r\n,]+/', $raw ) : [];
        $items = array_filter( array_map( 'trim', (array) $items ) );

        // سازگاری با تنظیم قدیمیِ تک‌کاناله
        if ( empty($items) ) {
            $old = self::get_channel_name() ?: self::get_channel_link();
            if ( $old ) $items = [ $old ];
        }

        $out = [];
        $seen = [];
        foreach ( $items as $it ) {
            $u = self::extract_username( $it );
            if ( $u === '' || isset($seen[ strtolower($u) ]) ) continue;
            $seen[ strtolower($u) ] = 1;
            $out[] = [ 'username' => $u, 'link' => 'https://rubika.ir/' . $u ];
        }
        return $out;
    }

    /**
     * دامنه‌ی قفل: 'all' = کل ربات (پیش‌فرض) | 'trial' = فقط دکمه‌ی کانفیگ رایگان
     */
    public static function get_scope(): string {
        $s = (string) get_option( self::OPT_SCOPE, 'all' );
        return $s === 'trial' ? 'trial' : 'all';
    }

    public static function get_channel_link(): string {
        return (string) get_option( self::OPT_CHANNEL_LINK, '' );
    }

    public static function get_channel_name(): string {
        return (string) get_option( self::OPT_CHANNEL_NAME, '@BlueNet_ir' );
    }

    public static function get_message(): string {
        $default = "🔒 *برای استفاده از ربات، ابتدا عضو کانال ما شوید*\n\n"
                 . "📢 کانال ما: {channel_name}\n\n"
                 . "1️⃣ ابتدا روی لینک زیر بزنید و عضو کانال شوید:\n"
                 . "{channel_link}\n\n"
                 . "2️⃣ سپس روی دکمه «✅ عضو شدم» بزنید تا وارد ربات شوید.";
        $saved = get_option( self::OPT_MESSAGE, '' );
        return $saved ?: $default;
    }

    /**
     * چک می‌کنه آیا کاربر قبلاً یک بار دکمه «عضو شدم» زده (بار اول)
     */
    public static function has_first_check( string $chat_id ): bool {
        global $wpdb;
        $val = $wpdb->get_var( $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->prefix}grb_user_meta
             WHERE chat_id=%s AND meta_key=%s LIMIT 1",
            $chat_id, self::META_FIRST_CHECK
        ));
        return $val === '1';
    }

    public static function mark_first_check( string $chat_id ): void {
        global $wpdb;
        $table = $wpdb->prefix . 'grb_user_meta';
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE chat_id=%s AND meta_key=%s LIMIT 1",
            $chat_id, self::META_FIRST_CHECK
        ));
        if ( $exists ) {
            $wpdb->update( $table,
                ['meta_value' => '1', 'updated_at' => current_time('mysql')],
                ['id' => (int)$exists]
            );
        } else {
            $wpdb->insert( $table, [
                'chat_id'    => $chat_id,
                'meta_key'   => self::META_FIRST_CHECK,
                'meta_value' => '1',
            ]);
        }
    }

    /**
     * ارسال پیام تأکید — بار اول که کاربر «عضو شدم» می‌زنه (حالت honor)
     */
    public static function send_confirm_message( string $chat_id ): void {
        $channels = self::get_channels();
        $msg = "❌ هنوز عضو نشدی!\n\nلطفاً اول عضو این کانال‌ها شو:\n\n";
        foreach ( $channels as $i => $ch ) {
            $msg .= ( $i + 1 ) . ') ' . $ch['link'] . "\n";
        }
        $msg .= "\nبعد یک بار دیگه روی «✅ عضو شدم» بزن 👇";

        $rows = [ [ GRB_API::inline_button('chlock:check', '✅ عضو شدم') ] ];
        GRB_API::send_message( $chat_id, $msg, null, GRB_API::chat_keypad($rows) );
    }

    /**
     * وقتی کاربر عضو بعضی کانال‌ها نیست — فقط همون‌هایی که عضو نشده رو نشون می‌ده
     */
    public static function send_not_member_message( string $chat_id, array $missing ): void {
        $msg = "❌ هنوز عضو این کانال‌ها نشدی:\n\n";
        foreach ( $missing as $i => $ch ) {
            $msg .= ( $i + 1 ) . ') ' . $ch['link'] . "\n";
        }
        $msg .= "\nاول عضو شو، بعد دوباره روی «✅ عضو شدم» بزن 👇";

        $rows = [ [ GRB_API::inline_button('chlock:check', '✅ عضو شدم') ] ];
        GRB_API::send_message( $chat_id, $msg, null, GRB_API::chat_keypad($rows) );
    }
    public static function is_user_verified( string $chat_id ): bool {
        return self::get_verified_at( $chat_id ) > 0;
    }

    /** زمان (timestamp) آخرین تأیید عضویت. صفر یعنی تأیید نشده. */
    public static function get_verified_at( string $chat_id ): int {
        global $wpdb;
        $val = $wpdb->get_var( $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->prefix}grb_user_meta
             WHERE chat_id=%s AND meta_key=%s LIMIT 1",
            $chat_id, self::META_VERIFIED
        ));
        return (int) $val;  // '1' قدیمی → 1 (بلافاصله بازبینی می‌شه)، timestamp جدید → عدد بزرگ
    }

    /** بازه‌ی بازبینی مجدد (ثانیه). 0 یعنی غیرفعال (یک‌بار تأیید، برای همیشه). */
    public static function get_recheck_interval(): int {
        $h = (int) get_option( self::OPT_RECHECK_HOURS, 6 );
        return $h > 0 ? $h * HOUR_IN_SECONDS : 0;
    }

    public static function is_recheck_enabled(): bool {
        return (int) get_option( self::OPT_RECHECK_HOURS, 6 ) > 0;
    }

    /** تأیید کاربر رو پاک می‌کنه (وقتی کانال رو ترک کرده) تا دوباره قفل بشه. */
    public static function clear_user_verified( string $chat_id ): void {
        global $wpdb;
        $table = $wpdb->prefix . 'grb_user_meta';
        $wpdb->delete( $table, [ 'chat_id'=>$chat_id, 'meta_key'=>self::META_VERIFIED ] );
        $wpdb->delete( $table, [ 'chat_id'=>$chat_id, 'meta_key'=>self::META_FIRST_CHECK ] );
    }

    /** پیام «کانال را ترک کردی» با لیست کانال‌هایی که باید دوباره عضو شه. */
    public static function send_left_channel_message( string $chat_id, array $missing ): void {
        $msg = "⚠️ شما کانال را ترک کرده‌اید!\n\nبرای ادامه‌ی استفاده از ربات باید دوباره عضو این کانال‌ها شوید:\n\n";
        foreach ( $missing as $i => $ch ) {
            $msg .= ( $i + 1 ) . ') ' . $ch['link'] . "\n";
        }
        $msg .= "\nبعد از عضویت دوباره، روی «✅ عضو شدم» بزن 👇";
        $rows = [ [ GRB_API::inline_button('chlock:check', '✅ عضو شدم') ] ];
        GRB_API::send_message( $chat_id, $msg, null, GRB_API::chat_keypad($rows) );
    }

    public static function mark_user_verified( string $chat_id ): void {
        global $wpdb;
        $table = $wpdb->prefix . 'grb_user_meta';
        $now   = (string) time();  // زمان تأیید (برای بازبینی دوره‌ای)

        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE chat_id=%s AND meta_key=%s LIMIT 1",
            $chat_id, self::META_VERIFIED
        ));

        if ( $exists ) {
            $wpdb->update( $table,
                ['meta_value' => $now, 'updated_at' => current_time('mysql')],
                ['id' => (int)$exists]
            );
        } else {
            $wpdb->insert( $table, [
                'chat_id'    => $chat_id,
                'meta_key'   => self::META_VERIFIED,
                'meta_value' => $now,
            ]);
        }
    }

    /**
     * نمایش پیام «اول عضو شو» با دکمه‌های کانال و عضو شدم
     */
    public static function send_lock_message( string $chat_id ): void {
        $channels = self::get_channels();

        // اگه کاربر متن دلخواه گذاشته و فقط یک کانال هست، از همون قالب قدیمی استفاده کن
        $custom = (string) get_option( self::OPT_MESSAGE, '' );
        if ( $custom !== '' && count($channels) <= 1 ) {
            $link = $channels[0]['link'] ?? self::get_channel_link();
            $name = $channels[0]['username'] ?? self::get_channel_name();
            $msg  = str_replace( ['{channel_link}', '{channel_name}'], [$link, $name], $custom );
        } else {
            $msg = "🔒 برای استفاده از ربات، اول باید عضو کانال‌های زیر بشی:\n\n";
            foreach ( $channels as $i => $ch ) {
                $msg .= ( $i + 1 ) . ') ' . $ch['link'] . "\n";
            }
            $msg .= "\nبعد از عضویت در همه، روی «✅ عضو شدم» بزن 👇";
        }

        $rows = [ [ GRB_API::inline_button('chlock:check', '✅ عضو شدم') ] ];
        GRB_API::send_message( $chat_id, $msg, null, GRB_API::chat_keypad($rows) );
    }
}
