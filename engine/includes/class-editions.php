<?php
/**
 * Editions: the premium plugin of a map is an upgrade that replaces the free
 * plugin of the same map, so the Plugins screen never lists both.
 *
 * Maps and settings belong to the map (product id), not to an edition: both
 * editions read and write the same wpmp_map posts and options, so nothing is
 * copied and nothing is lost when one edition is removed.
 *
 * 1. Activating premium switches the free copy off (premium main file) and
 *    queues it here (option wpmp_replace_free).
 * 2. On the next admin request an administrator makes, the queued free copy
 *    of either free edition is deleted with deactivate_plugins() and
 *    delete_plugins(). Its uninstall.php returns early because the premium
 *    plugin of the same map is installed, so no map data is removed. When
 *    WordPress cannot write to the plugins folder directly (FTP credentials
 *    needed), it is only
 *    deactivated and a notice links to the core Delete screen.
 * 3. Activating a free copy while premium of the same map is active switches
 *    it straight off again with a notice (no fatal error).
 *
 * @package WPMP\Engine
 */

namespace WPMP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Free to premium upgrade.
 */
final class Editions {

	/**
	 * Option: product id => free plugin files to replace.
	 */
	const QUEUE = 'wpmp_replace_free';

	/**
	 * Option: notices to show once.
	 */
	const NOTICES = 'wpmp_edition_notices';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( self::class, 'migrate_credit' ), 11 );
		add_action( 'activated_plugin', array( self::class, 'activated' ), 10, 1 );
		if ( is_admin() ) {
			add_action( 'admin_init', array( self::class, 'enforce' ), 1 );
			add_action( 'admin_init', array( self::class, 'replace' ), 1 );
			add_action( 'admin_notices', array( self::class, 'notices' ) );
			add_action( 'network_admin_notices', array( self::class, 'notices' ) );
		}
	}

	/**
	 * Free plugin files of a premium product: channel => plugin file.
	 *
	 * @param Product $product Premium product.
	 * @return array
	 */
	public static function free_files( Product $product ) {
		$files = array();
		$slugs = isset( $product->manifest['freeSlugs'] ) && is_array( $product->manifest['freeSlugs'] ) ? $product->manifest['freeSlugs'] : array();
		foreach ( $slugs as $channel => $slug ) {
			$slug = sanitize_key( $slug );
			if ( '' !== $slug ) {
				$files[ $channel ] = $slug . '/' . $slug . '.php';
			}
		}
		return $files;
	}

	/**
	 * Channel of an installed free copy of this map, read from its build
	 * manifest; '' when the file is not a free copy of this product.
	 *
	 * @param string $file       Plugin file (slug/slug.php).
	 * @param string $product_id Product id.
	 * @return string
	 */
	public static function free_channel( $file, $product_id ) {
		$dir = WP_PLUGIN_DIR . '/' . dirname( $file );
		if ( ! is_file( WP_PLUGIN_DIR . '/' . $file ) || ! is_file( $dir . '/manifest.php' ) ) {
			return '';
		}
		$manifest = include $dir . '/manifest.php';
		if ( ! is_array( $manifest ) || ! isset( $manifest['product'], $manifest['tier'], $manifest['channel'] ) ) {
			return '';
		}
		if ( $manifest['product'] !== $product_id || 'free' !== $manifest['tier'] ) {
			return '';
		}
		return (string) $manifest['channel'];
	}

	/**
	 * The active premium product that owns a free plugin file, if any.
	 *
	 * @param string $file Plugin file.
	 * @return Product|null
	 */
	private static function premium_for( $file ) {
		foreach ( Engine::instance()->products() as $product ) {
			if ( $product->is_premium() && in_array( $file, self::free_files( $product ), true ) ) {
				return $product;
			}
		}
		return null;
	}

	/**
	 * A free copy was activated while premium of the same map is active:
	 * switch it off again and say why.
	 *
	 * @param string $plugin Plugin file just activated.
	 */
	public static function activated( $plugin ) {
		$premium = self::premium_for( (string) $plugin );
		if ( ! $premium || ! is_plugin_active( plugin_basename( $premium->file ) ) ) {
			return;
		}
		$channel = self::free_channel( $plugin, $premium->id );
		if ( ! in_array( $channel, array( 'site', 'wporg' ), true ) ) {
			return;
		}
		deactivate_plugins( $plugin, true );
		self::add_notice( 'blocked', $premium, $plugin );
		// Core would say "Plugin activated." after the redirect.
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				return remove_query_arg( array( 'activate', 'activate-multi' ), $location );
			}
		);
	}

	/**
	 * A free site copy that became active without the activation hook (an
	 * uploaded zip replacing an active copy of the same folder, a database
	 * edit) is switched off on the next admin request while premium is active.
	 */
	public static function enforce() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		foreach ( Engine::instance()->products() as $premium ) {
			if ( ! $premium->is_premium() || ! is_plugin_active( plugin_basename( $premium->file ) ) ) {
				continue;
			}
			foreach ( self::free_files( $premium ) as $file ) {
				if ( ( is_plugin_active( $file ) || is_plugin_active_for_network( $file ) ) && in_array( self::free_channel( $file, $premium->id ), array( 'site', 'wporg' ), true ) ) {
					self::reset_credit( $premium );
					deactivate_plugins( $file, true, null );
					$queue = get_option( self::QUEUE, array() );
					$queue = is_array( $queue ) ? $queue : array();
					$queue[ $premium->id ][] = $file;
					update_option( self::QUEUE, $queue, false );
					self::add_notice( 'blocked', $premium, $file );
				}
			}
		}
	}

	/** Reset inherited free credit before either admin or front-end rendering. */
	public static function migrate_credit() {
		$queue = get_option( self::QUEUE, array() );
		foreach ( is_array( $queue ) ? $queue : array() as $id => $files ) {
			$product = Engine::instance()->product( (string) $id );
			if ( ! $product || ! $product->is_premium() ) {
				continue;
			}
			foreach ( array_intersect( (array) $files, self::free_files( $product ) ) as $file ) {
				if ( is_file( WP_PLUGIN_DIR . '/' . $file ) ) {
					self::reset_credit( $product );
					break;
				}
			}
		}
	}

	/**
	 * Shared records are not copied on upgrade. Reset only the inherited credit
	 * in both live and draft records; a premium user's later opt-in is retained.
	 */
	public static function reset_credit( Product $product ) {
		$ids = get_posts( array(
			'post_type' => Store::POST_TYPE, 'post_status' => 'any',
			'numberposts' => -1, 'fields' => 'ids',
			'meta_key' => Store::META_PRODUCT, 'meta_value' => $product->id,
		) );
		foreach ( $ids as $id ) {
			$live = Store::published( $id );
			$draft = Store::draft( $id );
			if ( ! isset( $live['creditEdition'] ) || 'premium' !== $live['creditEdition'] ) {
				$live['credit'] = false;
				$live['creditEdition'] = 'premium';
				Store::set_published( $id, $live );
			}
			if ( null !== $draft && ( ! isset( $draft['creditEdition'] ) || 'premium' !== $draft['creditEdition'] ) ) {
				$draft['credit'] = false;
				$draft['creditEdition'] = 'premium';
				Store::save_draft( $id, $draft );
			}
		}
	}

	/**
	 * Replace queued free copies (first admin request after premium was activated).
	 */
	public static function replace() {
		$queue = get_option( self::QUEUE, array() );
		if ( empty( $queue ) || ! is_array( $queue ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		foreach ( $queue as $product_id => $files ) {
			$premium = Engine::instance()->product( (string) $product_id );
			if ( ! $premium || ! $premium->is_premium() || ! is_plugin_active( plugin_basename( $premium->file ) ) ) {
				continue;
			}
			foreach ( array_intersect( (array) $files, self::free_files( $premium ) ) as $file ) {
				if ( ! is_file( WP_PLUGIN_DIR . '/' . $file ) ) {
					continue;
				}
				// '' = an older free build without a manifest (before 3.0): switched off, never deleted.
				$channel = self::free_channel( $file, $premium->id );
				if ( is_plugin_active( $file ) || is_plugin_active_for_network( $file ) ) {
					self::reset_credit( $premium );
					deactivate_plugins( $file, true, null );
				}
				if ( ! in_array( $channel, array( 'site', 'wporg' ), true ) ) {
					self::add_notice( 'kept-wporg', $premium, $file );
				} elseif ( self::delete( $file ) ) {
					self::add_notice( 'deleted', $premium, $file );
				} else {
					self::add_notice( 'kept', $premium, $file );
				}
			}
		}
		delete_option( self::QUEUE );
	}

	/**
	 * Delete one inactive free copy when WordPress can write to the plugins
	 * folder without asking for credentials.
	 *
	 * @param string $file Plugin file.
	 * @return bool
	 */
	private static function delete( $file ) {
		if ( ! current_user_can( 'delete_plugins' ) || 'direct' !== get_filesystem_method( array(), WP_PLUGIN_DIR ) ) {
			return false;
		}
		if ( is_plugin_active( $file ) || is_plugin_active_for_network( $file ) ) {
			return false;
		}
		ob_start();
		$result = delete_plugins( array( $file ) );
		ob_end_clean();
		return true === $result && ! file_exists( WP_PLUGIN_DIR . '/' . $file );
	}

	/**
	 * Queue a notice.
	 *
	 * @param string  $type    deleted | kept | kept-wporg | blocked.
	 * @param Product $premium Premium product.
	 * @param string  $file    Free plugin file.
	 */
	private static function add_notice( $type, Product $premium, $file ) {
		$notices   = get_option( self::NOTICES, array() );
		$notices   = is_array( $notices ) ? $notices : array();
		$data      = function_exists( 'get_plugin_data' ) && is_file( WP_PLUGIN_DIR . '/' . $file ) ? get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false ) : array();
		$notices[] = array(
			'type'    => $type,
			'premium' => $premium->name(),
			'free'    => ! empty( $data['Name'] ) ? $data['Name'] : dirname( $file ),
			'file'    => $file,
		);
		update_option( self::NOTICES, array_slice( $notices, -5 ), false );
	}

	/**
	 * Show queued notices once, to someone who manages plugins.
	 */
	public static function notices() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$notices = get_option( self::NOTICES, array() );
		if ( empty( $notices ) || ! is_array( $notices ) ) {
			return;
		}
		delete_option( self::NOTICES );
		foreach ( $notices as $n ) {
			$link = '';
			if ( 'deleted' !== $n['type'] && current_user_can( 'delete_plugins' ) && is_file( WP_PLUGIN_DIR . '/' . $n['file'] ) ) {
				$url  = wp_nonce_url( self_admin_url( 'plugins.php?action=delete-selected&checked[]=' . rawurlencode( $n['file'] ) . '&plugin_status=all' ), 'bulk-plugins' );
				$link = ' <a class="wpmp-remove-free" href="' . esc_url( $url ) . '">' . esc_html__( 'Remove the free plugin', 'basic-interactive-world-map' ) . '</a>';
			}
			switch ( $n['type'] ) {
				case 'deleted':
					/* translators: 1: premium plugin name, 2: free plugin name. */
					$text = __( '%1$s replaced the free version (%2$s). Your maps and settings were kept.', 'basic-interactive-world-map' );
					break;
				case 'kept':
					/* translators: 1: premium plugin name, 2: free plugin name. */
					$text = __( '%1$s replaced the free version (%2$s) and switched it off. Your maps and settings were kept. WordPress could not delete the free plugin automatically, so you can remove it now.', 'basic-interactive-world-map' );
					break;
				case 'kept-wporg':
					/* translators: 1: premium plugin name, 2: free plugin name. */
					$text = __( '%1$s replaced the free version (%2$s) and switched it off. Your maps and settings were kept. You no longer need the free plugin and can remove it.', 'basic-interactive-world-map' );
					break;
				default:
					/* translators: 1: premium plugin name, 2: free plugin name. */
					$text = __( '%2$s was not activated because %1$s is active. Premium already includes everything in the free version and uses the same maps and settings.', 'basic-interactive-world-map' );
			}
			printf(
				'<div class="notice notice-%1$s is-dismissible wpmp-edition-notice" data-type="%2$s"><p>%3$s%4$s</p></div>',
				'blocked' === $n['type'] ? 'warning' : 'success',
				esc_attr( $n['type'] ),
				esc_html( sprintf( $text, $n['premium'], $n['free'] ) ),
				$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url() and esc_html__() above.
			);
		}
	}
}
