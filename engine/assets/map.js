/*!
 * WP Map Engine - front-end behavior (vanilla JS, no dependencies).
 * Tooltips, hover linking of callouts/labels, mobile tap logic and keyboard.
 * One delegated Pointer Events listener set per map instance.
 */
( function () {
	'use strict';

	var api = window.wpmpMaps = window.wpmpMaps || {};
	api.instances = api.instances || [];
	api.hooks = api.hooks || {};

	function closest( el, sel, root ) {
		while ( el && el !== root && el.nodeType === 1 ) {
			if ( el.matches && el.matches( sel ) ) {
				return el;
			}
			el = el.parentNode;
		}
		return null;
	}

	function isTouch( type ) {
		return type === 'touch' || type === 'pen';
	}

	/**
	 * One map instance.
	 *
	 * @param {HTMLElement} el Wrapper.
	 */
	function MapInstance( el ) {
		var cfgEl = el.querySelector( 'script.wpmp-config' );
		this.el = el;
		this.cfg = cfgEl ? JSON.parse( cfgEl.textContent || '{}' ) : {};
		this.stage = el.querySelector( '.wpmp-stage' );
		this.svg = el.querySelector( 'svg.wpmp-svg' );
		this.tip = el.querySelector( '.wpmp-tooltip' );
		this.armed = null; // Key of the item whose tooltip was opened by a tap.
		this.current = null;
		this.pointer = 'mouse';
		this.tipByTouch = false;
		el.wpmpMap = this;
		// The editor preview binds everything too (it must behave exactly
		// like the front end); only click actions are skipped there.
		this.preview = !! this.cfg.editor;
		this.bind();
		var mount = api.hooks.mount || [];
		for ( var i = 0; i < mount.length; i++ ) {
			mount[ i ]( this );
		}
	}

	MapInstance.prototype.bind = function () {
		var self = this;
		var stage = this.stage;
		stage.addEventListener( 'pointerdown', function ( e ) {
			self.pointer = e.pointerType || 'mouse';
		} );
		stage.addEventListener( 'pointerover', function ( e ) {
			if ( isTouch( e.pointerType ) ) {
				return;
			}
			var t = self.target( e.target );
			if ( t ) {
				self.enter( t, e );
			}
		} );
		stage.addEventListener( 'pointerout', function ( e ) {
			if ( isTouch( e.pointerType ) ) {
				return;
			}
			var t = self.target( e.target );
			var to = self.target( e.relatedTarget );
			if ( t && ( ! to || to.key !== t.key ) ) {
				self.leave();
			}
		} );
		stage.addEventListener( 'pointermove', function ( e ) {
			if ( ! isTouch( e.pointerType ) && self.current && ! self.tip.hidden ) {
				self.placeAtPointer( e );
			}
		} );
		stage.addEventListener( 'click', function ( e ) {
			self.click( e );
		} );
		stage.addEventListener( 'focusin', function ( e ) {
			var t = self.target( e.target );
			if ( t ) {
				self.enter( t, null );
			}
		} );
		stage.addEventListener( 'focusout', function ( e ) {
			var to = self.target( e.relatedTarget );
			if ( ! to ) {
				self.leave();
			}
		} );
		stage.addEventListener( 'keydown', function ( e ) {
			if ( e.key === ' ' && closest( e.target, 'a[role="button"]', stage ) ) {
				e.preventDefault();
				e.target.click();
			}
			if ( e.key === 'Escape' ) {
				self.leave();
			}
		} );
	};

	/**
	 * Resolve an event target to an interactive item.
	 *
	 * @param {Element} node Node.
	 * @return {Object|null} { key, kind, id, data }
	 */
	MapInstance.prototype.target = function ( node ) {
		if ( ! node || ! this.stage.contains( node ) ) {
			return null;
		}
		var pin = closest( node, '[data-pin]', this.stage );
		if ( pin ) {
			var pid = pin.getAttribute( 'data-pin' );
			var pd = this.cfg.pins && this.cfg.pins[ pid ];
			return pd ? { key: 'pin:' + pid, kind: 'pin', id: pid, data: pd, el: pin } : null;
		}
		var a = closest( node, '[data-area]', this.stage );
		if ( ! a ) {
			var link = closest( node, 'a.wpmp-link', this.stage );
			a = link ? link.querySelector( '[data-area]' ) : null;
		}
		if ( ! a ) {
			return null;
		}
		var id = a.getAttribute( 'data-area' );
		var d = this.cfg.areas && this.cfg.areas[ id ];
		return d ? { key: 'area:' + id, kind: 'area', id: id, data: d, el: a } : null;
	};

	/** Elements to highlight together for an item. */
	MapInstance.prototype.related = function ( t ) {
		if ( api.hooks.related ) {
			var r = api.hooks.related( this, t );
			if ( r ) {
				return r;
			}
		}
		if ( t.kind === 'pin' ) {
			return [ t.el ];
		}
		return this.svg.querySelectorAll( '[data-area="' + t.id + '"]' );
	};

	MapInstance.prototype.hasTip = function ( t ) {
		return !! t.data.t;
	};

	MapInstance.prototype.highlight = function ( t ) {
		var prev = this.svg.querySelectorAll( '.is-hover' );
		for ( var i = 0; i < prev.length; i++ ) {
			prev[ i ].classList.remove( 'is-hover' );
		}
		if ( t ) {
			var els = this.related( t );
			for ( var j = 0; j < els.length; j++ ) {
				els[ j ].classList.add( 'is-hover' );
			}
		}
	};

	MapInstance.prototype.enter = function ( t, e ) {
		this.current = t;
		this.highlight( t );
		if ( this.showTip( t ) ) {
			this.tipByTouch = false;
			if ( e ) {
				this.placeAtPointer( e );
			} else {
				this.placeNear( t );
			}
		}
	};

	MapInstance.prototype.leave = function () {
		this.current = null;
		this.armed = null;
		this.highlight( null );
		this.hideTip();
	};

	/** Fill the tooltip; returns false when there is nothing to show. */
	MapInstance.prototype.showTip = function ( t ) {
		var tip = this.tip;
		if ( ! this.hasTip( t ) ) {
			this.hideTip();
			return false;
		}
		if ( ! ( api.hooks.tooltip && api.hooks.tooltip( this, t, tip ) ) ) {
			// Server-sanitized rich text (wp_kses allowlist).
			if ( tip.wpmpKey !== t.key || tip.wpmpHtml !== t.data.t ) {
				tip.innerHTML = t.data.t;
				tip.wpmpKey = t.key;
				tip.wpmpHtml = t.data.t;
			}
		}
		tip.hidden = false;
		return true;
	};

	/**
	 * A tooltip with an image aligned left or right: make it wide enough for
	 * the longest text line beside the image. Browsers size it as if only the
	 * first line sat beside the float, so "John Smith / Sales Rep / phone"
	 * would wrap the phone number under a narrow tooltip.
	 */
	MapInstance.prototype.fitTip = function () {
		var tip = this.tip;
		var img = tip.querySelector( 'img.alignleft, img.alignright' );
		var key = img ? tip.innerHTML + '|' + this.stage.clientWidth + '|' + img.offsetWidth : '';
		if ( tip.wpmpFit === key ) {
			return;
		}
		tip.wpmpFit = key;
		tip.style.width = '';
		if ( ! img ) {
			return;
		}
		tip.style.left = '0px';
		var natural = tip.offsetWidth;
		tip.classList.add( 'wpmp-tooltip--measure' );
		tip.style.width = 'max-content';
		var text = tip.offsetWidth;
		tip.classList.remove( 'wpmp-tooltip--measure' );
		var want = Math.ceil( text + img.offsetWidth + 10 ) + 1;
		tip.style.width = want > natural ? want + 'px' : '';
	};

	MapInstance.prototype.hideTip = function () {
		this.tip.hidden = true;
		this.tipByTouch = false;
	};

	MapInstance.prototype.placeAtPointer = function ( e ) {
		var r = this.stage.getBoundingClientRect();
		this.place( e.clientX - r.left, e.clientY - r.top, 22 );
	};

	/** Place the tooltip beside the item, not under the finger. */
	MapInstance.prototype.placeNear = function ( t ) {
		var r = this.stage.getBoundingClientRect();
		var b = t.el.getBoundingClientRect();
		var x = b.left + b.width / 2 - r.left;
		var top = b.top - r.top;
		this.tip.style.left = '0px';
		this.fitTip();
		var tipH = this.tip.offsetHeight;
		var tipW = this.tip.offsetWidth;
		var y = top - tipH - 10;
		if ( y < 0 ) {
			y = b.bottom - r.top + 10;
		}
		this.setPos( x - tipW / 2, y );
	};

	/**
	 * Tooltip below and to the right of the pointer, so the hand cursor never
	 * covers it. It moves to the left of the pointer when it would run past the
	 * right edge of the map or the window, and above the pointer only when it
	 * would run past the bottom of the window.
	 */
	MapInstance.prototype.place = function ( x, y, gap ) {
		// Measure at the left edge, so the width is the content's own width
		// (up to the max) and not squeezed by the last position near the edge.
		this.tip.style.left = '0px';
		this.fitTip();
		var tipW = this.tip.offsetWidth;
		var tipH = this.tip.offsetHeight;
		var sr = this.stage.getBoundingClientRect();
		var limit = ( window.innerHeight || document.documentElement.clientHeight ) - 4;
		var right = Math.min( this.stage.clientWidth, ( window.innerWidth || document.documentElement.clientWidth ) - 4 - sr.left );
		// A zoomed map clips its stage; then the stage bottom is the limit too.
		if ( window.getComputedStyle && window.getComputedStyle( this.stage ).overflow !== 'visible' ) {
			limit = Math.min( limit, sr.bottom );
		}
		var left = x + 12;
		if ( left + tipW > right && x - 8 - tipW >= 0 ) {
			left = x - 8 - tipW;
		}
		var top = y + gap;
		if ( sr.top + top + tipH > limit && y - tipH - 10 >= 0 ) {
			top = y - tipH - 10;
		}
		this.setPos( left, top );
	};

	MapInstance.prototype.setPos = function ( left, top ) {
		var w = this.stage.clientWidth;
		var tipW = this.tip.offsetWidth;
		left = Math.max( 0, Math.min( left, w - tipW ) );
		this.tip.style.left = Math.round( left ) + 'px';
		this.tip.style.top = Math.round( top ) + 'px';
	};

	/**
	 * Click / tap. Desktop: hover shows the tooltip, click acts. Touch: with
	 * "tooltip-then-action" the first tap on an item with a tooltip shows it
	 * and the second tap on the same item acts; "action-first" acts at once.
	 * Items without a tooltip act on the first tap. Whatever the action, the
	 * tooltip closes as soon as the item is clicked (or acted on by a tap).
	 */
	MapInstance.prototype.click = function ( e ) {
		var t = this.target( e.target );
		if ( ! t ) {
			return;
		}
		var type = e.pointerType || this.pointer;
		var action = t.data.a || 'none';
		this.pointer = 'mouse';

		if ( isTouch( type ) ) {
			var tipFirst = this.cfg.mobileTap !== 'action-first' && this.hasTip( t );
			if ( ( action === 'none' || tipFirst ) && this.armed !== t.key ) {
				e.preventDefault();
				this.current = t;
				this.armed = t.key;
				this.highlight( t );
				if ( this.showTip( t ) ) {
					this.tipByTouch = true;
					this.placeNear( t );
				}
				return;
			}
			if ( action === 'none' ) {
				// Second tap on a tooltip-only item closes it.
				e.preventDefault();
				this.leave();
				return;
			}
		}
		this.armed = null;
		this.hideTip();
		if ( action === 'none' || this.preview ) {
			e.preventDefault();
			if ( isTouch( type ) ) {
				this.leave();
			}
			return;
		}
		if ( isTouch( type ) ) {
			this.highlight( null );
			this.current = null;
		}
		var handler = api.hooks.action && api.hooks.action[ action ];
		if ( handler ) {
			e.preventDefault();
			handler( this, t, e );
			return;
		}
		// "link": the real <a href> navigates when the path was clicked. A click on
		// the area's label (outside the <a>) follows the same link.
		if ( action === 'link' && ! closest( e.target, 'a.wpmp-link', this.stage ) ) {
			e.preventDefault();
			var pathEl = this.svg.querySelector( 'a.wpmp-link [data-area="' + t.id + '"]' );
			var a = pathEl ? closest( pathEl, 'a.wpmp-link', this.stage ) : null;
			if ( a && a.href ) {
				if ( a.target === '_blank' ) {
					window.open( a.href, '_blank', 'noopener' );
				} else {
					window.location.href = a.href;
				}
			}
		}
	};

	function mountAll( root ) {
		// Forget maps that were removed from the page (editor preview).
		api.instances = api.instances.filter( function ( m ) {
			return m.el.isConnected;
		} );
		var els = ( root || document ).querySelectorAll( '.wpmp-map[data-wpmp]' );
		for ( var i = 0; i < els.length; i++ ) {
			if ( ! els[ i ].wpmpMap ) {
				api.instances.push( new MapInstance( els[ i ] ) );
			}
		}
	}

	api.MapInstance = MapInstance;
	api.mountAll = mountAll;

	// Tap outside any map, or scrolling, closes a tap-opened tooltip.
	document.addEventListener( 'pointerdown', function ( e ) {
		for ( var i = 0; i < api.instances.length; i++ ) {
			var m = api.instances[ i ];
			if ( m.current && ! m.stage.contains( e.target ) && ! ( m.tip && m.tip.contains( e.target ) ) ) {
				m.leave();
			}
		}
	}, true );
	window.addEventListener( 'scroll', function () {
		for ( var i = 0; i < api.instances.length; i++ ) {
			if ( api.instances[ i ].tipByTouch ) {
				api.instances[ i ].leave();
			}
		}
	}, { passive: true } );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			mountAll();
		} );
	} else {
		mountAll();
	}
	// Page builders that insert maps later (Elementor editor preview).
	window.addEventListener( 'elementor/frontend/init', function () {
		if ( window.elementorFrontend && window.elementorFrontend.hooks ) {
			window.elementorFrontend.hooks.addAction( 'frontend/element_ready/global', function ( scope ) {
				mountAll( scope && scope[ 0 ] ? scope[ 0 ] : document );
			} );
		}
	} );
}() );
