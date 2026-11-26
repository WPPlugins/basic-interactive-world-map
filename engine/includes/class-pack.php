<?php
/**
 * Pack: geometry (map.json) and meta (pack.json) of one map.
 *
 * @package WPMP\Engine
 */

namespace WPMP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * A map data pack.
 */
class Pack {

	/**
	 * Geometry.
	 *
	 * @var array
	 */
	public $map = array();

	/**
	 * Pack meta.
	 *
	 * @var array
	 */
	public $meta = array();

	/**
	 * Areas keyed by id.
	 *
	 * @var array
	 */
	private $areas = array();

	/**
	 * Constructor.
	 *
	 * @param string $dir Pack directory.
	 */
	public function __construct( $dir ) {
		$this->map  = self::read_json( $dir . '/map.json' );
		$this->meta = self::read_json( $dir . '/pack.json' );
		if ( ! empty( $this->map['areas'] ) ) {
			foreach ( $this->map['areas'] as $area ) {
				$this->areas[ $area['id'] ] = $area;
			}
		}
	}

	/**
	 * Read a local JSON file.
	 *
	 * @param string $file File.
	 * @return array
	 */
	private static function read_json( $file ) {
		if ( ! is_readable( $file ) ) {
			return array();
		}
		// Local file inside the plugin; no remote request.
		$raw  = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$data = json_decode( (string) $raw, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * All areas keyed by id.
	 *
	 * @return array
	 */
	public function areas() {
		return $this->areas;
	}

	/**
	 * Is this a known area id?
	 *
	 * @param string $id Area id.
	 * @return bool
	 */
	public function has_area( $id ) {
		return isset( $this->areas[ $id ] );
	}

	/**
	 * The viewBox as four numbers.
	 *
	 * @return array
	 */
	public function view_box() {
		return isset( $this->map['viewBox'] ) ? $this->map['viewBox'] : array( 0, 0, 100, 100 );
	}

	/**
	 * Pack id.
	 *
	 * @return string
	 */
	public function id() {
		return isset( $this->map['id'] ) ? $this->map['id'] : '';
	}

	/**
	 * Pack version.
	 *
	 * @return string
	 */
	public function version() {
		return isset( $this->map['version'] ) ? $this->map['version'] : '0';
	}

	/**
	 * Decorative layer paths.
	 *
	 * @param string $layer Layer name.
	 * @return array
	 */
	public function layer( $layer ) {
		return isset( $this->map['layers'][ $layer ] ) ? (array) $this->map['layers'][ $layer ] : array();
	}

	/**
	 * Do any areas have callout tiles?
	 *
	 * @return bool
	 */
	public function has_callouts() {
		foreach ( $this->areas as $area ) {
			if ( ! empty( $area['callout'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Does the map keep the label sizes of its source file (labels of
	 * different sizes, such as large and small countries)? The converter
	 * writes "labelSizes": "file" for --keep-label-sizes. On such maps a
	 * custom label size scales every label in proportion instead of giving
	 * them all one size.
	 *
	 * @return bool
	 */
	public function keeps_label_sizes() {
		return isset( $this->map['labelSizes'] ) && 'file' === $this->map['labelSizes'];
	}

	/**
	 * The map's base label size: the most common size of its (non-callout)
	 * labels. A custom label size of N scales every label by N / base.
	 *
	 * @return float
	 */
	public function label_base() {
		if ( ! empty( $this->map['labelBase'] ) ) {
			return (float) $this->map['labelBase'];
		}
		$count = array();
		foreach ( $this->areas as $area ) {
			if ( isset( $area['label']['size'] ) ) {
				$k           = (string) (float) $area['label']['size'];
				$count[ $k ] = isset( $count[ $k ] ) ? $count[ $k ] + 1 : 1;
			}
		}
		if ( ! $count ) {
			return 14.0;
		}
		arsort( $count );
		return (float) key( $count );
	}
}
