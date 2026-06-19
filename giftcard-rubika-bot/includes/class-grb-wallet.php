<?php
/**
 * GRB_Wallet — منطق کیف پول کاربران ربات روبیکا
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Wallet {

    /**
     * موجودی فعلی کاربر
     */
    public static function get_balance( string $chat_id ): int {
        global $wpdb;
        $row = $wpdb->get_var( $wpdb->prepare(
            "SELECT balance FROM {$wpdb->prefix}grb_wallet WHERE chat_id=%s",
            $chat_id
        ));
        return (int) $row;
    }

    /**
     * اطمینان از وجود ردیف کیف پول
     */
    private static function ensure_wallet( string $chat_id ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->prefix}grb_wallet (chat_id, balance) VALUES (%s, 0)",
            $chat_id
        ));
    }

    /**
     * افزایش موجودی + ثبت تراکنش
     */
    public static function credit( string $chat_id, int $amount, string $tx_type, array $extra = [] ): int {
        global $wpdb;
        if ( $amount <= 0 ) return 0;

        self::ensure_wallet( $chat_id );

        // افزایش موجودی
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}grb_wallet
             SET balance = balance + %d, updated_at = NOW()
             WHERE chat_id = %s",
            $amount, $chat_id
        ));

        $new_balance = self::get_balance( $chat_id );

        // ثبت تراکنش
        $wpdb->insert(
            $wpdb->prefix . 'grb_wallet_tx',
            [
                'chat_id'        => $chat_id,
                'tx_type'        => $tx_type,
                'amount'         => $amount,
                'balance_after'  => $new_balance,
                'status'         => 'completed',
                'authority'      => $extra['authority'] ?? null,
                'ref_id'         => $extra['ref_id'] ?? null,
                'order_id'       => $extra['order_id'] ?? null,
                'note'           => $extra['note'] ?? null,
                'completed_at'   => current_time('mysql'),
            ]
        );

        return (int) $wpdb->insert_id;
    }

    /**
     * کم کردن موجودی (با چک کفایت)
     */
    public static function debit( string $chat_id, int $amount, string $tx_type, array $extra = [] ): array {
        global $wpdb;
        if ( $amount <= 0 ) {
            return ['success' => false, 'msg' => 'مبلغ نامعتبر'];
        }

        $balance = self::get_balance( $chat_id );
        if ( $balance < $amount ) {
            return ['success' => false, 'msg' => 'موجودی کافی نیست', 'balance' => $balance];
        }

        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}grb_wallet
             SET balance = balance - %d, updated_at = NOW()
             WHERE chat_id = %s",
            $amount, $chat_id
        ));

        $new_balance = self::get_balance( $chat_id );

        $wpdb->insert(
            $wpdb->prefix . 'grb_wallet_tx',
            [
                'chat_id'        => $chat_id,
                'tx_type'        => $tx_type,
                'amount'         => -$amount,
                'balance_after'  => $new_balance,
                'status'         => 'completed',
                'order_id'       => $extra['order_id'] ?? null,
                'note'           => $extra['note'] ?? null,
                'completed_at'   => current_time('mysql'),
            ]
        );

        return ['success' => true, 'balance' => $new_balance, 'tx_id' => (int) $wpdb->insert_id];
    }

    /**
     * ساخت تراکنش pending برای شارژ از طریق درگاه
     */
    public static function start_deposit( string $chat_id, int $amount, string $authority ): int {
        global $wpdb;
        self::ensure_wallet( $chat_id );
        $wpdb->insert(
            $wpdb->prefix . 'grb_wallet_tx',
            [
                'chat_id'    => $chat_id,
                'tx_type'    => 'deposit',
                'amount'     => $amount,
                'balance_after' => 0,
                'status'     => 'pending',
                'authority'  => $authority,
                'note'       => 'شارژ از درگاه',
            ]
        );
        return (int) $wpdb->insert_id;
    }

    /**
     * پیدا کردن تراکنش pending با authority
     */
    public static function get_pending_by_authority( string $authority ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_wallet_tx
             WHERE authority=%s AND status='pending' LIMIT 1",
            $authority
        ));
    }

    /**
     * تکمیل شارژ — pending → completed + افزایش موجودی
     */
    public static function complete_deposit( int $tx_id, string $ref_id ): bool {
        global $wpdb;
        $tx = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_wallet_tx WHERE id=%d AND status='pending'",
            $tx_id
        ));
        if ( ! $tx ) return false;

        // افزایش موجودی
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}grb_wallet
             SET balance = balance + %d, updated_at = NOW()
             WHERE chat_id = %s",
            (int) $tx->amount, $tx->chat_id
        ));

        $new_balance = self::get_balance( $tx->chat_id );

        $wpdb->update(
            $wpdb->prefix . 'grb_wallet_tx',
            [
                'status'        => 'completed',
                'ref_id'        => $ref_id,
                'balance_after' => $new_balance,
                'completed_at'  => current_time('mysql'),
            ],
            ['id' => $tx_id]
        );

        return true;
    }

    /**
     * علامت‌گذاری تراکنش به‌عنوان failed
     */
    public static function fail_deposit( int $tx_id ): bool {
        global $wpdb;
        return false !== $wpdb->update(
            $wpdb->prefix . 'grb_wallet_tx',
            ['status' => 'failed'],
            ['id' => $tx_id, 'status' => 'pending']
        );
    }

    /**
     * تاریخچه تراکنش‌ها
     */
    public static function get_transactions( string $chat_id, int $limit = 20 ): array {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_wallet_tx
             WHERE chat_id=%s AND status='completed'
             ORDER BY id DESC LIMIT %d",
            $chat_id, $limit
        )) ?: [];
    }

    /**
     * لیست همه کیف پول‌ها برای ادمین
     */
    public static function list_wallets( int $limit = 100, int $offset = 0 ): array {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT w.chat_id, w.balance, w.updated_at,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}grb_wallet_tx t
                     WHERE t.chat_id=w.chat_id AND t.status='completed') AS tx_count
             FROM {$wpdb->prefix}grb_wallet w
             ORDER BY w.balance DESC LIMIT %d OFFSET %d",
            $limit, $offset
        )) ?: [];
    }

    public static function total_balance(): int {
        global $wpdb;
        return (int) $wpdb->get_var(
            "SELECT COALESCE(SUM(balance),0) FROM {$wpdb->prefix}grb_wallet"
        );
    }
}
