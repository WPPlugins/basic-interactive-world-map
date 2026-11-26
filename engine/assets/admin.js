/*!
 * WP Map Engine - visual map editor (vanilla JS; WordPress apiFetch only).
 * Pick areas from the list (search, Shift/Ctrl for several) and edit them in
 * the side panel. The preview behaves exactly like the front end and shows
 * every change live. Changes autosave as a draft; Publish makes them live.
 */
( function () {
	'use strict';

	var D = window.wpmpEditorData;
	if ( ! D || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var apiFetch = window.wp.apiFetch;
	var E = window.wpmpEditor = window.wpmpEditor || {};
	E.hooks = E.hooks || {};
	[ 'areaFields', 'tabs', 'settings', 'toolbar', 'importKinds', 'afterPreview', 'select', 'csvColumns' ].forEach( function ( k ) {
		E.hooks[ k ] = E.hooks[ k ] || [];
	} );
	E.data = D;

	var MODE_KEY = 'wpmp-save-mode';
	var S = {
		state: D.state,
		record: D.state.record,
		sel: [],
		tab: 'areas',
		search: '',
		dirty: false, // Local changes not yet sent (manual mode) or pending.
		saving: false,
		mode: ( window.localStorage && window.localStorage.getItem( MODE_KEY ) ) || 'auto',
		seq: 0
	};
	E.S = S;

	var areaById = {};
	D.areas.forEach( function ( a ) {
		areaById[ a.id ] = a;
	} );
	var sortedAreas = D.areas.slice().sort( function ( a, b ) {
		return a.name.localeCompare( b.name );
	} );

	/* ---------- DOM helpers ---------- */

	function h( tag, attrs, kids ) {
		var el = document.createElement( tag );
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( k ) {
				var v = attrs[ k ];
				if ( v === null || v === undefined || v === false ) {
					return;
				}
				if ( k === 'class' ) {
					el.className = v;
				} else if ( k === 'text' ) {
					el.textContent = v;
				} else if ( k.slice( 0, 2 ) === 'on' && typeof v === 'function' ) {
					el.addEventListener( k.slice( 2 ), v );
				} else if ( k === 'value' ) {
					el.value = v;
				} else if ( k === 'checked' || k === 'disabled' || k === 'selected' ) {
					el[ k ] = !! v;
				} else {
					el.setAttribute( k, v === true ? '' : v );
				}
			} );
		}
		( kids || [] ).forEach( function ( c ) {
			if ( c === null || c === undefined || c === false ) {
				return;
			}
			el.appendChild( typeof c === 'string' ? document.createTextNode( c ) : c );
		} );
		// Every form field gets a unique id and a name (browsers and autofill expect both).
		if ( tag === 'input' || tag === 'select' || tag === 'textarea' ) {
			if ( ! el.id ) {
				el.id = fid();
			}
			if ( ! el.getAttribute( 'name' ) ) {
				el.setAttribute( 'name', el.id );
			}
		}
		return el;
	}
	E.h = h;

	var uid = 0;
	function fid() {
		do {
			uid += 1;
		} while ( document.getElementById( 'wpmp-f-' + uid ) );
		return 'wpmp-f-' + uid;
	}
	E.fid = fid;

	function row( label, control, help ) {
		var id = control.id || ( control.querySelector && control.querySelector( 'input,select,textarea' ) && control.querySelector( 'input,select,textarea' ).id );
		return h( 'div', { 'class': 'wpmp-row' }, [
			// A <label> only for a real field; a group of buttons gets a plain caption.
			label ? h( id ? 'label' : 'span', { 'class': 'wpmp-row__label', 'for': id || null, text: label } ) : null,
			control,
			help ? h( 'p', { 'class': 'wpmp-help', text: help } ) : null
		] );
	}

	function toHex( c ) {
		c = c || '';
		if ( /^#[0-9a-f]{6}$/i.test( c ) ) {
			return c;
		}
		if ( /^#[0-9a-f]{3}$/i.test( c ) ) {
			return '#' + c.slice( 1 ).replace( /./g, '$&$&' );
		}
		if ( /^#[0-9a-f]{8}$/i.test( c ) ) {
			return c.slice( 0, 7 );
		}
		return '#ffffff';
	}

	/** Color field: native picker + hex text + Reset (back to the default). */
	function colorField( label, value, fallback, onChange ) {
		var id = fid();
		var picker = h( 'input', { type: 'color', value: toHex( value || fallback ), 'aria-label': label + ' picker', 'class': 'wpmp-color__picker' } );
		var text = h( 'input', { type: 'text', id: id, value: value || '', placeholder: fallback || '', 'class': 'wpmp-color__text', spellcheck: 'false', maxlength: '11' } );
		var reset = h( 'button', { type: 'button', 'class': 'button-link wpmp-color__reset', text: 'Reset', 'aria-label': 'Reset ' + label, hidden: value ? null : true } );
		picker.addEventListener( 'input', function () {
			text.value = picker.value.toUpperCase();
			reset.hidden = false;
			onChange( text.value );
		} );
		// Live: apply complete hex values while typing; 'change' validates the final value.
		text.addEventListener( 'input', function () {
			var v = text.value.trim();
			if ( /^#([0-9a-f]{6}|[0-9a-f]{8})$/i.test( v ) ) {
				text.removeAttribute( 'aria-invalid' );
				picker.value = toHex( v );
				reset.hidden = false;
				onChange( v.toUpperCase() );
			}
		} );
		text.addEventListener( 'change', function () {
			var v = text.value.trim();
			if ( v && ! /^#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i.test( v ) && v !== 'transparent' ) {
				text.setAttribute( 'aria-invalid', 'true' );
				return;
			}
			text.removeAttribute( 'aria-invalid' );
			picker.value = toHex( v || fallback );
			reset.hidden = ! v;
			onChange( v ? v.toUpperCase() : null );
		} );
		reset.addEventListener( 'click', function () {
			text.value = '';
			text.removeAttribute( 'aria-invalid' );
			picker.value = toHex( fallback );
			reset.hidden = true;
			onChange( null );
		} );
		return row( label, h( 'div', { 'class': 'wpmp-color' }, [ picker, text, reset ] ) );
	}

	function textField( label, value, onChange, opts ) {
		opts = opts || {};
		var id = fid();
		var input = h( opts.multiline ? 'textarea' : 'input', {
			id: id,
			type: opts.multiline ? null : ( opts.type || 'text' ),
			value: value === undefined || value === null ? '' : value,
			placeholder: opts.placeholder || null,
			rows: opts.multiline ? 3 : null,
			'class': opts.multiline ? 'large-text' : 'regular-text',
			min: opts.min,
			max: opts.max,
			step: opts.step,
			maxlength: opts.maxlength || null,
			'aria-describedby': opts.help ? id + '-help' : null
		} );
		input.addEventListener( opts.live ? 'input' : 'change', function () {
			onChange( input.value );
		} );
		var r = row( label, input, opts.help );
		var help = r.querySelector( '.wpmp-help' );
		if ( help ) {
			help.id = id + '-help';
		}
		return r;
	}

	function selectField( label, value, options, onChange, help ) {
		var id = fid();
		var sel = h( 'select', { id: id }, options.map( function ( o ) {
			return h( 'option', { value: o[ 0 ], text: o[ 1 ], selected: String( o[ 0 ] ) === String( value ) } );
		} ) );
		sel.addEventListener( 'change', function () {
			onChange( sel.value );
		} );
		return row( label, sel, help );
	}

	function checkField( label, checked, onChange, help, disabled ) {
		var id = fid();
		var input = h( 'input', { type: 'checkbox', id: id, checked: checked, disabled: disabled } );
		input.addEventListener( 'change', function () {
			onChange( input.checked );
		} );
		return h( 'div', { 'class': 'wpmp-row wpmp-row--check' }, [
			input,
			h( 'label', { 'for': id }, Array.isArray( label ) ? label : [ label ] ),
			help ? h( 'p', { 'class': 'wpmp-help', text: help } ) : null
		] );
	}
	/* ---------- Rich text field (WordPress editor, textarea fallback) ---------- */

	var editors = [];
	var rid = 0;
	function cleanupEditors() {
		editors = editors.filter( function ( id ) {
			if ( ! document.getElementById( id ) ) {
				if ( window.wp && window.wp.editor && window.wp.editor.remove ) {
					try {
						window.wp.editor.remove( id );
					} catch ( e ) {}
				}
				return false;
			}
			return true;
		} );
	}
	E.cleanupEditors = cleanupEditors;

	/**
	 * TinyMCE's bundled selector engine listens for "unload" on the editor
	 * frame, which Chrome now reports as a permissions policy violation.
	 * "pagehide" fires at the same moment, so use it instead.
	 *
	 * @param {Window} w Editor frame window.
	 */
	function quietUnload( w ) {
		if ( ! w || w.wpmpQuiet || ! w.addEventListener ) {
			return;
		}
		var add = w.addEventListener;
		w.addEventListener = function ( type ) {
			var args = Array.prototype.slice.call( arguments );
			if ( type === 'unload' ) {
				args[ 0 ] = 'pagehide';
			}
			return add.apply( this, args );
		};
		w.wpmpQuiet = true;
	}

	function richField( label, value, onChange, opts ) {
		opts = opts || {};
		rid += 1;
		var id = 'wpmp-rich-' + rid;
		var ta = h( 'textarea', { id: id, rows: opts.rows || 4, 'class': 'large-text wpmp-rich', value: value || '', placeholder: opts.placeholder || null } );
		var timer = null;
		var last = value || '';
		var emit = function ( v ) {
			clearTimeout( timer );
			timer = setTimeout( function () {
				if ( v !== last ) {
					last = v;
					onChange( v );
				}
			}, opts.delay || 250 );
		};
		ta.addEventListener( 'input', function () {
			emit( ta.value );
		} );
		var wrap = row( label, h( 'div', { 'class': 'wpmp-rich-wrap' }, [ ta ] ), opts.help );
		setTimeout( function () {
			cleanupEditors();
			var wpEd = window.wp && window.wp.editor;
			if ( ! document.getElementById( id ) || ! wpEd || ! wpEd.initialize || ! window.tinymce ) {
				return;
			}
			editors.push( id );
			var mce = {
				toolbar1: opts.full ? 'formatselect,bold,italic,bullist,numlist,link,unlink,blockquote,undo,redo' : 'bold,italic,underline,link,unlink,bullist',
				toolbar2: '',
				height: opts.full ? 220 : 90,
				setup: function ( ed ) {
					ed.on( 'PostRender PreInit', function () {
						quietUnload( ed.getWin && ed.getWin() );
					} );
					ed.on( 'change keyup input NodeChange SetContent', function () {
						emit( ed.getContent() );
					} );
					// The loaded content is the starting point, not a change.
					ed.on( 'init', function () {
						last = ed.getContent();
					} );
					if ( opts.tooltip ) {
						tooltipEditorSetup( ed );
					}
				}
			};
			var qt = true;
			if ( opts.tooltip ) {
				// Only what a tooltip needs; the server allows the same tags.
				mce.toolbar1 = 'bold,italic,underline,forecolor,numlist,bullist,wpmpimage';
				mce.height = 80;
				// Image alignment is a class (alignleft / alignright), which the server keeps.
				mce.formats = {
					underline: { inline: 'u', exact: true },
					alignleft: { selector: 'img', classes: 'alignleft' },
					aligncenter: { selector: 'img', classes: 'aligncenter' },
					alignright: { selector: 'img', classes: 'alignright' },
					alignnone: { selector: 'img', classes: 'alignnone' }
				};
				mce.valid_elements = 'strong/b,em/i,u,br,p[class],span[style],ol,ul,li,img[src|alt|width|height|class]';
				mce.valid_classes = { img: 'alignleft alignright aligncenter alignnone', p: 'alignleft alignright aligncenter' };
				// Same look as the tooltip: a floated image is small and the text wraps beside it.
				mce.content_style = 'img.alignleft,img.alignright{max-width:96px;height:auto}img.alignleft{float:left;margin:0 10px 4px 0}img.alignright{float:right;margin:0 0 4px 10px}';
				mce.valid_styles = { '*': 'color' };
				mce.textcolor_rows = 3;
				mce.block_formats = 'Paragraph=p';
				qt = { buttons: 'strong,em,ul,ol,li' };
			}
			wpEd.initialize( id, {
				tinymce: mce,
				quicktags: qt,
				mediaButtons: !! opts.media
			} );
		}, 0 );
		return wrap;
	}

	/**
	 * Tooltip editor extras: the "Add image" button (a small image from the
	 * Media Library, placed on the left so the text wraps beside it) and a
	 * short toolbar on a selected image: Align left, Align right, No
	 * alignment, Remove.
	 */
	function tooltipEditorSetup( ed ) {
		var imgBar = null;
		ed.on( 'init', function () {
			// Registered after WordPress's own image toolbar, so this one wins.
			ed.on( 'wptoolbar', function ( ev ) {
				if ( ! ev.element || ev.element.nodeName !== 'IMG' || ! ed.wp || ! ed.wp._createToolbar ) {
					return;
				}
				if ( ! imgBar ) {
					imgBar = ed.wp._createToolbar( [ 'wp_img_alignleft', 'wp_img_alignright', 'wp_img_alignnone', 'wp_img_remove' ] );
				}
				ev.toolbar = imgBar;
			} );
		} );
		ed.addButton( 'wpmpimage', {
			icon: 'image',
			tooltip: 'Add image',
			onclick: function () {
				if ( ! window.wp || ! window.wp.media ) {
					return;
				}
				if ( ed.wpmpFrame ) {
					ed.wpmpFrame.open();
					return;
				}
				var frame = ed.wpmpFrame = window.wp.media( { title: 'Add image to the tooltip', button: { text: 'Add image' }, library: { type: 'image' }, multiple: false } );
				frame.on( 'select', function () {
					var a = frame.state().get( 'selection' ).first().toJSON();
					var size = ( a.sizes && ( a.sizes.medium || a.sizes.thumbnail || a.sizes.full ) ) || a;
					var w = Math.min( 160, size.width || 160 );
					var hgt = size.width && size.height ? Math.round( size.height * w / size.width ) : null;
					var img = ed.dom.createHTML( 'img', { src: size.url || a.url, alt: a.alt || '', width: w, height: hgt, 'class': 'alignleft' } );
					ed.focus();
					ed.insertContent( img );
				} );
				frame.open();
			}
		} );
	}

	/** Empty editor output ("<p></p>", "&nbsp;") counts as no content. */
	function richValue( v ) {
		var probe = String( v || '' ).replace( /<p>(\s|&nbsp;|<br\s*\/?>)*<\/p>/gi, '' ).trim();
		return probe ? v : null;
	}
	E.richValue = richValue;

	/**
	 * Default tooltip: the name in capitals. Maps saved with "show the name"
	 * turned off (3.0.0 to 3.0.3) default to no tooltip.
	 *
	 * @param {string} name Area or pin name.
	 * @return {string} Default text.
	 */
	function defaultTooltip( name ) {
		if ( S.record.tooltip && S.record.tooltip.showName === false ) {
			return '';
		}
		return String( name || '' ).toUpperCase();
	}
	E.defaultTooltip = defaultTooltip;

	/** Normalized editor output: '' when empty, one paragraph unwrapped. */
	function tipText( v ) {
		v = richValue( v );
		if ( v === null ) {
			return '';
		}
		v = String( v ).trim();
		var one = /^<p>([\s\S]*?)<\/p>$/i.exec( v );
		if ( one && one[ 1 ].indexOf( '<p' ) === -1 ) {
			v = one[ 1 ].trim();
		}
		return v;
	}

	/** Stored value for a tooltip: null (use the default), '' (none) or the text. */
	function tipStore( v, def ) {
		v = tipText( v );
		return v === tipText( def ) ? null : v;
	}
	E.tipStore = tipStore;

	/** Effective tooltip text of a stored item. */
	function tipOf( item, name ) {
		return item && typeof item.tooltip === 'string' ? item.tooltip : defaultTooltip( name );
	}
	E.tipOf = tipOf;

	/**
	 * Tooltip field: one line of plain text in the free version, a small
	 * formatted editor in Premium. onChange gets the normalized text.
	 *
	 * @param {string}   value    Current text.
	 * @param {Function} onChange Callback.
	 * @param {Object}   opts     { mixed, help, subject }.
	 * @return {Element} Row.
	 */
	function tooltipField( value, onChange, opts ) {
		opts = opts || {};
		var mixedNote = opts.mixed ? 'Mixed: each ' + ( opts.subject || D.areaNoun ) + ' keeps its own tooltip until you type here. ' : '';
		if ( D.features && D.features.tooltip_rich ) {
			return richField( 'Tooltip', opts.mixed ? '' : value, function ( v ) {
				onChange( tipText( v ) );
			}, {
				tooltip: true,
				media: false,
				placeholder: opts.mixed ? 'Mixed' : '',
				help: mixedNote + ( opts.help || 'Bold, italic, underline, text color, lists and a small image (placed on the left; click it to align it right or on its own line). Leave empty to hide the tooltip.' )
			} );
		}
		return textField( 'Tooltip', opts.mixed ? '' : value, function ( v ) {
			onChange( v.replace( /\s+/g, ' ' ).trim() );
		}, {
			live: true,
			maxlength: 30,
			placeholder: opts.mixed ? 'Mixed' : null,
			help: mixedNote + ( opts.help || 'One line of plain text. Leave empty to hide the tooltip.' )
		} );
	}

	E.ui = { row: row, color: colorField, text: textField, select: selectField, check: checkField, rich: richField, tooltip: tooltipField };

	/* ---------- Record changes ---------- */

	function area( id ) {
		return ( S.record.areas && S.record.areas[ id ] ) || {};
	}
	E.area = area;

	/** Value shared by all selected areas, or undefined when mixed. */
	function common( key ) {
		var vals = S.sel.map( function ( id ) {
			return area( id )[ key ];
		} );
		for ( var i = 1; i < vals.length; i++ ) {
			if ( JSON.stringify( vals[ i ] ) !== JSON.stringify( vals[ 0 ] ) ) {
				return undefined;
			}
		}
		return vals[ 0 ];
	}
	E.common = common;

	function setAreas( ids, changes ) {
		applyAreas( ids, changes );
		changed();
	}

	/**
	 * Per-area changes in one step, e.g. tooltips that compare with each
	 * area's own default.
	 *
	 * @param {string[]} ids Areas.
	 * @param {Function} fn  id => changes.
	 */
	function setEach( ids, fn ) {
		ids.forEach( function ( id ) {
			applyAreas( [ id ], fn( id ) );
		} );
		changed();
	}
	E.setEach = setEach;

	function applyAreas( ids, changes ) {
		if ( ! S.record.areas || Array.isArray( S.record.areas ) ) {
			S.record.areas = {};
		}
		ids.forEach( function ( id ) {
			var a = S.record.areas[ id ] || {};
			Object.keys( changes ).forEach( function ( k ) {
				// '' is a real value for tooltips (no tooltip) and labels (hide); elsewhere it clears.
				if ( changes[ k ] === null || changes[ k ] === undefined || ( changes[ k ] === '' && k !== 'tooltip' && k !== 'label' ) ) {
					delete a[ k ];
				} else {
					a[ k ] = changes[ k ];
				}
			} );
			if ( Object.keys( a ).length ) {
				S.record.areas[ id ] = a;
			} else {
				delete S.record.areas[ id ];
			}
		} );
	}
	E.setSelected = function ( changes ) {
		setAreas( S.sel, changes );
	};

	function setPath( path, value ) {
		var parts = path.split( '.' );
		var o = S.record;
		for ( var i = 0; i < parts.length - 1; i++ ) {
			if ( typeof o[ parts[ i ] ] !== 'object' || o[ parts[ i ] ] === null || Array.isArray( o[ parts[ i ] ] ) && isNaN( parts[ i + 1 ] ) ) {
				o[ parts[ i ] ] = {};
			}
			o = o[ parts[ i ] ];
		}
		if ( value === null || value === undefined ) {
			delete o[ parts[ parts.length - 1 ] ];
		} else {
			o[ parts[ parts.length - 1 ] ] = value;
		}
		changed();
	}
	E.set = setPath;
	E.changed = function ( opts ) {
		changed( opts );
	};

	var previewTimer = null;
	var saveTimer = null;
	function changed( opts ) {
		S.dirty = true;
		updateStatus();
		renderList();
		clearTimeout( previewTimer );
		previewTimer = setTimeout( refreshPreview, 200 );
		if ( S.mode === 'auto' ) {
			clearTimeout( saveTimer );
			saveTimer = setTimeout( saveDraft, 900 );
		}
		if ( opts && opts.panel ) {
			renderPanel();
		}
	}

	/* ---------- Server ---------- */

	function path( suffix ) {
		return D.restPath + S.state.id + ( suffix || '' );
	}
	E.path = path;
	E.api = function ( opts ) {
		return apiFetch( opts );
	};

	function applyState( state, keepRecord ) {
		S.state = state;
		if ( ! keepRecord ) {
			S.record = state.record;
		}
		updateStatus();
	}
	E.applyState = function ( state ) {
		applyState( state );
		S.dirty = false;
		renderAll();
		refreshPreview();
	};

	function saveDraft( publish ) {
		clearTimeout( saveTimer );
		if ( S.saving ) {
			saveTimer = setTimeout( function () {
				saveDraft( publish );
			}, 300 );
			return Promise.resolve();
		}
		S.saving = true;
		var sentAt = S.changeId = ( S.changeId || 0 ) + 1;
		updateStatus();
		return apiFetch( {
			path: path( '/draft' ),
			method: 'PUT',
			data: { record: S.record, title: S.state.title, publish: !! publish }
		} ).then( function ( state ) {
			S.saving = false;
			if ( sentAt === S.changeId ) {
				S.dirty = false;
			}
			applyState( state, true );
		} ).catch( function ( err ) {
			S.saving = false;
			updateStatus();
			notice( ( err && err.message ) || 'Could not save.', 'error' );
		} );
	}

	function publish() {
		return saveDraft( true ).then( function () {
			if ( ! S.state.hasDraft ) {
				notice( 'Published. Your changes are live.', 'success' );
			}
		} );
	}

	function discard() {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( 'Discard all changes since the last publish?' ) ) {
			return;
		}
		clearTimeout( saveTimer );
		apiFetch( { path: path( '/draft' ), method: 'DELETE' } ).then( function ( state ) {
			S.dirty = false;
			applyState( state );
			renderAll();
			refreshPreview();
			notice( 'Changes discarded.', 'info' );
		} );
	}

	/** Reset every edit on this map to the pack defaults (kept as a draft). */
	/**
	 * Accessible confirm dialog. Resolves true when confirmed.
	 *
	 * @param {Object} o { title, body: string[], ok, danger }.
	 * @return {Promise<boolean>} Choice.
	 */
	function confirmDialog( o ) {
		return new Promise( function ( resolve ) {
			var dlg = document.createElement( 'dialog' );
			if ( ! dlg.showModal ) {
				// eslint-disable-next-line no-alert
				resolve( window.confirm( o.title + '\n\n' + o.body.join( '\n\n' ) ) );
				return;
			}
			dlg.className = 'wpmp-dialog';
			dlg.setAttribute( 'aria-labelledby', 'wpmp-dialog-title' );
			var done = function ( v ) {
				dlg.close();
				dlg.remove();
				resolve( v );
			};
			var cancel = h( 'button', { type: 'button', 'class': 'button', text: 'Cancel', onclick: function () {
				done( false );
			} } );
			dlg.appendChild( h( 'h2', { id: 'wpmp-dialog-title', text: o.title } ) );
			o.body.forEach( function ( t ) {
				dlg.appendChild( h( 'p', { text: t } ) );
			} );
			dlg.appendChild( h( 'p', { 'class': 'wpmp-dialog__actions' }, [
				cancel,
				h( 'button', { type: 'button', 'class': 'button ' + ( o.danger ? 'wpmp-danger' : 'button-primary' ), text: o.ok, onclick: function () {
					done( true );
				} } )
			] ) );
			dlg.addEventListener( 'cancel', function ( e ) {
				e.preventDefault();
				done( false );
			} );
			document.body.appendChild( dlg );
			dlg.showModal();
			cancel.focus();
		} );
	}
	E.confirm = confirmDialog;

	function restoreDefault() {
		return confirmDialog( {
			title: 'Restore default?',
			body: [
				'This resets ALL edits on this map to the original defaults: every ' + D.areaNoun + '\u2019s colors, tooltips and links, and all map settings' + ( D.upgrade ? '' : ', regions, pins, popups and the legend' ) + '.',
				'The result is saved as a draft. Visitors see it only after you click Publish, and \u201cDiscard unpublished changes\u201d in the \u22EF menu brings back the published map.'
			],
			ok: 'Restore default',
			danger: true
		} ).then( function ( yes ) {
			if ( ! yes ) {
				return false;
			}
			S.record = JSON.parse( JSON.stringify( D.defaultRecord ) );
			S.sel = [];
			S.pin = null;
			changed();
			renderAll();
			notice( 'Default settings restored as a draft. Publish to make them live.', 'info' );
			return true;
		} );
	}
	E.restoreDefault = restoreDefault;

	var previewEl;
	/** Mount the preview with the front-end script (hover, tooltips, zoom, pins). */
	function mountPreview() {
		if ( window.wpmpMaps && window.wpmpMaps.mountAll ) {
			window.wpmpMaps.mountAll( previewEl );
		}
	}
	function refreshPreview() {
		var seq = S.seq = S.seq + 1;
		return apiFetch( {
			path: path( '/preview' ),
			method: 'POST',
			data: { record: S.record, editor: true }
		} ).then( function ( res ) {
			if ( seq !== S.seq ) {
				return;
			}
			var old = previewEl.querySelector( '.wpmp-map' );
			var view = old && old.wpmpMap && old.wpmpMap.zoom ? old.wpmpMap.zoom.getView() : null;
			previewEl.innerHTML = res.html;
			mountPreview();
			var now = previewEl.querySelector( '.wpmp-map' );
			if ( view && now && now.wpmpMap && now.wpmpMap.zoom ) {
				now.wpmpMap.zoom.setView( view );
			}
			E.hooks.afterPreview.forEach( function ( fn ) {
				fn( previewEl );
			} );
		} );
	}
	E.refreshPreview = refreshPreview;

	/* ---------- Layout ---------- */

	var root = document.getElementById( 'wpmp-editor' );
	var els = {};

	/**
	 * Every form field of the editor (ours, the WordPress editor's and the
	 * dialogs') has a unique id, a name and a real <label for>. Fields named only
	 * by aria-label get a visually hidden label with the same text instead.
	 *
	 * @param {Element} node Added subtree.
	 */
	var OURS = '#wpmp-editor, .wpmp-dialog, .wpmp-lightbox, .mce-inline-toolbar-grp, .wp-link-input';
	function labelFields( node ) {
		if ( ! node || node.nodeType !== 1 ) {
			return;
		}
		var list = node.matches( 'input,select,textarea' ) ? [ node ] : Array.prototype.slice.call( node.querySelectorAll( 'input,select,textarea' ) );
		list.forEach( function ( el ) {
			if ( el.type === 'hidden' || ! el.closest( OURS ) ) {
				return;
			}
			if ( ! el.id || ( document.querySelectorAll( '[id="' + el.id.replace( /"/g, '' ) + '"]' ).length > 1 ) ) {
				el.id = fid();
			}
			if ( ! el.getAttribute( 'name' ) ) {
				el.setAttribute( 'name', el.id );
			}
			// Buttons are named by their value.
			if ( ( el.labels && el.labels.length ) || /^(button|submit|reset|image)$/.test( el.type ) ) {
				return;
			}
			var text = el.getAttribute( 'aria-label' );
			var by = el.getAttribute( 'aria-labelledby' );
			if ( ! text && by ) {
				text = by.split( /\s+/ ).map( function ( i ) {
					var t = document.getElementById( i );
					return t ? t.textContent.trim() : '';
				} ).join( ' ' ).trim();
			}
			text = text || el.getAttribute( 'title' ) || el.getAttribute( 'placeholder' ) || el.getAttribute( 'name' );
			el.removeAttribute( 'aria-label' );
			el.parentNode.insertBefore( h( 'label', { 'for': el.id, 'class': 'screen-reader-text', text: text } ), el );
		} );
	}
	E.labelFields = labelFields;
	if ( window.MutationObserver ) {
		new window.MutationObserver( function ( muts ) {
			muts.forEach( function ( m ) {
				Array.prototype.forEach.call( m.addedNodes, labelFields );
			} );
		} ).observe( document.body, { childList: true, subtree: true } );
	}

	function notice( msg, type ) {
		var n = h( 'div', { 'class': 'wpmp-toast wpmp-toast--' + ( type || 'info' ), role: type === 'error' ? 'alert' : 'status', text: msg } );
		els.toasts.appendChild( n );
		setTimeout( function () {
			n.remove();
		}, type === 'error' ? 8000 : 3500 );
	}
	E.notice = notice;

	function copy( text, btn ) {
		var done = function () {
			var old = btn.textContent;
			btn.textContent = 'Copied';
			setTimeout( function () {
				btn.textContent = old;
			}, 1500 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then( done );
			return;
		}
		var ta = h( 'textarea', { value: text, 'class': 'screen-reader-text', 'aria-label': 'Copy' } );
		document.body.appendChild( ta );
		ta.select();
		document.execCommand( 'copy' );
		ta.remove();
		done();
	}
	E.copy = copy;

	/**
	 * Compact "more actions" menu (⋯) in the header. Hooks add items with
	 * menu.add( label, onclick, { danger, id } ).
	 *
	 * @return {Object} { el, add, item }.
	 */
	function moreMenu() {
		var btn = h( 'button', { type: 'button', 'class': 'button wpmp-more__btn', 'aria-haspopup': 'menu', 'aria-expanded': 'false', 'aria-label': 'More actions', title: 'More actions' }, [ h( 'span', { 'aria-hidden': 'true', text: '\u22EF' } ) ] );
		var list = h( 'div', { 'class': 'wpmp-more__menu', role: 'menu', hidden: true } );
		var wrap = h( 'div', { 'class': 'wpmp-more' }, [ btn, list ] );
		var items = {};
		var close = function ( focus ) {
			list.hidden = true;
			btn.setAttribute( 'aria-expanded', 'false' );
			document.removeEventListener( 'mousedown', outside, true );
			if ( focus ) {
				btn.focus();
			}
		};
		var outside = function ( e ) {
			if ( ! wrap.contains( e.target ) ) {
				close();
			}
		};
		var enabled = function () {
			return Array.prototype.filter.call( list.querySelectorAll( '[role="menuitem"]' ), function ( i ) {
				return ! i.disabled && ! i.hidden;
			} );
		};
		btn.addEventListener( 'click', function () {
			if ( ! list.hidden ) {
				close();
				return;
			}
			list.hidden = false;
			btn.setAttribute( 'aria-expanded', 'true' );
			document.addEventListener( 'mousedown', outside, true );
			var first = enabled()[ 0 ];
			if ( first ) {
				first.focus();
			}
		} );
		wrap.addEventListener( 'keydown', function ( e ) {
			if ( list.hidden ) {
				return;
			}
			var all = enabled();
			var i = all.indexOf( document.activeElement );
			if ( e.key === 'Escape' ) {
				e.preventDefault();
				close( true );
			} else if ( e.key === 'ArrowDown' || e.key === 'ArrowUp' ) {
				e.preventDefault();
				var n = all[ ( i + ( e.key === 'ArrowDown' ? 1 : -1 ) + all.length ) % all.length ];
				if ( n ) {
					n.focus();
				}
			} else if ( e.key === 'Tab' ) {
				close();
			}
		} );
		return {
			el: wrap,
			add: function ( label, onclick, o ) {
				o = o || {};
				if ( o.separator && list.children.length ) {
					list.appendChild( h( 'div', { 'class': 'wpmp-more__sep', role: 'separator' } ) );
				}
				var it = h( 'button', { type: 'button', role: 'menuitem', 'class': 'wpmp-more__item' + ( o.danger ? ' is-danger' : '' ), text: label, onclick: function () {
					close( true );
					onclick();
				} } );
				list.appendChild( it );
				if ( o.id ) {
					items[ o.id ] = it;
				}
				return it;
			},
			item: function ( id ) {
				return items[ id ];
			}
		};
	}

	function buildShell() {
		var initial = root.querySelector( '.wpmp-ed-preview-initial' );
		var initialHtml = initial ? initial.innerHTML : '';
		root.innerHTML = '';
		els.title = h( 'input', { type: 'text', 'class': 'wpmp-title', value: S.state.title, 'aria-label': 'Map name' } );
		els.title.addEventListener( 'change', function () {
			S.state.title = els.title.value;
			changed();
		} );
		els.code = h( 'code', { 'class': 'wpmp-shortcode', text: S.state.shortcode } );
		var copyBtn = h( 'button', { type: 'button', 'class': 'button button-small', text: 'Copy', 'aria-label': 'Copy shortcode ' + S.state.shortcode } );
		copyBtn.addEventListener( 'click', function () {
			copy( S.state.shortcode, copyBtn );
		} );
		// Fixed width, short text; the details are in the tooltip.
		els.status = h( 'span', { 'class': 'wpmp-status', role: 'status', 'aria-live': 'polite' } );
		els.saveBtn = h( 'button', { type: 'button', 'class': 'button', text: 'Save draft', onclick: function () {
			saveDraft();
		} } );
		els.publishBtn = h( 'button', { type: 'button', 'class': 'button button-primary', text: 'Publish', onclick: publish } );
		els.toolbar = h( 'div', { 'class': 'wpmp-toolbar__extra' } );
		els.menu = moreMenu();

		var header = h( 'div', { 'class': 'wpmp-head' }, [
			h( 'div', { 'class': 'wpmp-head__main' }, [
				els.toolbar,
				els.title,
				h( 'span', { 'class': 'wpmp-code-wrap' }, [ els.code, copyBtn ] ),
				els.menu.el
			] ),
			h( 'div', { 'class': 'wpmp-head__actions' }, [ els.status, els.saveBtn, els.publishBtn ] )
		] );

		previewEl = h( 'div', { 'class': 'wpmp-ed-preview', 'aria-label': 'Map preview' } );
		previewEl.innerHTML = initialHtml;

		els.tabs = h( 'div', { 'class': 'wpmp-tabs', role: 'tablist' } );
		var side = h( 'div', { 'class': 'wpmp-side' }, [ tabStrip(), els.panel = h( 'div', { 'class': 'wpmp-panel', role: 'tabpanel' } ) ] );
		els.toasts = h( 'div', { 'class': 'wpmp-toasts' } );

		var canvas = h( 'div', { 'class': 'wpmp-canvas' }, [ previewEl, h( 'p', { 'class': 'wpmp-hint', hidden: true, role: 'status' } ) ] );
		var body = h( 'div', { 'class': 'wpmp-body' }, [ canvas, side ] );
		root.appendChild( header );
		root.appendChild( body );
		root.appendChild( els.toasts );
		E.hooks.toolbar.forEach( function ( fn ) {
			fn( els.toolbar, els.menu );
		} );
		els.discardItem = els.menu.add( 'Discard unpublished changes', discard, { separator: true, danger: true, id: 'discard' } );
		bindPreview();
	}

	function updateStatus() {
		if ( ! els.status ) {
			return;
		}
		var txt;
		var tip;
		var cls;
		if ( S.saving || ( S.dirty && S.mode !== 'manual' ) ) {
			txt = 'Saving\u2026';
			tip = 'Saving your changes as a draft. Visitors still see the published map.';
			cls = 'is-saving';
		} else if ( S.dirty ) {
			txt = 'Not saved';
			tip = 'You have changes that are not saved yet. Click Save draft, or Publish to make them live.';
			cls = 'is-draft';
		} else if ( S.state.hasDraft ) {
			txt = 'Draft saved';
			tip = 'Your changes are saved as a draft. Visitors still see the published map until you click Publish.';
			cls = 'is-draft';
		} else {
			txt = 'Published';
			tip = 'Visitors see this map. There are no unpublished changes.';
			cls = 'is-live';
		}
		els.status.textContent = txt;
		els.status.title = tip;
		els.status.className = 'wpmp-status ' + cls;
		// Same mode, same buttons: nothing in the header changes size.
		els.saveBtn.hidden = S.mode !== 'manual';
		els.saveBtn.disabled = ! S.dirty || S.saving;
		els.publishBtn.disabled = ! ( S.state.hasDraft || S.dirty );
		if ( els.discardItem ) {
			els.discardItem.disabled = ! ( S.state.hasDraft || S.dirty );
		}
		els.code.textContent = S.state.shortcode;
	}

	/* ---------- Tabs ---------- */

	function tabs() {
		var list = [ [ 'areas', D.areaTab || cap( D.areaNouns ) ], [ 'settings', 'Map settings' ] ];
		// Module tabs in their `order` (lower first), then in the order added.
		E.hooks.tabs.map( function ( t, i ) {
			return { t: t, o: typeof t.order === 'number' ? t.order : 100, i: i };
		} ).sort( function ( a, b ) {
			return a.o - b.o || a.i - b.i;
		} ).forEach( function ( x ) {
			list.push( [ x.t.id, x.t.label ] );
		} );
		list.push( [ 'io', 'Import / Export' ] );
		// Free builds: Premium features last; the wider panel keeps it visible without scrolling.
		if ( D.premiumTab ) {
			list.push( [ 'premium', 'Premium features', 'wpmp-tab--premium' ] );
		}
		return list;
	}

	function cap( s ) {
		return s.charAt( 0 ).toUpperCase() + s.slice( 1 );
	}

	/**
	 * Tabs on one line. When they do not fit, the strip scrolls sideways and
	 * the < > buttons appear; each is disabled at its end.
	 *
	 * @return {Element} Strip.
	 */
	function tabStrip() {
		var mk = function ( dir, label, sym ) {
			return h( 'button', { type: 'button', 'class': 'wpmp-tabs__arrow wpmp-tabs__arrow--' + dir, 'aria-label': label, tabindex: '-1', onclick: function () {
				els.tabs.scrollBy( { left: ( dir === 'prev' ? -1 : 1 ) * Math.max( 80, els.tabs.clientWidth * 0.6 ), behavior: 'smooth' } );
			} }, [ h( 'span', { 'aria-hidden': 'true', text: sym } ) ] );
		};
		els.tabPrev = mk( 'prev', 'Scroll tabs left', '\u2039' );
		els.tabNext = mk( 'next', 'Scroll tabs right', '\u203A' );
		els.tabStrip = h( 'div', { 'class': 'wpmp-tabstrip' }, [ els.tabPrev, els.tabs, els.tabNext ] );
		els.tabs.addEventListener( 'scroll', updateTabArrows, { passive: true } );
		if ( window.ResizeObserver ) {
			new window.ResizeObserver( updateTabArrows ).observe( els.tabs );
		} else {
			window.addEventListener( 'resize', updateTabArrows );
		}
		return els.tabStrip;
	}

	function updateTabArrows() {
		var t = els.tabs;
		if ( ! t ) {
			return;
		}
		var over = t.scrollWidth - t.clientWidth > 1;
		els.tabStrip.classList.toggle( 'is-scrollable', over );
		els.tabPrev.hidden = ! over;
		els.tabNext.hidden = ! over;
		els.tabPrev.disabled = t.scrollLeft <= 1;
		els.tabNext.disabled = t.scrollLeft >= t.scrollWidth - t.clientWidth - 1;
	}

	function renderTabs() {
		els.tabs.innerHTML = '';
		tabs().forEach( function ( t ) {
			var b = h( 'button', {
				type: 'button',
				role: 'tab',
				id: 'wpmp-tab-' + t[ 0 ],
				'aria-selected': S.tab === t[ 0 ] ? 'true' : 'false',
				'class': 'wpmp-tab' + ( t[ 2 ] ? ' ' + t[ 2 ] : '' ) + ( S.tab === t[ 0 ] ? ' is-active' : '' )
			}, [ t[ 1 ] ] );
			b.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'ArrowRight' || e.key === 'ArrowLeft' ) {
					var n = e.key === 'ArrowRight' ? b.nextElementSibling : b.previousElementSibling;
					if ( n ) {
						e.preventDefault();
						n.focus();
						n.scrollIntoView( { block: 'nearest', inline: 'nearest' } );
					}
				}
			} );
			b.addEventListener( 'click', function () {
				S.tab = t[ 0 ];
				renderTabs();
				renderPanel();
			} );
			els.tabs.appendChild( b );
		} );
		// Keep the active tab in view and arrow keys moving between tabs.
		var act = els.tabs.querySelector( '.is-active' );
		if ( act && els.tabs.scrollWidth > els.tabs.clientWidth ) {
			var l = act.offsetLeft - els.tabs.offsetLeft;
			if ( l < els.tabs.scrollLeft || l + act.offsetWidth > els.tabs.scrollLeft + els.tabs.clientWidth ) {
				els.tabs.scrollLeft = l - 24;
			}
		}
		updateTabArrows();
	}

	function renderPanel() {
		els.panel.innerHTML = '';
		els.panel.setAttribute( 'aria-labelledby', 'wpmp-tab-' + S.tab );
		if ( previewEl ) {
			previewEl.setAttribute( 'data-tab', S.tab );
		}
		els.list = null;
		if ( S.tab === 'areas' ) {
			panelAreas( els.panel );
		} else if ( S.tab === 'settings' ) {
			panelSettings( els.panel );
		} else if ( S.tab === 'io' ) {
			panelIO( els.panel );
		} else if ( S.tab === 'premium' ) {
			panelPremium( els.panel );
		} else {
			E.hooks.tabs.forEach( function ( t ) {
				if ( t.id === S.tab ) {
					t.render( els.panel );
				}
			} );
		}
	}
	E.renderPanel = renderPanel;

	function renderAll() {
		els.title.value = S.state.title;
		renderTabs();
		renderPanel();
		updateStatus();
	}

	/* ---------- Areas tab ---------- */

	function panelAreas( p ) {
		var search = h( 'input', { type: 'search', 'class': 'wpmp-search', placeholder: 'Find a ' + D.areaNoun + '…', value: S.search, 'aria-label': 'Find a ' + D.areaNoun } );
		search.addEventListener( 'input', function () {
			S.search = search.value;
			renderList();
		} );
		search.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Enter' ) {
				e.preventDefault();
				var first = els.list && els.list.querySelector( 'button' );
				if ( first ) {
					first.click();
				}
			}
		} );
		var tools = h( 'div', { 'class': 'wpmp-list-tools' }, [
			h( 'button', { type: 'button', 'class': 'button-link', text: 'Select all', onclick: function () {
				select( D.areas.map( function ( a ) {
					return a.id;
				} ) );
			} } ),
			h( 'button', { type: 'button', 'class': 'button-link', text: 'Clear selection', onclick: function () {
				select( [] );
			} } )
		] );
		els.list = h( 'ul', { 'class': 'wpmp-list', 'aria-label': cap( D.areaNouns ) } );
		els.form = h( 'div', { 'class': 'wpmp-area-form' } );
		p.appendChild( h( 'div', { 'class': 'wpmp-picker' }, [ search, tools, els.list ] ) );
		p.appendChild( els.form );
		renderList();
		renderForm();
	}

	function renderList() {
		if ( ! els.list ) {
			return;
		}
		var q = S.search.trim().toLowerCase();
		els.list.innerHTML = '';
		sortedAreas.forEach( function ( a ) {
			if ( q && a.name.toLowerCase().indexOf( q ) === -1 && a.id.toLowerCase() !== q ) {
				return;
			}
			var set = area( a.id );
			var badges = [];
			if ( set.action && set.action !== 'none' ) {
				badges.push( set.action === 'link' ? 'link' : set.action );
			}
			if ( typeof set.tooltip === 'string' ) {
				badges.push( set.tooltip === '' ? 'no tooltip' : 'tooltip' );
			}
			if ( set.active === false ) {
				badges.push( 'inactive' );
			}
			if ( set.hidden ) {
				badges.push( 'hidden' );
			}
			var on = S.sel.indexOf( a.id ) !== -1;
			var b = h( 'button', { type: 'button', 'class': 'wpmp-item' + ( on ? ' is-selected' : '' ), 'aria-pressed': on ? 'true' : 'false', 'data-area': a.id }, [
				h( 'span', { 'class': 'wpmp-swatch', style: 'background:' + ( set.active === false ? S.record.defaults.inactive : ( set.fill || S.record.defaults.fill ) ) } ),
				h( 'span', { 'class': 'wpmp-item__name', text: a.name } ),
				h( 'span', { 'class': 'wpmp-badges' }, badges.map( function ( t ) {
					return h( 'span', { 'class': 'wpmp-badge', text: t } );
				} ) )
			] );
			b.addEventListener( 'click', function ( e ) {
				toggle( a.id, e.shiftKey || e.ctrlKey || e.metaKey );
			} );
			els.list.appendChild( h( 'li', {}, [ b ] ) );
		} );
	}

	function toggle( id, multi ) {
		if ( multi ) {
			var i = S.sel.indexOf( id );
			var next = S.sel.slice();
			if ( i === -1 ) {
				next.push( id );
			} else {
				next.splice( i, 1 );
			}
			select( next );
		} else {
			select( S.sel.length === 1 && S.sel[ 0 ] === id ? [] : [ id ] );
		}
	}

	function select( ids ) {
		S.sel = ids;
		if ( S.tab !== 'areas' ) {
			S.tab = 'areas';
			renderTabs();
			renderPanel();
		} else {
			renderList();
			renderForm();
		}
		E.hooks.select.forEach( function ( fn ) {
			fn( ids );
		} );
	}
	E.select = select;

	function renderForm() {
		var f = els.form;
		if ( ! f ) {
			return;
		}
		cleanupEditors();
		f.innerHTML = '';
		if ( ! S.sel.length ) {
			f.appendChild( h( 'p', { 'class': 'wpmp-empty', text: 'Select a ' + D.areaNoun + ' in the list to edit its color, tooltip and link. Shift- or Ctrl-click to select several.' } ) );
			return;
		}
		var multi = S.sel.length > 1;
		var title = multi ? S.sel.length + ' ' + D.areaNouns + ' selected' : areaById[ S.sel[ 0 ] ].name;
		f.appendChild( h( 'h2', { 'class': 'wpmp-form-title', text: title } ) );
		if ( multi ) {
			f.appendChild( h( 'p', { 'class': 'wpmp-help', text: 'Changes apply to every selected ' + D.areaNoun + '. Empty fields with "Mixed" keep their own values.' } ) );
		}
		var d = S.record.defaults;
		var fill = common( 'fill' );
		var hover = common( 'hover' );

		var lc = common( 'labelColor' );
		var lh = common( 'labelHover' );
		var mixed = function ( v, fb ) {
			return multi && v === undefined ? 'Mixed' : fb;
		};
		f.appendChild( colorField( 'Color', fill, mixed( fill, d.fill ), function ( v ) {
			E.setSelected( { fill: v } );
			patchPreview( '.wpmp-area', 'f', v );
		} ) );
		f.appendChild( colorField( 'Hover color', hover, mixed( hover, d.hover ), function ( v ) {
			E.setSelected( { hover: v } );
			patchPreview( '.wpmp-area', 'h', v );
		} ) );
		f.appendChild( colorField( 'Label color', lc, mixed( lc, packColor( 'label' ) ), function ( v ) {
			E.setSelected( { labelColor: v } );
			patchPreview( '.wpmp-label', 'l', v );
		} ) );
		f.appendChild( colorField( 'Label hover color', lh, mixed( lh, packColor( 'labelHover' ) ), function ( v ) {
			E.setSelected( { labelHover: v } );
			patchPreview( '.wpmp-label', 'lh', v );
		} ) );

		var tips = S.sel.map( function ( id ) {
			return tipText( tipOf( area( id ), areaById[ id ].name ) );
		} );
		var tipMixed = tips.some( function ( t ) {
			return t !== tips[ 0 ];
		} );
		var tipReset = h( 'p', { 'class': 'wpmp-tip-reset' }, [ h( 'button', { type: 'button', 'class': 'button-link', text: multi ? 'Use the default tooltips (the names in capitals)' : 'Use the default tooltip (' + ( defaultTooltip( areaById[ S.sel[ 0 ] ].name ) || 'none' ) + ')', onclick: function () {
			setAreas( S.sel, { tooltip: null } );
			renderForm();
		} } ) ] );
		var syncTipReset = function () {
			tipReset.hidden = ! S.sel.some( function ( id ) {
				return typeof area( id ).tooltip === 'string';
			} );
		};
		f.appendChild( tooltipField( tips[ 0 ], function ( v ) {
			setEach( S.sel, function ( id ) {
				return { tooltip: tipStore( v, defaultTooltip( areaById[ id ].name ) ) };
			} );
			syncTipReset();
		}, { mixed: tipMixed } ) );
		syncTipReset();
		f.appendChild( tipReset );

		var actions = [ [ 'none', 'Nothing' ], [ 'link', 'Open a link' ] ];
		E.hooks.areaFields.forEach( function ( hk ) {
			if ( hk.actions ) {
				actions = actions.concat( hk.actions );
			}
		} );
		var action = common( 'action' ) || ( common( 'action' ) === undefined && multi ? '' : 'none' );
		var opts = action === '' ? [ [ '', '— Mixed —' ] ].concat( actions ) : actions;
		f.appendChild( selectField( 'When clicked', action, opts, function ( v ) {
			if ( v === '' ) {
				return;
			}
			E.setSelected( { action: v === 'none' ? null : v } );
			renderForm();
		} ) );
		if ( action === 'link' ) {
			var url = common( 'url' );
			f.appendChild( textField( 'Link', url, function ( v ) {
				E.setSelected( { url: v.trim() || null } );
			}, { type: 'url', placeholder: multi && url === undefined ? 'Mixed' : 'https://' } ) );
			var target = common( 'target' ) || '_self';
			f.appendChild( selectField( 'Open link in', target, [ [ '_self', 'Same tab' ], [ '_blank', 'New tab' ] ], function ( v ) {
				E.setSelected( { target: v === '_blank' ? '_blank' : null } );
			} ) );
		}
		E.hooks.areaFields.forEach( function ( hk ) {
			if ( hk.render ) {
				hk.render( f, { multi: multi, action: action, sel: S.sel } );
			}
		} );

		var active = common( 'active' ) !== false;
		f.appendChild( checkField( 'Active', active, function ( v ) {
			E.setSelected( { active: v ? null : false } );
		}, 'Inactive ' + D.areaNouns + ' are grayed out and ignore the mouse: no hover, tooltip or click.' ) );
		f.appendChild( checkField( 'Hide on the map', !! common( 'hidden' ), function ( v ) {
			E.setSelected( { hidden: v ? true : null } );
		} ) );
		f.appendChild( h( 'button', { type: 'button', 'class': 'button-link wpmp-reset-area', text: 'Reset ' + ( multi ? 'these ' + D.areaNouns : 'this ' + D.areaNoun ) + ' to defaults', onclick: function () {
			S.sel.forEach( function ( id ) {
				delete S.record.areas[ id ];
			} );
			changed( { panel: true } );
		} } ) );
	}
	E.renderForm = renderForm;

	/** Instant color feedback before the server preview arrives. */
	function patchPreview( sel, v, color ) {
		S.sel.forEach( function ( id ) {
			var nodes = previewEl.querySelectorAll( sel + '[data-area="' + id + '"]' );
			for ( var i = 0; i < nodes.length; i++ ) {
				if ( color ) {
					nodes[ i ].style.setProperty( '--' + v, color );
				} else {
					nodes[ i ].style.removeProperty( '--' + v );
				}
			}
		} );
	}

	/* ---------- Settings tab ---------- */

	function panelSettings( p ) {
		var d = S.record.defaults;
		var df = D.state.record.defaults;
		var section = function ( title ) {
			p.appendChild( h( 'h2', { 'class': 'wpmp-section', text: title } ) );
		};
		var setD = function ( key ) {
			return function ( v ) {
				setPath( 'defaults.' + key, v === null ? defaultsOf( key ) : v );
			};
		};
		section( 'Colors' );
		p.appendChild( colorField( cap( D.areaNoun ) + ' color', d.fill, defaultsOf( 'fill' ), setD( 'fill' ) ) );
		p.appendChild( colorField( 'Hover color', d.hover, defaultsOf( 'hover' ), setD( 'hover' ) ) );
		p.appendChild( colorField( 'Border color', d.border, defaultsOf( 'border' ), setD( 'border' ) ) );
		p.appendChild( textField( 'Border width', d.borderWidth, function ( v ) {
			setPath( 'defaults.borderWidth', parseFloat( v ) || 0 );
		}, { type: 'number', min: 0, max: 5, step: 0.25 } ) );
		p.appendChild( colorField( 'Inactive color', d.inactive, defaultsOf( 'inactive' ), setD( 'inactive' ) ) );
		if ( D.hasLakes ) {
			p.appendChild( colorField( 'Lakes color', d.lakes, defaultsOf( 'lakes' ), setD( 'lakes' ) ) );
			p.appendChild( checkField( 'Hide lakes', ! S.record.layers.lakes, function ( v ) {
				setPath( 'layers.lakes', ! v );
			}, 'Lakes use the border color and width.' ) );
		}
		p.appendChild( colorField( 'Background', d.bg, 'transparent', function ( v ) {
			setPath( 'defaults.bg', v || '' );
		} ) );

		section( 'Tooltips' );
		p.appendChild( colorField( 'Tooltip background', S.record.tooltip.bg, '#FFFFFF', function ( v ) {
			setPath( 'tooltip.bg', v || '#FFFFFF' );
		} ) );
		p.appendChild( colorField( 'Tooltip text', S.record.tooltip.color, '#1D2327', function ( v ) {
			setPath( 'tooltip.color', v || '#1D2327' );
		} ) );

		section( 'Layers' );
		p.appendChild( checkField( 'Labels', S.record.layers.labels, function ( v ) {
			setPath( 'layers.labels', v );
		} ) );
		if ( D.hasCallout ) {
			p.appendChild( checkField( 'Callout boxes for small ' + D.areaNouns, S.record.layers.callouts, function ( v ) {
				setPath( 'layers.callouts', v );
			} ) );
		}
		E.hooks.settings.forEach( function ( fn ) {
			fn( p, section );
		} );

		section( 'Behavior' );
		p.appendChild( selectField( 'On phones and tablets', S.record.mobileTap, [
			[ 'tooltip-then-action', 'First tap shows the tooltip, second tap opens' ],
			[ 'action-first', 'One tap opens the link or popup' ]
		], function ( v ) {
			setPath( 'mobileTap', v );
		}, D.areaNouns.charAt( 0 ).toUpperCase() + D.areaNouns.slice( 1 ) + ' without a tooltip always open on the first tap.' ) );
		if ( D.portrait ) {
			p.appendChild( textField( 'Maximum map height (px)', S.record.maxHeight || '', function ( v ) {
				setPath( 'maxHeight', Math.max( 0, Math.min( 10000, parseInt( v, 10 ) || 0 ) ) );
			}, { type: 'number', min: 0, max: 10000, step: 1, help: 'Leave blank or use 0 for automatic height. The map stays centered in the full available width.' } ) );
		}
		if ( D.credit === 'always_on' ) {
			p.appendChild( checkField( 'Show "Interactive map by WP Map Plugins" credit link', true, function () {}, 'The credit link is part of this free version.', true ) );
		} else {
			p.appendChild( checkField( 'Show a small "Interactive map by WP Map Plugins" credit link', !! S.record.credit, function ( v ) {
				setPath( 'credit', v );
			}, 'Optional, off by default. Thank you if you turn it on.' ) );
		}

		section( 'Editor' );
		p.appendChild( selectField( 'Saving', S.mode, [ [ 'auto', 'Save drafts automatically' ], [ 'manual', 'Save drafts manually' ] ], function ( v ) {
			S.mode = v;
			if ( window.localStorage ) {
				window.localStorage.setItem( MODE_KEY, v );
			}
			if ( v === 'auto' && S.dirty ) {
				saveDraft();
			}
			updateStatus();
		}, 'Either way, visitors only see changes after you click Publish.' ) );
		if ( D.deleteData !== null && D.deleteData !== undefined ) {
			p.appendChild( checkField( 'Delete all maps when the plugin is deleted', !! D.deleteData, function ( v ) {
				apiFetch( { path: '/wpmp/v1/products/' + D.product + '/settings', method: 'POST', data: { deleteData: !! v } } ).then( function ( r ) {
					D.deleteData = r.deleteData;
					notice( r.deleteData ? 'Your maps will be deleted together with the plugin.' : 'Your maps will be kept if the plugin is deleted.', 'success' );
				} ).catch( function ( err ) {
					notice( err.message || 'Could not save the setting.', 'error' );
				} );
			}, 'Off by default, so reinstalling or upgrading keeps your maps.' ) );
		}

		section( 'Restore default' );
		p.appendChild( h( 'p', { 'class': 'wpmp-help', text: 'Undo every edit on this map and start again from the original look. You can still discard it before publishing.' } ) );
		p.appendChild( h( 'p', { 'class': 'wpmp-restore' }, [ h( 'button', { type: 'button', 'class': 'button button-secondary wpmp-restore__btn', text: 'Restore default', onclick: restoreDefault } ) ] ) );
	}

	/** Pack label colors (labels have no map-wide color setting). */
	function packColor( key ) {
		return ( D.packColors || {} )[ key ] || '';
	}

	function defaultsOf( key ) {
		var base = ( D.packDefaults || {} )[ key ];
		return base || ( D.state.published && D.state.published.defaults && D.state.published.defaults[ key ] ) || S.record.defaults[ key ];
	}

	/* ---------- Import / export tab ---------- */

	function download( name, text, type ) {
		var blob = new Blob( [ text ], { type: type } );
		var a = h( 'a', { href: URL.createObjectURL( blob ), download: name } );
		document.body.appendChild( a );
		a.click();
		setTimeout( function () {
			URL.revokeObjectURL( a.href );
			a.remove();
		}, 500 );
	}

	function readFile( input ) {
		return new Promise( function ( resolve, reject ) {
			var file = input.files && input.files[ 0 ];
			if ( ! file ) {
				reject( new Error( 'No file chosen.' ) );
				return;
			}
			if ( file.size > 2 * 1024 * 1024 ) {
				reject( new Error( 'That file is larger than 2 MB.' ) );
				return;
			}
			var r = new FileReader();
			r.onload = function () {
				resolve( r.result );
			};
			r.onerror = reject;
			r.readAsText( file );
		} );
	}

	function slug() {
		return ( S.state.title || D.prefix ).toLowerCase().replace( /[^a-z0-9]+/g, '-' ).replace( /^-|-$/g, '' );
	}

	function panelIO( p ) {
		p.appendChild( h( 'h2', { 'class': 'wpmp-section', text: 'JSON: all settings' } ) );
		p.appendChild( h( 'p', { 'class': 'wpmp-help', text: 'A complete copy of this map (including unpublished changes): colors, ' + D.areaNouns + ' and every other setting. Use it as a backup or to move the map to another site.' } ) );
		p.appendChild( h( 'div', { 'class': 'wpmp-io-row' }, [
			h( 'button', { type: 'button', 'class': 'button', text: 'Export JSON', onclick: function () {
				var go = S.dirty ? saveDraft() : Promise.resolve();
				go.then( function () {
					return apiFetch( { path: path( '/export' ) } );
				} ).then( function ( data ) {
					download( slug() + '.json', JSON.stringify( data, null, 2 ), 'application/json' );
				} );
			} } )
		] ) );
		var jf = h( 'input', { type: 'file', accept: '.json,application/json', 'aria-label': 'JSON export file' } );
		p.appendChild( h( 'div', { 'class': 'wpmp-io-row' }, [ jf,
			h( 'button', { type: 'button', 'class': 'button', text: 'Import JSON', onclick: function () {
				readFile( jf ).then( function ( text ) {
					var data;
					try {
						data = JSON.parse( text );
					} catch ( err ) {
						throw new Error( 'That file is not valid JSON.' );
					}
					return apiFetch( { path: path( '/import' ), method: 'POST', data: { data: data } } );
				} ).then( function ( state ) {
					E.applyState( state );
					notice( 'Imported as a draft. Check the map, then Publish.', 'success' );
				} ).catch( function ( err ) {
					notice( err.message || 'Import failed.', 'error' );
				} );
			} } )
		] ) );
		p.appendChild( h( 'p', { 'class': 'wpmp-help', text: 'The import replaces this map\u2019s settings as a draft; nothing changes for visitors until you publish.' } ) );

		var noun = D.areaNouns;
		p.appendChild( h( 'h2', { 'class': 'wpmp-section', text: 'CSV: ' + noun } ) );
		p.appendChild( h( 'p', { 'class': 'wpmp-help', text: 'A spreadsheet with one row per ' + D.areaNoun + ' and its current settings (opens in Excel, Numbers or Google Sheets). Edit it, then import it here: rows are matched by ID or name and empty cells keep the current value.' } ) );
		p.appendChild( h( 'div', { 'class': 'wpmp-io-row' }, [
			h( 'button', { type: 'button', 'class': 'button', text: 'Export CSV', onclick: function () {
				download( slug() + '-' + noun + '.csv', areasCsv(), 'text/csv;charset=utf-8' );
			} } )
		] ) );
		var cf = h( 'input', { type: 'file', accept: '.csv,.txt,text/csv', 'aria-label': 'CSV file of ' + noun } );
		p.appendChild( h( 'div', { 'class': 'wpmp-io-row' }, [ cf,
			h( 'button', { type: 'button', 'class': 'button', text: 'Import CSV', onclick: function () {
				importCsv( 'areas', cf );
			} } )
		] ) );
		csvMessage( p, 'areas' );
		p.appendChild( h( 'p', { 'class': 'wpmp-help', text: 'Columns: ' + areaCsvColumns().join( ', ' ) + '. Header names are not case-sensitive. ' + ( D.features.tooltip_rich ? 'Tooltips may use bold, italic, underline, color, lists and images (HTML); ' : 'Tooltips are one line of plain text (up to 30 characters); ' ) + 'an empty tooltip means the default (the name in capitals) and \u201cnone\u201d means no tooltip.' } ) );
	}

	/* ---------- CSV (areas here; premium adds pins) ---------- */

	function areaCsvColumns() {
		return [ 'id', 'name', 'fill', 'hover', 'labelColor', 'labelHover', 'tooltip', 'action', 'url', 'target', 'active' ].concat( E.hooks.csvColumns.map( function ( c ) {
			return c.key;
		} ) );
	}

	function areasCsv() {
		var rows = [ areaCsvColumns() ];
		sortedAreas.forEach( function ( a ) {
			var s = area( a.id );
			rows.push( [ a.id, a.name, s.fill, s.hover, s.labelColor, s.labelHover, csvTip( s.tooltip ), s.action, s.url, s.target === '_blank' ? 'new' : s.target ? 'same' : '', s.active === false ? 'no' : 'yes' ].concat( E.hooks.csvColumns.map( function ( c ) {
				return c.get( a.id, s );
			} ) ) );
		} );
		return csvText( rows );
	}

	// Missing tooltip: the default (empty cell); '' (no tooltip): "none".
	function csvTip( t ) {
		return t === '' ? 'none' : t;
	}

	// UTF-8 with a BOM and CRLF line ends, so Excel opens it with the right characters.
	function csvText( rows ) {
		return '\ufeff' + rows.map( function ( r ) {
			return r.map( csvCell ).join( ',' );
		} ).join( '\r\n' ) + '\r\n';
	}

	function csvCell( v ) {
		v = v === undefined || v === null ? '' : String( v );
		return /[",\r\n]/.test( v ) ? '"' + v.replace( /"/g, '""' ) + '"' : v;
	}

	/*
	 * Decode a CSV file: UTF-8 or UTF-16 (with a BOM, as Excel's "Unicode text"
	 * saves it), UTF-8 without a BOM, else a legacy Windows code page (Arabic
	 * windows-1256 when the text is mostly Arabic, otherwise windows-1252).
	 */
	function decodeCsv( buf ) {
		var b = new Uint8Array( buf );
		var dec = function ( enc, fatal ) {
			return new TextDecoder( enc, { fatal: !! fatal } ).decode( b );
		};
		if ( b[ 0 ] === 0xFF && b[ 1 ] === 0xFE ) {
			return dec( 'utf-16le' );
		}
		if ( b[ 0 ] === 0xFE && b[ 1 ] === 0xFF ) {
			return dec( 'utf-16be' );
		}
		// UTF-16 without a BOM: every other byte is zero in ASCII text.
		var zeros = [ 0, 0 ];
		for ( var i = 0; i < Math.min( b.length, 400 ); i++ ) {
			if ( b[ i ] === 0 ) {
				zeros[ i % 2 ]++;
			}
		}
		if ( zeros[ 1 ] > 20 && zeros[ 0 ] === 0 ) {
			return dec( 'utf-16le' );
		}
		if ( zeros[ 0 ] > 20 && zeros[ 1 ] === 0 ) {
			return dec( 'utf-16be' );
		}
		try {
			return dec( 'utf-8', true );
		} catch ( e ) {
			var ar = dec( 'windows-1256' );
			var arabic = ( ar.match( /[\u0600-\u06FF]/g ) || [] ).length;
			var other = ( ar.match( /[^\x00-\x7F]/g ) || [] ).length;
			return arabic * 2 > other ? ar : dec( 'windows-1252' );
		}
	}

	function readCsv( input ) {
		return new Promise( function ( resolve, reject ) {
			var file = input.files && input.files[ 0 ];
			if ( ! file ) {
				reject( new Error( 'Choose a CSV file first.' ) );
				return;
			}
			if ( file.size > 2 * 1024 * 1024 ) {
				reject( new Error( 'That file is larger than 2 MB.' ) );
				return;
			}
			var r = new FileReader();
			r.onload = function () {
				try {
					resolve( decodeCsv( r.result ) );
				} catch ( err ) {
					reject( new Error( 'That file could not be read as text.' ) );
				}
			};
			r.onerror = reject;
			r.readAsArrayBuffer( file );
		} );
	}

	// The result of the last CSV import stays in the panel until the next one (or Dismiss).
	S.csvMsg = {};
	function csvMessage( p, kind ) {
		var m = S.csvMsg[ kind ];
		if ( ! m ) {
			return;
		}
		p.appendChild( h( 'div', { 'class': 'wpmp-io-msg wpmp-io-msg--' + m.type, role: m.type === 'error' ? 'alert' : 'status' }, [
			h( 'p', { text: m.text } ),
			h( 'button', { type: 'button', 'class': 'button-link', text: 'Dismiss', onclick: function () {
				delete S.csvMsg[ kind ];
				renderPanel();
			} } )
		] ) );
	}

	function importCsv( kind, input ) {
		delete S.csvMsg[ kind ];
		var go = S.dirty ? saveDraft() : Promise.resolve();
		return go.then( function () {
			return readCsv( input );
		} ).then( function ( text ) {
			return apiFetch( { path: path( '/import-csv' ), method: 'POST', data: { csv: text, kind: kind } } );
		} ).then( function ( state ) {
			if ( state && state.csvError ) {
				throw new Error( state.csvError );
			}
			var r = state.report || { updated: 0, skipped: [] };
			var what = kind === 'areas' ? ( r.updated === 1 ? D.areaNoun : D.areaNouns ) : ( r.updated === 1 ? 'pin' : 'pins' );
			S.csvMsg[ kind ] = {
				type: r.skipped.length ? 'warning' : 'success',
				text: r.updated + ' ' + what + ' imported as a draft' + ( r.skipped.length ? '; skipped row' + ( r.skipped.length > 1 ? 's ' : ' ' ) + r.skipped.join( ', ' ) + ( r.why ? ' (' + r.why + ')' : '' ) : '' ) + '. Check the map, then Publish.'
			};
			E.applyState( state );
		} ).catch( function ( err ) {
			S.csvMsg[ kind ] = { type: 'error', text: ( err && err.message ) || 'Import failed.' };
			renderPanel();
		} );
	}

	E.csvCell = csvCell;
	E.csvText = csvText;
	E.csvTip = csvTip;
	E.csvMessage = csvMessage;
	E.importCsv = importCsv;
	E.decodeCsv = decodeCsv;
	E.slug = slug;
	E.download = download;
	E.readFile = readFile;

	/* ---------- Premium features tab (free builds: information only) ---------- */

	function panelPremium( p ) {
		var n = D.areaNoun;
		var feats = [
			[ 'zoom', 'Zoom and pan', [ 'Let visitors zoom into the map with ', zoomChip(), ' buttons. They can also pinch, or Ctrl + scroll, and drag to pan.' ] ],
			[ 'tooltips', 'Rich tooltips', 'Formatted tooltips with bold, colors, lists and a small image (free has a one-line text tooltip).' ],
			[ 'popups', 'Popups', 'Open a popup (modal window) with formatted text, images, links and video when a ' + n + ' is clicked.' ],
			[ 'pins', 'Pins', 'Mark places anywhere on the map with 20 built-in icons or your own image or SVG icon, each with its own tooltip, link or popup.' ],
			[ 'legend', 'Legend', 'Explain what your colors mean with a legend under the map.' ],
			[ 'regions', 'Regions', 'Group ' + D.areaNouns + ' into regions that highlight together and share a color, tooltip and click.' ],
			[ 'maps', 'Several maps', 'Create as many maps as you need, each with its own colors, links and information, and show several on one page.' ],
			[ 'labels', 'Custom labels and fonts', 'Change the text on the map, and the label font, size and weight.' ],
			[ 'css', 'CSS classes', 'Add your own CSS class to any ' + n + ' or pin for custom styling.' ]
		];
		var shots = D.premiumShots || {};
		p.appendChild( h( 'p', { 'class': 'wpmp-premium-intro', text: 'Everything in this free version keeps working. Premium adds:' } ) );
		p.appendChild( h( 'ul', { 'class': 'wpmp-feats' }, feats.map( function ( f ) {
			var shot = shots[ f[ 0 ] ];
			var btn = null;
			if ( shot ) {
				btn = h( 'button', { type: 'button', 'class': 'wpmp-shot-link', 'aria-label': 'Screenshot: ' + f[ 1 ], 'data-tip': 'Screenshot', onclick: function ( e ) {
					lightbox( shot, f[ 1 ], e.currentTarget );
				}, onmouseenter: tipAlign, onfocus: tipAlign } );
				btn.innerHTML = SHOT_ICON;
			}
			return h( 'li', { 'data-feature': f[ 0 ] }, [ h( 'strong', { text: f[ 1 ] } ), ' ' ].concat( f[ 2 ], shot ? [ ' ', btn ] : [] ) );
		} ) ) );
		var links = [ h( 'a', { 'class': 'button button-primary', href: D.premiumUrl, target: '_blank', rel: 'noopener', text: 'Get Premium' } ) ];
		if ( D.demoUrl ) {
			links.push( ' ' );
			links.push( h( 'a', { 'class': 'button', href: D.demoUrl, target: '_blank', rel: 'noopener', text: 'See the demo' } ) );
		}
		p.appendChild( h( 'p', {}, links ) );
		p.appendChild( h( 'p', { 'class': 'wpmp-help', text: 'Your maps and settings carry over when you install Premium.' } ) );
	}

	/**
	 * Keep the "Screenshot" hover tip inside the settings panel: centered on
	 * the icon, or anchored to its right / left side near a panel edge.
	 */
	function tipAlign( e ) {
		var b = e.currentTarget;
		var panel = b.closest( '.wpmp-panel' ) || document.documentElement;
		var pr = panel.getBoundingClientRect();
		var r = b.getBoundingClientRect();
		var half = 48; // About half the tip width ("Screenshot", 12px) plus a margin.
		var cx = r.left + r.width / 2;
		b.classList.toggle( 'wpmp-shot-link--end', cx + half > pr.left + panel.clientWidth - 4 );
		b.classList.toggle( 'wpmp-shot-link--start', cx - half < pr.left + 4 );
	}

	/** Camera in corner brackets (decorative; the button carries the label). */
	var SHOT_ICON = '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
		'<path d="M3 7V5a2 2 0 0 1 2-2h2M17 3h2a2 2 0 0 1 2 2v2M21 17v2a2 2 0 0 1-2 2h-2M7 21H5a2 2 0 0 1-2-2v-2"/>' +
		'<path d="M7 9h2l1-1.5h4L15 9h2v7H7z"/><circle cx="12" cy="12.5" r="2"/></svg>';

	/**
	 * The [ + / − ] chip: never wraps inside.
	 *
	 * @return {Element} Chip.
	 */
	function zoomChip() {
		return h( 'span', { 'class': 'wpmp-keys', text: '+ / \u2212' } );
	}
	E.zoomChip = zoomChip;

	/** Screenshot lightbox (native dialog: Esc, focus trap and backdrop). */
	function lightbox( shot, title, opener ) {
		var dlg = document.createElement( 'dialog' );
		dlg.className = 'wpmp-lightbox';
		dlg.setAttribute( 'aria-label', 'Screenshot: ' + title );
		var close = function () {
			dlg.close();
		};
		var img = h( 'img', { src: shot.url, alt: 'Screenshot: ' + title, decoding: 'async' } );
		if ( shot.w && shot.h ) {
			// Reserve the space (no jump while it loads); CSS scales it down to fit, never up.
			img.setAttribute( 'width', shot.w );
			img.setAttribute( 'height', shot.h );
		}
		dlg.appendChild( h( 'button', { type: 'button', 'class': 'wpmp-lightbox__close', 'aria-label': 'Close', onclick: close }, [ h( 'span', { 'aria-hidden': 'true', text: '\u00D7' } ) ] ) );
		dlg.appendChild( h( 'figure', {}, [ img, h( 'figcaption', {}, [ h( 'strong', { text: title } ), shot.caption ? ' \u2013 ' + shot.caption : null ] ) ] ) );
		dlg.addEventListener( 'click', function ( e ) {
			if ( e.target === dlg ) {
				close();
			}
		} );
		dlg.addEventListener( 'close', function () {
			dlg.remove();
			if ( opener && opener.focus ) {
				opener.focus();
			}
		} );
		document.body.appendChild( dlg );
		if ( dlg.showModal ) {
			dlg.showModal();
		} else {
			window.open( shot.url, '_blank', 'noopener' );
			dlg.remove();
		}
	}

	/* ---------- Preview interaction ---------- */

	function bindPreview() {
		// map.js already stops left clicks from navigating in the preview;
		// stop middle clicks and the context-menu route too.
		previewEl.addEventListener( 'auxclick', function ( e ) {
			if ( e.target.closest && e.target.closest( 'a' ) ) {
				e.preventDefault();
			}
		} );
	}

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( S.dirty || S.saving ) {
			if ( S.mode === 'auto' && ! S.saving ) {
				saveDraft();
			}
			e.preventDefault();
			e.returnValue = '';
		}
	} );

	function init() {
		buildShell();
		renderAll();
		mountPreview();
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
