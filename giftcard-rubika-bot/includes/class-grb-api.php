<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * کلاس ارتباط با Rubika Bot API
 *
 * Endpoint رسمی: https://botapi.rubika.ir/v3/{TOKEN}/{method}
 * متدهای استفاده‌شده:
 *   - sendMessage
 *   - editMessageText
 *   - updateBotEndpoints  (برای ثبت webhook)
 *   - getMe               (تست اعتبار توکن)
 *
 * هر متد یک آرایه برمی‌گرداند:
 *   ['ok'=>bool, 'data'=>array|null, 'error'=>string|null]
 */
class GRB_API {

    private static function token(): string {
        $raw = (string) get_option('grb_bot_token', '');
        // حذف فاصله، tab، newline، و کاراکترهای نامرئی unicode
        $raw = preg_replace('/[\s\x{200B}-\x{200F}\x{FEFF}]+/u', '', $raw);
        return trim( $raw );
    }

    private static function base_url(): string {
        $tok = self::token();
        return "https://botapi.rubika.ir/v3/{$tok}/";
    }

    private static function request( string $method, array $body ): array {
        $tok = self::token();
        if ( ! $tok ) {
            return ['ok'=>false, 'data'=>null, 'error'=>'توکن ربات تنظیم نشده', 'raw'=>''];
        }

        $url = self::base_url() . $method;

        // ─── نکته مهم: روبیکا با بدنه‌ی "[]" (آرایه خالی) خطای INVALID_INPUT می‌ده ───
        // باید همیشه یک object JSON بفرستیم، حتی اگه خالی باشه ("{}")
        // ولی نباید JSON_FORCE_OBJECT بزنیم چون آرایه‌های واقعی (مثل rows و buttons) رو هم به object تبدیل می‌کنه
        if ( empty($body) ) {
            $json_body = '{}';
        } else {
            $json_body = wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        }

        $res = wp_remote_post( $url, [
            'timeout'   => 20,
            'sslverify' => true,
            'headers'   => [
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ],
            'body'      => $json_body,
        ]);

        if ( is_wp_error($res) ) {
            $err = $res->get_error_message();
            GRB_Database::log( $body['chat_id'] ?? null, 'out', 'api_error_'.$method, $err );
            return ['ok'=>false, 'data'=>null, 'error'=>$err, 'raw'=>''];
        }

        $code = wp_remote_retrieve_response_code($res);
        $raw  = wp_remote_retrieve_body($res);
        $data = json_decode( $raw, true );

        // اگه HTTP 200 نبود → قطعاً خطا
        if ( $code !== 200 ) {
            GRB_Database::log( $body['chat_id'] ?? null, 'out', 'api_fail_'.$method, [
                'http'=>$code, 'sent'=>$json_body, 'resp'=>$raw,
            ]);
            return ['ok'=>false, 'data'=>null, 'error'=>"HTTP {$code}", 'raw'=>$raw];
        }

        // اگه JSON نتونست parse بشه
        if ( ! is_array($data) ) {
            GRB_Database::log( $body['chat_id'] ?? null, 'out', 'api_badjson_'.$method, $raw );
            return ['ok'=>false, 'data'=>null, 'error'=>'پاسخ JSON نامعتبر', 'raw'=>$raw];
        }

        // ─── تشخیص موفقیت با چند الگوی مختلف ─────────────────────────────
        $status     = strtoupper( (string)( $data['status'] ?? '' ) );
        $has_data   = isset( $data['data'] ) && is_array( $data['data'] );
        $has_error  = ! empty( $data['error'] )
                   || in_array( $status, ['ERROR','INVALID_INPUT','INVALID_ACCESS','NOT_REGISTERED','RATE_LIMIT'], true );

        $ok = false;
        if ( $status === 'OK' ) {
            $ok = true;
        } elseif ( isset($data['ok']) && $data['ok'] === true ) {
            $ok = true;
        } elseif ( $has_data && ! $has_error ) {
            $ok = true;
        }

        if ( ! $ok ) {
            $err = $data['status_det']
                ?? ( $data['error'] ?? ( $data['description'] ?? ( $status ?: 'پاسخ نامشخص' ) ) );
            GRB_Database::log( $body['chat_id'] ?? null, 'out', 'api_fail_'.$method, [
                'http'=>$code, 'sent'=>$json_body, 'resp'=>$data,
            ]);
            return ['ok'=>false, 'data'=>$data['data'] ?? null, 'error'=>(string)$err, 'raw'=>$raw];
        }

        return ['ok'=>true, 'data'=>$data['data'] ?? $data, 'error'=>null, 'raw'=>$raw];
    }

    // ─── متدها ──────────────────────────────────────────────────────────────

    public static function send_message( string $chat_id, string $text, ?array $inline_keypad = null, ?array $chat_keypad = null, bool $force_inline = false ): array {
        // اعمال حالت دکمه‌ها (تمام‌متنی یا آینه‌ای). $force_inline فقط جلوی تبدیلِ تمام‌متنی رو می‌گیره.
        list( $inline_keypad, $chat_keypad ) = self::apply_button_mode( $chat_id, $inline_keypad, $chat_keypad, $force_inline );

        $body = [
            'chat_id'              => $chat_id,
            'text'                 => self::strip_markdown( $text ),
            'disable_notification' => false,
        ];
        if ( $inline_keypad ) {
            $body['inline_keypad'] = $inline_keypad;
        }
        if ( $chat_keypad ) {
            $body['chat_keypad']      = $chat_keypad;
            $body['chat_keypad_type'] = 'New';
        }
        return self::request('sendMessage', $body);
    }

    /**
     * حذف Markdown از متن — روبیکا markdown رو پشتیبانی نمی‌کنه
     * تبدیل‌ها:
     *   *bold*    → bold       (حذف ستاره‌های اطراف کلمات)
     *   _italic_  → italic     (حذف underscore های اطراف کلمات)
     *   `code`    → code       (حذف backtick های اطراف کلمات)
     *   [text](url) → text url (تبدیل لینک markdown)
     */
    public static function strip_markdown( string $text ): string {
        if ( $text === '' ) return $text;

        // ۱) لینک‌های markdown: [text](url) → text url
        $text = preg_replace_callback(
            '/\[([^\]]+)\]\(([^)]+)\)/',
            function( $m ) {
                // اگه text و url یکسانه، فقط url
                if ( trim($m[1]) === trim($m[2]) ) return $m[2];
                return $m[1] . ' (' . $m[2] . ')';
            },
            $text
        );

        // ۲) حذف ستاره‌های اطراف کلمات (bold) — `*text*` → `text`
        // فقط ستاره‌هایی که قبل/بعدشون whitespace یا شروع/پایان رشته یا علائم نگارشی هست
        $text = preg_replace('/(?<![A-Za-z0-9])\*([^\*\n]+?)\*(?![A-Za-z0-9])/u', '$1', $text);

        // ۳) حذف underscore های اطراف کلمات (italic)
        $text = preg_replace('/(?<![A-Za-z0-9])_([^_\n]+?)_(?![A-Za-z0-9])/u', '$1', $text);

        // ۴) حذف backtick های اطراف کلمات (code)
        $text = preg_replace('/`([^`\n]+?)`/u', '$1', $text);

        // ۵) حذف ~~strikethrough~~
        $text = preg_replace('/~~([^~\n]+?)~~/u', '$1', $text);

        return $text;
    }

