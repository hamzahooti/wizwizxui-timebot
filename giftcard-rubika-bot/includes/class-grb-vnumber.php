<?php
/**
 * GRB_Vnumber — سرویس شماره مجازی روبیکا
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Vnumber {

    const OPT_ENABLED         = 'grb_vnumber_enabled';
    const OPT_PRICE           = 'grb_vnumber_price';
    const OPT_DESCRIPTION     = 'grb_vnumber_description';
    const OPT_MANUAL_ENABLED  = 'grb_vnumber_manual_enabled';
    const OPT_CARD_NUMBER     = 'grb_vnumber_card_number';
    const OPT_CARD_HOLDER     = 'grb_vnumber_card_holder';

    public static function is_enabled(): bool {
        return (int) get_option( self::OPT_ENABLED, 1 ) === 1;
    }

    public static function is_manual_enabled(): bool {
        return (int) get_option( self::OPT_MANUAL_ENABLED, 0 ) === 1;
    }

    public static function get_price(): int {
        return max( 0, (int) get_option( self::OPT_PRICE, 140000 ) );
    }

    public static function get_description(): string {
        $default = "📱 *خرید شماره مجازی روبیکا*\n\n"
                 . "با استفاده از این سرویس، یک شماره مجازی ایرانی فعال برای ثبت‌نام و ساخت اکانت روبیکا دریافت می‌کنید.\n\n"
                 . "✨ *ویژگی‌ها:*\n"
                 . "• شماره ایرانی معتبر و فعال\n"
                 . "• مناسب ساخت اکانت جدید روبیکا\n"
                 . "• تحویل سریع و خودکار\n"
                 . "• بدون نیاز به سیم‌کارت اضافه\n\n"
                 . "🛡️ *ضمانت سرویس:*\n"
                 . "در صورت عدم دریافت کد یا کار نکردن شماره، مبلغ به‌صورت کامل بازگردانده می‌شود.\n\n"
                 . "📝 *اطلاعات موردنیاز:*\n"
                 . "فقط آیدی روبیکای شما جهت ارسال شماره";
        $saved = get_option( self::OPT_DESCRIPTION, '' );
        return $saved ?: $default;
    }

    public static function get_card_number(): string {
        return (string) get_option( self::OPT_CARD_NUMBER, '' );
    }

    public static function get_card_holder(): string {
        return (string) get_option( self::OPT_CARD_HOLDER, '' );
    }

    // ─── CRUD ───────────────────────────────────────────────────────────

    public static function create_request( string $chat_id, array $data ): int {
        global $wpdb;
        $wpdb->insert( $wpdb->prefix . 'grb_vnumber', [
            'chat_id'        => $chat_id,
            'user_name'      => (string) ($data['user_name'] ?? ''),
            'contact_id'     => (string) ($data['contact_id'] ?? ''),
            'amount'         => (int) ($data['amount'] ?? 0),
            'payment_method' => (string) ($data['payment_method'] ?? ''),
            'payment_status' => 'pending',
            'status'         => 'pending',
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function get( int $id ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_vnumber WHERE id=%d LIMIT 1",
            $id
        ));
    }

    public static function update( int $id, array $data ): bool {
        global $wpdb;
        return false !== $wpdb->update(
            $wpdb->prefix . 'grb_vnumber',
            $data,
            ['id' => $id]
        );
    }

    public static function set_paid( int $id, string $method, array $extra = [] ): void {
        global $wpdb;
        $update = [
            'payment_status' => 'paid',
            'payment_method' => $method,
            'status'         => 'pending',
        ];
        if ( isset($extra['wallet_tx_id']) ) $update['wallet_tx_id'] = (int) $extra['wallet_tx_id'];
        if ( isset($extra['ref_id']) )       $update['ref_id']       = (string) $extra['ref_id'];
        if ( isset($extra['authority']) )    $update['authority']    = (string) $extra['authority'];
        $wpdb->update( $wpdb->prefix . 'grb_vnumber', $update, ['id' => $id] );
    }

    public static function list_all( string $filter = 'all', int $limit = 100 ): array {
        global $wpdb;
        $where = '';
        $args  = [];
        if ( in_array($filter, ['pending','in_progress','completed','failed','cancelled'], true) ) {
            $where = " WHERE status=%s";
            $args[] = $filter;
        }
        $args[] = $limit;
        $sql = "SELECT * FROM {$wpdb->prefix}grb_vnumber{$where} ORDER BY id DESC LIMIT %d";
        return $wpdb->get_results( $wpdb->prepare( $sql, ...$args ) ) ?: [];
    }

    public static function count_by_status(): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT status, COUNT(*) AS c FROM {$wpdb->prefix}grb_vnumber GROUP BY status"
        );
        $out = ['pending'=>0,'in_progress'=>0,'completed'=>0,'failed'=>0,'cancelled'=>0,'all'=>0];
        foreach ( $rows as $r ) {
            $out[$r->status] = (int) $r->c;
            $out['all']     += (int) $r->c;
        }
        return $out;
    }
}
