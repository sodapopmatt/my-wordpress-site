<?php
/**
 * Minimal WordPress stand-ins so the plugin's logic runs offline:
 * options, transients, HTTP (scripted), mail, and an in-memory signups table.
 * Nothing here talks to Beehiiv, Meta or Cloudflare.
 */

define('ABSPATH', __DIR__ . '/');
define('NR_SIGNUP_TESTING', true);
define('NR_SIGNUP_VERSION', 'test');
define('NR_SIGNUP_URL', 'https://www.newsnroses.com/wp-content/plugins/nr-signup/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('ARRAY_A', 'ARRAY_A');

/* ---------- state ---------- */

$GLOBALS['T'] = [];

function t_reset() {
    $GLOBALS['T'] = [
        'options'    => ['admin_email' => 'admin@example.com'],
        'transients' => [],
        'http_log'   => [],
        'http_routes'=> [],
        'mail'       => [],
        'scheduled'  => [],
        'did_action' => [],
        'wp_styles'  => (object) ['done' => []],
    ];
    NR_Signup_Store::set_instance(new T_Memory_Store());
    (function () { self::$instance_count = 0; self::$config_printed = false; })->bindTo(null, NR_Signup_Form::class)();
    NR_Signup_Queue::$scheduler = function ($id, $delay) {
        $GLOBALS['T']['scheduled'][] = ['id' => $id, 'delay' => $delay];
    };
}

/** Script an HTTP response. $match is a substring of the URL; responses are used in order, the last repeats. */
function t_http(string $method, string $match, ...$responses) {
    $GLOBALS['T']['http_routes'][] = ['method' => $method, 'match' => $match, 'responses' => $responses];
}

function t_resp(int $code, $body = null) {
    return ['response' => ['code' => $code], 'body' => is_string($body) ? $body : json_encode($body)];
}

function t_calls(string $match = ''): array {
    return array_values(array_filter($GLOBALS['T']['http_log'], function ($c) use ($match) {
        return $match === '' || strpos($c['url'], $match) !== false;
    }));
}

function t_settings(array $values) {
    $GLOBALS['T']['options']['nr_signup_settings'] = array_merge(NR_Signup_Settings::defaults(), $values);
}

/* ---------- WordPress functions ---------- */

class WP_Error {
    private $m;
    public $data;
    public function __construct($code = '', $message = '', $data = null) { $this->m = $message; $this->data = $data; }
    public function get_error_message() { return $this->m; }
}

class WP_REST_Request {
    private $p;
    public function __construct(array $params = []) { $this->p = $params; }
    public function get_param($k) { return $this->p[$k] ?? null; }
    public function get_json_params() { return $this->p; }
    public function get_body_params() { return $this->p; }
}

class WP_REST_Response {
    public $data; public $status; public $headers = [];
    public function __construct($data = null, $status = 200) { $this->data = $data; $this->status = $status; }
    public function header($k, $v) { $this->headers[$k] = $v; }
}

function current_user_can($cap) { return true; }

function add_action(...$a) {}
function add_filter(...$a) {}
function add_shortcode(...$a) {}
function register_rest_route(...$a) {}
function is_admin() { return false; }
function get_option($k, $d = false) { return $GLOBALS['T']['options'][$k] ?? $d; }
function update_option($k, $v, $autoload = null) { $GLOBALS['T']['options'][$k] = $v; return true; }
function get_transient($k) {
    $t = $GLOBALS['T']['transients'][$k] ?? null;
    return ($t && $t['exp'] > time()) ? $t['v'] : false;
}
function set_transient($k, $v, $ttl) { $GLOBALS['T']['transients'][$k] = ['v' => $v, 'exp' => time() + $ttl]; return true; }
function delete_transient($k) { unset($GLOBALS['T']['transients'][$k]); return true; }

function _t_http($method, $url, $args) {
    $GLOBALS['T']['http_log'][] = ['method' => $method, 'url' => $url, 'args' => $args];
    foreach ($GLOBALS['T']['http_routes'] as &$route) {
        if ($route['method'] === $method && strpos($url, $route['match']) !== false) {
            $r = count($route['responses']) > 1 ? array_shift($route['responses']) : $route['responses'][0];
            return $r;
        }
    }
    return new WP_Error('no_route', 'No fake HTTP route for ' . $method . ' ' . $url);
}
function wp_remote_get($url, $args = []) { return _t_http('GET', $url, $args); }
function wp_remote_post($url, $args = []) { return _t_http('POST', $url, $args); }
function wp_remote_retrieve_response_code($r) { return is_array($r) ? $r['response']['code'] : ''; }
function wp_remote_retrieve_body($r) { return is_array($r) ? $r['body'] : ''; }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_mail($to, $subject, $message) { $GLOBALS['T']['mail'][] = compact('to', 'subject', 'message'); return true; }

function wp_json_encode($v) { return json_encode($v, JSON_UNESCAPED_SLASHES); }
function wp_generate_uuid4() {
    $b = random_bytes(16);
    $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
    $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}
function is_email($e) { return (bool) filter_var($e, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($s) { return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags((string) $s))); }
function sanitize_key($s) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $s)); }
function sanitize_hex_color($c) { return preg_match('/^#([A-Fa-f0-9]{3}){1,2}$/', (string) $c) ? $c : null; }
function wp_unslash($v) { return is_string($v) ? stripslashes($v) : $v; }
function esc_url_raw($u, $protocols = null) {
    $u = trim((string) $u);
    $scheme = strtolower((string) parse_url($u, PHP_URL_SCHEME));
    $allowed = $protocols ?: ['http', 'https', 'mailto'];
    if ($scheme !== '' && !in_array($scheme, $allowed, true)) return '';
    return preg_replace('/[^a-z0-9\-~+_.?#=!&;,\/:%@$|*\'()\[\]]/i', '', $u);
}
function esc_url($u) { return htmlspecialchars((string) $u, ENT_QUOTES); }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
function remove_query_arg($key, $url = false) { $url = $url === false ? ($_SERVER["REQUEST_URI"] ?? "/") : $url; $p = explode("?", $url, 2); if (count($p) < 2) return $url; parse_str($p[1], $q); foreach ((array) $key as $k) unset($q[$k]); return $p[0] . ($q ? "?" . http_build_query($q) : ""); }
if (!function_exists("wp_timezone")) { function wp_timezone() { return new DateTimeZone($GLOBALS["T"]["timezone"] ?? "America/Los_Angeles"); } }
function home_url($p = '') { return 'https://www.newsnroses.com' . $p; }
function admin_url($p = '') { return 'https://www.newsnroses.com/wp-admin/' . $p; }
function rest_url($p = '') { return 'https://www.newsnroses.com/wp-json/' . $p; }
function wp_validate_redirect($u, $d = '') {
    $h = parse_url((string) $u, PHP_URL_HOST);
    return ($h && preg_replace('/^www\./', '', $h) === 'newsnroses.com') ? $u : $d;
}
function shortcode_atts($defaults, $atts) {
    $out = [];
    foreach ($defaults as $k => $v) { $out[$k] = array_key_exists($k, $atts) ? $atts[$k] : $v; }
    return $out;
}
function wp_enqueue_style(...$a) {}
function did_action($hook) { return $GLOBALS['T']['did_action'][$hook] ?? 0; }
function wp_styles() { return $GLOBALS['T']['wp_styles']; }
function wp_style_is($handle, $list = 'enqueued') { return $list === 'done' && in_array($handle, $GLOBALS['T']['wp_styles']->done, true); }
function wp_enqueue_script(...$a) { $GLOBALS['T']['enqueued'][] = $a[0]; }
function wp_register_style(...$a) {}
function wp_register_script(...$a) {}
function wp_localize_script(...$a) {}

