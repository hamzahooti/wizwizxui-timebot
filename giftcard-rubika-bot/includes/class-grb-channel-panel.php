<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_ChannelPanel — پنلِ مدیریت/انتشارِ کانال روبیکا (v2.83.0)
 *
 * فقط با Bot API کار می‌کند؛ کافی است ربات در کانال «ادمین» باشد. اکانتِ سلف لازم نیست.
 *
 * قابلیت‌ها:
 *   • ثبتِ کانال (با فورواردِ یک پست از کانال، یا @یوزرنیم/شناسه‌ی c0...)
 *   • ارسالِ متن (با فرمتِ سفارشیِ «» () [] {}) و رسانه
 *   • زمان‌بندیِ پست (WP-Cron مشترک با گروه)
 *   • ویرایش/حذفِ آخرین پست یا با شناسه‌ی پیام
 *   • نظرسنجی، فوروارد به کانال، اطلاعاتِ پایه (getChat)
 *
 * نکته: ربات فقط پست‌های «خودش» را مطمئن می‌تواند ویرایش/حذف کند.
 */
class GRB_ChannelPanel {

    const OPT     = 'grb_managed_channels';
    const SEL_TTL = 3600;

    /* ───────────────────────── ذخیره‌سازی ───────────────────────── */

    private static function load_all(): array {
        $a = get_option( self::OPT, [] );
        return is_array( $a ) ? $a : [];
    }
    private static function save_all( array $a ): void { update_option( self::OPT, $a ); }

    private static function get_channel( string $cid ): ?array {
        $a = self::load_all();
        return isset( $a[$cid] ) && is_array( $a[$cid] ) ? $a[$cid] : null;
    }
    private static function put_channel( string $cid, array $row ): void {
        $a = self::load_all(); $a[$cid] = $row; self::save_all( $a );
    }
    private static function update_channel( string $cid, array $patch ): void {
        $a = self::load_all();
        if ( isset( $a[$cid] ) ) { $a[$cid] = array_merge( $a[$cid], $patch ); self::save_all( $a ); }
    }
    private static function remove_channel( string $cid ): void {
        $a = self::load_all(); unset( $a[$cid] ); self::save_all( $a );
    }

    private static function is_bot_admin( string $chat_id ): bool {
        return class_exists( 'GRB_Stats' ) && GRB_Stats::is_admin( $chat_id );
    }

    /** کانال‌هایی که این کاربر می‌تواند مدیریت کند */
    private static function channels_for( string $chat_id, string $guid ): array {
        $admin = self::is_bot_admin( $chat_id );
        $out = [];
        foreach ( self::load_all() as $cid => $row ) {
            if ( $admin || ( ( $row['owner_guid'] ?? '' ) === $guid && $guid !== '' ) ) {
                $out[] = $row;
            }
        }
        return $out;
    }

    private static function can_manage( string $chat_id, string $guid, string $cid ): bool {
        $row = self::get_channel( $cid );
        if ( ! $row ) return false;
        return self::is_bot_admin( $chat_id ) || ( ( $row['owner_guid'] ?? '' ) === $guid && $guid !== '' );
    }

    /* ───────────────────────── انتخابِ کانالِ جاری ───────────────────────── */

    private static function sel_key( string $chat_id ): string { return 'grb_chp_sel_' . md5( $chat_id ); }
    private static function set_selected( string $chat_id, string $cid ): void { set_transient( self::sel_key($chat_id), $cid, self::SEL_TTL ); }
    private static function get_selected( string $chat_id ): string { return (string) get_transient( self::sel_key($chat_id) ); }

    private static function require_selected( string $chat_id, string $guid ): ?array {
        $cid = self::get_selected( $chat_id );
        if ( $cid === '' || ! self::can_manage( $chat_id, $guid, $cid ) ) { self::show_list( $chat_id, $guid ); return null; }
        return self::get_channel( $cid );
    }

    /* ───────────────────────── کمک‌متدها ───────────────────────── */

