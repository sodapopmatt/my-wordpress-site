<?php
/**
 * Plugin Name: NNR Signup
 * Description: News N' Roses newsletter signup form. Subscribes readers to Beehiiv and reports only genuinely new subscribers to Meta (Pixel + Conversions API, deduplicated by a server-generated event ID).
 * Version: 1.2.2
 * Requires at least: 6.3
 * Requires PHP: 8.0
 * Author: Matthew Ramirez
 */

if (!defined('ABSPATH')) {
    exit;
}

define('NR_SIGNUP_VERSION', '1.2.2');
define('NR_SIGNUP_FILE', __FILE__);
define('NR_SIGNUP_DIR', plugin_dir_path(__FILE__));
define('NR_SIGNUP_URL', plugin_dir_url(__FILE__));

require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-settings.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-store.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-context.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-attribution.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-turnstile.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-beehiiv.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-meta.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-queue.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-blocked.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-processor.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-rest.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-form.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-admin.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-admin-api.php';
require_once NR_SIGNUP_DIR . 'includes/class-nr-signup-plugin.php';

NR_Signup_Plugin::boot();

register_activation_hook(__FILE__, ['NR_Signup_Plugin', 'activate']);
register_deactivation_hook(__FILE__, ['NR_Signup_Plugin', 'deactivate']);

/*
 * This file used to be nr-signup.php (renamed because WPX's firewall blocks
 * addresses containing "signup.php"). Drop the old entry from the active
 * plugins list so WordPress doesn't keep loading the empty placeholder.
 */
add_action('admin_init', function () {
    $old    = 'nr-signup/nr-signup.php';
    $active = (array) get_option('active_plugins', []);
    if (in_array($old, $active, true)) {
        update_option('active_plugins', array_values(array_diff($active, [$old])));
    }
});
