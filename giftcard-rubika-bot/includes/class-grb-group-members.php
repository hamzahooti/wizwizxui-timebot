<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_GroupMembers — مدیریت اعضای جدید
 *
 * • پیام خوشامدگویی قابل شخصی‌سازی (متن + تصویر اختیاری) با متغیرهای {name} {group} {count}
 * • پیام خروج اعضا
 * • نمایش قوانین گروه برای اعضای جدید
 * • سیستم تأیید عضویت (کپچا) برای جلوگیری از ورود ربات‌ها
 * • نگهداری فهرست اعضا (آخرین فعالیت، تاریخ عضویت، تولد)
 */
class GRB_GroupMembers {

    private static function tbl(): string { global $wpdb; return $wpdb->prefix . 'grb_group_members'; }

    /* ───────────────────────── ردیابی اعضا ───────────────────────── */

    public static function touch( string $chat_id, string $user_guid, string $first_name = '' ): void {
        if ( $user_guid === '' ) return;
        global $wpdb;
        $now = current_time('mysql');
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO " . self::tbl() . " (group_chat_id, user_guid, first_name, joined_at, last_seen)
             VALUES (%s,%s,%s,%s,%s)
             ON DUPLICATE KEY UPDATE last_seen=VALUES(last_seen)" .
             ( $first_name !== '' ? ", first_name=VALUES(first_name)" : "" ),
            $chat_id, $user_guid, mb_substr( $first_name, 0, 120 ), $now, $now
        ) );
    }

    public static function get_member( string $chat_id, string $user_guid ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . self::tbl() . " WHERE group_chat_id=%s AND user_guid=%s LIMIT 1",
            $chat_id, $user_guid
        ) );
    }

    /**
     * نامِ یک عضو را تضمین می‌کند:
     *   ۱) اگر در دیتابیس داریم، همان (بدونِ هیچ تماسِ شبکه‌ای).
     *   ۲) وگرنه، اگر اکانتِ سلف لاگین باشد، «یک‌بار» با getUserInfo نامش را می‌گیرد،
     *      ذخیره می‌کند و برمی‌گرداند.
     *
     * چون روبیکا نامِ اعضای گروه را در Bot API نمی‌دهد، تنها راهِ گرفتنِ نام/آیدی،
     * API مسنجر (سلف) است. برای جلوگیری از تماسِ تکراری، برای هر شناسه حداکثر
     * یک تلاش در هر ۶ ساعت انجام می‌شود (قفلِ transient).
     *
     * @return string نام یا '' اگر هنوز معلوم نیست.
     */
    public static function ensure_name( string $chat_id, string $user_guid ): string {
        $user_guid = trim( $user_guid );
        if ( $user_guid === '' ) return '';

        // ۱) نامِ ذخیره‌شده
        $m = self::get_member( $chat_id, $user_guid );
        if ( $m && trim( (string) ( $m->first_name ?? '' ) ) !== '' ) {
            return (string) $m->first_name;
        }

        // ۲) فقط اگر سلف لاگین باشد، تلاش برای حل. (بدونِ قفلِ ۶‌ساعته؛ خودِ
        //    «نقشهٔ اعضا» کوتاه‌مدت کش می‌شود تا روی هر پیام، گروه دوباره فهرست نشود،
        //    ولی نام به‌محضِ آماده‌شدن نمایش داده می‌شود.)
        if ( ! class_exists( 'GRB_Rubino' ) || ! GRB_Rubino::is_logged_in() ) {
            return '';
        }

        $name = GRB_Rubino::resolve_user_name_direct( $user_guid, $chat_id );

        // ذخیره‌ی نتیجه‌ی موفق (اگر رکورد از قبل هست)
        if ( $name !== '' ) {
            global $wpdb;
            if ( $m ) {
                $wpdb->update(
                    self::tbl(),
                    [ 'first_name' => mb_substr( $name, 0, 120 ) ],
                    [ 'group_chat_id' => $chat_id, 'user_guid' => $user_guid ]
                );
            } else {
                self::touch( $chat_id, $user_guid, $name );
            }
        }
        return $name;
    }

    /**
     * نامِ نمایشیِ یک عضو برای متن‌ها (لیست‌ها، اخطار، سوابق و …).
     * ترتیب: نامِ دیتابیس → حلِ سلف → نسخه‌ی کوتاه‌شده‌ی شناسه به‌جای GUIDِ بلند.
     */
    public static function display_name( string $chat_id, string $user_guid ): string {
        $user_guid = trim( $user_guid );
        if ( $user_guid === '' ) return 'کاربر عزیز';
        $name = self::ensure_name( $chat_id, $user_guid );
        if ( $name !== '' ) return $name;
        // اگر نام پیدا نشد (سلف عضوِ گروه نیست)، شناسه‌ی خام را نشان نده
        return 'کاربر عزیز';
    }

    /* ───────────────────────── تشخیص ورود/خروج ───────────────────────── */

    /**
     * بررسی آپدیت برای رویداد ورود/خروج عضو.
     * روبیکا برای رویدادها event_data یا متن سیستمی می‌فرستد؛ هر دو حالت
     * را به‌صورت محافظه‌کارانه پوشش می‌دهیم.
     * خروجی: ['type'=>'join'|'leave'|'','guids'=>[],'names'=>[]]
     */
    public static function detect_event( array $upd, array $msg ): array {
        $none = [ 'type' => '', 'guids' => [], 'names' => [], 'actor' => '' ];

        // تشخیصِ «دعوت‌کننده/اضافه‌کننده» (هر نامِ فیلدی که روبیکا بفرستد)
        $actor = '';
        $ev_for_actor = $msg['event_data'] ?? $upd['event_data'] ?? [];
        foreach ( [ 'author_object_guid', 'author_guid', 'author', 'actor_guid', 'actor', 'admin_guid', 'object_guid' ] as $ak ) {
            $cand = '';
            if ( is_array( $ev_for_actor ) && ! empty( $ev_for_actor[ $ak ] ) ) $cand = (string) $ev_for_actor[ $ak ];
            elseif ( ! empty( $msg[ $ak ] ) ) $cand = (string) $msg[ $ak ];
            elseif ( ! empty( $upd[ $ak ] ) ) $cand = (string) $upd[ $ak ];
            if ( $cand !== '' ) { $actor = $cand; break; }
        }
        // در برخی نسخه‌ها پیامِ سیستمیِ «اضافه‌کردن» فرستنده دارد (همان اضافه‌کننده)
        if ( $actor === '' ) {
            $sid = (string)( $msg['sender_id'] ?? $upd['sender_id'] ?? '' );
            if ( $sid !== '' ) $actor = $sid;
        }

        $event = $msg['event_data'] ?? $upd['event_data'] ?? null;
        if ( is_array( $event ) ) {
            $etype = strtolower( (string)( $event['type'] ?? $event['event_type'] ?? '' ) );
            $guids = [];
            foreach ( [ 'peer_objects', 'users', 'members', 'object_guids' ] as $k ) {
                if ( ! empty( $event[ $k ] ) && is_array( $event[ $k ] ) ) {
                    foreach ( $event[ $k ] as $u ) {
                        if ( is_string( $u ) ) $guids[] = $u;
                        elseif ( is_array( $u ) && ! empty( $u['object_guid'] ) ) $guids[] = (string) $u['object_guid'];
                        elseif ( is_array( $u ) && ! empty( $u['user_guid'] ) )   $guids[] = (string) $u['user_guid'];
                    }
                }
            }
            if ( strpos( $etype, 'add' ) !== false || strpos( $etype, 'join' ) !== false || strpos( $etype, 'new' ) !== false ) {
                return [ 'type' => 'join', 'guids' => $guids, 'names' => [], 'actor' => $actor ];
            }
            if ( strpos( $etype, 'remove' ) !== false || strpos( $etype, 'leave' ) !== false || strpos( $etype, 'left' ) !== false || strpos( $etype, 'kick' ) !== false ) {
                return [ 'type' => 'leave', 'guids' => $guids, 'names' => [], 'actor' => $actor ];
            }
        }

        // پیام سیستمی متنی (مثل «X به گروه پیوست»)
        $text = (string)( $msg['text'] ?? $upd['text'] ?? '' );
        if ( $text !== '' && empty( $msg['sender_id'] ) && empty( $upd['sender_id'] ) ) {
            // ورود: پیوست/اضافه شد/عضو شد/اضافه کرد/خوش آمد(ید)
            if ( preg_match('/(.+?)\s*(?:به گروه\s*)?(?:اضافه شد|اضافه کرد|پیوست|عضو(?:\s*گروه)?\s*شد|ملحق شد|وارد شد)/u', $text, $m)
              || preg_match('/(?:اضافه کرد|دعوت کرد)\s*(.+)/u', $text, $m) ) {
                return [ 'type' => 'join', 'guids' => [], 'names' => [ trim( $m[1] ) ], 'actor' => $actor ];
            }
            // خروج: ترک کرد/خارج شد/حذف شد/اخراج شد/رفت
            if ( preg_match('/(.+?)\s*(?:گروه را ترک کرد|از گروه\s*(?:خارج|حذف|اخراج)\s*شد|ترک کرد|خارج شد|اخراج شد|left)/u', $text, $m) ) {
                return [ 'type' => 'leave', 'guids' => [], 'names' => [ trim( $m[1] ) ], 'actor' => $actor ];
            }
        }
        return $none;
    }

    /** پردازش ورود عضو جدید: خوشامد + قوانین + کپچا */
    public static function on_join( string $chat_id, array $guids, array $names, string $actor = '' ): void {
        $S = 'GRB_GroupSettings';
        global $wpdb;
        $now = current_time('mysql');

        // ثبت عضویت
        foreach ( $guids as $g ) {
            $wpdb->query( $wpdb->prepare(
                "INSERT INTO " . self::tbl() . " (group_chat_id,user_guid,joined_at,last_seen) VALUES (%s,%s,%s,%s)
                 ON DUPLICATE KEY UPDATE joined_at=IF(joined_at IS NULL, VALUES(joined_at), joined_at), last_seen=VALUES(last_seen)",
                $chat_id, $g, $now, $now
            ) );
        }
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'member_join', implode( ',', $guids ), [ 'detail' => implode( '، ', $names ), 'by' => $actor ] );
        }

        // 🆕 اعتباردهیِ دعوت به اضافه‌کننده (برای قابلیتِ «اجبارِ دعوت برای چت»)
        if ( $actor !== '' && ! empty( $guids ) ) {
            // اضافه‌کننده نباید خودش جزوِ تازه‌واردها باشد و نباید ربات/خالی باشد
            $credit = 0;
            foreach ( $guids as $g ) { if ( $g !== '' && $g !== $actor ) $credit++; }
            if ( $credit > 0 ) self::credit_invite( $chat_id, $actor, $credit );
        }

        $display = $names ? implode( '، ', $names ) : ( $guids ? implode( '، ', $guids ) : 'دوست جدید' );

        // پیام خوشامد + قوانین (منطقِ مشترک)
        self::send_welcome_and_rules( $chat_id, $display );

        // کپچا
        if ( $S::is_on( $chat_id, 'captcha_enabled' ) && $guids ) {
            foreach ( $guids as $g ) self::start_captcha( $chat_id, $g, $display );
        }
    }

    /** افزودنِ N به شمارنده‌ی دعوتِ یک کاربر (برای «اجبارِ دعوت»). */
    public static function credit_invite( string $chat_id, string $user_guid, int $n = 1 ): void {
        if ( $user_guid === '' || $n <= 0 ) return;
        global $wpdb;
        // اطمینان از وجودِ ردیفِ عضو
        self::touch( $chat_id, $user_guid );
        $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl() . " SET invites_count = invites_count + %d WHERE group_chat_id=%s AND user_guid=%s",
            $n, $chat_id, $user_guid
        ) );
    }

    /** تعدادِ دعوت‌های ثبت‌شده‌ی یک کاربر. */
    public static function get_invites( string $chat_id, string $user_guid ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT invites_count FROM " . self::tbl() . " WHERE group_chat_id=%s AND user_guid=%s LIMIT 1",
            $chat_id, $user_guid
        ) );
    }

    /** صفر/تنظیمِ دستیِ شمارنده‌ی دعوتِ یک کاربر (برای پنل). */
    public static function set_invites( string $chat_id, string $user_guid, int $n ): void {
        if ( $user_guid === '' ) return;
        if ( $n < 0 ) $n = 0;
        self::touch( $chat_id, $user_guid );
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl() . " SET invites_count=%d WHERE group_chat_id=%s AND user_guid=%s",
            $n, $chat_id, $user_guid
        ) );
    }

    /* ───── 🆕 شمارنده‌ی نمایشِ «عضویت اجباری» (نمایشی) ───── */

    /** چند بار پیامِ عضویت اجباری به این کاربر نشان داده شده است. */
    public static function get_force_shown( string $chat_id, string $user_guid ): int {
        if ( $user_guid === '' ) return 0;
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT force_join_shown FROM " . self::tbl() . " WHERE group_chat_id=%s AND user_guid=%s LIMIT 1",
            $chat_id, $user_guid
        ) );
    }

    /** یکی به شمارنده‌ی نمایشِ عضویت اجباریِ کاربر اضافه می‌کند. */
    public static function incr_force_shown( string $chat_id, string $user_guid ): void {
        if ( $user_guid === '' ) return;
        self::touch( $chat_id, $user_guid );
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl() . " SET force_join_shown = force_join_shown + 1 WHERE group_chat_id=%s AND user_guid=%s",
            $chat_id, $user_guid
        ) );
    }

    /** تنظیمِ دستیِ شمارنده‌ی نمایش (مثلاً صفرکردن برای نمایشِ دوباره). */
    public static function set_force_shown( string $chat_id, string $user_guid, int $n ): void {
        if ( $user_guid === '' ) return;
        if ( $n < 0 ) $n = 0;
        self::touch( $chat_id, $user_guid );
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl() . " SET force_join_shown=%d WHERE group_chat_id=%s AND user_guid=%s",
            $n, $chat_id, $user_guid
        ) );
    }

    /** صفرکردنِ شمارنده‌ی نمایشِ همه‌ی اعضای یک گروه (نمایشِ دوباره برای همه). */
    public static function reset_force_shown_all( string $chat_id ): int {
        global $wpdb;
        return (int) $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl() . " SET force_join_shown=0 WHERE group_chat_id=%s AND force_join_shown>0",
            $chat_id
        ) );
    }

    /* ───── 🆕 شمارنده‌ی نمایشِ «دعوت اجباری» (نمایشی) ───── */

    public static function get_invg_shown( string $chat_id, string $user_guid ): int {
        if ( $user_guid === '' ) return 0;
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT invite_gate_shown FROM " . self::tbl() . " WHERE group_chat_id=%s AND user_guid=%s LIMIT 1",
            $chat_id, $user_guid
        ) );
    }

    public static function incr_invg_shown( string $chat_id, string $user_guid ): void {
        if ( $user_guid === '' ) return;
        self::touch( $chat_id, $user_guid );
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl() . " SET invite_gate_shown = invite_gate_shown + 1 WHERE group_chat_id=%s AND user_guid=%s",
            $chat_id, $user_guid
        ) );
    }

    public static function set_invg_shown( string $chat_id, string $user_guid, int $n ): void {
        if ( $user_guid === '' ) return;
        if ( $n < 0 ) $n = 0;
        self::touch( $chat_id, $user_guid );
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl() . " SET invite_gate_shown=%d WHERE group_chat_id=%s AND user_guid=%s",
            $n, $chat_id, $user_guid
        ) );
    }

    public static function reset_invg_shown_all( string $chat_id ): int {
        global $wpdb;
        return (int) $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl() . " SET invite_gate_shown=0 WHERE group_chat_id=%s AND invite_gate_shown>0",
            $chat_id
        ) );
    }

    /**
     * ارسالِ پیامِ خوش‌آمد و قوانین — از مسیرِ رویدادِ ورود و نیز «اولین پیامِ عضوِ جدید» استفاده می‌شود.
     */
    public static function send_welcome_and_rules( string $chat_id, string $display, string $reply_to_message_id = '' ): void {
        $S = 'GRB_GroupSettings';
        global $wpdb;
        if ( ! class_exists('GRB_API') ) return;

        // پیام خوشامد
        if ( $S::is_on( $chat_id, 'welcome_enabled' ) ) {
            $text = trim( (string) $S::get( $chat_id, 'welcome_text', '' ) );
            if ( $text === '' ) {
                $text = '👋 {name} عزیز، به {group} خوش اومدی! 🌹';
            }
            if ( $text !== '' ) {
                $group = class_exists('GRB_GroupManage') ? ( GRB_GroupManage::get_group( $chat_id )->title ?? '' ) : '';
                $count = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(*) FROM " . self::tbl() . " WHERE group_chat_id=%s", $chat_id
                ) );
                $text = strtr( $text, [
                    '{name}'  => $display,
                    '{group}' => $group !== '' ? $group : 'گروه',
                    '{count}' => (string) $count,
                ] );

                $file_id  = (string) $S::get( $chat_id, 'welcome_file_id', '' );
                $sent_img = false;
                if ( $file_id !== '' ) {
                    // ۱) تلاشِ مستقیم با همان file_id (با کپشنِ قالب‌دار + ریپلای)
                    $r = GRB_API::send_file( $chat_id, $file_id, $text, null, true, $reply_to_message_id );
                    if ( ! empty( $r['ok'] ) ) { $sent_img = true; }
                    else {
                        // ۲) دانلود + آپلودِ مجدد (روشِ مطمئن برای عکس)
                        $fi  = GRB_API::get_file( $file_id );
                        $url = $fi['data']['file_url'] ?? $fi['data']['download_url'] ?? $fi['data']['url'] ?? '';
                        if ( ! empty( $fi['ok'] ) && $url ) {
                            $dl = GRB_API::download_file( $url );
                            if ( ! empty( $dl['ok'] ) ) {
                                $name = 'welcome.' . ( ! empty( $dl['ext'] ) ? $dl['ext'] : 'jpg' );
                                $rr = GRB_API::send_media_from_bytes( $chat_id, (string) $dl['bytes'], $name, 'Image', $text, true, $reply_to_message_id );
                                if ( ! empty( $rr['ok'] ) ) $sent_img = true;
                            }
                        }
                    }
                }
                if ( ! $sent_img ) {
                    // متن (با قالبِ سفارشی + ریپلای)
                    GRB_API::send_message_custom_reply( $chat_id, $text, $reply_to_message_id );
                }
            }
        }

        // نمایش قوانین برای اعضای جدید (با قالبِ سفارشی + ریپلای)
        if ( $S::is_on( $chat_id, 'rules_on_join' ) ) {
            $rules = trim( (string) $S::get( $chat_id, 'rules_text', '' ) );
            if ( $rules !== '' ) {
                GRB_API::send_message_custom_reply( $chat_id, "📜 قوانین گروه:\n━━━━━━━━━━━━━━\n{$rules}", $reply_to_message_id );
            }
        }
    }

    /** آیا این عضو قبلاً در گروه دیده/ثبت شده است؟ */
    public static function is_known( string $chat_id, string $user_guid ): bool {
        if ( $user_guid === '' ) return true;
        global $wpdb;
        $id = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . self::tbl() . " WHERE group_chat_id=%s AND user_guid=%s LIMIT 1",
            $chat_id, $user_guid
        ) );
        return (bool) $id;
    }

    /**
     * وقتی عضوِ جدیدی برای «اولین بار» پیام می‌دهد (راهِ مطمئنِ خوش‌آمد، چون روبیکا
     * رویدادِ ورود را قابل‌اتکا به وب‌هوک نمی‌فرستد).
     */
    public static function on_first_seen( string $chat_id, string $user_guid, string $name, string $reply_to_message_id = '' ): void {
        $display = $name !== '' ? $name : 'دوست جدید';
        self::send_welcome_and_rules( $chat_id, $display, $reply_to_message_id );
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'member_join', $user_guid, [ 'detail' => $display . ' (اولین پیام)' ] );
        }
    }

    public static function on_leave( string $chat_id, array $guids, array $names ): void {
        global $wpdb;
        foreach ( $guids as $g ) {
            $wpdb->delete( self::tbl(), [ 'group_chat_id' => $chat_id, 'user_guid' => $g ], ['%s','%s'] );
        }
        if ( class_exists('GRB_GroupLogs') ) {
            GRB_GroupLogs::add( $chat_id, 'member_leave', implode( ',', $guids ), [ 'detail' => implode( '، ', $names ) ] );
        }

        if ( GRB_GroupSettings::is_on( $chat_id, 'leave_enabled' ) && class_exists('GRB_API') ) {
            $display = $names ? implode( '، ', $names ) : ( $guids ? implode( '، ', $guids ) : 'یک عضو' );
            $text = trim( (string) GRB_GroupSettings::get( $chat_id, 'leave_text', '' ) );
            if ( $text === '' ) {
                $text = '👋 {name} گروه را ترک کرد.';
            }
            if ( $text !== '' ) {
                GRB_API::send_message_custom_reply( $chat_id, strtr( $text, [ '{name}' => $display ] ) );
            }
        }
    }

    /* ───────────────────────── کپچا ───────────────────────── */

    private static function start_captcha( string $chat_id, string $user_guid, string $display ): void {
        $a = random_int( 2, 9 );
        $b = random_int( 1, 9 );
        $answer = (string) ( $a + $b );

        global $wpdb;
        $wpdb->update( self::tbl(),
            [ 'captcha_pending' => 1, 'captcha_answer' => $answer ],
            [ 'group_chat_id' => $chat_id, 'user_guid' => $user_guid ],
            ['%d','%s'], ['%s','%s']
        );

        if ( class_exists('GRB_API') ) {
            GRB_API::send_message_no_keypad( $chat_id,
                "🤖 تأیید عضویت\n"
              . "👤 {$display} عزیز، برای اطمینان از اینکه ربات نیستی،\n"
              . "حاصل جمع زیر را در گروه بفرست:\n\n"
              . "❓ {$a} + {$b} = ?\n\n"
              . "⏳ تا قبل از پاسخ صحیح، پیام‌های دیگرت حذف می‌شود."
            );
        }
    }

    /**
     * اگر کاربر در حالت کپچاست، پیامش را بررسی کن.
     * خروجی: 'pass' (تأیید شد) | 'blocked' (پیام باید حذف شود) | '' (کپچایی در کار نیست)
     */
    public static function captcha_gate( string $chat_id, string $user_guid, string $text ): string {
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'captcha_enabled' ) ) return '';
        $m = self::get_member( $chat_id, $user_guid );
        if ( ! $m || (int) $m->captcha_pending !== 1 ) return '';

        $clean = trim( GRB_GroupAntiSpam::normalize_digits( $text ) );
        if ( $clean !== '' && $clean === (string) $m->captcha_answer ) {
            global $wpdb;
            $wpdb->update( self::tbl(),
                [ 'captcha_pending' => 0, 'captcha_answer' => '' ],
                [ 'group_chat_id' => $chat_id, 'user_guid' => $user_guid ],
                ['%d','%s'], ['%s','%s']
            );
            if ( class_exists('GRB_API') ) {
                GRB_API::send_message_no_keypad( $chat_id, "✅ تأیید شد! به گروه خوش آمدی 🌹" );
            }
            if ( class_exists('GRB_GroupLogs') ) GRB_GroupLogs::add( $chat_id, 'captcha_pass', $user_guid );
            return 'pass';
        }
        if ( class_exists('GRB_GroupLogs') ) GRB_GroupLogs::add( $chat_id, 'captcha_fail', $user_guid );
        return 'blocked';
    }

    /* ───────────────────────── تولد اعضا ───────────────────────── */

    public static function set_birthday( string $chat_id, string $user_guid, string $date ): bool {
        $date = trim( GRB_GroupAntiSpam::normalize_digits( $date ) );
        if ( ! preg_match( '#^(\d{1,2})[/\-](\d{1,2})$#', $date, $m ) ) return false;
        $mm = max( 1, min( 12, (int) $m[1] ) );
        $dd = max( 1, min( 31, (int) $m[2] ) );
        global $wpdb;
        // اطمینان از وجود ردیف
        self::touch( $chat_id, $user_guid );
        $wpdb->update( self::tbl(),
            [ 'birthday' => sprintf( '%02d/%02d', $mm, $dd ) ],
            [ 'group_chat_id' => $chat_id, 'user_guid' => $user_guid ],
            ['%s'], ['%s','%s']
        );
        return true;
    }

    /** کرون روزانه: تبریک تولد در همه‌ی گروه‌ها (تاریخ شمسی: ماه/روز) */
    public static function birthday_tick(): void {
        if ( ! function_exists('wp_date') || ! class_exists('GRB_API') ) return;
        // ماه/روز شمسی از طریق فرمت محلی وردپرس در دسترس نیست؛ از تاریخ میلادی استفاده می‌کنیم
        $today = current_time('m/d'); // کاربر همان فرمت ماه/روز را ثبت می‌کند
        global $wpdb;
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT group_chat_id, user_guid, first_name FROM " . self::tbl() . " WHERE birthday=%s", $today
        ) );
        foreach ( $rows as $r ) {
            $name = $r->first_name !== '' ? $r->first_name : $r->user_guid;
            GRB_API::send_message_no_keypad( (string) $r->group_chat_id,
                "🎂🎉 امروز تولد {$name} است!\nتولدت مبارک 🎈🎁"
            );
        }
    }

    /* ───────────────────────── کاربران غیرفعال ───────────────────────── */

    public static function inactive_text( string $chat_id, int $days = 7 ): string {
        global $wpdb;
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT user_guid, first_name, last_seen FROM " . self::tbl() . "
             WHERE group_chat_id=%s AND (last_seen IS NULL OR last_seen < DATE_SUB(%s, INTERVAL %d DAY))
             ORDER BY last_seen ASC LIMIT 30",
            $chat_id, current_time('mysql'), max( 1, $days )
        ) );
        if ( ! $rows ) return "✅ کاربر غیرفعالی (بیش از {$days} روز) ثبت نشده است.";
        $out = "😴 کاربران غیرفعال (بیش از {$days} روز):\n━━━━━━━━━━━━━━\n";
        foreach ( $rows as $r ) {
            $n = $r->first_name !== '' ? $r->first_name : $r->user_guid;
            $out .= "• {$n} — آخرین فعالیت: " . ( $r->last_seen ?: 'نامشخص' ) . "\n";
        }
        return rtrim( $out );
    }
}