    private static function btn( string $id, string $label ): array { return GRB_API::inline_button( $id, $label ); }
    private static function nav_row(): array { return [ self::btn('ch:home','⬅️ پنل کانال'), self::btn('ch:exit','↩️ منوی اصلی') ]; }
    private static function cancel_rows(): array { return [ [ self::btn('ch:cancel','❌ انصراف') ] ]; }
    private static function send( string $chat_id, string $text, array $rows ): void {
        GRB_API::send_message( $chat_id, $text, GRB_API::inline_keypad( $rows ), null );
    }
    private static function title_of( array $row ): string {
        $t = trim( (string) ( $row['title'] ?? '' ) );
        if ( $t !== '' ) return $t;
        $u = trim( (string) ( $row['username'] ?? '' ) );
        return $u !== '' ? '@'.$u : ( 'کانال ' . substr( (string)($row['chat_id'] ?? ''), 0, 8 ) );
    }

    /* ───────────────────────── روتر ───────────────────────── */

    public static function handle( string $chat_id, string $guid, string $button_id ): void {
        // هر ضربه روی دکمه، حالتِ ورودیِ معلق را پاک می‌کند
        $u = GRB_Database::get_user( $chat_id );
        if ( $u && strpos( (string)($u->state ?? ''), 'chin:' ) === 0 ) {
            GRB_Database::set_state( $chat_id, 'idle' );
        }

        if ( $button_id === 'm:chmgr' ) { self::show_list( $chat_id, $guid ); return; }
        if ( strpos( $button_id, 'ch:' ) !== 0 ) return;
        $r = substr( $button_id, 3 );

        if ( $r === 'back' ) { self::show_list( $chat_id, $guid ); return; }
        if ( $r === 'home' || $r === 'cancel' ) { self::show_panel( $chat_id, $guid ); return; }
        if ( $r === 'exit' ) {
            $kb = class_exists('GRB_Bot') ? GRB_Bot::main_reply_keyboard_public( $chat_id ) : null;
            GRB_API::send_message( $chat_id, "✅ از پنلِ مدیریت کانال خارج شدی.", null, $kb );
            return;
        }
        if ( $r === 'add' ) { self::prompt( $chat_id, $guid, 'register', '➕ افزودن کانال',
            "یکی از این دو راه:\n• یک پست از کانال رو برای من «فوروارد» کن، یا\n• @یوزرنیم یا شناسه‌ی c0... کانال رو بفرست.\n\n⚠️ ربات باید در کانال ادمین باشه.", false ); return; }
        if ( strpos( $r, 'o:' ) === 0 ) { self::open_channel( $chat_id, $guid, substr($r,2) ); return; }
        if ( strpos( $r, 'delc:' ) === 0 ) { self::do_unregister( $chat_id, $guid, substr($r,5) ); return; }
        if ( strpos( $r, 'del:' ) === 0 ) { self::confirm_unregister( $chat_id, $guid, substr($r,4) ); return; }

        if ( $r === 'send' )  { self::prompt($chat_id,$guid,'send_text','✏️ ارسال متن','متنِ پستِ کانال رو بفرست.\n(فرمت: «پررنگ» (نقل‌قول) [مونو] {متن|لینک})'); return; }
        if ( $r === 'media' ) { self::prompt($chat_id,$guid,'send_media','🖼 ارسال رسانه','عکس/ویدیو/فایل رو همینجا بفرست (با کپشن دلخواه).',false); return; }
        if ( $r === 'sched' ) { self::prompt($chat_id,$guid,'sched','⏰ زمان‌بندی پست','به شکلِ «دقیقه | متن» بفرست.\nمثال: 30 | سلام به همه'); return; }
        if ( $r === 'poll' )  { self::prompt($chat_id,$guid,'poll','📊 نظرسنجی','به شکلِ «سؤال | گزینه۱ | گزینه۲ | …» بفرست.'); return; }
        if ( $r === 'fwd' )   { self::prompt($chat_id,$guid,'forward','↪️ فوروارد به کانال','پیامی که می‌خوای به کانال فوروارد بشه رو همینجا بفرست.',false); return; }
        if ( $r === 'editlast' ) { self::edit_last( $chat_id, $guid ); return; }
        if ( $r === 'editid' )   { self::prompt($chat_id,$guid,'edit_id','✏️ ویرایش با شناسه','به شکلِ «شناسه‌پیام | متنِ جدید» بفرست.'); return; }
        if ( $r === 'dellast' )  { self::del_last( $chat_id, $guid ); return; }
        if ( $r === 'delid' )    { self::prompt($chat_id,$guid,'del_id','🗑 حذف با شناسه','شناسه‌ی پیامی که می‌خوای حذف بشه رو بفرست.'); return; }
        if ( $r === 'info' )     { self::show_info( $chat_id, $guid ); return; }
    }

