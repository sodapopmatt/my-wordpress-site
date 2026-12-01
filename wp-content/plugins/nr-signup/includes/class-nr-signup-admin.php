<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * wp-admin → NR Signup: recent signups, what happened to each, and a health check.
 */
class NR_Signup_Admin {

    const PAGE = 'nr-signup';

    private static $settings_hook = '';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
        add_action('admin_post_nr_signup_retry', [__CLASS__, 'handle_retry']);
    }

    public static function menu() {
        add_menu_page('NR Signup', 'NR Signup', 'manage_options', self::PAGE, [__CLASS__, 'render'], 'dashicons-email-alt', 58);
        add_submenu_page(self::PAGE, 'Signups', 'Signups', 'manage_options', self::PAGE, [__CLASS__, 'render']);
        self::$settings_hook = (string) add_submenu_page(self::PAGE, 'NR Signup settings', 'Settings', 'manage_options', NR_Signup_Settings::PAGE, ['NR_Signup_Settings', 'render_page']);
    }

    /** The settings screen uses WordPress's own components (same look as Beehiiv Sync), no build step. */
    public static function enqueue($hook_suffix) {
        if ($hook_suffix !== self::$settings_hook) {
            return;
        }
        wp_enqueue_style('nr-signup-admin', NR_SIGNUP_URL . 'assets/css/nr-admin-settings.css', ['wp-components'], NR_SIGNUP_VERSION);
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

    public static function render() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $store  = NR_Signup_Store::instance();
        $status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
        $paged  = max(1, isset($_GET['paged']) ? absint($_GET['paged']) : 1);
        $per    = 50;
        $rows   = $store->recent($per, ($paged - 1) * $per, $status);
        $total  = $store->count($status);
        $week   = $store->summary_since(gmdate('Y-m-d H:i:s', time() - 7 * 86400));
        $latest = $store->recent(1);

        $s = $week['status'];
        $c = $week['capi'];
        $new_total = ($s['new'] ?? 0) + ($s['reactivated'] ?? 0);
        ?>
        <div class="wrap">
            <h1>NR Signup</h1>

            <?php if (!empty($_GET['retried'])) : ?>
                <div class="notice notice-info is-dismissible"><p>Retried signup #<?php echo (int) $_GET['retried']; ?>. See its notes below.</p></div>
            <?php endif; ?>

            <?php self::render_health($latest ? $latest[0] : null); ?>

            <h2>Last 7 days</h2>
            <table class="widefat striped" style="max-width:720px">
                <tbody>
                    <tr><th>New subscribers (incl. reactivated)</th><td><strong><?php echo (int) $new_total; ?></strong></td></tr>
                    <tr><th>Already subscribed (not counted)</th><td><?php echo (int) ($s['existing'] ?? 0); ?></td></tr>
                    <tr><th>Waiting on retry</th><td><?php echo (int) ($s['retrying'] ?? 0); ?></td></tr>
                    <tr><th>Failed</th><td><?php echo (int) ($s['failed'] ?? 0); ?></td></tr>
                    <tr><th>Conversions sent to Meta</th><td><strong><?php echo (int) ($c['sent'] ?? 0); ?></strong><?php echo !empty($c['failed']) ? ' &nbsp;<span style="color:#b32d2e">' . (int) $c['failed'] . ' failed</span>' : ''; ?></td></tr>
                </tbody>
            </table>

            <h2 style="margin-top:2em">Signups</h2>
            <ul class="subsubsub">
                <?php
                $filters = ['' => 'All', 'new' => 'New', 'reactivated' => 'Reactivated', 'existing' => 'Existing', 'retrying' => 'Retrying', 'failed' => 'Failed'];
                $links   = [];
                foreach ($filters as $key => $label) {
                    $url     = admin_url('admin.php?page=' . self::PAGE . ($key ? '&status=' . $key : ''));
                    $links[] = '<li><a href="' . esc_url($url) . '"' . ($status === $key ? ' class="current"' : '') . '>' . esc_html($label) . '</a></li>';
                }
                echo implode(' | ', $links); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
                ?>
            </ul>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>#</th><th>When</th><th>Email</th><th>Result</th><th>Meta</th><th>Bot check</th><th>Source</th><th>Notes</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$rows) : ?>
                    <tr><td colspan="8">No signups yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $r) : ?>
                    <tr>
                        <td><?php echo (int) $r['id']; ?></td>
                        <td><?php echo esc_html(get_date_from_gmt($r['created_at'], 'M j, g:i a')); ?></td>
                        <td><?php echo esc_html($r['email']); ?></td>
                        <td><?php echo self::badge($r['status']); // phpcs:ignore ?></td>
                        <td><?php echo self::badge($r['capi_status']); // phpcs:ignore ?><?php echo (int) $r['fire_browser'] ? ' <span title="Browser Pixel told to fire">+ pixel</span>' : ''; ?></td>
                        <td><?php echo esc_html($r['bot_check']); ?></td>
                        <td>
                            <?php echo esc_html($r['utm_source'] ? $r['utm_source'] . ($r['utm_campaign'] ? ' / ' . $r['utm_campaign'] : '') : ($r['fbc'] ? 'meta click' : '—')); ?>
                            <?php if ($r['location']) : ?><br><small><?php echo esc_html($r['location']); ?></small><?php endif; ?>
                        </td>
                        <td>
                            <details><summary>View</summary><pre style="white-space:pre-wrap;max-width:520px;font-size:11px"><?php echo esc_html((string) $r['notes']); ?>event_id: <?php echo esc_html($r['event_id']); ?></pre></details>
                            <?php if (in_array($r['status'], ['failed', 'retrying'], true) || in_array($r['capi_status'], ['failed', 'retrying'], true)) : ?>
                                <a class="button button-small" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=nr_signup_retry&id=' . (int) $r['id']), 'nr_signup_retry_' . (int) $r['id'])); ?>">Retry now</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php
            $pages = (int) ceil($total / $per);
            if ($pages > 1) {
                echo '<div class="tablenav"><div class="tablenav-pages">';
                echo paginate_links(['base' => add_query_arg('paged', '%#%'), 'format' => '', 'current' => $paged, 'total' => $pages]); // phpcs:ignore
                echo '</div></div>';
            }
            ?>
        </div>
        <?php
    }

    private static function render_health(?array $latest) {
        $checks = [
            ['Beehiiv connected', NR_Signup_Beehiiv::configured(), 'Add the Publication ID and API key in Settings.'],
            ['Meta Conversions API connected', NR_Signup_Meta::configured(), 'Add the Pixel ID and access token in Settings (or turn Meta off).'],
            ['Meta test mode off', NR_Signup_Settings::get('meta_test_event_code') === '', 'A test event code is set: live conversions only appear in Test Events.'],
            ['Bot protection (Turnstile)', NR_Signup_Turnstile::configured(), 'Optional but recommended: add Cloudflare Turnstile keys in Settings.'],
            ['Background retries', function_exists('as_schedule_single_action'), 'Action Scheduler not found (WooCommerce off?). Falling back to WP-Cron.'],
        ];
        if ($latest) {
            $checks[] = ['Cloudflare location headers', $latest['geo_city'] !== '' || $latest['geo_zip'] !== '', 'The latest signup has no city/zip. Turn on Cloudflare → Rules → Managed Transforms → "Add visitor location headers".'];
        }
        ?>
        <h2>Health</h2>
        <table class="widefat" style="max-width:720px">
            <tbody>
            <?php foreach ($checks as [$label, $ok, $fix]) : ?>
                <tr>
                    <td style="width:28px"><?php echo $ok ? '<span style="color:#008a20" aria-label="OK">✔</span>' : '<span style="color:#b32d2e" aria-label="Problem">✖</span>'; ?></td>
                    <td><strong><?php echo esc_html($label); ?></strong><?php echo $ok ? '' : '<br><span class="description">' . esc_html($fix) . '</span>'; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    private static function badge(string $value): string {
        $colors = [
            'new' => '#008a20', 'reactivated' => '#008a20', 'sent' => '#008a20',
            'existing' => '#646970', 'skipped' => '#646970', 'unknown' => '#646970', 'pending' => '#646970',
            'processing' => '#996800', 'retrying' => '#996800',
            'failed' => '#b32d2e',
        ];
        $color = $colors[$value] ?? '#646970';
        return '<span style="display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;color:#fff;background:' . esc_attr($color) . '">' . esc_html($value) . '</span>';
    }
}
