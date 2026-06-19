<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupModes — حالت‌های خلاقانه‌ی کنترلِ گروه (بدونِ هوش مصنوعی)
 *
 *  ۱۹) حالت بحث (Slow Mode): هر کاربر فقط هر N ثانیه یک پیام        [توگل slow_mode]
 *  ۲۰) سکوت هوشمند: اگر سرعتِ پیام از حد گذشت، گروه موقتاً قفل می‌شود [توگل smart_silence]
 *  ۲۱) حالت مهمان: محدودیتِ موقت برای اعضای تازه‌وارد                 [توگل guest_mode]
 *
 * gate() از داخلِ pipeline برای کاربرانِ غیرمدیر صدا زده می‌شود؛
 * اگر true برگرداند یعنی پیام حذف و پردازش متوقف شده است.
 */
class GRB_GroupModes {

    /** تشخیصِ وجودِ لینک در متن (ساده) */
    private static function has_link( string $text ): bool {
        if ( $text === '' ) return false;
        if ( preg_match( '~https?://|www\.|t\.me/|rubika\.ir/|@[A-Za-z]~iu', $text ) ) return true;
        if ( preg_match( '~[\w-]+\.(ir|com|net|org|me|co|info|io)\b~iu', $text ) ) return true;
        return false;
    }

    /** آیا پیام رسانه/استیکر/فوروارد دارد */
    private static function has_media( array $msg ): bool {
        return ! empty( $msg['file_inline'] ) || ! empty( $msg['sticker'] )
            || ! empty( $msg['forwarded_from'] ) || ! empty( $msg['forwarded_no_link'] );
    }

    /**
     * دروازه‌ی حالت‌ها. خروجی true = پیام مدیریت/حذف شد و باید return شود.
     * فقط برای کاربرانِ غیرمدیر صدا زده می‌شود.
     */
    public static function gate( string $chat_id, string $guid, string $text, array $msg, string $message_id ): bool {
        if ( ! class_exists('GRB_GroupSettings') ) return false;

        // ─── ۲۰) سکوت هوشمند (گروه‌محور؛ اولویت بالا) ───
        if ( GRB_GroupSettings::is_on( $chat_id, 'smart_silence' ) ) {
            if ( self::smart_silence( $chat_id, $message_id ) ) return true;
        }

        // ─── ۲۱) حالت مهمان (اعضای تازه‌وارد) ───
        if ( GRB_GroupSettings::is_on( $chat_id, 'guest_mode' ) ) {
            if ( self::guest_gate( $chat_id, $guid, $text, $msg, $message_id ) ) return true;
        }

        // ─── 🆕 دعوت اجباری (نمایشی) از pipeline جداگانه فراخوانی می‌شود (غیرمسدودکننده) ───

        // ─── ۱۹) حالت بحث / Slow Mode ───
        if ( GRB_GroupSettings::is_on( $chat_id, 'slow_mode' ) ) {
            if ( self::slow_gate( $chat_id, $guid, $message_id ) ) return true;
        }

        return false;
    }

    /* ───────────────────────── سکوت هوشمند ───────────────────────── */

    private static function smart_silence( string $chat_id, string $message_id ): bool {
        $h = substr( md5( $chat_id ), 0, 16 );
        $until_key = 'grb_silence_until_' . $h;

        // اگر گروه در حالتِ سکوت است → حذف
        if ( get_transient( $until_key ) ) {
            if ( $message_id !== '' && class_exists('GRB_API') ) GRB_API::delete_message( $chat_id, $message_id );
            return true;
        }

        // شمارشِ سرعتِ پیام در پنجره‌ی ۳۰ ثانیه
        $rate_key = 'grb_silence_rate_' . $h;
        $rate = (int) get_transient( $rate_key ) + 1;
        set_transient( $rate_key, $rate, 30 );

        $threshold = (int) GRB_GroupSettings::get( $chat_id, 'silence_threshold', 25 );
        if ( $threshold > 0 && $rate >= $threshold ) {
            $cooldown = max( 15, (int) GRB_GroupSettings::get( $chat_id, 'silence_cooldown', 60 ) );
            set_transient( $until_key, 1, $cooldown );
            delete_transient( $rate_key );
            if ( class_exists('GRB_API') ) {
                $sec = $cooldown;
                GRB_API::send_message( $chat_id,
                    "🤫 سکوتِ هوشمند فعال شد.\nسرعتِ پیام‌ها خیلی بالا رفت؛ گروه برای {$sec} ثانیه آروم می‌مونه. ممنون از همکاری 🙏" );
            }
            if ( $message_id !== '' && class_exists('GRB_API') ) GRB_API::delete_message( $chat_id, $message_id );
            return true;
        }
        return false;
    }

