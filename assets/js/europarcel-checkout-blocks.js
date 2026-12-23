/**
 * Cart and checkout blocks: the chosen locker and its button under the delivery methods.
 *
 * @package Europarcel
 * @since   2.0.0
 */
( function () {
	'use strict';

	const { createElement: h, Fragment, useEffect, useRef, useState } = wp.element;
	const { __, sprintf } = wp.i18n;
	const { useDispatch, useSelect } = wp.data;
	const { ExperimentalOrderMeta, ExperimentalOrderShippingPackages, extensionCartUpdate } = wc.blocksCheckout;
	const SPACE = 'europarcel-com';
	const ERROR = 'europarcel-locker';
	const { codGateways, livePrice } = wc.wcSettings.getSetting( SPACE + '_data', { codGateways: [], livePrice: false } );

	const NONE = __( 'Please select a delivery locker before placing your order.', 'europarcel-com' );

	const update = ( data ) => extensionCartUpdate( { namespace: SPACE, data } );

	/** Chosen locker: logo, name and address. */
	function Chosen( { locker } ) {
		return h( 'div', { className: 'europarcel-chosen' }, locker.logo && h( 'img', { src: locker.logo, alt: locker.network, width: 48, height: 24 } ), h( 'div', null, h( 'strong', null, locker.name ), h( 'span', null, locker.address ) ) );
	}

	/** Stops the order in the browser, with the message next to what is missing; the server checks again. Returns the message once the customer tried. */
	function useStop( missing, box, field ) {
		const { setValidationErrors, clearValidationError } = useDispatch( 'wc/store/validation' );
		const error = useSelect( ( select ) => select( 'wc/store/validation' ).getValidationError( ERROR ), [] );
		useEffect( () => {
			if ( ! missing ) {
				return undefined;
			}
			setValidationErrors( { [ ERROR ]: { message: missing, hidden: true } } );
			// The checkout scrolls to the first wrong field, but a locker is not a field; other wrong fields go first
			const placed = ( event ) => {
				if ( event.target.closest( '.wc-block-components-checkout-place-order-button' ) ) {
					setTimeout( () => {
						const button = box.current && box.current.querySelector( field );
						if ( button && ! document.querySelector( '.wc-block-checkout .has-error input, .wc-block-checkout .has-error select' ) ) {
							box.current.scrollIntoView( { block: 'center' } );
							button.focus( { preventScroll: true } );
						}
					}, 300 );
				}
			};
			document.addEventListener( 'click', placed, true );
			return () => {
				document.removeEventListener( 'click', placed, true );
				clearValidationError( ERROR );
			};
		}, [ missing, field ] );

		return error && ! error.hidden ? error.message : '';
	}

	function Locker( { view } ) {
		const [ busy, setBusy ] = useState( false );
		const [ refused, setRefused ] = useState( '' );
		const box = useRef( null );
		const stopped = useStop( ! view.locker ? NONE : view.question, box, 'button' );

		const keep = () => {
			setBusy( true );
			setRefused( '' );
			update( { action: 'keep' } ).then( () => {
				setBusy( false );
				// The question is gone together with its button; who already went to another field stays there
				setTimeout( () => {
					const button = box.current && box.current.querySelector( 'button' );
					const active = document.activeElement;
					if ( button && ( ! active || active === document.body || box.current.contains( active ) ) ) {
						button.focus( { preventScroll: true } );
					}
				} );
			}, ( answer ) => {
				setBusy( false );
				setRefused( answer.message );
			} );
		};
		const open = () => window.europarcelLockers.open( view, ( locker ) => update( { action: 'choose', ...locker } ) );
		const button = ( label, onClick, first ) => h( 'button', { type: 'button', className: 'wc-block-components-button wp-element-button europarcel-button' + ( first ? ' contained' : ' outlined' ), onClick, disabled: busy, id: first ? ERROR : undefined }, h( 'span', { className: 'wc-block-components-button__text' }, label ) );
		const shown = refused || ( view.question ? '' : stopped );
		return h(
			'div',
			{ className: 'europarcel-locker-box' + ( shown ? ' has-error' : '' ), ref: box },
			view.locker && h( Chosen, { locker: view.locker } ),
			view.question && h( 'p', { className: 'europarcel-question', role: 'alert' }, view.question ),
			shown && h( 'p', { className: 'europarcel-question', role: 'alert' }, shown ),
			view.question
				? h( 'div', { className: 'europarcel-buttons' }, button( __( 'Keep the locker', 'europarcel-com' ), keep ), button( __( 'Choose another', 'europarcel-com' ), open, true ) )
				: button( view.locker ? __( 'Change the locker', 'europarcel-com' ) : __( 'Choose the locker', 'europarcel-com' ), open, ! view.locker )
		);
	}

	/** The lockers near the customer, the question about an address that moved and the phone where the code comes. */
	function Near( { view } ) {
		const box = useRef( null );
		const list = useRef( null );
		const [ busy, setBusy ] = useState( false );
		const [ refused, setRefused ] = useState( '' );
		const { setShippingAddress, setBillingAddress, selectShippingRate } = useDispatch( 'wc/store/cart' );
		const method = useSelect( ( select ) => select( 'wc/store/payment' ).getActivePaymentMethod(), [] );
		const shown = { ...view, cod: codGateways.includes( method ) };
		const phones = useSelect( ( select ) => {
			const { shippingAddress, billingAddress } = select( 'wc/store/cart' ).getCustomerData();
			return [ ( shippingAddress && shippingAddress.phone ) || '', ( billingAddress && billingAddress.phone ) || '' ];
		}, [] );
		const phone = phones[ 0 ] || phones[ 1 ];
		const hasPhone = window.europarcelLockers.isMobile( phone );
		// Asked for here once, the field stays, or it would go away while the customer types in it
		const [ asked, setAsked ] = useState( ! hasPhone );
		useEffect( () => {
			if ( ! hasPhone ) {
				setAsked( true );
			}
		}, [ hasPhone ] );
		const missing = ( ! view.locker && NONE ) || view.question || ( ! hasPhone && __( 'Write your mobile phone number: the code that opens the locker comes there.', 'europarcel-com' ) ) || '';
		const stopped = useStop( missing, box, view.locker && ! view.question ? 'input[type="tel"]' : 'input' );

		useEffect( () => {
			window.europarcelLockers.near( list.current, shown, ( locker ) => {
				setRefused( '' );
				return update( { action: 'choose', ...locker } );
			}, ( home ) => selectShippingRate( home.id, home.package ).then( () => {
				// The lockers are gone together with the button that was pressed
				const rate = document.querySelector( '.wc-block-checkout input[type="radio"][value="' + home.id + '"]' );
				if ( rate ) {
					rate.focus( { preventScroll: true } );
				}
			} ) );
		}, [ JSON.stringify( shown ) ] );

		const keep = () => {
			setBusy( true );
			setRefused( '' );
			update( { action: 'keep' } ).then( () => setBusy( false ), ( answer ) => {
				setBusy( false );
				setRefused( answer.message );
			} );
		};
		const write = ( event ) => {
			setShippingAddress( { phone: event.target.value } );
			if ( phones[ 1 ] === '' || phones[ 1 ] === phones[ 0 ] ) {
				setBillingAddress( { phone: event.target.value } );
			}
		};
		const isPhone = view.locker && ! view.question && ! hasPhone;
		const message = refused || ( view.question ? '' : stopped );
		return h(
			'div',
			{ className: 'eawb-near-all', ref: box },
			h( 'div', { ref: list } ),
			( view.question || message ) && h(
				'div',
				{ className: 'eawb-near' },
				h( 'div', { className: 'eawb-near__ask' + ( view.question && ! refused ? '' : ' is-error' ), role: 'alert' }, h( 'p', null, refused || view.question || message ), view.question && h( 'button', { type: 'button', className: 'eawb-near__link', onClick: keep, disabled: busy }, __( 'Keep the locker', 'europarcel-com' ) ) )
			),
			h(
				'div',
				{ className: 'eawb-near' },
				asked
					? h( 'div', { className: 'eawb-near__phone' }, h( 'label', { htmlFor: 'eawb-phone' }, __( 'Mobile phone', 'europarcel-com' ) ), h( 'input', { id: 'eawb-phone', type: 'tel', autoComplete: 'tel', value: phone, onChange: write, required: true, 'aria-describedby': 'eawb-phone-why', 'aria-invalid': Boolean( isPhone && stopped ) } ), h( 'small', { id: 'eawb-phone-why' }, __( 'The code that opens the locker comes here.', 'europarcel-com' ) ) )
					/* translators: %s: phone number */
					: h( 'p', { className: 'eawb-near__code' }, h( Icon, { name: 'smartphone', size: 18 } ), sprintf( __( 'The code that opens the locker comes to %s.', 'europarcel-com' ), phone ) )
			)
		);
	}

	function Icon( { name, size } ) {
		const holder = useRef( null );
		useEffect( () => holder.current.replaceChildren( window.europarcelLockers.icon( name, size ) ), [ name ] );
		return h( 'span', { ref: holder } );
	}

	/** How much is left until free delivery. */
	function Free( { free } ) {
		return h( 'div', { className: 'eawb-b' }, h( 'div', { className: 'eawb-free' + ( free.done ? ' is-done' : '' ) }, h( 'p', null, free.done && h( Icon, { name: 'check', size: 18 } ), free.text ) ) );
	}

	/** With the eAWB price at checkout, payment at delivery has another price. */
	function Payment( { priced } ) {
		const method = useSelect( ( select ) => select( 'wc/store/payment' ).getActivePaymentMethod(), [] );
		const sent = useRef( '' );
		useEffect( () => {
			// Sent once for each choice, so a shop that refuses it is not asked forever
			if ( method && codGateways.includes( method ) !== priced && sent.current !== method ) {
				sent.current = method;
				update( { action: 'payment', method } ).catch( () => {} );
			}
		}, [ method, priced ] );
		return null;
	}

	/** Under the delivery methods of the checkout; the slot gives the cart data of the shop. */
	function Checkout( { extensions, context } ) {
		if ( context !== 'woocommerce/checkout' ) {
			return null;
		}
		const view = extensions && extensions[ SPACE ];
		return h( Fragment, null, view && livePrice && codGateways.length > 0 && h( Payment, { priced: view.cod } ), view && view.instance > 0 && h( view.near ? Near : Locker, { view } ), view && view.free && h( Free, { free: view.free } ) );
	}

	/** Under the total of the cart: the days of delivery, free delivery and the locker chosen before, only to be seen. */
	function Cart( { extensions, context } ) {
		const view = extensions && extensions[ SPACE ];
		if ( context !== 'woocommerce/cart' || ! view ) {
			return null;
		}
		return h( Fragment, null, view.days && h( 'p', { className: 'eawb-rate eawb-rate--cart' }, view.days ), view.free && h( Free, { free: view.free } ), view.locker && h( 'div', { className: 'europarcel-locker-box' }, h( Chosen, { locker: view.locker } ) ) );
	}

	wp.plugins.registerPlugin( 'europarcel-com', {
		scope: 'woocommerce-checkout',
		render: () => h( Fragment, null, h( ExperimentalOrderShippingPackages, null, h( Checkout ) ), h( ExperimentalOrderMeta, null, h( Cart ) ) ),
	} );
} )();