    /**
     * حذف chat_keypad — برای زمانی که می‌خوایم فقط inline داشته باشیم
     */
    public static function send_message_no_keypad( string $chat_id, string $text ): array {
        return self::request('sendMessage', [
            'chat_id'              => $chat_id,
            'text'                 => self::strip_markdown( $text ),
            'disable_notification' => false,
        ]);
    }

    /**
     * ارسال پیام بدون کیبورد، با امکان «ریپلای» روی یک پیام مشخص.
     * اگر $reply_to_message_id خالی باشد، مثل send_message_no_keypad عمل می‌کند.
     */
    public static function send_message_no_keypad_reply( string $chat_id, string $text, string $reply_to_message_id = '' ): array {
        $body = [
            'chat_id'              => $chat_id,
            'text'                 => self::strip_markdown( $text ),
            'disable_notification' => false,
        ];
        if ( $reply_to_message_id !== '' ) {
            $body['reply_to_message_id'] = $reply_to_message_id;
        }
        return self::request('sendMessage', $body);
    }

    /**
     * ارسالِ پیام با قالبِ سفارشی («بولد» (نقل‌قول) [مونو] {آدرس|متن}) + امکانِ ریپلای.
     */
    public static function send_message_custom_reply( string $chat_id, string $text, string $reply_to_message_id = '', ?array $inline_keypad = null ): array {
        list( $clean, $parts ) = self::parse_custom_format( $text );
        $body = [
            'chat_id'              => $chat_id,
            'text'                 => $clean,
            'disable_notification' => false,
        ];
        if ( ! empty( $parts ) ) {
            $body['metadata'] = array( 'meta_data_parts' => $parts );
        }
        if ( $reply_to_message_id !== '' ) {
            $body['reply_to_message_id'] = $reply_to_message_id;
        }
        if ( $inline_keypad ) {
            $body['inline_keypad'] = $inline_keypad;
        }
        $res = self::request( 'sendMessage', $body );
        if ( ! $res['ok'] && ! empty( $parts ) ) {
            unset( $body['metadata'] );
            $res = self::request( 'sendMessage', $body );
        }
        return $res;
    }

    /**
     * ارسال پیام و حذفِ chat_keypad فعلی (reply keyboard) — با chat_keypad_type=Removed
     */
    public static function send_message_remove_keypad( string $chat_id, string $text ): array {
        $body = [
            'chat_id'              => $chat_id,
            'text'                 => self::strip_markdown( $text ),
            'chat_keypad_type'     => 'Removed',
            'disable_notification' => false,
        ];
        $result = self::request('sendMessage', $body);

        // fallback: بعضی نسخه‌های روبیکا «chat_keypad_type: Removed» بدونِ chat_keypad را
        // با INVALID_INPUT رد می‌کنند و کلِ پیام از بین می‌رود. در این حالت همان متن را
        // بدونِ حذفِ کیبورد دوباره می‌فرستیم تا متنِ نتیجه حتماً به کاربر برسد.
        if ( ! $result['ok'] ) {
            unset( $body['chat_keypad_type'] );
            $result = self::request('sendMessage', $body);
        }

        return $result;
    }

    /**
     * ارسالِ پیامِ نتیجه با فرمت (Bold «...» / Quote (...) / Mono [...] / Link {url|text})
     * و حذفِ کیبوردِ پایین، با چند fallback تا متن حتماً برسد.
     */
    public static function send_message_formatted_remove_keypad( string $chat_id, string $text ): array {
        list( $clean, $parts ) = self::parse_custom_format( $text );

        $base = [
            'chat_id'              => $chat_id,
            'text'                 => $clean,
            'disable_notification' => false,
        ];

        // تلاش ۱: فرمت + حذفِ کیبورد
        $body = $base;
        if ( ! empty( $parts ) ) $body['metadata'] = [ 'meta_data_parts' => $parts ];
        $body['chat_keypad_type'] = 'Removed';
        $result = self::request( 'sendMessage', $body );
        if ( $result['ok'] ) return $result;

        // تلاش ۲: فرمت، بدونِ حذفِ کیبورد
        $body = $base;
        if ( ! empty( $parts ) ) $body['metadata'] = [ 'meta_data_parts' => $parts ];
        $result = self::request( 'sendMessage', $body );
        if ( $result['ok'] ) return $result;

        // تلاش ۳: متنِ ساده (بدونِ فرمت و بدونِ حذفِ کیبورد) — تضمینِ رسیدنِ متن
        return self::request( 'sendMessage', $base );
    }

