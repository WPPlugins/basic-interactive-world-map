<?php
/**
 * Store: map instances as posts of a private custom post type.
 *
 * Published record = post_content (JSON), so revisions and Tools > Export
 * work. Working draft = post meta.
 *
 * @package WPMP\Engine
 */

namespace WPMP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Map instance storage.
 */
class Store {

	const POST_TYPE    = 'wpmp_map';
	const META_PRODUCT = '_wpmp_product';
	const META_NUMBER  = '_wpmp_instance';
	const META_DRAFT   = '_wpmp_draft';

	/**
	 * Register the private post type.
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'               => 'Maps',
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => true,
				'supports'            => array( 'title', 'revisions' ),
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
			)
		);
	}

	/**
	 * Instances of a product, ordered by instance number.
	 *
	 * @param Product $product Product.
	 * @return array[] Each: id, number, title.
	 */
	public static function instances( Product $product ) {
		$cache_key = 'instances_' . $product->id;
		$found     = wp_cache_get( $cache_key, 'wpmp' );
		if ( is_array( $found ) ) {
			return $found;
		}
		$posts = get_posts(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'numberposts' => 200,
				'meta_key'    => self::META_PRODUCT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => $product->id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);
		$list  = array();
		foreach ( $posts as $post ) {
			$list[] = array(
				'id'     => (int) $post->ID,
				'number' => (int) get_post_meta( $post->ID, self::META_NUMBER, true ),
				'title'  => $post->post_title,
			);
		}
		usort(
			$list,
			static function ( $a, $b ) {
				return $a['number'] - $b['number'];
			}
		);
		wp_cache_set( $cache_key, $list, 'wpmp' );
		return $list;
	}

	/**
	 * Normalize only exact, formerly generated edition titles. Custom titles,
	 * including ones that merely contain an edition word, are left untouched.
	 * Run after post type registration, before editor or frontend reads.
	 */
	public static function migrate_titles() {
		foreach ( Engine::instance()->products() as $product ) {
			$option = 'wpmp_' . $product->id . '_editor_titles_v1';
			if ( get_option( $option, false ) ) {
				continue;
			}
			$base = $product->editor_name();
			$generated = array();
			foreach ( array( $base, 'Interactive ' . $base ) as $name ) {
				foreach ( array( 'Free', 'Premium', 'ORG' ) as $edition ) {
					foreach ( array( ' - ', ' – ', ' — ' ) as $separator ) {
						$generated[] = $name . $separator . $edition;
					}
				}
			}
			$ids = get_posts( array(
				'post_type' => self::POST_TYPE, 'post_status' => 'any',
				'numberposts' => -1, 'fields' => 'ids',
				'meta_key' => self::META_PRODUCT, 'meta_value' => $product->id,
			) );
			$ok = true;
			foreach ( $ids as $id ) {
				$post = get_post( $id );
				$title = $post ? html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
				if ( in_array( $title, $generated, true ) ) {
					if ( self::write_post( array( 'ID' => $id, 'post_title' => $base ) ) ) {
						wp_cache_delete( 'instances_' . $product->id, 'wpmp' );
						self::flush( $id );
					} else {
						$ok = false;
					}
				}
			}
			if ( $ok ) {
				update_option( $option, 1, false );
			}
		}
	}

	/**
	 * Post id of an instance number, creating instance 1 on demand.
	 *
	 * @param Product $product Product.
	 * @param int     $number  Instance number.
	 * @param bool    $create  Create when missing (only instance 1).
	 * @return int 0 when missing.
	 */
	public static function find( Product $product, $number = 1, $create = false ) {
		foreach ( self::instances( $product ) as $instance ) {
			if ( (int) $number === $instance['number'] ) {
				return $instance['id'];
			}
		}
		if ( $create && 1 === (int) $number ) {
			return self::create( $product, 1 );
		}
		return 0;
	}

	/**
	 * Create an instance with a default (empty, sparse) record.
	 *
	 * @param Product $product Product.
	 * @param int     $number  Instance number.
	 * @param string  $title   Title, or null for the editor name.
	 * @param array   $record  Initial record.
	 * @return int Post id.
	 */
	public static function create( Product $product, $number, $title = null, $record = array() ) {
		$record = $record ? $record : Schema::sanitize( array(), $product );
		$id     = self::write_post(
			array(
				'post_type'    => self::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => null === $title ? $product->editor_name() : $title,
				'post_content' => self::encode( $record ),
			)
		);
		if ( $id ) {
			update_post_meta( $id, self::META_PRODUCT, $product->id );
			update_post_meta( $id, self::META_NUMBER, (int) $number );
		}
		wp_cache_delete( 'instances_' . $product->id, 'wpmp' );
		return (int) $id;
	}

