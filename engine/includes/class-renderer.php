<?php
/**
 * Renderer: server-side SVG with colors, links and ARIA, so the map looks
 * right and links work without JavaScript.
 *
 * @package WPMP\Engine
 */

namespace WPMP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Map renderer.
 */
class Renderer {

	/**
	 * Render a map instance.
	 *
	 * @param Product $product Product.
	 * @param int     $post_id Instance post id.
	 * @param array   $opts    { record?: array (preview), dom_id?: string, editor?: bool }.
	 * @return string HTML.
	 */
	public static function render( Product $product, $post_id, array $opts = array() ) {
		$opts   = wp_parse_args(
			$opts,
			array(
				'record' => null,
				'dom_id' => $product->prefix . '-' . max( 1, Store::number( $post_id ) ),
				'editor' => false,
			)
		);
		$stored = null === $opts['record'] ? Store::published( $post_id ) : $opts['record'];
		$record = Schema::hydrate( $stored, $product );

		$cache_key = 'render_' . $post_id;
		$hash      = md5( Store::encode( $record ) . $opts['dom_id'] . ( $opts['editor'] ? 'e' : '' ) . WPMP_ENGINE_ASSET_VERSION . $product->version . $product->pack()->version() );
		$cached    = null === $opts['record'] ? wp_cache_get( $cache_key, 'wpmp' ) : false;
		if ( is_array( $cached ) && $cached['hash'] === $hash ) {
			return $cached['html'];
		}

		$html = self::build( $product, $post_id, $record, $opts );
		if ( null === $opts['record'] ) {
			wp_cache_set(
				$cache_key,
				array(
					'hash' => $hash,
					'html' => $html,
				),
				'wpmp'
			);
		}
		return $html;
	}

	/**
	 * Resolve the effective settings of every visible area.
	 *
	 * @param Product $product Product.
	 * @param array   $record  Hydrated record.
	 * @return array
	 */
	public static function resolve_areas( Product $product, array $record ) {
		$out = array();
		foreach ( $product->pack()->areas() as $id => $geo ) {
			$set = isset( $record['areas'][ $id ] ) && is_array( $record['areas'][ $id ] ) ? $record['areas'][ $id ] : array();
			$res = array(
				'id'      => $id,
				'name'    => $geo['name'],
				'fill'    => ! empty( $set['fill'] ) ? $set['fill'] : '',
				'hover'   => ! empty( $set['hover'] ) ? $set['hover'] : '',
				'active'  => ! isset( $set['active'] ) || false !== $set['active'],
				'hidden'  => ! empty( $set['hidden'] ),
				'tooltip' => Schema::tooltip_html( $set, $geo['name'], $record, $product ),
				'action'  => isset( $set['action'] ) ? $set['action'] : 'none',
				'url'     => isset( $set['url'] ) ? $set['url'] : '',
				'target'  => isset( $set['target'] ) && '_blank' === $set['target'] ? '_blank' : '_self',
				'classes' => array(),
				'label'   => isset( $geo['label'] ) && '' === $geo['label'] ? '' : ( isset( $geo['label']['text'] ) && '' !== $geo['label']['text'] ? (string) $geo['label']['text'] : $id ),
				'lc'      => ! empty( $set['labelColor'] ) ? $set['labelColor'] : '',
				'lh'      => ! empty( $set['labelHover'] ) ? $set['labelHover'] : '',
			);

			/**
			 * Filter one resolved area (premium adds groups, CSS classes,
			 * label text, popups and rich tooltips).
			 *
			 * @param array   $res     Resolved area.
			 * @param array   $set     Stored area settings.
			 * @param array   $record  Record.
			 * @param Product $product Product.
			 */
			$res = apply_filters( 'wpmp_resolve_area', $res, $set, $record, $product );

			if ( ! in_array( $res['action'], Schema::actions( $product ), true ) ) {
				$res['action'] = 'none';
			}
			if ( 'link' === $res['action'] && '' === $res['url'] ) {
				$res['action'] = 'none';
			}
			if ( ! $res['active'] ) {
				$res['action']  = 'none';
				$res['tooltip'] = '';
			}
			$out[ $id ] = $res;
		}
		return $out;
	}

