<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * کلاس ارتباط با API داخلی روبینو (بخش اشتراک‌گذاری ویدیو/عکس روبیکا)
 *
 * ⚠️ نکته مهم:
 *   این کلاس از API داخلی اپ روبینو استفاده می‌کنه، نه Bot API روبیکا.
 *   این API رسمی و مستند نیست و ساختار درخواست‌ها/رمزنگاری ممکنه تغییر کنه.
 *   استفاده ازش خارج از اپ رسمی ممکنه باعث مسدود شدن اکانت بشه.
 *
 * معماری:
 *   - یک اکانت روبینو (مال ادمین) با موبایل لاگین می‌کنه و auth token می‌گیره.
 *   - این توکن در option `grb_rubino_auth` ذخیره می‌شه.
 *   - همه‌ی درخواست‌های دانلود با همین یک توکن انجام می‌شن.
 *   - کاربرها فقط share link می‌فرستن؛ نیازی به لاگین/تأیید ندارن.
 *
 * جریان لاگین:
 *   sendCode(phone)  → tmp_session + (احتمالاً) phone_code_hash
 *   signIn(phone, code, tmp_session) → auth token
 *
 * جریان دانلود:
 *   getPostByShareLink(share_link) → اطلاعات پست + لینک مستقیم مدیا
 *
 * ─────────────────────────────────────────────────────────────────────────
 * درباره رمزنگاری:
 *   API روبیکا/روبینو بدنه‌ی درخواست رو با AES-256-CBC رمزگذاری می‌کنه.
 *   کلید از روی auth token ساخته می‌شه. چون جزئیات دقیق ممکنه فرق کنه،
 *   این بخش در متدهای جداگانه (encrypt/decrypt + make_key) ایزوله شده تا
 *   راحت بشه بعد از دیدن پاسخ واقعی سرور تنظیمش کرد.
 * ─────────────────────────────────────────────────────────────────────────
 */
class GRB_Rubino {

    // endpointهای API روبینو. روبینو چند سرور داره (rubino1..rubinoN).
    // اگه یکی جواب نده، بعدی امتحان می‌شه.
    private static $hosts = [
        'https://rubino1.iranlms.ir/',
        'https://rubino2.iranlms.ir/',
        'https://rubino74.iranlms.ir/',
    ];

    const API_VERSION = '0';
    const APP_NAME     = 'Main';
    const APP_VERSION  = '2.4.6';
    const PLATFORM     = 'PWA';
    const PACKAGE      = 'm.rubika.ir';
    const LANG         = 'fa';

    // ─── تنظیمات / وضعیت ─────────────────────────────────────────────────

    public static function is_enabled(): bool {
        return (bool) get_option( 'grb_rubino_enabled', 0 );
    }

    public static function get_auth(): string {
        return trim( (string) get_option( 'grb_rubino_auth', '' ) );
    }

    public static function set_auth( string $auth ): void {
        update_option( 'grb_rubino_auth', trim( $auth ) );
    }

    public static function is_logged_in(): bool {
        return self::get_auth() !== '';
    }

    // ─── کلید خصوصی RSA (برای امضای درخواست‌های messenger / api_version 6) ──

    public static function get_private_key(): string {
        return (string) get_option( 'grb_rubino_private_key', '' );
    }

    public static function set_private_key( string $pem ): void {
        update_option( 'grb_rubino_private_key', $pem );
    }

    // ═══════════════════════════════════════════════════════════════════
    //  رجیستری چند‌حسابه‌ی سلف
    //  هر حساب: id, phone, auth, private_key, platform, title, added
    //  «حساب فعال» همان grb_rubino_auth / grb_rubino_private_key است تا بقیه‌ی
    //  کد (groupcast، قفل کانال و ...) بدون تغییر کار کند.
    // ═══════════════════════════════════════════════════════════════════
    const OPT_ACCOUNTS = 'grb_rubino_accounts';
    const OPT_ACTIVE   = 'grb_rubino_active';

    public static function get_accounts(): array {
        $a = get_option( self::OPT_ACCOUNTS, [] );
        return is_array( $a ) ? $a : [];
    }

    public static function get_active_id(): string {
        return (string) get_option( self::OPT_ACTIVE, '' );
    }

    /**
     * حساب فعلی (تک‌حسابه‌ی قدیمی) را در صورت نبودِ رجیستری به آن منتقل می‌کند
     * تا کاربرانی که قبلاً لاگین کرده‌اند حسابشان در لیست دیده شود.
     */
    public static function migrate_legacy_account(): void {
        $accts = self::get_accounts();
        if ( ! empty( $accts ) ) return;
        $auth = self::get_auth();
        if ( $auth === '' ) return;
        $key = self::get_private_key();
        $id  = md5( 'legacy_' . $auth );
        $accts = [ $id => [
            'id'          => $id,
            'phone'       => '',
            'auth'        => $auth,
            'private_key' => $key,
            'platform'    => (string) get_option( 'grb_rubino_platform', 'pwa' ),
            'title'       => 'حساب فعلی',
            'added'       => current_time('mysql'),
        ]];
        update_option( self::OPT_ACCOUNTS, $accts, false );
        update_option( self::OPT_ACTIVE, $id, false );
    }

    /**
     * یک حساب جدید ثبت می‌کند (یا حساب موجود با همان شماره را به‌روز می‌کند)
     * و آن را به‌عنوان حساب فعال انتخاب می‌کند.
     *
     * @return string شناسه‌ی حساب
     */
    public static function add_or_update_account( string $phone, string $auth, string $private_key, string $platform = 'pwa' ): string {
        $phone = self::normalize_phone( $phone );
        $id    = $phone !== '' ? md5( $phone ) : md5( 'auth_' . $auth );

        $accts    = self::get_accounts();
        $existing = $accts[ $id ] ?? [];
        $accts[ $id ] = [
            'id'          => $id,
            'phone'       => $phone,
            'auth'        => $auth,
            'private_key' => $private_key,
            'platform'    => $platform,
            'title'       => (string) ( $existing['title'] ?? '' ),
            'added'       => (string) ( $existing['added'] ?? current_time('mysql') ),
        ];
        update_option( self::OPT_ACCOUNTS, $accts, false );
        self::set_active_account( $id );
        return $id;
    }

    /**
     * یک حساب را فعال می‌کند: auth و کلید خصوصیِ آن را در «حساب فعال» می‌نشاند.
     */
    public static function set_active_account( string $id ): bool {
        $accts = self::get_accounts();
        if ( ! isset( $accts[ $id ] ) ) return false;
        $a = $accts[ $id ];
        update_option( self::OPT_ACTIVE, $id, false );
        self::set_auth( (string) ( $a['auth'] ?? '' ) );
        self::set_private_key( (string) ( $a['private_key'] ?? '' ) );
        update_option( 'grb_rubino_platform', (string) ( $a['platform'] ?? 'pwa' ) );
        return true;
    }

    public static function delete_account( string $id ): bool {
        $accts = self::get_accounts();
        if ( ! isset( $accts[ $id ] ) ) return false;
        $was_active = ( self::get_active_id() === $id );
        unset( $accts[ $id ] );
        update_option( self::OPT_ACCOUNTS, $accts, false );

        if ( $was_active ) {
            if ( ! empty( $accts ) ) {
                self::set_active_account( (string) array_key_first( $accts ) );
            } else {
                update_option( self::OPT_ACTIVE, '', false );
                self::clear_session();
            }
        }
        return true;
    }

    public static function set_account_title( string $id, string $title ): bool {
        $accts = self::get_accounts();
        if ( ! isset( $accts[ $id ] ) ) return false;
        $accts[ $id ]['title'] = $title;
        update_option( self::OPT_ACCOUNTS, $accts, false );
        return true;
    }

    /**
     * یک عملیات دریافت را با چرخش بین «همه‌ی سلف‌ها» اجرا می‌کند.
     * با اکانت فعالِ فعلی شروع می‌کند؛ اگر خطا داد یا مدیایی پیدا نشد، سلف بعدی را
     * امتحان می‌کند تا یکی موفق شود یا همه‌ی سلف‌ها تمام شوند. در پایان اکانتِ فعالِ
     * اولیه بازگردانده می‌شود.
     *
     * موفقیت = نتیجه‌ی ok بود و حداقل یک مدیا داشت (تا «ارسال» واقعاً ممکن باشد).
     *
     * @param callable $fetch function(): array — با اکانت فعالِ جاری اجرا می‌شود
     * @return array نتیجه‌ی موفق، یا آخرین نتیجه‌ی ناموفق
     */
    public static function try_all_accounts( callable $fetch ): array {
        $accts = self::get_accounts();
        // اگر رجیستری چندحسابه خالی است، رفتار تک‌حسابه‌ی قبلی حفظ شود
        if ( empty( $accts ) ) {
            return $fetch();
        }

        $active = self::get_active_id();

        // ترتیب: اول اکانت فعال، بعد بقیه‌ی سلف‌ها
        $order = [];
        if ( $active !== '' && isset( $accts[ $active ] ) ) {
            $order[] = $active;
        }
        foreach ( array_keys( $accts ) as $id ) {
            if ( (string) $id !== $active ) {
                $order[] = (string) $id;
            }
        }

        $last = [ 'ok' => false, 'error' => 'هیچ سلفی برای دریافت موجود نیست' ];

        foreach ( $order as $id ) {
            if ( ! self::set_active_account( (string) $id ) ) {
                continue;
            }
            $res       = $fetch();
            $has_media = ! empty( $res['ok'] ) && ! empty( $res['media'] ) && is_array( $res['media'] );
            if ( $has_media ) {
                if ( $active !== '' ) {
                    self::set_active_account( $active );
                }
                return $res;
            }
            $last = $res;
        }

        if ( $active !== '' ) {
            self::set_active_account( $active );
        }
        return $last;
    }

    /**
     * کلید خصوصیِ واردشده توسط کاربر رو به فرمت PEM معتبر تبدیل می‌کنه.
     * ورودی می‌تونه PEM کامل، یا base64 خام (PKCS#1 یا PKCS#8)، یا با \n اسکیپ‌شده باشه.
     */
    public static function normalize_private_key( string $in ): string {
        $in = trim( $in );
        if ( $in === '' ) return '';

        // اگه از XML/shared_prefs کپی شده، entityها رو باز کن (&#10; → newline و...)
        if ( strpos($in, '&#') !== false || strpos($in, '&lt;') !== false || strpos($in, '&amp;') !== false ) {
            $in = html_entity_decode( $in, ENT_QUOTES | ENT_XML1 );
        }

        // حالت JSON-escaped (\n) یا داخل کوتیشن
        $in = str_replace( ['\\r\\n', '\\n', '\\r'], "\n", $in );
        $in = trim( $in, "\"' \n\r\t" );

        // اگه از قبل PEM هست و openssl قبولش داره
        if ( strpos($in, 'BEGIN') !== false && openssl_pkey_get_private($in) ) {
            return $in;
        }

        // حالت اپ موبایل روبیکا: کلید با decode_auth کد شده (با RVVB... شروع می‌شه نه MII).
        // چون decode_auth معکوس خودشه، یک‌بار اعمالش می‌کنیم تا base64(DER) به‌دست بیاد.
        $compact = preg_replace('/\s+/', '', $in);
        if ( $compact !== '' ) {
            $rubika = self::decode_auth( $compact );
            if ( strpos($rubika, 'MI') === 0 ) {
                $p8 = "-----BEGIN PRIVATE KEY-----\n" . chunk_split($rubika, 64, "\n") . "-----END PRIVATE KEY-----\n";
                if ( openssl_pkey_get_private($p8) ) return $p8;
                $p1 = "-----BEGIN RSA PRIVATE KEY-----\n" . chunk_split($rubika, 64, "\n") . "-----END RSA PRIVATE KEY-----\n";
                if ( openssl_pkey_get_private($p1) ) return $p1;
            }
        }

        // base64 خام → اول به‌صورت PKCS#1، بعد PKCS#8 امتحان کن
        $b64 = preg_replace('/\s+/', '', preg_replace('/-----[^-]+-----/', '', $in));
        if ( $b64 !== '' ) {
            $pkcs1 = "-----BEGIN RSA PRIVATE KEY-----\n" . chunk_split($b64, 64, "\n") . "-----END RSA PRIVATE KEY-----\n";
            if ( openssl_pkey_get_private($pkcs1) ) return $pkcs1;

            $pkcs8 = "-----BEGIN PRIVATE KEY-----\n" . chunk_split($b64, 64, "\n") . "-----END PRIVATE KEY-----\n";
            if ( openssl_pkey_get_private($pkcs8) ) return $pkcs8;
        }

        // معتبر نشد — همون ورودی رو برگردون (تابع فراخوان تصمیم می‌گیره)
        return $in;
    }

    /**
     * بررسی می‌کنه کلید خصوصیِ ذخیره‌شده برای openssl معتبر هست یا نه.
     */
    public static function has_valid_private_key(): bool {
        $p = self::get_private_key();
        return $p !== '' && openssl_pkey_get_private($p) !== false;
    }

    /**
     * رمزگشایی RSA-OAEP (برای auth‌ای که سرور بعد از signIn با public_key رمز می‌کنه).
     * اگه ورودی رمزشده نباشه، رشته‌ی خالی برمی‌گردونه.
     */
    private static function rsa_oaep_decrypt( string $private_pem, string $b64 ): string {
        if ( $private_pem === '' || $b64 === '' ) return '';
        $raw = base64_decode( strtr( trim($b64), '-_', '+/' ), false );
        if ( $raw === false || $raw === '' ) return '';
        $out = '';
        if ( @openssl_private_decrypt( $raw, $out, $private_pem, OPENSSL_PKCS1_OAEP_PADDING ) ) {
            return (string) $out;
        }
        return '';
    }

    public static function clear_session(): void {
        update_option( 'grb_rubino_auth', '' );
        update_option( 'grb_rubino_private_key', '' );
    }

