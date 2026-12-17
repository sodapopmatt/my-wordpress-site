<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each event's own public page, at /pasadena-events/{slug}/.
 *
 * - Serves templates/single-event.php for single events.
 * - Keeps emoji out of web addresses and page titles.
 * - Once an event is over, its page stays up (old links keep working) but
 *   tells search engines not to index it and drops out of the sitemap.
 */
class NNR_Event_Page {

	/** First part of every event's address; also the listing page's slug. */
	const URL_BASE = 'pasadena-events';

	/** Bump to make every site re-save its address rules once. */
	const REWRITE_VERSION        = '1';
	const REWRITE_VERSION_OPTION = 'nnr_events_rewrite_version';

	/** Set once existing events' addresses have had their emoji removed. */
	const SLUGS_CLEANED_OPTION = 'nnr_events_slugs_cleaned_v1';

	/** Seconds a page cache may keep an event page: its "has passed" note depends on the date. */
	const PAGE_CACHE_TTL = 3600;

	public function __construct() {
		add_action( 'init', array( $this, 'maybe_flush_rewrite_rules' ), 99 );
		add_action( 'init', array( $this, 'maybe_clean_existing_slugs' ), 100 );
		add_filter( 'request', array( $this, 'let_sub_pages_win' ) );
		add_filter( 'wp_insert_post_data', array( $this, 'clean_slug_on_save' ), 10, 2 );
		add_filter( 'wp_unique_post_slug', array( $this, 'avoid_sub_page_slugs' ), 10, 6 );
		add_filter( 'template_include', array( $this, 'template' ) );

		// Titles and descriptions, for Yoast SEO and for sites without it.
		add_filter( 'wpseo_replacements', array( $this, 'yoast_replacements' ), 10, 2 );
		add_filter( 'wpseo_metadesc', array( $this, 'yoast_meta_description' ) );
		add_action( 'wpseo_add_opengraph_images', array( $this, 'yoast_og_image' ) );
		add_filter( 'document_title_parts', array( $this, 'document_title' ) );
		add_action( 'wp_head', array( $this, 'fallback_meta_tags' ), 5 );

		// Past events: noindex and out of the sitemaps.
		add_filter( 'wp_robots', array( $this, 'robots' ) );
		add_filter( 'wpseo_robots', array( $this, 'yoast_robots' ) );
		add_filter( 'wpseo_exclude_from_sitemap_by_post_ids', array( $this, 'yoast_sitemap_exclusions' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'core_sitemap_args' ), 10, 2 );
	}

	/* ------------------------------------------------------------------ */
	/* Addresses                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * The plugin is updated by copying files, which never runs its
	 * activation hook, so the new address rules are saved here once.
	 */
	public function maybe_flush_rewrite_rules() {
		if ( get_option( self::REWRITE_VERSION_OPTION ) !== self::REWRITE_VERSION ) {
			flush_rewrite_rules( false );
			update_option( self::REWRITE_VERSION_OPTION, self::REWRITE_VERSION );
		}
	}

	/**
	 * A slug built from the title without its emoji; "event" when nothing
	 * is left (an emoji-only title).
	 */
	public static function slug_from_title( $title ) {
		$slug = sanitize_title( NNR_Shortcode::plain_title( $title ) );
		return '' !== $slug ? $slug : 'event';
	}

	/**
	 * WordPress turns an emoji into "%f0%9f%8e%ad" in a slug. Replace such
	 * a slug with one built from the plain title.
	 */
	private static function needs_clean_slug( $slug ) {
		return (bool) preg_match( '/%[0-9a-f]{2}/i', (string) $slug );
	}

	public function clean_slug_on_save( $data, $postarr ) {
		if ( 'event' !== $data['post_type'] || ! self::needs_clean_slug( $data['post_name'] ) ) {
			return $data;
		}

		$slug = self::slug_from_title( wp_unslash( $data['post_title'] ) );
		if ( '' === $slug ) {
			return $data;
		}

		$post_id           = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		$data['post_name'] = wp_unique_post_slug( $slug, $post_id, $data['post_status'], 'event', 0 );
		return $data;
	}

