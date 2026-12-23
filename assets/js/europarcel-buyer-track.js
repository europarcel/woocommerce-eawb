/**
 * Tracking page: copy the AWB and send the link.
 *
 * Without this script the page has everything else: the link to send opens as a page.
 *
 * @package Europarcel
 * @since   2.0.0
 */
( function () {
	'use strict';

	const status = document.querySelector( '[data-eawb-status]' );

	function copy( text ) {
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text );
		}
		// Shops without https have no clipboard
		const field = document.createElement( 'textarea' );
		field.value = text;
		field.setAttribute( 'readonly', '' );
		field.style.position = 'fixed';
		field.style.opacity = '0';
		document.body.append( field );
		field.select();
		const done = document.execCommand( 'copy' );
		field.remove();
		return done ? Promise.resolve() : Promise.reject( new Error() );
	}

	/** The button says for a moment what happened, without a change of its size. */
	function say( button, text ) {
		const label = button.querySelector( 'span' );
		if ( ! label.dataset.text ) {
			label.dataset.text = label.textContent;
		}
		button.style.minWidth = button.offsetWidth + 'px';
		label.textContent = text;
		if ( status ) {
			status.textContent = text;
		}
		clearTimeout( button.eawbTimer );
		button.eawbTimer = setTimeout( () => {
			label.textContent = label.dataset.text;
			if ( status ) {
				status.textContent = '';
			}
		}, 2500 );
	}

	document.querySelectorAll( '[data-eawb-copy]' ).forEach( ( button ) => {
		button.hidden = false;
		button.addEventListener( 'click', () => copy( button.dataset.eawbCopy ).then( () => say( button, button.dataset.eawbDone ), () => {} ) );
	} );

	document.querySelectorAll( '[data-eawb-share]' ).forEach( ( link ) => {
		link.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			const copied = () => copy( link.href ).then( () => say( link, link.dataset.eawbShare ), () => window.location.assign( link.href ) );
			if ( navigator.share && window.matchMedia( '(pointer: coarse)' ).matches ) {
				navigator.share( { title: document.title, url: link.href } ).catch( ( error ) => error.name !== 'AbortError' && copied() );
			} else {
				copied();
			}
		} );
	} );
} )();
