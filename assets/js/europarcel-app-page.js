/**
 * The eAWB page: orders to ship, with one run for many AWBs, and all the shipments
 *
 * @package Europarcel
 */
( function ( wp ) {
	'use strict';

	const ui = window.europarcelUi;
	const { app, h, Fragment, useState, useEffect, useRef, useMemo, request, money, useReturn } = ui;
	const { Logo, Message, Loading, NewTab, Copy, State, OrderBox, Shipment, Fix, addressLine, weightLine, problems, offerName, lockerName, customsMissing, noOffer } = ui;
	const { __, _n, sprintf } = wp.i18n;
	const { Button, DropdownMenu, Modal, TextControl } = wp.components;

	const address = new URLSearchParams( window.location.search );
	/** How many prices are asked at the same time. */
	const PRICES_AT_ONCE = 4;

	/** Offer of a row: the one chosen in the list, else the one proposed. */
	function offerOf( row ) {
		const offers = row.quotes ? row.quotes.offers : [];
		return offers.find( ( offer ) => offer.key === row.chosen ) || offers.find( ( offer ) => offer.key === row.quotes.recommended ) || offers[ 0 ];
	}

	/** What stops a row from getting its AWB, empty when it is ready. */
	function stopOf( row ) {
		if ( row.checking ) {
			return 'checking';
		}
		if ( row.queue && row.queue.state === 'waiting' ) {
			return 'waiting';
		}
		if ( problems( row.draft, row.quotes_error ).length ) {
			return 'fix';
		}
		if ( ! row.quotes ) {
			return row.quotes_error ? 'error' : 'price';
		}
		const offer = offerOf( row );
		if ( ! offer ) {
			return 'offer';
		}
		return offer.needs_customs && customsMissing( row.draft ) ? 'customs' : '';
	}

	/** Whether a refusal means that eAWB itself does not answer, so the other orders would get the same one. */
	function isDown( refused ) {
		return refused.lost || [ 'no_answer', 'unreachable', 'not_connected' ].includes( refused.code );
	}

	/**
	 * Ask again a little later while eAWB says that there were too many requests in a minute
	 *
	 * @param {Function} ask   Makes the request.
	 * @param {number}   tries How many times more.
	 * @return {Promise<Object>} Answer.
	 */
	function patiently( ask, tries = 6 ) {
		return ask().catch( ( refused ) => {
			if ( refused.code !== 'http_429' || ! tries ) {
				throw refused;
			}
			return new Promise( ( done ) => setTimeout( done, 15000 ) ).then( () => patiently( ask, tries - 1 ) );
		} );
	}

	/** What a run did with an order, from how the order looks after it. */
	function outcome( view ) {
		if ( view.shipments.some( ( shipment ) => shipment.step !== 'cancelled' ) ) {
			return 'made';
		}
		return view.checking || ( view.queue && view.queue.state === 'waiting' ) ? 'checking' : 'failed';
	}

	/** Checkbox of a list row, or of all of them. */
	function Tick( { label, checked, some, disabled, onChange } ) {
		const place = useRef( null );
		useEffect( () => {
			place.current.indeterminate = !! some;
		}, [ some ] );
		return h( 'input', { ref: place, type: 'checkbox', 'aria-label': label, checked, disabled, onChange: ( event ) => onChange( event.target.checked ) } );
	}

	/** Money of the wallet, at the top of the page. */
	function WalletLine( { account } ) {
		if ( ! account ) {
			return null;
		}
		if ( ! account.connected ) {
			return h( Message, { type: 'error', actions: h( 'a', { href: app.settingsUrl, className: 'button' }, __( 'Open the settings', 'europarcel-com' ) ) }, account.error ? account.error.message : __( 'The shop is not connected to eAWB.', 'europarcel-com' ) );
		}
		return h( 'p', { className: 'europarcel-wallet' }, __( 'eAWB wallet:', 'europarcel-com' ), ' ', h( 'strong', null, money( account.balance ) ), ' ', h( NewTab, { href: app.walletUrl }, __( 'Add money', 'europarcel-com' ) ) );
	}

	/** Orders that wait for an AWB. */
	function Ready( { account, setAccount, openShipments } ) {
		const only = address.get( 'orders' ) || '';
		const [ rows, setRows ] = useState( null );
		const [ info, setInfo ] = useState( { more: false, have_awb: 0 } );
		const [ error, setError ] = useState( null );
		const [ picked, setPicked ] = useState( {} );
		const [ open, setOpen ] = useState( 0 );
		const [ fixing, setFixing ] = useState( 0 );
		const [ saving, setSaving ] = useState( 0 );
		const [ run, setRun ] = useState( null );
		const [ results, setResults ] = useState( null );
		const [ trouble, setTrouble ] = useState( null );
		const [ down, setDown ] = useState( null );
		const here = useRef( true );

		const change = ( id, added ) => setRows( ( before ) => before && before.map( ( row ) => ( row.order.id === id ? { ...row, ...added } : row ) ) );

		const price = ( list ) => {
			setDown( null );
			const waiting = list.filter( ( row ) => ! row.checking && ! row.quotes && ! problems( row.draft, null ).length ).map( ( row ) => row.order.id );
			const next = () => {
				const id = waiting.shift();
				if ( ! id || ! here.current ) {
					return Promise.resolve();
				}
				const ask = () =>
					request( 'POST', 'orders/' + id ).then( ( view ) => {
						if ( view.quotes_error && view.quotes_error.code === 'http_429' ) {
							throw view.quotes_error;
						}
						return view;
					} );
				return patiently( ask )
					.then(
						( view ) => {
							const refused = view.quotes_error && isDown( view.quotes_error ) ? view.quotes_error : null;
							change( id, refused ? { ...view, quotes_error: null } : view );
							return refused ? Promise.reject( refused ) : null;
						},
						( refused ) => ( isDown( refused ) ? Promise.reject( refused ) : change( id, { quotes_error: refused } ) )
					)
					.then( next )
					.catch( ( refused ) => {
						waiting.length = 0;
						setDown( refused );
					} );
			};
			for ( let i = 0; i < PRICES_AT_ONCE; i++ ) {
				next();
			}
		};

		const load = () => {
			setError( null );
			request( 'GET', 'ready', only ? { ids: only } : {} ).then( ( answer ) => {
				setRows( answer.orders );
				setInfo( answer );
				setAccount( answer.account );
				if ( only ) {
					setPicked( Object.fromEntries( answer.orders.map( ( row ) => [ row.order.id, true ] ) ) );
				}
				if ( answer.account.connected ) {
					price( answer.orders );
				}
			}, setError );
		};
		useEffect( () => {
			here.current = true;
			load();
			return () => {
				here.current = false;
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps -- read once.
		}, [] );

		if ( error ) {
			return h( Message, { type: 'error', actions: h( Button, { variant: 'secondary', onClick: load }, __( 'Try again', 'europarcel-com' ) ) }, error.message );
		}
		if ( ! rows ) {
			return h( Loading, null, __( 'Reading the orders...', 'europarcel-com' ) );
		}

		const ready = rows.filter( ( row ) => ! stopOf( row ) );
		const selected = ready.filter( ( row ) => picked[ row.order.id ] );
		const busy = !! run;

		const start = ( list ) => {
			const settle = ( row, view, error ) => {
				const group = outcome( view );
				done.push( { row, view, error: group === 'made' ? null : error || ( view.queue && view.queue.message ? { message: view.queue.message } : null ), group } );
				if ( group === 'made' ) {
					setRows( ( before ) => before.filter( ( item ) => item.order.id !== row.order.id ) );
				} else {
					change( row.order.id, { ...view, working: false, quotes: view.quotes || row.quotes } );
				}
			};
			const refuse = async ( row, refused ) => {
				const { id } = row.order;
				if ( [ 'adopted', 'has_awb' ].includes( refused.code ) ) {
					done.push( { row, error: refused, group: 'had' } );
					setRows( ( before ) => before.filter( ( item ) => item.order.id !== id ) );
					return;
				}
				if ( refused.lost ) {
					// The AWB may have been made: the order itself tells
					try {
						settle( row, await request( 'POST', 'orders/' + id, { quotes: false } ), refused );
					} catch ( again ) {
						done.push( { row, error: again, group: 'checking' } );
						change( id, { working: false, checking: true } );
					}
					return;
				}
				const checking = [ 'checking', 'busy' ].includes( refused.code );
				done.push( { row, error: refused, group: checking ? 'checking' : 'failed' } );
				change( id, { working: false, checking, queue: null, failed: checking ? '' : refused.message } );
			};
			const orders = list.map( ( row ) => ( { id: row.order.id, offer: offerOf( row ).key, price: offerOf( row ).price } ) );
			const done = [];
			setResults( null );
			setTrouble( null );
			setRun( { total: orders.length, done: 0 } );
			request( 'POST', 'queue', { orders } ).then(
				async () => {
					for ( const { id } of orders ) {
						change( id, { working: true } );
						const row = list.find( ( item ) => item.order.id === id );
						try {
							const view = await patiently( () => request( 'POST', 'orders/' + id + '/run' ) );
							if ( view.account ) {
								setAccount( view.account );
							}
							settle( row, view );
						} catch ( refused ) {
							await refuse( row, refused );
						}
						setRun( { total: orders.length, done: done.length } );
					}
					setPicked( {} );
					setRun( null );
					setResults( done );
					// A price or an address may be what stopped them
					done.filter( ( item ) => item.group === 'failed' ).forEach( ( item ) => request( 'POST', 'orders/' + item.row.order.id ).then( ( view ) => change( item.row.order.id, { ...view, failed: item.error ? item.error.message : '' } ), () => {} ) );
				},
				( refused ) => {
					setRun( null );
					setTrouble( refused );
				}
			);
		};

		const save = ( id, changes ) => {
			setSaving( id );
			change( id, { save_error: null } );
			request( 'POST', 'orders/' + id + '/save', { changes } ).then(
				( view ) => {
					setSaving( 0 );
					change( id, { ...view, failed: '' } );
					if ( ! problems( view.draft, view.quotes_error ).length ) {
						setFixing( 0 );
					}
				},
				( refused ) => {
					setSaving( 0 );
					change( id, { save_error: refused } );
				}
			);
		};
		const skip = ( id ) => request( 'POST', 'orders/' + id + '/skip', { skip: true } ).then( () => setRows( ( before ) => before.filter( ( row ) => row.order.id !== id ) ), setTrouble );
		const opened = rows.find( ( row ) => row.order.id === open );
		const allPicked = ready.length > 0 && selected.length === ready.length;

		return h(
			Fragment,
			null,
			only && h( Message, { type: 'info', actions: h( 'a', { href: app.pageUrl }, __( 'Show all the orders to ship', 'europarcel-com' ) ) }, __( 'You see only the orders you chose in the orders list. Check the prices, then make the AWBs.', 'europarcel-com' ) ),
			/* translators: %d: number of orders */
			only && info.have_awb > 0 && h( Message, { type: 'info' }, sprintf( _n( '%d order already has an AWB and was left out.', '%d orders already have an AWB and were left out.', info.have_awb, 'europarcel-com' ), info.have_awb ) ),
			results && h( Results, { results, openShipments, onClose: () => setResults( null ) } ),
			trouble && h( Message, { type: 'error' }, trouble.message ),
			down && h( Message, { type: 'error', title: __( 'The prices cannot be read now', 'europarcel-com' ), actions: h( Button, { variant: 'secondary', onClick: () => price( rows ) }, __( 'Try again', 'europarcel-com' ) ) }, down.message ),
			info.more && h( Message, { type: 'info' }, only ? __( 'You chose more than 100 orders. Only the first 100 are here; choose the others after these are done.', 'europarcel-com' ) : __( 'You see the newest 100 orders. The others appear after these are sent.', 'europarcel-com' ) ),
			! rows.length
				? h( 'div', { className: 'europarcel-empty' }, h( 'h2', null, __( 'Nothing to ship now', 'europarcel-com' ) ), h( 'p', null, __( 'New paid orders appear here by themselves.', 'europarcel-com' ) ), h( Button, { variant: 'secondary', onClick: openShipments }, __( 'See the shipments', 'europarcel-com' ) ) )
				: h(
						'table',
						{ className: 'wp-list-table widefat europarcel-table' },
						h(
							'thead',
							null,
							h(
								'tr',
								null,
								app.canShip && h( 'td', { className: 'check-column' }, h( Tick, { label: __( 'Choose all the ready orders', 'europarcel-com' ), checked: allPicked, some: selected.length > 0 && ! allPicked, disabled: busy || ! ready.length, onChange: ( on ) => setPicked( on ? Object.fromEntries( ready.map( ( row ) => [ row.order.id, true ] ) ) : {} ) } ) ),
								h( 'th', { scope: 'col', className: 'europarcel-col-order' }, __( 'Order', 'europarcel-com' ) ),
								h( 'th', { scope: 'col' }, __( 'Goes to', 'europarcel-com' ) ),
								h( 'th', { scope: 'col', className: 'europarcel-col-parcel' }, __( 'Parcel', 'europarcel-com' ) ),
								h( 'th', { scope: 'col', className: 'europarcel-col-courier' }, __( 'Courier and price', 'europarcel-com' ) ),
								h( 'th', { scope: 'col' }, h( 'span', { className: 'screen-reader-text' }, __( 'Actions', 'europarcel-com' ) ) )
							)
						),
						h(
							'tbody',
							null,
							rows.map( ( row ) => h( ReadyRow, { key: row.order.id, row, busy, down: !! down, saving: saving === row.order.id, picked: !! picked[ row.order.id ], fixing: fixing === row.order.id, onPick: ( on ) => setPicked( { ...picked, [ row.order.id ]: on } ), onFix: () => setFixing( fixing === row.order.id ? 0 : row.order.id ), onSave: save, onChoose: ( chosen ) => change( row.order.id, { chosen } ), onOpen: () => setOpen( row.order.id ), onSkip: () => skip( row.order.id ) } ) )
						)
				  ),
			( selected.length > 0 || run ) && h( RunBar, { selected, account, run, onStart: start } ),
			opened &&
				h(
					Modal,
					{
						/* translators: %s: order number */
						title: sprintf( __( 'Order %s', 'europarcel-com' ), opened.order.number ),
						onRequestClose: () => setOpen( 0 ),
						className: 'europarcel-modal europarcel-modal--box',
					},
					h( 'div', { className: 'europarcel-app europarcel-panel' }, h( OrderBox, { orderId: open, start: opened, onChange: ( view ) => { change( open, { ...view, failed: '' } ); if ( view.account ) { setAccount( view.account ); } } } ) )
				)
		);
	}

	/** One order to ship. */
	function ReadyRow( { row, busy, down, saving, picked, fixing, onPick, onFix, onSave, onChoose, onOpen, onSkip } ) {
		const { order, draft } = row;
		const stop = stopOf( row );
		const made = row.shipments.find( ( shipment ) => shipment.step !== 'cancelled' );
		const offer = row.quotes && offerOf( row );
		const locker = draft.delivery.type === 'locker' ? draft.delivery.locker : null;
		const guess = draft.issues.find( ( issue ) => issue.code === 'weight' );
		const failed = row.failed || ( row.queue && row.queue.state === 'failed' ? row.queue.message : '' );
		let courier;
		if ( made ) {
			courier = h( 'div', { className: 'europarcel-row' }, h( Logo, { carrier: made.carrier_id } ), h( 'div', null, h( 'strong', null, made.awb ), h( 'div', null, h( State, { step: made.step, label: made.label } ) ) ) );
		} else if ( row.working ) {
			courier = h( Loading, null, __( 'Making the AWB...', 'europarcel-com' ) );
		} else if ( stop === 'checking' ) {
			courier = h( Fragment, null, h( State, { step: 'pending', label: __( 'We are checking if the AWB was made', 'europarcel-com' ) } ), h( 'div', null, h( Button, { variant: 'link', onClick: onOpen }, __( 'Details', 'europarcel-com' ) ) ) );
		} else if ( stop === 'waiting' ) {
			courier = h( State, { step: 'pending', label: __( 'In line, the AWB is made by itself', 'europarcel-com' ) } );
		} else if ( stop === 'price' ) {
			courier = down ? h( 'span', { className: 'europarcel-muted' }, __( 'no price yet', 'europarcel-com' ) ) : h( Loading, null, __( 'Reading the price...', 'europarcel-com' ) );
		} else if ( stop === 'fix' ) {
			courier = h( Fragment, null, h( State, { step: 'problem', label: problems( draft, row.quotes_error ).map( ( item ) => item.message ).join( ' ' ) } ), app.canShip && h( 'div', null, h( Button, { variant: 'secondary', size: 'compact', onClick: onFix, 'aria-expanded': fixing }, fixing ? __( 'Close', 'europarcel-com' ) : __( 'Correct', 'europarcel-com' ) ) ) );
		} else if ( stop ) {
			const texts = { error: row.quotes_error && row.quotes_error.message, offer: row.quotes && noOffer( row.quotes, draft ), customs: __( 'Needs the customs data of the products.', 'europarcel-com' ) };
			courier = h( Fragment, null, h( State, { step: 'problem', label: texts[ stop ] } ), h( 'div', null, h( Button, { variant: 'link', onClick: onOpen }, __( 'Open', 'europarcel-com' ) ) ) );
		} else {
			const kinds = new Set( row.quotes.offers.map( ( item ) => item.handover ) );
			courier = h(
				'div',
				{ className: 'europarcel-row' },
				h( Logo, { carrier: offer.carrier_id } ),
				row.quotes.offers.length > 1 && app.canShip
					? h(
							'select',
							{
								value: offer.key,
								disabled: busy,
								onChange: ( event ) => onChoose( event.target.value ),
								/* translators: %s: order number */
								'aria-label': sprintf( __( 'Courier for the order %s', 'europarcel-com' ), order.number ),
							},
							row.quotes.offers.map( ( item ) => h( 'option', { key: item.key, value: item.key }, [ money( item.price ), offerName( item ), kinds.size > 1 ? ( item.handover === 'door' ? __( 'from you', 'europarcel-com' ) : __( 'from a locker', 'europarcel-com' ) ) : '' ].filter( Boolean ).join( ' · ' ) ) )
					  )
					: h( 'span', null, money( offer.price ), ' · ', offerName( offer ) )
			);
		}
		return h(
			Fragment,
			null,
			h(
				'tr',
				{ className: 'europarcel-ready' + ( picked ? ' is-picked' : '' ) },
				app.canShip && h( 'th', { scope: 'row', className: 'check-column' }, ! stop && ! made && h( Tick, { /* translators: %s: order number */ label: sprintf( __( 'Choose the order %s', 'europarcel-com' ), order.number ), checked: picked, disabled: busy, onChange: onPick } ) ),
				h( 'td', { 'data-label': __( 'Order', 'europarcel-com' ) }, h( 'a', { href: order.url, className: 'row-title' }, '#' + order.number, ' ', draft.address.contact ), h( 'div', { className: 'europarcel-muted' }, order.date, ', ', order.total ) ),
				h( 'td', { 'data-label': __( 'Goes to', 'europarcel-com' ) }, locker ? h( 'div', { className: 'europarcel-row' }, h( Logo, { carrier: locker.carrier_id } ), h( 'div', null, lockerName( locker ), h( 'div', { className: 'europarcel-muted' }, locker.address ) ) ) : addressLine( draft.address ) ),
				h( 'td', { 'data-label': __( 'Parcel', 'europarcel-com' ) }, weightLine( draft ), guess && h( 'div', { className: 'europarcel-muted' }, __( 'weight from the settings', 'europarcel-com' ) ), draft.cod_amount > 0 && h( 'div', null, /* translators: %s: amount */ sprintf( __( 'Cash on delivery %s', 'europarcel-com' ), money( draft.cod_amount ) ) ) ),
				h( 'td', { 'data-label': __( 'Courier and price', 'europarcel-com' ) }, failed && h( 'div', { className: 'europarcel-warning' }, failed ), courier ),
				h(
					'td',
					{ className: 'europarcel-table__more' },
					h( DropdownMenu, {
						icon: 'ellipsis',
						/* translators: %s: order number */
						label: sprintf( __( 'More for the order %s', 'europarcel-com' ), order.number ),
						controls: [ { title: made ? __( 'Label, tracking, cancellation', 'europarcel-com' ) : __( 'Weight, address and options', 'europarcel-com' ), onClick: onOpen } ].concat( app.canShip && ! made && ! stopIsPaid( row ) ? [ { title: __( 'Do not send it with eAWB', 'europarcel-com' ), onClick: onSkip } ] : [] ),
					} )
				)
			),
			fixing && stop === 'fix' && h( 'tr', { className: 'europarcel-ready__fix' }, h( 'td', { colSpan: 6 }, h( Fix, { order, draft, items: problems( draft, row.quotes_error ), busy: saving, error: row.save_error, onSave: ( changes ) => onSave( order.id, changes ) } ) ) )
		);
	}

	function stopIsPaid( row ) {
		return row.checking || row.working || ( row.queue && row.queue.state === 'waiting' );
	}

	/** What the chosen orders cost, whether the wallet is enough, and the button that pays. */
	function RunBar( { selected, account, run, onStart } ) {
		if ( run ) {
			return h(
				'div',
				{ className: 'europarcel-bar', role: 'status' },
				h( 'div', { className: 'europarcel-bar__text' }, h( 'strong', null, /* translators: 1: AWBs made, 2: all */ sprintf( __( 'Making the AWBs: %1$d of %2$d', 'europarcel-com' ), run.done, run.total ) ), h( 'span', { className: 'europarcel-muted' }, __( 'You can close the page, the rest continue by themselves.', 'europarcel-com' ) ) ),
				h( 'progress', { max: run.total, value: run.done } )
			);
		}
		const total = selected.reduce( ( sum, row ) => sum + offerOf( row ).price, 0 );
		const balance = account && account.connected ? account.balance : 0;
		let left = balance;
		const enough = selected.filter( ( row ) => {
			left -= offerOf( row ).price;
			return left > -0.005;
		} );
		const poor = total > balance + 0.004;
		return h(
			'div',
			{ className: 'europarcel-bar' },
			h(
				'div',
				{ className: 'europarcel-bar__text' },
				h( 'strong', null, /* translators: 1: number of orders, 2: total price */ sprintf( __( 'Selected: %1$d. Total %2$s with VAT.', 'europarcel-com' ), selected.length, money( total ) ) ),
				h( 'span', null, /* translators: %s: balance */ sprintf( __( 'You have %s in the wallet.', 'europarcel-com' ), money( balance ) ), poor && ' ' + ( enough.length ? /* translators: %d: number of AWBs */ sprintf( _n( 'Enough for %d AWB.', 'Enough for %d AWBs.', enough.length, 'europarcel-com' ), enough.length ) : __( 'Not enough for the first one.', 'europarcel-com' ) ) )
			),
			poor && h( NewTab, { href: app.walletUrl, className: 'components-button is-secondary is-next-40px-default-size' }, __( 'Add money', 'europarcel-com' ) ),
			( ! poor || enough.length > 0 ) &&
				h(
					Button,
					{ variant: 'primary', disabled: ! app.sameSite, onClick: () => onStart( poor ? enough : selected ), __next40pxDefaultSize: true },
					poor
						? /* translators: %d: number of AWBs */ sprintf( _n( 'Make only the first %d', 'Make only the first %d', enough.length, 'europarcel-com' ), enough.length )
						: /* translators: 1: number of AWBs, 2: total price */ sprintf( _n( 'Make %1$d AWB · %2$s', 'Make %1$d AWBs · %2$s', selected.length, 'europarcel-com' ), selected.length, money( total ) )
				)
		);
	}

	/** What came out of a run, in three groups. */
	function Results( { results, openShipments, onClose } ) {
		const [ link, setLink ] = useState( '' );
		const [ error, setError ] = useState( null );
		const group = ( name ) => results.filter( ( item ) => item.group === name );
		const all = group( 'made' );
		const made = all.filter( ( item ) => item.view.shipments[ 0 ].awb );
		const pending = all.filter( ( item ) => ! item.view.shipments[ 0 ].awb );
		const failed = group( 'failed' );
		const checking = group( 'checking' );
		const had = group( 'had' );
		const ids = made.map( ( item ) => item.view.shipments[ 0 ] ).filter( ( shipment ) => shipment.can_print ).map( ( shipment ) => shipment.id );
		useEffect( () => {
			if ( ids.length ) {
				request( 'POST', 'shipments/labels', { ids } ).then( ( answer ) => setLink( answer.url ), setError );
			}
			// eslint-disable-next-line react-hooks/exhaustive-deps -- once for each run.
		}, [ results ] );
		const names = ( items ) => items.map( ( item ) => h( 'li', { key: item.row.order.id }, '#' + item.row.order.number + ' ' + item.row.draft.address.contact, item.error && ': ' + item.error.message ) );
		return h(
			'div',
			{ className: 'europarcel-results' },
			made.length > 0 &&
				h(
					Message,
					{
						type: 'success',
						/* translators: %d: number of AWBs */
						title: sprintf( _n( '%d AWB made', '%d AWBs made', made.length, 'europarcel-com' ), made.length ),
						actions: h( Fragment, null, link && h( Button, { variant: 'primary', href: link, target: '_blank' }, /* translators: %d: number of labels */ sprintf( _n( 'Print %d label', 'Print %d labels', ids.length, 'europarcel-com' ), ids.length ) ), h( Button, { variant: 'secondary', onClick: openShipments }, __( 'See the shipments', 'europarcel-com' ) ) ),
					},
					error && error.message
				),
			pending.length > 0 && h( Message, { type: 'warning', title: /* translators: %d: number of orders */ sprintf( _n( '%d order is paid, but the courier did not give its AWB number yet', '%d orders are paid, but the courier did not give their AWB numbers yet', pending.length, 'europarcel-com' ), pending.length ) }, h( 'ul', null, names( pending ) ), __( 'The number appears by itself. Do not make another AWB.', 'europarcel-com' ) ),
			failed.length > 0 && h( Message, { type: 'error', title: /* translators: %d: number of orders */ sprintf( _n( '%d order has no AWB. Nothing was paid for it.', '%d orders have no AWB. Nothing was paid for them.', failed.length, 'europarcel-com' ), failed.length ) }, h( 'ul', null, names( failed ) ) ),
			checking.length > 0 && h( Message, { type: 'warning', title: /* translators: %d: number of orders */ sprintf( _n( 'We are checking %d order. Do not make another AWB for it.', 'We are checking %d orders. Do not make other AWBs for them.', checking.length, 'europarcel-com' ), checking.length ) }, h( 'ul', null, names( checking ) ) ),
			had.length > 0 && h( Message, { type: 'info', title: /* translators: %d: number of orders */ sprintf( _n( '%d order already had an AWB. Nothing was paid again.', '%d orders already had an AWB. Nothing was paid again.', had.length, 'europarcel-com' ), had.length ) }, h( 'ul', null, names( had ) ) ),
			h( Button, { variant: 'link', onClick: onClose }, __( 'Hide', 'europarcel-com' ) )
		);
	}

	/** All the AWBs of the shop. */
	function Shipments( { setAccount } ) {
		const [ group, setGroup ] = useState( address.get( 'group' ) || '' );
		const [ typed, setTyped ] = useState( '' );
		const [ search, setSearch ] = useState( '' );
		const [ page, setPage ] = useState( 1 );
		const [ data, setData ] = useState( null );
		const [ error, setError ] = useState( null );
		const [ picked, setPicked ] = useState( {} );
		const [ open, setOpen ] = useState( null );
		const [ turn, setTurn ] = useState( 0 );
		const toPrint = useMemo( () => address.get( 'print' ) || '', [] );
		const without = useMemo( () => Number( address.get( 'without' ) ) || 0, [] );
		const [ printing, setPrinting ] = useState( null );

		useEffect( () => {
			let here = true;
			setError( null );
			request( 'GET', 'shipments', { group, search, page } ).then( ( answer ) => here && setData( answer ), ( refused ) => here && setError( refused ) );
			return () => {
				here = false;
			};
		}, [ group, search, page, turn ] );
		const print = ( ids ) => request( 'POST', 'shipments/labels', { ids } ).then( ( answer ) => setPrinting( { ...answer, asked: ids.length } ), setError );
		useEffect( () => {
			if ( toPrint && toPrint !== 'none' ) {
				print( toPrint.split( ',' ) );
			}
			// eslint-disable-next-line react-hooks/exhaustive-deps -- once, when coming from the orders list.
		}, [] );

		const groups = [
			[ '', __( 'All', 'europarcel-com' ) ],
			[ 'ready', __( 'To hand over', 'europarcel-com' ) ],
			[ 'moving', __( 'On the way', 'europarcel-com' ) ],
			[ 'attention', __( 'Need attention', 'europarcel-com' ) ],
			[ 'delivered', __( 'Delivered', 'europarcel-com' ) ],
			[ 'cancelled', __( 'Cancelled', 'europarcel-com' ) ],
		];
		const go = ( added ) => {
			setPicked( {} );
			setPage( 1 );
			added();
		};
		const items = data ? data.items : [];
		const printable = items.filter( ( item ) => item.can_print );
		const chosen = printable.filter( ( item ) => picked[ item.id ] );
		return h(
			Fragment,
			null,
			toPrint === 'none' && h( Message, { type: 'warning' }, __( 'None of the chosen orders has an AWB, so there is no label to print. Printing never makes AWBs.', 'europarcel-com' ) ),
			printing && h( Message, { type: 'success', title: /* translators: %d: number of labels */ sprintf( _n( '%d label is ready', '%d labels are ready', printing.count, 'europarcel-com' ), printing.count ), actions: h( Button, { variant: 'primary', href: printing.url, target: '_blank', onClick: () => setTimeout( () => setPrinting( null ), 500 ) }, __( 'Open the PDF', 'europarcel-com' ) ) },
				printing.asked > 100 ? __( 'A file holds at most 100 labels. Print the others from the list below.', 'europarcel-com' ) : printing.count > 1 && __( 'All of them are in one file.', 'europarcel-com' ),
				/* translators: %d: number of orders */
				without > 0 && h( 'p', null, sprintf( _n( '%d chosen order has no label to print.', '%d chosen orders have no label to print.', without, 'europarcel-com' ), without ) )
			),
			h(
				'div',
				{ className: 'europarcel-filters' },
				h( 'ul', { className: 'subsubsub' }, groups.map( ( [ name, label ], i ) => {
					const count = data ? ( name ? data.counts[ name ] : Object.values( data.counts ).reduce( ( sum, value ) => sum + value, 0 ) ) : 0;
					return h( 'li', { key: name }, h( 'button', { type: 'button', className: 'button-link' + ( group === name ? ' current' : '' ), 'aria-current': group === name ? 'page' : undefined, onClick: () => go( () => setGroup( name ) ) }, label, count > 0 && h( 'span', { className: 'count' }, ' (' + count + ')' ) ), i < groups.length - 1 && ' | ' );
				} ) ),
				h( 'form', { className: 'europarcel-search', onSubmit: ( event ) => { event.preventDefault(); go( () => setSearch( typed.trim() ) ); } }, h( TextControl, { label: __( 'Search by AWB, order number or customer', 'europarcel-com' ), hideLabelFromVision: true, type: 'search', placeholder: __( 'AWB, order or customer', 'europarcel-com' ), value: typed, onChange: ( value ) => { setTyped( value ); if ( ! value ) { go( () => setSearch( '' ) ); } }, __nextHasNoMarginBottom: true, __next40pxDefaultSize: true } ), h( Button, { type: 'submit', variant: 'secondary', __next40pxDefaultSize: true }, __( 'Search', 'europarcel-com' ) ) )
			),
			error && h( Message, { type: 'error', actions: h( Button, { variant: 'secondary', onClick: () => setTurn( turn + 1 ) }, __( 'Try again', 'europarcel-com' ) ) }, error.message ),
			! data && ! error && h( Loading ),
			data && ! items.length && h( 'div', { className: 'europarcel-empty' }, h( 'h2', null, search ? __( 'Nothing found', 'europarcel-com' ) : __( 'No shipments here', 'europarcel-com' ) ), h( 'p', null, search ? __( 'Search by the AWB number, the order number or the name of the customer.', 'europarcel-com' ) : __( 'The AWBs you make appear here with their label and state.', 'europarcel-com' ) ) ),
			items.length > 0 &&
				h(
					'table',
					{ className: 'wp-list-table widefat europarcel-table' },
					h(
						'thead',
						null,
						h(
							'tr',
							null,
							h( 'td', { className: 'check-column' }, h( Tick, { label: __( 'Choose all the labels of this page', 'europarcel-com' ), checked: printable.length > 0 && chosen.length === printable.length, some: chosen.length > 0 && chosen.length < printable.length, disabled: ! printable.length, onChange: ( on ) => setPicked( on ? Object.fromEntries( printable.map( ( item ) => [ item.id, true ] ) ) : {} ) } ) ),
							h( 'th', { scope: 'col' }, __( 'AWB', 'europarcel-com' ) ),
							h( 'th', { scope: 'col' }, __( 'Order', 'europarcel-com' ) ),
							h( 'th', { scope: 'col' }, __( 'State', 'europarcel-com' ) ),
							h( 'th', { scope: 'col' }, __( 'Cash on delivery', 'europarcel-com' ) ),
							h( 'th', { scope: 'col' }, h( 'span', { className: 'screen-reader-text' }, __( 'Actions', 'europarcel-com' ) ) )
						)
					),
					h(
						'tbody',
						null,
						items.map( ( item ) =>
							h(
								'tr',
								{ key: item.id, className: picked[ item.id ] ? 'is-picked' : '' },
								h( 'th', { scope: 'row', className: 'check-column' }, item.can_print && h( Tick, { /* translators: %s: AWB number */ label: sprintf( __( 'Choose the AWB %s', 'europarcel-com' ), item.awb ), checked: !! picked[ item.id ], onChange: ( on ) => setPicked( { ...picked, [ item.id ]: on } ) } ) ),
								h( 'td', { 'data-label': __( 'AWB', 'europarcel-com' ) }, h( 'div', { className: 'europarcel-row' }, h( Logo, { carrier: item.carrier_id } ), h( 'div', null, h( 'button', { type: 'button', className: 'button-link row-title', onClick: () => setOpen( item ) }, item.awb || item.carrier_name ), h( 'div', { className: 'europarcel-muted' }, item.created_at, item.awb && ' ', item.awb && h( Copy, { text: item.awb } ) ) ) ) ),
								h( 'td', { 'data-label': __( 'Order', 'europarcel-com' ) }, item.order ? h( Fragment, null, h( 'a', { href: item.order.url }, '#' + item.order.number ), h( 'div', { className: 'europarcel-muted' }, item.order.customer ) ) : __( 'deleted', 'europarcel-com' ) ),
								h( 'td', { 'data-label': __( 'State', 'europarcel-com' ) }, h( State, { step: item.step, label: item.label } ), item.status_text && h( 'div', { className: 'europarcel-muted' }, item.status_at, ': ', item.status_text ) ),
								h( 'td', { 'data-label': __( 'Cash on delivery', 'europarcel-com' ) }, item.cod_amount > 0 ? money( item.cod_amount ) : h( 'span', { 'aria-hidden': true }, '–' ) ),
								h( 'td', { className: 'europarcel-table__buttons' }, item.can_print && h( Button, { variant: 'secondary', size: 'compact', href: item.label_url, target: '_blank' }, __( 'Label', 'europarcel-com' ) ), h( Button, { variant: 'tertiary', size: 'compact', onClick: () => setOpen( item ) }, __( 'Details', 'europarcel-com' ) ) )
							)
						)
					)
				),
			data && data.pages > 1 &&
				h(
					'div',
					{ className: 'europarcel-pages' },
					h( Button, { variant: 'secondary', disabled: page < 2, onClick: () => { setPicked( {} ); setPage( page - 1 ); } }, __( 'Newer', 'europarcel-com' ) ),
					h( 'span', null, /* translators: 1: page, 2: number of pages */ sprintf( __( 'Page %1$d of %2$d', 'europarcel-com' ), page, data.pages ) ),
					h( Button, { variant: 'secondary', disabled: page >= data.pages, onClick: () => { setPicked( {} ); setPage( page + 1 ); } }, __( 'Older', 'europarcel-com' ) )
				),
			chosen.length > 0 && h( 'div', { className: 'europarcel-bar' }, h( 'div', { className: 'europarcel-bar__text' }, h( 'strong', null, /* translators: %d: number of labels */ sprintf( __( 'Selected: %d', 'europarcel-com' ), chosen.length ) ), h( 'span', { className: 'europarcel-muted' }, __( 'Printing costs nothing and can be repeated.', 'europarcel-com' ) ) ), h( Button, { variant: 'primary', onClick: () => print( chosen.map( ( item ) => item.id ) ).then( () => window.scrollTo( { top: 0 } ) ), __next40pxDefaultSize: true }, /* translators: %d: number of labels */ sprintf( _n( 'Print %d label', 'Print %d labels', chosen.length, 'europarcel-com' ), chosen.length ) ) ),
			open &&
				h(
					Modal,
					{ title: open.order ? /* translators: %s: order number */ sprintf( __( 'Order %s', 'europarcel-com' ), open.order.number ) : __( 'Shipment', 'europarcel-com' ), onRequestClose: () => setOpen( null ), className: 'europarcel-modal europarcel-modal--box' },
					h( 'div', { className: 'europarcel-app europarcel-panel' }, h( Shipment, { shipment: open, onChange: ( shipment, wallet ) => { setOpen( shipment ); setTurn( turn + 1 ); if ( wallet ) { setAccount( wallet ); } } } ) )
				)
		);
	}

	/** The page with its two tabs. */
	function Page() {
		const [ tab, setTab ] = useState( address.get( 'tab' ) === 'shipments' ? 'shipments' : 'ready' );
		const [ account, setAccount ] = useState( null );
		useEffect( () => {
			if ( tab === 'shipments' && ! account ) {
				request( 'GET', 'account' ).then( setAccount, () => {} );
			}
		}, [ tab, account ] );
		useReturn( () => request( 'GET', 'account', { fresh: 1 } ).then( setAccount, () => {} ) );
		const go = ( name ) => {
			setTab( name );
			// The address can be kept and shared, without the choices of the first visit
			const url = new URL( window.location.href );
			[ 'orders', 'print', 'without', 'group' ].forEach( ( key ) => {
				url.searchParams.delete( key );
				address.delete( key );
			} );
			url.searchParams.set( 'tab', name );
			window.history.replaceState( null, '', url );
		};
		const link = ( name, label ) => h( 'a', { key: name, href: app.pageUrl + '&tab=' + name, className: 'nav-tab' + ( tab === name ? ' nav-tab-active' : '' ), 'aria-current': tab === name ? 'page' : undefined, onClick: ( event ) => { event.preventDefault(); go( name ); } }, label );
		return h(
			Fragment,
			null,
			h( 'div', { className: 'europarcel-top' }, h( 'nav', { className: 'nav-tab-wrapper', 'aria-label': __( 'eAWB shipping', 'europarcel-com' ) }, link( 'ready', __( 'To ship', 'europarcel-com' ) ), link( 'shipments', __( 'Shipments', 'europarcel-com' ) ), app.canManage && h( 'a', { href: app.settingsUrl, className: 'nav-tab' }, __( 'Settings', 'europarcel-com' ) ) ), h( WalletLine, { account } ) ),
			! app.sameSite && h( Message, { type: 'warning', title: __( 'Copy of the shop', 'europarcel-com' ), actions: app.canManage && h( 'a', { href: app.settingsUrl }, __( 'Open the settings', 'europarcel-com' ) ) }, __( 'The shop has another address than the one where you turned AWBs on, so they are stopped here.', 'europarcel-com' ) ),
			tab === 'ready' ? h( Ready, { account, setAccount, openShipments: () => go( 'shipments' ) } ) : h( Shipments, { setAccount } )
		);
	}

	ui.mount( 'europarcel-page', Page );
} )( window.wp );
