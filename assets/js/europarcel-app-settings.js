/**
 * eAWB settings: the account, where AWBs are made and how they are made
 *
 * @package Europarcel
 */
( function ( wp ) {
	'use strict';

	const ui = window.europarcelUi;
	const { app, h, Fragment, useState, useEffect, request, money, toNumber, useReturn } = ui;
	const { Logo, Message, Loading, NewTab, Choice, LockerField, Text, NumberField, Confirm } = ui;
	const { __, sprintf } = wp.i18n;
	const { Button, CheckboxControl, SelectControl, ToggleControl } = wp.components;

	/** A group of settings: what it is about on the left, the fields on the right. */
	function Section( { id, title, help, children } ) {
		return h( 'section', { className: 'europarcel-section', id }, h( 'div', { className: 'europarcel-section__about' }, h( 'h2', null, title ), help && h( 'p', null, help ) ), h( 'div', { className: 'europarcel-section__fields' }, children ) );
	}

	/** Several choices that can be on together. */
	function Checks( { label, help, options, value, onChange, locked, disabled } ) {
		return h(
			'fieldset',
			{ className: 'europarcel-checks' + ( options.length > 6 ? ' europarcel-checks--many' : '' ) },
			h( 'legend', null, label ),
			help && h( 'p', { className: 'europarcel-muted' }, help ),
			options.map( ( option ) => h( CheckboxControl, { key: option.value, label: option.label, checked: value.includes( option.value ), disabled: disabled || option.value === locked, onChange: ( on ) => onChange( on ? value.concat( [ option.value ] ) : value.filter( ( item ) => item !== option.value ) ), __nextHasNoMarginBottom: true } ) )
		);
	}

	function Pick( props ) {
		return h( SelectControl, { __next40pxDefaultSize: true, __nextHasNoMarginBottom: true, ...props } );
	}

	/** The key that ties the shop to an eAWB account. */
	function Account( { data, setData, reload } ) {
		const { account } = data;
		const [ open, setOpen ] = useState( false );
		const [ key, setKey ] = useState( '' );
		const [ busy, setBusy ] = useState( false );
		const [ error, setError ] = useState( null );
		const [ asking, setAsking ] = useState( false );
		const send = ( path, body ) => {
			setBusy( true );
			setError( null );
			return request( 'POST', path, body ).then(
				( next ) => {
					setBusy( false );
					setKey( '' );
					setOpen( false );
					setAsking( false );
					setData( next );
				},
				( refused ) => {
					setBusy( false );
					setAsking( false );
					setError( refused );
				}
			);
		};
		const form = h(
			'form',
			{
				className: 'europarcel-stack',
				onSubmit: ( event ) => {
					event.preventDefault();
					send( 'connect', { key } );
				},
			},
			h( 'ol', { className: 'europarcel-steps' }, h( 'li', null, __( 'Open your eAWB account, page Integrations.', 'europarcel-com' ), ' ', h( NewTab, { href: app.keyUrl }, __( 'Open eawb.ro', 'europarcel-com' ) ) ), h( 'li', null, __( 'Copy the API key.', 'europarcel-com' ) ), h( 'li', null, __( 'Paste it here.', 'europarcel-com' ) ) ),
			h( Text, { label: __( 'API key', 'europarcel-com' ), value: key, onChange: setKey, autoComplete: 'off', spellCheck: false } ),
			h( 'div', { className: 'europarcel-actions' }, h( Button, { type: 'submit', variant: 'primary', isBusy: busy, disabled: busy || ! key.trim(), __next40pxDefaultSize: true }, __( 'Connect', 'europarcel-com' ) ), open && h( Button, { variant: 'tertiary', onClick: () => { setOpen( false ); setKey( '' ); setError( null ); }, __next40pxDefaultSize: true }, __( 'Give up', 'europarcel-com' ) ) )
		);
		return h(
			Section,
			{ id: 'account', title: __( 'eAWB account', 'europarcel-com' ), help: __( 'The shop uses the prices, the wallet and the addresses of this account.', 'europarcel-com' ) },
			error && h( Message, { type: 'error' }, error.message ),
			account.connected
				? h(
						Fragment,
						null,
						h( 'div', { className: 'europarcel-line' }, h( 'div', null, h( 'strong', null, account.name ), h( 'div', null, /* translators: %s: balance */ sprintf( __( 'Wallet: %s', 'europarcel-com' ), money( account.balance ) ), ' ', h( NewTab, { href: app.walletUrl }, __( 'Add money', 'europarcel-com' ) ) ) ), h( 'span', { className: 'europarcel-state europarcel-state--delivered' }, __( 'Connected', 'europarcel-com' ) ) ),
						! account.has_iban && h( Message, { type: 'warning', actions: h( NewTab, { href: app.accountUrl }, __( 'Open eawb.ro', 'europarcel-com' ) ) }, __( 'The account has no IBAN, so orders with cash on delivery cannot be sent. Add it on eawb.ro.', 'europarcel-com' ) ),
						open
							? form
							: ! data.key_locked && h( 'div', { className: 'europarcel-links' }, h( 'span', { className: 'europarcel-muted' }, /* translators: %s: last characters of the key */ sprintf( __( 'Key ending in %s', 'europarcel-com' ), data.key_hint ) ), h( Button, { variant: 'link', onClick: () => setOpen( true ) }, __( 'Use another account', 'europarcel-com' ) ), h( Button, { variant: 'link', isDestructive: true, onClick: () => setAsking( true ) }, __( 'Disconnect', 'europarcel-com' ) ) ),
						data.key_locked && h( 'p', { className: 'europarcel-muted' }, __( 'The key is written in wp-config.php.', 'europarcel-com' ) )
				  )
				: data.key_hint && ! open
				? h( Fragment, null, h( Message, { type: 'error', actions: h( Button, { variant: 'secondary', isBusy: busy, onClick: () => { setBusy( true ); reload().then( () => setBusy( false ) ); } }, __( 'Try again', 'europarcel-com' ) ) }, account.error ? account.error.message : '' ), ! data.key_locked && h( 'div', { className: 'europarcel-links' }, /* translators: %s: last characters of the key */ h( 'span', { className: 'europarcel-muted' }, sprintf( __( 'Key ending in %s', 'europarcel-com' ), data.key_hint ) ), h( Button, { variant: 'link', onClick: () => setOpen( true ) }, __( 'Use another key', 'europarcel-com' ) ) ) )
				: h( Fragment, null, form, h( 'p', { className: 'europarcel-muted' }, __( 'No account yet?', 'europarcel-com' ), ' ', h( NewTab, { href: 'https://www.eawb.ro' }, __( 'Make one for free on eawb.ro', 'europarcel-com' ) ) ) ),
			asking && h( Confirm, { title: __( 'Disconnect the eAWB account?', 'europarcel-com' ), yes: __( 'Disconnect', 'europarcel-com' ), danger: true, busy, onYes: () => send( 'disconnect' ), onNo: () => setAsking( false ) }, h( 'p', null, __( 'AWBs can no longer be made or followed from the shop. The ones already made stay valid on eawb.ro.', 'europarcel-com' ) ) )
		);
	}

	/** Where the AWBs are made: on eawb.ro as always, or also here. */
	function Place( { data, save, busy } ) {
		const full = data.settings.mode === 'full';
		const [ asking, setAsking ] = useState( '' );
		const choose = ( mode ) => mode !== ( full ? 'full' : 'simple' ) && setAsking( mode );
		const answer = () => save( { mode: asking } ).then( () => window.location.reload(), () => setAsking( '' ) );
		return h(
			Section,
			{ id: 'place', title: __( 'Where you make the AWBs', 'europarcel-com' ), help: __( 'The checkout and your prices stay the same with both choices.', 'europarcel-com' ) },
			h( Choice, {
				label: __( 'Where you make the AWBs', 'europarcel-com' ),
				hideLabel: true,
				value: full ? 'full' : 'simple',
				onChange: choose,
				options: [
					{ value: 'simple', label: __( 'Only on eawb.ro', 'europarcel-com' ), help: __( 'The orders come into your eAWB account and you make the AWBs there.', 'europarcel-com' ) },
					{ value: 'full', label: __( 'Also in WooCommerce', 'europarcel-com' ), help: data.can_ship || full ? __( 'Each order gets a button for the AWB, with the price on it. You print, follow and cancel from the order, and the customer sees where the parcel is.', 'europarcel-com' ) : __( 'Only an administrator can turn this on.', 'europarcel-com' ), disabled: ! data.account.connected || ! data.can_ship },
				],
			} ),
			asking === 'full' &&
				h(
					Confirm,
					{ title: __( 'Make AWBs in WooCommerce too?', 'europarcel-com' ), yes: __( 'Turn on', 'europarcel-com' ), busy, onYes: answer, onNo: () => setAsking( '' ) },
					h( 'ul', { className: 'europarcel-bullets' }, h( 'li', null, __( 'Administrators see the button. You can add other roles below.', 'europarcel-com' ) ), h( 'li', null, __( 'Money is taken from the eAWB wallet only when you press the button.', 'europarcel-com' ) ), h( 'li', null, __( 'You can still make AWBs on eawb.ro, but make each AWB in one place only.', 'europarcel-com' ) ) )
				),
			asking === 'simple' &&
				h(
					Confirm,
					{ title: __( 'Stop the AWBs from WooCommerce?', 'europarcel-com' ), yes: __( 'Stop them', 'europarcel-com' ), busy, onYes: answer, onNo: () => setAsking( '' ) },
					h( 'p', null, __( 'The AWBs already made stay valid on eawb.ro. The delivery methods stay at checkout, so do not deactivate the plugin.', 'europarcel-com' ) )
				)
		);
	}

	/** Lockers where the shop leaves its parcels, one for each network. */
	function Dropoffs( { data, value, onChange } ) {
		const [ open, setOpen ] = useState( 0 );
		const sender = data.addresses.shipping.find( ( address ) => address.id === data.used_addresses.shipping );
		const plainName = ( text ) => text.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase();
		const county = sender ? app.counties.find( ( item ) => plainName( item.label ) === plainName( sender.county ) ) : null;
		return h(
			'div',
			{ className: 'europarcel-stack' },
			h( 'p', { className: 'europarcel-muted' }, __( 'Choose a locker only for the couriers where you leave parcels yourself. It is usually cheaper than calling the courier.', 'europarcel-com' ) ),
			app.carriers
				.filter( ( carrier ) => carrier.locker )
				.map( ( carrier ) => {
					const chosen = value[ carrier.id ];
					return h(
						'div',
						{ key: carrier.id, className: 'europarcel-dropoff' },
						h(
							'div',
							{ className: 'europarcel-row' },
							h( Logo, { carrier: carrier.id } ),
							h( 'div', { className: 'europarcel-offer__text' }, h( 'strong', null, carrier.locker ), h( 'div', { className: 'europarcel-muted' }, chosen ? [ chosen.name, chosen.address ].filter( Boolean ).join( ', ' ) : __( 'not used', 'europarcel-com' ) ) ),
							h( Button, { variant: 'link', 'aria-expanded': open === carrier.id, onClick: () => setOpen( open === carrier.id ? 0 : carrier.id ) }, open === carrier.id ? __( 'Close', 'europarcel-com' ) : chosen ? __( 'Change', 'europarcel-com' ) : __( 'Choose', 'europarcel-com' ) ),
							chosen &&
								h(
									Button,
									{
										variant: 'link',
										isDestructive: true,
										onClick: () => {
											const left = { ...value };
											delete left[ carrier.id ];
											onChange( left );
										},
									},
									__( 'Remove', 'europarcel-com' )
								)
						),
						open === carrier.id &&
							h( LockerField, {
								carrier: carrier.id,
								county: county ? county.value : '',
								dropoff: true,
								value: chosen ? chosen.id : 0,
								onChange: ( locker ) => {
									onChange( { ...value, [ carrier.id ]: { id: locker.id, name: locker.name, address: [ locker.address, locker.locality ].filter( Boolean ).join( ', ' ) } } );
									setOpen( 0 );
								},
							} )
					);
				} )
		);
	}

	/** Everything about how AWBs are made here. */
	function Making( { data, now, set } ) {
		const { addresses, used_addresses: used } = data;
		const statuses = [ { value: '', label: __( 'Do not change it', 'europarcel-com' ) } ].concat( data.statuses );
		const addressOptions = ( type ) => addresses[ type ].map( ( address ) => ( { value: String( address.id ), label: [ address.title, address.text ].filter( Boolean ).join( ', ' ) } ) );
		const addressField = ( type, name, label ) =>
			addresses[ type ].length
				? h( Pick, { label, value: String( addresses[ type ].some( ( address ) => address.id === now[ name ] ) ? now[ name ] : used[ type ] || '' ), options: addressOptions( type ), onChange: ( value ) => set( { [ name ]: Number( value ) } ) } )
				: h( Message, { type: 'warning', actions: h( NewTab, { href: app.accountUrl }, __( 'Open eawb.ro', 'europarcel-com' ) ) }, type === 'shipping' ? __( 'The account has no sender address. Add it on eawb.ro, then open this page again.', 'europarcel-com' ) : __( 'The account has no billing address. Add it on eawb.ro, then open this page again.', 'europarcel-com' ) );
		const box = ( name, label, unit ) => h( NumberField, { label, unit, value: now[ name ], onChange: ( value ) => set( { [ name ]: value } ) } );
		const currencies = app.currencies;
		const movesStatus = now.status_after_awb || now.status_after_pickup || now.status_after_delivery;
		return h(
			Fragment,
			null,
			h(
				Section,
				{ id: 'handover', title: __( 'How parcels leave you', 'europarcel-com' ), help: __( 'It can be changed at each order.', 'europarcel-com' ) },
				addressField( 'shipping', 'sender_address_id', __( 'Sender address', 'europarcel-com' ) ),
				addressField( 'billing', 'billing_address_id', __( 'Billing address', 'europarcel-com' ) ),
				h( Choice, {
					label: __( 'Usually', 'europarcel-com' ),
					value: now.handover,
					onChange: ( handover ) => set( { handover } ),
					options: [
						{ value: 'door', label: __( 'The courier comes to me', 'europarcel-com' ) },
						{ value: 'locker', label: __( 'I take them to a locker', 'europarcel-com' ) },
					],
				} ),
				now.handover === 'locker' && ! Object.keys( now.dropoff_lockers || {} ).length && h( Message, { type: 'warning' }, __( 'Choose at least one locker below. Until then, the AWBs are made with the courier coming to you.', 'europarcel-com' ) ),
				h( Dropoffs, { data, value: now.dropoff_lockers || {}, onChange: ( dropoff_lockers ) => set( { dropoff_lockers } ) } )
			),
			h(
				Section,
				{ id: 'parcel', title: __( 'Parcel', 'europarcel-com' ), help: __( 'Weight and size come from the products. These values are used when a product has none.', 'europarcel-com' ) },
				h( 'div', { className: 'europarcel-fields europarcel-fields--four' }, box( 'default_weight', __( 'Weight', 'europarcel-com' ), 'kg' ), box( 'default_length', __( 'Length', 'europarcel-com' ), 'cm' ), box( 'default_width', __( 'Width', 'europarcel-com' ), 'cm' ), box( 'default_height', __( 'Height', 'europarcel-com' ), 'cm' ) ),
				h( Pick, {
					label: __( 'Contents written on the label', 'europarcel-com' ),
					value: now.content_mode,
					options: [
						{ value: 'products', label: __( 'Names of the products', 'europarcel-com' ) },
						{ value: 'categories', label: __( 'Categories of the products', 'europarcel-com' ) },
						{ value: 'text', label: __( 'The same text for all', 'europarcel-com' ) },
					],
					onChange: ( content_mode ) => set( { content_mode } ),
				} ),
				now.content_mode === 'text' && h( Text, { label: __( 'Text', 'europarcel-com' ), value: now.content_text, maxLength: 100, onChange: ( content_text ) => set( { content_text } ) } ),
				h( Pick, {
					label: __( 'Label size', 'europarcel-com' ),
					value: now.label_format,
					options: [
						{ value: 'A6', label: __( 'A6, for label printers', 'europarcel-com' ) },
						{ value: 'A4', label: __( 'A4, for usual printers', 'europarcel-com' ) },
					],
					onChange: ( label_format ) => set( { label_format } ),
				} )
			),
			h(
				Section,
				{ id: 'couriers', title: __( 'Couriers', 'europarcel-com' ), help: __( 'The box of the order proposes your preferred courier, or the cheapest one.', 'europarcel-com' ) },
				h( Pick, { label: __( 'Preferred courier', 'europarcel-com' ), value: String( now.preferred_carrier || 0 ), options: [ { value: '0', label: __( 'The cheapest', 'europarcel-com' ) } ].concat( app.carriers.map( ( carrier ) => ( { value: String( carrier.id ), label: carrier.name } ) ) ), onChange: ( value ) => set( { preferred_carrier: Number( value ) } ) } ),
				h( Checks, { label: __( 'Couriers you want to see', 'europarcel-com' ), help: __( 'With none ticked you see all of them.', 'europarcel-com' ), options: app.carriers.map( ( carrier ) => ( { value: carrier.id, label: carrier.name } ) ), value: now.carriers, onChange: ( carriers ) => set( { carriers } ) } )
			),
			h(
				Section,
				{ id: 'money', title: __( 'Cash on delivery and options', 'europarcel-com' ), help: __( 'The amount is taken from the order total. It can be changed at each order.', 'europarcel-com' ) },
				h( Checks, { label: __( 'Payment methods paid at delivery', 'europarcel-com' ), options: data.gateways, value: now.cod_gateways, onChange: ( cod_gateways ) => set( { cod_gateways } ) } ),
				h( ToggleControl, { label: __( 'The customer may open the parcel before paying', 'europarcel-com' ), checked: now.open_package, onChange: ( open_package ) => set( { open_package } ), __nextHasNoMarginBottom: true } ),
				h( ToggleControl, { label: __( 'SMS to the customer when the courier takes the parcel', 'europarcel-com' ), checked: now.sms_recipient, onChange: ( sms_recipient ) => set( { sms_recipient } ), __nextHasNoMarginBottom: true } ),
				h( ToggleControl, { label: __( 'Insure the parcels for the value of the order', 'europarcel-com' ), help: __( 'It adds to the price of the AWB.', 'europarcel-com' ), checked: now.insurance === 'order', onChange: ( on ) => set( { insurance: on ? 'order' : 'none' } ), __nextHasNoMarginBottom: true } )
			),
			h(
				Section,
				{ id: 'customer', title: __( 'What the customer sees', 'europarcel-com' ), help: __( 'Courier, AWB and a tracking link, with the look of your shop.', 'europarcel-com' ) },
				h( ToggleControl, { label: __( 'Show "Your delivery" on the order page, in My account and in the shop e-mails', 'europarcel-com' ), checked: now.customer_tracking, onChange: ( customer_tracking ) => set( { customer_tracking } ), __nextHasNoMarginBottom: true } ),
				h( Choice, {
					label: __( 'Who writes to the customer when the parcel leaves?', 'europarcel-com' ),
					value: now.shop_writes ? 'shop' : 'eawb',
					onChange: ( value ) => set( { shop_writes: value === 'shop' } ),
					options: [
						{ value: 'eawb', label: __( 'eAWB', 'europarcel-com' ), help: data.account.eawb_emails_recipient === false ? __( 'This e-mail is turned off in your eAWB account, so the customer gets none.', 'europarcel-com' ) : __( 'One e-mail with the tracking, sent by eAWB when the courier takes the parcel.', 'europarcel-com' ) },
						{ value: 'shop', label: __( 'My shop', 'europarcel-com' ), help: __( 'When the parcel leaves, when the courier is on the way and when it waits in the locker. eAWB then stops its own e-mail for the AWBs made here.', 'europarcel-com' ) },
					],
				} ),
				h( 'a', { href: data.emails_url }, __( 'Change the texts of the e-mails', 'europarcel-com' ) )
			),
			h(
				Section,
				{ id: 'statuses', title: __( 'Order status', 'europarcel-com' ), help: __( 'The status is yours. eAWB changes it only if you ask for it here.', 'europarcel-com' ) },
				h( Checks, { label: __( 'Orders shown as ready to ship', 'europarcel-com' ), options: data.statuses.filter( ( status ) => ! [ 'cancelled', 'refunded', 'failed', 'checkout-draft' ].includes( status.value ) ), value: now.ready_statuses, onChange: ( ready_statuses ) => set( { ready_statuses } ) } ),
				h( 'div', { className: 'europarcel-fields' }, h( Pick, { label: __( 'After the AWB is made', 'europarcel-com' ), value: now.status_after_awb, options: statuses, onChange: ( status_after_awb ) => set( { status_after_awb } ) } ), h( Pick, { label: __( 'After the courier takes the parcel', 'europarcel-com' ), value: now.status_after_pickup, options: statuses, onChange: ( status_after_pickup ) => set( { status_after_pickup } ) } ), h( Pick, { label: __( 'After the delivery', 'europarcel-com' ), value: now.status_after_delivery, options: statuses, onChange: ( status_after_delivery ) => set( { status_after_delivery } ) } ) ),
				movesStatus && h( Message, { type: 'warning' }, __( 'A new status can start other things in your shop: the invoice, e-mails to the customer, stock.', 'europarcel-com' ) )
			),
			h(
				Section,
				{ id: 'automatic', title: __( 'AWB by itself', 'europarcel-com' ), help: __( 'Off by default. Turn it on after a few AWBs made by hand look right.', 'europarcel-com' ) },
				h( ToggleControl, { label: __( 'Make the AWB when an order becomes ready to ship', 'europarcel-com' ), checked: now.auto_create, onChange: ( auto_create ) => set( { auto_create } ), __nextHasNoMarginBottom: true } ),
				now.auto_create &&
					h(
						Fragment,
						null,
						h( Message, { type: 'warning' }, __( 'Each AWB is paid from the wallet at once, without a click. Orders with something to correct wait for you in the list.', 'europarcel-com' ) ),
						h( NumberField, { label: __( 'Only if the AWB costs at most', 'europarcel-com' ), unit: 'lei', help: __( 'Left empty, there is no limit.', 'europarcel-com' ), value: now.auto_max_price, onChange: ( price, typed ) => ( price || ! typed.trim() ) && set( { auto_max_price: price || '' } ) } ),
						h( ToggleControl, { label: __( 'Also for orders paid at delivery', 'europarcel-com' ), help: __( 'These are the ones customers refuse most often.', 'europarcel-com' ), checked: ! now.auto_skip_cod, onChange: ( on ) => set( { auto_skip_cod: ! on } ), __nextHasNoMarginBottom: true } )
					)
			),
			h(
				Section,
				{ id: 'team', title: __( 'Who can make AWBs', 'europarcel-com' ), help: __( 'Making an AWB spends money. Everybody who sees the orders can print labels and follow parcels.', 'europarcel-com' ) },
				h( Checks, { label: __( 'Roles that can make and cancel AWBs', 'europarcel-com' ), options: data.roles, value: now.ship_roles, locked: 'administrator', disabled: ! data.can_set_roles, help: data.can_set_roles ? '' : __( 'Only an administrator can change this.', 'europarcel-com' ), onChange: ( ship_roles ) => set( { ship_roles } ) } )
			),
			h(
				Section,
				{ id: 'abroad', title: __( 'Other currencies and countries', 'europarcel-com' ), help: __( 'Needed only if you sell in another currency or outside Romania.', 'europarcel-com' ) },
				h( Choice, {
					label: __( 'Rate used to turn the order total into lei', 'europarcel-com' ),
					value: now.rate_source,
					onChange: ( rate_source ) => set( { rate_source } ),
					options: [
						{ value: 'bnr', label: __( 'National Bank of Romania, every day', 'europarcel-com' ) },
						{ value: 'manual', label: __( 'My own rate', 'europarcel-com' ) },
					],
				} ),
				now.rate_source === 'manual' && h( 'div', { className: 'europarcel-fields europarcel-fields--four' }, currencies.map( ( currency ) => h( RateField, { key: currency, currency, value: now.manual_rates[ currency ], onChange: ( rate ) => set( { manual_rates: { ...now.manual_rates, [ currency ]: rate } } ) } ) ) ),
				h( 'p', { className: 'europarcel-muted' }, __( 'Outside the European Union the parcel needs a customs declaration. These values fill it in; the code of each product is written on the product, tab Shipping.', 'europarcel-com' ) ),
				h( 'div', { className: 'europarcel-fields' }, h( Text, { label: __( 'EORI number', 'europarcel-com' ), value: now.eori, onChange: ( eori ) => set( { eori } ) } ), h( Text, { label: __( 'VAT number', 'europarcel-com' ), value: now.vat_number, onChange: ( vat_number ) => set( { vat_number } ) } ), h( Text, { label: __( 'Usual customs code (HS)', 'europarcel-com' ), value: now.default_hs_code, inputMode: 'numeric', onChange: ( default_hs_code ) => set( { default_hs_code } ) } ), h( Pick, { label: __( 'Products usually made in', 'europarcel-com' ), value: now.default_origin, options: app.countries, onChange: ( default_origin ) => set( { default_origin } ) } ) )
			)
		);
	}

	/** Whether customers see eAWB at checkout, and what is missing when they do not. */
	function Checkout( { checkout } ) {
		if ( checkout.state === 'no_zone' ) {
			return h( Message, { type: 'warning', title: __( 'Your customers do not see eAWB at checkout yet', 'europarcel-com' ) }, h( 'ol', { className: 'europarcel-steps' }, h( 'li', null, __( 'Open the shipping zones and edit the zone for Romania.', 'europarcel-com' ) ), h( 'li', null, __( 'Press "Add shipping method" and choose eAWB.', 'europarcel-com' ) ), h( 'li', null, __( 'Check the prices and save.', 'europarcel-com' ) ) ) );
		}
		if ( checkout.state === 'empty' ) {
			return h( Message, { type: 'warning', title: __( 'Your customers do not see eAWB at checkout yet', 'europarcel-com' ) }, /* translators: %s: names of shipping zones */ sprintf( __( 'eAWB is added to %s, but no courier is saved there. Open the zone, edit eAWB, check the prices and save.', 'europarcel-com' ), checkout.zones.join( ', ' ) ) );
		}
		return h( 'p', null, __( 'They are set for each shipping zone: open the zone and edit the eAWB method.', 'europarcel-com' ) );
	}

	/** Rate of a currency, with four decimals. */
	function RateField( { currency, value, onChange } ) {
		const [ text, setText ] = useState( value ? String( value ).replace( '.', ',' ) : '' );
		return h( Text, { label: '1 ' + currency + ' = ... lei', inputMode: 'decimal', value: text, onChange: ( typed ) => { setText( typed ); onChange( toNumber( typed ) ); } } );
	}

	/** The whole screen; nothing is saved until the button at the bottom is pressed. */
	function Settings() {
		const [ data, setData ] = useState( null );
		const [ changes, setChanges ] = useState( {} );
		const [ busy, setBusy ] = useState( false );
		const [ error, setError ] = useState( null );
		const [ saved, setSaved ] = useState( false );
		const load = () => request( 'GET', 'settings' ).then( ( next ) => { setData( next ); setError( null ); }, setError );
		const dirty = Object.keys( changes ).length > 0;
		useEffect( () => {
			load();
		}, [] );
		useEffect( () => {
			// Links from other screens point to a section that did not exist when the page opened
			const target = data && window.location.hash ? document.getElementById( window.location.hash.slice( 1 ) ) : null;
			if ( target ) {
				target.scrollIntoView();
			}
			// eslint-disable-next-line react-hooks/exhaustive-deps -- only when the settings appear.
		}, [ ! data ] );
		useEffect( () => {
			const stay = ( event ) => event.preventDefault();
			if ( dirty ) {
				window.addEventListener( 'beforeunload', stay );
			}
			return () => window.removeEventListener( 'beforeunload', stay );
		}, [ dirty ] );
		useEffect( () => {
			const timer = saved ? setTimeout( () => setSaved( false ), 4000 ) : 0;
			return () => clearTimeout( timer );
		}, [ saved ] );
		useReturn( load );

		if ( ! data ) {
			return error ? h( Message, { type: 'error', actions: h( Button, { variant: 'secondary', onClick: load }, __( 'Try again', 'europarcel-com' ) ) }, error.message ) : h( Loading );
		}
		const now = { ...data.settings, ...changes };
		if ( Array.isArray( now.manual_rates ) ) {
			now.manual_rates = {};
		}
		const set = ( added ) => {
			setSaved( false );
			setChanges( ( before ) => ( { ...before, ...added } ) );
		};
		// What was changed while the answer was on its way stays unsaved
		const saveAll = () => {
			const sent = changes;
			save( sent ).then(
				() => {
					setChanges( ( before ) => Object.fromEntries( Object.entries( before ).filter( ( [ name, value ] ) => sent[ name ] !== value ) ) );
					setSaved( true );
				},
				() => {}
			);
		};
		const save = ( settings ) => {
			setBusy( true );
			setError( null );
			return request( 'POST', 'settings', { settings } ).then(
				( next ) => {
					setBusy( false );
					setData( next );
				},
				( refused ) => {
					setBusy( false );
					setError( refused );
					throw refused;
				}
			);
		};
		const full = data.settings.mode === 'full';
		return h(
			'fieldset',
			{ className: 'europarcel-screen', disabled: ! data.can_change },
			! data.can_change && h( Message, { title: __( 'You can see these settings, but not change them', 'europarcel-com' ) }, __( 'They decide what is paid from the eAWB wallet, and your role cannot make AWBs. Ask an administrator.', 'europarcel-com' ) ),
			! data.same_site &&
				h(
					Message,
					{ type: 'warning', title: __( 'Copy of the shop. AWBs are stopped here.', 'europarcel-com' ), actions: h( Button, { variant: 'secondary', isBusy: busy, onClick: () => request( 'POST', 'confirm-site' ).then( setData, setError ) }, __( 'Turn AWBs on here', 'europarcel-com' ) ) },
					__( 'The shop has another address than the one where you turned AWBs on. If this is a test copy, leave it like this. If the shop moved to a new address, turn them on.', 'europarcel-com' )
				),
			h( Account, { data, setData, reload: load } ),
			h( Place, { data, save, busy } ),
			h( Section, { id: 'zones', title: __( 'Delivery at checkout', 'europarcel-com' ), help: __( 'Prices, couriers and lockers for your customers.', 'europarcel-com' ) }, h( Checkout, { checkout: data.checkout } ), h( 'a', { href: data.zones_url }, __( 'Open the shipping zones', 'europarcel-com' ) ) ),
			full && data.account.connected && h( Making, { data, now, set } ),
			h(
				Section,
				{ id: 'removal', title: __( 'If you delete the plugin', 'europarcel-com' ), help: __( 'The API key is always deleted.', 'europarcel-com' ) },
				h( ToggleControl, { label: __( 'Delete all its data too', 'europarcel-com' ), help: __( 'Prices and names of the delivery methods, the list of AWBs and these settings. The AWBs stay in your eAWB account.', 'europarcel-com' ), checked: now.delete_data, onChange: ( delete_data ) => set( { delete_data } ), __nextHasNoMarginBottom: true } )
			),
			( dirty || saved || busy || error ) && h(
				'div',
				{ className: 'europarcel-bar europarcel-bar--save' },
				h( 'div', { className: 'europarcel-bar__text', role: 'status' }, error ? h( 'span', { className: 'europarcel-bar__error' }, error.message ) : dirty ? __( 'You have changes that are not saved.', 'europarcel-com' ) : h( 'strong', null, __( 'Saved.', 'europarcel-com' ) ) ),
				h( Button, { variant: 'primary', isBusy: busy, disabled: busy || ! dirty, __next40pxDefaultSize: true, onClick: saveAll }, __( 'Save changes', 'europarcel-com' ) )
			)
		);
	}

	ui.mount( 'europarcel-settings', Settings );
} )( window.wp );
