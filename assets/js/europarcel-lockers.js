/**
 * Dialog where the customer chooses a locker: a list that can be searched and the eAWB map.
 *
 * Used by the classic checkout and by the checkout block:
 * europarcelLockers.open( view, onChoose ), where onChoose gets the locker and returns a promise.
 *
 * @package Europarcel
 * @since   2.0.0
 */
( function () {
	'use strict';

	const { __, sprintf, _n } = wp.i18n;
	const data = window.europarcelLockersData;
	const PAGE = 40;
	const lists = {};

	/** Element with properties and children; text is always text, never HTML. */
	function el( tag, props, ...children ) {
		const node = document.createElement( tag );
		Object.entries( props || {} ).forEach( ( [ name, value ] ) => {
			if ( name.slice( 0, 2 ) === 'on' ) {
				node.addEventListener( name.slice( 2 ), value );
			} else if ( value === true ) {
				node.setAttribute( name, '' );
			} else if ( value !== false && value !== undefined && value !== null ) {
				node.setAttribute( name, value );
			}
		} );
		children.flat().forEach( ( child ) => child !== null && child !== undefined && child !== false && node.append( child ) );
		return node;
	}

	function fill( node, ...children ) {
		node.textContent = '';
		children.flat().forEach( ( child ) => child && node.append( child ) );
	}

	/** Text without diacritics and capitals, so "Iasi" finds "Iași". */
	function plain( text ) {
		return String( text || '' ).normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase();
	}

	function countyName( code ) {
		const county = data.counties.find( ( item ) => item[ 0 ] === code );
		return county ? county[ 1 ] : '';
	}

	/** Lockers of a county, asked for once for each page. */
	function read( instance, county ) {
		const key = instance + county;
		if ( ! lists[ key ] ) {
			const query = new URLSearchParams( { action: 'europarcelcomwc_lockers', instance_id: instance, county } );
			lists[ key ] = fetch( data.ajaxUrl + '?' + query, { credentials: 'same-origin' } )
				.then( ( answer ) => answer.json() )
				.then( ( answer ) => {
					if ( ! answer.success ) {
						throw new Error();
					}
					return answer.data;
				} );
			lists[ key ].catch( () => delete lists[ key ] );
		}
		return lists[ key ];
	}

	function open( view, onChoose ) {
		let county = view.county;
		let shown = PAGE;
		let mapTimer;
		const network = ( id ) => view.networks.find( ( item ) => item.id === id ) || { name: '', logo: '' };
		const inTown = ( locker ) => plain( locker.locality ) === plain( view.town );

		const status = el( 'p', { class: 'europarcel-lockers__status', role: 'status' } );
		const error = el( 'p', { class: 'europarcel-lockers__error', role: 'alert' } );
		const items = el( 'ul', { class: 'europarcel-lockers__list' } );
		const countyField = el( 'select', { id: 'europarcel-county', onchange: () => { county = countyField.value; search.value = ''; draw(); drawMap(); } }, el( 'option', { value: '' }, __( 'Choose the county', 'europarcel-com' ) ), data.counties.map( ( item ) => el( 'option', { value: item[ 0 ], selected: item[ 0 ] === county }, item[ 1 ] ) ) );
		const search = el( 'input', { type: 'search', id: 'europarcel-search', autocomplete: 'off', placeholder: __( 'Town, street or name', 'europarcel-com' ), oninput: () => { shown = PAGE; draw(); } } );
		const map = el( 'div', { class: 'europarcel-lockers__map' } );
		const list = el(
			'div',
			{ class: 'europarcel-lockers__side' },
			el( 'div', { class: 'europarcel-lockers__fields' }, el( 'p', {}, el( 'label', { for: 'europarcel-county' }, __( 'County', 'europarcel-com' ) ), countyField ), el( 'p', {}, el( 'label', { for: 'europarcel-search' }, __( 'Search', 'europarcel-com' ) ), search ) ),
			status,
			items
		);
		const tab = ( name, label ) => el( 'button', { type: 'button', class: 'europarcel-lockers__tab', 'data-view': name, onclick: () => show( name ) }, label );
		const tabs = el( 'div', { class: 'europarcel-lockers__tabs' }, tab( 'list', __( 'List', 'europarcel-com' ) ), tab( 'map', __( 'Map', 'europarcel-com' ) ) );
		const dialog = el(
			'dialog',
			{ class: 'europarcel-lockers', 'aria-labelledby': 'europarcel-lockers-title' },
			el( 'div', { class: 'europarcel-lockers__head' }, el( 'h2', { id: 'europarcel-lockers-title', tabindex: -1, autofocus: true }, __( 'Choose the locker', 'europarcel-com' ) ), tabs, el( 'button', { type: 'button', class: 'europarcel-lockers__close', onclick: () => dialog.close() }, __( 'Close', 'europarcel-com' ) ) ),
			error,
			view.networks.some( ( item ) => item.price ) && el( 'p', { class: 'europarcel-lockers__prices' }, view.networks.filter( ( item ) => item.price ).map( ( item ) => el( 'span', {}, item.name + ' ', el( 'strong', {}, item.price ) ) ) ),
			el( 'div', { class: 'europarcel-lockers__body' }, list, map )
		);

		/** On a phone only one of the two fits, on a larger screen both are visible. */
		function show( name ) {
			dialog.dataset.view = name;
			tabs.childNodes.forEach( ( button ) => button.setAttribute( 'aria-pressed', String( button.dataset.view === name ) ) );
		}

		function choose( locker, button ) {
			error.textContent = '';
			dialog.classList.add( 'is-busy' );
			if ( button ) {
				button.disabled = true;
			}
			Promise.resolve( onChoose( {
				instance_id: view.instance,
				locker_id: locker.id,
				carrier_id: locker.carrier_id,
				carrier_name: locker.carrier_name || network( Number( locker.carrier_id ) ).name,
				locker_name: locker.name,
				locker_address: locker.address,
				locker_locality: locker.locality || locker.locality_name || '',
				locker_county: locker.county_name || countyName( county ),
			} ) ).then(
				() => dialog.close(),
				( refused ) => {
					dialog.classList.remove( 'is-busy' );
					if ( button ) {
						button.disabled = false;
					}
					error.textContent = ( refused && refused.message ) || __( 'The locker could not be saved. Please choose it again.', 'europarcel-com' );
				}
			);
		}

		function row( locker ) {
			const logo = network( locker.carrier_id );
			const button = el( 'button', { type: 'button', class: 'europarcel-lockers__pick', onclick: () => choose( locker, button ) }, el( 'img', { src: logo.logo, alt: logo.name, width: 48, height: 24, loading: 'lazy' } ), el( 'span', {}, el( 'strong', {}, locker.name ), el( 'span', {}, locker.address + ', ' + locker.locality ) ), logo.price && el( 'span', { class: 'europarcel-lockers__price' }, logo.price ) );
			return el( 'li', {}, button );
		}

		function draw() {
			items.textContent = '';
			if ( ! county ) {
				status.textContent = __( 'Choose the county to see its lockers.', 'europarcel-com' );
				return;
			}
			const asked = county;
			status.textContent = __( 'Loading...', 'europarcel-com' );
			read( view.instance, county ).then(
				( all ) => {
					if ( asked !== county ) {
						return;
					}
					const words = plain( search.value ).split( /\s+/ ).filter( Boolean );
					let found = all.filter( ( locker ) => {
						const text = plain( [ locker.name, locker.address, locker.locality, network( locker.carrier_id ).name ].join( ' ' ) );
						return words.every( ( word ) => text.includes( word ) );
					} );
					// The lockers of the customer's town come first
					found = found.filter( inTown ).concat( found.filter( ( locker ) => ! inTown( locker ) ) );
					/* translators: %d: number of lockers */
					status.textContent = found.length ? sprintf( _n( '%d locker', '%d lockers', found.length, 'europarcel-com' ), found.length ) : __( 'No locker found. Try another word or another county.', 'europarcel-com' );
					fill( items, found.slice( 0, shown ).map( row ), found.length > shown && el( 'li', {}, el( 'button', { type: 'button', class: 'europarcel-lockers__more', onclick: () => { shown += PAGE; draw(); } }, __( 'Show more', 'europarcel-com' ) ) ) );
				},
				() => {
					if ( asked === county ) {
						status.textContent = __( 'The list of lockers did not load.', 'europarcel-com' );
						fill( items, el( 'li', {}, el( 'button', { type: 'button', class: 'europarcel-lockers__more', onclick: draw }, __( 'Try again', 'europarcel-com' ) ) ) );
					}
				}
			);
		}

		function drawMap() {
			clearTimeout( mapTimer );
			const query = new URLSearchParams( { country_code: 'RO', carrier_id: view.networks.map( ( item ) => item.id ).join( ',' ) } );
			if ( county ) {
				query.set( 'county_name', county );
			}
			if ( county === view.county && view.town ) {
				query.set( 'locality_name', view.town );
			}
			query.set( 'lang', document.documentElement.lang.slice( 0, 2 ) === 'ro' ? 'ro' : 'en' );
			fill( map, el( 'iframe', { src: data.mapUrl + '?' + query, title: __( 'Map of the lockers', 'europarcel-com' ) } ) );
			// The map says when it is ready; without a word from it the list is still there
			mapTimer = setTimeout( () => fill( map, el( 'div', { class: 'europarcel-lockers__nomap' }, el( 'p', {}, __( 'The map did not open. You can choose from the list.', 'europarcel-com' ) ), el( 'button', { type: 'button', class: 'europarcel-lockers__more', onclick: drawMap }, __( 'Try again', 'europarcel-com' ) ) ) ), 15000 );
		}

		function fromMap( event ) {
			if ( event.origin !== new URL( data.mapUrl ).origin || ! event.data ) {
				return;
			}
			if ( event.data.type === 'locker-selected' && event.data.locker ) {
				choose( event.data.locker );
			} else if ( event.data.type === 'map-close-request' ) {
				dialog.close();
			} else if ( event.data.type === 'map-ready' || event.data.type === 'map-error' ) {
				clearTimeout( mapTimer );
			}
		}

		dialog.addEventListener( 'click', ( event ) => event.target === dialog && dialog.close() );
		dialog.addEventListener( 'close', () => {
			clearTimeout( mapTimer );
			window.removeEventListener( 'message', fromMap );
			document.documentElement.classList.remove( 'europarcel-lockers-open' );
			dialog.remove();
		} );
		window.addEventListener( 'message', fromMap );
		document.body.append( dialog );
		document.documentElement.classList.add( 'europarcel-lockers-open' );
		show( 'map' );
		draw();
		drawMap();
		if ( dialog.showModal ) {
			dialog.showModal();
		} else {
			// Browsers from before 2022 show it without keeping the keyboard inside
			dialog.setAttribute( 'open', '' );
			dialog.close = () => dialog.dispatchEvent( new Event( 'close' ) );
		}
	}

	window.europarcelLockers = { open };
} )();
