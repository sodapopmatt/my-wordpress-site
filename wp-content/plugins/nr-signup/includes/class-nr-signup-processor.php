<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The signup pipeline.
 *
 *   validate → rate limit → duplicate check → bot check → save row
 *   → Beehiiv (look up, then subscribe) → decide new / reactivated / existing
 *   → if new and verified: Conversions API + tell the browser to fire the Pixel
 *
 * Reliability rules:
 *   - Once the email is valid, the signup is saved before anything external is
 *     called. If Beehiiv or Meta fail, the reader still sees success and the
 *     row is retried in the background with backoff. A signup is never lost.
 *   - Only the server decides what counts as a conversion, and only once per signup.
 */
class NR_Signup_Processor {

    // Same email within 60s = a double-click or the browser's automatic retry, so it
    // counts once. Kept short on purpose: Beehiiv (not this table) decides whether
    // someone is already subscribed, so a later resubmit must reach Beehiiv.
    const DUPLICATE_WINDOW = 60;
    const RATE_LIMIT       = 8;        // submissions per IP...
    const RATE_WINDOW      = 600;      // ...per 10 minutes
    const STUCK_AFTER      = 600;      // 'processing' this long = the request died
    const STALE_RETRY      = 2 * 3600; // a retry this overdue was probably lost
    const SCRUB_AFTER_DAYS = 30;       // drop IP / user agent / Meta cookies after this

    const MESSAGES = [
        'invalid_email'       => 'Please enter a valid email address.',
        'rate_limited'        => 'Too many attempts. Please wait a few minutes and try again.',
        'verification_failed' => "We couldn't confirm you're not a bot. Please try again.",
        'rejected'            => "We couldn't subscribe that address. Please check it and try again.",
        'server_error'        => 'Something went wrong on our end. Please try again in a moment.',
    ];

