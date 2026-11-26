<?php
/**
 * Schema: defaults and sanitizing of a map record.
 *
 * @package WPMP\Engine
 */

namespace WPMP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Map record schema (free part; the premium module extends it by filter).
 */
class Schema {

	const VERSION = 1;

	/**
	 * Top-level keys the free engine understands. "maxWidth" is a retired
	 * key: listed so old stored values are dropped, never written.
	 *
	 * @var string[]
	 */
	const KEYS = array( 'v', 'pack', 'packVersion', 'defaults', 'layers', 'tooltip', 'mobileTap', 'credit', 'maxWidth', 'maxHeight', 'creditEdition', 'areas' );

	/**
	 * Area keys the free engine understands.
	 *
	 * @var string[]
	 */
	const AREA_KEYS = array( 'fill', 'hover', 'labelColor', 'labelHover', 'active', 'hidden', 'tooltip', 'tooltipRich', 'action', 'url', 'target' );

	/**
	 * Default record for a product. Sensible defaults so an untouched map
	 * looks good.
	 *
	 * @param Product $product Product.
	 * @return array
	 */
	public static function defaults( Product $product ) {
		$pack   = $product->pack();
		$colors = self::pack_colors( $product );
		$record = array(
			'v'           => self::VERSION,
			'pack'        => $pack->id(),
			'packVersion' => $pack->version(),
			'defaults'    => array(
				'fill'        => $colors['fill'],
				'hover'       => $colors['hover'],
				'border'      => $colors['border'],
				'borderWidth' => 1,
				'inactive'    => $colors['inactive'],
				'lakes'       => $colors['lakes'],
				'bg'          => '',
			),
			'layers'      => array(
				'lakes'    => true,
				'callouts' => true,
				'labels'   => true,
			),
			'tooltip'     => array(
				'bg'    => '#FFFFFF',
				'color' => '#1D2327',
			),
			'mobileTap'   => 'tooltip-then-action',
			'credit'      => false,
			'creditEdition' => $product->manifest['channel'],
			'maxHeight'   => 0,
			'areas'       => array(),
		);

		/**
		 * Filter the default map record.
		 *
		 * @param array   $record  Defaults.
		 * @param Product $product Product.
		 */
		return apply_filters( 'wpmp_record_defaults', $record, $product );
	}

	/**
	 * Default colors of the map pack. Label colors are not a map setting:
	 * labels use the pack colors unless a single area sets its own.
	 *
	 * @param Product $product Product.
	 * @return array
	 */
	public static function pack_colors( Product $product ) {
		return wp_parse_args(
			(array) $product->meta( 'defaults', array() ),
			array(
				'fill'       => '#E0F3FF',
				'hover'      => '#8FBEE8',
				'border'     => '#6B8B9E',
				'label'      => '#335577',
				'labelHover' => '#113E6B',
				'lakes'      => '#66CCFF',
				'inactive'   => '#EEEEEE',
			)
		);
	}

	/**
	 * Merge a stored sparse record over the defaults.
	 *
	 * @param array   $record  Stored record.
	 * @param Product $product Product.
	 * @return array
	 */
	public static function hydrate( $record, Product $product ) {
		$defaults = self::defaults( $product );
		if ( is_array( $record ) && $product->is_premium() && isset( $record['creditEdition'] ) && 'premium' !== $record['creditEdition'] ) {
			$record['credit'] = false;
			$record['creditEdition'] = 'premium';
		}
		if ( ! is_array( $record ) ) {
			return $defaults;
		}
		foreach ( $defaults as $key => $value ) {
			if ( ! array_key_exists( $key, $record ) ) {
				$record[ $key ] = $value;
			} elseif ( is_array( $value ) && 'areas' !== $key && self::is_assoc( $value ) && is_array( $record[ $key ] ) ) {
				$record[ $key ] = array_merge( $value, $record[ $key ] );
			}
		}
		return $record;
	}

