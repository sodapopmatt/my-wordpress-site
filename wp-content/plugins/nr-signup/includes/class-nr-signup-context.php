<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Turns a submission (form body + server headers + cookies) into clean,
 * validated values. Pure functions only, so they are easy to test.
 */
class NR_Signup_Context {

    const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    /*
     * Mistyped email domains, treated as invalid. The browser gets the same
     * rules (email_rules()) so it can say "invalid" instantly.
     */

    /** Misspelled provider names (the part after @), with any ending. */
    const EMAIL_TYPO_NAMES = [
        'gmai', 'gmial', 'gmal', 'gamil', 'gnail', 'gmaill', 'gmaul', 'gmil', 'gmali', 'gmsil', 'gmaik', 'gmao',
        'gmaiil', 'gmaii', 'gmall', 'gmeil', 'gmajl', 'gmaol', 'gmqil', 'gmzil', 'gmwil', 'gimail', 'gmaile', 'gml',
        'yaho', 'yahooo', 'yhoo', 'yahho', 'yaoo', 'yahpo', 'yshoo', 'yaboo', 'yajoo', 'uahoo', 'tahoo', 'yhaoo', 'yahoi',
        'hotmial', 'hotmai', 'hotmal', 'hotmil', 'hotamil', 'hptmail', 'hotmaill', 'hotnail', 'hormail', 'hotmali', 'homail', 'htomail',
        'outlok', 'outloo', 'outlool', 'oulook', 'outllok', 'outloook', 'outlookk', 'otlook', 'putlook',
        'iclod', 'icoud', 'icluod', 'iclould', 'icloude', 'icload', 'iclud', 'iclooud', 'icould', 'icloid',
        'aoll', 'comcat', 'comcst', 'comast', 'concast', 'sbcgloabl', 'sbcgobal', 'sbglobal',
    ];

    /** Endings that are not real (".con", ".cmo", ...): invalid for any domain. */
    const EMAIL_FAKE_TLDS = [
        'con', 'cmo', 'ocm', 'vom', 'xom', 'cim', 'comm', 'coom', 'cpm', 'cok', 'cmm', 'comn', 'clm', 'ccom', 'coim',
        'ner', 'nte', 'nett', 'met', 'ogr', 'orh', 'prg',
    ];

    /** Providers that only use one ending: gmail.co, gmail.cm, icloud.co ... are invalid. */
    const EMAIL_ONE_TLD = ['gmail' => 'com', 'googlemail' => 'com', 'icloud' => 'com'];

    /** Big providers where name + one of EMAIL_PROVIDER_BAD_TLDS (yahoo.co, hotmail.cm) is a typo. */
    const EMAIL_PROVIDERS = [
        'yahoo', 'ymail', 'rocketmail', 'hotmail', 'outlook', 'live', 'msn', 'aol', 'comcast', 'sbcglobal',
        'att', 'verizon', 'charter', 'cox', 'earthlink', 'me', 'mac',
    ];
    const EMAIL_PROVIDER_BAD_TLDS = ['co', 'cm', 'om'];

