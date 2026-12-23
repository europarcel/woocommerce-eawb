/**
 * Parts shared by the eAWB screens of the admin: requests, texts, fields and lists
 *
 * Written without a build step: createElement is `h`, and the components are those of WordPress.
 *
 * @package Europarcel
 */
( function ( wp ) {
	'use strict';

	const { createElement: h, Fragment, useState, useEffect, useRef, useCallback, useMemo } = wp.element;
	const { __, sprintf } = wp.i18n;
	const { Button, ComboboxControl, Modal, SelectControl, Spinner, TextControl } = wp.components;
	const app = window.europarcelApp;
	const locale = document.documentElement.lang || undefined;

	/**
	 * Send a request to the shop; a refusal is thrown as { code, message, issues, fields, price, lost }
	 *
	 * lost: there was no proper answer, so the shop may have done what it was asked.
	 *
	 * @param {string} method HTTP method.
	 * @param {string} path   Path after europarcel-com/v1/.
	 * @param {Object} data   Query of a GET, body of the others.
	 * @return {Promise<Object>} Answer.
	 */
	function request( method, path, data ) {
		const url = '/europarcel-com/v1/' + path;
		const options = method === 'GET' ? { path: wp.url.addQueryArgs( url, data || {} ) } : { path: url, method, data: data || {} };
		return wp.apiFetch( options ).catch( ( error ) => {
			const extra = ( error && error.data ) || {};
			const code = String( ( error && error.code ) || 'unknown' );
			const lost = ! /^(europarcelcomwc|rest)_/.test( code );
			throw {
				code: code.replace( 'europarcelcomwc_', '' ),
				lost,
				message: ( ! lost && error.message ) || __( 'The shop did not answer. Check your internet connection.', 'europarcel-com' ),
				issues: extra.issues || [],
				fields: extra.fields || {},
				price: extra.price,
			};
		} );
	}

	/**
	 * Amount in lei
	 *
	 * @param {number} amount Amount.
	 * @return {string} Text.
	 */
	function money( amount ) {
		const number = Number( amount || 0 ).toLocaleString( locale, { minimumFractionDigits: 2, maximumFractionDigits: 2 } );
		/* translators: %s: amount in Romanian lei */
		return sprintf( __( '%s lei', 'europarcel-com' ), number );
	}

	/**
	 * Number the way people write it, without useless zeros
	 *
	 * @param {number} value Number.
	 * @return {string} Text.
	 */
	function plain( value ) {
		return Number( value || 0 ).toLocaleString( locale, { maximumFractionDigits: 2 } );
	}

	/**
	 * Number from a field where a comma or a dot can be typed
	 *
	 * @param {string}  text    Text.
	 * @param {boolean} isMoney 1.250 is a thousand and more, not a little over one.
	 * @return {number} Number, 0 when it is not one.
	 */
	function toNumber( text, isMoney ) {
		const typed = String( text ).replace( /[^\d.,]/g, '' );
		const comma = typed.lastIndexOf( ',' );
		const dot = typed.lastIndexOf( '.' );
		if ( comma >= 0 && dot >= 0 ) {
			// 1.234,56 and 1,234.56: the last sign is the decimal one
			return parseFloat( comma > dot ? typed.replace( /\./g, '' ).replace( ',', '.' ) : typed.replace( /,/g, '' ) ) || 0;
		}
		if ( isMoney && /^\d{1,3}(\.\d{3})+$/.test( typed ) ) {
			return parseFloat( typed.replace( /\./g, '' ) );
		}
		return parseFloat( typed.replace( ',', '.' ) ) || 0;
	}

	/**
	 * Date of the API as people say it
	 *
	 * @param {string} date Y-m-d.
	 * @return {string} today, tomorrow or the day.
	 */
	function day( date ) {
		if ( ! date ) {
			return '';
		}
		const that = new Date( date + 'T12:00:00' );
		const now = new Date();
		now.setHours( 12, 0, 0, 0 );
		const distance = Math.round( ( that - now ) / 86400000 );
		if ( distance === 0 ) {
			return __( 'today', 'europarcel-com' );
		}
		if ( distance === 1 ) {
			return __( 'tomorrow', 'europarcel-com' );
		}
		return that.toLocaleDateString( locale, { weekday: 'long', day: 'numeric', month: 'long' } );
	}

	const carrierById = {};
	app.carriers.forEach( ( carrier ) => {
		carrierById[ carrier.id ] = carrier;
	} );

	/** Logo of a courier; its name is always written next to it. */
	function Logo( { carrier } ) {
		const found = carrierById[ carrier ];
		return found && found.logo ? h( 'img', { className: 'europarcel-logo', src: found.logo, alt: '', width: 48, height: 24 } ) : null;
	}

	/** Element that takes the keyboard when it appears, because the button that was pressed is gone. */
	function useFocus( on = true ) {
		const place = useRef( null );
		useEffect( () => {
			if ( on && place.current ) {
				place.current.focus();
			}
			// eslint-disable-next-line react-hooks/exhaustive-deps -- once, when it appears.
		}, [] );
		return place;
	}

	/** Message on a coloured line: error, warning, success or info. */
	function Message( { type = 'info', title, children, actions, focus = false } ) {
		const place = useFocus( focus );
		return h(
			'div',
			{ ref: place, tabIndex: focus ? -1 : undefined, className: 'europarcel-message europarcel-message--' + type, role: type === 'error' ? 'alert' : 'status' },
			title && h( 'strong', null, title ),
			children && h( 'div', null, children ),
			actions && h( 'div', { className: 'europarcel-actions' }, actions )
		);
	}

	/** Waiting text with a spinner. */
	function Loading( { children } ) {
		return h( 'div', { className: 'europarcel-loading', role: 'status' }, h( Spinner ), children || __( 'Loading...', 'europarcel-com' ) );
	}

	/** Set when the user went to eawb.ro from here. */
	let away = false;

	/**
	 * Do something when the user comes back from eawb.ro: money or an address may have been added there
	 *
	 * @param {Function} callback What to do.
	 */
	function useReturn( callback ) {
		const latest = useRef( callback );
		latest.current = callback;
		useEffect( () => {
			const back = () => {
				if ( away ) {
					away = false;
					latest.current();
				}
			};
			window.addEventListener( 'focus', back );
			return () => window.removeEventListener( 'focus', back );
		}, [] );
	}

	/** Link that opens in a new tab and says so to screen readers. */
	function NewTab( { href, children, className } ) {
		return h( 'a', { href, target: '_blank', rel: 'noopener noreferrer', className, onClick: () => { away = true; } }, children, h( 'span', { className: 'screen-reader-text' }, ' ' + __( '(opens in a new tab)', 'europarcel-com' ) ) );
	}

	/** Button that copies a text and says that it did. */
	function Copy( { text } ) {
		const [ copied, setCopied ] = useState( false );
		const copy = () => {
			const done = () => {
				setCopied( true );
				setTimeout( () => setCopied( false ), 2000 );
			};
			// A shop without HTTPS has no clipboard API, and a browser can refuse it
			const byHand = () => {
				const field = document.createElement( 'textarea' );
				field.value = text;
				document.body.appendChild( field );
				field.select();
				const worked = document.execCommand( 'copy' );
				field.remove();
				if ( worked ) {
					done();
				}
			};
			if ( navigator.clipboard ) {
				navigator.clipboard.writeText( text ).then( done, byHand );
			} else {
				byHand();
			}
		};
		return h( Button, { variant: 'link', onClick: copy }, copied ? __( 'Copied', 'europarcel-com' ) : __( 'Copy', 'europarcel-com' ) );
	}

	/**
	 * Choice between a few things, each with an explanation
	 *
	 * onDone is called after a click or Enter, not while the arrows move through the options.
	 */
	function Choice( { label, hideLabel, options, value, onChange, onDone, disabled } ) {
		const name = useMemo( () => 'europarcel-' + Math.random().toString( 36 ).slice( 2 ), [] );
		const keyed = ( event ) => {
			if ( event.key === 'Enter' ) {
				event.preventDefault();
				onDone();
			}
		};
		// The browser marks the option after this event, so the list can only close later
		const clicked = ( event ) => event.detail > 0 && setTimeout( onDone, 0 );
		return h(
			'fieldset',
			{ className: 'europarcel-choice', disabled, onKeyDown: onDone && keyed, onClick: onDone && clicked },
			h( 'legend', { className: hideLabel ? 'screen-reader-text' : undefined }, label ),
			options.map( ( option ) =>
				h(
					'label',
					{ key: option.value, className: 'europarcel-option' + ( option.value === value ? ' is-chosen' : '' ) + ( option.disabled ? ' is-disabled' : '' ) },
					h( 'input', { type: 'radio', name, value: option.value, checked: option.value === value, disabled: option.disabled, onChange: () => onChange( option.value ) } ),
					option.logo && h( Logo, { carrier: option.logo } ),
					h( 'span', { className: 'europarcel-option__text' }, h( 'span', { className: 'europarcel-option__title' }, option.label ), option.help && h( 'span', { className: 'europarcel-option__help' }, option.help ) ),
					option.aside && h( 'span', { className: 'europarcel-option__aside' }, option.aside )
				)
			)
		);
	}

	const lists = {};

	/**
	 * List read once for a page and shared by the fields that need it
	 *
	 * @param {string|null} path  REST path, null to read nothing.
	 * @param {Object}      query Query.
	 * @return {Object} items, error, retry.
	 */
	function useList( path, query ) {
		const key = path ? path + JSON.stringify( query ) : '';
		const [ state, setState ] = useState( { key: '', items: null, error: null } );
		const [ turn, setTurn ] = useState( 0 );
		useEffect( () => {
			if ( ! key ) {
				return undefined;
			}
			let here = true;
			lists[ key ] = lists[ key ] || request( 'GET', path, query );
			lists[ key ].then(
				( items ) => here && setState( { key, items, error: null } ),
				( error ) => {
					delete lists[ key ];
					if ( here ) {
						setState( { key, items: null, error } );
					}
				}
			);
			return () => {
				here = false;
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps -- key holds path and query.
		}, [ key, turn ] );
		const current = state.key === key;
		return { items: current ? state.items : null, error: current ? state.error : null, retry: () => setTurn( turn + 1 ) };
	}

	/** Searchable list; waiting and failure are shown in its place. */
	function Search( { label, list, options, value, onChange, help, placeholder } ) {
		if ( list.error ) {
			return h( Message, { type: 'error', actions: h( Button, { variant: 'secondary', onClick: list.retry }, __( 'Try again', 'europarcel-com' ) ) }, list.error.message );
		}
		if ( ! list.items ) {
			return h( Loading );
		}
		return h( ComboboxControl, { label, value, options, onChange, help, placeholder, allowReset: false, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true } );
	}

	/** Name without accents, case and signs, to compare what the buyer typed with the official names. */
	function bare( name ) {
		return name.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase().replace( /[^a-z0-9]/g, '' );
	}

	/**
	 * How many letters differ between two short names
	 *
	 * @param {string} a Name.
	 * @param {string} b Name.
	 * @return {number} Letters to change, add or remove.
	 */
	function distance( a, b ) {
		let row = Array.from( { length: b.length + 1 }, ( nothing, i ) => i );
		for ( let i = 1; i <= a.length; i++ ) {
			const next = [ i ];
			for ( let j = 1; j <= b.length; j++ ) {
				next[ j ] = Math.min( row[ j ] + 1, next[ j - 1 ] + 1, row[ j - 1 ] + ( a[ i - 1 ] === b[ j - 1 ] ? 0 : 1 ) );
			}
			row = next;
		}
		return row[ b.length ];
	}

	/** Up to three towns that look like the one typed by the buyer. */
	function alike( typed, towns ) {
		const wanted = bare( typed || '' );
		if ( wanted.length < 3 ) {
			return [];
		}
		return towns
			.map( ( town ) => {
				const name = bare( town.name );
				const near = distance( wanted, name.slice( 0, wanted.length ) );
				return { town, score: Math.min( distance( wanted, name ), near + 0.5 ) };
			} )
			.filter( ( item ) => item.score <= Math.max( 1.5, wanted.length / 4 ) )
			.sort( ( a, b ) => a.score - b.score || a.town.name.length - b.town.name.length )
			.slice( 0, 3 )
			.map( ( item ) => item.town );
	}

	/** Town of a county, or the sector in Bucharest. */
	function TownField( { county, id, onChange, label, typed } ) {
		const list = useList( county ? 'localities' : null, { county } );
		const options = useMemo( () => ( list.items || [] ).map( ( town ) => ( { value: String( town.id ), label: town.name } ) ), [ list.items ] );
		if ( ! county ) {
			return null;
		}
		const pick = ( picked ) => {
			const town = ( list.items || [] ).find( ( item ) => String( item.id ) === picked );
			if ( town ) {
				onChange( { locality_id: town.id, locality_name: town.name } );
			}
		};
		if ( county === 'B' && list.items ) {
			return h( SelectControl, { label: label || __( 'Sector', 'europarcel-com' ), value: id ? String( id ) : '', options: [ { value: '', label: __( 'Choose the sector', 'europarcel-com' ) } ].concat( options ), onChange: pick, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true } );
		}
		const near = typed && ! id && list.items ? alike( typed, list.items ) : [];
		return h(
			Fragment,
			null,
			near.length > 0 && h( 'div', { className: 'europarcel-links' }, h( 'span', null, __( 'Maybe:', 'europarcel-com' ) ), near.map( ( town ) => h( Button, { key: town.id, variant: 'link', onClick: () => pick( String( town.id ) ) }, town.name ) ) ),
			h( Search, { label: label || __( 'Town', 'europarcel-com' ), list, options, value: id ? String( id ) : '', onChange: pick, placeholder: __( 'Type the first letters', 'europarcel-com' ) } )
		);
	}

	/** County of Romania. */
	function CountyField( { value, onChange } ) {
		return h( SelectControl, { label: __( 'County', 'europarcel-com' ), value: value || '', options: [ { value: '', label: __( 'Choose the county', 'europarcel-com' ) } ].concat( app.counties ), onChange, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true } );
	}

	/** Locker of a courier, searched by name, street or town. */
	function LockerField( { carrier, county: startCounty, value, onChange, dropoff } ) {
		const [ county, setCounty ] = useState( startCounty || '' );
		const list = useList( county ? 'lockers' : null, { carrier_id: carrier, county, dropoff: dropoff ? 1 : 0 } );
		const options = useMemo( () => ( list.items || [] ).map( ( locker ) => ( { value: String( locker.id ), label: locker.locality + ' · ' + locker.name + ' · ' + locker.address } ) ), [ list.items ] );
		const pick = ( picked ) => {
			const locker = ( list.items || [] ).find( ( item ) => String( item.id ) === picked );
			if ( locker ) {
				onChange( locker );
			}
		};
		return h(
			'div',
			{ className: 'europarcel-fields' },
			h( CountyField, { value: county, onChange: setCounty } ),
			county && h( Search, { label: __( 'Locker', 'europarcel-com' ), list, options, value: value ? String( value ) : '', onChange: pick, placeholder: __( 'Town, street or name', 'europarcel-com' ) } ),
			county && list.items && ! list.items.length && h( 'p', { className: 'description' }, __( 'This courier has no such lockers in this county.', 'europarcel-com' ) )
		);
	}

	/** Text field with the look of the other fields. */
	function Text( props ) {
		return h( TextControl, { __next40pxDefaultSize: true, __nextHasNoMarginBottom: true, ...props } );
	}

	/** Field for a number with its unit; what is typed stays as typed until it is left. */
	function NumberField( { label, value, unit, onChange, help, hideLabelFromVision } ) {
		const [ text, setText ] = useState( null );
		const shown = text === null ? ( value ? Number( value ).toLocaleString( locale, { maximumFractionDigits: 2, useGrouping: false } ) : '' ) : text;
		return h(
			'div',
			{ className: 'europarcel-number' },
			h( Text, {
				label: unit ? label + ' (' + unit + ')' : label,
				hideLabelFromVision,
				inputMode: 'decimal',
				value: shown,
				help,
				onChange: ( typed ) => {
					setText( typed );
					onChange( toNumber( typed, unit !== 'kg' && unit !== 'cm' ), typed );
				},
				onBlur: () => setText( null ),
			} )
		);
	}

	/** Question asked before something that moves money or cannot be taken back. */
	function Confirm( { title, children, yes, no, busy, danger, onYes, onNo } ) {
		return h(
			Modal,
			{ title, onRequestClose: () => ! busy && onNo(), className: 'europarcel-modal europarcel-modal--small' },
			children,
			h(
				'div',
				{ className: 'europarcel-modal__buttons' },
				h( Button, { variant: 'tertiary', onClick: onNo, disabled: busy, __next40pxDefaultSize: true }, no || __( 'No, go back', 'europarcel-com' ) ),
				h( Button, { variant: 'primary', isDestructive: danger, onClick: onYes, isBusy: busy, disabled: busy, __next40pxDefaultSize: true }, yes )
			)
		);
	}

	/** State of a parcel: a dot and words, so colour is never the only sign. */
	function State( { step, label } ) {
		return h( 'span', { className: 'europarcel-state europarcel-state--' + step }, label );
	}

	/**
	 * Keep the keyboard in the window or on the screen where the person works
	 *
	 * A button is turned off while it works and can be gone afterwards. The browser then forgets the place, Tab starts
	 * from the top of the page and Escape does not close the window any more.
	 *
	 * @param {Element} screen Place of the screen in the page.
	 */
	function keepFocus( screen ) {
		let last = null;
		let around = null;
		let moving = false;
		document.addEventListener( 'focusin', ( { target } ) => {
			if ( ! moving ) {
				around = target.closest( '.europarcel-modal' ) || ( screen.contains( target ) ? screen : null );
				last = around === target ? null : target;
			}
		} );
		new MutationObserver( () => {
			const now = document.activeElement;
			if ( ! last || ! around || ! around.isConnected ) {
				return;
			}
			if ( now === around && last.isConnected && ! last.disabled ) {
				last.focus( { preventScroll: true } );
			} else if ( ( now === last && last.disabled ) || ( now === document.body && ( last.disabled || ! last.isConnected ) ) ) {
				around.tabIndex = -1;
				moving = true;
				around.focus( { preventScroll: true } );
				moving = false;
			}
		} ).observe( document.body, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'disabled' ] } );
	}

	/**
	 * Draw a screen in its place of the page
	 *
	 * @param {string}   id        Element id.
	 * @param {Function} component Component, given the element's data attributes.
	 */
	function mount( id, component ) {
		wp.domReady( () => {
			const place = document.getElementById( id );
			if ( ! place ) {
				return;
			}
			place.textContent = '';
			keepFocus( place );
			const screen = h( component, { ...place.dataset } );
			if ( wp.element.createRoot ) {
				wp.element.createRoot( place ).render( screen );
			} else {
				wp.element.render( screen, place );
			}
		} );
	}

	window.europarcelUi = {
		app, h, Fragment, useState, useEffect, useRef, useCallback, useMemo, request, money, plain, toNumber, day, carrierById, mount, useReturn, useFocus,
		Logo, Message, Loading, NewTab, Copy, Choice, TownField, CountyField, LockerField, Text, NumberField, Confirm, State,
	};
} )( window.wp );
