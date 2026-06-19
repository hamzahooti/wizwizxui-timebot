<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_Referral — سیستم دعوت دوستان در ربات روبیکا
 *
 * چالش: روبیکا برخلاف تلگرام و بله، payload در /start
 * (یعنی https://rubika.ir/BOT?start=ref_XXX) را پشتیبانی نمی‌کند.
 *
 * راه‌حل: کد دعوت ۶ حرفی برای هر کاربر می‌سازیم.
 *  - هر کاربر یک invite_code یکتا دارد (مثل ABC123)
 *  - لینک دعوت = https://rubika.ir/<BOT_USERNAME>
 *  - کاربر دعوت‌شونده پس از ورود، کد دعوت دوستش را وارد می‌کند
 *    یا روی دکمه «🎁 ثبت کد دعوت» می‌زند و کد رو می‌فرسته
 */
class GRB_Referral {

    const OPT_THRESHOLD    = 'grb_referral_threshold';
    const OPT_ENABLED      = 'grb_referral_enabled';
    const OPT_BOT_USERNAME = 'grb_bot_username';

    const DEFAULT_THRESHOLD = 3;

    public static function is_enabled(): bool {
        return (bool) get_option( self::OPT_ENABLED, 1 );
    }

    public static function threshold(): int {
        $t = (int) get_option( self::OPT_THRESHOLD, self::DEFAULT_THRESHOLD );
        return $t > 0 ? $t : self::DEFAULT_THRESHOLD;
    }

    public static function bot_username(): string {
        return trim( (string) get_option( self::OPT_BOT_USERNAME, '' ), '@ ' );
    }

    public static function bot_link(): string {
        $bot = self::bot_username();
        if ( ! $bot ) return '';
        return 'https://rubika.ir/' . $bot;
    }

    /**
     * تولید یا گرفتن کد دعوت برای یک کاربر
     * هر کاربر یک کد یکتا داره که در جدول grb_users ذخیره می‌شه
     *
     * این تابع atomic هست: استفاده از قفل MySQL برای جلوگیری از race condition
     */
    public static function get_or_create_invite_code( string $chat_id ): string {
        global $wpdb;

        // ۱) سعی کن کد موجود رو بگیری
        $existing = $wpdb->get_var( $wpdb->prepare(
            "SELECT invite_code FROM {$wpdb->prefix}grb_users WHERE chat_id=%s",
            $chat_id
        ));
        if ( $existing ) return (string) $existing;

        // ۲) قفل به‌ازای کاربر — جلوگیری از race condition وقتی دو request همزمان از یه کاربر میاد
        $lock_name = 'grb_invite_' . substr( md5($chat_id), 0, 24 );
        $got_lock  = $wpdb->get_var( $wpdb->prepare( "SELECT GET_LOCK(%s, 5)", $lock_name ) );

        try {
            // ۳) بعد از گرفتن قفل، یه بار دیگه چک کن (شاید همزمان درست شده باشه)
            $existing = $wpdb->get_var( $wpdb->prepare(
                "SELECT invite_code FROM {$wpdb->prefix}grb_users WHERE chat_id=%s",
                $chat_id
            ));
            if ( $existing ) return (string) $existing;

            // ۴) ساخت کد یکتا با تلاش متعدد
            for ( $i = 0; $i < 10; $i++ ) {
                $code = self::generate_code();
                $exists = $wpdb->get_var( $wpdb->prepare(
                    "SELECT chat_id FROM {$wpdb->prefix}grb_users WHERE invite_code=%s LIMIT 1",
                    $code
                ));
                if ( ! $exists ) {
                    // ۵) ست کن و verify کن که آیا واقعاً ست شد
                    GRB_Database::upsert_user( $chat_id, ['invite_code' => $code] );

                    // verify
                    $verify = $wpdb->get_var( $wpdb->prepare(
                        "SELECT invite_code FROM {$wpdb->prefix}grb_users WHERE chat_id=%s",
                        $chat_id
                    ));
                    if ( $verify === $code ) {
                        return $code;
                    }
                    // اگه verify شکست خورد، log کن و دوباره try کن
                    GRB_Database::log( $chat_id, 'out', 'invite_code_verify_failed', [
                        'tried' => $code,
                        'got'   => $verify,
                        'db_err'=> $wpdb->last_error,
                    ]);
                }
            }

            // ۶) در ۱۰ بار شکست خوردیم — کد طولانی‌تر
            $code = self::generate_code( 8 );
            GRB_Database::upsert_user( $chat_id, ['invite_code' => $code] );
            return $code;
        } finally {
            if ( $got_lock === '1' ) {
                $wpdb->get_var( $wpdb->prepare( "SELECT RELEASE_LOCK(%s)", $lock_name ) );
            }
        }
    }

    /**
     * ساخت یک کد تصادفی
     * بدون O, 0, I, 1, L, l (که قابل اشتباه‌اند)
     */
    private static function generate_code( int $length = 6 ): string {
        $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $code  = '';
        $max   = strlen($chars) - 1;
        for ( $i = 0; $i < $length; $i++ ) {
            $code .= $chars[ random_int( 0, $max ) ];
        }
        return $code;
    }

    /**
     * پیدا کردن کاربر با کد دعوت
     * @return string chat_id of inviter, or '' if not found
     */
    public static function find_user_by_code( string $code ): string {
        $code = strtoupper( trim($code) );
        if ( ! $code ) return '';
        global $wpdb;
        return (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT chat_id FROM {$wpdb->prefix}grb_users WHERE invite_code=%s LIMIT 1",
            $code
        ));
    }

    /**
     * تلاش برای استخراج کد دعوت از /start payload
     * روبیکا payload رو پشتیبانی نمی‌کنه ولی شاید روزی پشتیبانی کنه
     */
    public static function parse_start_payload( string $text ): string {
        if ( preg_match('/^\/start\s+ref_([A-Z0-9]{4,12})/i', $text, $m) ) {
            return strtoupper( $m[1] );
        }
        return '';
    }

    /**
     * ثبت دعوت جدید با استفاده از invite_code
     */
    public static function register_invite_by_code( string $code, string $invited_id, string $invited_name = '' ): array {
        if ( ! self::is_enabled() ) {
            return ['success' => false, 'message' => 'سیستم دعوت غیرفعال است'];
        }

        $referrer_id = self::find_user_by_code( $code );
        if ( ! $referrer_id ) {
            return ['success' => false, 'message' => 'invalid_code'];
        }

        return self::register_invite( $referrer_id, $invited_id, $invited_name );
    }

    /**
     * ثبت دعوت با chat_id مستقیم (برای استفاده داخلی)
     */
    public static function register_invite( string $referrer_id, string $invited_id, string $invited_name = '' ): array {
        if ( ! self::is_enabled() ) {
            return ['success' => false, 'message' => 'سیستم دعوت غیرفعال است'];
        }

        $referrer_id = trim( $referrer_id );
        $invited_id  = trim( $invited_id );

        if ( ! $referrer_id || ! $invited_id ) {
            return ['success' => false, 'message' => 'شناسه‌های دعوت نامعتبر'];
        }

        if ( $referrer_id === $invited_id ) {
            return ['success' => false, 'message' => 'self_invite'];
        }

        global $wpdb;
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}grb_referrals WHERE invited_id = %s LIMIT 1",
            $invited_id
        ));
        if ( $exists ) {
            return ['success' => false, 'message' => 'already_invited', 'already_invited' => true];
        }

        $inserted = $wpdb->insert( $wpdb->prefix . 'grb_referrals', [
            'referrer_id'  => $referrer_id,
            'invited_id'   => $invited_id,
            'invited_name' => sanitize_text_field( $invited_name ),
            'status'       => 'pending',
            'created_at'   => current_time('mysql'),
        ], ['%s','%s','%s','%s','%s'] );

        if ( ! $inserted ) {
            GRB_Database::log( null, 'in', 'referral_insert_failed', [
                'referrer_id' => $referrer_id,
                'invited_id'  => $invited_id,
                'db_error'    => $wpdb->last_error,
            ]);
            return ['success' => false, 'message' => 'خطا در ثبت دعوت'];
        }

        GRB_Database::log( $invited_id, 'in', 'referral_registered', [
            'referrer_id' => $referrer_id,
        ]);

        return ['success' => true, 'message' => 'دعوت ثبت شد', 'referrer_id' => $referrer_id];
    }

    /**
     * تأیید دعوت — وقتی کاربر دعوت‌شده کانفیگ تست می‌گیرد
     */
    public static function confirm_invite( string $invited_id ): array {
        if ( ! self::is_enabled() ) return ['success' => false];

        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_referrals WHERE invited_id = %s LIMIT 1",
            $invited_id
        ));
        if ( ! $row ) return ['success' => false];
        if ( $row->status === 'confirmed' ) {
            return ['success' => false];
        }

        $wpdb->update( $wpdb->prefix . 'grb_referrals', [
            'status'       => 'confirmed',
            'confirmed_at' => current_time('mysql'),
        ], ['invited_id' => $invited_id], ['%s','%s'], ['%s'] );

        GRB_Database::log( $invited_id, 'in', 'referral_confirmed', [
            'referrer_id' => $row->referrer_id,
        ]);

        $confirmed_count = self::count_confirmed( $row->referrer_id );
        $threshold = self::threshold();
        $reached   = false;

        $rewards_taken = self::count_rewards( $row->referrer_id );
        $expected_tier = (int) floor( $confirmed_count / $threshold );

        if ( $expected_tier > $rewards_taken ) {
            $reached = true;
        }

        return [
            'success'           => true,
            'referrer_id'       => $row->referrer_id,
            'reached_threshold' => $reached,
            'confirmed_count'   => $confirmed_count,
            'threshold'         => $threshold,
            'next_tier'         => $rewards_taken + 1,
        ];
    }

    /**
     * بررسی اینکه آیا یه کاربر هنوز چیزی به‌عنوان «دعوت‌شده» ثبت شده یا نه
     */
    public static function user_has_referrer( string $invited_id ): bool {
        global $wpdb;
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}grb_referrals WHERE invited_id=%s LIMIT 1",
            $invited_id
        ));
    }

    public static function count_pending( string $referrer_id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_referrals
             WHERE referrer_id = %s AND status = 'pending'",
            $referrer_id
        ));
    }

    public static function count_confirmed( string $referrer_id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_referrals
             WHERE referrer_id = %s AND status = 'confirmed'",
            $referrer_id
        ));
    }

    public static function count_rewards( string $referrer_id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_referral_rewards WHERE referrer_id = %s",
            $referrer_id
        ));
    }

    public static function record_reward( string $referrer_id, int $tier, string $gift_code, int $code_id ): int {
        global $wpdb;
        $wpdb->insert( $wpdb->prefix . 'grb_referral_rewards', [
            'referrer_id' => $referrer_id,
            'tier'        => $tier,
            'gift_code'   => $gift_code,
            'code_id'     => $code_id,
            'created_at'  => current_time('mysql'),
        ], ['%s','%d','%s','%d','%s'] );
        return (int) $wpdb->insert_id;
    }

    public static function user_stats( string $chat_id ): array {
        return [
            'pending'     => self::count_pending( $chat_id ),
            'confirmed'   => self::count_confirmed( $chat_id ),
            'rewards'     => self::count_rewards( $chat_id ),
            'threshold'   => self::threshold(),
            'invite_code' => self::get_or_create_invite_code( $chat_id ),
            'bot_link'    => self::bot_link(),
        ];
    }

    public static function admin_stats(): array {
        global $wpdb;
        return [
            'total_invites'    => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}grb_referrals"),
            'pending_invites'  => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}grb_referrals WHERE status='pending'"),
            'confirmed_invites'=> (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}grb_referrals WHERE status='confirmed'"),
            'total_rewards'    => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}grb_referral_rewards"),
        ];
    }
}
