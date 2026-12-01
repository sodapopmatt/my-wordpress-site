<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Beehiiv API: find out whether an email is already subscribed, then subscribe it.
 */
class NR_Signup_Beehiiv {

    const API = 'https://api.beehiiv.com/v2/publications/';

    /** Seconds either side of "now" that still counts as "created by this request". */
    const CREATED_TOLERANCE = 120;

    public static function configured(): bool {
        return NR_Signup_Settings::get('beehiiv_publication_id') !== '' && NR_Signup_Settings::get('beehiiv_api_key') !== '';
    }

    /**
     * Is this email already on the list?
     *
     * @return array{state:string, status:string}
     *   state: new      - not found (404) or a contact with no subscription ('unset')
     *          winback  - previously unsubscribed ('inactive'); a genuine new signup
     *          existing - already subscribed (active, validating, pending, paused, ...)
     *          unknown  - the lookup failed; decided later from the create response
     */
    public static function lookup(string $email): array {
        $unknown = ['state' => 'unknown', 'status' => ''];
        if (!self::configured()) {
            return $unknown;
        }

        $response = wp_remote_get(self::url('subscriptions/by_email/' . rawurlencode($email)), [
            'timeout' => 6,
            'headers' => self::headers(),
        ]);

        if (is_wp_error($response)) {
            return $unknown;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code === 404) {
            return ['state' => 'new', 'status' => ''];
        }
        if ($code < 200 || $code >= 300) {
            return $unknown;
        }

        $body   = json_decode((string) wp_remote_retrieve_body($response), true);
        $status = isset($body['data']['status']) && is_string($body['data']['status']) ? $body['data']['status'] : '';

        switch ($status) {
            case '':
                return $unknown;
            case 'unset':
                return ['state' => 'new', 'status' => $status];
            case 'inactive':
                return ['state' => 'winback', 'status' => $status];
            default:
                return ['state' => 'existing', 'status' => $status];
        }
    }

    /**
     * Create (or reactivate) the subscription.
     *
     * @param int $attempts How many tries before giving up on a retryable error (429/5xx/network).
     * @return array{ok:bool, retryable:bool, http:int, created:int, status:string, error:string}
     */
    public static function subscribe(array $row, int $attempts = 2): array {
        if (!self::configured()) {
            return ['ok' => false, 'retryable' => true, 'http' => 0, 'created' => 0, 'status' => '', 'error' => 'Beehiiv is not configured'];
        }

        $result = null;
        for ($i = 1; $i <= $attempts; $i++) {
            $response = wp_remote_post(self::url('subscriptions'), [
                'timeout' => 10,
                'headers' => self::headers() + ['Content-Type' => 'application/json'],
                'body'    => wp_json_encode(self::body($row)),
            ]);

            $result = self::parse_subscribe_response($response);
            if ($result['ok'] || !$result['retryable']) {
                return $result;
            }
            if ($i < $attempts && !defined('NR_SIGNUP_TESTING')) {
                sleep(1);
            }
        }

        return $result;
    }

