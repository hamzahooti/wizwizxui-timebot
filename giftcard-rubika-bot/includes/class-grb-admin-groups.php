<?php
/**
 * GRB_AdminGroups — داشبورد مدیریت گروه‌ها در پیشخوان وردپرس
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_AdminGroups {

    public static function init(): void {
        add_action( 'admin_menu', [ __CLASS__, 'menu' ], 20 );
    }

    public static function menu(): void {
        add_submenu_page(
            'grb-settings',
            'مدیریت گروه‌ها',
            '👥 مدیریت گروه‌ها',
            'manage_options',
            'grb-groups',
            [ __CLASS__, 'render' ]
        );
    }

    /* ───────────────────────── رندر صفحه ───────────────────────── */

    public static function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $chat_id = isset( $_GET['group'] ) ? sanitize_text_field( wp_unslash( $_GET['group'] ) ) : '';

        echo '<div class="wrap" dir="rtl" style="font-family:Vazirmatn,Tahoma,sans-serif;max-width:1100px">';
        echo '<h1>👥 مدیریت حرفه‌ای گروه‌ها</h1>';

        if ( $chat_id !== '' && class_exists( 'GRB_GroupManage' ) && GRB_GroupManage::get_group( $chat_id ) ) {
            self::handle_post( $chat_id );
            self::render_group( $chat_id );
        } else {
            self::render_list();
        }

        echo '</div>';
    }

    /* ───────────────────────── فهرست گروه‌ها ───────────────────────── */

    private static function render_list(): void {
        $groups = class_exists( 'GRB_GroupManage' ) ? GRB_GroupManage::all_groups() : [];
        if ( empty( $groups ) ) {
            echo '<div class="notice notice-info"><p>هنوز هیچ گروهی نصب نشده است. در گروه روبیکا دستور «نصب» را بفرستید.</p></div>';
            return;
        }
        global $wpdb;
        echo '<table class="widefat striped" style="max-width:900px"><thead><tr>
                <th>گروه</th><th>شناسه</th><th>مالک اصلی</th><th>اعضای ثبت‌شده</th><th>نصب</th><th></th>
              </tr></thead><tbody>';
        foreach ( $groups as $g ) {
            $members = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}grb_group_members WHERE group_chat_id=%s", $g->chat_id
            ) );
            $url = esc_url( admin_url( 'admin.php?page=grb-groups&group=' . rawurlencode( $g->chat_id ) ) );
            echo '<tr>
                    <td><strong>' . esc_html( $g->title ?: '(بدون عنوان)' ) . '</strong></td>
                    <td><code>' . esc_html( $g->chat_id ) . '</code></td>
                    <td><code>' . esc_html( $g->owner_guid ) . '</code></td>
                    <td>' . $members . '</td>
                    <td>' . esc_html( $g->installed_at ?: '—' ) . '</td>
                    <td><a class="button button-primary" href="' . $url . '">مدیریت</a></td>
                  </tr>';
        }
        echo '</tbody></table>';
    }

    /* ───────────────────────── ذخیره‌ی فرم‌ها ───────────────────────── */

    private static function handle_post( string $chat_id ): void {
        if ( empty( $_POST['grb_groups_action'] ) ) return;
        check_admin_referer( 'grb_groups_save_' . $chat_id );

        $action = sanitize_text_field( wp_unslash( $_POST['grb_groups_action'] ) );

        if ( $action === 'features' ) {
            foreach ( array_keys( GRB_GroupSettings::feature_defaults() ) as $key ) {
                GRB_GroupSettings::toggle( $chat_id, $key, ! empty( $_POST['f'][ $key ] ) );
            }
            $nums = [ 'warn_limit', 'warn_mute_minutes', 'flood_count', 'flood_seconds', 'flood_mute_minutes', 'dup_window', 'quiet_from', 'quiet_to' ];
            foreach ( $nums as $k ) {
                if ( isset( $_POST['v'][ $k ] ) ) {
                    GRB_GroupSettings::set( $chat_id, $k, max( 0, (int) $_POST['v'][ $k ] ) );
                }
            }
            if ( isset( $_POST['v']['warn_action'] ) ) {
                $wa = sanitize_text_field( wp_unslash( $_POST['v']['warn_action'] ) );
                GRB_GroupSettings::set( $chat_id, 'warn_action', in_array( $wa, ['mute','ban'], true ) ? $wa : 'mute' );
            }
            echo '<div class="notice notice-success"><p>✅ تنظیمات قابلیت‌ها ذخیره شد.</p></div>';
        }

        if ( $action === 'texts' ) {
            foreach ( [ 'welcome_text', 'leave_text', 'rules_text', 'log_chat', 'welcome_file_id' ] as $k ) {
                if ( isset( $_POST['t'][ $k ] ) ) {
                    GRB_GroupSettings::set( $chat_id, $k, sanitize_textarea_field( wp_unslash( $_POST['t'][ $k ] ) ) );
                }
            }
            echo '<div class="notice notice-success"><p>✅ متن‌ها ذخیره شدند.</p></div>';
        }

        if ( $action === 'words' ) {
            $raw   = (string) ( $_POST['banned_words'] ?? '' );
            $words = array_values( array_filter( array_map( 'trim', explode( "\n", sanitize_textarea_field( wp_unslash( $raw ) ) ) ) ) );
            GRB_GroupSettings::set( $chat_id, 'banned_words', array_slice( $words, 0, 200 ) );
            echo '<div class="notice notice-success"><p>✅ فهرست کلمات ممنوعه ذخیره شد.</p></div>';
        }

        if ( $action === 'import' && ! empty( $_POST['backup_code'] ) ) {
            $ok = GRB_GroupSettings::import( $chat_id, trim( sanitize_textarea_field( wp_unslash( $_POST['backup_code'] ) ) ) );
            echo $ok
                ? '<div class="notice notice-success"><p>✅ تنظیمات بازیابی شد.</p></div>'
                : '<div class="notice notice-error"><p>❌ کد پشتیبان نامعتبر است.</p></div>';
        }

        if ( $action === 'unrestrict' && ! empty( $_POST['target'] ) && ! empty( $_POST['rtype'] ) ) {
            $t  = sanitize_text_field( wp_unslash( $_POST['target'] ) );
            $rt = sanitize_text_field( wp_unslash( $_POST['rtype'] ) ) === 'ban' ? 'ban' : 'mute';
            GRB_GroupModeration::lift( $chat_id, $t, $rt, 'panel' );
            echo '<div class="notice notice-success"><p>✅ محدودیت کاربر برداشته شد.</p></div>';
        }

        if ( $action === 'kb_add' && ! empty( $_POST['kb_q'] ) && ! empty( $_POST['kb_a'] ) ) {
            $id = GRB_GroupBrain::kb_add(
                sanitize_textarea_field( wp_unslash( $_POST['kb_q'] ) ),
                sanitize_textarea_field( wp_unslash( $_POST['kb_a'] ) ),
                'admin', $chat_id
            );
            echo $id
                ? '<div class="notice notice-success"><p>🧠 دانش #' . (int) $id . ' ثبت شد (سراسری).</p></div>'
                : '<div class="notice notice-error"><p>❌ سؤال یا پاسخ نامعتبر است.</p></div>';
        }

        if ( $action === 'kb_delete' && ! empty( $_POST['kb_id'] ) ) {
            $ok = GRB_GroupBrain::kb_delete( (int) $_POST['kb_id'] );
            echo $ok
                ? '<div class="notice notice-success"><p>✅ دانش حذف شد.</p></div>'
                : '<div class="notice notice-error"><p>❌ موردی با این شماره نبود.</p></div>';
        }

        if ( $action === 'kb_forget' ) {
            $n = GRB_GroupBrain::forget_group( $chat_id );
            echo '<div class="notice notice-success"><p>🧹 ' . (int) $n . ' مورد از داده‌های یادگرفته‌شده‌ی این گروه پاک شد.</p></div>';
        }

        if ( $action === 'cp_add' && ! empty( $_POST['cp_kw'] ) && ! empty( $_POST['cp_replies'] ) ) {
            $ok = GRB_GroupChat::add_custom( $chat_id,
                sanitize_text_field( wp_unslash( $_POST['cp_kw'] ) ),
                sanitize_textarea_field( wp_unslash( $_POST['cp_replies'] ) )
            );
            echo $ok
                ? '<div class="notice notice-success"><p>🤖 الگو ثبت شد.</p></div>'
                : '<div class="notice notice-error"><p>❌ کلیدواژه یا پاسخ نامعتبر است.</p></div>';
        }

        if ( $action === 'cp_delete' && isset( $_POST['cp_index'] ) ) {
            $ok = GRB_GroupChat::delete_custom( $chat_id, (int) $_POST['cp_index'] );
            echo $ok
                ? '<div class="notice notice-success"><p>✅ الگو حذف شد.</p></div>'
                : '<div class="notice notice-error"><p>❌ موردی یافت نشد.</p></div>';
        }

        if ( $action === 'cp_answer' && ! empty( $_POST['cp_kw'] ) && ! empty( $_POST['cp_replies'] ) ) {
            $kw = sanitize_text_field( wp_unslash( $_POST['cp_kw'] ) );
            $ok = GRB_GroupChat::add_custom( $chat_id, $kw,
                sanitize_textarea_field( wp_unslash( $_POST['cp_replies'] ) )
            );
            if ( $ok ) {
                GRB_GroupChat::resolve_unanswered( $chat_id, $kw );
                echo '<div class="notice notice-success"><p>🤖 پاسخ‌ها تعریف شد و از فهرستِ بی‌پاسخ‌ها حذف شد.</p></div>';
            } else {
                echo '<div class="notice notice-error"><p>❌ پاسخ نامعتبر است.</p></div>';
            }
        }

        if ( $action === 'unans_delete' && isset( $_POST['unans_index'] ) ) {
            GRB_GroupChat::delete_unanswered( $chat_id, (int) $_POST['unans_index'] );
            echo '<div class="notice notice-success"><p>✅ سؤال بی‌پاسخ حذف شد.</p></div>';
        }

        if ( $action === 'unans_clear' ) {
            GRB_GroupChat::clear_unanswered( $chat_id );
            echo '<div class="notice notice-success"><p>🧹 همه‌ی سؤالات بی‌پاسخ پاک شد.</p></div>';
        }
    }

    /* ───────────────────────── صفحه‌ی یک گروه ───────────────────────── */

    private static function render_group( string $chat_id ): void {
        $group = GRB_GroupManage::get_group( $chat_id );
        $back  = esc_url( admin_url( 'admin.php?page=grb-groups' ) );
        echo '<p><a href="' . $back . '">← بازگشت به فهرست گروه‌ها</a></p>';
        echo '<h2>' . esc_html( $group->title ?: $chat_id ) . ' <code style="font-size:13px">' . esc_html( $chat_id ) . '</code></h2>';

        $tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'features';
        $tabs = [
            'features' => '⚙️ قابلیت‌ها',
            'texts'    => '📝 متن‌ها',
            'words'    => '🚫 کلمات ممنوعه',
            'mods'     => '👮 محدودیت‌ها و تخلفات',
            'logs'     => '📑 گزارش‌ها',
            'stats'    => '📊 آمار و امتیازات',
            'brain'    => '🧠 پایگاه دانش',
            'chat'     => '🤖 پاسخ‌گوی هوشمند',
            'backup'   => '💾 پشتیبان',
        ];
        echo '<h2 class="nav-tab-wrapper">';
        foreach ( $tabs as $k => $label ) {
            $url = esc_url( admin_url( 'admin.php?page=grb-groups&group=' . rawurlencode( $chat_id ) . '&tab=' . $k ) );
            $cls = $tab === $k ? ' nav-tab-active' : '';
            echo '<a class="nav-tab' . $cls . '" href="' . $url . '">' . $label . '</a>';
        }
        echo '</h2><div style="background:#fff;border:1px solid #ccd0d4;border-top:none;padding:18px">';

        switch ( $tab ) {
            case 'texts':  self::tab_texts( $chat_id ); break;
            case 'words':  self::tab_words( $chat_id ); break;
            case 'mods':   self::tab_mods( $chat_id ); break;
            case 'logs':   self::tab_logs( $chat_id ); break;
            case 'stats':  self::tab_stats( $chat_id ); break;
            case 'brain':  self::tab_brain( $chat_id ); break;
            case 'chat':   self::tab_chat( $chat_id ); break;
            case 'backup': self::tab_backup( $chat_id ); break;
            default:       self::tab_features( $chat_id ); break;
        }

        echo '</div>';
    }

    private static function form_open( string $chat_id, string $action ): void {
        echo '<form method="post">';
        wp_nonce_field( 'grb_groups_save_' . $chat_id );
        echo '<input type="hidden" name="grb_groups_action" value="' . esc_attr( $action ) . '">';
    }

    private static function feature_labels(): array {
        return [
            'anti_link' => 'ضد لینک', 'anti_username' => 'ضد یوزرنیم', 'anti_forward' => 'ضد فروارد',
            'anti_flood' => 'ضد فلود (پیام پشت‌سرهم)', 'anti_duplicate' => 'ضد تکرار پیام', 'anti_words' => 'فیلتر کلمات ممنوعه',
            'anti_phone' => 'ضد شماره تلفن', 'anti_ad' => 'ضد تبلیغات',
            'lock_photo' => 'قفل عکس', 'lock_video' => 'قفل ویدیو', 'lock_file' => 'قفل فایل',
            'lock_sticker' => 'قفل استیکر', 'lock_gif' => 'قفل گیف', 'lock_voice' => 'قفل ویس',
            'suspicious_guard' => 'تشخیص حساب مشکوک',
            'welcome_enabled' => 'پیام خوشامد', 'leave_enabled' => 'پیام خروج',
            'rules_on_join' => 'ارسال قوانین به عضو جدید', 'captcha_enabled' => 'کپچای عضو جدید',
            'admins_only' => 'حالت فقط مدیران', 'quiet_enabled' => 'ساعت سکوت',
            'autoreply_enabled' => 'پاسخ‌های خودکار', 'xp_enabled' => 'سیستم امتیاز و سطح',
            'stats_enabled' => 'آمار گروه', 'ai_enabled' => 'پاسخ هوش مصنوعی (*)',
            'ai_moderator' => 'ناظر هوشمند (AI)', 'ai_faq' => 'پاسخ خودکار به سؤالات (FAQ)',
            'nl_settings' => 'تنظیمات با زبان طبیعی', 'rubino_dl' => 'دانلودر روبینو در گروه',
            'brain_enabled' => 'دستیار هوشمند (ریپلای/منشن)', 'brain_web' => 'جستجوی خودکار در وب',
            'brain_learn' => 'یادگیری از مکالمات گروه',
            'smartchat_enabled' => 'پاسخ‌گوی هوشمند الگویی (چت)', 'smartchat_sass' => 'لحن طنز در پاسخ‌ها',
            'log_enabled' => 'ثبت گزارش‌ها',
        ];
    }

    private static function tab_features( string $chat_id ): void {
        $all    = GRB_GroupSettings::all( $chat_id );
        $labels = self::feature_labels();
        self::form_open( $chat_id, 'features' );

        echo '<h3>قابلیت‌ها</h3><div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:6px 18px">';
        foreach ( array_keys( GRB_GroupSettings::feature_defaults() ) as $key ) {
            $label   = $labels[ $key ] ?? $key;
            $checked = ! empty( $all[ $key ] ) ? ' checked' : '';
            echo '<label><input type="checkbox" name="f[' . esc_attr( $key ) . ']" value="1"' . $checked . '> ' . esc_html( $label ) . '</label>';
        }
        echo '</div>';

        echo '<h3 style="margin-top:22px">مقادیر عددی</h3><table class="form-table" style="max-width:640px">';
        $nums = [
            'warn_limit'         => 'سقف اخطار (سپس مجازات خودکار)',
            'warn_mute_minutes'  => 'مدت سکوت خودکار (دقیقه)',
            'flood_count'        => 'فلود: حداکثر پیام',
            'flood_seconds'      => 'فلود: در چند ثانیه',
            'flood_mute_minutes' => 'فلود: مدت سکوت (دقیقه)',
            'dup_window'         => 'پنجره‌ی ضد تکرار (ثانیه)',
            'quiet_from'         => 'ساعت سکوت: از (0-23)',
            'quiet_to'           => 'ساعت سکوت: تا (0-23)',
        ];
        foreach ( $nums as $k => $label ) {
            $val = (int) ( $all[ $k ] ?? 0 );
            echo '<tr><th>' . esc_html( $label ) . '</th><td><input type="number" name="v[' . esc_attr( $k ) . ']" value="' . $val . '" min="0" style="width:110px"></td></tr>';
        }
        $wa = (string) ( $all['warn_action'] ?? 'mute' );
        echo '<tr><th>مجازات پس از سقف اخطار</th><td><select name="v[warn_action]">
                <option value="mute"' . selected( $wa, 'mute', false ) . '>سکوت</option>
                <option value="ban"'  . selected( $wa, 'ban',  false ) . '>بن</option>
              </select></td></tr>';
        echo '</table>';

        submit_button( 'ذخیره تنظیمات' );
        echo '</form>';
    }

    private static function tab_texts( string $chat_id ): void {
        $all = GRB_GroupSettings::all( $chat_id );
        self::form_open( $chat_id, 'texts' );
        $fields = [
            'welcome_text'    => [ 'پیام خوشامد', 'متغیرها: {name} {group} {count}', 4 ],
            'welcome_file_id' => [ 'شناسه فایل عکس خوشامد (اختیاری)', 'file_id تصویری که قبلاً به ربات ارسال شده', 1 ],
            'leave_text'      => [ 'پیام خروج', 'متغیر: {name}', 3 ],
            'rules_text'      => [ 'قوانین گروه', 'با دستور «قوانین» نمایش داده می‌شود', 6 ],
            'log_chat'        => [ 'چتِ گزارش زنده (اختیاری)', 'شناسه‌ی چتی که گزارش‌ها به آن فوروارد شوند', 1 ],
        ];
        echo '<table class="form-table">';
        foreach ( $fields as $k => $info ) {
            $val = (string) ( $all[ $k ] ?? '' );
            echo '<tr><th>' . esc_html( $info[0] ) . '<p class="description">' . esc_html( $info[1] ) . '</p></th><td>';
            if ( $info[2] > 1 ) {
                echo '<textarea name="t[' . esc_attr( $k ) . ']" rows="' . (int) $info[2] . '" class="large-text">' . esc_textarea( $val ) . '</textarea>';
            } else {
                echo '<input type="text" name="t[' . esc_attr( $k ) . ']" value="' . esc_attr( $val ) . '" class="regular-text">';
            }
            echo '</td></tr>';
        }
        echo '</table>';
        submit_button( 'ذخیره متن‌ها' );
        echo '</form>';
    }

    private static function tab_words( string $chat_id ): void {
        $words = (array) GRB_GroupSettings::get( $chat_id, 'banned_words', [] );
        self::form_open( $chat_id, 'words' );
        echo '<p>هر کلمه/عبارت ممنوعه را در یک خط بنویسید. پیام‌های حاوی این کلمات حذف می‌شوند (وقتی «فیلتر کلمات ممنوعه» فعال باشد).</p>';
        echo '<textarea name="banned_words" rows="12" class="large-text" style="max-width:480px;direction:rtl">' . esc_textarea( implode( "\n", $words ) ) . '</textarea>';
        submit_button( 'ذخیره فهرست' );
        echo '</form>';
    }

    private static function tab_mods( string $chat_id ): void {
        global $wpdb;

        echo '<h3>🚫 کاربران محدودشده (فعال)</h3>';
        $rows = GRB_GroupModeration::list_restricted( $chat_id );
        if ( empty( $rows ) ) {
            echo '<p>موردی نیست.</p>';
        } else {
            echo '<table class="widefat striped" style="max-width:850px"><thead><tr><th>کاربر</th><th>نوع</th><th>تا</th><th>دلیل</th><th>توسط</th><th></th></tr></thead><tbody>';
            foreach ( $rows as $r ) {
                echo '<tr><td><code>' . esc_html( $r->user_guid ) . '</code></td>'
                   . '<td>' . ( $r->rtype === 'ban' ? '🚫 بن' : '🤐 سکوت' ) . '</td>'
                   . '<td>' . esc_html( $r->expires_at ?: 'دائمی' ) . '</td>'
                   . '<td>' . esc_html( $r->reason ) . '</td>'
                   . '<td><code>' . esc_html( $r->admin_guid ) . '</code></td><td>';
                self::form_open( $chat_id, 'unrestrict' );
                echo '<input type="hidden" name="target" value="' . esc_attr( $r->user_guid ) . '">'
                   . '<input type="hidden" name="rtype" value="' . esc_attr( $r->rtype ) . '">'
                   . '<button class="button">رفع محدودیت</button></form>';
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }

        echo '<h3 style="margin-top:24px">📋 آخرین تخلفات</h3>';
        $v = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}grb_group_violations WHERE group_chat_id=%s ORDER BY id DESC LIMIT 30", $chat_id
        ) );
        if ( empty( $v ) ) {
            echo '<p>تخلفی ثبت نشده است.</p>';
        } else {
            $labels = [ 'warn' => '⚠️ اخطار', 'mute' => '🤐 سکوت', 'ban' => '🚫 بن', 'spam' => '🧹 اسپم' ];
            echo '<table class="widefat striped" style="max-width:850px"><thead><tr><th>زمان</th><th>کاربر</th><th>نوع</th><th>دلیل</th><th>توسط</th></tr></thead><tbody>';
            foreach ( $v as $row ) {
                echo '<tr><td>' . esc_html( $row->created_at ) . '</td>'
                   . '<td><code>' . esc_html( $row->user_guid ) . '</code></td>'
                   . '<td>' . ( $labels[ $row->vtype ] ?? esc_html( $row->vtype ) ) . '</td>'
                   . '<td>' . esc_html( $row->reason ) . '</td>'
                   . '<td><code>' . esc_html( $row->admin_guid ) . '</code></td></tr>';
            }
            echo '</tbody></table>';
        }
    }

    private static function tab_logs( string $chat_id ): void {
        $logs = GRB_GroupLogs::recent( $chat_id, 60 );
        if ( empty( $logs ) ) {
            echo '<p>گزارشی ثبت نشده است.</p>';
            return;
        }
        echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>زمان</th><th>رویداد</th><th>کاربر</th><th>جزئیات</th></tr></thead><tbody>';
        foreach ( $logs as $l ) {
            $payload = $l->payload ? wp_json_encode( json_decode( (string) $l->payload, true ), JSON_UNESCAPED_UNICODE ) : '';
            echo '<tr><td>' . esc_html( $l->created_at ) . '</td>'
               . '<td>' . esc_html( GRB_GroupLogs::event_label( (string) $l->event ) ) . '</td>'
               . '<td><code>' . esc_html( $l->user_guid ) . '</code></td>'
               . '<td style="font-size:12px;direction:ltr">' . esc_html( mb_substr( (string) $payload, 0, 160 ) ) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function tab_stats( string $chat_id ): void {
        echo '<h3>📊 آمار گروه</h3>';
        echo '<pre style="background:#f6f7f7;padding:14px;border-radius:6px;max-width:560px;white-space:pre-wrap;font-family:Vazirmatn,Tahoma">'
           . esc_html( GRB_GroupEngage::stats_text( $chat_id ) ) . '</pre>';

        echo '<h3 style="margin-top:20px">🏆 برترین‌های کل</h3>';
        echo '<pre style="background:#f6f7f7;padding:14px;border-radius:6px;max-width:560px;white-space:pre-wrap;font-family:Vazirmatn,Tahoma">'
           . esc_html( GRB_GroupEngage::leaderboard_text( $chat_id, 'all' ) ) . '</pre>';
    }

    private static function tab_brain( string $chat_id ): void {
        echo '<p class="description">پایگاه دانش <strong>سراسری</strong> است و در همه‌ی گروه‌هایی که ربات عضو آن‌هاست استفاده می‌شود. '
           . 'منابع: 👤 ثبت‌شده توسط مدیر | 📚 یادگرفته‌شده از مکالمات | 🤖 آموخته از پاسخ‌های هوش مصنوعی</p>';

        echo '<h3>➕ افزودن دانش جدید</h3>';
        self::form_open( $chat_id, 'kb_add' );
        echo '<table class="form-table" style="max-width:760px">
                <tr><th>سؤال</th><td><input type="text" name="kb_q" class="large-text" required></td></tr>
                <tr><th>پاسخ</th><td><textarea name="kb_a" rows="3" class="large-text" required></textarea></td></tr>
              </table>';
        submit_button( 'ثبت دانش' );
        echo '</form>';

        $search = isset( $_GET['kb_s'] ) ? sanitize_text_field( wp_unslash( $_GET['kb_s'] ) ) : '';
        echo '<h3 style="margin-top:24px">📋 دانش‌های ثبت‌شده</h3>';
        echo '<form method="get" style="margin-bottom:10px">
                <input type="hidden" name="page" value="grb-groups">
                <input type="hidden" name="group" value="' . esc_attr( $chat_id ) . '">
                <input type="hidden" name="tab" value="brain">
                <input type="search" name="kb_s" value="' . esc_attr( $search ) . '" placeholder="جستجو در دانش‌ها...">
                <button class="button">جستجو</button>
              </form>';

        $rows = GRB_GroupBrain::kb_recent( 50, $search );
        if ( empty( $rows ) ) {
            echo '<p>دانشی ثبت نشده است. ربات از مکالمات گروه‌ها و پاسخ‌های هوش مصنوعی به‌مرور یاد می‌گیرد.</p>';
        } else {
            $src = [ 'admin' => '👤 مدیر', 'learned' => '📚 مکالمات', 'ai' => '🤖 هوش مصنوعی' ];
            echo '<table class="widefat striped"><thead><tr><th style="width:55px">#</th><th>سؤال</th><th>پاسخ</th><th>منبع</th><th>استفاده</th><th>امتیاز</th><th></th></tr></thead><tbody>';
            foreach ( $rows as $r ) {
                echo '<tr><td>' . (int) $r->id . '</td>'
                   . '<td>' . esc_html( mb_substr( (string) $r->question, 0, 80 ) ) . '</td>'
                   . '<td>' . esc_html( mb_substr( (string) $r->answer, 0, 110 ) ) . '</td>'
                   . '<td>' . ( $src[ $r->source ] ?? esc_html( $r->source ) ) . '</td>'
                   . '<td>' . (int) $r->uses . '</td><td>' . (int) $r->score . '</td><td>';
                self::form_open( $chat_id, 'kb_delete' );
                echo '<input type="hidden" name="kb_id" value="' . (int) $r->id . '">'
                   . '<button class="button button-small" onclick="return confirm(\'حذف شود؟\')">حذف</button></form>';
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }

        echo '<h3 style="margin-top:26px">🧹 پاک‌کردن یادگیری این گروه</h3>';
        self::form_open( $chat_id, 'kb_forget' );
        echo '<p class="description">اصطلاحات رایج و دانش‌های خودکارِ یادگرفته‌شده از این گروه حذف می‌شوند؛ دانش‌های ثبت‌شده توسط مدیران باقی می‌مانند.</p>';
        echo '<button class="button button-secondary" onclick="return confirm(\'داده‌های یادگرفته‌شده‌ی این گروه پاک شود؟\')">پاک‌کردن یادگیری گروه</button></form>';
    }

    private static function tab_chat( string $chat_id ): void {
        $on = GRB_GroupSettings::is_on( $chat_id, 'smartchat_enabled' );
        echo '<p class="description">با این بخش می‌توانید الگوهای دلخواهِ خودتان را تعریف کنید: '
           . 'کادر اول «پیامِ کاربر (کلیدواژه)» و کادر دوم «پاسخ‌های ربات». '
           . 'اگر پیامِ کاربر شاملِ کلیدواژه باشد (حتی با متنِ اضافی قبل/بعدش)، ربات یکی از پاسخ‌ها را '
           . '<strong>به‌صورت تصادفی</strong> و در قالب ریپلای می‌فرستد.</p>';

        if ( ! $on ) {
            echo '<div class="notice notice-warning inline" style="margin:10px 0"><p>⚠️ پاسخ‌گوی هوشمند برای این گروه '
               . '<strong>خاموش</strong> است. برای فعال‌سازی، در گروه دستور <code>چت روشن</code> را بفرستید '
               . 'یا از تب «⚙️ قابلیت‌ها» گزینه‌ی «پاسخ‌گوی هوشمند الگویی (چت)» را تیک بزنید.</p></div>';
        }

        echo '<h3>➕ افزودن الگوی جدید</h3>';
        self::form_open( $chat_id, 'cp_add' );
        echo '<table class="form-table" style="max-width:820px">
                <tr><th style="width:200px">پیام کاربر (کلیدواژه)</th>
                    <td><input type="text" name="cp_kw" class="large-text" placeholder="مثال: جواب بده" required></td></tr>
                <tr><th>پاسخ‌های ربات</th>
                    <td><textarea name="cp_replies" rows="5" class="large-text" placeholder="هر پاسخ را در یک خط بنویسید (یا با «،» جدا کنید):&#10;هان میخوای چی بگم&#10;چی میخوای&#10;خسته شدم از بس جواب دادم&#10;ولکن حوصله جواب دادن ندارم" required></textarea>
                        <p class="description">هر بار یکی از این پاسخ‌ها به‌صورت تصادفی فرستاده می‌شود. اگر کلیدواژه‌ی تکراری ثبت کنید، پاسخ‌های قبلی‌اش جایگزین می‌شود.</p></td></tr>
              </table>';
        submit_button( 'ثبت الگو' );
        echo '</form>';

        $list = GRB_GroupChat::get_custom( $chat_id );
        echo '<h3 style="margin-top:24px">📋 الگوهای ثبت‌شده (' . count( $list ) . ')</h3>';
        if ( empty( $list ) ) {
            echo '<p>هنوز الگویی تعریف نشده است.</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th style="width:55px">#</th><th>کلیدواژه</th><th>پاسخ‌ها</th><th style="width:80px"></th></tr></thead><tbody>';
            foreach ( $list as $i => $row ) {
                $kw      = (string) ( $row['raw'] ?? ( $row['kw'] ?? '' ) );
                $replies = is_array( $row['replies'] ?? null ) ? $row['replies'] : [];
                $rtxt    = esc_html( implode( '  •  ', array_map( function( $r ) {
                    return mb_substr( (string) $r, 0, 60 );
                }, array_slice( $replies, 0, 8 ) ) ) );
                if ( count( $replies ) > 8 ) $rtxt .= ' …';
                echo '<tr><td>' . ( (int) $i + 1 ) . '</td>'
                   . '<td><strong>' . esc_html( $kw ) . '</strong></td>'
                   . '<td>' . $rtxt . ' <span style="color:#888">(' . count( $replies ) . ' پاسخ)</span></td><td>';
                self::form_open( $chat_id, 'cp_delete' );
                echo '<input type="hidden" name="cp_index" value="' . (int) $i . '">'
                   . '<button class="button button-small" onclick="return confirm(\'این الگو حذف شود؟\')">حذف</button></form>';
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }

        // ─── سؤالات بی‌پاسخ ───
        $unans = GRB_GroupChat::get_unanswered( $chat_id );
        echo '<h3 style="margin-top:28px">❓ سؤالات بی‌پاسخ (' . count( $unans ) . ')</h3>';
        echo '<p class="description">پیام‌هایی که کاربران با ریپلای روی ربات پرسیده‌اند و ربات جوابشان را نمی‌دانست. '
           . 'برای هرکدام می‌توانید پاسخ تعریف کنید تا از این به بعد ربات همان را بدهد.</p>';
        if ( empty( $unans ) ) {
            echo '<p>فعلاً سؤال بی‌پاسخی ثبت نشده است.</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th style="width:55px">دفعات</th><th>پیام کاربر</th><th>تعریف پاسخ‌ها</th><th style="width:70px"></th></tr></thead><tbody>';
            foreach ( $unans as $i => $row ) {
                $q = (string) ( $row['q'] ?? '' );
                $c = (int) ( $row['c'] ?? 1 );
                echo '<tr><td>' . $c . '×</td><td><strong>' . esc_html( $q ) . '</strong></td><td>';
                self::form_open( $chat_id, 'cp_answer' );
                echo '<input type="hidden" name="cp_kw" value="' . esc_attr( $q ) . '">'
                   . '<textarea name="cp_replies" rows="2" class="large-text" placeholder="هر پاسخ در یک خط (یا با «،»)..." required></textarea>'
                   . '<button class="button button-primary button-small" style="margin-top:5px">تعریف پاسخ</button></form>';
                echo '</td><td>';
                self::form_open( $chat_id, 'unans_delete' );
                echo '<input type="hidden" name="unans_index" value="' . (int) $i . '">'
                   . '<button class="button button-small" onclick="return confirm(\'حذف شود؟\')">حذف</button></form>';
                echo '</td></tr>';
            }
            echo '</tbody></table>';
            self::form_open( $chat_id, 'unans_clear' );
            echo '<p style="margin-top:8px"><button class="button button-secondary" onclick="return confirm(\'همه‌ی سؤالات بی‌پاسخ پاک شوند؟\')">پاک‌کردن همه</button></p></form>';
        }
    }

    private static function tab_backup( string $chat_id ): void {
        echo '<h3>💾 کد پشتیبان فعلی</h3>';
        echo '<textarea readonly rows="5" class="large-text" style="direction:ltr;font-family:monospace" onclick="this.select()">'
           . esc_textarea( GRB_GroupSettings::export( $chat_id ) ) . '</textarea>';
        echo '<p class="description">این کد را کپی کنید؛ برای بازیابی در همین گروه یا گروه دیگری قابل استفاده است.</p>';

        echo '<h3 style="margin-top:20px">♻️ بازیابی از کد</h3>';
        self::form_open( $chat_id, 'import' );
        echo '<textarea name="backup_code" rows="5" class="large-text" style="direction:ltr;font-family:monospace" placeholder="GRBGS:..."></textarea>';
        submit_button( 'بازیابی تنظیمات' );
        echo '</form>';
    }
}
