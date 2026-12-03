<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The [nr_signup] form.
 *
 * Works without JavaScript (posts to admin-post.php and redirects back), and
 * with JavaScript submits in place via the REST endpoint.
 */
class NR_Signup_Form {

    const SHORTCODE = 'nr_signup';

    private static $instance_count = 0;
    private static $config_printed = false;

    public static function defaults(): array {
        return [
            // Site-wide wording and colours come from NNR Signup → Settings → Form;
            // a single form can still override them with these shortcode options.
            'button'        => NR_Signup_Settings::form('form_button'),
            'placeholder'   => NR_Signup_Settings::form('form_placeholder'),
            'label'         => 'Email address',
            'fineprint'     => '',
            'success_title' => "You're in!",
            'success_text'  => 'Thanks for subscribing. Keep an eye on your inbox. The next issue is on its way.',
            'already_title' => "Hold up... You're already subscribed!",
            'already_text'  => "Can't find our emails? Search your inbox for News N' Roses and check your Promotions and spam folders. Move one to your inbox so the rest land there too.",
            'location'      => '',
            'layout'        => 'inline',   // inline | stacked
            'theme'         => 'light',    // light | dark
            'accent'        => '',         // e.g. #cc0000
            'redirect'      => '',         // '' = the Settings redirect URL, 'none' = stay on the page, or a URL ({email} allowed)
        ];
    }

    public static function register_shortcode() {
        add_shortcode(self::SHORTCODE, [__CLASS__, 'render']);
    }

    /* ------------------------------------------------------------------ */
    /* Assets                                                              */
    /* ------------------------------------------------------------------ */

    public static function enqueue_assets() {
        // Tiny site-wide script: only does anything on visits that arrive with fbclid/UTMs.
        wp_enqueue_script('nr-signup-attribution', NR_SIGNUP_URL . 'assets/js/nr-attribution.js', [], NR_SIGNUP_VERSION, ['in_footer' => true, 'strategy' => 'defer']);
        wp_localize_script('nr-signup-attribution', 'nrSignupAttr', ['url' => esc_url_raw(rest_url(NR_Signup_Rest::NS . '/attr'))]);

        wp_register_style('nr-signup', NR_SIGNUP_URL . 'assets/css/nr-signup.css', [], NR_SIGNUP_VERSION);
        wp_register_script('nr-signup', NR_SIGNUP_URL . 'assets/js/nr-signup.js', [], NR_SIGNUP_VERSION, ['in_footer' => true, 'strategy' => 'defer']);

        // Load the stylesheet in <head> when we can tell the page has the form (avoids a flash of unstyled form).
        $post = get_post();
        if (is_singular() && $post && has_shortcode((string) $post->post_content, self::SHORTCODE)) {
            wp_enqueue_style('nr-signup');
        }
    }

    /**
     * Make sure the stylesheet loads, then queue the script.
     *
     * @return string A <link> tag to print with the form, or ''. When the page
     *   head has already been printed (form inside a WPBakery Raw HTML block,
     *   a widget, or the WPBakery editor preview, which never prints a footer)
     *   a late wp_enqueue_style() would land in the footer or nowhere, leaving
     *   the form unstyled. Printing the link with the form fixes both.
     */
    private static function enqueue_form_assets(): string {
        $link = '';
        if (!wp_style_is('nr-signup', 'done')) {
            if (did_action('wp_head')) {
                $link = sprintf(
                    '<link rel="stylesheet" id="nr-signup-css" href="%s" media="all" />',
                    esc_url(NR_SIGNUP_URL . 'assets/css/nr-signup.css?ver=' . NR_SIGNUP_VERSION)
                );
                wp_styles()->done[] = 'nr-signup'; // never print it a second time
            } else {
                wp_enqueue_style('nr-signup');
            }
        }

        wp_enqueue_script('nr-signup');

        $site_key = NR_Signup_Settings::get('turnstile_site_key');
        if ($site_key !== '' && NR_Signup_Turnstile::configured()) {
            wp_enqueue_script('cf-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit', [], null, ['in_footer' => true, 'strategy' => 'defer']);
        }

        if (!self::$config_printed) {
            self::$config_printed = true;
            wp_localize_script('nr-signup', 'nrSignupConfig', [
                'restUrl'          => esc_url_raw(rest_url(NR_Signup_Rest::NS . '/signup')),
                'turnstileSiteKey' => NR_Signup_Turnstile::configured() ? $site_key : '',
                'messages'         => [
                    'invalid' => NR_Signup_Processor::MESSAGES['invalid_email'],
                    'network' => "We couldn't reach the server. Check your connection and try again.",
                    'generic' => NR_Signup_Processor::MESSAGES['server_error'],
                    'suggest' => 'Did you mean %s?',
                ],
            ]);
        }

        return $link;
    }