	/**
	 * Build the HTML.
	 *
	 * @param Product $product Product.
	 * @param int     $post_id Post id.
	 * @param array   $record  Hydrated record.
	 * @param array   $opts    Options.
	 * @return string
	 */
	private static function build( Product $product, $post_id, array $record, array $opts ) {
		$pack   = $product->pack();
		$dom_id = sanitize_html_class( $opts['dom_id'] );
		$vb     = $pack->view_box();
		$d      = $record['defaults'];
		$areas  = self::resolve_areas( $product, $record );
		$ctx    = array(
			'product' => $product,
			'post_id' => $post_id,
			'record'  => $record,
			'dom_id'  => $dom_id,
			'areas'   => $areas,
			'editor'  => $opts['editor'],
		);

		$pcolors = Schema::pack_colors( $product );
		$style   = sprintf(
			'--wpmp-fill:%1$s;--wpmp-hover:%2$s;--wpmp-border:%3$s;--wpmp-border-width:%4$s;--wpmp-inactive:%5$s;--wpmp-label:%6$s;--wpmp-label-hover:%7$s;--wpmp-lakes:%8$s;--wpmp-tip-bg:%9$s;--wpmp-tip-color:%10$s;--wpmp-ratio:%11$s;',
			$d['fill'],
			$d['hover'],
			$d['border'],
			(float) $d['borderWidth'],
			$d['inactive'],
			$pcolors['label'],
			$pcolors['labelHover'],
			$d['lakes'],
			$record['tooltip']['bg'],
			$record['tooltip']['color'],
			(float) $vb[2] . ' / ' . (float) $vb[3]
		);
		// Shrink the SVG viewport itself, not only its contents: zoom/pan coordinates
		// remain accurate and the full-width outer stage stays centered/letterboxed.
		if ( $vb[3] > $vb[2] && ! empty( $record['maxHeight'] ) ) {
			$height = max( 0, min( 10000, (int) $record['maxHeight'] ) );
			$style .= '--wpmp-graphic-width:' . round( $height * $vb[2] / $vb[3], 4 ) . 'px;';
		}
		if ( '' !== $d['bg'] ) {
			$style .= 'background:' . $d['bg'] . ';';
		}
		/**
		 * Filter the wrapper inline style (CSS custom properties).
		 *
		 * @param string $style Style.
		 * @param array  $record Record.
		 * @param Product $product Product.
		 */
		$style = apply_filters( 'wpmp_wrapper_style', $style, $record, $product );

		$classes = array( 'wpmp-map', 'wpmp-map--' . $pack->id(), $product->prefix );
		if ( $opts['editor'] ) {
			$classes[] = 'wpmp-map--editor';
		}
		/**
		 * Filter wrapper classes.
		 *
		 * @param string[] $classes Classes.
		 * @param array    $ctx     Render context.
		 */
		$classes = apply_filters( 'wpmp_wrapper_classes', $classes, $ctx );

		$post  = get_post( $post_id );
		$title = $post ? $post->post_title : '';
		$title = '' === $title ? $product->editor_name() : $title;

		$layers = array();

		// Areas layer.
		$out = '';
		foreach ( $areas as $id => $area ) {
			$geo = $pack->areas()[ $id ];
			if ( $area['hidden'] || empty( $geo['d'] ) ) {
				continue;
			}
			$out .= self::area_element( $area, $geo['d'], 'wpmp-area', $ctx, false );
		}
		$layers['areas'] = '<g class="wpmp-areas">' . $out . '</g>';

		// Lakes (decoration, non-interactive).
		if ( $record['layers']['lakes'] && $pack->layer( 'lakes' ) ) {
			$out = '';
			foreach ( $pack->layer( 'lakes' ) as $path ) {
				$out .= '<path d="' . esc_attr( $path ) . '"/>';
			}
			$layers['lakes'] = '<g class="wpmp-lakes" aria-hidden="true">' . $out . '</g>';
		}

		/**
		 * Filter the scale of the area labels (not the callout labels, which
		 * must fit their tiles). Premium: a custom label size on a map that
		 * keeps per-label sizes scales them all in proportion.
		 *
		 * @param float $scale Scale (1 = the sizes in the map file).
		 * @param array $ctx   Render context.
		 */
		$scale = $record['layers']['labels'] ? (float) apply_filters( 'wpmp_label_scale', 1.0, $ctx ) : 1.0;
		$scale = $scale > 0 ? $scale : 1.0;

		// Decor (decoration, non-interactive): the map's lines and frames (such
		// as an inset frame) and the leader lines from labels drawn away from
		// their area. Drawn in the border color under the tiles and labels.
		/**
		 * Filter how much larger than in the map file the labels are drawn, for
		 * the start of their leader lines (premium: a custom label size).
		 *
		 * @param float $scale Scale (1 = the sizes in the map file).
		 * @param array $ctx   Render context.
		 */
		$lead = $record['layers']['labels'] ? (float) apply_filters( 'wpmp_leader_scale', $scale, $ctx ) : 1.0;
		$out  = self::decor( $pack, $areas, $record['layers']['labels'], $lead > 0 ? $lead : 1.0 );
		if ( '' !== $out ) {
			$layers['decor'] = '<g class="wpmp-decor" aria-hidden="true">' . $out . '</g>';
		}

		// Callout tiles behave exactly like their area. Hidden = not rendered.
		$labels = '';
		if ( $record['layers']['callouts'] ) {
			$out = '';
			foreach ( $areas as $id => $area ) {
				$geo = $pack->areas()[ $id ];
				if ( $area['hidden'] || empty( $geo['callout'] ) ) {
					continue;
				}
				$out .= self::area_element( $area, $geo['callout']['d'], 'wpmp-area wpmp-callout', $ctx, true );
				if ( '' !== $area['label'] ) {
					$labels .= self::label( $area, $geo['callout']['label'], 'wpmp-label wpmp-label--callout' );
				}
			}
			$layers['callouts'] = '<g class="wpmp-callouts">' . $out . '</g>';
		}

		// Labels.
		if ( $record['layers']['labels'] ) {
			foreach ( $areas as $id => $area ) {
				$geo = $pack->areas()[ $id ];
				// '' label (premium custom empty) hides the text; the area stays.
				if ( $area['hidden'] || '' === $area['label'] || empty( $geo['label'] ) || empty( $geo['d'] ) ) {
					continue;
				}
				$labels .= self::label( $area, $geo['label'], 'wpmp-label', $scale );
			}
		}
		if ( '' !== $labels ) {
			$layers['labels'] = '<g class="wpmp-labels" aria-hidden="true">' . $labels . '</g>';
		}

		/**
		 * Filter SVG layers (premium adds pins, defs).
		 *
		 * @param string[] $layers Layer markup keyed by layer name.
		 * @param array    $ctx    Render context.
		 */
		$layers = apply_filters( 'wpmp_svg_layers', $layers, $ctx );

		$svg = sprintf(
			'<svg class="wpmp-svg" xmlns="http://www.w3.org/2000/svg" viewBox="%1$s" role="group" aria-label="%2$s" preserveAspectRatio="xMidYMid meet">%3$s</svg>',
			esc_attr( implode( ' ', array_map( 'floatval', $vb ) ) ),
			esc_attr( $title ),
			implode( '', $layers )
		);

		/**
		 * Filter markup inside the stage, after the SVG (premium zoom controls).
		 *
		 * @param string $html Markup.
		 * @param array  $ctx  Render context.
		 */
		$stage_extra = apply_filters( 'wpmp_stage_extra', '', $ctx );

		$html  = '<div class="' . esc_attr( implode( ' ', $classes ) ) . '" id="' . esc_attr( $dom_id ) . '" data-wpmp="' . esc_attr( $product->id ) . '" style="' . esc_attr( $style ) . '">';
		$html .= '<div class="wpmp-stage">' . $svg . $stage_extra . '<div class="wpmp-tooltip" role="tooltip" hidden></div></div>';

		/**
		 * Filter markup after the map (premium legend, popups).
		 *
		 * @param string $html Markup.
		 * @param array  $ctx  Render context.
		 */
		$html .= apply_filters( 'wpmp_after_map', '', $ctx );

		if ( ! empty( $record['credit'] ) || 'always_on' === $product->credit_rule() ) {
			$html .= '<p class="wpmp-credit"><a href="' . esc_url( $product->meta( 'creditUrl', 'https://www.wpmapplugins.com/' ) ) . '" rel="noopener">' . esc_html__( 'Interactive map by WP Map Plugins', 'basic-interactive-world-map' ) . '</a></p>';
		}

		$html .= '<script type="application/json" class="wpmp-config">' . self::json( self::front_config( $ctx ) ) . '</script>';
		$html .= '</div>';
		return $html;
	}