    /**
     * Handle one form submission.
     *
     * @param string $visitor_id The nr_vid cookie value this response will set (for external_id).
     * @return array{http:int, body:array}
     */
    public static function submit(array $params, array $server, array $cookies, string $visitor_id = ''): array {
        // Honeypot: real people never see this field. Look successful so bots move on.
        if (!empty($params['nr_website'])) {
            NR_Signup_Blocked::record('honeypot', $params, $server);
            return self::ok(false);
        }

        $ctx = NR_Signup_Context::build($params, $server, $cookies);
        if ($ctx['visitor_id'] === '' && NR_Signup_Context::valid_uuid($visitor_id)) {
            $ctx['visitor_id'] = $visitor_id;
        }

        if ($ctx['email'] === '') {
            return self::error(400, 'invalid_email');
        }

        if (self::rate_limited($ctx['ip'])) {
            NR_Signup_Blocked::record('rate_limited', $params, $server);
            return self::error(429, 'rate_limited');
        }

        $store = NR_Signup_Store::instance();
        $hash  = NR_Signup_Context::hash($ctx['email']);

        // Double-clicks, automatic retries and repeat submits count once.
        $recent = $store->find_recent($hash, gmdate('Y-m-d H:i:s', time() - self::DUPLICATE_WINDOW));
        if ($recent && $recent['status'] !== 'failed') {
            return self::ok(false, '', true);
        }

        $bot = NR_Signup_Turnstile::verify((string) ($params['turnstile_token'] ?? ''), $ctx['ip']);
        $blocked = $bot === 'failed' ? 'failed' : self::direct_request($bot, $params, $ctx);
        if ($blocked !== '') {
            NR_Signup_Blocked::record($blocked, $params, $server);
            return self::error(400, 'verification_failed');
        }

        $row = [
            'created_at'  => NR_Signup_Store::now(),
            'email'       => $ctx['email'],
            'email_hash'  => $hash,
            'status'      => 'processing',
            'prior_state' => '',
            'eligible'    => in_array($bot, ['passed', 'not_configured'], true) ? 1 : 0,
            'bot_check'   => $bot,
            'event_id'    => wp_generate_uuid4(),
            'capi_status' => 'pending',
            'location'    => $ctx['location'],
            'source_url'  => $ctx['source_url'],
            'referrer'    => $ctx['referrer'],
            'ip'          => $ctx['ip'],
            'user_agent'  => $ctx['user_agent'],
            'fbp'         => $ctx['fbp'],
            'fbc'         => $ctx['fbc'],
            'visitor_id'  => $ctx['visitor_id'],
            'geo_city'    => $ctx['geo']['city'],
            'geo_region'  => $ctx['geo']['region'],
            'geo_zip'     => $ctx['geo']['zip'],
            'geo_country' => $ctx['geo']['country'],
            'beehiiv_attempts' => 0,
            'capi_attempts'    => 0,
            'fire_browser'     => 0,
        ];
        foreach (NR_Signup_Context::UTM_KEYS as $key) {
            $row[$key] = $ctx['utm'][$key] ?? '';
        }

        try {
            $row['id'] = $store->insert($row);
        } catch (Throwable $e) {
            error_log('NNR Signup: ' . $e->getMessage());
            return self::error(500, 'server_error');
        }

        if (!in_array($bot, ['passed', 'not_configured'], true)) {
            $store->append_note((int) $row['id'], NR_Signup_Context::turnstile_note($params['ts_diag'] ?? null, $bot, $ctx['user_agent']));
        }

        try {
            $row = self::process($row, true);
        } catch (Throwable $e) {
            // The signup is saved; finish it in the background.
            $store->update((int) $row['id'], ['status' => 'retrying']);
            $store->append_note((int) $row['id'], 'Error during submit, will retry: ' . $e->getMessage());
            NR_Signup_Queue::schedule((int) $row['id'], 60);
            return self::ok(false);
        }

        if (!empty($row['_rejected'])) {
            return self::error(422, 'rejected');
        }

        $fire = (int) $row['fire_browser'] === 1;
        $body = self::ok($fire, $fire ? (string) $row['event_id'] : '');
        if (self::already_subscribed($row)) {
            $body['body']['already_subscribed'] = true;
        }
        return $body;
    }

    /**
     * Show "You're already subscribed" only when Beehiiv said, before we subscribed
     * them, that this address is active. Unconfirmed, invalid, unsubscribed or
     * unknown addresses get the normal success message and redirect.
     */
    public static function already_subscribed(array $row): bool {
        return ($row['status'] ?? '') === 'existing'
            && ($row['prior_state'] ?? '') === 'existing'
            && ($row['_lookup_status'] ?? '') === 'active';
    }

    /** Background retry for one signup (Beehiiv and/or Conversions API). */
    public static function run_retry($row_id) {
        $store = NR_Signup_Store::instance();
        $row   = $store->get((int) $row_id);
        if (!$row) {
            return;
        }

        if ($row['status'] === 'processing') {
            // The original request died part-way.
            $row['status'] = 'retrying';
        }

        try {
            self::process($row, false);
        } catch (Throwable $e) {
            $store->append_note((int) $row['id'], 'Retry error: ' . $e->getMessage());
            NR_Signup_Queue::schedule((int) $row['id'], 3600);
        }
    }

    /** Hourly: rescue stuck or lost retries, and drop old network identifiers. */
    public static function maintenance() {
        $store = NR_Signup_Store::instance();

        $ids = $store->find_needing_retry(
            gmdate('Y-m-d H:i:s', time() - self::STUCK_AFTER),
            gmdate('Y-m-d H:i:s', time() - self::STALE_RETRY)
        );
        foreach ($ids as $id) {
            NR_Signup_Queue::schedule((int) $id, 0);
        }

        $store->scrub_before(gmdate('Y-m-d H:i:s', time() - self::SCRUB_AFTER_DAYS * 86400));
    }

    /* ------------------------------------------------------------------ */