    /* ------------------------------------------------------------------ */
    /* Markup                                                              */
    /* ------------------------------------------------------------------ */

    public static function render($atts = []): string {
        $a = shortcode_atts(self::defaults(), is_array($atts) ? $atts : [], self::SHORTCODE);

        $style_link = self::enqueue_form_assets();

        self::$instance_count++;
        $uid = 'nr-signup-' . self::$instance_count;

        $layout = $a['layout'] === 'stacked' ? 'stacked' : 'inline';
        $theme  = $a['theme'] === 'dark' ? 'dark' : 'light';
        $accent = sanitize_hex_color((string) $a['accent']) ?: sanitize_hex_color(NR_Signup_Settings::get('form_accent'));
        $ink    = sanitize_hex_color(NR_Signup_Settings::get('form_button_ink'));
        $style  = ($accent ? '--nr-accent:' . $accent . ';' : '') . ($ink ? '--nr-accent-ink:' . $ink . ';' : '');

        // Result of a no-JavaScript submission (?nr_signup=ok|already|<error code>).
        $result  = isset($_GET['nr_signup']) ? sanitize_key(wp_unslash($_GET['nr_signup'])) : '';
        $success = $result === 'ok' && self::$instance_count === 1;
        $already = $result === 'already' && self::$instance_count === 1;
        $error   = ($result !== '' && $result !== 'ok' && $result !== 'already' && self::$instance_count === 1)
            ? (NR_Signup_Processor::MESSAGES[$result] ?? NR_Signup_Processor::MESSAGES['server_error'])
            : '';

        $site_key = NR_Signup_Turnstile::configured() ? NR_Signup_Settings::get('turnstile_site_key') : '';
        $redirect = self::redirect_template((string) $a['redirect']);

        ob_start();
        echo $style_link; // phpcs:ignore WordPress.Security.EscapeOutput -- built with esc_url above
        ?>
<div class="nr-signup nr-signup--<?php echo esc_attr($layout); ?> nr-signup--<?php echo esc_attr($theme); ?>"<?php echo self::$instance_count === 1 ? ' id="nr-signup"' : ''; ?>
    data-nr-signup data-state="<?php echo $success ? 'success' : ($already ? 'already' : 'idle'); ?>"
    data-location="<?php echo esc_attr(NR_Signup_Context::clean_slug((string) $a['location'])); ?>"
    data-redirect="<?php echo esc_attr($redirect); ?>"
    <?php echo $style ? 'style="' . esc_attr($style) . '"' : ''; ?>>
    <form class="nr-signup__form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"<?php echo ($success || $already) ? ' hidden' : ''; ?>>
        <input type="hidden" name="action" value="nr_signup" />
        <input type="hidden" name="location" value="<?php echo esc_attr(NR_Signup_Context::clean_slug((string) $a['location'])); ?>" />
        <?php if ($redirect !== '') : ?>
            <input type="hidden" name="nr_redirect" value="<?php echo esc_attr($redirect); ?>" />
        <?php endif; ?>
        <div class="nr-signup__row">
            <label class="nr-signup__label" for="<?php echo esc_attr($uid); ?>-email"><?php echo esc_html($a['label']); ?></label>
            <input class="nr-signup__input" id="<?php echo esc_attr($uid); ?>-email" type="email" name="email" required
                autocomplete="email" inputmode="email" autocapitalize="off" spellcheck="false" maxlength="191"
                placeholder="<?php echo esc_attr($a['placeholder']); ?>"
                aria-describedby="<?php echo esc_attr($uid); ?>-status" />
            <button class="nr-signup__button" type="submit">
                <span class="nr-signup__button-text"><?php echo esc_html($a['button']); ?></span>
                <span class="nr-signup__spinner" aria-hidden="true"></span>
            </button>
        </div>
        <?php /* Inline style: the honeypot must stay hidden even if the stylesheet fails to load,
                 otherwise a real reader could fill it in and be silently treated as a bot. */ ?>
        <div class="nr-signup__hp" aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden;">
            <label>Leave this field empty <input type="text" name="nr_website" value="" tabindex="-1" autocomplete="off" /></label>
        </div>
        <?php if ($site_key !== '') : ?>
            <div class="nr-signup__turnstile" data-sitekey="<?php echo esc_attr($site_key); ?>"></div>
        <?php endif; ?>
        <p class="nr-signup__suggest" hidden></p>
        <p class="nr-signup__status<?php echo $error ? ' is-error' : ''; ?>" id="<?php echo esc_attr($uid); ?>-status" role="status" aria-live="polite"><?php echo esc_html($error); ?></p>
        <?php if ($a['fineprint'] !== '') : ?>
            <p class="nr-signup__fineprint"><?php echo esc_html($a['fineprint']); ?></p>
        <?php endif; ?>
    </form>
    <div class="nr-signup__success" tabindex="-1"<?php echo $success ? '' : ' hidden'; ?>>
        <svg class="nr-signup__check" viewBox="0 0 52 52" aria-hidden="true" focusable="false">
            <circle cx="26" cy="26" r="24" fill="none" />
            <path fill="none" d="M15 27l7 7 15-16" />
        </svg>
        <div>
            <p class="nr-signup__success-title"><?php echo esc_html($a['success_title']); ?></p>
            <p class="nr-signup__success-text"><?php echo esc_html($a['success_text']); ?></p>
        </div>
    </div>
    <div class="nr-signup__success nr-signup__already" tabindex="-1"<?php echo $already ? '' : ' hidden'; ?>>
        <span class="nr-signup__emoji" aria-hidden="true">&#x1F914;</span>
        <div>
            <p class="nr-signup__success-title"><?php echo esc_html($a['already_title']); ?></p>
            <p class="nr-signup__success-text"><?php echo esc_html($a['already_text']); ?></p>
            <p class="nr-signup__links">
                <a class="nr-signup__again" href="<?php echo esc_url(remove_query_arg('nr_signup') . '#nr-signup'); ?>">Use a different email</a>
                <a class="nr-signup__home" href="<?php echo esc_url(home_url('/')); ?>">Explore News N' Roses!</a>
            </p>
        </div>
    </div>
</div>
        <?php
        return trim((string) ob_get_clean());
    }

