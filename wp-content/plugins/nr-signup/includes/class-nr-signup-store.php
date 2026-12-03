<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The signups table: one row per accepted submission.
 *
 * It is the audit trail (what happened to each signup and to its conversion),
 * the idempotency check (the same email twice in a few minutes counts once),
 * and the retry queue's source of truth.
 */
class NR_Signup_Store {

    const DB_VERSION = '1';
    const DB_OPTION  = 'nr_signup_db_version';

    /** Columns callers may write. */
    const COLUMNS = [
        'created_at', 'updated_at', 'email', 'email_hash', 'status', 'prior_state',
        'beehiiv_status', 'beehiiv_attempts', 'eligible', 'bot_check', 'event_id',
        'capi_status', 'capi_attempts', 'fire_browser', 'location', 'source_url',
        'referrer', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term',
        'utm_content', 'ip', 'user_agent', 'fbp', 'fbc', 'visitor_id', 'geo_city',
        'geo_region', 'geo_zip', 'geo_country', 'notes',
    ];

    /** @var NR_Signup_Store|null */
    private static $instance = null;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /** Tests swap in an in-memory store. */
    public static function set_instance($store) {
        self::$instance = $store;
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nr_signups';
    }

    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table   = self::table();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  email varchar(191) NOT NULL,
  email_hash char(64) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'processing',
  prior_state varchar(20) NOT NULL DEFAULT '',
  beehiiv_status varchar(32) NOT NULL DEFAULT '',
  beehiiv_attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  eligible tinyint(1) NOT NULL DEFAULT 0,
  bot_check varchar(20) NOT NULL DEFAULT '',
  event_id varchar(64) NOT NULL DEFAULT '',
  capi_status varchar(20) NOT NULL DEFAULT 'pending',
  capi_attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  fire_browser tinyint(1) NOT NULL DEFAULT 0,
  location varchar(64) NOT NULL DEFAULT '',
  source_url varchar(512) NOT NULL DEFAULT '',
  referrer varchar(512) NOT NULL DEFAULT '',
  utm_source varchar(191) NOT NULL DEFAULT '',
  utm_medium varchar(191) NOT NULL DEFAULT '',
  utm_campaign varchar(191) NOT NULL DEFAULT '',
  utm_term varchar(191) NOT NULL DEFAULT '',
  utm_content varchar(191) NOT NULL DEFAULT '',
  ip varchar(45) DEFAULT NULL,
  user_agent varchar(512) DEFAULT NULL,
  fbp varchar(255) DEFAULT NULL,
  fbc varchar(512) DEFAULT NULL,
  visitor_id varchar(64) DEFAULT NULL,
  geo_city varchar(100) NOT NULL DEFAULT '',
  geo_region varchar(20) NOT NULL DEFAULT '',
  geo_zip varchar(20) NOT NULL DEFAULT '',
  geo_country varchar(4) NOT NULL DEFAULT '',
  notes text DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY email_hash_created (email_hash,created_at),
  KEY status (status),
  KEY capi_status (capi_status),
  KEY created_at (created_at)
) {$charset};";

        dbDelta($sql);
        update_option(self::DB_OPTION, self::DB_VERSION, false);
    }

    public static function maybe_upgrade() {
        if (get_option(self::DB_OPTION) !== self::DB_VERSION) {
            self::install();
        }
    }

    public static function now(): string {
        return gmdate('Y-m-d H:i:s');
    }

    private static function only_columns(array $data): array {
        return array_intersect_key($data, array_flip(self::COLUMNS));
    }

    /* ------------------------------------------------------------------ */

    public function insert(array $data): int {
        global $wpdb;
        $now  = self::now();
        $data = self::only_columns($data + ['created_at' => $now, 'updated_at' => $now]);
        $ok   = $wpdb->insert(self::table(), $data);
        if ($ok === false) {
            throw new RuntimeException('NNR Signup: could not save signup: ' . $wpdb->last_error);
        }
        return (int) $wpdb->insert_id;
    }

    public function update(int $id, array $data): bool {
        global $wpdb;
        $data = self::only_columns($data);
        $data['updated_at'] = self::now();
        return $wpdb->update(self::table(), $data, ['id' => $id]) !== false;
    }

    public function append_note(int $id, string $note) {
        global $wpdb;
        $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $note . "\n";
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . " SET notes = CONCAT(COALESCE(notes, ''), %s), updated_at = %s WHERE id = %d",
            $line,
            self::now(),
            $id
        ));
    }

    public function get(int $id): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id), ARRAY_A);
        return $row ?: null;
    }

    /** Most recent signup for this email since $since_gmt (Y-m-d H:i:s), or null. */
    public function find_recent(string $email_hash, string $since_gmt): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE email_hash = %s AND created_at >= %s ORDER BY id DESC LIMIT 1',
            $email_hash,
            $since_gmt
        ), ARRAY_A);
        return $row ?: null;
    }

    /** IDs of rows that need the retry job: stuck mid-request, or waiting on a retry that may have been lost. */
    public function find_needing_retry(string $stuck_before_gmt, string $stale_before_gmt): array {
        global $wpdb;
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM ' . self::table() . "
             WHERE (status = 'processing' AND updated_at < %s)
                OR ((status = 'retrying' OR capi_status = 'retrying') AND updated_at < %s)
             ORDER BY id ASC LIMIT 50",
            $stuck_before_gmt,
            $stale_before_gmt
        )));
    }

    /** Removes network identifiers (IP, user agent, Meta cookies) once they're no longer needed. */
    public function scrub_before(string $before_gmt): int {
        global $wpdb;
        return (int) $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . "
             SET ip = NULL, user_agent = NULL, fbp = NULL, fbc = NULL, visitor_id = NULL
             WHERE created_at < %s AND ip IS NOT NULL AND status <> 'retrying' AND capi_status <> 'retrying'",
            $before_gmt
        ));
    }

    /** Newest first, optionally by status and created in [$since_gmt, $until_gmt) ('' = no limit). */
    public function recent(int $limit = 50, int $offset = 0, string $status = '', string $since_gmt = '', string $until_gmt = ''): array {
        global $wpdb;
        $where = self::where($status, $since_gmt, $until_gmt);
        return $wpdb->get_results( // phpcs:ignore -- $where is prepared in where()
            'SELECT * FROM ' . self::table() . $where . $wpdb->prepare(' ORDER BY id DESC LIMIT %d OFFSET %d', $limit, $offset),
            ARRAY_A
        ) ?: [];
    }

    /** WHERE clause (prepared) for status and a created_at range; '' when there are no conditions. */
    private static function where(string $status, string $since_gmt, string $until_gmt): string {
        global $wpdb;
        $parts = [];
        if ($status !== '') {
            $parts[] = $wpdb->prepare('status = %s', $status);
        }
        if ($since_gmt !== '') {
            $parts[] = $wpdb->prepare('created_at >= %s', $since_gmt);
        }
        if ($until_gmt !== '') {
            $parts[] = $wpdb->prepare('created_at < %s', $until_gmt);
        }
        return $parts ? ' WHERE ' . implode(' AND ', $parts) : '';
    }

    /** Permanently delete these signups. Returns how many were deleted. */
    public function delete(array $ids): int {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        return (int) $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . " WHERE id IN ($placeholders)", $ids));
    }

    public function count(string $status = '', string $since_gmt = '', string $until_gmt = ''): int {
        global $wpdb;
        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table() . self::where($status, $since_gmt, $until_gmt)); // phpcs:ignore -- prepared in where()
    }

    /** Counts by status and by CAPI status for signups created in [$since_gmt, $until_gmt), for the metric tiles. */
    public function summary_since(string $since_gmt, string $until_gmt = ''): array {
        global $wpdb;
        $table = self::table();
        $where = self::where('', $since_gmt, $until_gmt);
        $by_status = $wpdb->get_results("SELECT status AS k, COUNT(*) AS n FROM {$table}{$where} GROUP BY status", ARRAY_A) ?: []; // phpcs:ignore -- prepared in where()
        $by_capi   = $wpdb->get_results("SELECT capi_status AS k, COUNT(*) AS n FROM {$table}{$where} GROUP BY capi_status", ARRAY_A) ?: []; // phpcs:ignore

        $out = ['status' => [], 'capi' => []];
        foreach ($by_status as $r) {
            $out['status'][$r['k']] = (int) $r['n'];
        }
        foreach ($by_capi as $r) {
            $out['capi'][$r['k']] = (int) $r['n'];
        }
        return $out;
    }
}
