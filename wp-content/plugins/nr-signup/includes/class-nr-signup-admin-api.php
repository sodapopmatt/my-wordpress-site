<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * REST endpoints behind the settings screen. Administrators only; requests
 * carry WordPress's REST nonce (the admin isn't page-cached, so it's fresh).
 *
 *   GET    /nr/v1/admin/settings
 *   POST   /nr/v1/admin/settings          save general settings
 *   POST   /nr/v1/admin/beehiiv           save & connect (checked before saving)
 *   POST   /nr/v1/admin/beehiiv/test      test the saved connection
 *   DELETE /nr/v1/admin/beehiiv           disconnect
 *   POST   /nr/v1/admin/meta/test         test Pixel ID + token (read-only)
 */
class NR_Signup_Admin_Api {

    const BASE = '/admin';

    public static function register_routes() {
        $ns   = NR_Signup_Rest::NS;
        $perm = [__CLASS__, 'can_manage'];

        register_rest_route($ns, self::BASE . '/settings', [
            ['methods' => 'GET', 'callback' => [__CLASS__, 'get_settings'], 'permission_callback' => $perm],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'save_settings'], 'permission_callback' => $perm],
        ]);
        register_rest_route($ns, self::BASE . '/beehiiv', [
            ['methods' => 'POST', 'callback' => [__CLASS__, 'beehiiv_connect'], 'permission_callback' => $perm],
            ['methods' => 'DELETE', 'callback' => [__CLASS__, 'beehiiv_disconnect'], 'permission_callback' => $perm],
        ]);
        register_rest_route($ns, self::BASE . '/beehiiv/test', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'beehiiv_test'], 'permission_callback' => $perm,
        ]);
        register_rest_route($ns, self::BASE . '/meta/test', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'meta_test'], 'permission_callback' => $perm,
        ]);
    }

    public static function can_manage(): bool {
        return current_user_can('manage_options');
    }

    /* ------------------------------------------------------------------ */

    public static function state(): array {
        $s = NR_Signup_Settings::saved();

        $secret = function (string $key) {
            return ['set' => NR_Signup_Settings::get($key) !== '', 'source' => NR_Signup_Settings::source($key)];
        };

        return [
            'beehiiv' => [
                'connected'        => NR_Signup_Beehiiv::configured(),
                'publication_id'   => NR_Signup_Settings::get('beehiiv_publication_id'),
                'publication_name' => (string) $s['beehiiv_publication_name'],
                'source'           => NR_Signup_Settings::source('beehiiv_api_key'),
            ],
            'settings' => [
                'beehiiv_send_welcome' => $s['beehiiv_send_welcome'] === '1',
                'meta_enabled'         => $s['meta_enabled'] === '1',
                'meta_pixel_id'        => (string) $s['meta_pixel_id'],
                'meta_graph_version'   => (string) $s['meta_graph_version'],
                'meta_test_event_code' => (string) $s['meta_test_event_code'],
                'meta_ldu'             => $s['meta_ldu'] === '1',
                'turnstile_site_key'   => (string) $s['turnstile_site_key'],
                'alert_email'          => (string) $s['alert_email'],
            ],
            // What's actually in effect, including values inherited from the old plugins.
            'effective' => [
                'meta_pixel_id'      => NR_Signup_Settings::get('meta_pixel_id'),
                'meta_pixel_source'  => NR_Signup_Settings::source('meta_pixel_id'),
                'meta_graph_version' => NR_Signup_Settings::get('meta_graph_version'),
                'meta_graph_source'  => NR_Signup_Settings::source('meta_graph_version'),
                'admin_email'        => (string) get_option('admin_email'),
            ],
            'secrets' => [
                'meta_access_token'    => $secret('meta_access_token'),
                'turnstile_secret_key' => $secret('turnstile_secret_key'),
            ],
        ];
    }

    public static function get_settings() {
        return self::respond(self::state());
    }

    public static function save_settings(WP_REST_Request $request) {
        $input  = $request->get_json_params();
        $result = NR_Signup_Settings::save(is_array($input) ? $input : []);
        return self::respond(['state' => self::state(), 'errors' => $result['errors']]);
    }

    public static function beehiiv_connect(WP_REST_Request $request) {
        $api_key        = trim((string) $request->get_param('api_key'));
        $publication_id = trim((string) $request->get_param('publication_id'));

        $check = NR_Signup_Beehiiv::check($api_key, $publication_id);
        if (!$check['ok']) {
            return self::error($check['error']);
        }

        // Only saved once Beehiiv has accepted them.
        NR_Signup_Settings::update([
            'beehiiv_api_key'          => $api_key,
            'beehiiv_publication_id'   => $publication_id,
            'beehiiv_publication_name' => $check['name'],
            'beehiiv_disconnected'     => '0',
        ]);

        return self::respond(['state' => self::state(), 'publication_name' => $check['name']]);
    }

    public static function beehiiv_test() {
        $check = NR_Signup_Beehiiv::check(
            NR_Signup_Settings::get('beehiiv_api_key'),
            NR_Signup_Settings::get('beehiiv_publication_id')
        );
        if (!$check['ok']) {
            return self::error($check['error']);
        }
        if ($check['name'] !== '') {
            NR_Signup_Settings::update(['beehiiv_publication_name' => $check['name']]);
        }
        return self::respond(['ok' => true, 'publication_name' => $check['name'], 'state' => self::state()]);
    }

    public static function beehiiv_disconnect() {
        NR_Signup_Settings::update([
            'beehiiv_api_key'          => '',
            'beehiiv_publication_id'   => '',
            'beehiiv_publication_name' => '',
            'beehiiv_disconnected'     => '1', // stop falling back to the old plugin's key
        ]);
        return self::respond(['state' => self::state()]);
    }

    public static function meta_test(WP_REST_Request $request) {
        $p = $request->get_json_params();
        $p = is_array($p) ? $p : [];

        // Test what's typed in the form; fall back to what's saved.
        $pixel   = trim((string) ($p['meta_pixel_id'] ?? '')) ?: NR_Signup_Settings::get('meta_pixel_id');
        $token   = trim((string) ($p['meta_access_token'] ?? '')) ?: NR_Signup_Settings::get('meta_access_token');
        $version = trim((string) ($p['meta_graph_version'] ?? '')) ?: NR_Signup_Settings::get('meta_graph_version');

        $check = NR_Signup_Meta::check($pixel, $token, $version);
        if (!$check['ok']) {
            return self::error($check['error']);
        }
        return self::respond(['ok' => true, 'pixel_name' => $check['name'], 'pixel_id' => $pixel]);
    }

    /* ------------------------------------------------------------------ */

    private static function respond(array $data) {
        $response = new WP_REST_Response($data, 200);
        $response->header('Cache-Control', 'no-store, private');
        return $response;
    }

    private static function error(string $message) {
        return new WP_Error('nr_signup_check_failed', $message, ['status' => 400]);
    }
}