    /* ───────────────────────── لیست/پنل ───────────────────────── */

    public static function show_list( string $chat_id, string $guid ): void {
        $chs = self::channels_for( $chat_id, $guid );
        if ( empty( $chs ) ) { self::show_onboarding( $chat_id ); return; }
        $rows = [];
        foreach ( $chs as $row ) $rows[] = [ self::btn( 'ch:o:'.$row['chat_id'], '📢 '.self::title_of($row) ) ];
        $rows[] = [ self::btn('ch:add','➕ افزودن کانال') ];
        $rows[] = [ self::btn('ch:exit','↩️ بازگشت به منوی اصلی') ];
        self::send( $chat_id, "📢 مدیریت کانال‌ها\n━━━━━━━━━━━━━━━\nکانالی که می‌خوای مدیریت کنی رو انتخاب کن:", $rows );
    }

    private static function show_onboarding( string $chat_id ): void {
        self::send( $chat_id,
            "📢 مدیریت کانال\n━━━━━━━━━━━━━━━\n"
          . "هنوز کانالی ثبت نکردی. برای شروع:\n\n"
          . "۱) ربات رو به کانالت اضافه و «ادمین» کن (با دسترسیِ ارسالِ پیام).\n"
          . "۲) دکمه‌ی «افزودن کانال» رو بزن و یک پست از کانال رو فوروارد کن، یا @یوزرنیم/شناسه رو بفرست.",
            [
                [ self::btn('ch:add','➕ افزودن کانال') ],
                [ self::btn('ch:exit','↩️ بازگشت به منوی اصلی') ],
            ] );
    }

    private static function open_channel( string $chat_id, string $guid, string $cid ): void {
        if ( ! self::can_manage( $chat_id, $guid, $cid ) ) {
            GRB_API::send_message( $chat_id, "⛔️ به این کانال دسترسی نداری." );
            self::show_list( $chat_id, $guid ); return;
        }
        self::set_selected( $chat_id, $cid );
        self::show_panel( $chat_id, $guid );
    }

    public static function show_panel( string $chat_id, string $guid ): void {
        $row = self::require_selected( $chat_id, $guid );
        if ( ! $row ) return;
        $last = (string) ( $row['last_post_id'] ?? '' );

        $rows = [
            [ self::btn('ch:send','✏️ ارسال متن'), self::btn('ch:media','🖼 ارسال رسانه') ],
            [ self::btn('ch:poll','📊 نظرسنجی'), self::btn('ch:fwd','↪️ فوروارد') ],
            [ self::btn('ch:sched','⏰ زمان‌بندی پست') ],
        ];
        if ( $last !== '' ) {
            $rows[] = [ self::btn('ch:editlast','✏️ ویرایش آخرین پست'), self::btn('ch:dellast','🗑 حذف آخرین پست') ];
        }
        $rows[] = [ self::btn('ch:editid','✏️ ویرایش با شناسه'), self::btn('ch:delid','🗑 حذف با شناسه') ];
        $rows[] = [ self::btn('ch:info','ℹ️ اطلاعات کانال'), self::btn('ch:del:'.$row['chat_id'],'❌ حذفِ ثبت') ];
        $rows[] = [ self::btn('ch:back','🔁 کانال دیگر'), self::btn('ch:exit','↩️ منوی اصلی') ];

        self::send( $chat_id,
            "📢 کانال: «".self::title_of($row)."»\n━━━━━━━━━━━━━━━\n"
          . "یک عملیات رو انتخاب کن.\n"
          . ( $last !== '' ? "🆔 آخرین پست: {$last}" : "هنوز پستی از طریق ربات ارسال نشده." ),
            $rows );
    }

    /* ───────────────────────── حذفِ ثبت ───────────────────────── */

