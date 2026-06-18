<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GRB_Instagram — دانلودر اینستاگرام از طریق RapidAPI
 *
 * پشتیبانی از:
 *  - پست (عکس، ویدیو، کاروسل)
 *  - ریلز
 *  - استوری (نیاز به یوزرنیم)
 *  - هایلایت (نیاز به یوزرنیم)
 *  - عکس پروفایل (نیاز به یوزرنیم)
 *
 * API: instagram-downloader2 از RapidAPI (emadtoranji6)
 * مستندات: https://rapidapi.com/emadtoranji6/api/instagram-downloader2
 */
class GRB_Instagram {

    const OPT_ENABLED    = 'grb_instagram_enabled';
    const OPT_API_KEY    = 'grb_instagram_rapidapi_key';
    const OPT_QUOTA      = 'grb_instagram_use_rubino_quota'; // استفاده از سهمیه روبینو

    const API_HOST = 'instagram-downloader2.p.rapidapi.com';
    const API_BASE = 'https://instagram-downloader2.p.rapidapi.com';

    // ─── تنظیمات ───────────────────────────────────────────────────────────

    public static function is_enabled(): bool {
        return (bool) get_option( self::OPT_ENABLED, 0 );
    }

    public static function get_api_key(): string {
        return (string) get_option( self::OPT_API_KEY, '' );
    }

    public static function use_rubino_quota(): bool {
        return (bool) get_option( self::OPT_QUOTA, 1 );
    }

    public static function has_api_key(): bool {
        return self::get_api_key() !== '';
    }

    // ─── تشخیص نوع لینک ────────────────────────────────────────────────────

    /**
     * آیا این متن شبیه لینک اینستاگرام است؟
     */
    public static function looks_like_instagram_link( string $text ): bool {
        $text = trim( $text );
        return (bool) preg_match(
            '#^https?://(www\.)?instagram\.com/(p|reel|reels|tv|stories|s/|highlights?)/#i',
            $text
        );
    }

    /**
     * آیا این متن یوزرنیم اینستاگرام است؟ (برای استوری/هایلایت/پروفایل)
     */
    public static function looks_like_username( string $text ): bool {
        $text = ltrim( trim($text), '@' );
        return (bool) preg_match( '/^[a-zA-Z0-9._]{1,30}$/', $text );
    }

    /**
     * نوع محتوا را از روی لینک تشخیص می‌دهد
     * @return string 'post'|'reel'|'story_url'|'highlight_url'|'unknown'
     */
    public static function detect_link_type( string $url ): string {
        if ( preg_match('#instagram\.com/(p|tv)/#i', $url) )         return 'post';
        if ( preg_match('#instagram\.com/reels?/#i', $url) )          return 'reel';
        if ( preg_match('#instagram\.com/stories/#i', $url) )         return 'story_url';
        if ( preg_match('#instagram\.com/(s/|highlights?)/#i', $url) ) return 'highlight_url';
        return 'unknown';
    }

    // ─── درخواست به API ─────────────────────────────────────────────────────

    /**
     * helper: ارسال درخواست به RapidAPI
     * @return array ['ok'=>bool, 'data'=>array, 'error'=>string|null]
     */
    private static function api_request( string $endpoint, array $params = [] ): array {
        $key = self::get_api_key();
        if ( ! $key ) {
            return [ 'ok'=>false, 'data'=>[], 'error'=>'کلید API اینستاگرام تنظیم نشده' ];
        }

        $url = self::API_BASE . $endpoint;
        if ( $params ) {
            $url .= '?' . http_build_query( $params );
        }

        $response = wp_remote_get( $url, [
            'timeout' => 20,
            'headers' => [
                'x-rapidapi-host' => self::API_HOST,
                'x-rapidapi-key'  => $key,
            ],
        ]);

        if ( is_wp_error($response) ) {
            return [ 'ok'=>false, 'data'=>[], 'error'=>$response->get_error_message() ];
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );

        if ( $code === 429 ) {
            return [ 'ok'=>false, 'data'=>[], 'error'=>'محدودیت API: تعداد درخواست‌ها بیش از حد مجاز' ];
        }
        if ( $code !== 200 || ! is_array($data) ) {
            return [ 'ok'=>false, 'data'=>[], 'error'=>"خطای API (HTTP {$code})" ];
        }

        return [ 'ok'=>true, 'data'=>$data, 'error'=>null ];
    }

