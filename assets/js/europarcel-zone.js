/**
 * Shipping zone settings: what is added to the eAWB price is seen only when the customer pays that price,
 * and a method that was never saved can be saved as it is.
 *
 * @package Europarcel
 * @since   2.0.0
 */
( function () {
	'use strict';

	const mode = document.querySelector( '[name$="_price_mode"]' );
	if ( ! mode ) {
		return;
	}
	const rows = [ 'percent', 'amount', 'round' ].map( ( name ) => document.querySelector( `[name$="_live_${ name }"]` ).closest( 'tr' ) );
	const show = () => rows.forEach( ( row ) => {
		row.hidden = mode.value !== 'live';
	} );
	mode.addEventListener( 'change', show );
	show();

	// WooCommerce keeps the button off until a field changes, also when the proposed values are fine
	if ( document.querySelector( '.europarcel-never-saved' ) ) {
		document.querySelectorAll( '.woocommerce-save-button' ).forEach( ( button ) => {
			button.disabled = false;
		} );
	}
} )();