    /* ───────────────────────── حالت مهمان ───────────────────────── */

    private static function guest_gate( string $chat_id, string $guid, string $text, array $msg, string $message_id ): bool {
        if ( ! class_exists('GRB_GroupMembers') ) return false;
        $mem = GRB_GroupMembers::get_member( $chat_id, $guid );
        if ( ! $mem || empty( $mem->joined_at ) ) return false;

        $hours = max( 1, (int) GRB_GroupSettings::get( $chat_id, 'guest_hours', 24 ) );
        $age_h = ( time() - strtotime( (string) $mem->joined_at ) ) / HOUR_IN_SECONDS;
        if ( $age_h > $hours ) return false; // دیگر مهمان نیست

        $reason = '';
        if ( (int) GRB_GroupSettings::get( $chat_id, 'guest_no_link', 1 ) === 1 && self::has_link( $text ) ) {
            $reason = 'ارسالِ لینک';
        } elseif ( (int) GRB_GroupSettings::get( $chat_id, 'guest_no_media', 1 ) === 1 && self::has_media( $msg ) ) {
            $reason = 'ارسالِ رسانه';
        } else {
            $limit = (int) GRB_GroupSettings::get( $chat_id, 'guest_msg_limit', 0 );
            if ( $limit > 0 ) {
                global $wpdb;
                $cnt = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT msg_count FROM " . $wpdb->prefix . "grb_group_activity
                     WHERE group_chat_id=%s AND user_guid=%s AND day=%s",
                    $chat_id, $guid, current_time('Y-m-d') ) );
                if ( $cnt > $limit ) $reason = 'عبور از سقفِ پیامِ مهمان';
            }
        }

        if ( $reason === '' ) return false;

        if ( $message_id !== '' && class_exists('GRB_API') ) GRB_API::delete_message( $chat_id, $message_id );
        // اعلانِ یک‌باره برای هر کاربر (کول‌داون)
        $tk = 'grb_guesthint_' . substr( md5( $chat_id . '|' . $guid ), 0, 18 );
        if ( ! get_transient( $tk ) ) {
            set_transient( $tk, 1, 600 );
            if ( class_exists('GRB_API') ) {
                $name = class_exists('GRB_GroupInsights') ? GRB_GroupInsights::name( $chat_id, $guid ) : '';
                GRB_API::send_message( $chat_id,
                    "👋 {$name} عزیز، خوش اومدی!\nتا «{$hours} ساعتِ» اول، ارسالِ لینک/رسانه محدوده ({$reason}). بعد از این مدت محدودیت برداشته می‌شه. 🌹" );
            }
        }
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'guest_block', $guid, [ 'reason' => $reason ] );
        }
        return true;
    }

    /* ───────────────────────── اجبارِ دعوت برای چت ───────────────────────── */

    /**
     * 🆕 یادآوریِ «دعوت اجباری» — حالتِ فقط نمایشی.
     *
     * چون روبیکا رویدادِ افزودنِ عضو را به‌صورتِ قابل‌اتکا به وب‌هوک نمی‌فرستد،
     * شمارشِ واقعیِ دعوت‌ها ممکن نیست. بنابراین این قابلیت پیام را حذف/مسدود نمی‌کند؛
     * فقط پیامِ «دعوت از دوستان» را تا N بار (invite_gate_count) برای هر کاربر نمایش می‌دهد
     * و پس از آن دیگر چیزی نشان داده نمی‌شود (محدودیت برداشته می‌شود).
     *
     * scope=new → فقط تازه‌واردهایی که بعد از فعال‌شدنِ قانون پیوسته‌اند؛ scope=all → همه‌ی غیرمدیرها.
     * خروجی void — هرگز پردازشِ پیام را متوقف نمی‌کند.
     */
    public static function invite_gate_notice( string $chat_id, string $guid, string $message_id ): void {
        if ( ! class_exists('GRB_GroupSettings') ) return;
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'invite_gate' ) ) return;
        if ( $guid === '' || ! class_exists('GRB_GroupMembers') ) return;

        // دامنه‌ی اعمال (اختیاری): فقط تازه‌واردها
        $scope = (string) GRB_GroupSettings::get( $chat_id, 'invite_gate_scope', 'new' );
        if ( $scope !== 'all' ) {
            $since  = (string) GRB_GroupSettings::get( $chat_id, 'invite_gate_since', '' );
            $mem    = GRB_GroupMembers::get_member( $chat_id, $guid );
            $joined = $mem && ! empty( $mem->joined_at ) ? (string) $mem->joined_at : '';
            if ( $since === '' ) return;
            if ( $joined === '' || strtotime( $joined ) < strtotime( $since ) ) return; // معاف
        }

        $max   = max( 1, (int) GRB_GroupSettings::get( $chat_id, 'invite_gate_count', 2 ) );
        $shown = GRB_GroupMembers::get_invg_shown( $chat_id, $guid );
        if ( $shown >= $max ) return; // به سقفِ نمایش رسیده → محدودیت برداشته شده

        GRB_GroupMembers::incr_invg_shown( $chat_id, $guid );

        if ( ! class_exists('GRB_API') ) return;
        $name = class_exists('GRB_GroupInsights') ? GRB_GroupInsights::name( $chat_id, $guid ) : '';
        $text = self::invite_gate_text( $chat_id, $name );

        if ( $message_id !== '' && method_exists( 'GRB_API', 'send_message_no_keypad_reply' ) ) {
            GRB_API::send_message_no_keypad_reply( $chat_id, $text, $message_id );
        } else {
            GRB_API::send_message( $chat_id, $text );
        }

        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'invite_gate_notice', $guid, [ 'shown' => $shown + 1, 'max' => $max ] );
        }
    }

    /** ساختِ متنِ پیامِ دعوت (سفارشی یا پیش‌فرض) با جایگزینیِ {name}. */
    private static function invite_gate_text( string $chat_id, string $name ): string {
        $custom = trim( (string) GRB_GroupSettings::get( $chat_id, 'invite_gate_text', '' ) );
        if ( $custom !== '' ) {
            return str_replace( '{name}', $name, $custom );
        }
        return "👥 " . ( $name !== '' ? "{$name} عزیز، " : '' )
             . "برای کمک به رشدِ گروه لطفاً دوستانت رو هم اضافه کن 🌹\n"
             . "🙏 ممنون از همراهیت.";
    }

    /* ───────────────────────── حالت بحث / Slow Mode ───────────────────────── */

    private static function slow_gate( string $chat_id, string $guid, string $message_id ): bool {
        $seconds = max( 5, (int) GRB_GroupSettings::get( $chat_id, 'slow_seconds', 60 ) );
        $tk = 'grb_slow_' . substr( md5( $chat_id . '|' . $guid ), 0, 18 );
        if ( get_transient( $tk ) ) {
            // هنوز در بازه‌ی انتظار است → حذف
            if ( $message_id !== '' && class_exists('GRB_API') ) GRB_API::delete_message( $chat_id, $message_id );
            // یادآوریِ کم‌تکرار
            $hint = 'grb_slowhint_' . substr( md5( $chat_id . '|' . $guid ), 0, 18 );
            if ( ! get_transient( $hint ) ) {
                set_transient( $hint, 1, $seconds );
                if ( class_exists('GRB_API') ) {
                    GRB_API::send_message( $chat_id, "⏳ حالت بحث فعّاله: هر {$seconds} ثانیه فقط یک پیام مجازه." );
                }
            }
            return true;
        }
        // ثبتِ مهرِ زمانیِ این پیام
        set_transient( $tk, 1, $seconds );
        return false;
    }

    /* ───────────────────────── 🆕 عضویت اجباری (نمایشی) ───────────────────────── */

    /**
     * یادآوریِ «عضویت اجباری» — حالتِ فقط نمایشی.
     *
     * چون روبیکا امکانِ بررسیِ عضویتِ کاربر در یک کانال را برای ربات فراهم نمی‌کند،
     * این قابلیت پیام را حذف یا مسدود نمی‌کند. فقط پیامِ عضویت را تا N بار
     * (force_join_count) برای هر کاربر نمایش می‌دهد؛ پس از آن دیگر نشان داده نمی‌شود
     * و در عمل محدودیت برداشته می‌شود.
     *
     * خروجی void است و هرگز پردازشِ پیام را متوقف نمی‌کند.
     */
    public static function force_join_notice( string $chat_id, string $guid, string $message_id ): void {
        if ( ! class_exists('GRB_GroupSettings') ) return;
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'force_join' ) ) return;
        if ( $guid === '' || ! class_exists('GRB_GroupMembers') ) return;

        $max   = max( 1, (int) GRB_GroupSettings::get( $chat_id, 'force_join_count', 2 ) );
        $shown = GRB_GroupMembers::get_force_shown( $chat_id, $guid );
        if ( $shown >= $max ) return; // به سقفِ نمایش رسیده → محدودیت برداشته شده

        // شمارنده‌ی پایدارِ این کاربر را یکی بالا ببر (در دیتابیس می‌ماند تا حتی پس از ری‌استارت هم درست بماند)
        GRB_GroupMembers::incr_force_shown( $chat_id, $guid );

        if ( ! class_exists('GRB_API') ) return;
        $name = class_exists('GRB_GroupInsights') ? GRB_GroupInsights::name( $chat_id, $guid ) : '';
        $text = self::force_join_text( $chat_id, $name );

        // ترجیحاً به‌صورتِ ریپلای روی پیامِ خودِ کاربر تا توجهش جلب شود
        if ( $message_id !== '' && method_exists( 'GRB_API', 'send_message_no_keypad_reply' ) ) {
            GRB_API::send_message_no_keypad_reply( $chat_id, $text, $message_id );
        } else {
            GRB_API::send_message( $chat_id, $text );
        }

        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'force_join_notice', $guid, [ 'shown' => $shown + 1, 'max' => $max ] );
        }
    }

    /** ساختِ متنِ پیامِ عضویت (سفارشی یا پیش‌فرض) با جایگزینیِ {name} و {channel}. */
    private static function force_join_text( string $chat_id, string $name ): string {
        $channel = trim( (string) GRB_GroupSettings::get( $chat_id, 'force_join_channel', '' ) );
        $link    = '';
        if ( $channel !== '' ) {
            if ( stripos( $channel, 'http' ) === 0 ) {
                $link = $channel;
            } else {
                $u    = ltrim( $channel, '@/' );
                $u    = preg_replace( '~^(www\.)?rubika\.ir/~i', '', $u );
                $u    = preg_split( '~[/\s?]~', $u )[0] ?? $u;
                $link = $u !== '' ? 'https://rubika.ir/' . $u : '';
            }
        }

        $custom = trim( (string) GRB_GroupSettings::get( $chat_id, 'force_join_text', '' ) );
        if ( $custom !== '' ) {
            return str_replace(
                [ '{name}', '{channel}' ],
                [ $name, ( $link !== '' ? $link : $channel ) ],
                $custom
            );
        }

        $t  = "📢 " . ( $name !== '' ? "{$name} عزیز، " : '' ) . "برای فعالیت در این گروه لطفاً عضوِ کانالِ ما شوید.";
        if ( $link !== '' ) $t .= "\n\n🔗 لینکِ کانال:\n{$link}";
        $t .= "\n\n🙏 پس از عضویت می‌تونی ادامه بدی.";
        return $t;
    }
}