	/**
	 * One-time fix for events saved before their pages existed: their
	 * addresses still hold encoded emoji. Nobody has linked to those
	 * addresses yet, so no redirects are needed. Written straight to the
	 * database so the events' "last modified" dates stay as they are.
	 */
	public function maybe_clean_existing_slugs() {
		if ( get_option( self::SLUGS_CLEANED_OPTION ) ) {
			return;
		}
		// Claim the job first, so two requests at once don't both run it.
		update_option( self::SLUGS_CLEANED_OPTION, gmdate( 'c' ) );

		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_name, post_status FROM {$wpdb->posts} WHERE post_type = %s AND post_name LIKE %s",
				'event',
				'%' . $wpdb->esc_like( '%' ) . '%'
			)
		);

		foreach ( $rows as $row ) {
			if ( ! self::needs_clean_slug( $row->post_name ) ) {
				continue;
			}
			$slug = self::slug_from_title( $row->post_title );
			if ( '' === $slug ) {
				continue;
			}
			$slug = wp_unique_post_slug( $slug, (int) $row->ID, $row->post_status, 'event', 0 );
			$wpdb->update( $wpdb->posts, array( 'post_name' => $slug ), array( 'ID' => (int) $row->ID ) );
			clean_post_cache( (int) $row->ID );
		}
	}

	/**
	 * Pages under the listing page (like /pasadena-events/live-music/)
	 * share the events' address pattern. When no event has that slug but
	 * such a page exists, show the page.
	 */
	public function let_sub_pages_win( $query_vars ) {
		if ( empty( $query_vars['post_type'] ) || 'event' !== $query_vars['post_type'] || empty( $query_vars['name'] ) ) {
			return $query_vars;
		}

		$path = self::URL_BASE . '/' . $query_vars['name'];
		$page = get_page_by_path( $path );
		if ( ! $page || 'publish' !== $page->post_status ) {
			return $query_vars;
		}

		$event = get_page_by_path( $query_vars['name'], OBJECT, 'event' );
		if ( $event && 'publish' === $event->post_status ) {
			return $query_vars;
		}

		return array( 'pagename' => $path );
	}

	/**
	 * Keeps a new event from taking the slug of a page under the listing
	 * page, which would hide that page.
	 */
	public function avoid_sub_page_slugs( $slug, $post_id, $post_status, $post_type, $post_parent, $original_slug ) {
		unset( $post_status, $post_parent, $original_slug );
		if ( 'event' !== $post_type || ! get_page_by_path( self::URL_BASE . '/' . $slug ) ) {
			return $slug;
		}

		global $wpdb;
		$suffix = 2;
		do {
			$candidate = $slug . '-' . $suffix;
			$taken     = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = 'event' AND ID != %d LIMIT 1",
					$candidate,
					(int) $post_id
				)
			);
			++$suffix;
		} while ( $taken || get_page_by_path( self::URL_BASE . '/' . $candidate ) );

		return $candidate;
	}

	/** The listing page's address, for "back" links. */
	public static function listing_url() {
		$page = get_page_by_path( self::URL_BASE );
		return $page ? get_permalink( $page ) : home_url( '/' );
	}

	/* ------------------------------------------------------------------ */
	/* Template                                                            */
	/* ------------------------------------------------------------------ */

	public function template( $template ) {
		if ( is_singular( 'event' ) ) {
			return NNR_EVENTS_PATH . 'templates/single-event.php';
		}
		return $template;
	}

	/* ------------------------------------------------------------------ */
	/* Past events                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * True once the event's last day has gone by. Weekly events never end.
	 * Mirrors NNR_Query::upcoming_meta_query(), which decides what the
	 * listing shows.
	 */
	public static function has_ended( $event ) {
		if ( $event['recurring'] ) {
			return false;
		}
		$last_day = $event['end_date'] ? $event['end_date'] : $event['start_date'];
		if ( ! $last_day ) {
			return false;
		}
		return $last_day < current_time( 'Y-m-d' );
	}

	private static function current_event_has_ended() {
		if ( ! is_singular( 'event' ) ) {
			return false;
		}
		return self::has_ended( NNR_Shortcode::get_event_data( get_queried_object_id() ) );
	}

	public function robots( $robots ) {
		if ( self::current_event_has_ended() ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
			unset( $robots['max-image-preview'] );
		}
		return $robots;
	}

	public function yoast_robots( $robots ) {
		if ( self::current_event_has_ended() ) {
			return 'noindex, follow';
		}
		return $robots;
	}

	/**
	 * IDs of published events that have ended, to keep them out of sitemaps.
	 */
	public static function ended_event_ids() {
		$all = get_posts(
			array(
				'post_type'      => 'event',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$upcoming = get_posts(
			array(
				'post_type'      => 'event',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => NNR_Query::upcoming_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);
		return array_values( array_diff( $all, $upcoming ) );
	}

	public function yoast_sitemap_exclusions( $ids ) {
		return array_merge( (array) $ids, self::ended_event_ids() );
	}

	public function core_sitemap_args( $args, $post_type ) {
		if ( 'event' === $post_type ) {
			$args['post__not_in'] = array_merge( isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array(), self::ended_event_ids() );
		}
		return $args;
	}

	/* ------------------------------------------------------------------ */
	/* Titles and descriptions                                             */
	/* ------------------------------------------------------------------ */

	private static function plain_current_title() {
		return NNR_Shortcode::plain_title( get_the_title( get_queried_object_id() ) );
	}

	/**
	 * Description for search results and link previews: the start of the
	 * event's own description.
	 */
	private static function current_description() {
		$text = wp_strip_all_tags( NNR_Shortcode::get_description( get_queried_object_id() ) );
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		return wp_html_excerpt( $text, 155, '…' );
	}

	/** Yoast builds titles from %%title%%: give it the title without emoji. */
	public function yoast_replacements( $replacements, $args ) {
		unset( $args );
		if ( is_singular( 'event' ) && isset( $replacements['%%title%%'] ) ) {
			$replacements['%%title%%'] = self::plain_current_title();
		}
		return $replacements;
	}

	public function yoast_meta_description( $description ) {
		if ( is_singular( 'event' ) && '' === trim( (string) $description ) ) {
			return self::current_description();
		}
		return $description;
	}

	/** Events usually link their image rather than upload it, so Yoast can't find it on its own. */
	public function yoast_og_image( $image_container ) {
		if ( ! is_singular( 'event' ) || ! is_object( $image_container ) || ! method_exists( $image_container, 'add_image' ) ) {
			return;
		}
		$image = NNR_Shortcode::get_image_url( get_queried_object_id() );
		if ( $image ) {
			$image_container->add_image( array( 'url' => $image ) );
		}
	}

	public function document_title( $parts ) {
		if ( is_singular( 'event' ) ) {
			$parts['title'] = self::plain_current_title();
		}
		return $parts;
	}

	/** Basic description and preview tags when Yoast SEO isn't running. */
	public function fallback_meta_tags() {
		if ( defined( 'WPSEO_VERSION' ) || ! is_singular( 'event' ) ) {
			return;
		}
		$description = self::current_description();
		$image       = NNR_Shortcode::get_image_url( get_queried_object_id() );

		if ( $description ) {
			printf( '<meta name="description" content="%s" />' . "\n", esc_attr( $description ) );
			printf( '<meta property="og:description" content="%s" />' . "\n", esc_attr( $description ) );
		}
		printf( '<meta property="og:title" content="%s" />' . "\n", esc_attr( self::plain_current_title() ) );
		printf( '<meta property="og:url" content="%s" />' . "\n", esc_url( get_permalink( get_queried_object_id() ) ) );
		if ( $image ) {
			printf( '<meta property="og:image" content="%s" />' . "\n", esc_url( $image ) );
		}
	}
}
