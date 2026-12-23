/**
 * An order to ship and an AWB made: address, courier, price, label, tracking, cancellation
 *
 * The same parts are used in the box of an order and on the eAWB page.
 *
 * @package Europarcel
 */
( function ( wp ) {
	'use strict';

	const ui = window.europarcelUi;
	const { app, h, Fragment, useState, useEffect, useRef, request, money, plain, day, carrierById, useReturn, useFocus } = ui;
	const { Icon, Logo, Shield, Btn, Act, Bone, Message, Loading, NewTab, Copy, Segments, Choice, Tick, Pick, Text, NumberField, TownField, CountyField, LockerField, Dialog, Confirm, State } = ui;
	const { __, _n, sprintf } = wp.i18n;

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

	/** Street and number, or what stands for them abroad. */
	function streetLine( address ) {
		if ( address.address_text ) {
			return address.address_text;
		}
		return [ [ address.street_name, address.street_number === NO_NUMBER ? '' : address.street_number ].filter( Boolean ).join( ' ' ), address.street_details ].filter( Boolean ).join( ', ' );
	}

	/** Town, with its county or country. */
	function townLine( address ) {
		if ( address.country_code !== 'RO' ) {
			return [ address.postal_code, address.locality_name, countryName( address.country_code ) ].filter( Boolean ).join( ', ' );
		}
		return [ address.locality_name, address.county_name && address.county_name !== address.locality_name ? address.county_name : '' ].filter( Boolean ).join( ', ' );
	}

	/** Address on one line. */
	function addressLine( address ) {
		return [ streetLine( address ), townLine( address ) ].filter( Boolean ).join( ', ' );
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
						h( 'div', { className: 'ea-fields ea-fields--street' }, h( Text, { label: __( 'Street', 'europarcel-com' ), value: address.street_name, onChange: ( street_name ) => setAddress( { street_name } ) } ), h( Text, { label: __( 'Number', 'europarcel-com' ), value: address.street_number === NO_NUMBER ? '' : address.street_number, onChange: ( street_number ) => setAddress( { street_number } ) } ) ),
						h( Act, { onClick: () => setAddress( { street_number: NO_NUMBER } ) }, address.street_number === NO_NUMBER ? __( 'Marked: the street has no numbers', 'europarcel-com' ) : __( 'The street has no numbers', 'europarcel-com' ) )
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
				className: 'ea-fix',
				onSubmit: ( event ) => {
					event.preventDefault();
					// Money left at 0 is an answer too
					const amounts = Object.fromEntries( [ 'cod_amount', 'insurance_amount' ].filter( wrong ).map( ( name ) => [ name, draft[ name ] || 0 ] ) );
					onSave( { ...amounts, ...changes } );
				},
			},
			h( 'h3', null, h( Icon, { name: 'octagon-alert' } ), __( 'To correct before the AWB', 'europarcel-com' ) ),
			order.written && h( 'p', { className: 'ea-sub' }, __( 'The customer wrote:', 'europarcel-com' ), ' ', h( 'q', null, order.written ) ),
			items.map( ( item ) => h( 'div', { key: item.field, className: 'ea-fix__item' }, h( 'p', { className: 'ea-fix__problem' }, item.message ), field( item.field ) ) ),
			error && ! Object.keys( error.fields ).some( ( name ) => API_FIELDS[ name ] ) && h( Message, { type: 'error' }, error.message ),
			h(
				'div',
				{ className: 'ea-acts' },
				h( Btn, { type: 'submit', kind: 'main', busy, disabled: ! ( Object.keys( changes ).length || wrong( 'cod_amount' ) || wrong( 'insurance_amount' ) )}, app.canShip ? __( 'Save and see the price', 'europarcel-com' ) : __( 'Save', 'europarcel-com' ) ),
				draft.address.phone && h( Btn, { href: 'tel:' + draft.address.phone, icon: 'phone' }, __( 'Call the customer', 'europarcel-com' ) )
			)
		);
	}

	/** Locker for the buyer: first the network, then the locker. */
	function PickLocker( { county, locker, onChange } ) {
		const networks = app.carriers.filter( ( carrier ) => carrier.locker );
		const [ carrier, setCarrier ] = useState( String( locker.carrier_id || networks[ 0 ].id ) );
		return h(
			'div',
			{ className: 'ea-fields' },
			h( Pick, { label: __( 'Locker network', 'europarcel-com' ), value: carrier, options: networks.map( ( item ) => ( { value: String( item.id ), label: item.locker } ) ), onChange: setCarrier } ),
			h( LockerField, { key: carrier, carrier: Number( carrier ), county, value: locker.id, onChange: ( picked ) => onChange( { id: picked.id, carrier_id: Number( carrier ), name: picked.name, address: [ picked.address, picked.locality ].filter( Boolean ).join( ', ' ) } ) } )
		);
	}

	/** The part of the shipment that is changed: address, parcel, money or customs. */
	function DraftForm( { part, order, draft, busy, error, onSave, onClose } ) {
		const [ changes, setChanges ] = useState( {} );
		const [ asked, setAsked ] = useState( 0 );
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
		const titles = {
			address: __( 'Where the parcel goes', 'europarcel-com' ),
			parcel: __( 'What you send', 'europarcel-com' ),
			money: __( 'Cash on delivery', 'europarcel-com' ),
			insurance: __( 'Insurance', 'europarcel-com' ),
			customs: __( 'Customs', 'europarcel-com' ),
		};
		const parts = {
			address: () =>
				h(
					Fragment,
					null,
					order.written && h( 'p', { className: 'ea-sub' }, __( 'The customer wrote:', 'europarcel-com' ), ' ', h( 'q', null, order.written ) ),
					domestic && h( Segments, { label: __( 'Where the customer gets it', 'europarcel-com' ), value: now.delivery.type, onChange: ( type ) => set( { delivery: { type, locker: type === 'locker' ? now.delivery.locker || draft.delivery.locker || null : null } } ), options: [ { value: 'door', icon: 'house', label: __( 'At the address', 'europarcel-com' ) }, { value: 'locker', icon: 'package-open', label: __( 'From a locker', 'europarcel-com' ) } ] } ),
					isLocker && now.delivery.locker && h( 'p', null, h( 'b', null, lockerName( now.delivery.locker ) ), now.delivery.locker.address && ', ' + now.delivery.locker.address ),
					isLocker && h( PickLocker, { county: address.county_code, locker: now.delivery.locker || {}, onChange: ( locker ) => set( { delivery: { type: 'locker', locker } } ) } ),
					h( 'div', { className: 'ea-fields' }, text( 'contact', __( 'Name and surname', 'europarcel-com' ) ), text( 'phone', __( 'Phone', 'europarcel-com' ), { type: 'tel' } ), text( 'email', __( 'E-mail', 'europarcel-com' ), { type: 'email' } ), text( 'company', __( 'Company (if any)', 'europarcel-com' ) ) ),
					domestic
						? h(
								Fragment,
								null,
								h(
									'div',
									{ className: 'ea-fields' },
									h( CountyField, { value: address.county_code, onChange: ( county_code ) => setAddress( { county_code, locality_id: 0, locality_name: '' } ) } ),
									address.locality_id || ! address.locality_name || moved
										? h( TownField, { county: address.county_code, id: address.locality_id, onChange: setAddress } )
										: h( 'div', { className: 'ea-field' }, h( 'span', { className: 'ea-label' }, __( 'Town', 'europarcel-com' ) ), h( 'span', { className: 'ea-asis' }, address.locality_name, h( Act, { onClick: () => setAddress( { locality_id: 0, locality_name: '' } ) }, __( 'Change', 'europarcel-com' ) ) ) )
								),
								h( 'div', { className: 'ea-fields ea-fields--street' }, text( 'street_name', __( 'Street', 'europarcel-com' ) ), text( 'street_number', __( 'Number', 'europarcel-com' ), { placeholder: address.street_number === NO_NUMBER ? __( 'no number', 'europarcel-com' ) : '' } ) ),
								text( 'street_details', __( 'Building, entrance, flat', 'europarcel-com' ), { maxLength: 60 } )
						  )
						: h( 'div', { className: 'ea-fields' }, text( 'address_text', __( 'Street and number', 'europarcel-com' ), { maxLength: 100 } ), text( 'postal_code', __( 'Postal code', 'europarcel-com' ) ), text( 'locality_name', __( 'Town', 'europarcel-com' ) ), text( 'county_name', __( 'Region', 'europarcel-com' ) ) )
				),
			parcel: () =>
				h(
					Fragment,
					null,
					h( Segments, { label: __( 'What you send', 'europarcel-com' ), value: now.kind, onChange: ( kind ) => set( { kind } ), options: [ { value: 'parcel', icon: 'package', label: __( 'Parcel', 'europarcel-com' ) }, { value: 'envelope', icon: 'mail', label: __( 'Envelope', 'europarcel-com' ), help: __( 'documents, up to 0.5 kg', 'europarcel-com' ) } ] } ),
					now.kind === 'parcel' &&
						parcels.map( ( parcel, place ) =>
							h(
								'div',
								{ key: place, className: 'ea-parcelrow' },
								parcels.length > 1 && h( 'div', { className: 'ea-parcelrow__head' }, h( 'b', null, /* translators: %d: place of the parcel */ sprintf( __( 'Parcel %d', 'europarcel-com' ), place + 1 ) ), h( Act, { danger: true, onClick: () => set( { parcels: parcels.filter( ( item, i ) => i !== place ) } ) }, __( 'Remove', 'europarcel-com' ) ) ),
								h(
									'div',
									{ className: 'ea-fields ea-fields--four' },
									h( NumberField, { label: __( 'Weight', 'europarcel-com' ), unit: 'kg', value: parcel.weight, onChange: ( weight ) => setParcel( place, { weight } ) } ),
									h( NumberField, { label: __( 'Length', 'europarcel-com' ), unit: 'cm', value: parcel.length, onChange: ( length ) => setParcel( place, { length } ) } ),
									h( NumberField, { label: __( 'Width', 'europarcel-com' ), unit: 'cm', value: parcel.width, onChange: ( width ) => setParcel( place, { width } ) } ),
									h( NumberField, { label: __( 'Height', 'europarcel-com' ), unit: 'cm', value: parcel.height, onChange: ( height ) => setParcel( place, { height } ) } )
								)
							)
						),
					unmeasured && asked > 0 && h( Message, { key: asked, type: 'error', focus: true }, __( 'Fill in the weight and the size of each parcel. The price depends on them.', 'europarcel-com' ) ),
					now.kind === 'parcel' && parcels.length < 20 && h( Btn, { size: 'small', icon: 'plus', onClick: () => set( { parcels: parcels.concat( [ { ...app.box } ] ) } ) }, __( 'Add another parcel', 'europarcel-com' ) ),
					h( Text, { label: __( 'What is in the parcel', 'europarcel-com' ), help: __( 'It is written on the label.', 'europarcel-com' ), value: now.content, maxLength: 100, onChange: ( content ) => set( { content } ) } )
				),
			money: () => h( NumberField, { label: __( 'The courier takes from the customer', 'europarcel-com' ), unit: 'lei', value: now.cod_amount, onChange: ( cod_amount ) => set( { cod_amount } ), help: domestic ? __( 'eAWB sends it to your IBAN after the delivery. Left empty, nothing is collected.', 'europarcel-com' ) : __( 'Only inside Romania.', 'europarcel-com' ) } ),
			insurance: () => h( NumberField, { label: __( 'Insured value', 'europarcel-com' ), unit: 'lei', value: now.insurance_amount || ( changes.insurance_amount === undefined ? order.total_ron : 0 ), onChange: ( insurance_amount ) => set( { insurance_amount } ), help: __( 'Usually the value of the products. Left empty, there is no extra insurance.', 'europarcel-com' ) } ),
			customs: () => h( Customs, { articles: now.articles, onChange: ( articles ) => set( { articles } ) } ),
		};
		return h(
			Dialog,
			{
				title: titles[ part ],
				/* translators: %s: order number */
				sub: sprintf( __( 'Order %s', 'europarcel-com' ), '#' + order.number ),
				look: part === 'money' || part === 'insurance' ? 'small' : 'usual',
				// What was typed is lost only by pressing the button that says so
				locked: changed || busy,
				onClose,
			},
			h(
				'form',
				{
					className: 'ea-form',
					onSubmit: ( event ) => {
						event.preventDefault();
						if ( part === 'parcel' && unmeasured ) {
							setAsked( asked + 1 );
						} else if ( changed ) {
							onSave( changes );
						} else if ( part === 'insurance' && ! draft.insurance_amount ) {
							onSave( { insurance_amount: order.total_ron } );
						} else {
							onClose();
						}
					},
				},
				parts[ part ](),
				error && h( Message, { type: 'error' }, error.message ),
				h( 'div', { className: 'ea-foot' }, h( Btn, { onClick: onClose, disabled: busy }, changed ? __( 'Close without saving', 'europarcel-com' ) : __( 'Close', 'europarcel-com' ) ), h( Btn, { type: 'submit', kind: 'main', busy }, __( 'Save and see the price', 'europarcel-com' ) ) )
			)
		);
	}

	/** Lines of the customs declaration, for countries outside the European Union. */
	function Customs( { articles, onChange } ) {
		const set = ( place, added ) => onChange( articles.map( ( article, i ) => ( i === place ? { ...article, ...added } : article ) ) );
		return h(
			Fragment,
			null,
			h( 'p', { className: 'ea-sub' }, __( 'Needed only outside the European Union. The names come from your products: translate them into English. The codes are kept on the product, so you write them once.', 'europarcel-com' ) ),
			articles.map( ( article, place ) => {
				const missing = articleMissing( article );
				return h(
					'div',
					{ key: place, className: 'ea-article' },
					h(
						'div',
						{ className: 'ea-fields ea-fields--customs' },
						h( Text, { label: __( 'Product, in English', 'europarcel-com' ), value: article.description, maxLength: 105, onChange: ( description ) => set( place, { description } ) } ),
						h( Text, { label: __( 'Customs code (HS)', 'europarcel-com' ), value: article.hs_code, inputMode: 'numeric', help: __( '6, 8 or 10 digits', 'europarcel-com' ), onChange: ( code ) => set( place, { hs_code: code.replace( /\D/g, '' ) } ) } ),
						h( Pick, { label: __( 'Made in', 'europarcel-com' ), value: article.origin, options: [ { value: '', label: __( 'Choose', 'europarcel-com' ) } ].concat( app.countries ), onChange: ( origin ) => set( place, { origin } ) } ),
						h( NumberField, { label: __( 'Value of one piece', 'europarcel-com' ), unit: article.currency, value: article.unit_value, onChange: ( unit_value ) => set( place, { unit_value } ) } )
					),
					/* translators: %s: list of what is missing */
					missing.length > 0 && h( 'p', { className: 'ea-warn' }, sprintf( __( 'Still needed: %s.', 'europarcel-com' ), missing.join( ', ' ) ) )
				);
			} )
		);
	}

	function offerName( offer ) {
		return offer.option_name && offer.option_name.indexOf( offer.carrier_name ) === 0 ? offer.option_name : [ offer.carrier_name, offer.option_name ].filter( Boolean ).join( ' ' );
	}

	/** How many couriers are shown before the others are asked for. */
	const FIRST_OFFERS = 3;

	/** Why an offer is the one proposed. */
	function tagOf( offer, offers ) {
		if ( app.preferred && offer.carrier_id === app.preferred ) {
			return __( 'Your usual one', 'europarcel-com' );
		}
		return offers.length > 1 && offers.every( ( other ) => offer.price <= other.price ) ? __( 'Cheapest', 'europarcel-com' ) : '';
	}

	/** Couriers with their prices; the chosen one is always among those shown. */
	function Offers( { offers, chosen, onChange } ) {
		const [ all, setAll ] = useState( false );
		const place = useRef( null );
		useEffect( () => {
			if ( all && place.current ) {
				// The button is gone, so the keyboard goes on from the couriers
				place.current.querySelector( 'input:checked' ).focus( { preventScroll: true } );
			}
		}, [ all ] );
		let shown = offers;
		if ( ! all && offers.length > FIRST_OFFERS ) {
			shown = offers.slice( 0, FIRST_OFFERS );
			if ( ! shown.includes( chosen ) ) {
				shown = shown.slice( 0, -1 ).concat( [ chosen ] );
			}
		}
		return h(
			'div',
			{ className: 'ea-offers', ref: place },
			h( Choice, {
				label: __( 'Courier', 'europarcel-com' ),
				hideLabel: true,
				value: chosen.key,
				onChange,
				options: shown.map( ( offer ) => ( {
					value: offer.key,
					label: offerName( offer ),
					logo: offer.carrier_id,
					tag: tagOf( offer, offers ),
					aside: h( Fragment, null, h( 'b', null, money( offer.price ) ), offer.price > chosen.price && h( 'small', null, '+' + money( offer.price - chosen.price ) ) ),
				} ) ),
			} ),
			offers.length > shown.length && h( Act, { className: 'ea-more', 'aria-expanded': false, onClick: () => setAll( true ) }, /* translators: %d: number of offers */ sprintf( __( 'See all %d offers', 'europarcel-com' ), offers.length ), h( Icon, { name: 'chevron-down', size: 18 } ) )
		);
	}

	/** How the parcel leaves the shop. */
	function Handover( { quotes, value, onChange } ) {
		const cheapest = ( handover ) => quotes.offers.filter( ( offer ) => offer.handover === handover ).reduce( ( least, offer ) => ( least === null || offer.price < least ? offer.price : least ), null );
		const door = cheapest( 'door' );
		const locker = cheapest( 'locker' );
		if ( locker === null && ! quotes.missing_dropoff.length ) {
			return null;
		}
		/* translators: %s: price */
		const from = ( price ) => ( price === null ? '' : sprintf( __( 'from %s', 'europarcel-com' ), money( price ) ) );
		if ( locker === null ) {
			// Nothing to choose between yet, only the way to get the second possibility
			return app.canManage ? h( Act, { href: app.settingsUrl + '#handover' }, h( Icon, { name: 'package-open', size: 18 } ), __( 'Do you take parcels to a locker? Choose which one', 'europarcel-com' ) ) : null;
		}
		return h(
			'section',
			{ className: 'ea-sec' },
			h( 'h3', null, __( 'How does the parcel leave you?', 'europarcel-com' ) ),
			h( Segments, {
				label: __( 'How does the parcel leave you?', 'europarcel-com' ),
				value,
				onChange,
				options: [
					{ value: 'door', icon: 'truck', label: __( 'The courier comes to me', 'europarcel-com' ), help: from( door ), disabled: door === null },
					{ value: 'locker', icon: 'package-open', label: __( 'I take it to a locker', 'europarcel-com' ), help: from( locker ) },
				],
			} )
		);
	}

	/** Things that can be added to the delivery. */
	const EXTRAS = [
		{ name: 'open_package', label: __( 'The customer may open the parcel before paying', 'europarcel-com' ), doorOnly: true },
		{ name: 'sms_recipient', label: __( 'SMS to the customer when the courier takes the parcel', 'europarcel-com' ), free: true },
		{ name: 'insurance_amount', label: __( 'Extra insurance', 'europarcel-com' ) },
		{ name: 'return_documents', label: __( 'Signed documents come back to you', 'europarcel-com' ), doorOnly: true },
	];

	/**
	 * What can be added, each with what it costs with the chosen courier
	 *
	 * The API gives only the total, so the price of one of them is the difference between the total with it and without it.
	 */
	function Extras( { orderId, order, draft, offer, busy, onSave, onOpen } ) {
		const [ prices, setPrices ] = useState( null );
		const stamp = JSON.stringify( [ orderId, { ...draft, issues: 0 } ] );
		useEffect( () => {
			let here = true;
			setPrices( null );
			request( 'POST', 'orders/' + orderId + '/extras' ).then( ( answer ) => here && setPrices( answer ), () => here && setPrices( {} ) );
			return () => {
				here = false;
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps -- the stamp changes with everything that changes a price.
		}, [ stamp ] );
		const shown = EXTRAS.filter( ( extra ) => ! extra.doorOnly || draft.delivery.type === 'door' );
		return h(
			'section',
			{ className: 'ea-sec' },
			h( 'h3', null, __( 'Extra options', 'europarcel-com' ) ),
			h(
				'ul',
				{ className: 'ea-extras' },
				shown.map( ( extra ) => {
					const on = extra.name === 'insurance_amount' ? draft.insurance_amount > 0 : !! draft[ extra.name ];
					const other = prices && prices[ extra.name ];
					const without = other && other[ offer.key ] === undefined;
					const price = other && ! without ? Math.abs( offer.price - other[ offer.key ] ) : null;
					let cost = '';
					if ( extra.free ) {
						cost = __( 'free', 'europarcel-com' );
					} else if ( ! prices ) {
						cost = h( Bone, { width: 56 } );
					} else if ( without && ! on ) {
						/* translators: %s: courier name */
						cost = sprintf( __( 'not with %s', 'europarcel-com' ), offer.carrier_name );
					} else if ( price !== null ) {
						cost = price < 0.005 ? __( 'no extra cost', 'europarcel-com' ) : '+' + money( price );
					}
					const pick = ( value ) => ( extra.name === 'insurance_amount' ? onSave( { insurance_amount: value ? order.total_ron : 0 } ) : onSave( { [ extra.name ]: value } ) );
					return h(
						'li',
						{ key: extra.name },
						h( 'label', null, h( Tick, { label: extra.label, checked: on, disabled: busy || ( without && ! on ), onChange: pick } ), h( 'span', null, extra.label, extra.name === 'insurance_amount' && on && h( Fragment, null, ' ', /* translators: %s: amount */ sprintf( __( 'for %s', 'europarcel-com' ), money( draft.insurance_amount ) ) ) ) ),
						extra.name === 'open_package' && ! on && app.promisesOpen && h( 'span', { className: 'ea-warn' }, __( 'Your shop promises it before the order.', 'europarcel-com' ) ),
						extra.name === 'insurance_amount' && on && h( Act, { onClick: () => onOpen( 'insurance' ) }, __( 'Change', 'europarcel-com' ) ),
						h( 'span', { className: 'ea-extras__cost' }, cost )
					);
				} )
			)
		);
	}

	/** Money that misses from the wallet, next to the button that cannot pay. */
	function Poor( { account, price } ) {
		return h(
			Message,
			{ type: 'warning', title: /* translators: 1: balance, 2: missing amount */ sprintf( __( 'You have %1$s in the wallet. You need %2$s more.', 'europarcel-com' ), money( account.balance ), money( price - account.balance ) ), actions: h( NewTab, { href: app.walletUrl, kind: 'main', size: 'small' }, __( 'Add money on eawb.ro', 'europarcel-com' ) ) },
			__( 'The least you can add is 25 lei. No money was taken.', 'europarcel-com' )
		);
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
			Dialog,
			{ title: __( 'AWB already made on eawb.ro', 'europarcel-com' ), look: 'small', onClose, locked: busy },
			h(
				'form',
				{ className: 'ea-form', onSubmit: send },
				h( 'p', null, __( 'Write its number. The order then shows the label and the tracking, and nothing is paid again.', 'europarcel-com' ) ),
				h( Text, { label: __( 'AWB number', 'europarcel-com' ), value: awb, onChange: setAwb, autoFocus: true, autoComplete: 'off' } ),
				error && h( Message, { type: 'error' }, error.message ),
				h( 'div', { className: 'ea-foot' }, h( Btn, { onClick: onClose }, __( 'Close', 'europarcel-com' ) ), h( Btn, { type: 'submit', kind: 'main', busy, disabled: ! awb.trim() }, __( 'Link the AWB', 'europarcel-com' ) ) )
			)
		);
	}

	/** Phone the way WhatsApp takes it. */
	function forWhatsApp( phone ) {
		const digits = phone.replace( /\D/g, '' ).replace( /^00/, '' );
		return digits.indexOf( '0' ) === 0 ? '4' + digits : digits;
	}

	/** Message to the customer about a parcel, sent from the phone or the mail of the shop owner. */
	function Write( { shipment, onClose } ) {
		const { order } = shipment;
		const first = order.first_name || order.customer;
		const texts = {
			/* translators: 1: first name of the customer, 2: shop name, 3: locker name, 4: AWB number, 5: tracking address */
			locker: __( 'Hello, %1$s! Your parcel from %2$s is waiting for you: %3$s. The AWB is %4$s. The code to open it comes by SMS from the courier. You can follow it here: %5$s', 'europarcel-com' ),
			/* translators: 1: first name of the customer, 2: shop name, 3: not used, 4: AWB number, 5: tracking address */
			problem: __( 'Hello, %1$s! The courier could not deliver your parcel from %2$s (AWB %4$s). When and where can it reach you? You can follow it here: %5$s', 'europarcel-com' ),
			/* translators: 1: first name of the customer, 2: shop name, 3: not used, 4: AWB number, 5: tracking address */
			other: __( 'Hello, %1$s! This is about your parcel from %2$s, AWB %4$s. You can follow it here: %5$s', 'europarcel-com' ),
		};
		const [ text, setText ] = useState( sprintf( texts[ shipment.step ] || texts.other, first, app.shopName, shipment.locker || __( 'at the locker', 'europarcel-com' ), shipment.awb, shipment.customer_url ) );
		const encoded = encodeURIComponent( text );
		return h(
			Dialog,
			{ title: /* translators: %s: customer name */ sprintf( __( 'Write to %s', 'europarcel-com' ), order.customer ), sub: [ order.phone, order.email ].filter( Boolean ).join( ' · ' ), look: 'small', onClose },
			h( 'div', { className: 'ea-form' },
				h( 'div', { className: 'ea-field' }, h( 'label', { className: 'ea-label', htmlFor: 'ea-write' }, __( 'Message', 'europarcel-com' ) ), h( 'textarea', { id: 'ea-write', rows: 6, value: text, onChange: ( event ) => setText( event.target.value ) } ) ),
				h( 'p', { className: 'ea-sub' }, __( 'It is sent from your phone or your mail, not by the shop.', 'europarcel-com' ) ),
				h( 'div', { className: 'ea-acts' }, order.phone && h( Btn, { kind: 'main', icon: 'message-square', href: 'https://wa.me/' + forWhatsApp( order.phone ) + '?text=' + encoded, tab: true }, 'WhatsApp' ), order.phone && h( Btn, { icon: 'phone', href: 'sms:' + order.phone + '?&body=' + encoded }, 'SMS' ), order.email && h( Btn, { icon: 'mail', href: 'mailto:' + order.email + '?subject=' + encodeURIComponent( /* translators: %s: order number */ sprintf( __( 'Your order %s', 'europarcel-com' ), order.number ) ) + '&body=' + encoded }, __( 'E-mail', 'europarcel-com' ) ) )
			)
		);
	}

	/** What happened with the parcel, newest first. */
	function Road( { shipment } ) {
		const made = { at: shipment.created_at, text: shipment.source === 'eawb' ? __( 'AWB made on eawb.ro', 'europarcel-com' ) : shipment.made_by && ! shipment.awb ? /* translators: %s: name of a colleague */ sprintf( __( 'AWB asked for by %s', 'europarcel-com' ), shipment.made_by ) : shipment.made_by ? /* translators: %s: name of a colleague */ sprintf( __( 'AWB made by %s', 'europarcel-com' ), shipment.made_by ) : __( 'AWB made', 'europarcel-com' ), place: '' };
		return h( 'ol', { className: 'ea-road' }, shipment.history.concat( [ made ] ).map( ( event, i ) => h( 'li', { key: i }, h( 'b', null, event.text ), h( 'span', { className: 'ea-sub' }, [ event.at, event.place ].filter( Boolean ).join( ' · ' ) ) ) ) );
	}

	/** An AWB with what can be done with it. look: 'side' in the window of the list, where its title is already above. */
	function Shipment( { shipment, onChange, isNew, onSay, look } ) {
		const head = useRef( null );
		const [ asking, setAsking ] = useState( '' );
		const [ busy, setBusy ] = useState( '' );
		const [ own, setOwn ] = useState( null );
		// The order box keeps the message itself, because a cancelled AWB leaves it
		const said = onSay ? null : own;
		const setSaid = onSay || setOwn;
		const [ open, setOpen ] = useState( look === 'side' );
		useEffect( () => {
			if ( isNew && head.current ) {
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
					const isElsewhere = error.code === 'busy';
					if ( name === 'cancel' && ( error.lost || error.code === 'no_answer' || isElsewhere ) ) {
						// It may have been cancelled: the AWB itself tells, before the button comes back
						const look = () =>
							request( 'POST', 'shipments/' + shipment.id + '/refresh' ).then(
								( answer ) => {
									setBusy( '' );
									setAsking( '' );
									setSaid( answer.shipment.step === 'cancelled' ? cancelledNow( shipment.price ) : { type: 'warning', text: __( 'The answer about the cancellation did not come. This is how the AWB looks now.', 'europarcel-com' ) } );
									onChange( answer.shipment );
								},
								() => {
									setBusy( '' );
									setAsking( '' );
									setSaid( { type: 'warning', text: __( 'We do not know yet if it was cancelled. Press Update in a minute.', 'europarcel-com' ) } );
								}
							);
						// Another tab asks for it at this moment
						setTimeout( look, isElsewhere ? 4000 : 0 );
						return;
					}
					setBusy( '' );
					setAsking( '' );
					setSaid( { type: 'error', text: error.message } );
				}
			);
		};
		const cancelledNow = ( price ) => ( {
			type: 'success',
			// The button that cancels is gone now
			focus: true,
			/* translators: %s: amount */
			text: price ? sprintf( __( 'Cancelled. %s are back in your eAWB wallet.', 'europarcel-com' ), money( price ) ) : __( 'Cancelled.', 'europarcel-com' ),
		} );
		const cancel = () =>
			act( 'cancel', 'cancel', ( answer ) => {
				setSaid( answer.result === 'cancelled' ? cancelledNow( answer.price ) : null );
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
		const { step } = shipment;
		const cancelled = step === 'cancelled';
		const reachable = shipment.order && ( shipment.order.phone || shipment.order.email );
		const canCancel = shipment.can_cancel && app.canShip && step !== 'cancel_asked';
		// Right after it was made: the number and the label are all that matters
		const isDone = isNew && look !== 'side' && step === 'created' && !! shipment.awb;
		// A parcel that was refused or that comes back has nothing left to arrange by phone
		const callable = step === 'problem' && shipment.order && shipment.order.phone && ! shipment.comes_back;
		const buttons = [];
		if ( step === 'pending' && shipment.can_retry && app.canShip ) {
			buttons.push( h( Btn, { key: 'retry', kind: 'main', icon: 'refresh-cw', busy: busy === 'retry', disabled: !! busy, onClick: () => act( 'retry', 'retry', ( answer ) => onChange( answer.shipment ) ) }, __( 'Ask for the number again', 'europarcel-com' ) ) );
		}
		if ( step === 'pending' && canCancel ) {
			buttons.push( h( Btn, { key: 'give-up', icon: 'wallet', disabled: !! busy, onClick: () => setAsking( 'cancel' ) }, __( 'Cancel it and get the money back', 'europarcel-com' ) ) );
		}
		if ( step === 'stopped' && canCancel ) {
			buttons.push( h( Btn, { key: 'back', kind: 'main', icon: 'wallet', disabled: !! busy, onClick: () => setAsking( 'cancel' ) }, __( 'Cancel it and get the money back', 'europarcel-com' ) ) );
		}
		if ( step === 'created' && shipment.can_print && ! isDone ) {
			buttons.push( h( Btn, { key: 'print', kind: 'main', icon: 'printer', href: shipment.label_url, tab: true }, __( 'Print the label', 'europarcel-com' ) ) );
		}
		if ( callable ) {
			buttons.push( h( Btn, { key: 'call', kind: 'main', icon: 'phone', href: 'tel:' + shipment.order.phone }, __( 'Call the customer', 'europarcel-com' ) ) );
		}
		if ( reachable && [ 'locker', 'problem', 'returned' ].includes( step ) ) {
			buttons.push( h( Btn, { key: 'write', kind: callable ? 'plain' : 'main', icon: 'message-square', onClick: () => setAsking( 'write' ) }, callable ? __( 'Write', 'europarcel-com' ) : __( 'Write to the customer', 'europarcel-com' ) ) );
		}
		if ( shipment.track_url && ! cancelled && step !== 'pending' ) {
			buttons.push( h( Btn, { key: 'track', icon: 'map-pin', href: shipment.customer_url || shipment.track_url, tab: true }, __( 'Track', 'europarcel-com' ) ) );
		}
		return h(
			'div',
			{ className: 'ea-shipment' + ( cancelled ? ' is-cancelled' : '' ) },
			isDone &&
				h(
					'div',
					{ className: 'ea-done', ref: head, tabIndex: -1 },
					h( Shield, { draws: true } ),
					h( 'h3', null, __( 'The AWB is ready', 'europarcel-com' ) ),
					h( 'p', { className: 'ea-done__awb' }, h( 'span', null, shipment.carrier_name ), h( 'b', null, shipment.awb ), h( Copy, { text: shipment.awb, label: __( 'Copy the AWB', 'europarcel-com' ) } ) ),
					shipment.can_print && h( Btn, { size: 'big', icon: 'printer', href: shipment.label_url, tab: true }, __( 'Print the label', 'europarcel-com' ) )
				),
			look !== 'side' &&
				! isDone &&
				h(
					'div',
					{ className: 'ea-shipment__head', ref: head, tabIndex: -1 },
					h( 'div', { className: 'ea-shipment__awb' }, h( Logo, { carrier: shipment.carrier_id } ), h( 'b', null, shipment.awb || shipment.carrier_name ), shipment.awb && ! cancelled && h( Copy, { text: shipment.awb, label: __( 'Copy the AWB', 'europarcel-com' ) } ) ),
					h( 'div', { className: 'ea-shipment__state' }, h( State, { step, label: shipment.label } ), /* translators: %s: amount */ shipment.price > 0 && ! cancelled && app.canShip && h( 'span', { className: 'ea-sub' }, sprintf( __( 'paid %s', 'europarcel-com' ), money( shipment.price ) ) ) )
				),
			step === 'pending' && h( Message, { type: 'warning' }, shipment.can_retry && app.canShip ? __( 'The AWB is paid, but it has no number yet. Do not make another one: ask for the number again, or cancel it and get the money back.', 'europarcel-com' ) : __( 'The AWB is paid, but it has no number yet. Do not make another one: the eAWB team asks the courier for the number, and it appears here.', 'europarcel-com' ) ),
			step === 'cancel_asked' && h( Message, { type: 'warning' }, __( 'The cancellation was asked for. The money is not back yet. Do not give the parcel to the courier.', 'europarcel-com' ) ),
			shipment.order_changed && h( Message, { type: 'warning' }, __( 'The order was changed after this AWB was made. The label keeps the old data.', 'europarcel-com' ) ),
			said && h( Message, { key: said.text, type: said.type, focus: said.focus }, said.text ),
			! cancelled && buttons.length > 0 && h( 'div', { className: 'ea-acts ea-acts--even' }, buttons ),
			shipment.next.length > 0 && h( 'div', { className: 'ea-next' }, h( 'h3', null, __( 'What to do now', 'europarcel-com' ) ), h( 'ol', null, shipment.next.map( ( text, i ) => h( 'li', { key: i }, text ) ) ) ),
			look !== 'side' && shipment.status_text && ! cancelled && h( 'p', { className: 'ea-sub' }, shipment.status_at, ': ', shipment.status_text ),
			open &&
				h(
					Fragment,
					null,
					h(
						'dl',
						{ className: 'ea-facts' },
						look === 'side' && shipment.order && fact( __( 'Customer', 'europarcel-com' ), h( Act, { href: shipment.order.url }, shipment.order.customer ) ),
						look === 'side' && shipment.order && fact( __( 'Order', 'europarcel-com' ), h( Act, { href: shipment.order.url }, '#' + shipment.order.number ) ),
						fact( __( 'Cash on delivery', 'europarcel-com' ), shipment.cod_amount > 0 ? money( shipment.cod_amount ) : __( 'none', 'europarcel-com' ) ),
						app.canShip && shipment.price > 0 && fact( __( 'Delivery cost', 'europarcel-com' ), money( shipment.price ), shipment.buyer_paid > 0 && ( shipment.cod_amount > 0 && step !== 'delivered' ? /* translators: %s: amount */ sprintf( __( 'the customer pays %s', 'europarcel-com' ), money( shipment.buyer_paid ) ) : /* translators: %s: amount */ sprintf( __( 'the customer paid %s', 'europarcel-com' ), money( shipment.buyer_paid ) ) ) ),
						fact( __( 'Label opened', 'europarcel-com' ), shipment.printed_at ),
						fact( __( 'eAWB order', 'europarcel-com' ), String( shipment.eawb_order_id || '' ) )
					),
					h( Road, { shipment } )
				),
			open &&
				! cancelled &&
				h(
					'div',
					{ className: 'ea-links' },
					h( Act, { disabled: !! busy, onClick: check }, busy === 'refresh' ? __( 'Updating...', 'europarcel-com' ) : __( 'Update', 'europarcel-com' ) ),
					shipment.can_print && step !== 'created' && h( Act, { href: shipment.label_url, target: '_blank' }, __( 'Label', 'europarcel-com' ) ),
					shipment.can_email && h( Act, { disabled: !! busy, onClick: () => setAsking( 'email' ) }, __( 'E-mail with the tracking', 'europarcel-com' ) ),
					reachable && ! [ 'locker', 'problem', 'returned', 'pending', 'cancel_asked', 'stopped' ].includes( step ) && h( Act, { onClick: () => setAsking( 'write' ) }, __( 'Write to the customer', 'europarcel-com' ) ),
					shipment.source === 'eawb' && app.canShip && h( Act, { danger: true, onClick: () => setAsking( 'unlink' ) }, __( 'This AWB is not for this order', 'europarcel-com' ) ),
					canCancel && ! [ 'stopped', 'pending' ].includes( step ) && h( Act, { danger: true, disabled: !! busy, onClick: () => setAsking( 'cancel' ) }, __( 'Cancel the AWB', 'europarcel-com' ) )
				),
			look !== 'side' && ! cancelled && h( Act, { className: 'ea-more', onClick: () => setOpen( ! open ), 'aria-expanded': open }, open ? __( 'Less', 'europarcel-com' ) : canCancel && step === 'created' ? __( 'More: cancel, e-mail, history', 'europarcel-com' ) : __( 'More', 'europarcel-com' ), h( Icon, { name: open ? 'chevron-up' : 'chevron-down', size: 18 } ) ),
			asking === 'write' && h( Write, { shipment, onClose: () => setAsking( '' ) } ),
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
						title: shipment.awb ? sprintf( __( 'Cancel the AWB %s?', 'europarcel-com' ), shipment.awb ) : __( 'Cancel the AWB without a number?', 'europarcel-com' ),
						yes: __( 'Yes, cancel it', 'europarcel-com' ),
						danger: true,
						busy: busy === 'cancel',
						onYes: cancel,
						onNo: () => setAsking( '' ),
					},
					shipment.order && h( 'p', null, h( 'b', null, shipment.order.customer ), ' · #' + shipment.order.number ),
					h(
						'p',
						null,
						[
							/* translators: %s: amount */
							shipment.price > 0 && sprintf( __( 'When the cancellation is approved, %s go back to your eAWB wallet.', 'europarcel-com' ), money( shipment.price ) ),
							shipment.awb && __( 'The label must not be used any more.', 'europarcel-com' ),
						].filter( Boolean ).join( ' ' )
					)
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
					shipment.order && shipment.order.email && h( 'p', null, h( 'b', null, shipment.order.email ) ),
					h( 'p', null, __( 'The customer gets the courier, the AWB number and the tracking link, with the look of your shop e-mails.', 'europarcel-com' ) )
				)
		);
	}

	function fact( name, value, more ) {
		return value ? h( 'div', null, h( 'dt', null, name ), h( 'dd', null, value, more && h( 'small', null, more ) ) ) : null;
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
					actions: h( Btn, { size: 'small', busy, onClick: check }, __( 'Check now', 'europarcel-com' ) ),
				},
				h( 'p', null, __( 'The answer from the courier did not come. Do not make another AWB: if this one was made, it appears here by itself. You can close the page.', 'europarcel-com' ) ),
				error && h( 'p', null, error.message )
			),
			app.canShip && h( 'div', { className: 'ea-links' }, h( Act, { onClick: () => setAsking( 'link' ) }, __( 'I found its number on eawb.ro', 'europarcel-com' ) ), h( Act, { onClick: () => setAsking( 'none' ) }, __( 'I looked on eawb.ro and it was not made', 'europarcel-com' ) ) ),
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

	/** Somebody else pays for the AWB at this moment: another tab, a colleague or the shop itself. */
	function Making( { orderId, onDone } ) {
		useEffect( () => {
			let here = true;
			const look = () => {
				setTimeout( () => {
					if ( ! here ) {
						return;
					}
					request( 'POST', 'orders/' + orderId ).then( ( view ) => ( ! here ? null : view.making ? look() : onDone( view ) ), look );
				}, 3000 );
			};
			look();
			return () => {
				here = false;
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps -- one clock for as long as the AWB is made.
		}, [ orderId ] );
		return h( Loading, null, __( 'The AWB of this order is being made now. It appears here in a moment.', 'europarcel-com' ) );
	}

	/** Above this price an AWB inside Romania usually has a wrong weight or size. */
	const HIGH_PRICE = 50;

	/** Whether the price looks wrong for a parcel inside the country. */
	function isHigh( draft, offer ) {
		return draft.address.country_code === 'RO' && draft.parcels.length === 1 && offer.price > HIGH_PRICE;
	}

	/** A part of the order with the word that changes it. */
	function Pane( { title, onChange, children } ) {
		return h( 'div', { className: 'ea-pane' }, h( 'h3', null, title, onChange && h( Act, { onClick: onChange, 'aria-label': __( 'Change', 'europarcel-com' ) + ': ' + title }, __( 'Change', 'europarcel-com' ) ) ), children );
	}

	/** Where the buyer gets the parcel. */
	function Destination( { draft, onChange } ) {
		const isLocker = draft.delivery.type === 'locker';
		const locker = isLocker ? draft.delivery.locker : null;
		const { address } = draft;
		return h(
			Pane,
			{ title: isLocker ? __( 'The customer takes it from', 'europarcel-com' ) : __( 'Goes to', 'europarcel-com' ), onChange },
			locker
				? h( Fragment, null, h( 'b', null, lockerName( locker ) ), locker.address && h( 'span', null, locker.address ) )
				: isLocker
				? h( 'span', { className: 'ea-warn' }, __( 'No locker chosen yet.', 'europarcel-com' ) )
				: h( Fragment, null, h( 'b', null, streetLine( address ) ), h( 'span', null, townLine( address ) ) ),
			h( 'span', null, [ address.contact, address.phone ].filter( Boolean ).join( ', ' ) )
		);
	}

	/** Weight, size and products. */
	function Contents( { order, draft, onChange } ) {
		const guess = draft.issues.find( ( issue ) => issue.code === 'weight' );
		return h(
			Pane,
			{ title: __( 'Parcel', 'europarcel-com' ), onChange },
			h( 'b', null, parcelsLine( draft ) ),
			h( 'span', { className: 'ea-lines' }, order.items.map( ( item ) => item.quantity + ' × ' + item.name ).join( ', ' ) ),
			guess && h( 'span', { className: 'ea-warn' }, guess.message )
		);
	}

	/** The whole order in a few lines, to be checked at a glance: where it goes, what leaves, what the customer pays. */
	function Glance( { order, draft } ) {
		const { address } = draft;
		const isLocker = draft.delivery.type === 'locker';
		const { locker } = draft.delivery;
		const guess = draft.issues.find( ( issue ) => issue.code === 'weight' );
		const line = ( icon, name, value, more, isWarning ) => h( 'li', null, h( Icon, { name: icon, size: 20 } ), h( 'div', null, h( 'span', { className: 'screen-reader-text' }, name + ': ' ), h( 'b', null, value ), more && h( 'span', { className: isWarning ? 'ea-warn' : 'ea-glance__more' }, more ) ) );
		return h(
			'ul',
			{ className: 'ea-glance' },
			isLocker
				? line( 'package-open', __( 'The customer takes it from', 'europarcel-com' ), locker ? lockerName( locker ) : __( 'No locker chosen yet.', 'europarcel-com' ), locker && locker.address )
				: line( 'map-pin', __( 'Goes to', 'europarcel-com' ), streetLine( address ), townLine( address ) ),
			line( 'package', __( 'Parcel', 'europarcel-com' ), parcelsLine( draft ), guess ? guess.message : order.items.map( ( item ) => item.quantity + ' × ' + item.name ).join( ', ' ), !! guess ),
			draft.cod_amount > 0
				? line( 'banknote', __( 'Cash on delivery', 'europarcel-com' ), money( draft.cod_amount ), __( 'the customer pays at delivery', 'europarcel-com' ) )
				: order.is_cod && line( 'banknote', __( 'Cash on delivery', 'europarcel-com' ), __( 'nothing', 'europarcel-com' ), __( 'the customer pays nothing at delivery', 'europarcel-com' ), true )
		);
	}

	/** How the parcel leaves the shop with an offer. */
	function wayOf( offer ) {
		if ( offer.handover === 'locker' ) {
			return __( 'you take it to a locker', 'europarcel-com' );
		}
		/* translators: %s: day */
		return offer.pickup_date ? sprintf( __( 'the courier comes %s (estimated)', 'europarcel-com' ), day( offer.pickup_date ) ) : __( 'the courier comes to you', 'europarcel-com' );
	}

	/**
	 * Everything about sending one order
	 *
	 * look: box (on the order) and quick (on the first page) show it in a few lines until something has to be changed; panel (next to the list) and sheet (over the screen of a phone) show all of it.
	 * wallet: the account of the page, newer than the one read with the order. poorSaid: the page says already that money is missing.
	 */
	function OrderBox( { orderId, start, onChange, look = 'box', onSkip, wallet, poorSaid } ) {
		const [ view, setView ] = useState( start || null );
		const [ error, setError ] = useState( null );
		const [ busy, setBusy ] = useState( start && ( start.quotes || start.checking || start.order.closed || ! app.canShip ) ? '' : 'load' );
		const [ chosen, setChosen ] = useState( ( start && start.chosen ) || '' );
		const [ handover, setHandover ] = useState( '' );
		const [ dialog, setDialog ] = useState( '' );
		const [ another, setAnother ] = useState( false );
		const [ note, setNote ] = useState( null );
		const [ made, setMade ] = useState( [] );
		const [ whole, setWhole ] = useState( look === 'panel' || look === 'sheet' );
		const parts = useRef( null );
		const showWhole = () => {
			setWhole( true );
			// The button is gone, so the keyboard goes on from what it opened
			setTimeout( () => parts.current && parts.current.focus( { preventScroll: true } ) );
		};
		const turn = useRef( 0 );

		const show = ( next ) => {
			// An older answer that is still on its way would bring back how the order was
			turn.current++;
			setView( ( before ) => ( { ...next, account: next.account || ( before && before.account ) } ) );
			setBusy( '' );
			if ( next.checking || next.making ) {
				// The form of another parcel comes back only when somebody asks for it again
				setAnother( false );
			}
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
			if ( ! start || ( app.canShip && ! start.checking && ! start.quotes && ! start.order.closed ) ) {
				load();
			}
			// eslint-disable-next-line react-hooks/exhaustive-deps -- read once for each order.
		}, [ orderId ] );
		useReturn( () => {
			if ( ! wallet ) {
				request( 'GET', 'account', { fresh: 1 } ).then( ( account ) => setView( ( before ) => before && { ...before, account } ), () => {} );
			}
			// The money may have been added meanwhile
			setError( ( before ) => ( before && [ 'payment_failed', 'http_402' ].includes( before.code ) ? null : before ) );
		} );

		if ( ! view ) {
			return error ? h( Message, { type: 'error', actions: h( Btn, { size: 'small', onClick: () => load() }, __( 'Try again', 'europarcel-com' ) ) }, error.message ) : h( Loading, null, __( 'Reading the prices...', 'europarcel-com' ) );
		}

		const { order, draft, shipments, quotes } = view;
		const account = wallet || view.account;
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
		const replaced = ( shipment, paid ) => {
			if ( ! shipment ) {
				load();
				return;
			}
			const next = { ...view, shipments: shipments.map( ( item ) => ( item.id === shipment.id ? shipment : item ) ), account: paid || view.account };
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
		const head =
			( look === 'panel' || look === 'quick' ) &&
			h(
				'div',
				{ className: 'ea-who' },
				h( 'div', null, h( 'h2', null, draft.address.contact || __( 'No name', 'europarcel-com' ) ), h( 'p', { className: 'ea-sub' }, orderLine( order ) ) ),
				h( 'div', { className: 'ea-who__acts' }, draft.address.phone && h( 'a', { className: 'ea-icon', href: 'tel:' + draft.address.phone, 'aria-label': __( 'Call the customer', 'europarcel-com' ), title: draft.address.phone }, h( Icon, { name: 'phone' } ) ), draft.address.email && h( 'a', { className: 'ea-icon', href: 'mailto:' + draft.address.email, 'aria-label': __( 'E-mail', 'europarcel-com' ), title: draft.address.email }, h( Icon, { name: 'mail' } ) ), h( 'a', { className: 'ea-icon', href: order.url, 'aria-label': __( 'Open the order', 'europarcel-com' ), title: __( 'Open the order', 'europarcel-com' ) }, h( Icon, { name: 'external-link' } ) ) )
			);
		const frame = ( ...children ) => h( 'div', { className: 'ea-order ea-order--' + look }, head, h( 'div', { className: 'ea-order__in' }, children ) );

		/** The AWB that was waited for is shown as one just made, so nobody makes another. */
		const settled = ( next ) => {
			const known = shipments.map( ( shipment ) => shipment.id );
			setMade( next.shipments.map( ( shipment ) => shipment.id ).filter( ( id ) => ! known.includes( id ) ) );
			setError( null );
			show( next );
		};
		if ( view.making ) {
			return frame( shown, h( Making, { key: 'making', orderId, onDone: settled } ) );
		}
		if ( view.checking ) {
			return frame( shown, h( Checking, { key: 'checking', orderId, onDone: settled } ) );
		}
		/** Where the order is in line, or why its AWB was not made. */
		const line =
			view.queue &&
			( view.queue.state === 'failed'
				? h( Message, { key: 'line', type: 'warning', title: active.length ? __( 'The other AWB was not made', 'europarcel-com' ) : __( 'The AWB was not made', 'europarcel-com' ) }, view.queue.message )
				: h( Message, { key: 'line', type: 'info' }, __( 'The AWB of this order is being made. It appears here in a few minutes.', 'europarcel-com' ) ) );
		if ( active.length && ! another ) {
			return frame(
				line,
				shown,
				app.canShip &&
					! order.closed &&
					h(
						'div',
						{ key: 'another', className: 'ea-links ea-links--end' },
						h( Act, { onClick: () => ( replaces ? setDialog( 'another' ) : begin() ) }, replaces ? __( 'Make a new AWB', 'europarcel-com' ) : __( 'Send another parcel for this order', 'europarcel-com' ) )
					),
				dialog === 'another' &&
					h(
						Confirm,
						{ key: 'ask', title: __( 'Is the parcel still with you?', 'europarcel-com' ), yes: __( 'Yes, make a new AWB', 'europarcel-com' ), onYes: begin, onNo: close },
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
			return frame( h( 'p', { key: 'none', className: 'ea-sub' }, __( 'This order has nothing to send: the products are virtual or the customer picks them up.', 'europarcel-com' ) ) );
		}

		if ( order.closed ) {
			/* translators: %s: status of the order */
			return frame( h( 'p', { key: 'closed', className: 'ea-sub' }, sprintf( __( 'The order has the status "%s", so it does not get an AWB. Change the status first if it still has to leave.', 'europarcel-com' ), order.status_label ) ) );
		}

		const wrong = problems( draft, view.quotes_error || error );
		const usual = handover || draft.handover;
		const offers = quotes ? quotes.offers : [];
		const fitting = offers.filter( ( offer ) => offer.handover === usual );
		const visible = fitting.length ? fitting : offers;
		const offer = visible.find( ( item ) => item.key === chosen ) || visible.find( ( item ) => quotes && item.key === quotes.recommended ) || visible[ 0 ];
		const incomplete = offer && offer.needs_customs && customsMissing( draft );
		const poor = offer && account && account.connected && account.balance + 0.004 < offer.price;
		const warnings = draft.issues.filter( ( issue ) => issue.level === 'warning' && issue.code !== 'weight' );
		const choose = ( key ) => {
			setChosen( key );
			if ( onChange ) {
				onChange( { chosen: key } );
			}
		};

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
					const isMade = [ 'adopted', 'has_awb', 'checking', 'busy' ].includes( refused.code );
					if ( isMade ) {
						// The box changes to the AWB that the order has or gets now; another one is made only when somebody asks for it again
						setAnother( false );
						setNote( [ 'adopted', 'has_awb' ].includes( refused.code ) ? { type: 'info', text: refused.message } : null );
					} else {
						setError( refused );
					}
					if ( refused.code === 'price_changed' ) {
						// The new price is on the button of the same courier, also when another one is cheaper now
						setChosen( offer.key );
					}
					if ( isMade || [ 'price_changed', 'no_offer', 'needs_fix' ].includes( refused.code ) ) {
						const mine = ++turn.current;
						request( 'POST', 'orders/' + orderId ).then( ( next ) => mine === turn.current && show( next ), () => {} );
					}
				}
			);
		};

		const change = ( part ) => ( app.canShip ? () => setDialog( part ) : undefined );
		const notes = h(
			Fragment,
			{ key: 'notes' },
			said,
			past.map( ( shipment ) => h( 'p', { key: shipment.id, className: 'ea-sub' }, shipment.awb ? sprintf( /* translators: %s: AWB number */ __( 'AWB %s was cancelled.', 'europarcel-com' ), shipment.awb ) : sprintf( /* translators: %s: courier name */ __( 'The parcel paid to %s without an AWB number was cancelled.', 'europarcel-com' ), shipment.carrier_name ) ) ),
			! another && line,
			another && h( Message, { type: 'info', actions: h( Act, { onClick: () => setAnother( false ) }, __( 'Back to the AWB made', 'europarcel-com' ) ) }, replaces ? __( 'You are making a new AWB in place of the old one. It is paid separately.', 'europarcel-com' ) : __( 'You are making one more AWB for this order. It is paid separately and starts without cash on delivery.', 'europarcel-com' ) ),
			! app.sameSite && look === 'box' && h( Message, { type: 'warning', title: __( 'Copy of the shop', 'europarcel-com' ), actions: app.canManage && h( Act, { href: app.settingsUrl }, __( 'Open the settings', 'europarcel-com' ) ) }, __( 'The shop has another address than the one where you turned AWBs on, so they are stopped here.', 'europarcel-com' ) ),
			/* translators: %s: status of the order */
			order.unpaid && h( Message, { type: 'warning' }, sprintf( __( 'This order is not paid yet (%s). Check the payment before you send the parcel.', 'europarcel-com' ), order.status_label ) ),
			/* translators: %s: month and year */
			order.came_back && h( Message, { type: 'info' }, sprintf( __( 'A parcel for this customer came back to you in %s.', 'europarcel-com' ), order.came_back ) )
		);
		const cod = ( draft.cod_amount > 0 || order.is_cod ) && h( 'div', { key: 'cod', className: 'ea-cod' }, h( 'span', null, __( 'The customer pays at delivery', 'europarcel-com' ) ), h( 'b', null, draft.cod_amount > 0 ? money( draft.cod_amount ) : __( 'nothing', 'europarcel-com' ) ), app.canShip && h( Act, { onClick: change( 'money' ), 'aria-label': __( 'Change', 'europarcel-com' ) + ': ' + __( 'The customer pays at delivery', 'europarcel-com' ) }, __( 'Change', 'europarcel-com' ) ) );
		const panes = h( 'div', { key: 'panes', className: 'ea-panes', ref: parts, tabIndex: -1 }, h( Destination, { draft, onChange: change( 'address' ) } ), h( Contents, { order, draft, onChange: change( 'parcel' ) } ) );
		const fixing = wrong.length > 0 && h( Fix, { key: 'fix' + wrong.map( ( item ) => item.field ).join(), order, draft, items: wrong, busy: busy === 'save', error, onSave: save } );
		const dialogs = h(
			Fragment,
			{ key: 'dialogs' },
			[ 'address', 'parcel', 'money', 'insurance', 'customs' ].includes( dialog ) && h( DraftForm, { part: dialog, order, draft, busy: busy === 'save', error, onSave: save, onClose: close } ),
			dialog === 'link' && h( LinkAwb, { orderId, onClose: close, onDone: ( next ) => { close(); setNote( { type: 'success', focus: true, text: __( 'The AWB is linked. Check on its label that it is for this customer.', 'europarcel-com' ) } ); show( next ); } } )
		);

		if ( ! app.canShip ) {
			return frame( notes, whole ? h( Fragment, { key: 'parts' }, panes, cod ) : h( Glance, { key: 'glance', order, draft } ), fixing || h( Message, { key: 'role', type: 'info', title: __( 'The order waits for its AWB.', 'europarcel-com' ) }, __( 'It is made by a colleague who can use the wallet. After that, you print it and follow it here.', 'europarcel-com' ) ) );
		}
		const links = h( 'div', { key: 'links', className: 'ea-links ea-links--end' }, ! another && h( Act, { onClick: () => setDialog( 'link' ) }, __( 'I already have an AWB', 'europarcel-com' ) ), onSkip && h( Act, { onClick: onSkip }, __( 'This order does not go with eAWB', 'europarcel-com' ) ) );
		if ( fixing ) {
			return whole ? frame( notes, fixing, panes, cod, links, dialogs ) : frame( notes, fixing, h( Glance, { key: 'glance', order, draft } ), h( Act, { key: 'whole', className: 'ea-more', onClick: showWhole }, __( 'Change something else', 'europarcel-com' ), h( Icon, { name: 'chevron-down', size: 18 } ) ), dialogs );
		}

		const waiting = busy === 'load' || busy === 'save';
		const paid = order.shipping_ron !== null && offer ? order.shipping_ron - offer.price : null;
		const pickup = offer && offer.handover === 'door' && offer.pickup_date;
		// A second parcel is not paid by the customer: its delivery was paid with the first one
		const share = paid !== null && order.shipping_ron > 0 && ! another;
		const who = order.is_cod || order.unpaid;
		let shared = '';
		if ( share && paid < -0.004 ) {
			/* translators: 1: paid by the customer, 2: paid by the shop */
			shared = sprintf( who ? __( 'The customer pays %1$s for delivery. You pay the other %2$s.', 'europarcel-com' ) : __( 'The customer paid %1$s for delivery. You pay the other %2$s.', 'europarcel-com' ), money( order.shipping_ron ), money( -paid ) );
		} else if ( share ) {
			/* translators: %s: paid by the customer */
			shared = sprintf( who ? __( 'The customer pays %s for delivery.', 'europarcel-com' ) : __( 'The customer paid %s for delivery.', 'europarcel-com' ), money( order.shipping_ron ) );
		}
		const pay =
			offer &&
			h(
				'div',
				{ key: 'pay', className: 'ea-pay' },
				poor && ! poorSaid
					? h( Poor, { account, price: offer.price } )
					: h(
							Fragment,
							null,
							h(
								'div',
								{ className: 'ea-pay__text' },
								look !== 'panel' && look !== 'box' && h( 'b', { className: 'ea-pay__who' }, draft.address.contact ),
								busy === 'create'
									? h( 'span', { role: 'status' }, __( 'It can take up to a minute. You can leave the page, the AWB is still made.', 'europarcel-com' ) )
									: h( Fragment, null, ! poor && account && account.connected && h( 'span', null, /* translators: %s: balance */ sprintf( __( 'From the wallet. %s stay.', 'europarcel-com' ), money( account.balance - offer.price ) ) ), whole && shared && h( 'span', null, shared ) )
							),
							h( Btn, { kind: 'pay', size: 'big', onClick: create, busy: busy === 'create', disabled: !! busy || poor || incomplete || ! app.sameSite, price: busy === 'create' ? undefined : waiting ? h( Bone, { width: 64 } ) : money( offer.price ) }, busy === 'create' ? __( 'Making the AWB...', 'europarcel-com' ) : __( 'Make the AWB', 'europarcel-com' ) )
					  )
			);
		const high = offer && isHigh( draft, offer ) && h( 'p', { key: 'high', className: 'ea-warn' }, __( 'The price is higher than usual. Check the weight and the size of the parcel.', 'europarcel-com' ) );
		const stops = [
			error && ! dialog && h( Message, { key: 'error', type: 'error' }, error.message ),
			view.quotes_error && h( Message, { key: 'noprices', type: 'error', actions: h( Btn, { size: 'small', onClick: () => load() }, __( 'Try again', 'europarcel-com' ) ) }, view.quotes_error.message ),
			quotes && ! offer && h( Message, { key: 'nooffer', type: 'warning', actions: h( Btn, { size: 'small', onClick: change( 'parcel' ) }, __( 'Change the parcel', 'europarcel-com' ) ) }, noOffer( quotes, draft ) ),
			incomplete && h( Message, { key: 'customs', type: 'warning', actions: h( Btn, { size: 'small', onClick: () => setDialog( 'customs' ) }, __( 'Fill in the customs data', 'europarcel-com' ) ) }, __( 'This country needs a customs code and the origin of each product.', 'europarcel-com' ) ),
		];
		const odd = warnings.map( ( issue ) => h( 'p', { key: issue.code, className: 'ea-warn' }, issue.message ) );
		if ( ! whole ) {
			return frame(
				notes,
				h(
					'div',
					{ key: 'short', className: 'ea-short' },
					h( 'div', { className: 'ea-short__what' }, h( Glance, { order, draft } ), odd, h( Act, { className: 'ea-more', 'aria-expanded': false, onClick: showWhole }, __( 'Change the address, the parcel or the courier', 'europarcel-com' ), h( Icon, { name: 'chevron-down', size: 18 } ) ) ),
					h(
						'div',
						{ className: 'ea-short__go' },
						stops,
						! offer && waiting && h( 'div', { className: 'ea-with', role: 'status' }, h( Bone, { width: 60, height: 30 } ), h( Bone, { width: '50%', height: 18 } ), h( 'span', { className: 'screen-reader-text' }, __( 'Reading the prices...', 'europarcel-com' ) ) ),
						offer && h( 'div', { className: 'ea-with' }, h( Logo, { carrier: offer.carrier_id } ), h( 'div', null, h( 'b', null, offerName( offer ) ), ' ', tagOf( offer, visible ) && h( 'span', { className: 'ea-tag' }, tagOf( offer, visible ) ), h( 'span', { className: 'ea-glance__more' }, wayOf( offer ) ), paidExtras( draft ) && h( 'span', { className: 'ea-glance__more' }, paidExtras( draft ) ) ) ),
						shared && h( 'p', { className: 'ea-sub' }, shared ),
						high,
						pay
					)
				),
				dialogs
			);
		}
		return frame(
			notes,
			panes,
			cod,
			stops,
			quotes && h( Handover, { key: 'handover', quotes, value: offer ? offer.handover : usual, onChange: ( value ) => { setHandover( value ); choose( '' ); } } ),
			offer && ! fitting.length && h( 'p', { key: 'otherway', className: 'ea-sub' }, usual === 'locker' ? __( 'This parcel cannot be left at your lockers, so the courier comes to you.', 'europarcel-com' ) : __( 'No courier comes to you for this parcel, so you take it to a locker.', 'europarcel-com' ) ),
			! quotes && waiting && h( 'section', { key: 'waiting', className: 'ea-sec', role: 'status' }, h( 'h3', null, __( 'Courier', 'europarcel-com' ) ), h( 'div', { className: 'ea-bones' }, h( Bone, { width: '70%', height: 18 } ), h( Bone, { width: '55%', height: 18 } ), h( Bone, { width: '62%', height: 18 } ) ), h( 'span', { className: 'screen-reader-text' }, __( 'Reading the prices...', 'europarcel-com' ) ) ),
			offer &&
				h(
					'section',
					{ key: 'courier', className: 'ea-sec' },
					h( 'h3', null, __( 'Courier', 'europarcel-com' ), pickup && h( 'small', null, /* translators: %s: day */ sprintf( __( 'estimated pickup %s', 'europarcel-com' ), day( pickup ) ) ) ),
					h( Offers, { offers: visible, chosen: offer, onChange: choose } ),
					high
				),
			offer && draft.address.country_code === 'RO' && h( look === 'panel' || look === 'sheet' ? Fragment : Folded, { key: 'extras', title: __( 'Extra options', 'europarcel-com' ) }, h( Extras, { orderId, order, draft, offer, busy: !! busy, onSave: save, onOpen: setDialog } ) ),
			odd,
			pay,
			links,
			dialogs
		);
	}

	/** What a button that is gone now has opened: the keyboard goes on from here. */
	function Opened( { children } ) {
		return h( 'div', { ref: useFocus(), tabIndex: -1 }, children );
	}

	/** Part that is opened on demand, where there is little room. */
	function Folded( { title, children } ) {
		const [ open, setOpen ] = useState( false );
		return open ? h( Opened, null, children ) : h( Act, { className: 'ea-more', 'aria-expanded': false, onClick: () => setOpen( true ) }, title, h( Icon, { name: 'chevron-down', size: 18 } ) );
	}

	/** What is in the price besides the road. */
	function paidExtras( draft ) {
		const inPrice = [
			draft.open_package && draft.delivery.type === 'door' && __( 'opening the parcel', 'europarcel-com' ),
			draft.return_documents && draft.delivery.type === 'door' && __( 'documents back', 'europarcel-com' ),
			draft.insurance_amount > 0 && __( 'insurance', 'europarcel-com' ),
		].filter( Boolean );
		/* translators: %s: options, like "opening the parcel, insurance" */
		return inPrice.length ? sprintf( __( 'the price includes: %s', 'europarcel-com' ), inPrice.join( ', ' ) ) : '';
	}

	/** Number, day and payment of an order; the dots between them never end or begin a line. */
	function orderLine( order ) {
		/* translators: %s: order number */
		return h( 'span', { className: 'ea-parts' }, [ sprintf( __( 'Order %s', 'europarcel-com' ), '#' + order.number ), order.date, order.total ].filter( Boolean ).map( ( part ) => h( 'span', { key: part }, part ) ) );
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

	Object.assign( ui, { OrderBox, Shipment, Fix, Poor, Write, addressLine, townLine, weightLine, problems, offerName, lockerName, orderLine, customsMissing, noOffer, isHigh, wayOf } );
	ui.mount( 'europarcel-order', ( { order } ) => h( OrderBox, { orderId: Number( order ) } ) );
} )( window.wp );
