<?php
/**
 * Offline tests for NNR Signup.  Run:  php wp-content/plugins/nr-signup/tests/run.php
 * Exit code 0 = all passed.
 */

require __DIR__ . '/bootstrap.php';

const PUB   = 'pub_test';
const PIXEL = '960459449899072';

function configure(array $extra = []) {
    t_settings($extra + [
        'beehiiv_publication_id' => PUB,
        'beehiiv_api_key'        => 'bh_key',
        'meta_pixel_id'          => PIXEL,
        'meta_access_token'      => 'meta_secret_token',
        'meta_graph_version'     => 'v24.0',
    ]);
}

function server(array $extra = []): array {
    return $extra + [
        'HTTP_CF_CONNECTING_IP' => '203.0.113.9',
        'REMOTE_ADDR'           => '10.0.0.1',
        'HTTP_USER_AGENT'       => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)',
        'HTTP_CF_IPCITY'        => 'Pasadena',
        'HTTP_CF_REGION_CODE'   => 'CA',
        'HTTP_CF_POSTAL_CODE'   => '91101',
        'HTTP_CF_IPCOUNTRY'     => 'US',
    ];
}

function params(array $extra = []): array {
    return $extra + [
        'email'    => '  New.Reader@Example.com ',
        'page_url' => 'https://www.newsnroses.com/subscribe/?utm_source=facebook&utm_campaign=fall&fbclid=IwAR0abcDEF123_-xyz',
        'referrer' => 'https://l.facebook.com/',
        'location' => 'subscribe-page',
        'fbp'      => 'fb.1.1732900000000.1234567890',
    ];
}

function beehiiv_lookup(int $code, ?string $status = null) {
    t_http('GET', '/subscriptions/by_email/', t_resp($code, $status === null ? ['errors' => []] : ['data' => ['status' => $status]]));
}

function beehiiv_create(...$responses) {
    t_http('POST', 'api.beehiiv.com', ...$responses);
}

function created_now(string $status = 'validating') {
    return t_resp(201, ['data' => ['id' => 'sub_1', 'status' => $status, 'created' => time()]]);
}

function meta_ok() {
    t_http('POST', 'graph.facebook.com', t_resp(200, ['events_received' => 1, 'fbtrace_id' => 'x']));
}

function meta_payload(int $i = 0): array {
    $calls = t_calls('graph.facebook.com');
    return json_decode($calls[$i]['args']['body'], true);
}

/* ====================================================================== */

test('New subscriber: subscribed, CAPI sent, browser told to fire with the same event_id', function () {
    configure();
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    meta_ok();

    $r   = NR_Signup_Processor::submit(params(), server(), []);
    $row = NR_Signup_Store::instance()->last();

    eq($r['http'], 200, 'HTTP 200');
    eq($r['body']['ok'], true, 'ok');
    eq($r['body']['fire'], true, 'fire = true');
    eq($r['body']['event_id'], $row['event_id'], 'browser event_id = stored event_id');
    eq($row['status'], 'new', 'status new');
    eq($row['capi_status'], 'sent', 'CAPI sent');
    eq($row['email'], 'new.reader@example.com', 'email normalised');
    eq(count(t_calls('graph.facebook.com')), 1, 'exactly one CAPI call');

    $p = meta_payload();
    $e = $p['data'][0];
    eq($e['event_id'], $row['event_id'], 'CAPI event_id matches');
    eq($e['event_name'], 'CompleteRegistration', 'event name');
    eq($e['action_source'], 'website', 'action_source');
    eq($e['user_data']['em'][0], hash('sha256', 'new.reader@example.com'), 'em hashed');
    eq($e['user_data']['client_ip_address'], '203.0.113.9', 'Cloudflare client IP');
    eq($e['user_data']['fbp'], 'fb.1.1732900000000.1234567890', 'fbp passed through');
    check((bool) preg_match('/^fb\.1\.\d{13}\.IwAR0abcDEF123_-xyz$/', $e['user_data']['fbc']), 'fbc built from fbclid on the page');
    eq($e['user_data']['ct'][0], hash('sha256', 'pasadena'), 'city hashed');
    eq($e['user_data']['st'][0], hash('sha256', 'ca'), 'state hashed');
    eq($e['user_data']['zp'][0], hash('sha256', '91101'), 'zip hashed');
    eq($e['user_data']['country'][0], hash('sha256', 'us'), 'country hashed');
    eq($p['access_token'], 'meta_secret_token', 'token in body');
    check(strpos(t_calls('graph.facebook.com')[0]['url'], 'meta_secret_token') === false, 'token NOT in URL');
    check(strpos(t_calls('graph.facebook.com')[0]['url'], '/v24.0/' . PIXEL . '/events') !== false, 'correct endpoint');
    check(!isset($p['test_event_code']), 'no test_event_code in production');
    check(!isset($e['data_processing_options']), 'no LDU unless enabled');
    check(abs($e['event_time'] - time()) < 5, 'event_time = submission time');

    $create = null;
    foreach (t_calls('api.beehiiv.com') as $c) { if ($c['method'] === 'POST') $create = json_decode($c['args']['body'], true); }
    eq($create['email'], 'new.reader@example.com', 'Beehiiv email');
    eq($create['utm_source'], 'facebook', 'Beehiiv utm_source from page URL');
    eq($create['utm_campaign'], 'fall', 'Beehiiv utm_campaign');
    eq($create['referring_site'], 'https://l.facebook.com/', 'Beehiiv referring_site');
    eq($create['reactivate_existing'], true, 'reactivate_existing');
    $fields = array_column($create['custom_fields'], 'value', 'name');
    eq($fields['IP City'] ?? null, 'Pasadena', 'custom field IP City');
    eq($fields['IP Zip'] ?? null, '91101', 'custom field IP Zip');
    eq($fields['Device'] ?? null, 'Mobile', 'custom field Device');
    check(strpos($fields['Signup Page'] ?? '', '/subscribe/') !== false, 'custom field Signup Page');
});

test('Existing subscriber: no conversion anywhere', function () {
    configure();
    beehiiv_lookup(200, 'active');
    beehiiv_create(t_resp(201, ['data' => ['status' => 'active', 'created' => time() - 86400 * 300]]));

    $r   = NR_Signup_Processor::submit(params(), server(), []);
    $row = NR_Signup_Store::instance()->last();

    eq($r['body']['ok'], true, 'reader still sees success');
    eq($r['body']['fire'], false, 'fire = false');
    eq($r['body']['event_id'], null, 'no event_id exposed');
    eq($row['status'], 'existing', 'status existing');
    eq($row['capi_status'], 'skipped', 'CAPI skipped');
    eq(count(t_calls('graph.facebook.com')), 0, 'no CAPI call');
});

test('Already subscribed message: only when Beehiiv says active', function () {
    configure();
    beehiiv_lookup(200, 'active');
    beehiiv_create(t_resp(201, ['data' => ['status' => 'active', 'created' => time() - 86400 * 300]]));
    $r = NR_Signup_Processor::submit(params(), server(), []);
    eq($r['body']['already_subscribed'] ?? false, true, 'active → already_subscribed');

    foreach (['pending', 'validating', 'invalid', 'needs_attention', 'paused'] as $status) {
        t_reset();
        configure();
        beehiiv_lookup(200, $status);
        beehiiv_create(t_resp(201, ['data' => ['status' => $status, 'created' => time() - 86400 * 300]]));
        $r = NR_Signup_Processor::submit(params(), server(), []);
        eq($r['body']['ok'], true, "$status → success");
        check(!isset($r['body']['already_subscribed']), "$status → normal message, not 'already subscribed'");
        eq(NR_Signup_Store::instance()->last()['status'], 'existing', "$status → still no Meta conversion");
    }

    // Unsubscribed, new, or a failed lookup: normal flow.
    foreach ([[200, 'inactive'], [404, null], [500, null]] as [$code, $status]) {
        t_reset();
        configure();
        beehiiv_lookup($code, $status);
        beehiiv_create(t_resp(201, ['data' => ['status' => 'active', 'created' => time() - 86400]]));
        meta_ok();
        $r = NR_Signup_Processor::submit(params(), server(), []);
        check(!isset($r['body']['already_subscribed']), 'lookup ' . $code . ' ' . ($status ?? '') . ' → normal message');
    }
});

