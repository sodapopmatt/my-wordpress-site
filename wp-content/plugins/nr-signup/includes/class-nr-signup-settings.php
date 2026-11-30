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
 */
class NR_Signup_Settings {

    const OPTION = 'nr_signup_settings';
    const GROUP  = 'nr_signup_settings_group';
    const PAGE   = 'nr-signup-settings';

    const DEFAULT_GRAPH_VERSION = 'v24.0';

    /** Secret fields: never printed back into the settings page. */
    const SECRETS = ['beehiiv_api_key', 'meta_access_token', 'turnstile_secret_key'];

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
            'beehiiv_publication_id' => '',
            'beehiiv_api_key'        => '',
            'beehiiv_send_welcome'   => '1',
            'meta_enabled'           => '1',
            'meta_pixel_id'          => '',
            'meta_access_token'      => '',
            'meta_graph_version'     => '',
            'meta_test_event_code'   => '',
            'meta_ldu'               => '0',
            'turnstile_site_key'     => '',
            'turnstile_secret_key'   => '',
            'alert_email'            => '',
        ];
    }

    public static function fields(): array {
        return [
            'Beehiiv' => [
                'beehiiv_publication_id' => ['label' => 'Publication ID', 'type' => 'text', 'help' => 'pub_xxxxxxxx-…  Uses the NR Beehiiv plugin value if left blank.'],
                'beehiiv_api_key'        => ['label' => 'API key', 'type' => 'secret', 'help' => 'Uses the NR Beehiiv plugin value if left blank. Or define NR_SIGNUP_BEEHIIV_API_KEY in wp-config.php.'],
                'beehiiv_send_welcome'   => ['label' => 'Send Beehiiv welcome email', 'type' => 'checkbox'],
            ],
            'Meta' => [
                'meta_enabled'         => ['label' => 'Report conversions to Meta', 'type' => 'checkbox', 'help' => 'Pixel + Conversions API CompleteRegistration for new subscribers only.'],
                'meta_pixel_id'        => ['label' => 'Pixel ID', 'type' => 'text', 'help' => 'Uses the NR Meta plugin value if left blank.'],
                'meta_access_token'    => ['label' => 'Conversions API access token', 'type' => 'secret', 'help' => 'Use a System User token. Uses the NR Meta plugin value if left blank. Or define NR_SIGNUP_META_ACCESS_TOKEN in wp-config.php.'],
                'meta_graph_version'   => ['label' => 'Graph API version', 'type' => 'text', 'help' => 'e.g. v24.0. Check Meta\'s changelog for the current version; old versions stop working about two years after release.'],
                'meta_test_event_code' => ['label' => 'Test event code', 'type' => 'text', 'help' => 'From Events Manager → Test events. LEAVE BLANK IN PRODUCTION: while set, server events only show in Test Events.'],
                'meta_ldu'             => ['label' => 'Limited Data Use', 'type' => 'checkbox', 'help' => 'Sends data_processing_options = [LDU] with geolocation, so Meta applies CCPA restrictions to California users.'],
            ],
            'Bot protection (Cloudflare Turnstile)' => [
                'turnstile_site_key'   => ['label' => 'Site key', 'type' => 'text', 'help' => 'Free at dash.cloudflare.com → Turnstile. Leave blank to use only the built-in honeypot and rate limit.'],
                'turnstile_secret_key' => ['label' => 'Secret key', 'type' => 'secret', 'help' => 'Or define NR_SIGNUP_TURNSTILE_SECRET_KEY in wp-config.php.'],
            ],
            'Alerts' => [
                'alert_email' => ['label' => 'Alert email', 'type' => 'text', 'help' => 'Where to send failure alerts (at most one per problem per hour). Defaults to the site admin email.'],
            ],
        ];
    }

    public static function get(string $key): string {
        if (isset(self::CONSTANTS[$key]) && defined(self::CONSTANTS[$key])) {
            $value = trim((string) constant(self::CONSTANTS[$key]));
            if ($value !== '') {
                return $value;
            }
        }

        $saved = get_option(self::OPTION, []);
        $saved = is_array($saved) ? array_merge(self::defaults(), $saved) : self::defaults();
        $value = trim((string) ($saved[$key] ?? ''));

        if ($value === '' && isset(self::LEGACY_OPTIONS[$key])) {
            $value = trim((string) get_option(self::LEGACY_OPTIONS[$key], ''));
        }

        if ($value === '' && $key === 'meta_graph_version') {
            $value = self::DEFAULT_GRAPH_VERSION;
        }

        return $value;
    }

    public static function enabled(string $key): bool {
        return self::get($key) === '1';
    }

    public static function from_constant(string $key): bool {
        return isset(self::CONSTANTS[$key]) && defined(self::CONSTANTS[$key]) && trim((string) constant(self::CONSTANTS[$key])) !== '';
    }

    /* ------------------------------------------------------------------ */
    /* Admin page                                                          */
    /* ------------------------------------------------------------------ */

    public static function init() {
        add_action('admin_init', [__CLASS__, 'register']);
    }

    public static function register() {
        register_setting(self::GROUP, self::OPTION, [
            'type'              => 'array',
            'sanitize_callback' => [__CLASS__, 'sanitize'],
            'default'           => self::defaults(),
        ]);
    }

    public static function sanitize($input): array {
        $input   = is_array($input) ? $input : [];
        $current = get_option(self::OPTION, []);
        $current = is_array($current) ? $current : [];
        $clean   = self::defaults();

        foreach (self::fields() as $fields) {
            foreach ($fields as $key => $field) {
                if ($field['type'] === 'checkbox') {
                    $clean[$key] = !empty($input[$key]) ? '1' : '0';
                    continue;
                }

                $value = isset($input[$key]) ? sanitize_text_field(wp_unslash($input[$key])) : '';

                // Secrets are never echoed back into the page; an empty box means "keep".
                if ($field['type'] === 'secret' && $value === '') {
                    $value = (string) ($current[$key] ?? '');
                    if (!empty($input[$key . '__clear'])) {
                        $value = '';
                    }
                }

                $clean[$key] = $value;
            }
        }

        if ($clean['alert_email'] !== '' && !is_email($clean['alert_email'])) {
            add_settings_error(self::OPTION, 'alert_email', 'Alert email is not a valid address; it was cleared.');
            $clean['alert_email'] = '';
        }

        if ($clean['meta_graph_version'] !== '' && !preg_match('/^v\d{2,3}\.\d$/', $clean['meta_graph_version'])) {
            add_settings_error(self::OPTION, 'graph', 'Graph API version should look like v24.0; it was cleared.');
            $clean['meta_graph_version'] = '';
        }

        return $clean;
    }

    public static function render_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $saved = get_option(self::OPTION, []);
        $saved = is_array($saved) ? array_merge(self::defaults(), $saved) : self::defaults();
        ?>
        <div class="wrap">
            <h1>NR Signup settings</h1>
            <?php if (self::get('meta_test_event_code') !== '') : ?>
                <div class="notice notice-warning"><p><strong>Test event code is set.</strong> Server conversions are going to Meta Test Events only. Clear it before going live.</p></div>
            <?php endif; ?>
            <form method="post" action="options.php">
                <?php settings_fields(self::GROUP); ?>
                <?php foreach (self::fields() as $section => $fields) : ?>
                    <h2><?php echo esc_html($section); ?></h2>
                    <table class="form-table" role="presentation">
                        <?php foreach ($fields as $key => $field) :
                            $id   = 'nr_signup_' . $key;
                            $name = self::OPTION . '[' . $key . ']';
                            ?>
                            <tr>
                                <th scope="row"><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($field['label']); ?></label></th>
                                <td>
                                    <?php if ($field['type'] === 'checkbox') : ?>
                                        <input type="checkbox" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="1" <?php checked('1', $saved[$key]); ?> />
                                    <?php elseif ($field['type'] === 'secret') :
                                        $has_own    = (string) $saved[$key] !== '';
                                        $has_const  = self::from_constant($key);
                                        $has_legacy = !$has_own && !$has_const && self::get($key) !== '';
                                        ?>
                                        <input type="password" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="" class="regular-text" autocomplete="new-password"
                                            placeholder="<?php echo esc_attr($has_const ? 'Set in wp-config.php' : ($has_own ? 'Saved — type to replace' : ($has_legacy ? 'Using old plugin value' : ''))); ?>" />
                                        <?php if ($has_own) : ?>
                                            <label><input type="checkbox" name="<?php echo esc_attr(self::OPTION . '[' . $key . '__clear]'); ?>" value="1" /> Clear</label>
                                        <?php endif; ?>
                                    <?php else : ?>
                                        <input type="text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($saved[$key]); ?>" class="regular-text"
                                            placeholder="<?php echo esc_attr($saved[$key] === '' ? self::get($key) : ''); ?>" />
                                    <?php endif; ?>
                                    <?php if (!empty($field['help'])) : ?>
                                        <p class="description"><?php echo esc_html($field['help']); ?></p>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </table>
                <?php endforeach; ?>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}
