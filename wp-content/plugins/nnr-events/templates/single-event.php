<?php
/**
 * One event's own page. Wrapped in the theme's header and footer: Salient
 * (the live theme) and other classic themes through get_header() and
 * get_footer(), block themes through their header and footer parts.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// No-op unless LiteSpeed Cache is active.
do_action( 'litespeed_control_set_ttl', NNR_Event_Page::PAGE_CACHE_TTL );

the_post();
$event       = NNR_Shortcode::get_event_data( get_the_ID() );
$plain_title = NNR_Shortcode::plain_title( $event['title'] );
$has_ended   = NNR_Event_Page::has_ended( $event );
$listing_url = NNR_Event_Page::listing_url();
$accent      = get_option( NNR_Settings::OPTION_NAME, '' );
$terms       = get_the_terms( $event['id'], NNR_Taxonomy::TAXONOMY );
$today       = current_time( 'Y-m-d' );

// The dates, one line each.
$date_lines = array();
if ( $event['recurring'] ) {
	$ts = strtotime( $event['start_date'] );
	if ( $ts ) {
		/* translators: %s: weekday, e.g. "Tuesday" */
		$line = sprintf( __( 'Every %s', 'nnr-events' ), date_i18n( 'l', $ts ) );
		if ( $event['start_time'] ) {
			$line .= ' · ' . NNR_Shortcode::format_time( $event['start_time'] );
			if ( $event['end_time'] ) {
				$line .= '–' . NNR_Shortcode::format_time( $event['end_time'] );
			}
		}
		$date_lines[] = array( 'text' => $line );
	}
	if ( $event['sort_date'] && strtotime( $event['sort_date'] ) ) {
		/* translators: %s: date, e.g. "Tuesday, December 22" */
		$date_lines[] = array(
			'text'  => sprintf( __( 'Next: %s', 'nnr-events' ), date_i18n( 'l, F j', strtotime( $event['sort_date'] ) ) ),
			/* translators: %s: date, e.g. "Tue, Dec 22" */
			'short' => sprintf( __( 'Next: %s', 'nnr-events' ), date_i18n( 'D, M j', strtotime( $event['sort_date'] ) ) ),
			'muted' => true,
		);
	}
} elseif ( $event['multi_session'] ) {
	foreach ( $event['sessions'] as $session ) {
		// Once the run has started, only the days still to come are listed.
		if ( ! $has_ended && $session['date'] < $today ) {
			continue;
		}
		$ts = strtotime( $session['date'] );
		if ( ! $ts ) {
			continue;
		}
		$time = '';
		if ( ! empty( $session['start_time'] ) ) {
			$time = ' · ' . NNR_Shortcode::format_time( $session['start_time'] );
			if ( ! empty( $session['end_time'] ) ) {
				$time .= '–' . NNR_Shortcode::format_time( $session['end_time'] );
			}
		}
		$date_lines[] = array(
			'text'  => date_i18n( 'l, F j', $ts ) . $time,
			'short' => date_i18n( 'D, M j', $ts ) . $time,
		);
	}
} elseif ( $event['start_date'] && strtotime( $event['start_date'] ) ) {
	$start_ts = strtotime( $event['start_date'] );
	$end_ts   = $event['end_date'] && $event['end_date'] !== $event['start_date'] ? strtotime( $event['end_date'] ) : 0;
	$line     = date_i18n( 'l, F j, Y', $start_ts );
	$short    = date_i18n( 'D, M j, Y', $start_ts );
	if ( $end_ts ) {
		/* translators: 1: start date, 2: end date */
		$line  = sprintf( __( '%1$s – %2$s', 'nnr-events' ), date_i18n( 'l, F j', $start_ts ), date_i18n( 'l, F j, Y', $end_ts ) );
		/* translators: 1: start date, 2: end date */
		$short = sprintf( __( '%1$s – %2$s', 'nnr-events' ), date_i18n( 'M j', $start_ts ), date_i18n( 'M j, Y', $end_ts ) );
	}
	$date_lines[] = array(
		'text'  => $line,
		'short' => $short,
	);
	if ( $event['start_time'] ) {
		$time = NNR_Shortcode::format_time( $event['start_time'] );
		if ( $event['end_time'] ) {
			$time .= '–' . NNR_Shortcode::format_time( $event['end_time'] );
		}
		$date_lines[] = array( 'text' => $time );
	}
}

