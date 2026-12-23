/**
 * Cart and checkout blocks: the chosen locker and its button under the delivery methods.
 *
 * @package Europarcel
 * @since   2.0.0
 */
( function () {
	'use strict';

	const { createElement: h, Fragment, useEffect, useRef, useState } = wp.element;
	const { __ } = wp.i18n;
	const { useDispatch, useSelect } = wp.data;
	const { ExperimentalOrderMeta, ExperimentalOrderShippingPackages, extensionCartUpdate } = wc.blocksCheckout;
	const SPACE = 'europarcel-com';
	const ERROR = 'europarcel-locker';
	const { codGateways } = wc.wcSettings.getSetting( SPACE + '_data', { codGateways: [] } );

	const update = ( data ) => extensionCartUpdate( { namespace: SPACE, data } );

	/** Chosen locker: logo, name and address. */
	function Chosen( { locker } ) {
		return h( 'div', { className: 'europarcel-chosen' }, locker.logo && h( 'img', { src: locker.logo, alt: locker.network, width: 48, height: 24 } ), h( 'div', null, h( 'strong', null, locker.name ), h( 'span', null, locker.address ) ) );
	}

	function Locker( { view } ) {
		const [ busy, setBusy ] = useState( false );
		const [ refused, setRefused ] = useState( '' );
		const missing = ! view.locker ? __( 'Please select a delivery locker before placing your order.', 'europarcel-com' ) : view.question;
		const box = useRef( null );
		const { setValidationErrors, clearValidationError } = useDispatch( 'wc/store/validation' );
		const error = useSelect( ( select ) => select( 'wc/store/validation' ).getValidationError( ERROR ), [] );

		// The order is stopped in the browser with the message next to the button; the server checks again
		useEffect( () => {
			if ( ! missing ) {
				return undefined;
			}
			setValidationErrors( { [ ERROR ]: { message: missing, hidden: true } } );
			// The checkout scrolls to the first wrong field, but a locker is not a field; other wrong fields go first
			const placed = ( event ) => {
				if ( event.target.closest( '.wc-block-components-checkout-place-order-button' ) ) {
					setTimeout( () => {
						const button = box.current && box.current.querySelector( 'button' );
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
		}, [ missing ] );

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
		const shown = refused || ( error && ! error.hidden && ! view.question ? error.message : '' );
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
		return h( Fragment, null, view && codGateways.length > 0 && h( Payment, { priced: view.cod } ), view && view.instance > 0 && h( Locker, { view } ) );
	}

	/** Under the total of the cart: the locker chosen before, only to be seen. */
	function Cart( { extensions, context } ) {
		const view = extensions && extensions[ SPACE ];
		return context === 'woocommerce/cart' && view && view.locker ? h( 'div', { className: 'europarcel-locker-box' }, h( Chosen, { locker: view.locker } ) ) : null;
	}

	wp.plugins.registerPlugin( 'europarcel-com', {
		scope: 'woocommerce-checkout',
		render: () => h( Fragment, null, h( ExperimentalOrderShippingPackages, null, h( Checkout ) ), h( ExperimentalOrderMeta, null, h( Cart ) ) ),
	} );
} )();