    /** This form's redirect: its own `redirect` option, else the Settings one; 'none' turns it off. */
    public static function redirect_template(string $attr): string {
        $attr = trim($attr);
        if (strtolower($attr) === 'none') {
            return '';
        }
        return $attr !== '' ? NR_Signup_Settings::clean_redirect($attr) : NR_Signup_Settings::get('redirect_url');
    }

    /* ------------------------------------------------------------------ */
    /* WPBakery element (Salient's page builder)                           */
    /* ------------------------------------------------------------------ */

    public static function register_wpbakery_element() {
        if (!function_exists('vc_map')) {
            return;
        }
        $d = self::defaults();
        vc_map([
            'name'        => 'NNR Signup Form',
            'base'        => self::SHORTCODE,
            'category'    => "News N' Roses",
            'icon'        => 'icon-wpb-ui-custom_heading',
            'description' => 'Newsletter signup (Beehiiv + Meta)',
            'params'      => [
                ['type' => 'textfield', 'heading' => 'Button text', 'param_name' => 'button', 'value' => $d['button']],
                ['type' => 'textfield', 'heading' => 'Placeholder', 'param_name' => 'placeholder', 'value' => $d['placeholder']],
                ['type' => 'textfield', 'heading' => 'Small print', 'param_name' => 'fineprint', 'value' => $d['fineprint']],
                ['type' => 'textfield', 'heading' => 'Success title', 'param_name' => 'success_title', 'value' => $d['success_title']],
                ['type' => 'textarea', 'heading' => 'Success text', 'param_name' => 'success_text', 'value' => $d['success_text']],
                ['type' => 'textfield', 'heading' => 'Already subscribed title', 'param_name' => 'already_title', 'value' => $d['already_title']],
                ['type' => 'textarea', 'heading' => 'Already subscribed text', 'param_name' => 'already_text', 'value' => $d['already_text']],
                ['type' => 'textfield', 'heading' => 'Location label', 'param_name' => 'location', 'description' => 'Shows in the signup report, e.g. subscribe-page or footer.'],
                ['type' => 'dropdown', 'heading' => 'Layout', 'param_name' => 'layout', 'value' => ['Inline (button beside field)' => 'inline', 'Stacked' => 'stacked']],
                ['type' => 'dropdown', 'heading' => 'Background', 'param_name' => 'theme', 'value' => ['Light' => 'light', 'Dark' => 'dark']],
                ['type' => 'colorpicker', 'heading' => 'Button colour', 'param_name' => 'accent'],
                ['type' => 'textfield', 'heading' => 'Redirect after signup (optional)', 'param_name' => 'redirect', 'description' => 'Leave blank to use the Redirect URL from NNR Signup → Settings. Type none to stay on the page. {email} is replaced with the subscriber\'s email.'],
            ],
        ]);
    }
}
