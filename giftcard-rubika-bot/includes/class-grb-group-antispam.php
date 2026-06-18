<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupAntiSpam — سیستم ضد اسپم پیشرفته
 *
 * • حذف خودکار پیام‌های تبلیغاتی + لینک‌های غیرمجاز + @یوزرنیم
 * • ضد فلود (محدودیت پیام در بازه‌ی زمانی) + ضد پیام تکراری
 * • فیلتر کلمات ممنوعه (قابل مدیریت از گروه و پنل)
 * • حذف شماره تماس و شناسه‌های تبلیغاتی
 * • ضد فوروارد + قفل عکس/ویدئو/فایل/استیکر/گیف/ویس
 * • تشخیص و علامت‌گذاری حساب‌های مشکوک
 */
class GRB_GroupAntiSpam {

    const URL_REGEX   = '~(?i)\b((?:https?://|www\.)[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)+(?:[/?#][^\s]*)?|[a-z0-9\-]+\.(?:com|ir|net|org|me|io|info|xyz|shop)(?:/[^\s]*)?)~u';
    const USER_REGEX  = '#(?<!\w)@[a-zA-Z0-9_]{3,32}(?!\w)#u';
    const PHONE_REGEX = '/(?<!\d)(\+?98|0098|0)?9\d{2}[\s\-]?\d{3}[\s\-]?\d{4}(?!\d)/u';

    /** عبارات رایج تبلیغاتی */
    private static function ad_patterns(): array {
        return [
            '/تبلیغ(ات)?\s*(پذیرفته|انجام|قبول)/u',
            '/(جهت|برای)\s*تبلیغ/u',
            '/کسب\s*درآمد\s*(میلیونی|تضمینی|آسان)/u',
            '/(افزایش|خرید)\s*(ممبر|فالوور|بازدید|سین)/u',
            '/خرید\s*و\s*فروش\s*(کانال|گروه|پیج)/u',
            '/(rubika\.ir\/joing|rubika\.ir\/join)/iu',
            '/درآمد\s*(روزانه|روزی)\s*\d/u',
            '/(لینک|آیدی)\s*(زیر|بالا)\s*(عضو|جوین)/u',
        ];
    }

