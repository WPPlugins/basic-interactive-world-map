<?php
/**
 * Engine: registry of map products and wiring of all services.
 *
 * @package WPMP\Engine
 */

namespace WPMP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Main engine singleton.
 */
final class Engine {

	/**
	 * Singleton.
	 *
	 * @var Engine|null
	 */
	private static $instance = null;

	/**
	 * Engine version that booted.
	 *
	 * @var string
	 */
	public $version = '';

	/**
	 * Engine base URL.
	 *
	 * @var string
	 */
	public $url = '';

	/**
	 * Registered products, keyed by product id.
	 *
	 * @var Product[]
	 */
	private $products = array();

	/**
	 * Products that stood down because a higher tier copy is active.
	 *
	 * @var array
	 */
	public $shadowed = array();

	/**
	 * Premium modules offered by premium plugins: version => file.
	 *
	 * @var array
	 */
	private $premium_modules = array();

	/**
	 * Get the singleton.
	 *
	 * @return Engine
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Boot the engine.
	 *
	 * @param string $version Version.
	 * @param string $file    Loader file.
	 */
	public function boot( $version, $file ) {
		$this->version = $version;
		$this->url     = plugin_dir_url( $file );

		$dir = WPMP_ENGINE_DIR . '/includes/';
		require_once $dir . 'class-product.php';
		require_once $dir . 'class-pack.php';
		require_once $dir . 'class-schema.php';
		require_once $dir . 'class-store.php';
		require_once $dir . 'class-renderer.php';
		require_once $dir . 'class-rest.php';
		require_once $dir . 'class-frontend.php';
		require_once $dir . 'class-admin.php';
		require_once $dir . 'class-block.php';
		require_once $dir . 'class-editions.php';

		/**
		 * Map plugins register their products here.
		 *
		 * @param Engine $engine The engine.
		 */
		do_action( 'wpmp_engine_loaded', $this );

		$this->load_premium_module();

		add_action( 'init', array( Store::class, 'register_post_type' ) );
		add_action( 'init', array( Store::class, 'migrate_titles' ) );
		add_action( 'init', array( Frontend::class, 'init' ) );
		add_action( 'init', array( Block::class, 'init' ) );
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_action( 'elementor/widgets/register', array( $this, 'register_elementor' ) );
		Editions::init();
		if ( is_admin() ) {
			Admin::init();
		}

		/**
		 * Fires after the engine and its products are ready.
		 *
		 * @param Engine $engine The engine.
		 */
		do_action( 'wpmp_engine_ready', $this );
	}

	/**
	 * Register a map product (one plugin = one product with one tier).
	 *
	 * @param array $args { file, manifest, pack_dir, premium_module }.
	 * @return Product|null
	 */
	public function register_product( array $args ) {
		$product = new Product( $args );
		$id      = $product->id;

		if ( isset( $this->products[ $id ] ) ) {
			$current = $this->products[ $id ];
			// A premium copy of the same map wins over a free copy.
			if ( $current->is_premium() || ! $product->is_premium() ) {
				$this->shadowed[] = $product;
				return null;
			}
			$this->shadowed[] = $current;
		}
		$this->products[ $id ] = $product;

		if ( ! empty( $args['premium_module'] ) && is_array( $args['premium_module'] ) ) {
			$module                                      = $args['premium_module'];
			$this->premium_modules[ $module['version'] ] = $module['file'];
		}
		return $product;
	}

	/**
	 * Load the newest premium module, if any premium plugin offered one.
	 * It is resolved separately from the engine, so a free plugin can never
	 * replace it.
	 */
	private function load_premium_module() {
		if ( empty( $this->premium_modules ) ) {
			return;
		}
		uksort( $this->premium_modules, 'version_compare' );
		$file = end( $this->premium_modules );
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}

	/**
	 * All active products.
	 *
	 * @return Product[]
	 */
	public function products() {
		return $this->products;
	}

	/**
	 * One product.
	 *
	 * @param string $id Product id.
	 * @return Product|null
	 */
	public function product( $id ) {
		return isset( $this->products[ $id ] ) ? $this->products[ $id ] : null;
	}

	/**
	 * Register the Elementor widget (free feature) for every product.
	 *
	 * @param object $widgets_manager Elementor widgets manager.
	 */
	public function register_elementor( $widgets_manager ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
			return;
		}
		require_once WPMP_ENGINE_DIR . '/includes/class-elementor-widget.php';
		foreach ( $this->products as $product ) {
			if ( $product->has( 'elementor' ) ) {
				$widgets_manager->register( new Elementor_Widget( array(), array( 'wpmp_product' => $product->id ) ) );
			}
		}
	}
}