	/**
	 * Front-end config (only what JS needs).
	 *
	 * @param array $ctx Render context.
	 * @return array
	 */
	private static function front_config( array $ctx ) {
		$record = $ctx['record'];
		$areas  = array();
		foreach ( $ctx['areas'] as $id => $area ) {
			if ( $area['hidden'] || ! $area['active'] ) {
				continue;
			}
			$item = array( 'n' => $area['name'] );
			if ( '' !== $area['tooltip'] ) {
				$item['t'] = $area['tooltip'];
			}
			if ( 'none' !== $area['action'] ) {
				$item['a'] = $area['action'];
			}
			/**
			 * Filter one area's front-end config.
			 *
			 * @param array $item Item.
			 * @param array $area Resolved area.
			 * @param array $ctx  Render context.
			 */
			$areas[ $id ] = apply_filters( 'wpmp_front_area', $item, $area, $ctx );
		}
		$config = array(
			'v'         => 1,
			'id'        => $ctx['dom_id'],
			'mobileTap' => $record['mobileTap'],
			'areas'     => $areas,
			'editor'    => (bool) $ctx['editor'],
		);
		/**
		 * Filter the front-end config.
		 *
		 * @param array $config Config.
		 * @param array $ctx    Render context.
		 */
		return apply_filters( 'wpmp_front_config', $config, $ctx );
	}