test('Signups page periods: Today / Yesterday / Last 4 weeks / All Time in the site time zone', function () {
    // 2026-12-02 10:00 in Pasadena (PST, UTC-8) = 18:00 UTC.
    $now = strtotime('2026-12-02 18:00:00 UTC');
    eq(NR_Signup_Admin::period_range('today', $now), ['2026-12-02 08:00:00', ''], 'today from local midnight');
    eq(NR_Signup_Admin::period_range('yesterday', $now), ['2026-12-01 08:00:00', '2026-12-02 08:00:00'], 'yesterday = previous local day');
    eq(NR_Signup_Admin::period_range('4weeks', $now), ['2026-11-04 18:00:00', ''], 'last 28 days');
    eq(NR_Signup_Admin::period_range('total', $now), ['', ''], 'all time = everything');
    eq(NR_Signup_Admin::period_range('bogus', $now), ['2026-12-02 08:00:00', ''], 'unknown → today');
});

test('Signups list: status and period both filter the SQL', function () {
    $GLOBALS['wpdb'] = new class {
        public $prefix = 'wp_';
        public $q = [];
        public function prepare($sql, ...$args) {
            $args = is_array($args[0] ?? null) ? $args[0] : $args;
            return vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], $sql), array_map(function ($a) { return is_int($a) ? $a : addslashes((string) $a); }, $args));
        }
        public function get_results($sql) { $this->q[] = $sql; return []; }
        public function get_var($sql) { $this->q[] = $sql; return 0; }
    };
    $store = new NR_Signup_Store();
    $store->recent(50, 50, 'new', '2026-12-01 08:00:00', '2026-12-02 08:00:00');
    $store->count('new', '2026-12-01 08:00:00', '2026-12-02 08:00:00');
    $store->recent(50, 0);
    $store->count();
    $store->count('', '2026-12-02 08:00:00');
    $q = $GLOBALS['wpdb']->q;
    eq($q[0], "SELECT * FROM wp_nr_signups WHERE status = 'new' AND created_at >= '2026-12-01 08:00:00' AND created_at < '2026-12-02 08:00:00' ORDER BY id DESC LIMIT 50 OFFSET 50", 'list: status + yesterday');
    eq($q[1], "SELECT COUNT(*) FROM wp_nr_signups WHERE status = 'new' AND created_at >= '2026-12-01 08:00:00' AND created_at < '2026-12-02 08:00:00'", 'count: status + yesterday');
    eq($q[2], 'SELECT * FROM wp_nr_signups ORDER BY id DESC LIMIT 50 OFFSET 0', 'list: total, no filter');
    eq($q[3], 'SELECT COUNT(*) FROM wp_nr_signups', 'count: total');
    eq($q[4], "SELECT COUNT(*) FROM wp_nr_signups WHERE created_at >= '2026-12-02 08:00:00'", 'count: today');
    unset($GLOBALS['wpdb']);
});

test('1.1.9 email rules: misplaced dots, near-misses, wrong endings; real domains still pass', function () {
    foreach (['a@g.mail.com', 'a@hot.mail.com', 'a@ya.hoo.com', 'a@out.look.com', 'a@y.mail.com', 'a@gmailcom.com', 'a@gmail.net', 'a@gmail.com.com', 'a@yahoo.com.net', 'a@hotmail.net', 'a@icloud.net', 'a@earthlink.com', 'a@earthlink.bet', 'a@sbcglobal.com', 'a@sbcglobal.netl.net', 'a@pacbell.com', 'a@live.co', 'a@sncglobal.net', 'a@earthink.net', 'a@earthlin.net', 'a@comccast.net', 'a@chartet.net', 'a@gmsil.com', 'a@gamil.com', 'a@yhaoo.com', 'a@hotmaill.com', 'a@iclound.com', 'a@verizn.net', 'a@roadruner.com', 'a@bellsouht.net', 'a@site.com.com', 'a@gmail.cpm', 'a@gmail.coml', 'a@gmail..com', 'a@gmail,com', 'a@gmail.com.', 'a@gm_ail.com',
              'a@wjdnjhef@g.mail.com', 'a..b@gmail.com', '.a@gmail.com', 'a.@gmail.com'] as $bad) {
        eq(NR_Signup_Context::normalize_email($bad), '', "$bad rejected");
    }
    foreach (['a@mail.com', 'a@email.com', 'a@gmx.com', 'a@proton.me', 'a@pm.me', 'a@fastmail.com', 'a@zoho.com', 'a@att.com', 'a@att.net', 'a@verizon.com', 'a@comcast.com', 'a@charter.com', 'a@cox.net', 'a@mac.com', 'a@live.com', 'a@live.co.uk', 'a@msn.com', 'a@aim.com', 'a@yahoo.com.mx', 'a@yahoo.co.jp', 'a@hotmail.co.uk', 'a@outlook.fr', 'a@aol.co.uk', 'a@googlemail.com', 'a@protonmail.ch', 'a@frontiernet.net', 'a@netzero.net', 'a@juno.com', 'a@cityofpasadena.net', 'a@mail.dreamthink.ai', 'a@srv1.mail-tester.com', 'a@privaterelay.appleid.com', 'a@duck.com', 'a@carter.com', 'a@pcloud.com', 'a@frontiers.org', 'a@socal.rr.com', 'a@g.ucla.edu', 'a@ix.netcom.com'] as $good) {
        eq(NR_Signup_Context::normalize_email($good), $good, "$good accepted");
    }
    eq(NR_Signup_Context::edit_distance('gmial', 'gmail'), 1, 'swapped letters = 1');
    eq(NR_Signup_Context::edit_distance('sncglobal', 'sbcglobal'), 1, 'one wrong letter = 1');
});

test('Mistyped email domains are rejected by the server too', function () {
    foreach (['a@gmai.com', 'a@gmial.com', 'a@gmail.co', 'a@gmail.con', 'a@gmail.co.uk', 'a@yahoo.co', 'a@hotmial.com', 'a@icloud.cm',
              'a@example.cmo', 'a@comcast.met', 'a@gmail.c', 'a@outlok.com', 'a@localhost', 'a@site.c0m'] as $bad) {
        eq(NR_Signup_Context::normalize_email($bad), '', "$bad rejected");
    }
    foreach (['a@gmail.com', 'A@Gmail.COM', 'a@yahoo.com', 'a@yahoo.co.uk', 'a@hotmail.fr', 'a@icloud.com', 'a@me.com',
              'a@pasadena.gov', 'a@caltech.edu', 'a@ymail.com', 'a@mail.com', 'a@company.co', 'a@site.om'] as $good) {
        eq(NR_Signup_Context::normalize_email($good), strtolower($good), "$good accepted");
    }

    configure();
    $r = NR_Signup_Processor::submit(params(['email' => 'reader@gmai.com']), server(), []);
    eq($r['http'], 400, 'gmai.com → HTTP 400');
    eq($r['body']['code'], 'invalid_email', 'gmai.com → invalid_email');
    eq(count(t_calls('api.beehiiv.com')), 0, 'nothing sent to Beehiiv');
});

test('Previously unsubscribed (inactive) counts as a new subscriber', function () {
    configure();
    beehiiv_lookup(200, 'inactive');
    beehiiv_create(t_resp(201, ['data' => ['status' => 'active', 'created' => time() - 86400 * 300]]));
    meta_ok();

    $r = NR_Signup_Processor::submit(params(), server(), []);
    eq(NR_Signup_Store::instance()->last()['status'], 'reactivated', 'status reactivated');
    eq($r['body']['fire'], true, 'fire = true');
    eq(count(t_calls('graph.facebook.com')), 1, 'CAPI sent');
});

