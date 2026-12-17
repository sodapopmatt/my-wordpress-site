<?php
/**
 * Single event card. Expects $event (array from NNR_Shortcode::get_event_data) in scope.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$date_label  = NNR_Shortcode::format_date_label( $event );
$range_note  = NNR_Shortcode::format_date_range_note( $event );
$show_image  = ( 'hide' !== $atts['image'] ) && $event['image'];

list( $shown_sessions, $more_sessions ) = NNR_Shortcode::split_sessions( $event['sessions'] );
// The calendar menu offers a few more dates than the card shows.
list( $calendar_sessions ) = NNR_Shortcode::split_sessions( $event['sessions'], 3 );

if ( $event['recurring'] ) {
	$badge_text = NNR_Shortcode::is_recurring_live( $event ) ? __( 'Ongoing', 'nnr-events' ) : __( 'Weekly', 'nnr-events' );
} elseif ( NNR_Shortcode::is_ongoing( $event ) ) {
	$badge_text = __( 'Ongoing', 'nnr-events' );
} else {
	$badge_text = '';
}
?>
<div class="nnr-event-card">
	<?php if ( $show_image ) : ?>
		<?php /* Leads to the same page as the title, so it's skipped by keyboard and screen readers to avoid a duplicate link. */ ?>
		<a class="nnr-event-card__image" href="<?php echo esc_url( $event['permalink'] ); ?>" tabindex="-1" aria-hidden="true"><?php /* An <img> rather than a CSS background, so the browser only downloads it once the card nears the screen. */ ?><img src="<?php echo esc_url( $event['image'] ); ?>" alt="" loading="lazy" decoding="async" /></a>
	<?php endif; ?>

	<div class="nnr-event-card__body">
		<div class="nnr-event-card__row">
			<span class="nnr-event-card__when">
				<?php if ( ! $event['multi_session'] && $date_label ) : ?>
					<span class="nnr-event-card__date"><?php echo wp_kses( $date_label, array( 'span' => array( 'class' => true ) ) ); ?></span>
				<?php endif; ?>
				<?php if ( $event['start_date'] ) : ?>
					<span class="nnr-event-card__cal">
						<button type="button" class="nnr-event-card__ics" aria-haspopup="true" aria-expanded="false" title="<?php esc_attr_e( 'Add to Calendar', 'nnr-events' ); ?>" aria-label="<?php esc_attr_e( 'Add to Calendar', 'nnr-events' ); ?>">
							<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
								<rect x="3" y="4" width="18" height="18" rx="2"></rect>
								<line x1="16" y1="2" x2="16" y2="6"></line>
								<line x1="8" y1="2" x2="8" y2="6"></line>
								<line x1="3" y1="10" x2="21" y2="10"></line>
								<line x1="12" y1="14" x2="12" y2="18"></line>
								<line x1="10" y1="16" x2="14" y2="16"></line>
							</svg>
						</button>
						<span class="nnr-event-card__cal-menu" hidden>
							<?php if ( $event['multi_session'] ) : ?>
								<?php foreach ( $calendar_sessions as $session ) : ?>
									<?php $session_google_url = NNR_ICS::get_google_url_for_session( $event['id'], $session ); ?>
									<?php if ( $session_google_url ) : ?>
										<a href="<?php echo esc_url( $session_google_url ); ?>" target="_blank" rel="noopener">
											<?php
											printf(
												/* translators: %s: session date/time, e.g. "Fri, Sep 11 · 6:00 PM" */
												esc_html__( 'Add %s to Google Calendar', 'nnr-events' ),
												wp_kses( NNR_Shortcode::format_session_label( $session ), array() )
											);
											?>
										</a>
									<?php endif; ?>
								<?php endforeach; ?>
								<a href="<?php echo esc_url( NNR_ICS::get_url( $event['id'] ) ); ?>"><?php esc_html_e( 'Download all (.ics)', 'nnr-events' ); ?></a>
							<?php else : ?>
								<?php $google_url = NNR_ICS::get_google_url( $event['id'] ); ?>
								<?php if ( $google_url ) : ?>
									<a href="<?php echo esc_url( $google_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Google Calendar', 'nnr-events' ); ?></a>
								<?php endif; ?>
								<a href="<?php echo esc_url( NNR_ICS::get_url( $event['id'] ) ); ?>"><?php esc_html_e( 'Apple / Outlook (.ics)', 'nnr-events' ); ?></a>
							<?php endif; ?>
						</span>
					</span>
				<?php endif; ?>
			</span>
			<?php if ( $badge_text ) : ?>
				<span class="nnr-event-card__badge"><?php echo esc_html( $badge_text ); ?></span>
			<?php endif; ?>
		</div>

		<?php if ( $event['multi_session'] ) : ?>
			<div class="nnr-event-card__sessions">
				<?php foreach ( $shown_sessions as $session ) : ?>
					<div class="nnr-event-card__session-line"><?php echo NNR_Shortcode::format_session_label( $session ); /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped in format_session_label() */ ?></div>
				<?php endforeach; ?>
				<?php if ( $more_sessions ) : ?>
					<details class="nnr-event-card__more-dates">
						<summary>
							<span class="nnr-event-card__more-closed">
								<?php
								/* translators: %d: number of additional dates */
								echo esc_html( sprintf( _n( '+ %d more date', '+ %d more dates', count( $more_sessions ), 'nnr-events' ), count( $more_sessions ) ) );
								?>
							</span>
							<span class="nnr-event-card__more-open"><?php esc_html_e( 'Fewer dates', 'nnr-events' ); ?></span>
						</summary>
						<?php foreach ( $more_sessions as $session ) : ?>
							<div class="nnr-event-card__session-line"><?php echo NNR_Shortcode::format_session_label( $session ); /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped in format_session_label() */ ?></div>
						<?php endforeach; ?>
					</details>
				<?php endif; ?>
			</div>
		<?php elseif ( $range_note ) : ?>
			<div class="nnr-event-card__range"><?php echo $range_note; /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped in format_date_range_note() */ ?></div>
		<?php endif; ?>

		<h3 class="nnr-event-card__title"><a href="<?php echo esc_url( $event['permalink'] ); ?>"><?php echo esc_html( $event['title'] ); ?></a></h3>

		<?php if ( $event['venue'] || $event['address'] ) : ?>
			<?php $maps_url = NNR_Shortcode::get_maps_url( $event ); ?>
			<div class="nnr-event-card__venue">
				<?php if ( $maps_url ) : ?><a href="<?php echo esc_url( $maps_url ); ?>" target="_blank" rel="noopener" class="nnr-event-card__venue-link"><?php endif; ?>
				<?php echo esc_html( $event['venue'] ); ?>
				<?php if ( $event['address'] ) : ?>
					<span class="nnr-event-card__addr">&mdash; <?php echo esc_html( $event['address'] ); ?></span>
				<?php endif; ?>
				<?php if ( $maps_url ) : ?></a><?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( $event['description'] ) : ?>
			<div class="nnr-event-card__excerpt"><?php echo wp_kses_post( $event['description'] ); ?></div>
			<button type="button" class="nnr-event-card__read-more" data-nnr-title="<?php echo esc_attr( $event['title'] ); ?>" hidden><?php esc_html_e( 'Read more', 'nnr-events' ); ?></button>
		<?php endif; ?>

		<div class="nnr-event-card__foot">
			<?php if ( $event['price'] ) : ?>
				<span class="nnr-event-card__price"><?php echo esc_html( $event['price'] ); ?></span>
			<?php endif; ?>

			<?php if ( $event['ticket_url'] ) : ?>
				<a class="nnr-event-card__cta" href="<?php echo esc_url( $event['ticket_url'] ); ?>" target="_blank" rel="noopener">
					<?php echo esc_html( $event['button_text'] ? $event['button_text'] : __( 'Get Tickets', 'nnr-events' ) ); ?> &#8599;
				</a>
			<?php endif; ?>
		</div>
	</div>
</div>