    private static function confirm_unregister( string $chat_id, string $guid, string $cid ): void {
        if ( ! self::can_manage( $chat_id, $guid, $cid ) ) { self::show_list($chat_id,$guid); return; }
        $row = self::get_channel( $cid );
        self::send( $chat_id, "❓ ثبتِ کانال «".self::title_of($row)."» از ربات حذف بشه؟\n(فقط از لیستِ ربات حذف می‌شه؛ روی خودِ کانال اثری نداره.)", [
            [ self::btn('ch:delc:'.$cid,'✅ بله، حذف کن') ],
            [ self::btn('ch:home','↩️ انصراف') ],
        ] );
    }
    private static function do_unregister( string $chat_id, string $guid, string $cid ): void {
        if ( ! self::can_manage( $chat_id, $guid, $cid ) ) { self::show_list($chat_id,$guid); return; }
        self::remove_channel( $cid );
        delete_transient( self::sel_key($chat_id) );
        GRB_API::send_message( $chat_id, "✅ ثبتِ کانال حذف شد." );
        self::show_list( $chat_id, $guid );
    }

    /* ───────────────────────── ویرایش/حذفِ آخرین پست ───────────────────────── */

    private static function edit_last( string $chat_id, string $guid ): void {
        $row = self::require_selected( $chat_id, $guid );
        if ( ! $row ) return;
        if ( (string)($row['last_post_id'] ?? '') === '' ) { self::send($chat_id,"پستی برای ویرایش نیست.",[self::nav_row()]); return; }
        self::prompt( $chat_id, $guid, 'edit_last', '✏️ ویرایش آخرین پست', 'متنِ جدید رو بفرست.' );
    }
    private static function del_last( string $chat_id, string $guid ): void {
        $row = self::require_selected( $chat_id, $guid );
        if ( ! $row ) return;
        $mid = (string)($row['last_post_id'] ?? '');
        if ( $mid === '' ) { self::send($chat_id,"پستی برای حذف نیست.",[self::nav_row()]); return; }
        $res = GRB_API::delete_message( (string)$row['chat_id'], $mid );
        if ( ! empty($res['ok']) ) self::update_channel( (string)$row['chat_id'], [ 'last_post_id' => '' ] );
        self::send( $chat_id, ! empty($res['ok']) ? "🗑 آخرین پست حذف شد." : "❌ حذف نشد (شاید قبلاً حذف شده یا دسترسی حذف نیست).", [ self::nav_row() ] );
    }

    /* ───────────────────────── اطلاعات ───────────────────────── */

    private static function show_info( string $chat_id, string $guid ): void {
        $row = self::require_selected( $chat_id, $guid );
        if ( ! $row ) return;
        $cid = (string)$row['chat_id'];
        // تلاش برای به‌روزرسانی عنوان از getChat
        $live = self::fetch_title( $cid );
        if ( $live !== '' && $live !== ($row['title'] ?? '') ) { self::update_channel($cid,['title'=>$live]); $row['title']=$live; }
        $text = "ℹ️ اطلاعات کانال\n━━━━━━━━━━━━━━━\n"
              . "📛 عنوان: ".self::title_of($row)."\n"
              . ( ($row['username'] ?? '') !== '' ? "🔗 یوزرنیم: @".$row['username']."\n" : '' )
              . "🆔 شناسه: ".$cid."\n"
              . "🕒 ثبت: ".( ! empty($row['added_at']) ? date('Y-m-d', (int)$row['added_at']) : '—' )."\n"
              . ( (string)($row['last_post_id'] ?? '') !== '' ? "📝 آخرین پست: ".$row['last_post_id'] : '' )."\n\n"
              . "ℹ️ تعدادِ مشترکین از طریقِ Bot API در دسترس نیست.";
        self::send( $chat_id, $text, [ self::nav_row() ] );
    }

    private static function fetch_title( string $cid ): string {
        if ( ! class_exists('GRB_API') ) return '';
        $res = GRB_API::send_raw( 'getChat', [ 'chat_id' => $cid ] );
        if ( ! empty($res['ok']) && is_array($res['data']) ) {
            $chat = $res['data']['chat'] ?? $res['data'];
            $t = $chat['title'] ?? ( $chat['channel']['channel_title'] ?? ( $chat['group']['group_title'] ?? '' ) );
            if ( $t ) return mb_substr( (string)$t, 0, 255 );
        }
        return '';
    }

