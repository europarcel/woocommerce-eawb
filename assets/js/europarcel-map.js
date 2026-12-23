/**
 * Map of the lockers, loaded with Leaflet only when the customer opens it.
 *
 * It draws the list it is given and nothing else. Lockers that would cover each other are one
 * circle with their number; a touch on it comes closer.
 *
 * @package Europarcel
 * @since   2.0.0
 */
window.europarcelMap = function ( node, options ) {
	'use strict';

	const { tiles, label, zoom: zoomWords, logo, onPick, onFail } = options;
	const L = window.L;
	const CELL = 62;
	const calm = window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
	// The middle of Romania, until there are lockers to show
	const map = L.map( node, { zoomControl: false, attributionControl: true, zoomAnimation: ! calm, fadeAnimation: ! calm, markerZoomAnimation: ! calm } ).setView( [ 45.94, 24.97 ], 6 );
	const pins = L.layerGroup().addTo( map );
	let list = [];
	let picked = null;
	let shown = null;
	let person = null;
	let loaded = false;
	let errors = 0;

	node.setAttribute( 'role', 'region' );
	node.setAttribute( 'aria-label', label );
	map.attributionControl.setPrefix( false );
	L.control.zoom( { position: 'bottomright', zoomInTitle: zoomWords[ 0 ], zoomOutTitle: zoomWords[ 1 ] } ).addTo( map );
	L.tileLayer( tiles.url, { attribution: tiles.attribution, maxZoom: tiles.max, referrerPolicy: 'strict-origin-when-cross-origin' } )
		.on( 'tileload', () => {
			loaded = true;
		} )
		.on( 'tileerror', () => {
			// A map without images helps nobody; one missing image does not matter
			if ( ! loaded && ++errors === 3 ) {
				onFail();
			}
		} )
		.addTo( map );

	const placed = ( locker ) => locker.lat && locker.lng;

	function pin( locker, isPicked ) {
		const image = document.createElement( 'img' );
		image.src = logo( locker.carrier );
		image.alt = '';
		const icon = L.divIcon( { className: 'eawb-pin' + ( isPicked ? ' is-on' : '' ), html: image, iconSize: isPicked ? [ 76, 44 ] : [ 60, 36 ], iconAnchor: isPicked ? [ 38, 51 ] : [ 30, 42 ] } );
		// The list has the same lockers, so the keyboard does not walk through hundreds of pins
		return L.marker( [ locker.lat, locker.lng ], { icon, keyboard: false, title: locker.name, zIndexOffset: isPicked ? 1000 : 0 } ).on( 'click', () => onPick( locker ) );
	}

	function draw() {
		const zoom = map.getZoom();
		const bounds = map.getBounds().pad( 0.15 );
		const cells = {};
		pins.clearLayers();
		list.forEach( ( locker ) => {
			if ( placed( locker ) && ( ! picked || locker.id !== picked.id ) && bounds.contains( [ locker.lat, locker.lng ] ) ) {
				const point = map.project( [ locker.lat, locker.lng ], zoom );
				const key = Math.floor( point.x / CELL ) + ':' + Math.floor( point.y / CELL );
				( cells[ key ] = cells[ key ] || [] ).push( locker );
			}
		} );
		Object.values( cells ).forEach( ( group ) => {
			if ( group.length === 1 || zoom >= tiles.max ) {
				group.forEach( ( locker ) => pin( locker, false ).addTo( pins ) );
				return;
			}
			const area = L.latLngBounds( group.map( ( locker ) => [ locker.lat, locker.lng ] ) );
			const text = document.createElement( 'span' );
			text.textContent = group.length;
			const size = group.length > 99 ? 50 : 44;
			L.marker( area.getCenter(), { icon: L.divIcon( { className: 'eawb-pins', html: text, iconSize: [ size, size ] } ), keyboard: false } )
				.on( 'click', () => map.fitBounds( area, { padding: [ 60, 60 ], maxZoom: Math.min( tiles.max, zoom + 3 ) } ) )
				.addTo( pins );
		} );
		if ( picked && placed( picked ) ) {
			pin( picked, true ).addTo( pins );
		}
		if ( person ) {
			L.marker( person, { icon: L.divIcon( { className: 'eawb-me', iconSize: [ 20, 20 ] } ), keyboard: false, interactive: false } ).addTo( pins );
		}
	}

	map.on( 'moveend', draw );

	return {
		/** Show a list; the nearest ones decide where the map looks. */
		show( lockers, chosen, origin ) {
			map.invalidateSize( { animate: false } );
			picked = chosen;
			person = origin ? [ origin.lat, origin.lng ] : null;
			if ( lockers !== shown ) {
				shown = lockers;
				list = lockers;
				const first = lockers.filter( placed ).slice( 0, 12 ).map( ( locker ) => [ locker.lat, locker.lng ] );
				if ( picked && placed( picked ) ) {
					first.splice( 6, 6, [ picked.lat, picked.lng ] );
				}
				if ( person ) {
					first.splice( 5, 7, person );
				}
				if ( first.length ) {
					map.fitBounds( L.latLngBounds( first ), { padding: [ 44, 56 ], maxZoom: 16, animate: false } );
				}
			}
			draw();
		},
		/** Mark a locker and, when it was chosen from the list, bring it into the view. */
		pick( locker, move ) {
			picked = locker;
			if ( move && placed( locker ) ) {
				map.setView( [ locker.lat, locker.lng ], Math.max( map.getZoom(), 15 ), { animate: ! calm } );
			}
			draw();
		},
		resize() {
			map.invalidateSize( { animate: false } );
		},
		remove() {
			map.remove();
		},
	};
};