    // ─── دانلود پست / ریلز (با لینک) ──────────────────────────────────────

    /**
     * دانلود پست یا ریلز از روی لینک
     * @return array ['ok'=>bool, 'media'=>[['url'=>..., 'type'=>'image'|'video']], 'error'=>string|null]
     */
    public static function download_by_url( string $url ): array {
        $res = self::api_request( '/download', [ 'url' => $url ] );
        if ( ! $res['ok'] ) {
            return [ 'ok'=>false, 'media'=>[], 'error'=>$res['error'] ];
        }

        $data  = $res['data'];
        $media = [];

        // پست تکی (عکس یا ویدیو)
        if ( ! empty($data['url']) ) {
            $type = self::guess_media_type( $data['url'], $data['type'] ?? '' );
            $media[] = [ 'url'=>$data['url'], 'type'=>$type ];
        }

        // کاروسل (چند فایل)
        if ( ! empty($data['media']) && is_array($data['media']) ) {
            foreach ( $data['media'] as $item ) {
                $u = $item['url'] ?? $item['video_url'] ?? $item['image_url'] ?? '';
                if ( ! $u ) continue;
                $type = self::guess_media_type( $u, $item['type'] ?? '' );
                $media[] = [ 'url'=>$u, 'type'=>$type ];
            }
        }

        // ریلز / ویدیو مستقیم
        if ( empty($media) && ! empty($data['video_url']) ) {
            $media[] = [ 'url'=>$data['video_url'], 'type'=>'video' ];
        }

        if ( empty($media) ) {
            return [ 'ok'=>false, 'media'=>[], 'error'=>'محتوایی در پاسخ API یافت نشد' ];
        }

        return [ 'ok'=>true, 'media'=>$media, 'error'=>null ];
    }

    // ─── دانلود استوری‌ها (با یوزرنیم) ────────────────────────────────────

    /**
     * دانلود استوری‌های فعال یک کاربر
     */
    public static function download_stories( string $username ): array {
        $username = ltrim( trim($username), '@' );
        $res = self::api_request( '/story', [ 'username' => $username ] );
        if ( ! $res['ok'] ) {
            return [ 'ok'=>false, 'media'=>[], 'error'=>$res['error'] ];
        }

        $data  = $res['data'];
        $media = [];

        // ساختار احتمالی: data['stories'] یا data['items']
        $items = $data['stories'] ?? $data['items'] ?? $data['data'] ?? [];
        if ( ! is_array($items) ) $items = [];

        foreach ( $items as $item ) {
            $u    = $item['url'] ?? $item['video_url'] ?? $item['image_url'] ?? '';
            if ( ! $u ) continue;
            $type = self::guess_media_type( $u, $item['type'] ?? '' );
            $media[] = [ 'url'=>$u, 'type'=>$type ];
        }

        if ( empty($media) ) {
            return [ 'ok'=>false, 'media'=>[], 'error'=>'استوری فعالی برای این کاربر پیدا نشد' ];
        }

        return [ 'ok'=>true, 'media'=>$media, 'error'=>null ];
    }

    // ─── دانلود هایلایت‌ها (با یوزرنیم) ───────────────────────────────────