    /* ───────────────────────── جریانِ ورودی ───────────────────────── */

    private static function prompt( string $chat_id, string $guid, string $field, string $title, string $hint, bool $need_channel = true ): void {
        if ( $need_channel ) { $row = self::require_selected( $chat_id, $guid ); if ( ! $row ) return; $cid = (string)$row['chat_id']; }
        else $cid = self::get_selected( $chat_id );
        // برای register نیازی به کانالِ انتخاب‌شده نیست
        if ( $field === 'register' ) $cid = '';
        GRB_Database::set_state( $chat_id, 'chin:'.$field, [ 'c' => $cid ] );
        self::send( $chat_id, "{$title}\n━━━━━━━━━━━━━━━\n{$hint}", self::cancel_rows() );
    }

    public static function handle_input( string $chat_id, string $guid, string $text, $msg = null, $upd = null ): void {
        $user = GRB_Database::get_user( $chat_id );
        if ( ! $user ) return;
        $state = (string) ( $user->state ?? '' );
        if ( strpos( $state, 'chin:' ) !== 0 ) return;
        $field = substr( $state, 5 );
        $data  = GRB_Database::get_state_data( $user );
        $cid   = (string) ( $data['c'] ?? '' );
        $msg   = is_array( $msg ) ? $msg : [];
        $upd   = is_array( $upd ) ? $upd : [];
        $text  = trim( (string) $text );

        GRB_Database::set_state( $chat_id, 'idle' );

        /* ── ثبتِ کانال (کانالِ انتخاب‌شده لازم نیست) ── */
        if ( $field === 'register' ) {
            $rcid = self::extract_channel_id( $msg, $upd, $text );
            if ( $rcid === '' ) {
                self::send( $chat_id, "❌ شناسه‌ی کانال پیدا نشد. یک پست از کانال رو فوروارد کن یا @یوزرنیم/شناسه‌ی c0... رو دقیق بفرست.", [ [ self::btn('ch:add','🔁 تلاش دوباره') ], self::nav_row() ] );
                return;
            }
            $title = self::fetch_title( $rcid );
            $uname = ( strpos($text,'@') === 0 ) ? ltrim($text,'@') : '';
            self::put_channel( $rcid, [
                'chat_id'      => $rcid,
                'title'        => $title,
                'username'     => $uname,
                'owner_guid'   => $guid,
                'last_post_id' => '',
                'added_at'     => time(),
            ] );
            self::set_selected( $chat_id, $rcid );
            GRB_API::send_message( $chat_id, "✅ کانال ثبت شد".( $title!=='' ? "؛ «{$title}»" : '' )."." );
            self::show_panel( $chat_id, $guid );
            return;
        }

        // برای بقیه: کانال باید معتبر و قابلِ مدیریت باشد
        if ( $cid === '' || ! self::can_manage( $chat_id, $guid, $cid ) ) { self::show_list( $chat_id, $guid ); return; }
        self::set_selected( $chat_id, $cid );

        switch ( $field ) {

            case 'send_text':
                if ( $text === '' ) { self::send($chat_id,"متن خالی بود.",[self::nav_row()]); return; }
                $res = GRB_API::send_message_custom( $cid, $text );
                $mid = self::extract_sent_id( $res );
                if ( ! empty($res['ok']) ) {
                    if ( $mid !== '' ) self::update_channel( $cid, [ 'last_post_id' => $mid ] );
                    self::send( $chat_id, "✅ پست در کانال ارسال شد.".($mid!==''?"\n🆔 {$mid}":''), [ self::nav_row() ] );
                } else {
                    self::send( $chat_id, "❌ ارسال نشد: ".(string)($res['error'] ?? 'خطای نامشخص').".\nمطمئن شو ربات در کانال ادمین است.", [ self::nav_row() ] );
                }
                return;

            case 'send_media':
                self::relay_media( $chat_id, $cid, $msg, $upd, $text );
                return;

            case 'sched':
                $p = array_map( 'trim', explode( '|', $text, 2 ) );
                $min = isset($p[0]) ? (int) preg_replace('/\D+/','', self::fa2en($p[0])) : 0;
                $body = $p[1] ?? '';
                if ( $min <= 0 || $body === '' ) { self::send($chat_id,"⚠️ فرمت: «دقیقه | متن».",[self::nav_row()]); return; }
                if ( class_exists('GRB_GroupTools') ) {
                    GRB_GroupTools::schedule_message( $cid, $min, $body );
                    self::send( $chat_id, "⏰ پست برای {$min} دقیقه‌ی دیگر زمان‌بندی شد.", [ self::nav_row() ] );
                } else {
                    self::send( $chat_id, "❌ زمان‌بندی در دسترس نیست.", [ self::nav_row() ] );
                }
                return;

            case 'poll':
                $err = class_exists('GRB_GroupEngage') ? GRB_GroupEngage::create_poll( $cid, $text ) : '❌ نظرسنجی در دسترس نیست.';
                self::send( $chat_id, $err !== '' ? $err : "✅ نظرسنجی در کانال ساخته شد.", [ self::nav_row() ] );
                return;

            case 'forward':
                $mid = (string) ( $msg['message_id'] ?? $upd['message_id'] ?? '' );
                if ( $mid === '' ) { self::send($chat_id,"پیامی برای فوروارد پیدا نشد.",[self::nav_row()]); return; }
                $res = GRB_API::forward_message( $chat_id, $mid, $cid );
                self::send( $chat_id, ! empty($res['ok']) ? "↪️ به کانال فوروارد شد." : "❌ فوروارد نشد: ".(string)($res['error'] ?? '').".", [ self::nav_row() ] );
                return;

            case 'edit_last':
                $mid = (string) ( self::get_channel($cid)['last_post_id'] ?? '' );
                if ( $mid === '' || $text === '' ) { self::send($chat_id,"⚠️ پست یا متن معتبر نبود.",[self::nav_row()]); return; }
                $res = GRB_API::edit_message( $cid, $mid, $text );
                self::send( $chat_id, ! empty($res['ok']) ? "✏️ پست ویرایش شد." : "❌ ویرایش نشد: ".(string)($res['error'] ?? '').".", [ self::nav_row() ] );
                return;

            case 'edit_id':
                $p = array_map( 'trim', explode( '|', $text, 2 ) );
                $mid = isset($p[0]) ? trim( self::fa2en($p[0]) ) : '';
                $new = $p[1] ?? '';
                if ( $mid === '' || $new === '' ) { self::send($chat_id,"⚠️ فرمت: «شناسه | متن».",[self::nav_row()]); return; }
                $res = GRB_API::edit_message( $cid, $mid, $new );
                self::send( $chat_id, ! empty($res['ok']) ? "✏️ پست ویرایش شد." : "❌ ویرایش نشد: ".(string)($res['error'] ?? '').".", [ self::nav_row() ] );
                return;

            case 'del_id':
                $mid = trim( self::fa2en($text) );
                if ( $mid === '' ) { self::send($chat_id,"⚠️ شناسه‌ی معتبر بفرست.",[self::nav_row()]); return; }
                $res = GRB_API::delete_message( $cid, $mid );
                if ( ! empty($res['ok']) && (string)(self::get_channel($cid)['last_post_id'] ?? '') === $mid ) self::update_channel($cid,['last_post_id'=>'']);
                self::send( $chat_id, ! empty($res['ok']) ? "🗑 پست حذف شد." : "❌ حذف نشد: ".(string)($res['error'] ?? '').".", [ self::nav_row() ] );
                return;

            default:
                self::show_panel( $chat_id, $guid );
                return;
        }
    }

