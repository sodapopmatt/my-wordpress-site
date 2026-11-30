<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * First-party attribution cookies, set by the server.
 *
 * Safari (ITP) caps cookies written by JavaScript, including the Meta Pixel's
 * _fbc/_fbp, at 7 days. Cookies set by our own server in an HTTP response
 * last as long as we say. The landing-page beacon (assets/js/nr-attribution.js)
 * and every signup request call this, so ad clicks stay attributable for 90 days.
 *
 * Pages themselves are cached (LiteSpeed + Cloudflare), so this can't run on
 * page load; it runs on the beacon's uncached POST instead.
 */
class NR_Signup_Attribution {

    const COOKIE_ATTR    = 'nr_attr';
    const COOKIE_VISITOR = 'nr_vid';

    const DAYS_CLICK   = 90;
    const DAYS_VISITOR = 365;

    /**
     * Work out which cookies to (re)set.
     *
     * @return array<int, array{name:string, value:string, days:int, httponly:bool}>
     */
    public static function cookies_for(array $params, array $cookies, ?int $now_ms = null): array {
        $now_ms = $now_ms ?? (int) round(microtime(true) * 1000);
        $out    = [];

        // _fbc: keep the original click time if this is the same click; otherwise a new click.
        $fbclid   = isset($params['fbclid']) && is_string($params['fbclid']) ? trim($params['fbclid']) : '';
        $existing = NR_Signup_Context::valid_fbc(NR_Signup_Context::cookie($cookies, '_fbc'));
        if (NR_Signup_Context::valid_fbclid($fbclid)) {
            $fbc = ($existing !== '' && substr($existing, -strlen('.' . $fbclid)) === '.' . $fbclid)
                ? $existing
                : 'fb.1.' . $now_ms . '.' . $fbclid;
            $out[] = ['name' => '_fbc', 'value' => $fbc, 'days' => self::DAYS_CLICK, 'httponly' => false];
        } elseif ($existing !== '') {
            $out[] = ['name' => '_fbc', 'value' => $existing, 'days' => self::DAYS_CLICK, 'httponly' => false];
        }

        // _fbp: re-issue the Pixel's browser ID from the server so it outlives the 7-day cap.
        $fbp = NR_Signup_Context::valid_fbp(NR_Signup_Context::cookie($cookies, '_fbp'));
        if ($fbp !== '') {
            $out[] = ['name' => '_fbp', 'value' => $fbp, 'days' => self::DAYS_CLICK, 'httponly' => false];
        }

        // Campaign attribution: the latest visit that carried UTMs wins.
        $utm = NR_Signup_Context::clean_utm(is_array($params['utm'] ?? null) ? $params['utm'] : []);
        if ($utm) {
            $attr = [
                'utm'      => $utm,
                'referrer' => NR_Signup_Context::external_url((string) ($params['referrer'] ?? '')),
                'landing'  => NR_Signup_Context::same_site_url((string) ($params['landing'] ?? '')),
                'ts'       => (int) floor($now_ms / 1000),
            ];
            $out[] = ['name' => self::COOKIE_ATTR, 'value' => wp_json_encode($attr), 'days' => self::DAYS_CLICK, 'httponly' => true];
        }

        // Anonymous visitor ID, sent to Meta (hashed) as external_id.
        $visitor = NR_Signup_Context::cookie($cookies, self::COOKIE_VISITOR);
        if (!NR_Signup_Context::valid_uuid($visitor)) {
            $visitor = wp_generate_uuid4();
        }
        $out[] = ['name' => self::COOKIE_VISITOR, 'value' => $visitor, 'days' => self::DAYS_VISITOR, 'httponly' => true];

        return $out;
    }

    /**
     * Cookie domain shared with the Meta Pixel, which writes _fbc/_fbp on the
     * registrable domain (.newsnroses.com). Using the same domain overwrites
     * those cookies instead of creating duplicates.
     */
    public static function cookie_domain(string $host): string {
        $host = strtolower(trim($host));
        if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) || strpos($host, '.') === false) {
            return '';
        }
        return '.' . preg_replace('/^www\./', '', $host);
    }

    /** Send the cookies with the current response. */
    public static function apply(array $list) {
        if (headers_sent()) {
            return;
        }
        $domain = self::cookie_domain(NR_Signup_Context::site_host());
        foreach ($list as $cookie) {
            setcookie($cookie['name'], $cookie['value'], [
                'expires'  => time() + $cookie['days'] * DAY_IN_SECONDS,
                'path'     => '/',
                'domain'   => $domain,
                'secure'   => is_ssl(),
                'httponly' => $cookie['httponly'],
                'samesite' => 'Lax',
            ]);
        }
    }

    /** The visitor ID this response will set (new or existing). */
    public static function visitor_from(array $list): string {
        foreach ($list as $cookie) {
            if ($cookie['name'] === self::COOKIE_VISITOR) {
                return $cookie['value'];
            }
        }
        return '';
    }
}