    /**
     * ارسال پیام با فرمت‌بندی Bold و لینک از طریق metadata روبیکا
     * فرمت: **text** = Bold  |  [text](url) = Link  |  [**text**](url) = Bold داخل Link
     * from_index بر اساس UTF-16 (مطابق rubpy/روبیکا)
     * اگه metadata رد بشه، fallback بدون metadata می‌فرسته
     */
    public static function send_message_formatted( string $chat_id, string $text, ?array $inline_keypad = null, ?array $chat_keypad = null, bool $force_inline = false ): array {
        // اعمال حالت دکمه‌ها (تمام‌متنی یا آینه‌ای). $force_inline فقط جلوی تبدیلِ تمام‌متنی رو می‌گیره.
        list( $inline_keypad, $chat_keypad ) = self::apply_button_mode( $chat_id, $inline_keypad, $chat_keypad, $force_inline );

        // مرحله ۱: [**text**](url) → [text](url) — bold داخل لینک رو ساده می‌کنیم
        $text = preg_replace( '/\[\*\*(.+?)\*\*\]\((\S+?)\)/us', '[$1]($2)', $text );

        $parts      = array();
        $clean      = '';
        $utf16_off  = 0;
        $char_off   = 0;
        $last_byte  = 0;

        // regex: **bold** یا [link text](url) یا > quote یا `mono`
        $pattern = '/(?:^(?:> ?[^\n]*\n?)+)|\*\*([^\n*]+?)\*\*|\[([^\]]+?)\]\((\S+?)\)|`([^\n`]+?)`/ums';

        preg_match_all( $pattern, $text, $m, PREG_OFFSET_CAPTURE );

        foreach ( $m[0] as $i => $hit ) {
            $byte_start = $hit[1];

            // متن قبل از توکن
            $before     = substr( $text, $last_byte, $byte_start - $last_byte );
            $clean     .= $before;
            $utf16_off += self::utf16_len( $before );

            $full_match = $hit[0];
            $bold_inner = isset( $m[1][$i][0] ) ? $m[1][$i][0] : '';
            $link_label = isset( $m[2][$i][0] ) ? $m[2][$i][0] : '';
            $link_url   = isset( $m[3][$i][0] ) ? $m[3][$i][0] : '';
            $mono_inner = isset( $m[4][$i][0] ) ? $m[4][$i][0] : '';

            if ( substr( $full_match, 0, 1 ) === '>' ) {
                // > quote — خطوط رو از > پاک کن
                $lines   = explode( "\n", $full_match );
                $content = '';
                foreach ( $lines as $line ) {
                    $content .= ( strncmp( $line, '> ', 2 ) === 0 ? substr( $line, 2 ) : ( strncmp( $line, '>', 1 ) === 0 ? substr( $line, 1 ) : $line ) ) . "\n";
                }
                $content = rtrim( $content, "\n" );
                $len     = self::utf16_len( $content );
                $parts[] = array( 'type' => 'Quote', 'from_index' => $utf16_off, 'length' => $len );
                $clean  .= $content;
                $utf16_off += $len;
                // newline‌ای که regex بعد از بلوک نقل‌قول مصرف کرده را حفظ کن تا با متن بعدی ادغام نشود
                if ( substr( $full_match, -1 ) === "\n" ) {
                    $clean     .= "\n";
                    $utf16_off += 1;
                }
            } elseif ( $bold_inner !== '' ) {
                // **bold**
                $len     = self::utf16_len( $bold_inner );
                $parts[] = array( 'type' => 'Bold', 'from_index' => $utf16_off, 'length' => $len );
                $clean  .= $bold_inner;
                $utf16_off += $len;
            } elseif ( $link_url !== '' ) {
                // [label](url)
                $len     = self::utf16_len( $link_label );
                $parts[] = array(
                    'type'       => 'Link',
                    'from_index' => $utf16_off,
                    'length'     => $len,
                    'link_url'   => $link_url,
                    'link'       => array(
                        'type'           => 'hyperlink',
                        'hyperlink_data' => array( 'url' => $link_url ),
                    ),
                );
                $clean     .= $link_label;
                $utf16_off += $len;
            } elseif ( $mono_inner !== '' ) {
                // `mono`
                $len     = self::utf16_len( $mono_inner );
                $parts[] = array( 'type' => 'Mono', 'from_index' => $utf16_off, 'length' => $len );
                $clean  .= $mono_inner;
                $utf16_off += $len;
            }

            $last_byte = $byte_start + strlen( $hit[0] );
        }

        $clean .= substr( $text, $last_byte );

        $body = array(
            'chat_id'              => $chat_id,
            'text'                 => $clean,
            'disable_notification' => false,
        );
        if ( ! empty( $parts ) ) {
            $body['metadata'] = array( 'meta_data_parts' => $parts );
        }
        if ( $inline_keypad ) {
            $body['inline_keypad'] = $inline_keypad;
        }
        if ( $chat_keypad ) {
            $body['chat_keypad']      = $chat_keypad;
            $body['chat_keypad_type'] = 'New';
        }

        $result = self::request( 'sendMessage', $body );

        // fallback: اگه با metadata خطا گرفت، بدون metadata بفرست
        if ( ! $result['ok'] && ! empty( $parts ) ) {
            unset( $body['metadata'] );
            $result = self::request( 'sendMessage', $body );
        }

        return $result;
    }

    /**
     * نشانه‌گذاری سفارشی — مخصوص پیام‌های ادمین (همگانی، تکی، کپشن عکس)
     * نشانه‌ها:
     *   «متن»                → Bold (بولد)
     *   (متن)                → Quote (نقل‌قول)
     *   {آدرس|متن نمایشی}     → Link (لینک‌دار)؛ یا {آدرس} که خودِ آدرس نمایش داده می‌شود
     *   [متن]                → Mono (قابل کپی با لمس — مثل کد گیفت/کارت)
     * خروجی: array( $clean_text, $meta_data_parts )
     * from_index بر اساس UTF-16 (مطابق روبیکا)
     *
     * توجه: این تابع نشانه‌های قدیمی (**bold**، > quote، [text](url)) را پردازش نمی‌کند؛
     * آن نشانه‌ها مخصوص پیام‌های داخلی ربات هستند و در send_message_formatted مدیریت می‌شوند.
     */
    public static function parse_custom_format( string $text ): array {
        $parts     = array();
        $clean     = '';
        $utf16_off = 0;
        $last_byte = 0;

        // {url|text}  |  «bold»  |  (quote)  |  [copy/mono]
        $pattern = '/\{([^{}|]+)(?:\|([^{}]*))?\}|«([^«»]+)»|\(([^()]+)\)|\[([^\[\]]+)\]/u';

        if ( preg_match_all( $pattern, $text, $m, PREG_OFFSET_CAPTURE ) ) {
            foreach ( $m[0] as $i => $hit ) {
                $byte_start = $hit[1];

                // متن قبل از توکن
                $before     = substr( $text, $last_byte, $byte_start - $last_byte );
                $clean     .= $before;
                $utf16_off += self::utf16_len( $before );

                $link_url    = isset( $m[1][$i][0] ) ? $m[1][$i][0] : '';
                $has_text    = isset( $m[2][$i] ) && $m[2][$i][1] !== -1;
                $link_text   = $has_text ? $m[2][$i][0] : '';
                $bold_inner  = isset( $m[3][$i][0] ) ? $m[3][$i][0] : '';
                $quote_inner = isset( $m[4][$i][0] ) ? $m[4][$i][0] : '';
                $copy_inner  = isset( $m[5][$i][0] ) ? $m[5][$i][0] : '';

                if ( $link_url !== '' ) {
                    // {url|text}  →  لینک
                    $url     = trim( $link_url );
                    $display = ( $link_text !== '' ) ? self::strip_custom_markers( $link_text ) : $url;
                    $len     = self::utf16_len( $display );
                    $parts[] = array(
                        'type'       => 'Link',
                        'from_index' => $utf16_off,
                        'length'     => $len,
                        'link_url'   => $url,
                        'link'       => array(
                            'type'           => 'hyperlink',
                            'hyperlink_data' => array( 'url' => $url ),
                        ),
                    );
                    $clean     .= $display;
                    $utf16_off += $len;
                } elseif ( $bold_inner !== '' ) {
                    // «bold»
                    $len     = self::utf16_len( $bold_inner );
                    $parts[] = array( 'type' => 'Bold', 'from_index' => $utf16_off, 'length' => $len );
                    $clean  .= $bold_inner;
                    $utf16_off += $len;
                } elseif ( $quote_inner !== '' ) {
                    // (quote)
                    $inner   = self::strip_custom_markers( $quote_inner );
                    $len     = self::utf16_len( $inner );
                    $parts[] = array( 'type' => 'Quote', 'from_index' => $utf16_off, 'length' => $len );
                    $clean  .= $inner;
                    $utf16_off += $len;
                } elseif ( $copy_inner !== '' ) {
                    // [copy] → Mono (قابل کپی)
                    $inner   = self::strip_custom_markers( $copy_inner );
                    $len     = self::utf16_len( $inner );
                    $parts[] = array( 'type' => 'Mono', 'from_index' => $utf16_off, 'length' => $len );
                    $clean  .= $inner;
                    $utf16_off += $len;
                }

                $last_byte = $byte_start + strlen( $hit[0] );
            }
        }

        $clean .= substr( $text, $last_byte );
        return array( $clean, $parts );
    }

