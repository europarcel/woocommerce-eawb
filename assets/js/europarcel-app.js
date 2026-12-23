/**
 * Parts shared by the eAWB screens of the admin: requests, texts, fields and lists
 *
 * Written without a build step: createElement is `h`. The look is the one of the eAWB brand book.
 *
 * @package Europarcel
 */
( function ( wp ) {
	'use strict';

	const { createElement: h, Fragment, forwardRef, useState, useEffect, useLayoutEffect, useRef, useCallback, useMemo } = wp.element;
	const { __, sprintf } = wp.i18n;
	const { ComboboxControl } = wp.components;
	const app = window.europarcelApp;
	const art = window.europarcelArt;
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
	 * Amount, in lei when no other currency is given
	 *
	 * @param {number} amount   Amount.
	 * @param {string} currency Currency code.
	 * @return {string} Text.
	 */
	function money( amount, currency ) {
		const number = Number( amount || 0 ).toLocaleString( locale, { minimumFractionDigits: 2, maximumFractionDigits: 2 } );
		/* translators: %s: amount in Romanian lei */
		return currency && currency !== 'RON' ? number + ' ' + currency : sprintf( __( '%s lei', 'europarcel-com' ), number );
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

	/** Icon in the colour of the text around it; the words next to it say what it means. */
	function Icon( { name, size = 20, label } ) {
		return h( 'svg', { className: 'ea-i', width: size, height: size, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 1.75, strokeLinecap: 'round', strokeLinejoin: 'round', role: label ? 'img' : undefined, 'aria-label': label, 'aria-hidden': label ? undefined : true }, h( 'path', { d: art.icons[ name ] } ) );
	}

	/** Shield of the brand, as an outline at the edge of a dark panel. */
	function Shield( { draws } ) {
		return h(
			'svg',
			{ className: 'ea-shield' + ( draws ? ' is-drawn' : '' ), viewBox: '-2 -2 188 188', 'aria-hidden': true },
			art.shield.map( ( d, i ) => h( 'path', { key: i, d, pathLength: 1, className: i > 1 ? 'is-pair' : undefined } ) ),
			art.shield.slice( 2 ).map( ( d, i ) => h( 'path', { key: 'fill' + i, d, className: 'is-fill' } ) )
		);
	}

	/** Cube of the brand. */
	function Cube( { size = 28 } ) {
		return h( 'svg', { className: 'ea-cube', width: size, height: Math.round( size * 1.19 ), viewBox: '57 48 73 87', 'aria-hidden': true }, h( 'path', { d: art.cube } ) );
	}

	/** Area of a courier logo in square pixels: all of them look the same size, whatever their shape. */
	const LOGO_AREA = 900;
	const LOGO_WIDTH = 60;

	/** Logo of a courier; its name is always written next to it. */
	function Logo( { carrier, scale = 1 } ) {
		const found = carrierById[ carrier ];
		if ( ! found || ! found.logo ) {
			return null;
		}
		const file = found.logo.replace( /^.*\/|-200\.webp$/g, '' );
		const [ left, top, right, bottom ] = art.logos[ file ] || [ 0, 0, 200, 100 ];
		const zoom = Math.min( Math.sqrt( ( LOGO_AREA * scale ) / ( ( right - left ) * ( bottom - top ) ) ), ( LOGO_WIDTH * scale ) / ( right - left ) );
		return h(
			'span',
			{ className: 'ea-logo', 'aria-hidden': true },
			h( 'span', { style: { width: ( right - left ) * zoom, height: ( bottom - top ) * zoom, backgroundImage: 'url(' + found.logo + ')', backgroundSize: 200 * zoom + 'px auto', backgroundPosition: -left * zoom + 'px ' + -top * zoom + 'px' } } )
		);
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

	/**
	 * Button, or link when it has an address
	 *
	 * kind: pay (takes money or leads to it, the only one with the colours of the brand), main, plain, quiet (text only),
	 * danger. price is written after a line, on the button that pays.
	 */
	const Btn = forwardRef( function Btn( { kind = 'plain', size, icon, iconAfter, busy, price, href, tab, children, className, disabled, ...rest }, ref ) {
		const props = { ref, className: [ 'ea-btn', 'ea-btn--' + kind, size && 'ea-btn--' + size, busy && 'is-busy', className ].filter( Boolean ).join( ' ' ), ...rest };
		const inside = [ busy ? h( Spin, { key: 'busy' } ) : icon && h( Icon, { key: 'icon', name: icon, size: size === 'small' ? 17 : 19 } ), children && h( 'span', { key: 'text' }, children ), price && h( 'small', { key: 'price' }, price ), iconAfter && h( Icon, { key: 'after', name: iconAfter, size: 18 } ) ];
		if ( href && ! disabled ) {
			return h( 'a', { ...props, href, ...( tab ? { target: '_blank', rel: 'noopener noreferrer' } : {} ) }, inside );
		}
		return h( 'button', { type: 'button', ...props, disabled: disabled || busy }, inside );
	} );

	/** How many labels eAWB puts in one PDF. */
	const LABELS_AT_ONCE = 100;

	/** Button that opens labels to be printed. More than one PDF takes get a button for each part, so none is left out. */
	function LabelsBtn( { ids, children, first, ...rest } ) {
		const parts = [];
		for ( let from = 0; from < ids.length; from += LABELS_AT_ONCE ) {
			parts.push( ids.slice( from, from + LABELS_AT_ONCE ) );
		}
		return parts.map( ( part, i ) =>
			h(
				Btn,
				{ icon: 'printer', tab: true, ...rest, key: i, ref: i ? undefined : first, href: app.labelsUrl + '&ids=' + part.join( ',' ) },
				/* translators: 1: number of the first label, 2: number of the last label */
				parts.length > 1 ? sprintf( __( 'Print labels %1$d to %2$d', 'europarcel-com' ), i * LABELS_AT_ONCE + 1, i * LABELS_AT_ONCE + part.length ) : children
			)
		);
	}

	/** Address of a list made for some shipments. */
	const sheetUrl = ( type, ids ) => app.sheetUrl + '&type=' + type + '&ids=' + ids.join( ',' );

	/** Words that do something, inside a text or next to a title. */
	const Act = forwardRef( function Act( { children, danger, href, className, ...rest }, ref ) {
		return h( href ? 'a' : 'button', { ref, type: href ? undefined : 'button', href, className: 'ea-act' + ( danger ? ' is-danger' : '' ) + ( className ? ' ' + className : '' ), ...rest }, children );
	} );

	/** Sign that something works. */
	function Spin() {
		return h( 'span', { className: 'ea-spin', 'aria-hidden': true } );
	}

	const NOTE_ICONS = { error: 'octagon-alert', warning: 'triangle-alert', success: 'circle-check', info: 'info' };

	/** Message with its sign: error, warning, success or info. */
	function Message( { type = 'info', title, children, actions, focus = false } ) {
		const place = useFocus( focus );
		return h(
			'div',
			{ ref: place, tabIndex: focus ? -1 : undefined, className: 'ea-note ea-note--' + type, role: type === 'error' ? 'alert' : 'status' },
			h( Icon, { name: NOTE_ICONS[ type ] } ),
			h( 'div', null, title && h( 'strong', null, title ), children && h( 'div', null, children ), actions && h( 'div', { className: 'ea-acts' }, actions ) )
		);
	}

	/** Waiting text with its sign. */
	function Loading( { children } ) {
		return h( 'div', { className: 'ea-loading', role: 'status' }, h( Spin ), children || __( 'Loading...', 'europarcel-com' ) );
	}

	/** Grey place of something that is still on its way, so that nothing jumps when it comes. */
	function Bone( { width = 84, height = 16 } ) {
		return h( 'span', { className: 'ea-bone', style: { width, height }, 'aria-hidden': true } );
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
	function NewTab( { href, children, kind, size, icon } ) {
		const props = { href, target: '_blank', rel: 'noopener noreferrer', onClick: () => { away = true; } };
		const inside = [ h( 'span', { key: 'text' }, children, h( 'span', { className: 'screen-reader-text' }, ' ' + __( '(opens in a new tab)', 'europarcel-com' ) ) ), h( Icon, { key: 'icon', name: 'external-link', size: 16 } ) ];
		return kind ? h( Btn, { ...props, kind, size, icon }, inside[ 0 ] ) : h( 'a', { ...props, className: 'ea-act ea-act--out' }, inside );
	}

	/** Button that copies a text and says that it did. */
	function Copy( { text, label } ) {
		const [ copied, setCopied ] = useState( false );
		const copy = ( event ) => {
			event.stopPropagation();
			const done = () => {
				setCopied( true );
				wp.a11y.speak( __( 'Copied', 'europarcel-com' ) );
				setTimeout( () => setCopied( false ), 2000 );
			};
			// A shop without HTTPS has no clipboard API, and a browser can refuse it
			const byHand = () => {
				const field = document.createElement( 'textarea' );
				field.value = text;
				( event.target.closest( 'dialog' ) || document.body ).appendChild( field );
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
		return h( 'button', { type: 'button', className: 'ea-copy' + ( copied ? ' is-done' : '' ), onClick: copy, title: copied ? undefined : label || __( 'Copy', 'europarcel-com' ) }, h( Icon, { name: copied ? 'check' : 'copy', size: 17 } ), h( 'span', { className: copied ? undefined : 'screen-reader-text' }, copied ? __( 'Copied', 'europarcel-com' ) : label || __( 'Copy', 'europarcel-com' ) ) );
	}

	const newName = () => 'ea-' + Math.random().toString( 36 ).slice( 2 );

	/** Choice between two or three things that are always seen together. */
	function Segments( { label, options, value, onChange, disabled } ) {
		const name = useMemo( newName, [] );
		return h(
			'fieldset',
			{ className: 'ea-seg', disabled },
			h( 'legend', { className: 'screen-reader-text' }, label ),
			options.map( ( option ) =>
				h(
					'label',
					{ key: option.value, className: ( option.value === value ? 'is-on' : '' ) + ( option.disabled ? ' is-off' : '' ) },
					h( 'input', { type: 'radio', name, checked: option.value === value, disabled: option.disabled, onChange: () => onChange( option.value ) } ),
					option.icon && h( Icon, { name: option.icon } ),
					h( 'span', null, option.label, option.help && h( 'small', null, option.help ) )
				)
			)
		);
	}

	/** Choice between a few things, one under the other, each with an explanation. */
	function Choice( { label, hideLabel, options, value, onChange, disabled } ) {
		const name = useMemo( newName, [] );
		return h(
			'fieldset',
			{ className: 'ea-choice', disabled },
			h( 'legend', { className: hideLabel ? 'screen-reader-text' : 'ea-label' }, label ),
			options.map( ( option ) =>
				h(
					'label',
					{ key: option.value, className: 'ea-option' + ( option.value === value ? ' is-on' : '' ) + ( option.disabled ? ' is-off' : '' ) },
					h( 'input', { type: 'radio', name, value: option.value, checked: option.value === value, disabled: option.disabled, onChange: () => onChange( option.value ) } ),
					option.logo && h( Logo, { carrier: option.logo } ),
					h( 'span', { className: 'ea-option__text' }, h( 'b', null, option.label ), option.help && h( 'span', { className: 'ea-sub' }, option.help ) ),
					option.tag && h( 'span', { className: 'ea-tag' }, option.tag ),
					option.aside && h( 'span', { className: 'ea-option__aside' }, option.aside )
				)
			)
		);
	}

	/** Tick of a list row (alone, so that a finger can also press around it), or one that has its text next to it. */
	function Tick( { label, checked, some, disabled, alone, onChange } ) {
		const place = useRef( null );
		useEffect( () => {
			place.current.indeterminate = !! some;
		}, [ some ] );
		return h( alone ? 'label' : 'span', { className: 'ea-tick' }, h( 'input', { ref: place, type: 'checkbox', 'aria-label': label, checked, disabled, onChange: ( event ) => onChange( event.target.checked ) } ) );
	}

	/** Something that is on or off, with what it does. */
	function Switch( { label, help, checked, onChange, disabled, children } ) {
		return h(
			'div',
			{ className: 'ea-switch' },
			h( 'label', null, h( 'span', null, h( 'b', null, label ), help && h( 'span', { className: 'ea-sub' }, help ) ), h( 'input', { type: 'checkbox', role: 'switch', checked: !! checked, disabled, onChange: ( event ) => onChange( event.target.checked ) } ) ),
			children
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

	/** Text field. */
	function Text( { label, hideLabel, value, onChange, help, wrong, unit, className, ...rest } ) {
		const id = useMemo( newName, [] );
		return h(
			'div',
			{ className: 'ea-field' + ( wrong ? ' is-wrong' : '' ) + ( className ? ' ' + className : '' ) },
			h( 'label', { htmlFor: id, className: hideLabel ? 'screen-reader-text' : 'ea-label' }, label ),
			h( 'span', { className: 'ea-field__in' }, h( 'input', { type: 'text', id, value: value || '', 'aria-invalid': wrong ? true : undefined, 'aria-describedby': help ? id + '-help' : undefined, onChange: ( event ) => onChange( event.target.value ), ...rest } ), unit && h( 'span', { 'aria-hidden': true }, unit ) ),
			help && h( 'p', { id: id + '-help', className: 'ea-sub' }, help )
		);
	}

	/** List with one choice. */
	function Pick( { label, hideLabel, value, options, onChange, help, disabled, className } ) {
		const id = useMemo( newName, [] );
		return h(
			'div',
			{ className: 'ea-field' + ( className ? ' ' + className : '' ) },
			h( 'label', { htmlFor: id, className: hideLabel ? 'screen-reader-text' : 'ea-label' }, label ),
			h( 'span', { className: 'ea-field__in ea-field__in--pick' }, h( 'select', { id, value, disabled, onChange: ( event ) => onChange( event.target.value ) }, options.map( ( option ) => h( 'option', { key: option.value, value: option.value, disabled: option.disabled }, option.label ) ) ), h( Icon, { name: 'chevron-down', size: 18 } ) ),
			help && h( 'p', { className: 'ea-sub' }, help )
		);
	}

	/** Searchable list; waiting and failure are shown in its place. */
	function Search( { label, list, options, value, onChange, help, placeholder } ) {
		if ( list.error ) {
			return h( Message, { type: 'error', actions: h( Btn, { size: 'small', onClick: list.retry }, __( 'Try again', 'europarcel-com' ) ) }, list.error.message );
		}
		if ( ! list.items ) {
			return h( Loading );
		}
		return h( 'div', { className: 'ea-field ea-field--search' }, h( ComboboxControl, { label, value, options, onChange, help, placeholder, allowReset: false, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true } ) );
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
			return h( Pick, { label: label || __( 'Sector', 'europarcel-com' ), value: id ? String( id ) : '', options: [ { value: '', label: __( 'Choose the sector', 'europarcel-com' ) } ].concat( options ), onChange: pick } );
		}
		const near = typed && ! id && list.items ? alike( typed, list.items ) : [];
		return h(
			Fragment,
			null,
			near.length > 0 && h( 'div', { className: 'ea-links' }, h( 'span', null, __( 'Maybe:', 'europarcel-com' ) ), near.map( ( town ) => h( Act, { key: town.id, onClick: () => pick( String( town.id ) ) }, town.name ) ) ),
			h( Search, { label: label || __( 'Town', 'europarcel-com' ), list, options, value: id ? String( id ) : '', onChange: pick, placeholder: __( 'Type the first letters', 'europarcel-com' ) } )
		);
	}

	/** County of Romania. */
	function CountyField( { value, onChange } ) {
		return h( Pick, { label: __( 'County', 'europarcel-com' ), value: value || '', options: [ { value: '', label: __( 'Choose the county', 'europarcel-com' ) } ].concat( app.counties ), onChange } );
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
			{ className: 'ea-fields' },
			h( CountyField, { value: county, onChange: setCounty } ),
			county && h( Search, { label: __( 'Locker', 'europarcel-com' ), list, options, value: value ? String( value ) : '', onChange: pick, placeholder: __( 'Town, street or name', 'europarcel-com' ) } ),
			county && list.items && ! list.items.length && h( 'p', { className: 'ea-sub' }, __( 'This courier has no such lockers in this county.', 'europarcel-com' ) )
		);
	}

	/** Field for a number with its unit; what is typed stays as typed until it is left. */
	function NumberField( { value, unit, onChange, ...rest } ) {
		const [ text, setText ] = useState( null );
		const shown = text === null ? ( value ? Number( value ).toLocaleString( locale, { maximumFractionDigits: 2, useGrouping: false } ) : '' ) : text;
		return h( Text, {
			...rest,
			unit,
			className: 'ea-field--number',
			inputMode: 'decimal',
			value: shown,
			onChange: ( typed ) => {
				setText( typed );
				onChange( toNumber( typed, unit !== 'kg' && unit !== 'cm' ), typed );
			},
			onBlur: () => setText( null ),
		} );
	}

	/**
	 * Window over the page
	 *
	 * look: small (a question), usual, or side (what was opened from a list, over the whole screen on phones).
	 * locked: closes only by its buttons, because something typed or paid would be lost.
	 */
	function Dialog( { title, sub, look = 'usual', locked, onClose, back, top, children, className } ) {
		const place = useRef( null );
		const id = useMemo( newName, [] );
		// Closed while it is still in the page: only then the browser gives the keyboard back to the button that opened it
		useLayoutEffect( () => {
			const dialog = place.current;
			dialog.showModal();
			// The title has the keyboard, so that a screen reader starts from it; a window made for one field gives it to the field
			const field = dialog.querySelector( '[data-first]' );
			if ( field ) {
				field.focus();
			}
			document.documentElement.classList.add( 'ea-still' );
			return () => {
				dialog.close();
				if ( ! document.querySelector( 'dialog.ea-dialog[open]' ) ) {
					document.documentElement.classList.remove( 'ea-still' );
				}
			};
		}, [] );
		const pressed = useRef( false );
		return h(
			'dialog',
			{
				ref: place,
				className: 'eawb ea-dialog ea-dialog--' + look + ( className ? ' ' + className : '' ),
				'aria-labelledby': id,
				onCancel: ( event ) => {
					event.preventDefault();
					event.stopPropagation();
					if ( ! locked ) {
						onClose();
					}
				},
				// Only a click that starts and ends on the shade: a text selected with the mouse can end there
				onMouseDown: ( event ) => { pressed.current = event.target === place.current; },
				onClick: ( event ) => {
					if ( event.target === place.current && pressed.current && ! locked ) {
						onClose();
					}
				},
			},
			h(
				'div',
				{ className: 'ea-dialog__in' },
				h(
					'div',
					{ className: 'ea-dialog__top' },
					h(
						'div',
						{ className: 'ea-dialog__head' },
						back && h( Btn, { kind: 'quiet', icon: 'arrow-left', onClick: onClose, className: 'ea-dialog__back' }, back ),
						h( 'div', null, h( 'h2', { id, tabIndex: -1, autoFocus: true }, title ), sub && h( 'p', { className: 'ea-sub' }, sub ) ),
						! back && h( 'button', { type: 'button', className: 'ea-icon', onClick: onClose, 'aria-label': __( 'Close', 'europarcel-com' ) }, h( Icon, { name: 'x' } ) )
					),
					top
				),
				h( 'div', { className: 'ea-dialog__body' }, children )
			)
		);
	}

	/** Question asked before something that moves money or cannot be taken back. */
	function Confirm( { title, children, yes, no, busy, danger, onYes, onNo } ) {
		return h(
			Dialog,
			{ title, look: 'small', locked: busy, onClose: () => ! busy && onNo() },
			children,
			h( 'div', { className: 'ea-foot' }, h( Btn, { onClick: onNo, disabled: busy }, no || __( 'No, go back', 'europarcel-com' ) ), h( Btn, { kind: danger ? 'danger' : 'main', onClick: onYes, busy }, yes ) )
		);
	}

	/** Sign and colour of each state; the same everywhere. */
	const STATES = {
		pending: [ 'clock-alert', 'wait' ],
		created: [ 'package', 'go' ],
		picked: [ 'truck', 'go' ],
		transit: [ 'truck', 'go' ],
		delivery: [ 'truck', 'go' ],
		locker: [ 'package-open', 'go' ],
		problem: [ 'octagon-alert', 'bad' ],
		delivered: [ 'circle-check', 'good' ],
		returned: [ 'undo-2', 'wait' ],
		lost: [ 'octagon-alert', 'bad' ],
		expired: [ 'clock-alert', 'wait' ],
		stopped: [ 'octagon-alert', 'bad' ],
		cancel_asked: [ 'clock-alert', 'wait' ],
		cancelled: [ 'x', 'off' ],
	};

	/** State of a parcel: a sign and words, so colour is never the only one that tells it. */
	function State( { step, label, size = 18 } ) {
		const [ icon, tone ] = STATES[ step ] || STATES.transit;
		return h( 'span', { className: 'ea-state ea-state--' + tone }, h( Icon, { name: icon, size } ), h( 'span', null, label ) );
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
				around = target.closest( 'dialog' ) || ( screen.contains( target ) ? screen : null );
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
		app, h, Fragment, useState, useEffect, useRef, useCallback, useMemo, request, money, plain, toNumber, day, carrierById, mount, sheetUrl, useReturn, useFocus,
		Icon, Shield, Cube, Logo, Btn, LabelsBtn, Act, Spin, Bone, Message, Loading, NewTab, Copy, Segments, Choice, Tick, Switch, Pick, Text, NumberField, TownField, CountyField, LockerField, Dialog, Confirm, State,
	};
} )( window.wp );
