<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Cloudflare Turnstile verification (free, privacy-friendly CAPTCHA alternative).
 */
class NR_Signup_Turnstile {

    const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public static function configured(): bool {
        return NR_Signup_Settings::get('turnstile_site_key') !== '' && NR_Signup_Settings::get('turnstile_secret_key') !== '';
    }

    /**
     * @return string One of:
     *   not_configured - Turnstile isn't set up; honeypot and rate limit only
     *   passed         - Cloudflare confirmed a human
     *   failed         - Cloudflare rejected the token (reject the submission)
     *   missing        - no token (widget blocked/failed to load): accept, but don't count a conversion
     *                    (refused if the page's script sent no ts_diag either: a direct request)
     *   expired        - token expired or reused: accept, but don't count a conversion
     *   error          - couldn't reach Cloudflare: accept, but don't count a conversion
     */
    public static function verify(string $token, string $ip): string {
        if (!self::configured()) {
            return 'not_configured';
        }

        $token = trim($token);
        if ($token === '') {
            return 'missing';
        }
        if (strlen($token) > 2048) {
            return 'failed';
        }

        $response = wp_remote_post(self::VERIFY_URL, [
            'timeout' => 5,
            'body'    => [
                'secret'   => NR_Signup_Settings::get('turnstile_secret_key'),
                'response' => $token,
                'remoteip' => $ip,
            ],
        ]);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return 'error';
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($body) || !array_key_exists('success', $body)) {
            return 'error';
        }

        if ($body['success'] === true) {
            return 'passed';
        }

        // An expired or already-used token usually means a real person who left the
        // page open or whose browser retried. Don't block them; just don't count it.
        $codes = isset($body['error-codes']) && is_array($body['error-codes']) ? $body['error-codes'] : [];
        if ($codes === ['timeout-or-duplicate']) {
            return 'expired';
        }

        return 'failed';
    }
}