    /** حذف نشانه‌های سفارشی از یک رشته (برای متن نمایشیِ لینک یا داخلِ نقل‌قول/کپی) */
    private static function strip_custom_markers( string $s ): string {
        // {url|text} → text  ،  {url} → url
        $s = preg_replace_callback(
            '/\{([^{}|]+)(?:\|([^{}]*))?\}/u',
            function ( $mm ) {
                $u = trim( $mm[1] );
                return ( isset( $mm[2] ) && $mm[2] !== '' ) ? $mm[2] : $u;
            },
            $s
        );
        // حذف [ ] با حفظ متن داخلی
        $s = preg_replace( '/\[([^\[\]]+)\]/u', '$1', $s );
        // حذف «» با حفظ متن داخلی
        $s = str_replace( array( '«', '»' ), '', $s );
        return $s;
    }

    /**
     * ارسال پیام با نشانه‌گذاری سفارشی (برای پیام‌های ادمین: همگانی، تکی)
     * فرمت: «بولد» | (نقل‌قول) | {آدرس|متن}
     * اگر metadata رد شود، بدون metadata دوباره می‌فرستد.
     */
    public static function send_message_custom( string $chat_id, string $text, ?array $inline_keypad = null, ?array $chat_keypad = null, bool $force_inline = false ): array {
        list( $inline_keypad, $chat_keypad ) = self::apply_button_mode( $chat_id, $inline_keypad, $chat_keypad, $force_inline );

        list( $clean, $parts ) = self::parse_custom_format( $text );

        $body = array(
            'chat_id'              => $chat_id,
            'text'                 => $clean,
            'disable_notification' => false,
        );
        if ( ! empty( $parts ) ) {
            $body['metadata'] = array( 'meta_data_parts' => $parts );
        }
        if ( $inline_keypad ) {
            $body['inline_keypad'] = $inline_keypad;
        }
        if ( $chat_keypad ) {
            $body['chat_keypad']      = $chat_keypad;
            $body['chat_keypad_type'] = 'New';
        }

        $result = self::request( 'sendMessage', $body );

        // fallback: اگه با metadata خطا گرفت، بدون metadata بفرست
        if ( ! $result['ok'] && ! empty( $parts ) ) {
            unset( $body['metadata'] );
            $result = self::request( 'sendMessage', $body );
        }

        return $result;
    }

    /** طول UTF-16 یک رشته (مطابق فرمت روبیکا) */
    private static function utf16_len( string $str ): int {
        $len = 0;
        $bytes = mb_str_split( $str, 1, 'UTF-8' );
        foreach ( $bytes as $char ) {
            $len += ( mb_ord( $char, 'UTF-8' ) > 0xFFFF ) ? 2 : 1;
        }
        return $len;
    }

    /** wrapper عمومی برای محاسبه طول UTF-16 */
    public static function utf16_length( string $str ): int {
        return self::utf16_len( $str );
    }

    /**
     * ارسال پیام که هر خط آن یک «نقل‌قول + بولد + لینک‌دار» است.
     * یعنی روی همان بازه‌ی متن، هم‌زمان سه part (Quote، Bold، Link) ست می‌شود
     * تا متنِ نمایشی بولد و داخلِ نقل‌قول باشد و با لمسِ آن، کاربر به URL هدایت شود.
     * می‌توان یک متنِ مقدمه ($prefix) و یک متنِ پایانی ($suffix) ساده (بدون فرمت) هم افزود.
     *
     * @param array  $links  آرایه‌ای از [ 'label' => 'متن نمایشی', 'url' => 'https://...' ]
     * @param string $prefix متنِ ساده‌ی پیش از لینک‌ها (اختیاری)
     * @param string $suffix متنِ ساده‌ی پس از لینک‌ها (اختیاری)
     */
    public static function send_quoted_links( string $chat_id, array $links, ?array $inline_keypad = null, ?array $chat_keypad = null, string $prefix = '', string $suffix = '' ): array {
        list( $inline_keypad, $chat_keypad ) = self::apply_button_mode( $chat_id, $inline_keypad, $chat_keypad, false );

        $clean     = '';
        $utf16_off = 0;
        $parts     = array();

        // مقدمه (متن ساده) + یک خط فاصله
        if ( $prefix !== '' ) {
            $block      = $prefix . "\n\n";
            $clean     .= $block;
            $utf16_off += self::utf16_len( $block );
        }

        $count = count( $links );
        $idx   = 0;
        foreach ( $links as $row ) {
            $label = isset( $row['label'] ) ? (string) $row['label'] : '';
            $url   = isset( $row['url'] )   ? (string) $row['url']   : '';
            if ( $label === '' || $url === '' ) { $idx++; continue; }

            $len = self::utf16_len( $label );

            // سه part روی همان بازه: نقل‌قول، بولد و لینک
            $parts[] = array( 'type' => 'Quote', 'from_index' => $utf16_off, 'length' => $len );
            $parts[] = array( 'type' => 'Bold',  'from_index' => $utf16_off, 'length' => $len );
            $parts[] = array(
                'type'       => 'Link',
                'from_index' => $utf16_off,
                'length'     => $len,
                'link_url'   => $url,
                'link'       => array(
                    'type'           => 'hyperlink',
                    'hyperlink_data' => array( 'url' => $url ),
                ),
            );

            $clean     .= $label;
            $utf16_off += $len;

            // فاصله‌ی بین خطوط
            if ( $idx < $count - 1 ) {
                $clean     .= "\n";
                $utf16_off += 1;
            }
            $idx++;
        }

        // متن پایانی (ساده) + یک خط فاصله پیش از آن
        if ( $suffix !== '' ) {
            $block      = "\n\n" . $suffix;
            $clean     .= $block;
            $utf16_off += self::utf16_len( $block );
        }

        $body = array(
            'chat_id'              => $chat_id,
            'text'                 => $clean,
            'disable_notification' => false,
        );
        if ( ! empty( $parts ) ) {
            $body['metadata'] = array( 'meta_data_parts' => $parts );
        }
        if ( $inline_keypad ) {
            $body['inline_keypad'] = $inline_keypad;
        }
        if ( $chat_keypad ) {
            $body['chat_keypad']      = $chat_keypad;
            $body['chat_keypad_type'] = 'New';
        }

        $result = self::request( 'sendMessage', $body );

        // fallback: اگه metadata رد شد، متن را با لینک‌های آشکار بفرست
        if ( ! $result['ok'] && ! empty( $parts ) ) {
            $fallback = ( $prefix !== '' ) ? $prefix . "\n\n" : '';
            foreach ( $links as $row ) {
                $label = isset( $row['label'] ) ? (string) $row['label'] : '';
                $url   = isset( $row['url'] )   ? (string) $row['url']   : '';
                if ( $label === '' || $url === '' ) continue;
                $fallback .= $label . "\n" . $url . "\n\n";
            }
            $fallback = rtrim( $fallback, "\n" );
            if ( $suffix !== '' ) $fallback .= "\n\n" . $suffix;
            $body['text'] = $fallback;
            unset( $body['metadata'] );
            $result = self::request( 'sendMessage', $body );
        }

        return $result;
    }

