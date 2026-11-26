/* WP Map Engine - Gutenberg block (no build step, WordPress core scripts only). */
( function ( wp ) {
	'use strict';
	if ( ! wp || ! wp.blocks || ! window.wpmpBlocks ) {
		return;
	}
	var el = wp.element.createElement;
	var SSR = wp.serverSideRender;
	var be = wp.blockEditor;
	var c = wp.components;

	window.wpmpBlocks.forEach( function ( b ) {
		wp.blocks.registerBlockType( b.name, {
			apiVersion: 3,
			title: b.title,
			icon: 'location-alt',
			category: 'embed',
			attributes: { instance: { type: 'number', 'default': 1 } },
			supports: { html: false, align: [ 'wide', 'full' ] },
			edit: function ( props ) {
				var blockProps = be.useBlockProps ? be.useBlockProps() : {};
				var controls = [
					el( c.ExternalLink, { key: 'l', href: b.editUrl }, 'Edit map' )
				];
				if ( b.multi && b.instances.length ) {
					controls.unshift( el( c.SelectControl, {
						key: 's',
						label: 'Map',
						value: props.attributes.instance,
						options: b.instances,
						onChange: function ( v ) {
							props.setAttributes( { instance: parseInt( v, 10 ) || 1 } );
						}
					} ) );
				}
				return el( 'div', blockProps,
					el( be.InspectorControls, {}, el( c.PanelBody, { title: b.title }, controls ) ),
					el( c.Disabled, {}, el( SSR, { block: b.name, attributes: props.attributes } ) )
				);
			},
			save: function () {
				return null;
			}
		} );
	} );
}( window.wp ) );