// One date line; phones get the short form ("Sat, Dec 19") when there is one.
$nnr_render_date_line = function ( $line ) {
	$class = 'nnr-event-page__line' . ( ! empty( $line['muted'] ) ? ' is-muted' : '' );
	if ( empty( $line['short'] ) || $line['short'] === $line['text'] ) {
		printf( '<span class="%s">%s</span>', esc_attr( $class ), esc_html( $line['text'] ) );
		return;
	}
	printf(
		'<span class="%1$s"><span class="nnr-event-page__long">%2$s</span><span class="nnr-event-page__short">%3$s</span></span>',
		esc_attr( $class ),
		esc_html( $line['text'] ),
		esc_html( $line['short'] )
	);
};

$maps_url    = NNR_Shortcode::get_maps_url( $event );
list( $calendar_sessions ) = NNR_Shortcode::split_sessions( $event['sessions'], 3 );
$button_text = $event['button_text'] ? $event['button_text'] : __( 'Get Tickets', 'nnr-events' );

// A few other upcoming events, soonest first.
$more_query = new WP_Query(
	NNR_Query::get_upcoming_args(
		array(
			'posts_per_page' => 3,
			'post__not_in'   => array( $event['id'] ),
			'no_found_rows'  => true,
		)
	)
);

if ( wp_is_block_theme() ) :
	?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<div class="wp-site-blocks">
	<?php block_template_part( 'header' ); ?>
	<?php
else :
	get_header();