    /** wrapper عمومی برای ارسال مستقیم به API */
    public static function send_raw( string $method, array $body ): array {
        return self::request( $method, $body );
    }

    public static function delete_message( string $chat_id, string $message_id ): array {
        return self::request('deleteMessage', [
            'chat_id'    => $chat_id,
            'message_id' => $message_id,
        ]);
    }

    public static function edit_message( string $chat_id, string $message_id, string $text, ?array $inline_keypad = null ): array {
        $body = [
            'chat_id'    => $chat_id,
            'message_id' => $message_id,
            'text'       => self::strip_markdown( $text ),
        ];
        if ( $inline_keypad ) {
            $body['inline_keypad'] = $inline_keypad;
        }
        return self::request('editMessageText', $body);
    }

    public static function set_webhook( string $url ): array {
        // روبیکا دو نوع endpoint مجزا داره:
        //   ReceiveUpdate        → پیام‌ها و کلیک دکمه‌های chat_keypad (کیبورد پایین)
        //   ReceiveInlineMessage → کلیک دکمه‌های شیشه‌ای (inline)
        // برای اینکه دکمه‌های شیشه‌ای واکنش بدن، هر دو باید روی همین URL ثبت بشن.

        // ۱) ثبت ReceiveUpdate (الزامی)
        $update_res = self::register_endpoint( $url, 'ReceiveUpdate' );
        if ( ! $update_res['ok'] ) {
            return $update_res;
        }

        // ۲) ثبت ReceiveInlineMessage (برای دکمه‌های شیشه‌ای)
        $inline_res = self::register_endpoint( $url, 'ReceiveInlineMessage' );
        update_option( 'grb_inline_endpoint_ok', $inline_res['ok'] ? 1 : 0 );

        $update_res['inline_ok'] = $inline_res['ok'];
        if ( ! $inline_res['ok'] ) {
            $update_res['inline_error'] = $inline_res['error'] ?? '';
        }
        return $update_res;
    }

    /**
     * ثبت یک endpoint مشخص — چند variant از نام متد روبیکا رو امتحان می‌کنه
     */
    private static function register_endpoint( string $url, string $endpoint_type ): array {
        $attempts = [
            [ 'method' => 'updateBotEndpoint',  'body' => ['url'=>$url, 'endpoint_type'=>$endpoint_type] ],
            [ 'method' => 'updateBotEndpoints', 'body' => ['url'=>$url, 'endpoint_type'=>$endpoint_type] ],
            [ 'method' => 'updateBotEndpoints', 'body' => ['url'=>$url, 'type'=>$endpoint_type] ],
            [ 'method' => 'setEndpoint',        'body' => ['url'=>$url, 'endpoint_type'=>$endpoint_type] ],
        ];

        // setWebhook (تلگرام‌وار) فقط برای آپدیت‌های معمولی معنی داره
        if ( $endpoint_type === 'ReceiveUpdate' ) {
            $attempts[] = [ 'method' => 'setWebhook', 'body' => ['url'=>$url] ];
        }

        $last = null;
        foreach ( $attempts as $a ) {
            $res = self::request( $a['method'], $a['body'] );
            if ( $res['ok'] ) {
                update_option('grb_webhook_method_used', $a['method']);
                return $res;
            }
            $last = $res;
            $last['error'] = "روش {$a['method']} ({$endpoint_type}): " . ($res['error'] ?? '');
        }

        return $last ?: ['ok'=>false, 'data'=>null, 'error'=>"ثبت {$endpoint_type} ناموفق بود", 'raw'=>''];
    }

    public static function get_me(): array {
        return self::request('getMe', []);
    }

    /**
     * گرفتن URL مستقیم یک فایل از روی file_id
     * در روبیکا، endpoint استاندارد getFile با file_id
     * پاسخ: ['ok'=>true, 'data'=>['file_url'=>'https://...']]
     */
    public static function get_file( string $file_id ): array {
        return self::request('getFile', ['file_id' => $file_id]);
    }

