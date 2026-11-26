<?php
/**
 * Plugin Name:       World Map by Countries
 * Plugin URI:        https://www.wpmapplugins.com/interactive-world-map-by-countries-wordpress-plugin.html
 * Description:       Interactive, clickable world map of 204 countries. Colors, links and tooltips per country, with a visual editor, Gutenberg block and shortcode.
 * Version:           3.1.4
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            WP Map Plugins
 * Author URI:        https://www.wpmapplugins.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       basic-interactive-world-map
 *
 * @package WPMP
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/engine/wpmp-engine.php';

add_action(
	'wpmp_engine_loaded',
	static function ( $engine ) {
		$engine->register_product(
			array(
				'file'     => __FILE__,
				'manifest' => require __DIR__ . '/manifest.php',
				'pack_dir' => __DIR__ . '/pack',
			)
		);
	}
);