    /* ───────────────────────── استخراجِ شناسه‌ی کانال ───────────────────────── */

    private static function extract_channel_id( array $msg, array $upd, string $text ): string {
        // ۱) از پیامِ فورواردشده
        foreach ( [ $msg, $upd ] as $src ) {
            $ff = $src['forwarded_from'] ?? null;
            if ( is_array( $ff ) ) {
                foreach ( [ 'object_guid', 'from_object_guid', 'from_chat_id', 'chat_id', 'channel_guid' ] as $k ) {
                    $v = (string) ( $ff[$k] ?? '' );
                    if ( strpos( $v, 'c0' ) === 0 ) return $v;
                }
            }
        }
        // ۲) از متن: شناسه‌ی c0... مستقیم
        if ( preg_match( '/\b(c0[A-Za-z0-9]{10,})\b/', $text, $m ) ) return $m[1];
        // ۳) از @یوزرنیم → getChat
        if ( strpos( $text, '@' ) === 0 || preg_match('/^[A-Za-z0-9_]{3,}$/', $text) ) {
            $uname = ltrim( $text, '@' );
            $res = GRB_API::send_raw( 'getChat', [ 'username' => $uname ] );
            if ( ! empty($res['ok']) && is_array($res['data']) ) {
                $chat = $res['data']['chat'] ?? $res['data'];
                $cid  = (string) ( $chat['chat_id'] ?? $chat['object_guid'] ?? '' );
                if ( strpos( $cid, 'c0' ) === 0 ) return $cid;
            }
        }
        return '';
    }

