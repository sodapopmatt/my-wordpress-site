<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * HTTP entry points.
 *
 *   POST /wp-json/nr/v1/signup   the form (JavaScript)
 *   POST /wp-json/nr/v1/attr     landing-page attribution beacon
 *   POST /wp-admin/admin-post.php?action=nr_signup   the form without JavaScript
 *
 * No WordPress nonce: pages are cached by LiteSpeed and Cloudflare, so a nonce
 * printed into the page would go stale and block real readers. Abuse is
 * handled by the honeypot, Turnstile, the per-IP rate limit, and the fact that
 * nothing here can trigger a conversion on its own: the server decides.
 */
class NR_Signup_Rest {

    const NS = 'nr/v1';

    public static function register_routes() {
        register_rest_route(self::NS, '/signup', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'signup'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(self::NS, '/attr', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'attribution'],
            'permission_callback' => '__return_true',
        ]);
    }

    public static function signup(WP_REST_Request $request) {
        $params = self::params($request);

        $cookies = NR_Signup_Attribution::cookies_for([], $_COOKIE);
        NR_Signup_Attribution::apply($cookies);

        $result = NR_Signup_Processor::submit($params, $_SERVER, $_COOKIE, NR_Signup_Attribution::visitor_from($cookies));

        $response = new WP_REST_Response($result['body'], $result['http']);
        $response->header('Cache-Control', 'no-store, private');
        return $response;
    }

    public static function attribution(WP_REST_Request $request) {
        NR_Signup_Attribution::apply(NR_Signup_Attribution::cookies_for(self::params($request), $_COOKIE));

        $response = new WP_REST_Response(null, 204);
        $response->header('Cache-Control', 'no-store, private');
        return $response;
    }

    /** The form posted without JavaScript: process it, then go back to the page. */
    public static function handle_form_post() {
        $params = [
            'email'           => isset($_POST['email']) ? (string) wp_unslash($_POST['email']) : '',
            'nr_website'      => isset($_POST['nr_website']) ? (string) wp_unslash($_POST['nr_website']) : '',
            'turnstile_token' => isset($_POST['cf-turnstile-response']) ? (string) wp_unslash($_POST['cf-turnstile-response']) : '',
            'location'        => isset($_POST['location']) ? (string) wp_unslash($_POST['location']) : '',
            'page_url'        => wp_get_referer() ?: '',
        ];

        $cookies = NR_Signup_Attribution::cookies_for([], $_COOKIE);
        NR_Signup_Attribution::apply($cookies);

        $result = NR_Signup_Processor::submit($params, $_SERVER, $_COOKIE, NR_Signup_Attribution::visitor_from($cookies));

        // Success + a redirect on the form: go there, like the JavaScript path does.
        // Only to this site (wp_validate_redirect), so the form can't be used as an open redirect.
        // Already subscribed: stay on the page and say so, like the JavaScript path.
        $already  = !empty($result['body']['already_subscribed']);
        $template = isset($_POST['nr_redirect']) ? NR_Signup_Settings::clean_redirect((string) wp_unslash($_POST['nr_redirect'])) : '';
        if ($result['body']['ok'] && !$already && $template !== '') {
            $target = wp_validate_redirect(
                NR_Signup_Settings::redirect_for($template, NR_Signup_Context::normalize_email($params['email'])),
                ''
            );
            if ($target !== '') {
                wp_safe_redirect($target);
                exit;
            }
        }

        $back = wp_validate_redirect(wp_get_referer() ?: '', home_url('/'));
        $back = remove_query_arg('nr_signup', $back);
        $back = add_query_arg('nr_signup', $result['body']['ok'] ? ($already ? 'already' : 'ok') : $result['body']['code'], $back);

        wp_safe_redirect($back . '#nr-signup');
        exit;
    }

    private static function params(WP_REST_Request $request): array {
        $params = $request->get_json_params();
        if (!is_array($params)) {
            $params = $request->get_body_params();
        }
        return is_array($params) ? $params : [];
    }
}
