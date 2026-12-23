/**
 * eAWB settings: the account, where AWBs are made, how they are made and what the customers of the shop see
 *
 * @package Europarcel
 */
( function ( wp ) {
	'use strict';

	const ui = window.europarcelUi;
	const { app, h, Fragment, useState, useEffect, useRef, request, money, toNumber, useReturn } = ui;
	const { Icon, Shield, Cube, Logo, Btn, Act, Message, Loading, NewTab, Segments, Choice, Tick, Switch, Pick, Text, NumberField, LockerField, Confirm, State } = ui;
	const { __, _n, sprintf } = wp.i18n;

	/** A group of settings with its name. */
	function Fold( { title, help, children } ) {
		return h( 'section', { className: 'ea-fold' }, title && h( 'h3', null, title ), help && h( 'p', { className: 'ea-sub' }, help ), children );
	}

	/** Several choices that can be on together. */
	function Checks( { label, help, options, value, onChange, locked, disabled } ) {
		return h(
			'fieldset',
			{ className: 'ea-checks' },
			h( 'legend', { className: 'ea-label' }, label ),
			help && h( 'p', { className: 'ea-sub' }, help ),
			options.map( ( option ) => h( 'label', { key: option.value }, h( Tick, { label: option.label, checked: value.includes( option.value ), disabled: disabled || option.value === locked, onChange: ( on ) => onChange( on ? value.concat( [ option.value ] ) : value.filter( ( item ) => item !== option.value ) ) } ), h( 'span', null, option.label ) ) )
		);
	}

	/** The three steps that tie the shop to an eAWB account. */
	function KeyForm( { onDone, onClose } ) {
		const [ key, setKey ] = useState( '' );
		const [ busy, setBusy ] = useState( false );
		const [ error, setError ] = useState( null );
		const send = ( event ) => {
			event.preventDefault();
			setBusy( true );
			setError( null );
			request( 'POST', 'connect', { key } ).then( ( next ) => {
				if ( next.settings.mode === 'full' && ! app.isFull ) {
					// The AWBs were made here before the key was taken out: the whole page comes back
					window.location.assign( app.pageUrl );
					return;
				}
				onDone( next );
			}, ( refused ) => {
				setBusy( false );
				setError( refused );
			} );
		};
		const place = useRef( null );
		useEffect( () => {
			if ( onClose ) {
				// Opened by a button that is gone now
				place.current.querySelector( 'input' ).focus();
			}
			// eslint-disable-next-line react-hooks/exhaustive-deps -- once, when it appears.
		}, [] );
		return h(
			'form',
			{ className: 'ea-key', onSubmit: send, ref: place },
			h( 'ol', null, h( 'li', null, __( 'Open your eAWB account, page Integrations.', 'europarcel-com' ), ' ', h( NewTab, { href: app.keyUrl }, __( 'Open eawb.ro', 'europarcel-com' ) ) ), h( 'li', null, __( 'Copy the API key.', 'europarcel-com' ) ), h( 'li', null, __( 'Paste it here.', 'europarcel-com' ) ) ),
			h( Text, { label: __( 'API key', 'europarcel-com' ), value: key, onChange: setKey, autoComplete: 'off', spellCheck: false } ),
			error && h( Message, { type: 'error' }, error.message ),
			h( 'div', { className: 'ea-acts' }, h( Btn, { type: 'submit', kind: 'main', busy, disabled: ! key.trim() }, __( 'Connect', 'europarcel-com' ) ), onClose && h( Btn, { onClick: onClose }, __( 'Give up', 'europarcel-com' ) ) )
		);
	}

	/** The eAWB account of the shop. */
	function Account( { data, setData, reload } ) {
		const { account } = data;
		const [ open, setOpen ] = useState( false );
		const [ busy, setBusy ] = useState( false );
		const [ error, setError ] = useState( null );
		const [ asking, setAsking ] = useState( false );
		const connected = ( next ) => {
			setOpen( false );
			setData( next );
		};
		const disconnect = () => {
			setBusy( true );
			request( 'POST', 'disconnect' ).then( ( next ) => {
				if ( app.isFull ) {
					// The other screens have nothing to show without the account
					window.location.reload();
					return;
				}
				setData( next );
				setBusy( false );
				setAsking( false );
			}, ( refused ) => {
				setError( refused );
				setBusy( false );
				setAsking( false );
			} );
		};
		/* translators: %s: last characters of the key */
		const ending = h( 'span', null, sprintf( __( 'Key ending in %s', 'europarcel-com' ), data.key_hint ) );
		return h(
			Fold,
			{ title: __( 'eAWB account', 'europarcel-com' ), help: __( 'The shop uses the prices, the wallet and the addresses of this account.', 'europarcel-com' ) },
			error && h( Message, { type: 'error' }, error.message ),
			account.connected &&
				h( 'div', { className: 'ea-line' }, h( 'div', null, h( 'b', null, account.name ), h( State, { step: 'delivered', label: __( 'Connected', 'europarcel-com' ) } ) ), app.canShip && h( 'div', null, h( 'b', null, money( account.balance ) ), h( NewTab, { href: app.walletUrl }, __( 'Add money to the wallet', 'europarcel-com' ) ) ) ),
			account.connected && ! account.has_iban && h( Message, { type: 'warning', actions: h( NewTab, { href: app.accountUrl, kind: 'plain', size: 'small' }, __( 'Open eawb.ro', 'europarcel-com' ) ) }, __( 'The account has no IBAN, so orders with cash on delivery cannot be sent. Add it on eawb.ro.', 'europarcel-com' ) ),
			! account.connected && data.key_hint && ! open && h( Message, { type: 'error', title: __( 'The shop does not reach your eAWB account', 'europarcel-com' ), actions: h( Btn, { size: 'small', busy, onClick: () => { setBusy( true ); reload().then( () => setBusy( false ) ); } }, __( 'Try again', 'europarcel-com' ) ) }, account.error ? account.error.message : '' ),
			open || ( ! account.connected && ! data.key_hint )
				? h( KeyForm, { onDone: connected, onClose: open ? () => setOpen( false ) : null } )
				: data.key_locked
				? h( 'p', { className: 'ea-sub' }, __( 'The key is written in wp-config.php.', 'europarcel-com' ) )
				: h( 'div', { className: 'ea-links' }, ending, h( Act, { onClick: () => setOpen( true ) }, account.connected ? __( 'Use another account', 'europarcel-com' ) : __( 'Use another key', 'europarcel-com' ) ), account.connected && h( Act, { danger: true, onClick: () => setAsking( true ) }, __( 'Disconnect', 'europarcel-com' ) ) ),
			asking && h( Confirm, { title: __( 'Disconnect the eAWB account?', 'europarcel-com' ), yes: __( 'Disconnect', 'europarcel-com' ), danger: true, busy, onYes: disconnect, onNo: () => setAsking( false ) }, h( 'p', null, __( 'AWBs can no longer be made or followed from the shop. The ones already made stay valid on eawb.ro. Your customers can still order: the delivery methods and their prices stay at checkout.', 'europarcel-com' ) ) )
		);
	}

	/** Question before AWBs are made in WooCommerce, or are no longer made there. */
	function ChangePlace( { mode, busy, onYes, onNo } ) {
		return mode === 'full'
			? h(
					Confirm,
					{ title: __( 'Make AWBs in WooCommerce too?', 'europarcel-com' ), yes: __( 'Turn on', 'europarcel-com' ), busy, onYes, onNo },
					h( 'ul', { className: 'ea-names' }, h( 'li', null, __( 'Administrators see the button. You can add other roles in the settings.', 'europarcel-com' ) ), h( 'li', null, __( 'Money is taken from the eAWB wallet only when you press the button.', 'europarcel-com' ) ), h( 'li', null, __( 'You can still make AWBs on eawb.ro, but make each AWB in one place only.', 'europarcel-com' ) ), h( 'li', null, __( 'The phone becomes a required field at checkout, because no courier takes a parcel without it. You can change this in the settings.', 'europarcel-com' ) ) )
			  )
			: h(
					Confirm,
					{ title: __( 'Stop the AWBs from WooCommerce?', 'europarcel-com' ), yes: __( 'Stop them', 'europarcel-com' ), busy, onYes, onNo },
					h( 'p', null, __( 'The AWBs already made stay valid on eawb.ro. The delivery methods stay at checkout, so do not deactivate the plugin.', 'europarcel-com' ) )
			  );
	}

	/** Where the AWBs are made: on eawb.ro as always, or also here. */
	function Place( { data, save, busy } ) {
		const full = data.settings.mode === 'full';
		const [ asking, setAsking ] = useState( '' );
		return h(
			Fold,
			{ title: __( 'Where you make the AWBs', 'europarcel-com' ), help: __( 'The delivery methods and your prices stay the same with both choices.', 'europarcel-com' ) },
			h( Choice, {
				label: __( 'Where you make the AWBs', 'europarcel-com' ),
				hideLabel: true,
				value: full ? 'full' : 'simple',
				onChange: setAsking,
				options: [
					{ value: 'full', label: __( 'Also in WooCommerce', 'europarcel-com' ), help: data.can_ship || full ? __( 'Each order gets a button for the AWB, with the price on it. You print, follow and cancel from here, and the customer sees where the parcel is.', 'europarcel-com' ) : __( 'Only an administrator can turn this on.', 'europarcel-com' ), disabled: ! data.account.connected || ! data.can_ship },
					{ value: 'simple', label: __( 'Only on eawb.ro', 'europarcel-com' ), help: __( 'The orders come into your eAWB account and you make the AWBs there.', 'europarcel-com' ) },
				],
			} ),
			asking && h( ChangePlace, { mode: asking, busy, onYes: () => save( { mode: asking } ).then( () => ( asking === 'full' ? window.location.assign( app.pageUrl ) : window.location.reload() ), () => setAsking( '' ) ), onNo: () => setAsking( '' ) } )
		);
	}

	/** First screen before AWBs are made in WooCommerce: connect the account, then turn them on. */
	function Start( { data, setData, save, busy } ) {
		const [ asking, setAsking ] = useState( false );
		const { connected } = data.account;
		if ( ! connected && data.key_hint ) {
			return null;
		}
		const points = [ __( 'You make the AWB from the order, with the price on the button', 'europarcel-com' ), __( 'You print the labels, follow the parcels and cancel from one page', 'europarcel-com' ), __( 'The customer sees in your shop where the parcel is', 'europarcel-com' ) ];
		return h(
			'div',
			{ className: 'ea-start' },
			h(
				'section',
				{ className: 'ea-hero' },
				h( Shield, { draws: true } ),
				h(
					'div',
					{ className: 'ea-hero__in' },
					h( 'h2', null, connected ? __( 'Send your orders from WooCommerce', 'europarcel-com' ) : __( 'Tie the shop to your eAWB account', 'europarcel-com' ) ),
					h( 'ul', { className: 'ea-start__points' }, points.map( ( text ) => h( 'li', { key: text }, h( Cube, { size: 18 } ), text ) ) ),
					connected
						? h( 'div', { className: 'ea-hero__go' }, h( Btn, { kind: 'pay', size: 'big', disabled: ! data.can_ship, onClick: () => setAsking( true ) }, __( 'Turn it on', 'europarcel-com' ) ), h( 'span', null, data.can_ship ? __( 'It costs nothing. You pay only the AWBs you make.', 'europarcel-com' ) : __( 'Only an administrator can turn this on.', 'europarcel-com' ) ) )
						: h( 'p', null, __( 'You pay nothing now. The couriers, the prices and the wallet are those of your account.', 'europarcel-com' ) )
				)
			),
			! connected && h( 'section', { className: 'ea-card' }, h( Fold, { title: __( 'Connect in three steps', 'europarcel-com' ) }, h( KeyForm, { onDone: setData } ), h( 'p', { className: 'ea-sub' }, __( 'No account yet?', 'europarcel-com' ), ' ', h( NewTab, { href: 'https://www.eawb.ro' }, __( 'Make one for free on eawb.ro', 'europarcel-com' ) ) ) ) ),
			asking && h( ChangePlace, { mode: 'full', busy, onYes: () => save( { mode: 'full' } ).then( () => { window.location.href = app.pageUrl; }, () => setAsking( false ) ), onNo: () => setAsking( false ) } )
		);
	}

	/** Lockers where the shop leaves its parcels, one for each network. */
	function Dropoffs( { data, value, onChange } ) {
		const [ open, setOpen ] = useState( 0 );
		const sender = data.addresses.shipping.find( ( address ) => address.id === data.used_addresses.shipping );
		const bare = ( text ) => text.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase();
		const county = sender ? app.counties.find( ( item ) => bare( item.label ) === bare( sender.county ) ) : null;
		const remove = ( id ) => {
			const left = { ...value };
			delete left[ id ];
			onChange( left );
		};
		return h(
			'div',
			null,
			app.carriers
				.filter( ( carrier ) => carrier.locker )
				.map( ( carrier ) => {
					const chosen = value[ carrier.id ];
					const isOpen = open === carrier.id;
					const word = isOpen ? __( 'Close', 'europarcel-com' ) : chosen ? __( 'Change', 'europarcel-com' ) : __( 'Choose', 'europarcel-com' );
					return h(
						'div',
						{ key: carrier.id, className: 'ea-drop' },
						h(
							'div',
							{ className: 'ea-drop__row' },
							h( Logo, { carrier: carrier.id } ),
							h( 'div', null, h( 'b', null, carrier.locker ), h( 'span', { className: 'ea-sub' }, chosen ? [ chosen.name, chosen.address ].filter( Boolean ).join( ', ' ) : __( 'not used', 'europarcel-com' ) ) ),
							h( Act, { 'aria-expanded': isOpen, 'aria-label': carrier.locker + ': ' + word, onClick: () => setOpen( isOpen ? 0 : carrier.id ) }, word ),
							chosen && h( Act, { danger: true, 'aria-label': carrier.locker + ': ' + __( 'Remove', 'europarcel-com' ), onClick: () => remove( carrier.id ) }, __( 'Remove', 'europarcel-com' ) )
						),
						isOpen &&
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

	/** Whether customers see eAWB at checkout, and what is missing when they do not. */
	function Checkout( { data } ) {
		const { checkout } = data;
		const link = h( Btn, { size: 'small', href: data.zones_url }, __( 'Open the shipping zones', 'europarcel-com' ) );
		if ( checkout.state === 'no_zone' ) {
			return h( Message, { type: 'warning', title: __( 'Your customers do not see eAWB at checkout yet', 'europarcel-com' ), actions: link }, __( 'Open the zone for Romania, press "Add shipping method" and choose eAWB. Check the prices and save.', 'europarcel-com' ) );
		}
		if ( checkout.state === 'empty' ) {
			/* translators: %s: names of shipping zones */
			return h( Message, { type: 'warning', title: __( 'Your customers do not see eAWB at checkout yet', 'europarcel-com' ), actions: link }, sprintf( __( 'eAWB is added to %s, but no courier is saved there. Open the zone, edit eAWB, check the prices and save.', 'europarcel-com' ), checkout.zones.join( ', ' ) ) );
		}
		return h( 'div', { className: 'ea-line' }, h( 'div', null, __( 'Prices, couriers and lockers are set for each shipping zone: open the zone and edit the eAWB method.', 'europarcel-com' ) ), link );
	}

	/** Product, cart and checkout as the customers see them with the settings on the screen, saved or not. */
	function Preview( { now } ) {
		const place = useRef( null );
		const [ views, setViews ] = useState( null );
		const [ error, setError ] = useState( null );
		const [ view, setView ] = useState( 'product' );
		const mine = {};
		[ 'buyer_product', 'buyer_free', 'buyer_estimate', 'buyer_near', 'buyer_open', 'accent', 'prep_days', 'cutoff', 'transit_min', 'transit_max', 'works_saturday', 'open_package' ].forEach( ( name ) => {
			mine[ name ] = now[ name ];
		} );
		// With everything off there is nothing to see, so the preview shows what the shop could have
		const parts = [ 'buyer_product', 'buyer_free', 'buyer_near', 'buyer_open', 'buyer_estimate' ];
		const example = ! parts.some( ( name ) => now[ name ] );
		if ( example ) {
			parts.forEach( ( name ) => {
				mine[ name ] = true;
			} );
		}
		const stamp = JSON.stringify( mine );
		useEffect( () => {
			let here = true;
			const timer = setTimeout( () => request( 'POST', 'settings/preview', { settings: mine } ).then( ( answer ) => { if ( here ) { setViews( answer ); setError( null ); } }, ( refused ) => here && setError( refused ) ), views ? 350 : 0 );
			return () => {
				here = false;
				clearTimeout( timer );
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps -- the stamp holds the settings.
		}, [ stamp ] );
		useEffect( () => {
			if ( ! views || ! place.current ) {
				return;
			}
			// Kept apart from the styles of wp-admin, so it looks like in the shop
			const root = place.current.shadowRoot || place.current.attachShadow( { mode: 'open' } );
			const style = document.createElement( 'link' );
			style.rel = 'stylesheet';
			style.href = views.css;
			const body = document.createElement( 'div' );
			body.style.cssText = 'font: 15px/1.5 -apple-system, "Segoe UI", Roboto, sans-serif; color: #2b2d2f; pointer-events: none';
			body.inert = true;
			body.innerHTML = views[ view ];
			const edges = document.createElement( 'style' );
			edges.textContent = '.preview > :first-child { margin-top: 0 !important } .preview > :last-child { margin-bottom: 0 !important }';
			body.className = 'preview';
			root.replaceChildren( style, edges, body );
		}, [ views, view ] );
		const empty = views && ! views[ view ];
		return h(
			'aside',
			{ className: 'ea-preview' },
			h( 'h3', null, __( 'What the customer sees', 'europarcel-com' ) ),
			h( Segments, { label: __( 'What the customer sees', 'europarcel-com' ), value: view, onChange: setView, options: [ { value: 'product', label: __( 'Product', 'europarcel-com' ) }, { value: 'cart', label: __( 'Cart', 'europarcel-com' ) }, { value: 'checkout', label: __( 'Checkout', 'europarcel-com' ) } ] } ),
			example && h( 'p', { className: 'ea-sub' }, __( 'This is how it looks with all of them turned on.', 'europarcel-com' ) ),
			h(
				'div',
				{ className: 'ea-preview__in' },
				error && h( Message, { type: 'error' }, error.message ),
				! views && ! error && h( Loading ),
				empty && h( 'p', { className: 'ea-sub' }, __( 'Nothing is shown here with these settings.', 'europarcel-com' ) ),
				h( 'div', { ref: place, hidden: ! views || empty } )
			)
		);
	}

	/** What helps the customer decide, before the order. */
	function Shop( { data, now, set, full } ) {
		const days = ( name, label ) => h( NumberField, { label, unit: _n( 'day', 'days', Number( now[ name ] ) || 0, 'europarcel-com' ), value: now[ name ], onChange: ( value ) => set( { [ name ]: Math.round( value ) } ) } );
		return h(
			Fragment,
			null,
			h(
				Fold,
				{ title: __( 'Delivery at checkout', 'europarcel-com' ) },
				h( Checkout, { data } ),
				full &&
					( data.phone_hidden
						? h( Message, { type: 'warning', title: __( 'Your checkout does not ask for the phone', 'europarcel-com' ) }, __( 'No courier takes a parcel without the phone of the customer. Turn the field on in the checkout settings of WooCommerce.', 'europarcel-com' ) )
						: h( Switch, { label: __( 'The phone is required at checkout', 'europarcel-com' ), help: __( 'No courier takes a parcel without it. Turned off, you may have to ask the customer for it after the order.', 'europarcel-com' ), checked: now.phone_required, onChange: ( phone_required ) => set( { phone_required } ) } ) )
			),
			h(
				Fold,
				{ title: __( 'What makes the customer order', 'europarcel-com' ), help: __( 'Everything is off until you turn it on. The preview shows it before you save.', 'europarcel-com' ) },
				h( Switch, { label: __( 'Delivery on the product page', 'europarcel-com' ), help: __( 'How the product arrives and what the delivery costs, under the button that adds it to the cart.', 'europarcel-com' ), checked: now.buyer_product, onChange: ( buyer_product ) => set( { buyer_product } ) } ),
				h( Switch, { label: __( 'How much is left until free delivery', 'europarcel-com' ), help: __( 'In the cart and at checkout, when the cart is close to the limit of the shipping zone.', 'europarcel-com' ), checked: now.buyer_free, onChange: ( buyer_free ) => set( { buyer_free } ) } ),
				h( Switch, { label: __( 'Lockers in the checkout', 'europarcel-com' ), help: __( 'The closest lockers are listed there, and the customer picks one without opening the map.', 'europarcel-com' ), checked: now.buyer_near, onChange: ( buyer_near ) => set( { buyer_near } ) } ),
				h( Switch, { label: __( 'Opening the parcel in front of the courier', 'europarcel-com' ), help: __( 'Shown only for delivery to an address. The option is turned on at your AWBs too. Some couriers charge for it.', 'europarcel-com' ), checked: now.buyer_open, onChange: ( on ) => set( on ? { buyer_open: true, open_package: true } : { buyer_open: false } ) } ),
				h(
					Switch,
					{ label: __( 'When the parcel arrives', 'europarcel-com' ), help: __( 'An estimated interval, on the product, at checkout and in the e-mail with the tracking.', 'europarcel-com' ), checked: now.buyer_estimate, onChange: ( buyer_estimate ) => set( { buyer_estimate } ) },
					now.buyer_estimate &&
						h(
							'div',
							{ className: 'ea-switch__more ea-form' },
							h( 'div', { className: 'ea-fields' }, days( 'prep_days', __( 'You prepare it in', 'europarcel-com' ) ), h( Text, { label: __( 'You prepare today the orders received until', 'europarcel-com' ), type: 'time', value: now.cutoff, onChange: ( cutoff ) => set( { cutoff } ) } ) ),
							h( 'div', { className: 'ea-fields' }, days( 'transit_min', __( 'On the road, at least', 'europarcel-com' ) ), days( 'transit_max', __( 'On the road, at most', 'europarcel-com' ) ) ),
							h( Switch, { label: __( 'You also send on Saturday', 'europarcel-com' ), checked: now.works_saturday, onChange: ( works_saturday ) => set( { works_saturday } ) } ),
							h( 'p', { className: 'ea-sub' }, __( 'Before the holidays the couriers need more time: make the interval longer.', 'europarcel-com' ) )
						)
				)
			),
			h(
				Fold,
				{ title: __( 'Colour', 'europarcel-com' ), help: __( 'The colour of your shop, for the parts that eAWB draws in it.', 'europarcel-com' ) },
				h( 'div', { className: 'ea-colors' }, h( 'input', { type: 'color', 'aria-label': __( 'Colour', 'europarcel-com' ), value: now.accent || '#2b2d2f', onChange: ( event ) => set( { accent: event.target.value } ) } ), now.accent ? h( Act, { onClick: () => set( { accent: '' } ) }, __( 'Take it from the theme', 'europarcel-com' ) ) : h( 'span', { className: 'ea-sub' }, __( 'Taken from the theme', 'europarcel-com' ) ) )
			)
		);
	}

	/** After the order: tracking in the shop and the e-mails. */
	function Customer( { data, now, set } ) {
		return h(
			Fragment,
			null,
			h(
				Fold,
				{ title: __( 'Where the parcel is', 'europarcel-com' ) },
				h( Switch, { label: __( 'Tracking in your shop', 'europarcel-com' ), help: __( 'A tracking page, "Your delivery" on the order, in My account and in the shop e-mails.', 'europarcel-com' ), checked: now.customer_tracking, onChange: ( customer_tracking ) => set( { customer_tracking } ) } ),
				now.customer_tracking && h( 'div', { className: 'ea-fields' }, h( Text, { label: __( 'Phone shown to the customer', 'europarcel-com' ), type: 'tel', value: now.contact_phone, onChange: ( contact_phone ) => set( { contact_phone } ) } ), h( Text, { label: __( 'E-mail shown to the customer', 'europarcel-com' ), type: 'email', value: now.contact_email, onChange: ( contact_email ) => set( { contact_email } ) } ) ),
				now.customer_tracking && h( 'p', { className: 'ea-sub' }, __( 'You can add the tracking page to the menu of your shop, from Pages.', 'europarcel-com' ) )
			),
			h(
				Fold,
				null,
				h( Choice, {
					label: __( 'Who writes to the customer when the parcel leaves?', 'europarcel-com' ),
					value: now.shop_writes ? 'shop' : 'eawb',
					onChange: ( value ) => set( { shop_writes: value === 'shop' } ),
					options: [
						{ value: 'shop', label: __( 'My shop', 'europarcel-com' ), help: __( 'One e-mail with the look of your shop, when the courier takes the parcel. eAWB then stops its own e-mail for the AWBs made here.', 'europarcel-com' ) },
						{ value: 'eawb', label: __( 'eAWB', 'europarcel-com' ), help: data.account.eawb_emails_recipient === false ? __( 'This e-mail is turned off in your eAWB account, so the customer gets none.', 'europarcel-com' ) : __( 'One e-mail with the tracking, sent by eAWB when the courier takes the parcel.', 'europarcel-com' ) },
					],
				} ),
				h( Act, { href: data.emails_url }, __( 'Change the texts of the e-mails', 'europarcel-com' ) )
			)
		);
	}

	/** Couriers and how the parcels reach them. */
	function Couriers( { data, now, set } ) {
		const { addresses, used_addresses: used } = data;
		const options = ( type ) => addresses[ type ].map( ( address ) => ( { value: String( address.id ), label: [ address.title, address.text ].filter( Boolean ).join( ', ' ) } ) );
		const field = ( type, name, label ) =>
			addresses[ type ].length
				? h( Pick, { label, value: String( addresses[ type ].some( ( address ) => address.id === now[ name ] ) ? now[ name ] : used[ type ] || '' ), options: options( type ), onChange: ( value ) => set( { [ name ]: Number( value ) } ) } )
				: h( Message, { type: 'warning', actions: h( NewTab, { href: app.accountUrl, kind: 'plain', size: 'small' }, __( 'Open eawb.ro', 'europarcel-com' ) ) }, type === 'shipping' ? __( 'The account has no sender address. Add it on eawb.ro, then open this page again.', 'europarcel-com' ) : __( 'The account has no billing address. Add it on eawb.ro, then open this page again.', 'europarcel-com' ) );
		return h(
			Fragment,
			null,
			h(
				Fold,
				{ title: __( 'How parcels leave you', 'europarcel-com' ), help: __( 'It can be changed at each order.', 'europarcel-com' ) },
				h( Segments, { label: __( 'How parcels leave you', 'europarcel-com' ), value: now.handover, onChange: ( handover ) => set( { handover } ), options: [ { value: 'door', icon: 'truck', label: __( 'The courier comes to me', 'europarcel-com' ) }, { value: 'locker', icon: 'package-open', label: __( 'I take them to a locker', 'europarcel-com' ) } ] } ),
				now.handover === 'locker' && ! Object.keys( now.dropoff_lockers || {} ).length && h( Message, { type: 'warning' }, __( 'Choose at least one locker below. Until then, the AWBs are made with the courier coming to you.', 'europarcel-com' ) ),
				h( 'div', { className: 'ea-fields' }, field( 'shipping', 'sender_address_id', __( 'Sender address', 'europarcel-com' ) ), field( 'billing', 'billing_address_id', __( 'Billing address', 'europarcel-com' ) ) )
			),
			h( Fold, { title: __( 'Lockers where you leave parcels', 'europarcel-com' ), help: __( 'Choose one only for the couriers where you leave parcels yourself. It is usually cheaper than calling the courier.', 'europarcel-com' ) }, h( Dropoffs, { data, value: now.dropoff_lockers || {}, onChange: ( dropoff_lockers ) => set( { dropoff_lockers } ) } ) ),
			h(
				Fold,
				{ title: __( 'Couriers', 'europarcel-com' ) },
				h( Pick, { label: __( 'Proposed first', 'europarcel-com' ), value: String( now.preferred_carrier || 0 ), options: [ { value: '0', label: __( 'The cheapest', 'europarcel-com' ) } ].concat( app.carriers.map( ( carrier ) => ( { value: String( carrier.id ), label: carrier.name } ) ) ), onChange: ( value ) => set( { preferred_carrier: Number( value ) } ) } ),
				h( Checks, { label: __( 'Couriers you want to see', 'europarcel-com' ), help: __( 'With none ticked you see all of them.', 'europarcel-com' ), options: app.carriers.map( ( carrier ) => ( { value: carrier.id, label: carrier.name } ) ), value: now.carriers, onChange: ( carriers ) => set( { carriers } ) } )
			)
		);
	}

	/** Size of the parcels, the label, cash on delivery and the usual options. */
	function Parcels( { data, now, set } ) {
		const box = ( name, label, unit ) => h( NumberField, { label, unit, value: now[ name ], onChange: ( value ) => set( { [ name ]: value } ) } );
		return h(
			Fragment,
			null,
			h(
				Fold,
				{ title: __( 'Usual parcel', 'europarcel-com' ), help: __( 'Weight and size come from the products. These values are used when a product has none.', 'europarcel-com' ) },
				h( 'div', { className: 'ea-fields ea-fields--four' }, box( 'default_weight', __( 'Weight', 'europarcel-com' ), 'kg' ), box( 'default_length', __( 'Length', 'europarcel-com' ), 'cm' ), box( 'default_width', __( 'Width', 'europarcel-com' ), 'cm' ), box( 'default_height', __( 'Height', 'europarcel-com' ), 'cm' ) )
			),
			h(
				Fold,
				{ title: __( 'Label', 'europarcel-com' ) },
				h( Segments, { label: __( 'Label size', 'europarcel-com' ), value: now.label_format, onChange: ( label_format ) => set( { label_format } ), options: [ { value: 'A6', label: __( 'A6, for label printers', 'europarcel-com' ) }, { value: 'A4', label: __( 'A4, for usual printers', 'europarcel-com' ) } ] } ),
				h( Pick, { label: __( 'Contents written on the label', 'europarcel-com' ), value: now.content_mode, options: [ { value: 'products', label: __( 'Names of the products', 'europarcel-com' ) }, { value: 'categories', label: __( 'Categories of the products', 'europarcel-com' ) }, { value: 'text', label: __( 'The same text for all', 'europarcel-com' ) } ], onChange: ( content_mode ) => set( { content_mode } ) } ),
				now.content_mode === 'text' && h( Text, { label: __( 'Text', 'europarcel-com' ), value: now.content_text, maxLength: 100, onChange: ( content_text ) => set( { content_text } ) } )
			),
			h(
				Fold,
				{ title: __( 'Cash on delivery and options', 'europarcel-com' ), help: __( 'Used at each new AWB. They can be changed at each order.', 'europarcel-com' ) },
				h( Checks, { label: __( 'Payment methods paid at delivery', 'europarcel-com' ), options: data.gateways, value: now.cod_gateways, onChange: ( cod_gateways ) => set( { cod_gateways } ) } ),
				h( Switch, { label: __( 'The customer may open the parcel before paying', 'europarcel-com' ), help: __( 'Only for delivery to an address. Some couriers charge for it.', 'europarcel-com' ), checked: now.open_package, onChange: ( on ) => set( on ? { open_package: true } : { open_package: false, buyer_open: false } ) } ),
				h( Switch, { label: __( 'SMS to the customer when the courier takes the parcel', 'europarcel-com' ), help: __( 'Free.', 'europarcel-com' ), checked: now.sms_recipient, onChange: ( sms_recipient ) => set( { sms_recipient } ) } ),
				h( Switch, { label: __( 'Insure the parcels for the value of the order', 'europarcel-com' ), help: __( 'It adds to the price of the AWB.', 'europarcel-com' ), checked: now.insurance === 'order', onChange: ( on ) => set( { insurance: on ? 'order' : 'none' } ) } )
			)
		);
	}

	/** What happens without a click. */
	function Automatic( { data, now, set } ) {
		const statuses = [ { value: '', label: __( 'Stays the same', 'europarcel-com' ) } ].concat( data.statuses );
		const after = ( name, label ) => h( Pick, { label, value: now[ name ], options: statuses, onChange: ( value ) => set( { [ name ]: value } ) } );
		return h(
			Fragment,
			null,
			h(
				Fold,
				{ title: __( 'AWB by itself', 'europarcel-com' ), help: __( 'Off by default. Turn it on after a few AWBs made by hand look right.', 'europarcel-com' ) },
				h(
					Switch,
					{ label: __( 'Make the AWB when an order becomes ready to ship', 'europarcel-com' ), checked: now.auto_create, onChange: ( auto_create ) => set( { auto_create } ) },
					now.auto_create &&
						h(
							'div',
							{ className: 'ea-switch__more ea-form' },
							h( Message, { type: 'warning' }, __( 'Each AWB is paid from the wallet at once, without a click. Orders with something to correct wait for you in the list.', 'europarcel-com' ) ),
							h( NumberField, { label: __( 'Only if the AWB costs at most', 'europarcel-com' ), unit: 'lei', help: __( 'Left empty, there is no limit.', 'europarcel-com' ), value: now.auto_max_price, onChange: ( price, typed ) => ( price || ! typed.trim() ) && set( { auto_max_price: price || '' } ) } ),
							h( Switch, { label: __( 'Also for orders paid at delivery', 'europarcel-com' ), help: __( 'These are the ones customers refuse most often.', 'europarcel-com' ), checked: ! now.auto_skip_cod, onChange: ( on ) => set( { auto_skip_cod: ! on } ) } )
						)
				)
			),
			h(
				Fold,
				{ title: __( 'Order status', 'europarcel-com' ), help: __( 'The status is yours. eAWB changes it only if you ask for it here.', 'europarcel-com' ) },
				h( Checks, { label: __( 'Orders shown as ready to ship', 'europarcel-com' ), options: data.statuses.filter( ( status ) => ! [ 'cancelled', 'refunded', 'failed', 'checkout-draft' ].includes( status.value ) ), value: now.ready_statuses, onChange: ( ready_statuses ) => set( { ready_statuses } ) } ),
				h( 'div', { className: 'ea-fields' }, after( 'status_after_awb', __( 'After the AWB is made', 'europarcel-com' ) ), after( 'status_after_pickup', __( 'After the courier takes the parcel', 'europarcel-com' ) ), after( 'status_after_delivery', __( 'After the delivery', 'europarcel-com' ) ) ),
				( now.status_after_awb || now.status_after_pickup || now.status_after_delivery ) && h( Message, { type: 'warning' }, __( 'A new status can start other things in your shop: the invoice, e-mails to the customer, stock.', 'europarcel-com' ) )
			)
		);
	}

	/** Rate of a currency, with four decimals. */
	function RateField( { currency, value, onChange } ) {
		const [ text, setText ] = useState( value ? String( value ).replace( '.', ',' ) : '' );
		return h( Text, { label: '1 ' + currency, unit: 'lei', inputMode: 'decimal', value: text, onChange: ( typed ) => { setText( typed ); onChange( toNumber( typed ) ); } } );
	}

	/** Needed only by shops that sell in another currency or outside Romania. */
	function Abroad( { now, set } ) {
		return h(
			Fragment,
			null,
			h(
				Fold,
				{ title: __( 'Other currencies', 'europarcel-com' ), help: __( 'The AWBs are paid in lei. This is the rate used to turn the order total into lei.', 'europarcel-com' ) },
				h( Choice, { label: __( 'Rate', 'europarcel-com' ), hideLabel: true, value: now.rate_source, onChange: ( rate_source ) => set( { rate_source } ), options: [ { value: 'bnr', label: __( 'National Bank of Romania, every day', 'europarcel-com' ) }, { value: 'manual', label: __( 'My own rate', 'europarcel-com' ) } ] } ),
				now.rate_source === 'manual' && h( 'div', { className: 'ea-fields ea-fields--four' }, app.currencies.map( ( currency ) => h( RateField, { key: currency, currency, value: now.manual_rates[ currency ], onChange: ( rate ) => set( { manual_rates: { ...now.manual_rates, [ currency ]: rate } } ) } ) ) )
			),
			h(
				Fold,
				{ title: __( 'Customs', 'europarcel-com' ), help: __( 'Outside the European Union the parcel needs a customs declaration. These values fill it in; the code of each product is written on the product, tab Shipping.', 'europarcel-com' ) },
				h( 'div', { className: 'ea-fields ea-fields--level' }, h( Text, { label: __( 'EORI number', 'europarcel-com' ), value: now.eori, onChange: ( eori ) => set( { eori } ) } ), h( Text, { label: __( 'VAT number', 'europarcel-com' ), value: now.vat_number, onChange: ( vat_number ) => set( { vat_number } ) } ), h( Text, { label: __( 'Customs code (HS) when the product has none', 'europarcel-com' ), value: now.default_hs_code, inputMode: 'numeric', onChange: ( default_hs_code ) => set( { default_hs_code } ) } ), h( Pick, { label: __( 'Products usually made in', 'europarcel-com' ), value: now.default_origin, options: app.countries, onChange: ( default_origin ) => set( { default_origin } ) } ) )
			)
		);
	}

	/** Who can spend the money of the wallet and what stays after the plugin is deleted. */
	function Team( { data, now, set, full } ) {
		return h(
			Fragment,
			null,
			full && h( Fold, { title: __( 'Who can make AWBs', 'europarcel-com' ), help: __( 'Making an AWB spends money. Everybody who sees the orders can print labels and follow parcels.', 'europarcel-com' ) }, h( Checks, { label: __( 'Roles that can make and cancel AWBs', 'europarcel-com' ), options: data.roles, value: now.ship_roles, locked: 'administrator', disabled: ! data.can_set_roles, help: data.can_set_roles ? '' : __( 'Only an administrator can change this.', 'europarcel-com' ), onChange: ( ship_roles ) => set( { ship_roles } ) } ) ),
			h( Fold, { title: __( 'If you delete the plugin', 'europarcel-com' ), help: __( 'The API key is always deleted.', 'europarcel-com' ) }, h( Switch, { label: __( 'Delete all its data too', 'europarcel-com' ), help: __( 'Prices and names of the delivery methods, the list of AWBs and these settings. The AWBs stay in your eAWB account.', 'europarcel-com' ), checked: now.delete_data, onChange: ( delete_data ) => set( { delete_data } ) } ) )
		);
	}

	/** Parts of the settings: name, words, sign, whether they need the AWBs made here. */
	const PARTS = [
		[ 'account', __( 'Account and place of work', 'europarcel-com' ), 'wallet', false ],
		[ 'shop', __( 'In the shop', 'europarcel-com' ), 'store', false ],
		[ 'customer', __( 'After the order', 'europarcel-com' ), 'users', true ],
		[ 'handover', __( 'Couriers and lockers', 'europarcel-com' ), 'truck', true ],
		[ 'parcel', __( 'Parcels and labels', 'europarcel-com' ), 'package', true ],
		[ 'automatic', __( 'Automatic', 'europarcel-com' ), 'zap', true ],
		[ 'abroad', __( 'Abroad', 'europarcel-com' ), 'globe', true ],
		[ 'team', __( 'Access and data', 'europarcel-com' ), 'shield-check', false ],
	];

	/** The whole screen; nothing is saved until the button at the bottom is pressed. */
	function Settings( { setAccount, before } ) {
		const [ data, keep ] = useState( null );
		const [ changes, setChanges ] = useState( {} );
		const [ busy, setBusy ] = useState( false );
		const [ error, setError ] = useState( null );
		const [ saved, setSaved ] = useState( false );
		const [ part, setPart ] = useState( window.location.hash.slice( 1 ) );
		const setData = ( next ) => {
			keep( next );
			if ( setAccount ) {
				setAccount( next.account );
			}
		};
		const load = () => request( 'GET', 'settings' ).then( ( next ) => { setData( next ); setError( null ); }, setError );
		const dirty = Object.keys( changes ).length > 0;
		useEffect( () => {
			load();
			const move = () => setPart( window.location.hash.slice( 1 ) );
			window.addEventListener( 'hashchange', move );
			return () => window.removeEventListener( 'hashchange', move );
			// eslint-disable-next-line react-hooks/exhaustive-deps -- once.
		}, [] );
		useEffect( () => {
			const stay = ( event ) => event.preventDefault();
			ui.unsaved = dirty;
			if ( dirty ) {
				window.addEventListener( 'beforeunload', stay );
			}
			return () => {
				ui.unsaved = false;
				window.removeEventListener( 'beforeunload', stay );
			};
		}, [ dirty ] );
		useEffect( () => {
			const timer = saved ? setTimeout( () => setSaved( false ), 4000 ) : 0;
			return () => clearTimeout( timer );
		}, [ saved ] );
		useReturn( load );

		const title = h( 'div', { className: 'ea-title' }, h( 'h2', null, __( 'Settings', 'europarcel-com' ) ) );
		if ( ! data ) {
			return h( Fragment, null, ! before && title, error ? h( Message, { type: 'error', actions: h( Btn, { size: 'small', onClick: load }, __( 'Try again', 'europarcel-com' ) ) }, error.message ) : h( Loading ) );
		}
		const now = { ...data.settings, ...changes };
		if ( Array.isArray( now.manual_rates ) ) {
			now.manual_rates = {};
		}
		const set = ( added ) => {
			setSaved( false );
			setChanges( ( earlier ) => ( { ...earlier, ...added } ) );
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
		// What was changed while the answer was on its way stays unsaved
		const saveAll = () => {
			const sent = changes;
			save( sent ).then(
				() => {
					setChanges( ( earlier ) => Object.fromEntries( Object.entries( earlier ).filter( ( [ name, value ] ) => sent[ name ] !== value ) ) );
					setSaved( true );
				},
				() => {}
			);
		};
		const full = data.settings.mode === 'full';
		const parts = PARTS.filter( ( item ) => ! item[ 3 ] || ( full && data.account.connected ) );
		const open = parts.some( ( item ) => item[ 0 ] === part ) ? part : 'account';
		const show = ( name ) => {
			window.history.replaceState( null, '', '#' + name );
			setPart( name );
		};
		const props = { data, now, set, full };
		const bodies = {
			account: () => h( Fragment, null, h( Account, { data, setData, reload: load } ), h( Place, { data, save, busy } ) ),
			shop: () => h( Shop, props ),
			customer: () => h( Customer, props ),
			handover: () => h( Couriers, props ),
			parcel: () => h( Parcels, props ),
			automatic: () => h( Automatic, props ),
			abroad: () => h( Abroad, props ),
			team: () => h( Team, props ),
		};
		const started = data.account.connected || data.key_hint;
		return h(
			Fragment,
			null,
			before && h( before, { data, setData, save, busy } ),
			( ! before || started ) && title,
			! data.can_change && h( Message, { title: __( 'You can see these settings, but not change them', 'europarcel-com' ) }, __( 'They decide what is paid from the eAWB wallet, and your role cannot make AWBs. Ask an administrator.', 'europarcel-com' ) ),
			! data.same_site &&
				h(
					Message,
					{ type: 'warning', title: __( 'Copy of the shop. AWBs are stopped here.', 'europarcel-com' ), actions: h( Btn, { size: 'small', busy, onClick: () => request( 'POST', 'confirm-site' ).then( setData, setError ) }, __( 'Turn AWBs on here', 'europarcel-com' ) ) },
					__( 'The shop has another address than the one where you turned AWBs on. If this is a test copy, leave it like this. If you moved the shop to another domain, turn them on.', 'europarcel-com' )
				),
			( ! before || started ) &&
				h(
					'div',
					{ className: 'ea-set' + ( open === 'shop' ? ' ea-set--shop' : '' ) },
					h( 'nav', { className: 'ea-side', 'aria-label': __( 'Settings', 'europarcel-com' ) }, parts.map( ( [ name, label, icon ] ) => h( 'button', { key: name, type: 'button', 'aria-current': name === open ? 'page' : undefined, onClick: () => show( name ) }, h( Icon, { name: icon } ), label ) ) ),
					h(
						'div',
						null,
						h( 'fieldset', { className: 'ea-card', disabled: ! data.can_change }, h( 'legend', { className: 'screen-reader-text' }, parts.find( ( item ) => item[ 0 ] === open )[ 1 ] ), bodies[ open ]() ),
						( dirty || saved || error ) &&
							h(
								'div',
								{ className: 'ea-save' },
								h( 'div', { role: 'status' }, error ? h( State, { step: 'problem', label: error.message } ) : dirty ? __( 'You have changes that are not saved.', 'europarcel-com' ) : h( State, { step: 'delivered', label: __( 'Saved.', 'europarcel-com' ) } ) ),
								dirty && h( Btn, { disabled: busy, onClick: () => { setChanges( {} ); setError( null ); } }, __( 'Give up', 'europarcel-com' ) ),
								dirty && h( Btn, { kind: 'main', busy, onClick: saveAll }, __( 'Save changes', 'europarcel-com' ) )
							)
					),
					open === 'shop' && h( Preview, { now } )
				)
		);
	}

	Object.assign( ui, { Settings, Start } );
	ui.mount( 'europarcel-settings', () => h( Settings, { before: app.isFull ? null : Start } ) );
} )( window.wp );
