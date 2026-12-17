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
		<?php /* An <img> rather than a CSS background, so the browser only downloads it once the card nears the screen. */ ?>
		<div class="nnr-event-card__image"><img src="<?php echo esc_url( $event['image'] ); ?>" alt="" loading="lazy" decoding="async" /></div>
	<?php endif; ?>

	<div class="nnr-event-card__body">
		<?php $show_date = ! $event['multi_session'] && $date_label; ?>
		<?php if ( $show_date || $badge_text ) : ?>
			<div class="nnr-event-card__row">
				<span class="nnr-event-card__when">
					<?php if ( $show_date ) : ?>
						<span class="nnr-event-card__date"><?php echo wp_kses( $date_label, array( 'span' => array( 'class' => true ) ) ); ?></span>
					<?php endif; ?>
				</span>
				<?php if ( $badge_text ) : ?>
					<span class="nnr-event-card__badge"><?php echo esc_html( $badge_text ); ?></span>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( $event['multi_session'] ) : ?>
			<div class="nnr-event-card__sessions">
				<?php foreach ( $shown_sessions as $session ) : ?>
					<div class="nnr-event-card__session-line"><?php echo NNR_Shortcode::format_session_label( $session ); /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped in format_session_label() */ ?></div>
				<?php endforeach; ?>
				<?php if ( $more_sessions ) : ?>
					<?php /* Not a toggle: like the rest of the card, it leads to the event page, which lists every date. */ ?>
					<div class="nnr-event-card__more-count">
						<?php
						/* translators: %d: number of additional dates */
						echo esc_html( sprintf( _n( '+ %d more date', '+ %d more dates', count( $more_sessions ), 'nnr-events' ), count( $more_sessions ) ) );
						?>
					</div>
				<?php endif; ?>
			</div>
		<?php elseif ( $range_note ) : ?>
			<div class="nnr-event-card__range"><?php echo $range_note; /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped in format_date_range_note() */ ?></div>
		<?php endif; ?>

		<?php /* The title is the card's link; frontend.js makes a click anywhere else on the card follow it too. */ ?>
		<h3 class="nnr-event-card__title"><a href="<?php echo esc_url( $event['permalink'] ); ?>"><?php echo esc_html( $event['title'] ); ?></a></h3>

		<?php if ( $event['venue'] || $event['address'] ) : ?>
			<div class="nnr-event-card__venue">
				<?php echo esc_html( $event['venue'] ); ?>
				<?php if ( $event['address'] ) : ?>
					<span class="nnr-event-card__addr"><?php echo $event['venue'] ? '&mdash; ' : ''; ?><?php echo esc_html( $event['address'] ); ?></span>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( $event['description'] ) : ?>
			<div class="nnr-event-card__excerpt"><?php echo wp_kses_post( $event['description'] ); ?></div>
		<?php endif; ?>

		<?php if ( $event['price'] ) : ?>
			<div class="nnr-event-card__foot">
				<span class="nnr-event-card__price"><?php echo esc_html( $event['price'] ); ?></span>
			</div>
		<?php endif; ?>
	</div>
</div>