    /** پاسخ بررسی: ['violated'=>bool,'reason'=>str,'warn'=>bool,'mute_minutes'=>int] */
    public static function check( string $chat_id, string $sender_id, string $text, array $msg ): array {
        $no = [ 'violated' => false, 'reason' => '', 'warn' => false, 'mute_minutes' => 0 ];
        if ( ! class_exists('GRB_GroupSettings') ) return $no;

        $S = 'GRB_GroupSettings';

        /* ── قفل مدیا ── */
        $media_type = self::detect_media_type( $msg );
        if ( $media_type !== '' ) {
            $map = [
                'photo'   => [ 'lock_photo',   'ارسال عکس مجاز نیست' ],
                'video'   => [ 'lock_video',   'ارسال ویدئو مجاز نیست' ],
                'file'    => [ 'lock_file',    'ارسال فایل مجاز نیست' ],
                'sticker' => [ 'lock_sticker', 'ارسال استیکر مجاز نیست' ],
                'gif'     => [ 'lock_gif',     'ارسال گیف مجاز نیست' ],
                'voice'   => [ 'lock_voice',   'ارسال ویس مجاز نیست' ],
            ];
            if ( isset( $map[ $media_type ] ) && $S::is_on( $chat_id, $map[ $media_type ][0] ) ) {
                return [ 'violated' => true, 'reason' => $map[ $media_type ][1], 'warn' => false, 'mute_minutes' => 0 ];
            }
        }

        /* ── ضد فوروارد ── */
        $is_forward = ! empty( $msg['forwarded_from'] ) || ! empty( $msg['forwarded_no_link'] );
        if ( $is_forward && $S::is_on( $chat_id, 'anti_forward' ) ) {
            return [ 'violated' => true, 'reason' => 'فوروارد مجاز نیست', 'warn' => false, 'mute_minutes' => 0 ];
        }

        if ( $text !== '' ) {
            /* ── ضد لینک ── */
            if ( $S::is_on( $chat_id, 'anti_link' ) && preg_match( self::URL_REGEX, $text ) ) {
                return [ 'violated' => true, 'reason' => 'ارسال لینک مجاز نیست', 'warn' => true, 'mute_minutes' => 0 ];
            }
            /* ── ضد یوزرنیم ── */
            if ( $S::is_on( $chat_id, 'anti_username' ) && preg_match( self::USER_REGEX, $text ) ) {
                return [ 'violated' => true, 'reason' => 'ارسال یوزرنیم مجاز نیست', 'warn' => true, 'mute_minutes' => 0 ];
            }
            /* ── ضد شماره تماس ── */
            if ( $S::is_on( $chat_id, 'anti_phone' ) && preg_match( self::PHONE_REGEX, self::normalize_digits( $text ) ) ) {
                return [ 'violated' => true, 'reason' => 'ارسال شماره تماس مجاز نیست', 'warn' => true, 'mute_minutes' => 0 ];
            }
            /* ── ضد تبلیغ ── */
            if ( $S::is_on( $chat_id, 'anti_ad' ) ) {
                foreach ( self::ad_patterns() as $p ) {
                    if ( preg_match( $p, $text ) ) {
                        return [ 'violated' => true, 'reason' => 'پیام تبلیغاتی شناسایی شد', 'warn' => true, 'mute_minutes' => 0 ];
                    }
                }
            }
            /* ── کلمات ممنوعه ── */
            if ( $S::is_on( $chat_id, 'anti_words' ) ) {
                $words = (array) $S::get( $chat_id, 'banned_words', [] );
                $lower = mb_strtolower( $text );
                foreach ( $words as $w ) {
                    $w = trim( (string) $w );
                    if ( $w !== '' && mb_stripos( $lower, mb_strtolower( $w ) ) !== false ) {
                        return [ 'violated' => true, 'reason' => 'استفاده از کلمه‌ی ممنوعه', 'warn' => true, 'mute_minutes' => 0 ];
                    }
                }
            }
            /* ── ضد پیام تکراری ── */
            if ( $S::is_on( $chat_id, 'anti_duplicate' ) && mb_strlen( $text ) >= 5 ) {
                $win  = max( 10, (int) $S::get( $chat_id, 'dup_window', 60 ) );
                $hash = md5( mb_strtolower( preg_replace('/\s+/u', ' ', $text) ) );
                $key  = 'grb_dup_' . substr( md5( $chat_id . '|' . $sender_id . '|' . $hash ), 0, 20 );
                if ( get_transient( $key ) ) {
                    return [ 'violated' => true, 'reason' => 'پیام تکراری', 'warn' => false, 'mute_minutes' => 0 ];
                }
                set_transient( $key, 1, $win );
            }
        }

        /* ── ضد فلود ── */
        if ( $S::is_on( $chat_id, 'anti_flood' ) ) {
            $n   = max( 2, (int) $S::get( $chat_id, 'flood_count', 5 ) );
            $sec = max( 3, (int) $S::get( $chat_id, 'flood_seconds', 10 ) );
            $key = 'grb_fl_' . substr( md5( $chat_id . '|' . $sender_id ), 0, 20 );
            $cnt = (int) get_transient( $key );
            $cnt++;
            set_transient( $key, $cnt, $sec );
            if ( $cnt > $n ) {
                delete_transient( $key );
                $mute = max( 1, (int) $S::get( $chat_id, 'flood_mute_minutes', 10 ) );
                return [ 'violated' => true, 'reason' => "فلود ({$cnt} پیام در {$sec} ثانیه)", 'warn' => false, 'mute_minutes' => $mute ];
            }
        }

        return $no;
    }

