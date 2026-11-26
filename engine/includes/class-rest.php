<?php
/**
 * REST API: draft saving, publish, discard, preview, export and import.
 * Every write checks the nonce (WP REST cookie auth), the capability and
 * the schema, and sanitizes every field.
 *
 * @package WPMP\Engine
 */

namespace WPMP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * REST routes under /wpmp/v1.
 */
class Rest {

	const NS = 'wpmp/v1';

	/**
	 * Capability needed to edit maps.
	 *
	 * @return string
	 */
	public static function capability() {
		/**
		 * Filter the capability needed to edit maps.
		 *
		 * @param string $cap Capability.
		 */
		return apply_filters( 'wpmp_capability', 'manage_options' );
	}

	/**
	 * Permission callback.
	 *
	 * @return bool
	 */
	public static function can_edit() {
		return current_user_can( self::capability() );
	}

	/**
	 * Register routes.
	 */
	public static function register() {
		$id   = '/maps/(?P<id>\d+)';
		$perm = array( self::class, 'can_edit' );
		$args = array(
			'id' => array(
				'validate_callback' => static function ( $v ) {
					return is_numeric( $v );
				},
			),
		);

		register_rest_route(
			self::NS,
			$id,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'get_map' ),
					'permission_callback' => $perm,
					'args'                => $args,
				),
			)
		);
		register_rest_route(
			self::NS,
			$id . '/draft',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( self::class, 'put_draft' ),
					'permission_callback' => $perm,
					'args'                => $args,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( self::class, 'delete_draft' ),
					'permission_callback' => $perm,
					'args'                => $args,
				),
			)
		);
		register_rest_route(
			self::NS,
			$id . '/areas/(?P<area>[A-Za-z0-9_\-]+)',
			array(
				'methods'             => 'PATCH',
				'callback'            => array( self::class, 'patch_area' ),
				'permission_callback' => $perm,
				'args'                => $args,
			)
		);
		register_rest_route(
			self::NS,
			$id . '/areas',
			array(
				'methods'             => 'PATCH',
				'callback'            => array( self::class, 'patch_areas' ),
				'permission_callback' => $perm,
				'args'                => $args,
			)
		);
		register_rest_route(
			self::NS,
			$id . '/publish',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'publish' ),
				'permission_callback' => $perm,
				'args'                => $args,
			)
		);
		register_rest_route(
			self::NS,
			$id . '/preview',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'preview' ),
				'permission_callback' => $perm,
				'args'                => $args,
			)
		);
		register_rest_route(
			self::NS,
			$id . '/export',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'export' ),
				'permission_callback' => $perm,
				'args'                => $args,
			)
		);
		register_rest_route(
			self::NS,
			$id . '/import',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'import' ),
				'permission_callback' => $perm,
				'args'                => $args,
			)
		);
		register_rest_route(
			self::NS,
			$id . '/import-csv',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'import_csv' ),
				'permission_callback' => $perm,
				'args'                => $args,
			)
		);

		/**
		 * Register extra (premium) routes.
		 *
		 * @param string $ns Namespace.
		 */
		register_rest_route(
			self::NS,
			'/products/(?P<product>[a-z0-9\\-]+)/settings',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'product_settings' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
			)
		);
		do_action( 'wpmp_rest_routes', self::NS );
	}

	/**
	 * Option that opts in to deleting all maps on uninstall.
	 *
	 * @param string $product_id Product id.
	 * @return string
	 */
	public static function delete_option_name( $product_id ) {
		return 'wpmp_' . $product_id . '_delete_data';
	}

	/**
	 * POST /products/{product}/settings { deleteData }.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function product_settings( $req ) {
		$product = Engine::instance()->product( (string) $req['product'] );
		if ( ! $product ) {
			return new \WP_Error( 'wpmp_not_found', __( 'Map plugin not found.', 'basic-interactive-world-map' ), array( 'status' => 404 ) );
		}
		$body = (array) $req->get_json_params();
		if ( array_key_exists( 'deleteData', $body ) ) {
			update_option( self::delete_option_name( $product->id ), empty( $body['deleteData'] ) ? '0' : '1', false );
		}
		return rest_ensure_response( array( 'deleteData' => '1' === get_option( self::delete_option_name( $product->id ), '0' ) ) );
	}

	/**
	 * Find the product that owns a map post.
	 *
	 * @param int $id Post id.
	 * @return Product|null
	 */
	public static function product_for( $id ) {
		$pid = get_post_meta( (int) $id, Store::META_PRODUCT, true );
		$p   = $pid ? Engine::instance()->product( $pid ) : null;
		return ( $p && Store::owns( (int) $id, $p ) ) ? $p : null;
	}

	/**
	 * Resolve request to product + id, or error.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return array|\WP_Error
	 */
	private static function target( $req ) {
		$id      = (int) $req['id'];
		$product = self::product_for( $id );
		if ( ! $product ) {
			return new \WP_Error( 'wpmp_not_found', __( 'Map not found.', 'basic-interactive-world-map' ), array( 'status' => 404 ) );
		}
		return array( $product, $id );
	}

	/**
	 * State payload for the editor.
	 *
	 * @param Product $product Product.
	 * @param int     $id      Post id.
	 * @return array
	 */
	public static function state( Product $product, $id ) {
		$draft = Store::draft( $id );
		$post  = get_post( $id );
		return array(
			'id'        => $id,
			'number'    => Store::number( $id ),
			'title'     => $post ? $post->post_title : '',
			'shortcode' => '[' . $product->shortcode_tag( Store::number( $id ) ) . ']',
			'published' => Store::published( $id ),
			'draft'     => $draft,
			'hasDraft'  => null !== $draft,
			'record'    => Schema::hydrate( null === $draft ? Store::published( $id ) : $draft, $product ),
		);
	}

	/**
	 * GET /maps/{id}.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_map( $req ) {
		$t = self::target( $req );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		return rest_ensure_response( self::state( $t[0], $t[1] ) );
	}

	/**
	 * PUT /maps/{id}/draft: whole record.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function put_draft( $req ) {
		$t = self::target( $req );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		list( $product, $id ) = $t;
		$body                 = $req->get_json_params();
		$record               = isset( $body['record'] ) ? $body['record'] : $body;
		$clean                = Schema::sanitize( $record, $product, Store::working( $id ) );
		Store::save_draft( $id, $clean );
		if ( isset( $body['title'] ) ) {
			Store::rename( $id, (string) $body['title'], $product->id );
		}
		if ( ! empty( $body['publish'] ) ) {
			Store::publish( $id );
		}
		return rest_ensure_response( self::state( $product, $id ) );
	}

	/**
	 * DELETE /maps/{id}/draft: discard changes.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function delete_draft( $req ) {
		$t = self::target( $req );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		Store::discard( $t[1] );
		return rest_ensure_response( self::state( $t[0], $t[1] ) );
	}

	/**
	 * PATCH /maps/{id}/areas/{area}: merge fields into one area of the draft.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function patch_area( $req ) {
		$t = self::target( $req );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		list( $product, $id ) = $t;
		$area                 = (string) $req['area'];
		if ( ! $product->pack()->has_area( $area ) ) {
			return new \WP_Error( 'wpmp_bad_area', __( 'Unknown area.', 'basic-interactive-world-map' ), array( 'status' => 400 ) );
		}
		return self::apply_area_changes( $product, $id, array( $area ), (array) $req->get_json_params() );
	}

	/**
	 * PATCH /maps/{id}/areas: bulk edit { ids: [], changes: {} }.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function patch_areas( $req ) {
		$t = self::target( $req );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		list( $product, $id ) = $t;
		$body                 = (array) $req->get_json_params();
		$ids                  = isset( $body['ids'] ) ? array_filter( array_map( 'strval', (array) $body['ids'] ), array( $product->pack(), 'has_area' ) ) : array();
		$changes              = isset( $body['changes'] ) ? (array) $body['changes'] : array();
		if ( ! $ids ) {
			return new \WP_Error( 'wpmp_bad_area', __( 'No valid areas given.', 'basic-interactive-world-map' ), array( 'status' => 400 ) );
		}
		return self::apply_area_changes( $product, $id, $ids, $changes );
	}

	/**
	 * Merge changes into areas of the draft and save.
	 *
	 * @param Product $product Product.
	 * @param int     $id      Post id.
	 * @param array   $ids     Area ids.
	 * @param array   $changes Field changes (null removes a field).
	 * @return \WP_REST_Response
	 */
	private static function apply_area_changes( Product $product, $id, array $ids, array $changes ) {
		$record = Store::working( $id );
		if ( ! isset( $record['areas'] ) || ! is_array( $record['areas'] ) ) {
			$record['areas'] = array();
		}
		foreach ( $ids as $area ) {
			$cur = isset( $record['areas'][ $area ] ) ? (array) $record['areas'][ $area ] : array();
			foreach ( $changes as $k => $v ) {
				if ( null === $v ) {
					unset( $cur[ $k ] );
				} else {
					$cur[ $k ] = $v;
				}
			}
			$record['areas'][ $area ] = $cur;
		}
		$clean = Schema::sanitize( $record, $product, Store::working( $id ) );
		Store::save_draft( $id, $clean );
		return rest_ensure_response( self::state( $product, $id ) );
	}

	/**
	 * POST /maps/{id}/publish.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function publish( $req ) {
		$t = self::target( $req );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		Store::publish( $t[1] );
		return rest_ensure_response( self::state( $t[0], $t[1] ) );
	}

	/**
	 * POST /maps/{id}/preview: render a record without saving.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function preview( $req ) {
		$t = self::target( $req );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		list( $product, $id ) = $t;
		$body                 = (array) $req->get_json_params();
		$record               = Schema::sanitize( isset( $body['record'] ) ? $body['record'] : array(), $product, Store::working( $id ) );
		$html                 = Renderer::render(
			$product,
			$id,
			array(
				'record' => $record,
				'dom_id' => 'wpmp-preview',
				'editor' => ! empty( $body['editor'] ),
			)
		);
		return rest_ensure_response( array( 'html' => $html ) );
	}

	/**
	 * GET /maps/{id}/export.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function export( $req ) {
		$t = self::target( $req );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		list( $product, $id ) = $t;
		$post = get_post( $id );
		return rest_ensure_response(
			array(
				'wpmpExport' => 1,
				'product'    => $product->id,
				'engine'     => WPMP_ENGINE_VERSION,
				'title'      => $post ? $post->post_title : '',
				'record'     => Store::working( $id ),
			)
		);
	}

	/**
	 * POST /maps/{id}/import: JSON export file -> draft.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function import( $req ) {
		$t = self::target( $req );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		list( $product, $id ) = $t;
		$body                 = (array) $req->get_json_params();
		$data                 = isset( $body['data'] ) ? $body['data'] : $body;
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		}
		if ( ! is_array( $data ) || empty( $data['wpmpExport'] ) || ! isset( $data['record'] ) ) {
			return new \WP_Error( 'wpmp_bad_import', __( 'This is not a map export file.', 'basic-interactive-world-map' ), array( 'status' => 400 ) );
		}
		$record = $data['record'];
		if ( isset( $record['pack'] ) && $record['pack'] !== $product->pack()->id() ) {
			return new \WP_Error( 'wpmp_bad_import', __( 'This export is for a different map.', 'basic-interactive-world-map' ), array( 'status' => 400 ) );
		}
		Store::save_draft( $id, Schema::sanitize( $record, $product, Store::working( $id ) ) );
		return rest_ensure_response( self::state( $product, $id ) );
	}

	/**
	 * POST /maps/{id}/import-csv { csv: "..." , kind: "areas"|"pins" }.
	 *
	 * A file that cannot be used (empty, the other kind, nothing matched) is a normal outcome,
	 * not a failed request: it comes back as 200 { csvError, code } so the browser console
	 * stays clean, and the editor shows the message.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function import_csv( $req ) {
		$result = self::import_csv_rows( $req );
		if ( is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'wpmp_bad_csv', 'wpmp_csv_kind', 'wpmp_csv_no_rows' ), true ) ) {
			return rest_ensure_response(
				array(
					'csvError' => $result->get_error_message(),
					'code'     => $result->get_error_code(),
				)
			);
		}
		return $result;
	}

	/**
	 * Apply a CSV file to the map's draft.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function import_csv_rows( $req ) {
		$t = self::target( $req );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		list( $product, $id ) = $t;
		$body                 = (array) $req->get_json_params();
		$kind                 = isset( $body['kind'] ) ? (string) $body['kind'] : 'areas';
		$rows                 = self::parse_csv( isset( $body['csv'] ) ? (string) $body['csv'] : '' );
		if ( ! $rows ) {
			return new \WP_Error( 'wpmp_bad_csv', __( 'The CSV file is empty or has only a header row.', 'basic-interactive-world-map' ), array( 'status' => 400 ) );
		}
		$nouns = (string) $product->meta( 'areaNounPlural', 'areas' );
		$record = Store::working( $id );
		$report = array(
			'updated' => 0,
			'skipped' => array(),
		);
		if ( 'areas' === $kind ) {
			// A pins file (x and y columns) in the areas import.
			if ( isset( $rows[0]['x'], $rows[0]['y'] ) ) {
				return new \WP_Error(
					'wpmp_csv_kind',
					/* translators: %s: area noun, plural (e.g. "states"). */
					sprintf( __( 'This looks like a pins CSV (it has x and y columns), not a CSV of %s. Import it in the Pins tab.', 'basic-interactive-world-map' ), $nouns ),
					array( 'status' => 400 )
				);
			}
			$by_name = array();
			foreach ( $product->pack()->areas() as $aid => $geo ) {
				$by_name[ strtolower( $geo['name'] ) ] = $aid;
				$by_name[ strtolower( $aid ) ]         = $aid;
			}
			/**
			 * CSV columns for areas: lower-case header => record key.
			 * Premium adds label, cssClass and others.
			 *
			 * @param array   $columns Columns.
			 * @param Product $product Product.
			 */
			$columns = apply_filters(
				'wpmp_csv_area_columns',
				array(
					'fill'       => 'fill',
					'color'      => 'fill',
					'colour'     => 'fill',
					'fillcolor'  => 'fill',
					'hover'      => 'hover',
					'hovercolor' => 'hover',
					'labelcolor' => 'labelColor',
					'labelhover' => 'labelHover',
					'tooltip'    => 'tooltip',
					'action'     => 'action',
					'url'        => 'url',
					'link'       => 'url',
					'target'     => 'target',
					'active'     => 'active',
					'hidden'     => 'hidden',
				),
				$product
			);
			// The area may be named by id, code, name, or the pack's noun ("state", "country").
			$noun    = strtolower( preg_replace( '/[\s_-]+/', '', (string) $product->meta( 'areaNoun', 'area' ) ) );
			$id_cols = array_unique( array( 'id', 'code', $noun, 'area', 'name' ) );
			foreach ( $rows as $i => $row ) {
				$key = '';
				foreach ( $id_cols as $c ) {
					if ( isset( $row[ $c ] ) && '' !== trim( $row[ $c ] ) ) {
						$key = $row[ $c ];
						break;
					}
				}
				$aid = isset( $by_name[ strtolower( trim( $key ) ) ] ) ? $by_name[ strtolower( trim( $key ) ) ] : '';
				if ( '' === $aid ) {
					$report['skipped'][] = $i + 2;
					continue;
				}
				$cur = isset( $record['areas'][ $aid ] ) ? (array) $record['areas'][ $aid ] : array();
				foreach ( $row as $col => $val ) {
					if ( '' === $val || ! isset( $columns[ $col ] ) ) {
						continue;
					}
					$field = $columns[ $col ];
					if ( 'active' === $field || 'hidden' === $field ) {
						$val = in_array( strtolower( $val ), array( '1', 'yes', 'true', 'on' ), true );
					}
					if ( 'tooltip' === $field && 'none' === strtolower( trim( $val ) ) ) {
						$val = ''; // No tooltip.
					}
					$cur[ $field ] = $val;
				}
				if ( isset( $row['target'] ) && '' !== $row['target'] ) {
					$cur['target'] = in_array( strtolower( $row['target'] ), array( 'new', 'blank', '_blank', 'yes' ), true ) ? '_blank' : '_self';
				}
				// Without an action column, a link means "open the link".
				if ( ! isset( $row['action'] ) && ! empty( $cur['url'] ) && empty( $cur['action'] ) ) {
					$cur['action'] = 'link';
				}
				$record['areas'][ $aid ] = $cur;
				/**
				 * Apply extra CSV cells of one area row (premium: region, popup).
				 *
				 * @param array   $record  Working record.
				 * @param string  $aid     Area ID.
				 * @param array   $row     Row (lower-case headers).
				 * @param Product $product Product.
				 */
				$record = apply_filters( 'wpmp_csv_area_row', $record, $aid, $row, $product );
				++$report['updated'];
			}
			if ( $report['skipped'] ) {
				/* translators: %s: area noun, singular (e.g. "state"). */
				$report['why'] = sprintf( __( 'no %s with that ID or name', 'basic-interactive-world-map' ), (string) $product->meta( 'areaNoun', 'area' ) );
			}
			if ( 0 === $report['updated'] ) {
				return new \WP_Error(
					'wpmp_csv_no_rows',
					/* translators: 1: number of rows, 2: area noun, plural. */
					sprintf( __( 'Nothing was imported: none of the %1$d rows names one of the %2$s on this map. The first column should hold the ID or the name (as exported by Export CSV).', 'basic-interactive-world-map' ), count( $rows ), $nouns ),
					array( 'status' => 400 )
				);
			}
		} else {
			/**
			 * Import other CSV kinds (premium: pins).
			 *
			 * @param array|null $result  { record, report } or null when unsupported.
			 * @param string     $kind    Kind.
			 * @param array      $rows    Rows.
			 * @param array      $record  Working record.
			 * @param Product    $product Product.
			 */
			$result = apply_filters( 'wpmp_import_csv', null, $kind, $rows, $record, $product );
			if ( null === $result ) {
				return new \WP_Error( 'wpmp_bad_csv', __( 'Unsupported CSV type.', 'basic-interactive-world-map' ), array( 'status' => 400 ) );
			}
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$record = $result['record'];
			$report = $result['report'];
		}
		Store::save_draft( $id, Schema::sanitize( $record, $product, Store::working( $id ) ) );
		$state           = self::state( $product, $id );
		$state['report'] = $report;
		return rest_ensure_response( $state );
	}

	/**
	 * Convert text to UTF-8 (iconv or mbstring, whichever exists).
	 *
	 * @param string $text Text.
	 * @param string $from Source encoding.
	 * @return string
	 */
	private static function to_utf8( $text, $from ) {
		if ( function_exists( 'iconv' ) ) {
			$out = iconv( $from, 'UTF-8//IGNORE', $text );
			if ( false !== $out ) {
				return $out;
			}
		}
		if ( function_exists( 'mb_convert_encoding' ) && 'Windows-1256' !== $from ) {
			return (string) mb_convert_encoding( $text, 'UTF-8', $from );
		}
		return (string) wp_check_invalid_utf8( $text, true );
	}

	/**
	 * Parse CSV text with a header row into associative rows.
	 *
	 * @param string $csv CSV text.
	 * @return array[]
	 */
	public static function parse_csv( $csv ) {
		$csv = (string) $csv;
		// UTF-16 (Excel "Unicode text"), with a BOM.
		$bom16 = substr( $csv, 0, 2 );
		if ( "\xFF\xFE" === $bom16 || "\xFE\xFF" === $bom16 ) {
			$csv = (string) self::to_utf8( substr( $csv, 2 ), "\xFF\xFE" === $bom16 ? 'UTF-16LE' : 'UTF-16BE' );
		}
		$csv = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $csv );
		// Other legacy files (the editor already sends UTF-8): Arabic Windows code page.
		if ( 1 !== preg_match( '//u', $csv ) ) {
			$csv = (string) self::to_utf8( $csv, 'Windows-1256' );
		}
		// Windows, Unix and old Mac (lone CR) line ends.
		$csv = trim( str_replace( array( "\r\n", "\r" ), "\n", $csv ) );
		if ( '' === $csv ) {
			return array();
		}
		$first = (string) strtok( $csv, "\n" );
		$sep   = ',';
		$most  = substr_count( $first, ',' );
		foreach ( array( ';', "\t" ) as $s ) {
			if ( substr_count( $first, $s ) > $most ) {
				$sep  = $s;
				$most = substr_count( $first, $s );
			}
		}
		// A memory stream lets fgetcsv() handle quoted cells with line breaks.
		$fh = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return array();
		}
		fwrite( $fh, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $fh );
		// No escape character: quotes inside cells are doubled, as Excel writes them.
		$header = fgetcsv( $fh, 0, $sep, '"', '' );
		if ( ! is_array( $header ) ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return array();
		}
		$header = array_map(
			static function ( $h ) {
				return strtolower( str_replace( array( ' ', '_', '-' ), '', trim( (string) $h ) ) );
			},
			$header
		);
		$rows   = array();
		$count  = 0;
		while ( $count < 5000 ) {
			$cells = fgetcsv( $fh, 0, $sep, '"', '' );
			if ( false === $cells ) {
				break;
			}
			if ( array( null ) === $cells || '' === trim( implode( '', $cells ) ) ) {
				continue;
			}
			$row = array();
			foreach ( $header as $i => $h ) {
				$row[ $h ] = isset( $cells[ $i ] ) ? trim( (string) $cells[ $i ] ) : '';
			}
			$rows[] = $row;
			++$count;
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $rows;
	}
}
