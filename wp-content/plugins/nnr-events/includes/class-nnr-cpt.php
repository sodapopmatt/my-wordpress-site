<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class NNR_CPT {

	public function __construct() {
		add_action( 'init', array( $this, 'register' ) );
		add_action( 'admin_menu', array( $this, 'remove_add_new_submenu' ), 999 );
	}

	/**
	 * WordPress core adds this "Add New Event" submenu automatically for
	 * any public CPT with show_ui — before the classic per-post screen was
	 * the only way to create an event, it made sense as the default entry
	 * point. Now that Quick Manage's own "Add New Event" button covers
	 * that, this extra sidebar link is redundant clutter; the classic
	 * screen is still reachable via "All Events" -> "Add New" at the top.
	 */
	public function remove_add_new_submenu() {
		remove_submenu_page( 'edit.php?post_type=event', 'post-new.php?post_type=event' );
	}

	public function register() {
		$labels = array(
			'name'                  => __( 'Events', 'nnr-events' ),
			'singular_name'         => __( 'Event', 'nnr-events' ),
			'add_new'               => __( 'Add New', 'nnr-events' ),
			'add_new_item'          => __( 'Add New Event', 'nnr-events' ),
			'edit_item'             => __( 'Edit Event', 'nnr-events' ),
			'new_item'              => __( 'New Event', 'nnr-events' ),
			'view_item'             => __( 'View Event', 'nnr-events' ),
			'search_items'          => __( 'Search Events', 'nnr-events' ),
			'not_found'             => __( 'No events found', 'nnr-events' ),
			'not_found_in_trash'    => __( 'No events found in Trash', 'nnr-events' ),
			'all_items'             => __( 'All Events', 'nnr-events' ),
			'menu_name'             => __( 'Events', 'nnr-events' ),
		);

		register_post_type(
			'event',
			array(
				'labels'              => $labels,
				// Each event has its own page at /pasadena-events/{slug}/
				// (see NNR_Event_Page). The listing page itself is a normal
				// page holding the [nnr_events] shortcode, so no archive.
				'public'              => true,
				'publicly_queryable'  => true,
				'exclude_from_search' => true,
				'has_archive'         => false,
				'rewrite'             => array(
					'slug'       => NNR_Event_Page::URL_BASE,
					'with_front' => false,
					'feeds'      => false,
					'pages'      => false,
				),
				'query_var'           => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => true,
				'show_in_rest'        => true,
				'menu_icon'           => 'dashicons-calendar-alt',
				'supports'            => array( 'title', 'editor', 'thumbnail' ),
				'capability_type'     => 'post',
			)
		);
	}
}