	/**
	 * Is an array associative?
	 *
	 * @param array $arr Array.
	 * @return bool
	 */
	private static function is_assoc( $arr ) {
		return array() !== $arr && array_keys( $arr ) !== range( 0, count( $arr ) - 1 );
	}

	/**
	 * Sanitize a whole record. Unknown keys from the stored record are kept
	 * untouched (so data written by the premium plugin survives a downgrade),
	 * unknown keys in the input are dropped.
	 *
	 * @param mixed   $input    Raw input (decoded JSON).
	 * @param Product $product  Product.
	 * @param array   $existing Currently stored record.
	 * @return array
	 */
	public static function sanitize( $input, Product $product, $existing = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$existing = is_array( $existing ) ? $existing : array();
		$defaults = self::defaults( $product );
		$pack     = $product->pack();

		$clean = array(
			'v'           => self::VERSION,
			'pack'        => $pack->id(),
			'packVersion' => $pack->version(),
		);

		$in_defaults       = isset( $input['defaults'] ) && is_array( $input['defaults'] ) ? $input['defaults'] : array();
		$clean['defaults'] = array();
		foreach ( array( 'fill', 'hover', 'border', 'inactive', 'lakes', 'bg' ) as $key ) {
			$color                     = isset( $in_defaults[ $key ] ) ? self::color( $in_defaults[ $key ] ) : null;
			$clean['defaults'][ $key ] = null === $color ? $defaults['defaults'][ $key ] : $color;
		}
		$width                            = isset( $in_defaults['borderWidth'] ) ? (float) $in_defaults['borderWidth'] : 1;
		$clean['defaults']['borderWidth'] = max( 0, min( 5, round( $width, 2 ) ) );

		$in_layers       = isset( $input['layers'] ) && is_array( $input['layers'] ) ? $input['layers'] : array();
		$clean['layers'] = array();
		foreach ( array( 'lakes', 'callouts', 'labels' ) as $key ) {
			$clean['layers'][ $key ] = isset( $in_layers[ $key ] ) ? (bool) $in_layers[ $key ] : $defaults['layers'][ $key ];
		}

		$in_tip           = isset( $input['tooltip'] ) && is_array( $input['tooltip'] ) ? $input['tooltip'] : array();
		$clean['tooltip'] = array();
		foreach ( array( 'bg', 'color' ) as $key ) {
			$color                    = isset( $in_tip[ $key ] ) ? self::color( $in_tip[ $key ] ) : null;
			$clean['tooltip'][ $key ] = null === $color || '' === $color ? $defaults['tooltip'][ $key ] : $color;
		}

		$clean['mobileTap'] = isset( $input['mobileTap'] ) && 'action-first' === $input['mobileTap'] ? 'action-first' : 'tooltip-then-action';
		$clean['credit']    = 'always_on' === $product->credit_rule() ? true : ! empty( $input['credit'] );

		if ( $product->is_premium() && isset( $input['creditEdition'] ) && 'premium' !== $input['creditEdition'] ) {
			$clean['credit'] = false;
		}
		$clean['creditEdition'] = $product->manifest['channel'];
		$vb = $pack->view_box();
		$height = isset( $input['maxHeight'] ) && is_numeric( $input['maxHeight'] ) ? (int) $input['maxHeight'] : 0;
		$clean['maxHeight'] = $vb[3] > $vb[2] ? max( 0, min( 10000, $height ) ) : 0;

		$clean['areas'] = array();
		$in_areas       = isset( $input['areas'] ) && is_array( $input['areas'] ) ? $input['areas'] : array();
		$old_areas      = isset( $existing['areas'] ) && is_array( $existing['areas'] ) ? $existing['areas'] : array();
		$area_keys      = self::area_keys();
		foreach ( $in_areas as $id => $area ) {
			$id = (string) $id;
			if ( ! $pack->has_area( $id ) || ! is_array( $area ) ) {
				continue;
			}
			$old         = isset( $old_areas[ $id ] ) && is_array( $old_areas[ $id ] ) ? $old_areas[ $id ] : array();
			$clean_area  = self::sanitize_area( $area, $product );
			$clean_area += array_diff_key( $old, array_flip( $area_keys ) );
			if ( ! empty( $clean_area ) ) {
				$clean['areas'][ $id ] = $clean_area;
			}
		}
		// Areas only the premium plugin knew about keep their premium data.
		foreach ( $old_areas as $id => $old ) {
			if ( ! isset( $clean['areas'][ $id ] ) && is_array( $old ) && ! isset( $in_areas[ $id ] ) ) {
				$keep = array_diff_key( $old, array_flip( $area_keys ) );
				if ( $keep ) {
					$clean['areas'][ $id ] = $keep;
				}
			}
		}

		// 3.0.0 to 3.0.3 had "Show the name when a tooltip is empty"; maps
		// that turned it off keep their empty tooltips (explicit '').
		if ( self::legacy_no_name( $input ) || self::legacy_no_name( $existing ) ) {
			foreach ( array_keys( $pack->areas() ) as $id ) {
				if ( ! isset( $clean['areas'][ $id ]['tooltip'] ) && ! isset( $in_areas[ $id ]['tooltip'] ) ) {
					$clean['areas'][ $id ]['tooltip'] = '';
				}
			}
		}

		/**
		 * Sanitize extra (premium) parts of the record.
		 *
		 * @param array   $clean    Sanitized record so far.
		 * @param array   $input    Raw input.
		 * @param Product $product  Product.
		 * @param array   $existing Stored record.
		 */
		$clean = apply_filters( 'wpmp_sanitize_record', $clean, $input, $product, $existing );

		// Keep stored top-level data this build does not understand.
		$known = self::record_keys();
		foreach ( $existing as $key => $value ) {
			if ( ! in_array( $key, $known, true ) && ! array_key_exists( $key, $clean ) ) {
				$clean[ $key ] = $value;
			}
		}
		return $clean;
	}