    /**
     * دانلود محتوای فایل از URL برگشتی getFile
     * پاسخ: ['ok'=>true, 'bytes'=>'...', 'ext'=>'jpg']
     */
    public static function download_file( string $file_url ): array {
        if ( ! $file_url ) return ['ok'=>false, 'error'=>'file_url خالی'];

        $res = wp_remote_get( $file_url, [ 'timeout' => 30 ]);
        if ( is_wp_error($res) ) {
            return ['ok'=>false, 'error'=>$res->get_error_message()];
        }
        $code = wp_remote_retrieve_response_code($res);
        if ( $code !== 200 ) {
            return ['ok'=>false, 'error'=>"HTTP {$code}"];
        }
        $bytes = wp_remote_retrieve_body($res);
        if ( $bytes === '' ) {
            return ['ok'=>false, 'error'=>'محتوای فایل خالی'];
        }

        // پسوند را از URL یا content-type تشخیص بدیم
        $ext = pathinfo( parse_url($file_url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION );
        if ( ! $ext ) {
            $ct = strtolower( (string) wp_remote_retrieve_header($res, 'content-type') );
            $ct_map = [
                'png'  => 'png',  'webp' => 'webp', 'gif'  => 'gif',
                'jpeg' => 'jpg',  'jpg'  => 'jpg',
                'mp4'  => 'mp4',  'webm' => 'webm', 'quicktime' => 'mov',
                'ogg'  => 'ogg',  'oga'  => 'ogg',  'opus' => 'ogg',
                'mpeg' => 'mp3',  'mp3'  => 'mp3',
                'wav'  => 'wav',  'aac'  => 'm4a',  'mp4a' => 'm4a', 'm4a' => 'm4a',
            ];
            foreach ( $ct_map as $needle => $e ) {
                if ( strpos( $ct, $needle ) !== false ) { $ext = $e; break; }
            }
            if ( ! $ext ) {
                // تشخیص از روی امضای باینری (magic bytes)
                $head = substr( $bytes, 0, 12 );
                if ( strpos( $head, 'OggS' ) === 0 )                          $ext = 'ogg';
                elseif ( strpos( $head, 'GIF8' ) === 0 )                      $ext = 'gif';
                elseif ( strpos( $head, "\x89PNG" ) === 0 )                   $ext = 'png';
                elseif ( substr( $head, 0, 2 ) === "\xFF\xD8" )               $ext = 'jpg';
                elseif ( substr( $head, 0, 4 ) === 'RIFF' && substr( $bytes, 8, 4 ) === 'WEBP' ) $ext = 'webp';
                elseif ( substr( $head, 4, 4 ) === 'ftyp' )                   $ext = 'mp4';
                elseif ( substr( $head, 0, 3 ) === 'ID3' || substr( $head, 0, 2 ) === "\xFF\xFB" ) $ext = 'mp3';
                else $ext = 'jpg';
            }
        }
        return ['ok'=>true, 'bytes'=>$bytes, 'ext'=>$ext];
    }

    /**
     * گرفتن webhook فعلی ثبت‌شده در روبیکا (برای دیباگ)
     */
    public static function get_endpoints(): array {
        return self::request('getMyEndpoints', []);
    }

    // ─── ارسال فایل (عکس/ویدیو) به کاربر ─────────────────────────────────
    // فرآیند سه‌مرحله‌ای طبق مستندات روبیکا:
    //   ۱) requestSendFile(type) → upload_url
    //   ۲) آپلود محتوای فایل به upload_url → file_id
    //   ۳) sendFile(chat_id, file_id) → ارسال به کاربر

    /**
     * مرحله ۱: درخواست URL آپلود
     * @param string $type یکی از: File, Image, Video, Voice, Music, Gif
     * @return array ['ok'=>bool, 'upload_url'=>string, 'error'=>string|null]
     */
    public static function request_send_file( string $type = 'File' ): array {
        $res = self::request('requestSendFile', [ 'type' => $type ]);
        if ( ! $res['ok'] ) {
            return [ 'ok'=>false, 'upload_url'=>'', 'error'=>$res['error'] ?? 'خطا در requestSendFile' ];
        }
        $url = (string)( $res['data']['upload_url'] ?? '' );
        if ( ! $url ) {
            return [ 'ok'=>false, 'upload_url'=>'', 'error'=>'upload_url دریافت نشد' ];
        }
        return [ 'ok'=>true, 'upload_url'=>$url, 'error'=>null ];
    }

    /**
     * مرحله ۲: آپلود محتوای فایل به upload_url
     * روبیکا فایل رو به‌صورت multipart با هدر file-name و... می‌گیره.
     * @return array ['ok'=>bool, 'file_id'=>string, 'error'=>string|null]
     */
    public static function upload_file_content( string $upload_url, string $bytes, string $file_name, string $mime = 'application/octet-stream' ): array {
        if ( ! $upload_url || $bytes === '' ) {
            return [ 'ok'=>false, 'file_id'=>'', 'error'=>'پارامتر آپلود ناقص' ];
        }

        // روبیکا آپلود رو با هدرهای اختصاصی و بدنه‌ی خام می‌پذیره
        // نکته: نوعِ محتوای بخشِ فایل را application/octet-stream می‌فرستیم (مثل کلاینت رسمی rubpy)
        // چون سرورِ آپلودِ روبیکا روی فایل‌های حجیمِ ویدیویی با نوعِ video/mp4 ناپایدارتر است (502).
        // نام/پسوندِ فایل از طریق هدرِ file-name منتقل می‌شود.
        $boundary = wp_generate_password( 24, false );
        $eol = "\r\n";
        $body  = '--' . $boundary . $eol;
        $body .= 'Content-Disposition: form-data; name="file"; filename="' . $file_name . '"' . $eol;
        $body .= 'Content-Type: application/octet-stream' . $eol . $eol;
        $body .= $bytes . $eol;
        $body .= '--' . $boundary . '--' . $eol;

        $res = wp_remote_post( $upload_url, [
            'timeout' => 90,
            'headers' => [
                'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
                'file-name'    => $file_name,
            ],
            'body' => $body,
        ]);

        if ( is_wp_error($res) ) {
            return [ 'ok'=>false, 'file_id'=>'', 'error'=>$res->get_error_message() ];
        }

        $raw  = wp_remote_retrieve_body($res);
        $http = (int) wp_remote_retrieve_response_code($res);
        $data = json_decode( $raw, true );

        GRB_Database::log( null, 'out', 'upload_file', [
            'http' => $http,
            'resp' => mb_substr( (string)$raw, 0, 1000 ),
        ]);

        $file_id = '';
        if ( is_array($data) ) {
            $file_id = (string)( $data['data']['file_id'] ?? $data['file_id'] ?? '' );
        }

        if ( ! $file_id ) {
            $reason = $http !== 200 ? "HTTP {$http}" : 'file_id دریافت نشد';
            return [ 'ok'=>false, 'file_id'=>'', 'http'=>$http, 'error'=>$reason ];
        }
        return [ 'ok'=>true, 'file_id'=>$file_id, 'http'=>$http, 'error'=>null ];
    }

    /**
     * مرحله ۳: ارسال فایل آپلودشده به کاربر
     */
    public static function send_file( string $chat_id, string $file_id, string $text = '', ?array $inline_keypad = null, bool $custom_format = false, string $reply_to_message_id = '' ): array {
        $body = [
            'chat_id' => $chat_id,
            'file_id' => $file_id,
        ];
        if ( $reply_to_message_id !== '' ) {
            $body['reply_to_message_id'] = $reply_to_message_id;
        }
        $has_meta = false;
        if ( $text !== '' ) {
            if ( $custom_format ) {
                // کپشن با نشانه‌های سفارشی: «بولد» | (نقل‌قول) | {آدرس|متن}
                list( $clean, $parts ) = self::parse_custom_format( $text );
                $body['text'] = $clean;
                if ( ! empty( $parts ) ) {
                    $body['metadata'] = array( 'meta_data_parts' => $parts );
                    $has_meta = true;
                }
            } else {
                $body['text'] = self::strip_markdown( $text );
            }
        }
        if ( $inline_keypad ) {
            $body['inline_keypad'] = $inline_keypad;
        }
        $res = self::request('sendFile', $body);
        // fallback: اگه sendFile با metadata رد شد، بدون metadata دوباره بفرست
        if ( ! $res['ok'] && $has_meta ) {
            unset( $body['metadata'] );
            $res = self::request('sendFile', $body);
        }
        return $res;
    }

    /**
     * فوروارد یک پیام از یک چت به چت دیگر (برای رساندنِ عکسِ رسیدِ کاربر به ادمین).
     * نام پارامترها بین نسخه‌های روبیکا فرق داره، پس چند حالت را امتحان می‌کنیم.
     */
    public static function forward_message( string $from_chat_id, string $message_id, string $to_chat_id ): array {
        $variants = [
            [ 'from_chat_id' => $from_chat_id, 'message_id'  => $message_id, 'to_chat_id'  => $to_chat_id ],
            [ 'from_object_guid' => $from_chat_id, 'message_ids' => [ $message_id ], 'to_object_guid'  => $to_chat_id ],
            [ 'from_chat_id' => $from_chat_id, 'message_ids' => [ $message_id ], 'to_chat_id'  => $to_chat_id ],
        ];
        $last = [ 'ok' => false, 'error' => 'forward failed' ];
        foreach ( $variants as $body ) {
            $res = self::request( 'forwardMessages', $body );
            if ( ! empty($res['ok']) ) return $res;
            $last = $res;
            // اگه متد اصلاً وجود نداره، forwardMessage (مفرد) را هم امتحان کن
            $res2 = self::request( 'forwardMessage', $body );
            if ( ! empty($res2['ok']) ) return $res2;
            $last = $res2;
        }
        return $last;
    }

    /**
     * helper سطح‌بالا: یک فایل را از روی محتوای خام (bytes) برای کاربر می‌فرستد.
     * هر سه مرحله را پشت سر هم انجام می‌دهد.
     *
     * @param string $rubika_type Image | Video | File
     */
    public static function send_media_from_bytes( string $chat_id, string $bytes, string $file_name, string $rubika_type = 'File', string $caption = '', bool $custom_format = false, string $reply_to_message_id = '' ): array {
        $mime     = self::guess_mime( $file_name );
        $last_err = '';
        $attempts = 5;

        // سرورِ آپلودِ روبیکا گاهی 502/خطای موقت می‌دهد (مخصوصاً ویدیوهای حجیم)؛
        // تا ۵ بار تلاش می‌کنیم و هر بار upload_url تازه می‌گیریم (که ممکن است به
        // سرور سالم‌تری اشاره کند). فایل‌های بزرگ‌تر مکثِ بیشتری می‌گیرند.
        for ( $i = 1; $i <= $attempts; $i++ ) {
            if ( $i > 1 ) usleep( min( 2500000, 600000 * ( $i - 1 ) ) ); // 0.6s..2.5s

            $req = self::request_send_file( $rubika_type );
            if ( ! $req['ok'] ) {
                $last_err = 'مرحله ۱ (requestSendFile): ' . $req['error'];
                continue;
            }

            $up = self::upload_file_content( $req['upload_url'], $bytes, $file_name, $mime );
            if ( empty($up['ok']) ) {
                $last_err = 'مرحله ۲ (upload): ' . ( $up['error'] ?? '' );
                continue; // 502 و امثال آن → تلاش مجدد با URL تازه
            }

            $send = self::send_file( $chat_id, $up['file_id'], $caption, null, $custom_format, $reply_to_message_id );
            if ( empty($send['ok']) ) {
                $last_err = 'مرحله ۳ (sendFile): ' . ( $send['error'] ?? '' );
                continue;
            }

            return [ 'ok'=>true, 'error'=>null, 'file_id'=>$up['file_id'] ];
        }

        return [ 'ok'=>false, 'error'=>( $last_err !== '' ? $last_err : 'ارسال فایل ناموفق بود' ) ];
    }

    private static function guess_mime( string $file_name ): string {
        $ext = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
        $map = [
            'jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg', 'png'=>'image/png',
            'webp'=>'image/webp', 'gif'=>'image/gif',
            'mp4'=>'video/mp4', 'mov'=>'video/quicktime', 'mkv'=>'video/x-matroska', 'webm'=>'video/webm',
            'ogg'=>'audio/ogg', 'oga'=>'audio/ogg', 'opus'=>'audio/ogg',
            'mp3'=>'audio/mpeg', 'wav'=>'audio/wav', 'm4a'=>'audio/mp4', 'aac'=>'audio/aac',
        ];
        return $map[$ext] ?? 'application/octet-stream';
    }


    /**
     * polling به عنوان جایگزین webhook
     * اگه webhook کار نکنه، می‌تونیم با cron این رو هر دقیقه صدا بزنیم
     */
    public static function get_updates( ?string $offset_id = null, int $limit = 100 ): array {
        $body = ['limit' => $limit];
        if ( $offset_id ) {
            $body['offset_id'] = $offset_id;
        }
        return self::request('getUpdates', $body);
    }

    // ─── سازنده‌های کیبورد (helper) ─────────────────────────────────────────

    public static function inline_button( string $id, string $text, string $type = 'Simple' ): array {
        return [
            'id'          => $id,
            'type'        => $type,
            'button_text' => $text,
        ];
    }

    /**
     * دکمه لینک — وقتی کلیک می‌شه کاربر به URL هدایت می‌شه
     */
    public static function link_button( string $url, string $text ): array {
        return [
            'id'           => 'link_' . substr(md5($url), 0, 8),
            'type'         => 'Link',
            'button_text'  => $text,
            'button_link'  => [
                'type'      => 'url',
                'link_url'  => $url,
            ],
        ];
    }

    public static function inline_keypad( array $rows ): array {
        return [
            'rows' => array_map( function( $btns ) {
                return [ 'buttons' => $btns ];
            }, $rows ),
        ];
    }

    /**
     * chat_keypad — دکمه‌های زیر صفحه (مثل reply keyboard تلگرام).
     * فرق اصلی با inline: کلیک‌ها به‌صورت پیام معمولی فرستاده می‌شن
     * و در polling قابل دریافتن. inline فقط با webhook کار می‌کنه.
     */
    public static function chat_keypad( array $rows, bool $resize = true, bool $one_time = false ): array {
        return [
            'rows' => array_map( function( $btns ) {
                return [ 'buttons' => $btns ];
            }, $rows ),
            'resize_keyboard' => $resize,
            'on_time_keyboard' => $one_time,
        ];
    }

    // ─── حالت دکمه‌ها: تمام‌متنی / آینه‌ای (شیشه‌ای + متنیِ هم‌زمان) ──────────

    /** آیا حالت دکمه‌های متنی فعاله؟ (همه‌ی دکمه‌های شیشه‌ای به متنی تبدیل می‌شن) */
    public static function text_button_mode(): bool {
        return (bool) get_option( 'grb_text_button_mode', 0 );
    }

    /** آیا حالت آینه‌ای فعاله؟ (دکمه‌های شیشه‌ای می‌مونن و معادلِ متنی‌شون هم در کیبورد پایین قرار می‌گیره) */
    public static function mirror_buttons_mode(): bool {
        return (bool) get_option( 'grb_mirror_buttons', 0 );
    }

    /**
     * اعمال حالتِ دکمه‌ها روی یک پیام:
     *   • حالت تمام‌متنی → دکمه‌های شیشه‌ای کلاً به کیبورد متنی تبدیل می‌شن (مگه $force_inline)
     *   • حالت آینه‌ای   → دکمه‌های شیشه‌ای می‌مونن و معادلِ متنی‌شون هم به کیبورد پایین اضافه می‌شه (fallback)
     * در هر دو حالت نگاشتِ «متن دکمه → اکشن» ذخیره می‌شه تا لمسِ متنی همون اکشنِ شیشه‌ای رو اجرا کنه.
     * خروجی: [ $inline_keypad, $chat_keypad ]
     */
    private static function apply_button_mode( string $chat_id, ?array $inline_keypad, ?array $chat_keypad, bool $force_inline = false ): array {
        if ( empty( $inline_keypad['rows'] ) ) return [ $inline_keypad, $chat_keypad ];

        // دکمه‌های مربوط به بازی‌ها: همیشه «آینه‌ای» (شیشه‌ای + متنیِ معادل) فرستاده می‌شوند.
        // این‌طور اگر دکمه‌های شیشه‌ای در کلاینت کار نکردند، همان دکمه به‌صورت متنی در پایین
        // در دسترس است و به‌لطفِ نگاشتِ «آخرین منو»، دقیقاً به بازیِ خودش وصل می‌شود.
        if ( ! $force_inline && self::keypad_has_game_buttons( $inline_keypad ) ) {
            list( $kb, $map ) = self::build_text_keypad( $inline_keypad );
            if ( $kb === null ) return [ $inline_keypad, $chat_keypad ];
            self::store_text_button_map( $chat_id, $map );
            return [ $inline_keypad, $kb ];   // شیشه‌ای + متنیِ معادل
        }

        // حالت تمام‌متنی (مگه این پیام مجبور به شیشه‌ای‌بودن باشه)
        if ( self::text_button_mode() && ! $force_inline ) {
            list( $kb, $map ) = self::build_text_keypad( $inline_keypad );
            if ( $kb === null ) return [ $inline_keypad, $chat_keypad ];
            self::store_text_button_map( $chat_id, $map );
            return [ null, $kb ];
        }

        // حالت آینه‌ای: شیشه‌ای می‌مونه + کیبورد متنیِ معادل به‌عنوان جایگزین (fallback)
        if ( self::mirror_buttons_mode() ) {
            list( $kb, $map ) = self::build_text_keypad( $inline_keypad );
            if ( $kb === null ) return [ $inline_keypad, $chat_keypad ];
            self::store_text_button_map( $chat_id, $map );
            return [ $inline_keypad, $kb ];
        }

        // پیش‌فرض: بدون تغییر (فقط شیشه‌ای)
        return [ $inline_keypad, $chat_keypad ];
    }

    /** آیا این کیبورد شاملِ دکمه‌های مربوط به بازی‌هاست؟ */
    private static function keypad_has_game_buttons( ?array $inline_keypad ): bool {
        if ( empty( $inline_keypad['rows'] ) ) return false;
        foreach ( $inline_keypad['rows'] as $row ) {
            $btns = $row['buttons'] ?? [];
            if ( ! is_array( $btns ) ) continue;
            foreach ( $btns as $b ) {
                $id = (string) ( $b['id'] ?? '' );
                if ( preg_match( '/^(game|mafia|spy|wb|em|quiz|q20|magic|td|tdp):/', $id ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * از روی یک inline_keypad، یک chat_keypad معادل + نگاشتِ «متن دکمه → اکشن» می‌سازه.
     * خروجی: [ ?array $chat_keypad, array $map ]
     */
    private static function build_text_keypad( array $inline_keypad ): array {
        $kb_rows = [];
        $map     = [];

        foreach ( $inline_keypad['rows'] as $row ) {
            $btns = $row['buttons'] ?? [];
            if ( ! is_array( $btns ) || ! $btns ) continue;
            $new_row = [];
            foreach ( $btns as $b ) {
                $label = (string) ( $b['button_text'] ?? '' );
                if ( $label === '' ) continue;
                // همون ساختار دکمه برای کیبورد متنی استفاده می‌شه (روبیکا فقط متن رو برمی‌گردونه)
                $new_row[] = self::inline_button( (string) ( $b['id'] ?? $label ), $label );

                $key = self::norm_label( $label );
                if ( $key === '' ) continue;
                if ( ( $b['type'] ?? 'Simple' ) === 'Link' && ! empty( $b['button_link']['link_url'] ) ) {
                    $map[ $key ] = '__link:' . $b['button_link']['link_url'];
                } else {
                    $map[ $key ] = (string) ( $b['id'] ?? '' );
                }
            }
            if ( $new_row ) $kb_rows[] = $new_row;
        }

        if ( ! $kb_rows ) return [ null, [] ];
        return [ self::chat_keypad( $kb_rows ), $map ];
    }

    /** ذخیره‌ی نگاشتِ «متن دکمه → اکشن» برای یک کاربر (ادغام با نگاشت قبلی) */
    private static function store_text_button_map( string $chat_id, array $map ): void {
        if ( $chat_id === '' || ! $map ) return;
        $k   = 'grb_tbmap_' . substr( md5( $chat_id ), 0, 20 );
        $cur = get_transient( $k );
        if ( ! is_array( $cur ) ) $cur = [];
        $merged = array_merge( $cur, $map );          // دکمه‌های جدید روی قبلی‌ها اولویت دارن
        if ( count( $merged ) > 300 ) {
            $merged = array_slice( $merged, -300, null, true );
        }
        set_transient( $k, $merged, 3 * HOUR_IN_SECONDS );
    }

    /** پیدا کردن اکشنِ متناظر با متنِ یک دکمه‌ی متنی (برمی‌گردونه button_id یا '') */
    public static function lookup_text_button( string $chat_id, string $label ): string {
        if ( $chat_id === '' ) return '';
        $k   = 'grb_tbmap_' . substr( md5( $chat_id ), 0, 20 );
        $map = get_transient( $k );
        if ( ! is_array( $map ) ) return '';
        $key = self::norm_label( $label );
        return isset( $map[ $key ] ) ? (string) $map[ $key ] : '';
    }

    /**
     * ثبتِ دستیِ نگاشتِ «متنِ دکمه → اکشن» برای یک کاربر.
     * وقتی یک ماژول خودش chat_keypad می‌سازد (مستقل از حالتِ سراسری)، با این متد
     * نگاشت را ثبت می‌کند تا لمسِ متنیِ دکمه‌ها در دیسپچر به button_id تبدیل شود.
     * ورودی: [ 'متنِ دکمه' => 'action_id', ... ]
     */
    public static function remember_text_buttons( string $chat_id, array $label_to_id ): void {
        if ( $chat_id === '' || ! $label_to_id ) return;
        $map = [];
        foreach ( $label_to_id as $label => $id ) {
            $id  = (string) $id;
            $key = self::norm_label( (string) $label );
            if ( $key === '' || $id === '' ) continue;
            $map[ $key ] = $id;
        }
        if ( $map ) self::store_text_button_map( $chat_id, $map );
    }

    /** حذفِ کاملِ نگاشتِ «متنِ دکمه → اکشن» یک کاربر (مثلاً موقعِ خروج از فازِ کیبوردی) */
    public static function forget_text_buttons( string $chat_id ): void {
        if ( $chat_id === '' ) return;
        delete_transient( 'grb_tbmap_' . substr( md5( $chat_id ), 0, 20 ) );
    }

    /** نرمال‌سازی متن دکمه — هم‌تراز با GRB_Bot::normalize_text تا لمس‌ها درست تطبیق بخورن */
    private static function norm_label( string $s ): string {
        $s = preg_replace( '/[\x{1F000}-\x{1FFFF}]/u', '', $s );
        $s = preg_replace( '/[\x{2600}-\x{27BF}]/u', '', $s );
        $s = preg_replace( '/[\x{FE00}-\x{FE0F}]/u', '', $s );
        $s = preg_replace( '/[\x{200B}-\x{200F}]/u', '', $s );
        $s = preg_replace( '/[\x{202A}-\x{202E}]/u', '', $s );
        $s = preg_replace( '/[\x{2060}-\x{2069}]/u', '', $s );
        $s = preg_replace( '/\s+/u', ' ', $s );
        return mb_strtolower( trim( (string) $s ) );
    }
}