    /**
     * لیست هایلایت‌های یک کاربر
     * @return array ['ok'=>bool, 'highlights'=>[['id'=>..., 'title'=>..., 'cover'=>...]], 'error'=>...]
     */
    public static function get_highlight_list( string $username ): array {
        $username = ltrim( trim($username), '@' );
        $res = self::api_request( '/highlight', [ 'username' => $username ] );
        if ( ! $res['ok'] ) {
            return [ 'ok'=>false, 'highlights'=>[], 'error'=>$res['error'] ];
        }

        $data = $res['data'];
        $raw  = $data['highlights'] ?? $data['items'] ?? $data['data'] ?? [];
        if ( ! is_array($raw) ) $raw = [];

        $highlights = [];
        foreach ( $raw as $h ) {
            $id    = (string)( $h['id'] ?? $h['pk'] ?? '' );
            $title = (string)( $h['title'] ?? $h['name'] ?? 'هایلایت' );
            $cover = (string)( $h['cover_url'] ?? $h['thumbnail'] ?? '' );
            if ( $id ) {
                $highlights[] = [ 'id'=>$id, 'title'=>$title, 'cover'=>$cover ];
            }
        }

        if ( empty($highlights) ) {
            return [ 'ok'=>false, 'highlights'=>[], 'error'=>'هایلایتی برای این کاربر پیدا نشد' ];
        }

        return [ 'ok'=>true, 'highlights'=>$highlights, 'error'=>null ];
    }

    /**
     * دانلود آیتم‌های یک هایلایت خاص
     */
    public static function download_highlight( string $highlight_id ): array {
        $res = self::api_request( '/highlight/items', [ 'id' => $highlight_id ] );
        if ( ! $res['ok'] ) {
            return [ 'ok'=>false, 'media'=>[], 'error'=>$res['error'] ];
        }

        $data  = $res['data'];
        $items = $data['items'] ?? $data['media'] ?? $data['data'] ?? [];
        if ( ! is_array($items) ) $items = [];

        $media = [];
        foreach ( $items as $item ) {
            $u = $item['url'] ?? $item['video_url'] ?? $item['image_url'] ?? '';
            if ( ! $u ) continue;
            $type = self::guess_media_type( $u, $item['type'] ?? '' );
            $media[] = [ 'url'=>$u, 'type'=>$type ];
        }

        if ( empty($media) ) {
            return [ 'ok'=>false, 'media'=>[], 'error'=>'محتوایی در این هایلایت پیدا نشد' ];
        }

        return [ 'ok'=>true, 'media'=>$media, 'error'=>null ];
    }

    // ─── عکس پروفایل ───────────────────────────────────────────────────────

    /**
     * دانلود عکس پروفایل با کیفیت HD
     */
    public static function download_profile_pic( string $username ): array {
        $username = ltrim( trim($username), '@' );
        $res = self::api_request( '/profile-picture', [ 'username' => $username ] );
        if ( ! $res['ok'] ) {
            return [ 'ok'=>false, 'media'=>[], 'error'=>$res['error'] ];
        }

        $data = $res['data'];
        $url  = $data['hd_url'] ?? $data['url'] ?? $data['profile_pic_url_hd'] ?? $data['profile_pic_url'] ?? '';

        if ( ! $url ) {
            return [ 'ok'=>false, 'media'=>[], 'error'=>'عکس پروفایل پیدا نشد' ];
        }

        return [ 'ok'=>true, 'media'=>[ ['url'=>$url, 'type'=>'image'] ], 'error'=>null ];
    }

    // ─── helper ─────────────────────────────────────────────────────────────

    private static function guess_media_type( string $url, string $hint = '' ): string {
        $hint = strtolower( $hint );
        if ( in_array( $hint, ['video', 'reel', 'igtv'], true ) ) return 'video';
        if ( in_array( $hint, ['image', 'photo', 'picture'], true ) ) return 'image';
        // از روی پسوند URL
        $path = parse_url( $url, PHP_URL_PATH ) ?? '';
        $ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
        if ( in_array( $ext, ['mp4','mov','webm'], true ) ) return 'video';
        return 'image';
    }
}
