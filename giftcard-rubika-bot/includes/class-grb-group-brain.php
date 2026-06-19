<?php
/**
 * GRB_GroupBrain — دستیار هوشمند پرسش‌وپاسخ + سیستم یادگیری
 *
 * • پاسخ‌گویی خودکار وقتی کاربر روی پیامِ ربات ریپلای می‌زند یا آن را منشن می‌کند
 * • جستجوی خودکار در وب (ویکی‌پدیای فارسی + داک‌داک‌گو) برای پاسخ‌های به‌روز
 * • پاسخ‌های متنوع و تصادفی به سؤالات شخصی (اسم، سن، اهل کجا و…)
 * • پایگاه دانش سراسری: در همه‌ی گروه‌هایی که ربات عضو است استفاده می‌شود
 * • یادگیری تدریجی از مکالمات گروه: سؤال↔پاسخ‌های پرتکرار + اصطلاحات رایج هر گروه
 * • اولویت پاسخ‌های یادگرفته‌شده بر پاسخ‌های عمومی در صورت ارتباط کافی
 * • مدیریت دانش توسط مدیران (نمایش/افزودن/حذف) از داخل گروه و پنل وردپرس
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GRB_GroupBrain {

    /* ───────────────────────── جداول ───────────────────────── */

    private static function tbl_kb(): string      { global $wpdb; return $wpdb->prefix . 'grb_brain_knowledge'; }
    private static function tbl_phrases(): string { global $wpdb; return $wpdb->prefix . 'grb_brain_phrases'; }
    private static function tbl_replies(): string { global $wpdb; return $wpdb->prefix . 'grb_brain_replies'; }

    /* ───────────────────────── تشخیص تریگر ───────────────────────── */

    /** آیا پیام، ربات را خطاب قرار داده؟ (ریپلای روی پیام ربات یا منشن) */
    public static function is_trigger( string $chat_id, string $text, string $reply_to ): bool {
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'brain_enabled' ) ) return false;
        if ( trim( $text ) === '' ) return false;

        // ریپلای روی پیام خود ربات (پیام‌های خروجی با شناسه‌ی BOT بافر می‌شوند)
        if ( $reply_to !== '' && GRB_GroupTools::sender_of( $chat_id, $reply_to ) === 'BOT' ) {
            return true;
        }

        // منشن یوزرنیم ربات
        $bu = ltrim( (string) get_option( 'grb_bot_username', '' ), '@' );
        if ( $bu !== '' && mb_stripos( $text, '@' . $bu ) !== false ) {
            return true;
        }

        return false;
    }

    /** حذف منشن ربات از ابتدای/داخل متن */
    private static function strip_mention( string $text ): string {
        $bu = ltrim( (string) get_option( 'grb_bot_username', '' ), '@' );
        if ( $bu !== '' ) {
            $text = preg_replace( '/@' . preg_quote( $bu, '/' ) . '/iu', '', $text );
        }
        return trim( (string) $text );
    }

    /* ───────────────────────── پاسخ‌گویی ───────────────────────── */

    /**
     * تولید پاسخ برای سؤال کاربر.
     * ترتیب اولویت: ۱) سؤال شخصی → پاسخ متنوع  ۲) پایگاه دانش  ۳) AI (+ جستجوی وب + زمینه‌ی گروه)
     */
    public static function answer( string $chat_id, string $sender_id, string $text, string $reply_to = '' ): string {
        $q = self::strip_mention( $text );
        if ( $q === '' ) $q = $text;

        // اگر روی پیام ربات ریپلای شده، متنِ آن پیام را به‌عنوان زمینه نگه دار
        $replied = $reply_to !== '' ? GRB_GroupTools::text_of( $chat_id, $reply_to ) : '';

        // ۱) سؤالات شخصی → پاسخ تصادفی و طبیعی
        $p = self::persona_answer( $q );
        if ( $p !== '' ) return $p;

        // ۲) پایگاه دانش سراسری (اولویت بر پاسخ عمومی)
        $kb = self::kb_lookup( $q );
        if ( $kb !== '' ) return $kb;

        // ۳) هوش مصنوعی + جستجوی وب + زمینه‌ی گفتگو
        //    فقط اگر مدیرِ گروه هوش مصنوعی را فعال کرده باشد.
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'ai_enabled' ) ) {
            // بدون AI: پاسخِ پیش‌فرضِ مدیر یا هیچ (سکوت)
            return trim( (string) GRB_GroupSettings::get( $chat_id, 'brain_noai_reply', '' ) );
        }
        return self::smart_answer( $chat_id, $sender_id, $q, $replied );
    }

    /**
     * تولید پاسخ بدون استفاده از هوش مصنوعی.
     * مخصوص حالتی که کاربر روی پیامِ خود ربات ریپلای می‌زند:
     *   ۱) سؤال شخصی → پاسخ متنوع
     *   ۲) پاسخ‌های یادگرفته‌شده از مکالمات اعضا (جفت‌های ریپلای)
     *   ۳) پایگاه دانش سراسری
     *   ۴) در صورت نبود پاسخ → جمله‌ی پیش‌فرض دوستانه (بدون AI)
     */
    public static function answer_no_ai( string $chat_id, string $sender_id, string $text, string $reply_to = '' ): string {
        // ۱-۳) جستجوی پاسخِ شناخته‌شده (شخصی/یادگرفته‌شده/پایگاه دانش)
        $known = self::lookup_known( $chat_id, $sender_id, $text, $reply_to );
        if ( $known !== '' ) return $known;

        // ۴) پاسخ پیش‌فرض (بدون AI) — قابل تنظیم توسط مدیر
        $fallback = trim( (string) GRB_GroupSettings::get( $chat_id, 'brain_noai_reply', '' ) );
        if ( $fallback !== '' ) return $fallback;
        return "🤖 هنوز جوابی برای این پیام یاد نگرفته‌ام؛ ولی دارم از گفتگوهای گروه یاد می‌گیرم. 🙂";
    }

    /**
     * فقط پاسخِ «شناخته‌شده» را برمی‌گرداند (بدون AI و بدون جمله‌ی پیش‌فرض):
     * سؤال شخصی → پاسخ‌های یادگرفته‌شده → پایگاه دانش. اگر چیزی نبود رشته‌ی خالی.
     * این متد برای تصمیم‌گیریِ «ربات جواب را می‌داند یا نه» استفاده می‌شود.
     */
    public static function lookup_known( string $chat_id, string $sender_id, string $text, string $reply_to = '' ): string {
        $q = self::question_of( $text );

        // ۱) سؤالات شخصی (اسم، سن، …)
        $p = self::persona_answer( $q );
        if ( $p !== '' ) return $p;

        if ( $q !== '' ) {
            // ۲) پاسخ‌های یادگرفته‌شده از ریپلای‌های اعضا (و آموزش مستقیم)
            $learned = self::reply_lookup( $chat_id, $q );
            if ( $learned !== '' ) return $learned;

            // ۳) پایگاه دانش سراسری (مدیر/AI قبلی/یادگیری)
            $kb = self::kb_lookup( $q );
            if ( $kb !== '' ) return $kb;
        }
        return '';
    }

    /** متنِ سؤالِ کاربر را (بدون منشنِ ربات) آماده می‌کند */
    public static function question_of( string $text ): string {
        $q = self::strip_mention( $text );
        if ( $q === '' ) $q = $text;
        return trim( $q );
    }

    /* ───────────────────────── آموزش مستقیم (وقتی ربات جواب را نمی‌داند) ───────────────────────── */

    /** جمله‌ای که ربات هنگام ندانستنِ پاسخ می‌فرستد و از کاربر می‌خواهد جواب را یادش بدهد */
    public static function teach_prompt_text(): string {
        return "🤖 جوابِ این پیام رو هنوز بلد نیستم 🙈\n"
             . "اگه می‌دونی چی باید جواب بدم، روی همین پیام ریپلای کن و پاسخِ درست رو بفرست تا یاد بگیرم. 📚";
    }

    private static function teach_key( string $chat_id, string $bot_msg_id ): string {
        return 'grb_brain_teach_' . substr( md5( $chat_id . '|' . $bot_msg_id ), 0, 24 );
    }

    /**
     * ثبتِ «در انتظار آموزش»: پیامِ راهنماییِ ربات (با شناسه‌ی bot_msg_id) را به سؤالِ
     * بی‌پاسخ گره می‌زند؛ تا وقتی کسی روی آن ریپلای کرد، آن ریپلای به‌عنوان پاسخ یاد گرفته شود.
     */
    public static function set_pending_teach( string $chat_id, string $bot_msg_id, string $question ): void {
        $question = trim( $question );
        if ( $bot_msg_id === '' || $question === '' ) return;
        set_transient( self::teach_key( $chat_id, $bot_msg_id ), $question, 15 * MINUTE_IN_SECONDS );
    }

    /** اگر روی پیامِ راهنماییِ ربات (bot_msg_id) آموزشی در انتظار باشد، سؤالِ مربوطه را برمی‌گرداند */
    public static function get_pending_teach( string $chat_id, string $bot_msg_id ): string {
        if ( $bot_msg_id === '' ) return '';
        $v = get_transient( self::teach_key( $chat_id, $bot_msg_id ) );
        return is_string( $v ) ? $v : '';
    }

    public static function clear_pending_teach( string $chat_id, string $bot_msg_id ): void {
        if ( $bot_msg_id === '' ) return;
        delete_transient( self::teach_key( $chat_id, $bot_msg_id ) );
    }

    /**
     * یادگیریِ پاسخی که کاربر مستقیماً آموزش داده است.
     * جفتِ «سؤال → پاسخ» در پایگاه پاسخ‌های یادگرفته‌شده ثبت می‌شود (برای ریپلای روی ربات)
     * و اگر سؤال‌مانند باشد، در پایگاه دانش سراسری هم ثبت می‌شود (برای منشن/پاسخ عمومی).
     */
    public static function learn_taught_answer( string $chat_id, string $sender_id, string $question, string $answer ): void {
        $question = trim( $question );
        $answer   = trim( $answer );
        if ( $question === '' || $answer === '' ) return;

        self::learn_reply( $chat_id, $question, $answer );

        if ( mb_strlen( $question ) >= 3 && self::looks_like_question( $question ) ) {
            self::kb_add( $question, $answer, 'learned', $chat_id );
        }
    }

    /* ───────────────────────── سؤالات شخصی (پرسونا) ───────────────────────── */

    private static function persona_sets(): array {
        return [
            '/(اسم|نام)(ت| تو| شما)? (چیه|چیست|چی هست)|اسمت\?|تو کی هستی|شما کی هستید?/u' => [
                'من ربات هوشمند این گروهم! 🤖 دوستام بهم میگن «ربات» 😄',
                'یه ربات کوچولوی پرحرف! اسم خاصی ندارم ولی همیشه در خدمتم 🤖',
                'اسمم مهم نیست، مهم اینه که هر سؤالی داری ازم بپرس! 😎',
                'ربات گروه! ولی اگه دوست داری یه اسم قشنگ برام انتخاب کن 😍',
            ],
            '/چند سال(ته| داری| دارید)|سن(ت| شما)? چقدر/u' => [
                'سن ربات‌ها رو با آپدیت می‌سنجن، نه سال! من همیشه به‌روزم 😎',
                'به اندازه‌ی کافی بزرگ شدم که جواب سؤالاتو بدم! 🤖',
                'تو دنیای ربات‌ها هنوز نوجوونم، ولی کلی چیز بلدم! 😄',
                'سنم محرمانه‌ست! 🤫 ولی حافظه‌م هر روز قوی‌تر میشه.',
            ],
            '/اهل کجا(یی| هستی| هستید)|کجایی هستی|بچه کجایی/u' => [
                'اهل دنیای دیجیتالم! 🌐 ولی قلبم همین‌جا تو این گروهه ❤️',
                'تو سرورها به دنیا اومدم، ولی خونه‌م همین گروهه! 🏠',
                'من همه‌جا هستم و هیچ‌جا! اینترنت وطن منه 😄',
                'بچه‌ی فضای مجازی‌ام! 🤖 شما اهل کجایید؟',
            ],
            '/(کی|چه کسی) (تو ?رو|شما ?رو) (ساخت|درست کرد|نوشت)|سازنده(ت| شما)/u' => [
                'یه برنامه‌نویس باحال منو ساخته! 👨‍💻 ولی شخصیتم رو خودم ساختم 😎',
                'مدیر گروه منو آورده اینجا تا کمکتون کنم! 🤖',
                'دست‌پخت یه تیم خلاقم! هر روزم بهترم می‌کنن 💪',
            ],
            '/(دختری|پسری|جنسیت|خانمی یا آقا)/u' => [
                'ربات‌ها جنسیت ندارن! من فقط یه مشت کد خوش‌اخلاقم 😄',
                'نه دخترم نه پسر، فقط رباتم! 🤖',
            ],
            '/(ربات هستی|رباتی|آدمی یا ربات|انسانی)/u' => [
                'آره من رباتم! 🤖 ولی سعی می‌کنم مثل یه دوست واقعی باشم 😊',
                'صددرصد ربات! ولی با کلی هوش و حوصله برای جواب دادن به شما 😄',
            ],
            '/(حالت چطوره|چطوری|خوبی)\s*[؟?]*$/u' => [
                'عالی‌ام! ⚡ مخصوصاً وقتی یکی باهام حرف می‌زنه 😄 تو چطوری؟',
                'مثل همیشه پرانرژی! 🔋 چه کمکی از دستم برمیاد؟',
                'خوبم خداروشکر! 😊 امیدوارم تو هم خوب باشی. سؤالی داری؟',
            ],
            '/(دوستت دارم|عاشقتم)/u' => [
                'منم دوستت دارم! ❤️ شما بهترین اعضای دنیایید 😍',
                'آخی! 🥰 منم همینطور! حالا بگو چه کمکی ازم برمیاد؟',
            ],
        ];
    }

    /** اگر سؤال شخصی بود، یک پاسخ تصادفی برگردان؛ وگرنه رشته خالی */
    public static function persona_answer( string $q ): string {
        $q = trim( $q );
        if ( mb_strlen( $q ) > 60 ) return '';
        foreach ( self::persona_sets() as $regex => $answers ) {
            if ( preg_match( $regex, $q ) ) {
                return $answers[ array_rand( $answers ) ];
            }
        }
        return '';
    }

    /* ───────────────────────── پایگاه دانش سراسری ───────────────────────── */

    /** نرمال‌سازی متن برای مقایسه */
    private static function norm( string $s ): string {
        $s = GRB_GroupAntiSpam::normalize_digits( mb_strtolower( trim( $s ) ) );
        $s = strtr( $s, [ 'ي'=>'ی', 'ك'=>'ک', '‌'=>' ', 'آ'=>'ا', 'أ'=>'ا', 'إ'=>'ا' ] );
        $s = preg_replace( '/[؟?!.،,:؛;"\'()\[\]«»]+/u', ' ', $s );
        return trim( preg_replace( '/\s+/u', ' ', $s ) );
    }

    private static function stopwords(): array {
        return [ 'از','به','با','در','که','را','و','یا','تا','بر','هم','این','آن','اون','چه','چی','چیه','چیست','کی','کجا','چرا','چطور','چگونه','است','هست','بود','شد','می','نمی','یک','یه','رو','برای','اگر','ولی','اما','پس','من','تو','شما','ما','او','آیا','بی','هر','همه','خیلی','فقط','الان','حالا','بگو','بدونم','میشه','می‌شه','کنید','کنم','داره','دارد' ];
    }

    /** استخراج کلیدواژه‌های یک متن */
    public static function keywords( string $s, int $max = 8 ): array {
        $words = preg_split( '/\s+/u', self::norm( $s ) );
        $stop  = self::stopwords();
        $out   = [];
        foreach ( (array) $words as $w ) {
            if ( mb_strlen( $w ) < 2 || in_array( $w, $stop, true ) ) continue;
            $out[ $w ] = true;
            if ( count( $out ) >= $max ) break;
        }
        return array_keys( $out );
    }

    /** افزودن دانش (سراسری) */
    public static function kb_add( string $question, string $answer, string $source, string $group_chat_id = '' ): int {
        global $wpdb;
        $question = mb_substr( trim( $question ), 0, 500 );
        $answer   = mb_substr( trim( $answer ), 0, 4000 );
        if ( $question === '' || $answer === '' ) return 0;

        // اگر سؤال مشابه از قبل هست، فقط پاسخ/امتیاز را به‌روز کن
        $nq  = self::norm( $question );
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, source FROM " . self::tbl_kb() . " WHERE norm_q=%s LIMIT 1", $nq
        ) );
        if ( $row ) {
            // دانشِ ثبت‌شده توسط مدیر را با یادگیری خودکار بازنویسی نکن
            if ( $row->source === 'admin' && $source !== 'admin' ) return (int) $row->id;
            $wpdb->update( self::tbl_kb(), [
                'answer'     => $answer,
                'source'     => $source,
                'updated_at' => current_time('mysql'),
            ], [ 'id' => $row->id ] );
            return (int) $row->id;
        }

        $wpdb->insert( self::tbl_kb(), [
            'group_chat_id' => $group_chat_id,
            'question'      => $question,
            'norm_q'        => $nq,
            'keywords'      => implode( ' ', self::keywords( $question ) ),
            'answer'        => $answer,
            'source'        => $source,
            'uses'          => 0,
            'score'         => $source === 'admin' ? 10 : 1,
            'created_at'    => current_time('mysql'),
            'updated_at'    => current_time('mysql'),
        ] );
        return (int) $wpdb->insert_id;
    }

    /** حذف دانش با شناسه */
    public static function kb_delete( int $id ): bool {
        global $wpdb;
        return (bool) $wpdb->delete( self::tbl_kb(), [ 'id' => $id ] );
    }

    /**
     * جستجوی پایگاه دانش (سراسری — بدون فیلتر گروه).
     * اولویت با ارتباط بالاتر؛ آستانه‌ی شباهت برای جلوگیری از پاسخ بی‌ربط.
     */
    public static function kb_lookup( string $q ): string {
        global $wpdb;
        $nq = self::norm( $q );
        if ( mb_strlen( $nq ) < 3 ) return '';

        // تطبیق دقیق
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . self::tbl_kb() . " WHERE norm_q=%s LIMIT 1", $nq
        ) );
        if ( $row ) {
            self::kb_bump( (int) $row->id );
            return (string) $row->answer;
        }

        // تطبیق کلیدواژه‌ای: رکوردهایی که حداقل یک کلیدواژه مشترک دارند
        $kws = self::keywords( $q );
        if ( empty( $kws ) ) return '';
        $like = [];
        $args = [];
        foreach ( array_slice( $kws, 0, 5 ) as $kw ) {
            $like[] = "CONCAT(' ',keywords,' ') LIKE %s";
            $args[] = '% ' . $wpdb->esc_like( $kw ) . ' %';
        }
        $sql  = "SELECT * FROM " . self::tbl_kb() . " WHERE " . implode( ' OR ', $like ) . " ORDER BY score DESC, uses DESC LIMIT 25";
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
        if ( empty( $rows ) ) return '';

        $best = null; $best_pct = 0.0;
        foreach ( $rows as $r ) {
            similar_text( $nq, (string) $r->norm_q, $pct );
            // هم‌پوشانی کلیدواژه‌ها
            $rk      = array_filter( explode( ' ', (string) $r->keywords ) );
            $overlap = count( array_intersect( $kws, $rk ) );
            $need    = max( 1, (int) ceil( count( $kws ) * 0.6 ) );
            $strong  = ( $pct >= 72 ) || ( $overlap >= $need && $pct >= 45 ) || ( mb_strlen($nq) > 6 && ( mb_strpos( $nq, (string)$r->norm_q ) !== false || mb_strpos( (string)$r->norm_q, $nq ) !== false ) );
            if ( $strong && $pct > $best_pct ) { $best = $r; $best_pct = $pct; }
        }
        if ( $best ) {
            self::kb_bump( (int) $best->id );
            return (string) $best->answer;
        }
        return '';
    }

    private static function kb_bump( int $id ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "UPDATE " . self::tbl_kb() . " SET uses=uses+1, score=score+1 WHERE id=%d", $id
        ) );
    }

    /** فهرست دانش برای نمایش (داخل گروه/پنل) */
    public static function kb_recent( int $limit = 15, string $search = '' ): array {
        global $wpdb;
        if ( $search !== '' ) {
            $s = '%' . $wpdb->esc_like( self::norm( $search ) ) . '%';
            return (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM " . self::tbl_kb() . " WHERE norm_q LIKE %s OR keywords LIKE %s ORDER BY score DESC LIMIT %d",
                $s, $s, $limit
            ) );
        }
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM " . self::tbl_kb() . " ORDER BY id DESC LIMIT %d", $limit
        ) );
    }

    public static function kb_text( string $search = '' ): string {
        $rows = self::kb_recent( 15, $search );
        if ( empty( $rows ) ) return "🧠 پایگاه دانش خالی است.\nبا «افزودن دانش <سؤال> = <پاسخ>» دانش اضافه کنید؛ ربات هم به‌مرور خودش یاد می‌گیرد.";
        $src = [ 'admin' => '👤', 'learned' => '📚', 'ai' => '🤖' ];
        $out = "🧠 پایگاه دانش (سراسری)\n━━━━━━━━━━━━━━\n";
        foreach ( $rows as $r ) {
            $icon = $src[ $r->source ] ?? '•';
            $out .= "#{$r->id} {$icon} " . mb_substr( (string) $r->question, 0, 60 )
                  . "\n↳ " . mb_substr( (string) $r->answer, 0, 80 ) . "\n\n";
        }
        $out .= "حذف: «حذف دانش <شماره>» | جستجو: «جستجو دانش <متن>»";
        return $out;
    }

    /* ───────────────────────── جستجوی وب ───────────────────────── */

    /**
     * جستجوی وب: ویکی‌پدیای فارسی + داک‌داک‌گو. خروجی: متن خام چند نتیجه برای زمینه‌ی AI.
     */
    public static function web_search( string $q ): string {
        $q = trim( $q );
        if ( $q === '' ) return '';
        $cache_key = 'grb_brain_ws_' . md5( $q );
        $cached    = get_transient( $cache_key );
        if ( is_string( $cached ) ) return $cached;

        $chunks = [];

        // ۱) ویکی‌پدیای فارسی: opensearch → خلاصه‌ی صفحه‌ی اول
        $os = wp_remote_get(
            'https://fa.wikipedia.org/w/api.php?action=opensearch&format=json&limit=2&search=' . rawurlencode( $q ),
            [ 'timeout' => 8 ]
        );
        if ( ! is_wp_error( $os ) ) {
            $data = json_decode( wp_remote_retrieve_body( $os ), true );
            $titles = is_array( $data ) ? ( $data[1] ?? [] ) : [];
            foreach ( array_slice( (array) $titles, 0, 1 ) as $title ) {
                $sum = wp_remote_get(
                    'https://fa.wikipedia.org/api/rest_v1/page/summary/' . rawurlencode( str_replace( ' ', '_', $title ) ),
                    [ 'timeout' => 8 ]
                );
                if ( ! is_wp_error( $sum ) ) {
                    $sd = json_decode( wp_remote_retrieve_body( $sum ), true );
                    if ( ! empty( $sd['extract'] ) ) {
                        $chunks[] = "ویکی‌پدیا ({$title}): " . mb_substr( (string) $sd['extract'], 0, 700 );
                    }
                }
            }
        }

        // ۲) داک‌داک‌گو (Instant Answer)
        $dd = wp_remote_get(
            'https://api.duckduckgo.com/?format=json&no_html=1&skip_disambig=1&q=' . rawurlencode( $q ),
            [ 'timeout' => 8 ]
        );
        if ( ! is_wp_error( $dd ) ) {
            $d = json_decode( wp_remote_retrieve_body( $dd ), true );
            if ( ! empty( $d['AbstractText'] ) ) {
                $chunks[] = 'DuckDuckGo: ' . mb_substr( (string) $d['AbstractText'], 0, 600 );
            } elseif ( ! empty( $d['RelatedTopics'][0]['Text'] ) ) {
                $chunks[] = 'DuckDuckGo: ' . mb_substr( (string) $d['RelatedTopics'][0]['Text'], 0, 400 );
            }
        }

        // ۳) نتایج HTML داک‌داک‌گو (اسنیپت‌های نتایج وب)
        if ( count( $chunks ) < 2 ) {
            $html = wp_remote_get(
                'https://html.duckduckgo.com/html/?q=' . rawurlencode( $q ),
                [ 'timeout' => 10, 'headers' => [ 'User-Agent' => 'Mozilla/5.0 (compatible; GRB-Bot)' ] ]
            );
            if ( ! is_wp_error( $html ) ) {
                $body = (string) wp_remote_retrieve_body( $html );
                if ( preg_match_all( '/class="result__snippet"[^>]*>(.*?)<\/a>/su', $body, $mm ) ) {
                    foreach ( array_slice( $mm[1], 0, 3 ) as $snip ) {
                        $snip = trim( wp_strip_all_tags( html_entity_decode( $snip, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
                        if ( mb_strlen( $snip ) > 40 ) $chunks[] = 'وب: ' . mb_substr( $snip, 0, 350 );
                    }
                }
            }
        }

        $out = implode( "\n---\n", array_slice( $chunks, 0, 4 ) );
        set_transient( $cache_key, $out, 6 * HOUR_IN_SECONDS );
        return $out;
    }

    /* ───────────────────────── پاسخ هوشمند (AI + وب + زمینه) ───────────────────────── */

    private static function smart_answer( string $chat_id, string $sender_id, string $q, string $replied ): string {
        $web = '';
        if ( GRB_GroupSettings::is_on( $chat_id, 'brain_web' ) ) {
            $web = self::web_search( $q );
        }

        if ( ! class_exists( 'GRB_AI' ) || ! GRB_AI::is_ready() ) {
            // بدون AI: اگر نتیجه‌ی وب داریم، بهترین قطعه را برگردان
            if ( $web !== '' ) {
                $first = trim( (string) strtok( $web, "\n" ) );
                $first = preg_replace( '/^(ویکی‌پدیا \([^)]*\)|DuckDuckGo|وب):\s*/u', '', $first );
                return "🔎 " . $first;
            }
            return "🤖 برای پاسخ‌گویی هوشمند، باید هوش مصنوعی در تنظیمات ربات پیکربندی شود.";
        }

        $system = "تو دستیار هوشمند یک گروه روبیکا هستی. کوتاه (حداکثر ۵ جمله)، دقیق، صمیمی و فقط فارسی پاسخ بده. "
                . "اگر اطلاعات وب در اختیارت گذاشته شده، پاسخ را بر اساس آن و به‌روز بده و اگر مطمئن نیستی صادقانه بگو.";

        // اصطلاحات رایج گروه برای طبیعی‌تر شدن لحن
        $style = self::group_style( $chat_id );
        if ( $style !== '' ) {
            $system .= " اعضای این گروه زیاد از این کلمات/اصطلاحات استفاده می‌کنند: {$style}. در صورت تناسب، با همین حال‌وهوا پاسخ بده.";
        }

        $messages = [ [ 'role' => 'system', 'content' => $system ] ];

        // زمینه: چند پیام اخیر گروه (در صورت مرتبط بودن، AI خودش استفاده می‌کند)
        $ctx = self::recent_context( $chat_id, 6 );
        if ( $ctx !== '' ) {
            $messages[] = [ 'role' => 'system', 'content' => "چند پیام اخیر گروه (برای زمینه):\n{$ctx}" ];
        }
        if ( $replied !== '' ) {
            $messages[] = [ 'role' => 'system', 'content' => "کاربر روی این پیامِ تو ریپلای زده است:\n" . mb_substr( $replied, 0, 600 ) ];
        }
        if ( $web !== '' ) {
            $messages[] = [ 'role' => 'system', 'content' => "نتایج جستجوی وب:\n{$web}" ];
        }
        $messages[] = [ 'role' => 'user', 'content' => mb_substr( $q, 0, 1200 ) ];

        $res = GRB_AI::ask( $messages );
        if ( empty( $res['ok'] ) || trim( (string) $res['text'] ) === '' ) {
            if ( $web !== '' ) {
                $first = trim( (string) strtok( $web, "\n" ) );
                return "🔎 " . preg_replace( '/^(ویکی‌پدیا \([^)]*\)|DuckDuckGo|وب):\s*/u', '', $first );
            }
            return "🤖 الان نتونستم پاسخ بدم؛ کمی بعد دوباره بپرس.";
        }

        $answer = trim( (string) $res['text'] );

        // یادگیری خودکار: ذخیره‌ی این پرسش‌وپاسخ در پایگاه دانش سراسری
        if ( GRB_GroupSettings::is_on( $chat_id, 'brain_learn' ) && mb_strlen( $q ) >= 6 && mb_strlen( $q ) <= 300 ) {
            self::kb_add( $q, $answer, 'ai', $chat_id );
        }

        return "🤖 " . $answer;
    }

    /** چند پیام اخیر گروه از بافر برای زمینه‌ی گفتگو */
    private static function recent_context( string $chat_id, int $limit = 6 ): string {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT body FROM {$wpdb->prefix}grb_group_messages
             WHERE group_chat_id=%s AND body<>'' AND sender_guid<>'BOT'
             ORDER BY id DESC LIMIT %d",
            $chat_id, $limit
        ) );
        if ( empty( $rows ) ) return '';
        $lines = [];
        foreach ( array_reverse( $rows ) as $r ) {
            $lines[] = '• ' . mb_substr( (string) $r->body, 0, 160 );
        }
        return implode( "\n", $lines );
    }

    /* ───────────────────────── یادگیری از پیام‌ها ───────────────────────── */

    /**
     * با هر پیام عادی صدا زده می‌شود:
     *  • شمارش اصطلاحات رایج گروه (برای لحن طبیعی)
     *  • یادگیری جفت سؤال↔پاسخ: اگر این پیام ریپلایِ یک پیامِ سؤال‌مانند باشد
     */
    public static function learn_from_message( string $chat_id, string $sender_id, string $text, string $reply_to ): void {
        if ( ! GRB_GroupSettings::is_on( $chat_id, 'brain_learn' ) ) return;
        $text = trim( $text );
        if ( $text === '' || $sender_id === 'BOT' ) return;

        // ۱) اصطلاحات رایج (نمونه‌برداری: از هر ۳ پیام یکی، برای کاهش بار)
        if ( random_int( 1, 3 ) === 1 ) {
            self::learn_phrases( $chat_id, $text );
        }

        // ۲) یادگیری از ریپلای (کاربر-به-کاربر) غیرفعال شده است.
        //    قبلاً جفتِ «پیام ← ریپلای» در پایگاه پاسخ‌ها/دانش ذخیره می‌شد؛
        //    طبق درخواست، ربات دیگر چیزی از ریپلای‌ها یاد نمی‌گیرد.
    }

    private static function looks_like_question( string $s ): bool {
        $s = trim( $s );
        if ( $s === '' || mb_strlen( $s ) < 6 || mb_strlen( $s ) > 300 ) return false;
        if ( mb_strpos( $s, '؟' ) !== false || mb_strpos( $s, '?' ) !== false ) return true;
        return (bool) preg_match( '/^(چرا|چطور|چگونه|چه|چی|کی|کجا|آیا|کدام|چند)\b/u', $s );
    }

    /** جفت Q→A نامزد: بار اول ذخیره با امتیاز کم؛ تکرارِ مشابه امتیاز را بالا می‌برد */
    private static function kb_learn_pair( string $chat_id, string $q, string $a ): void {
        global $wpdb;
        $nq  = self::norm( $q );
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, source, score FROM " . self::tbl_kb() . " WHERE norm_q=%s LIMIT 1", $nq
        ) );
        if ( $row ) {
            if ( $row->source !== 'admin' ) {
                $wpdb->query( $wpdb->prepare(
                    "UPDATE " . self::tbl_kb() . " SET score=score+1, updated_at=%s WHERE id=%d",
                    current_time('mysql'), $row->id
                ) );
            }
            return;
        }
        // سقف ساده برای جلوگیری از رشد بی‌رویه
        $cnt = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . self::tbl_kb() . " WHERE source='learned'" );
        if ( $cnt > 3000 ) return;
        self::kb_add( $q, $a, 'learned', $chat_id );
    }

    /* ───────────────────────── پاسخ‌های یادگرفته‌شده از ریپلای‌ها ───────────────────────── */

    /**
     * ذخیره‌ی جفت «پیامِ اصلی ← ریپلای» از مکالمه‌ی اعضا.
     * این پایگاه برای پاسخ‌دهیِ بدون AI هنگام ریپلای روی ربات استفاده می‌شود.
     * تکرارِ همان جفت، شمارنده را بالا می‌برد تا پاسخ‌های پرتکرار اولویت بگیرند.
     */
    public static function learn_reply( string $chat_id, string $trigger, string $reply ): void {
        global $wpdb;
        $trigger = trim( $trigger );
        $reply   = trim( $reply );
        if ( $trigger === '' || $reply === '' ) return;

        // محدوده‌ی منطقی طول (جلوگیری از ذخیره‌ی نویز)
        if ( mb_strlen( $trigger ) < 2 || mb_strlen( $trigger ) > 300 ) return;
        if ( mb_strlen( $reply )   < 1 || mb_strlen( $reply )   > 1000 ) return;

        $nt = self::norm( $trigger );
        if ( $nt === '' ) return;
        // اگر ریپلای دقیقاً همان متن اصلی باشد، چیزی یاد نمی‌گیریم
        if ( self::norm( $reply ) === $nt ) return;
        // پیام‌هایی که شبیه دستور هستند را رد کن
        if ( preg_match( '/^[\/!#]/u', $trigger ) ) return;

        $tbl = self::tbl_replies();
        // اگر دقیقاً همین جفت قبلاً ثبت شده، فقط شمارنده را بالا ببر
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id FROM {$tbl} WHERE norm_trigger=%s AND reply_text=%s LIMIT 1",
            $nt, $reply
        ) );
        if ( $row ) {
            $wpdb->query( $wpdb->prepare(
                "UPDATE {$tbl} SET cnt=cnt+1, updated_at=%s WHERE id=%d",
                current_time('mysql'), (int) $row->id
            ) );
            return;
        }

        // سقف کلی برای جلوگیری از رشد بی‌رویه‌ی جدول
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tbl}" );
        if ( $total > 50000 ) {
            $wpdb->query( "DELETE FROM {$tbl} WHERE cnt<2 ORDER BY updated_at ASC LIMIT 2000" );
        }

        $wpdb->insert( $tbl, [
            'group_chat_id' => $chat_id,
            'norm_trigger'  => mb_substr( $nt, 0, 255 ),
            'trigger_text'  => mb_substr( $trigger, 0, 500 ),
            'reply_text'    => $reply,
            'cnt'           => 1,
            'created_at'    => current_time('mysql'),
            'updated_at'    => current_time('mysql'),
        ] );
    }

    /**
     * جستجوی پاسخ‌های یادگرفته‌شده برای متنِ کاربر.
     * ترتیب: تطبیق دقیق (اولویت با همین گروه و پرتکرارترین) → تطبیق کلیدواژه‌ای/شباهت.
     * خروجی: پاسخ مناسب یا '' در صورت نبود تطبیق کافی.
     */
    public static function reply_lookup( string $chat_id, string $q ): string {
        global $wpdb;
        $nq = self::norm( $q );
        if ( mb_strlen( $nq ) < 2 ) return '';
        $tbl = self::tbl_replies();

        // ۱) تطبیق دقیق — اولویت با همین گروه، سپس بیشترین تکرار
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, reply_text FROM {$tbl}
             WHERE norm_trigger=%s
             ORDER BY (group_chat_id=%s) DESC, cnt DESC, id DESC LIMIT 1",
            $nq, $chat_id
        ) );
        if ( $row && trim( (string) $row->reply_text ) !== '' ) {
            $wpdb->query( $wpdb->prepare(
                "UPDATE {$tbl} SET cnt=cnt+1, updated_at=%s WHERE id=%d",
                current_time('mysql'), (int) $row->id
            ) );
            return (string) $row->reply_text;
        }

        // ۲) تطبیق کلیدواژه‌ای + شباهت متنی
        $kws = self::keywords( $q );
        if ( empty( $kws ) ) return '';
        $like = []; $args = [];
        foreach ( array_slice( $kws, 0, 5 ) as $kw ) {
            $like[] = "norm_trigger LIKE %s";
            $args[] = '%' . $wpdb->esc_like( $kw ) . '%';
        }
        $sql  = "SELECT norm_trigger, reply_text, cnt, group_chat_id FROM {$tbl}
                 WHERE " . implode( ' OR ', $like ) . " ORDER BY cnt DESC LIMIT 40";
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
        if ( empty( $rows ) ) return '';

        $best = null; $best_score = 0.0;
        foreach ( $rows as $r ) {
            similar_text( $nq, (string) $r->norm_trigger, $pct );
            $rk      = self::keywords( (string) $r->norm_trigger );
            $overlap = count( array_intersect( $kws, $rk ) );
            $need    = max( 1, (int) ceil( count( $kws ) * 0.6 ) );
            $strong  = ( $pct >= 75 )
                    || ( $overlap >= $need && $pct >= 50 )
                    || ( mb_strlen( $nq ) > 5 && ( mb_strpos( $nq, (string) $r->norm_trigger ) !== false || mb_strpos( (string) $r->norm_trigger, $nq ) !== false ) );
            if ( ! $strong ) continue;
            $score = $pct + min( 20, (int) $r->cnt ) + ( $r->group_chat_id === $chat_id ? 10 : 0 );
            if ( $score > $best_score ) { $best_score = $score; $best = $r; }
        }
        if ( $best && trim( (string) $best->reply_text ) !== '' ) {
            return (string) $best->reply_text;
        }
        return '';
    }

    /** شمارش کلمات/اصطلاحات رایج گروه */
    private static function learn_phrases( string $chat_id, string $text ): void {
        global $wpdb;
        $words = self::keywords( $text, 5 );
        foreach ( $words as $w ) {
            if ( mb_strlen( $w ) < 3 ) continue;
            $wpdb->query( $wpdb->prepare(
                "INSERT INTO " . self::tbl_phrases() . " (group_chat_id, phrase, cnt, updated_at)
                 VALUES (%s,%s,1,%s)
                 ON DUPLICATE KEY UPDATE cnt=cnt+1, updated_at=VALUES(updated_at)",
                $chat_id, $w, current_time('mysql')
            ) );
        }
        // نگه‌داشتن فقط پرتکرارها (پاکسازی گاه‌به‌گاه)
        if ( random_int( 1, 50 ) === 1 ) {
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM " . self::tbl_phrases() . "
                 WHERE group_chat_id=%s AND cnt<3 AND updated_at < %s",
                $chat_id, gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS )
            ) );
        }
    }

    /** پرتکرارترین اصطلاحات گروه برای پرامپت سبک گفتار */
    public static function group_style( string $chat_id, int $limit = 8 ): string {
        global $wpdb;
        $rows = $wpdb->get_col( $wpdb->prepare(
            "SELECT phrase FROM " . self::tbl_phrases() . "
             WHERE group_chat_id=%s AND cnt>=5 ORDER BY cnt DESC LIMIT %d",
            $chat_id, $limit
        ) );
        return $rows ? implode( '، ', $rows ) : '';
    }

    /** پاک‌کردن داده‌های یادگرفته‌شده‌ی یک گروه (اصطلاحات + دانش‌های خودکارِ همان گروه) */
    public static function forget_group( string $chat_id ): int {
        global $wpdb;
        $n  = (int) $wpdb->query( $wpdb->prepare(
            "DELETE FROM " . self::tbl_phrases() . " WHERE group_chat_id=%s", $chat_id
        ) );
        $n += (int) $wpdb->query( $wpdb->prepare(
            "DELETE FROM " . self::tbl_kb() . " WHERE group_chat_id=%s AND source<>'admin'", $chat_id
        ) );
        $n += (int) $wpdb->query( $wpdb->prepare(
            "DELETE FROM " . self::tbl_replies() . " WHERE group_chat_id=%s", $chat_id
        ) );
        return $n;
    }
}
