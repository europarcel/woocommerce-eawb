/**
 * Classic checkout: opens the locker dialog and saves the choice.
 *
 * The row with the locker is drawn by the server at every change of the checkout.
 *
 * @package Europarcel
 * @since   2.0.0
 */
( function ( $ ) {
	'use strict';

	const { __ } = wp.i18n;
	const data = window.europarcelLockersData;
	const cod = window.europarcelCheckoutData.codGateways;
	let focus = false;
	let wasCod = null;

	/** Send a change to the shop; the promise fails with the message for the customer. */
	function send( action, values ) {
		return new Promise( ( resolve, reject ) => {
			$.post( data.ajaxUrl, { action, security: data.nonce, ...values } ).then(
				() => {
					focus = true;
					$( document.body ).trigger( 'update_checkout' );
					resolve();
				},
				( answer ) => {
					const said = answer.responseJSON && answer.responseJSON.data;
					reject( new Error( ( said && said.message ) || __( 'The locker could not be saved. Please choose it again.', 'europarcel-com' ) ) );
				}
			);
		} );
	}

	$( document.body ).on( 'click', '.europarcel-locker-row .europarcel-choose', function () {
		const view = JSON.parse( this.closest( '[data-europarcel-locker]' ).dataset.europarcelLocker );
		window.europarcelLockers.open( view, ( locker ) => send( 'europarcelcomwc_update_locker_shipping', locker ) );
	} );

	$( document.body ).on( 'click', '.europarcel-locker-row .europarcel-keep', function () {
		this.disabled = true;
		send( 'europarcelcomwc_keep_locker', {} ).catch( ( error ) => {
			this.disabled = false;
			// The question of the row becomes the error, once
			const question = this.parentNode.querySelector( '.europarcel-question' );
			if ( question ) {
				question.textContent = error.message;
			}
		} );
	} );

	// The row was drawn again, so the keyboard goes back to its button
	$( document.body ).on( 'updated_checkout', () => {
		const button = document.querySelector( '.europarcel-locker-row .europarcel-choose' );
		if ( focus && button ) {
			button.focus( { preventScroll: true } );
		}
		focus = false;
	} );

	// With the eAWB price at checkout, payment at delivery has another price
	$( document.body ).on( 'payment_method_selected', () => {
		if ( ! cod.length ) {
			return;
		}
		const isCod = cod.includes( $( 'input[name="payment_method"]:checked' ).val() );
		if ( wasCod !== null && wasCod !== isCod ) {
			$( document.body ).trigger( 'update_checkout' );
		}
		wasCod = isCod;
	} );
} )( jQuery );
