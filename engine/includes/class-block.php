<?php
/**
 * Gutenberg block (free): one dynamic block per map plugin.
 *
 * @package WPMP\Engine
 */

namespace WPMP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Block registration.
 */
class Block {

	/**
	 * Register blocks.
	 */
	public static function init() {
		$engine = Engine::instance();
		wp_register_script(
			'wpmp-block',
			$engine->url . 'assets/block.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render' ),
			WPMP_ENGINE_ASSET_VERSION,
			true
		);
		$blocks = array();
		foreach ( $engine->products() as $product ) {
			if ( ! $product->has( 'block' ) ) {
				continue;
			}
			register_block_type(
				$product->block_name(),
				array(
					'api_version'     => 3,
					'title'           => $product->editor_name(),
					'category'        => 'embed',
					'icon'            => 'location-alt',
					'editor_script'   => 'wpmp-block',
					'style_handles'   => array( 'wpmp-map' ),
					'attributes'      => array(
						'instance' => array(
							'type'    => 'number',
							'default' => 1,
						),
					),
					'supports'        => array(
						'html'  => false,
						'align' => array( 'wide', 'full' ),
					),
					'render_callback' => static function ( $attrs ) use ( $product ) {
						$n = isset( $attrs['instance'] ) ? max( 1, (int) $attrs['instance'] ) : 1;
						return Frontend::shortcode( $product, $product->has( 'multi_instance' ) ? $n : 1 );
					},
				)
			);
			$blocks[] = array(
				'name'      => $product->block_name(),
				'title'     => $product->editor_name(),
				'multi'     => $product->has( 'multi_instance' ),
				'editUrl'   => admin_url( 'admin.php?page=' . $product->admin_slug() ),
				'instances' => array(),
			);
		}
		if ( $blocks ) {
			add_action(
				'enqueue_block_editor_assets',
				static function () use ( $blocks ) {
					foreach ( $blocks as $i => $b ) {
						$product = Engine::instance()->product( self::product_id_from_block( $b['name'] ) );
						if ( $product && $b['multi'] ) {
							foreach ( Store::instances( $product ) as $inst ) {
								$blocks[ $i ]['instances'][] = array(
									'value' => $inst['number'],
									'label' => $inst['title'] . ' [' . $product->shortcode_tag( $inst['number'] ) . ']',
								);
							}
						}
					}
					wp_add_inline_script( 'wpmp-block', 'window.wpmpBlocks=' . Renderer::json( $blocks ) . ';', 'before' );
				}
			);
		}
	}

	/**
	 * Product id for a block name.
	 *
	 * @param string $name Block name.
	 * @return string
	 */
	private static function product_id_from_block( $name ) {
		foreach ( Engine::instance()->products() as $product ) {
			if ( $product->block_name() === $name ) {
				return $product->id;
			}
		}
		return '';
	}
}
