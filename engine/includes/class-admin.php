<?php
/**
 * Admin: the visual editor screen for each map plugin.
 *
 * @package WPMP\Engine
 */

namespace WPMP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens.
 */
class Admin {

	/**
	 * Hook suffixes of editor screens => product id.
	 *
	 * @var array
	 */
	private static $screens = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
		foreach ( Engine::instance()->products() as $product ) {
			add_filter(
				'plugin_action_links_' . plugin_basename( $product->file ),
				static function ( $links ) use ( $product ) {
					array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . $product->admin_slug() ) ) . '">' . esc_html__( 'Edit map', 'basic-interactive-world-map' ) . '</a>' );
					return $links;
				}
			);
		}
	}

	/**
	 * Menu entries.
	 */
	public static function menu() {
		foreach ( Engine::instance()->products() as $product ) {
			$hook                   = add_menu_page(
				$product->editor_name(),
				$product->meta( 'name', $product->editor_name() ),
				Rest::capability(),
				$product->admin_slug(),
				static function () use ( $product ) {
					self::page( $product );
				},
				'dashicons-location-alt',
				58
			);
			self::$screens[ $hook ] = $product->id;
		}
	}

	/**
	 * Current editor instance post id from the request.
	 *
	 * @param Product $product Product.
	 * @return int
	 */
	private static function current_instance( Product $product ) {
		$id = 0;
		// Read-only navigation parameter; capability checked by the menu.
		if ( isset( $_GET['map'] ) && $product->has( 'multi_instance' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$id = absint( wp_unslash( $_GET['map'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( ! Store::owns( $id, $product ) ) {
				$id = 0;
			}
		}
		return $id ? $id : Store::find( $product, 1, true );
	}

	/**
	 * Enqueue editor assets.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( ! isset( self::$screens[ $hook ] ) ) {
			return;
		}
		$product = Engine::instance()->product( self::$screens[ $hook ] );
		$engine  = Engine::instance();
		$id      = self::current_instance( $product );

		// WordPress core turns on cross-document view transitions in wp-admin. On a slow
		// load Chrome may reveal the page before the transition is ready and then rejects
		// its promises ("Page already revealed"). Nobody listens to them, so the browser
		// logs an uncaught error; handle them early in <head> so the console stays clean.
		wp_register_script( 'wpmp-vt', false, array(), WPMP_ENGINE_ASSET_VERSION, false );
		wp_enqueue_script( 'wpmp-vt' );
		wp_add_inline_script( 'wpmp-vt', self::view_transition_guard() );
		wp_enqueue_style( 'wpmp-map', $engine->url . 'assets/map.css', array(), WPMP_ENGINE_ASSET_VERSION );
		wp_enqueue_style( 'wpmp-admin', $engine->url . 'assets/admin.css', array( 'wpmp-map' ), WPMP_ENGINE_ASSET_VERSION );
		wp_enqueue_script( 'wpmp-map', $engine->url . 'assets/map.js', array(), WPMP_ENGINE_ASSET_VERSION, true );
		wp_enqueue_script( 'wpmp-admin', $engine->url . 'assets/admin.js', array( 'wpmp-map', 'wp-api-fetch' ), WPMP_ENGINE_ASSET_VERSION, true );

		$areas = array();
		foreach ( $product->pack()->areas() as $aid => $geo ) {
			$areas[] = array(
				'id'      => $aid,
				'name'    => $geo['name'],
				'callout' => ! empty( $geo['callout'] ),
				'bbox'    => isset( $geo['bbox'] ) ? $geo['bbox'] : null,
				'label'   => isset( $geo['label'] ) && '' === $geo['label'] ? '' : ( isset( $geo['label']['text'] ) && '' !== $geo['label']['text'] ? str_replace( "\n", ' ', (string) $geo['label']['text'] ) : $aid ),
			);
		}

		$data = array(
			'product'       => $product->id,
			'name'          => $product->editor_name(),
			'prefix'        => $product->prefix,
			'channel'       => $product->channel(),
			'premium'       => $product->is_premium(),
			'credit'        => $product->credit_rule(),
			'features'      => self::features( $product ),
			'switches'      => isset( $product->manifest['switches'] ) ? $product->manifest['switches'] : array(),
			'areaNoun'      => $product->meta( 'areaNoun', 'area' ),
			'areaNouns'     => $product->meta( 'areaNounPlural', 'areas' ),
			'areaTab'       => (string) $product->meta( 'areaTab', '' ),
			'areas'         => $areas,
			'viewBox'       => $product->pack()->view_box(),
			'hasLakes'      => (bool) $product->pack()->layer( 'lakes' ),
			'hasCallout'    => $product->pack()->has_callouts(),
			'state'         => Rest::state( $product, $id ),
			'portrait'      => $product->pack()->view_box()[3] > $product->pack()->view_box()[2],
			'packDefaults'  => Schema::defaults( $product )['defaults'],
			'packColors'    => Schema::pack_colors( $product ),
			'defaultRecord' => Schema::defaults( $product ),
			'instances'     => $product->has( 'multi_instance' ) ? Store::instances( $product ) : array(),
			'pageUrl'       => admin_url( 'admin.php?page=' . $product->admin_slug() ),
			'restPath'      => '/' . Rest::NS . '/maps/',
			'premiumUrl'    => $product->track_url( $product->meta( 'premiumUrl', 'https://www.wpmapplugins.com/' ) ),
			'demoUrl'       => $product->track_url( $product->meta( 'demoUrl', '' ) ),
			'upgrade'       => ! empty( $product->manifest['upgradeLink'] ),
			'premiumTab'    => ! empty( $product->manifest['premiumTab'] ),
			'premiumShots'  => ! empty( $product->manifest['premiumTab'] ) ? self::premium_shots( $product ) : array(),
			'deleteData'    => current_user_can( 'manage_options' ) ? '1' === get_option( Rest::delete_option_name( $product->id ), '0' ) : null,
		);

		/**
		 * Filter the editor boot data.
		 *
		 * @param array   $data    Data.
		 * @param Product $product Product.
		 */
		$data = apply_filters( 'wpmp_editor_data', $data, $product );
		wp_add_inline_script( 'wpmp-admin', 'window.wpmpEditorData=' . Renderer::json( $data ) . ';', 'before' );

		/**
		 * Enqueue extra (premium) editor assets.
		 *
		 * @param Product $product Product.
		 */
		do_action( 'wpmp_admin_enqueue', $product );
	}

	/**
	 * Inline script that silences rejected view-transition promises on our screen.
	 *
	 * @return string
	 */
	public static function view_transition_guard() {
		return '(function(){function q(e){var t=e&&e.viewTransition;if(!t){return;}'
			. '["ready","finished","updateCallbackDone"].forEach(function(k){var p=t[k];if(p&&p.catch){p.catch(function(){});}});}'
			. 'window.addEventListener("pagereveal",q);window.addEventListener("pageswap",q);})();';
	}

	/**
	 * Screenshots for the Premium features tab: assets/premium-screenshots/<feature>.webp
	 * (or .png) in the plugin folder, with optional captions in captions.json there
	 * ({"zoom": "…", "*": "caption for all"}). Only existing files are listed, so a
	 * feature without an image gets no Screenshot icon.
	 *
	 * @param Product $product Product.
	 * @return array feature => array( url, caption, w, h ).
	 */
	private static function premium_shots( Product $product ) {
		$dir = trailingslashit( dirname( $product->file ) ) . 'assets/premium-screenshots/';
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$captions = array();
		if ( is_readable( $dir . 'captions.json' ) ) {
			$json     = json_decode( (string) file_get_contents( $dir . 'captions.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$captions = is_array( $json ) ? $json : array();
		}
		$out = array();
		foreach ( array( 'zoom', 'tooltips', 'popups', 'maps', 'pins', 'legend', 'regions', 'labels', 'css' ) as $feature ) {
			$file = '';
			foreach ( array( '.webp', '.png' ) as $ext ) {
				if ( is_file( $dir . $feature . $ext ) ) {
					$file = $feature . $ext;
					break;
				}
			}
			if ( '' === $file ) {
				continue;
			}
			$size            = @getimagesize( $dir . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- WebP needs PHP 7.1+; size is optional.
			$caption         = isset( $captions[ $feature ] ) ? $captions[ $feature ] : ( isset( $captions['*'] ) ? $captions['*'] : '' );
			$out[ $feature ] = array(
				'url'     => $product->url() . 'assets/premium-screenshots/' . $file . '?ver=' . rawurlencode( (string) filemtime( $dir . $file ) ),
				'caption' => sanitize_text_field( (string) $caption ),
				'w'       => $size ? (int) $size[0] : 0,
				'h'       => $size ? (int) $size[1] : 0,
			);
		}
		return $out;
	}

	/**
	 * Features available in this build.
	 *
	 * @param Product $product Product.
	 * @return array
	 */
	private static function features( Product $product ) {
		$out = array();
		foreach ( array_keys( (array) $product->manifest['features'] ) as $f ) {
			$out[ $f ] = $product->has( $f );
		}
		return $out;
	}

	/**
	 * Editor page shell; the editor UI is built by assets/admin.js.
	 *
	 * @param Product $product Product.
	 */
	private static function page( Product $product ) {
		$id = self::current_instance( $product );
		echo '<div class="wrap wpmp-editor-wrap">';
		echo '<h1 class="screen-reader-text">' . esc_html( $product->editor_name() ) . '</h1>';
		echo '<div id="wpmp-editor" class="wpmp-editor" data-map="' . esc_attr( $id ) . '">';
		echo '<noscript><p>' . esc_html__( 'The map editor needs JavaScript.', 'basic-interactive-world-map' ) . '</p></noscript>';
		echo '<div class="wpmp-ed-preview-initial">';
		$html = Renderer::render(
			$product,
			$id,
			array(
				'record' => Store::working( $id ),
				'dom_id' => 'wpmp-preview',
				'editor' => true,
			)
		);
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Renderer escapes every value.
		echo '</div></div>';
		echo '</div>';
	}

	/**
	 * Notices: a free copy that stands down because premium is active.
	 */
	public static function notices() {
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		foreach ( Engine::instance()->shadowed as $product ) {
			$main = Engine::instance()->product( $product->id );
			if ( $main && $main->is_premium() ) {
				printf(
					'<div class="notice notice-info"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: 1: free plugin name, 2: premium plugin name. */
							__( '%1$s is not needed while %2$s is active. Your map settings are shared, so you can deactivate it.', 'basic-interactive-world-map' ),
							$product->editor_name(),
							$main->name()
						)
					)
				);
			}
		}
	}
}
