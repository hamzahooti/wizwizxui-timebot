<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_Database {

    /**
     * نام جداول:
     *  - {prefix}grb_users   ← کاربران روبیکا (chat_id، state، مشخصات کش‌شده)
     *  - {prefix}grb_orders  ← نگاشت سفارش گیفت‌کارت → chat_id روبیکا
     *  - {prefix}grb_logs    ← لاگ پیام‌ها/خطاها (اختیاری ولی مفید برای دیباگ)
     */
    public static function install(): void {
        global $wpdb;
        $c = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_users (
            chat_id      VARCHAR(64)     NOT NULL,
            sender_id    VARCHAR(64)     DEFAULT NULL,
            first_name   VARCHAR(100)    DEFAULT '',
            username     VARCHAR(100)    DEFAULT '',
            email        VARCHAR(200)    DEFAULT '',
            phone        VARCHAR(20)     DEFAULT '',
            invite_code  VARCHAR(20)     DEFAULT NULL,
            discount_percent TINYINT     NOT NULL DEFAULT 0,
            state        VARCHAR(40)     NOT NULL DEFAULT 'idle',
            state_data   TEXT,
            last_msg_id  VARCHAR(64)     DEFAULT NULL,
            is_blocked   TINYINT(1)      NOT NULL DEFAULT 0,
            created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (chat_id),
            UNIQUE KEY uk_invite_code (invite_code),
            KEY idx_state (state),
            KEY idx_phone (phone)
        ) $c;");

        // ─── Migration صریح: ستون discount_percent ───
        $table = $wpdb->prefix . 'grb_users';
        $has_discount = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'discount_percent'",
            DB_NAME, $table
        ));
        if ( ! $has_discount ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN discount_percent TINYINT NOT NULL DEFAULT 0 AFTER invite_code" );
        }

        // ─── Migration صریح: ستون invite_code رو اضافه کن (dbDelta گاهی نمی‌سازه) ───
        $table = $wpdb->prefix . 'grb_users';
        $has_invite_code = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'invite_code'",
            DB_NAME, $table
        ));
        if ( ! $has_invite_code ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN invite_code VARCHAR(20) DEFAULT NULL" );
            // اضافه کردن unique index
            $wpdb->query( "ALTER TABLE {$table} ADD UNIQUE KEY uk_invite_code (invite_code)" );
        } else {
            // چک کن unique key باشه
            $has_unique = $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
                 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = 'uk_invite_code'",
                DB_NAME, $table
            ));
            if ( ! $has_unique ) {
                $wpdb->query( "ALTER TABLE {$table} ADD UNIQUE KEY uk_invite_code (invite_code)" );
            }
        }

        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_orders (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id     BIGINT UNSIGNED NOT NULL,
            order_type   VARCHAR(10)     NOT NULL DEFAULT 'paid',
            chat_id      VARCHAR(64)     NOT NULL,
            delivered    TINYINT(1)      NOT NULL DEFAULT 0,
            created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uk_order (order_id, order_type),
            KEY idx_chat_id (chat_id),
            KEY idx_delivered (delivered)
        ) $c;");

        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_logs (
            id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id    VARCHAR(64)     DEFAULT NULL,
            direction  VARCHAR(10)     NOT NULL DEFAULT 'in',
            event      VARCHAR(50)     NOT NULL DEFAULT '',
            payload    TEXT,
            created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_chat_id (chat_id),
            KEY idx_event   (event)
        ) $c;");

        // ─── جدول رفرال‌ها ───
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_referrals (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            referrer_id  VARCHAR(64)    NOT NULL,
            invited_id   VARCHAR(64)    NOT NULL,
            invited_name VARCHAR(100)   DEFAULT '',
            status       VARCHAR(20)    NOT NULL DEFAULT 'pending',
            created_at   DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            confirmed_at DATETIME       NULL DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uk_invited (invited_id),
            KEY idx_referrer (referrer_id),
            KEY idx_status   (status)
        ) $c;");

        // ─── جدول پاداش‌ها ───
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_referral_rewards (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            referrer_id  VARCHAR(64)    NOT NULL,
            tier         INT UNSIGNED   NOT NULL DEFAULT 1,
            gift_code    TEXT           DEFAULT NULL,
            code_id      BIGINT UNSIGNED DEFAULT NULL,
            created_at   DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uk_referrer_tier (referrer_id, tier),
            KEY idx_referrer (referrer_id)
        ) $c;");

        // ─── کیف پول ──────────────────────────────────────────────────────
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_wallet (
            chat_id     VARCHAR(64)    NOT NULL,
            balance     BIGINT         NOT NULL DEFAULT 0,
            updated_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (chat_id)
        ) $c;");

        // ─── تراکنش‌های کیف پول ──────────────────────────────────────────
        // tx_type: deposit (شارژ), purchase (خرید), refund (بازگشت), admin_adjust (تنظیم دستی)
        // status: pending, completed, failed
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_wallet_tx (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id     VARCHAR(64)    NOT NULL,
            tx_type     VARCHAR(20)    NOT NULL,
            amount      BIGINT         NOT NULL,
            balance_after BIGINT       NOT NULL DEFAULT 0,
            status      VARCHAR(20)    NOT NULL DEFAULT 'pending',
            authority   VARCHAR(100),
            ref_id      VARCHAR(100),
            order_id    BIGINT UNSIGNED,
            note        TEXT,
            created_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at DATETIME      NULL,
            PRIMARY KEY (id),
            KEY idx_chat (chat_id),
            KEY idx_authority (authority),
            KEY idx_status (status)
        ) $c;");

        // ─── درخواست‌های رفع تعلیق روبیکا ───────────────────────────────
        // status: pending (در انتظار), in_progress (در حال پیگیری),
        //         completed (موفق), failed (ناموفق + پول برگشت), cancelled (لغو)
        // payment_method: wallet, online, manual
        // payment_status: paid, pending, refunded
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_unsuspend (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id         VARCHAR(64)    NOT NULL,
            user_name       VARCHAR(100)   DEFAULT '',
            target_phone    VARCHAR(30)    NOT NULL DEFAULT '',
            target_username VARCHAR(100)   NOT NULL DEFAULT '',
            suspended_at    VARCHAR(100)   DEFAULT '',
            reason          TEXT,
            contact_id      VARCHAR(100)   DEFAULT '',
            amount          BIGINT UNSIGNED NOT NULL DEFAULT 0,
            payment_method  VARCHAR(20)    NOT NULL DEFAULT '',
            payment_status  VARCHAR(20)    NOT NULL DEFAULT 'pending',
            wallet_tx_id    BIGINT UNSIGNED DEFAULT NULL,
            authority       VARCHAR(100)   DEFAULT NULL,
            ref_id          VARCHAR(100)   DEFAULT NULL,
            manual_receipt  TEXT           DEFAULT NULL,
            status          VARCHAR(20)    NOT NULL DEFAULT 'pending',
            admin_note      TEXT,
            created_at      DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at      DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_chat (chat_id),
            KEY idx_status (status),
            KEY idx_authority (authority)
        ) $c;");

        // ─── درخواست‌های شماره مجازی ─────────────────────────────────────
        // وضعیت‌ها مشابه رفع تعلیق
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_vnumber (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id         VARCHAR(64)    NOT NULL,
            user_name       VARCHAR(100)   DEFAULT '',
            contact_id      VARCHAR(100)   DEFAULT '',
            amount          BIGINT UNSIGNED NOT NULL DEFAULT 0,
            payment_method  VARCHAR(20)    NOT NULL DEFAULT '',
            payment_status  VARCHAR(20)    NOT NULL DEFAULT 'pending',
            wallet_tx_id    BIGINT UNSIGNED DEFAULT NULL,
            authority       VARCHAR(100)   DEFAULT NULL,
            ref_id          VARCHAR(100)   DEFAULT NULL,
            delivered_number VARCHAR(30)   DEFAULT NULL,
            status          VARCHAR(20)    NOT NULL DEFAULT 'pending',
            admin_note      TEXT,
            created_at      DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at      DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_chat (chat_id),
            KEY idx_status (status),
            KEY idx_authority (authority)
        ) $c;");

        // ─── متادیتای کاربران (قفل کانال و سایر فلگ‌ها) ───
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_user_meta (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id     VARCHAR(64)    NOT NULL,
            meta_key    VARCHAR(80)    NOT NULL,
            meta_value  TEXT,
            updated_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uk_chat_meta (chat_id, meta_key),
            KEY idx_chat (chat_id)
        ) $c;");

        // ─── دانلودهای روبینو ────────────────────────────────────────────
        // type: post | story    status: success | failed
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_rubino_downloads (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id     VARCHAR(64)    NOT NULL,
            link        TEXT           NOT NULL,
            type        VARCHAR(10)    NOT NULL DEFAULT 'post',
            media_count TINYINT        NOT NULL DEFAULT 0,
            status      VARCHAR(10)    NOT NULL DEFAULT 'success',
            created_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_chat   (chat_id),
            KEY idx_type   (type),
            KEY idx_status (status),
            KEY idx_date   (created_at)
        ) $c;");
        // ─── اشتراک‌های روبینو (خرید / دعوت) ────────────────────────────
        // source: 'sub' = خرید پرداختی | 'invite' = جایزه دعوت | 'pending' = در انتظار پرداخت
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_rubino_subs (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id     VARCHAR(64)    NOT NULL,
            source      VARCHAR(10)    NOT NULL DEFAULT 'sub',
            days        SMALLINT       NOT NULL DEFAULT 30,
            expires_at  DATETIME       NOT NULL,
            ref         VARCHAR(128)   DEFAULT '',
            created_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_chat    (chat_id),
            KEY idx_source  (source),
            KEY idx_expires (expires_at)
        ) $c;");


                // ─── تیکت‌های پشتیبانی ───────────────────────────────────────────
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_support_tickets (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id     VARCHAR(64)    NOT NULL,
            user_name   VARCHAR(100)   DEFAULT '',
            subject     TEXT           DEFAULT NULL,
            status      VARCHAR(20)    NOT NULL DEFAULT 'open',
            created_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_chat   (chat_id),
            KEY idx_status (status)
        ) $c;");

        // ─── پیام‌های تیکت‌های پشتیبانی ─────────────────────────────────
        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_support_msgs (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id   BIGINT UNSIGNED NOT NULL,
            sender      VARCHAR(10)    NOT NULL DEFAULT 'user',
            message     TEXT           NOT NULL,
            file_id     VARCHAR(255)   NOT NULL DEFAULT '',
            created_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_ticket (ticket_id)
        ) $c;");
    }

    // ─── کاربران ────────────────────────────────────────────────────────────

    public static function get_user( string $chat_id ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_users WHERE chat_id=%s LIMIT 1",
            $chat_id
        ));
    }

    /**
     * جستجوی کاربران بر اساس chat_id (دقیق)، یوزرنیم یا نام (LIKE).
     * @return object[] لیستی از رکوردهای کاربر (حداکثر $limit تا)
     */
    public static function find_users( string $query, int $limit = 10 ): array {
        global $wpdb;
        $q = trim( $query );
        if ( $q === '' ) return [];
        $t      = $wpdb->prefix . 'grb_users';
        $bare   = ltrim( $q, '@' );
        $like   = '%' . $wpdb->esc_like( $bare ) . '%';
        $limit  = max( 1, min( 50, $limit ) );
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$t}
             WHERE chat_id = %s
                OR sender_id = %s
                OR username LIKE %s
                OR first_name LIKE %s
             ORDER BY updated_at DESC
             LIMIT %d",
            $q, $q, $like, $like, $limit
        ));
    }

    public static function upsert_user( string $chat_id, array $data ): void {
        global $wpdb;
        $exists = self::get_user( $chat_id );
        $table  = $wpdb->prefix . 'grb_users';

        $allowed = [
            'sender_id'   => '%s',
            'first_name'  => '%s',
            'username'    => '%s',
            'email'       => '%s',
            'phone'       => '%s',
            'invite_code' => '%s',
            'state'       => '%s',
            'state_data'  => '%s',
            'last_msg_id' => '%s',
            'is_blocked'  => '%d',
        ];

        $fields = []; $formats = [];
        foreach ( $allowed as $key => $fmt ) {
            if ( array_key_exists( $key, $data ) ) {
                $fields[$key]  = $data[$key];
                $formats[]     = $fmt;
            }
        }

        if ( $exists ) {
            if ( empty($fields) ) return;
            $wpdb->update( $table, $fields, ['chat_id'=>$chat_id], $formats, ['%s'] );
        } else {
            $fields['chat_id'] = $chat_id;
            $formats[]         = '%s';
            $wpdb->insert( $table, $fields, $formats );
        }
    }

    public static function set_state( string $chat_id, string $state, array $state_data = [] ): void {
        self::upsert_user( $chat_id, [
            'state'      => $state,
            'state_data' => wp_json_encode( $state_data, JSON_UNESCAPED_UNICODE ),
        ]);
    }

    public static function get_state_data( object $user ): array {
        if ( empty($user->state_data) ) return [];
        $d = json_decode( $user->state_data, true );
        return is_array($d) ? $d : [];
    }

    // ─── سفارش‌ها ───────────────────────────────────────────────────────────

    public static function link_order( int $order_id, string $chat_id, string $order_type = 'paid' ): void {
        global $wpdb;
        $wpdb->replace( $wpdb->prefix.'grb_orders', [
            'order_id'   => $order_id,
            'order_type' => $order_type,
            'chat_id'    => $chat_id,
            'delivered'  => 0,
            'created_at' => current_time('mysql'),
        ], ['%d','%s','%s','%d','%s'] );
    }

    public static function get_order_link( int $order_id, string $order_type = 'paid' ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_orders WHERE order_id=%d AND order_type=%s LIMIT 1",
            $order_id, $order_type
        ));
    }

    public static function mark_order_delivered( int $order_id, string $order_type = 'paid' ): void {
        global $wpdb;
        $wpdb->update( $wpdb->prefix.'grb_orders',
            ['delivered'=>1],
            ['order_id'=>$order_id, 'order_type'=>$order_type],
            ['%d'], ['%d','%s']
        );
    }

    /** سفارش‌های تحویل‌شده‌ی یک کاربر (برای پنل ادمین). */
    public static function get_delivered_orders( string $chat_id, int $limit = 15 ): array {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT order_id, order_type, created_at FROM {$wpdb->prefix}grb_orders
             WHERE chat_id=%s AND delivered=1 ORDER BY id DESC LIMIT %d",
            $chat_id, $limit
        )) ?: [];
    }

    public static function count_delivered_orders( string $chat_id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}grb_orders WHERE chat_id=%s AND delivered=1",
            $chat_id
        ));
    }

    // ─── لاگ ───────────────────────────────────────────────────────────────

    public static function log( ?string $chat_id, string $direction, string $event, $payload = null ): void {
        if ( ! get_option('grb_enable_logs', 1) ) return;
        global $wpdb;
        $wpdb->insert( $wpdb->prefix.'grb_logs', [
            'chat_id'   => $chat_id,
            'direction' => $direction,
            'event'     => substr($event, 0, 50),
            'payload'   => is_string($payload) ? $payload : wp_json_encode($payload, JSON_UNESCAPED_UNICODE),
        ], ['%s','%s','%s','%s'] );

        // پاکسازی لاگ‌های قدیمی (فقط ۱۰۰۰ رکورد آخر نگه داشته میشه)
        // به‌جای DELETE … WHERE id NOT IN (SELECT …) که پرهزینه است، شناسه‌ی
        // مرزی را می‌گیریم و یک حذفِ بازه‌ای روی کلیدِ اصلی می‌زنیم (سریع‌تر).
        if ( rand(1, 50) === 1 ) {
            $cut = (int) $wpdb->get_var(
                "SELECT id FROM {$wpdb->prefix}grb_logs ORDER BY id DESC LIMIT 1 OFFSET 1000"
            );
            if ( $cut > 0 ) {
                $wpdb->query( $wpdb->prepare(
                    "DELETE FROM {$wpdb->prefix}grb_logs WHERE id < %d",
                    $cut
                ) );
            }
        }
    }
    // ─── تیکت‌های پشتیبانی ─────────────────────────────────────────────────

    public static function ensure_support_tables(): void {
        // migration مستقل: ستون file_id را تضمین کن (حتی روی نصب‌هایی که قبلاً v1 شده‌اند)
        self::ensure_support_file_id_column();

        if ( get_option('grb_support_tables_v1') ) return;

        global $wpdb;
        $c = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_support_tickets (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_id     VARCHAR(64)    NOT NULL,
            user_name   VARCHAR(100)   DEFAULT '',
            subject     TEXT           DEFAULT NULL,
            status      VARCHAR(20)    NOT NULL DEFAULT 'open',
            created_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_chat   (chat_id),
            KEY idx_status (status)
        ) $c;");

        dbDelta("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}grb_support_msgs (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id   BIGINT UNSIGNED NOT NULL,
            sender      VARCHAR(10)    NOT NULL DEFAULT 'user',
            message     TEXT           NOT NULL,
            file_id     VARCHAR(255)   NOT NULL DEFAULT '',
            created_at  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_ticket (ticket_id)
        ) $c;");

        update_option('grb_support_tables_v1', '1');
        update_option('grb_support_fileid_v1', '1');
    }

    /**
     * Migration مستقل برای ستون file_id جدول پیام‌های پشتیبانی.
     * این متد جدا از فلگ v1 است تا روی نصب‌های قدیمی هم اجرا شود.
     * بسیار سبک است: بعد از اولین اجرا فقط یک get_option انجام می‌شود.
     */
    private static function ensure_support_file_id_column(): void {
        if ( get_option('grb_support_fileid_v1') ) return;

        global $wpdb;
        $t = $wpdb->prefix . 'grb_support_msgs';

        // فقط اگر جدول وجود دارد
        $table_exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
             WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
            DB_NAME, $t
        ));
        if ( ! $table_exists ) return; // هنوز ساخته نشده؛ هنگام ساخت ستون را دارد

        $has_file_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'file_id'",
            DB_NAME, $t
        ));
        if ( ! $has_file_id ) {
            $wpdb->query( "ALTER TABLE {$t} ADD COLUMN file_id VARCHAR(255) NOT NULL DEFAULT '' AFTER message" );
        }
        update_option('grb_support_fileid_v1', '1');
    }

    public static function create_support_ticket( string $chat_id, string $user_name, string $first_message, string $file_id = '' ): int {
        self::ensure_support_tables();
        global $wpdb;
        $result = $wpdb->insert(
            $wpdb->prefix . 'grb_support_tickets',
            [
                'chat_id'   => $chat_id,
                'user_name' => $user_name,
                'subject'   => mb_substr( $first_message, 0, 100 ),
                'status'    => 'open',
            ],
            [ '%s', '%s', '%s', '%s' ]
        );
        if ( $result === false ) {
            self::log( $chat_id, 'in', 'support_ticket_error', [
                'last_error' => $wpdb->last_error,
                'last_query' => $wpdb->last_query,
            ]);
            return 0;
        }
        $ticket_id = (int) $wpdb->insert_id;
        if ( $ticket_id ) {
            self::add_support_message( $ticket_id, 'user', $first_message, $file_id );
        }
        return $ticket_id;
    }

    public static function get_open_ticket( string $chat_id ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_support_tickets WHERE chat_id=%s AND status='open' ORDER BY id DESC LIMIT 1",
            $chat_id
        ));
    }

    public static function get_ticket( int $ticket_id ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_support_tickets WHERE id=%d LIMIT 1",
            $ticket_id
        ));
    }

    public static function close_ticket( int $ticket_id ): void {
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'grb_support_tickets',
            [ 'status' => 'closed' ],
            [ 'id'     => $ticket_id ],
            [ '%s' ], [ '%d' ]
        );
    }

    public static function add_support_message( int $ticket_id, string $sender, string $message, string $file_id = '' ): void {
        self::ensure_support_file_id_column();
        global $wpdb;
        $wpdb->insert(
            $wpdb->prefix . 'grb_support_msgs',
            [ 'ticket_id' => $ticket_id, 'sender' => $sender, 'message' => $message, 'file_id' => $file_id ],
            [ '%d', '%s', '%s', '%s' ]
        );
    }

    public static function get_ticket_messages( int $ticket_id ): array {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_support_msgs WHERE ticket_id=%d ORDER BY id ASC",
            $ticket_id
        ));
    }

    /**
     * پاک‌سازی خودکار پیوست‌های قدیمی پشتیبانی.
     * فقط ارجاعِ file_id پاک می‌شود (خود فایل روی سرور روبیکاست، نه هاست).
     * پیام متنی دست‌نخورده می‌ماند؛ فقط دیگر به‌عنوان پیوست شناخته نمی‌شود.
     * @param int $hours سن پیوست برای حذف (پیش‌فرض ۷۲ ساعت)
     * @return int تعداد رکوردهای پاک‌شده
     */
    public static function purge_old_support_attachments( int $hours = 72 ): int {
        self::ensure_support_file_id_column();
        global $wpdb;
        $t = $wpdb->prefix . 'grb_support_msgs';
        $affected = $wpdb->query( $wpdb->prepare(
            "UPDATE {$t} SET file_id = '' WHERE file_id <> '' AND created_at < (NOW() - INTERVAL %d HOUR)",
            $hours
        ));
        return (int) $affected;
    }

    public static function get_open_tickets_for_admin(): array {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT t.*,
                    (SELECT message FROM {$wpdb->prefix}grb_support_msgs WHERE ticket_id=t.id ORDER BY id DESC LIMIT 1) AS last_message,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}grb_support_msgs WHERE ticket_id=t.id) AS msg_count
             FROM {$wpdb->prefix}grb_support_tickets t
             WHERE t.status='open'
             ORDER BY t.updated_at DESC LIMIT 50"
        );
    }

    public static function touch_ticket( int $ticket_id ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}grb_support_tickets SET updated_at=NOW() WHERE id=%d",
            $ticket_id
        ));
    }

    // ─── دسته‌بندی تیکت‌ها برای پنل ادمین ─────────────────────────────────────
    //
    // تیکت‌ها بر اساس «آخرین فرستندهٔ پیام» و «سن تیکت» دسته‌بندی می‌شوند
    // (همه به‌صورت محاسبه در لحظهٔ کوئری — بدون نیاز به کرون):
    //   open       : باز، آخرین پیام از کاربر، کمتر از $overdue_hours ساعت (منتظر پاسخ ادمین)
    //   answered   : باز، آخرین پیام از ادمین (توپ در زمین کاربر)
    //   unanswered : باز، آخرین پیام از کاربر، بیشتر از $overdue_hours ساعت (بی‌پاسخ)
    //   closed     : بسته‌شده

    /** شرط SQL هر دسته — برمی‌گرداند [inner_status, outer_where, order_dir] */
    private static function ticket_category_clause( string $category, int $overdue_hours ): array {
        $h = max( 1, $overdue_hours );   // ساعت — int امن (cast شده)
        switch ( $category ) {
            case 'answered':
                return [ 'open', "q.last_sender = 'admin'", 'DESC' ];
            case 'unanswered':
                return [ 'open', "(q.last_sender IS NULL OR q.last_sender <> 'admin') AND q.updated_at <  (NOW() - INTERVAL {$h} HOUR)", 'ASC' ];
            case 'closed':
                return [ 'closed', '1=1', 'DESC' ];
            case 'open':
            default:
                return [ 'open', "(q.last_sender IS NULL OR q.last_sender <> 'admin') AND q.updated_at >= (NOW() - INTERVAL {$h} HOUR)", 'ASC' ];
        }
    }

    /** تعداد تیکت‌های یک دسته */
    public static function count_admin_tickets_by_category( string $category, int $overdue_hours = 48 ): int {
        self::ensure_support_tables();
        global $wpdb;
        list( $status, $where ) = self::ticket_category_clause( $category, $overdue_hours );
        $p = $wpdb->prefix;
        $sql = "SELECT COUNT(*) FROM (
                    SELECT t.status, t.updated_at,
                        (SELECT m.sender FROM {$p}grb_support_msgs m WHERE m.ticket_id = t.id ORDER BY m.id DESC LIMIT 1) AS last_sender
                    FROM {$p}grb_support_tickets t
                    WHERE t.status = %s
                ) q
                WHERE {$where}";
        return (int) $wpdb->get_var( $wpdb->prepare( $sql, $status ) );
    }

    /** لیست صفحه‌بندی‌شدهٔ تیکت‌های یک دسته (با last_message و msg_count) */
    public static function get_admin_tickets_by_category( string $category, int $limit = 6, int $offset = 0, int $overdue_hours = 48 ): array {
        self::ensure_support_tables();
        global $wpdb;
        list( $status, $where, $dir ) = self::ticket_category_clause( $category, $overdue_hours );
        $p   = $wpdb->prefix;
        $dir = ( $dir === 'ASC' ) ? 'ASC' : 'DESC';
        $sql = "SELECT * FROM (
                    SELECT t.*,
                        (SELECT message FROM {$p}grb_support_msgs WHERE ticket_id = t.id ORDER BY id DESC LIMIT 1) AS last_message,
                        (SELECT COUNT(*) FROM {$p}grb_support_msgs WHERE ticket_id = t.id)                         AS msg_count,
                        (SELECT sender  FROM {$p}grb_support_msgs WHERE ticket_id = t.id ORDER BY id DESC LIMIT 1) AS last_sender
                    FROM {$p}grb_support_tickets t
                    WHERE t.status = %s
                ) q
                WHERE {$where}
                ORDER BY q.updated_at {$dir}
                LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $status, $limit, $offset ) );
        return is_array( $rows ) ? $rows : [];
    }

    /** آمار کامل تیکت‌ها برای داشبورد/صفحهٔ آمار */
    public static function ticket_stats( int $overdue_hours = 48 ): array {
        self::ensure_support_tables();
        global $wpdb;
        $h = max( 1, $overdue_hours );
        $p = $wpdb->prefix;

        // شمارش همهٔ دسته‌ها در یک کوئری
        $row = $wpdb->get_row(
            "SELECT
                SUM(q.status='open'   AND (q.last_sender IS NULL OR q.last_sender<>'admin') AND q.updated_at >= (NOW() - INTERVAL {$h} HOUR)) AS open_cnt,
                SUM(q.status='open'   AND q.last_sender='admin')                                                                              AS answered_cnt,
                SUM(q.status='open'   AND (q.last_sender IS NULL OR q.last_sender<>'admin') AND q.updated_at <  (NOW() - INTERVAL {$h} HOUR)) AS unanswered_cnt,
                SUM(q.status='closed')                                                                                                        AS closed_cnt,
                SUM(q.status='open')                                                                                                          AS open_total,
                COUNT(*)                                                                                                                      AS total
             FROM (
                SELECT t.status, t.updated_at,
                    (SELECT m.sender FROM {$p}grb_support_msgs m WHERE m.ticket_id = t.id ORDER BY m.id DESC LIMIT 1) AS last_sender
                FROM {$p}grb_support_tickets t
             ) q",
            ARRAY_A
        );

        $today = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}grb_support_tickets WHERE DATE(created_at) = CURDATE()" );
        $week  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}grb_support_tickets WHERE created_at >= (NOW() - INTERVAL 7 DAY)" );

        return [
            'open'       => (int) ( $row['open_cnt']       ?? 0 ),
            'answered'   => (int) ( $row['answered_cnt']   ?? 0 ),
            'unanswered' => (int) ( $row['unanswered_cnt'] ?? 0 ),
            'closed'     => (int) ( $row['closed_cnt']     ?? 0 ),
            'open_total' => (int) ( $row['open_total']     ?? 0 ),
            'total'      => (int) ( $row['total']          ?? 0 ),
            'today'      => $today,
            'week'       => $week,
        ];
    }

    // ─── آمار و لاگ روبینو دانلودر ─────────────────────────────────────────

    /**
     * ثبت یک دانلود روبینو
     */
    public static function log_rubino_download(
        string $chat_id,
        string $link,
        string $type = 'post',
        int    $media_count = 0,
        string $status = 'success'
    ): void {
        global $wpdb;
        $table = $wpdb->prefix . 'grb_rubino_downloads';

        // اگه جدول هنوز ساخته نشده، اینجا می‌سازیمش
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s",
            DB_NAME, $table
        ));
        if ( ! $exists ) {
            self::install();
        }

        $wpdb->insert(
            $table,
            [
                'chat_id'     => $chat_id,
                'link'        => mb_substr( $link, 0, 2048 ),
                'type'        => in_array( $type, ['post','story'], true ) ? $type : 'post',
                'media_count' => max( 0, $media_count ),
                'status'      => in_array( $status, ['success','failed'], true ) ? $status : 'success',
            ],
            [ '%s', '%s', '%s', '%d', '%s' ]
        );
    }

    /**
     * آمار کلی دانلودهای روبینو
     * برمی‌گردونه: today, yesterday, total (موفق)
     */
    public static function get_rubino_download_stats(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'grb_rubino_downloads';

        // چک می‌کنیم جدول وجود داره قبل از query
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s",
            DB_NAME, $table
        ));
        if ( ! $exists ) {
            return [ 'today'=>0, 'yesterday'=>0, 'total'=>0, 'failed'=>0, 'unique_users'=>0 ];
        }

        // از تاریخ وردپرس استفاده می‌کنیم نه timezone سرور MySQL
        $today_date     = current_time('Y-m-d');
        $yesterday_date = gmdate( 'Y-m-d', strtotime( current_time('mysql') ) - DAY_IN_SECONDS );

        $today = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE status='success' AND DATE(created_at)=%s",
            $today_date
        ));
        $yesterday = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE status='success' AND DATE(created_at)=%s",
            $yesterday_date
        ));
        $total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table} WHERE status='success'"
        );
        $failed = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table} WHERE status='failed'"
        );
        $unique_users = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT chat_id) FROM {$table} WHERE status='success'"
        );
        return compact( 'today', 'yesterday', 'total', 'failed', 'unique_users' );
    }

    /**
     * لیست آخرین دانلودها با لینک پست‌ها
     * @param int $limit تعداد رکورد
     * @param string $filter  'all' | 'post' | 'story'
     * @return array
     */
    public static function get_rubino_download_history( int $limit = 100, string $filter = 'all' ): array {
        global $wpdb;
        $table = $wpdb->prefix . 'grb_rubino_downloads';

        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s",
            DB_NAME, $table
        ));
        if ( ! $exists ) return [];

        $where = "WHERE status='success'";
        if ( $filter === 'post' )  $where .= " AND type='post'";
        if ( $filter === 'story' ) $where .= " AND type='story'";
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} {$where} ORDER BY id DESC LIMIT %d",
                $limit
            )
        );
    }

    /**
     * گرفتن یک meta value برای کاربر
     */
    public static function get_user_meta( string $chat_id, string $key ): ?string {
        global $wpdb;
        return $wpdb->get_var( $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->prefix}grb_user_meta WHERE chat_id=%s AND meta_key=%s LIMIT 1",
            $chat_id, $key
        ));
    }



}