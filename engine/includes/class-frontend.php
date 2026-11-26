<?php
/**
 * Front end: shortcodes and asset loading (only where a map is shown).
 *
 * @package WPMP\Engine
 */

namespace WPMP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Front-end wiring.
 */
class Frontend {

	/**
	 * Instances rendered on this page: "product:number" => count.
	 *
	 * @var array
	 */
	private static $rendered = array();

	/**
	 * Register shortcodes and asset handles.
	 */
	public static function init() {
		$engine = Engine::instance();
		$ver    = WPMP_ENGINE_ASSET_VERSION;
		wp_register_style( 'wpmp-map', $engine->url . 'assets/map.css', array(), $ver );
		wp_register_script(
			'wpmp-map',
			$engine->url . 'assets/map.js',
			array(),
			$ver,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		foreach ( $engine->products() as $product ) {
			add_shortcode(
				$product->shortcode_tag( 1 ),
				static function ( $atts = array() ) use ( $product ) {
					return self::shortcode( $product, 1 );
				}
			);
		}

		/**
		 * Fires after the default shortcodes are registered (premium adds
		 * [prefix-2], [prefix-3]...).
		 */
		do_action( 'wpmp_register_shortcodes' );

		add_action( 'wp_enqueue_scripts', array( self::class, 'maybe_enqueue_early' ) );
	}

	/**
	 * Shortcode handler.
	 *
	 * @param Product $product Product.
	 * @param int     $number  Instance number.
	 * @return string
	 */
	public static function shortcode( Product $product, $number ) {
		$post_id = Store::find( $product, $number, 1 === (int) $number );
		if ( ! $post_id ) {
			return '';
		}
		return self::render_instance( $product, $post_id );
	}

	/**
	 * Render an instance once per page (free) or with a unique DOM id
	 * per copy (premium multi-instance).
	 *
	 * @param Product $product Product.
	 * @param int     $post_id Instance post id.
	 * @return string
	 */
	public static function render_instance( Product $product, $post_id ) {
		$number = max( 1, Store::number( $post_id ) );
		$key    = $product->id . ':' . $number;
		$count  = isset( self::$rendered[ $key ] ) ? self::$rendered[ $key ] : 0;

		if ( $count > 0 && ! $product->has( 'multi_instance' ) ) {
			return '<!-- ' . esc_html( $product->name() ) . ': this map is already shown on this page. -->';
		}
		if ( $number > 1 && ! $product->has( 'multi_instance' ) ) {
			return '';
		}
		self::$rendered[ $key ] = $count + 1;

		$dom_id = $product->prefix . '-' . $number . ( $count > 0 ? '-' . ( $count + 1 ) : '' );
		self::enqueue( $product );
		return Renderer::render( $product, $post_id, array( 'dom_id' => $dom_id ) );
	}

	/**
	 * Enqueue the assets for a product.
	 *
	 * @param Product $product Product.
	 */
	public static function enqueue( Product $product ) {
		wp_enqueue_style( 'wpmp-map' );
		wp_enqueue_script( 'wpmp-map' );
		/**
		 * Enqueue extra (premium) assets for a product.
		 *
		 * @param Product $product Product.
		 */
		do_action( 'wpmp_enqueue', $product );
	}

	/**
	 * Load CSS in the head when the current post clearly contains a map,
	 * to avoid a flash of unstyled SVG.
	 */
	public static function maybe_enqueue_early() {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_post();
		if ( ! $post ) {
			return;
		}
		foreach ( Engine::instance()->products() as $product ) {
			// Exact shortcode match ([prefix], [prefix-2]...), so [wpmp-japan-map] does not match [wpmp-japan-map-ja].
			$tag = '/\[' . preg_quote( $product->prefix, '/' ) . '(?:-\d+)?[\s\]\/]/';
			if ( preg_match( $tag, $post->post_content ) || has_block( $product->block_name(), $post ) ) {
				self::enqueue( $product );
			}
		}
	}

	/**
	 * Reset the per-page counter (tests and REST previews).
	 */
	public static function reset() {
		self::$rendered = array();
	}
}