	/**
	 * Top-level keys understood by this build.
	 *
	 * @return string[]
	 */
	public static function record_keys() {
		/**
		 * Filter the record keys this build sanitizes.
		 *
		 * @param string[] $keys Keys.
		 */
		return apply_filters( 'wpmp_record_keys', self::KEYS );
	}

	/**
	 * Area keys understood by this build.
	 *
	 * @return string[]
	 */
	public static function area_keys() {
		/**
		 * Filter the area keys this build sanitizes.
		 *
		 * @param string[] $keys Keys.
		 */
		return apply_filters( 'wpmp_area_keys', self::AREA_KEYS );
	}

	/**
	 * Allowed click actions.
	 *
	 * @param Product $product Product.
	 * @return string[]
	 */
	public static function actions( Product $product ) {
		/**
		 * Filter allowed area click actions.
		 *
		 * @param string[] $actions Actions.
		 * @param Product  $product Product.
		 */
		return apply_filters( 'wpmp_area_actions', array( 'none', 'link' ), $product );
	}

	/**
	 * Sanitize one area (sparse: only set values are kept).
	 *
	 * @param array   $area    Raw area.
	 * @param Product $product Product.
	 * @return array
	 */
	public static function sanitize_area( array $area, Product $product ) {
		$clean = array();
		foreach ( array( 'fill', 'hover', 'labelColor', 'labelHover' ) as $key ) {
			if ( isset( $area[ $key ] ) ) {
				$color = self::color( $area[ $key ] );
				if ( $color ) {
					$clean[ $key ] = $color;
				}
			}
		}
		if ( isset( $area['active'] ) && ! $area['active'] ) {
			$clean['active'] = false;
		}
		if ( ! empty( $area['hidden'] ) ) {
			$clean['hidden'] = true;
		}
		// Tooltip: a missing key means the default (the name in capitals),
		// an empty string means no tooltip. Free: one line of plain text;
		// premium: formatted text. "tooltipRich" is the 3.0 beta key.
		if ( array_key_exists( 'tooltip', $area ) || isset( $area['tooltipRich'] ) ) {
			$tip              = array_key_exists( 'tooltip', $area ) ? $area['tooltip'] : $area['tooltipRich'];
			$clean['tooltip'] = self::tooltip( $tip, $product );
		}
		if ( isset( $area['action'] ) && in_array( $area['action'], self::actions( $product ), true ) && 'none' !== $area['action'] ) {
			$clean['action'] = $area['action'];
		}
		if ( isset( $area['url'] ) ) {
			$url = self::url( $area['url'] );
			if ( '' !== $url ) {
				$clean['url'] = $url;
			}
		}
		if ( isset( $area['target'] ) && in_array( $area['target'], array( '_self', '_blank' ), true ) ) {
			$clean['target'] = $area['target'];
		}

		/**
		 * Sanitize extra (premium) area fields.
		 *
		 * @param array   $clean   Clean area.
		 * @param array   $area    Raw area.
		 * @param Product $product Product.
		 */
		return apply_filters( 'wpmp_sanitize_area', $clean, $area, $product );
	}

