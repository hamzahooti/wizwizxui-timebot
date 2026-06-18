<?php
/**
 * GRB_Unsuspend — سرویس رفع تعلیق اکانت روبیکا
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Unsuspend {

    const OPT_ENABLED         = 'grb_unsuspend_enabled';
    const OPT_PRICE           = 'grb_unsuspend_price';
    const OPT_DESCRIPTION     = 'grb_unsuspend_description';
    const OPT_MANUAL_ENABLED  = 'grb_unsuspend_manual_enabled';
    const OPT_CARD_NUMBER     = 'grb_unsuspend_card_number';
    const OPT_CARD_HOLDER     = 'grb_unsuspend_card_holder';

    public static function is_enabled(): bool {
        return (int) get_option( self::OPT_ENABLED, 1 ) === 1;
    }

    public static function is_manual_enabled(): bool {
        return (int) get_option( self::OPT_MANUAL_ENABLED, 0 ) === 1;
    }

    public static function get_price(): int {
        return max( 0, (int) get_option( self::OPT_PRICE, 450000 ) );
    }

    public static function get_description(): string {
        $default = "🔓 *سرویس رفع تعلیق اکانت روبیکا*\n\n"
                 . "اگر اکانت روبیکای شما تعلیق شده، می‌توانیم در رفع تعلیق آن کمک کنیم.\n\n"
                 . "📋 *نحوه کار:*\n"
                 . "• اطلاعات اکانت را وارد می‌کنید\n"
                 . "• مبلغ را پرداخت می‌کنید\n"
                 . "• درخواست شما به‌صورت دستی پیگیری می‌شود\n"
                 . "• طی ۲۴ تا ۷۲ ساعت نتیجه را همین‌جا اطلاع می‌دهیم\n\n"
                 . "🛡️ *ضمانت:*\n"
                 . "در صورت عدم موفقیت، تمام مبلغ به *کیف پول* شما بازگردانده می‌شود.\n\n"
                 . "📝 *اطلاعات لازم:*\n"
                 . "1️⃣ شماره موبایل اکانت تعلیق‌شده\n"
                 . "2️⃣ نام کاربری اکانت\n"
                 . "3️⃣ تاریخ تقریبی تعلیق\n"
                 . "4️⃣ علت تعلیق (طبق پیام روبیکا)\n"
                 . "5️⃣ آیدی روبیکای شما برای پیگیری";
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
        $wpdb->insert( $wpdb->prefix . 'grb_unsuspend', [
            'chat_id'         => $chat_id,
            'user_name'       => (string) ($data['user_name'] ?? ''),
            'target_phone'    => (string) ($data['target_phone'] ?? ''),
            'target_username' => (string) ($data['target_username'] ?? ''),
            'suspended_at'    => (string) ($data['suspended_at'] ?? ''),
            'reason'          => (string) ($data['reason'] ?? ''),
            'contact_id'      => (string) ($data['contact_id'] ?? ''),
            'amount'          => (int) ($data['amount'] ?? 0),
            'payment_method'  => (string) ($data['payment_method'] ?? ''),
            'payment_status'  => 'pending',
            'status'          => 'pending',
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function get( int $id ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_unsuspend WHERE id=%d LIMIT 1",
            $id
        ));
    }

    public static function get_by_authority( string $authority ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_unsuspend WHERE authority=%s LIMIT 1",
            $authority
        ));
    }

    public static function update( int $id, array $data ): bool {
        global $wpdb;
        return false !== $wpdb->update(
            $wpdb->prefix . 'grb_unsuspend',
            $data,
            ['id' => $id]
        );
    }

    public static function set_paid( int $id, string $method, array $extra = [] ): void {
        global $wpdb;
        $update = [
            'payment_status' => 'paid',
            'payment_method' => $method,
            'status'         => 'pending', // پرداخت موفق، آماده پیگیری
        ];
        if ( isset($extra['wallet_tx_id']) ) $update['wallet_tx_id'] = (int) $extra['wallet_tx_id'];
        if ( isset($extra['ref_id']) )       $update['ref_id']       = (string) $extra['ref_id'];
        if ( isset($extra['authority']) )    $update['authority']    = (string) $extra['authority'];
        $wpdb->update( $wpdb->prefix . 'grb_unsuspend', $update, ['id' => $id] );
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
        $sql = "SELECT * FROM {$wpdb->prefix}grb_unsuspend{$where} ORDER BY id DESC LIMIT %d";
        return $wpdb->get_results( $wpdb->prepare( $sql, ...$args ) ) ?: [];
    }

    public static function count_by_status(): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT status, COUNT(*) AS c FROM {$wpdb->prefix}grb_unsuspend GROUP BY status"
        );
        $out = ['pending'=>0,'in_progress'=>0,'completed'=>0,'failed'=>0,'cancelled'=>0,'all'=>0];
        foreach ( $rows as $r ) {
            $out[$r->status] = (int) $r->c;
            $out['all']     += (int) $r->c;
        }
        return $out;
    }
}
