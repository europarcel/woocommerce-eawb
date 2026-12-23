/**
 * Lockers at checkout: the ones near the customer inside the page and the window with all of them.
 *
 * Used by the classic checkout and by the checkout block:
 * europarcelLockers.near( node, view, onChoose, onHome ) and europarcelLockers.open( view, onChoose ),
 * where onChoose gets the locker and returns a promise, and onHome gets the home delivery of the view. Both show the same list in the same order,
 * and the map shows exactly the lockers of that list.
 *
 * @package Europarcel
 * @since   2.0.0
 */
( function () {
	'use strict';

	const { __, sprintf, _n } = wp.i18n;
	const data = window.europarcelLockersData;
	const PAGE = 40;
	const PHONE = '(max-width: 782px)';
	const lists = {};
	const states = {};
	let mapFiles = null;
	let count = 0;

	// County towns, so "Oradea" typed in Cluj finds its county without another question
	const TOWNS = 'AB:alba iulia,AR:arad,AG:pitesti,BC:bacau,BH:oradea,BN:bistrita,BT:botosani,BV:brasov,BR:braila,B:bucuresti,BZ:buzau,CS:resita,CL:calarasi,CJ:cluj napoca,CT:constanta,CV:sfantu gheorghe,DB:targoviste,DJ:craiova,GL:galati,GR:giurgiu,GJ:targu jiu,HR:miercurea ciuc,HD:deva,IL:slobozia,IS:iasi,IF:voluntari,MM:baia mare,MH:drobeta turnu severin,MS:targu mures,NT:piatra neamt,OT:slatina,PH:ploiesti,SM:satu mare,SJ:zalau,SB:sibiu,SV:suceava,TR:alexandria,TM:timisoara,TL:tulcea,VS:vaslui,VL:ramnicu valcea,VN:focsani';
	const COMMON = 'str strada bd bdul bulevardul calea sos soseaua aleea piata nr numarul bl bloc jud judetul com comuna sat satul oras orasul municipiul mun loc romania'.split( ' ' );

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
		fill( node, ...children );
		return node;
	}

	function fill( node, ...children ) {
		node.textContent = '';
		node.append( ...children.flat().filter( ( child ) => child || child === 0 ) );
	}

	function icon( name, size = 20 ) {
		const svg = document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
		Object.entries( { class: 'eawb-i', width: size, height: size, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': 1.75, 'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true', focusable: 'false' } ).forEach( ( [ key, value ] ) => svg.setAttribute( key, value ) );
		const path = document.createElementNS( 'http://www.w3.org/2000/svg', 'path' );
		path.setAttribute( 'd', data.icons[ name ] );
		svg.append( path );
		return svg;
	}

	/** Words without diacritics and capitals, so "Iasi" finds "Iași" and "Sectorul 3" finds "Sector 3". */
	function plain( text ) {
		return String( text || '' ).normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase().replace( /[^a-z0-9]+/g, ' ' ).replace( /\bsector(?:ul)? (\d)/g, 'sector$1' ).trim();
	}

	function words( text ) {
		return plain( text ).split( ' ' ).filter( ( word ) => word && ! COMMON.includes( word ) );
	}

	/** Meters between two places. */
	function meters( a, b ) {
		if ( ! a || ! b || ! b.lat || ! b.lng ) {
			return Infinity;
		}
		const rad = Math.PI / 180;
		const x = ( b.lng - a.lng ) * rad * Math.cos( ( ( a.lat + b.lat ) / 2 ) * rad );
		return Math.hypot( x, ( b.lat - a.lat ) * rad ) * 6371000;
	}

	function far( distance ) {
		if ( distance === Infinity ) {
			return '';
		}
		return distance < 950 ? Math.max( 50, Math.round( distance / 50 ) * 50 ) + ' m' : ( distance / 1000 ).toLocaleString( document.documentElement.lang || undefined, { maximumFractionDigits: distance < 9950 ? 1 : 0 } ) + ' km';
	}

	/** Lockers of a county, asked for once for each page. */
	function read( instance, county ) {
		const key = instance + county;
		if ( ! lists[ key ] ) {
			const query = new URLSearchParams( { action: 'europarcelcomwc_lockers', instance_id: instance, county, v: data.version } );
			lists[ key ] = fetch( data.ajaxUrl + '?' + query, { credentials: 'same-origin' } )
				.then( ( answer ) => answer.json() )
				.then( ( answer ) => {
					if ( ! answer.success ) {
						throw new Error();
					}
					return answer.data.map( ( [ id, carrier, name, address, town, lat, lng, hours, noCard ] ) => ( { id, carrier, name, address, town, lat, lng, hours, noCard, county, words: ' ' + plain( [ name, address, town, county === 'B' ? 'bucuresti' : '' ].join( ' ' ) ) + ' ' } ) );
				} );
			lists[ key ].catch( () => delete lists[ key ] );
		}
		return lists[ key ];
	}

	/** What was searched and from where, shared by the page and the window; a new address starts again. */
	function stateOf( view ) {
		const key = [ view.county, view.town, view.street ].join( '|' );
		if ( ! states[ view.instance ] || states[ view.instance ].key !== key ) {
			// Without words of their own, the customer sees the lockers of the town
			states[ view.instance ] = { key, county: view.county, query: null, network: 0, origin: null };
		}
		return states[ view.instance ];
	}

	function inTown( locker, view ) {
		const town = plain( view.town );
		const sector = town.match( /sector\d/ );
		return town !== '' && locker.county === view.county && ( locker.county === 'B' ? ! sector || plain( locker.town ) === sector[ 0 ] : plain( locker.town ) === town );
	}

	/** Lockers that match, best first; town says whether they are only those of the customer's town. */
	function rank( all, view, state ) {
		const near = all.filter( ( locker ) => inTown( locker, view ) );
		const auto = state.query === null;
		const wanted = auto ? [] : words( state.query );
		const isTown = auto && ! state.origin && near.length > 0;
		let found = isTown ? near : all.filter( ( locker ) => wanted.every( ( word ) => locker.words.includes( ' ' + word + ( /^\d+$/.test( word ) ? ' ' : '' ) ) ) );
		if ( state.network ) {
			found = found.filter( ( locker ) => locker.carrier === state.network );
		}
		// Without the place of the customer: around the locker on their street, else around the middle of the town
		const street = words( view.street ).filter( ( word ) => word.length > 3 );
		const same = street.length ? near.find( ( locker ) => street.some( ( word ) => locker.words.includes( ' ' + word + ' ' ) ) ) : null;
		const half = ( key ) => near.map( ( locker ) => locker[ key ] ).filter( Boolean ).sort( ( a, b ) => a - b )[ Math.floor( near.length / 2 ) ];
		const center = state.origin || same || ( near.length ? { lat: half( 'lat' ), lng: half( 'lng' ) } : null );
		found = found.map( ( locker ) => ( { locker, distance: meters( center, locker ), out: ! state.origin && ! near.includes( locker ) } ) );
		found.sort( ( a, b ) => a.out - b.out || ( a.distance === b.distance ? 0 : a.distance - b.distance ) );
		return { list: found.map( ( item ) => ( { ...item.locker, distance: state.origin ? far( item.distance ) : '' } ) ), isTown, hasTown: near.length > 0 };
	}

	const network = ( view, id ) => view.networks.find( ( item ) => item.id === Number( id ) ) || { name: '', logo: '' };
	const chosenIn = ( view ) => view.locker && { id: Number( view.locker.id ), carrier: view.locker.carrier, name: view.locker.name, address: view.locker.address, town: '', hours: '', distance: '', last: view.locker.last };

	/** Some couriers write everything in capitals and leave out the name of their network. */
	const tidy = ( text ) => String( text || '' ).replace( /\p{Lu}{4,}/gu, ( word ) => word[ 0 ] + word.slice( 1 ).toLowerCase() );
	function named( view, locker ) {
		const { name } = network( view, locker.carrier );
		// "FANbox Aleea Borsec 4 CJ": the county is already known
		const own = String( locker.name ).replace( /^(.{6,}) [A-Z]{2}$/, ( all, rest ) => all.endsWith( ' ' + ( locker.county || view.county ) ) ? rest : all );
		return ! name || plain( own ).includes( plain( name ).split( ' ' )[ 0 ] ) ? own : name + ' ' + tidy( own );
	}

	/** A phone that gets the SMS with the code; the same rule as is_mobile() of class-europarcel-lockers.php. */
	const isMobile = ( phone ) => /^(?:(?:\+|00)400?|40|0)7\d{8}$/.test( String( phone || '' ).replace( /[^\d+]/g, '' ) );

	/** What the shop saves about a locker. */
	function choice( view, locker ) {
		const county = data.counties.find( ( item ) => item[ 0 ] === locker.county );
		return { instance_id: view.instance, locker_id: locker.id, carrier_id: locker.carrier, carrier_name: network( view, locker.carrier ).name, locker_name: locker.name, locker_address: locker.address, locker_locality: locker.town, locker_county: county ? county[ 1 ] : '' };
	}

	/** A locker as an option. Almost all are always open and take cards, so only the others say it. */
	function option( view, locker, group, checked, onchange, full ) {
		const { name, logo, price } = network( view, locker.carrier );
		const about = [ [ tidy( locker.address ), full && locker.town ].filter( Boolean ).join( ', ' ), locker.hours, view.cod && locker.noCard ? __( 'no card payment', 'europarcel-com' ) : '' ].filter( Boolean ).join( ' · ' );
		return el(
			'label',
			{ class: 'eawb-l' },
			el( 'input', { type: 'radio', name: group, value: locker.id, checked, onchange } ),
			el( 'img', { src: logo, alt: name, width: 56, height: 28, loading: 'lazy' } ),
			el( 'span', { class: 'eawb-l__t' }, el( 'b', {}, named( view, locker ), locker.last && el( 'span', { class: 'eawb-l__last' }, __( 'as last time', 'europarcel-com' ) ) ), el( 'small', {}, about ) ),
			( locker.distance || price ) && el( 'span', { class: 'eawb-l__d' }, locker.distance || price )
		);
	}

	/** Ask the browser where the customer is, only after they asked for it. */
	function locate( button, state, done, failed ) {
		button.disabled = true;
		navigator.geolocation.getCurrentPosition(
			( { coords } ) => {
				button.disabled = false;
				Object.assign( state, { origin: { lat: coords.latitude, lng: coords.longitude }, query: null } );
				done();
			},
			() => {
				button.disabled = false;
				failed( __( 'We could not find where you are. Write your street in the search instead.', 'europarcel-com' ) );
			},
			{ timeout: 10000, maximumAge: 300000 }
		);
	}

	const canLocate = () => window.isSecureContext && 'geolocation' in navigator;
	const failed = ( error ) => ( error && error.message ) || __( 'The locker could not be saved. Please choose it again.', 'europarcel-com' );

	/** The nearest lockers inside the checkout. Called again with every change of the cart. */
	function near( node, view, onChoose, onHome ) {
		let box = node.eawbNear;
		if ( ! box ) {
			const title = 'eawb-near-' + ++count;
			box = { group: title + '-locker' };
			node.eawbNear = box;
			node.classList.add( 'eawb-near' );
			box.me = canLocate() && el( 'button', { type: 'button', class: 'eawb-near__me', onclick: () => locate( box.me, stateOf( box.view ), () => box.draw( __( 'Sorted by the distance from you.', 'europarcel-com' ) ), ( text ) => box.say( text, true ) ) }, icon( 'locate-fixed', 18 ), __( 'Near me', 'europarcel-com' ) );
			box.list = el( 'div', { class: 'eawb-box eawb-near__list', role: 'radiogroup', 'aria-labelledby': title } );
			box.status = el( 'div', { role: 'status' } );
			box.say = ( text, seen ) => fill( box.status, text && el( 'p', { class: seen ? 'eawb-near__ask' : 'eawb-hide' }, text ) );
			fill( node, el( 'div', { class: 'eawb-near__head' }, el( 'h3', { id: title }, __( 'Where do you pick it up?', 'europarcel-com' ) ), box.me ), box.list, box.status );
			box.choose = ( locker ) => {
				node.classList.add( 'is-busy' );
				box.say( '' );
				return Promise.resolve( box.onChoose( choice( box.view, locker ) ) ).then( () => node.classList.remove( 'is-busy' ), ( error ) => {
					node.classList.remove( 'is-busy' );
					box.draw();
					throw error;
				} );
			};
			box.open = () => open( box.view, box.onChoose, () => box.draw() );
			box.draw = ( said = '' ) => {
				const asked = box.view;
				const state = stateOf( asked );
				const active = box.list.contains( document.activeElement ) ? document.activeElement.value || 'all' : '';
				const all = ( label ) => el( 'button', { type: 'button', class: 'eawb-near__all', onclick: box.open }, icon( 'map', 19 ), label );
				const note = ( text, ...buttons ) => {
					node.classList.add( 'is-empty' );
					fill( box.list, asked.locker && option( asked, chosenIn( asked ), box.group, true ), el( 'p', { class: 'eawb-near__note' }, text ), ...buttons );
				};
				const home = asked.town && asked.home && el( 'button', { type: 'button', class: 'eawb-near__all', onclick: () => box.onHome( asked.home ) }, icon( 'house', 19 ), __( 'Home delivery', 'europarcel-com' ) + ' · ' + asked.home.price );
				if ( box.me ) {
					box.me.hidden = ! asked.county;
				}
				if ( ! asked.county ) {
					note( __( 'Write your county and your town above and the lockers near you show here.', 'europarcel-com' ), all( __( 'Choose on the map', 'europarcel-com' ) ) );
					return;
				}
				if ( ! box.list.children.length ) {
					fill( box.list, [ 1, 2, 3 ].map( () => el( 'div', { class: 'eawb-l is-blank' }, el( 'i' ), el( 'i' ), el( 'i' ) ) ), all( __( 'Loading...', 'europarcel-com' ) ) );
				}
				read( asked.instance, asked.county ).then(
					( lockers ) => {
						if ( asked !== box.view ) {
							return;
						}
						const { list, isTown, hasTown } = rank( lockers, asked, { ...state, query: null, network: 0 } );
						if ( ! hasTown && ! state.origin ) {
							// The county is new and the town is still the one of the chosen locker: ask for the town
							const isOld = asked.town && asked.locker && plain( asked.locker.address ).endsWith( plain( asked.town ) );
							/* translators: %d: number of lockers */
							note( asked.town && ! isOld ? sprintf( /* translators: %s: town */ __( 'There is no locker in %s.', 'europarcel-com' ), asked.town ) : __( 'Write your town above and its lockers show here.', 'europarcel-com' ), home, lockers.length > 0 && all( sprintf( _n( 'See the locker of the county', 'See the %d lockers of the county', lockers.length, 'europarcel-com' ), lockers.length ) ) );
							return;
						}
						node.classList.remove( 'is-empty' );
						let shown = list.slice( 0, 3 );
						const chosen = asked.locker && Number( asked.locker.id );
						if ( chosen && ! shown.some( ( locker ) => locker.id === chosen ) ) {
							shown = [ list.find( ( locker ) => locker.id === chosen ) || chosenIn( asked ), ...shown.slice( 0, 2 ) ];
						} else if ( chosen && ! state.origin ) {
							// The one used before stays first
							shown.sort( ( a, b ) => ( b.id === chosen ) - ( a.id === chosen ) );
						}
						/* translators: %d: number of lockers */
						const label = sprintf( _n( 'See the locker on the map', 'See all %d lockers on the map', list.length, 'europarcel-com' ), list.length );
						fill( box.list, shown.map( ( locker ) => option( asked, { ...locker, last: locker.id === chosen && asked.locker.last }, box.group, locker.id === chosen, () => box.choose( locker ).catch( ( error ) => box.say( failed( error ), true ) ) ) ), all( label ) );
						box.say( said );
						const again = active && ( box.list.querySelector( 'input[value="' + active + '"]' ) || ( active === 'all' && box.list.querySelector( '.eawb-near__all' ) ) );
						if ( again ) {
							again.focus( { preventScroll: true } );
						}
						box.isTown = isTown;
					},
					() => asked === box.view && note( __( 'The list of lockers did not load.', 'europarcel-com' ), el( 'button', { type: 'button', class: 'eawb-near__all', onclick: () => {
						fill( box.list );
						box.draw();
					} }, __( 'Try again', 'europarcel-com' ) ) )
				);
			};
		}
		if ( box.view && stateOf( view ).key !== box.key ) {
			// Another address: the old lockers do not stay on the screen until the new ones come
			fill( box.list );
		}
		Object.assign( box, { view, onChoose, onHome, key: stateOf( view ).key } );
		box.draw();
	}

	/** Leaflet and the map are loaded only for the customers who open it. */
	function loadMap() {
		if ( ! mapFiles ) {
			document.head.append( el( 'link', { rel: 'stylesheet', href: data.map.style } ) );
			mapFiles = data.map.scripts.reduce( ( before, src ) => before.then( () => new Promise( ( resolve, reject ) => document.head.append( el( 'script', { src, onload: resolve, onerror: reject } ) ) ) ), Promise.resolve() );
			mapFiles.catch( () => {
				mapFiles = null;
			} );
		}
		return mapFiles;
	}

	/** The window with all the lockers. */
	function open( view, onChoose, onClose ) {
		const state = stateOf( view );
		// Opened again it starts from the same lockers and the same number as the page
		Object.assign( state, { county: view.county, query: null, network: 0 } );
		const isPhone = window.matchMedia( PHONE );
		const group = 'eawb-pick-' + ++count;
		let list = [];
		let shown = PAGE;
		let picked = null;
		let map = null;
		let mapState = '';
		let typing;

		const title = el( 'h2', { id: group, tabindex: -1, autofocus: true }, __( 'Where do you pick up the parcel?', 'europarcel-com' ) );
		const search = el( 'input', { type: 'search', autocomplete: 'off', enterkeyhint: 'search', 'aria-label': __( 'Street, town or name of the locker', 'europarcel-com' ), placeholder: __( 'Street, town or name of the locker', 'europarcel-com' ), oninput: () => {
			clearTimeout( typing );
			typing = setTimeout( () => {
				Object.assign( state, { query: search.value.trim() === '' ? null : search.value, origin: search.value.trim() === '' ? state.origin : null } );
				if ( search.value.trim() === '' && ! state.origin ) {
					state.query = '';
				}
				draw();
			}, 180 );
		} } );
		const me = canLocate() && el( 'button', { type: 'button', class: 'eawb-pk__me', 'aria-label': __( 'Near me', 'europarcel-com' ), title: __( 'Near me', 'europarcel-com' ), onclick: () => locate( me, state, () => {
			search.value = '';
			draw();
		}, ( text ) => {
			error.textContent = text;
		} ) }, icon( 'locate-fixed' ) );
		const chips = view.networks.length > 1 && el( 'div', { class: 'eawb-pk__chips', role: 'group', 'aria-label': __( 'Locker network', 'europarcel-com' ) }, [ { id: 0, name: __( 'All', 'europarcel-com' ) }, ...view.networks ].map( ( item ) => el( 'button', { type: 'button', 'data-id': item.id, onclick: () => {
			state.network = item.id;
			draw();
		} }, item.name, item.price && el( 'b', {}, ' ' + item.price ) ) ) );
		const status = el( 'p', { class: 'eawb-pk__count', role: 'status' } );
		const error = el( 'p', { class: 'eawb-pk__error', role: 'alert' } );
		const items = el( 'div', { class: 'eawb-pk__items', role: 'radiogroup', 'aria-labelledby': group } );
		const side = el( 'div', { class: 'eawb-pk__list', onscroll: () => side.scrollTop + side.clientHeight > side.scrollHeight - 300 && more() }, items );
		const canvas = el( 'div', { class: 'eawb-pk__canvas' } );
		const lost = el( 'p', { class: 'eawb-pk__lost', hidden: true }, __( 'The map did not open. Choose from the list.', 'europarcel-com' ) );
		const area = el( 'div', { class: 'eawb-pk__map' }, canvas, lost );
		const flip = el( 'button', { type: 'button', class: 'eawb-pk__flip', onclick: () => show( dialog.dataset.view === 'map' ? 'list' : 'map' ) } );
		const about = el( 'div', { class: 'eawb-pk__about' } );
		const take = el( 'button', { type: 'button', class: 'eawb-pk__take', onclick: () => picked && save() } );
		const dialog = el(
			'dialog',
			{ class: 'eawb-pk', 'aria-labelledby': group },
			el( 'div', { class: 'eawb-pk__head' }, el( 'div', { class: 'eawb-pk__title' }, title, el( 'button', { type: 'button', class: 'eawb-pk__close', 'aria-label': __( 'Close', 'europarcel-com' ), onclick: () => dialog.close() }, icon( 'x', 22 ) ) ), el( 'div', { class: 'eawb-pk__search' }, icon( 'search' ), search, me ), chips, status, error ),
			side,
			area,
			data.tiles.url && flip,
			el( 'div', { class: 'eawb-pk__foot' }, about, take )
		);

		/** On a phone only one of the two fits; on a larger screen both are visible. */
		function show( name ) {
			dialog.dataset.view = name;
			fill( flip, icon( name === 'map' ? 'list' : 'map', 19 ), name === 'map' ? __( 'List', 'europarcel-com' ) : __( 'Map', 'europarcel-com' ) );
			drawMap();
		}

		function fail() {
			mapState = 'lost';
			lost.hidden = false;
			flip.hidden = true;
			if ( isPhone.matches && dialog.dataset.view === 'map' ) {
				error.textContent = lost.textContent;
				show( 'list' );
			}
		}

		function drawMap() {
			if ( ! data.tiles.url || mapState === 'lost' || ( isPhone.matches && dialog.dataset.view !== 'map' ) ) {
				return;
			}
			if ( map ) {
				map.show( list, picked, state.origin );
			} else if ( ! mapState ) {
				mapState = 'loading';
				loadMap().then( () => {
					if ( dialog.isConnected ) {
						map = window.europarcelMap( canvas, { tiles: data.tiles, label: __( 'Map with the lockers of the list', 'europarcel-com' ), zoom: [ __( 'Zoom in', 'europarcel-com' ), __( 'Zoom out', 'europarcel-com' ) ], logo: ( id ) => network( view, id ).logo, onPick: ( locker ) => pick( locker, true ), onFail: fail } );
						mapState = 'ready';
						drawMap();
					}
				}, fail );
			}
		}

		/** Mark a locker; the button at the bottom saves it. */
		function pick( locker, fromMap ) {
			picked = locker;
			const { name, logo } = network( view, locker.carrier );
			fill( about, el( 'img', { src: logo, alt: name, width: 56, height: 28 } ), el( 'span', { class: 'eawb-l__t' }, el( 'b', {}, named( view, locker ) ), el( 'small', {}, [ tidy( locker.address ), locker.hours ].filter( Boolean ).join( ' · ' ) ) ) );
			/* translators: %s: name of the locker */
			take.textContent = sprintf( __( 'Pick up from %s', 'europarcel-com' ), named( view, locker ) );
			take.disabled = false;
			if ( fromMap ) {
				shown = Math.max( shown, list.findIndex( ( item ) => item.id === locker.id ) + 5 );
				rows();
				const row = items.querySelector( 'input:checked' );
				if ( row && ! isPhone.matches ) {
					row.closest( 'label' ).scrollIntoView( { block: 'nearest' } );
				}
			}
			if ( map ) {
				map.pick( locker, ! fromMap );
			}
		}

		/** What was marked before another search is not saved by mistake. */
		function forget() {
			if ( picked && ! list.some( ( locker ) => locker.id === picked.id ) ) {
				picked = null;
				fill( about );
				take.textContent = __( 'Choose a locker', 'europarcel-com' );
				take.disabled = true;
			}
		}

		function save() {
			error.textContent = '';
			dialog.classList.add( 'is-busy' );
			take.disabled = true;
			Promise.resolve( onChoose( choice( view, picked ) ) ).then(
				() => dialog.close(),
				( refused ) => {
					dialog.classList.remove( 'is-busy' );
					take.disabled = false;
					error.textContent = failed( refused );
				}
			);
		}

		function rows() {
			fill( items, list.slice( 0, shown ).map( ( locker ) => option( view, locker, group, Boolean( picked ) && locker.id === picked.id, () => pick( locker ), true ) ), list.length > shown && el( 'button', { type: 'button', class: 'eawb-pk__more', onclick: more }, __( 'Show more', 'europarcel-com' ) ) );
		}

		function more() {
			if ( shown < list.length ) {
				const from = shown;
				shown += PAGE;
				const button = items.querySelector( '.eawb-pk__more' );
				const focused = button === document.activeElement;
				button.before( ...list.slice( from, shown ).map( ( locker ) => option( view, locker, group, Boolean( picked ) && locker.id === picked.id, () => pick( locker ), true ) ) );
				if ( focused ) {
					items.querySelectorAll( 'input' )[ from ].focus();
				}
				if ( shown >= list.length ) {
					button.remove();
				}
			}
		}

		/** Another county, asked for only when this one has no answer. */
		function counties( text ) {
			const typed = plain( search.value );
			const known = typed.length > 2 && TOWNS.split( ',' ).map( ( item ) => item.split( ':' ) ).find( ( [ code, town ] ) => code !== state.county && ( town.startsWith( typed ) || typed.startsWith( town ) ) );
			const go = ( code ) => {
				state.county = code;
				draw();
			};
			const name = ( code ) => ( data.counties.find( ( item ) => item[ 0 ] === code ) || [ '', '' ] )[ 1 ];
			const select = el( 'select', { onchange: () => select.value && go( select.value ) }, el( 'option', { value: '' }, __( 'Choose the county', 'europarcel-com' ) ), data.counties.map( ( item ) => el( 'option', { value: item[ 0 ] }, item[ 1 ] ) ) );
			status.textContent = text;
			fill(
				items,
				el( 'div', { class: 'eawb-pk__else' },
					/* translators: %s: county */
					known && name( known[ 0 ] ) && el( 'button', { type: 'button', class: 'eawb-pk__more', onclick: () => go( known[ 0 ] ) }, sprintf( __( 'Search in %s', 'europarcel-com' ), name( known[ 0 ] ) ) ),
					el( 'label', {}, state.county ? __( 'Search in another county', 'europarcel-com' ) : __( 'County', 'europarcel-com' ), select )
				)
			);
			list = [];
			forget();
			drawMap();
		}

		function draw() {
			error.textContent = '';
			if ( chips ) {
				chips.childNodes.forEach( ( chip ) => chip.setAttribute( 'aria-pressed', String( Number( chip.dataset.id ) === state.network ) ) );
			}
			const county = state.county;
			if ( ! county ) {
				counties( __( 'Choose the county to see its lockers.', 'europarcel-com' ) );
				return;
			}
			status.textContent = __( 'Loading...', 'europarcel-com' );
			read( view.instance, county ).then(
				( all ) => {
					if ( county !== state.county || ! dialog.isConnected ) {
						return;
					}
					const ranked = rank( all, view, state );
					if ( ranked.isTown && search.value === '' && document.activeElement !== search ) {
						search.value = view.town;
					}
					const name = data.counties.find( ( item ) => item[ 0 ] === county )[ 1 ];
					if ( ! ranked.list.length ) {
						/* translators: 1: what the customer typed, 2: county */
						counties( search.value.trim() ? sprintf( __( 'No locker for "%1$s" in %2$s.', 'europarcel-com' ), search.value.trim(), name ) : sprintf( /* translators: %s: county */ __( 'No locker in %s.', 'europarcel-com' ), name ) );
						return;
					}
					list = ranked.list;
					shown = PAGE;
					forget();
					/* translators: %d: number of lockers */
					const total = sprintf( _n( '%d locker', '%d lockers', list.length, 'europarcel-com' ), list.length );
					const missing = county === view.county && view.town && ! ranked.hasTown && ! state.origin && ( state.query === null || plain( state.query ) === plain( view.town ) );
					/* translators: %s: town */
					status.textContent = ( missing ? sprintf( __( 'There is no locker in %s.', 'europarcel-com' ), view.town ) + ' ' : '' ) + total + ( ! ranked.isTown && ( county !== view.county || missing ) ? ', ' + name : '' );
					side.scrollTop = 0;
					if ( ! picked && view.locker ) {
						const chosen = list.find( ( locker ) => locker.id === Number( view.locker.id ) );
						if ( chosen ) {
							pick( chosen );
						}
					}
					rows();
					drawMap();
				},
				() => {
					if ( county === state.county ) {
						status.textContent = __( 'The list of lockers did not load.', 'europarcel-com' );
						fill( items, el( 'button', { type: 'button', class: 'eawb-pk__more', onclick: draw }, __( 'Try again', 'europarcel-com' ) ) );
					}
				}
			);
		}

		const resized = () => map && map.resize();
		search.addEventListener( 'focus', () => search.select() );
		items.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Enter' && event.target.type === 'radio' && picked ) {
				event.preventDefault();
				save();
			}
		} );
		dialog.addEventListener( 'click', ( event ) => event.target === dialog && dialog.close() );
		dialog.addEventListener( 'close', () => {
			window.removeEventListener( 'resize', resized );
			if ( map ) {
				map.remove();
			}
			document.documentElement.classList.remove( 'eawb-pk-open' );
			dialog.remove();
			if ( onClose ) {
				onClose();
			}
		} );
		window.addEventListener( 'resize', resized );
		take.textContent = __( 'Choose a locker', 'europarcel-com' );
		take.disabled = true;
		document.body.append( dialog );
		document.documentElement.classList.add( 'eawb-pk-open' );
		if ( dialog.showModal ) {
			dialog.showModal();
		} else {
			// Browsers from before 2022 show it without keeping the keyboard inside
			dialog.setAttribute( 'open', '' );
			dialog.close = () => dialog.dispatchEvent( new Event( 'close' ) );
		}
		draw();
		show( 'list' );
	}

	window.europarcelLockers = { open, near, icon, isMobile };
} )();
