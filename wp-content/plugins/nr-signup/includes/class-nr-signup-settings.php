<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin settings.
 *
 * Lookup order for each value:
 *   1. A constant in wp-config.php (secrets only, recommended for tokens)
 *   2. This plugin's saved settings
 *   3. The old NR Beehiiv / NR Meta plugin settings, so nothing has to be re-entered
 *      (Beehiiv stops using these once you press Disconnect)
 *
 * The settings screen itself is a small app (assets/js/nr-admin-settings.js)
 * talking to NR_Signup_Admin_Api.
 */
class NR_Signup_Settings {

    const OPTION = 'nr_signup_settings';
    const PAGE   = 'nr-signup-settings';

    const DEFAULT_GRAPH_VERSION = 'v24.0';

    /** Secret fields: never sent back to the browser. */
    const SECRETS = ['beehiiv_api_key', 'meta_access_token', 'turnstile_secret_key'];

    /** Settings saved by the general "Save settings" button (Beehiiv has its own connect flow). */
    const EDITABLE = [
        'beehiiv_send_welcome' => 'bool',
        'meta_enabled'         => 'bool',
        'meta_pixel_id'        => 'text',
        'meta_access_token'    => 'secret',
        'meta_graph_version'   => 'text',
        'meta_test_event_code' => 'text',
        'meta_ldu'             => 'bool',
        'turnstile_site_key'   => 'text',
        'turnstile_secret_key' => 'secret',
        'alert_email'          => 'text',
        'redirect_url'         => 'url',
        'form_placeholder'     => 'text',
        'form_button'          => 'text',
        'form_accent'          => 'color',
        'form_button_ink'      => 'color',
    ];

    /** What the form looks like when nothing is customised. */
    const FORM_DEFAULTS = [
        'form_placeholder' => 'Enter your email',
        'form_button'      => 'Subscribe',
        'form_accent'      => '#cc0000',
        'form_button_ink'  => '#ffffff',
    ];

    const CONSTANTS = [
        'beehiiv_api_key'      => 'NR_SIGNUP_BEEHIIV_API_KEY',
        'meta_access_token'    => 'NR_SIGNUP_META_ACCESS_TOKEN',
        'turnstile_secret_key' => 'NR_SIGNUP_TURNSTILE_SECRET_KEY',
    ];

    const LEGACY_OPTIONS = [
        'beehiiv_publication_id' => 'nr_beehiiv_publication_id',
        'beehiiv_api_key'        => 'nr_beehiiv_api_key',
        'meta_pixel_id'          => 'nr_meta_pixel_id',
        'meta_access_token'      => 'nr_meta_access_token',
        'meta_graph_version'     => 'nr_meta_graph_version',
    ];

    public static function defaults(): array {
        return [
            'beehiiv_publication_id'   => '',
            'beehiiv_api_key'          => '',
            'beehiiv_publication_name' => '',
            'beehiiv_disconnected'     => '0',
            'beehiiv_send_welcome'     => '1',
            'meta_enabled'             => '1',
            'meta_pixel_id'            => '',
            'meta_access_token'        => '',
            'meta_graph_version'       => '',
            'meta_test_event_code'     => '',
            'meta_ldu'                 => '0',
            'turnstile_site_key'       => '',
            'turnstile_secret_key'     => '',
            'alert_email'              => '',
            'redirect_url'             => '',
            'form_placeholder'         => '',
            'form_button'              => '',
            'form_accent'              => '',
            'form_button_ink'          => '',
        ];
    }

    /** A form appearance setting, falling back to the built-in default. */
    public static function form(string $key): string {
        $value = self::get($key);
        return $value !== '' ? $value : (self::FORM_DEFAULTS[$key] ?? '');
    }

    /**
     * A redirect URL safe to store and print, keeping the {email} placeholder.
     * Relative paths ("/thank-you/") become full URLs on this site.
     * Returns '' if it isn't an http(s) address.
     */
    public static function clean_redirect(string $url): string {
        $url = trim($url);
        if ($url === '' || strlen($url) > 1000) {
            return '';
        }
        if ($url[0] === '/' && (strlen($url) === 1 || $url[1] !== '/')) {
            $url = home_url($url);
        }
        $token = 'NRSIGNUPEMAILTOKEN';
        $clean  = esc_url_raw(str_ireplace('{email}', $token, $url), ['http', 'https']);
        $scheme = strtolower((string) wp_parse_url($clean, PHP_URL_SCHEME));
        if ($clean === '' || !in_array($scheme, ['http', 'https'], true) || !wp_parse_url($clean, PHP_URL_HOST)) {
            return '';
        }
        return str_replace($token, '{email}', $clean);
    }

    /** Fill in {email} (URL-encoded). */
    public static function redirect_for(string $template, string $email): string {
        return str_replace('{email}', rawurlencode($email), $template);
    }

    public static function saved(): array {
        $saved = get_option(self::OPTION, []);
        return is_array($saved) ? array_merge(self::defaults(), $saved) : self::defaults();
    }