    /**
     * Advance one signup as far as it can go.
     *
     * @param bool $first True during the reader's request (allows the Beehiiv
     *                    lookup and tells the browser to fire the Pixel).
     */
    private static function process(array $row, bool $first): array {
        $store = NR_Signup_Store::instance();
        $id    = (int) $row['id'];

        /* ---- Step 1: Beehiiv ---- */
        if (in_array($row['status'], ['processing', 'retrying'], true)) {
            // Look up only during the original request. On a retry our own earlier
            // attempt may already have created the subscription, which would make
            // a fresh lookup say "existing"; the creation time decides instead.
            if ((string) $row['prior_state'] === '') {
                $lookup = $first ? NR_Signup_Beehiiv::lookup($row['email']) : ['state' => 'unknown', 'status' => ''];
                $row['prior_state']    = $lookup['state'];
                $row['_lookup_status'] = $lookup['status']; // this request only, not stored
            }

            $attempts = (int) $row['beehiiv_attempts'] + 1;
            $result   = NR_Signup_Beehiiv::subscribe($row, $first ? 2 : 1);
            $update   = ['prior_state' => $row['prior_state'], 'beehiiv_attempts' => $attempts];

            if ($result['ok']) {
                $submitted              = strtotime($row['created_at'] . ' UTC') ?: time();
                $update['status']        = NR_Signup_Beehiiv::resolve($row['prior_state'], $result['created'], $submitted);
                $update['beehiiv_status'] = $result['status'];
                $note = sprintf('Beehiiv: subscribed (HTTP %d, before: %s, Beehiiv status: %s) → %s', $result['http'], $row['prior_state'], $result['status'] ?: '?', $update['status']);
            } elseif ($result['retryable'] && $attempts < NR_Signup_Queue::max_attempts()) {
                $update['status'] = 'retrying';
                $delay = NR_Signup_Queue::delay_for($attempts);
                $note  = sprintf('Beehiiv attempt %d failed, retrying in %d min: %s', $attempts, (int) round($delay / 60), $result['error']);
                NR_Signup_Queue::schedule($id, $delay);
            } else {
                $update['status']      = 'failed';
                $update['capi_status'] = 'skipped';
                $note = sprintf('Beehiiv failed after %d attempt(s): %s', $attempts, $result['error']);
                if ($result['retryable']) {
                    self::alert('beehiiv-failed', 'A signup could not be sent to Beehiiv', "Signup #{$id} failed after {$attempts} attempts.\n{$result['error']}\n\nThe email is saved in the NNR Signup list so you can add it by hand.");
                } elseif ($first) {
                    $row['_rejected'] = true;
                }
            }

            $store->update($id, $update);
            $store->append_note($id, $note);
            $row = array_merge($row, $update);
        }

        /* ---- Step 2: Conversions API (new subscribers only) ---- */
        $is_new = in_array($row['status'], ['new', 'reactivated'], true);

        if (!$is_new) {
            if (in_array($row['status'], ['existing', 'unknown'], true) && $row['capi_status'] === 'pending') {
                $store->update($id, ['capi_status' => 'skipped']);
                $store->append_note($id, 'Meta: no conversion (' . ($row['status'] === 'existing' ? 'already subscribed' : "couldn't confirm it was new") . ')');
                $row['capi_status'] = 'skipped';
            }
            return $row;
        }

        if (!in_array($row['capi_status'], ['pending', 'retrying'], true)) {
            return $row;
        }

        if ((int) $row['eligible'] !== 1) {
            $store->update($id, ['capi_status' => 'skipped']);
            $store->append_note($id, 'Meta: no conversion (bot check: ' . $row['bot_check'] . ')');
            $row['capi_status'] = 'skipped';
            return $row;
        }

        if (!NR_Signup_Meta::configured()) {
            $store->update($id, ['capi_status' => 'skipped']);
            $store->append_note($id, 'Meta: not configured, nothing sent');
            $row['capi_status'] = 'skipped';
            return $row;
        }

        if ($first) {
            // The browser fires the Pixel with the same event_id; Meta merges the two.
            $row['fire_browser'] = 1;
            $store->update($id, ['fire_browser' => 1]);
        }

        if (NR_Signup_Meta::too_old($row)) {
            $store->update($id, ['capi_status' => 'failed']);
            $store->append_note($id, 'Meta: event is too old to send (Meta accepts up to 7 days)');
            $row['capi_status'] = 'failed';
            return $row;
        }

        $attempts = (int) $row['capi_attempts'] + 1;
        $result   = NR_Signup_Meta::send($row);
        $update   = ['capi_attempts' => $attempts];

        if ($result['ok']) {
            $update['capi_status'] = 'sent';
            $note = 'Meta: CompleteRegistration sent (event_id ' . $row['event_id'] . ')';
        } elseif ($result['retryable'] && $attempts < NR_Signup_Queue::max_attempts()) {
            $update['capi_status'] = 'retrying';
            $delay = NR_Signup_Queue::delay_for($attempts);
            $note  = sprintf('Meta attempt %d failed, retrying in %d min: %s', $attempts, (int) round($delay / 60), $result['error']);
            NR_Signup_Queue::schedule($id, $delay);
        } else {
            $update['capi_status'] = 'failed';
            $note = sprintf('Meta failed after %d attempt(s): %s', $attempts, $result['error']);
            self::alert('meta-failed', 'Meta Conversions API is rejecting events', "Signup #{$id}: {$result['error']}\n\nCheck the access token, Pixel ID and Graph API version in NNR Signup settings.");
        }

        $store->update($id, $update);
        $store->append_note($id, $note);
        return array_merge($row, $update);
    }

