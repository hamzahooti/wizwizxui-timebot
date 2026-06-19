<?php
/**
 * GRB_Broadcast — ارسال پیام انبوه به کاربران ربات روبیکا
 *
 * منطق:
 *   • لیست chat_id ها از سفارش‌ها (buyer_phone) جمع می‌شود
 *   • صف‌بندی برای جلوگیری از rate-limit API روبیکا
 *   • گزارش لحظه‌ای پیشرفت در پنل ادمین
 *   • نگه داشتن تاریخچه ۲۰ کمپین آخر
 *
 * تفاوت با بله: روبیکا از polling استفاده می‌کند، اما broadcast مستقیم
 * با API است و به polling ربط ندارد.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Broadcast {

    const OPT_HISTORY  = 'grb_broadcast_history';
    const OPT_CURRENT  = 'grb_broadcast_current';
    const MAX_HISTORY  = 20;
    const RATE_DELAY   = 200000; // 0.2s بین هر پیام (microseconds) — حدود ۵ پیام در ثانیه

    // ─── جمع‌آوری chat_id های یکتای روبیکا ────────────────────────────
    /**
     * @param string $filter all | paid_customers | trial_users | recent_30d
     * @return array<string>
     */
    public static function collect_audience( string $filter = 'all' ): array {
        global $wpdb;
        $ids = [];

        // ۰) همه کاربران ربات روبیکا (کسانی که /start زدن) — منبع اصلی
        if ( $filter === 'all' ) {
            $rows = $wpdb->get_col(
                "SELECT DISTINCT chat_id FROM {$wpdb->prefix}grb_users
                 WHERE chat_id IS NOT NULL AND chat_id != ''"
            );
            $ids = array_merge( $ids, (array) $rows );
        }

        // ۱) کاربرانی که سفارش پولی داده‌اند
        if ( in_array( $filter, ['all', 'paid_customers', 'recent_30d'], true ) ) {
            $sql = "SELECT DISTINCT buyer_phone FROM {$wpdb->prefix}gcs_orders
                    WHERE buyer_phone IS NOT NULL AND buyer_phone != ''";
            if ( $filter === 'paid_customers' ) {
                $sql .= " AND status='paid'";
            } elseif ( $filter === 'recent_30d' ) {
                $sql .= " AND status='paid' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
            }
            $rows = $wpdb->get_col( $sql );
            $ids = array_merge( $ids, (array) $rows );
        }

        // ۲) کاربرانی که کانفیگ تست گرفته‌اند
        if ( in_array( $filter, ['all', 'trial_users'], true ) ) {
            $rows = $wpdb->get_col(
                "SELECT DISTINCT buyer_phone FROM {$wpdb->prefix}gcs_trial_orders
                 WHERE buyer_phone IS NOT NULL AND buyer_phone != ''
                   AND status = 'delivered'"
            );
            $ids = array_merge( $ids, (array) $rows );
        }

        // فقط chat_id های روبیکا — معمولاً با حرف b شروع می‌شوند (مثل b0xxxxxx) یا کاملاً عددی
        // در مقابل: شماره موبایل با 09 شروع و chat_id بله صرفاً عددی است
        // برای روبیکا یک رویکرد متفاوت لازم است: همه‌چیز به‌جز شماره موبایل + پاداش
        $rubika_ids = array_filter( $ids, function( $id ) {
            $id = trim( (string) $id );
            if ( $id === '' ) return false;
            if ( strpos( $id, '09' ) === 0 && strlen( $id ) === 11 ) return false;  // شماره موبایل
            if ( strpos( $id, '_reward_' ) !== false ) return false;                 // ردیف پاداش
            // chat_id روبیکا یا الفبا-عددی است (مثل b0AAAAA) یا کاملاً عددی طولانی
            // طول ۵ تا ۳۰ کاراکتر، فقط حروف ASCII و اعداد
            $len = strlen( $id );
            if ( $len < 5 || $len > 40 ) return false;
            if ( ! preg_match( '/^[A-Za-z0-9_-]+$/', $id ) ) return false;
            return true;
        });

        return array_values( array_unique( $rubika_ids ) );
    }

    // ─── شروع کمپین جدید ──────────────────────────────────────────────
    /**
     * @return array{success: bool, message: string, campaign_id?: string, total?: int}
     */
    public static function start_campaign( string $message, string $filter = 'all' ): array {
        $current = get_option( self::OPT_CURRENT, [] );
        if ( ! empty($current) && isset($current['status']) && in_array($current['status'], ['queued', 'running'], true) ) {
            return ['success' => false, 'message' => 'یک کمپین در حال اجراست. لطفاً صبر کنید یا آن را متوقف کنید.'];
        }

        $message = trim( $message );
        if ( ! $message ) {
            return ['success' => false, 'message' => 'متن پیام خالی است'];
        }
        if ( mb_strlen( $message ) > 4000 ) {
            return ['success' => false, 'message' => 'متن پیام بیش از حد مجاز (حداکثر ۴۰۰۰ کاراکتر)'];
        }

        $audience = self::collect_audience( $filter );
        if ( empty($audience) ) {
            return ['success' => false, 'message' => 'هیچ کاربری برای ارسال پیدا نشد. ابتدا کاربران باید با ربات تعامل داشته باشند.'];
        }

        $campaign_id = uniqid( 'rb_', true );
        $current = [
            'id'         => $campaign_id,
            'message'    => $message,
            'filter'     => $filter,
            'total'      => count( $audience ),
            'sent'       => 0,
            'failed'     => 0,
            'audience'   => $audience,
            'failed_ids' => [],
            'started'    => current_time('mysql'),
            'finished'   => null,
            'status'     => 'queued',
        ];
        update_option( self::OPT_CURRENT, $current, false );

        // برنامه‌ریزی اولین تیک
        if ( ! wp_next_scheduled('grb_broadcast_tick') ) {
            wp_schedule_single_event( time() + 1, 'grb_broadcast_tick' );
        }

        return [
            'success'     => true,
            'message'     => 'کمپین آغاز شد و در پس‌زمینه در حال ارسال است',
            'campaign_id' => $campaign_id,
            'total'       => count($audience),
        ];
    }

    // ─── اجرای یک تیک از کمپین ─────────────────────────────────────────
    public static function run_tick(): void {
        $current = get_option( self::OPT_CURRENT, [] );
        if ( empty($current) || ! isset($current['audience']) ) return;
        if ( in_array( $current['status'] ?? '', ['done', 'stopped'], true ) ) return;

        $current['status'] = 'running';
        $batch_size = 20; // هر تیک ۲۰ پیام (روبیکا rate-limit سخت‌گیرتری دارد)
        $audience   = $current['audience'];
        $message    = $current['message'];
        $sent       = (int) $current['sent'];
        $failed     = (int) $current['failed'];
        $failed_ids = (array) ($current['failed_ids'] ?? []);

        $processed = 0;
        $last_error = '';
        while ( $processed < $batch_size && ! empty($audience) ) {
            $chat_id = array_shift( $audience );
            $result = GRB_API::send_message_custom( (string) $chat_id, $message );

            // ساختار پاسخ از GRB_API::request: ['ok'=>bool, 'data'=>..., 'error'=>..., 'raw'=>...]
            $ok = ! empty($result) && ! empty($result['ok']);

            if ( ! $ok ) {
                $failed++;
                $failed_ids[] = $chat_id;
                // ذخیره آخرین خطا برای debug
                $err = $result['error'] ?? 'پاسخ نامشخص';
                $last_error = "chat_id={$chat_id}: {$err}";
            } else {
                $sent++;
            }
            $processed++;

            usleep( self::RATE_DELAY );
        }
        $current['last_error'] = $last_error;

        $current['audience']   = $audience;
        $current['sent']       = $sent;
        $current['failed']     = $failed;
        $current['failed_ids'] = array_slice( $failed_ids, -50 );

        if ( empty($audience) ) {
            $current['status']   = 'done';
            $current['finished'] = current_time('mysql');
            unset( $current['audience'] );
            self::archive_campaign( $current );
            delete_option( self::OPT_CURRENT );
        } else {
            update_option( self::OPT_CURRENT, $current, false );
            wp_schedule_single_event( time() + 5, 'grb_broadcast_tick' );
        }
    }

    // ─── توقف کمپین فعلی ─────────────────────────────────────────────
    public static function stop_current(): array {
        $current = get_option( self::OPT_CURRENT, [] );
        if ( empty($current) ) {
            return ['success' => false, 'message' => 'کمپین فعالی وجود ندارد'];
        }
        $current['status']   = 'stopped';
        $current['finished'] = current_time('mysql');
        unset( $current['audience'] );
        self::archive_campaign( $current );
        delete_option( self::OPT_CURRENT );

        wp_clear_scheduled_hook( 'grb_broadcast_tick' );

        return ['success' => true, 'message' => 'کمپین متوقف شد'];
    }

    // ─── بایگانی کمپین تمام‌شده ──────────────────────────────────────
    private static function archive_campaign( array $campaign ): void {
        $history = get_option( self::OPT_HISTORY, [] );
        if ( ! is_array( $history ) ) $history = [];
        array_unshift( $history, $campaign );
        if ( count( $history ) > self::MAX_HISTORY ) {
            $history = array_slice( $history, 0, self::MAX_HISTORY );
        }
        update_option( self::OPT_HISTORY, $history, false );
    }

    public static function get_current(): array {
        return get_option( self::OPT_CURRENT, [] ) ?: [];
    }

    public static function get_history(): array {
        return get_option( self::OPT_HISTORY, [] ) ?: [];
    }

    // ─── خلاصه‌ی مخاطبین برای نمایش قبل از ارسال ─────────────────────
    public static function audience_summary(): array {
        return [
            'all'             => count( self::collect_audience('all') ),
            'paid_customers'  => count( self::collect_audience('paid_customers') ),
            'trial_users'     => count( self::collect_audience('trial_users') ),
            'recent_30d'      => count( self::collect_audience('recent_30d') ),
        ];
    }
}