    /* ───────────────────────── ارسالِ رسانه به کانال ───────────────────────── */

    private static function relay_media( string $chat_id, string $cid, array $msg, array $upd, string $caption ): void {
        $file_inline = $msg['file_inline'] ?? $upd['file_inline'] ?? $msg['file'] ?? $upd['file'] ?? null;
        $file_id = is_array($file_inline) ? (string)($file_inline['file_id'] ?? '') : '';
        if ( $file_id === '' ) { self::send($chat_id,"⚠️ رسانه‌ای پیدا نشد. یک عکس/ویدیو/فایل بفرست.",[self::nav_row()]); return; }

        $rk_type = is_array($file_inline) ? (string)($file_inline['type'] ?? 'File') : 'File';
        $fname   = is_array($file_inline) ? (string)($file_inline['file_name'] ?? 'file') : 'file';
        $tk      = strtolower( $rk_type );

        // ۱) تلاشِ مستقیم با همان file_id
        $r0 = GRB_API::send_file( $cid, $file_id, $caption, null, false );
        if ( ! empty($r0['ok']) ) { self::send($chat_id,"✅ رسانه در کانال ارسال شد.",[self::nav_row()]); return; }

        // ۲) دانلود و آپلودِ مجدد
        $finfo = GRB_API::get_file( $file_id );
        $url   = $finfo['data']['file_url'] ?? $finfo['data']['download_url'] ?? $finfo['data']['url'] ?? '';
        if ( ! empty($finfo['ok']) && $url ) {
            $dl = GRB_API::download_file( $url );
            if ( ! empty($dl['ok']) ) {
                $bytes = (string)$dl['bytes'];
                if ( $fname === 'file' && ! empty($dl['ext']) ) $fname = 'media.'.$dl['ext'];
                $types = ( $tk === 'video' ) ? ['Video','File']
                       : ( ( $tk === 'voice' ) ? ['Voice','Music','File']
                       : ( ( $tk === 'gif' ) ? ['Video','Gif','File']
                       : ( ( in_array($tk,['image','sticker','photo'],true) ) ? ['Image','File'] : ['File'] ) ) );
                foreach ( $types as $tt ) {
                    $r = GRB_API::send_media_from_bytes( $cid, $bytes, $fname, $tt, $caption, false );
                    if ( ! empty($r['ok']) ) { self::send($chat_id,"✅ رسانه در کانال ارسال شد.",[self::nav_row()]); return; }
                }
            }
        }
        self::send( $chat_id, "❌ ارسالِ رسانه ناموفق بود. مطمئن شو ربات در کانال ادمین است.", [ self::nav_row() ] );
    }

    /* ───────────────────────── ابزارهای کمکی ───────────────────────── */

    private static function extract_sent_id( $res ): string {
        if ( ! is_array($res) || empty($res['data']) || ! is_array($res['data']) ) return '';
        $d = $res['data'];
        foreach ( [ 'message_id', 'new_message_id' ] as $k ) {
            if ( ! empty($d[$k]) ) return (string)$d[$k];
        }
        if ( ! empty($d['message']['message_id']) ) return (string)$d['message']['message_id'];
        return '';
    }

    private static function fa2en( string $s ): string {
        $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $en = ['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9'];
        return str_replace( $fa, $en, $s );
    }
}
