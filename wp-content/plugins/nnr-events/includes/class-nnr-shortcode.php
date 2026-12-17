<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class NNR_Shortcode {

	const AJAX_ACTION = 'nnr_load_more_events';

	/**
	 * Max seconds a full-page cache may serve a page with a listing on it.
	 * Which events show and their "Ongoing" badges both
	 * depend on the current time, so a page cached for the default
	 * week would show ended events and stale badges.
	 */
	const PAGE_CACHE_TTL = 900;

	public function __construct() {
		add_shortcode( 'nnr_events', array( $this, 'render' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_load_more' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( $this, 'ajax_load_more' ) );
	}

	/**
	 * The event description lives in its own meta field (not the post
	 * excerpt) so it's never subject to WordPress's excerpt trimming/manual
	 * excerpt quirks. Events created before this field existed fall back to
	 * their content.
	 */
	public static function get_description( $post_id ) {
		$description = get_post_meta( $post_id, '_nnr_description', true );
		if ( '' !== $description ) {
			return $description;
		}
		return wp_strip_all_tags( get_the_content( '', false, $post_id ) );
	}

	/**
	 * Google Maps search link for the venue/address, or '' if neither is set.
	 */
	public static function get_maps_url( $event ) {
		$venue    = trim( $event['venue'] );
		$address  = trim( $event['address'] );
		$location = trim( $venue . ( $venue && $address ? ', ' : '' ) . $address );

		if ( '' === $location ) {
			return '';
		}

		return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $location );
	}

	/**
	 * Prefers a directly linked image (no Media Library upload needed) over
	 * the featured image, so events don't have to add to the media library.
	 */
	public static function get_image_url( $post_id ) {
		$url = get_post_meta( $post_id, '_nnr_image_url', true );
		if ( $url ) {
			return $url;
		}
		return get_the_post_thumbnail_url( $post_id, 'medium_large' );
	}

	private function normalize_atts( $atts ) {
		$atts = shortcode_atts(
			array(
				'category'         => '',
				'default_category' => '',
				'limit'            => 5,
				'columns'          => 3,
				'layout'           => 'grid',
				'image'            => 'show',
				'color'            => '',
				'filter'           => 'none',
			),
			$atts,
			'nnr_events'
		);

		$atts['category']         = $this->parse_categories( $atts['category'] );
		$atts['default_category'] = sanitize_title( trim( $atts['default_category'] ) );

		// If the shortcode already restricts to specific categories, a
		// default outside that set would filter results with no matching
		// pill shown as active — fall back to "All" instead.
		if ( $atts['default_category'] && ! empty( $atts['category'] ) && ! in_array( $atts['default_category'], $atts['category'], true ) ) {
			$atts['default_category'] = '';
		}

		$atts['limit']            = min( 20, max( 1, (int) $atts['limit'] ) );
		$atts['columns']          = min( 4, max( 1, (int) $atts['columns'] ) );
		$atts['layout']           = ( 'list' === $atts['layout'] ) ? 'list' : 'grid';
		$atts['image']            = ( 'hide' === $atts['image'] ) ? 'hide' : 'show';
		$atts['filter']           = ( 'pills' === $atts['filter'] ) ? 'pills' : 'none';

		$color = sanitize_hex_color( $atts['color'] );
		if ( ! $color ) {
			$color = get_option( NNR_Settings::OPTION_NAME, '' );
		}
		$atts['color'] = $color;

		return $atts;
	}

	/**
	 * Accepts a comma-separated list of category slugs (or a single slug)
	 * and returns a clean array of valid, non-empty slugs.
	 */
	private function parse_categories( $raw ) {
		$slugs = array();
		foreach ( explode( ',', (string) $raw ) as $slug ) {
			$slug = sanitize_title( trim( $slug ) );
			if ( $slug && ! in_array( $slug, $slugs, true ) ) {
				$slugs[] = $slug;
			}
		}
		return $slugs;
	}

	public function render( $atts ) {
		// No-op unless LiteSpeed Cache is active.
		do_action( 'litespeed_control_set_ttl', self::PAGE_CACHE_TTL );

		$atts = $this->normalize_atts( $atts );

		// The default_category (if set) determines what's shown/queried on
		// first load, independently of the broader category restriction the
		// shortcode itself may already impose on which pills are offered.
		$initial_category = $atts['default_category'] ? array( $atts['default_category'] ) : $atts['category'];
		$query_atts        = $atts;
		$query_atts['category'] = $initial_category;

		$query = $this->run_query( $query_atts, 0 );

		if ( $query->have_posts() ) {
			list( $cards_html, $events_for_schema, $last_date ) = $this->render_cards( $query, $atts );
			$has_more = $query->found_posts > $atts['limit'];
		} else {
			$cards_html        = $this->empty_state_html();
			$events_for_schema = array();
			$has_more          = false;
			$last_date         = '';
		}

		ob_start();
		?>
		<div class="nnr-events-wrap nnr-events-wrap--<?php echo esc_attr( $atts['layout'] ); ?>"<?php echo $this->wrapper_style( $atts ); ?>>
			<?php if ( 'pills' === $atts['filter'] ) : ?>
				<?php echo $this->render_filter_pills( $atts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php endif; ?>
			<div class="<?php echo esc_attr( $this->wrapper_class( $atts ) ); ?>">
				<?php echo $cards_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
			<div class="nnr-events__load-more-wrap"<?php echo $has_more ? '' : ' hidden'; ?>>
				<button
					type="button"
					class="nnr-events__load-more"
					data-offset="<?php echo esc_attr( $atts['limit'] ); ?>"
					data-limit="<?php echo esc_attr( $atts['limit'] ); ?>"
					data-category="<?php echo esc_attr( implode( ',', $initial_category ) ); ?>"
					data-last-date="<?php echo esc_attr( $last_date ); ?>"
					data-layout="<?php echo esc_attr( $atts['layout'] ); ?>"
					data-image="<?php echo esc_attr( $atts['image'] ); ?>"
					data-color="<?php echo esc_attr( $atts['color'] ); ?>"
					<?php echo $has_more ? '' : 'hidden'; ?>
				>
					<?php esc_html_e( 'Load More', 'nnr-events' ); ?>
				</button>
			</div>
		</div>
		<?php
		$html = ob_get_clean();

		$html .= $this->render_schema( $events_for_schema );

		return $html;
	}

	/**
	 * Renders one pill per category plus an "All" pill (resetting to
	 * whatever category restriction the shortcode/block itself was given),
	 * kept last so people scan the specific categories first. If the
	 * shortcode already restricts to specific categories, only those are
	 * offered — "All" means "all of the ones this listing allows", not
	 * every category on the site. The default_category attribute (if set)
	 * starts that pill active instead of "All".
	 */
	private function render_filter_pills( $atts ) {
		if ( ! empty( $atts['category'] ) ) {
			$terms = array();
			foreach ( $atts['category'] as $slug ) {
				$term = get_term_by( 'slug', $slug, NNR_Taxonomy::TAXONOMY );
				if ( $term ) {
					$terms[] = $term;
				}
			}
		} else {
			$terms = get_terms(
				array(
					'taxonomy'   => NNR_Taxonomy::TAXONOMY,
					'hide_empty' => true,
				)
			);
			if ( ! is_array( $terms ) ) {
				$terms = array();
			}
		}

		if ( empty( $terms ) ) {
			return '';
		}

		$all_value  = implode( ',', $atts['category'] );
		$default    = $atts['default_category'];
		$all_active = '' === $default;

		ob_start();
		?>
		<div class="nnr-events__filters" role="group" aria-label="<?php esc_attr_e( 'Filter events by category', 'nnr-events' ); ?>">
			<?php foreach ( $terms as $term ) : ?>
				<?php $is_active = ( $term->slug === $default ); ?>
				<button type="button" class="nnr-events__filter-pill<?php echo $is_active ? ' is-active' : ''; ?>" data-category="<?php echo esc_attr( $term->slug ); ?>" aria-pressed="<?php echo $is_active ? 'true' : 'false'; ?>">
					<?php echo esc_html( $term->name ); ?>
				</button>
			<?php endforeach; ?>
			<button type="button" class="nnr-events__filter-pill<?php echo $all_active ? ' is-active' : ''; ?>" data-category="<?php echo esc_attr( $all_value ); ?>" aria-pressed="<?php echo $all_active ? 'true' : 'false'; ?>">
				<?php esc_html_e( 'All', 'nnr-events' ); ?>
			</button>
		</div>
		<?php
		return ob_get_clean();
	}

	private function empty_state_html() {
		return '<p class="nnr-events__empty">' . esc_html__( 'No upcoming events right now — check back soon.', 'nnr-events' ) . '</p>';
	}

	public function ajax_load_more() {
		// No nonce: this only reads public listings, and a nonce baked into a
		// cached page fails for visitors whose cookies differ from the one it
		// was cached for (e.g. the Gmail in-app browser), breaking the filter.

		$atts = $this->normalize_atts(
			array(
				'category' => isset( $_POST['category'] ) ? wp_unslash( $_POST['category'] ) : '',
				'layout'   => isset( $_POST['layout'] ) ? wp_unslash( $_POST['layout'] ) : 'grid',
				'image'    => isset( $_POST['image'] ) ? wp_unslash( $_POST['image'] ) : 'show',
				'color'    => isset( $_POST['color'] ) ? wp_unslash( $_POST['color'] ) : '',
				'limit'    => isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 5,
			)
		);

		$offset    = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$last_date = isset( $_POST['last_date'] ) ? sanitize_text_field( wp_unslash( $_POST['last_date'] ) ) : '';

		$query = $this->run_query( $atts, $offset );

		if ( ! $query->have_posts() ) {
			wp_send_json_success(
				array(
					'html'     => 0 === $offset ? $this->empty_state_html() : '',
					'has_more' => false,
					'last_date' => $last_date,
				)
			);
		}

		list( $cards_html, $events_for_schema, $last_date ) = $this->render_cards( $query, $atts, $last_date );
		unset( $events_for_schema );

		wp_send_json_success(
			array(
				'html'      => $cards_html,
				'has_more'  => $query->found_posts > ( $offset + $atts['limit'] ),
				'last_date' => $last_date,
			)
		);
	}

	private function run_query( $atts, $offset ) {
		$query_args = NNR_Query::get_upcoming_args(
			array(
				'posts_per_page' => $atts['limit'],
				'offset'         => $offset,
			)
		);

		if ( ! empty( $atts['category'] ) ) {
			$query_args['tax_query'] = array(
				array(
					'taxonomy' => NNR_Taxonomy::TAXONOMY,
					'field'    => 'slug',
					'terms'    => $atts['category'],
				),
			);
		}

		return new WP_Query( $query_args );
	}

	/**
	 * Renders each post in $query through the event-card template, inserting
	 * a date separator whenever sort_date changes from the previous card.
	 * $last_date carries the date already shown before this batch (the tail
	 * end of a previous "Load More" page) so a group isn't split by a
	 * duplicate separator across the page boundary.
	 *
	 * The query itself is already sorted by _nnr_sort_date (see
	 * NNR_Query::get_upcoming_args()) — the maintained "next occurrence"
	 * date for recurring events, kept in sync by NNR_Meta_Box::save() and
	 * NNR_Cron — so no re-sorting is needed here.
	 *
	 * @return array [ string $html, array $events_for_schema, string $last_date ]
	 */
	private function render_cards( $query, $atts, $last_date = '' ) {
		$events_for_schema = array();
		$group_date        = $last_date;

		ob_start();
		while ( $query->have_posts() ) :
			$query->the_post();
			$event = self::get_event_data( get_the_ID() );
			$events_for_schema[] = $event;

			if ( $event['sort_date'] && $event['sort_date'] !== $group_date ) {
				$group_date = $event['sort_date'];
				echo $this->render_date_separator( $group_date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}

			include NNR_EVENTS_PATH . 'templates/parts/event-card.php';
		endwhile;
		wp_reset_postdata();
		$html = ob_get_clean();

		return array( $html, $events_for_schema, $group_date );
	}

	/**
	 * "September 18" heading row shown above each new date group. Spans the
	 * full grid width via CSS (grid-column: 1 / -1) so it works the same in
	 * both grid and list layouts regardless of column count.
	 */
	private function render_date_separator( $date ) {
		$label = self::format_date_separator_label( $date );
		if ( '' === $label ) {
			return '';
		}
		return '<div class="nnr-events__date-separator">'
			. '<span class="nnr-events__date-separator-label">' . esc_html( $label ) . '</span>'
			. '<span class="nnr-events__date-separator-line"></span>'
			. '</div>';
	}

	/**
	 * "September 18", or "September 18, 2027" when the date falls outside
	 * the current year.
	 */
	public static function format_date_separator_label( $date ) {
		$ts = strtotime( $date );
		if ( ! $ts ) {
			return '';
		}
		$format = ( date_i18n( 'Y', $ts ) === date_i18n( 'Y' ) ) ? 'F j' : 'F j, Y';
		return date_i18n( $format, $ts );
	}

	private function wrapper_class( $atts ) {
		return 'nnr-events nnr-events--' . $atts['layout'];
	}

	private function wrapper_style( $atts ) {
		$style_props = array();
		if ( 'grid' === $atts['layout'] ) {
			$style_props[] = sprintf( '--nnr-columns:%d', $atts['columns'] );
		}
		if ( $atts['color'] ) {
			$style_props[] = sprintf( '--nnr-accent:%s', $atts['color'] );
		}
		return $style_props ? sprintf( ' style="%s;"', esc_attr( implode( ';', $style_props ) ) ) : '';
	}

	/**
	 * The title without emoji, for places where emoji look out of place or
	 * read as spam: web addresses, page titles, headings and search markup.
	 * Cards still show the full title.
	 */
	public static function plain_title( $title ) {
		$title = html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' );
		// Pictographs, symbols and dingbats, plus the invisible joiners and
		// variation selectors that combine them.
		$title = preg_replace( '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{2300}-\x{23FF}\x{FE00}-\x{FE0F}\x{200D}\x{20E3}\x{E0020}-\x{E007F}]/u', '', $title );
		return trim( preg_replace( '/\s+/u', ' ', (string) $title ) );
	}

	public static function get_event_data( $post_id ) {
		$sessions      = get_post_meta( $post_id, '_nnr_sessions', true );
		$multi_session = '1' === get_post_meta( $post_id, '_nnr_multi_session', true ) && is_array( $sessions ) && ! empty( $sessions );

		return array(
			'id'            => $post_id,
			'title'         => get_the_title( $post_id ),
			'permalink'     => get_permalink( $post_id ),
			'description'   => self::get_description( $post_id ),
			'image'         => self::get_image_url( $post_id ),
			'start_date'    => get_post_meta( $post_id, '_nnr_start_date', true ),
			'sort_date'     => get_post_meta( $post_id, '_nnr_sort_date', true ),
			'start_time'    => get_post_meta( $post_id, '_nnr_start_time', true ),
			'end_date'      => get_post_meta( $post_id, '_nnr_end_date', true ),
			'end_time'      => get_post_meta( $post_id, '_nnr_end_time', true ),
			'recurring'     => '1' === get_post_meta( $post_id, '_nnr_recurring_weekly', true ),
			'multi_session' => $multi_session,
			'sessions'      => $multi_session ? $sessions : array(),
			'venue'         => get_post_meta( $post_id, '_nnr_venue', true ),
			'address'       => get_post_meta( $post_id, '_nnr_address', true ),
			'price'         => get_post_meta( $post_id, '_nnr_price', true ),
			'ticket_url'    => get_post_meta( $post_id, '_nnr_ticket_url', true ),
			'button_text'   => get_post_meta( $post_id, '_nnr_button_text', true ),
		);
	}

	/**
	 * Returns a ready-to-print HTML string (not plain text): "Saturday, Sep 5
	 * · 8:00 PM" style, or "Weekly · 7:00 PM" for recurring events. The day
	 * name always renders as two spans — full and abbreviated — so CSS can
	 * swap to the short form on narrow screens without the date/time/badge
	 * wrapping awkwardly mid-phrase.
	 */
	public static function format_date_label( $event ) {
		if ( $event['recurring'] ) {
			$label = esc_html__( 'Weekly', 'nnr-events' );
			if ( $event['start_date'] ) {
				$ts = strtotime( $event['start_date'] );
				if ( $ts ) {
					$label = self::day_markup( date_i18n( 'l', $ts ), date_i18n( 'D', $ts ) );
				}
			}
			if ( $event['start_time'] ) {
				$label .= ' · ' . esc_html( self::format_time( $event['start_time'] ) );
			}
			return $label;
		}

		if ( ! $event['start_date'] ) {
			return '';
		}

		$ts = strtotime( $event['start_date'] );
		if ( ! $ts ) {
			return '';
		}

		$label = self::day_markup( date_i18n( 'l', $ts ), date_i18n( 'D', $ts ) ) . esc_html( date_i18n( ', M j', $ts ) );
		if ( $event['start_time'] ) {
			$label .= ' · ' . esc_html( self::format_time( $event['start_time'] ) );
		}
		return $label;
	}

	/**
	 * "Runs through Sep 12" note for events spanning more than one day.
	 * Kept separate from format_date_label() (its own line on the card)
	 * rather than appended inline, since the date row already competes for
	 * space with the calendar icon and the "Weekly" badge.
	 */
	public static function format_date_range_note( $event ) {
		if ( $event['recurring'] || ! $event['start_date'] || ! $event['end_date'] ) {
			return '';
		}
		if ( $event['end_date'] === $event['start_date'] ) {
			return '';
		}

		$end_ts = strtotime( $event['end_date'] );
		if ( ! $end_ts ) {
			return '';
		}

		return sprintf(
			/* translators: %s: end date, e.g. "Sep 12" */
			esc_html__( 'Runs through %s', 'nnr-events' ),
			esc_html( date_i18n( 'M j', $end_ts ) )
		);
	}

	/**
	 * True for multi-day (non-recurring) events where the current moment
	 * falls between the start and end date/time, inclusive. On the first
	 * day this checks start_time (if set) so the badge doesn't appear
	 * hours before the event actually begins; on the last day it checks
	 * end_time (if set) so it doesn't linger after the event's already
	 * wrapped up. Full days strictly in between are always ongoing.
	 */
	public static function is_ongoing( $event ) {
		if ( $event['recurring'] || ! $event['start_date'] || ! $event['end_date'] ) {
			return false;
		}
		if ( $event['end_date'] === $event['start_date'] ) {
			return false;
		}

		$today = current_time( 'Y-m-d' );
		if ( $today < $event['start_date'] || $today > $event['end_date'] ) {
			return false;
		}

		$now = current_time( 'H:i' );

		if ( $today === $event['start_date'] && $event['start_time'] && $now < $event['start_time'] ) {
			return false;
		}

		if ( $today === $event['end_date'] && $event['end_time'] && $now > $event['end_time'] ) {
			return false;
		}

		return true;
	}

	/**
	 * True while a recurring weekly event's live window is happening right
	 * now: today is its next occurrence (sort_date, kept current by
	 * NNR_Query::compute_sort_date()/NNR_Cron) and the current time falls
	 * between its start_time and end_time. Most recurring events here don't
	 * have an end_time set, so one is assumed as a 3-hour window from the
	 * start — long enough for a typical trivia/karaoke night without
	 * staying "Ongoing" all evening on a night with no event at all.
	 */
	public static function is_recurring_live( $event ) {
		if ( ! $event['recurring'] || ! $event['start_time'] || '' === $event['sort_date'] ) {
			return false;
		}

		if ( $event['sort_date'] !== current_time( 'Y-m-d' ) ) {
			return false;
		}

		$now = current_time( 'H:i' );
		if ( $now < $event['start_time'] ) {
			return false;
		}

		$end_time = $event['end_time'] ? $event['end_time'] : self::add_hours_to_time( $event['start_time'], 3 );

		// A window that crosses midnight (end_time earlier than
		// start_time) is still live for the rest of the night, since we
		// already confirmed above that now is on/after start_time.
		return $end_time < $event['start_time'] || $now <= $end_time;
	}

	/**
	 * Adds whole hours to an "H:i" time string, wrapping past midnight.
	 * Deliberately plain string/integer arithmetic rather than
	 * strtotime()/timestamp math, which would need to reconcile the
	 * server's default timezone against the site's configured one.
	 */
	private static function add_hours_to_time( $time, $hours ) {
		$parts = explode( ':', $time );
		$hour  = ( (int) $parts[0] + $hours ) % 24;
		$mins  = isset( $parts[1] ) ? $parts[1] : '00';
		return sprintf( '%02d:%s', $hour, $mins );
	}

	/**
	 * One line per day for multi-session events, e.g. "Fri, Sep 11 · 6:00 PM
	 * – 9:00 PM". Stacked (one per session) rather than joined into a single
	 * line, since that reads more clearly and avoids the wrapping problems
	 * a long combined string caused elsewhere on the card.
	 */
	public static function format_session_label( $session ) {
		$ts = strtotime( $session['date'] );
		if ( ! $ts ) {
			return '';
		}

		$label = esc_html( date_i18n( 'D, M j', $ts ) );

		if ( ! empty( $session['start_time'] ) ) {
			$label .= ' · ' . esc_html( self::format_time( $session['start_time'] ) );
			if ( ! empty( $session['end_time'] ) ) {
				$label .= '–' . esc_html( self::format_time( $session['end_time'] ) );
			}
		}

		return $label;
	}

	/**
	 * Splits a multi-day event's sessions into the ones shown on the card and
	 * the ones tucked behind the "more dates" toggle. Days that have passed
	 * are dropped, unless every day has passed.
	 */
	public static function split_sessions( $sessions, $limit = 1 ) {
		$today    = current_time( 'Y-m-d' );
		$upcoming = array();
		foreach ( $sessions as $session ) {
			if ( $session['date'] >= $today ) {
				$upcoming[] = $session;
			}
		}
		if ( ! $upcoming ) {
			$upcoming = array_values( $sessions );
		}

		return array( array_slice( $upcoming, 0, $limit ), array_slice( $upcoming, $limit ) );
	}

	private static function day_markup( $full, $abbr ) {
		return '<span class="nnr-event-card__day-full">' . esc_html( $full ) . '</span>'
			. '<span class="nnr-event-card__day-abbr">' . esc_html( $abbr ) . '</span>';
	}

	public static function format_time( $time_24h ) {
		$ts = strtotime( $time_24h );
		return $ts ? date_i18n( 'g:i A', $ts ) : $time_24h;
	}

	private function render_schema( $events ) {
		$nodes = array();
		foreach ( $events as $event ) {
			// One entry per event here: the listing only needs to point
			// search engines at each event's own page.
			$nodes = array_merge( $nodes, self::build_schema_nodes( $event, 1 ) );
		}
		return self::schema_script( $nodes );
	}

	public static function schema_script( $nodes ) {
		if ( empty( $nodes ) ) {
			return '';
		}

		$graph = array(
			'@context' => 'https://schema.org',
			'@graph'   => $nodes,
		);

		return "\n" . '<script type="application/ld+json">' . wp_json_encode( $graph, JSON_UNESCAPED_SLASHES ) . '</script>';
	}

	/**
	 * schema.org Event entries for one event. A multi-day event with
	 * different times each day becomes one entry per upcoming day (up to
	 * $max_days), as Google asks for events with several dates.
	 */
	public static function build_schema_nodes( $event, $max_days = 1 ) {
		if ( empty( $event['start_date'] ) ) {
			return array();
		}

		$days = array();
		if ( $event['multi_session'] ) {
			list( $shown, $more ) = self::split_sessions( $event['sessions'], $max_days );
			foreach ( $shown as $session ) {
				$days[] = array(
					'start' => $session['date'] . ( ! empty( $session['start_time'] ) ? 'T' . $session['start_time'] . ':00' : '' ),
					'end'   => ! empty( $session['end_time'] ) ? $session['date'] . 'T' . $session['end_time'] . ':00' : '',
				);
			}
			unset( $more );
		} else {
			// For a recurring event, start_date is just a fixed weekday
			// anchor — schema.org should advertise the next actual
			// occurrence (sort_date), not that frozen date.
			// A one-time event's sort_date can be "today" while it runs, so
			// it advertises its real start date instead.
			$start_day = $event['recurring'] ? $event['sort_date'] : $event['start_date'];
			$end       = '';
			if ( $event['end_date'] ) {
				$end = $event['end_date'] . ( $event['end_time'] ? 'T' . $event['end_time'] . ':00' : '' );
			}
			$days[] = array(
				'start' => $start_day . ( $event['start_time'] ? 'T' . $event['start_time'] . ':00' : '' ),
				'end'   => $end,
			);
		}

		$base  = self::build_schema_base( $event );
		$nodes = array();
		foreach ( $days as $day ) {
			$node = array(
				'@type'     => 'Event',
				'name'      => $base['name'],
				'startDate' => $day['start'],
			);
			if ( $day['end'] ) {
				$node['endDate'] = $day['end'];
			}
			$nodes[] = array_merge( $node, $base );
		}
		return $nodes;
	}

	/**
	 * Everything in an Event entry except its dates.
	 */
	private static function build_schema_base( $event ) {
		$name = self::plain_title( $event['title'] );
		$node = array(
			'name'                => '' !== $name ? $name : $event['title'],
			'url'                 => $event['permalink'] ? $event['permalink'] : $event['ticket_url'],
			'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
			'eventStatus'         => 'https://schema.org/EventScheduled',
		);

		if ( $event['venue'] || $event['address'] ) {
			$location = array(
				'@type' => 'Place',
				'name'  => $event['venue'] ? $event['venue'] : $event['address'],
			);
			// Only include address when we actually have one — an empty
			// string here reads as invalid/missing to structured data
			// validators, which is worse than the field being absent.
			if ( $event['address'] ) {
				$location['address'] = $event['address'];
			}
			$node['location'] = $location;
		}

		// The venue is usually who's actually running a listing like
		// this (e.g. a bar hosting its own trivia night), so it doubles
		// as organizer rather than leaving the field unset. Without a
		// venue, fall back to this site as the listing's publisher so
		// the field is never missing.
		if ( $event['venue'] ) {
			$node['organizer'] = array(
				'@type' => 'Organization',
				'name'  => $event['venue'],
			);
		} else {
			$node['organizer'] = array(
				'@type' => 'Organization',
				'name'  => get_bloginfo( 'name' ),
				'url'   => home_url( '/' ),
			);
		}

		if ( $event['image'] ) {
			$node['image'] = array( $event['image'] );
		}

		if ( $event['description'] ) {
			$node['description'] = wp_strip_all_tags( $event['description'] );
		}

		// The offer points at where tickets are sold, or at the event's own
		// page when there is no ticket link.
		$offer_url = $event['ticket_url'] ? $event['ticket_url'] : $event['permalink'];
		$offer     = $offer_url ? self::price_to_offer( $event['price'], $offer_url, $event['id'] ) : null;
		if ( $offer ) {
			$node['offers'] = $offer;
		}

		return $node;
	}

	/**
	 * Only emit an Offer when the price string is unambiguous ("Free" or a clean "$N").
	 * Ranged/mixed strings like "$15-20" are left out rather than guessing.
	 */
	private static function price_to_offer( $price, $url, $post_id ) {
		$price = trim( (string) $price );

		if ( '' === $price ) {
			return null;
		}

		// availability: we don't track sold-out status, so InStock is the
		// standard neutral default. validFrom: when the listing (and its
		// ticket link) actually went live, i.e. the post's publish date —
		// real data rather than a guess.
		$common = array(
			'url'          => $url,
			'availability' => 'https://schema.org/InStock',
			'validFrom'    => get_post_time( 'c', true, $post_id ),
		);

		if ( 0 === strcasecmp( $price, 'free' ) ) {
			return array_merge(
				array(
					'@type'         => 'Offer',
					'price'         => '0',
					'priceCurrency' => 'USD',
				),
				$common
			);
		}

		if ( preg_match( '/^\$(\d+(?:\.\d{2})?)$/', $price, $m ) ) {
			return array_merge(
				array(
					'@type'         => 'Offer',
					'price'         => $m[1],
					'priceCurrency' => 'USD',
				),
				$common
			);
		}

		return null;
	}
}