test('Contact with no subscription (unset) counts as new', function () {
    configure();
    beehiiv_lookup(200, 'unset');
    beehiiv_create(created_now());
    meta_ok();
    $r = NR_Signup_Processor::submit(params(), server(), []);
    eq($r['body']['fire'], true, 'fire = true');
});

test('Lookup fails: decided by creation time (new)', function () {
    configure();
    beehiiv_lookup(500);
    beehiiv_create(created_now());
    meta_ok();
    $r = NR_Signup_Processor::submit(params(), server(), []);
    eq(NR_Signup_Store::instance()->last()['status'], 'new', 'created just now = new');
    eq($r['body']['fire'], true, 'fire = true');
});

test('Lookup fails: decided by creation time (existing)', function () {
    configure();
    beehiiv_lookup(500);
    beehiiv_create(t_resp(201, ['data' => ['status' => 'active', 'created' => time() - 86400]]));
    $r = NR_Signup_Processor::submit(params(), server(), []);
    eq(NR_Signup_Store::instance()->last()['status'], 'existing', 'created yesterday = existing');
    eq($r['body']['fire'], false, 'fire = false');
});

test('Lookup fails and no creation time: no conversion (unknown)', function () {
    configure();
    beehiiv_lookup(500);
    beehiiv_create(t_resp(201, ['data' => ['status' => 'active']]));
    $r = NR_Signup_Processor::submit(params(), server(), []);
    eq(NR_Signup_Store::instance()->last()['status'], 'unknown', 'status unknown');
    eq($r['body']['fire'], false, 'fire = false');
    eq(count(t_calls('graph.facebook.com')), 0, 'no CAPI call');
});

test('Double submit within 10 minutes counts once', function () {
    configure();
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    meta_ok();
    NR_Signup_Processor::submit(params(), server(), []);
    $r2 = NR_Signup_Processor::submit(params(['email' => 'NEW.READER@example.com']), server(), []);

    eq($r2['body']['ok'], true, 'second submit looks successful');
    eq($r2['body']['fire'], false, 'second submit does not fire');
    eq(!empty($r2['body']['duplicate']), true, 'flagged duplicate');
    eq(count(NR_Signup_Store::instance()->rows), 1, 'one row');
    eq(count(t_calls('graph.facebook.com')), 1, 'one CAPI call');
});

test('Deleted in Beehiiv, resubscribed 2 minutes later: goes to Beehiiv again', function () {
    configure();
    beehiiv_lookup(404); // first time: new; after the delete in Beehiiv: not found again
    beehiiv_create(created_now());
    meta_ok();

    NR_Signup_Processor::submit(params(), server(), []);
    $store = NR_Signup_Store::instance();
    $first = (int) $store->last()['id'];
    $store->rows[$first]['created_at'] = gmdate('Y-m-d H:i:s', time() - 120);

    $r = NR_Signup_Processor::submit(params(), server(), []);
    eq(empty($r['body']['duplicate']), true, 'not treated as a duplicate');
    eq(count($store->rows), 2, 'second signup saved');
    eq(count(array_filter(t_calls('api.beehiiv.com'), function ($c) { return $c['method'] === 'POST'; })), 2, 'sent to Beehiiv both times');
    eq($store->last()['status'], 'new', 'counted as new again (Beehiiv no longer had it)');
});

test('Honeypot filled: looks successful, does nothing', function () {
    configure();
    $r = NR_Signup_Processor::submit(params(['nr_website' => 'http://spam.example']), server(), []);
    eq($r['body']['ok'], true, 'ok (bot is not told)');
    eq($r['body']['fire'], false, 'no fire');
    eq(count(NR_Signup_Store::instance()->rows), 0, 'nothing saved');
    eq(count(t_calls()), 0, 'no external calls');
});

test('Invalid email rejected with a friendly message', function () {
    configure();
    foreach (['', 'nope', 'a@b', 'a@@b.com', str_repeat('a', 190) . '@x.com'] as $bad) {
        $r = NR_Signup_Processor::submit(params(['email' => $bad]), server(), []);
        eq($r['http'], 400, "rejected: '" . substr($bad, 0, 12) . "'");
    }
    eq($r['body']['code'], 'invalid_email', 'code invalid_email');
    check(strlen($r['body']['message']) > 10, 'has message');
    eq(count(t_calls()), 0, 'no external calls');
});

test('Rate limit: 9th submission from one IP in 10 minutes is refused', function () {
    configure();
    beehiiv_lookup(200, 'active');
    beehiiv_create(t_resp(201, ['data' => ['status' => 'active', 'created' => 1]]));
    for ($i = 1; $i <= 8; $i++) {
        $r = NR_Signup_Processor::submit(params(['email' => "r{$i}@example.com"]), server(), []);
    }
    eq($r['http'], 200, '8th accepted');
    $r = NR_Signup_Processor::submit(params(['email' => 'r9@example.com']), server(), []);
    eq($r['http'], 429, '9th refused');
    eq($r['body']['code'], 'rate_limited', 'code rate_limited');
});

test('Turnstile passed: counts', function () {
    configure(['turnstile_site_key' => 'site', 'turnstile_secret_key' => 'secret']);
    t_http('POST', 'challenges.cloudflare.com', t_resp(200, ['success' => true]));
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    meta_ok();
    $r = NR_Signup_Processor::submit(params(['turnstile_token' => 'tok']), server(), []);
    eq($r['body']['fire'], true, 'fire = true');
    eq(NR_Signup_Store::instance()->last()['bot_check'], 'passed', 'bot_check passed');
});

test('Turnstile failed: refused before anything is sent', function () {
    configure(['turnstile_site_key' => 'site', 'turnstile_secret_key' => 'secret']);
    t_http('POST', 'challenges.cloudflare.com', t_resp(200, ['success' => false, 'error-codes' => ['invalid-input-response']]));
    $r = NR_Signup_Processor::submit(params(['turnstile_token' => 'bad']), server(), []);
    eq($r['http'], 400, 'HTTP 400');
    eq($r['body']['code'], 'verification_failed', 'code verification_failed');
    eq(count(t_calls('beehiiv')), 0, 'Beehiiv not called');
});

test('Turnstile missing (widget blocked): subscribed but not counted', function () {
    configure(['turnstile_site_key' => 'site', 'turnstile_secret_key' => 'secret']);
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    $r   = NR_Signup_Processor::submit(params(['ts_diag' => ['reason' => 'not_loaded', 'on_page' => 3, 'waited' => 4]]), server(), []);
    $row = NR_Signup_Store::instance()->last();
    eq($r['body']['ok'], true, 'reader sees success');
    eq($r['body']['fire'], false, 'no fire');
    eq($row['status'], 'new', 'still subscribed as new');
    eq($row['capi_status'], 'skipped', 'CAPI skipped');
    eq(count(t_calls('graph.facebook.com')), 0, 'no CAPI call');
});

test('1.2.1 Turnstile missing with no browser details (direct request): refused, nothing saved or sent', function () {
    configure(['turnstile_site_key' => 'site', 'turnstile_secret_key' => 'secret']);
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    foreach ([null, 'junk', [], ['code' => 'x']] as $diag) {
        $p = params();
        if ($diag !== null) {
            $p['ts_diag'] = $diag;
        }
        $r = NR_Signup_Processor::submit($p, server(), []);
        eq($r['http'], 400, 'HTTP 400');
        eq($r['body']['code'], 'verification_failed', 'code verification_failed');
    }
    eq(count(NR_Signup_Store::instance()->rows), 0, 'no signup saved');
    eq(count(t_calls('beehiiv')), 0, 'Beehiiv not called');
    eq(count(t_calls('graph.facebook.com')), 0, 'Meta not called');
});

test('1.2.1 No user agent: refused even without Turnstile', function () {
    configure();
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    $r = NR_Signup_Processor::submit(params(), server(['HTTP_USER_AGENT' => '  ']), []);
    eq($r['http'], 400, 'HTTP 400');
    eq(count(NR_Signup_Store::instance()->rows), 0, 'no signup saved');
    eq(count(t_calls('beehiiv')), 0, 'Beehiiv not called');
});

