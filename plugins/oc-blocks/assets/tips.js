/* OC Blocks — the tips bar. Printed inline beside the blocks' script, or
 * alone atop a Deliz listing; either way each bar is set up once. */
( function () {
	var DAYS = [ 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ];

	// Today on the shop's own clock: the page may have been drawn and
	// cached on another day, and the visitor's clock is not the shop's.
	function today( tz ) {
		var out = {};

		try {
			new Intl.DateTimeFormat( 'en-US', { timeZone: tz || undefined, year: 'numeric', month: '2-digit', day: '2-digit', weekday: 'short' } )
				.formatToParts( new Date() )
				.forEach( function ( p ) {
					out[ p.type ] = p.value;
				} );
		} catch ( e ) {
			return null;
		}

		return { ymd: out.year + '-' + out.month + '-' + out.day, day: DAYS.indexOf( out.weekday ) };
	}

	function setUp( box ) {
		if ( box.ocbTips ) {
			return;
		}

		box.ocbTips = 1;

		var stage = box.querySelector( '.ocb-tips__stage' );
		var dotsBox = box.querySelector( '.ocb-tips__dots' );
		var items = [].slice.call( stage.children );
		var dots = dotsBox ? [].slice.call( dotsBox.children ) : [];
		var now = today( box.dataset.tz );
		var keep = [];
		var lead = [];

		items.forEach( function ( item, i ) {
			var d = item.dataset;
			var on = ! now || ( ( ! d.from || d.from <= now.ymd ) && ( ! d.to || d.to >= now.ymd ) );

			if ( ! on ) {
				item.remove();

				if ( dots[ i ] ) {
					dots[ i ].remove();
				}

				return;
			}

			( now && d.days && d.days.split( ',' ).indexOf( String( now.day ) ) > -1 ? lead : keep ).push( [ item, dots[ i ] ] );
		} );

		var pairs = lead.concat( keep );
		var n = pairs.length;

		if ( ! n ) {
			box.hidden = true;
			return;
		}

		items = [];
		dots = [];
		pairs.forEach( function ( pair, i ) {
			stage.appendChild( pair[ 0 ] );
			items.push( pair[ 0 ] );

			if ( pair[ 1 ] ) {
				dotsBox.appendChild( pair[ 1 ] );
				pair[ 1 ].setAttribute( 'aria-label', ( dotsBox.dataset.label || '%d' ).replace( '%d', i + 1 ) );
				dots.push( pair[ 1 ] );
			}
		} );

		var nav = box.querySelector( '.ocb-tips__nav' );
		var pp = box.querySelector( '.ocb-tips__pp' );
		var store = 'ocb-tips-' + ( box.dataset.key || '' );
		var every = ( Number( box.dataset.every ) || 7 ) * 1000;
		var auto = n > 1 && ! window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		var rtl = 'rtl' === getComputedStyle( box ).direction;
		var at = 0;
		var held = false;
		var over = false;
		var seen = false;
		var timer = null;

		if ( nav && n < 2 ) {
			nav.hidden = true;
		}

		if ( pp && ! auto ) {
			pp.hidden = true;
		}

		if ( 'first' !== box.dataset.start ) {
			try {
				var last = sessionStorage.getItem( store );

				items.forEach( function ( item, i ) {
					if ( item.dataset.id === last ) {
						at = ( i + 1 ) % n;
					}
				} );
			} catch ( e ) {}
		}

		function show( i ) {
			at = ( i + n ) % n;
			items.forEach( function ( item, j ) {
				item.hidden = j !== at;
			} );
			dots.forEach( function ( dot, j ) {
				if ( j === at ) {
					dot.setAttribute( 'aria-current', 'true' );
				} else {
					dot.removeAttribute( 'aria-current' );
				}
			} );

			try {
				sessionStorage.setItem( store, items[ at ].dataset.id );
			} catch ( e ) {}
		}

		// Turns only while it can be read: on screen, the tab in front,
		// not under the pointer or the keyboard, and not stopped.
		function arm() {
			clearTimeout( timer );
			timer = null;
			// A tip that turns by itself is not read aloud each time; one
			// the visitor turns is.
			stage.setAttribute( 'aria-live', auto && ! held ? 'off' : 'polite' );

			if ( auto && ! held && ! over && seen && ! document.hidden ) {
				timer = setTimeout( function () {
					show( at + 1 );
					arm();
				}, every );
			}
		}

		function go( step ) {
			show( at + step );
			arm();
		}

		show( at );

		box.addEventListener( 'click', function ( e ) {
			var b = e.target.closest( 'button' );

			if ( ! b ) {
				return;
			}

			if ( b === pp ) {
				held = ! held;
				pp.setAttribute( 'aria-pressed', String( held ) );
				pp.setAttribute( 'aria-label', held ? pp.dataset.off : pp.dataset.on );
				arm();
			} else if ( b.dataset.go ) {
				go( Number( b.dataset.go ) );
			} else if ( dots.indexOf( b ) > -1 ) {
				show( dots.indexOf( b ) );
				arm();
			}
		} );

		box.addEventListener( 'keydown', function ( e ) {
			var step = { ArrowRight: 1, ArrowLeft: -1 }[ e.key ];

			if ( step && n > 1 && e.target.closest( '.ocb-tips__nav' ) ) {
				e.preventDefault();
				go( rtl ? -step : step );
			}
		} );

		[ 'mouseenter', 'focusin' ].forEach( function ( t ) {
			box.addEventListener( t, function () {
				over = true;
				arm();
			} );
		} );

		box.addEventListener( 'mouseleave', function () {
			over = box.contains( document.activeElement );
			arm();
		} );

		box.addEventListener( 'focusout', function ( e ) {
			over = box.contains( e.relatedTarget ) || box.matches( ':hover' );
			arm();
		} );

		var x0 = null;

		stage.addEventListener( 'touchstart', function ( e ) {
			x0 = e.touches[ 0 ].clientX;
		}, { passive: true } );

		stage.addEventListener( 'touchend', function ( e ) {
			var dx = null === x0 ? 0 : e.changedTouches[ 0 ].clientX - x0;

			x0 = null;

			if ( n > 1 && Math.abs( dx ) > 40 ) {
				go( ( dx < 0 ) !== rtl ? 1 : -1 );
			}
		}, { passive: true } );

		document.addEventListener( 'visibilitychange', arm );

		if ( 'IntersectionObserver' in window ) {
			new IntersectionObserver( function ( list ) {
				seen = list[ list.length - 1 ].isIntersecting;
				arm();
			} ).observe( box );
		} else {
			seen = true;
			arm();
		}
	}

	function scan() {
		[].forEach.call( document.querySelectorAll( '[data-ocb-tips]' ), setUp );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', scan );
	} else {
		scan();
	}
}() );
