/**
 * The eAWB page: its frame, the first screen and the orders to ship, with one run for many AWBs
 *
 * @package Europarcel
 */
( function ( wp ) {
	'use strict';

	const ui = window.europarcelUi;
	const { app, h, Fragment, useState, useEffect, useRef, useMemo, request, money, sheetUrl, useReturn, useFocus } = ui;
	const { Icon, Shield, Cube, Logo, Btn, LabelsBtn, Act, Spin, Bone, Message, Loading, NewTab, Tick, Pick, Dialog, Confirm, State, OrderBox, Poor } = ui;
	const { townLine, weightLine, problems, offerName, lockerName, customsMissing, noOffer, isHigh, wayOf } = ui;
	const { ShipmentWindow, Shipments, Money, Settings, Start } = ui;
	const { __, _n, sprintf } = wp.i18n;

	const address = new URLSearchParams( window.location.search );
	/** How many prices are asked at the same time. */
	const PRICES_AT_ONCE = 4;
	/** Seconds until orders that wait for their AWB are looked at again. */
	const LOOK_AGAIN = 20;
	/** Seconds until the list of orders is read again by itself, and how old it is when it is read again on coming back to the page. */
	const READ_AGAIN = 120;
	const OLD_AFTER = 30;
	/** How many times an order is tried again, every four seconds, while somebody else makes its AWB. */
	const BUSY_TRIES = 15;
	/** Up to this many orders, the first screen shows each of them and not only their number. */
	const FEW = 3;
	/** Rows of a list drawn before the others are asked for. */
	const FIRST_ROWS = 25;
	/** What keeps an order in "To solve" and "To correct". */
	const WRONG = [ 'fix', 'offer', 'customs', 'error', 'closed' ];

	const pause = ( seconds ) => new Promise( ( done ) => setTimeout( done, seconds * 1000 ) );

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
		if ( row.making ) {
			return 'making';
		}
		if ( row.queue && row.queue.state === 'waiting' ) {
			return 'waiting';
		}
		if ( row.order.closed ) {
			return 'closed';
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

	/** Whether an AWB is being made for the order, or may have been made. */
	const isGoing = ( row ) => row.working || [ 'checking', 'making', 'waiting' ].includes( stopOf( row ) );

	/** AWB with which the order goes to the customer. */
	function madeOf( view ) {
		return view.shipments.find( ( shipment ) => shipment.step !== 'cancelled' );
	}

	/** Whether a ready order can be sent without looking at it: nothing odd in it, so it is ticked from the start. */
	function isClean( row ) {
		// Its AWB was cancelled, or it is older than the AWBs made here: maybe it does not leave any more, or it left already
		const isDoubtful = row.order.is_old || row.shipments.some( ( shipment ) => shipment.step === 'cancelled' );
		return ! isDoubtful && ! row.order.unpaid && ! row.failed && ! ( row.queue && row.queue.state === 'failed' ) && ! row.draft.issues.some( ( issue ) => issue.level === 'warning' && issue.code !== 'email' ) && ! isHigh( row.draft, offerOf( row ) );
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
			if ( refused.code !== 'too_many' || ! tries ) {
				throw refused;
			}
			return pause( 15 ).then( () => patiently( ask, tries - 1 ) );
		} );
	}

	/** Make the AWB of an order in line; while somebody else does it, wait for them. */
	function runOne( id, tries = BUSY_TRIES ) {
		return patiently( () => request( 'POST', 'orders/' + id + '/run' ) ).catch( ( refused ) => {
			if ( refused.code !== 'busy' || ! tries ) {
				throw refused;
			}
			return pause( 4 ).then( () => runOne( id, tries - 1 ) );
		} );
	}

	/**
	 * Which of the orders are in line or have an AWB, asked after the answer to "make them" was lost
	 *
	 * @param {Array} list Rows.
	 * @return {Promise<Array|null>} Rows, null when the shop does not answer.
	 */
	async function lineOf( list ) {
		let heard = 0;
		for ( const wait of [ 0, 3, 8 ] ) {
			await pause( wait );
			try {
				const { orders } = await request( 'GET', 'ready', { ids: list.map( ( row ) => row.order.id ).join( ',' ) } );
				const inLine = list.filter( ( row ) => {
					const now = orders.find( ( item ) => item.order.id === row.order.id );
					return ! now || now.checking || ( now.queue && now.queue.state === 'waiting' );
				} );
				if ( inLine.length ) {
					return inLine;
				}
				// The request may still have been on its way, so one look is not enough
				if ( ++heard > 1 ) {
					return [];
				}
			} catch ( refused ) {
				// Asked again
			}
		}
		return null;
	}

	/** What a run did with an order, from how the order looks after it. */
	function outcome( view ) {
		if ( madeOf( view ) ) {
			return 'made';
		}
		if ( view.checking ) {
			return 'checking';
		}
		return view.queue && view.queue.state === 'waiting' ? 'later' : 'failed';
	}

	const sum = ( rows ) => rows.reduce( ( total, row ) => total + offerOf( row ).price, 0 );

	/**
	 * The orders that wait for an AWB, shared by the first screen and by the list
	 *
	 * It belongs to the page, not to a screen: the prices are read once, and a run goes on whatever screen is open.
	 *
	 * @param {boolean}  shown      Whether one of the two screens is open.
	 * @param {Function} setAccount Keeps the eAWB account.
	 * @return {Object} The orders and what can be done with them.
	 */
	function useReady( shown, setAccount ) {
		const [ only, setOnly ] = useState( address.get( 'orders' ) || '' );
		const [ rows, setRows ] = useState( null );
		const [ info, setInfo ] = useState( { more: false, have_awb: 0 } );
		const [ error, setError ] = useState( null );
		const [ picked, setPicked ] = useState( {} );
		const [ run, setRun ] = useState( null );
		const [ results, setResults ] = useState( null );
		const [ trouble, setTrouble ] = useState( null );
		const [ down, setDown ] = useState( null );
		const [ looks, setLooks ] = useState( 0 );
		const [ unsure, setUnsure ] = useState( null );
		const here = useRef( true );
		const reading = useRef( 0 );
		const readAt = useRef( 0 );
		const resumed = useRef( false );
		// Read by the clocks and by the answers that come later
		const latest = useRef( {} );
		latest.current = { rows, run, shown };

		const change = ( id, added ) => setRows( ( before ) => before && before.map( ( row ) => ( row.order.id === id ? { ...row, ...added } : row ) ) );

		const price = ( list ) => {
			const mine = ++reading.current;
			setDown( null );
			const waiting = list.filter( ( row ) => ! isGoing( row ) && ! row.quotes && ! row.quotes_error && ! row.asked && ! row.order.closed && ! madeOf( row ) && ! problems( row.draft, null ).length ).map( ( row ) => row.order.id );
			const next = () => {
				const id = waiting.shift();
				if ( ! id || ! here.current || mine !== reading.current ) {
					return Promise.resolve();
				}
				const ask = () =>
					request( 'POST', 'orders/' + id, { listed: true } ).then( ( view ) => {
						if ( view.quotes_error && view.quotes_error.code === 'too_many' ) {
							throw view.quotes_error;
						}
						return view;
					} );
				return patiently( ask )
					.then(
						( view ) => {
							const refused = view.quotes_error && isDown( view.quotes_error ) ? view.quotes_error : null;
							change( id, refused ? { ...view, quotes_error: null } : { ...view, asked: true } );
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
			readAt.current = Date.now();
			return request( 'GET', 'ready', only ? { ids: only } : {} ).then( ( answer ) => {
				if ( latest.current.run ) {
					// The run knows better what happens with its orders
					return;
				}
				// What was read or chosen for an order that did not change stays, also the AWBs made since the page was opened
				const known = latest.current.rows || [];
				const orders = answer.orders.map( ( row ) => {
					const before = known.find( ( item ) => item.order.id === row.order.id );
					if ( ! before || JSON.stringify( before.draft ) !== JSON.stringify( row.draft ) ) {
						return row;
					}
					const refused = before.quotes_error && Object.keys( before.quotes_error.fields || {} ).length ? before.quotes_error : null;
					return { ...row, quotes: before.quotes, quotes_error: refused, asked: before.asked && ( ! before.quotes_error || !! refused ), chosen: before.chosen, quick: before.quick };
				} );
				const made = known.filter( ( row ) => madeOf( row ) && ! orders.some( ( item ) => item.order.id === row.order.id ) );
				setRows( orders.concat( made ) );
				setInfo( answer );
				setAccount( answer.account );
				if ( latest.current.shown && answer.account.connected ) {
					price( orders );
				}
			}, ( refused ) => ( latest.current.rows ? null : setError( refused ) ) );
		};
		useEffect( () => {
			here.current = true;
			return () => {
				here.current = false;
			};
		}, [] );
		useEffect( () => {
			// Back from the shipments, an order may have lost its AWB. The other screens need only the number of orders and the wallet.
			if ( ( shown || ! rows ) && ! run ) {
				load();
			}
			// eslint-disable-next-line react-hooks/exhaustive-deps -- read each time one of the screens is opened.
		}, [ shown, only ] );
		useEffect( () => {
			const waiting = ! shown || run ? [] : ( rows || [] ).filter( ( row ) => ! row.working && ! madeOf( row ) && isGoing( row ) );
			if ( ! waiting.length ) {
				return undefined;
			}
			const timer = setTimeout( () => {
				const look = ( row ) => request( 'POST', 'orders/' + row.order.id, { quotes: false } ).then( ( view ) => change( row.order.id, { ...view, quotes: view.quotes || row.quotes } ), () => {} );
				Promise.all( waiting.slice( 0, 10 ).map( look ) ).then( () => setLooks( looks + 1 ) );
			}, LOOK_AGAIN * 1000 );
			return () => clearTimeout( timer );
			// eslint-disable-next-line react-hooks/exhaustive-deps -- change only writes rows.
		}, [ rows, run, shown, looks ] );

		useEffect( () => {
			// New orders appear while the page stays open, and at once when the shop owner comes back to it
			const read = ( age ) => {
				if ( latest.current.shown && latest.current.rows && ! latest.current.run && ! document.hidden && Date.now() - readAt.current > age * 1000 ) {
					load();
				}
			};
			const timer = setInterval( () => read( READ_AGAIN - 5 ), READ_AGAIN * 1000 );
			const back = () => read( OLD_AFTER );
			document.addEventListener( 'visibilitychange', back );
			return () => {
				clearInterval( timer );
				document.removeEventListener( 'visibilitychange', back );
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps -- the clock starts again only with another choice of orders.
		}, [ only ] );

		const waiting = ( rows || [] ).filter( ( row ) => ! madeOf( row ) && ! row.skipped );
		const ready = waiting.filter( ( row ) => ! stopOf( row ) && ! row.working );
		const isPicked = ( row ) => ( picked[ row.order.id ] === undefined ? isClean( row ) || !! only : picked[ row.order.id ] );
		const selected = ready.filter( isPicked );

		/** Make the AWBs of orders that are already in line, one by one, and show each as it is ready. */
		const work = async ( list, isResumed ) => {
			const done = [];
			const settle = ( row, view, refused ) => {
				const group = outcome( view );
				done.push( { row, view, error: group === 'made' ? null : refused || ( view.queue && view.queue.message ? { message: view.queue.message } : null ) || ( group === 'failed' ? { message: __( 'It was taken out of the line meanwhile.', 'europarcel-com' ) } : null ), group } );
				change( row.order.id, { ...view, working: false, quotes: view.quotes || row.quotes } );
			};
			const refuse = async ( row, refused ) => {
				const { id } = row.order;
				if ( [ 'adopted', 'has_awb' ].includes( refused.code ) || isDown( refused ) ) {
					// It has an AWB, or it may have been made, or the order keeps its place in line: the order itself tells
					try {
						const view = await request( 'POST', 'orders/' + id, { quotes: false } );
						if ( isDown( refused ) ) {
							settle( row, view, refused );
						} else {
							done.push( { row, view, error: refused, group: 'had' } );
							change( id, { ...view, working: false } );
						}
					} catch ( again ) {
						done.push( { row, error: again, group: 'checking' } );
						change( id, { working: false, checking: true } );
					}
					return;
				}
				if ( refused.code === 'busy' ) {
					// Another colleague or the shop itself still works at it, so it stays in line
					done.push( { row, group: 'later' } );
					change( id, { working: false } );
					return;
				}
				const checking = refused.code === 'checking';
				done.push( { row, error: refused, group: checking ? 'checking' : 'failed' } );
				// With a new price the courier stays the one that was pressed, also when another one is cheaper now
				change( id, { working: false, checking, queue: null, failed: checking ? '' : refused.message, ...( refused.code === 'price_changed' ? { chosen: offerOf( row ).key } : {} ) } );
			};
			const ids = list.map( ( row ) => row.order.id );
			setUnsure( null );
			setRows( ( before ) => before.map( ( row ) => ( ids.includes( row.order.id ) ? { ...row, queue: { state: 'waiting' }, failed: '' } : row ) ) );
			setRun( { list, done: [], now: 0, isResumed } );
			let stopped = null;
			for ( const row of list ) {
				const { id } = row.order;
				if ( stopped ) {
					// The shop goes on by itself with the orders in line
					done.push( { row, group: 'later', offline: stopped.lost } );
					continue;
				}
				change( id, { working: true } );
				setRun( { list, done: done.slice(), now: id, isResumed } );
				try {
					const view = await runOne( id );
					if ( view.account ) {
						setAccount( view.account );
					}
					settle( row, view );
				} catch ( refused ) {
					await refuse( row, refused );
					stopped = isDown( refused ) ? refused : null;
				}
				setRun( { list, done: done.slice(), now: 0, isResumed } );
			}
			// The ticks of the other orders stay as they were
			setPicked( ( before ) => Object.fromEntries( Object.entries( before ).filter( ( [ id ] ) => ! ids.includes( Number( id ) ) ) ) );
			setRun( null );
			setResults( isResumed ? done.map( ( item ) => ( { ...item, isResumed } ) ) : done );
			// A price or an address may be what stopped them
			done.filter( ( item ) => item.group === 'failed' ).forEach( ( item ) => request( 'POST', 'orders/' + item.row.order.id ).then( ( view ) => change( item.row.order.id, { ...view, failed: item.error ? item.error.message : '' } ), () => {} ) );
		};

		/** After the answer was lost: go on with the orders that are in line, or say that nothing was started. */
		const findOut = async ( list, refused ) => {
			setUnsure( { list, busy: true } );
			const inLine = await lineOf( list );
			setUnsure( inLine ? null : { list } );
			if ( inLine && inLine.length ) {
				await work( inLine );
				return;
			}
			setRun( null );
			if ( inLine ) {
				setTrouble( refused || { message: __( 'You can press the button again.', 'europarcel-com' ) } );
			}
		};

		const start = ( list ) => {
			const orders = list.map( ( row ) => ( { id: row.order.id, offer: offerOf( row ).key, price: offerOf( row ).price } ) );
			setResults( null );
			setTrouble( null );
			// From now on nobody can press again
			latest.current.run = true;
			setRun( { list, done: [], now: 0 } );
			return request( 'POST', 'queue', { orders } ).then(
				() => work( list ),
				( refused ) => {
					if ( refused.lost ) {
						return findOut( list );
					}
					setRun( null );
					setTrouble( refused );
					return null;
				}
			);
		};
		useEffect( () => {
			// Orders left in line by a page that was closed: this one goes on with them, once
			const left = ! shown || ! app.canShip || run || resumed.current ? [] : waiting.filter( ( row ) => stopOf( row ) === 'waiting' );
			if ( left.length ) {
				resumed.current = true;
				work( left, true );
			}
			// eslint-disable-next-line react-hooks/exhaustive-deps -- looked at when the orders were read.
		}, [ rows, shown ] );

		/** The results as the orders look now: what was still checked at the end of the run may be clear meanwhile. */
		const settled = results && results.map( ( item ) => {
			const now = ( rows || [] ).find( ( row ) => row.order.id === item.row.order.id );
			if ( ! now || item.group === 'had' ) {
				return item;
			}
			if ( madeOf( now ) ) {
				return { ...item, view: now, error: null, group: 'made' };
			}
			if ( now.checking || stopOf( now ) === 'waiting' ) {
				return { ...item, group: now.checking ? 'checking' : 'later' };
			}
			if ( item.group === 'made' ) {
				// Cancelled after the run
				return null;
			}
			return item.group === 'failed' ? item : { ...item, view: now, error: { message: ( now.queue && now.queue.message ) || __( 'eAWB says that it was not made.', 'europarcel-com' ) }, group: 'failed' };
		} ).filter( Boolean );

		const skip = ( id, skipped ) => request( 'POST', 'orders/' + id + '/skip', { skip: skipped } ).then( () => change( id, { skipped, queue: null } ), ( refused ) => change( id, { failed: refused.message } ) );

		return {
			rows, info, error, load, change, only, setOnly, waiting, ready, selected, isPicked, down, trouble, run, start, skip, unsure,
			results: settled && settled.length ? settled : null,
			askAgain: () => findOut( unsure.list ),
			pick: ( id, on ) => setPicked( ( before ) => ( { ...before, [ id ]: on } ) ),
			pickAll: ( on ) => setPicked( Object.fromEntries( waiting.map( ( row ) => [ row.order.id, on ] ) ) ),
			again: () => {
				const next = rows.map( ( row ) => ( row.quotes_error ? { ...row, quotes_error: null, asked: false } : row ) );
				setRows( next );
				price( next );
			},
			forget: () => setResults( null ),
			pricing: app.canShip && ! down ? waiting.filter( ( row ) => stopOf( row ) === 'price' ).length : 0,
		};
	}

	/** Whether the window has room for a list with something open next to it. */
	function useWide( width = 1100 ) {
		const media = useMemo( () => window.matchMedia( '(min-width: ' + width + 'px)' ), [ width ] );
		const [ wide, setWide ] = useState( media.matches );
		useEffect( () => {
			const look = () => setWide( media.matches );
			media.addEventListener( 'change', look );
			return () => media.removeEventListener( 'change', look );
		}, [ media ] );
		return wide;
	}

	/* ---------- The first screen ---------- */

	/** Why the orders cannot be read or priced. */
	function Troubles( { store, account } ) {
		return h(
			Fragment,
			null,
			! app.sameSite && h( Message, { type: 'warning', title: __( 'Copy of the shop', 'europarcel-com' ), actions: app.canManage && h( Btn, { size: 'small', href: app.settingsUrl }, __( 'Open the settings', 'europarcel-com' ) ) }, __( 'The shop has another address than the one where you turned AWBs on, so they are stopped here.', 'europarcel-com' ) ),
			account && ! account.connected && h( Message, { type: 'error', title: __( 'The shop does not reach your eAWB account', 'europarcel-com' ), actions: app.canManage && h( Btn, { size: 'small', href: app.settingsUrl }, __( 'Open the settings', 'europarcel-com' ) ) }, account.error && account.error.message ),
			store.error && h( Message, { type: 'error', title: __( 'The orders could not be read', 'europarcel-com' ), actions: h( Btn, { size: 'small', onClick: () => store.load() }, __( 'Try again', 'europarcel-com' ) ) }, store.error.message ),
			store.trouble && h( Message, { type: 'error', title: __( 'The AWBs were not started. Nothing was paid.', 'europarcel-com' ) }, store.trouble.message ),
			store.unsure && ! store.run && h( Message, { type: 'warning', focus: true, title: __( 'We do not know if the AWBs were started. Do not press again.', 'europarcel-com' ), actions: h( Btn, { size: 'small', busy: store.unsure.busy, onClick: store.askAgain }, __( 'See what happened', 'europarcel-com' ) ) }, __( 'The shop did not answer. Check your internet connection, then ask again: an AWB is never paid twice.', 'europarcel-com' ) ),
			store.down && h( Message, { type: 'error', title: __( 'The prices cannot be read now', 'europarcel-com' ), actions: h( Btn, { size: 'small', onClick: store.again }, __( 'Try again', 'europarcel-com' ) ) }, store.down.message )
		);
	}

	/** Dark panel when all the orders that wait miss something: nothing can be paid yet. */
	function HeroFix( { fix, go } ) {
		return h(
			'section',
			{ className: 'ea-hero' },
			h( Shield, { draws: true } ),
			h(
				'div',
				{ className: 'ea-hero__in' },
				/* translators: %d: number of orders */
				h( 'h2', null, sprintf( _n( '%d order has something missing', '%d orders have something missing', fix.length, 'europarcel-com' ), fix.length ) ),
				h( 'p', null, __( 'Correct what is missing and the price and the AWB button appear.', 'europarcel-com' ) ),
				h( 'div', { className: 'ea-hero__go' }, h( Btn, { size: 'big', onClick: () => go( 'ready', { open: fix[ 0 ].order.id } ) }, _n( 'Correct the order', 'Correct the orders', fix.length, 'europarcel-com' ) ) )
			)
		);
	}

	/** Dark panel with the number of orders and the button that leads to them; it never pays. */
	function Hero( { store, go } ) {
		const { waiting, selected, pricing, run } = store;
		const fix = waiting.filter( ( row ) => WRONG.includes( stopOf( row ) ) ).length;
		const parts = [];
		if ( pricing ) {
			/* translators: 1: prices read, 2: all orders */
			parts.push( sprintf( __( 'Reading the prices: %1$d of %2$d.', 'europarcel-com' ), waiting.length - pricing, waiting.length ) );
		} else {
			if ( selected.length ) {
				/* translators: %d: number of orders */
				parts.push( sprintf( _n( '%d is ready for its AWB.', '%d are ready for their AWBs.', selected.length, 'europarcel-com' ), selected.length ) );
			}
			if ( app.canShip && store.ready.length > selected.length ) {
				/* translators: %d: number of orders */
				parts.push( sprintf( _n( '%d needs a look first.', '%d need a look first.', store.ready.length - selected.length, 'europarcel-com' ), store.ready.length - selected.length ) );
			}
			if ( fix ) {
				/* translators: %d: number of orders */
				parts.push( sprintf( _n( '%d has something missing.', '%d have something missing.', fix, 'europarcel-com' ), fix ) );
			}
			if ( ! app.canShip ) {
				parts.push( __( 'The AWBs are made by a colleague who can use the wallet.', 'europarcel-com' ) );
			}
		}
		return h(
			'section',
			{ className: 'ea-hero' },
			h( Shield, { draws: true } ),
			h(
				'div',
				{ className: 'ea-hero__in' },
				h(
					'h2',
					null,
					store.info.more
						? /* translators: %d: number of orders */ sprintf( __( 'Over %d orders wait to leave', 'europarcel-com' ), waiting.length )
						: /* translators: %d: number of orders */ sprintf( _n( '%d order waits to leave', '%d orders wait to leave', waiting.length, 'europarcel-com' ), waiting.length )
				),
				h( 'p', { role: 'status' }, parts.join( ' ' ) ),
				h(
					'div',
					{ className: 'ea-hero__go' },
					run
						? h( Btn, { kind: 'pay', size: 'big', icon: 'arrow-right', onClick: () => go( 'ready' ) }, __( 'See how the AWBs are made', 'europarcel-com' ) )
						: pricing
						? h( Btn, { kind: 'pay', size: 'big', onClick: () => go( 'ready' ) }, __( 'Check the orders', 'europarcel-com' ) )
						: app.canShip && selected.length > 0
						? h( Btn, { kind: 'pay', size: 'big', onClick: () => go( 'ready' ), price: money( sum( selected ) ) }, /* translators: %d: number of orders */ sprintf( _n( 'Check %d order', 'Check the %d orders', selected.length, 'europarcel-com' ), selected.length ) )
						: h( Btn, { size: 'big', onClick: () => go( 'ready' ) }, __( 'See the orders', 'europarcel-com' ) ),
					! run && app.canShip && ( pricing > 0 || selected.length > 0 ) && h( 'span', null, __( 'You pay at the next step.', 'europarcel-com' ) )
				)
			)
		);
	}

	/** The usual day of a small shop: one to three orders, each with everything it needs. */
	function Few( { store, rows, account, setAccount } ) {
		const left = rows.filter( ( row ) => ! madeOf( row ) );
		const waiting = left.length;
		// Said once for all of them, with everything that misses
		const total = sum( left.filter( ( row ) => row.quotes && offerOf( row ) ) );
		const poor = app.canShip && account && account.connected && total > account.balance + 0.004;
		return h(
			'section',
			{ className: 'ea-few ea-few--' + Math.min( rows.length, 3 ) },
			// After the last one, its own finish says enough
			waiting > 0 &&
				h(
					'div',
					{ className: 'ea-few__head' },
					h( Shield ),
					h( 'h2', null, /* translators: %d: number of parcels */ sprintf( _n( 'You have %d parcel to send', 'You have %d parcels to send', waiting, 'europarcel-com' ), waiting ) ),
					h( 'p', null, app.canShip ? __( 'You pay only when you press the button.', 'europarcel-com' ) : __( 'The AWBs are made by a colleague who can use the wallet.', 'europarcel-com' ) )
				),
			poor && h( Poor, { account, price: total } ),
			h(
				'div',
				{ className: 'ea-few__list' },
				rows.map( ( row ) =>
					h(
						'article',
						{ key: row.order.id, className: 'ea-card' },
						h( OrderBox, {
							orderId: row.order.id,
							start: row,
							look: 'quick',
							wallet: account,
							poorSaid: poor,
							onChange: ( view ) => {
								// Priced or made here, the order stays in its place also when something is missing after a change
								store.change( row.order.id, view.shipments ? { ...view, failed: '', quick: row.quick || !! row.quotes || !! madeOf( view ) } : view );
								if ( view.account ) {
									setAccount( view.account );
								}
							},
						} )
					)
				)
			)
		);
	}

	const KINDS = {
		order: [ 'map-pin-off', 'bad' ],
		locker: [ 'clock-alert', 'wait' ],
		problem: [ 'octagon-alert', 'bad' ],
		stopped: [ 'wallet', 'bad' ],
		pending: [ 'clock-alert', 'wait' ],
		lost: [ 'octagon-alert', 'bad' ],
		unused: [ 'package', 'wait' ],
		back: [ 'undo-2', 'off' ],
	};

	/** Why an order that was cancelled or refunded gets no AWB. */
	function closedText( order ) {
		/* translators: %s: status of the order */
		return sprintf( __( 'It has the status "%s", so it does not get an AWB.', 'europarcel-com' ), order.status_label );
	}

	/** Orders that miss something and parcels that need somebody. */
	function ToSolve( { today, fix, go, open, write } ) {
		const [ all, setAll ] = useState( false );
		const orders = fix.map( ( row ) => {
			const wrong = problems( row.draft, row.quotes_error );
			let text = row.quotes_error ? row.quotes_error.message : '';
			if ( row.order.closed ) {
				text = closedText( row.order );
			} else if ( wrong.length ) {
				text = wrong[ 0 ].message;
			} else if ( stopOf( row ) === 'customs' ) {
				text = __( 'Needs the customs data of the products.', 'europarcel-com' );
			} else if ( row.quotes ) {
				text = noOffer( row.quotes, row.draft );
			}
			return { key: 'o' + row.order.id, kind: 'order', name: '#' + row.order.number + ' ' + row.draft.address.contact, text, act: h( Btn, { size: 'small', onClick: () => go( 'ready', { open: row.order.id } ) }, __( 'Correct', 'europarcel-com' ) ) };
		} );
		const parcels = today.attention.map( ( { kind, text, shipment } ) => {
			const { order } = shipment;
			const see = () => open( shipment );
			let act = h( Btn, { size: 'small', onClick: see }, __( 'See', 'europarcel-com' ) );
			if ( order && order.phone && kind === 'problem' && ! shipment.comes_back ) {
				act = h( Btn, { size: 'small', icon: 'phone', href: 'tel:' + order.phone, title: order.phone }, __( 'Call', 'europarcel-com' ) );
			} else if ( order && ( order.phone || order.email ) && kind === 'locker' ) {
				act = h( Btn, { size: 'small', icon: 'message-square', onClick: () => write( shipment ) }, __( 'Write', 'europarcel-com' ) );
			} else if ( shipment.can_cancel && app.canShip && [ 'stopped', 'unused', 'pending' ].includes( kind ) && ! shipment.can_retry ) {
				act = h( Btn, { size: 'small', onClick: see }, __( 'Get the money back', 'europarcel-com' ) );
			}
			return { key: 's' + shipment.id, kind, name: order ? '#' + order.number + ' ' + order.customer : shipment.awb, text, act, see };
		} );
		const items = orders.concat( parcels );
		const count = orders.length + today.attention_count;
		if ( ! items.length ) {
			return null;
		}
		const shown = all ? items : items.slice( 0, 5 );
		return h(
			'section',
			{ className: 'ea-card ea-solve' },
			h( 'header', null, h( 'h2', null, __( 'To solve', 'europarcel-com' ) ), h( 'span', { className: 'ea-count' }, count ) ),
			h(
				'ul',
				null,
				shown.map( ( item ) =>
					h(
						'li',
						{ key: item.key },
						h( 'span', { className: 'ea-sign ea-sign--' + KINDS[ item.kind ][ 1 ] }, h( Icon, { name: KINDS[ item.kind ][ 0 ] } ) ),
						h( 'div', null, item.see ? h( Act, { onClick: item.see }, item.name ) : h( 'b', null, item.name ), h( 'p', null, item.text ) ),
						item.act
					)
				)
			),
			items.length > shown.length && h( Act, { className: 'ea-more', onClick: () => setAll( true ) }, /* translators: %d: number of parcels */ sprintf( __( 'See all %d', 'europarcel-com' ), items.length ), h( Icon, { name: 'chevron-down', size: 18 } ) )
		);
	}

	/** What the couriers take today and what the shop takes to lockers. */
	function HandOver( { groups } ) {
		if ( ! groups.length ) {
			return null;
		}
		const ids = groups.reduce( ( all, group ) => all.concat( group.ids ), [] );
		return h(
			'section',
			{ className: 'ea-card ea-out' },
			h( 'header', null, h( 'h2', null, __( 'To hand over', 'europarcel-com' ) ), h( Act, { href: sheetUrl( 'handover', ids ), target: '_blank' }, h( Icon, { name: 'clipboard-list', size: 17 } ), __( 'Handover list', 'europarcel-com' ) ) ),
			h(
				'ul',
				null,
				groups.map( ( group ) => {
					let how = group.place ? /* translators: %s: locker name */ sprintf( __( 'you take them to %s', 'europarcel-com' ), group.place ) : __( 'you take them to a locker', 'europarcel-com' );
					if ( group.way === 'door' ) {
						how = group.day ? /* translators: %s: day */ sprintf( __( 'the courier comes %s (estimated)', 'europarcel-com' ), group.day ) : __( 'the courier comes to you', 'europarcel-com' );
					}
					return h(
						'li',
						{ key: group.carrier_id + group.way },
						h( Logo, { carrier: group.carrier_id } ),
						h( 'div', null, h( 'b', null, group.name ), h( 'p', null, how ) ),
						/* translators: %d: number of parcels */
						h( 'span', { className: 'ea-strong' }, sprintf( _n( '%d parcel', '%d parcels', group.ids.length, 'europarcel-com' ), group.ids.length ) )
					);
				} )
			)
		);
	}

	/** Small things under the big ones: labels without paper and the money from the couriers. */
	function Rows( { today, go } ) {
		const { unprinted, cod } = today;
		const rows = [];
		if ( unprinted.length ) {
			rows.push( h( 'li', { key: 'print' }, h( 'span', { className: 'ea-sign ea-sign--go' }, h( Icon, { name: 'printer' } ) ), h( 'div', null, h( 'b', null, /* translators: %d: number of labels */ sprintf( _n( '%d label is not printed', '%d labels are not printed', unprinted.length, 'europarcel-com' ), unprinted.length ) ) ), h( LabelsBtn, { ids: unprinted, size: 'small', icon: undefined }, __( 'Print', 'europarcel-com' ) ) ) );
		}
		if ( cod && ( cod.due > 0 || cod.moving > 0 ) ) {
			rows.push( h( 'li', { key: 'cod' }, h( 'span', { className: 'ea-sign ea-sign--go' }, h( Icon, { name: 'banknote' } ) ), h( 'div', null, h( 'b', null, cod.due > 0 ? /* translators: %s: amount */ sprintf( __( '%s from cash on delivery are on their way to you', 'europarcel-com' ), money( cod.due ) ) : /* translators: %s: amount */ sprintf( __( '%s to collect from customers', 'europarcel-com' ), money( cod.moving ) ) ), cod.due > 0 && cod.moving > 0 && h( 'p', null, /* translators: %s: amount */ sprintf( __( '%s more at parcels on the road', 'europarcel-com' ), money( cod.moving ) ) ) ), h( Btn, { size: 'small', onClick: () => go( 'money' ) }, __( 'Details', 'europarcel-com' ) ) ) );
		}
		return rows.length ? h( 'section', { className: 'ea-card ea-solve' }, h( 'ul', null, rows ) ) : null;
	}

	/** What happens now in the shop and what has to be done, the most urgent first. */
	function Today( { store, account, setAccount, go, open, write, turn } ) {
		const [ today, setToday ] = useState( null );
		const [ error, setError ] = useState( null );
		const read = () => {
			setError( null );
			request( 'GET', 'today' ).then( ( answer ) => {
				setToday( answer );
				if ( answer.cod && answer.cod.is_old ) {
					// The sums of the shop are shown at once, those of eAWB when they come
					request( 'GET', 'money', { only_sums: 1 } ).then( ( { sums } ) => setToday( ( before ) => ( { ...before, cod: sums } ) ), () => {} );
				}
			}, setError );
		};
		const madeNow = store.rows ? store.rows.filter( madeOf ).length : 0;
		useEffect( read, [ turn, madeNow ] );
		if ( ! store.rows && ! store.error ) {
			return h( Fragment, null, h( 'section', { className: 'ea-hero is-loading', role: 'status' }, h( 'span', { className: 'screen-reader-text' }, __( 'Reading the orders...', 'europarcel-com' ) ), h( 'div', { className: 'ea-hero__in' }, h( Bone, { width: 380, height: 40 } ), h( Bone, { width: 260, height: 18 } ), h( Bone, { width: 220, height: 52 } ) ) ) );
		}
		const { waiting } = store;
		const fix = waiting.filter( ( row ) => WRONG.includes( stopOf( row ) ) && ! row.quick );
		const quick = ( store.rows || [] ).filter( ( row ) => ! row.skipped && ( row.quick || ( ! madeOf( row ) && ! fix.includes( row ) ) ) );
		const few = quick.length > 0 && waiting.length <= FEW && ! store.run;
		const handover = today && h( HandOver, { groups: today.handover } );
		// Only orders to correct: they are in their list, and what has to leave today comes first
		const nothingReady = fix.length > 0 && fix.length === waiting.length;
		return h(
			Fragment,
			null,
			h( Troubles, { store, account } ),
			error && h( Message, { type: 'error', actions: h( Btn, { size: 'small', onClick: read }, __( 'Try again', 'europarcel-com' ) ) }, error.message ),
			h(
				'div',
				{ className: 'ea-today' },
				few && h( Few, { store, rows: quick, account, setAccount } ),
				h(
					'div',
					{ className: 'ea-today__main' },
					! few && waiting.length > 0 && ! nothingReady && h( Hero, { store, go } ),
					nothingReady && today && ! today.handover.length && h( HeroFix, { fix, go } ),
					// With no order left, what has to leave today comes first
					waiting.length === 0 && handover,
					! few && ! waiting.length && ! store.error && h( Nothing, { today, go } ),
					waiting.length > 0 && handover,
					today && h( Rows, { today, go } )
				),
				today && h( ToSolve, { today, fix, go, open, write } )
			)
		);
	}

	/** Nothing to send now: where the other parcels are, or what a new shop can look at meanwhile. */
	function Nothing( { today, go } ) {
		const { moving = 0, locker = 0 } = ( today && today.road ) || {};
		const road = [
			/* translators: %d: number of parcels */
			moving > 0 && sprintf( _n( '%d parcel is on its way.', '%d parcels are on their way.', moving, 'europarcel-com' ), moving ),
			/* translators: %d: number of parcels */
			locker > 0 && sprintf( _n( '%d waits for the customer in a locker.', '%d wait for the customers in lockers.', locker, 'europarcel-com' ), locker ),
		].filter( Boolean );
		return h(
			'section',
			{ className: 'ea-card ea-nothing' },
			h( Cube, { size: 40 } ),
			h( 'div', null, h( 'h2', null, __( 'Nothing to send now', 'europarcel-com' ) ), h( 'p', null, road.length ? road.join( ' ' ) : __( 'A new order appears here by itself, with its price and its courier.', 'europarcel-com' ) ) ),
			today && today.has_any && h( Btn, { onClick: () => go( 'shipments' ) }, __( 'See the shipments', 'europarcel-com' ) ),
			today && ! today.has_any && app.canManage && h( Btn, { href: app.settingsUrl + '#shop' }, __( 'See what your customers see', 'europarcel-com' ) )
		);
	}

	/* ---------- Orders to ship ---------- */

	/** One order of the list. */
	function Row( { row, store, open, onOpen } ) {
		const { order, draft } = row;
		const stop = stopOf( row );
		const made = madeOf( row );
		const offer = row.quotes && offerOf( row );
		const locker = draft.delivery.type === 'locker' ? draft.delivery.locker : null;
		const failed = row.failed || ( row.queue && row.queue.state === 'failed' ? row.queue.message : '' );
		const warning = draft.issues.find( ( issue ) => issue.level === 'warning' && issue.code !== 'email' );
		const wrong = problems( draft, row.quotes_error );
		let line = [ locker ? lockerName( locker ) : townLine( draft.address ), weightLine( draft ), draft.cod_amount > 0 && __( 'cash on delivery', 'europarcel-com' ) ].filter( Boolean ).join( ' · ' );
		let tone = '';
		if ( made ) {
			line = h( State, { step: made.step, label: made.awb ? made.awb : made.label, size: 16 } );
		} else if ( row.working || stop === 'making' ) {
			line = __( 'Making the AWB...', 'europarcel-com' );
		} else if ( stop === 'checking' || stop === 'waiting' ) {
			line = stop === 'checking' ? __( 'We are checking if the AWB was made', 'europarcel-com' ) : store.run ? __( 'In line', 'europarcel-com' ) : __( 'In line, the AWB is made by itself', 'europarcel-com' );
			tone = 'is-wait';
		} else if ( stop === 'closed' ) {
			line = closedText( order );
			tone = 'is-bad';
		} else if ( stop === 'fix' ) {
			line = wrong[ 0 ].message;
			tone = 'is-bad';
		} else if ( [ 'error', 'offer', 'customs' ].includes( stop ) ) {
			line = { error: row.quotes_error && row.quotes_error.message, offer: row.quotes && noOffer( row.quotes, draft ), customs: __( 'Needs the customs data of the products.', 'europarcel-com' ) }[ stop ];
			tone = 'is-bad';
		} else if ( failed ) {
			line = failed;
			tone = 'is-bad';
		} else if ( order.unpaid || warning || ( offer && isHigh( draft, offer ) ) ) {
			/* translators: %s: status of the order */
			const why = order.unpaid ? sprintf( __( 'not paid yet (%s)', 'europarcel-com' ), order.status_label ) : warning ? warning.message : __( 'The price is higher than usual.', 'europarcel-com' );
			line = [ locker ? lockerName( locker ) : townLine( draft.address ), why ].join( ' · ' );
			tone = 'is-wait';
		}
		const free = ! stop && ! made && ! row.working;
		return h(
			'li',
			{ className: 'ea-row' + ( open ? ' is-open' : '' ) + ( free && store.isPicked( row ) && app.canShip ? ' is-picked' : '' ) + ( made ? ' is-made' : '' ) },
			app.canShip && ( free ? h( Tick, { alone: true, /* translators: %s: order number */ label: sprintf( __( 'Choose the order %s', 'europarcel-com' ), order.number ), checked: store.isPicked( row ), disabled: !! store.run, onChange: ( on ) => store.pick( order.id, on ) } ) : h( 'span', { className: 'ea-row__sign ' + tone }, row.working || stop === 'making' ? h( Spin ) : made ? h( Icon, { name: 'circle-check' } ) : stop === 'price' ? null : h( Icon, { name: tone === 'is-wait' ? 'clock-alert' : 'octagon-alert' } ) ) ),
			h( 'button', { type: 'button', className: 'ea-row__open', 'aria-current': open || undefined, onClick: onOpen }, h( 'b', null, draft.address.contact || __( 'No name', 'europarcel-com' ), ' ', h( 'small', null, '#' + order.number ) ), h( 'span', { className: tone }, line ) ),
			h(
				'div',
				{ className: 'ea-row__price' },
				made
					? h( Logo, { carrier: made.carrier_id, scale: 0.55 } )
					: free && offer
					? h( Fragment, null, h( 'b', null, money( offer.price ) ), h( CourierPick, { row, offer, disabled: !! store.run || ! app.canShip, onChange: ( chosen ) => store.change( order.id, { chosen } ) } ) )
					: stop === 'price' && app.canShip && ! store.down && h( Bone, { width: 62 } )
			)
		);
	}

	/** Courier of one order of the list, changed on the spot. */
	function CourierPick( { row, offer, disabled, onChange } ) {
		const { offers } = row.quotes;
		if ( offers.length < 2 || disabled ) {
			return h( 'span', { className: 'ea-courier' }, offerName( offer ) );
		}
		const way = ( item ) => ( item.handover === 'locker' ? wayOf( item ) : '' );
		return h(
			'span',
			{ className: 'ea-courier ea-courier--pick' },
			h( 'span', { 'aria-hidden': true }, offerName( offer ), h( Icon, { name: 'chevron-down', size: 15 } ) ),
			h( 'select', { value: offer.key, /* translators: %s: order number */ 'aria-label': sprintf( __( 'Courier for the order %s', 'europarcel-com' ), row.order.number ), onChange: ( event ) => onChange( event.target.value ) }, offers.map( ( item ) => h( 'option', { key: item.key, value: item.key }, [ offerName( item ), money( item.price ), way( item ) ].filter( Boolean ).join( ' · ' ) ) ) )
		);
	}

	/** A part of the list with its name. */
	function Group( { title, rows, store, opened, onOpen } ) {
		const [ all, setAll ] = useState( false );
		if ( ! rows.length ) {
			return null;
		}
		const shown = all ? rows : rows.slice( 0, FIRST_ROWS );
		return h(
			'section',
			{ className: 'ea-group' },
			h( 'h3', null, title, ' ', h( 'span', null, '(' + rows.length + ')' ) ),
			h( 'ul', null, shown.map( ( row ) => h( Row, { key: row.order.id, row, store, open: opened === row.order.id, onOpen: () => onOpen( row.order.id ) } ) ) ),
			rows.length > shown.length && h( Act, { className: 'ea-more', onClick: () => setAll( true ) }, /* translators: %d: number of orders */ sprintf( __( 'Show all %d', 'europarcel-com' ), rows.length ), h( Icon, { name: 'chevron-down', size: 18 } ) )
		);
	}

	/**
	 * The best offer of a courier for a row, for the way the parcel leaves now when there is one
	 *
	 * @param {Object} row     Row.
	 * @param {number} carrier Courier id.
	 * @return {Object|undefined} Offer.
	 */
	function offerFrom( row, carrier ) {
		const own = row.quotes.offers.filter( ( offer ) => offer.carrier_id === carrier );
		return own.find( ( offer ) => offer.handover === offerOf( row ).handover ) || own[ 0 ];
	}

	/** Courier for all the chosen orders at once. */
	function SameCourier( { rows, store } ) {
		const best = ( row ) => row.quotes.offers.find( ( offer ) => offer.key === row.quotes.recommended ) || row.quotes.offers[ 0 ];
		const carriers = {};
		rows.forEach( ( row ) => row.quotes.offers.forEach( ( offer ) => { carriers[ offer.carrier_id ] = offer.carrier_name; } ) );
		const options = Object.keys( carriers ).map( Number ).map( ( id ) => {
			const fits = rows.filter( ( row ) => offerFrom( row, id ) );
			const total = rows.reduce( ( all, row ) => all + ( offerFrom( row, id ) || offerOf( row ) ).price, 0 );
			return { id, fits: fits.length, total, label: carriers[ id ] };
		} ).sort( ( a, b ) => b.fits - a.fits || a.total - b.total );
		if ( options.length < 2 ) {
			return null;
		}
		const used = [ ...new Set( rows.map( ( row ) => offerOf( row ).carrier_id ) ) ];
		const isBest = rows.every( ( row ) => offerOf( row ).key === best( row ).key );
		const value = isBest ? 'best' : used.length === 1 ? String( used[ 0 ] ) : 'mixed';
		const pick = ( picked ) => rows.forEach( ( row ) => {
			const offer = picked === 'best' ? best( row ) : offerFrom( row, Number( picked ) );
			if ( offer ) {
				store.change( row.order.id, { chosen: offer.key } );
			}
		} );
		return h( Pick, {
			label: /* translators: %d: number of orders */ sprintf( _n( 'Courier for the chosen order', 'Courier for the %d chosen orders', rows.length, 'europarcel-com' ), rows.length ),
			value,
			onChange: pick,
			options: [
				{ value: 'best', label: ( app.preferred ? __( 'Your usual courier', 'europarcel-com' ) : __( 'The cheapest for each', 'europarcel-com' ) ) + ' · ' + money( rows.reduce( ( all, row ) => all + best( row ).price, 0 ) ) },
				...( value === 'mixed' ? [ { value: 'mixed', label: __( 'Chosen order by order', 'europarcel-com' ), disabled: true } ] : [] ),
				...options.map( ( option ) => ( { value: String( option.id ), label: option.fits === rows.length ? option.label + ' · ' + money( option.total ) : /* translators: 1: courier, 2: orders it takes, 3: all orders, 4: total */ sprintf( __( '%1$s for %2$d of %3$d · %4$s in all', 'europarcel-com' ), option.label, option.fits, rows.length, money( option.total ) ) } ) ),
			],
		} );
	}

	/** What the chosen orders cost, by courier, and the button that pays. */
	function Batch( { store, account } ) {
		const rows = store.selected;
		if ( store.unsure ) {
			return h( 'div', { className: 'ea-panel ea-panel--empty' }, h( Cube, { size: 40 } ), h( 'p', null, __( 'First we find out what happened with the orders you sent.', 'europarcel-com' ) ) );
		}
		if ( ! rows.length ) {
			return h( 'div', { className: 'ea-panel ea-panel--empty' }, h( Cube, { size: 40 } ), h( 'p', null, store.pricing ? __( 'Reading the prices...', 'europarcel-com' ) : __( 'Tick the orders that leave together, or open one.', 'europarcel-com' ) ) );
		}
		const total = sum( rows );
		const balance = account && account.connected ? account.balance : 0;
		let left = balance;
		const enough = rows.filter( ( row ) => {
			left -= offerOf( row ).price;
			return left > -0.005;
		} );
		const poor = total > balance + 0.004;
		const groups = {};
		rows.forEach( ( row ) => {
			const offer = offerOf( row );
			const key = offer.carrier_id + offer.handover;
			groups[ key ] = groups[ key ] || { offer, count: 0, price: 0 };
			groups[ key ].count++;
			groups[ key ].price += offer.price;
		} );
		// Until every price is read, the sum changes under the hand of the one who presses
		const button = ( list ) => h( Btn, { kind: 'pay', size: 'big', disabled: ! app.sameSite || store.pricing > 0, onClick: () => store.start( list ), price: money( sum( list ) ) }, list === rows ? /* translators: %d: number of AWBs */ sprintf( _n( 'Make %d AWB', 'Make %d AWBs', list.length, 'europarcel-com' ), list.length ) : /* translators: %d: number of AWBs */ sprintf( _n( 'Make only the first one', 'Make only the first %d', list.length, 'europarcel-com' ), list.length ) );
		return h(
			'div',
			{ className: 'ea-panel' },
			h(
				'div',
				{ className: 'ea-panel__in' },
				/* translators: %d: number of orders */
				h( 'h2', null, store.pricing ? __( 'Reading the prices...', 'europarcel-com' ) : /* translators: %d: number of orders */ sprintf( _n( '%d order ready for its AWB', '%d orders ready for their AWBs', rows.length, 'europarcel-com' ), rows.length ) ),
				h( 'p', { className: 'ea-big' }, money( total ) ),
				h( 'p', { className: 'ea-sub' }, rows.length > 1 ? /* translators: %s: average price */ sprintf( __( 'with VAT, %s on average for a parcel', 'europarcel-com' ), money( total / rows.length ) ) : __( 'with VAT', 'europarcel-com' ) ),
				h( SameCourier, { rows, store } ),
				h(
					'table',
					{ className: 'ea-table' },
					h( 'thead', null, h( 'tr', null, h( 'th', { scope: 'col' }, __( 'Courier', 'europarcel-com' ) ), h( 'th', { scope: 'col' }, __( 'Parcels', 'europarcel-com' ) ), h( 'th', { scope: 'col' }, __( 'How they leave', 'europarcel-com' ) ), h( 'th', { scope: 'col', className: 'is-number' }, __( 'Cost', 'europarcel-com' ) ) ) ),
					h( 'tbody', null, Object.keys( groups ).map( ( key ) => {
						const { offer, count, price } = groups[ key ];
						return h( 'tr', { key }, h( 'td', null, h( 'span', { className: 'ea-carrier' }, h( Logo, { carrier: offer.carrier_id } ), h( 'span', null, offer.carrier_name ) ) ), h( 'td', { 'data-label': __( 'parcels:', 'europarcel-com' ) }, count ), h( 'td', null, offer.handover === 'locker' ? __( 'you take them to a locker', 'europarcel-com' ) : offer.pickup_date ? /* translators: %s: day */ sprintf( __( 'the courier comes %s (estimated)', 'europarcel-com' ), ui.day( offer.pickup_date ) ) : __( 'the courier comes to you', 'europarcel-com' ) ), h( 'td', { className: 'is-number' }, h( 'b', null, money( price ) ) ) );
					} ) )
				)
			),
			h(
				'div',
				{ className: 'ea-pay' },
				poor ? h( Poor, { account: { ...account, balance }, price: total } ) : h( 'div', { className: 'ea-pay__text' }, h( 'span', null, /* translators: %s: balance */ sprintf( __( 'In the wallet: %s.', 'europarcel-com' ), money( balance ) ) ), h( 'span', null, /* translators: %s: balance */ sprintf( __( '%s stay.', 'europarcel-com' ), money( balance - total ) ) ) ),
				( ! poor || enough.length > 0 ) && button( poor ? enough : rows )
			)
		);
	}

	/** Small label of an order: an outline until its AWB is made. */
	function Label( { row, item, now } ) {
		const made = item && item.view && madeOf( item.view );
		const state = made ? 'is-made' : item ? 'is-not' : now ? 'is-now' : '';
		return h(
			'li',
			{ className: 'ea-label-card ' + state },
			h( 'span', { className: 'ea-label-card__top' }, made ? h( Logo, { carrier: made.carrier_id, scale: 0.55 } ) : now ? h( Spin ) : item ? h( Icon, { name: 'octagon-alert', size: 18 } ) : null ),
			h( 'b', null, row.draft.address.contact ),
			h( 'span', null, made ? made.awb || made.label : item ? __( 'not made', 'europarcel-com' ) : '#' + row.order.number ),
			made && h( 'i', { 'aria-hidden': true } )
		);
	}

	/** A run while it goes: each outline becomes a label. */
	function Running( { run } ) {
		const place = useFocus();
		const at = Math.min( run.done.length + 1, run.list.length );
		return h(
			'div',
			{ className: 'ea-panel', ref: place, tabIndex: -1 },
			h(
				'div',
				{ className: 'ea-panel__in' },
				/* translators: 1: number of the AWB that is made now, 2: all */
				h( 'h2', { role: 'status' }, sprintf( __( 'Making %1$d of %2$d', 'europarcel-com' ), at, run.list.length ) ),
				h( 'progress', { max: run.list.length, value: run.done.length } ),
				h( 'ul', { className: 'ea-labels' }, run.list.map( ( row ) => h( Label, { key: row.order.id, row, now: run.now === row.order.id, item: run.done.find( ( item ) => item.row.order.id === row.order.id ) } ) ) ),
				h( 'p', { className: 'ea-sub' }, run.isResumed ? __( 'These orders were left in line, so the page goes on with them.', 'europarcel-com' ) : __( 'You can close the page: the rest are made by themselves in a few minutes.', 'europarcel-com' ) )
			)
		);
	}

	/** What came out of a run and what follows: print, prepare, hand over. */
	function After( { store, account, go, onOpen } ) {
		const { results } = store;
		const [ printed, setPrinted ] = useState( false );
		const place = useFocus();
		const print = useRef( null );
		const group = ( name ) => results.filter( ( item ) => item.group === name );
		const all = group( 'made' );
		const made = all.filter( ( item ) => madeOf( item.view ).awb );
		const pending = all.filter( ( item ) => ! madeOf( item.view ).awb );
		const failed = group( 'failed' );
		const checking = group( 'checking' );
		const later = group( 'later' );
		const had = group( 'had' );
		// Also those found on eawb.ro: they leave with the others
		const ids = made.concat( had ).map( ( item ) => madeOf( item.view ) ).filter( ( shipment ) => shipment && shipment.can_print ).map( ( shipment ) => shipment.id );
		useEffect( () => {
			if ( print.current ) {
				print.current.focus( { preventScroll: true } );
			}
		}, [] );
		const names = ( items, act ) => h( 'ul', { className: 'ea-names' }, items.map( ( item ) => h( 'li', { key: item.row.order.id }, h( 'span', null, h( 'b', null, '#' + item.row.order.number + ' ' + item.row.draft.address.contact ), item.error && ': ' + item.error.message ), act && h( Act, { onClick: () => onOpen( item.row.order.id ) }, act ) ) ) );
		return h(
			'div',
			{ className: 'ea-panel ea-after', ref: place, tabIndex: -1 },
			( made.length > 0 || ids.length > 0 ) &&
				h(
					'div',
					{ className: 'ea-after__top' },
					h( Shield, { draws: true } ),
					/* translators: %d: number of AWBs */
					h( 'h2', { role: 'status' }, sprintf( _n( '%d AWB is ready', '%d AWBs are ready', made.length || ids.length, 'europarcel-com' ), made.length || ids.length ) ),
					account && account.connected && h( 'p', null, /* translators: %s: balance */ sprintf( __( '%s stay in the wallet.', 'europarcel-com' ), money( account.balance ) ) ),
					ids.length > 0 &&
						h(
							'div',
							{ className: 'ea-acts' },
							printed
								? h( Fragment, null, h( 'span', null, __( 'Did all of them come out?', 'europarcel-com' ) ), h( LabelsBtn, { ids }, __( 'Print again', 'europarcel-com' ) ) )
								: h( LabelsBtn, { ids, first: print, size: 'big', onClick: () => setPrinted( ids.length <= 100 ) }, /* translators: %d: number of labels */ sprintf( _n( 'Print %d label', 'Print %d labels', ids.length, 'europarcel-com' ), ids.length ) )
						)
				),
			h(
				'div',
				{ className: 'ea-panel__in' },
				failed.length > 0 && h( Message, { type: 'error', title: /* translators: %d: number of orders */ sprintf( _n( '%d AWB was not made and was not paid', '%d AWBs were not made and were not paid', failed.length, 'europarcel-com' ), failed.length ) }, names( failed, __( 'Open', 'europarcel-com' ) ) ),
				checking.length > 0 && h( Message, { type: 'warning', title: __( 'The connection was lost. Do not press again.', 'europarcel-com' ) }, __( 'We check which AWBs were made. The answer appears here by itself.', 'europarcel-com' ), names( checking ) ),
				later.length > 0 && h( Message, { type: 'warning', title: /* translators: %d: number of orders */ sprintf( _n( '%d order waits in line', '%d orders wait in line', later.length, 'europarcel-com' ), later.length ) }, later.some( ( item ) => item.offline ) ? __( 'This page lost the connection with your shop. The shop goes on by itself with their AWBs, and they appear here when the connection is back.', 'europarcel-com' ) : __( 'eAWB does not answer now. Their AWBs are made by themselves when it answers again.', 'europarcel-com' ), names( later ) ),
				pending.length > 0 && h( Message, { type: 'warning', title: /* translators: %d: number of orders */ sprintf( _n( '%d order is paid, but the courier did not give its AWB number yet', '%d orders are paid, but the courier did not give their AWB numbers yet', pending.length, 'europarcel-com' ), pending.length ) }, __( 'Do not make another AWB. Open the order to ask for the number again, or to cancel it and get the money back.', 'europarcel-com' ), names( pending, __( 'Open', 'europarcel-com' ) ) ),
				had.length > 0 && h( Message, { type: 'info', title: __( 'These orders already had an AWB, nothing was paid for them', 'europarcel-com' ) }, names( had ) ),
				results.some( ( item ) => item.isResumed ) && made.length > 0 && h( 'p', { className: 'ea-sub' }, __( 'The labels made before the page was closed are on the Today page, at the labels that are not printed.', 'europarcel-com' ) ),
				made.length > 0 &&
					h(
						'ol',
						{ className: 'ea-steps' },
						ids.length > 0 && h( 'li', null, h( 'div', null, h( 'b', null, __( 'Prepare the parcels', 'europarcel-com' ) ), h( 'p', null, __( 'The list has the products of each order, in the order of the labels.', 'europarcel-com' ) ) ), h( Btn, { size: 'small', icon: 'list-checks', href: sheetUrl( 'pick', ids ), tab: true }, __( 'List of products', 'europarcel-com' ) ) ),
						ids.length > 0 && h( 'li', null, h( 'div', null, h( 'b', null, __( 'Hand them over', 'europarcel-com' ) ), h( 'p', null, __( 'The courier signs the list, so you have a proof.', 'europarcel-com' ) ) ), h( Btn, { size: 'small', icon: 'clipboard-list', href: sheetUrl( 'handover', ids ), tab: true }, __( 'Handover list', 'europarcel-com' ) ) )
					),
				h( 'div', { className: 'ea-links' }, h( Act, { onClick: () => go( 'shipments' ) }, __( 'See the shipments', 'europarcel-com' ) ), h( Act, { onClick: store.forget }, __( 'Back to the orders', 'europarcel-com' ) ) )
			)
		);
	}

	const SORTS = {
		old: () => 0,
		courier: ( a, b ) => ( a.quotes && b.quotes ? ( offerOf( a ) ? offerOf( a ).carrier_name : '' ).localeCompare( offerOf( b ) ? offerOf( b ).carrier_name : '' ) : 0 ),
		price: ( a, b ) => ( offerOf( b ) ? offerOf( b ).price : 0 ) - ( offerOf( a ) ? offerOf( a ).price : 0 ),
	};

	/** The orders to ship, with one of them or all the chosen ones open next to the list. */
	function Ready( { store, account, setAccount, go, start } ) {
		const wide = useWide();
		// Only one order was asked for, so it is shown at once
		const [ open, setOpen ] = useState( start.open || ( /^\d+$/.test( store.only ) ? Number( store.only ) : 0 ) );
		const [ sort, setSort ] = useState( 'old' );
		const [ sheet, setSheet ] = useState( false );
		const { rows, waiting, ready, selected, run, results, info, only } = store;
		const pressed = !! run && ! run.isResumed;
		useEffect( () => {
			if ( pressed ) {
				setOpen( 0 );
				setSheet( true );
			}
		}, [ pressed ] );
		useEffect( () => {
			// Asked for from the search while the list is already open
			if ( start.open ) {
				setOpen( start.open );
			}
		}, [ start ] );
		if ( ! rows ) {
			return h( Fragment, null, h( Troubles, { store, account } ), ! store.error && h( Loading, null, __( 'Reading the orders...', 'europarcel-com' ) ) );
		}
		const made = rows.filter( madeOf );
		const skipped = rows.filter( ( row ) => row.skipped );
		const going = waiting.filter( isGoing );
		const stopped = waiting.filter( ( row ) => WRONG.includes( stopOf( row ) ) && ! row.working );
		const others = waiting.filter( ( row ) => ! stopped.includes( row ) && ! going.includes( row ) ).slice().sort( SORTS[ sort ] );
		const allPicked = ready.length > 0 && selected.length === ready.length;
		const opened = rows.find( ( row ) => row.order.id === open );
		const show = ( id ) => setOpen( id );
		const pickAndShow = { ...store, pick: ( id, on ) => { store.pick( id, on ); setOpen( 0 ); } };
		const box = ( look ) =>
			h( OrderBox, {
				key: open,
				orderId: open,
				start: opened,
				look,
				wallet: account,
				onSkip: canSkip ? () => { store.skip( open, true ); setOpen( 0 ); } : undefined,
				onChange: ( view ) => {
					store.change( open, view.shipments ? { ...view, failed: '' } : view );
					if ( view.account ) {
						setAccount( view.account );
					}
				},
			} );
		const canSkip = opened && app.canShip && ! madeOf( opened ) && ! opened.skipped && ! isGoing( opened );
		const work = run ? h( Running, { run } ) : results ? h( After, { key: results.length + '-' + results[ 0 ].row.order.id, store, account, go, onOpen: show } ) : h( Batch, { store, account } );
		const head = h(
			'div',
			{ className: 'ea-title' },
			h( 'h2', null, __( 'To ship', 'europarcel-com' ) ),
			only && h( Act, { onClick: () => { window.history.replaceState( null, '', app.pageUrl + '&tab=ready' ); store.setOnly( '' ); } }, __( 'Show all the orders to ship', 'europarcel-com' ) )
		);
		const notes = h(
			Fragment,
			null,
			h( Troubles, { store, account } ),
			/* translators: %d: number of orders */
			only && info.have_awb > 0 && h( Message, { type: 'info' }, sprintf( _n( '%d order already has an AWB and was left out.', '%d orders already have an AWB and were left out.', info.have_awb, 'europarcel-com' ), info.have_awb ) ),
			! only && app.canShip && waiting.some( ( row ) => row.order.is_old && ! store.isPicked( row ) ) && h( Message, { type: 'info' }, __( 'The orders placed before you turned AWBs on here are not ticked: you may have sent them already.', 'europarcel-com' ) ),
			info.more && h( Message, { type: 'info' }, only ? __( 'You chose more than 100 orders. Only the first 100 are here; choose the others after these are done.', 'europarcel-com' ) : __( 'You see the 100 orders that wait for the longest. The others appear after these are sent.', 'europarcel-com' ) )
		);
		if ( ! waiting.length && ! made.length && ! skipped.length ) {
			return h( Fragment, null, head, notes, h( Nothing, { today: { has_any: true }, go } ) );
		}
		const list = h(
			'div',
			{ className: 'ea-card ea-list' },
			app.canShip &&
				waiting.length > 0 &&
				h(
					'div',
					{ className: 'ea-list__top' },
					h( 'label', null, h( Tick, { label: __( 'Choose all the ready orders', 'europarcel-com' ), checked: allPicked, some: selected.length > 0 && ! allPicked, disabled: !! run || ! ready.length, onChange: ( on ) => { store.pickAll( on ); setOpen( 0 ); } } ), h( 'span', null, store.pricing ? /* translators: 1: prices read, 2: all orders */ sprintf( __( 'Reading the prices: %1$d of %2$d', 'europarcel-com' ), waiting.length - store.pricing, waiting.length ) : selected.length ? /* translators: %d: number of orders */ sprintf( _n( '%d chosen', '%d chosen', selected.length, 'europarcel-com' ), selected.length ) : __( 'Choose all', 'europarcel-com' ) ) ),
					others.length > 5 && h( 'span', { className: 'ea-courier ea-courier--pick' }, h( 'span', { 'aria-hidden': true }, { old: __( 'Oldest first', 'europarcel-com' ), courier: __( 'By courier', 'europarcel-com' ), price: __( 'Most expensive first', 'europarcel-com' ) }[ sort ], h( Icon, { name: 'chevron-down', size: 15 } ) ), h( 'select', { value: sort, 'aria-label': __( 'Order of the list', 'europarcel-com' ), onChange: ( event ) => setSort( event.target.value ) }, h( 'option', { value: 'old' }, __( 'Oldest first', 'europarcel-com' ) ), h( 'option', { value: 'courier' }, __( 'By courier', 'europarcel-com' ) ), h( 'option', { value: 'price' }, __( 'Most expensive first', 'europarcel-com' ) ) ) )
				),
			h( Group, { title: __( 'Being made now', 'europarcel-com' ), rows: going, store: pickAndShow, opened: open, onOpen: show } ),
			h( Group, { title: __( 'To correct', 'europarcel-com' ), rows: stopped, store: pickAndShow, opened: open, onOpen: show } ),
			h( Group, { title: app.canShip ? __( 'Ready for the AWB', 'europarcel-com' ) : __( 'Waiting for the AWB', 'europarcel-com' ), rows: others, store: pickAndShow, opened: open, onOpen: show } ),
			h( Group, { title: __( 'Made now', 'europarcel-com' ), rows: made, store: pickAndShow, opened: open, onOpen: show } ),
			skipped.length > 0 && h( 'section', { className: 'ea-group' }, h( 'h3', null, __( 'They do not go with eAWB', 'europarcel-com' ) ), h( 'ul', null, skipped.map( ( row ) => h( 'li', { key: row.order.id, className: 'ea-row is-made' }, h( 'span', { className: 'ea-row__open' }, h( 'b', null, row.draft.address.contact, ' ', h( 'small', null, '#' + row.order.number ) ) ), h( Act, { onClick: () => store.skip( row.order.id, false ) }, __( 'Put it back', 'europarcel-com' ) ) ) ) ) )
		);
		if ( wide ) {
			return h( Fragment, null, head, notes, h( 'div', { className: 'ea-split' }, list, h( 'div', { className: 'ea-split__side' }, opened && ! run ? h( 'div', { className: 'ea-panel' }, h( 'div', { className: 'ea-panel__back' }, ( selected.length > 0 || results ) && app.canShip && h( Btn, { kind: 'quiet', size: 'small', icon: 'arrow-left', onClick: () => setOpen( 0 ) }, results ? __( 'Back to the AWBs made', 'europarcel-com' ) : /* translators: %d: number of orders */ sprintf( _n( 'Back to the chosen order', 'Back to the %d chosen orders', selected.length, 'europarcel-com' ), selected.length ) ) ), box( 'panel' ) ) : app.canShip ? work : h( 'div', { className: 'ea-panel ea-panel--empty' }, h( Cube, { size: 40 } ), h( 'p', null, __( 'Open an order to check where it goes.', 'europarcel-com' ) ) ) ) ) );
		}
		const closeSheet = () => {
			setSheet( false );
			if ( results ) {
				store.forget();
			}
		};
		return h(
			Fragment,
			null,
			head,
			notes,
			list,
			app.canShip && ! run && ! results && ! store.unsure && selected.length > 0 && h( 'div', { className: 'ea-bar' }, h( Btn, { kind: 'pay', size: 'big', disabled: store.pricing > 0, onClick: () => setSheet( true ), price: money( sum( selected ) ) }, /* translators: %d: number of orders */ sprintf( _n( 'Check %d order', 'Check the %d orders', selected.length, 'europarcel-com' ), selected.length ) ) ),
			opened && h( Dialog, { title: opened.draft.address.contact || __( 'No name', 'europarcel-com' ), sub: ui.orderLine( opened.order ), look: 'side', back: __( 'Back', 'europarcel-com' ), onClose: () => setOpen( 0 ) }, box( 'sheet' ) ),
			! opened && ( sheet || results ) && ( run || results || selected.length > 0 ) && h( Dialog, { title: run ? __( 'We make the AWBs', 'europarcel-com' ) : results ? __( 'Done', 'europarcel-com' ) : __( 'Before you pay', 'europarcel-com' ), look: 'side', locked: !! run, back: run ? undefined : __( 'Back', 'europarcel-com' ), onClose: () => ! run && closeSheet() }, work )
		);
	}

	/* ---------- Frame of the page ---------- */

	/** Search of orders and AWBs, over the page. */
	function Finder( { onClose, onShipment, go, store } ) {
		const [ text, setText ] = useState( '' );
		const [ found, setFound ] = useState( null );
		const [ error, setError ] = useState( null );
		// The name of a customer is searched from three letters on, a number from two digits
		const typed = text.trim().replace( /^#/, '' );
		const least = /^\d/.test( typed ) ? 2 : 3;
		useEffect( () => {
			if ( typed.length < least ) {
				setFound( null );
				return undefined;
			}
			let here = true;
			const timer = setTimeout( () => request( 'GET', 'find', { search: text.trim() } ).then( ( answer ) => { if ( here ) { setFound( answer.found ); setError( null ); } }, ( refused ) => here && setError( refused ) ), 250 );
			return () => {
				here = false;
				clearTimeout( timer );
			};
		}, [ text ] );
		const open = ( item ) => {
			onClose();
			if ( item.shipment ) {
				onShipment( item.shipment );
			} else if ( ( store.rows || [] ).some( ( row ) => row.order.id === item.id ) ) {
				go( 'ready', { open: item.id } );
			} else {
				window.location.href = item.url;
			}
		};
		return h(
			Dialog,
			{ title: __( 'Search', 'europarcel-com' ), look: 'small', className: 'ea-finder', onClose },
			h( 'div', { className: 'ea-field' }, h( 'span', { className: 'ea-field__in' }, h( Icon, { name: 'search' } ), h( 'input', { type: 'search', value: text, 'data-first': true, 'aria-label': __( 'Order number, customer or AWB', 'europarcel-com' ), placeholder: __( 'Order number, customer or AWB', 'europarcel-com' ), onChange: ( event ) => setText( event.target.value ) } ) ) ),
			h(
				'div',
				{ role: 'status' },
				error && h( Message, { type: 'error' }, error.message ),
				/* translators: %d: number of letters */
				typed.length > 0 && typed.length < least && h( 'p', { className: 'ea-sub' }, sprintf( __( 'Write at least %d characters.', 'europarcel-com' ), least ) ),
				found && ! found.length && h( 'p', { className: 'ea-sub' }, __( 'Nothing found. Try the order number, the name of the customer or the AWB.', 'europarcel-com' ) ),
				found && found.length > 0 && h( 'ul', { className: 'ea-found' }, found.map( ( item ) => h( 'li', { key: item.id }, h( 'button', { type: 'button', onClick: () => open( item ) }, h( 'span', null, h( 'b', null, '#' + item.number + ' ' + item.customer ), h( 'small', null, [ item.date, item.total, item.shipment && item.shipment.awb ].filter( Boolean ).join( ' · ' ) ) ), item.shipment ? h( State, { step: item.shipment.step, label: item.shipment.label } ) : h( 'span', { className: 'ea-sub' }, __( 'No AWB', 'europarcel-com' ) ) ) ) ) )
			)
		);
	}

	/** Money of the wallet, always in sight for those who can spend it. */
	function Wallet( { account } ) {
		if ( ! app.canShip || ! account || ! account.connected ) {
			return null;
		}
		return h(
			'div',
			{ className: 'ea-wallet' },
			h( 'span', { title: __( 'eAWB wallet', 'europarcel-com' ) }, h( Icon, { name: 'wallet', size: 19 } ), h( 'span', { className: 'screen-reader-text' }, __( 'eAWB wallet:', 'europarcel-com' ) ), h( 'b', null, money( account.balance ) ) ),
			h( NewTab, { href: app.walletUrl }, __( 'Add money', 'europarcel-com' ) )
		);
	}

	/** Everything on the page. */
	function Page() {
		const tabs = [
			{ name: 'today', label: __( 'Today', 'europarcel-com' ), icon: 'sun' },
			{ name: 'ready', label: __( 'To ship', 'europarcel-com' ), icon: 'package' },
			{ name: 'shipments', label: __( 'Shipments', 'europarcel-com' ), icon: 'truck' },
			...( app.canShip ? [ { name: 'money', label: __( 'Money', 'europarcel-com' ), icon: 'banknote' } ] : [] ),
		];
		const known = tabs.map( ( tab ) => tab.name ).concat( app.canManage ? [ 'settings' ] : [] );
		const wanted = () => {
			const params = new URLSearchParams( window.location.search );
			const name = params.get( 'tab' ) || ( params.get( 'orders' ) ? 'ready' : 'today' );
			return known.includes( name ) ? name : 'today';
		};
		const [ tab, setTab ] = useState( wanted );
		const [ start, setStart ] = useState( {} );
		const [ account, setAccount ] = useState( null );
		const [ finding, setFinding ] = useState( false );
		const [ shipment, setShipment ] = useState( null );
		const [ writing, setWriting ] = useState( null );
		const [ turn, setTurn ] = useState( 0 );
		const [ leaving, setLeaving ] = useState( null );
		const store = useReady( tab === 'today' || tab === 'ready', setAccount );
		const main = useRef( null );
		const show = ( name, options = {} ) => {
			window.history.pushState( null, '', app.pageUrl + ( name === 'today' ? '' : '&tab=' + name ) );
			setStart( { open: options.open || 0 } );
			setTab( name );
			window.scrollTo( { top: 0 } );
			main.current.focus( { preventScroll: true } );
		};
		// What was changed in the settings is not lost by a press on another tab
		const go = ( name, options ) => ( ui.unsaved && name !== 'settings' ? setLeaving( { name, options } ) : show( name, options ) );
		useEffect( () => {
			const back = () => {
				if ( ui.unsaved && wanted() !== 'settings' ) {
					const name = wanted();
					window.history.pushState( null, '', app.settingsUrl );
					setLeaving( { name } );
					return;
				}
				setTab( wanted() );
			};
			const key = ( event ) => {
				if ( event.key === '/' && ! event.ctrlKey && ! event.metaKey && ! event.altKey && ! event.target.closest( 'input, textarea, select, [contenteditable], dialog' ) ) {
					event.preventDefault();
					setFinding( true );
				}
			};
			window.addEventListener( 'popstate', back );
			document.addEventListener( 'keydown', key );
			return () => {
				window.removeEventListener( 'popstate', back );
				document.removeEventListener( 'keydown', key );
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps -- once.
		}, [] );
		useReturn( () => request( 'GET', 'account', { fresh: 1 } ).then( setAccount, () => {} ) );
		const link = ( name, content, extra ) => h( 'a', { key: name, href: app.pageUrl + '&tab=' + name, 'aria-current': tab === name ? 'page' : undefined, ...extra, onClick: ( event ) => { if ( ! event.metaKey && ! event.ctrlKey && event.button === 0 ) { event.preventDefault(); go( name ); } } }, content );
		const nav = ( where ) => h( 'nav', { className: 'ea-nav ea-nav--' + where, 'aria-label': 'eAWB' }, tabs.map( ( item ) => link( item.name, h( Fragment, null, h( Icon, { name: item.icon, size: 22 } ), h( 'span', null, item.label ), item.name === 'ready' && ( store.run ? h( Spin ) : ! store.only && store.waiting.length > 0 && h( 'b', null, store.waiting.length + ( store.info.more ? '+' : '' ) ) ) ) ) ) );
		return h(
			Fragment,
			null,
			h(
				'div',
				{ className: 'ea-top' },
				h( 'a', { className: 'ea-top__logo', href: app.pageUrl, onClick: ( event ) => { event.preventDefault(); go( 'today' ); } }, h( 'img', { src: app.logoUrl, alt: 'eAWB', width: 112, height: 40 } ) ),
				nav( 'top' ),
				h(
					'div',
					{ className: 'ea-top__tools' },
					h( 'button', { type: 'button', className: 'ea-search', 'aria-label': __( 'Search order, AWB', 'europarcel-com' ), onClick: () => setFinding( true ) }, h( Icon, { name: 'search' } ), h( 'span', { 'aria-hidden': true }, __( 'Search order, AWB', 'europarcel-com' ) ), h( 'kbd', { 'aria-hidden': true }, '/' ) ),
					h( Wallet, { account } ),
					app.canManage && link( 'settings', h( Icon, { name: 'settings', size: 22 } ), { className: 'ea-icon', 'aria-label': __( 'Settings', 'europarcel-com' ), title: __( 'Settings', 'europarcel-com' ) } )
				)
			),
			h(
				'div',
				{ className: 'ea-main ea-main--' + tab, ref: main, tabIndex: -1 },
				tab === 'today' && h( Today, { store, account, setAccount, go, open: setShipment, write: setWriting, turn } ),
				tab === 'ready' && h( Ready, { store, account, setAccount, go, start } ),
				tab === 'shipments' && h( Shipments, { open: setShipment, turn } ),
				tab === 'money' && h( Money, { open: setShipment, setAccount } ),
				tab === 'settings' && h( Settings, { setAccount } )
			),
			nav( 'bottom' ),
			finding && h( Finder, { store, go, onClose: () => setFinding( false ), onShipment: setShipment } ),
			leaving &&
				h(
					Confirm,
					{
						title: __( 'Leave without saving the settings?', 'europarcel-com' ),
						yes: __( 'Leave without saving', 'europarcel-com' ),
						onYes: () => {
							ui.unsaved = false;
							setLeaving( null );
							show( leaving.name, leaving.options );
						},
						onNo: () => setLeaving( null ),
					},
					h( 'p', null, __( 'What you changed is not kept.', 'europarcel-com' ) )
				),
			writing && h( ui.Write, { shipment: writing, onClose: () => setWriting( null ) } ),
			shipment &&
				h( ShipmentWindow, {
					key: shipment.id,
					shipment,
					onClose: () => setShipment( null ),
					onChange: ( next, wallet ) => {
						setShipment( next );
						setTurn( turn + 1 );
						if ( wallet ) {
							setAccount( wallet );
						}
					},
				} )
		);
	}

	/** Before AWBs are made in WooCommerce: what can be turned on, and the settings. */
	function Before() {
		const [ account, setAccount ] = useState( null );
		return h(
			Fragment,
			null,
			h( 'div', { className: 'ea-top' }, h( 'span', { className: 'ea-top__logo' }, h( 'img', { src: app.logoUrl, alt: 'eAWB', width: 112, height: 40 } ) ), h( 'div', { className: 'ea-top__tools' }, h( Wallet, { account } ) ) ),
			h( 'div', { className: 'ea-main ea-main--settings' }, h( Settings, { setAccount, before: Start } ) )
		);
	}

	ui.mount( 'europarcel-page', () => h( app.isFull ? Page : Before ) );
} )( window.wp );