    /**
     * یک جفت کلید RSA-1024 می‌سازه.
     * مرجع: rubpy crypto.create_keys
     * @return array{0:string,1:string} [ public_key_field, private_key_pem ]
     *   public_key_field = decode_auth( base64( SPKI-PEM ) )
     */
    public static function create_keys(): array {
        $res = openssl_pkey_new([
            'private_key_bits' => 1024,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        if ( ! $res ) {
            return [ '', '' ];
        }
        openssl_pkey_export( $res, $priv );
        $det = openssl_pkey_get_details( $res );
        $pub_pem = (string) ( $det['key'] ?? '' );
        if ( $pub_pem === '' || ! $priv ) {
            return [ '', '' ];
        }
        $public_field = self::decode_auth( base64_encode( $pub_pem ) );
        return [ $public_field, (string) $priv ];
    }

    /**
     * data_enc رو با کلید خصوصی امضا می‌کنه (RSA PKCS#1 v1.5 + SHA256، خروجی base64).
     * مرجع: rubpy crypto.sign
     */
    private static function sign_data( string $data_enc ): string {
        $priv = self::get_private_key();
        if ( $priv === '' ) return '';
        $sig = '';
        if ( ! openssl_sign( $data_enc, $sig, $priv, OPENSSL_ALGO_SHA256 ) ) {
            return '';
        }
        return base64_encode( $sig );
    }

    /**
     * decode_auth — توکن auth رو برای استفاده در فیلد auth درخواست‌های messenger تبدیل می‌کنه.
     * مرجع: rubpy crypto.py، متد decode_auth.
     */
    private static function decode_auth( string $auth ): string {
        $result = '';
        $len = strlen( $auth );
        for ( $i = 0; $i < $len; $i++ ) {
            $c = $auth[$i];
            $o = ord( $c );
            if ( $c >= 'a' && $c <= 'z' ) {
                $result .= chr( ( ( 32 - ( $o - 97 ) ) % 26 ) + 97 );
            } elseif ( $c >= 'A' && $c <= 'Z' ) {
                $result .= chr( ( ( 29 - ( $o - 65 ) ) % 26 ) + 65 );
            } elseif ( $c >= '0' && $c <= '9' ) {
                $result .= chr( ( ( 13 - ( $o - 48 ) ) % 10 ) + 48 );
            } else {
                $result .= $c;
            }
        }
        return $result;
    }

    /**
     * کلید رمزنگاری AES از روی auth ساخته می‌شه (الگوریتم passphrase).
     * مرجع: کتابخانه rubpy، crypto.py، متد passphrase.
     * auth به ۴ تکه‌ی ۸ کاراکتری شکسته می‌شه، با ترتیب 2,0,3,1 چیده می‌شه،
     * و هر کاراکتر با فرمول ((ord-97+9)%26)+97 نگاشت می‌شه.
     */
    private static function make_key( string $auth ): string {
        if ( strlen($auth) !== 32 ) return $auth;
        $chunks = str_split( $auth, 8 );
        $reordered = $chunks[2] . $chunks[0] . $chunks[3] . $chunks[1];
        $key = '';
        $len = strlen( $reordered );
        for ( $i = 0; $i < $len; $i++ ) {
            $c = ord( $reordered[$i] );
            $key .= chr( ( ( $c - 97 + 9 ) % 26 ) + 97 );
        }
        return $key;
    }

    /**
     * یک رشته‌ی تصادفیِ length کاراکتری از حروف کوچک (a-z).
     * مرجع: rubpy Crypto.secret — برای ساخت auth موقتِ مرحله‌ی لاگین.
     */
    private static function secret( int $length = 32 ): string {
        $chars = 'abcdefghijklmnopqrstuvwxyz';
        $s = '';
        for ( $i = 0; $i < $length; $i++ ) {
            $s .= $chars[ random_int(0, 25) ];
        }
        return $s;
    }
    private static function encrypt( string $plain, string $auth ): string {
        $key = self::make_key( $auth );
        $iv  = str_repeat( "\0", 16 );
        $enc = openssl_encrypt( $plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
        return base64_encode( $enc );
    }

    private static function decrypt( string $b64, string $auth ): string {
        $key = self::make_key( $auth );
        $iv  = str_repeat( "\0", 16 );
        // پاسخ روبیکا با base64 url-safe کد می‌شه (- و _ به‌جای + و /)
        $raw = base64_decode( strtr( $b64, '-_', '+/' ) );
        $dec = openssl_decrypt( $raw, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
        return $dec === false ? '' : $dec;
    }

    // ─── درخواست به سرور messenger (برای چک عضویت کانال) ─────────────────
    // برخلاف روبینو (api_version=0 خام)، messenger از api_version=6 با
    // رمزنگاری data_enc استفاده می‌کنه. کلید از passphrase(auth) ساخته می‌شه
    // و فیلد auth برابر decode_auth(auth) است.

    private static $mess_hosts = [
        'https://messengerg2c4.iranlms.ir/',
        'https://messengerg2c1.iranlms.ir/',
        'https://messengerg2c2.iranlms.ir/',
        'https://messengerg2c3.iranlms.ir/',
    ];

    /**
     * پروفایل client پیش‌فرض. چون توکن می‌تونه از اپ اندروید گرفته شده باشه،
     * اگه گزینه‌ی android ذخیره شده باشه با همون مشخصات درخواست می‌فرستیم.
     */
    private static function default_client(): array {
        if ( get_option('grb_rubino_platform','pwa') === 'android' ) {
            return [ 'app_name'=>'Main', 'app_version'=>'MA_3.8.1', 'platform'=>'Android', 'package'=>'app.rbmain.a', 'lang_code'=>'fa' ];
        }
        return [ 'app_name'=>'Main', 'app_version'=>'2.4.6', 'platform'=>'PWA', 'package'=>'m.rubika.ir', 'lang_code'=>'fa' ];
    }

    private static function messenger_request( string $method, array $input, ?string $auth_override = null, ?array $client_override = null, ?string $tmp_session = null ): array {
        // در حالت لاگین (sendCode/signIn) یک auth موقتِ تصادفی به‌عنوان tmp_session
        // استفاده می‌شه؛ کلید رمزنگاری از همون ساخته می‌شه و sign لازم نیست.
        $is_tmp   = ( $tmp_session !== null && $tmp_session !== '' );
        $key_auth = $is_tmp ? $tmp_session : ( $auth_override !== null ? $auth_override : self::get_auth() );

        if ( ! $key_auth ) {
            return [ 'ok'=>false, 'data'=>null, 'error'=>'توکن روبینو تنظیم نشده', 'raw'=>'' ];
        }

        $client = $client_override !== null ? $client_override : self::default_client();

        $inner = wp_json_encode([
            'client' => $client,
            'method' => $method,
            'input'  => $input,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

        $data_enc = self::encrypt( $inner, $key_auth );
        $body = [ 'api_version' => '6' ];

        if ( $is_tmp ) {
            // حالت لاگین: فیلد tmp_session = همون auth موقت (بدون decode_auth، بدون sign)
            $body['tmp_session'] = $tmp_session;
            $body['data_enc']    = $data_enc;
        } else {
            // حالت عادی: فیلد auth = decode_auth(auth) + امضای RSA
            $body['auth']     = self::decode_auth( $key_auth );
            $body['data_enc'] = $data_enc;
            if ( $auth_override === null ) {
                $sign = self::sign_data( $data_enc );
                if ( $sign !== '' ) {
                    $body['sign'] = $sign;
                }
            }
        }

        $json_body = wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

        $last_error = '';
        foreach ( self::$mess_hosts as $host ) {
            $res = wp_remote_post( $host, [
                'timeout'   => 20,
                'sslverify' => true,
                'headers'   => [
                    'Content-Type' => 'application/json',
                    'Accept'       => 'application/json',
                    'Origin'       => 'https://web.rubika.ir',
                    'Referer'      => 'https://web.rubika.ir/',
                    'User-Agent'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                ],
                'body'      => $json_body,
            ]);

            if ( is_wp_error($res) ) {
                $last_error = $res->get_error_message();
                // ⬇️ مهم: خطای شبکه/SSL/timeout رو هم لاگ کن (قبلاً لاگ نمی‌شد)
                GRB_Database::log( null, 'out', 'rubino_mess_neterr_'.$method, [
                    'host'  => $host,
                    'error' => $last_error,
                ]);
                continue;
            }

            $code = wp_remote_retrieve_response_code($res);
            $raw  = wp_remote_retrieve_body($res);
            $data = json_decode( $raw, true );

            GRB_Database::log( null, 'out', 'rubino_mess_'.$method, [
                'host' => $host,
                'http' => $code,
                'resp' => mb_substr( (string)$raw, 0, 2000 ),
            ]);

            if ( $code !== 200 || ! is_array($data) ) {
                $last_error = "HTTP {$code}";
                continue;
            }

            // پاسخ messenger رمزشده‌ست
            if ( isset($data['data_enc']) ) {
                $dec = self::decrypt( (string)$data['data_enc'], $key_auth );
                $decoded = json_decode( $dec, true );
                if ( is_array($decoded) ) {
                    $st = strtoupper( (string)( $decoded['status'] ?? 'OK' ) );
                    // اگه status داخلی خطا بود، موفق حساب نکن
                    if ( isset($decoded['status']) && $st !== 'OK' ) {
                        return [ 'ok'=>false, 'data'=>$decoded['data'] ?? null, 'error'=>(string)( $decoded['status_det'] ?? $st ), 'raw'=>$dec ];
                    }
                    return [ 'ok'=>true, 'data'=>$decoded['data'] ?? $decoded, 'error'=>null, 'raw'=>$dec ];
                }
                // رمزگشایی نشد → یعنی کلید/توکن مشکل داره
                GRB_Database::log( null, 'out', 'rubino_mess_decfail_'.$method, [
                    'host' => $host,
                    'dec'  => mb_substr( (string)$dec, 0, 500 ),
                ]);
                $last_error = 'رمزگشایی پاسخ ناموفق (احتمالاً توکن/کلید اشتباه)';
                continue;
            }

            $status = strtoupper( (string)( $data['status'] ?? '' ) );
            if ( $status === 'OK' ) {
                return [ 'ok'=>true, 'data'=>$data['data'] ?? $data, 'error'=>null, 'raw'=>$raw ];
            }

            $last_error = $data['status_det'] ?? ( $status ?: 'پاسخ نامشخص' );
        }

        // همه‌ی سرورها شکست خوردن → اینم لاگ کن تا در پنل دیده بشه
        GRB_Database::log( null, 'out', 'rubino_mess_fail_'.$method, [
            'error' => $last_error,
        ]);

        return [ 'ok'=>false, 'data'=>null, 'error'=>$last_error ?: 'هیچ سرور messenger پاسخ نداد', 'raw'=>'' ];
    }

    // ─── گروه‌های اکانت سلف ────────────────────────────────────────────
    /**
     * لیست گروه‌هایی که اکانتِ سلف در آن‌ها عضو است را برمی‌گرداند.
     * با صفحه‌بندی کاملِ getChats (با سقف امن) و فقط آبجکت‌های نوع Group.
     *
     * @return array<int,array{guid:string,title:string,members:int}>
     */
    public static function get_my_groups(): array {
        if ( ! self::is_logged_in() ) return [];

        $groups = [];
        $seen   = [];
        $start_id = null;
        $pages  = 0;

        do {
            $res = self::messenger_request( 'getChats', [ 'start_id' => $start_id ] );
            if ( empty($res['ok']) ) break;

            $data  = $res['data'] ?? [];
            $chats = $data['chats'] ?? [];
            if ( ! is_array($chats) ) $chats = [];

            foreach ( $chats as $chat ) {
                if ( ! is_array($chat) ) continue;
                $abs  = is_array($chat['abs_object'] ?? null) ? $chat['abs_object'] : [];
                $guid = (string)( $chat['object_guid'] ?? $abs['object_guid'] ?? '' );
                if ( $guid === '' || isset($seen[$guid]) ) continue;

                $type = (string)( $abs['type'] ?? $chat['type'] ?? '' );
                // فقط گروه‌ها: نوع Group یا guid با g شروع شود
                $is_group = ( $type === 'Group' ) || ( $type === '' && strpos($guid, 'g') === 0 );
                if ( ! $is_group ) continue;

                $seen[$guid] = true;
                $title = (string)( $abs['title'] ?? $chat['title'] ?? 'بدون‌نام' );
                $members = (int)( $abs['count_members'] ?? $chat['count_members'] ?? 0 );
                $groups[] = [ 'guid' => $guid, 'title' => $title, 'members' => $members ];
            }

            $start_id = $data['next_start_id'] ?? null;
            $pages++;
        } while ( $start_id && $pages < 50 );

        return $groups;
    }

    /**
     * ارسال یک پیام متنی به یک گروه از طریق اکانت سلف.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function send_group_message( string $object_guid, string $text ): array {
        if ( ! self::is_logged_in() ) {
            return [ 'ok' => false, 'error' => 'اکانت روبیکا (روبینو) لاگین نیست' ];
        }
        $object_guid = trim( $object_guid );
        $text        = trim( $text );
        if ( $object_guid === '' || $text === '' ) {
            return [ 'ok' => false, 'error' => 'guid یا متن خالی است' ];
        }

        try {
            $rnd = (string) random_int( 100000000000, 999999999999 );
        } catch ( \Exception $e ) {
            $rnd = (string) mt_rand( 100000000, 999999999 );
        }

        $res = self::messenger_request( 'sendMessage', [
            'object_guid' => $object_guid,
            'rnd'         => $rnd,
            'text'        => $text,
        ]);

        return [ 'ok' => ! empty($res['ok']), 'error' => $res['error'] ?? null ];
    }

    // ─── مدیریت گروه: فهرست گروه‌های مدیریتی و افزودن حساب/ربات ─────────

    /**
     * فهرست گروه‌هایی که اکانتِ سلف در آن‌ها «مدیر یا مالک» است (یعنی مجوز
     * افزودن عضو دارد). از همان getChats استفاده می‌کند و فیلد access هر چت
     * را می‌خواند. اگر API اصلاً access برنگرداند، به‌عنوان fallback همه‌ی
     * گروه‌ها با وضعیت «نامشخص» برگردانده می‌شوند و نبودِ مجوز هنگام افزودن
     * به‌صورت خطا گزارش خواهد شد.
     *
     * @return array<int,array{guid:string,title:string,members:int,role:string,can_add:bool}>
     */
    public static function get_admin_groups(): array {
        if ( ! self::is_logged_in() ) return [];

        // مجوزهایی که نشان‌دهنده‌ی مدیر/مالک بودن‌اند
        $admin_perms = [ 'AddMember','BanMember','SetAdmin','SetJoinLink',
                         'PinMessages','DeleteGlobalAllMessages','ChangeInfo','SetMemberAccess' ];

        $groups     = [];
        $seen       = [];
        $start_id   = null;
        $pages      = 0;
        $saw_access = false; // آیا API اصلاً فیلد access برگرداند؟

        do {
            $res = self::messenger_request( 'getChats', [ 'start_id' => $start_id ] );
            if ( empty($res['ok']) ) break;

            $data  = $res['data'] ?? [];
            $chats = $data['chats'] ?? [];
            if ( ! is_array($chats) ) $chats = [];

            foreach ( $chats as $chat ) {
                if ( ! is_array($chat) ) continue;
                $abs  = is_array($chat['abs_object'] ?? null) ? $chat['abs_object'] : [];
                $guid = (string)( $chat['object_guid'] ?? $abs['object_guid'] ?? '' );
                if ( $guid === '' || isset($seen[$guid]) ) continue;

                $type = (string)( $abs['type'] ?? $chat['type'] ?? '' );
                $is_group = ( $type === 'Group' ) || ( $type === '' && strpos($guid, 'g') === 0 );
                if ( ! $is_group ) continue;

                $seen[$guid] = true;

                $access = $chat['access'] ?? $abs['access'] ?? null;
                if ( is_array($access) ) {
                    $saw_access = true;
                } else {
                    $access = [];
                }

                $has_admin = (bool) array_intersect( $admin_perms, $access );
                $can_add   = in_array( 'AddMember', $access, true );
                $is_owner  = in_array( 'SetAdmin', $access, true ) && in_array( 'ChangeInfo', $access, true );

                $title   = (string)( $abs['title'] ?? $chat['title'] ?? 'بدون‌نام' );
                $members = (int)( $abs['count_members'] ?? $chat['count_members'] ?? 0 );

                $groups[] = [
                    'guid'    => $guid,
                    'title'   => $title,
                    'members' => $members,
                    'role'    => $is_owner ? 'owner' : ( $has_admin ? 'admin' : 'member' ),
                    'can_add' => $can_add,
                    '_admin'  => $has_admin,
                ];
            }

            $start_id = $data['next_start_id'] ?? null;
            $pages++;
        } while ( $start_id && $pages < 50 );

        if ( $saw_access ) {
            // فقط گروه‌هایی که واقعاً مجوز مدیریتی دارند
            $groups = array_values( array_filter( $groups, static function( $g ) {
                return ! empty( $g['_admin'] );
            } ) );
        } else {
            // fallback: access در دسترس نبود → همه با وضعیت نامشخص و can_add=true
            foreach ( $groups as &$g ) {
                $g['role']    = 'unknown';
                $g['can_add'] = true;
            }
            unset( $g );
        }

        foreach ( $groups as &$g ) { unset( $g['_admin'] ); }
        unset( $g );

        return $groups;
    }

    /**
     * افزودن یک یا چند حساب/ربات به یک گروه از طریق اکانت سلف.
     * نیازمند آن است که اکانت سلف در گروه مجوز افزودن عضو داشته باشد.
     *
     * @param string         $group_guid   guid گروه مقصد
     * @param array<string>  $member_guids فهرست guid اعضای موردنظر برای افزودن
     * @return array{ok:bool,error:?string}
     */
    public static function add_group_members( string $group_guid, array $member_guids ): array {
        if ( ! self::is_logged_in() ) {
            return [ 'ok' => false, 'error' => 'اکانت روبیکا (روبینو) لاگین نیست' ];
        }
        $group_guid   = trim( $group_guid );
        $member_guids = array_values( array_filter( array_map( 'trim', $member_guids ) ) );
        if ( $group_guid === '' || empty( $member_guids ) ) {
            return [ 'ok' => false, 'error' => 'guid گروه یا عضو خالی است' ];
        }

        $res = self::messenger_request( 'addGroupMembers', [
            'group_guid'   => $group_guid,
            'member_guids' => $member_guids,
        ]);

        return [ 'ok' => ! empty($res['ok']), 'error' => $res['error'] ?? null ];
    }

    /**
     * guid یک آبجکت (کاربر/ربات/کانال/گروه) را از روی username یا لینک می‌گیرد.
     * برای تبدیل @username یا لینکِ حساب/ربات هدف به guidِ قابل‌افزودن.
     *
     * @return array{ok:bool,guid:string,type:string,error:?string}
     */
    public static function resolve_object_guid( string $input ): array {
        if ( ! self::is_logged_in() ) {
            return [ 'ok' => false, 'guid' => '', 'type' => '', 'error' => 'اکانت روبیکا لاگین نیست' ];
        }
        $input = trim( $input );

        // اگر خودش guid خام باشد (u0/b0/g0/c0...) مستقیم برگردان
        if ( preg_match( '/^[a-zA-Z]0[A-Za-z0-9]{6,}$/', $input ) ) {
            return [ 'ok' => true, 'guid' => $input, 'type' => 'Raw', 'error' => null ];
        }

        $username = self::extract_username( $input );
        if ( $username === '' ) {
            return [ 'ok' => false, 'guid' => '', 'type' => '', 'error' => 'نام کاربری/لینک نامعتبر' ];
        }

        $res = self::messenger_request( 'getObjectByUsername', [ 'username' => $username ] );
        if ( empty($res['ok']) ) {
            return [ 'ok' => false, 'guid' => '', 'type' => '', 'error' => $res['error'] ?? 'یافت نشد' ];
        }

        $data = $res['data'] ?? [];
        $guid = (string)(
            $data['user']['user_guid']
            ?? $data['object']['object_guid']
            ?? $data['chat']['object_guid']
            ?? $data['object_guid']
            ?? ''
        );
        $type = (string)( $data['object']['type'] ?? $data['type'] ?? '' );

        if ( $guid === '' ) {
            return [ 'ok' => false, 'guid' => '', 'type' => '', 'error' => 'guid یافت نشد' ];
        }
        return [ 'ok' => true, 'guid' => $guid, 'type' => $type, 'error' => null ];
    }

    /**
     * متنِ پیام‌های اخیر یک کانال را برمی‌گرداند (برای استخراج لینک‌های گروه).
     * کانال می‌تواند username، لینک عمومی rubika.ir یا guid خام باشد.
     * توجه: اکانت سلف باید در آن کانال عضو/مشترک باشد.
     *
     * @param string $channel       username/لینک/guid کانال
     * @param int    $max_messages  حداکثر تعداد پیامِ اسکن‌شونده
     * @return array{ok:bool,guid:string,texts:array<int,string>,count:int,error:?string}
     */
    public static function get_channel_messages( string $channel, int $max_messages = 300 ): array {
        if ( ! self::is_logged_in() ) {
            return [ 'ok'=>false, 'guid'=>'', 'texts'=>[], 'count'=>0, 'error'=>'اکانت روبیکا لاگین نیست' ];
        }

        // تبدیل ورودی به guid کانال
        $resolved = self::resolve_object_guid( $channel );
        $guid = ! empty($resolved['ok']) ? (string) $resolved['guid'] : '';
        if ( $guid === '' ) {
            return [ 'ok'=>false, 'guid'=>'', 'texts'=>[], 'count'=>0, 'error'=>$resolved['error'] ?? 'کانال یافت نشد' ];
        }

        $max_messages = max( 1, min( 2000, $max_messages ) );
        $texts    = [];
        $max_id   = null;
        $prev_min = null;
        $pages    = 0;

        do {
            $input = [ 'object_guid' => $guid, 'sort' => 'FromMax', 'limit' => 50 ];
            if ( $max_id !== null ) { $input['max_id'] = $max_id; }

            // ⚠️ نام متد ممکن است در نسخه‌ی API تو فرق کند (getMessages / getMessagesInterval)
            $res = self::messenger_request( 'getMessages', $input );
            if ( empty($res['ok']) ) {
                if ( empty($texts) ) {
                    return [ 'ok'=>false, 'guid'=>$guid, 'texts'=>[], 'count'=>0, 'error'=>$res['error'] ?? 'خطا در خواندن پیام‌ها' ];
                }
                break;
            }

            $data = $res['data'] ?? [];
            $msgs = $data['messages'] ?? [];
            if ( ! is_array($msgs) || empty($msgs) ) break;

            $batch_min = null;
            foreach ( $msgs as $m ) {
                if ( ! is_array($m) ) continue;
                $t = (string)( $m['text'] ?? '' );
                if ( $t === '' && isset($m['file_inline']['caption']) ) {
                    $t = (string) $m['file_inline']['caption'];
                }
                if ( $t !== '' ) { $texts[] = $t; }

                $mid = $m['message_id'] ?? $m['id'] ?? null;
                if ( $mid !== null ) {
                    $mid_n = is_numeric($mid) ? (float)$mid : null;
                    if ( $mid_n !== null && ( $batch_min === null || $mid_n < $batch_min ) ) {
                        $batch_min = $mid_n;
                    }
                }
            }

            // صفحه‌ی بعدی: کوچک‌ترین message_id این دسته (پیام‌های قدیمی‌تر)
            $next = $data['next_max_id'] ?? ( $batch_min !== null ? (string)(int)$batch_min : null );
            if ( $next === null || $next === $prev_min ) break; // پیشرفتی نشد
            $prev_min = $next;
            $max_id   = $next;
            $pages++;
        } while ( $max_id && count($texts) < $max_messages && $pages < 60 );

        return [ 'ok'=>true, 'guid'=>$guid, 'texts'=>array_slice($texts, 0, $max_messages), 'count'=>count($texts), 'error'=>null ];
    }

    /**
     * عضویت اکانت سلف در یک گروه از طریق لینک دعوت (rubika.ir/joing/HASH).
     *
     * @param string $link_or_hash لینک کامل یا فقط هشِ بعد از /joing/
     * @return array{ok:bool,guid:string,error:?string}
     */
    public static function join_group_by_link( string $link_or_hash ): array {
        if ( ! self::is_logged_in() ) {
            return [ 'ok'=>false, 'guid'=>'', 'error'=>'اکانت روبیکا لاگین نیست' ];
        }
        $hash = self::extract_group_hash( $link_or_hash );
        if ( $hash === '' ) {
            return [ 'ok'=>false, 'guid'=>'', 'error'=>'لینک گروه نامعتبر' ];
        }

        // ⚠️ نام متد/فیلد ممکن است در نسخه‌ی API تو فرق کند.
        $res = self::messenger_request( 'joinGroup', [ 'hash_link' => $hash ] );
        if ( empty($res['ok']) ) {
            return [ 'ok'=>false, 'guid'=>'', 'error'=>$res['error'] ?? 'خطا در عضویت' ];
        }
        $data = $res['data'] ?? [];
        $guid = (string)(
            $data['group']['group_guid']
            ?? $data['group_guid']
            ?? $data['chat']['object_guid']
            ?? ''
        );
        return [ 'ok'=>true, 'guid'=>$guid, 'error'=>null ];
    }

    /**
     * استخراج هشِ لینک دعوتِ گروه از یک لینک کامل یا رشته‌ی خام.
     * https://rubika.ir/joing/ABCDEF → ABCDEF
     */
    public static function extract_group_hash( string $input ): string {
        $input = trim( $input );
        if ( $input === '' ) return '';
        if ( preg_match( '~joing/([A-Za-z0-9]+)~i', $input, $m ) ) {
            return $m[1];
        }
        if ( preg_match( '~^[A-Za-z0-9]{8,}$~', $input ) ) {
            return $input; // رشته‌ی خامِ هش
        }
        return '';
    }

    /**
     * guid کانال رو از روی username می‌گیره (و کش می‌کنه).
     */
    public static function get_channel_guid( string $username ): string {
        $username = self::extract_username( $username );
        if ( ! $username ) return '';

        $cache_key = 'grb_rubino_changuid_' . md5( strtolower($username) );
        $cached = get_transient( $cache_key );
        if ( $cached ) return (string) $cached;

        $res = self::messenger_request( 'getObjectByUsername', [ 'username' => $username ] );
        if ( empty($res['ok']) ) return '';

        $data = $res['data'] ?? [];
        $guid = (string)(
            $data['channel']['channel_guid']
            ?? $data['object']['object_guid']
            ?? $data['chat']['object_guid']
            ?? $data['object_guid']
            ?? ''
        );

        if ( $guid ) {
            set_transient( $cache_key, $guid, WEEK_IN_SECONDS );
        }
        return $guid;
    }

    /**
     * چک می‌کنه آیا کاربر (با user_guid که همون sender_id آپدیته) عضو کانال هست.
     *
     * @param string $user_guid  همون sender_id کاربر (u0...)
     * @param string $channel    username یا لینک یا guid کانال
     * @return array ['ok'=>bool, 'is_member'=>bool, 'error'=>string|null]
     *   ok=false یعنی چک با خطا روبرو شد (باید fallback کرد)
     */
    /**
     * کلِ اعضای کانال (ادمین + عادی) رو با صفحه‌بندی کامل می‌گیره و بخش پایدارِ
     * guid هر عضو (۸ کاراکتر اول) رو در یک option ذخیره می‌کنه.
     * این کار سنگینه، پس با cron روزانه یا دکمه‌ی دستی اجرا می‌شه (نه موقع هر چک).
     */
    public static function refresh_members_cache( string $channel = '' ): array {
        if ( ! self::is_logged_in() ) {
            return [ 'ok'=>false, 'count'=>0, 'error'=>'روبینو لاگین نیست' ];
        }
        if ( $channel === '' && class_exists('GRB_ChannelLock') ) {
            $channel = GRB_ChannelLock::get_channel_name() ?: GRB_ChannelLock::get_channel_link();
        }
        $channel_guid = ( strpos($channel, 'c0') === 0 ) ? $channel : self::get_channel_guid( $channel );
        if ( ! $channel_guid ) {
            return [ 'ok'=>false, 'count'=>0, 'error'=>'guid کانال پیدا نشد' ];
        }

        $cores = [];

        // ادمین‌ها
        $adm = self::messenger_request( 'getChannelAdminMembers', [ 'channel_guid'=>$channel_guid, 'start_id'=>null ] );
        if ( ! empty($adm['ok']) ) self::collect_cores( $adm['data'] ?? [], $cores );

        // همه‌ی اعضا (صفحه‌بندی کامل تا تمام‌شدن، با سقف امن)
        $start_id = null; $pages = 0; $any = false;
        do {
            $res = self::messenger_request( 'getChannelAllMembers', [
                'channel_guid' => $channel_guid,
                'search_text'  => null,
                'start_id'     => $start_id,
            ]);
            if ( empty($res['ok']) ) break;
            $any  = true;
            $data = $res['data'] ?? [];
            self::collect_cores( $data, $cores );
            $start_id = $data['next_start_id'] ?? null;
            $pages++;
        } while ( $start_id && $pages < 500 );

        if ( ! $any && empty($cores) ) {
            return [ 'ok'=>false, 'count'=>0, 'error'=>'خطا در گرفتن اعضا (توکن/دسترسی)' ];
        }

        $ck = md5( $channel_guid );
        update_option( 'grb_rubino_mcores_' . $ck, $cores, false );
        update_option( 'grb_rubino_mcache_' . $ck, [
            'channel' => $channel_guid,
            'time'    => time(),
            'count'   => count($cores),
            'pages'   => $pages,
        ], false );

        return [ 'ok'=>true, 'count'=>count($cores), 'error'=>null ];
    }

    /**
     * کشِ همه‌ی کانال‌های قفل رو به‌روز می‌کنه (برای cron و دکمه‌ی دستی).
     */
    public static function refresh_all_caches(): array {
        $channels = class_exists('GRB_ChannelLock') ? GRB_ChannelLock::get_channels() : [];
        $done = 0; $total = 0; $errors = [];
        foreach ( $channels as $ch ) {
            $r = self::refresh_members_cache( $ch['username'] );
            if ( ! empty($r['ok']) ) { $done++; $total += (int)$r['count']; }
            else { $errors[] = $ch['username'] . ': ' . ( $r['error'] ?? '?' ); }
        }
        update_option( 'grb_rubino_member_cache_meta', [
            'time'     => time(),
            'channels' => $done,
            'count'    => $total,
        ], false );
        return [ 'ok'=>$done>0, 'channels'=>$done, 'count'=>$total, 'errors'=>$errors ];
    }

    private static function collect_cores( array $data, array &$cores ): void {
        $members = $data['in_chat_members'] ?? $data['members'] ?? $data['admins'] ?? [];
        if ( ! is_array($members) ) return;
        foreach ( $members as $m ) {
            if ( ! is_array($m) ) continue;
            $mg = (string)( $m['member_guid'] ?? $m['object_guid'] ?? $m['user_guid'] ?? '' );
            if ( strlen($mg) >= 8 ) {
                $core = substr($mg, 0, 8);
                $name = self::extract_member_name( $m );
                // نام را نگه‌دار؛ اگر نامی نبود، حداقل عضویت ثبت شود (مقدار خالی)
                if ( $name !== '' || ! array_key_exists($core, $cores) ) {
                    $cores[ $core ] = $name;
                }
            }
        }
    }

    /**
     * نام نمایشیِ یک عضو را از آبجکت member استخراج می‌کند (هر فرمتی که باشد).
     * اولویت: first_name + last_name → name/title → @username.
     */
    private static function extract_member_name( array $m ): string {
        // گاهی اطلاعات کاربر داخل یک کلیدِ تو‌در‌تو است
        foreach ( ['user','abs_user','object','member','user_info','member_object'] as $wrap ) {
            if ( isset($m[$wrap]) && is_array($m[$wrap]) ) {
                $inner = self::extract_member_name( $m[$wrap] );
                if ( $inner !== '' ) return $inner;
            }
        }
        $first = trim( (string)( $m['first_name'] ?? '' ) );
        $last  = trim( (string)( $m['last_name']  ?? '' ) );
        $full  = trim( $first . ' ' . $last );
        if ( $full !== '' ) return $full;

        foreach ( ['name','title','member_name'] as $k ) {
            $v = trim( (string)( $m[$k] ?? '' ) );
            if ( $v !== '' ) return $v;
        }
        $u = trim( (string)( $m['username'] ?? '' ) );
        if ( $u !== '' ) return '@' . ltrim( $u, '@' );

        return '';
    }

    public static function get_member_cache_meta(): array {
        return (array) get_option( 'grb_rubino_member_cache_meta', [] );
    }

    /**
     * یوزرنیمِ (@username) کاربر را از داخل آبجکتِ عضو استخراج می‌کند (با جستجوی کلیدهای تو‌در‌تو).
     * اگر یوزرنیم نداشته باشد، رشته‌ی خالی برمی‌گرداند.
     */
    private static function extract_member_username( array $m ): string {
        foreach ( ['user','abs_user','object','member','user_info','member_object'] as $wrap ) {
            if ( isset($m[$wrap]) && is_array($m[$wrap]) ) {
                $inner = self::extract_member_username( $m[$wrap] );
                if ( $inner !== '' ) return $inner;
            }
        }
        foreach ( ['username','user_name'] as $k ) {
            $v = trim( (string)( $m[$k] ?? '' ) );
            if ( $v !== '' ) return '@' . ltrim( $v, '@' );
        }
        return '';
    }

    /**
     * در یک پاسخِ اعضا (عادی یا ادمین) دنبال کاربر می‌گرده و خودِ آبجکتِ عضو را برمی‌گرداند.
     * تطبیق بر اساس ۸ کاراکترِ اولِ guid (بخش پایدار) چون bot و messenger دنباله‌ی متفاوت دارن.
     * @return array|null آبجکتِ عضو در صورت پیدا شدن، وگرنه null.
     */
    private static function find_member_in_members( array $data, string $user_guid, string $user_core ): ?array {
        $members = $data['in_chat_members'] ?? $data['members'] ?? $data['admins'] ?? [];
        if ( ! is_array($members) ) return null;
        foreach ( $members as $m ) {
            if ( ! is_array($m) ) continue;
            $mg = (string)( $m['member_guid'] ?? $m['object_guid'] ?? $m['user_guid'] ?? '' );
            if ( $mg === '' ) continue;
            if ( $mg === $user_guid || ( strlen($mg) >= 8 && substr($mg, 0, 8) === $user_core ) ) {
                return $m;
            }
        }
        return null;
    }

    public static function is_member( string $user_guid, string $channel ): array {
        if ( ! self::is_logged_in() ) {
            return [ 'ok'=>false, 'is_member'=>false, 'error'=>'توکن روبینو نیست' ];
        }
        if ( ! $user_guid ) {
            return [ 'ok'=>false, 'is_member'=>false, 'error'=>'guid کاربر در دسترس نیست' ];
        }

        $channel_guid = $channel;
        if ( strpos($channel, 'c0') !== 0 ) {
            $channel_guid = self::get_channel_guid( $channel );
        }
        if ( ! $channel_guid ) {
            return [ 'ok'=>false, 'is_member'=>false, 'error'=>'guid کانال پیدا نشد' ];
        }

        // ⚠️ کشف مهم: guid کاربر در Bot API با guid همون کاربر در messenger فرق داره؛
        // فقط ۸ کاراکترِ اول (پیشوند + شناسه‌ی پایه) مشترکه، دنباله‌ی hex متفاوته.
        // پس تطبیق رو بر اساس همون بخش پایدار انجام می‌دیم.
        $user_core = strlen($user_guid) >= 8 ? substr($user_guid, 0, 8) : $user_guid;

        // ۰) اول کشِ محلیِ کاملِ اعضا (per-channel) — سریع و کامل برای اعضای قدیمی
        $ck    = md5( $channel_guid );
        $cores = get_option( 'grb_rubino_mcores_' . $ck, [] );
        if ( is_array($cores) && isset($cores[$user_core]) ) {
            $cn = is_string($cores[$user_core]) ? $cores[$user_core] : '';
            return [ 'ok'=>true, 'is_member'=>true, 'name'=>$cn, 'error'=>null ];
        }

        // ۱) لیست ادمین‌ها (کوتاهه و سازنده/ادمینِ قدیمی اینجاست)
        $adm = self::messenger_request( 'getChannelAdminMembers', [
            'channel_guid' => $channel_guid,
            'start_id'     => null,
        ]);
        if ( ! empty($adm['ok']) ) {
            $hit = self::find_member_in_members( $adm['data'] ?? [], $user_guid, $user_core );
            if ( $hit !== null ) {
                return [ 'ok'=>true, 'is_member'=>true, 'name'=>self::extract_member_name($hit), 'error'=>null ];
            }
        }

        // ۲) چند صفحه‌ی اولِ اعضای عادی (اعضای جدید که شاید هنوز کش نشدن)
        $start_id = null;
        $checked  = 0;
        do {
            // مطابق rubpy: هر سه فیلد همیشه فرستاده می‌شن (search_text/start_id می‌تونن null باشن)
            $input = [
                'channel_guid' => $channel_guid,
                'search_text'  => null,
                'start_id'     => $start_id,
            ];
            $res = self::messenger_request( 'getChannelAllMembers', $input );

            if ( empty($res['ok']) ) {
                return [ 'ok'=>false, 'is_member'=>false, 'name'=>'', 'error'=>$res['error'] ?? 'خطا در گرفتن اعضا' ];
            }

            $data = $res['data'] ?? [];
            $hit  = self::find_member_in_members( $data, $user_guid, $user_core );
            if ( $hit !== null ) {
                return [ 'ok'=>true, 'is_member'=>true, 'name'=>self::extract_member_name($hit), 'error'=>null ];
            }

            $start_id = $data['next_start_id'] ?? null;
            $checked++;
        } while ( $start_id && $checked < 20 );

        return [ 'ok'=>true, 'is_member'=>false, 'name'=>'', 'error'=>null ];
    }

    /**
     * نامِ یک عضوِ گروه را از طریقِ سلف پیدا می‌کند — مخصوصِ مدیریتِ گروه.
     *
     * نکته‌ی کلیدی: شناسه‌ی کاربر در Bot API (sender_id) با شناسه‌ی همان کاربر در
     * API مسنجر فرق دارد و فقط ۸ کاراکترِ اول مشترک است. پس getUserInfo مستقیم با
     * sender_id جواب نمی‌دهد. راهِ درست: فهرست‌کردنِ اعضای گروه (که سلف عضوِ آن است)
     * و تطبیقِ ۸ کاراکترِ اولِ شناسه. نامِ هر عضو از خودِ همان لیست خوانده می‌شود.
     *
     * یک «نقشهٔ اعضا» (core ۸‌کاراکتری → نام) ساخته و کوتاه‌مدت کش می‌شود تا روی هر
     * پیام، کلِ گروه دوباره فهرست نشود.
     *
     * نیازمندی: اکانتِ سلف باید لاگین و «عضوِ همان گروه» باشد (عضوِ ساده کافی است).
     *
     * @return string نام/آیدی یا '' اگر پیدا نشد.
     */
    public static function resolve_user_name_direct( string $user_guid, string $group_guid = '' ): string {
        $m = self::lookup_group_member( $group_guid, $user_guid );
        return $m ? (string) ( $m['name'] ?? '' ) : '';
    }

    /** شناسه‌ی «مسنجرِ» یک عضو را از روی شناسه‌ی Bot API برمی‌گرداند (برای منشن). */
    public static function resolve_user_messenger_guid( string $botapi_group_guid, string $user_guid ): string {
        $m = self::lookup_group_member( $botapi_group_guid, $user_guid );
        return $m ? (string) ( $m['guid'] ?? '' ) : '';
    }

    /**
     * یک عضوِ گروه را پیدا می‌کند و ['name'=>.., 'guid'=>..] برمی‌گرداند (یا null).
     * guid همان شناسه‌ی مسنجرِ کاربر است (برای منشن لازم است). نتیجه کش می‌شود.
     */
    private static function lookup_group_member( string $botapi_group_guid, string $user_guid ) {
        if ( ! self::is_logged_in() || $user_guid === '' ) return null;
        if ( $botapi_group_guid === '' || strpos( $botapi_group_guid, 'g0' ) !== 0 ) return null;

        $mg_group = self::resolve_messenger_group_guid( $botapi_group_guid );
        if ( $mg_group === '' ) return null;

        $user_core = strlen( $user_guid ) >= 8 ? substr( $user_guid, 0, 8 ) : $user_guid;

        $ck  = 'grb_gmcores_' . substr( md5( $mg_group ), 0, 18 );
        $map = get_transient( $ck );
        if ( ! is_array( $map ) ) $map = [];
        if ( array_key_exists( $user_core, $map ) ) {
            $v = $map[ $user_core ];
            return is_array( $v ) ? $v : [ 'name' => (string) $v, 'guid' => '' ];
        }

        $adm = self::messenger_request( 'getGroupAdminMembers', [ 'group_guid' => $mg_group, 'start_id' => null ] );
        if ( ! empty( $adm['ok'] ) ) {
            self::harvest_members_into_map( $adm['data'] ?? [], $map );
        }
        if ( ! array_key_exists( $user_core, $map ) ) {
            $start_id = null;
            $pages    = 0;
            do {
                $res = self::messenger_request( 'getGroupAllMembers', [
                    'group_guid'  => $mg_group,
                    'search_text' => null,
                    'start_id'    => $start_id,
                ] );
                if ( empty( $res['ok'] ) ) break;
                $d = $res['data'] ?? [];
                self::harvest_members_into_map( $d, $map );
                if ( array_key_exists( $user_core, $map ) ) break;
                $start_id = $d['next_start_id'] ?? null;
                $pages++;
            } while ( $start_id && $pages < 20 );
        }

        set_transient( $ck, $map, ! empty( $map ) ? 15 * MINUTE_IN_SECONDS : 2 * MINUTE_IN_SECONDS );

        return array_key_exists( $user_core, $map ) ? $map[ $user_core ] : null;
    }

    /** طولِ یک رشته بر حسبِ واحدهای UTF-16 (مطابقِ آفست‌های روبیکا). */
    private static function utf16len( string $s ): int {
        $u = @mb_convert_encoding( $s, 'UTF-16LE', 'UTF-8' );
        return $u === false ? mb_strlen( $s ) : (int) ( strlen( $u ) / 2 );
    }

    /**
     * ارسالِ پیام به گروه از طرفِ سلف با «منشنِ» یک کاربر روی بازه‌ی $word.
     * چون از یک اکانتِ واقعی می‌رود، روبیکا منشن را کلیک‌پذیر (با باز شدنِ پروفایل)
     * رندر می‌کند — برخلافِ رباتِ Bot API.
     *
     * @return array{ok:bool,message_id:string,error:?string}
     */
    public static function send_group_mention( string $botapi_group_guid, string $user_guid, string $pre, string $word, string $post ): array {
        if ( ! self::is_logged_in() ) return [ 'ok'=>false, 'message_id'=>'', 'error'=>'سلف لاگین نیست' ];
        $mg_group = self::resolve_messenger_group_guid( $botapi_group_guid );
        if ( $mg_group === '' ) return [ 'ok'=>false, 'message_id'=>'', 'error'=>'گروه در لیستِ چت‌های سلف نیست' ];

        $u_guid = self::resolve_user_messenger_guid( $botapi_group_guid, $user_guid );

        $text  = $pre . $word . $post;
        $parts = [];
        if ( $u_guid !== '' ) {
            $parts[] = [
                'type'                      => 'MentionText',
                'from_index'                => self::utf16len( $pre ),
                'length'                    => self::utf16len( $word ),
                'mention_text_object_guid'  => $u_guid,
                'mention_text_object_type'  => 'User',
            ];
        }

        try { $rnd = (string) random_int( 100000000000, 999999999999 ); }
        catch ( \Exception $e ) { $rnd = (string) mt_rand( 100000000, 999999999 ); }

        $input = [ 'object_guid' => $mg_group, 'rnd' => $rnd, 'text' => $text ];
        if ( $parts ) $input['metadata'] = [ 'meta_data_parts' => $parts ];

        $res = self::messenger_request( 'sendMessage', $input );
        $mid = '';
        if ( ! empty( $res['ok'] ) && is_array( $res['data'] ?? null ) ) {
            $d   = $res['data'];
            $mid = (string) (
                $d['message_update']['message_id']
                ?? $d['message_id']
                ?? ( $d['message']['message_id'] ?? '' )
            );
        }
        return [ 'ok'=>! empty( $res['ok'] ), 'message_id'=>$mid, 'error'=>$res['error'] ?? null ];
    }

    /** حذفِ یک پیام در گروه از طرفِ سلف (برای حذفِ خودکارِ اخطار). */
    public static function delete_group_message( string $botapi_group_guid, string $message_id ): void {
        if ( ! self::is_logged_in() || $message_id === '' ) return;
        $mg_group = self::resolve_messenger_group_guid( $botapi_group_guid );
        if ( $mg_group === '' ) return;
        self::messenger_request( 'deleteMessages', [
            'object_guid' => $mg_group,
            'message_ids' => [ $message_id ],
            'type'        => 'Global',
        ] );
    }

    /**
     * شناسه‌ی «مسنجرِ» یک گروه را از روی شناسه‌ی «Bot API» آن پیدا می‌کند.
     * چون این دو فرق دارند و فقط ۸ کاراکترِ اول مشترک است، لیستِ چت‌های سلف
     * (getChats) را می‌گردد و گروهی را که ۸ کاراکترِ اولش یکی است برمی‌گرداند.
     * نتیجه برای دفعاتِ بعد ذخیره می‌شود.
     */
    public static function resolve_messenger_group_guid( string $botapi_group_guid ): string {
        if ( strpos( $botapi_group_guid, 'g0' ) !== 0 ) return '';
        $core = substr( $botapi_group_guid, 0, 8 );

        $map = (array) get_option( 'grb_group_guid_map', [] );
        if ( isset( $map[ $core ] ) && is_string( $map[ $core ] ) && $map[ $core ] !== '' ) {
            return $map[ $core ];
        }
        if ( ! self::is_logged_in() ) return '';

        $start = null;
        $pages = 0;
        $found = '';
        do {
            $res = self::messenger_request( 'getChats', [ 'start_id' => $start ] );
            if ( empty( $res['ok'] ) ) break;
            $d     = $res['data'] ?? [];
            $chats = $d['chats'] ?? [];
            if ( is_array( $chats ) ) {
                foreach ( $chats as $c ) {
                    if ( ! is_array( $c ) ) continue;
                    $g = (string) ( $c['object_guid'] ?? ( $c['abs_object']['object_guid'] ?? '' ) );
                    if ( $g !== '' && strpos( $g, 'g0' ) === 0 && substr( $g, 0, 8 ) === $core ) {
                        $found = $g;
                        break 2;
                    }
                }
            }
            $start = $d['next_start_id'] ?? null;
            $pages++;
        } while ( $start && $pages < 15 );

        if ( $found !== '' ) {
            $map[ $core ] = $found;
            update_option( 'grb_group_guid_map', $map, false );
        }
        return $found;
    }

    /** اعضای یک پاسخِ گروه را به نقشهٔ core→name اضافه می‌کند. */
    private static function harvest_members_into_map( array $data, array &$map ): void {
        $members = $data['in_chat_members'] ?? $data['members'] ?? $data['admins'] ?? [];
        if ( ! is_array( $members ) ) return;
        foreach ( $members as $m ) {
            if ( ! is_array( $m ) ) continue;
            $mg = (string) ( $m['member_guid'] ?? $m['object_guid'] ?? $m['user_guid'] ?? '' );
            if ( $mg === '' || strlen( $mg ) < 8 ) continue;
            $core = substr( $mg, 0, 8 );
            if ( ! array_key_exists( $core, $map ) ) {
                $map[ $core ] = [ 'name' => self::extract_member_name( $m ), 'guid' => $mg ];
            }
        }
    }

    /** گزارشِ تشخیصیِ حلِ نام برای یک عضوِ گروه (برای دستورِ «تست نام»). */
    public static function debug_group_name( string $group_guid, string $user_guid ): string {
        $out  = "🔍 تشخیصِ نام\n━━━━━━━━━━━━━━\n";
        $out .= "سلف لاگین: " . ( self::is_logged_in() ? 'بله ✅' : 'خیر ❌' ) . "\n";
        $out .= "گروه(Bot API): {$group_guid}\nکاربر: {$user_guid}\n";
        if ( ! self::is_logged_in() ) { return $out . "→ باید اکانتِ سلف را لاگین کنی."; }

        // مرحله ۱: یافتنِ شناسه‌ی مسنجرِ گروه از لیستِ چت‌های سلف
        $chats = self::messenger_request( 'getChats', [ 'start_id' => null ] );
        $chats_cnt = 0;
        if ( ! empty( $chats['ok'] ) ) {
            $cd = $chats['data'] ?? [];
            $chats_cnt = is_array( $cd['chats'] ?? null ) ? count( $cd['chats'] ) : 0;
        }
        $out .= "getChats ok=" . ( ! empty( $chats['ok'] ) ? '1' : '0' ) . " | چت‌ها: {$chats_cnt}\n";

        delete_option( 'grb_group_guid_map' ); // تازه‌سازیِ نگاشت برای تست
        $mg_group = self::resolve_messenger_group_guid( $group_guid );
        $out .= "شناسه‌ی مسنجرِ گروه: " . ( $mg_group !== '' ? $mg_group : '«پیدا نشد» ❌' ) . "\n━━━━━━━━━━━━━━\n";

        if ( $mg_group === '' ) {
            $out .= "→ سلف این گروه را در لیستِ چت‌هایش پیدا نکرد. مطمئن شو سلف عضوِ همین گروه است و اخیراً در گروه پیامی رد و بدل شده.";
            return $out;
        }

        // مرحله ۲: گرفتنِ اعضا با شناسه‌ی مسنجر
        $core = strlen( $user_guid ) >= 8 ? substr( $user_guid, 0, 8 ) : $user_guid;
        $all  = self::messenger_request( 'getGroupAllMembers', [ 'group_guid' => $mg_group, 'search_text' => null, 'start_id' => null ] );
        $cnt  = 0;
        if ( ! empty( $all['ok'] ) ) {
            $d = $all['data'] ?? [];
            $members = $d['in_chat_members'] ?? $d['members'] ?? [];
            $cnt = is_array( $members ) ? count( $members ) : 0;
        }
        $out .= "getGroupAllMembers ok=" . ( ! empty( $all['ok'] ) ? '1' : '0' )
              . " | اعضای صفحه: {$cnt}"
              . ( ! empty( $all['error'] ) ? " | {$all['error']}" : '' ) . "\n";

        delete_transient( 'grb_gmcores_' . substr( md5( $mg_group ), 0, 18 ) );
        $name = self::resolve_user_name_direct( $user_guid, $group_guid );
        $out .= "━━━━━━━━━━━━━━\nنامِ حل‌شده: «{$name}»";
        return $out;
    }

    /**
     * نامِ واقعیِ کاربر را با جستجوی «زنده»ی لیست اعضا پیدا می‌کند (کش را دور می‌زند).
     * فقط وقتی صدا زده می‌شود که نام را نداریم؛ نتیجه باید توسط فراخوان ذخیره شود
     * تا این جستجوی سنگین تکرار نشود.
     *
     * @param string $user_guid همان sender_id کاربر
     * @param string $channel   خالی = همه‌ی کانال‌های قفل امتحان می‌شوند
     * @return string نام یا رشته‌ی خالی
     */
    public static function resolve_user_name( string $user_guid, string $channel = '' ): string {
        if ( ! self::is_logged_in() || $user_guid === '' ) return '';

        $channels = [];
        if ( $channel !== '' ) {
            $channels[] = $channel;
        } elseif ( class_exists('GRB_ChannelLock') ) {
            foreach ( GRB_ChannelLock::get_channels() as $ch ) {
                if ( ! empty($ch['username']) ) $channels[] = $ch['username'];
            }
        }
        if ( empty($channels) ) return '';

        $user_core = strlen($user_guid) >= 8 ? substr($user_guid, 0, 8) : $user_guid;
        $logged    = false;

        foreach ( $channels as $chan ) {
            $cg = ( strpos($chan, 'c0') === 0 ) ? $chan : self::get_channel_guid( $chan );
            if ( ! $cg ) continue;

            // ادمین‌ها (سریع)
            $adm = self::messenger_request( 'getChannelAdminMembers', [ 'channel_guid'=>$cg, 'start_id'=>null ] );
            if ( ! empty($adm['ok']) ) {
                $hit = self::find_member_in_members( $adm['data'] ?? [], $user_guid, $user_core );
                if ( $hit !== null ) {
                    if ( ! $logged ) { self::log_member_sample( $hit ); $logged = true; }
                    $n = self::extract_member_name( $hit );
                    if ( $n !== '' ) return $n;
                }
            }

            // اعضای عادی (صفحه‌بندی)
            $start_id = null; $pages = 0;
            do {
                $res = self::messenger_request( 'getChannelAllMembers', [
                    'channel_guid' => $cg,
                    'search_text'  => null,
                    'start_id'     => $start_id,
                ]);
                if ( empty($res['ok']) ) break;
                $data = $res['data'] ?? [];
                $hit  = self::find_member_in_members( $data, $user_guid, $user_core );
                if ( $hit !== null ) {
                    if ( ! $logged ) { self::log_member_sample( $hit ); $logged = true; }
                    $n = self::extract_member_name( $hit );
                    if ( $n !== '' ) return $n;
                }
                $start_id = $data['next_start_id'] ?? null;
                $pages++;
            } while ( $start_id && $pages < 20 );
        }

        return '';
    }

    /**
     * یوزرنیمِ (@username) کاربر را با جستجوی لیست اعضای کانال‌های قفل پیدا می‌کند
     * (از طریق همان «سلف»/روبینوی متصل). اگر کاربر یوزرنیم نداشته باشد یا عضو نباشد،
     * رشته‌ی خالی برمی‌گرداند. منطقش مشابه resolve_user_name است ولی فیلد username را می‌گیرد.
     *
     * @param string $user_guid همان sender_id / guid کاربر
     * @param string $channel   خالی = همه‌ی کانال‌های قفل امتحان می‌شوند
     * @return string مثل «@hamzeh_hooti» یا رشته‌ی خالی
     */
    public static function resolve_username( string $user_guid, string $channel = '' ): string {
        if ( ! self::is_logged_in() || $user_guid === '' ) {
            self::save_uname_debug( "سلف لاگین نیست یا guid خالیه (logged_in=" . ( self::is_logged_in() ? '1' : '0' ) . ")" );
            return '';
        }

        $dbg    = "guid ورودی: {$user_guid}\n";
        $result = '';

        // روش ۱: getUserInfo مستقیم — اگه guid از نوع messenger باشه (sender_id که با u0 شروع می‌شه) مستقیم جواب می‌ده
        $info = self::messenger_request( 'getUserInfo', [ 'user_guid' => $user_guid ] );
        $dbg .= "getUserInfo(مستقیم) ok=" . ( ! empty($info['ok']) ? '1' : '0' ) . "\n";
        $dbg .= "پاسخ getUserInfo:\n" . mb_substr( (string)( $info['raw'] ?? '' ), 0, 1000 ) . "\n";
        if ( ! empty($info['ok']) && is_array($info['data'] ?? null) ) {
            $u = self::extract_member_username( $info['data'] );
            if ( $u === '' ) $u = self::deep_find_username( $info['data'] );
            if ( $u !== '' ) { $result = $u; $dbg .= "یوزرنیم (مستقیم): {$u}\n"; }
        }

        // روش ۲: اگه نشد، کاربر را در کانال پیدا کن و با guidِ درستِ messengerِ آن، دوباره getUserInfo بزن
        if ( $result === '' ) {
            $member = self::find_member_object( $user_guid, $channel );
            if ( is_array($member) ) {
                $mg = (string)( $member['member_guid'] ?? $member['object_guid'] ?? $member['user_guid'] ?? '' );
                $dbg .= "✓ عضو در کانال پیدا شد | کلیدها: " . implode( ',', array_keys($member) ) . " | guid: {$mg}\n";

                $u = self::extract_member_username( $member );
                if ( $u === '' ) $u = self::deep_find_username( $member );
                if ( $u !== '' ) {
                    $result = $u; $dbg .= "یوزرنیم داخل آبجکت عضو: {$u}\n";
                } elseif ( $mg !== '' && $mg !== $user_guid ) {
                    $info2 = self::messenger_request( 'getUserInfo', [ 'user_guid' => $mg ] );
                    $dbg  .= "getUserInfo(عضو) ok=" . ( ! empty($info2['ok']) ? '1' : '0' ) . "\n";
                    $dbg  .= "پاسخ:\n" . mb_substr( (string)( $info2['raw'] ?? '' ), 0, 1000 ) . "\n";
                    if ( ! empty($info2['ok']) && is_array($info2['data'] ?? null) ) {
                        $u = self::extract_member_username( $info2['data'] );
                        if ( $u === '' ) $u = self::deep_find_username( $info2['data'] );
                        if ( $u !== '' ) { $result = $u; $dbg .= "یوزرنیم (عضو): {$u}\n"; }
                    }
                }
            } else {
                $dbg .= "✗ عضو در لیست کانال پیدا نشد\n";
            }
        }

        $dbg .= "نتیجه‌ی نهایی: " . ( $result !== '' ? $result : '(خالی ⇒ بدون آیدی)' );
        self::save_uname_debug( $dbg );
        return $result;
    }

    /** آخرین تشخیصِ یوزرنیم را برای نمایش در پنل ادمین ذخیره می‌کند. */
    private static function save_uname_debug( string $dbg ): void {
        update_option( 'grb_uname_last_debug', '[' . wp_date('H:i:s') . "]\n" . $dbg );
    }

    /** کاربر را در لیست اعضای کانال‌های قفل پیدا کرده و آبجکتِ عضو را برمی‌گرداند (یا null). */
    private static function find_member_object( string $user_guid, string $channel = '' ): ?array {
        $channels = [];
        if ( $channel !== '' ) {
            $channels[] = $channel;
        } elseif ( class_exists('GRB_ChannelLock') ) {
            foreach ( GRB_ChannelLock::get_channels() as $ch ) {
                if ( ! empty($ch['username']) ) $channels[] = $ch['username'];
            }
        }
        if ( empty($channels) ) return null;

        $user_core = strlen($user_guid) >= 8 ? substr($user_guid, 0, 8) : $user_guid;

        foreach ( $channels as $chan ) {
            $cg = ( strpos($chan, 'c0') === 0 ) ? $chan : self::get_channel_guid( $chan );
            if ( ! $cg ) continue;

            $adm = self::messenger_request( 'getChannelAdminMembers', [ 'channel_guid'=>$cg, 'start_id'=>null ] );
            if ( ! empty($adm['ok']) ) {
                $hit = self::find_member_in_members( $adm['data'] ?? [], $user_guid, $user_core );
                if ( $hit !== null ) return $hit;
            }

            $start_id = null; $pages = 0;
            do {
                $res = self::messenger_request( 'getChannelAllMembers', [
                    'channel_guid' => $cg,
                    'search_text'  => null,
                    'start_id'     => $start_id,
                ]);
                if ( empty($res['ok']) ) break;
                $data = $res['data'] ?? [];
                $hit  = self::find_member_in_members( $data, $user_guid, $user_core );
                if ( $hit !== null ) return $hit;
                $start_id = $data['next_start_id'] ?? null;
                $pages++;
            } while ( $start_id && $pages < 20 );
        }
        return null;
    }

    /** با guidِ معتبرِ messenger، یوزرنیم را از getUserInfo می‌گیرد. */
    private static function username_via_userinfo( string $messenger_guid ): string {
        if ( $messenger_guid === '' ) return '';
        $info = self::messenger_request( 'getUserInfo', [ 'user_guid' => $messenger_guid ] );
        if ( class_exists('GRB_Database') ) {
            GRB_Database::log( null, 'out', 'uname_userinfo', [
                'ok'  => ! empty($info['ok']),
                'dec' => mb_substr( (string)( $info['raw'] ?? '' ), 0, 900 ),
            ]);
        }
        if ( empty($info['ok']) || ! is_array($info['data'] ?? null) ) return '';
        $u = self::extract_member_username( $info['data'] );
        if ( $u === '' ) $u = self::deep_find_username( $info['data'] );
        return $u;
    }

    /** جستجوی عمیق و بازگشتیِ هر کلیدی به‌نامِ username/user_name در یک ساختار. */
    private static function deep_find_username( $data ): string {
        if ( ! is_array($data) ) return '';
        foreach ( $data as $k => $v ) {
            if ( is_string($v) && $v !== '' && in_array( strtolower((string)$k), ['username','user_name'], true ) ) {
                return '@' . ltrim( $v, '@' );
            }
        }
        foreach ( $data as $v ) {
            if ( is_array($v) ) {
                $r = self::deep_find_username( $v );
                if ( $r !== '' ) return $r;
            }
        }
        return '';
    }


    /**
     * یک‌بار ساختارِ آبجکتِ عضوِ پیداشده را لاگ می‌کند — برای عیب‌یابیِ نامِ اعضا
     * (وقتی نام در کلیدهای پیش‌فرض نباشد، از روی این لاگ کلیدِ درست پیدا می‌شود).
     */
    private static function log_member_sample( array $m ): void {
        if ( ! class_exists('GRB_Database') ) return;
        GRB_Database::log( null, 'in', 'member_obj_sample', [
            'keys'   => array_keys( $m ),
            'sample' => mb_substr( (string) wp_json_encode( $m, JSON_UNESCAPED_UNICODE ), 0, 700 ),
        ]);
    }

    /**
     * تست اتصال به سرور messenger و درستیِ توکن.
     * getObjectByUsername رو روی کانال صدا می‌زنه و نتیجه‌ی خام رو برمی‌گردونه،
     * هم با auth خام و هم با decode_auth، تا معلوم شه مشکل از «شبکه» است یا «توکن».
     */
    public static function debug_check( string $channel ): array {
        $username = self::extract_username( $channel );
        $auth     = self::get_auth();

        $out = [
            'username'     => $username,
            'auth_len'     => strlen( $auth ),
            'has_priv_key' => self::has_valid_private_key(),
            'logged_in'    => self::is_logged_in(),
        ];

        if ( $auth === '' ) {
            $out['error'] = 'توکن روبینو خالی است (اول در همین صفحه وصل شو)';
            return $out;
        }

        // تست ۱: متد ساده با پروفایل PWA (پیش‌فرض فعلی)
        $t1 = self::messenger_request( 'getMySessions', [] );
        $out['test_PWA'] = [
            'ok'     => (bool) $t1['ok'],
            'error'  => $t1['error'],
            'sample' => mb_substr( (string)( $t1['raw'] ?? '' ), 0, 180 ),
        ];

        // تست ۲: همون متد با پروفایل Android (چون توکن از اپ اندروید گرفته شده)
        $android = [
            'app_name'    => 'Main',
            'app_version' => 'MA_3.8.1',
            'platform'    => 'Android',
            'package'     => 'app.rbmain.a',
            'lang_code'   => 'fa',
        ];
        $t2 = self::messenger_request( 'getMySessions', [], null, $android );
        $out['test_Android'] = [
            'ok'     => (bool) $t2['ok'],
            'error'  => $t2['error'],
            'sample' => mb_substr( (string)( $t2['raw'] ?? '' ), 0, 180 ),
        ];

        // هر پروفایلی که جواب داد رو به‌صورت پیش‌فرض ذخیره کن
        if ( ! empty($t1['ok']) ) {
            update_option( 'grb_rubino_platform', 'pwa' );
        } elseif ( ! empty($t2['ok']) ) {
            update_option( 'grb_rubino_platform', 'android' );
        }

        // تست ۳: متد هدف (با همون پروفایلی که کار کرد، اول Android بعد PWA)
        if ( $username !== '' ) {
            $prof = ! empty($t2['ok']) ? $android : null;
            $t3 = self::messenger_request( 'getObjectByUsername', [ 'username' => $username ], null, $prof );
            $guid = '';
            if ( ! empty($t3['ok']) ) {
                $d = $t3['data'] ?? [];
                $guid = (string)( $d['channel']['channel_guid'] ?? $d['object']['object_guid'] ?? $d['object_guid'] ?? '' );
            }
            $out['test_getObjectByUsername'] = [
                'ok'           => (bool) $t3['ok'],
                'error'        => $t3['error'],
                'channel_guid' => $guid,
                'sample'       => mb_substr( (string)( $t3['raw'] ?? '' ), 0, 300 ),
            ];

            // تست ۴: گرفتن اعضای کانال — ببینیم چند نفر و با چه فرمتی برمی‌گرده
            if ( $guid !== '' ) {
                $mem = self::messenger_request( 'getChannelAllMembers', [
                    'channel_guid' => $guid,
                    'search_text'  => null,
                    'start_id'     => null,
                ]);
                $list  = [];
                if ( ! empty($mem['ok']) ) {
                    $md   = $mem['data'] ?? [];
                    $list = $md['in_chat_members'] ?? $md['members'] ?? [];
                }
                $guids = [];
                $names = [];
                foreach ( array_slice( (array)$list, 0, 12 ) as $m ) {
                    if ( ! is_array($m) ) continue;
                    $guids[] = (string)( $m['member_guid'] ?? $m['object_guid'] ?? $m['user_guid'] ?? '?' );
                    $names[] = self::extract_member_name( $m );
                }
                $out['test_members'] = [
                    'ok'     => (bool) $mem['ok'],
                    'error'  => $mem['error'],
                    'count'  => is_array($list) ? count($list) : 0,
                    'guids'  => $guids,
                    'names'  => $names,
                    'sample' => mb_substr( (string)( $mem['raw'] ?? '' ), 0, 700 ),
                ];
            }
        }

        return $out;
    }

    /**
     * هسته‌ی ارسال درخواست به API روبینو.
     *
     * @param string $method   نام متد روبینو (مثل getPostByShareLink)
     * @param array  $input    داده‌ی ورودی متد
     * @param bool   $encrypted آیا بدنه رمز بشه (برای متدهای نیازمند auth)
     * @return array ['ok'=>bool, 'data'=>array|null, 'error'=>string|null, 'raw'=>string]
     */
    private static function request( string $method, array $input, bool $encrypted = true ): array {
        $auth = self::get_auth();

        // ─── ساختار درست برای api_version=0 ───
        // برخلاف نسخه‌ی ۶ که data_enc و رمزنگاری داره، نسخه‌ی ۰ داده‌ها رو
        // به‌صورت خام (plain) می‌فرسته: auth + client + data + method
        // (مرجع: کتابخانه rubpy، network.py، شاخه‌ی api_version == "0")
        $body = [
            'api_version' => self::API_VERSION,
            'auth'        => $auth,
            'client'      => [
                'app_name'    => self::APP_NAME,
                'app_version' => self::APP_VERSION,
                'platform'    => self::PLATFORM,
                'package'     => self::PACKAGE,
                'lang_code'   => self::LANG,
            ],
            'data'   => $input,
            'method' => $method,
        ];

        $json_body = wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

        $last_error = '';
        foreach ( self::$hosts as $host ) {
            $res = wp_remote_post( $host, [
                'timeout'   => 25,
                'sslverify' => true,
                'headers'   => [
                    'Content-Type' => 'application/json',
                    'Accept'       => 'application/json',
                    'Origin'       => 'https://web.rubika.ir',
                    'Referer'      => 'https://web.rubika.ir/',
                    'User-Agent'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                ],
                'body'      => $json_body,
            ]);

            if ( is_wp_error($res) ) {
                $last_error = $res->get_error_message();
                continue;
            }

            $code = wp_remote_retrieve_response_code($res);
            $raw  = wp_remote_retrieve_body($res);

            GRB_Database::log( null, 'out', 'rubino_'.$method, [
                'host' => $host,
                'http' => $code,
                'sent' => $body,
                'resp' => mb_substr( (string)$raw, 0, 4000 ),
            ]);

            if ( $code !== 200 ) {
                $last_error = "HTTP {$code}";
                continue;
            }

            $data = json_decode( $raw, true );
            if ( ! is_array($data) ) {
                $last_error = 'پاسخ JSON نامعتبر';
                continue;
            }

            $status = strtoupper( (string)( $data['status'] ?? '' ) );

            if ( $status === 'OK' ) {
                return [
                    'ok'    => true,
                    'data'  => $data['data'] ?? $data,
                    'error' => null,
                    'raw'   => $raw,
                ];
            }

            $err = $data['status_det'] ?? ( $status ?: 'پاسخ نامشخص' );
            return [
                'ok'    => false,
                'data'  => $data['data'] ?? null,
                'error' => (string) $err,
                'raw'   => $raw,
            ];
        }

        return [ 'ok'=>false, 'data'=>null, 'error'=>$last_error ?: 'هیچ سروری پاسخ نداد', 'raw'=>'' ];
    }

    // ─── لاگین (مرحله ۱): ارسال کد تأیید به موبایل ───────────────────────

    /**
     * @param string $phone شماره موبایل با فرمت 98912... یا 0912...
     * @return array ['ok'=>bool, 'tmp_session'=>string, 'error'=>string|null]
     */
    public static function send_code( string $phone ): array {
        $phone = self::normalize_phone( $phone );
        if ( ! $phone ) {
            return [ 'ok'=>false, 'error'=>'شماره موبایل نامعتبر است' ];
        }

        // یک auth موقتِ تصادفی (۳۲ حرف کوچک) برای این جلسه‌ی لاگین می‌سازیم.
        $tmp_auth = self::secret( 32 );

        // sendCode باید روی سرور messenger با api_version 6 و tmp_session بره
        $res = self::messenger_request( 'sendCode', [
            'phone_number' => $phone,
            'send_type'    => 'SMS',
            'pass_key'     => null,
        ], null, null, $tmp_auth );

        if ( ! $res['ok'] ) {
            return [ 'ok'=>false, 'error'=>$res['error'] ?? 'خطا در ارسال کد' ];
        }

        $data = $res['data'] ?? [];
        $hash = (string)( $data['phone_code_hash'] ?? '' );

        // auth موقت و phone_code_hash رو برای مرحله‌ی signIn نگه می‌داریم
        set_transient( 'grb_rubino_tmpauth_'.md5($phone), $tmp_auth, 5 * MINUTE_IN_SECONDS );
        if ( $hash ) {
            set_transient( 'grb_rubino_tmphash_'.md5($phone), $hash, 5 * MINUTE_IN_SECONDS );
        }

        return [ 'ok'=>true, 'tmp_session'=>$hash, 'error'=>null ];
    }

    // ─── لاگین (مرحله ۲): تأیید کد و گرفتن auth token ────────────────────

    public static function sign_in( string $phone, string $code ): array {
        $phone = self::normalize_phone( $phone );
        $code  = self::normalize_digits( trim($code) );
        if ( ! $phone || ! $code ) {
            return [ 'ok'=>false, 'error'=>'اطلاعات ناقص است' ];
        }

        $tmp_auth = (string) get_transient( 'grb_rubino_tmpauth_'.md5($phone) );
        $hash     = (string) get_transient( 'grb_rubino_tmphash_'.md5($phone) );
        if ( $tmp_auth === '' ) {
            return [ 'ok'=>false, 'error'=>'جلسه منقضی شده — دوباره کد را ارسال کنید' ];
        }

        // جفت کلید RSA می‌سازیم و public_key رو همراه signIn می‌فرستیم تا سرور
        // برای امضای درخواست‌های بعدی (messenger) اون رو ثبت کنه.
        list( $public_key, $private_key ) = self::create_keys();
        if ( $public_key === '' || $private_key === '' ) {
            return [ 'ok'=>false, 'error'=>'تولید کلید RSA ناموفق بود — openssl روی سرور فعال نیست' ];
        }

        $res = self::messenger_request( 'signIn', [
            'phone_number'    => $phone,
            'phone_code_hash' => $hash,
            'phone_code'      => $code,
            'public_key'      => $public_key,
        ], null, null, $tmp_auth );

        if ( ! $res['ok'] ) {
            return [ 'ok'=>false, 'error'=>$res['error'] ?? 'کد تأیید اشتباه است' ];
        }

        $data = $res['data'] ?? [];
        $auth_raw = (string)( $data['auth'] ?? '' );
        if ( ! $auth_raw ) {
            return [ 'ok'=>false, 'error'=>'توکن دریافت نشد — لاگ را بررسی کنید' ];
        }

        // auth برگشتی با RSA-OAEP رمز شده؛ با کلید خصوصی بازش می‌کنیم.
        $auth = self::rsa_oaep_decrypt( $private_key, $auth_raw );
        if ( $auth === '' ) $auth = $auth_raw;

        // ثبت در رجیستریِ چندحسابه + انتخاب به‌عنوان حساب فعال
        self::add_or_update_account( $phone, $auth, $private_key, 'pwa' );
        delete_transient( 'grb_rubino_tmpauth_'.md5($phone) );
        delete_transient( 'grb_rubino_tmphash_'.md5($phone) );

        // ثبت دستگاه (خطاش بحرانی نیست)
        self::register_device();

        return [ 'ok'=>true, 'auth'=>$auth, 'error'=>null ];
    }

    /**
     * ثبت دستگاه بعد از لاگین (مرجع: rubpy register_device، حالت مرورگر).
     * با api_version 6 و امضا فرستاده می‌شه.
     */
    private static function register_device(): array {
        $r = self::messenger_request( 'registerDevice', [
            'token'          => '',
            'lang_code'      => self::LANG,
            'token_type'     => 'Web',
            'app_version'    => 'PW_' . self::APP_VERSION,
            'system_version' => 'Windows 10',
            'device_model'   => 'Chrome 120',
            'device_hash'    => '2' . wp_rand( 100000, 999999 ),
        ]);
        GRB_Database::log( null, 'out', 'rubino_register_device', [ 'ok'=>$r['ok'], 'error'=>$r['error'] ?? null ] );
        return $r;
    }

    // ─── دانلود: گرفتن پست از روی share link ─────────────────────────────

    /**
     * یک share link روبینو رو می‌گیره و اطلاعات پست + لینک‌های مدیا برمی‌گردونه.
     *
     * نمونه share link:
     *   https://rubika.ir/post/XXXXXXXX
     *   https://rubino.page.link/XXXX
     *
     * @return array [
     *   'ok'    => bool,
     *   'type'  => 'Picture'|'Video'|'Multi',
     *   'caption'=> string,
     *   'media' => [ ['type'=>'image|video', 'url'=>'...', 'thumb'=>'...'], ... ],
     *   'error' => string|null,
     * ]
     */
    public static function get_post_by_share_link( string $share_link ): array {
        if ( ! self::is_logged_in() ) {
            return [ 'ok'=>false, 'error'=>'ربات به روبینو لاگین نشده است' ];
        }

        $share_link = trim( $share_link );
        $share_string = self::extract_share_string( $share_link );

        // مرجع rubpy: getPostByShareLink با share_string و profile_id (که می‌تونه null باشه)
        $res = self::request( 'getPostByShareLink', [
            'share_string' => $share_string,
            'profile_id'   => null,
        ], true );

        if ( ! $res['ok'] ) {
            return [ 'ok'=>false, 'error'=>$res['error'] ?? 'پست یافت نشد' ];
        }

        return self::parse_post( $res['data'] ?? [] );
    }

    /**
     * پاسخ getPostByShareLink رو به ساختار ساده‌ی مدیا تبدیل می‌کنه.
     * ساختار واقعی پاسخ ممکنه فرق کنه؛ این تابع چند مسیر متداول رو چک می‌کنه.
     */
    private static function parse_post( array $data ): array {
        $post = $data['post'] ?? $data['post_object'] ?? $data;

        $caption = (string)( $post['caption'] ?? '' );
        $media   = [];

        // پست چندتایی (اسلایدی) — فیلد is_multi_file و file_list
        $is_multi = ! empty($post['is_multi_file']);
        $file_list = $post['file_list'] ?? null;

        if ( $is_multi && is_array($file_list) && $file_list ) {
            foreach ( $file_list as $it ) {
                $m = self::extract_media_item( $it );
                if ( $m ) $media[] = $m;
            }
        }

        // اگه چندتایی نبود یا file_list خالی بود، خود پست رو به‌عنوان فایل تکی بگیر
        if ( ! $media ) {
            $m = self::extract_media_item( $post );
            if ( $m ) $media[] = $m;
        }

        if ( ! $media ) {
            return [ 'ok'=>false, 'error'=>'لینک مدیا در پاسخ پیدا نشد (ساختار پاسخ را در لاگ ببینید)' ];
        }

        $type = count($media) > 1 ? 'Multi' : ( $media[0]['type'] === 'video' ? 'Video' : 'Picture' );

        return [
            'ok'      => true,
            'type'    => $type,
            'caption' => $caption,
            'media'   => $media,
            'error'   => null,
        ];
    }

    /**
     * از یک آبجکت پست/فایل، نوع و URL مدیا رو در میاره.
     * فیلدهای واقعی روبینو:
     *   file_type        → 'Video' | 'Picture' | 'Gif'
     *   full_file_url    → لینک اصلی فایل (ویدیو یا عکس)
     *   full_thumbnail_url → عکس بندانگشتی
     */
    private static function extract_media_item( array $obj ): ?array {
        $file_type = (string)( $obj['file_type'] ?? '' );
        $is_video  = ( strcasecmp($file_type, 'Video') === 0 );

        // لینک اصلی فایل — اولویت با full_file_url
        $url = (string)(
            $obj['full_file_url']
            ?? $obj['file_url']
            ?? ''
        );

        // اگه full_file_url نبود، برای عکس از thumbnail/snapshot استفاده کن
        if ( ! $url ) {
            $url = (string)(
                $obj['full_thumbnail_url']
                ?? $obj['full_snapshot_url']
                ?? $obj['thumbnail_url']
                ?? ''
            );
            $is_video = false; // چون فقط عکس داریم
        }

        if ( ! $url ) return null;

        return [
            'type'  => $is_video ? 'video' : 'image',
            'url'   => $url,
            'thumb' => (string)( $obj['full_thumbnail_url'] ?? '' ),
        ];
    }

    /**
     * profile_id خودِ اکانت روبینو رو می‌گیره (و کش می‌کنه).
     * خیلی از متدهای روبینو به این به‌عنوان «بیننده» نیاز دارن.
     */
    public static function get_my_profile_id( bool $force = false ): string {
        if ( ! $force ) {
            $cached = get_transient( 'grb_rubino_my_profile_id' );
            if ( $cached ) return (string) $cached;
        }

        $pid = '';

        // روش اصلی: getProfileList → پروفایل‌های اکانت (نیازی به profile_id ندارد)
        $res = self::request( 'getProfileList', [ 'limit' => 10, 'sort' => 'FromMax' ], true );
        if ( ! empty($res['ok']) ) {
            $d    = $res['data'] ?? [];
            $list = $d['profiles'] ?? ( $d['profile_list'] ?? ( isset($d[0]) ? $d : [] ) );
            if ( is_array($list) && $list ) {
                // پروفایلِ پیش‌فرض را ترجیح بده
                foreach ( $list as $p ) {
                    if ( is_array($p) && ! empty($p['is_default']) && ! empty($p['id']) ) {
                        $pid = (string) $p['id'];
                        break;
                    }
                }
                if ( $pid === '' && ! empty($list[0]['id']) ) {
                    $pid = (string) $list[0]['id'];
                }
            }
        }

        // فالبک: getMyProfileInfo
        if ( $pid === '' ) {
            $res2 = self::request( 'getMyProfileInfo', [ 'profile_id' => null ], true );
            if ( ! empty($res2['ok']) ) {
                $data = $res2['data'] ?? [];
                $pid  = (string)(
                    $data['profile']['id']
                    ?? ( $data['profiles'][0]['id'] ?? '' )
                    ?? $data['profile_id']
                    ?? ''
                );
            }
        }

        if ( $pid !== '' ) {
            set_transient( 'grb_rubino_my_profile_id', $pid, WEEK_IN_SECONDS );
        } elseif ( $force ) {
            delete_transient( 'grb_rubino_my_profile_id' );
        }
        return $pid;
    }

    // ─── استوری ──────────────────────────────────────────────────────────

    /**
     * از روی یوزرنیم یا لینک پیج، profile_id رو پیدا می‌کنه.
     * مرجع: isExistUsername
     */
    public static function get_profile_id_by_username( string $username ): array {
        if ( ! self::is_logged_in() ) {
            return [ 'ok'=>false, 'error'=>'ربات به روبینو لاگین نشده است' ];
        }

        $username = self::extract_username( $username );
        if ( ! $username ) {
            return [ 'ok'=>false, 'error'=>'یوزرنیم نامعتبر است' ];
        }

        $res = self::request( 'isExistUsername', [
            'username' => $username,
        ], true );

        if ( ! $res['ok'] ) {
            return [ 'ok'=>false, 'error'=>$res['error'] ?? 'پیج یافت نشد' ];
        }

        $data = $res['data'] ?? [];
        // پاسخ ممکنه در کلیدهای مختلف باشه
        $profile_id = (string)(
            $data['profile_id']
            ?? $data['profile']['id']
            ?? $data['id']
            ?? ''
        );
        $exist = $data['exist']
            ?? $data['exist_username']
            ?? $data['username_exist']
            ?? ( $profile_id !== '' );

        if ( $profile_id === '' || ! $exist ) {
            return [ 'ok'=>false, 'error'=>'این پیج وجود ندارد یا یوزرنیم نامعتبر است' ];
        }

        return [
            'ok'         => true,
            'profile_id' => $profile_id,
            'username'   => $username,
            'name'       => (string)(
                $data['name']
                ?? $data['profile']['name']
                ?? $data['profile']['full_name']
                ?? ''
            ),
            'error'      => null,
        ];
    }

    /**
     * همه‌ی استوری‌های فعال یک پیج رو می‌گیره.
     *
     * جریان (بر اساس پاسخ‌های واقعی سرور):
     *   ۱) getStoryIds(profile_id=خودمون, target_profile_id=هدف) → لیستِ story_ids
     *   ۲) getProfileStories(profile_id=خودمون, target_profile_id=هدف, story_ids=[...]) → محتوای استوری‌ها
     *
     * @return array [
     *   'ok'    => bool,
     *   'media' => [ ['type'=>'image|video', 'url'=>'...'], ... ],
     *   'error' => string|null,
     * ]
     */
    /**
     * محتوای همه‌ی استوری‌ها را می‌گیرد.
     * چون getStory ممکن است در هر فراخوانی فقط یک استوری بدهد، اول دسته‌ای
     * امتحان می‌کنیم و اگر کمتر از تعدادِ story_id ها مدیا گرفتیم، تک‌تک هم می‌گیریم.
     */
    private static function fetch_stories_content( array $story_ids, string $target_pid, string $my_pid ): array {
        // حذفِ تکراری و محدودیتِ منطقی
        $story_ids = array_values( array_unique( array_filter( $story_ids ) ) );
        if ( count($story_ids) > 30 ) {
            $story_ids = array_slice( $story_ids, 0, 30 );
        }

        $all  = [];
        $seen = [];
        $add  = function( array $items ) use ( &$all, &$seen ) {
            foreach ( $items as $m ) {
                $u = (string)( $m['url'] ?? '' );
                if ( $u !== '' && ! isset($seen[$u]) ) {
                    $seen[$u] = 1;
                    $all[]    = $m;
                }
            }
        };

        // مهم: getStory در عمل وقتی چند id یکجا می‌گیرد ناپایدار است و اغلب فقط
        // یکی را برمی‌گرداند. پس هر story_id را جداگانه می‌گیریم تا همه‌ی استوری‌ها
        // (نه فقط یکی) جمع شوند. هر کدام تا ۳ بار retry می‌شود چون سرور نوسانی است.
        foreach ( $story_ids as $sid ) {
            $before = count( $all );
            for ( $try = 0; $try < 3; $try++ ) {
                if ( $try > 0 ) usleep( 350000 ); // ۰٫۳۵ ثانیه
                $m = self::getstory_collect( [ $sid ], $target_pid, $my_pid );
                if ( $m ) { $add( $m ); break; }
            }
            // مکثِ کوتاه بین استوری‌ها تا به سرور فشار نیاید
            if ( count($all) > $before ) usleep( 120000 ); // ۰٫۱۲ ثانیه
        }

        // اگر تک‌به‌تک هیچی نداد، یک تلاشِ دسته‌ای به‌عنوان آخرین شانس
        if ( ! $all ) {
            $add( self::getstory_collect( $story_ids, $target_pid, $my_pid ) );
        }

        return $all;
    }

    /**
     * یک یا چند story_id را با getStory می‌گیرد و مدیاهایش را برمی‌گرداند.
     * اول با profile_id خالی، سپس با my_pid امتحان می‌کند.
     */
    private static function getstory_collect( array $ids, string $target_pid, string $my_pid ): array {
        $r = self::request( 'getStory', [
            'profile_id'       => '',
            'story_ids'        => array_values( $ids ),
            'story_profile_id' => $target_pid,
        ], true );
        $m = ! empty($r['ok']) ? self::collect_story_media( $r['data'] ?? [], $target_pid ) : [];
        if ( $m ) return $m;

        if ( $my_pid !== '' ) {
            $r2 = self::request( 'getStory', [
                'profile_id'       => $my_pid,
                'story_ids'        => array_values( $ids ),
                'story_profile_id' => $target_pid,
            ], true );
            $m = ! empty($r2['ok']) ? self::collect_story_media( $r2['data'] ?? [], $target_pid ) : [];
        }
        return $m;
    }

    /**
     * یک متدِ استوری را صدا می‌زند و نتیجه را نرمال برمی‌گرداند.
     * @return array [ 'media'=>[], 'ids'=>[], 'err'=>string ]
     */
    private static function story_call( string $method, array $payload, string $target_pid ): array {
        $r = self::request( $method, $payload, true );
        if ( empty($r['ok']) ) {
            return [ 'media' => [], 'ids' => [], 'err' => (string)( $r['error'] ?? 'خطا' ) ];
        }
        $d = $r['data'] ?? [];
        return [
            'media' => self::collect_story_media( $d, $target_pid ),
            'ids'   => self::extract_story_ids( $d ),
            'err'   => '',
        ];
    }

    public static function get_stories( string $username_or_link ): array {
        $info = self::get_profile_id_by_username( $username_or_link );
        if ( empty($info['ok']) ) {
            return [ 'ok'=>false, 'error'=>$info['error'] ?? 'پیج یافت نشد' ];
        }

        $target_pid = $info['profile_id'];
        if ( $target_pid === '' ) {
            return [ 'ok'=>false, 'error'=>'شناسه‌ی این پیج پیدا نشد', 'name'=>$info['name'] ?? '' ];
        }

        $my_pid = self::get_my_profile_id();
        if ( $my_pid === '' ) {
            return [ 'ok'=>false, 'error'=>'ربات به روبینو لاگین نشده است', 'name'=>$info['name'] ?? '' ];
        }

        // ─── مرحله ۱: گرفتن لیستِ story_id های پیجِ هدف ───
        // مسیرِ درست و قطعی (تأییدشده از کلاینت رسمی):
        //   getStoryIds({profile_id: <اکانت خودم>, target_profile_id: <هدف>}) → story_ids[]
        //   سپس getStory({story_ids:[id], story_profile_id: <هدف>}) برای هر id جداگانه.
        // اشتباهِ نسخه‌ی قبلی: getProfilesStories/getProfileStories گاهی فقط یک
        // مدیای tray (یا آواتار) می‌دادند و کد فوراً همان را برمی‌گرداند، در نتیجه
        // یا فقط یکی از استوری‌ها می‌آمد یا چیزِ اشتباه. حالا اول و مهم‌تر از همه
        // getStoryIds را با retry می‌گیریم تا فهرستِ کاملِ idها به‌دست بیاید.
        $story_ids = [];
        $last_err  = '';

        // getStoryIds را تا ۴ بار تلاش می‌کنیم (سرور روبینو نوسانی است).
        // اگر INVALID_INPUT خورد، یک‌بار profile_id را رفرش می‌کنیم.
        $refreshed = false;
        for ( $round = 0; $round < 4 && ! $story_ids; $round++ ) {
            if ( $round > 0 ) usleep( 400000 ); // ۰٫۴ ثانیه
            $r = self::story_call( 'getStoryIds', [
                'profile_id'        => $my_pid,
                'target_profile_id' => $target_pid,
            ], $target_pid );

            if ( ! empty($r['ids']) ) { $story_ids = $r['ids']; break; }
            // گاهی خودِ getStoryIds مستقیم محتوا می‌دهد
            if ( ! empty($r['media']) ) {
                return [
                    'ok'    => true,
                    'media' => $r['media'],
                    'name'  => $info['name'] ?? '',
                    'error' => null,
                ];
            }
            if ( ! empty($r['err']) ) {
                $last_err = $r['err'];
                // اگر my_pid نامعتبر بود، یک‌بار رفرشش کن
                if ( ! $refreshed && stripos($r['err'], 'INVALID') !== false && $my_pid !== '' ) {
                    $refreshed = true;
                    $my_pid2   = self::get_my_profile_id( true );
                    if ( $my_pid2 !== '' ) $my_pid = $my_pid2;
                }
            }
        }

        // فالبک: اگر getStoryIds هیچ idای نداد، متدهای جایگزین را امتحان کن
        // (ممکن است محتوای مستقیم بدهند). این‌ها فقط وقتی استفاده می‌شوند که
        // مسیرِ اصلی شکست خورده باشد.
        if ( ! $story_ids ) {
            foreach ( [
                [ 'getProfilesStories', [ 'profile_id' => $target_pid ] ],
                [ 'getProfileStories',  [ 'limit' => 100, 'profile_id' => $target_pid ] ],
            ] as $a ) {
                $r = self::story_call( $a[0], $a[1], $target_pid );
                if ( ! empty($r['ids']) )   { $story_ids = $r['ids']; break; }
                if ( ! empty($r['media']) ) {
                    return [
                        'ok'    => true,
                        'media' => $r['media'],
                        'name'  => $info['name'] ?? '',
                        'error' => null,
                    ];
                }
                if ( ! empty($r['err']) ) $last_err = $r['err'];
            }
        }

        // نه id و نه مدیا
        if ( ! $story_ids ) {
            $err = $last_err !== ''
                ? ( 'دریافت استوری ناموفق بود (' . $last_err . '). ممکن است اتصال روبینوی ربات نیاز به ورود مجدد داشته باشد.' )
                : 'این پیج استوری فعالی ندارد';
            return [
                'ok'    => false,
                'error' => $err,
                'name'  => $info['name'] ?? '',
            ];
        }

        // ─── مرحله ۲: گرفتن محتوای همه‌ی استوری‌ها (تک‌به‌تک، با retry) ───
        $media = self::fetch_stories_content( $story_ids, $target_pid, $my_pid );

        if ( ! $media ) {
            return [
                'ok'        => false,
                'has_story' => true,
                'error'     => 'استوریِ این پیج شناسایی شد، اما دریافتِ محتوای آن ناموفق بود',
                'name'      => $info['name'] ?? '',
            ];
        }

        return [
            'ok'    => true,
            'media' => $media,
            'name'  => $info['name'] ?? '',
            'error' => null,
        ];
    }

    /**
     * استخراجِ story_id ها از پاسخِ getProfileStories.
     * پاسخ ممکن است شکل‌های مختلفی داشته باشد؛ همه‌ی مسیرهای متداول بررسی می‌شوند.
     */
    private static function extract_story_ids( array $data ): array {
        $ids = [];

        // ۱) آرایه‌ی مستقیمِ story_ids
        foreach ( [ 'story_ids', 'ids' ] as $k ) {
            if ( isset($data[$k]) && is_array($data[$k]) ) {
                foreach ( $data[$k] as $sid ) {
                    $sid = (string) $sid;
                    if ( $sid !== '' ) $ids[] = $sid;
                }
            }
        }
        if ( $ids ) return array_values( array_unique( $ids ) );

        // ۲) لیستی از آبجکت‌های استوری زیر یکی از این کلیدها
        $list = $data['stories']
            ?? $data['profile_stories']
            ?? $data['story_list']
            ?? ( isset($data[0]) ? $data : null );

        if ( is_array($list) ) {
            foreach ( $list as $node ) {
                if ( ! is_array($node) ) continue;
                // گاهی هر node خودش یک story_object دارد
                $cand = $node;
                if ( isset($node['story']) && is_array($node['story']) )        $cand = $node['story'];
                elseif ( isset($node['story_object']) && is_array($node['story_object']) ) $cand = $node['story_object'];

                $sid = (string)( $cand['id'] ?? $cand['story_id'] ?? $node['id'] ?? $node['story_id'] ?? '' );
                if ( $sid !== '' ) $ids[] = $sid;

                // اگر node خودش لیستی از استوری‌ها داشت
                foreach ( [ 'stories', 'story_objects', 'story_list' ] as $kk ) {
                    if ( isset($node[$kk]) && is_array($node[$kk]) ) {
                        foreach ( $node[$kk] as $it ) {
                            if ( ! is_array($it) ) continue;
                            $s2 = (string)( $it['id'] ?? $it['story_id'] ?? '' );
                            if ( $s2 !== '' ) $ids[] = $s2;
                        }
                    }
                }
            }
        }

        return array_values( array_unique( array_filter( $ids ) ) );
    }

    /**
     * از پاسخِ getProfileStories / getStoryIds / getProfilesStories همه‌ی مدیاهای
     * استوری رو در میاره. ساختار پاسخ روبینو چند شکل ممکنه داشته باشه؛ این تابع
     * همه‌ی مسیرهای متداول رو می‌گرده.
     *
     * @param array  $data       بخش data از پاسخ سرور
     * @param string $target_pid اگه پاسخ شامل چند پیج بود (tray)، فقط استوریِ همین پیج
     */
    private static function collect_story_media( array $data, string $target_pid = '' ): array {
        // لیست استوری‌ها/گروه‌ها ممکنه زیر کلیدهای مختلف باشه
        $list = $data['stories']
            ?? $data['profile_stories']
            ?? $data['story_list']
            ?? $data['profiles']
            ?? null;

        if ( ! is_array($list) ) {
            // شاید خودِ data یه لیست باشه، یا یه استوریِ تکی
            if ( $list === null && isset($data[0]) ) {
                $list = $data;
            } else {
                $m = self::extract_story_media( $data );
                return $m ? [ $m ] : [];
            }
        }

        $media = [];
        foreach ( $list as $node ) {
            if ( ! is_array($node) ) continue;

            // اگه این یه «گروهِ پیج» باشه (و خودش آبجکتِ مدیا نباشه)، فقط پیجِ هدف رو قبول کن.
            $node_pid    = (string)( $node['profile_id'] ?? $node['id'] ?? '' );
            $looks_media = isset($node['story_type']) || isset($node['file_type'])
                        || isset($node['full_file_url']) || isset($node['file']);
            if ( $target_pid !== '' && ! $looks_media && $node_pid !== '' && $node_pid !== $target_pid ) {
                continue;
            }

            // هر گره ممکنه خودش چند استوری داشته باشه (لیستِ تو در تو)
            $items = null;
            foreach ( [ 'stories', 'story_objects', 'story_list' ] as $k ) {
                if ( isset($node[$k]) && is_array($node[$k]) && isset($node[$k][0]) ) {
                    $items = $node[$k];
                    break;
                }
            }
            if ( $items === null ) {
                $items = [ $node ];
            }

            foreach ( $items as $it ) {
                if ( ! is_array($it) ) continue;
                $m = self::extract_story_media( $it );
                if ( $m ) $media[] = $m;
            }
        }

        return $media;
    }

    /**
     * استخراج مدیا از یک آبجکت استوری.
     * استوری‌ها فیلدهایی مشابه پست دارن: story_type/file_type + full_file_url
     */
    private static function extract_story_media( array $obj ): ?array {
        // گاهی خودِ استوری زیر کلید story / story_object قرار داره
        if ( isset($obj['story']) && is_array($obj['story']) ) {
            $obj = $obj['story'];
        } elseif ( isset($obj['story_object']) && is_array($obj['story_object']) ) {
            $obj = $obj['story_object'];
        }

        // نوعِ فایل: استوری‌ها story_type دارن، پست‌ها file_type
        $ftype    = (string)( $obj['story_type'] ?? $obj['file_type'] ?? '' );
        $has_type = ( $ftype !== '' );
        $is_video = ( strcasecmp($ftype, 'Video') === 0 );

        // لینکِ مستقیمِ مدیا
        $url = (string)(
            $obj['full_file_url']
            ?? $obj['file_url']
            ?? ''
        );

        // گاهی فایل توی یه ساب‌آبجکتِ file هست
        if ( $url === '' && isset($obj['file']) && is_array($obj['file']) ) {
            $url = (string)(
                $obj['file']['full_file_url']
                ?? $obj['file']['file_url']
                ?? $obj['file']['url']
                ?? ''
            );
            if ( $url !== '' ) {
                $has_type = true;
                $sub      = (string)( $obj['file']['file_type'] ?? $obj['file']['type'] ?? '' );
                if ( ! $is_video ) {
                    $is_video = ( strcasecmp($sub, 'Video') === 0 );
                }
            }
        }

        // اگه لینکِ اصلی نبود، فقط وقتی این آبجکت «واقعاً» استوریه (story_type/file_type دارد)
        // از thumbnail/snapshot استفاده کن. این جلوگیری می‌کنه از اینکه عکسِ پروفایلِ
        // یه پیج (full_thumbnail_url) اشتباهی به‌عنوان استوری برگرده.
        if ( $url === '' && $has_type ) {
            $url = (string)(
                $obj['full_snapshot_url']
                ?? $obj['full_thumbnail_url']
                ?? $obj['thumbnail_url']
                ?? ''
            );
            $is_video = false;
        }

        if ( $url === '' ) return null;

        return [
            'type' => $is_video ? 'video' : 'image',
            'url'  => $url,
        ];
    }

    /**
     * یوزرنیم رو از متن خام یا لینک پیج در میاره.
     *   @username           → username
     *   https://rubika.ir/username → username
     *   username            → username
     */
    public static function extract_username( string $input ): string {
        $input = trim( $input );
        if ( $input === '' ) return '';

        // اگه لینک پیج باشه
        if ( strpos($input, 'rubika.ir') !== false || strpos($input, 'http') === 0 ) {
            $path = parse_url( $input, PHP_URL_PATH ) ?: $input;
            $parts = array_values( array_filter( explode('/', $path) ) );
            // آخرین بخش که post نباشه
            $last = end($parts);
            if ( $last === 'post' || strpos($input, '/post/') !== false ) {
                return ''; // این لینک پسته نه پیج
            }
            $input = $last ?: $input;
        }

        // حذف @ و کاراکترهای اضافه
        $input = ltrim( $input, '@' );
        $input = preg_replace('/[^A-Za-z0-9_\.]/', '', $input);
        return $input;
    }

    /**
     * تشخیص اینکه متن یوزرنیم/لینک پیج هست (نه لینک پست)
     */
    public static function looks_like_profile( string $text ): bool {
        $text = trim( $text );
        if ( $text === '' ) return false;
        // لینکِ پست نباشه
        if ( strpos($text, '/post/') !== false ) return false;
        // یوزرنیم با @
        if ( strpos($text, '@') === 0 ) return true;
        // هر لینکِ روبیکا (مثل rubika.ir/page/USERNAME یا rubika.ir/USERNAME):
        // اعتبارش رو به extract_username می‌سپاریم که فرمتِ /page/ رو هم می‌فهمه.
        if ( stripos($text, 'rubika.ir/') !== false ) {
            return self::extract_username( $text ) !== '';
        }
        // یوزرنیمِ خام
        if ( preg_match('/^[A-Za-z0-9_\.]{3,40}$/', $text) ) return true;
        return false;
    }

    // ─── helperها ────────────────────────────────────────────────────────

    /**
     * از share link رشته‌ی اشتراک رو در میاره.
     * https://rubika.ir/post/ABCD1234 → ABCD1234
     */
    private static function extract_share_string( string $link ): string {
        $link = trim( $link );
        // اگه فقط رشته‌ی خام داده شده
        if ( strpos($link, 'http') !== 0 && strpos($link, '/') === false ) {
            return $link;
        }
        $path = parse_url( $link, PHP_URL_PATH ) ?: $link;
        $parts = array_values( array_filter( explode('/', $path) ) );
        return end($parts) ?: $link;
    }

    public static function normalize_phone( string $phone ): string {
        $phone = self::normalize_digits( $phone );
        $phone = preg_replace('/[^0-9]/', '', $phone);
        if ( $phone === '' ) return '';
        // 0912... → 98912...
        if ( strpos($phone, '0') === 0 ) {
            $phone = '98' . substr($phone, 1);
        } elseif ( strpos($phone, '98') !== 0 && strlen($phone) === 10 ) {
            $phone = '98' . $phone;
        }
        return $phone;
    }

    public static function normalize_digits( string $s ): string {
        $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
        $ar = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $en = ['0','1','2','3','4','5','6','7','8','9'];
        return str_replace( $fa, $en, str_replace( $ar, $en, $s ) );
    }

    /**
     * تشخیص اینکه یک متن، share link روبینو هست یا نه.
     */
    public static function looks_like_rubino_link( string $text ): bool {
        $text = trim( $text );
        if ( $text === '' ) return false;
        return (bool) preg_match(
            '#(rubika\.ir/post/|rubino\.page\.link/|rubika\.ir/[A-Za-z0-9_]+/post|/post/[A-Za-z0-9]+)#i',
            $text
        );
    }
}