    /**
     * A request that never came from the form in a browser: no user agent at all, or
     * (with Turnstile on) no bot-check ticket and no diagnostic from the page's script.
     * In a real browser where Cloudflare's check fails to load (e.g. Facebook's in-app
     * browser), nr-signup.js still sends ts_diag, so those readers are not affected.
     *
     * @return string '' if it looks like a browser, else the reason for NR_Signup_Blocked.
     */
    private static function direct_request(string $bot, array $params, array $ctx): string {
        if ($ctx['user_agent'] === '') {
            return 'no_user_agent';
        }
        $diag = $params['ts_diag'] ?? null;
        return $bot === 'missing' && !(is_array($diag) && isset($diag['reason'])) ? 'no_ticket' : '';
    }

    private static function rate_limited(string $ip): bool {
        if ($ip === '') {
            return false;
        }
        $key   = 'nr_signup_rl_' . md5($ip);
        $count = (int) get_transient($key);
        if ($count >= self::RATE_LIMIT) {
            return true;
        }
        set_transient($key, $count + 1, self::RATE_WINDOW);
        return false;
    }

    /** Email the admin, at most once an hour per kind of problem. */
    public static function alert(string $kind, string $subject, string $message) {
        $key = 'nr_signup_alert_' . md5($kind);
        if (get_transient($key)) {
            return;
        }
        set_transient($key, 1, HOUR_IN_SECONDS);

        $to = NR_Signup_Settings::get('alert_email') ?: (string) get_option('admin_email');
        if ($to !== '') {
            wp_mail($to, '[NNR Signup] ' . $subject, $message . "\n\nDetails: " . admin_url('admin.php?page=nr-signup'));
        }
    }

    private static function ok(bool $fire, string $event_id = '', bool $duplicate = false): array {
        $body = ['ok' => true, 'fire' => $fire, 'event_id' => $fire ? $event_id : null];
        if ($duplicate) {
            $body['duplicate'] = true;
        }
        return ['http' => 200, 'body' => $body];
    }

    private static function error(int $http, string $code): array {
        return ['http' => $http, 'body' => ['ok' => false, 'code' => $code, 'message' => self::MESSAGES[$code]]];
    }
}
