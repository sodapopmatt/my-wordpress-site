<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A short log of submissions refused as bots, for wp-admin → NNR Signup → Blocked.
 *
 * Kept in one option that is not autoloaded, newest first, capped at MAX entries
 * and DAYS days (the same privacy window as the signups table's IP scrub).
 * Nothing here is sent anywhere. Two refusals at the same instant can drop one
 * entry; that's acceptable for a diagnostic log.
 */
class NR_Signup_Blocked {

    const OPTION = 'nr_signup_blocked';
    const MAX    = 300;
    const DAYS   = 30;

    /** Reason code → plain words for the Blocked page. */
    const REASONS = [
        'no_ticket'     => 'Skipped the form: no bot-check ticket and no browser details',
        'no_user_agent' => 'No browser at all (no user agent)',
        'failed'        => 'Cloudflare rejected the bot check',
        'honeypot'      => 'Filled in the hidden trap field',
        'rate_limited'  => 'Too many tries from one IP',
    ];

    public static function record(string $reason, array $params, array $server): void {
        $text = function ($value, int $max): string {
            return is_string($value) ? substr(sanitize_text_field($value), 0, $max) : '';
        };
        $geo = NR_Signup_Context::geo($server);

        $entry = [
            't'       => time(),
            'reason'  => isset(self::REASONS[$reason]) ? $reason : 'failed',
            'email'   => $text($params['email'] ?? '', 200),
            'page'    => $text($params['page_url'] ?? '', 300),
            'ip'      => NR_Signup_Context::client_ip($server),
            'city'    => $geo['city'],
            'country' => $geo['country'],
            'ua'      => substr(NR_Signup_Context::user_agent($server), 0, 300),
        ];

        update_option(self::OPTION, self::prune(array_merge([$entry], self::all())), false);
    }

    /** Newest first, without anything past the cap or older than DAYS. */
    public static function all(): array {
        $log = get_option(self::OPTION, []);
        return is_array($log) ? self::prune($log) : [];
    }

    /** How many were blocked at or after this Unix time. */
    public static function count_since(int $since): int {
        return count(array_filter(self::all(), function ($e) use ($since) {
            return (int) $e['t'] >= $since;
        }));
    }

    public static function clear(): void {
        update_option(self::OPTION, [], false);
    }

    public static function label(string $reason): string {
        return self::REASONS[$reason] ?? $reason;
    }

    private static function prune(array $log): array {
        $cutoff = time() - self::DAYS * 86400;
        $log    = array_filter($log, function ($e) use ($cutoff) {
            return is_array($e) && (int) ($e['t'] ?? 0) >= $cutoff;
        });
        return array_slice(array_values($log), 0, self::MAX);
    }
}
