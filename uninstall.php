<?php
/**
 * Uninstall: keeps every map unless the owner opted in to deleting them.
 *
 * @package WPMP
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$wpmp_manifest = require __DIR__ . '/manifest.php';
// Another edition of this map (free or premium) shares the same maps: never delete them while it is installed.
foreach ( array( 'interactive-world-map-by-countries', 'world-countries-map' ) as $wpmp_sibling ) {
	if ( file_exists( WP_PLUGIN_DIR . '/' . $wpmp_sibling . '/' . $wpmp_sibling . '.php' ) ) {
		return;
	}
}
// Premium is replacing this free copy right now (class-editions.php): keep everything.
$wpmp_queue = get_option( 'wpmp_replace_free', array() );
if ( is_array( $wpmp_queue ) && isset( $wpmp_queue[ $wpmp_manifest['product'] ] ) ) {
	return;
}
if ( '1' !== get_option( 'wpmp_' . $wpmp_manifest['product'] . '_delete_data', '0' ) ) {
	return;
}
$wpmp_ids = get_posts(
	array(
		'post_type'   => 'wpmp_map',
		'post_status' => 'any',
		'numberposts' => -1,
		'fields'      => 'ids',
		'meta_key'    => '_wpmp_product', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'meta_value'  => $wpmp_manifest['product'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	)
);
foreach ( $wpmp_ids as $wpmp_id ) {
	wp_delete_post( $wpmp_id, true );
}
delete_option( 'wpmp_' . $wpmp_manifest['product'] . '_delete_data' );