	/**
	 * Did a stored 3.0.0-3.0.3 record turn off "show the name when a tooltip
	 * is empty"?
	 *
	 * @param array $record Record.
	 * @return bool
	 */
	public static function legacy_no_name( $record ) {
		return is_array( $record ) && isset( $record['tooltip']['showName'] ) && false === $record['tooltip']['showName'];
	}

	/**
	 * Most characters in a free (plain text) tooltip.
	 */
	const TOOLTIP_MAX = 30;

	/**
	 * Default tooltip of an area or pin: its name in capitals.
	 *
	 * @param string $name Name.
	 * @return string Plain text.
	 */
	public static function default_tooltip( $name ) {
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( (string) $name, 'UTF-8' ) : strtoupper( (string) $name );
	}

	/**
	 * Sanitize a stored tooltip for this build: formatted text when the
	 * product has rich tooltips, one line of plain text otherwise.
	 *
	 * @param mixed   $tip     Raw tooltip.
	 * @param Product $product Product.
	 * @return string
	 */
	public static function tooltip( $tip, Product $product ) {
		return $product->has( 'tooltip_rich' ) ? self::rich_text( $tip ) : self::tooltip_plain( $tip );
	}

	/**
	 * Free tooltip: one line of plain text, at most TOOLTIP_MAX characters.
	 * Formatted text (from premium) is reduced to its text.
	 *
	 * @param mixed $text Text or HTML.
	 * @return string Plain text (not escaped).
	 */
	public static function tooltip_plain( $text ) {
		$text = (string) $text;
		if ( false !== strpos( $text, '<' ) ) {
			$text = wp_strip_all_tags( str_replace( array( '<br', '</p>', '</li>' ), array( ' <br', ' </p>', ' </li>' ), $text ) );
		}
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( $text ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::TOOLTIP_MAX, 'UTF-8' ) : substr( $text, 0, self::TOOLTIP_MAX );
	}

	/**
	 * Tooltip HTML of an area or pin, ready to print.
	 *
	 * @param array   $set     Stored settings (area or pin).
	 * @param string  $name    Name (for the default tooltip).
	 * @param array   $record  Record.
	 * @param Product $product Product.
	 * @return string HTML ('' for none).
	 */
	public static function tooltip_html( array $set, $name, array $record, Product $product ) {
		if ( array_key_exists( 'tooltip', $set ) ) {
			$tip = (string) $set['tooltip'];
		} elseif ( ! empty( $set['tooltipRich'] ) ) {
			$tip = self::rich_text( $set['tooltipRich'] );
		} elseif ( self::legacy_no_name( $record ) || '' === (string) $name ) {
			$tip = '';
		} else {
			return esc_html( self::default_tooltip( $name ) );
		}
		if ( '' === $tip ) {
			return '';
		}
		return $product->has( 'tooltip_rich' ) ? $tip : esc_html( self::tooltip_plain( $tip ) );
	}

