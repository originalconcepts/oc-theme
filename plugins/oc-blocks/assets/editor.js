/**
 * OC Blocks — the composer.
 *
 * One vanilla file: sections as cards on one side, the chosen section's
 * settings on the other, and between them the page itself — rendered by
 * the site at desktop, tablet or phone width. Everything a click or a
 * drag; nothing to learn.
 */
( function () {
	'use strict';

	var D = window.ocBlocks || {};
	var T = D.i18n || {};

	var state = {
		sections: Array.isArray( D.sections ) ? D.sections : [],
		open: Array.isArray( D.sections ) && D.sections.length ? 0 : null,
		dirty: false,
		device: 'desktop',
		draftTimer: null,
		names: ( D.names && D.names.ids ) || {},
		cats: ( D.names && D.names.cats ) || [],
		brands: ( D.names && D.names.brands ) || [],
		thumbs: D.thumbs || {}
	};

	var els = {};
	var dragFrom = null;

	// Undo and redo: snapshots of the sections, the one before each change.
	// A run of typing (or a slider being dragged) is one step, closed when
	// the hands rest; a click — a choice, a move, a removal — is a step of
	// its own at once.
	var hist = { back: [], fwd: [], last: JSON.stringify( state.sections ), timer: null };
	var HIST_MAX = 100;

	/* ---------- tiny DOM helper ---------- */

	function el( tag, attrs, kids ) {
		var node = document.createElement( tag );

		Object.keys( attrs || {} ).forEach( function ( key ) {
			if ( 'text' === key ) {
				node.textContent = attrs[ key ];
			} else if ( 'html' === key ) {
				node.innerHTML = attrs[ key ];
			} else if ( 0 === key.indexOf( 'on' ) ) {
				node.addEventListener( key.slice( 2 ), attrs[ key ] );
			} else if ( null !== attrs[ key ] && undefined !== attrs[ key ] ) {
				node.setAttribute( key, attrs[ key ] );
			}
		} );

		( kids || [] ).forEach( function ( kid ) {
			if ( kid ) {
				node.appendChild( kid );
			}
		} );

		return node;
	}

	/* ---------- section helpers ---------- */

	function blank( type ) {
		var section = { type: type };

		Object.keys( D.shell ).forEach( function ( key ) {
			section[ key ] = defOf( D.shell[ key ] );
		} );

		Object.keys( D.types[ type ].fields ).forEach( function ( key ) {
			section[ key ] = defOf( D.types[ type ].fields[ key ] );
		} );

		// A repeater greets with its first row already open — an empty list
		// teaches nothing.
		Object.keys( D.types[ type ].fields ).forEach( function ( key ) {
			if ( 'slides' === D.types[ type ].fields[ key ].type ) {
				section[ key ] = [ blankRow( D.types[ type ].fields[ key ].sub ) ];
			}
		} );

		return section;
	}

	function blankRow( sub ) {
		var row = {};

		Object.keys( sub || {} ).forEach( function ( key ) {
			row[ key ] = defOf( sub[ key ] );
		} );

		return row;
	}

	function defOf( field ) {
		if ( undefined !== field.def ) {
			// Arrays and objects are cloned — a shared default reference
			// would quietly weld every row's list to every other row's.
			return 'object' === typeof field.def && null !== field.def
				? JSON.parse( JSON.stringify( field.def ) )
				: field.def;
		}

		switch ( field.type ) {
			case 'image':
				return 0;
			case 'toggle':
				return 0;
			case 'number':
			case 'range':
				return 0;
			case 'slides':
			case 'products':
			case 'posts':
			case 'cats':
			case 'brands':
			case 'days':
				return [];
			case 'category':
			case 'product':
				return 0;
			case 'labels':
				return {};
			default:
				return '';
		}
	}

	function fieldsOf( section ) {
		return D.types[ section.type ] ? D.types[ section.type ].fields : {};
	}

	function shown( section, field, fields ) {
		if ( ! field.when ) {
			return true;
		}

		return Object.keys( field.when ).every( function ( on ) {
			var current = section[ on ];

			if ( undefined === current ) {
				current = fields[ on ] ? fields[ on ].def : ( D.shell[ on ] ? D.shell[ on ].def : '' );
			}

			return field.when[ on ].map( String ).indexOf( String( current ) ) > -1;
		} );
	}

	function nameOf( section ) {
		var own = ( section.heading || section.text || '' ).toString().trim();
		var label = D.types[ section.type ] ? D.types[ section.type ].label : section.type;

		return own ? label + ' — ' + own.slice( 0, 24 ) : label;
	}

	/* ---------- dirty / draft / preview ---------- */

	function touch() {
		state.dirty = true;
		setStatus( '' );
		paintRail();
		schedulePreview();

		var a = document.activeElement;
		var typing = a && ( 'TEXTAREA' === a.tagName || ( 'INPUT' === a.tagName && ! /^(checkbox|radio|button|submit|file)$/i.test( a.type ) ) );

		clearTimeout( hist.timer );

		if ( typing ) {
			hist.timer = setTimeout( commit, 700 );
		} else {
			commit();
		}

		paintUndo();
	}

	/* ---------- undo / redo ---------- */

	function commit() {
		clearTimeout( hist.timer );
		hist.timer = null;

		var now = JSON.stringify( state.sections );

		if ( now === hist.last ) {
			return;
		}

		hist.back.push( hist.last );

		if ( hist.back.length > HIST_MAX ) {
			hist.back.shift();
		}

		hist.fwd = [];
		hist.last = now;
		paintUndo();
	}

	function restore( json ) {
		var was = state.sections;
		var at = 0;

		state.sections = JSON.parse( json );

		// Open the section the step changed, so the undo is seen where it
		// happened: the first one that differs (or the last, when one was
		// removed from the end).
		while ( at < state.sections.length && at < was.length && JSON.stringify( was[ at ] ) === JSON.stringify( state.sections[ at ] ) ) {
			at++;
		}

		state.open = state.sections.length ? Math.min( at, state.sections.length - 1 ) : null;

		// Both point into the sections as they were.
		state.slideOn = null;
		state.spotSel = null;
		state.dirty = true;

		setStatus( '' );
		paintRail();
		paintSettings();

		// Drawing the settings fills in what a section saved before a field
		// existed lacks (a heading level, say). That is not a step of its
		// own: taken as one, the next Ctrl+Z would only take it back.
		hist.last = JSON.stringify( state.sections );

		schedulePreview();
		paintUndo();
	}

	function undo() {
		commit();

		if ( hist.back.length ) {
			hist.fwd.push( hist.last );
			restore( hist.back.pop() );
		}
	}

	function redo() {
		commit();

		if ( hist.fwd.length ) {
			hist.back.push( hist.last );
			restore( hist.fwd.pop() );
		}
	}

	function paintUndo() {
		if ( els.undo ) {
			els.undo.disabled = ! hist.back.length && ! hist.timer;
			els.redo.disabled = ! hist.fwd.length;
		}
	}

	// Ctrl+Z / Cmd+Z, Ctrl+Shift+Z / Ctrl+Y — by the key's place, so a
	// Hebrew keyboard (where that key types ז) works the same. Inside a
	// text field the step is the run of typing, as everywhere else here.
	function onKey( e ) {
		if ( ! ( e.ctrlKey || e.metaKey ) || e.altKey ) {
			return;
		}

		var z = 'KeyZ' === e.code || 'z' === String( e.key ).toLowerCase();
		var y = 'KeyY' === e.code || 'y' === String( e.key ).toLowerCase();

		if ( ! z && ! y ) {
			return;
		}

		if ( els.hist && els.hist.parentNode ) {
			return;
		}

		e.preventDefault();

		if ( y || e.shiftKey ) {
			redo();
		} else {
			undo();
		}
	}

	document.addEventListener( 'keydown', onKey );

	/* ---------- saved versions ---------- */

	function histPost( extra ) {
		var body = new FormData();

		body.append( 'action', 'oc_blocks_history' );
		body.append( 'nonce', D.nonce );
		body.append( 'page', D.page );

		Object.keys( extra || {} ).forEach( function ( k ) {
			body.append( k, extra[ k ] );
		} );

		return fetch( D.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } );
	}

	function closeHistory() {
		if ( els.hist && els.hist.parentNode ) {
			els.hist.parentNode.removeChild( els.hist );
		}

		document.removeEventListener( 'keydown', histKey );
	}

	function histKey( e ) {
		if ( 'Escape' === e.key ) {
			closeHistory();
		}
	}

	function openVersion( at, btn ) {
		btn.disabled = true;

		histPost( { at: at } ).then( function ( r ) {
			if ( ! r || ! r.success ) {
				btn.disabled = false;
				return;
			}

			commit();

			Object.keys( r.data.thumbs || {} ).forEach( function ( k ) {
				state.thumbs[ k ] = r.data.thumbs[ k ];
			} );

			var ids = ( r.data.names && r.data.names.ids ) || {};

			Object.keys( ids ).forEach( function ( k ) {
				state.names[ k ] = ids[ k ];
			} );

			// Opening a version is one step: Ctrl+Z goes back to what was here.
			hist.back.push( hist.last );
			hist.fwd = [];
			restore( JSON.stringify( r.data.sections || [] ) );
			closeHistory();
			setStatus( T.histLoaded, 'ok' );
		} ).catch( function () {
			btn.disabled = false;
		} );
	}

	function openHistory() {
		closeHistory();

		var list = el( 'div', { 'class': 'ocbe-hist__list' }, [ el( 'p', { 'class': 'ocbe-hist__wait', text: '…' } ) ] );

		els.hist = el( 'div', {
			'class': 'ocbe-hist',
			onclick: function ( e ) {
				if ( e.target === els.hist ) {
					closeHistory();
				}
			}
		}, [
			el( 'div', { 'class': 'ocbe-hist__box', role: 'dialog', 'aria-modal': 'true', 'aria-label': T.history }, [
				el( 'div', { 'class': 'ocbe-hist__head' }, [
					el( 'h2', { text: T.history } ),
					el( 'button', {
						type: 'button',
						'class': 'ocbe-hist__x',
						'aria-label': T.close,
						html: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>',
						onclick: closeHistory
					} )
				] ),
				el( 'p', { 'class': 'ocbe-hist__hint', text: T.histHint } ),
				list
			] )
		] );

		document.getElementById( 'oc-blocks-root' ).appendChild( els.hist );
		document.addEventListener( 'keydown', histKey );

		histPost().then( function ( r ) {
			list.innerHTML = '';

			var rows = ( r && r.success && r.data.list ) || [];

			if ( ! rows.length ) {
				list.appendChild( el( 'p', { 'class': 'ocbe-hist__wait', text: T.histEmpty } ) );
				return;
			}

			rows.forEach( function ( v, i ) {
				var btn = el( 'button', { type: 'button', 'class': 'ocbe-hist__open', text: T.histOpen } );

				btn.addEventListener( 'click', function () {
					openVersion( v.at, btn );
				} );

				list.appendChild( el( 'div', { 'class': 'ocbe-hist__row' }, [
					el( 'div', { 'class': 'ocbe-hist__meta' }, [
						el( 'b', { text: v.when } ),
						0 === i ? el( 'span', { 'class': 'ocbe-hist__now', text: T.histNow } ) : null,
						el( 'small', { text: [ v.ago, v.who ].filter( Boolean ).join( ' · ' ) } ),
						el( 'small', { 'class': 'ocbe-hist__what', text: v.what || T.histNone } )
					] ),
					btn
				] ) );
			} );
		} ).catch( function () {
			list.innerHTML = '';
			list.appendChild( el( 'p', { 'class': 'ocbe-hist__wait', text: T.failed } ) );
		} );
	}

	function setStatus( text, tone ) {
		if ( els.status ) {
			els.status.textContent = text;
			els.status.className = 'ocbe__status' + ( tone ? ' is-' + tone : '' );
		}
	}

	function schedulePreview() {
		clearTimeout( state.draftTimer );
		state.draftTimer = setTimeout( pushDraft, 450 );
	}

	function pushDraft() {
		var body = new FormData();

		body.append( 'action', 'oc_blocks_draft' );
		body.append( 'nonce', D.nonce );
		body.append( 'sections', JSON.stringify( state.sections ) );

		fetch( D.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( r ) {
				if ( r && r.success ) {
					reloadPreview( r.data.draft );
				}
			} )
			.catch( function () {} );
	}

	function previewUrl( draft ) {
		var glue = D.preview.indexOf( '?' ) > -1 ? '&' : '?';

		// On another theme the sections sit in the theme's content column:
		// the preview is drawn at the screen width it was measured on, with
		// the sections at the column's width — what the site really shows.
		var col = D.col && D.col.w ? '&col=' + encodeURIComponent( D.col.w ) : '';

		return D.preview + glue + 'oc_compose_preview=1&nonce=' + encodeURIComponent( D.nonce ) +
			'&draft=' + encodeURIComponent( draft ) + col + '&t=' + Date.now();
	}

	// Two frames, one shown. The new draft loads into the hidden one and
	// only takes the stage once it has finished — so an edit redraws the
	// page in place instead of blanking it, losing the scroll position and
	// playing every entrance again. els.frame always means the visible one.
	function reloadPreview( draft ) {
		var next = els.frameB;
		var keep = 0;

		try {
			keep = els.frame.contentWindow.scrollY || 0;
		} catch ( e ) {}

		next.dataset.keep = String( keep );
		next.dataset.pending = '1';
		next.src = previewUrl( draft );
	}

	// Both frames share this: put the scroll back, then — if this frame was
	// the one loading a new draft — swap the roles.
	// The slide being edited stays in view in the preview, held still —
	// a redrawn banner would otherwise start over at its first slide.
	function showSlide( frame ) {
		var on = state.slideOn;

		if ( ! on ) {
			return;
		}

		try {
			var w = ( frame || els.frame ).contentWindow;

			if ( w.OCB && w.OCB.heroShow ) {
				w.OCB.heroShow( state.sections.indexOf( on.section ), on.at );
			}
		} catch ( e ) {}
	}

	function frameLoaded( frame ) {
		var keep = Number( frame.dataset.keep || 0 );

		try {
			frame.contentDocument.addEventListener( 'keydown', onKey );
		} catch ( e ) {}

		if ( keep ) {
			try {
				frame.contentWindow.scrollTo( 0, keep );
			} catch ( e ) {}
		}

		if ( '1' !== frame.dataset.pending ) {
			return;
		}

		frame.dataset.pending = '';
		showSlide( frame );

		var old = els.frame;

		els.frame = frame;
		els.frameB = old;

		frame.classList.add( 'is-live' );
		frame.removeAttribute( 'aria-hidden' );
		old.classList.remove( 'is-live' );
		old.setAttribute( 'aria-hidden', 'true' );
	}

	// A click on a section inside the preview answers back: open its card.
	window.addEventListener( 'message', function ( e ) {
		if ( ! e.data || 'number' !== typeof e.data.ocbPick ) {
			return;
		}

		var i = e.data.ocbPick;

		if ( ! state.sections[ i ] ) {
			return;
		}

		state.open = i;
		paintRail();
		paintSettings();

		var card = document.querySelectorAll( '.ocbe-card' )[ i ];

		if ( card ) {
			card.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
		}
	} );

	// Choosing a card walks the preview to its section.
	function reveal( i ) {
		try {
			var doc = els.frame.contentDocument;
			var target = doc && doc.querySelector( '[data-ocb-n="' + i + '"]' );

			if ( target ) {
				target.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
		} catch ( e ) {}
	}

	/* ---------- save ---------- */

	function save() {
		setStatus( T.saving );

		var body = new FormData();

		body.append( 'action', 'oc_blocks_save' );
		body.append( 'nonce', D.nonce );
		body.append( 'page', D.page );
		body.append( 'sections', JSON.stringify( state.sections ) );

		fetch( D.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( r ) {
				if ( ! r || ! r.success ) {
					setStatus( T.failed, 'bad' );
					return;
				}

				commit();
				state.sections = r.data.sections;
				hist.last = JSON.stringify( state.sections );
				state.dirty = false;
				setStatus( r.data.note || T.saved, 'ok' );
				paintRail();
				paintSettings();
			} )
			.catch( function () {
				setStatus( T.failed, 'bad' );
			} );
	}

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( state.dirty ) {
			e.preventDefault();
			e.returnValue = T.unsaved;
		}
	} );

	/* ---------- the sections rail ---------- */

	function move( from, to ) {
		if ( null === from || from === to || to < 0 || to >= state.sections.length ) {
			return;
		}

		var picked = state.sections.splice( from, 1 )[ 0 ];

		state.sections.splice( to, 0, picked );

		if ( state.open === from ) {
			state.open = to;
		} else if ( null !== state.open && from < state.open && to >= state.open ) {
			state.open--;
		} else if ( null !== state.open && from > state.open && to <= state.open ) {
			state.open++;
		}

		touch();
		paintSettings();
	}

	function card( section, i ) {
		var node = el( 'div', {
			'class': 'ocbe-card' + ( state.open === i ? ' is-on' : '' ) + ( section.on ? '' : ' is-off' ),
			draggable: 'true',
			ondragstart: function ( e ) {
				dragFrom = i;
				e.dataTransfer.effectAllowed = 'move';
			},
			ondragover: function ( e ) {
				e.preventDefault();
				node.classList.add( 'is-over' );
			},
			ondragleave: function () {
				node.classList.remove( 'is-over' );
			},
			ondrop: function ( e ) {
				e.preventDefault();
				node.classList.remove( 'is-over' );
				move( dragFrom, i );
				dragFrom = null;
			}
		}, [
			el( 'button', {
				type: 'button',
				'class': 'ocbe-card__face',
				onclick: function () {
					state.open = state.open === i ? null : i;
					paintRail();
					paintSettings();

					if ( state.open === i ) {
						reveal( i );
					}
				}
			}, [
				el( 'span', { 'class': 'ocbe-card__icon', html: D.types[ section.type ] ? D.types[ section.type ].icon : '' } ),
				el( 'span', { 'class': 'ocbe-card__name', text: nameOf( section ) } )
			] ),
			el( 'span', { 'class': 'ocbe-card__tools' }, [
				el( 'button', {
					type: 'button',
					'class': 'ocbe-card__eye' + ( section.on ? '' : ' is-shut' ),
					title: section.on ? T.remove : '',
					'aria-label': 'toggle',
					html: section.on
						? '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6z"/><circle cx="12" cy="12" r="2.6"/></svg>'
						: '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M4 5l16 14M2 12s3.5-6 10-6c1.7 0 3.2.4 4.5 1M22 12s-3.5 6-10 6c-1.7 0-3.2-.4-4.5-1"/></svg>',
					onclick: function ( e ) {
						e.stopPropagation();
						section.on = section.on ? 0 : 1;
						touch();
					}
				} ),
				el( 'button', {
					type: 'button',
					'class': 'ocbe-card__x',
					'aria-label': T.remove,
					html: '&times;',
					onclick: function ( e ) {
						e.stopPropagation();

						if ( ! window.confirm( T.confirm ) ) {
							return;
						}

						state.sections.splice( i, 1 );

						if ( state.open === i ) {
							state.open = null;
						} else if ( null !== state.open && state.open > i ) {
							state.open--;
						}

						touch();
						paintSettings();
					}
				} )
			] )
		] );

		return node;
	}

	function adder() {
		var wrap = el( 'div', { 'class': 'ocbe-add' } );
		var list = el( 'div', { 'class': 'ocbe-add__list' } );

		Object.keys( D.types ).forEach( function ( key ) {
			list.appendChild( el( 'button', {
				type: 'button',
				'class': 'ocbe-add__type',
				onclick: function () {
					state.sections.push( blank( key ) );
					state.open = state.sections.length - 1;
					wrap.classList.remove( 'is-open' );
					touch();
					paintSettings();
				}
			}, [
				el( 'span', { 'class': 'ocbe-card__icon', html: D.types[ key ].icon } ),
				el( 'span', {}, [
					el( 'b', { text: D.types[ key ].label } ),
					el( 'small', { text: D.types[ key ].blurb } )
				] )
			] ) );
		} );

		wrap.appendChild( el( 'button', {
			type: 'button',
			'class': 'ocbe-add__btn',
			onclick: function () {
				wrap.classList.toggle( 'is-open' );

				// On a long page the list unfolds below the rail's fold —
				// bring it into view, or the click looks like a dud.
				if ( wrap.classList.contains( 'is-open' ) ) {
					requestAnimationFrame( function () {
						list.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
					} );
				}
			}
		}, [
			el( 'span', { html: '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>' } ),
			el( 'span', { text: T.add } )
		] ) );
		wrap.appendChild( list );

		return wrap;
	}

	function paintRail() {
		var rail = els.rail;

		rail.innerHTML = '';

		if ( ! state.sections.length ) {
			rail.appendChild( el( 'p', { 'class': 'ocbe-rail__empty', text: T.empty } ) );
		}

		state.sections.forEach( function ( section, i ) {
			rail.appendChild( card( section, i ) );
		} );

		rail.appendChild( adder() );
	}

	/* ---------- fields ---------- */

	function fieldRow( section, key, field, fields ) {
		switch ( field.type ) {
			case 'seg':
				return segField( section, key, field );
			case 'toggle':
				return toggleField( section, key, field );
			case 'color':
				return colorField( section, key, field );
			case 'image':
				return imageField( section, key, field );
			case 'video':
				return videoField( section, key, field );
			case 'number':
				return numberField( section, key, field );
			case 'range':
				return rangeField( section, key, field );
			case 'textarea':
				return areaField( section, key, field );
			case 'code':
				return codeField( section, key, field );
			case 'category':
				return categoryField( section, key, field );
			case 'select':
				return selectField( section, key, field );
			case 'cats':
				return catsField( section, key, field );
			case 'brands':
				return brandsField( section, key, field );
			case 'labels':
				return null;
			case 'products':
			case 'posts':
				return picksField( section, key, field );
			case 'slides':
				return slidesField( section, key, field );
			case 'spots':
				return spotsField( section, key, field );
			case 'url':
				return urlField( section, key, field );
			case 'product':
				return productField( section, key, field );
			case 'days':
				return daysField( section, key, field );
			case 'date':
				return dateField( section, key, field );
			default:
				return textField( section, key, field );
		}
	}

	function labelWrap( field, kids, wide ) {
		var rows = [ el( 'span', { 'class': 'ocbe-f__l', text: field.label } ) ];

		return el( 'label', { 'class': 'ocbe-f' + ( wide ? ' ocbe-f--wide' : '' ) + ( field.half ? ' ocbe-f--half' : '' ) }, rows.concat( kids, [
			field.hint ? el( 'small', { 'class': 'ocbe-f__hint', text: field.hint } ) : null
		] ) );
	}

	// A field holding several controls of its own (a list with buttons, a
	// search with results) is a block, not a <label>: a click on its plain
	// text would otherwise be passed by the label to its first button.
	function blockWrap( field, kids ) {
		var box = labelWrap( field, kids, true );
		var div = el( 'div', { 'class': box.className } );

		while ( box.firstChild ) {
			div.appendChild( box.firstChild );
		}

		return div;
	}

	function textField( section, key, field ) {
		var input = el( 'input', {
			type: 'text',
			value: section[ key ] || '',
			oninput: function () {
				section[ key ] = input.value;
				touch();
			}
		} );

		return labelWrap( field, [ input ] );
	}

	// The days of the week, any number of them: none chosen means every day.
	function daysField( section, key, field ) {
		var wrap = el( 'div', { 'class': 'ocbe-seg ocbe-seg--days' } );

		( T.days || [] ).forEach( function ( name, day ) {
			var on = ( section[ key ] || [] ).indexOf( day ) > -1;

			wrap.appendChild( el( 'button', {
				type: 'button',
				'class': 'ocbe-seg__b' + ( on ? ' is-on' : '' ),
				'aria-pressed': on ? 'true' : 'false',
				text: name,
				onclick: function () {
					var list = ( section[ key ] || [] ).filter( function ( d ) {
						return d !== day;
					} );

					if ( ! on ) {
						list.push( day );
					}

					section[ key ] = list.sort();
					touch();
					paintSettings();
				}
			} ) );
		} );

		return labelWrap( field, [ wrap ], true );
	}

	function dateField( section, key, field ) {
		var input = el( 'input', {
			type: 'date',
			value: section[ key ] || '',
			onchange: function () {
				section[ key ] = input.value;
				touch();
			}
		} );

		return labelWrap( field, [ input ] );
	}

	function areaField( section, key, field ) {
		var input = el( 'textarea', {
			rows: '4',
			oninput: function () {
				section[ key ] = input.value;
				touch();
			}
		} );

		input.value = section[ key ] || '';

		return labelWrap( field, [ input ], true );
	}

	// Code is written left to right and in a fixed-width face, whatever the
	// admin's language; tab stays in the field instead of leaving it.
	function codeField( section, key, field ) {
		var input = el( 'textarea', {
			rows: '10',
			dir: 'ltr',
			spellcheck: 'false',
			'class': 'ocbe-code',
			oninput: function () {
				section[ key ] = input.value;
				touch();
			}
		} );

		input.value = section[ key ] || '';

		return labelWrap( field, [ input ], true );
	}

	function numberField( section, key, field ) {
		var input = el( 'input', {
			type: 'number',
			min: undefined !== field.min ? String( field.min ) : null,
			max: undefined !== field.max ? String( field.max ) : null,
			value: undefined !== section[ key ] && '' !== section[ key ] ? section[ key ] : ( field.def || 0 ),
			oninput: function () {
				section[ key ] = Number( input.value );
				touch();
			}
		} );

		return labelWrap( field, [ input ] );
	}

	function rangeField( section, key, field ) {
		var current = undefined === section[ key ] ? ( field.def || 0 ) : section[ key ];
		var unit = field.unit || '%';
		var shownV = el( 'span', { 'class': 'ocbe-f__v', text: current + unit } );
		var input = el( 'input', {
			type: 'range',
			min: String( undefined === field.min ? 0 : field.min ),
			max: String( undefined === field.max ? 100 : field.max ),
			step: String( field.step || 1 ),
			value: current,
			oninput: function () {
				section[ key ] = Number( input.value );
				shownV.textContent = input.value + unit;
				touch();
			}
		} );

		return labelWrap( field, [ el( 'span', { 'class': 'ocbe-f__range' }, [ input, shownV ] ) ], true );
	}

	function toggleField( section, key, field ) {
		var input = el( 'input', {
			type: 'checkbox',
			checked: section[ key ] ? 'checked' : null,
			onchange: function () {
				section[ key ] = input.checked ? 1 : 0;
				touch();
				paintSettings();
			}
		} );

		return el( 'label', { 'class': 'ocbe-f ocbe-f--toggle' }, [
			el( 'span', { 'class': 'ocbe-f__l', text: field.label } ),
			el( 'span', { 'class': 'ocbe-switch' }, [ input, el( 'i' ) ] ),
			field.hint ? el( 'small', { 'class': 'ocbe-f__hint', text: field.hint } ) : null
		] );
	}

	function segField( section, key, field ) {
		var wrap = el( 'div', { 'class': 'ocbe-seg' } );
		var current = undefined === section[ key ] ? field.def : section[ key ];
		var keys = Object.keys( field.choices );

		// A number the old slider saved shows as the nearest step offered.
		if ( undefined === field.choices[ current ] && ! isNaN( parseFloat( current ) ) && keys.every( function ( k ) { return ! isNaN( parseFloat( k ) ); } ) ) {
			current = keys.reduce( function ( best, k ) {
				return Math.abs( k - current ) < Math.abs( best - current ) ? k : best;
			} );
			section[ key ] = current;
		}

		keys.forEach( function ( value ) {
			var btn = el( 'button', {
				type: 'button',
				'class': 'ocbe-seg__b' + ( String( current ) === String( value ) ? ' is-on' : '' ),
				text: field.choices[ value ],
				onclick: function () {
					section[ key ] = value;
					touch();
					paintSettings();
				}
			} );

			wrap.appendChild( btn );
		} );

		return labelWrap( field, [ wrap ], Object.keys( field.choices ).length > 3 );
	}

	function colorField( section, key, field ) {
		var input = el( 'input', {
			type: 'color',
			value: section[ key ] || '#111111',
			oninput: function () {
				section[ key ] = input.value;
				touch();
			}
		} );

		var clear = el( 'button', {
			type: 'button',
			'class': 'ocbe-f__clear',
			text: T.clear,
			onclick: function () {
				section[ key ] = '';
				touch();
				paintSettings();
			}
		} );

		return labelWrap( field, [ el( 'span', { 'class': 'ocbe-f__color' }, [ input, section[ key ] ? clear : null ] ) ] );
	}

	function imageField( section, key, field ) {
		var id = Number( section[ key ] || 0 );
		var box = el( 'button', {
			type: 'button',
			'class': 'ocbe-pic' + ( id ? ' has-pic' : '' ),
			onclick: function () {
				var frame = wp.media( { title: T.media, multiple: false, library: { type: 'image' } } );

				// The library first — the upload dropzone greets with a wall
				// of grey when the picture is already in the site.
				frame.on( 'open', function () {
					frame.content.mode( 'browse' );
				} );

				frame.on( 'select', function () {
					var pick = frame.state().get( 'selection' ).first().toJSON();

					section[ key ] = pick.id;
					state.thumbs[ pick.id ] = ( pick.sizes && ( pick.sizes.large || pick.sizes.medium_large || pick.sizes.full ) ? ( pick.sizes.large || pick.sizes.medium_large || pick.sizes.full ).url : pick.url );
					touch();
					paintSettings();
				} );
				frame.open();
			}
		} );

		if ( id && state.thumbs[ id ] ) {
			box.style.backgroundImage = 'url(' + state.thumbs[ id ] + ')';
		} else {
			box.innerHTML = '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M4 18l5-5 4 4 3-3 4 4"/></svg><span>' + ( T.pick ) + '</span>';
		}

		var clear = id ? el( 'button', {
			type: 'button',
			'class': 'ocbe-f__clear',
			text: T.clear,
			onclick: function () {
				section[ key ] = 0;
				touch();
				paintSettings();
			}
		} ) : null;

		return labelWrap( field, [ el( 'span', { 'class': 'ocbe-pic__row' }, [ box, clear ] ) ], true );
	}

	function videoField( section, key, field ) {
		var input = el( 'input', {
			type: 'url',
			placeholder: 'https://…mp4',
			value: section[ key ] || '',
			oninput: function () {
				section[ key ] = input.value;
				touch();
			}
		} );

		var pick = el( 'button', {
			type: 'button',
			'class': 'button',
			text: T.pick,
			onclick: function () {
				var frame = wp.media( { title: T.video, multiple: false, library: { type: 'video' } } );

				frame.on( 'open', function () {
					frame.content.mode( 'browse' );
				} );

				frame.on( 'select', function () {
					input.value = frame.state().get( 'selection' ).first().toJSON().url;
					section[ key ] = input.value;
					touch();
				} );
				frame.open();
			}
		} );

		return labelWrap( field, [ el( 'span', { 'class': 'ocbe-f__vid' }, [ input, pick ] ) ], true );
	}

	function selectField( section, key, field ) {
		var select = el( 'select', {
			onchange: function () {
				section[ key ] = select.value;
				touch();
				paintSettings();
			}
		} );

		Object.keys( field.choices || {} ).forEach( function ( value ) {
			select.appendChild( el( 'option', {
				value: value,
				selected: String( section[ key ] || '' ) === value ? 'selected' : null,
				text: field.choices[ value ]
			} ) );
		} );

		return labelWrap( field, [ select ] );
	}

	function categoryField( section, key, field ) {
		var select = el( 'select', {
			onchange: function () {
				section[ key ] = Number( select.value );
				touch();
			}
		} );

		select.appendChild( el( 'option', { value: '0', text: '—' } ) );

		treeWalk( 0, 0, function ( cat, depth ) {
			select.appendChild( el( 'option', {
				value: String( cat.id ),
				selected: Number( section[ key ] ) === cat.id ? 'selected' : null,
				text: new Array( depth + 1 ).join( ' ' ) + cat.label
			} ) );
		} );

		return labelWrap( field, [ select ] );
	}

	function treeWalk( parent, depth, fn ) {
		state.cats.forEach( function ( cat ) {
			if ( cat.parent === parent ) {
				fn( cat, depth );
				treeWalk( cat.id, depth + 1, fn );
			}
		} );
	}

	/* Brands are a flat list, and the order they are ticked in is the order
	   they are shown in — so a chosen few can be arranged deliberately. */
	function brandsField( section, key, field ) {
		var list = el( 'div', { 'class': 'ocbe-checks' } );
		var all  = state.brands || [];

		if ( ! all.length ) {
			return el( 'p', { 'class': 'ocbe-f__hint', text: T.noBrands } );
		}

		var count = el( 'small', { 'class': 'ocbe-f__hint' } );

		function say() {
			var n = ( section[ key ] || [] ).length;
			count.textContent = n ? T.brandsPicked.replace( '%d', n ) : T.brandsAll;
		}

		all.forEach( function ( brand ) {
			var picked = ( section[ key ] || [] ).map( Number );

			var input = el( 'input', {
				type: 'checkbox',
				checked: picked.indexOf( brand.id ) > -1 ? 'checked' : null,
				onchange: function () {
					var now = ( section[ key ] || [] ).map( Number );
					var at  = now.indexOf( brand.id );

					if ( at > -1 ) { now.splice( at, 1 ); }
					else { now.push( brand.id ); }

					section[ key ] = now;
					say();
					touch();
				}
			} );

			list.appendChild( el( 'label', { 'class': 'ocbe-checks__row' }, [
				input,
				el( 'span', { text: brand.label } ),
				el( 'em', { 'class': 'ocbe-checks__count', text: String( brand.count ) } )
			] ) );
		} );

		say();

		return labelWrap( field, [ list, count ], true );
	}

	/* Categories: the chosen ones stand first, as a list that is the order
	   they show in — dragged (or nudged with the arrows) into place, each
	   with its picture, which can be changed right here and is saved on the
	   category itself. Under it, the whole tree to tick from, with a filter
	   for a shop with many. */
	function catsField( section, key, field ) {
		var chosen = el( 'div', { 'class': 'ocbe-order' } );
		var list = el( 'div', { 'class': 'ocbe-checks' } );
		var filter = el( 'input', { type: 'search', 'class': 'ocbe-checks__filter', placeholder: T.filterCats } );
		var byId = {};
		var boxes = {};
		var dragAt = null;

		state.cats.forEach( function ( cat ) {
			byId[ cat.id ] = cat;
		} );

		function ids() {
			return ( section[ key ] || [] ).map( Number ).filter( function ( id ) {
				return !! byId[ id ];
			} );
		}

		function put( next ) {
			section[ key ] = next;
			touch();
			paintChosen();
		}

		function changePic( cat ) {
			var frame = wp.media( { title: T.media, multiple: false, library: { type: 'image' } } );

			frame.on( 'open', function () {
				frame.content.mode( 'browse' );
			} );

			frame.on( 'select', function () {
				var pick = frame.state().get( 'selection' ).first().toJSON();
				var body = new FormData();

				body.append( 'action', 'oc_blocks_cat_image' );
				body.append( 'nonce', D.nonce );
				body.append( 'term', cat.id );
				body.append( 'pic', pick.id );

				cat.img = ( pick.sizes && pick.sizes.thumbnail ? pick.sizes.thumbnail.url : pick.url );
				paintChosen();

				fetch( D.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( r ) {
						if ( r && r.success ) {
							cat.img = r.data.img;
							// The preview draws the tile from the category,
							// which now carries the new picture.
							schedulePreview();
						} else {
							setStatus( T.failed, 'bad' );
						}
						paintChosen();
					} );
			} );
			frame.open();
		}

		function paintChosen() {
			var now = ids();

			chosen.innerHTML = '';
			chosen.hidden = ! now.length;

			now.forEach( function ( id, at ) {
				var cat = byId[ id ];
				var own = function () {
					return ( section.names && section.names[ id ] ) || '';
				};
				var name = el( 'span', { 'class': 'ocbe-order__name', title: cat.label } );
				var paintName = function () {
					name.innerHTML = '';
					name.appendChild( document.createTextNode( own() || cat.label ) );

					// A renamed door still says which aisle it opens.
					if ( own() ) {
						name.appendChild( el( 'small', { text: cat.label } ) );
					}
				};
				var rename = el( 'input', {
					type: 'text',
					'class': 'ocbe-checks__rename',
					placeholder: cat.label,
					'aria-label': T.rename,
					hidden: 'hidden',
					value: own(),
					oninput: function () {
						section.names = section.names || {};

						if ( rename.value.trim() ) {
							section.names[ id ] = rename.value;
						} else {
							delete section.names[ id ];
						}

						paintName();
						touch();
					},
					onkeydown: function ( e ) {
						if ( 'Enter' === e.key || 'Escape' === e.key ) {
							e.preventDefault();
							rename.hidden = true;
						}
					},
					onblur: function () {
						rename.hidden = true;
					}
				} );

				paintName();

				var pic = el( 'button', {
					type: 'button',
					'class': 'ocbe-order__pic' + ( cat.img ? ' has-pic' : '' ),
					title: cat.img ? T.catPicChange : T.catPicAdd,
					'aria-label': cat.img ? T.catPicChange : T.catPicAdd,
					onclick: function () {
						changePic( cat );
					}
				} );

				if ( cat.img ) {
					pic.style.backgroundImage = 'url(' + cat.img + ')';
				} else {
					pic.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 5v14M5 12h14"/></svg>';
				}

				var row = el( 'div', {
					'class': 'ocbe-order__row',
					draggable: 'true',
					ondragstart: function ( e ) {
						dragAt = at;
						row.classList.add( 'is-drag' );
						e.dataTransfer.effectAllowed = 'move';
						e.dataTransfer.setData( 'text/plain', String( id ) );
					},
					ondragend: function () {
						dragAt = null;
						row.classList.remove( 'is-drag' );
					},
					ondragover: function ( e ) {
						if ( null === dragAt ) {
							return;
						}
						e.preventDefault();
						row.classList.add( 'is-over' );
					},
					ondragleave: function () {
						row.classList.remove( 'is-over' );
					},
					ondrop: function ( e ) {
						e.preventDefault();
						row.classList.remove( 'is-over' );

						if ( null === dragAt || dragAt === at ) {
							return;
						}

						var next = ids();

						next.splice( at, 0, next.splice( dragAt, 1 )[ 0 ] );
						dragAt = null;
						put( next );
					}
				}, [
					el( 'span', { 'class': 'ocbe-order__grip', 'aria-hidden': 'true', html: '&#8942;&#8942;' } ),
					el( 'span', { 'class': 'ocbe-order__n', text: String( at + 1 ) } ),
					pic,
					name,
					el( 'span', { 'class': 'ocbe-order__tools' }, [
						el( 'button', {
							type: 'button',
							'aria-label': T.renameBtn,
							title: T.renameBtn,
							html: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20h4L19 9l-4-4L4 16z"/><path d="M13.5 6.5l4 4"/></svg>',
							// Pressing it must not first blur (and so close) the field.
							onmousedown: function ( e ) {
								e.preventDefault();
							},
							onclick: function () {
								rename.hidden = ! rename.hidden;

								if ( ! rename.hidden ) {
									rename.focus();
									rename.select();
								}
							}
						} ),
						el( 'button', {
							type: 'button', html: '&uarr;', 'aria-label': T.up, disabled: at ? null : 'disabled',
							onclick: function () {
								var next = ids();

								next.splice( at - 1, 0, next.splice( at, 1 )[ 0 ] );
								put( next );
							}
						} ),
						el( 'button', {
							type: 'button', html: '&darr;', 'aria-label': T.down, disabled: at < now.length - 1 ? null : 'disabled',
							onclick: function () {
								var next = ids();

								next.splice( at + 1, 0, next.splice( at, 1 )[ 0 ] );
								put( next );
							}
						} ),
						el( 'button', {
							type: 'button', html: '&times;', 'aria-label': T.remove,
							onclick: function () {
								var next = ids();

								next.splice( at, 1 );

								if ( section.names ) {
									delete section.names[ id ];
								}

								if ( boxes[ id ] ) {
									boxes[ id ].checked = false;
								}

								put( next );
							}
						} )
					] ),
					rename
				] );

				chosen.appendChild( row );
			} );
		}

		treeWalk( 0, 0, function ( cat, depth ) {
			var input = el( 'input', {
				type: 'checkbox',
				checked: ids().indexOf( cat.id ) > -1 ? 'checked' : null,
				onchange: function () {
					var next = ids();
					var at = next.indexOf( cat.id );

					if ( at > -1 ) {
						next.splice( at, 1 );

						if ( section.names ) {
							delete section.names[ cat.id ];
						}
					} else {
						next.push( cat.id );
					}

					put( next );
				}
			} );

			boxes[ cat.id ] = input;

			list.appendChild( el( 'label', { 'class': 'ocbe-checks__row', 'data-name': cat.label.toLowerCase(), style: 'padding-inline-start:' + ( depth * 14 ) + 'px' }, [
				input,
				cat.img ? el( 'img', { 'class': 'ocbe-checks__pic', src: cat.img, alt: '' } ) : el( 'span', { 'class': 'ocbe-checks__pic' } ),
				el( 'span', { text: cat.label } )
			] ) );
		} );

		filter.addEventListener( 'input', function () {
			var q = filter.value.trim().toLowerCase();

			list.querySelectorAll( '.ocbe-checks__row' ).forEach( function ( row ) {
				row.hidden = !! q && row.getAttribute( 'data-name' ).indexOf( q ) < 0;
			} );
		} );

		paintChosen();

		return blockWrap( field, [ chosen, state.cats.length > 8 ? filter : null, list ] );
	}

	/* An address: typed or pasted as it is, or found by name — a category,
	   a product or a page — so nobody has to copy one from the site. */
	function urlField( section, key, field ) {
		var input = el( 'input', {
			type: 'text',
			dir: 'auto',
			value: section[ key ] || '',
			placeholder: T.linkFind,
			autocomplete: 'off'
		} );
		var drop = el( 'div', { 'class': 'ocbe-picks__drop', hidden: 'hidden' } );
		var said = el( 'small', { 'class': 'ocbe-f__hint ocbe-link__said', hidden: 'hidden' } );
		var timer = null;
		var asked = 0;

		function isAddress( v ) {
			return /^(https?:|\/|#|mailto:|tel:|www\.)/i.test( v );
		}

		input.addEventListener( 'input', function () {
			var q = input.value.trim();

			said.hidden = true;
			clearTimeout( timer );

			// An address is kept as typed; words are a search.
			if ( '' === q || isAddress( q ) ) {
				drop.hidden = true;
				section[ key ] = q;
				touch();
				return;
			}

			if ( q.length < 2 ) {
				drop.hidden = true;
				return;
			}

			timer = setTimeout( function () {
				var body = new FormData();
				var mine = ++asked;

				body.append( 'action', 'oc_blocks_search' );
				body.append( 'nonce', D.nonce );
				body.append( 'kind', 'link' );
				body.append( 'q', q );

				fetch( D.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( r ) {
						if ( mine !== asked ) {
							return;
						}

						drop.innerHTML = '';

						if ( ! r || ! r.success || ! r.data.hits.length ) {
							drop.appendChild( el( 'p', { 'class': 'ocbe-picks__none', text: T.noHits } ) );
							drop.hidden = false;
							return;
						}

						r.data.hits.forEach( function ( hit ) {
							drop.appendChild( el( 'button', {
								type: 'button',
								'class': 'ocbe-picks__hit',
								onclick: function () {
									section[ key ] = hit.url;
									input.value = hit.url;
									drop.hidden = true;
									said.textContent = hit.kind + ': ' + hit.label;
									said.hidden = false;
									touch();
								}
							}, [
								hit.img ? el( 'img', { src: hit.img, alt: '' } ) : el( 'span', { 'class': 'ocbe-picks__noimg' } ),
								el( 'span', { text: hit.label } ),
								el( 'em', { 'class': 'ocbe-picks__kind', text: hit.kind } )
							] ) );
						} );

						drop.hidden = false;
					} );
			}, 250 );
		} );

		// Leaving the field with words in it that were never turned into an
		// address puts back what it held.
		input.addEventListener( 'blur', function () {
			setTimeout( function () {
				var q = input.value.trim();

				if ( '' !== q && ! isAddress( q ) && drop.hidden ) {
					input.value = section[ key ] || '';
				}
			}, 200 );
		} );

		return blockWrap( field, [ el( 'div', { 'class': 'ocbe-picks' }, [ input, drop, said ] ) ] );
	}

	/* One product, picked by name. On a slide it fills in what the slide
	   shows — the picture, the name, the short description, the button and
	   where it leads — all of it still the editor's to change after. */
	function productField( section, key, field ) {
		var id = Number( section[ key ] || 0 );
		var wrap = el( 'div', { 'class': 'ocbe-picks' } );

		if ( id ) {
			wrap.appendChild( el( 'div', { 'class': 'ocbe-chips' }, [
				el( 'span', { 'class': 'ocbe-chip' }, [
					el( 'span', { text: state.names[ id ] || ( '#' + id ) } ),
					el( 'button', {
						type: 'button',
						html: '&times;',
						'aria-label': T.remove,
						onclick: function () {
							section[ key ] = 0;
							touch();
							paintSettings();
						}
					} )
				] )
			] ) );
		}

		var box = el( 'input', { type: 'text', placeholder: id ? T.productSwap : T.search, autocomplete: 'off' } );
		var drop = el( 'div', { 'class': 'ocbe-picks__drop', hidden: 'hidden' } );
		var timer = null;

		box.addEventListener( 'input', function () {
			clearTimeout( timer );
			timer = setTimeout( function () {
				var q = box.value.trim();

				if ( q.length < 2 ) {
					drop.hidden = true;
					return;
				}

				var body = new FormData();

				body.append( 'action', 'oc_blocks_search' );
				body.append( 'nonce', D.nonce );
				body.append( 'kind', 'product' );
				body.append( 'q', q );

				fetch( D.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( r ) {
						drop.innerHTML = '';

						if ( ! r || ! r.success || ! r.data.hits.length ) {
							drop.appendChild( el( 'p', { 'class': 'ocbe-picks__none', text: T.noHits } ) );
							drop.hidden = false;
							return;
						}

						r.data.hits.forEach( function ( hit ) {
							drop.appendChild( el( 'button', {
								type: 'button',
								'class': 'ocbe-picks__hit',
								onclick: function () {
									section[ key ] = hit.id;
									state.names[ hit.id ] = hit.label;

									// Fill the slide from the product. A slide
									// row has these keys; anything else that
									// uses the field just keeps the id.
									if ( 'heading' in section ) {
										section.heading = hit.label;
									}
									if ( 'text' in section ) {
										section.text = hit.text || '';
									}
									if ( 'url' in section ) {
										section.url = hit.url;
									}
									if ( 'cta' in section && ! section.cta ) {
										section.cta = T.buy;
									}
									if ( 'img' in section && hit.pic ) {
										section.img = hit.pic;
										state.thumbs[ hit.pic ] = hit.picUrl;
									}

									touch();
									paintSettings();
								}
							}, [
								hit.img ? el( 'img', { src: hit.img, alt: '' } ) : el( 'span', { 'class': 'ocbe-picks__noimg' } ),
								el( 'span', { text: hit.label } )
							] ) );
						} );

						drop.hidden = false;
					} );
			}, 250 );
		} );

		wrap.appendChild( box );
		wrap.appendChild( drop );

		return blockWrap( field, [ wrap ] );
	}

	function picksField( section, key, field ) {
		var wrap = el( 'div', { 'class': 'ocbe-picks' } );
		var chips = el( 'div', { 'class': 'ocbe-chips' } );

		function paintChips() {
			chips.innerHTML = '';

			( section[ key ] || [] ).forEach( function ( id, at ) {
				chips.appendChild( el( 'span', { 'class': 'ocbe-chip' }, [
					el( 'span', { text: state.names[ id ] || ( '#' + id ) } ),
					el( 'button', {
						type: 'button',
						html: '&times;',
						onclick: function () {
							section[ key ].splice( at, 1 );
							paintChips();
							touch();
						}
					} )
				] ) );
			} );
		}

		var box = el( 'input', { type: 'text', placeholder: T.search } );
		var drop = el( 'div', { 'class': 'ocbe-picks__drop', hidden: 'hidden' } );
		var timer = null;

		box.addEventListener( 'input', function () {
			clearTimeout( timer );
			timer = setTimeout( function () {
				var q = box.value.trim();

				if ( q.length < 2 ) {
					drop.hidden = true;
					return;
				}

				var body = new FormData();

				body.append( 'action', 'oc_blocks_search' );
				body.append( 'nonce', D.nonce );
				body.append( 'kind', 'posts' === field.type ? 'posts' : 'product' );
				body.append( 'ptype', section.ptype || 'post' );
				body.append( 'q', q );

				fetch( D.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( r ) {
						drop.innerHTML = '';

						if ( ! r || ! r.success || ! r.data.hits.length ) {
							drop.hidden = true;
							return;
						}

						r.data.hits.forEach( function ( hit ) {
							drop.appendChild( el( 'button', {
								type: 'button',
								'class': 'ocbe-picks__hit',
								onclick: function () {
									section[ key ] = section[ key ] || [];

									if ( section[ key ].map( Number ).indexOf( hit.id ) < 0 ) {
										section[ key ].push( hit.id );
										state.names[ hit.id ] = hit.label;
									}

									box.value = '';
									drop.hidden = true;
									paintChips();
									touch();
								}
							}, [
								hit.img ? el( 'img', { src: hit.img, alt: '' } ) : null,
								el( 'span', { text: hit.label } )
							] ) );
						} );

						drop.hidden = false;
					} );
			}, 250 );
		} );

		paintChips();
		wrap.appendChild( chips );
		wrap.appendChild( box );
		wrap.appendChild( drop );

		return blockWrap( field, [ wrap ] );
	}

	// What a repeater row calls itself in its folded bar: its heading, or
	// failing that the label of the choice it made (a form field says
	// "Phone" even before it is given a label of its own).
	function rowName( slide, field ) {
		var own = slide.heading || slide.q || slide.title || slide.name || slide.label;

		if ( own ) {
			return String( own );
		}

		var pick = Object.keys( field.sub ).filter( function ( k ) {
			return 'select' === field.sub[ k ].type && slide[ k ] && field.sub[ k ].choices && field.sub[ k ].choices[ slide[ k ] ];
		} )[ 0 ];

		return pick ? String( field.sub[ pick ].choices[ slide[ pick ] ] ) : '';
	}

	function slidesField( section, key, field ) {
		var wrap = el( 'div', { 'class': 'ocbe-slides' } );

		( section[ key ] || [] ).forEach( function ( slide, at ) {
			// A row remembers being open across repaints — choosing a
			// picture repaints the pane and used to fold everything shut.
			if ( undefined === slide.__open ) {
				slide.__open = at === 0 && section[ key ].length === 1;
			}

			var body = el( 'div', { 'class': 'ocbe-slide__body', hidden: slide.__open ? null : 'hidden' } );

			// Working inside a slide brings it to the front of the preview.
			// Only the banner's slides: other lists of rows are not slides.
			var edit = function () {
				if ( 'hero' !== section.type ) {
					return;
				}

				var was = state.slideOn;

				state.slideOn = { section: section, at: at };

				if ( ! was || was.section !== section || was.at !== at ) {
					showSlide();
				}
			};

			body.addEventListener( 'focusin', edit );
			body.addEventListener( 'pointerdown', edit );

			Object.keys( field.sub ).forEach( function ( subKey ) {
				if ( ! shown( slide, field.sub[ subKey ], field.sub ) ) {
					return;
				}

				body.appendChild( fieldRow( slide, subKey, field.sub[ subKey ], field.sub ) );
			} );

			var head = el( 'button', {
				type: 'button',
				'class': 'ocbe-slide__head',
				onclick: function () {
					slide.__open = body.hidden;
					body.hidden = ! body.hidden;

					if ( slide.__open ) {
						edit();
					}
				}
			}, [
				el( 'span', { text: ( field.row || T.slide ) + ' ' + ( at + 1 ) + ( rowName( slide, field ) ? ' — ' + rowName( slide, field ).slice( 0, 18 ) : '' ) } )
			] );

			var tools = el( 'span', { 'class': 'ocbe-slide__tools' }, [
				at > 0 ? el( 'button', {
					type: 'button', html: '&uarr;', 'aria-label': 'up',
					onclick: function () {
						section[ key ].splice( at - 1, 0, section[ key ].splice( at, 1 )[ 0 ] );
						touch();
						paintSettings();
					}
				} ) : null,
				at < section[ key ].length - 1 ? el( 'button', {
					type: 'button', html: '&darr;', 'aria-label': 'down',
					onclick: function () {
						section[ key ].splice( at + 1, 0, section[ key ].splice( at, 1 )[ 0 ] );
						touch();
						paintSettings();
					}
				} ) : null,
				el( 'button', {
					type: 'button', html: '&times;', 'aria-label': T.remove,
					onclick: function () {
						section[ key ].splice( at, 1 );
						touch();
						paintSettings();
					}
				} )
			] );

			wrap.appendChild( el( 'div', { 'class': 'ocbe-slide' }, [
				el( 'div', { 'class': 'ocbe-slide__bar' }, [ head, tools ] ),
				body
			] ) );
		} );

		wrap.appendChild( el( 'button', {
			type: 'button',
			'class': 'ocbe-slides__add',
			text: '+ ' + ( field.add || T.addSlide ),
			onclick: function () {
				section[ key ] = section[ key ] || [];

				var row = blankRow( field.sub );

				row.__open = true;
				section[ key ].push( row );
				touch();
				paintSettings();
			}
		} ) );

		return labelWrap( field, [ wrap ], true );
	}

	function spotsField( section, key, field ) {
		var wrap = el( 'div', { 'class': 'ocbe-spots' } );
		var imgId = Number( section.img || 0 );

		if ( ! imgId || ! state.thumbs[ imgId ] ) {
			wrap.appendChild( el( 'p', { 'class': 'ocbe-f__hint', text: T.noimg } ) );
			return labelWrap( field, [ wrap ], true );
		}

		section[ key ] = section[ key ] || [];

		var stage = el( 'div', { 'class': 'ocbe-spots__stage' } );
		var img = el( 'img', { src: state.thumbs[ imgId ], alt: '' } );

		stage.appendChild( img );

		section[ key ].forEach( function ( spot, at ) {
			var dot = el( 'button', {
				type: 'button',
				'class': 'ocbe-spots__dot' + ( state.spotSel === at ? ' is-on' : '' ),
				style: 'left:' + spot.x + '%;top:' + spot.y + '%',
				text: String( at + 1 )
			} );

			// A dot drags to its exact place; a plain tap just selects it.
			dot.addEventListener( 'pointerdown', function ( ev ) {
				ev.preventDefault();
				ev.stopPropagation();
				dot.setPointerCapture( ev.pointerId );

				var moved = false;

				function mv( e2 ) {
					var box = stage.getBoundingClientRect();

					spot.x = Math.round( Math.min( 100, Math.max( 0, ( ( e2.clientX - box.left ) / box.width ) * 100 ) ) );
					spot.y = Math.round( Math.min( 100, Math.max( 0, ( ( e2.clientY - box.top ) / box.height ) * 100 ) ) );
					dot.style.left = spot.x + '%';
					dot.style.top = spot.y + '%';
					moved = true;
				}

				function up() {
					dot.removeEventListener( 'pointermove', mv );
					dot.removeEventListener( 'pointerup', up );
					dot.removeEventListener( 'pointercancel', up );
					state.spotSel = at;

					if ( moved ) {
						touch();
					}

					paintSettings();
				}

				dot.addEventListener( 'pointermove', mv );
				dot.addEventListener( 'pointerup', up );
				dot.addEventListener( 'pointercancel', up );
			} );

			// The stage's own click must not add a second spot on top.
			dot.addEventListener( 'click', function ( e ) {
				e.stopPropagation();
			} );

			stage.appendChild( dot );
		} );

		stage.addEventListener( 'click', function ( e ) {
			if ( e.target.closest( '.ocbe-spots__dot' ) ) {
				return;
			}

			var box = stage.getBoundingClientRect();

			section[ key ].push( {
				x: Math.round( ( ( e.clientX - box.left ) / box.width ) * 100 ),
				y: Math.round( ( ( e.clientY - box.top ) / box.height ) * 100 ),
				id: 0
			} );
			state.spotSel = section[ key ].length - 1;
			touch();
			paintSettings();
		} );

		wrap.appendChild( stage );

		// An explicit way in — clicking the picture is easy to miss, and with
		// every product removed there was seemingly no way to add one.
		wrap.appendChild( el( 'button', {
			type: 'button',
			'class': 'button ocbe-spots__add',
			text: T.addspot,
			onclick: function () {
				section[ key ].push( { x: 50, y: 50, id: 0 } );
				state.spotSel = section[ key ].length - 1;
				touch();
				paintSettings();
			}
		} ) );
		wrap.appendChild( el( 'p', { 'class': 'ocbe-f__hint', text: T.spothint } ) );

		section[ key ].forEach( function ( spot, at ) {
			var row = el( 'div', { 'class': 'ocbe-spots__row' + ( state.spotSel === at ? ' is-on' : '' ) } );

			row.appendChild( el( 'b', { text: String( at + 1 ) } ) );

			if ( spot.id && state.names[ spot.id ] ) {
				row.appendChild( el( 'span', { 'class': 'ocbe-chip' }, [
					el( 'span', { text: state.names[ spot.id ] } ),
					el( 'button', {
						type: 'button',
						html: '&times;',
						onclick: function () {
							spot.id = 0;
							touch();
							paintSettings();
						}
					} )
				] ) );
			} else {
				var box = el( 'input', { type: 'text', placeholder: T.search } );
				var drop = el( 'div', { 'class': 'ocbe-picks__drop', hidden: 'hidden' } );
				var timer = null;

				box.addEventListener( 'focus', function () {
					state.spotSel = at;
				} );

				box.addEventListener( 'input', function () {
					clearTimeout( timer );
					timer = setTimeout( function () {
						var q = box.value.trim();

						if ( q.length < 2 ) {
							drop.hidden = true;
							return;
						}

						var body = new FormData();

						body.append( 'action', 'oc_blocks_search' );
						body.append( 'nonce', D.nonce );
						body.append( 'kind', 'product' );
						body.append( 'q', q );

						fetch( D.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
							.then( function ( r ) { return r.json(); } )
							.then( function ( r ) {
								drop.innerHTML = '';

								if ( ! r || ! r.success || ! r.data.hits.length ) {
									drop.hidden = true;
									return;
								}

								r.data.hits.forEach( function ( hit ) {
									drop.appendChild( el( 'button', {
										type: 'button',
										'class': 'ocbe-picks__hit',
										onclick: function () {
											spot.id = hit.id;
											state.names[ hit.id ] = hit.label;
											touch();
											paintSettings();
										}
									}, [
										hit.img ? el( 'img', { src: hit.img, alt: '' } ) : null,
										el( 'span', { text: hit.label } )
									] ) );
								} );

								drop.hidden = false;
							} );
					}, 250 );
				} );

				var pickWrap = el( 'span', { 'class': 'ocbe-picks ocbe-spots__pick' }, [ box, drop ] );

				row.appendChild( pickWrap );
			}

			row.appendChild( el( 'button', {
				type: 'button',
				'class': 'ocbe-spots__x',
				html: '&times;',
				'aria-label': T.remove,
				onclick: function () {
					section[ key ].splice( at, 1 );
					state.spotSel = null;
					touch();
					paintSettings();
				}
			} ) );

			wrap.appendChild( row );
		} );

		return labelWrap( field, [ wrap ], true );
	}

	/* ---------- the settings panel ---------- */

	// A group may remember being open (by a key in state) across repaints.
	function group( title, open, remember ) {
		var body = el( 'div', { 'class': 'ocbe-group__body' } );
		var head = el( 'button', {
			type: 'button',
			'class': 'ocbe-group__head',
			onclick: function () {
				box.classList.toggle( 'is-open' );

				if ( remember ) {
					state[ remember ] = box.classList.contains( 'is-open' );
				}
			}
		}, [
			el( 'span', { text: title } ),
			el( 'span', { 'class': 'ocbe-group__chev', html: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>' } )
		] );
		var box = el( 'div', { 'class': 'ocbe-group' + ( open ? ' is-open' : '' ) }, [ head, body ] );

		return { box: box, body: body };
	}

	function paintSettings() {
		var pane = els.settings;

		pane.innerHTML = '';

		if ( null === state.open || ! state.sections[ state.open ] ) {
			pane.appendChild( el( 'p', { 'class': 'ocbe-side__hint', text: state.sections.length ? T.select : T.empty } ) );
			return;
		}

		var section = state.sections[ state.open ];
		var fields = fieldsOf( section );

		pane.appendChild( el( 'h2', { 'class': 'ocbe-side__title', text: D.types[ section.type ].label } ) );

		var content = group( T.content, true );
		var design = group( T.design, true );
		var shell = group( T.shellttl, !! state.shellOpen, 'shellOpen' );

		// Blocks with mobile-only settings get a little device tab: one set
		// of controls at a time instead of everything stacked.
		var hasMobile = Object.keys( fields ).some( function ( key ) {
			return 'm' === fields[ key ].dev;
		} );

		if ( hasMobile ) {
			state.devTab = state.devTab || 'd';

			var devSeg = el( 'div', { 'class': 'ocbe-seg ocbe-devtab' } );

			[ [ 'd', T.devD ], [ 'm', T.devM ] ].forEach( function ( pair ) {
				devSeg.appendChild( el( 'button', {
					type: 'button',
					'class': state.devTab === pair[ 0 ] ? 'is-on' : '',
					text: pair[ 1 ],
					onclick: function () {
						state.devTab = pair[ 0 ];
						paintSettings();
					}
				} ) );
			} );

			design.body.appendChild( devSeg );
		}

		Object.keys( fields ).forEach( function ( key ) {
			if ( ! shown( section, fields[ key ], fields ) ) {
				return;
			}

			// Desktop is the whole picture: every setting that shapes both
			// screens. Mobile holds only what the phone does differently.
			if ( hasMobile && ( fields[ key ].dev || 'd' ) !== state.devTab ) {
				return;
			}

			var row = fieldRow( section, key, fields[ key ], fields );

			if ( row ) {
				( 'design' === fields[ key ].group ? design : content ).body.appendChild( row );
			}
		} );

		// The section's layout has a phone tab of its own: the same width
		// and spacing, each showing the desktop value until it is changed.
		// A phone field names the desktop one it follows (`of`); without it
		// (an older definition) the tab is left out rather than broken.
		var phoneKeys = Object.keys( D.shell ).filter( function ( key ) {
			return 'm' === D.shell[ key ].dev && D.shell[ D.shell[ key ].of ];
		} );

		if ( phoneKeys.length ) {
			state.shellTab = state.shellTab || 'd';

			var shellSeg = el( 'div', { 'class': 'ocbe-seg ocbe-devtab' } );

			[ [ 'd', T.devD ], [ 'm', T.devM ] ].forEach( function ( pair ) {
				shellSeg.appendChild( el( 'button', {
					type: 'button',
					'class': state.shellTab === pair[ 0 ] ? 'is-on' : '',
					text: pair[ 1 ],
					onclick: function () {
						state.shellTab = pair[ 0 ];
						paintSettings();
					}
				} ) );
			} );

			shell.body.appendChild( shellSeg );
		}

		if ( phoneKeys.length && 'm' === state.shellTab ) {
			var phone = {};
			var own = false;

			phoneKeys.forEach( function ( key ) {
				var base = D.shell[ key ].of;

				// Empty (or 0) is "as on the desktop": shown as the desktop
				// value, stored only once it is changed.
				if ( '' === section[ key ] || 0 === Number( section[ key ] ) && 'number' === D.shell[ key ].type ) {
					delete section[ key ];
				}

				own = own || undefined !== section[ key ];
				phone[ key ] = Object.assign( {}, D.shell[ key ], {
					def: undefined !== section[ base ] ? section[ base ] : D.shell[ base ].def
				} );
			} );

			phoneKeys.forEach( function ( key ) {
				if ( shown( section, phone[ key ], phone ) ) {
					shell.body.appendChild( fieldRow( section, key, phone[ key ], phone ) );
				}
			} );

			shell.body.appendChild( own ? el( 'button', {
				type: 'button',
				'class': 'ocbe-link ocbe-shell__same',
				text: T.sameDesk,
				onclick: function () {
					phoneKeys.forEach( function ( key ) {
						delete section[ key ];
					} );
					touch();
					paintSettings();
				}
			} ) : el( 'p', { 'class': 'ocbe-f__hint', text: T.phoneFollows } ) );
		} else {
			Object.keys( D.shell ).forEach( function ( key ) {
				if ( 'on' === key || 'm' === D.shell[ key ].dev || ! shown( section, D.shell[ key ], D.shell ) ) {
					return;
				}

				shell.body.appendChild( fieldRow( section, key, D.shell[ key ], D.shell ) );
			} );
		}

		if ( content.body.children.length ) {
			pane.appendChild( content.box );
		}

		if ( design.body.children.length ) {
			pane.appendChild( design.box );
		}

		pane.appendChild( shell.box );

		pane.appendChild( el( 'button', {
			type: 'button',
			'class': 'ocbe-side__dup',
			text: T.dup,
			onclick: function () {
				state.sections.splice( state.open + 1, 0, JSON.parse( JSON.stringify( section ) ) );
				state.open++;
				touch();
				paintSettings();
			}
		} ) );
	}

	/* ---------- devices ---------- */

	var DEVICES = { desktop: 1280, tablet: 810, mobile: 400 };

	function setDevice( name ) {
		state.device = name;

		els.deviceBtns.forEach( function ( btn ) {
			btn.classList.toggle( 'is-on', btn.dataset.dev === name );
		} );

		fitPreview();
	}

	function fitPreview() {
		var stage = els.stage;
		var frame = els.frame;
		var want = 'desktop' === state.device && D.col && D.col.vw ? D.col.vw : DEVICES[ state.device ];
		var room = stage.clientWidth - 36;

		// A hidden or still-collapsing pane measures zero; try again when
		// it has a size instead of scaling into nonsense.
		if ( room <= 60 || stage.clientHeight <= 60 ) {
			setTimeout( fitPreview, 300 );
			return;
		}

		// On another theme the sections stand in the theme's content column,
		// drawn centred in a frame as wide as the editor's screen (so every
		// width-based rule holds). The column is what the editor edits: it
		// is scaled to fill the stage and the frame's margins are clipped
		// away — otherwise the page read as a narrow strip in a wide grey.
		var col = 'desktop' === state.device && D.col && D.col.w && D.col.w < want ? D.col.w : want;
		var scale = Math.min( 1, Math.max( 0.2, room / col ) );
		var shift = ( want - col ) / 2 * scale;

		[ frame, els.frameB ].forEach( function ( one ) {
			if ( ! one ) {
				return;
			}

			one.style.width = want + 'px';
			one.style.transform = 'scale(' + scale + ')';
			one.style.height = ( ( stage.clientHeight - 30 ) / scale ) + 'px';
			one.style.insetInlineStart = ( -shift ) + 'px';
		} );

		els.frameWrap.style.width = ( col * scale ) + 'px';
		els.frameWrap.style.height = ( stage.clientHeight - 30 ) + 'px';
		els.frameWrap.classList.toggle( 'is-device', 'desktop' !== state.device );
	}

	/* ---------- build the screen ---------- */

	function build() {
		var root = document.getElementById( 'oc-blocks-root' );

		if ( ! root ) {
			return;
		}

		document.body.classList.add( 'ocbe-full' );

		els.status = el( 'span', { 'class': 'ocbe__status' } );
		els.rail = el( 'div', { 'class': 'ocbe-rail__list' } );
		els.settings = el( 'div', { 'class': 'ocbe-side__pane' } );
		els.frame = el( 'iframe', { 'class': 'ocbe-frame is-live', title: 'preview' } );
		els.frameB = el( 'iframe', { 'class': 'ocbe-frame', title: 'preview', 'aria-hidden': 'true' } );
		els.frameWrap = el( 'div', { 'class': 'ocbe-frame__wrap' }, [ els.frame, els.frameB ] );
		els.stage = el( 'div', { 'class': 'ocbe-stage' }, [ els.frameWrap ] );

		[ els.frame, els.frameB ].forEach( function ( one ) {
			one.addEventListener( 'load', function () {
				frameLoaded( one );
			} );
		} );

		var deviceIcons = {
			desktop: '<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2.5" y="4" width="19" height="13" rx="1.5"/><path d="M9 21h6M12 17.5V21"/></svg>',
			tablet: '<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="5" y="2.5" width="14" height="19" rx="2"/><path d="M11 18.5h2"/></svg>',
			mobile: '<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="7" y="2.5" width="10" height="19" rx="2"/><path d="M11 18.5h2"/></svg>'
		};

		els.deviceBtns = Object.keys( DEVICES ).map( function ( name ) {
			return el( 'button', {
				type: 'button',
				'class': 'ocbe-dev__b' + ( state.device === name ? ' is-on' : '' ),
				'data-dev': name,
				'aria-label': name,
				html: deviceIcons[ name ],
				onclick: function () {
					setDevice( name );
				}
			} );
		} );

		// Focus: both side columns fold away, the canvas takes the room.
		var zenBtn = el( 'button', {
			type: 'button',
			'class': 'ocbe-dev__b ocbe-zen',
			'aria-label': T.focus,
			title: T.focus,
			html: '<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M8 3H5a2 2 0 0 0-2 2v3M16 3h3a2 2 0 0 1 2 2v3M8 21H5a2 2 0 0 1-2-2v-3M16 21h3a2 2 0 0 0 2-2v-3"/></svg>',
			onclick: function () {
				root.classList.toggle( 'ocbe--zen' );
				zenBtn.classList.toggle( 'is-on', root.classList.contains( 'ocbe--zen' ) );
				requestAnimationFrame( fitPreview );
			}
		} );

		// On another theme: which layout the page has, switchable at any
		// time (the warning below only appears while it shows nothing).
		var hn = D.hostNote || {};
		var layout = null;
		var hopts = hn.opts || [];
		var hfull = null;
		var hstd = null;
		hopts.forEach( function ( o ) {
			if ( 'full' === o.key ) {
				hfull = o;
			} else if ( ! hstd ) {
				hstd = o;
			}
		} );
		if ( hfull ) {
			var opts = [];
			if ( 'other' === hn.now ) {
				opts.push( el( 'option', { value: '', selected: 'selected', text: hn.otherT } ) );
			}
			hopts.forEach( function ( o ) {
				opts.push( el( 'option', { value: o.url, selected: o.key === hn.now ? 'selected' : null, text: o.label } ) );
			} );
			layout = el( 'label', { 'class': 'ocbe-layout' }, [
				el( 'span', { text: hn.label } ),
				el( 'select', {
					onchange: function () {
						var to = this.value;
						if ( ! to ) {
							return;
						}
						if ( state.dirty && ! window.confirm( T.leave ) ) {
							this.selectedIndex = Array.prototype.findIndex.call( this.options, function ( o ) { return o.defaultSelected; } );
							return;
						}
						state.dirty = false;
						window.location.href = to;
					}
				}, opts )
			] );
		}

		els.undo = el( 'button', {
			type: 'button',
			'class': 'ocbe-dev__b ocbe-undo__b',
			'aria-label': T.undo,
			title: T.undo,
			disabled: 'disabled',
			html: '<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 14L4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/></svg>',
			onclick: undo
		} );
		els.redo = el( 'button', {
			type: 'button',
			'class': 'ocbe-dev__b ocbe-undo__b',
			'aria-label': T.redo,
			title: T.redo,
			disabled: 'disabled',
			html: '<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M15 14l5-5-5-5"/><path d="M20 9H9.5a5.5 5.5 0 0 0 0 11H13"/></svg>',
			onclick: redo
		} );
		els.histBtn = el( 'button', {
			type: 'button',
			'class': 'ocbe-dev__b',
			'aria-label': T.history,
			title: T.history,
			html: '<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3.5 12a8.5 8.5 0 1 0 2.6-6.1L3.5 8.5"/><path d="M3.5 3.5v5h5"/><path d="M12 7.5V12l3 2"/></svg>',
			onclick: openHistory
		} );

		var header = el( 'header', { 'class': 'ocbe-top' }, [
			el( 'a', {
				'class': 'ocbe-top__back',
				href: D.back,
				html: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9.5 5l7 7-7 7"/></svg>'
			} ),
			el( 'span', { 'class': 'ocbe-top__title', text: D.title } ),
			layout,
			el( 'span', { 'class': 'ocbe-dev' }, els.deviceBtns.concat( [ zenBtn ] ) ),
			el( 'span', { 'class': 'ocbe-top__end' }, [
				el( 'span', { 'class': 'ocbe-dev ocbe-undo' }, [ els.undo, els.redo, els.histBtn ] ),
				els.status,
				el( 'a', { 'class': 'ocbe-top__view', href: D.view, target: '_blank', text: T.view } ),
				el( 'button', { type: 'button', 'class': 'ocbe-top__save', text: T.save, onclick: save } )
			] )
		] );

		root.appendChild( header );

		// The page's template leaves its content out (another theme's own
		// home-page template): say so, with the way to one that shows it.
		if ( hn.text ) {
			root.appendChild( el( 'div', { 'class': 'ocbe-note', role: 'alert' }, [
				el( 'span', { text: hn.text } ),
				hstd ? el( 'a', { 'class': 'ocbe-note__btn', href: hstd.url, text: hstd.label } ) : null,
				hfull ? el( 'a', { 'class': 'ocbe-note__btn', href: hfull.url, text: hfull.label } ) : null
			] ) );
		}

		root.appendChild( el( 'div', { 'class': 'ocbe-body' }, [
			el( 'aside', { 'class': 'ocbe-rail' }, [
				el( 'h2', { 'class': 'ocbe-rail__title', text: T.sections } ),
				els.rail
			] ),
			els.stage,
			el( 'aside', { 'class': 'ocbe-side' }, [ els.settings ] )
		] ) );

		paintRail();
		paintSettings();
		fitPreview();
		pushDraft();

		window.addEventListener( 'resize', fitPreview );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', build );
	} else {
		build();
	}
}() );