test('1.2.2 Blocked log: each refusal is recorded with why and where; real signups are not', function () {
    configure(['turnstile_site_key' => 'site', 'turnstile_secret_key' => 'secret']);
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    $sg = ['HTTP_CF_IPCITY' => 'Singapore', 'HTTP_CF_IPCOUNTRY' => 'SG', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7'];

    NR_Signup_Processor::submit(['email' => 'victim@example.com'], server($sg), []);
    $e = NR_Signup_Blocked::all()[0];
    eq($e['reason'], 'no_ticket', 'direct request: no_ticket');
    eq($e['email'], 'victim@example.com', 'email kept');
    eq($e['city'] . '/' . $e['country'] . '/' . $e['ip'], 'Singapore/SG/198.51.100.7', 'where it came from');
    eq($e['page'], '', 'no page');

    NR_Signup_Processor::submit(params(), server(['HTTP_USER_AGENT' => ''] + $sg), []);
    eq(NR_Signup_Blocked::all()[0]['reason'], 'no_user_agent', 'no user agent');

    NR_Signup_Processor::submit(params(['nr_website' => 'http://spam']), server(), []);
    eq(NR_Signup_Blocked::all()[0]['reason'], 'honeypot', 'honeypot');

    t_http('POST', 'challenges.cloudflare.com', t_resp(200, ['success' => false, 'error-codes' => ['invalid-input-response']]));
    NR_Signup_Processor::submit(params(['turnstile_token' => 'bad']), server(), []);
    eq(NR_Signup_Blocked::all()[0]['reason'], 'failed', 'Cloudflare rejected');

    $before = count(NR_Signup_Blocked::all());
    NR_Signup_Processor::submit(params(['ts_diag' => ['reason' => 'not_loaded'], 'email' => 'reader@example.com']), server(), []);
    eq(count(NR_Signup_Blocked::all()), $before, 'real browser with no ticket: not logged');
    eq(NR_Signup_Blocked::count_since(time() - 60), 4, 'four blocked in the last minute');
});

test('1.2.2 Blocked log: rate-limited tries are recorded', function () {
    configure();
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    meta_ok();
    for ($i = 0; $i < NR_Signup_Processor::RATE_LIMIT + 1; $i++) {
        $r = NR_Signup_Processor::submit(params(['email' => "r{$i}@example.com"]), server(), []);
    }
    eq($r['http'], 429, 'refused');
    eq(NR_Signup_Blocked::all()[0]['reason'], 'rate_limited', 'logged as rate_limited');
});

test('1.2.2 Blocked log: capped, old entries dropped, junk ignored, clear empties it', function () {
    $old = ['t' => time() - 31 * 86400, 'reason' => 'no_ticket'];
    update_option(NR_Signup_Blocked::OPTION, [$old, 'junk', null]);
    eq(NR_Signup_Blocked::all(), [], 'older than 30 days and junk dropped');
    for ($i = 0; $i < NR_Signup_Blocked::MAX + 5; $i++) {
        NR_Signup_Blocked::record('no_ticket', ['email' => "b{$i}@example.com"], server());
    }
    $all = NR_Signup_Blocked::all();
    eq(count($all), NR_Signup_Blocked::MAX, 'capped');
    eq($all[0]['email'], 'b' . (NR_Signup_Blocked::MAX + 4) . '@example.com', 'newest first');
    NR_Signup_Blocked::record('made_up', ['email' => ['not a string'], 'page_url' => '<b>x</b>'], server());
    eq(NR_Signup_Blocked::all()[0]['reason'] . '|' . NR_Signup_Blocked::all()[0]['email'] . '|' . NR_Signup_Blocked::all()[0]['page'], 'failed||x', 'unknown reason and bad input cleaned');
    NR_Signup_Blocked::clear();
    eq(NR_Signup_Blocked::all(), [], 'cleared');
});

test('1.2.1 Turnstile off: a request with a user agent still goes through', function () {
    configure();
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    meta_ok();
    $r = NR_Signup_Processor::submit(params(), server(), []);
    eq($r['body']['ok'], true, 'reader sees success');
    eq(NR_Signup_Store::instance()->last()['bot_check'], 'not_configured', 'bot_check not_configured');
});

test('Turnstile missing: Details say why (browser diagnostic + in-app browser)', function () {
    configure(['turnstile_site_key' => 'site', 'turnstile_secret_key' => 'secret']);
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    $fb = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile/15E148 [FBAN/FBIOS;FBAV/490.0]';
    NR_Signup_Processor::submit(params(['ts_diag' => ['reason' => 'not_loaded', 'code' => '', 'on_page' => 2.1, 'waited' => 4]]),
        server(['HTTP_USER_AGENT' => $fb]), []);
    $notes = NR_Signup_Store::instance()->last()['notes'];
    check(strpos($notes, "Bot check missing: Cloudflare's check never loaded (blocked or too slow) · Facebook in-app browser · Subscribe tapped 2.1 s after the page opened · form waited 4.0 s") === 0,
        'first Details line explains the missing ticket');
});

test('Turnstile note: each reason, no diagnostic, junk input', function () {
    $ua = 'Mozilla/5.0';
    eq(NR_Signup_Context::turnstile_note(['reason' => 'error', 'code' => '300030', 'on_page' => 9, 'waited' => 0], 'missing', $ua),
        "Bot check missing: Cloudflare's check errored (code 300030) · Subscribe tapped 9.0 s after the page opened · form waited 0.0 s", 'error with code');
    check(strpos(NR_Signup_Context::turnstile_note(['reason' => 'timeout', 'on_page' => 1, 'waited' => 4], 'missing', $ua), 'gave no ticket in time') !== false, 'timeout');
    check(strpos(NR_Signup_Context::turnstile_note(['reason' => 'expired', 'on_page' => 400, 'waited' => 4], 'missing', $ua), 'expired') !== false, 'expired');
    check(strpos(NR_Signup_Context::turnstile_note(['reason' => 'timeout', 'on_page' => 400, 'waited' => 4], 'missing', $ua), '7 min after') !== false, 'long waits in minutes');
    eq(NR_Signup_Context::turnstile_note(null, 'missing', $ua),
        "Bot check missing: no browser details: sent without the page's script (no-JavaScript form or a direct request)", 'no diagnostic');
    check(strpos(NR_Signup_Context::turnstile_note(null, 'missing', 'Mozilla/5.0 Instagram 300.0'), 'Instagram in-app browser') !== false, 'Instagram');
    $junk = NR_Signup_Context::turnstile_note(['reason' => '<b>x</b>', 'code' => '<script>', 'on_page' => -5, 'waited' => 1e9], 'missing', $ua);
    check(strpos($junk, '<') === false && strpos($junk, 'unknown reason') !== false && strpos($junk, '60.0 s') !== false, 'junk cleaned and clamped');
});

test('Turnstile token expired: subscribed but not counted', function () {
    configure(['turnstile_site_key' => 'site', 'turnstile_secret_key' => 'secret']);
    t_http('POST', 'challenges.cloudflare.com', t_resp(200, ['success' => false, 'error-codes' => ['timeout-or-duplicate']]));
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    $r = NR_Signup_Processor::submit(params(['turnstile_token' => 'old']), server(), []);
    eq($r['body']['ok'], true, 'reader sees success');
    eq($r['body']['fire'], false, 'no fire');
    eq(NR_Signup_Store::instance()->last()['bot_check'], 'expired', 'bot_check expired');
});

test('Beehiiv down: reader sees success, retried later, then counted (CAPI only)', function () {
    configure();
    beehiiv_lookup(404);
    beehiiv_create(t_resp(503, 'down'), t_resp(503, 'down'), created_now());
    meta_ok();

    $r   = NR_Signup_Processor::submit(params(), server(), []);
    $row = NR_Signup_Store::instance()->last();
    eq($r['body']['ok'], true, 'reader sees success');
    eq($r['body']['fire'], false, 'no browser fire (outcome unknown yet)');
    eq($row['status'], 'retrying', 'status retrying');
    eq($row['prior_state'], 'new', 'lookup result kept for the retry');
    eq($GLOBALS['T']['scheduled'][0]['delay'] ?? null, 60, 'retry scheduled in 1 minute');

    $lookups_before = count(t_calls('by_email'));
    NR_Signup_Processor::run_retry((int) $row['id']);
    $row = NR_Signup_Store::instance()->last();
    eq($row['status'], 'new', 'retry: status new');
    eq($row['capi_status'], 'sent', 'retry: CAPI sent');
    eq(count(t_calls('by_email')), $lookups_before, 'retry does not look up again');
    eq(meta_payload()['data'][0]['event_id'], $row['event_id'], 'same event_id');
});

test('Beehiiv not configured: signup saved and queued, never lost', function () {
    t_settings(['meta_pixel_id' => PIXEL, 'meta_access_token' => 'x']);
    $r   = NR_Signup_Processor::submit(params(), server(), []);
    $row = NR_Signup_Store::instance()->last();
    eq($r['body']['ok'], true, 'reader sees success');
    eq($row['status'], 'retrying', 'queued');
    eq($row['email'], 'new.reader@example.com', 'email kept');
});

test('Beehiiv rejects the address (400): reader told to check it', function () {
    configure();
    beehiiv_lookup(404);
    beehiiv_create(t_resp(400, ['errors' => [['message' => 'Invalid email']]]));
    $r = NR_Signup_Processor::submit(params(), server(), []);
    eq($r['http'], 422, 'HTTP 422');
    eq($r['body']['code'], 'rejected', 'code rejected');
    eq(NR_Signup_Store::instance()->last()['status'], 'failed', 'status failed');
    eq(count($GLOBALS['T']['mail']), 0, 'no alert for a bad address');
});

test('Beehiiv keeps failing: gives up after max attempts and alerts once', function () {
    configure();
    beehiiv_lookup(404);
    beehiiv_create(t_resp(500, 'x'));
    NR_Signup_Processor::submit(params(), server(), []);
    $id = (int) NR_Signup_Store::instance()->last()['id'];
    for ($i = 0; $i < 10; $i++) {
        NR_Signup_Processor::run_retry($id);
    }
    $row = NR_Signup_Store::instance()->last();
    eq($row['status'], 'failed', 'status failed');
    eq((int) $row['beehiiv_attempts'], NR_Signup_Queue::max_attempts(), 'stopped at max attempts');
    eq(count($GLOBALS['T']['mail']), 1, 'one alert email');
});

test('Meta down: browser still fires, CAPI retried with the same event_id', function () {
    configure();
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    t_http('POST', 'graph.facebook.com', t_resp(500, ['error' => ['message' => 'oops']]), t_resp(200, ['events_received' => 1]));

    $r   = NR_Signup_Processor::submit(params(), server(), []);
    $row = NR_Signup_Store::instance()->last();
    eq($r['body']['fire'], true, 'browser fires');
    eq($row['capi_status'], 'retrying', 'CAPI retrying');

    NR_Signup_Processor::run_retry((int) $row['id']);
    $row = NR_Signup_Store::instance()->last();
    eq($row['capi_status'], 'sent', 'CAPI sent on retry');
    eq(meta_payload(1)['data'][0]['event_id'], meta_payload(0)['data'][0]['event_id'], 'same event_id both times');
});

test('Meta rejects the token: no retries, alert sent, token never stored', function () {
    configure();
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    t_http('POST', 'graph.facebook.com', t_resp(400, ['error' => ['message' => 'Invalid OAuth access token meta_secret_token']]));
    NR_Signup_Processor::submit(params(), server(), []);
    $row = NR_Signup_Store::instance()->last();
    eq($row['capi_status'], 'failed', 'CAPI failed');
    eq(count($GLOBALS['T']['scheduled']), 0, 'not retried');
    eq(count($GLOBALS['T']['mail']), 1, 'alert sent');
    check(strpos($row['notes'], 'meta_secret_token') === false, 'token redacted from notes');
});

test('Meta not configured: subscribed, no fire, no CAPI', function () {
    t_settings(['beehiiv_publication_id' => PUB, 'beehiiv_api_key' => 'k']);
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    $r = NR_Signup_Processor::submit(params(), server(), []);
    eq($r['body']['fire'], false, 'no fire');
    eq(NR_Signup_Store::instance()->last()['capi_status'], 'skipped', 'skipped');
});

test('Test event code and LDU are sent when set', function () {
    configure(['meta_test_event_code' => 'TEST123', 'meta_ldu' => '1']);
    beehiiv_lookup(404);
    beehiiv_create(created_now());
    meta_ok();
    NR_Signup_Processor::submit(params(), server(), []);
    $p = meta_payload();
    eq($p['test_event_code'] ?? null, 'TEST123', 'test_event_code');
    eq($p['data'][0]['data_processing_options'] ?? null, ['LDU'], 'LDU');
    eq($p['data'][0]['data_processing_options_country'] ?? null, 0, 'LDU country 0 (geolocate)');
});

test('Events older than ~7 days are not sent to Meta', function () {
    configure();
    meta_ok();
    $store = NR_Signup_Store::instance();
    $id = $store->insert([
        'created_at' => gmdate('Y-m-d H:i:s', time() - 8 * 86400), 'email' => 'old@example.com', 'email_hash' => 'h',
        'status' => 'new', 'prior_state' => 'new', 'eligible' => 1, 'bot_check' => 'passed', 'event_id' => 'e1',
        'capi_status' => 'retrying', 'capi_attempts' => 1, 'beehiiv_attempts' => 1, 'fire_browser' => 0,
    ]);
    NR_Signup_Processor::run_retry($id);
    eq($store->get($id)['capi_status'], 'failed', 'marked failed');
    eq(count(t_calls('graph.facebook.com')), 0, 'not sent');
});

test('Maintenance rescues stuck rows and scrubs old network data', function () {
    configure();
    $store = NR_Signup_Store::instance();
    $stuck = $store->insert(['email' => 'a@example.com', 'email_hash' => 'a', 'status' => 'processing', 'capi_status' => 'pending', 'ip' => '1.1.1.1']);
    $store->rows[$stuck]['updated_at'] = gmdate('Y-m-d H:i:s', time() - 3600);
    $old = $store->insert(['email' => 'b@example.com', 'email_hash' => 'b', 'status' => 'new', 'capi_status' => 'sent', 'ip' => '2.2.2.2', 'user_agent' => 'UA', 'fbc' => 'x']);
    $store->rows[$old]['created_at'] = gmdate('Y-m-d H:i:s', time() - 40 * 86400);

    NR_Signup_Processor::maintenance();
    eq(array_column($GLOBALS['T']['scheduled'], 'id'), [$stuck], 'stuck row re-queued');
    eq($store->get($old)['ip'], null, 'old IP removed');
    eq($store->get($old)['fbc'], null, 'old fbc removed');
    eq($store->get($old)['email'], 'b@example.com', 'signup itself kept');
    eq($store->get($stuck)['ip'], '1.1.1.1', 'recent row untouched');
});

test('Context: attribution precedence and validation', function () {
    configure();
    $cookies = [
        'nr_attr'        => json_encode(['utm' => ['utm_source' => 'cookie_src'], 'referrer' => 'https://www.instagram.com/']),
        'utm_source'     => 'legacy_src',
        'referring_site' => 'https://legacy.example/',
        '_fbc'           => 'fb.1.1732000000000.ClickFromCookie123',
        'nr_vid'         => '3f2b8c1e-1d2a-4c3b-9a8b-0123456789ab',
    ];

    $c = NR_Signup_Context::build(['email' => 'x@example.com', 'page_url' => 'https://www.newsnroses.com/subscribe/'], server(), $cookies);
    eq($c['utm'], ['utm_source' => 'cookie_src'], 'no UTMs on page: attribution cookie wins');
    eq($c['referrer'], 'https://www.instagram.com/', 'referrer from attribution cookie');
    eq($c['fbc'], 'fb.1.1732000000000.ClickFromCookie123', 'fbc from cookie');
    eq($c['visitor_id'], '3f2b8c1e-1d2a-4c3b-9a8b-0123456789ab', 'visitor id');

    unset($cookies['nr_attr']);
    $c = NR_Signup_Context::build(['email' => 'x@example.com'], server(), $cookies);
    eq($c['utm'], ['utm_source' => 'legacy_src'], 'falls back to the old WPBakery cookies');
    eq($c['referrer'], 'https://legacy.example/', 'legacy referrer');

    $c = NR_Signup_Context::build(['email' => 'x@example.com', 'page_url' => 'https://evil.example/?fbclid=IwAR0abcDEF123', 'fbc' => 'garbage', 'fbp' => 'fb.1.x.y'], server(), []);
    eq($c['source_url'], '', 'foreign page_url ignored');
    eq($c['fbc'], '', 'invalid fbc ignored; no fbclid trusted from a foreign URL');
    eq($c['fbp'], '', 'invalid fbp ignored');

    $c = NR_Signup_Context::build(['email' => 'x@example.com', 'referrer' => 'https://www.newsnroses.com/events/'], server(), []);
    eq($c['referrer'], '', 'internal referrer is not a referring site');

    $c = NR_Signup_Context::build(['email' => 'x@example.com'], ['REMOTE_ADDR' => '198.51.100.4', 'HTTP_CF_IPCOUNTRY' => 'XX'], []);
    eq($c['ip'], '198.51.100.4', 'REMOTE_ADDR fallback');
    eq($c['geo']['country'], '', 'unknown country dropped');

    eq(NR_Signup_Context::meta_city('São Paulo'), 'sopaulo', 'city: lowercase letters only');
    eq(NR_Signup_Context::meta_zip('91101-1234', 'US'), '91101', 'US zip: first 5');
    eq(NR_Signup_Context::meta_state('CA', 'US'), 'ca', 'state code');
    eq(NR_Signup_Context::meta_state('ON', 'CA'), '', 'non-US region not sent as state');
});

test('Attribution cookies: server re-issues _fbc/_fbp and keeps the click time', function () {
    $now = 1764000000000;
    $list = NR_Signup_Attribution::cookies_for(['fbclid' => 'IwAR0newClick123', 'utm' => ['utm_source' => 'facebook'], 'referrer' => 'https://m.facebook.com/', 'landing' => 'https://www.newsnroses.com/subscribe/'], ['_fbp' => 'fb.1.1732900000000.987'], $now);
    $by = array_column($list, null, 'name');
    eq($by['_fbc']['value'], 'fb.1.' . $now . '.IwAR0newClick123', 'new click → new _fbc');
    eq($by['_fbc']['days'], 90, '_fbc lasts 90 days');
    eq($by['_fbp']['value'], 'fb.1.1732900000000.987', '_fbp re-issued unchanged');
    check(NR_Signup_Context::valid_uuid($by['nr_vid']['value']), 'visitor id generated');
    eq(json_decode($by['nr_attr']['value'], true)['utm'], ['utm_source' => 'facebook'], 'UTMs stored');
    eq($by['nr_attr']['httponly'], true, 'attribution cookie is HttpOnly');
    eq($by['_fbc']['httponly'], false, '_fbc readable by the Pixel');

    $list = NR_Signup_Attribution::cookies_for(['fbclid' => 'IwAR0newClick123'], ['_fbc' => 'fb.1.1700000000000.IwAR0newClick123'], $now);
    eq(array_column($list, null, 'name')['_fbc']['value'], 'fb.1.1700000000000.IwAR0newClick123', 'same click → original timestamp kept');

    eq(NR_Signup_Attribution::cookie_domain('www.newsnroses.com'), '.newsnroses.com', 'cookie domain matches the Pixel');
    eq(NR_Signup_Attribution::cookie_domain('localhost'), '', 'localhost: host-only');
});

test('Settings: falls back to the old plugins; constants win', function () {
    $GLOBALS['T']['options']['nr_beehiiv_api_key'] = 'old_bh';
    $GLOBALS['T']['options']['nr_meta_graph_version'] = 'v22.0';
    $GLOBALS['T']['options']['nr_meta_test_event_code'] = 'OLDTEST';
    eq(NR_Signup_Settings::get('beehiiv_api_key'), 'old_bh', 'old Beehiiv key used');
    eq(NR_Signup_Settings::get('meta_graph_version'), 'v22.0', 'old graph version used');
    eq(NR_Signup_Settings::get('meta_test_event_code'), '', 'old test event code NOT inherited');
    t_settings(['beehiiv_api_key' => 'new_bh']);
    eq(NR_Signup_Settings::get('beehiiv_api_key'), 'new_bh', 'own setting wins');
    unset($GLOBALS['T']['options']['nr_meta_graph_version']);
    eq(NR_Signup_Settings::get('meta_graph_version'), NR_Signup_Settings::DEFAULT_GRAPH_VERSION, 'default graph version');
});

test('Form markup: accessible, works without JavaScript, escapes attributes', function () {
    configure();
    $html = NR_Signup_Form::render(['button' => 'Join <now>', 'location' => 'Subscribe Page!', 'accent' => '#cc0000', 'redirect' => 'https://evil.example/']);
    check(strpos($html, 'action="https://www.newsnroses.com/wp-admin/admin-post.php"') !== false, 'posts to admin-post.php without JS');
    check(strpos($html, 'name="action" value="nr_signup"') !== false, 'admin-post action');
    check(strpos($html, 'type="email"') !== false && strpos($html, 'autocomplete="email"') !== false, 'email input with autocomplete');
    check(strpos($html, '<label class="nr-signup__label"') !== false, 'has a label');
    check(strpos($html, 'role="status"') !== false && strpos($html, 'aria-live="polite"') !== false, 'live status region');
    check(strpos($html, 'name="nr_website"') !== false && strpos($html, 'tabindex="-1"') !== false, 'honeypot');
    check(strpos($html, 'Join &lt;now&gt;') !== false, 'button text escaped');
    check(strpos($html, 'data-location="subscribepage"') !== false, 'location slugged');
    check(strpos($html, '--nr-accent:#cc0000') !== false, 'accent colour');
    check(strpos($html, 'data-redirect="https://evil.example/"') !== false, 'author-chosen redirect kept (the no-JS path only allows this site)');
    check(strpos($html, 'nr-signup__turnstile') === false, 'no Turnstile box when not configured');
});

test('Form markup: no-JS result message after redirect', function () {
    configure();
    $_GET['nr_signup'] = 'ok';
    $html = NR_Signup_Form::render([]);
    check((bool) preg_match('/<form[^>]*hidden/', $html), 'form hidden after success');
    check((bool) preg_match('/nr-signup__success" tabindex="-1">/', $html), 'success visible');
    $_GET['nr_signup'] = 'invalid_email';
    $html = NR_Signup_Form::render([]);
    // second instance on the same page doesn't repeat the message
    check(strpos($html, 'Please enter a valid email address.') === false, 'only the first form shows the result');
    unset($_GET['nr_signup']);
});

test('Form markup: honeypot stays hidden even without the stylesheet', function () {
    configure();
    $html = NR_Signup_Form::render([]);
    check((bool) preg_match('/class="nr-signup__hp"[^>]*style="position:absolute;left:-10000px/', $html), 'honeypot hidden by inline style');
});

test('Stylesheet: printed with the form only when the page head is already out', function () {
    configure();
    $html = NR_Signup_Form::render([]);
    check(strpos($html, 'id="nr-signup-css"') === false, 'normal page: left to wp_head, not inlined');

    t_reset();
    configure();
    $GLOBALS['T']['did_action']['wp_head'] = 1;
    $first  = NR_Signup_Form::render([]);
    $second = NR_Signup_Form::render([]);
    check(strpos($first, '<link rel="stylesheet" id="nr-signup-css"') === 0, 'late render (Raw HTML / editor): link printed before the form');
    check(strpos($first, 'nr-signup.css?ver=test') !== false, 'versioned URL');
    check(strpos($second, 'nr-signup-css') === false, 'second form on the page: not printed twice');
});

test('Settings screen: Beehiiv save & connect only saves keys Beehiiv accepts', function () {
    t_http('GET', 'api.beehiiv.com/v2/publications/pub_bad', t_resp(401, ['errors' => []]));
    t_http('GET', 'api.beehiiv.com/v2/publications/pub_good', t_resp(200, ['data' => ['id' => 'pub_good', 'name' => "News N' Roses"]]));

    $bad = NR_Signup_Admin_Api::beehiiv_connect(new WP_REST_Request(['api_key' => 'k1', 'publication_id' => 'pub_bad']));
    check($bad instanceof WP_Error, 'rejected key → error');
    eq($bad->get_error_message(), 'Beehiiv rejected the API key.', 'clear message');
    eq(NR_Signup_Settings::get('beehiiv_api_key'), '', 'nothing saved');

    $ok = NR_Signup_Admin_Api::beehiiv_connect(new WP_REST_Request(['api_key' => ' k2 ', 'publication_id' => 'pub_good']));
    eq($ok->data['publication_name'], "News N' Roses", 'publication name returned');
    eq($ok->data['state']['beehiiv']['connected'], true, 'connected');
    eq(NR_Signup_Settings::get('beehiiv_api_key'), 'k2', 'key saved (trimmed)');
    eq(NR_Signup_Settings::source('beehiiv_api_key'), 'own', 'own setting');
    check(strpos(json_encode($ok->data), 'k2') === false, 'API key never sent back to the browser');
});

test('Settings screen: Beehiiv test connection uses saved keys', function () {
    configure();
    t_http('GET', 'api.beehiiv.com/v2/publications/pub_test', t_resp(200, ['data' => ['name' => 'NNR']]));
    $r = NR_Signup_Admin_Api::beehiiv_test();
    eq($r->data['ok'], true, 'OK');
    eq($r->data['publication_name'], 'NNR', 'name');
    $call = t_calls('pub_test')[0];
    eq($call['args']['headers']['Authorization'], 'Bearer bh_key', 'saved key used');

    t_reset();
    configure();
    t_http('GET', 'api.beehiiv.com/v2/publications/pub_test', t_resp(404, []));
    $r = NR_Signup_Admin_Api::beehiiv_test();
    check($r instanceof WP_Error && strpos($r->get_error_message(), 'Publication ID') !== false, '404 → check the Publication ID');
});

test('Settings screen: Disconnect also stops using the old plugin key', function () {
    $GLOBALS['T']['options']['nr_beehiiv_api_key'] = 'old_key';
    $GLOBALS['T']['options']['nr_beehiiv_publication_id'] = 'pub_old';
    eq(NR_Signup_Admin_Api::state()['beehiiv']['source'], 'legacy', 'starts on the old plugin key');
    eq(NR_Signup_Beehiiv::configured(), true, 'connected via old plugin');

    $r = NR_Signup_Admin_Api::beehiiv_disconnect();
    eq($r->data['state']['beehiiv']['connected'], false, 'disconnected');
    eq(NR_Signup_Settings::get('beehiiv_api_key'), '', 'old key no longer used');

    t_http('GET', 'api.beehiiv.com/v2/publications/pub_new', t_resp(200, ['data' => ['name' => 'NNR']]));
    NR_Signup_Admin_Api::beehiiv_connect(new WP_REST_Request(['api_key' => 'new_key', 'publication_id' => 'pub_new']));
    eq(NR_Signup_Settings::get('beehiiv_api_key'), 'new_key', 'reconnect works');
});

test('Settings screen: save keeps secrets unless replaced, validates fields', function () {
    t_settings(['meta_access_token' => 'tok_saved', 'turnstile_secret_key' => 'ts_saved', 'beehiiv_api_key' => 'bh', 'beehiiv_publication_id' => 'pub_x']);
    $r = NR_Signup_Admin_Api::save_settings(new WP_REST_Request([
        'meta_enabled' => true, 'meta_pixel_id' => '960459449899072', 'meta_access_token' => '',
        'meta_graph_version' => 'v99', 'meta_test_event_code' => 'TEST1', 'meta_ldu' => false,
        'turnstile_site_key' => 'site', 'turnstile_secret_key' => 'ts_new', 'alert_email' => 'not-an-email',
        'beehiiv_send_welcome' => false,
    ]));
    eq(NR_Signup_Settings::get('meta_access_token'), 'tok_saved', 'blank token keeps the saved one');
    eq(NR_Signup_Settings::get('turnstile_secret_key'), 'ts_new', 'typed secret replaces');
    eq(NR_Signup_Settings::get('meta_pixel_id'), '960459449899072', 'pixel saved');
    eq(NR_Signup_Settings::get('meta_test_event_code'), 'TEST1', 'test code saved');
    eq(NR_Signup_Settings::enabled('beehiiv_send_welcome'), false, 'welcome email toggle saved');
    eq(NR_Signup_Settings::get('beehiiv_api_key'), 'bh', 'Beehiiv connection untouched by Save settings');
    eq(count($r->data['errors']), 2, 'bad graph version + bad email reported');
    eq(NR_Signup_Settings::get('meta_graph_version'), NR_Signup_Settings::DEFAULT_GRAPH_VERSION, 'bad graph version not saved');
    $json = json_encode($r->data);
    check(strpos($json, 'tok_saved') === false && strpos($json, 'ts_new') === false, 'secrets never sent back');

    NR_Signup_Admin_Api::save_settings(new WP_REST_Request(['meta_access_token__clear' => true]));
    eq(NR_Signup_Settings::get('meta_access_token'), '', 'clear removes the token');
});

test('Settings screen: Meta test connection reads the Pixel, sends no event', function () {
    configure();
    t_http('GET', 'graph.facebook.com', t_resp(200, ['id' => PIXEL, 'name' => 'NNR Pixel']));
    $r = NR_Signup_Admin_Api::meta_test(new WP_REST_Request([]));
    eq($r->data['pixel_name'], 'NNR Pixel', 'pixel name');
    eq(count(t_calls('/events')), 0, 'no event sent');
    eq(t_calls('graph.facebook.com')[0]['method'], 'GET', 'read-only GET');

    t_reset();
    configure();
    t_http('GET', 'graph.facebook.com', t_resp(400, ['error' => ['message' => 'Invalid OAuth access token - Cannot parse access token']]));
    $r = NR_Signup_Admin_Api::meta_test(new WP_REST_Request(['meta_access_token' => 'typed_token']));
    check($r instanceof WP_Error && strpos($r->get_error_message(), 'Invalid OAuth') !== false, "Meta's error shown");
    check(strpos(t_calls('graph.facebook.com')[0]['url'], 'typed_token') !== false, 'typed (unsaved) token is what gets tested');
});

test('Meta test: "Missing Permission" on read explains it and asks for a test code', function () {
    configure();
    t_http('GET', 'graph.facebook.com', t_resp(400, ['error' => ['message' => '(#100) Missing Permission', 'code' => 100]]));
    $r = NR_Signup_Admin_Api::meta_test(new WP_REST_Request(['meta_test_event_code' => '']));
    check($r instanceof WP_Error, 'not reported as OK');
    check(strpos($r->get_error_message(), 'normal for a Conversions API token') !== false, 'explains the token is probably fine');
    check(strpos($r->get_error_message(), 'Test event code') !== false, 'tells you what to do');
});

test('Meta test: with a test code, sends one labelled test event only', function () {
    configure();
    t_http('POST', 'graph.facebook.com', t_resp(200, ['events_received' => 1, 'fbtrace_id' => 'x']));
    $r = NR_Signup_Admin_Api::meta_test(new WP_REST_Request(['meta_test_event_code' => 'TEST5521']));
    eq($r->data['ok'], true, 'OK');
    eq($r->data['mode'], 'test_event', 'used the test-event check');
    check(strpos($r->data['message'], 'Test events') !== false && strpos($r->data['message'], 'TEST5521') !== false, 'tells you where to look');

    $calls = t_calls('graph.facebook.com');
    eq(count($calls), 1, 'one request');
    check(strpos($calls[0]['url'], '/v24.0/' . PIXEL . '/events') !== false, 'sent to the Pixel');
    check(strpos($calls[0]['url'], 'meta_secret_token') === false, 'token not in URL');
    $p = json_decode($calls[0]['args']['body'], true);
    eq($p['test_event_code'], 'TEST5521', 'carries the test code');
    eq($p['data'][0]['event_name'], 'NNR Signup connection test', 'clearly labelled, not CompleteRegistration');

    t_reset();
    configure();
    t_http('POST', 'graph.facebook.com', t_resp(400, ['error' => ['message' => 'Unsupported post request.', 'error_user_msg' => 'Object with ID 123 does not exist']]));
    $r = NR_Signup_Admin_Api::meta_test(new WP_REST_Request(['meta_test_event_code' => 'TEST5521']));
    check($r instanceof WP_Error && strpos($r->get_error_message(), 'does not exist') !== false, "Meta's detailed error shown");
});

test('Settings screen: saved secrets show only their last 4 characters', function () {
    t_settings(['turnstile_secret_key' => '0x4AAAAAAAsecretVALUEz9Q2', 'meta_access_token' => 'short']);
    $s    = NR_Signup_Admin_Api::state()['secrets'];
    $json = json_encode(NR_Signup_Admin_Api::state());
    eq($s['turnstile_secret_key']['set'], true, 'marked as saved');
    eq($s['turnstile_secret_key']['hint'], 'z9Q2', 'last 4 shown');
    check(strpos($json, '0x4AAAAAAAsecretVALUEz9Q2') === false && strpos($json, 'secretVALUE') === false, 'full secret never sent');
    eq($s['meta_access_token']['hint'], '', 'very short secrets show no characters at all');
});

test('Redirect URL: cleaning keeps {email}, rejects non-web addresses', function () {
    eq(NR_Signup_Settings::clean_redirect('https://www.newsnroses.com/thank-you/?email={email}'), 'https://www.newsnroses.com/thank-you/?email={email}', '{email} kept');
    eq(NR_Signup_Settings::clean_redirect('/thank-you/?email={EMAIL}'), 'https://www.newsnroses.com/thank-you/?email={email}', 'relative path made absolute');
    eq(NR_Signup_Settings::clean_redirect('javascript:alert(1)'), '', 'javascript: rejected');
    eq(NR_Signup_Settings::clean_redirect('//evil.example/x'), '', 'protocol-relative rejected');
    eq(NR_Signup_Settings::clean_redirect('ftp://x.example/'), '', 'ftp rejected');
    eq(NR_Signup_Settings::redirect_for('https://www.newsnroses.com/thank-you/?email={email}', 'a+b@example.com'),
        'https://www.newsnroses.com/thank-you/?email=a%2Bb%40example.com', 'email URL-encoded (a + stays a +)');
});

test('Redirect URL: saved from settings, used by forms, overridable per form', function () {
    $r = NR_Signup_Admin_Api::save_settings(new WP_REST_Request(['redirect_url' => 'https://www.newsnroses.com/thank-you/?email={email}']));
    eq($r->data['errors'], [], 'saved without errors');
    eq($r->data['state']['settings']['redirect_url'], 'https://www.newsnroses.com/thank-you/?email={email}', 'returned to the screen');

    $html = NR_Signup_Form::render([]);
    check(strpos($html, 'data-redirect="https://www.newsnroses.com/thank-you/?email={email}"') !== false, 'form uses the setting');
    check(strpos($html, 'name="nr_redirect"') !== false, 'no-JS form carries it too');

    $html = NR_Signup_Form::render(['redirect' => 'none']);
    check(strpos($html, 'data-redirect=""') !== false && strpos($html, 'nr_redirect') === false, 'redirect="none" stays on the page');

    $html = NR_Signup_Form::render(['redirect' => '/welcome/']);
    check(strpos($html, 'data-redirect="https://www.newsnroses.com/welcome/"') !== false, 'per-form override');

    $r = NR_Signup_Admin_Api::save_settings(new WP_REST_Request(['redirect_url' => 'not a url']));
    eq(count($r->data['errors']), 1, 'invalid URL reported');
    eq(NR_Signup_Settings::get('redirect_url'), 'https://www.newsnroses.com/thank-you/?email={email}', 'invalid URL not saved');

    NR_Signup_Admin_Api::save_settings(new WP_REST_Request(['redirect_url' => '']));
    eq(NR_Signup_Settings::get('redirect_url'), '', 'clearing turns redirects off');
});

test('Form look: settings change every form; a shortcode can still override', function () {
    $html = NR_Signup_Form::render([]);
    check(strpos($html, 'placeholder="Enter your email"') !== false, 'default placeholder');
    check(strpos($html, '>Subscribe<') !== false, 'default button text');
    check(strpos($html, '--nr-accent') === false, 'default colours come from the stylesheet');

    $r = NR_Signup_Admin_Api::save_settings(new WP_REST_Request([
        'form_placeholder' => 'Your best email', 'form_button' => 'Join free',
        'form_accent' => '#1A73E8', 'form_button_ink' => '#fff',
    ]));
    eq($r->data['errors'], [], 'saved');
    eq($r->data['state']['settings']['form_accent'], '#1a73e8', 'colour stored lowercase');

    $html = NR_Signup_Form::render([]);
    check(strpos($html, 'placeholder="Your best email"') !== false, 'placeholder from settings');
    check(strpos($html, '>Join free<') !== false, 'button text from settings');
    check(strpos($html, '--nr-accent:#1a73e8;--nr-accent-ink:#fff;') !== false, 'colours applied');

    $html = NR_Signup_Form::render(['placeholder' => 'Email for footer', 'accent' => '#000000']);
    check(strpos($html, 'placeholder="Email for footer"') !== false, 'shortcode placeholder wins');
    check(strpos($html, '--nr-accent:#000000;') !== false, 'shortcode colour wins');

    $r = NR_Signup_Admin_Api::save_settings(new WP_REST_Request(['form_accent' => 'red', 'form_button_ink' => '#12345']));
    eq(count($r->data['errors']), 2, 'bad colours reported');
    eq(NR_Signup_Settings::get('form_accent'), '#1a73e8', 'bad colour not saved');

    NR_Signup_Admin_Api::save_settings(new WP_REST_Request(['form_placeholder' => '', 'form_button' => '', 'form_accent' => '', 'form_button_ink' => '']));
    $html = NR_Signup_Form::render([]);
    check(strpos($html, 'placeholder="Enter your email"') !== false && strpos($html, '--nr-accent') === false, 'clearing restores the defaults');
});

test('Deleting a signup that is still retrying: the retry ends quietly', function () {
    configure();
    beehiiv_lookup(404);
    beehiiv_create(t_resp(503, 'down'));
    NR_Signup_Processor::submit(params(), server(), []);
    $store = NR_Signup_Store::instance();
    $id    = (int) $store->last()['id'];
    eq($store->last()['status'], 'retrying', 'queued for retry');

    eq($store->delete([$id, $id, 999]), 1, 'deleted once (duplicates and unknown IDs ignored)');
    $calls = count(t_calls());
    NR_Signup_Processor::run_retry($id);
    eq(count(t_calls()), $calls, 'retry does nothing once deleted');
    eq($store->get($id), null, 'gone');
});

/* ====================================================================== */

$r = $GLOBALS['RESULTS'];
echo "\n{$r['pass']} passed, {$r['fail']} failed\n";
exit($r['fail'] === 0 ? 0 : 1);
