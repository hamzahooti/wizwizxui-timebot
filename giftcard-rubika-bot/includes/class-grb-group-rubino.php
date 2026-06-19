<?php
/**
 * GRB_GroupRubino — دانلودر روبینو داخل گروه
 *
 * کاربر لینک پست/استوری روبینو را همراه با کلمه «دانلود» در گروه می‌فرستد؛
 * ربات با استفاده از سلف فعال، مدیا را دانلود و در همان گروه ارسال می‌کند.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_GroupRubino {

    /**
     * آیا این پیام درخواست دانلود روبینو است؟
     * شرط: قابلیت rubino_dl روشن + متن شامل لینک rubika.ir
     * (نیازی به نوشتنِ کلمه «دانلود» نیست؛ فرستادنِ خودِ لینک کافی است)
     */
    public static function is_trigger( string $chat_id, string $text ): bool {
        return self::is_dl_enabled( $chat_id ) && self::looks_like_download_link( $text );
    }

    /** آیا دانلودر روبینو برای این گروه روشن است؟ */
    public static function is_dl_enabled( string $chat_id ): bool {
        return class_exists( 'GRB_GroupSettings' ) && GRB_GroupSettings::is_on( $chat_id, 'rubino_dl' );
    }

    /**
     * آیا متن شاملِ لینکِ پست/استوری/پیجِ روبینوست؟ (مستقل از روشن/خاموش بودنِ قابلیت)
     * لینک‌های دعوتِ گروه/کانال (joing/joinc) عمداً اینجا حساب نمی‌شوند.
     */
    public static function looks_like_download_link( string $text ): bool {
        if ( stripos( $text, 'rubika.ir' ) === false ) return false;
        $link = self::extract_link( $text );
        if ( $link === '' ) return false;
        return ! self::is_invite_link( $link );
    }

    /**
     * آیا این لینک، لینکِ دعوتِ گروه/کانال است؟ (نه پست/استوری روبینو)
     *   گروه:  rubika.ir/joing/...
     *   کانال: rubika.ir/joinc/...
     */
    public static function is_invite_link( string $link ): bool {
        return (bool) preg_match( '~rubika\.ir/(?:join[cg]|joingroup|joinchannel)/~i', $link );
    }

    /** استخراج اولین لینک rubika.ir از متن */
    public static function extract_link( string $text ): string {
        if ( preg_match( '~https?://(?:www\.)?rubika\.ir/\S+~iu', $text, $m ) ) {
            return rtrim( $m[0], ".,،;:!؟?)]\u{200C}" );
        }
        return '';
    }

    /**
     * پردازش درخواست دانلود در گروه.
     */
    public static function handle( string $chat_id, string $sender_guid, string $text ): void {
        $link = self::extract_link( $text );
        if ( $link === '' ) return;

        if ( ! class_exists( 'GRB_Rubino' ) || ! GRB_Rubino::is_enabled() || ! GRB_Rubino::is_logged_in() ) {
            GRB_API::send_message_no_keypad( $chat_id, "❌ دانلودر روبینو در حال حاضر فعال نیست (حساب سلف متصل نیست)." );
            return;
        }

        $is_post = GRB_Rubino::looks_like_rubino_link( $link );

        GRB_API::send_message_no_keypad( $chat_id, $is_post
            ? "⏳ در حال دریافت پست از روبینو... لطفاً چند لحظه صبر کنید."
            : "⏳ در حال دریافت استوری‌های این پیج... ممکن است کمی طول بکشد." );

        if ( $is_post ) {
            $res     = GRB_Rubino::try_all_accounts( static function () use ( $link ) {
                return GRB_Rubino::get_post_by_share_link( $link );
            } );
            $label   = 'پست';
            $caption = trim( (string) ( $res['caption'] ?? '' ) );
        } elseif ( GRB_Rubino::looks_like_profile( $link ) ) {
            $res     = GRB_Rubino::try_all_accounts( static function () use ( $link ) {
                return GRB_Rubino::get_stories( $link );
            } );
            $label   = 'استوری';
            $name    = trim( (string) ( $res['name'] ?? '' ) );
            $caption = $name ? "📖 استوری‌های پیج {$name}" : '';
        } else {
            GRB_API::send_message_no_keypad( $chat_id, "❌ لینک معتبر روبینو نیست. لینک پست یا پیج روبینو را بفرستید." );
            return;
        }

        if ( empty( $res['ok'] ) ) {
            $err = $res['error'] ?? 'خطای نامشخص';
            GRB_API::send_message_no_keypad( $chat_id, "❌ نتوانستم این {$label} را دریافت کنم.\nدلیل: {$err}" );
            return;
        }

        $media = $res['media'] ?? [];
        $total = count( $media );
        if ( $total === 0 ) {
            GRB_API::send_message_no_keypad( $chat_id, "❌ مدیایی برای دانلود پیدا نشد." );
            return;
        }

        $sent = 0;
        $i    = 0;
        foreach ( $media as $item ) {
            $i++;
            $url      = $item['url'] ?? '';
            $is_video = ( $item['type'] ?? 'image' ) === 'video';
            if ( ! $url ) continue;

            $dl = GRB_API::download_file( $url );
            if ( empty( $dl['ok'] ) ) {
                usleep( 400000 );
                $dl = GRB_API::download_file( $url );
            }
            if ( empty( $dl['ok'] ) ) continue;

            $ext       = $is_video ? 'mp4' : ( $dl['ext'] ?? 'jpg' );
            $file_name = 'rubino_' . time() . "_{$i}." . $ext;
            $type      = $is_video ? 'Video' : 'Image';
            $cap       = ( $sent === 0 && $caption !== '' ) ? $caption : '';

            $out = GRB_API::send_media_from_bytes( $chat_id, $dl['bytes'], $file_name, $type, $cap );
            if ( ! empty( $out['ok'] ) ) $sent++;
        }

        if ( $sent === 0 ) {
            GRB_API::send_message_no_keypad( $chat_id, "❌ متأسفانه ارسال {$label} ناموفق بود. لطفاً بعداً دوباره تلاش کنید." );
        } else {
            $extra = ( $sent < $total ) ? "\n({$sent} از {$total} فایل ارسال شد)" : '';
            GRB_API::send_message_no_keypad( $chat_id, "✅ دانلود {$label} انجام شد!{$extra}" );
        }

        if ( class_exists( 'GRB_GroupLogs' ) ) {
            GRB_GroupLogs::add( $chat_id, 'rubino_dl', $sender_guid, [
                'link' => $link, 'type' => $label, 'sent' => $sent, 'total' => $total,
            ] );
        }
    }
}
