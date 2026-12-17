( function () {
	function fetchEvents( params ) {
		var body = new URLSearchParams();
		body.set( 'action', 'nnr_load_more_events' );
		Object.keys( params ).forEach( function ( key ) {
			body.set( key, params[ key ] || '' );
		} );

		return fetch( window.NNREventsFrontend.ajaxUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
			credentials: 'same-origin',
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( ! json.success ) {
					throw new Error( 'nnr_load_more_events failed' );
				}
				return json;
			} );
	}

	function listParts( wrap ) {
		return {
			grid: wrap.querySelector( '.nnr-events' ),
			btn: wrap.querySelector( '.nnr-events__load-more' ),
			btnWrap: wrap.querySelector( '.nnr-events__load-more-wrap' ),
		};
	}

	function setHasMore( parts, hasMore ) {
		parts.btn.hidden = ! hasMore;
		if ( parts.btnWrap ) {
			parts.btnWrap.hidden = ! hasMore;
		}
	}

	// Appends the next page of results.
	function loadMore( wrap ) {
		var parts = listParts( wrap );
		var btn = parts.btn;

		return fetchEvents( {
			offset: btn.dataset.offset,
			limit: btn.dataset.limit,
			category: btn.dataset.category,
			last_date: btn.dataset.lastDate,
			layout: btn.dataset.layout,
			image: btn.dataset.image,
			color: btn.dataset.color,
		} ).then( function ( json ) {
			if ( json.data.html ) {
				parts.grid.insertAdjacentHTML( 'beforeend', json.data.html );
			}
			btn.dataset.lastDate = json.data.last_date || '';
			btn.dataset.offset = String( parseInt( btn.dataset.offset, 10 ) + parseInt( btn.dataset.limit, 10 ) );
			setHasMore( parts, json.data.has_more );
			return json.data.has_more;
		} );
	}

	// Replaces the whole list with one category (or all).
	function showCategory( wrap, category ) {
		var parts = listParts( wrap );
		var btn = parts.btn;

		wrap.querySelectorAll( '.nnr-events__filter-pill' ).forEach( function ( p ) {
			var on = ( p.dataset.category || '' ) === category;
			p.classList.toggle( 'is-active', on );
			p.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
		} );
		parts.grid.classList.add( 'is-loading' );

		return fetchEvents( {
			offset: 0,
			limit: btn.dataset.limit,
			category: category,
			last_date: '',
			layout: btn.dataset.layout,
			image: btn.dataset.image,
			color: btn.dataset.color,
		} )
			.then( function ( json ) {
				parts.grid.innerHTML = json.data.html || '';
				btn.dataset.category = category;
				btn.dataset.offset = btn.dataset.limit;
				btn.dataset.lastDate = json.data.last_date || '';
				setHasMore( parts, json.data.has_more );
				return json.data.has_more;
			} )
			.finally( function () {
				parts.grid.classList.remove( 'is-loading' );
			} );
	}

	// "Load More" button.
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.nnr-events__load-more' );
		var wrap = btn ? btn.closest( '.nnr-events-wrap' ) : null;
		if ( ! wrap || ! window.NNREventsFrontend ) {
			return;
		}
		e.preventDefault();

		var originalText = btn.textContent;
		btn.disabled = true;
		btn.textContent = window.NNREventsFrontend.loadingText;

		loadMore( wrap )
			.catch( function () {} )
			.then( function () {
				btn.disabled = false;
				btn.textContent = originalText;
			} );
	} );

	// Category filter pills.
	document.addEventListener( 'click', function ( e ) {
		var pill = e.target.closest( '.nnr-events__filter-pill' );
		if ( ! pill || pill.classList.contains( 'is-active' ) ) {
			return;
		}
		var wrap = pill.closest( '.nnr-events-wrap' );
		if ( ! wrap || ! wrap.querySelector( '.nnr-events__load-more' ) || ! window.NNREventsFrontend ) {
			return;
		}
		e.preventDefault();
		showCategory( wrap, pill.dataset.category || '' ).catch( function () {} );
	} );

	/*
	 * Coming back from an event page puts the list back where it was. The
	 * browser can't do this on its own once "Load More" or a filter has
	 * changed the list, because the page comes back in its original state.
	 * Clicking a card saves the filter, how many events were loaded and
	 * where the card sat on screen; coming back reloads that many and
	 * scrolls the card to the same spot.
	 */
	var STATE_KEY = 'nnrEventsListState';

	function readState() {
		try {
			return JSON.parse( window.sessionStorage.getItem( STATE_KEY ) || 'null' );
		} catch ( err ) {
			return null;
		}
	}

	function saveListState( link ) {
		var wrap = link.closest( '.nnr-events-wrap' );
		if ( ! wrap ) {
			return;
		}
		var btn = wrap.querySelector( '.nnr-events__load-more' );
		var wraps = Array.prototype.slice.call( document.querySelectorAll( '.nnr-events-wrap' ) );
		try {
			window.sessionStorage.setItem( STATE_KEY, JSON.stringify( {
				path: window.location.pathname,
				wrap: wraps.indexOf( wrap ),
				href: link.getAttribute( 'href' ),
				top: link.closest( '.nnr-event-card' ).getBoundingClientRect().top,
				category: btn ? btn.dataset.category || '' : null,
				loaded: btn ? parseInt( btn.dataset.offset, 10 ) : 0,
			} ) );
		} catch ( err ) {}
	}

	// The title is the real link.
	document.addEventListener( 'click', function ( e ) {
		var link = e.target.closest( '.nnr-event-card__title a' );
		if ( link ) {
			saveListState( link );
		}
	} );

	/*
	 * A click anywhere else on a card opens its event page too. Done here
	 * rather than with a link covering the card, so the card's text can
	 * still be highlighted: a click that ends a text selection is ignored.
	 */
	function cardLinkFor( e ) {
		var card = e.target.closest( '.nnr-event-card' );
		if ( ! card || e.target.closest( 'a, button, summary, input, select, textarea' ) ) {
			return null;
		}
		var selection = window.getSelection ? window.getSelection() : null;
		if ( selection && ! selection.isCollapsed && card.contains( selection.anchorNode ) ) {
			return null;
		}
		return card.querySelector( '.nnr-event-card__title a' );
	}

	document.addEventListener( 'click', function ( e ) {
		var link = cardLinkFor( e );
		if ( ! link || 0 !== e.button ) {
			return;
		}
		if ( e.metaKey || e.ctrlKey || e.shiftKey ) {
			window.open( link.href, '_blank', 'noopener' );
			return;
		}
		saveListState( link );
		window.location.href = link.href;
	} );

	// Middle-click opens it in a new tab, as it would on a link.
	document.addEventListener( 'auxclick', function ( e ) {
		var link = 1 === e.button ? cardLinkFor( e ) : null;
		if ( link ) {
			window.open( link.href, '_blank', 'noopener' );
		}
	} );

	function isBackNavigation() {
		var nav = window.performance && window.performance.getEntriesByType ? window.performance.getEntriesByType( 'navigation' )[ 0 ] : null;
		return !! nav && 'back_forward' === nav.type;
	}

	function scrollToCard( wrap, state ) {
		var links = wrap.querySelectorAll( '.nnr-event-card__title a' );
		for ( var i = 0; i < links.length; i++ ) {
			if ( links[ i ].getAttribute( 'href' ) === state.href ) {
				var card = links[ i ].closest( '.nnr-event-card' );
				window.scrollTo( 0, window.pageYOffset + card.getBoundingClientRect().top - state.top );
				return;
			}
		}
	}

	function restoreList() {
		var state = readState();
		if ( ! state || state.path !== window.location.pathname || ! isBackNavigation() ) {
			return;
		}
		var wrap = document.querySelectorAll( '.nnr-events-wrap' )[ state.wrap ];
		if ( ! wrap ) {
			return;
		}
		var btn = wrap.querySelector( '.nnr-events__load-more' );
		var steps = Promise.resolve( true );

		if ( btn && window.NNREventsFrontend ) {
			if ( state.category !== null && state.category !== ( btn.dataset.category || '' ) ) {
				steps = showCategory( wrap, state.category );
			}
			// Load pages one at a time until as many events are showing as before.
			var more = function ( hasMore ) {
				if ( hasMore && parseInt( btn.dataset.offset, 10 ) < state.loaded ) {
					return loadMore( wrap ).then( more );
				}
				return null;
			};
			steps = steps.then( function ( hasMore ) {
				return more( hasMore !== false && ! btn.hidden );
			} );
		}

		if ( 'scrollRestoration' in window.history ) {
			window.history.scrollRestoration = 'manual';
		}
		steps
			.catch( function () {} )
			.then( function () {
				scrollToCard( wrap, state );
				// Once images and fonts settle, line it up again.
				if ( 'complete' !== document.readyState ) {
					window.addEventListener( 'load', function () {
						scrollToCard( wrap, state );
					} );
				}
			} );
	}

	restoreList();


	// An event page's "All events" link goes back in history when that's
	// where the visitor came from, so the list comes back where they left it.
	document.addEventListener( 'click', function ( e ) {
		var back = e.target.closest( '.nnr-event-page__back' );
		if ( ! back || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0 ) {
			return;
		}
		var state = readState();
		var from;
		try {
			from = new URL( document.referrer );
		} catch ( err ) {
			return;
		}
		if ( from.origin === window.location.origin && state && state.path === from.pathname && window.history.length > 1 ) {
			e.preventDefault();
			window.history.back();
		}
	} );

	/*
	 * Share button on an event page. Phones and tablets open their own share
	 * sheet; on a computer that sheet is clumsy (on Windows especially), so
	 * the link is copied instead.
	 */
	function copyText( text ) {
		if ( window.navigator.clipboard && window.isSecureContext ) {
			return window.navigator.clipboard.writeText( text );
		}
		return new Promise( function ( resolve, reject ) {
			var field = document.createElement( 'textarea' );
			field.value = text;
			field.setAttribute( 'readonly', '' );
			field.style.position = 'fixed';
			field.style.opacity = '0';
			document.body.appendChild( field );
			field.select();
			var ok = document.execCommand( 'copy' );
			document.body.removeChild( field );
			( ok ? resolve : reject )();
		} );
	}

	var shareNoteTimer = null;

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.nnr-event-page__share' );
		if ( ! btn ) {
			return;
		}
		var url = btn.dataset.nnrShareUrl || window.location.href;
		var title = btn.dataset.nnrShareTitle || document.title;
		var touch = window.matchMedia && window.matchMedia( '(pointer: coarse)' ).matches;

		if ( touch && window.navigator.share ) {
			window.navigator.share( { title: title, url: url } ).catch( function () {} );
			return;
		}

		var note = btn.parentNode.querySelector( '.nnr-event-page__share-note' );
		copyText( url ).then( function () {
			if ( ! note ) {
				return;
			}
			note.textContent = note.dataset.nnrCopiedText || 'Link copied';
			clearTimeout( shareNoteTimer );
			shareNoteTimer = setTimeout( function () {
				note.textContent = '';
			}, 2500 );
		} ).catch( function () {
			window.prompt( title, url );
		} );
	} );

	// "Add to Calendar" dropdown: toggle open/closed, close on outside click.
	function closeAllCalMenus( except ) {
		document.querySelectorAll( '.nnr-event-card__cal-menu' ).forEach( function ( menu ) {
			if ( menu === except ) {
				return;
			}
			menu.hidden = true;
			var btn = menu.previousElementSibling;
			if ( btn ) {
				btn.setAttribute( 'aria-expanded', 'false' );
			}
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.nnr-event-card__ics' );

		if ( btn ) {
			e.preventDefault();
			var menu = btn.nextElementSibling;
			if ( ! menu ) {
				return;
			}
			var willOpen = menu.hidden;
			closeAllCalMenus( willOpen ? menu : null );
			menu.hidden = ! willOpen;
			btn.setAttribute( 'aria-expanded', willOpen ? 'true' : 'false' );
			return;
		}

		if ( ! e.target.closest( '.nnr-event-card__cal-menu' ) ) {
			closeAllCalMenus();
		}
	} );

	document.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' === e.key ) {
			closeAllCalMenus();
		}
	} );

	// Image lightbox: click (or Enter/Space) an event image to view it enlarged.
	var lightbox = null;
	var lightboxImg = null;
	var lightboxOpenerEl = null;

	function buildLightbox() {
		if ( lightbox ) {
			return;
		}
		lightbox = document.createElement( 'div' );
		lightbox.className = 'nnr-lightbox';
		lightbox.hidden = true;

		lightboxImg = document.createElement( 'img' );
		lightboxImg.className = 'nnr-lightbox__img';
		lightboxImg.alt = '';

		var closeBtn = document.createElement( 'button' );
		closeBtn.type = 'button';
		closeBtn.className = 'nnr-lightbox__close';
		closeBtn.setAttribute( 'aria-label', window.NNREventsFrontend ? window.NNREventsFrontend.closeLightboxText : 'Close' );
		closeBtn.innerHTML = '&times;';

		lightbox.appendChild( lightboxImg );
		lightbox.appendChild( closeBtn );
		document.body.appendChild( lightbox );

		closeBtn.addEventListener( 'click', closeLightbox );
		lightbox.addEventListener( 'click', function ( e ) {
			if ( e.target === lightbox ) {
				closeLightbox();
			}
		} );
	}

	function openLightbox( url, opener ) {
		buildLightbox();
		lightboxImg.src = url;
		lightbox.hidden = false;
		document.body.classList.add( 'nnr-lightbox-open' );
		lightboxOpenerEl = opener || null;
		lightbox.querySelector( '.nnr-lightbox__close' ).focus();
	}

	function closeLightbox() {
		if ( ! lightbox || lightbox.hidden ) {
			return;
		}
		lightbox.hidden = true;
		lightboxImg.src = '';
		document.body.classList.remove( 'nnr-lightbox-open' );
		if ( lightboxOpenerEl ) {
			lightboxOpenerEl.focus();
			lightboxOpenerEl = null;
		}
	}

	document.addEventListener( 'click', function ( e ) {
		var trigger = e.target.closest( '[data-nnr-lightbox]' );
		if ( ! trigger ) {
			return;
		}
		openLightbox( trigger.dataset.nnrLightbox, trigger );
	} );

	document.addEventListener( 'keydown', function ( e ) {
		var trigger = e.target.closest && e.target.closest( '[data-nnr-lightbox]' );
		if ( trigger && ( 'Enter' === e.key || ' ' === e.key ) ) {
			e.preventDefault();
			openLightbox( trigger.dataset.nnrLightbox, trigger );
			return;
		}
		if ( 'Escape' === e.key ) {
			closeLightbox();
		}
	} );
} )();