endif;
?>
<div class="container-wrap nnr-event-page-outer">
	<div class="container main-content" role="main">
		<article class="nnr-events-wrap nnr-event-page"<?php echo $accent ? ' style="--nnr-accent:' . esc_attr( $accent ) . ';"' : ''; ?>>
			<a class="nnr-event-page__back" href="<?php echo esc_url( $listing_url ); ?>">&larr; <?php esc_html_e( 'All Pasadena events', 'nnr-events' ); ?></a>

			<?php if ( $has_ended ) : ?>
				<div class="nnr-event-page__notice" role="status">
					<?php esc_html_e( 'This event has passed.', 'nnr-events' ); ?>
					<a href="<?php echo esc_url( $listing_url ); ?>"><?php esc_html_e( 'See what’s coming up', 'nnr-events' ); ?> &rarr;</a>
				</div>
			<?php endif; ?>

			<div class="nnr-event-page__top">
				<?php if ( $event['image'] ) : ?>
					<div
						class="nnr-event-page__image"
						role="button"
						tabindex="0"
						data-nnr-lightbox="<?php echo esc_url( $event['image'] ); ?>"
						aria-label="<?php esc_attr_e( 'View larger image', 'nnr-events' ); ?>"
					><img src="<?php echo esc_url( $event['image'] ); ?>" alt="<?php echo esc_attr( $plain_title ); ?>" fetchpriority="high" decoding="async" /></div>
				<?php endif; ?>

				<div class="nnr-event-page__intro">
					<?php if ( $terms && ! is_wp_error( $terms ) ) : ?>
						<div class="nnr-event-page__cats">
							<?php foreach ( $terms as $term ) : ?>
								<span class="nnr-event-page__cat"><?php echo esc_html( $term->name ); ?></span>
							<?php endforeach; ?>
							<?php if ( $event['recurring'] ) : ?>
								<span class="nnr-event-page__cat nnr-event-page__cat--weekly"><?php esc_html_e( 'Weekly', 'nnr-events' ); ?></span>
							<?php endif; ?>
						</div>
					<?php endif; ?>

					<h1 class="nnr-event-page__title"><?php echo esc_html( '' !== $plain_title ? $plain_title : $event['title'] ); ?></h1>

					<dl class="nnr-event-page__facts">
						<?php if ( $date_lines ) : ?>
							<div class="nnr-event-page__fact">
								<dt><?php esc_html_e( 'When', 'nnr-events' ); ?></dt>
								<dd class="nnr-event-page__when">
									<?php if ( ! $has_ended && $event['start_date'] ) : ?>
										<?php include NNR_EVENTS_PATH . 'templates/parts/calendar-menu.php'; ?>
									<?php endif; ?>
									<?php
									// A long run shows its first few dates, with the rest behind a toggle.
									$shown_lines = array_slice( $date_lines, 0, 6 );
									$more_lines  = array_slice( $date_lines, 6 );
									?>
									<?php foreach ( $shown_lines as $line ) : ?>
										<?php $nnr_render_date_line( $line ); ?>
									<?php endforeach; ?>
									<?php if ( $more_lines ) : ?>
										<details class="nnr-event-card__more-dates nnr-event-page__more-dates">
											<summary>
												<span class="nnr-event-card__more-closed">
													<?php
													/* translators: %d: number of additional dates */
													echo esc_html( sprintf( _n( '+ %d more date', '+ %d more dates', count( $more_lines ), 'nnr-events' ), count( $more_lines ) ) );
													?>
												</span>
												<span class="nnr-event-card__more-open"><?php esc_html_e( 'Fewer dates', 'nnr-events' ); ?></span>
											</summary>
											<?php foreach ( $more_lines as $line ) : ?>
												<?php $nnr_render_date_line( $line ); ?>
											<?php endforeach; ?>
										</details>
									<?php endif; ?>
								</dd>
							</div>
						<?php endif; ?>

						<?php if ( $event['venue'] || $event['address'] ) : ?>
							<div class="nnr-event-page__fact">
								<dt><?php esc_html_e( 'Where', 'nnr-events' ); ?></dt>
								<dd>
									<?php if ( $event['venue'] && $event['address'] ) : ?>
										<span class="nnr-event-page__line nnr-event-page__venue"><?php echo esc_html( $event['venue'] ); ?></span>
										<a class="nnr-event-page__line is-muted nnr-event-page__map" href="<?php echo esc_url( $maps_url ); ?>" target="_blank" rel="noopener" title="<?php esc_attr_e( 'Open in Google Maps', 'nnr-events' ); ?>"><?php echo esc_html( $event['address'] ); ?></a>
									<?php else : ?>
										<?php /* Only a venue or only an address: that one line opens the map. */ ?>
										<a class="nnr-event-page__line nnr-event-page__venue nnr-event-page__map" href="<?php echo esc_url( $maps_url ); ?>" target="_blank" rel="noopener" title="<?php esc_attr_e( 'Open in Google Maps', 'nnr-events' ); ?>"><?php echo esc_html( $event['venue'] ? $event['venue'] : $event['address'] ); ?></a>
									<?php endif; ?>
								</dd>
							</div>
						<?php endif; ?>

						<?php if ( $event['price'] ) : ?>
							<div class="nnr-event-page__fact">
								<dt><?php esc_html_e( 'Price', 'nnr-events' ); ?></dt>
								<dd><span class="nnr-event-page__line"><?php echo esc_html( $event['price'] ); ?></span></dd>
							</div>
						<?php endif; ?>
					</dl>

					<div class="nnr-event-page__actions">
						<?php if ( ! $has_ended && $event['ticket_url'] ) : ?>
							<a class="nnr-event-page__cta" href="<?php echo esc_url( $event['ticket_url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $button_text ); ?> &#8599;</a>
						<?php endif; ?>
						<?php /* Phones open their share sheet; computers copy the link (frontend.js). */ ?>
						<button
							type="button"
							class="nnr-event-page__share"
							data-nnr-share-url="<?php echo esc_url( $event['permalink'] ); ?>"
							data-nnr-share-title="<?php echo esc_attr( '' !== $plain_title ? $plain_title : $event['title'] ); ?>"
							title="<?php esc_attr_e( 'Share this event', 'nnr-events' ); ?>"
							aria-label="<?php esc_attr_e( 'Share this event', 'nnr-events' ); ?>"
						>
							<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
								<circle cx="18" cy="5" r="3"></circle>
								<circle cx="6" cy="12" r="3"></circle>
								<circle cx="18" cy="19" r="3"></circle>
								<line x1="8.59" y1="13.51" x2="15.42" y2="17.49"></line>
								<line x1="15.41" y1="6.51" x2="8.59" y2="10.49"></line>
							</svg>
						</button>
						<span class="nnr-event-page__share-note" role="status" aria-live="polite" data-nnr-copied-text="<?php esc_attr_e( 'Link copied', 'nnr-events' ); ?>"></span>
					</div>
				</div>
			</div>

			<?php if ( $event['description'] ) : ?>
				<div class="nnr-event-page__description">
					<h2><?php esc_html_e( 'About this event', 'nnr-events' ); ?></h2>
					<?php echo wp_kses_post( wpautop( $event['description'] ) ); ?>
				</div>
			<?php endif; ?>

			<?php if ( shortcode_exists( 'nr_signup' ) ) : ?>
				<section class="nnr-event-page__signup">
					<h2><?php esc_html_e( 'Never miss what’s happening in Pasadena', 'nnr-events' ); ?></h2>
					<p><?php esc_html_e( 'Get the best local events straight to your inbox. For free.', 'nnr-events' ); ?></p>
					<?php echo do_shortcode( '[nr_signup location="event-page"]' ); ?>
				</section>
			<?php endif; ?>

			<?php if ( $more_query->have_posts() ) : ?>
				<section class="nnr-event-page__more">
					<h2><?php esc_html_e( 'More Pasadena events', 'nnr-events' ); ?></h2>
					<div class="nnr-event-page__more-grid">
						<?php
						while ( $more_query->have_posts() ) :
							$more_query->the_post();
							$other = NNR_Shortcode::get_event_data( get_the_ID() );
							$when  = $other['sort_date'] && strtotime( $other['sort_date'] ) ? date_i18n( 'D, M j', strtotime( $other['sort_date'] ) ) : '';
							?>
							<a class="nnr-event-page__more-card" href="<?php echo esc_url( $other['permalink'] ); ?>">
								<span class="nnr-event-page__more-image">
									<?php if ( $other['image'] ) : ?>
										<img src="<?php echo esc_url( $other['image'] ); ?>" alt="" loading="lazy" decoding="async" />
									<?php endif; ?>
								</span>
								<?php if ( $when ) : ?>
									<span class="nnr-event-page__more-date"><?php echo esc_html( $when ); ?></span>
								<?php endif; ?>
								<span class="nnr-event-page__more-title"><?php echo esc_html( $other['title'] ); ?></span>
							</a>
						<?php endwhile; ?>
						<?php wp_reset_postdata(); ?>
					</div>
					<a class="nnr-event-page__all" href="<?php echo esc_url( $listing_url ); ?>"><?php esc_html_e( 'See all events', 'nnr-events' ); ?> &rarr;</a>
				</section>
			<?php endif; ?>
		</article>
	</div>
</div>
<?php
// This event's search markup: one entry per upcoming day, up to ten.
echo NNR_Shortcode::schema_script( NNR_Shortcode::build_schema_nodes( $event, 10 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON from wp_json_encode().

if ( wp_is_block_theme() ) :
	block_template_part( 'footer' );
	?>
</div>
	<?php wp_footer(); ?>
</body>
</html>
	<?php
else :
	get_footer();
endif;