    public static function parse_subscribe_response($response): array {
        if (is_wp_error($response)) {
            return ['ok' => false, 'retryable' => true, 'http' => 0, 'created' => 0, 'status' => '', 'error' => 'Network: ' . $response->get_error_message()];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        if ($code >= 200 && $code < 300) {
            return [
                'ok'        => true,
                'retryable' => false,
                'http'      => $code,
                'created'   => isset($body['data']['created']) ? (int) $body['data']['created'] : 0,
                'status'    => isset($body['data']['status']) && is_string($body['data']['status']) ? $body['data']['status'] : '',
                'error'     => '',
            ];
        }

        $error = is_array($body) && !empty($body['errors']) ? wp_json_encode($body['errors']) : substr((string) wp_remote_retrieve_body($response), 0, 300);

        return [
            'ok'        => false,
            'retryable' => $code === 429 || $code === 408 || $code >= 500 || $code === 401 || $code === 403,
            'http'      => $code,
            'created'   => 0,
            'status'    => '',
            'error'     => 'HTTP ' . $code . ': ' . $error,
        ];
    }

    /**
     * Final classification of the signup.
     *
     * @param string $prior_state From lookup(): new | winback | existing | unknown
     * @param int    $created     The subscription's creation time from Beehiiv (0 if unknown)
     * @param int    $submitted   When the reader submitted the form
     * @return string new | reactivated | existing | unknown
     */
    public static function resolve(string $prior_state, int $created, int $submitted): string {
        switch ($prior_state) {
            case 'new':
                return 'new';
            case 'winback':
                return 'reactivated';
            case 'existing':
                return 'existing';
        }

        // The lookup failed: a subscription created around the time of this
        // submission is new; an older one already existed.
        if ($created > 0) {
            return $created >= $submitted - self::CREATED_TOLERANCE ? 'new' : 'existing';
        }

        return 'unknown';
    }

    public static function body(array $row): array {
        $body = [
            'email'               => $row['email'],
            'reactivate_existing' => true,
            'send_welcome_email'  => NR_Signup_Settings::enabled('beehiiv_send_welcome'),
        ];

        foreach (NR_Signup_Context::UTM_KEYS as $key) {
            if (!empty($row[$key])) {
                $body[$key] = $row[$key];
            }
        }
        if (!empty($row['referrer'])) {
            $body['referring_site'] = $row['referrer'];
        }

        // Same custom field names as the old Forminator integration, so Beehiiv segments keep working.
        $custom = [
            'IP Zip'      => $row['geo_zip'] ?? '',
            'IP City'     => $row['geo_city'] ?? '',
            'Signup Page' => $row['source_url'] ?? '',
            'Device'      => NR_Signup_Context::device((string) ($row['user_agent'] ?? '')),
            'fbp'         => $row['fbp'] ?? '',
        ];
        foreach ($custom as $name => $value) {
            if ((string) $value !== '') {
                $body['custom_fields'][] = ['name' => $name, 'value' => (string) $value];
            }
        }

        return $body;
    }

    /**
     * Check a key + publication ID by fetching the publication (read-only).
     *
     * @return array{ok:bool, name:string, error:string}
     */
    public static function check(string $api_key, string $publication_id): array {
        $api_key        = trim($api_key);
        $publication_id = trim($publication_id);

        if ($api_key === '' || $publication_id === '') {
            return ['ok' => false, 'name' => '', 'error' => 'Enter both the API key and the Publication ID.'];
        }

        $response = wp_remote_get(self::API . rawurlencode($publication_id), [
            'timeout' => 10,
            'headers' => ['Authorization' => 'Bearer ' . $api_key],
        ]);

        if (is_wp_error($response)) {
            return ['ok' => false, 'name' => '', 'error' => "Couldn't reach Beehiiv: " . $response->get_error_message()];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        if ($code >= 200 && $code < 300) {
            $name = isset($body['data']['name']) ? (string) $body['data']['name'] : (isset($body['name']) ? (string) $body['name'] : '');
            return ['ok' => true, 'name' => $name, 'error' => ''];
        }
        if ($code === 401 || $code === 403) {
            return ['ok' => false, 'name' => '', 'error' => 'Beehiiv rejected the API key.'];
        }
        if ($code === 404) {
            return ['ok' => false, 'name' => '', 'error' => 'Beehiiv could not find that publication. Check the Publication ID (it starts with pub_).'];
        }
        if ($code === 429) {
            return ['ok' => false, 'name' => '', 'error' => 'Beehiiv is rate-limiting requests. Try again in a minute.'];
        }
        return ['ok' => false, 'name' => '', 'error' => 'Beehiiv returned an error (HTTP ' . $code . '). Try again shortly.'];
    }

    private static function url(string $path): string {
        return self::API . rawurlencode(NR_Signup_Settings::get('beehiiv_publication_id')) . '/' . $path;
    }

    private static function headers(): array {
        return ['Authorization' => 'Bearer ' . NR_Signup_Settings::get('beehiiv_api_key')];
    }
}