	/**
	 * Markup for one area shape (geography or callout tile).
	 *
	 * @param array  $area    Resolved area.
	 * @param string $d       Path data.
	 * @param string $base    Class list.
	 * @param array  $ctx     Context.
	 * @param bool   $callout Is a callout tile.
	 * @return string
	 */
	private static function area_element( array $area, $d, $base, array $ctx, $callout ) {
		$classes = array_merge( explode( ' ', $base ), $area['classes'] );
		$style   = '';
		if ( ! $area['active'] ) {
			$classes[] = 'is-inactive';
		} else {
			if ( '' !== $area['fill'] ) {
				$style .= '--f:' . $area['fill'] . ';';
			}
			if ( '' !== $area['hover'] ) {
				$style .= '--h:' . $area['hover'] . ';';
			}
		}
		if ( 'none' !== $area['action'] ) {
			$classes[] = 'has-action';
		}
		$path = '<path class="' . esc_attr( implode( ' ', array_filter( array_map( 'sanitize_html_class', $classes ) ) ) ) . '" data-area="' . esc_attr( $area['id'] ) . '" d="' . esc_attr( $d ) . '"' . ( '' !== $style ? ' style="' . esc_attr( $style ) . '"' : '' );

		$label = $area['name'];
		$plain = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( str_replace( array( '<br', '</p>', '</li>' ), array( ' <br', ' </p>', ' </li>' ), $area['tooltip'] ) ) ) );
		if ( '' !== $plain && $plain !== $area['name'] ) {
			$label .= ': ' . $plain;
		}
		$focus = $callout ? ' tabindex="-1"' : '';

		// The editor preview renders exactly like the front end; map.js
		// stops navigation there.
		if ( 'link' === $area['action'] ) {
			$rel = '_blank' === $area['target'] ? ' target="_blank" rel="noopener"' : '';
			return '<a class="wpmp-link" href="' . esc_url( $area['url'] ) . '"' . $rel . $focus . ' aria-label="' . esc_attr( $label ) . '">' . $path . '/></a>';
		}
		if ( 'none' !== $area['action'] ) {
			/**
			 * Filter the href of a non-link action (premium popup anchor).
			 *
			 * @param string $href Href.
			 * @param array  $area Area.
			 * @param array  $ctx  Context.
			 */
			$href = apply_filters( 'wpmp_action_href', '#' . $ctx['dom_id'] . '-' . $area['id'], $area, $ctx );
			return '<a class="wpmp-link" href="' . esc_attr( $href ) . '" role="button"' . $focus . ' aria-label="' . esc_attr( $label ) . '">' . $path . '/></a>';
		}
		if ( $area['active'] && '' !== $area['tooltip'] && ! $callout ) {
			return $path . ' tabindex="0" role="img" aria-label="' . esc_attr( $label ) . '"/>';
		}
		return $path . '/>';
	}

	/**
	 * Decor layer markup: the pack's decor paths, plus a leader line for every
	 * shown label that has one (label.leader = [x1, y1, x2, y2], from the edge
	 * of the label to its area). A label drawn larger moves the start of its
	 * line out in proportion, so the line still starts at the label's edge.
	 *
	 * @param Pack  $pack   Pack.
	 * @param array $areas  Resolved areas.
	 * @param bool  $labels Labels layer on.
	 * @param float $scale  Label scale.
	 * @return string
	 */
	private static function decor( $pack, array $areas, $labels, $scale ) {
		$out = '';
		foreach ( $pack->layer( 'decor' ) as $path ) {
			// Path data, or { d, dash } for a dashed line (the source's dash pattern).
			$dash = '';
			if ( is_array( $path ) ) {
				$dash = isset( $path['dash'] ) && preg_match( '/^[\d. ]+$/', (string) $path['dash'] ) ? trim( (string) $path['dash'] ) : '';
				$path = isset( $path['d'] ) ? $path['d'] : '';
			}
			if ( is_string( $path ) && '' !== $path ) {
				$out .= '<path d="' . esc_attr( $path ) . '"' . ( '' !== $dash ? ' stroke-dasharray="' . esc_attr( $dash ) . '"' : '' ) . '/>';
			}
		}
		if ( ! $labels ) {
			return $out;
		}
		$geos = $pack->areas();
		foreach ( $areas as $id => $area ) {
			$pos = isset( $geos[ $id ]['label'] ) ? $geos[ $id ]['label'] : null;
			if ( $area['hidden'] || '' === $area['label'] || empty( $geos[ $id ]['d'] ) || ! is_array( $pos ) || empty( $pos['leader'] ) || 4 !== count( (array) $pos['leader'] ) ) {
				continue;
			}
			list( $x1, $y1, $x2, $y2 ) = array_map( 'floatval', array_values( (array) $pos['leader'] ) );
			$cx   = (float) $pos['x'];
			$cy   = (float) $pos['y'];
			$x1   = $cx + ( $x1 - $cx ) * $scale;
			$y1   = $cy + ( $y1 - $cy ) * $scale;
			$out .= sprintf(
				'<path class="wpmp-leader" data-leader="%1$s" d="M%2$s %3$sL%4$s %5$s"/>',
				esc_attr( $id ),
				esc_attr( round( $x1, 2 ) ),
				esc_attr( round( $y1, 2 ) ),
				esc_attr( round( $x2, 2 ) ),
				esc_attr( round( $y2, 2 ) )
			);
		}
		return $out;
	}

	/**
	 * Label text element.
	 *
	 * @param array  $area  Resolved area.
	 * @param array  $pos   { x, y, size, lh? }.
	 * @param string $base  Class.
	 * @param float  $scale Size factor (1 = the size in the map file).
	 * @return string
	 */
	private static function label( array $area, array $pos, $base, $scale = 1.0 ) {
		$classes = $base . ( $area['active'] ? '' : ' is-inactive' );
		$style   = '';
		if ( ! empty( $area['lc'] ) ) {
			$style .= '--l:' . $area['lc'] . ';';
		}
		if ( $area['active'] && ! empty( $area['lh'] ) ) {
			$style .= '--lh:' . $area['lh'] . ';';
		}
		$size  = round( ( isset( $pos['size'] ) ? (float) $pos['size'] : 14 ) * (float) $scale, 2 );
		$lines = explode( "\n", (string) $area['label'] );
		if ( count( $lines ) > 1 ) {
			// Several lines (pack labels such as "Salt\nLake"): centered as a block, in em so a custom font size keeps the spacing.
			$step = round( ( isset( $pos['lh'] ) ? (float) $pos['lh'] * (float) $scale : $size * 1.15 ) / $size, 3 );
			$text = '';
			foreach ( $lines as $i => $line ) {
				$dy    = 0 === $i ? -$step * ( count( $lines ) - 1 ) / 2 : $step;
				$text .= '<tspan x="' . esc_attr( (float) $pos['x'] ) . '" dy="' . esc_attr( round( $dy, 3 ) ) . 'em">' . esc_html( $line ) . '</tspan>';
			}
		} else {
			$text = esc_html( $area['label'] );
		}
		return sprintf(
			'<text class="%1$s" data-area="%2$s" x="%3$s" y="%4$s" font-size="%5$s"%7$s>%6$s</text>',
			esc_attr( $classes ),
			esc_attr( $area['id'] ),
			esc_attr( (float) $pos['x'] ),
			esc_attr( (float) $pos['y'] ),
			esc_attr( $size ),
			$text,
			'' !== $style ? ' style="' . esc_attr( $style ) . '"' : ''
		);
	}

	/**
	 * JSON safe inside a script element.
	 *
	 * @param mixed $data Data.
	 * @return string
	 */
	public static function json( $data ) {
		return (string) wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE );
	}
}
