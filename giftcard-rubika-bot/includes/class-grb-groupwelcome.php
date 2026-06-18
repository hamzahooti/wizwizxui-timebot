<?php
/**
 * GRB_GroupWelcome — ارسال خودکار پیام خوش‌آمد/اطلاع‌رسانی پس از عضویت در گروه
 *
 * منطق:
 *   • متن و تأخیر در پنل تنظیم می‌شود.
 *   • هر بار که اکانت سلف با موفقیت در یک گروه join شد (از GRB_GroupHarvest)،
 *     یک رویداد تک‌بارِ کرون با تأخیرِ تنظیم‌شده زمان‌بندی می‌شود.
 *   • در زمان موعد، متن خوش‌آمد از طریق اکانت سلف به همان گروه ارسال می‌شود.
 *
 * تأخیر مجزا برای هر گروه است؛ پس اگر در ۱۰ گروه join شوی، ۱۰ پیام مستقل
 * (هرکدام با تأخیرِ خودش از لحظه‌ی عضویت) ارسال می‌شود.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_GroupWelcome {

    const OPT_ENABLED = 'grb_welcome_enabled';
    const OPT_TEXT    = 'grb_welcome_text';
    const OPT_DELAY   = 'grb_welcome_delay'; // ثانیه
    const HOOK        = 'grb_groupwelcome_send';
    const MAX_DELAY   = 86400; // حداکثر ۲۴ ساعت

    public static function is_enabled(): bool {
        return (bool) get_option( self::OPT_ENABLED, 0 );
    }

    public static function get_text(): string {
        return (string) get_option( self::OPT_TEXT, '' );
    }

    public static function get_delay(): int {
        return max( 0, min( self::MAX_DELAY, (int) get_option( self::OPT_DELAY, 60 ) ) );
    }

    public static function save( bool $enabled, string $text, int $delay ): void {
        update_option( self::OPT_ENABLED, $enabled ? 1 : 0, false );
        update_option( self::OPT_TEXT, $text, false );
        update_option( self::OPT_DELAY, max( 0, min( self::MAX_DELAY, $delay ) ), false );
    }

    /**
     * پس از عضویت موفق در یک گروه صدا زده می‌شود؛ ارسال خوش‌آمد را زمان‌بندی می‌کند.
     */
    public static function schedule( string $group_guid, string $account_id = '' ): void {
        if ( ! self::is_enabled() ) return;
        $group_guid = trim( $group_guid );
        if ( $group_guid === '' || self::get_text() === '' ) return;

        $delay = self::get_delay();
        wp_schedule_single_event( time() + max( 1, $delay ), self::HOOK, [ $group_guid, $account_id ] );
    }

    /**
     * کال‌بک کرون: ارسال پیام خوش‌آمد به گروه.
     * متن در لحظه‌ی ارسال خوانده می‌شود (تا آخرین نسخه‌ی تنظیم‌شده اعمال شود).
     * اگر account_id داده شود (حالت چرخش اکانت)، پیام با همان اکانتی که در گروه
     * عضو شده ارسال می‌شود (چون فقط اعضای گروه اجازه‌ی ارسال دارند).
     */
    public static function send( string $group_guid = '', string $account_id = '' ): void {
        if ( ! self::is_enabled() ) return;
        $group_guid = trim( $group_guid );
        $text = self::get_text();
        if ( $group_guid === '' || $text === '' ) return;

        if ( class_exists('GRB_Rubino') ) {
            if ( $account_id !== '' ) {
                GRB_Rubino::set_active_account( $account_id );
            }
            if ( GRB_Rubino::is_logged_in() ) {
                $r = GRB_Rubino::send_group_message( $group_guid, $text );
                if ( class_exists('GRB_Database') ) {
                    GRB_Database::log( null, 'out', 'group_welcome', [
                        'group' => $group_guid,
                        'acct'  => $account_id,
                        'ok'    => ! empty( $r['ok'] ),
                        'error' => $r['error'] ?? null,
                    ]);
                }
            }
        }
    }
}
