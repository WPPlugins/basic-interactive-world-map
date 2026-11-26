<?php
/**
 * WP Map Engine loader.
 *
 * Every map plugin bundles a copy of the engine and includes this file. Each
 * copy registers its version; on plugins_loaded the newest registered copy
 * boots once (the Action Scheduler pattern), so several map plugins can run
 * side by side on one site.
 *
 * When two copies carry the same version, the copy bundled in a premium
 * plugin wins, then the copy registered last.
 *
 * Version numbers are set in config/versions.json; tools/build.js writes
 * them into the register call at the bottom of this file, together with a
 * short hash of the shipped asset files. The hash is only appended to the
 * asset URLs (?ver=1.1.0-1a2b3c4d) so browsers, caching plugins and CDNs
 * always load the files of the installed copy; it is never shown.
 *
 * @package WPMP\Engine
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wpmp_engine_register' ) ) {

	/**
	 * Register one bundled copy of the engine.
	 *
	 * @param string $version Engine version (semver).
	 * @param string $file    Absolute path of this loader file.
	 * @param string $key     Asset hash written by the build ('dev' in a source checkout).
	 */
	function wpmp_engine_register( $version, $file, $key = 'dev' ) {
		global $wpmp_engine_registry;
		if ( ! is_array( $wpmp_engine_registry ) ) {
			$wpmp_engine_registry = array();
		}
		$wpmp_engine_registry[] = array(
			'version' => (string) $version,
			'file'    => $file,
			'key'     => (string) $key,
			'premium' => file_exists( dirname( dirname( $file ) ) . '/premium/premium.php' ),
			'order'   => count( $wpmp_engine_registry ),
		);
	}

	/**
	 * Pick the copy to boot: newest version, then a premium plugin's copy,
	 * then the copy registered last.
	 *
	 * @param array $registry Registered copies.
	 * @return array
	 */
	function wpmp_engine_pick( array $registry ) {
		usort(
			$registry,
			static function ( $a, $b ) {
				$cmp = version_compare( $a['version'], $b['version'] );
				if ( 0 !== $cmp ) {
					return $cmp;
				}
				if ( $a['premium'] !== $b['premium'] ) {
					return $a['premium'] ? 1 : -1;
				}
				return $a['order'] - $b['order'];
			}
		);
		return end( $registry );
	}

	/**
	 * Asset version of one engine copy: version plus the asset hash of a
	 * release build, or a timestamp of the asset files in a source checkout.
	 *
	 * @param array $copy Registered copy.
	 * @return string
	 */
	function wpmp_engine_asset_version( array $copy ) {
		$key = isset( $copy['key'] ) ? (string) $copy['key'] : '';
		if ( '' === $key || 'dev' === $key ) {
			$times = array( 0 );
			$dir   = dirname( $copy['file'] );
			foreach ( array_merge( (array) glob( $dir . '/assets/*.js' ), (array) glob( $dir . '/assets/*.css' ) ) as $asset ) {
				$times[] = (int) filemtime( $asset );
			}
			$key = 'dev' . max( $times );
		}
		return $copy['version'] . '-' . $key;
	}

	/**
	 * Boot the chosen engine copy, once.
	 */
	function wpmp_engine_boot() {
		global $wpmp_engine_registry;
		if ( defined( 'WPMP_ENGINE_VERSION' ) || empty( $wpmp_engine_registry ) ) {
			return;
		}
		$copy = wpmp_engine_pick( $wpmp_engine_registry );
		define( 'WPMP_ENGINE_VERSION', $copy['version'] );
		define( 'WPMP_ENGINE_DIR', dirname( $copy['file'] ) );
		define( 'WPMP_ENGINE_ASSET_VERSION', wpmp_engine_asset_version( $copy ) );
		require_once WPMP_ENGINE_DIR . '/includes/class-engine.php';
		\WPMP\Engine\Engine::instance()->boot( $copy['version'], $copy['file'] );
	}
	add_action( 'plugins_loaded', 'wpmp_engine_boot', 1 );
}

// Version and asset hash: written by tools/build.js from config/versions.json.
wpmp_engine_register( '1.2.7', __FILE__, 'b30160fb' );