    /**
     * @return array{email:string, ip:string, user_agent:string, geo:array, fbp:string, fbc:string,
     *               visitor_id:string, source_url:string, referrer:string, location:string, utm:array}
     */
    public static function build(array $params, array $server, array $cookies, ?int $now_ms = null): array {
        $now_ms = $now_ms ?? (int) round(microtime(true) * 1000);

        $source_url = self::same_site_url((string) ($params['page_url'] ?? ''));
        if ($source_url === '') {
            $source_url = self::same_site_url(self::cookie($cookies, 'signup_page'));
        }

        $stored = self::stored_attribution($cookies);

        // UTMs: the page the form is on > the attribution cookie > the old WPBakery cookies.
        $utm = self::clean_utm(is_array($params['utm'] ?? null) ? $params['utm'] : []);
        if (!$utm && $source_url !== '') {
            $from_url = [];
            foreach (self::UTM_KEYS as $key) {
                $from_url[$key] = self::query_param($source_url, $key);
            }
            $utm = self::clean_utm($from_url);
        }
        if (!$utm) {
            $utm = self::clean_utm($stored['utm'] ?? []);
        }
        if (!$utm) {
            $legacy = [];
            foreach (self::UTM_KEYS as $key) {
                $legacy[$key] = self::cookie($cookies, $key);
            }
            $utm = self::clean_utm($legacy);
        }

        $referrer = self::external_url((string) ($params['referrer'] ?? ''));
        if ($referrer === '') {
            $referrer = self::external_url((string) ($stored['referrer'] ?? ''));
        }
        if ($referrer === '') {
            $referrer = self::external_url(self::cookie($cookies, 'referring_site'));
        }

        // Meta click ID: the browser's value > cookie > build it from fbclid on the form page.
        $fbc = self::valid_fbc((string) ($params['fbc'] ?? ''));
        if ($fbc === '') {
            $fbc = self::valid_fbc(self::cookie($cookies, '_fbc'));
        }
        if ($fbc === '' && $source_url !== '') {
            $fbclid = self::query_param($source_url, 'fbclid');
            if (self::valid_fbclid($fbclid)) {
                $fbc = 'fb.1.' . $now_ms . '.' . $fbclid;
            }
        }

        $fbp = self::valid_fbp((string) ($params['fbp'] ?? ''));
        if ($fbp === '') {
            $fbp = self::valid_fbp(self::cookie($cookies, '_fbp'));
        }

        $visitor_id = self::cookie($cookies, 'nr_vid');
        if (!self::valid_uuid($visitor_id)) {
            $visitor_id = '';
        }

        return [
            'email'      => self::normalize_email((string) ($params['email'] ?? '')),
            'ip'         => self::client_ip($server),
            'user_agent' => self::user_agent($server),
            'geo'        => self::geo($server),
            'fbp'        => $fbp,
            'fbc'        => $fbc,
            'visitor_id' => $visitor_id,
            'source_url' => $source_url,
            'referrer'   => $referrer,
            'location'   => self::clean_slug((string) ($params['location'] ?? '')),
            'utm'        => $utm,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Email                                                               */
    /* ------------------------------------------------------------------ */

    /** Lowercased, trimmed email, or '' if it isn't a valid address. */
    public static function normalize_email(string $email): string {
        $email = strtolower(trim($email));
        if ($email === '' || strlen($email) > 191) {
            return '';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !is_email($email)) {
            return '';
        }
        if (!self::valid_email_domain(substr(strrchr($email, '@'), 1))) {
            return '';
        }
        return $email;
    }

    /** A real-looking domain: has a dot, a letters-only ending, and isn't a known typo. Mirrors validDomain() in nr-signup.js. */
    public static function valid_email_domain(string $domain): bool {
        $domain = strtolower($domain);
        $labels = explode('.', $domain);
        if (count($labels) < 2) {
            return false; // filter_var accepts "a@localhost"
        }
        $name = $labels[0];
        $tld  = end($labels);

        if (!preg_match('/^[a-z]{2,}$/', $tld) || in_array($tld, self::EMAIL_FAKE_TLDS, true)) {
            return false;
        }
        if (in_array($name, self::EMAIL_TYPO_NAMES, true)) {
            return false;
        }
        if (isset(self::EMAIL_ONE_TLD[$name]) && $domain !== $name . '.' . self::EMAIL_ONE_TLD[$name]) {
            return false;
        }
        if (count($labels) === 2 && in_array($name, self::EMAIL_PROVIDERS, true) && in_array($tld, self::EMAIL_PROVIDER_BAD_TLDS, true)) {
            return false;
        }
        return true;
    }

    /** The same rules, for the browser. */
    public static function email_rules(): array {
        return [
            'typoNames'       => self::EMAIL_TYPO_NAMES,
            'fakeTlds'        => self::EMAIL_FAKE_TLDS,
            'oneTld'          => self::EMAIL_ONE_TLD,
            'providers'       => self::EMAIL_PROVIDERS,
            'providerBadTlds' => self::EMAIL_PROVIDER_BAD_TLDS,
        ];
    }

    public static function hash(string $value): string {
        return hash('sha256', $value);
    }

    /* ------------------------------------------------------------------ */
    /* Network                                                             */
    /* ------------------------------------------------------------------ */

    public static function client_ip(array $server): string {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
            if (empty($server[$key]) || !is_string($server[$key])) {
                continue;
            }
            $candidate = trim(explode(',', $server[$key])[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }
        return '';
    }

    public static function user_agent(array $server): string {
        $ua = isset($server['HTTP_USER_AGENT']) && is_string($server['HTTP_USER_AGENT']) ? $server['HTTP_USER_AGENT'] : '';
        return substr(trim(preg_replace('/[\x00-\x1F\x7F]/', '', $ua)), 0, 512);
    }

    public static function device(string $user_agent): string {
        return preg_match('/mobile|android|iphone|ipad|ipod/i', $user_agent) ? 'Mobile' : 'Desktop';
    }

    /**
     * Location from Cloudflare's visitor location headers
     * (Cloudflare → Rules → Managed Transforms → "Add visitor location headers").
     * Replaces the old ip-api.com lookup: no extra request, no third party.
     */
    public static function geo(array $server): array {
        $get = function ($key) use ($server) {
            $v = isset($server[$key]) && is_string($server[$key]) ? trim($server[$key]) : '';
            return substr(preg_replace('/[\x00-\x1F\x7F<>"]/', '', $v), 0, 100);
        };

        $country = strtoupper($get('HTTP_CF_IPCOUNTRY'));
        if (!preg_match('/^[A-Z]{2}$/', $country) || in_array($country, ['XX', 'T1'], true)) {
            $country = '';
        }

        $region = strtoupper($get('HTTP_CF_REGION_CODE'));
        if (!preg_match('/^[A-Z0-9]{1,3}$/', $region)) {
            $region = '';
        }

        return [
            'city'    => $get('HTTP_CF_IPCITY'),
            'region'  => $region,
            'zip'     => substr($get('HTTP_CF_POSTAL_CODE'), 0, 20),
            'country' => $country,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Meta identifiers                                                    */
    /* ------------------------------------------------------------------ */

    public static function valid_fbc(string $value): string {
        $value = trim($value);
        return preg_match('/^fb\.\d\.\d{10,13}\.[A-Za-z0-9_\-]{10,500}$/', $value) ? $value : '';
    }

    public static function valid_fbp(string $value): string {
        $value = trim($value);
        return preg_match('/^fb\.\d\.\d{10,13}\.\d{1,20}$/', $value) ? $value : '';
    }

    public static function valid_fbclid(string $value): bool {
        return (bool) preg_match('/^[A-Za-z0-9_\-]{10,500}$/', $value);
    }

    public static function valid_uuid(string $value): bool {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value);
    }

    /* ------------------------------------------------------------------ */
    /* Meta user_data normalisation (before hashing)                       */
    /* ------------------------------------------------------------------ */

    public static function meta_city(string $city): string {
        $city = function_exists('remove_accents') ? remove_accents($city) : $city;
        return preg_replace('/[^a-z]/', '', strtolower($city));
    }

    public static function meta_state(string $region, string $country): string {
        // Meta wants the 2-letter state code; Cloudflare's region code is ISO 3166-2 (CA for California).
        return ($country === 'US' && preg_match('/^[A-Z]{2}$/', $region)) ? strtolower($region) : '';
    }

    public static function meta_zip(string $zip, string $country): string {
        $zip = strtolower(preg_replace('/[\s\-]/', '', $zip));
        if ($country === 'US') {
            return preg_match('/^\d{5}/', $zip, $m) ? $m[0] : '';
        }
        return $zip;
    }

    public static function meta_country(string $country): string {
        return preg_match('/^[A-Z]{2}$/', $country) ? strtolower($country) : '';
    }

    /* ------------------------------------------------------------------ */
    /* Attribution                                                         */
    /* ------------------------------------------------------------------ */

    public static function clean_utm(array $utm): array {
        $clean = [];
        foreach (self::UTM_KEYS as $key) {
            $value = isset($utm[$key]) && is_scalar($utm[$key]) ? (string) $utm[$key] : '';
            $value = substr(trim(sanitize_text_field($value)), 0, 191);
            if ($value !== '') {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    /** Attribution stored by the landing-page beacon (see NR_Signup_Attribution). */
    public static function stored_attribution(array $cookies): array {
        $raw = self::cookie($cookies, NR_Signup_Attribution::COOKIE_ATTR);
        if ($raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    public static function cookie(array $cookies, string $name): string {
        if (!isset($cookies[$name]) || !is_string($cookies[$name])) {
            return '';
        }
        $value = $cookies[$name];
        if (function_exists('wp_unslash')) {
            $value = wp_unslash($value);
        }
        return substr(trim($value), 0, 2048);
    }

    public static function site_host(): string {
        return strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    }

    private static function strip_www(string $host): string {
        return preg_replace('/^www\./', '', strtolower($host));
    }

    /** A URL on this site, without its fragment, or ''. */
    public static function same_site_url(string $url): string {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000) {
            return '';
        }
        $parts = wp_parse_url($url);
        if (empty($parts['host']) || empty($parts['scheme']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
            return '';
        }
        if (self::strip_www($parts['host']) !== self::strip_www(self::site_host())) {
            return '';
        }
        $url = strtok($url, '#');
        return substr(esc_url_raw($url), 0, 512);
    }

    /** A URL on another site (a real referrer), or ''. */
    public static function external_url(string $url): string {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000) {
            return '';
        }
        $parts = wp_parse_url($url);
        if (empty($parts['host']) || empty($parts['scheme']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
            return '';
        }
        if (self::strip_www($parts['host']) === self::strip_www(self::site_host())) {
            return '';
        }
        return substr(esc_url_raw($url), 0, 512);
    }

    public static function query_param(string $url, string $key): string {
        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        if ($query === '') {
            return '';
        }
        parse_str($query, $args);
        return isset($args[$key]) && is_string($args[$key]) ? $args[$key] : '';
    }

    public static function clean_slug(string $value): string {
        return substr(preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)), 0, 64);
    }
}