	/**
	 * Rich tooltip HTML: bold, italic, underline, text color, lists, line
	 * breaks and small images (wp_kses allowlist; the only style kept is a
	 * text color, the only classes kept are alignleft / alignright /
	 * aligncenter / alignnone). Empty paragraphs count as empty.
	 *
	 * @param mixed $html HTML.
	 * @return string
	 */
	public static function rich_text( $html ) {
		$allowed = array(
			'strong' => array(),
			'em'     => array(),
			'u'      => array(),
			'br'     => array(),
			'p'      => array( 'class' => true ),
			'span'   => array( 'style' => true ),
			'ul'     => array(),
			'ol'     => array(),
			'li'     => array(),
			'img'    => array(
				'src'    => true,
				'alt'    => true,
				'width'  => true,
				'height' => true,
				'class'  => true,
			),
		);
		// Old content: <b>/<i> become <strong>/<em>.
		$html = preg_replace( array( '#<(/?)b(\s[^>]*)?>#i', '#<(/?)i(\s[^>]*)?>#i' ), array( '<$1strong>', '<$1em>' ), (string) $html );
		$html = trim( wp_kses( $html, $allowed ) );
		// Keep only "color: <color>" in style attributes.
		$html = preg_replace_callback(
			'/\sstyle=(["\'])(.*?)\1/i',
			static function ( $m ) {
				if ( preg_match( '/(?:^|;)\s*color\s*:\s*(#[0-9a-f]{3,8}|rgba?\([0-9.,\s%]+\)|[a-z]{3,20})\s*(?:;|$)/i', $m[2], $c ) ) {
					return ' style="color: ' . strtolower( $c[1] ) . ';"';
				}
				return '';
			},
			$html
		);
		// Keep only the alignment classes (image left / right / centered).
		$html = preg_replace_callback(
			'/\sclass=(["\'])(.*?)\1/i',
			static function ( $m ) {
				$keep = array_intersect( preg_split( '/\s+/', strtolower( trim( $m[2] ) ) ), array( 'alignleft', 'alignright', 'aligncenter', 'alignnone' ) );
				return $keep ? ' class="' . implode( ' ', array_unique( $keep ) ) . '"' : '';
			},
			$html
		);
		if ( strlen( $html ) > 5000 ) {
			$html = force_balance_tags( substr( $html, 0, 5000 ) );
		}
		if ( '' === trim( wp_strip_all_tags( $html ) ) && false === strpos( $html, '<img' ) ) {
			return '';
		}
		return $html;
	}

	/**
	 * Plain single-line text.
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	public static function plain_text( $text ) {
		$text = sanitize_text_field( (string) $text );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 300 ) : substr( $text, 0, 300 );
	}

	/**
	 * Sanitize a color: #rgb, #rrggbb, #rrggbbaa or "transparent".
	 *
	 * @param mixed $color Color.
	 * @return string|null Empty string for "use default", null for invalid.
	 */
	public static function color( $color ) {
		$color = strtolower( trim( (string) $color ) );
		if ( '' === $color ) {
			return '';
		}
		if ( 'transparent' === $color ) {
			return $color;
		}
		if ( preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/', $color ) ) {
			return strtoupper( $color );
		}
		return null;
	}

	/**
	 * Sanitize a link: http(s), mailto, tel, relative or #anchor.
	 *
	 * @param mixed $url URL.
	 * @return string
	 */
	public static function url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		if ( '#' === $url[0] ) {
			return '#' . preg_replace( '/[^A-Za-z0-9_\-:.]/', '', substr( $url, 1 ) );
		}
		return esc_url_raw( $url, array( 'http', 'https', 'mailto', 'tel' ) );
	}
}
