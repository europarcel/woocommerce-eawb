/**
 * Product page: keeps the delivery box right for the cart, the quantity and the variation.
 *
 * The page may come from a cache, so what depends on the customer or on the hour is asked for
 * again. A visitor with an empty cart on a fresh page asks for nothing.
 *
 * @package Europarcel
 * @since   2.0.0
 */
( function () {
	'use strict';

	document.querySelectorAll( '[data-eawb-product]' ).forEach( ( box ) => {
		const form = box.parentNode.querySelector( 'form.cart' ) || document.querySelector( 'form.cart' );
		const { eawbProduct, url, until, free } = box.dataset;
		let variation = 0;
		let timer;
		let last = '';

		function read() {
			const quantity = form && form.querySelector( 'input.qty' );
			const query = new URLSearchParams( { product_id: variation || eawbProduct, quantity: ( quantity && parseInt( quantity.value, 10 ) ) || 1 } ).toString();
			if ( query === last ) {
				return;
			}
			last = query;
			fetch( url + ( url.includes( '?' ) ? '&' : '?' ) + query, { credentials: 'same-origin' } )
				.then( ( answer ) => answer.json() )
				.then( ( answer ) => {
					// Only the last question counts, and the box never disappears under the customer
					if ( answer.success && answer.data.html && query === last ) {
						box.innerHTML = answer.data.html;
					}
				} )
				.catch( () => {} );
		}

		function later() {
			clearTimeout( timer );
			timer = setTimeout( read, 350 );
		}

		if ( ( free === '1' && document.cookie.includes( 'woocommerce_items_in_cart=1' ) ) || ( Number( until ) && Date.now() / 1000 > Number( until ) ) ) {
			read();
		}
		if ( free === '1' && form ) {
			form.addEventListener( 'input', ( event ) => event.target.matches( 'input.qty' ) && later() );
			form.addEventListener( 'change', ( event ) => event.target.matches( 'input.qty' ) && later() );
		}
		// WooCommerce tells about variations with jQuery events
		if ( window.jQuery && form && form.classList.contains( 'variations_form' ) ) {
			window.jQuery( form ).on( 'found_variation', ( event, found ) => {
				variation = found.variation_id;
				later();
			} ).on( 'reset_data', () => {
				if ( variation ) {
					variation = 0;
					later();
				}
			} );
		}
	} );
} )();
