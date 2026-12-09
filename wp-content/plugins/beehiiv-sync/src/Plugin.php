<?php
declare(strict_types=1);

namespace BeehiivSync;

use BeehiivSync\Admin\Assets;
use BeehiivSync\Admin\Menu;
use BeehiivSync\Api\Credentials;
use BeehiivSync\Rest\CredentialsController;
use BeehiivSync\Rest\DiagnosticsController;
use BeehiivSync\Rest\ImportController;
use BeehiivSync\Rest\SettingsController;
use BeehiivSync\Settings\Options;
use BeehiivSync\Support\Capabilities;
use BeehiivSync\Support\Encryption;
use BeehiivSync\Sync\Hooks;
use BeehiivSync\Sync\RunRepository;

final class Plugin {

	private static ?self $instance = null;

	public Menu $menu;
	public Assets $assets;

	public static function boot(): self {
		if ( self::$instance === null ) {
			self::$instance = new self();
			self::$instance->register_hooks();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->menu   = new Menu();
		$this->assets = new Assets( $this->menu );
	}

	private function register_hooks(): void {
		add_action( 'init', [ $this, 'load_textdomain' ] );
		add_action( 'init', [ Capabilities::class, 'ensure_registered' ] );

		$this->menu->register();
		$this->assets->register();

		( new Hooks() )->register();

		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
		// enqueue_block_assets fires on the front end and in the post editor,
		// so imported posts look the same in both places.
		add_action( 'enqueue_block_assets', [ $this, 'enqueue_content_styles' ] );
	}

	/**
	 * Base styles for imported posts (wrapped in .bs-beehiiv-post by
	 * ContentSanitizer). Applied as CSS rather than baked into post_content so
	 * existing posts are fixed without a re-import (and without changing every
	 * post's content hash, which would overwrite manual edits on the next sync).
	 *
	 * - Images: beehiiv centers them with `margin: 0 auto`, which relies on its
	 *   own base stylesheet making images block-level. `!important` because the
	 *   editor and some themes set their own img display rules.
	 * - Lists: beehiiv wraps each bullet's text in a <p>; the editor and themes
	 *   give <p> a bottom margin, which spaces bullets far apart. beehiiv's own
	 *   inline margin on the <li> still sets the gap between bullets.
	 * - Bullet shape: beehiiv sets list-style-type on the <ul> (circle for
	 *   sub-bullets), but the Salient theme's `ul li{list-style:disc}` puts a
	 *   disc on every <li>. Let each <li> follow its own list again.
	 */
	public function enqueue_content_styles(): void {
		wp_register_style( 'beehiiv-sync-content', false, [], BS_VERSION );
		wp_enqueue_style( 'beehiiv-sync-content' );
		wp_add_inline_style(
			'beehiiv-sync-content',
			'.bs-beehiiv-post img{display:block!important;max-width:100%;height:auto}'
			. '.bs-beehiiv-post li>p{margin:0!important}'
			. '.bs-beehiiv-post ul>li{list-style-type:inherit}'
		);
	}

	public function load_textdomain(): void {
		load_plugin_textdomain( 'beehiiv-sync', false, dirname( BS_BASENAME ) . '/languages' );
	}

	public function register_rest_routes(): void {
		$credentials = new Credentials( Encryption::from_wp_install() );
		$options     = new Options();
		$runs        = new RunRepository();

		( new CredentialsController( $credentials ) )->register_routes();
		( new SettingsController( $options ) )->register_routes();
		( new ImportController( $credentials, $options, $runs ) )->register_routes();
		( new DiagnosticsController( $credentials ) )->register_routes();
	}
}