	/**
	 * Does this post belong to the product?
	 *
	 * @param int     $id      Post id.
	 * @param Product $product Product.
	 * @return bool
	 */
	public static function owns( $id, Product $product ) {
		$post = get_post( $id );
		return $post && self::POST_TYPE === $post->post_type && get_post_meta( $id, self::META_PRODUCT, true ) === $product->id;
	}

	/**
	 * Instance number of a post.
	 *
	 * @param int $id Post id.
	 * @return int
	 */
	public static function number( $id ) {
		return (int) get_post_meta( $id, self::META_NUMBER, true );
	}

	/**
	 * Published (live) record.
	 *
	 * @param int $id Post id.
	 * @return array
	 */
	public static function published( $id ) {
		$post = get_post( $id );
		if ( ! $post ) {
			return array();
		}
		$data = json_decode( $post->post_content, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Working draft, or null when there is none.
	 *
	 * @param int $id Post id.
	 * @return array|null
	 */
	public static function draft( $id ) {
		$raw = get_post_meta( $id, self::META_DRAFT, true );
		if ( ! $raw ) {
			return null;
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Draft if any, else the published record.
	 *
	 * @param int $id Post id.
	 * @return array
	 */
	public static function working( $id ) {
		$draft = self::draft( $id );
		return null === $draft ? self::published( $id ) : $draft;
	}

	/**
	 * Save the working draft (already sanitized).
	 *
	 * @param int   $id     Post id.
	 * @param array $record Record.
	 */
	public static function save_draft( $id, array $record ) {
		if ( self::encode( $record ) === self::encode( self::published( $id ) ) ) {
			delete_post_meta( $id, self::META_DRAFT );
			return;
		}
		update_post_meta( $id, self::META_DRAFT, wp_slash( self::encode( $record ) ) );
	}

	/**
	 * Copy the draft to the live record (creates a revision).
	 *
	 * @param int $id Post id.
	 * @return bool
	 */
	public static function publish( $id ) {
		$draft = self::draft( $id );
		if ( null === $draft ) {
			return true;
		}
		$ok = self::write_post(
			array(
				'ID'           => $id,
				'post_content' => self::encode( $draft ),
			)
		);
		if ( $ok ) {
			delete_post_meta( $id, self::META_DRAFT );
			self::flush( $id );
		}
		return (bool) $ok;
	}

	/**
	 * Replace the live record directly (used by imports when publishing).
	 *
	 * @param int   $id     Post id.
	 * @param array $record Record.
	 * @return bool
	 */
	public static function set_published( $id, array $record ) {
		$ok = self::write_post(
			array(
				'ID'           => $id,
				'post_content' => self::encode( $record ),
			)
		);
		self::flush( $id );
		return (bool) $ok;
	}

	/**
	 * Discard the draft.
	 *
	 * @param int $id Post id.
	 */
	public static function discard( $id ) {
		delete_post_meta( $id, self::META_DRAFT );
	}

	/**
	 * Delete an instance.
	 *
	 * @param int     $id      Post id.
	 * @param Product $product Product.
	 */
	public static function delete( $id, Product $product ) {
		wp_delete_post( $id, true );
		wp_cache_delete( 'instances_' . $product->id, 'wpmp' );
	}

	/**
	 * Update a post's title.
	 *
	 * @param int    $id    Post id.
	 * @param string $title Title.
	 * @param string $pid   Product id (cache).
	 */
	public static function rename( $id, $title, $pid ) {
		self::write_post(
			array(
				'ID'         => $id,
				'post_title' => $title,
			)
		);
		wp_cache_delete( 'instances_' . $pid, 'wpmp' );
	}

	/**
	 * Encode a record.
	 *
	 * @param array $record Record.
	 * @return string
	 */
	public static function encode( $record ) {
		return (string) wp_json_encode( $record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Write a post without kses touching the JSON (it is sanitized by
	 * Schema before it gets here).
	 *
	 * @param array $data Post data.
	 * @return int
	 */
	private static function write_post( array $data ) {
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}
		if ( isset( $data['post_content'] ) ) {
			$data['post_content'] = wp_slash( $data['post_content'] );
		}
		if ( isset( $data['post_title'] ) ) {
			$data['post_title'] = wp_slash( sanitize_text_field( $data['post_title'] ) );
		}
		$id = isset( $data['ID'] ) ? wp_update_post( $data ) : wp_insert_post( $data );
		if ( $kses ) {
			kses_init_filters();
		}
		return is_wp_error( $id ) ? 0 : (int) $id;
	}

	/**
	 * Flush render cache for an instance.
	 *
	 * @param int $id Post id.
	 */
	public static function flush( $id ) {
		wp_cache_delete( 'render_' . $id, 'wpmp' );
	}
}