    public static function get(string $key): string {
        return self::resolve($key)['value'];
    }

    public static function enabled(string $key): bool {
        return self::get($key) === '1';
    }

    /**
     * Where a value comes from: 'constant' | 'own' | 'legacy' | 'default' | ''.
     */
    public static function source(string $key): string {
        return self::resolve($key)['source'];
    }

    public static function from_constant(string $key): bool {
        return self::source($key) === 'constant';
    }

    /** @return array{value:string, source:string} */
    private static function resolve(string $key): array {
        if (isset(self::CONSTANTS[$key]) && defined(self::CONSTANTS[$key])) {
            $value = trim((string) constant(self::CONSTANTS[$key]));
            if ($value !== '') {
                return ['value' => $value, 'source' => 'constant'];
            }
        }

        $saved = self::saved();
        $value = trim((string) ($saved[$key] ?? ''));
        if ($value !== '') {
            return ['value' => $value, 'source' => 'own'];
        }

        $is_beehiiv = strpos($key, 'beehiiv_') === 0;
        if (isset(self::LEGACY_OPTIONS[$key]) && !($is_beehiiv && $saved['beehiiv_disconnected'] === '1')) {
            $value = trim((string) get_option(self::LEGACY_OPTIONS[$key], ''));
            if ($value !== '') {
                return ['value' => $value, 'source' => 'legacy'];
            }
        }

        if ($key === 'meta_graph_version') {
            return ['value' => self::DEFAULT_GRAPH_VERSION, 'source' => 'default'];
        }

        return ['value' => '', 'source' => ''];
    }

    /** Merge raw values into the saved settings (no validation: callers validate). */
    public static function update(array $changes) {
        $saved = self::saved();
        foreach ($changes as $key => $value) {
            if (array_key_exists($key, self::defaults())) {
                $saved[$key] = (string) $value;
            }
        }
        update_option(self::OPTION, $saved, false);
    }

    /**
     * Validate and save the general settings sent by the settings screen.
     *
     * Secrets: an empty value means "keep what's saved"; "<key>__clear" => true removes it.
     *
     * @return array{errors: string[]}
     */
    public static function save(array $input): array {
        $changes = [];
        $errors  = [];

        foreach (self::EDITABLE as $key => $type) {
            if ($type === 'secret') {
                if (!empty($input[$key . '__clear'])) {
                    $changes[$key] = '';
                } elseif (isset($input[$key]) && trim((string) $input[$key]) !== '') {
                    $changes[$key] = sanitize_text_field((string) $input[$key]);
                }
                continue;
            }
            if (!array_key_exists($key, $input)) {
                continue;
            }
            if ($type === 'color') {
                $raw   = trim((string) $input[$key]);
                $clean = $raw === '' ? '' : (string) sanitize_hex_color($raw);
                if ($raw !== '' && $clean === '') {
                    $errors[] = 'Colours must look like #cc0000, so ' . $raw . ' was not saved.';
                    continue;
                }
                $changes[$key] = strtolower($clean);
                continue;
            }
            if ($type === 'url') {
                $raw   = trim((string) $input[$key]);
                $clean = self::clean_redirect($raw);
                if ($raw !== '' && $clean === '') {
                    $errors[] = 'Redirect URL must be a web address like https://www.newsnroses.com/thank-you/, so it was not saved.';
                    continue;
                }
                $changes[$key] = $clean;
                continue;
            }
            $changes[$key] = $type === 'bool'
                ? (!empty($input[$key]) && $input[$key] !== '0' ? '1' : '0')
                : sanitize_text_field((string) $input[$key]);
        }

        if (isset($changes['alert_email']) && $changes['alert_email'] !== '' && !is_email($changes['alert_email'])) {
            $errors[] = 'Alert email is not a valid address, so it was not saved.';
            unset($changes['alert_email']);
        }
        if (isset($changes['meta_graph_version']) && $changes['meta_graph_version'] !== '' && !preg_match('/^v\d{2,3}\.\d$/', $changes['meta_graph_version'])) {
            $errors[] = 'Graph API version should look like v24.0, so it was not saved.';
            unset($changes['meta_graph_version']);
        }
        if (isset($changes['meta_pixel_id']) && $changes['meta_pixel_id'] !== '' && !preg_match('/^\d{5,20}$/', $changes['meta_pixel_id'])) {
            $errors[] = 'Pixel ID should be digits only, so it was not saved.';
            unset($changes['meta_pixel_id']);
        }

        self::update($changes);
        return ['errors' => $errors];
    }

    /* ------------------------------------------------------------------ */
    /* Admin page                                                          */
    /* ------------------------------------------------------------------ */

    public static function render_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        ?>
        <div class="wrap nr-signup-admin">
            <h1>NNR Signup settings</h1>
            <div id="nr-signup-settings-root"><p>Loading…</p></div>
            <noscript><div class="notice notice-error"><p>This settings screen needs JavaScript.</p></div></noscript>
        </div>
        <?php
    }
}
