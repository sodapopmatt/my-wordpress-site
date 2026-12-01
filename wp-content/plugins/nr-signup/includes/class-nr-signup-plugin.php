<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Wires every part of the plugin into WordPress.
 */
class NR_Signup_Plugin {

    const RETRY_HOOK       = 'nr_signup_retry';
    const MAINTENANCE_HOOK = 'nr_signup_maintenance';

    public static function boot() {
        // Deploys happen over SFTP, which never fires the activation hook,
        // so the table is created/upgraded on the first request after a deploy.
        add_action('plugins_loaded', ['NR_Signup_Store', 'maybe_upgrade']);

        add_action('rest_api_init', ['NR_Signup_Rest', 'register_routes']);
        add_action('rest_api_init', ['NR_Signup_Admin_Api', 'register_routes']);

        // No-JavaScript fallback: the form posts here if our script never loads.
        add_action('admin_post_nopriv_nr_signup', ['NR_Signup_Rest', 'handle_form_post']);
        add_action('admin_post_nr_signup', ['NR_Signup_Rest', 'handle_form_post']);

        add_action('init', ['NR_Signup_Form', 'register_shortcode']);
        add_action('wp_enqueue_scripts', ['NR_Signup_Form', 'enqueue_assets']);
        add_action('vc_before_init', ['NR_Signup_Form', 'register_wpbakery_element']);

        add_action(self::RETRY_HOOK, ['NR_Signup_Processor', 'run_retry'], 10, 1);
        add_action(self::MAINTENANCE_HOOK, ['NR_Signup_Processor', 'maintenance']);
        add_action('init', [__CLASS__, 'schedule_maintenance']);

        if (is_admin()) {
            NR_Signup_Admin::init();
        }
    }

    public static function activate() {
        NR_Signup_Store::install();
        self::schedule_maintenance();
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(self::MAINTENANCE_HOOK);
    }

    public static function schedule_maintenance() {
        if (!wp_next_scheduled(self::MAINTENANCE_HOOK)) {
            wp_schedule_event(time() + 300, 'hourly', self::MAINTENANCE_HOOK);
        }
    }
}