    /**
     * ⭐ تشخیص حساب مشکوک: کاربری که به‌تازگی عضو شده و در اولین پیام‌هایش
     * لینک/یوزرنیم/تبلیغ می‌فرستد یا در گروه‌های دیگر سابقه‌ی زیاد تخلف دارد.
     * خروجی: '' یا دلیل مشکوک بودن.
     */
    public static function suspicious_reason( string $chat_id, string $sender_id, string $text ): string {
        if ( ! class_exists('GRB_GroupSettings') || ! GRB_GroupSettings::is_on( $chat_id, 'suspicious_guard' ) ) return '';

        global $wpdb;

        $has_promo = $text !== '' && (
            preg_match( self::URL_REGEX, $text ) ||
            preg_match( self::USER_REGEX, $text )
        );

        // عضو جدید؟ (کمتر از ۲۴ ساعت)
        $member = $wpdb->get_row( $wpdb->prepare(
            "SELECT joined_at FROM {$wpdb->prefix}grb_group_members WHERE group_chat_id=%s AND user_guid=%s LIMIT 1",
            $chat_id, $sender_id
        ) );
        $is_new = $member && $member->joined_at
                && ( strtotime( current_time('mysql') ) - strtotime( $member->joined_at ) ) < DAY_IN_SECONDS;

        if ( $is_new && $has_promo ) {
            return 'عضو جدید با ارسال لینک/یوزرنیم در اولین پیام‌ها';
        }

        // سابقه‌ی سنگین بین‌گروهی
        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_group_violations WHERE user_guid=%s AND vtype IN ('ban','spam')",
            $sender_id
        ) );
        if ( $total >= 5 ) {
            return "سابقه‌ی {$total} بن/اسپم در گروه‌های دیگر";
        }
        return '';
    }

    /** تشخیص نوع مدیای پیام روبیکا از روی file_inline / استیکر */
    public static function detect_media_type( array $msg ): string {
        if ( ! empty( $msg['sticker'] ) ) return 'sticker';

        $fi = $msg['file_inline'] ?? null;
        if ( ! is_array( $fi ) ) return '';

        $type = strtolower( (string)( $fi['type'] ?? '' ) );
        $name = strtolower( (string)( $fi['file_name'] ?? '' ) );
        $mime = strtolower( (string)( $fi['mime'] ?? '' ) );

        if ( $type === 'image' || strpos( $mime, 'image/' ) === 0 ) {
            if ( $type === 'gif' || substr( $name, -4 ) === '.gif' ) return 'gif';
            return 'photo';
        }
        if ( $type === 'gif' )   return 'gif';
        if ( $type === 'video' || strpos( $mime, 'video/' ) === 0 ) return 'video';
        if ( $type === 'voice' || $type === 'music' || strpos( $mime, 'audio/' ) === 0 ) return 'voice';
        return 'file';
    }

    public static function normalize_digits( string $s ): string {
        return strtr( $s, [
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
        ] );
    }

    /* ───────────────────────── مدیریت کلمات ممنوعه ───────────────────────── */

    public static function add_word( string $chat_id, string $word ): bool {
        $word = trim( $word );
        if ( $word === '' ) return false;
        $words = (array) GRB_GroupSettings::get( $chat_id, 'banned_words', [] );
        if ( in_array( $word, $words, true ) ) return false;
        $words[] = $word;
        GRB_GroupSettings::set( $chat_id, 'banned_words', array_values( $words ) );
        return true;
    }

    public static function remove_word( string $chat_id, string $word ): bool {
        $word  = trim( $word );
        $words = (array) GRB_GroupSettings::get( $chat_id, 'banned_words', [] );
        $new   = array_values( array_filter( $words, function( $w ) use ( $word ) { return $w !== $word; } ) );
        if ( count( $new ) === count( $words ) ) return false;
        GRB_GroupSettings::set( $chat_id, 'banned_words', $new );
        return true;
    }

    public static function list_words_text( string $chat_id ): string {
        $words = (array) GRB_GroupSettings::get( $chat_id, 'banned_words', [] );
        if ( ! $words ) return "📝 لیست کلمات ممنوعه خالی است.\nبا «افزودن کلمه <کلمه>» اضافه کنید.";
        return "📝 کلمات ممنوعه (" . count( $words ) . "):\n• " . implode( "\n• ", $words );
    }
}
