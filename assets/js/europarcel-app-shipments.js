/**
 * The parcels that already have an AWB and the money that comes back from them
 *
 * @package Europarcel
 */
( function ( wp ) {
	'use strict';

	const ui = window.europarcelUi;
	const { app, h, Fragment, useState, useEffect, request, money, sheetUrl } = ui;
	const { Icon, Shield, Cube, Logo, Btn, LabelsBtn, Act, Message, Loading, NewTab, Copy, Tick, Pick, Dialog, State, Shipment, Write } = ui;
	const { __, _n, _x, sprintf } = wp.i18n;

	/** How far a parcel is on its way, from 1 to 4; 0 when it did not leave. */
	const FAR = { picked: 1, transit: 2, delivery: 3, locker: 3, delivered: 4 };

	/** Way of a parcel in four parts. The words above it say the same thing. */
	function Progress( { step } ) {
		if ( ! FAR[ step ] && step !== 'problem' ) {
			return null;
		}
		return h( 'span', { className: 'ea-prog ea-prog--' + ( FAR[ step ] || 'bad' ), 'aria-hidden': true }, h( 'i' ), h( 'i' ), h( 'i' ), h( 'i' ) );
	}

	/** A parcel over the page: what happens with it and what can be done. */
	function ShipmentWindow( { shipment, onClose, onChange } ) {
		return h(
			Dialog,
			{
				title: h( Fragment, null, shipment.awb || shipment.carrier_name, ' ', shipment.awb && h( Copy, { text: shipment.awb, label: __( 'Copy the AWB', 'europarcel-com' ) } ) ),
				sub: shipment.order ? '#' + shipment.order.number + ' · ' + shipment.order.customer : shipment.carrier_name,
				look: 'side',
				className: 'ea-dialog--dark',
				onClose,
				top: h( 'div', { className: 'ea-band' }, h( Logo, { carrier: shipment.carrier_id } ), h( 'div', null, h( State, { step: shipment.step, label: shipment.label } ), shipment.status_text && shipment.status_text !== shipment.label && h( 'p', { className: 'ea-sub' }, [ shipment.status_at, shipment.status_text ].filter( Boolean ).join( ': ' ) ) ), h( Shield ) ),
			},
			h( Shipment, {
				shipment,
				look: 'side',
				onChange: ( next, wallet ) => {
					if ( next ) {
						onChange( next, wallet );
					} else {
						// The AWB was taken off its order
						onChange( null );
					}
				},
			} )
		);
	}

	/** The one thing that a parcel asks for, when there is one. */
	function RowAct( { shipment, write } ) {
		const { step, order } = shipment;
		if ( step === 'created' && shipment.can_print ) {
			return h( Btn, { size: 'small', icon: 'printer', href: shipment.label_url, tab: true }, shipment.printed_at ? __( 'Again', 'europarcel-com' ) : __( 'Print', 'europarcel-com' ) );
		}
		if ( step === 'problem' && order && order.phone && ! shipment.comes_back ) {
			return h( Btn, { size: 'small', icon: 'phone', href: 'tel:' + order.phone, title: order.phone }, __( 'Call', 'europarcel-com' ) );
		}
		if ( [ 'locker', 'problem' ].includes( step ) && order && ( order.phone || order.email ) ) {
			return h( Btn, { size: 'small', icon: 'message-square', onClick: () => write( shipment ) }, __( 'Write', 'europarcel-com' ) );
		}
		return null;
	}

	/** A parcel of the list. */
	function Ship( { shipment, picked, onPick, open, write } ) {
		const { order } = shipment;
		const when = shipment.status_at || shipment.created_at;
		return h(
			'li',
			{ className: 'ea-ship' + ( picked ? ' is-picked' : '' ) },
			/* translators: %s: AWB number */
			onPick && h( Tick, { alone: true, label: sprintf( __( 'Choose the AWB %s', 'europarcel-com' ), shipment.awb ), checked: picked, disabled: ! shipment.can_print, onChange: onPick } ),
			h( Logo, { carrier: shipment.carrier_id } ),
			h( 'div', { className: 'ea-ship__who' }, h( 'button', { type: 'button', className: 'ea-ship__open', onClick: () => open( shipment ) }, h( 'b', null, order ? order.customer : __( 'Deleted order', 'europarcel-com' ) ) ), h( 'small', null, [ order && '#' + order.number, order && order.town ].filter( Boolean ).join( ' · ' ) ) ),
			h( 'div', { className: 'ea-ship__awb' }, h( 'b', null, shipment.awb || __( 'No number yet', 'europarcel-com' ) ), h( 'small', null, shipment.source === 'eawb' ? __( 'made on eawb.ro', 'europarcel-com' ) : shipment.carrier_name ) ),
			h( 'div', { className: 'ea-ship__state' }, h( State, { step: shipment.step, label: shipment.label } ), FAR[ shipment.step ] || shipment.step === 'problem' ? h( Progress, { step: shipment.step } ) : h( 'small', null, when ) ),
			h( 'div', { className: 'ea-ship__cod' }, shipment.cod_amount > 0 && h( Fragment, null, h( 'b', null, money( shipment.cod_amount ) ), h( 'small', null, __( 'cash on delivery', 'europarcel-com' ) ) ) ),
			h( 'div', { className: 'ea-ship__act' }, h( RowAct, { shipment, write } ) )
		);
	}

	const FILTERS = [
		[ '', __( 'All', 'europarcel-com' ) ],
		[ 'ready', __( 'To hand over', 'europarcel-com' ) ],
		[ 'moving', __( 'On the way', 'europarcel-com' ) ],
		[ 'locker', __( 'In the locker', 'europarcel-com' ) ],
		[ 'attention', __( 'With problems', 'europarcel-com' ) ],
		[ 'delivered', _x( 'Delivered', 'several parcels', 'europarcel-com' ) ],
		[ 'cancelled', _x( 'Cancelled', 'several parcels', 'europarcel-com' ) ],
	];

	/** Labels asked for from the orders list of WooCommerce. */
	function Asked() {
		const address = new URLSearchParams( window.location.search );
		const [ ask, setAsk ] = useState( { print: address.get( 'print' ) || '', without: Number( address.get( 'without' ) ) || 0 } );
		if ( ! ask.print ) {
			return null;
		}
		const ids = ask.print === 'none' ? [] : ask.print.split( ',' );
		const close = () => {
			window.history.replaceState( null, '', app.pageUrl + '&tab=shipments' );
			setAsk( { print: '' } );
		};
		/* translators: %d: number of orders */
		const without = ask.without > 0 && sprintf( _n( '%d of the chosen orders has no AWB yet.', '%d of the chosen orders have no AWB yet.', ask.without, 'europarcel-com' ), ask.without );
		return h(
			Message,
			{
				type: ids.length ? 'success' : 'warning',
				/* translators: %d: number of labels */
				title: ids.length ? sprintf( _n( '%d label is ready to print', '%d labels are ready to print', ids.length, 'europarcel-com' ), ids.length ) : __( 'None of the chosen orders has a label to print', 'europarcel-com' ),
				actions: h( Fragment, null, ids.length > 0 && h( LabelsBtn, { ids, kind: 'main', size: 'small' }, __( 'Print', 'europarcel-com' ) ), h( Btn, { size: 'small', onClick: close }, __( 'Close', 'europarcel-com' ) ) ),
			},
			without
		);
	}

	/** All the AWBs of the shop. */
	function Shipments( { open, turn } ) {
		const [ group, setGroup ] = useState( '' );
		const [ page, setPage ] = useState( 1 );
		const [ list, setList ] = useState( null );
		const [ error, setError ] = useState( null );
		const [ again, setAgain ] = useState( 0 );
		const [ picked, setPicked ] = useState( [] );
		const [ writing, setWriting ] = useState( null );
		useEffect( () => {
			let here = true;
			setError( null );
			request( 'GET', 'shipments', { group, page } ).then( ( answer ) => here && setList( { ...answer, group } ), ( refused ) => here && setError( refused ) );
			return () => {
				here = false;
			};
		}, [ group, page, turn, again ] );
		const choose = ( name ) => {
			setGroup( name );
			setPage( 1 );
			setPicked( [] );
		};
		if ( error ) {
			return h( Message, { type: 'error', title: __( 'The shipments could not be read', 'europarcel-com' ), actions: h( Btn, { size: 'small', onClick: () => setAgain( again + 1 ) }, __( 'Try again', 'europarcel-com' ) ) }, error.message );
		}
		if ( ! list ) {
			return h( Loading );
		}
		const counts = { ...list.counts, '': Object.values( list.counts ).reduce( ( all, count ) => all + count, 0 ) };
		if ( ! counts[ '' ] ) {
			return h( Fragment, null, h( Asked ), h( 'section', { className: 'ea-card ea-nothing' }, h( Cube, { size: 40 } ), h( 'div', null, h( 'h2', null, __( 'No AWB yet', 'europarcel-com' ) ), h( 'p', null, __( 'The AWBs made here appear in this list, with their labels and where the parcels are.', 'europarcel-com' ) ) ) ) );
		}
		const printable = list.items.filter( ( shipment ) => shipment.can_print ).map( ( shipment ) => shipment.id );
		const canPick = printable.length > 0;
		// Also from the other pages of the list
		const chosen = picked.filter( ( id ) => list.printable.includes( id ) );
		const isPageChosen = canPick && printable.every( ( id ) => chosen.includes( id ) );
		const first = ( page - 1 ) * 25 + 1;
		return h(
			Fragment,
			null,
			h( 'div', { className: 'ea-title' }, h( 'h2', null, __( 'Shipments', 'europarcel-com' ) ), h( 'div', { className: 'ea-title__end' }, h( Btn, { size: 'small', icon: 'download', href: app.sheetUrl + '&type=csv&group=' + group }, __( 'Download for Excel', 'europarcel-com' ) ) ) ),
			h( Asked ),
			h(
				'div',
				{ className: 'ea-filters', role: 'group', 'aria-label': __( 'Show', 'europarcel-com' ) },
				FILTERS.filter( ( [ name ] ) => ! name || counts[ name ] > 0 || name === group ).map( ( [ name, label ] ) => h( 'button', { key: name, type: 'button', className: 'ea-filter' + ( name === group ? ' is-on' : '' ), 'aria-pressed': name === group, onClick: () => choose( name ) }, label, h( 'b', null, counts[ name ] ) ) )
			),
			h(
				'section',
				{ className: 'ea-card ea-ships' + ( canPick ? '' : ' ea-ships--still' ), 'aria-busy': list.group !== group },
				canPick &&
					h(
						'div',
						{ className: 'ea-ships__top' },
						h( 'label', null, h( Tick, { label: __( 'Choose all the labels of this page', 'europarcel-com' ), checked: isPageChosen, some: chosen.length > 0 && ! isPageChosen, onChange: ( on ) => setPicked( on ? [ ...new Set( chosen.concat( printable ) ) ] : [] ) } ), h( 'span', null, chosen.length ? /* translators: %d: number of parcels */ sprintf( _n( '%d chosen', '%d chosen', chosen.length, 'europarcel-com' ), chosen.length ) : __( 'Choose all', 'europarcel-com' ) ) ),
						chosen.length > 0 && h( 'div', { className: 'ea-acts' }, h( LabelsBtn, { ids: chosen, size: 'small', kind: 'main' }, /* translators: %d: number of labels */ sprintf( _n( 'Print %d label', 'Print %d labels', chosen.length, 'europarcel-com' ), chosen.length ) ), h( Btn, { size: 'small', icon: 'clipboard-list', href: sheetUrl( 'handover', chosen ), tab: true }, __( 'Handover list', 'europarcel-com' ) ), h( Btn, { size: 'small', icon: 'list-checks', href: sheetUrl( 'pick', chosen ), tab: true }, __( 'List of products', 'europarcel-com' ) ) ),
						/* translators: %d: number of parcels */
						isPageChosen && list.printable.length > chosen.length && h( Act, { onClick: () => setPicked( list.printable ) }, sprintf( __( 'Choose all %d, from all the pages', 'europarcel-com' ), list.printable.length ) )
					),
				h( 'ul', null, list.items.map( ( shipment ) => h( Ship, { key: shipment.id, shipment, open, write: setWriting, picked: chosen.includes( shipment.id ), onPick: canPick ? ( on ) => setPicked( on ? chosen.concat( [ shipment.id ] ) : chosen.filter( ( id ) => id !== shipment.id ) ) : null } ) ) ),
				list.pages > 1 &&
					h(
						'div',
						{ className: 'ea-pages' },
						h( Btn, { size: 'small', icon: 'arrow-left', disabled: page < 2, onClick: () => setPage( page - 1 ) }, __( 'Newer', 'europarcel-com' ) ),
						/* translators: 1: first row, 2: last row, 3: all rows */
						h( 'span', { role: 'status' }, sprintf( __( '%1$d to %2$d of %3$d', 'europarcel-com' ), first, first + list.items.length - 1, list.total ) ),
						h( Btn, { size: 'small', iconAfter: 'arrow-right', disabled: page >= list.pages, onClick: () => setPage( page + 1 ) }, __( 'Older', 'europarcel-com' ) )
					)
			),
			writing && h( Write, { shipment: writing, onClose: () => setWriting( null ) } )
		);
	}

	/** What the parcels of a month cost, next to what the customers paid for them. */
	function Month() {
		const [ month, setMonth ] = useState( '' );
		const [ data, setData ] = useState( null );
		const [ error, setError ] = useState( null );
		useEffect( () => {
			setError( null );
			request( 'GET', 'results', month ? { month } : {} ).then( setData, setError );
		}, [ month ] );
		if ( error ) {
			return h( Message, { type: 'error' }, error.message );
		}
		if ( ! data ) {
			return h( Loading );
		}
		const { parcels, cost, buyers, compared, carriers } = data;
		const left = buyers - cost;
		const lines = [];
		if ( parcels ) {
			/* translators: %d: number of parcels */
			lines.push( sprintf( _n( 'You made %d AWB', 'You made %d AWBs', parcels, 'europarcel-com' ), parcels ) + ( data.to_locker ? ', ' + /* translators: %d: number of parcels */ sprintf( _n( '%d of them to a locker', '%d of them to lockers', data.to_locker, 'europarcel-com' ), data.to_locker ) : '' ) + '. ' + /* translators: %d: number of parcels */ sprintf( _n( '%d arrived', '%d arrived', data.delivered, 'europarcel-com' ), data.delivered ) + ( data.returned ? ', ' + /* translators: %d: number of parcels */ sprintf( _n( '%d came back', '%d came back', data.returned, 'europarcel-com' ), data.returned ) : '' ) + '.' );
		}
		return h(
			'section',
			{ className: 'ea-card' },
			h( 'header', null, h( 'h2', null, /* translators: %s: name of a month */ sprintf( __( 'Parcels in %s', 'europarcel-com' ), data.name ) ), data.months.length > 1 && h( Pick, { label: __( 'Month', 'europarcel-com' ), hideLabel: true, value: data.month, options: data.months, onChange: setMonth } ) ),
			h(
				'div',
				{ className: 'ea-month' },
				parcels ? h( 'p', { className: 'ea-month__sum' }, lines ) : h( 'p', { className: 'ea-sub' }, __( 'No AWB made in the shop this month.', 'europarcel-com' ) ),
				compared > 0 &&
					h(
						'p',
						{ className: 'ea-month__sum' },
						/* translators: 1: paid by customers, 2: paid by the shop */
						sprintf( __( 'The customers pay %1$s for delivery, the AWBs cost %2$s.', 'europarcel-com' ), money( buyers ), money( cost ) ),
						' ',
						h( 'b', null, left >= 0 ? /* translators: %s: amount */ sprintf( __( '%s stay with you.', 'europarcel-com' ), money( left ) ) : /* translators: %s: amount */ sprintf( __( 'You pay the difference of %s.', 'europarcel-com' ), money( -left ) ) )
					),
				compared > 0 && h( 'p', { className: 'ea-sub' }, compared < parcels ? /* translators: 1: parcels with known prices, 2: all parcels */ sprintf( __( 'Counted for %1$d of %2$d parcels. Weight corrections and returns are not included.', 'europarcel-com' ), compared, parcels ) : __( 'Weight corrections and returns are not included.', 'europarcel-com' ) ),
				carriers.length > 0 &&
					h(
						'table',
						{ className: 'ea-table' },
						h( 'thead', null, h( 'tr', null, h( 'th', { scope: 'col' }, __( 'Courier', 'europarcel-com' ) ), h( 'th', { scope: 'col', className: 'is-number' }, __( 'Parcels', 'europarcel-com' ) ), h( 'th', { scope: 'col', className: 'is-number' }, __( 'Average price', 'europarcel-com' ) ), h( 'th', { scope: 'col', className: 'is-number' }, __( 'Days on the road', 'europarcel-com' ) ), h( 'th', { scope: 'col', className: 'is-number' }, __( 'Came back', 'europarcel-com' ) ) ) ),
						h( 'tbody', null, carriers.map( ( carrier ) => h( 'tr', { key: carrier.carrier_id }, h( 'td', null, h( 'span', { className: 'ea-carrier' }, h( Logo, { carrier: carrier.carrier_id } ), carrier.name ) ), h( 'td', { className: 'is-number', 'data-label': __( 'parcels:', 'europarcel-com' ) }, carrier.count ), h( 'td', { className: 'is-number', 'data-label': __( 'on average:', 'europarcel-com' ) }, carrier.price === null ? '-' : money( carrier.price ) ), h( 'td', { className: 'is-number', 'data-label': __( 'days on the road:', 'europarcel-com' ) }, carrier.days === null ? h( 'span', { className: 'ea-sub' }, __( 'too few to say', 'europarcel-com' ) ) : ui.plain( carrier.days ) ), h( 'td', { className: 'is-number', 'data-label': __( 'came back:', 'europarcel-com' ) }, carrier.returned ) ) ) )
					)
			)
		);
	}

	/** Cash on delivery: what comes, what came and from which parcels. */
	function Money( { open, setAccount } ) {
		const [ data, setData ] = useState( null );
		const [ error, setError ] = useState( null );
		const [ busy, setBusy ] = useState( false );
		const [ all, setAll ] = useState( false );
		const read = ( fresh ) => {
			setBusy( true );
			setError( null );
			return request( 'GET', 'money', fresh ? { fresh: 1 } : {} ).then(
				( answer ) => {
					setData( answer );
					setAccount( answer.account );
					setBusy( false );
				},
				( refused ) => {
					setError( refused );
					setBusy( false );
				}
			);
		};
		useEffect( () => {
			read();
			// eslint-disable-next-line react-hooks/exhaustive-deps -- once, when the screen opens.
		}, [] );
		const title = h( 'div', { className: 'ea-title' }, h( 'h2', null, __( 'Money', 'europarcel-com' ) ) );
		if ( ! data ) {
			return h( Fragment, null, title, error ? h( Message, { type: 'error', actions: h( Btn, { size: 'small', onClick: () => read() }, __( 'Try again', 'europarcel-com' ) ) }, error.message ) : h( Loading, null, __( 'Asking eAWB about the cash on delivery...', 'europarcel-com' ) ) );
		}
		const { sums, parcels, payouts } = data;
		const refused = error || data.error;
		const shown = all ? parcels : parcels.slice( 0, 8 );
		const nothing = ! sums.due_count && ! sums.moving_count && ! payouts.length;
		return h(
			Fragment,
			null,
			title,
			refused && h( Message, { type: 'warning', title: __( 'eAWB did not answer, so the amounts can be old', 'europarcel-com' ) }, refused.message ),
			nothing
				? h( 'section', { className: 'ea-card ea-nothing' }, h( Cube, { size: 40 } ), h( 'div', null, h( 'h2', null, __( 'No cash on delivery now', 'europarcel-com' ) ), h( 'p', null, __( 'When a customer pays the courier, you see here how much comes back to you and when it reached your account.', 'europarcel-com' ) ) ) )
				: h(
						'div',
						{ className: 'ea-money' },
						h(
							'section',
							{ className: 'ea-due' },
							h( Shield ),
							h( 'h3', null, __( 'Delivered, not in your account yet', 'europarcel-com' ) ),
							h( 'p', { className: 'ea-big' }, money( sums.due ) ),
							/* translators: %d: number of parcels */
							h( 'p', { className: 'ea-sub' }, sprintf( _n( 'from %d parcel', 'from %d parcels', sums.due_count, 'europarcel-com' ), sums.due_count ) ),
							/* translators: 1: amount, 2: number of parcels */
							sums.moving_count > 0 && h( 'p', { className: 'ea-due__more' }, sprintf( _n( '%1$s more at %2$d parcel still on the road', '%1$s more at %2$d parcels still on the road', sums.moving_count, 'europarcel-com' ), money( sums.moving ), sums.moving_count ) ),
							h( 'div', { className: 'ea-links' }, h( Act, { disabled: busy, onClick: () => read( true ) }, busy ? __( 'Updating...', 'europarcel-com' ) : __( 'Update', 'europarcel-com' ) ), sums.read_at && h( 'span', { className: 'ea-sub' }, /* translators: %s: day and hour */ sprintf( __( 'Read from eAWB on %s', 'europarcel-com' ), sums.read_at ) ) )
						),
						h(
							'section',
							{ className: 'ea-card' },
							h( 'header', null, h( 'h2', null, __( 'Bank transfers from eAWB', 'europarcel-com' ) ), h( NewTab, { href: app.codUrl }, __( 'All on eawb.ro', 'europarcel-com' ) ) ),
							payouts.length
								? h( 'ul', { className: 'ea-rows' }, payouts.slice( 0, 5 ).map( ( payout ) => h( 'li', { key: payout.id }, h( 'div', null, h( 'b', null, payout.date || payout.label ), h( 'small', null, [ payout.date && payout.label, payout.iban && /* translators: %s: last digits of the IBAN */ sprintf( __( 'IBAN ending in %s', 'europarcel-com' ), payout.iban ), payout.parcels > 0 && /* translators: %d: number of parcels */ sprintf( _n( '%d parcel from this shop', '%d parcels from this shop', payout.parcels, 'europarcel-com' ), payout.parcels ) ].filter( Boolean ).join( ' · ' ) ) ), h( 'b', null, money( payout.amount, payout.currency ) ) ) ) )
								: h( 'p', { className: 'ea-month ea-sub' }, __( 'No transfer yet. The first one appears here after the courier hands over the money.', 'europarcel-com' ) )
						)
				  ),
			parcels.length > 0 &&
				h(
					'section',
					{ className: 'ea-card' },
					h( 'header', null, h( 'h2', null, __( 'Parcels whose money comes', 'europarcel-com' ) ) ),
					h( 'ul', { className: 'ea-rows' }, shown.map( ( shipment ) => h( 'li', { key: shipment.id }, h( Logo, { carrier: shipment.carrier_id } ), h( 'div', null, h( Act, { onClick: () => open( shipment ) }, shipment.order ? '#' + shipment.order.number + ' ' + shipment.order.customer : shipment.awb ), h( 'small', null, /* translators: %s: day */ sprintf( __( 'delivered on %s', 'europarcel-com' ), shipment.status_at ) ) ), h( 'span', { className: shipment.cod_wrong ? 'ea-state ea-state--bad' : 'ea-sub' }, shipment.cod_wrong && h( Icon, { name: 'octagon-alert', size: 18 } ), shipment.cod_label ), h( 'b', { className: 'ea-strong' }, money( shipment.cod_amount ) ) ) ) ),
					parcels.length > shown.length && h( 'div', { className: 'ea-month' }, h( Act, { onClick: () => setAll( true ) }, /* translators: %d: number of parcels */ sprintf( __( 'Show all %d', 'europarcel-com' ), parcels.length ), h( Icon, { name: 'chevron-down', size: 18 } ) ) )
				),
			h( Month )
		);
	}

	Object.assign( ui, { ShipmentWindow, Shipments, Money } );
} )( window.wp );
