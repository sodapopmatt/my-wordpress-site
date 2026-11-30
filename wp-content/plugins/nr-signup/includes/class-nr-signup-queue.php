<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schedules retries. Uses Action Scheduler (bundled with WooCommerce) when
 * available because it is logged and visible under Tools → Scheduled Actions;
 * falls back to WP-Cron otherwise. The hourly maintenance job re-queues
 * anything that was lost, so a retry can never silently disappear.
 */
class NR_Signup_Queue {

    const GROUP = 'nr-signup';

    /** Delay before retry N (1-based). */
    const DELAYS = [60, 300, 900, 3600, 4 * 3600, 12 * 3600];

    /** Tests replace this to capture scheduled jobs. */
    public static $scheduler = null;

    public static function delay_for(int $attempt): int {
        $index = max(0, min($attempt - 1, count(self::DELAYS) - 1));
        return self::DELAYS[$index];
    }

    public static function max_attempts(): int {
        return count(self::DELAYS) + 1;
    }

    public static function schedule(int $row_id, int $delay) {
        if (is_callable(self::$scheduler)) {
            call_user_func(self::$scheduler, $row_id, $delay);
            return;
        }

        $when = time() + max(0, $delay);
        $args = [$row_id];

        if (function_exists('as_schedule_single_action')) {
            if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(NR_Signup_Plugin::RETRY_HOOK, $args, self::GROUP)) {
                return;
            }
            as_schedule_single_action($when, NR_Signup_Plugin::RETRY_HOOK, $args, self::GROUP);
            return;
        }

        if (!wp_next_scheduled(NR_Signup_Plugin::RETRY_HOOK, $args)) {
            wp_schedule_single_event($when, NR_Signup_Plugin::RETRY_HOOK, $args);
        }
    }
}
