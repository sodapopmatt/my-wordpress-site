<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * wp-admin → NNR Signup: recent signups, what happened to each, and a health check.
 */
class NR_Signup_Admin {

    const PAGE         = 'nr-signup';
    const BLOCKED_PAGE = 'nr-signup-blocked';

    private static $settings_hook = '';
    private static $signups_hook  = '';
    private static $blocked_hook  = '';

    /** Status pills: label + tone (tone only adds colour; the label always says it). */
    const RESULT = [
        'new'         => ['New', 'good'],
        'reactivated' => ['Returning', 'good'],
        'existing'    => ['Already subscribed', 'neutral'],
        'unknown'     => ['Unknown', 'neutral'],
        'processing'  => ['Processing', 'warn'],
        'retrying'    => ['Retrying', 'warn'],
        'failed'      => ['Failed', 'bad'],
    ];

    const META = [
        'sent'     => ['Sent', 'good'],
        'skipped'  => ['Not sent', 'neutral'],
        'pending'  => ['Pending', 'neutral'],
        'retrying' => ['Retrying', 'warn'],
        'failed'   => ['Failed', 'bad'],
    ];

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
        add_action('admin_post_nr_signup_retry', [__CLASS__, 'handle_retry']);
        add_action('admin_post_nr_signup_delete', [__CLASS__, 'handle_delete']);
        add_action('admin_post_nr_signup_blocked_clear', [__CLASS__, 'handle_blocked_clear']);
    }

    /** Empty the Blocked log. */
    public static function handle_blocked_clear() {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed');
        }
        check_admin_referer('nr_signup_blocked_clear');
        NR_Signup_Blocked::clear();
        wp_safe_redirect(admin_url('admin.php?page=' . self::BLOCKED_PAGE . '&cleared=1'));
        exit;
    }

    /** Delete the ticked signups (from this list only; Beehiiv is untouched). */
    public static function handle_delete() {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed');
        }
        check_admin_referer('nr_signup_delete');

        $ids     = isset($_POST['ids']) && is_array($_POST['ids']) ? array_map('absint', wp_unslash($_POST['ids'])) : [];
        $deleted = NR_Signup_Store::instance()->delete($ids);

        $back = wp_get_referer() ?: admin_url('admin.php?page=' . self::PAGE);
        $back = remove_query_arg(['retried', 'deleted', 'paged'], $back);
        wp_safe_redirect(add_query_arg('deleted', $deleted, $back));
        exit;
    }

    public static function menu() {
        self::$signups_hook = (string) add_menu_page('NNR Signup', 'NNR Signup', 'manage_options', self::PAGE, [__CLASS__, 'render'], 'dashicons-email-alt', 58);
        add_submenu_page(self::PAGE, 'Signups', 'Signups', 'manage_options', self::PAGE, [__CLASS__, 'render']);
        self::$blocked_hook = (string) add_submenu_page(self::PAGE, 'Blocked bots', 'Blocked', 'manage_options', self::BLOCKED_PAGE, [__CLASS__, 'render_blocked']);
        self::$settings_hook = (string) add_submenu_page(self::PAGE, 'NNR Signup settings', 'Settings', 'manage_options', NR_Signup_Settings::PAGE, ['NR_Signup_Settings', 'render_page']);
    }

    public static function enqueue($hook_suffix) {
        if ($hook_suffix === self::$signups_hook || $hook_suffix === self::$blocked_hook) {
            wp_enqueue_style('nr-signup-admin-signups', NR_SIGNUP_URL . 'assets/css/nr-admin-signups.css', [], NR_SIGNUP_VERSION);
            return;
        }
        if ($hook_suffix !== self::$settings_hook) {
            return;
        }
        // The settings screen uses WordPress's own components (same look as Beehiiv Sync), no build step.
        wp_enqueue_style('nr-signup', NR_SIGNUP_URL . 'assets/css/nr-signup.css', [], NR_SIGNUP_VERSION); // for the Form preview
        wp_enqueue_style('nr-signup-admin', NR_SIGNUP_URL . 'assets/css/nr-admin-settings.css', ['wp-components', 'nr-signup'], NR_SIGNUP_VERSION);
        wp_enqueue_script('nr-signup-admin', NR_SIGNUP_URL . 'assets/js/nr-admin-settings.js', ['wp-element', 'wp-components', 'wp-api-fetch'], NR_SIGNUP_VERSION, true);
        wp_add_inline_script('nr-signup-admin', 'window.nrSignupAdmin = ' . wp_json_encode([
            'path'       => '/' . NR_Signup_Rest::NS . NR_Signup_Admin_Api::BASE,
            'signupsUrl' => admin_url('admin.php?page=' . self::PAGE),
        ]) . ';', 'before');
    }

    /** "Retry now" button on a failed or retrying row. */
    public static function handle_retry() {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed');
        }
        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;
        check_admin_referer('nr_signup_retry_' . $id);

        $store = NR_Signup_Store::instance();
        $row   = $store->get($id);
        if ($row) {
            $update = [];
            if ($row['status'] === 'failed') {
                $update += ['status' => 'retrying', 'beehiiv_attempts' => 0, 'capi_status' => 'pending'];
            }
            if ($row['capi_status'] === 'failed') {
                $update += ['capi_status' => 'retrying', 'capi_attempts' => 0];
            }
            if ($update) {
                $store->update($id, $update);
            }
            $store->append_note($id, 'Manual retry by ' . wp_get_current_user()->user_login);
            NR_Signup_Processor::run_retry($id);
        }

        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE . '&retried=' . $id));
        exit;
    }

    /* ------------------------------------------------------------------ */

    const PERIODS = [
        'today'     => 'Today',
        'yesterday' => 'Yesterday',
        '4weeks'    => 'Last 4 weeks',
        'total'     => 'All Time',
    ];

    /**
     * [since, until) in GMT for a period, using the site's time zone for "today".
     * '' means no limit.
     */
    public static function period_range(string $period, ?int $now = null): array {
        $now      = $now ?? time();
        $tz       = wp_timezone();
        $midnight = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);
        $gmt      = function (DateTimeImmutable $d): string {
            return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        };

        switch ($period) {
            case 'yesterday':
                return [$gmt($midnight->modify('-1 day')), $gmt($midnight)];
            case '4weeks':
                return [gmdate('Y-m-d H:i:s', $now - 28 * 86400), ''];
            case 'total':
                return ['', ''];
            default:
                return [$gmt($midnight), ''];
        }
    }

    public static function render() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $store  = NR_Signup_Store::instance();
        $status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
        $paged  = max(1, isset($_GET['paged']) ? absint($_GET['paged']) : 1);
        $per    = 50;
        $period = isset($_GET['period']) ? sanitize_key(wp_unslash($_GET['period'])) : 'today';
        if (!isset(self::PERIODS[$period])) {
            $period = 'today';
        }
        [$since, $until] = self::period_range($period);
        $rows   = $store->recent($per, ($paged - 1) * $per, $status, $since, $until);
        $total  = $store->count($status, $since, $until);
        $summary = $store->summary_since($since, $until);
        $latest  = $store->recent(1);

        $s = $summary['status'];
        $c = $summary['capi'];
        $tiles = [
            ['New subscribers', ($s['new'] ?? 0) + ($s['reactivated'] ?? 0)],
            ['Already subscribed', $s['existing'] ?? 0],
            ['Sent to Meta', $c['sent'] ?? 0],
            ['Needs attention', ($s['retrying'] ?? 0) + ($s['failed'] ?? 0) + ($c['failed'] ?? 0)],
        ];
        ?>
        <div class="wrap nr-signups">
            <div class="nr-head">
                <h1>Signups</h1>
                <?php $blocked_today = NR_Signup_Blocked::count_since(self::today_start()); ?>
                <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=' . self::BLOCKED_PAGE)); ?>">Blocked today: <?php echo esc_html(number_format_i18n($blocked_today)); ?></a>
                <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=' . NR_Signup_Settings::PAGE)); ?>">Settings</a>
            </div>

            <?php if (!empty($_GET['retried'])) : ?>
                <div class="notice notice-info is-dismissible"><p>Retried signup #<?php echo (int) $_GET['retried']; ?>.</p></div>
            <?php endif; ?>
            <?php if (isset($_GET['deleted'])) :
                $n = (int) $_GET['deleted']; ?>
                <div class="notice notice-success is-dismissible"><p><?php echo esc_html(sprintf(_n('Deleted %d signup.', 'Deleted %d signups.', $n), $n)); ?></p></div>
            <?php endif; ?>

            <?php self::render_health($latest ? $latest[0] : null); ?>

            <div class="nr-tiles" aria-label="<?php echo esc_attr(self::PERIODS[$period]); ?>">
                <?php foreach ($tiles as [$label, $value]) : ?>
                    <div class="nr-tile">
                        <div class="nr-tile__value"><?php echo esc_html(number_format_i18n((int) $value)); ?></div>
                        <div class="nr-tile__label"><?php echo esc_html($label); ?></div>
                    </div>
                <?php endforeach; ?>
                <form class="nr-tiles__period" method="get">
                    <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>" />
                    <?php if ($status !== '') : ?><input type="hidden" name="status" value="<?php echo esc_attr($status); ?>" /><?php endif; ?>
                    <select name="period" aria-label="Period" onchange="this.form.submit()">
                        <?php foreach (self::PERIODS as $key => $label) : ?>
                            <option value="<?php echo esc_attr($key); ?>"<?php selected($period, $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <noscript><button type="submit" class="button button-small">Go</button></noscript>
                </form>
            </div>

            <form class="nr-card" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-nr-delete-form>
                <input type="hidden" name="action" value="nr_signup_delete" />
                <?php wp_nonce_field('nr_signup_delete'); ?>
                <div class="nr-card__bar">
                    <nav class="nr-filters" aria-label="Filter signups">
                        <?php
                        $filters = ['' => 'All', 'new' => 'New', 'reactivated' => 'Returning', 'existing' => 'Already subscribed', 'retrying' => 'Retrying', 'failed' => 'Failed'];
                        foreach ($filters as $key => $label) {
                            $url = admin_url('admin.php?page=' . self::PAGE . ($key ? '&status=' . $key : '') . ($period !== 'today' ? '&period=' . $period : ''));
                            printf(
                                '<a href="%s" class="nr-filter%s"%s>%s</a>',
                                esc_url($url),
                                $status === $key ? ' is-active' : '',
                                $status === $key ? ' aria-current="page"' : '',
                                esc_html($label)
                            );
                        }
                        ?>
                    </nav>
                    <div class="nr-bar-right">
                        <button type="submit" class="button nr-delete" hidden>Delete <span data-nr-selected>0</span></button>
                        <span class="nr-count"><?php echo esc_html(number_format_i18n($total)); ?></span>
                    </div>
                </div>

                <?php if (!$rows) : ?>
                    <p class="nr-empty"><?php echo $period === 'total' ? 'No signups yet.' : 'No signups in this period.'; ?></p>
                <?php else : ?>
                    <table class="nr-table">
                        <thead>
                            <tr>
                                <th scope="col" class="nr-check"><input type="checkbox" data-nr-select-all aria-label="Select all signups on this page" /></th>
                                <th scope="col">Email</th>
                                <th scope="col">Result</th>
                                <th scope="col">Meta</th>
                                <th scope="col">Source</th>
                                <th scope="col">When</th>
                                <th scope="col"><span class="screen-reader-text">Details</span></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $r) : self::render_row($r); endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </form>
            <script>
            (function () {
              var form = document.querySelector('[data-nr-delete-form]');
              if (!form) return;
              var all = form.querySelector('[data-nr-select-all]');
              var btn = form.querySelector('.nr-delete');
              var count = form.querySelector('[data-nr-selected]');
              function boxes() { return form.querySelectorAll('input[name="ids[]"]'); }
              function update() {
                var n = form.querySelectorAll('input[name="ids[]"]:checked').length;
                count.textContent = n;
                btn.hidden = n === 0;
                if (all) { all.checked = n > 0 && n === boxes().length; all.indeterminate = n > 0 && n < boxes().length; }
              }
              form.addEventListener('change', function (e) {
                if (e.target === all) boxes().forEach(function (b) { b.checked = all.checked; });
                update();
              });
              form.addEventListener('submit', function (e) {
                var n = form.querySelectorAll('input[name="ids[]"]:checked').length;
                if (!n || !window.confirm('Delete ' + n + (n === 1 ? ' signup' : ' signups') + "? This only removes them from this list. It doesn't unsubscribe anyone from Beehiiv.")) {
                  e.preventDefault();
                }
              });
            })();
            </script>

            <?php
            $pages = (int) ceil($total / $per);
            if ($pages > 1) {
                echo '<div class="nr-pages">';
                echo paginate_links(['base' => add_query_arg('paged', '%#%'), 'format' => '', 'current' => $paged, 'total' => $pages, 'prev_text' => '‹', 'next_text' => '›']); // phpcs:ignore
                echo '</div>';
            }
            ?>
        </div>
        <?php
    }

    /** Unix time of midnight today in the site's time zone. */
    public static function today_start(?int $now = null): int {
        return (int) strtotime(self::period_range('today', $now)[0] . ' UTC');
    }

    /** wp-admin → NNR Signup → Blocked: submissions refused as bots (never saved as signups). */
    public static function render_blocked() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $log   = NR_Signup_Blocked::all();
        $tiles = [
            ['Blocked today', NR_Signup_Blocked::count_since(self::today_start())],
            ['Last 7 days', NR_Signup_Blocked::count_since(time() - 7 * 86400)],
            ['In this log', count($log)],
        ];
        ?>
        <div class="wrap nr-signups">
            <div class="nr-head">
                <h1>Blocked bots</h1>
                <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=' . self::PAGE)); ?>">Signups</a>
            </div>

            <?php if (!empty($_GET['cleared'])) : ?>
                <div class="notice notice-success is-dismissible"><p>Blocked log cleared.</p></div>
            <?php endif; ?>

            <p>
                These submissions were refused, so they never reached Beehiiv or Meta and aren't in the Signups list.
                The log keeps the last <?php echo (int) NR_Signup_Blocked::MAX; ?> for up to <?php echo (int) NR_Signup_Blocked::DAYS; ?> days.
                The email is whatever the bot typed: often a real person's address used without their knowledge.
            </p>

            <div class="nr-tiles">
                <?php foreach ($tiles as [$label, $value]) : ?>
                    <div class="nr-tile">
                        <div class="nr-tile__value"><?php echo esc_html(number_format_i18n((int) $value)); ?></div>
                        <div class="nr-tile__label"><?php echo esc_html($label); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="nr-card">
                <div class="nr-card__bar">
                    <span class="nr-count"><?php echo esc_html(number_format_i18n(count($log))); ?></span>
                    <?php if ($log) : ?>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="nr-bar-right"
                              onsubmit="return window.confirm('Clear the blocked log? Signups are not affected.');">
                            <input type="hidden" name="action" value="nr_signup_blocked_clear" />
                            <?php wp_nonce_field('nr_signup_blocked_clear'); ?>
                            <button type="submit" class="button">Clear log</button>
                        </form>
                    <?php endif; ?>
                </div>

                <?php if (!$log) : ?>
                    <p class="nr-empty">Nothing blocked yet.</p>
                <?php else : ?>
                    <table class="nr-table">
                        <thead>
                            <tr>
                                <th scope="col">Email</th>
                                <th scope="col">Why</th>
                                <th scope="col">From</th>
                                <th scope="col">When</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($log as $e) :
                            $from = implode(', ', array_filter([$e['city'] ?? '', $e['country'] ?? ''])); ?>
                            <tr>
                                <td class="nr-email"><?php echo esc_html(($e['email'] ?? '') !== '' ? $e['email'] : '—'); ?></td>
                                <td class="nr-source nr-why">
                                    <?php echo esc_html(NR_Signup_Blocked::label((string) ($e['reason'] ?? ''))); ?>
                                    <span class="nr-sub"><?php echo esc_html(($e['ua'] ?? '') !== '' ? $e['ua'] : 'No user agent'); ?></span>
                                    <?php if (($e['page'] ?? '') !== '') : ?><span class="nr-sub"><?php echo esc_html($e['page']); ?></span><?php endif; ?>
                                </td>
                                <td class="nr-source">
                                    <?php echo esc_html($from !== '' ? $from : 'Unknown'); ?>
                                    <?php if (($e['ip'] ?? '') !== '') : ?><span class="nr-sub"><?php echo esc_html($e['ip']); ?></span><?php endif; ?>
                                </td>
                                <td class="nr-when"><?php echo esc_html(wp_date('M j, g:i a', (int) $e['t'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    private static function render_row(array $r) {
        $id         = (int) $r['id'];
        $needs_help = in_array($r['status'], ['failed', 'retrying'], true) || in_array($r['capi_status'], ['failed', 'retrying'], true);
        ?>
        <tr>
            <td class="nr-check"><input type="checkbox" name="ids[]" value="<?php echo $id; ?>" aria-label="<?php echo esc_attr('Select ' . $r['email']); ?>" /></td>
            <td class="nr-email"><?php echo esc_html($r['email']); ?></td>
            <td><?php echo self::pill(self::RESULT, $r['status']); // phpcs:ignore -- escaped in pill() ?></td>
            <td>
                <?php echo self::pill(self::META, $r['capi_status']); // phpcs:ignore -- escaped in pill() ?>
            </td>
            <td class="nr-source">
                <?php echo esc_html(self::source($r)); ?>
                <?php if ($r['location']) : ?><span class="nr-sub"><?php echo esc_html($r['location']); ?></span><?php endif; ?>
            </td>
            <td class="nr-when"><?php echo esc_html(get_date_from_gmt($r['created_at'], 'M j, g:i a')); ?></td>
            <td class="nr-actions">
                <?php if ($needs_help) : ?>
                    <a class="button button-small" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=nr_signup_retry&id=' . $id), 'nr_signup_retry_' . $id)); ?>">Retry</a>
                <?php endif; ?>
                <details class="nr-details">
                    <summary>Details</summary>
                    <div class="nr-details__body">
                        <dl>
                            <dt>Bot check</dt><dd><?php echo esc_html($r['bot_check'] ?: '—'); ?></dd>
                            <dt>Browser pixel</dt><dd><?php echo (int) $r['fire_browser'] ? 'Fired' : 'Not fired'; ?></dd>
                            <dt>Event ID</dt><dd><code><?php echo esc_html($r['event_id']); ?></code></dd>
                            <?php if ($r['source_url']) : ?><dt>Page</dt><dd><?php echo esc_html($r['source_url']); ?></dd><?php endif; ?>
                        </dl>
                        <?php if (trim((string) $r['notes']) !== '') : ?>
                            <pre><?php echo esc_html(trim((string) $r['notes'])); ?></pre>
                        <?php endif; ?>
                    </div>
                </details>
            </td>
        </tr>
        <?php
    }

    /** Where the signup came from, in plain words. */
    private static function source(array $r): string {
        if ($r['utm_source']) {
            return $r['utm_source'] . ($r['utm_campaign'] ? ' · ' . $r['utm_campaign'] : '');
        }
        if ($r['fbc']) {
            return 'Meta ad';
        }
        if ($r['referrer']) {
            $host = wp_parse_url($r['referrer'], PHP_URL_HOST);
            return $host ? preg_replace('/^www\./', '', $host) : 'Referral';
        }
        return 'Direct';
    }

    private static function pill(array $map, string $value): string {
        [$label, $tone] = $map[$value] ?? [ucfirst($value), 'neutral'];
        return '<span class="nr-pill is-' . esc_attr($tone) . '">' . esc_html($label) . '</span>';
    }

    /** One row of chips; text only appears for something that needs fixing. */
    private static function render_health(?array $latest) {
        $checks = [
            ['Beehiiv', NR_Signup_Beehiiv::configured(), 'Connect Beehiiv in Settings.'],
            ['Meta', NR_Signup_Meta::configured(), 'Meta is off or missing its Pixel ID or token.'],
            ['Live mode', NR_Signup_Settings::get('meta_test_event_code') === '', 'Meta test mode is on: clear the test event code before going live.'],
            ['Bot protection', NR_Signup_Turnstile::configured(), ''],
            ['Retries', function_exists('as_schedule_single_action'), 'Action Scheduler not found; using WP-Cron.'],
        ];
        if ($latest) {
            $checks[] = ['Location', $latest['geo_city'] !== '' || $latest['geo_zip'] !== '', 'No city/zip: turn on Cloudflare → Rules → Managed Transforms → "Add visitor location headers".'];
        }

        $problems = array_filter($checks, function ($c) { return !$c[1] && $c[2] !== ''; });
        ?>
        <div class="nr-health">
            <?php foreach ($checks as [$label, $ok]) : ?>
                <span class="nr-chip <?php echo $ok ? 'is-ok' : 'is-off'; ?>">
                    <?php echo esc_html($label); ?><span class="screen-reader-text"><?php echo $ok ? ': OK' : ': needs attention'; ?></span>
                </span>
            <?php endforeach; ?>
        </div>
        <?php if ($problems) : ?>
            <ul class="nr-problems">
                <?php foreach ($problems as [$label, , $fix]) : ?>
                    <li><?php echo esc_html($fix); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php
    }
}