/* ---------- plugin ---------- */

$dir = dirname(__DIR__) . '/includes/';
foreach ([
    'settings', 'store', 'context', 'attribution', 'turnstile', 'beehiiv', 'meta',
    'queue', 'blocked', 'processor', 'rest', 'form', 'admin-api', 'admin', 'plugin',
] as $f) {
    require_once $dir . "class-nr-signup-{$f}.php";
}

/* ---------- in-memory signups table ---------- */

class T_Memory_Store {
    public $rows = [];
    private $next = 1;

    public function insert(array $data): int {
        $id = $this->next++;
        $now = NR_Signup_Store::now();
        $this->rows[$id] = array_map(function ($v) { return $v === null ? null : (string) $v; }, $data + [
            'created_at' => $now, 'updated_at' => $now, 'notes' => '',
        ]) + ['id' => (string) $id];
        $this->rows[$id]['id'] = (string) $id;
        return $id;
    }
    public function update(int $id, array $data): bool {
        foreach ($data as $k => $v) { $this->rows[$id][$k] = $v === null ? null : (string) $v; }
        $this->rows[$id]['updated_at'] = NR_Signup_Store::now();
        return true;
    }
    public function append_note(int $id, string $note) { $this->rows[$id]['notes'] .= $note . "\n"; }
    public function get(int $id): ?array { return $this->rows[$id] ?? null; }
    public function find_recent(string $hash, string $since): ?array {
        foreach (array_reverse($this->rows) as $r) {
            if ($r['email_hash'] === $hash && $r['created_at'] >= $since) return $r;
        }
        return null;
    }
    public function find_needing_retry(string $stuck, string $stale): array {
        $ids = [];
        foreach ($this->rows as $r) {
            if (($r['status'] === 'processing' && $r['updated_at'] < $stuck)
                || (($r['status'] === 'retrying' || $r['capi_status'] === 'retrying') && $r['updated_at'] < $stale)) {
                $ids[] = (int) $r['id'];
            }
        }
        return $ids;
    }
    public function scrub_before(string $before): int {
        $n = 0;
        foreach ($this->rows as &$r) {
            if ($r['created_at'] < $before && $r['ip'] !== null && $r['status'] !== 'retrying' && $r['capi_status'] !== 'retrying') {
                $r['ip'] = $r['user_agent'] = $r['fbp'] = $r['fbc'] = $r['visitor_id'] = null;
                $n++;
            }
        }
        return $n;
    }
    public function delete(array $ids): int {
        $n = 0;
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if (isset($this->rows[$id])) { unset($this->rows[$id]); $n++; }
        }
        return $n;
    }
    public function last(): array { return end($this->rows); }
}

/* ---------- tiny test runner ---------- */

$GLOBALS['RESULTS'] = ['pass' => 0, 'fail' => 0];

function test(string $name, callable $fn) {
    t_reset();
    echo "\n{$name}\n";
    try {
        $fn();
    } catch (Throwable $e) {
        echo "  FAIL  threw " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
        $GLOBALS['RESULTS']['fail']++;
    }
}

function check($cond, string $label) {
    if ($cond) {
        echo "  PASS  {$label}\n";
        $GLOBALS['RESULTS']['pass']++;
    } else {
        echo "  FAIL  {$label}\n";
        $GLOBALS['RESULTS']['fail']++;
    }
}

function eq($actual, $expected, string $label) {
    $ok = $actual === $expected;
    check($ok, $label . ($ok ? '' : ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')'));
}
