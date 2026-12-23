/**
 * The eAWB box of an order: price, AWB, label, tracking, cancellation
 *
 * The same parts are used by the eAWB page, for the orders and shipments of its lists.
 *
 * @package Europarcel
 */
( function ( wp ) {
	'use strict';

	const ui = window.europarcelUi;
	const { app, h, Fragment, useState, useEffect, useRef, request, money, plain, day, carrierById, useReturn } = ui;
	const { Logo, Message, Loading, NewTab, Copy, Choice, TownField, CountyField, LockerField, Text, NumberField, Confirm, State } = ui;
	const { __, _n, sprintf } = wp.i18n;
	const { Button, Modal, SelectControl, ToggleControl } = wp.components;

	/** Street number the API takes for a street without numbers. */
	const NO_NUMBER = 'FN';

	/** Fields named by the API, as the draft names them. */
	const API_FIELDS = {
		'address_to.contact': 'contact',
		'address_to.company': 'company',
		'address_to.phone': 'phone',
		'address_to.email': 'email',
		'address_to.locality_name': 'locality_name',
		'address_to.locality_id': 'locality_name',
		'address_to.county_name': 'county_code',
		'address_to.postal_code': 'postal_code',
		'address_to.street_name': 'street_name',
		'address_to.street_number': 'street_number',
		'address_to.street_details': 'street_details',
		'address_to.address_text': 'address_text',
		'address_to.fixed_location_id': 'locker',
		'extra.parcel_content': 'content',
		'extra.bank_repayment_amount': 'cod_amount',
	};

	/**
	 * Lay changes over other changes: the address field by field, the rest whole
	 *
	 * @param {Object} before Changes.
	 * @param {Object} added  New changes.
	 * @return {Object} Both.
	 */
	function merge( before, added ) {
		const both = { ...before, ...added };
		if ( before.address || added.address ) {
			both.address = { ...( before.address || {} ), ...( added.address || {} ) };
		}
		return both;
	}

	/**
	 * What the shop owner has to correct, from the shop's own check and from the answer of eAWB
	 *
	 * @param {Object}      draft Draft.
	 * @param {Object|null} error Refusal with field names.
	 * @return {Array} List of field, message.
	 */
	function problems( draft, error ) {
		const found = draft.issues.filter( ( issue ) => issue.level === 'error' ).map( ( issue ) => ( { field: issue.field, message: issue.message } ) );
		Object.keys( ( error && error.fields ) || {} ).forEach( ( name ) => {
			const field = API_FIELDS[ name ];
			if ( field && ! found.some( ( item ) => item.field === field ) ) {
				found.push( { field, message: error.fields[ name ] } );
			}
		} );
		return found;
	}

	/** Address on one line. */
	function addressLine( address ) {
		if ( address.address_text ) {
			return [ address.address_text, address.postal_code, address.locality_name, countryName( address.country_code ) ].filter( Boolean ).join( ', ' );
		}
		const number = address.street_number && address.street_number !== NO_NUMBER ? address.street_number : '';
		return [ [ address.street_name, number ].filter( Boolean ).join( ' ' ), address.street_details, address.locality_name, address.county_name && address.county_name !== address.locality_name ? address.county_name : '' ].filter( Boolean ).join( ', ' );
	}

	function countryName( code ) {
		const found = app.countries.find( ( country ) => country.value === code );
		return found ? found.label : code;
	}

	/** Weight, and how many parcels when there are more. */
	function weightLine( draft ) {
		if ( draft.kind === 'envelope' ) {
			return __( 'Envelope', 'europarcel-com' );
		}
		const weight = draft.parcels.reduce( ( sum, parcel ) => sum + Number( parcel.weight ), 0 );
		if ( draft.parcels.length > 1 ) {
			/* translators: 1: number of parcels, 2: weight in kg */
			return sprintf( _n( '%1$d parcel, %2$s kg', '%1$d parcels, %2$s kg', draft.parcels.length, 'europarcel-com' ), draft.parcels.length, plain( weight ) );
		}
		return plain( weight ) + ' kg';
	}

	/** Weight and size on one line. */
	function parcelsLine( draft ) {
		if ( draft.kind === 'envelope' || draft.parcels.length > 1 ) {
			return weightLine( draft );
		}
		const [ parcel ] = draft.parcels;
		return weightLine( draft ) + ', ' + sizeLine( parcel );
	}

	/** Size of a parcel. */
	function sizeLine( parcel ) {
		return [ parcel.length, parcel.width, parcel.height ].map( plain ).join( ' × ' ) + ' cm';
	}

	/** What was asked besides the delivery, so nobody pays for it without seeing it. */
	function optionsLine( draft ) {
		return [
			/* translators: %s: amount */
			draft.insurance_amount > 0 && sprintf( __( 'insured for %s', 'europarcel-com' ), money( draft.insurance_amount ) ),
			draft.open_package && __( 'can be opened before paying', 'europarcel-com' ),
			draft.sms_recipient && __( 'SMS to the customer', 'europarcel-com' ),
		]
			.filter( Boolean )
			.join( ', ' );
	}

	/** Name of a locker; orders from before the update kept only its number. */
	function lockerName( locker ) {
		/* translators: %s: number of the locker */
		return locker.name || sprintf( __( 'Locker %s', 'europarcel-com' ), locker.id );
	}

	/** What the customs declaration still misses about a product. */
	function articleMissing( article ) {
		return [
			article.description.trim().length < 5 && __( 'the name, at least 5 letters', 'europarcel-com' ),
			! [ 6, 8, 10 ].includes( article.hs_code.length ) && __( 'the customs code of 6, 8 or 10 digits', 'europarcel-com' ),
			! article.origin && __( 'the country where it is made', 'europarcel-com' ),
			! ( article.unit_value > 0 ) && __( 'the value', 'europarcel-com' ),
		].filter( Boolean );
	}

	/** Whether the customs declaration still misses something. */
	function customsMissing( draft ) {
		return draft.articles.some( ( article ) => articleMissing( article ).length > 0 );
	}

	/** Where the buyer gets the parcel. */
	function Destination( { draft } ) {
		const locker = draft.delivery.type === 'locker' ? draft.delivery.locker : null;
		return h(
			'div',
			{ className: 'europarcel-part' },
			h( 'h4', null, draft.delivery.type === 'locker' ? __( 'The customer gets it from the locker', 'europarcel-com' ) : __( 'The customer gets it at home', 'europarcel-com' ) ),
			locker
				? h( 'div', { className: 'europarcel-row' }, h( Logo, { carrier: locker.carrier_id } ), h( 'div', null, h( 'strong', null, lockerName( locker ) ), h( 'div', { className: 'europarcel-muted' }, locker.address ) ) )
				: h( 'div', null, draft.delivery.type === 'locker' ? __( 'No locker chosen yet.', 'europarcel-com' ) : addressLine( draft.address ) ),
			h( 'div', { className: 'europarcel-muted' }, [ draft.address.contact, draft.address.phone ].filter( Boolean ).join( ', ' ) )
		);
	}

	/** Only the fields that stop the AWB, with what the buyer wrote. */
	function Fix( { order, draft, items, busy, error, onSave } ) {
		const [ changes, setChanges ] = useState( {} );
		const address = { ...draft.address, ...( changes.address || {} ) };
		const setAddress = ( added ) => setChanges( ( before ) => merge( before, { address: added } ) );
		const wrong = ( field ) => items.some( ( item ) => item.field === field );
		const seen = {};
		const field = ( name ) => {
			switch ( name ) {
				case 'contact':
					return h( Text, { label: __( 'Name and surname', 'europarcel-com' ), value: address.contact, onChange: ( contact ) => setAddress( { contact } ) } );
				case 'company':
					return h( Text, { label: __( 'Company', 'europarcel-com' ), value: address.company, onChange: ( company ) => setAddress( { company } ) } );
				case 'phone':
					return h( Text, { label: __( 'Phone', 'europarcel-com' ), type: 'tel', value: address.phone, onChange: ( phone ) => setAddress( { phone } ) } );
				case 'email':
					return h( Text, { label: __( 'E-mail', 'europarcel-com' ), type: 'email', value: address.email, onChange: ( email ) => setAddress( { email } ) } );
				case 'county_code':
				case 'locality_name':
					if ( seen.town ) {
						return null;
					}
					seen.town = true;
					if ( address.country_code !== 'RO' ) {
						return h( Text, { label: __( 'Town', 'europarcel-com' ), value: address.locality_name, onChange: ( locality_name ) => setAddress( { locality_name } ) } );
					}
					return h(
						Fragment,
						null,
						( wrong( 'county_code' ) || address.county_code !== 'B' ) && h( CountyField, { value: address.county_code, onChange: ( county_code ) => setAddress( { county_code, locality_id: 0, locality_name: '' } ) } ),
						h( TownField, { county: address.county_code, id: address.locality_id, typed: draft.address.locality_name, onChange: setAddress } )
					);
				case 'street_name':
				case 'street_number':
					if ( seen.street ) {
						return null;
					}
					seen.street = true;
					return h(
						Fragment,
						null,
						h( 'div', { className: 'europarcel-fields europarcel-fields--street' }, h( Text, { label: __( 'Street', 'europarcel-com' ), value: address.street_name, onChange: ( street_name ) => setAddress( { street_name } ) } ), h( Text, { label: __( 'Number', 'europarcel-com' ), value: address.street_number === NO_NUMBER ? '' : address.street_number, onChange: ( street_number ) => setAddress( { street_number } ) } ) ),
						h( Button, { variant: 'link', onClick: () => setAddress( { street_number: NO_NUMBER } ) }, address.street_number === NO_NUMBER ? __( 'Marked: the street has no numbers', 'europarcel-com' ) : __( 'The street has no numbers', 'europarcel-com' ) )
					);
				case 'street_details':
				case 'address_text':
				case 'postal_code': {
					const labels = { street_details: __( 'Building, entrance, flat', 'europarcel-com' ), address_text: __( 'Street and number', 'europarcel-com' ), postal_code: __( 'Postal code', 'europarcel-com' ) };
					return h( Text, { label: labels[ name ], value: address[ name ], onChange: ( value ) => setAddress( { [ name ]: value } ) } );
				}
				case 'locker': {
					const locker = ( changes.delivery || draft.delivery ).locker || {};
					return h( PickLocker, { county: address.county_code, locker, onChange: ( picked ) => setChanges( merge( changes, { delivery: { type: 'locker', locker: picked } } ) ) } );
				}
				case 'cod_amount':
					return h( NumberField, { label: __( 'Cash on delivery', 'europarcel-com' ), unit: 'lei', value: changes.cod_amount === undefined ? draft.cod_amount : changes.cod_amount, onChange: ( cod_amount ) => setChanges( merge( changes, { cod_amount } ) ) } );
				case 'insurance_amount':
					return h( NumberField, { label: __( 'Insured value', 'europarcel-com' ), unit: 'lei', value: changes.insurance_amount || 0, onChange: ( insurance_amount ) => setChanges( merge( changes, { insurance_amount } ) ), help: __( '0 means without extra insurance.', 'europarcel-com' ) } );
				case 'content':
					return h( Text, { label: __( 'What is in the parcel', 'europarcel-com' ), value: changes.content === undefined ? draft.content : changes.content, onChange: ( content ) => setChanges( merge( changes, { content } ) ) } );
			}
			return null;
		};
		return h(
			'form',
			{
				className: 'europarcel-fix',
				onSubmit: ( event ) => {
					event.preventDefault();
					// Money left at 0 is an answer too
					const amounts = Object.fromEntries( [ 'cod_amount', 'insurance_amount' ].filter( wrong ).map( ( name ) => [ name, draft[ name ] || 0 ] ) );
					onSave( { ...amounts, ...changes } );
				},
			},
			h( 'strong', { className: 'europarcel-fix__title' }, __( 'To correct before the AWB', 'europarcel-com' ) ),
			order.written && h( 'p', { className: 'europarcel-muted' }, __( 'The customer wrote:', 'europarcel-com' ), ' ', h( 'q', null, order.written ) ),
			items.map( ( item ) => h( 'div', { key: item.field, className: 'europarcel-fix__item' }, h( 'p', { className: 'europarcel-fix__problem' }, item.message ), field( item.field ) ) ),
			error && ! Object.keys( error.fields ).some( ( name ) => API_FIELDS[ name ] ) && h( Message, { type: 'error' }, error.message ),
			h(
				'div',
				{ className: 'europarcel-actions' },
				h( Button, { type: 'submit', variant: 'primary', isBusy: busy, disabled: busy || ! ( Object.keys( changes ).length || wrong( 'cod_amount' ) || wrong( 'insurance_amount' ) ), __next40pxDefaultSize: true }, __( 'Save and see the price', 'europarcel-com' ) ),
				draft.address.phone && h( Button, { href: 'tel:' + draft.address.phone, variant: 'secondary', __next40pxDefaultSize: true }, __( 'Call the customer', 'europarcel-com' ) )
			)
		);
	}

	/** Locker for the buyer: first the network, then the locker. */
	function PickLocker( { county, locker, onChange } ) {
		const networks = app.carriers.filter( ( carrier ) => carrier.locker );
		const [ carrier, setCarrier ] = useState( String( locker.carrier_id || networks[ 0 ].id ) );
		return h(
			'div',
			{ className: 'europarcel-fields' },
			h( SelectControl, { label: __( 'Locker network', 'europarcel-com' ), value: carrier, options: networks.map( ( item ) => ( { value: String( item.id ), label: item.locker } ) ), onChange: setCarrier, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true } ),
			h( LockerField, { key: carrier, carrier: Number( carrier ), county, value: locker.id, onChange: ( picked ) => onChange( { id: picked.id, carrier_id: Number( carrier ), name: picked.name, address: [ picked.address, picked.locality ].filter( Boolean ).join( ', ' ) } ) } )
		);
	}

	/** Everything about the shipment that is rarely changed. */
	function DraftForm( { order, draft, busy, error, atCustoms, onSave, onClose } ) {
		const [ changes, setChanges ] = useState( {} );
		const customs = useRef( null );
		const [ asked, setAsked ] = useState( 0 );
		useEffect( () => {
			if ( atCustoms && customs.current ) {
				customs.current.scrollIntoView();
				const empty = Array.from( customs.current.querySelectorAll( 'input, select' ) ).find( ( field ) => ! field.value );
				if ( empty ) {
					empty.focus();
				}
			}
			// eslint-disable-next-line react-hooks/exhaustive-deps -- only when the form opens.
		}, [] );
		const now = merge( draft, changes );
		const set = ( added ) => setChanges( ( before ) => merge( before, added ) );
		const { address, parcels } = now;
		const domestic = address.country_code === 'RO';
		const setAddress = ( added ) => set( { address: added } );
		const setParcel = ( place, added ) => set( { parcels: parcels.map( ( parcel, i ) => ( i === place ? { ...parcel, ...added } : parcel ) ) } );
		const text = ( name, label, more ) => h( Text, { label, value: address[ name ] === NO_NUMBER && name === 'street_number' ? '' : address[ name ] || '', onChange: ( value ) => setAddress( { [ name ]: value } ), ...more } );
		const isLocker = now.delivery.type === 'locker';
		const unmeasured = now.kind === 'parcel' && parcels.some( ( parcel ) => ! ( parcel.weight > 0 && parcel.length > 0 && parcel.width > 0 && parcel.height > 0 ) );
		const changed = Object.keys( changes ).length > 0;
		const moved = !! changes.address && ( 'county_code' in changes.address || 'locality_id' in changes.address );

		return h(
			Modal,
			{
				/* translators: %s: order number */
				title: sprintf( __( 'Shipping options, order %s', 'europarcel-com' ), order.number ),
				onRequestClose: onClose,
				// What was typed is lost only by pressing the button that says so
				shouldCloseOnEsc: ! changed,
				shouldCloseOnClickOutside: ! changed,
				className: 'europarcel-modal',
			},
			h(
				'form',
				{
					onSubmit: ( event ) => {
						event.preventDefault();
						if ( unmeasured ) {
							setAsked( asked + 1 );
						} else if ( changed ) {
							onSave( changes );
						} else {
							onClose();
						}
					},
				},
				h(
					'section',
					null,
					h( 'h3', null, __( 'Parcels', 'europarcel-com' ) ),
					h( Choice, { label: __( 'What you send', 'europarcel-com' ), hideLabel: true, value: now.kind, onChange: ( kind ) => set( { kind } ), options: [ { value: 'parcel', label: __( 'Parcel', 'europarcel-com' ) }, { value: 'envelope', label: __( 'Envelope', 'europarcel-com' ), help: __( 'Documents, up to 0.5 kg', 'europarcel-com' ) } ] } ),
					now.kind === 'parcel' &&
						parcels.map( ( parcel, place ) =>
							h(
								'div',
								{ key: place, className: 'europarcel-fields europarcel-fields--parcel' },
								h( NumberField, { label: __( 'Weight', 'europarcel-com' ), unit: 'kg', value: parcel.weight, onChange: ( weight ) => setParcel( place, { weight } ) } ),
								h( NumberField, { label: __( 'Length', 'europarcel-com' ), unit: 'cm', value: parcel.length, onChange: ( length ) => setParcel( place, { length } ) } ),
								h( NumberField, { label: __( 'Width', 'europarcel-com' ), unit: 'cm', value: parcel.width, onChange: ( width ) => setParcel( place, { width } ) } ),
								h( NumberField, { label: __( 'Height', 'europarcel-com' ), unit: 'cm', value: parcel.height, onChange: ( height ) => setParcel( place, { height } ) } ),
								parcels.length > 1 && h( Button, { variant: 'link', isDestructive: true, onClick: () => set( { parcels: parcels.filter( ( item, i ) => i !== place ) } ) }, __( 'Remove', 'europarcel-com' ) )
							)
						),
					unmeasured && asked > 0 && h( Message, { key: asked, type: 'error', focus: true }, __( 'Fill in the weight and the size of each parcel. The price depends on them.', 'europarcel-com' ) ),
					now.kind === 'parcel' && parcels.length < 20 && h( Button, { variant: 'secondary', onClick: () => set( { parcels: parcels.concat( [ { ...app.box } ] ) } ) }, __( 'Add another parcel', 'europarcel-com' ) ),
					h( Text, { label: __( 'What is in the parcel', 'europarcel-com' ), value: now.content, maxLength: 100, onChange: ( content ) => set( { content } ) } )
				),
				h(
					'section',
					null,
					h( 'h3', null, __( 'Recipient', 'europarcel-com' ) ),
					order.written && h( 'p', { className: 'europarcel-muted' }, __( 'The customer wrote:', 'europarcel-com' ), ' ', h( 'q', null, order.written ) ),
					h( 'div', { className: 'europarcel-fields' }, text( 'contact', __( 'Name and surname', 'europarcel-com' ) ), text( 'phone', __( 'Phone', 'europarcel-com' ), { type: 'tel' } ), text( 'email', __( 'E-mail', 'europarcel-com' ), { type: 'email' } ), text( 'company', __( 'Company (if any)', 'europarcel-com' ) ) ),
					domestic && h( Choice, { label: __( 'Where the customer gets it', 'europarcel-com' ), value: now.delivery.type, onChange: ( type ) => set( { delivery: { type, locker: type === 'locker' ? now.delivery.locker || ( draft.delivery.locker || null ) : null } } ), options: [ { value: 'door', label: __( 'At the address', 'europarcel-com' ) }, { value: 'locker', label: __( 'From a locker', 'europarcel-com' ) } ] } ),
					isLocker && now.delivery.locker && h( 'p', null, h( 'strong', null, lockerName( now.delivery.locker ) ), now.delivery.locker.address && ', ' + now.delivery.locker.address ),
					isLocker && h( PickLocker, { county: address.county_code, locker: now.delivery.locker || {}, onChange: ( locker ) => set( { delivery: { type: 'locker', locker } } ) } ),
					domestic
						? h(
								'div',
								{ className: 'europarcel-fields' },
								h( CountyField, { value: address.county_code, onChange: ( county_code ) => setAddress( { county_code, locality_id: 0, locality_name: '' } ) } ),
								address.locality_id || ! address.locality_name || moved
									? h( TownField, { county: address.county_code, id: address.locality_id, onChange: setAddress } )
									: h( 'div', { className: 'europarcel-asis' }, h( 'span', { className: 'europarcel-asis__label' }, __( 'Town', 'europarcel-com' ) ), h( 'span', null, address.locality_name, ' ', h( Button, { variant: 'link', onClick: () => setAddress( { locality_id: 0, locality_name: '' } ) }, __( 'Change', 'europarcel-com' ) ) ) ),
								text( 'street_name', __( 'Street', 'europarcel-com' ) ),
								text( 'street_number', __( 'Number', 'europarcel-com' ), { placeholder: address.street_number === NO_NUMBER ? __( 'no number', 'europarcel-com' ) : '' } ),
								text( 'street_details', __( 'Building, entrance, flat', 'europarcel-com' ), { maxLength: 60 } )
						  )
						: h( 'div', { className: 'europarcel-fields' }, text( 'address_text', __( 'Street and number', 'europarcel-com' ), { maxLength: 100 } ), text( 'postal_code', __( 'Postal code', 'europarcel-com' ) ), text( 'locality_name', __( 'Town', 'europarcel-com' ) ), text( 'county_name', __( 'Region', 'europarcel-com' ) ) )
				),
				h(
					'section',
					null,
					h( 'h3', null, __( 'Money and options', 'europarcel-com' ) ),
					h(
						'div',
						{ className: 'europarcel-fields' },
						h( NumberField, { label: __( 'Cash on delivery', 'europarcel-com' ), unit: 'lei', value: now.cod_amount, onChange: ( cod_amount ) => set( { cod_amount } ), help: domestic ? __( 'The courier collects it and eAWB sends it to your IBAN. 0 means nothing to collect.', 'europarcel-com' ) : __( 'Only inside Romania.', 'europarcel-com' ) } ),
						h( NumberField, { label: __( 'Insured value', 'europarcel-com' ), unit: 'lei', value: now.insurance_amount, onChange: ( insurance_amount ) => set( { insurance_amount } ), help: __( '0 means without extra insurance.', 'europarcel-com' ) } )
					),
					domestic && h( ToggleControl, { label: __( 'The customer may open the parcel before paying', 'europarcel-com' ), checked: !! now.open_package, onChange: ( open_package ) => set( { open_package } ), __nextHasNoMarginBottom: true } ),
					domestic && h( ToggleControl, { label: __( 'SMS to the customer when the courier takes the parcel', 'europarcel-com' ), checked: !! now.sms_recipient, onChange: ( sms_recipient ) => set( { sms_recipient } ), __nextHasNoMarginBottom: true } )
				),
				! domestic && h( 'div', { ref: customs }, h( Customs, { articles: now.articles, onChange: ( articles ) => set( { articles } ) } ) ),
				error && h( Message, { type: 'error' }, error.message ),
				h(
					'div',
					{ className: 'europarcel-modal__buttons' },
					h( Button, { variant: 'tertiary', onClick: onClose, __next40pxDefaultSize: true }, __( 'Close without saving', 'europarcel-com' ) ),
					h( Button, { type: 'submit', variant: 'primary', isBusy: busy, disabled: busy, __next40pxDefaultSize: true }, __( 'Save and see the price', 'europarcel-com' ) )
				)
			)
		);
	}

	/** Lines of the customs declaration, for countries outside the European Union. */
	function Customs( { articles, onChange } ) {
		const set = ( place, added ) => onChange( articles.map( ( article, i ) => ( i === place ? { ...article, ...added } : article ) ) );
		return h(
			'section',
			null,
			h( 'h3', null, __( 'Customs', 'europarcel-com' ) ),
			h( 'p', { className: 'europarcel-muted' }, __( 'Needed only outside the European Union. The names come from your products: translate them into English. The codes are kept on the product, so you write them once.', 'europarcel-com' ) ),
			articles.map( ( article, place ) => {
				const missing = articleMissing( article );
				return h(
					'div',
					{ key: place },
					h(
						'div',
						{ className: 'europarcel-fields europarcel-fields--customs' },
						h( Text, { label: __( 'Product, in English', 'europarcel-com' ), value: article.description, maxLength: 105, onChange: ( description ) => set( place, { description } ) } ),
						h( Text, { label: __( 'Customs code (HS)', 'europarcel-com' ), value: article.hs_code, inputMode: 'numeric', help: __( '6, 8 or 10 digits', 'europarcel-com' ), onChange: ( code ) => set( place, { hs_code: code.replace( /\D/g, '' ) } ) } ),
						h( SelectControl, { label: __( 'Made in', 'europarcel-com' ), value: article.origin, options: [ { value: '', label: __( 'Choose', 'europarcel-com' ) } ].concat( app.countries ), onChange: ( origin ) => set( place, { origin } ), __next40pxDefaultSize: true, __nextHasNoMarginBottom: true } ),
						h( NumberField, { label: __( 'Value of one piece', 'europarcel-com' ), unit: article.currency, value: article.unit_value, onChange: ( unit_value ) => set( place, { unit_value } ) } )
					),
					/* translators: %s: list of what is missing */
					missing.length > 0 && h( 'p', { className: 'europarcel-warning' }, sprintf( __( 'Still needed: %s.', 'europarcel-com' ), missing.join( ', ' ) ) )
				);
			} )
		);
	}

	/** When the courier comes and when the parcel arrives, both estimates. */
	function dates( offer, short ) {
		if ( short ) {
			/* translators: %s: day */
			return offer.delivery_date ? sprintf( __( 'delivery %s', 'europarcel-com' ), day( offer.delivery_date ) ) : '';
		}
		const parts = [];
		if ( offer.handover === 'door' && offer.pickup_date ) {
			/* translators: %s: day */
			parts.push( sprintf( __( 'pickup %s', 'europarcel-com' ), day( offer.pickup_date ) ) );
		}
		if ( offer.delivery_date ) {
			/* translators: %s: day */
			parts.push( sprintf( __( 'delivery %s, estimated', 'europarcel-com' ), day( offer.delivery_date ) ) );
		}
		return parts.join( ', ' );
	}

	function offerName( offer ) {
		return offer.option_name && offer.option_name.indexOf( offer.carrier_name ) === 0 ? offer.option_name : [ offer.carrier_name, offer.option_name ].filter( Boolean ).join( ' ' );
	}

	/** Courier proposed, with the others one click away. */
	function Offers( { offers, chosen, onChange } ) {
		const [ open, setOpen ] = useState( false );
		if ( open ) {
			return h( Choice, {
				label: __( 'Courier', 'europarcel-com' ),
				hideLabel: true,
				value: chosen.key,
				onChange,
				onDone: () => setOpen( false ),
				options: offers.map( ( offer ) => ( { value: offer.key, label: offerName( offer ), help: dates( offer, true ), aside: money( offer.price ), logo: offer.carrier_id } ) ),
			} );
		}
		return h(
			'div',
			{ className: 'europarcel-offer' },
			h( Logo, { carrier: chosen.carrier_id } ),
			h( 'div', { className: 'europarcel-offer__text' }, h( 'strong', null, offerName( chosen ) ), h( 'div', { className: 'europarcel-muted' }, dates( chosen ) ) ),
			offers.length > 1 && h( Button, { variant: 'link', 'aria-expanded': false, onClick: () => setOpen( true ) }, __( 'Change courier', 'europarcel-com' ) )
		);
	}

	/** How the parcel leaves the shop. */
	function Handover( { quotes, value, onChange } ) {
		const fromDoor = quotes.offers.some( ( offer ) => offer.handover === 'door' );
		const fromLocker = quotes.offers.some( ( offer ) => offer.handover === 'locker' );
		const missing = quotes.missing_dropoff;
		if ( ! fromLocker && ! missing.length ) {
			return null;
		}
		const cheapest = ( handover ) => {
			const offer = quotes.offers.find( ( item ) => item.handover === handover );
			/* translators: %s: price */
			return offer ? sprintf( __( 'from %s', 'europarcel-com' ), money( offer.price ) ) : '';
		};
		return h(
			'div',
			{ className: 'europarcel-part' },
			h( Choice, {
				label: __( 'How does the parcel leave you?', 'europarcel-com' ),
				value,
				onChange,
				options: [
					{ value: 'door', label: __( 'The courier comes to me', 'europarcel-com' ), aside: cheapest( 'door' ), disabled: ! fromDoor },
					{ value: 'locker', label: __( 'I take it to a locker', 'europarcel-com' ), aside: cheapest( 'locker' ), disabled: ! fromLocker },
				],
			} ),
			! fromLocker && app.canManage && h( 'a', { href: app.settingsUrl + '#handover' }, __( 'Choose the lockers you use', 'europarcel-com' ) )
		);
	}

	/** Money in the wallet, next to the button that spends it. */
	function Wallet( { account, price } ) {
		if ( ! account || ! account.connected ) {
			return null;
		}
		const missing = price - account.balance;
		if ( price && missing > 0.004 ) {
			return h(
				Message,
				{
					type: 'warning',
					actions: h( NewTab, { href: app.walletUrl, className: 'components-button is-secondary' }, __( 'Add money', 'europarcel-com' ) ),
				},
				/* translators: 1: balance, 2: missing amount */
				sprintf( __( 'You have %1$s in the eAWB wallet. You need %2$s more.', 'europarcel-com' ), money( account.balance ), money( missing ) )
			);
		}
		/* translators: %s: balance */
		return h( 'p', { className: 'europarcel-muted europarcel-center' }, sprintf( __( 'Paid from your eAWB wallet: you have %s.', 'europarcel-com' ), money( account.balance ) ) );
	}

	/** Form for an AWB that was already made on eawb.ro. */
	function LinkAwb( { orderId, onDone, onClose } ) {
		const [ awb, setAwb ] = useState( '' );
		const [ busy, setBusy ] = useState( false );
		const [ error, setError ] = useState( null );
		const send = ( event ) => {
			event.preventDefault();
			setBusy( true );
			setError( null );
			request( 'POST', 'orders/' + orderId + '/link', { awb } ).then( onDone, ( refused ) => {
				setError( refused );
				setBusy( false );
			} );
		};
		return h(
			Modal,
			{ title: __( 'AWB already made on eawb.ro', 'europarcel-com' ), onRequestClose: onClose, className: 'europarcel-modal europarcel-modal--small' },
			h(
				'form',
				{ onSubmit: send },
				h( 'p', null, __( 'Write its number. The order then shows the label and the tracking, and nothing is paid again.', 'europarcel-com' ) ),
				h( Text, { label: __( 'AWB number', 'europarcel-com' ), value: awb, onChange: setAwb, autoFocus: true } ),
				error && h( Message, { type: 'error' }, error.message ),
				h( 'div', { className: 'europarcel-modal__buttons' }, h( Button, { variant: 'tertiary', onClick: onClose, __next40pxDefaultSize: true }, __( 'Close', 'europarcel-com' ) ), h( Button, { type: 'submit', variant: 'primary', isBusy: busy, disabled: busy || ! awb.trim(), __next40pxDefaultSize: true }, __( 'Link the AWB', 'europarcel-com' ) ) )
			)
		);
	}

	/** An AWB with what can be done with it. */
	function Shipment( { shipment, onChange, isNew, onSay } ) {
		const head = useRef( null );
		const [ asking, setAsking ] = useState( '' );
		const [ busy, setBusy ] = useState( '' );
		const [ own, setOwn ] = useState( null );
		// The order box keeps the message itself, because a cancelled AWB leaves it
		const said = onSay ? null : own;
		const setSaid = onSay || setOwn;
		const [ open, setOpen ] = useState( false );
		useEffect( () => {
			if ( isNew ) {
				// The button that was pressed is gone, so keyboard and screen readers go on from the AWB
				head.current.focus();
				wp.a11y.speak( [ shipment.label, shipment.awb ].join( ' ' ) );
			}
			// eslint-disable-next-line react-hooks/exhaustive-deps -- once, when the AWB appears.
		}, [] );
		const act = ( name, path, done ) => {
			setBusy( name );
			setSaid( null );
			request( 'POST', 'shipments/' + shipment.id + '/' + path ).then(
				( answer ) => {
					setBusy( '' );
					setAsking( '' );
					done( answer );
				},
				( error ) => {
					setBusy( '' );
					setAsking( '' );
					setSaid( { type: 'error', text: error.message } );
				}
			);
		};
		const cancel = () =>
			act( 'cancel', 'cancel', ( answer ) => {
				setSaid(
					answer.result === 'cancelled'
						? {
								type: 'success',
								// The button that cancels is gone now
								focus: true,
								/* translators: %s: amount */
								text: answer.price ? sprintf( __( 'Cancelled. %s are back in your eAWB wallet.', 'europarcel-com' ), money( answer.price ) ) : __( 'Cancelled.', 'europarcel-com' ),
						  }
						: null
				);
				onChange( answer.shipment, answer.account );
			} );
		const check = () =>
			act( 'refresh', 'refresh', ( answer ) => {
				const { step, status_text: text, awb } = answer.shipment;
				if ( step === shipment.step && text === shipment.status_text && awb === shipment.awb ) {
					setSaid( { type: 'success', text: __( 'Checked now: nothing new.', 'europarcel-com' ) } );
				}
				onChange( answer.shipment );
			} );
		const cancelled = shipment.step === 'cancelled';
		const buttons = [];
		if ( shipment.can_print ) {
			buttons.push( h( Button, { key: 'print', variant: shipment.step === 'created' ? 'primary' : 'secondary', href: shipment.label_url, target: '_blank', __next40pxDefaultSize: true }, __( 'Print the label', 'europarcel-com' ) ) );
		}
		if ( shipment.can_retry && app.canShip ) {
			buttons.push( h( Button, { key: 'retry', variant: 'primary', isBusy: busy === 'retry', disabled: !! busy, onClick: () => act( 'retry', 'retry', ( answer ) => onChange( answer.shipment ) ), __next40pxDefaultSize: true }, __( 'Ask for the number again', 'europarcel-com' ) ) );
		}
		if ( shipment.track_url && ! cancelled ) {
			buttons.push( h( NewTab, { key: 'track', href: shipment.track_url, className: 'components-button is-secondary is-next-40px-default-size' }, __( 'Track', 'europarcel-com' ) ) );
		}
		return h(
			'div',
			{ className: 'europarcel-shipment' + ( cancelled ? ' is-cancelled' : '' ) },
			h(
				'div',
				{ className: 'europarcel-shipment__head' },
				h( Logo, { carrier: shipment.carrier_id } ),
				h(
					'div',
					{ ref: head, tabIndex: -1 },
					h( 'div', { className: 'europarcel-shipment__awb' }, shipment.awb || shipment.carrier_name, shipment.awb && ! cancelled && h( Copy, { text: shipment.awb } ) ),
					h( State, { step: shipment.step, label: shipment.label } ),
					/* translators: %s: amount */
					shipment.price > 0 && ! cancelled && h( 'span', { className: 'europarcel-muted' }, ' · ', sprintf( __( 'paid %s', 'europarcel-com' ), money( shipment.price ) ) )
				)
			),
			shipment.step === 'pending' && h( Message, { type: 'warning' }, __( 'The order is paid, but the courier did not give the AWB number yet. Do not make another one: the number appears here by itself.', 'europarcel-com' ) ),
			shipment.step === 'cancel_asked' && h( Message, { type: 'warning' }, __( 'The cancellation was asked for. The money is not back yet. Do not give the parcel to the courier.', 'europarcel-com' ) ),
			shipment.order_changed && h( Message, { type: 'warning' }, __( 'The order was changed after this AWB was made. The label keeps the old data.', 'europarcel-com' ) ),
			said && h( Message, { key: said.text, type: said.type, focus: said.focus }, said.text ),
			! cancelled && buttons.length > 0 && h( 'div', { className: 'europarcel-actions europarcel-actions--even' }, buttons ),
			shipment.next.length > 0 && h( 'div', { className: 'europarcel-next' }, h( 'strong', null, __( 'What to do now', 'europarcel-com' ) ), h( 'ol', null, shipment.next.map( ( step, i ) => h( 'li', { key: i }, step ) ) ) ),
			shipment.status_text && ! cancelled && h( 'p', { className: 'europarcel-muted' }, shipment.status_at, ': ', shipment.status_text ),
			! cancelled &&
				h(
					'div',
					{ className: 'europarcel-links' },
					h( Button, { variant: 'link', onClick: () => setOpen( ! open ), 'aria-expanded': open }, open ? __( 'Fewer details', 'europarcel-com' ) : __( 'Details', 'europarcel-com' ) ),
					h( Button, { variant: 'link', disabled: !! busy, onClick: check }, busy === 'refresh' ? __( 'Checking...', 'europarcel-com' ) : __( 'Check now', 'europarcel-com' ) ),
					shipment.can_email && h( Button, { variant: 'link', disabled: !! busy, onClick: () => setAsking( 'email' ) }, __( 'E-mail to customer', 'europarcel-com' ) ),
					shipment.can_cancel && app.canShip && shipment.step !== 'cancel_asked' && h( Button, { variant: 'link', isDestructive: true, disabled: !! busy, onClick: () => setAsking( 'cancel' ) }, __( 'Cancel the AWB', 'europarcel-com' ) )
				),
			open &&
				! cancelled &&
				h(
					Fragment,
					null,
					h(
						'dl',
						{ className: 'europarcel-facts' },
						fact( __( 'Cash on delivery', 'europarcel-com' ), shipment.cod_amount > 0 ? money( shipment.cod_amount ) : '' ),
						fact( __( 'Made', 'europarcel-com' ), shipment.created_at ),
						fact( __( 'Label opened', 'europarcel-com' ), shipment.printed_at ),
						fact( __( 'eAWB order', 'europarcel-com' ), String( shipment.eawb_order_id || '' ) )
					),
					shipment.history.length > 0 && h( 'ol', { className: 'europarcel-history' }, shipment.history.map( ( event, i ) => h( 'li', { key: i }, h( 'span', { className: 'europarcel-muted' }, event.at ), ' ', event.text, event.place ? ' (' + event.place + ')' : '' ) ) ),
					shipment.source === 'eawb' && app.canShip && h( Button, { variant: 'link', isDestructive: true, onClick: () => setAsking( 'unlink' ) }, __( 'This AWB is not for this order', 'europarcel-com' ) )
				),
			asking === 'unlink' &&
				h(
					Confirm,
					{
						/* translators: %s: AWB number */
						title: sprintf( __( 'Take the AWB %s off this order?', 'europarcel-com' ), shipment.awb ),
						yes: __( 'Take it off', 'europarcel-com' ),
						danger: true,
						busy: busy === 'unlink',
						onYes: () => act( 'unlink', 'unlink', () => onChange( null ) ),
						onNo: () => setAsking( '' ),
					},
					h( 'p', null, __( 'The AWB is not cancelled: it stays valid on eawb.ro. The order can then get another AWB.', 'europarcel-com' ) )
				),
			asking === 'cancel' &&
				h(
					Confirm,
					{
						/* translators: %s: AWB number */
						title: shipment.awb ? sprintf( __( 'Cancel the AWB %s?', 'europarcel-com' ), shipment.awb ) : __( 'Cancel the order without a number?', 'europarcel-com' ),
						yes: __( 'Yes, cancel it', 'europarcel-com' ),
						danger: true,
						busy: busy === 'cancel',
						onYes: cancel,
						onNo: () => setAsking( '' ),
					},
					h( 'p', null, shipment.price ? sprintf( /* translators: %s: amount */ __( 'When the cancellation is approved, %s go back to your eAWB wallet. The label must not be used any more.', 'europarcel-com' ), money( shipment.price ) ) : __( 'The label must not be used any more.', 'europarcel-com' ) )
				),
			asking === 'email' &&
				h(
					Confirm,
					{
						title: __( 'Send the tracking to the customer?', 'europarcel-com' ),
						yes: __( 'Send the e-mail', 'europarcel-com' ),
						busy: busy === 'email',
						onYes: () =>
							act( 'email', 'email', ( answer ) =>
								/* translators: %s: e-mail address */
								setSaid( { type: 'success', text: sprintf( __( 'E-mail sent to %s.', 'europarcel-com' ), answer.email ) } )
							),
						onNo: () => setAsking( '' ),
					},
					shipment.order && shipment.order.email && h( 'p', null, h( 'strong', null, shipment.order.email ) ),
					h( 'p', null, __( 'The customer gets the courier, the AWB number and the tracking link, with the look of your shop e-mails.', 'europarcel-com' ) )
				)
		);
	}

	function fact( name, value ) {
		return value ? h( 'div', null, h( 'dt', null, name ), h( 'dd', null, value ) ) : null;
	}

	/** The request had no answer: nobody pays again until it is clear what happened. */
	function Checking( { orderId, onDone } ) {
		const [ busy, setBusy ] = useState( false );
		const [ error, setError ] = useState( null );
		const [ asking, setAsking ] = useState( '' );
		const check = () => {
			setBusy( true );
			request( 'POST', 'orders/' + orderId + '/check' ).then( onDone, ( refused ) => {
				setBusy( false );
				setError( refused );
			} );
		};
		useEffect( () => {
			// The answer usually comes in the first minute
			const timer = setInterval( () => request( 'POST', 'orders/' + orderId + '/check' ).then( onDone, setError ), 20000 );
			return () => clearInterval( timer );
			// eslint-disable-next-line react-hooks/exhaustive-deps -- one clock for as long as the box checks.
		}, [ orderId ] );
		return h(
			Fragment,
			null,
			h(
				Message,
				{
					type: 'warning',
					title: __( 'We are checking if the AWB was made', 'europarcel-com' ),
					actions: h( Button, { variant: 'secondary', isBusy: busy, disabled: busy, onClick: check }, __( 'Check now', 'europarcel-com' ) ),
				},
				h( 'p', null, __( 'The answer from the courier did not come. Do not make another AWB: if this one was made, it appears here by itself. You can close the page.', 'europarcel-com' ) ),
				error && h( 'p', null, error.message )
			),
			app.canShip && h( 'div', { className: 'europarcel-links' }, h( Button, { variant: 'link', onClick: () => setAsking( 'link' ) }, __( 'I found its number on eawb.ro', 'europarcel-com' ) ), h( Button, { variant: 'link', onClick: () => setAsking( 'none' ) }, __( 'I looked on eawb.ro and it was not made', 'europarcel-com' ) ) ),
			asking === 'link' && h( LinkAwb, { orderId, onClose: () => setAsking( '' ), onDone } ),
			asking === 'none' &&
				h(
					Confirm,
					{
						title: __( 'Are you sure that it was not made?', 'europarcel-com' ),
						yes: __( 'It was not made', 'europarcel-com' ),
						danger: true,
						busy,
						onYes: () => {
							setBusy( true );
							request( 'POST', 'orders/' + orderId + '/not-made' )
								// It was made after all: the order shows it
								.catch( ( refused ) => {
									if ( refused.code !== 'adopted' ) {
										throw refused;
									}
									return request( 'POST', 'orders/' + orderId );
								} )
								.then( onDone, ( refused ) => {
									setBusy( false );
									setAsking( '' );
									setError( refused );
								} );
						},
						onNo: () => setAsking( '' ),
					},
					h( 'p', null, __( 'If it was made, a new AWB is paid a second time. Look for the customer name in your orders on eawb.ro first.', 'europarcel-com' ) )
				)
		);
	}

	/** Everything about sending one order. */
	function OrderBox( { orderId, start, onChange } ) {
		const [ view, setView ] = useState( start || null );
		const [ error, setError ] = useState( null );
		const [ busy, setBusy ] = useState( start ? '' : 'load' );
		const [ chosen, setChosen ] = useState( '' );
		const [ handover, setHandover ] = useState( '' );
		const [ dialog, setDialog ] = useState( '' );
		const [ another, setAnother ] = useState( false );
		const [ note, setNote ] = useState( null );
		const [ made, setMade ] = useState( [] );
		const turn = useRef( 0 );

		const show = ( next ) => {
			// An older answer that is still on its way would bring back how the order was
			turn.current++;
			setView( ( before ) => ( { ...next, account: next.account || ( before && before.account ) } ) );
			setBusy( '' );
			if ( onChange ) {
				onChange( next );
			}
		};
		const load = ( changes ) => {
			const mine = ++turn.current;
			setBusy( 'load' );
			setError( null );
			return request( 'POST', 'orders/' + orderId, changes ? { changes } : {} ).then(
				( next ) => mine === turn.current && show( next ),
				( refused ) => {
					if ( mine === turn.current ) {
						setError( refused );
						setBusy( '' );
					}
				}
			);
		};
		useEffect( () => {
			if ( ! start || ! start.quotes ) {
				load();
			}
			// eslint-disable-next-line react-hooks/exhaustive-deps -- read once for each order.
		}, [ orderId ] );
		useReturn( () => request( 'GET', 'account', { fresh: 1 } ).then( ( account ) => setView( ( before ) => before && { ...before, account } ), () => {} ) );

		if ( ! view ) {
			return error ? h( Message, { type: 'error', actions: h( Button, { variant: 'secondary', onClick: () => load() }, __( 'Try again', 'europarcel-com' ) ) }, error.message ) : h( Loading, null, __( 'Reading the prices...', 'europarcel-com' ) );
		}

		const { order, draft, shipments, quotes, account } = view;
		const save = ( changes ) => {
			turn.current++;
			setBusy( 'save' );
			setError( null );
			request( 'POST', 'orders/' + orderId + '/save', { changes } ).then(
				( next ) => {
					setDialog( '' );
					show( next );
				},
				( refused ) => {
					setError( refused );
					setBusy( '' );
				}
			);
		};
		const close = () => {
			setDialog( '' );
			setError( null );
		};
		const replaced = ( shipment, wallet ) => {
			if ( ! shipment ) {
				load();
				return;
			}
			const next = { ...view, shipments: shipments.map( ( item ) => ( item.id === shipment.id ? shipment : item ) ), account: wallet || account };
			setView( next );
			if ( onChange ) {
				onChange( next );
			}
			if ( shipment.step === 'cancelled' ) {
				// The order can get another AWB, so the prices are read again
				load();
			}
		};

		const active = shipments.filter( ( shipment ) => shipment.step !== 'cancelled' );
		const past = shipments.filter( ( shipment ) => shipment.step === 'cancelled' );
		// None of the AWBs brings the parcel to the customer, so the next one takes their place
		const replaces = active.length > 0 && active.every( ( shipment ) => [ 'cancel_asked', 'stopped' ].includes( shipment.step ) );
		const said = note && h( Message, { key: note.text, type: note.type, focus: note.focus }, note.text );
		const shown = h( Fragment, null, said, active.map( ( shipment ) => h( Shipment, { key: shipment.id, shipment, onChange: replaced, onSay: setNote, isNew: made.includes( shipment.id ) } ) ) );

		if ( view.checking ) {
			return h( Fragment, null, shown, h( Checking, { orderId, onDone: show } ) );
		}
		if ( active.length && ! another ) {
			return h(
				Fragment,
				null,
				shown,
				app.canShip &&
					h(
						Button,
						{ variant: 'link', className: 'europarcel-another', onClick: () => ( replaces ? setDialog( 'another' ) : begin() ) },
						replaces ? __( 'Make a new AWB', 'europarcel-com' ) : __( 'Send another parcel for this order', 'europarcel-com' )
					),
				dialog === 'another' &&
					h(
						Confirm,
						{ title: __( 'Is the parcel still with you?', 'europarcel-com' ), yes: __( 'Yes, make a new AWB', 'europarcel-com' ), onYes: begin, onNo: close },
						h( 'p', null, __( 'You pay for a new AWB now. The money for the old one comes back only if its cancellation is approved. Throw away the old label.', 'europarcel-com' ) )
					)
			);
		}

		function begin() {
			setDialog( '' );
			setAnother( true );
			if ( ! quotes ) {
				load();
			}
		}

		if ( ! order.needs_shipping && ! another ) {
			return h( 'p', { className: 'europarcel-muted' }, __( 'This order has nothing to send: the products are virtual or the customer picks them up.', 'europarcel-com' ) );
		}

		const wrong = problems( draft, view.quotes_error || error );
		const usual = handover || draft.handover;
		const offers = quotes ? quotes.offers : [];
		const fitting = offers.filter( ( offer ) => offer.handover === usual );
		const visible = fitting.length ? fitting : offers;
		const offer = visible.find( ( item ) => item.key === chosen ) || visible.find( ( item ) => quotes && item.key === quotes.recommended ) || visible[ 0 ];
		const incomplete = offer && offer.needs_customs && customsMissing( draft );
		const poor = offer && account && account.connected && account.balance + 0.004 < offer.price;
		const warnings = draft.issues.filter( ( issue ) => issue.level === 'warning' );
		const extras = optionsLine( draft );

		const create = () => {
			turn.current++;
			setBusy( 'create' );
			setError( null );
			setNote( null );
			const known = shipments.map( ( shipment ) => shipment.id );
			request( 'POST', 'orders/' + orderId + '/shipments', { offer: offer.key, price: offer.price, another, known } ).then(
				( next ) => {
					setMade( next.shipments.map( ( shipment ) => shipment.id ).filter( ( id ) => ! known.includes( id ) ) );
					setAnother( false );
					setChosen( '' );
					show( next );
				},
				( refused ) => {
					if ( refused.lost ) {
						// It may have been made: the order is read again before the button comes back
						setView( null );
						setAnother( false );
						setNote( { type: 'warning', text: __( 'The connection was lost after you pressed the button. This is how the order looks now.', 'europarcel-com' ) } );
						load();
						return;
					}
					setBusy( '' );
					if ( refused.code === 'adopted' ) {
						// The box changes to the AWB it already had, so the message stays above it
						setNote( { type: 'info', text: refused.message } );
					} else {
						setError( refused );
					}
					if ( [ 'adopted', 'checking', 'busy', 'has_awb', 'price_changed', 'no_offer', 'needs_fix' ].includes( refused.code ) ) {
						const mine = ++turn.current;
						request( 'POST', 'orders/' + orderId ).then( ( next ) => mine === turn.current && show( next ), () => {} );
					}
				}
			);
		};

		return h(
			Fragment,
			null,
			said,
			past.map( ( shipment ) => h( 'p', { key: shipment.id, className: 'europarcel-muted' }, sprintf( /* translators: %s: AWB number */ __( 'AWB %s was cancelled.', 'europarcel-com' ), shipment.awb || shipment.carrier_name ) ) ),
			view.queue && ! another && h( Message, view.queue.state === 'failed' ? { type: 'warning', title: __( 'The AWB was not made', 'europarcel-com' ) } : { type: 'info' }, view.queue.state === 'failed' ? view.queue.message : __( 'This order waits in line. Its AWB is made by itself in a few minutes.', 'europarcel-com' ) ),
			another && h( Message, { type: 'info', actions: h( Button, { variant: 'link', onClick: () => setAnother( false ) }, __( 'Back to the AWB made', 'europarcel-com' ) ) }, replaces ? __( 'You are making a new AWB in place of the old one. It is paid separately.', 'europarcel-com' ) : __( 'You are making one more AWB for this order. It is paid separately and starts without cash on delivery.', 'europarcel-com' ) ),
			! app.sameSite && h( Message, { type: 'warning', title: __( 'Copy of the shop', 'europarcel-com' ), actions: app.canManage && h( 'a', { href: app.settingsUrl }, __( 'Open the settings', 'europarcel-com' ) ) }, __( 'The shop has another address than the one where you turned AWBs on, so they are stopped here.', 'europarcel-com' ) ),
			/* translators: %s: status of the order */
			order.unpaid && h( Message, { type: 'warning' }, sprintf( __( 'This order is not paid yet (%s). Check the payment before you send the parcel.', 'europarcel-com' ), order.status_label ) ),
			h( Destination, { draft } ),
			! app.canShip
				? h(
						Fragment,
						null,
						h( 'div', { className: 'europarcel-part' }, h( 'h4', null, __( 'Parcel', 'europarcel-com' ) ), parcelsLine( draft ) ),
						draft.cod_amount > 0 && h( 'div', { className: 'europarcel-part europarcel-line' }, h( 'h4', null, __( 'Cash on delivery', 'europarcel-com' ) ), h( 'span', null, money( draft.cod_amount ) ) ),
						wrong.length > 0 && h( Message, { type: 'warning', title: __( 'To correct before the AWB', 'europarcel-com' ) }, h( 'ul', null, wrong.map( ( item ) => h( 'li', { key: item.field }, item.message ) ) ) ),
						h( 'p', { className: 'europarcel-muted' }, __( 'Your role can see and print AWBs, not make them. An administrator can change this in the eAWB settings.', 'europarcel-com' ) )
				  )
				: wrong.length > 0
				? h( Fix, { key: wrong.map( ( item ) => item.field ).join(), order, draft, items: wrong, busy: busy === 'save', error, onSave: save } )
				: h(
						Fragment,
						null,
						error && h( Message, { type: 'error' }, error.message ),
						view.quotes_error && h( Message, { type: 'error', actions: h( Button, { variant: 'secondary', onClick: () => load() }, __( 'Try again', 'europarcel-com' ) ) }, view.quotes_error.message ),
						quotes && h( Handover, { quotes, value: offer ? offer.handover : usual, onChange: ( value ) => { setHandover( value ); setChosen( '' ); } } ),
						offer && ! fitting.length && h( 'p', { className: 'europarcel-muted' }, usual === 'locker' ? __( 'This parcel cannot be left at your lockers, so the courier comes to you.', 'europarcel-com' ) : __( 'No courier comes to you for this parcel, so you take it to a locker.', 'europarcel-com' ) ),
						h(
							'div',
							{ className: 'europarcel-part europarcel-line' },
							h( 'div', null, h( 'h4', null, __( 'Parcel', 'europarcel-com' ) ), parcelsLine( draft ), extras && h( 'div', { className: 'europarcel-muted' }, extras ), warnings.map( ( issue ) => h( 'div', { key: issue.code, className: 'europarcel-warning' }, issue.message ) ) ),
							h( Button, { variant: 'link', onClick: () => setDialog( 'draft' ) }, __( 'Change', 'europarcel-com' ) )
						),
						draft.cod_amount > 0 && h( 'div', { className: 'europarcel-part europarcel-line' }, h( 'h4', null, __( 'Cash on delivery', 'europarcel-com' ) ), h( 'span', null, money( draft.cod_amount ) ) ),
						offer && h( 'div', { className: 'europarcel-part' }, h( 'h4', null, __( 'Courier', 'europarcel-com' ) ), h( Offers, { offers: visible, chosen: offer, onChange: setChosen } ) ),
						quotes && ! offer && h( Message, { type: 'warning' }, noOffer( quotes, draft ) ),
						incomplete && h( Message, { type: 'warning', actions: h( Button, { variant: 'secondary', onClick: () => setDialog( 'customs' ) }, __( 'Fill in the customs data', 'europarcel-com' ) ) }, __( 'This country needs a customs code and the origin of each product.', 'europarcel-com' ) ),
						offer &&
							h(
								Fragment,
								null,
								h(
									Button,
									{ variant: 'primary', className: 'europarcel-create', onClick: create, isBusy: busy === 'create', disabled: !! busy || incomplete || poor || ! app.sameSite, __next40pxDefaultSize: true },
									busy === 'create'
										? __( 'Making the AWB...', 'europarcel-com' )
										: /* translators: %s: price */
										  sprintf( __( 'Make the AWB · %s', 'europarcel-com' ), money( offer.price ) )
								),
								busy === 'create' ? h( 'p', { className: 'europarcel-muted europarcel-center' }, __( 'It can take up to a minute. You can leave the page, the AWB is still made.', 'europarcel-com' ) ) : h( Wallet, { account, price: offer.price } )
							)
				  ),
			busy === 'load' && h( Loading, null, __( 'Reading the prices...', 'europarcel-com' ) ),
			app.canShip &&
				h(
					'div',
					{ className: 'europarcel-links' },
					h( Button, { variant: 'link', onClick: () => setDialog( 'draft' ) }, __( 'More options', 'europarcel-com' ) ),
					! another && h( Button, { variant: 'link', onClick: () => setDialog( 'link' ) }, __( 'I already have an AWB', 'europarcel-com' ) )
				),
			( dialog === 'draft' || dialog === 'customs' ) && h( DraftForm, { order, draft, busy: busy === 'save', error, atCustoms: dialog === 'customs', onSave: save, onClose: close } ),
			dialog === 'link' && h( LinkAwb, { orderId, onClose: close, onDone: ( next ) => { close(); setNote( { type: 'success', focus: true, text: __( 'The AWB is linked. Check on its label that it is for this customer.', 'europarcel-com' ) } ); show( next ); } } )
		);
	}

	/** Why no courier is proposed. */
	function noOffer( quotes, draft ) {
		if ( quotes.missing_dropoff.length ) {
			/* translators: %s: courier names */
			return sprintf( __( 'Only from a locker: %s. Choose the lockers you use in the eAWB settings.', 'europarcel-com' ), quotes.missing_dropoff.map( ( item ) => item.carrier_name ).join( ', ' ) );
		}
		if ( draft.delivery.type === 'locker' && draft.delivery.locker ) {
			const carrier = carrierById[ draft.delivery.locker.carrier_id ];
			/* translators: %s: courier name */
			return sprintf( __( '%s does not take this parcel to the chosen locker. Check the weight and the size, or send it to the address.', 'europarcel-com' ), carrier ? carrier.name : '' );
		}
		return __( 'No courier takes this parcel to this address. Check the weight and the size.', 'europarcel-com' );
	}

	Object.assign( ui, { OrderBox, Shipment, DraftForm, Fix, Destination, LinkAwb, addressLine, weightLine, sizeLine, optionsLine, problems, offerName, lockerName, customsMissing, noOffer } );
	ui.mount( 'europarcel-order', ( { order } ) => h( OrderBox, { orderId: Number( order ) } ) );
} )( window.wp );
