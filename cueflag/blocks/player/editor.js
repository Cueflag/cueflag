/**
 * cueflag/player in the editor. Plain JS against the wp globals (no build step); the front end is
 * render.php, so save() stores attributes only. helpers.js, listed before this file in block.json,
 * predicts what the server makes of the playback ID and the chapter lines.
 */
( function ( wp, helpers ) {
	const { registerBlockType, createBlock, parse } = wp.blocks;
	const { createElement: el, Fragment, useState, useEffect, useRef } = wp.element;
	const { InspectorControls, MediaUpload, MediaUploadCheck, useBlockProps } = wp.blockEditor;
	const { PanelBody, TextControl, TextareaControl, SelectControl, ToggleControl, Button, Placeholder, Modal, Notice, Spinner } = wp.components;
	const { __, _n, sprintf } = wp.i18n;
	const { idFrom, chapterSummary, titleFieldVisible, previewImage } = helpers;
	const apiFetch = wp.apiFetch;
	const speak = ( wp.a11y && wp.a11y.speak ) || function () {};
	const i18n = { __, _n, sprintf };
	// The Mux picker's per-user data (Block::editor_data()). Without wp.apiFetch neither the library
	// nor the single-ID lookup can call the site, so both stay off (the ID field works as before).
	const mux = ( window.cueflagEditor || {} ).mux || {};
	const bunny = ( window.cueflagEditor || {} ).bunny || {}; // only once the Bunny library and its API key are set
	const libraries = typeof apiFetch !== 'function' ? [] : [ mux.configured && mux.browse && 'mux', bunny.browse && 'bunny' ].filter( Boolean );
	const canBrowse = libraries.length > 0;
	const canLookup = typeof apiFetch === 'function' && !! mux.lookup;
	const LOOKUP_DELAY = 600; // ms after the last keystroke
	const isSigned = ( v ) => v !== '' && v !== undefined && ! [ 'off', 'no', '0', 'false' ].includes( String( v ).trim().toLowerCase() );
	// The site's settings, for "Site default" and for which controls can do anything (Block::register() prints them).
	const site = ( window.cueflagEditor || {} ).site || {};

	// The current look of the controls, without the deprecation warnings the old one now logs.
	const modern = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
	const text = ( props ) => el( TextControl, Object.assign( {}, modern, props ) );
	const select = ( props ) => el( SelectControl, Object.assign( {}, modern, props ) );

	const off = { label: __( 'Off', 'cueflag' ), value: 'off' };
	/** "Site default (On)", for the setting `key`; `names` are its choices' names when it isn't on or off. */
	const siteDefault = ( key, names ) => ( { label: helpers.siteDefaultLabel( site[ key ], names, i18n ), value: '' } );
	const choices = ( key, names ) => [ siteDefault( key, names ) ].concat( Object.keys( names ).map( ( value ) => ( { label: names[ value ], value } ) ) );
	// These overrides go either way.
	const tri = ( key ) => [ siteDefault( key ), { label: __( 'On', 'cueflag' ), value: 'on' }, off ];
	// Analytics overrides can only tighten: a player can turn them off, never on (Settings::effective).
	const offOnly = ( key ) => [ siteDefault( key ), off ];
	const titleModes = choices( 'title_display', { hide: __( 'Hide', 'cueflag' ), mux: __( 'Mux title', 'cueflag' ), custom: __( 'Custom', 'cueflag' ) } );
	const loadModes = choices( 'transcript_load', {
		open: __( 'When opened', 'cueflag' ),
		visible: __( 'When scrolled into view', 'cueflag' ),
		eager: __( 'With the page', 'cueflag' ),
	} );
	const completionModes = choices( 'fc_completion', { playhead: __( 'Plays to the end', 'cueflag' ), seconds: __( 'Seconds watched', 'cueflag' ) } );
	/** A button under a field in the side panel, with the space a control has, so the next label doesn't touch it. */
	const buttonRow = ( ...buttons ) => el( 'div', { style: { marginBottom: '16px' } }, ...buttons );
	const idLabel = __( 'Mux playback ID or video link', 'cueflag' );
	const isBunny = ( source ) => !! source && 'bunny' === source.provider;

	/** "<id> · 3 chapters", or "<id> · 1 chapter (2 lines skipped)". */
	function summary( id, chapters ) {
		const { kept, skipped } = chapterSummary( chapters );
		const count = sprintf(
			/* translators: %d: number of chapters the player will show */
			_n( '%d chapter', '%d chapters', kept, 'cueflag' ),
			kept
		);
		const counted = ! skipped ? count : sprintf(
			/* translators: 1: "3 chapters", 2: "2 lines skipped" */
			__( '%1$s (%2$s)', 'cueflag' ),
			count,
			sprintf(
				/* translators: %d: number of chapter lines the player will leave out */
				_n( '%d line skipped', '%d lines skipped', skipped, 'cueflag' ),
				skipped
			)
		);
		return id + ' · ' + counted;
	}

	/**
	 * The text field with a "Choose file" button that puts the picked attachment's ID in it. The
	 * button is named for its field (screen readers list buttons out of context), and a numeric
	 * value preselects that file in the media modal. onPick gets the ID and the picked attachment.
	 */
	function fileField( props, onPick, types, buttonLabel ) {
		const current = /^[0-9]+$/.test( props.value.trim() ) ? parseInt( props.value, 10 ) : undefined;
		return el( Fragment, null,
			text( props ),
			el( MediaUploadCheck, null, el( MediaUpload, {
				allowedTypes: types, value: current, onSelect: ( m ) => onPick( String( m.id ), m ),
				render: ( { open } ) => buttonRow( el( Button, { variant: 'secondary', onClick: open, __next40pxDefaultSize: true }, buttonLabel ) ),
			} ) )
		);
	}

	/** Whether the server will read this Transcript value as a source: "captions", a media ID or an http(s) URL. */
	function namesTranscript( value ) {
		const v = value.trim();
		return /^(captions|mux)$/i.test( v ) || /^[1-9][0-9]{0,17}$/.test( v ) || /^https?:\/\//i.test( v );
	}

	/** The playback ID field inside the placeholder, for editors that hide the block sidebar. */
	function IdForm( { value, onSubmit } ) {
		const [ draft, setDraft ] = useState( value );
		useEffect( () => setDraft( value ), [ value ] );
		return el( 'form', {
			className: 'cueflag-player-id-form',
			style: { display: 'flex', gap: '8px', alignItems: 'flex-end', width: '100%' },
			onSubmit: ( event ) => {
				event.preventDefault();
				onSubmit( draft.trim() );
			},
		},
		el( 'div', { style: { flex: '1' } }, text( { label: idLabel, value: draft, onChange: setDraft } ) ),
		el( Button, { variant: 'primary', type: 'submit', __next40pxDefaultSize: true, disabled: ! draft.trim() }, __( 'Use this video', 'cueflag' ) )
		);
	}


	const formatDate = ( t ) => new Date( t * 1000 ).toLocaleDateString( undefined, { year: 'numeric', month: 'short', day: 'numeric' } );
	const rowStyle = {
		display: 'flex', gap: '12px', alignItems: 'center', width: '100%', minHeight: '56px', padding: '8px 12px', boxSizing: 'border-box',
		textAlign: 'start', background: '#fff', border: '1px solid #ddd', borderRadius: '2px', font: 'inherit', color: 'inherit',
	};

	/**
	 * The Mux library, inside LibraryBrowser's Modal. A plain list of buttons, not a listbox: choosing is one
	 * action per row, native buttons need no arrow-key code, and a screen reader announces "list,
	 * N items". A row that can't be chosen (not ready) is aria-disabled, not disabled, so it can
	 * still be reached and its status read. Titles are text children only.
	 */
	function MuxBrowser( { attributes, onChoose } ) {
		const [ items, setItems ] = useState( [] );
		const [ next, setNext ] = useState( '' );
		const [ status, setStatus ] = useState( 'loading' ); // loading | idle | error
		const [ failed, setFailed ] = useState( null ); // { cursor, rateLimited, until }
		const [ left, setLeft ] = useState( 0 ); // seconds until a rate-limited retry
		const [ query, setQuery ] = useState( '' );
		const [ picking, setPicking ] = useState( null ); // an asset with several playback IDs
		const request = useRef( 0 );
		const controller = useRef( null );
		const heading = useRef( null );
		const box = useRef( null );

		const [ pager, setPager ] = useState( '' ); // the button under the list: '' | 'more' | 'retry' (one element, so it keeps focus)
		const list = useRef( null );
		const focusAfter = useRef( null ); // 'search' | an asset ID: where focus goes once the page is in

		function load( cursor, kind ) {
			const mine = ++request.current; // an older answer is ignored
			if ( controller.current ) {
				controller.current.abort();
			}
			controller.current = typeof AbortController === 'function' ? new AbortController() : null;
			setStatus( 'loading' );
			setFailed( null );
			setPager( kind || '' );
			speak( __( 'Loading Mux videos…', 'cueflag' ), 'polite' );
			// parse:false, so the headers (Retry-After) are readable; every non-2xx rejects with the Response.
			apiFetch( { path: helpers.assetsPath( cursor ), parse: false, signal: controller.current ? controller.current.signal : undefined } )
				.then( ( response ) => response.json() )
				.then( ( data ) => {
					if ( mine !== request.current ) {
						return;
					}
					if ( ! data || ! Array.isArray( data.items ) ) {
						throw new Error( 'bad page' ); // a 200 that isn't ours (a proxy's page) is a failure too
					}
					const added = helpers.mergeItems( [], data.items, true );
					if ( kind ) {
						focusAfter.current = cursor ? ( added[ 0 ] && added[ 0 ].asset_id ) : 'search';
					}
					setItems( ( old ) => helpers.mergeItems( old, added, ! cursor ) );
					const more = typeof data.next === 'string' ? data.next : '';
					setNext( more );
					setPager( more ? 'more' : '' );
					setStatus( 'idle' );
					speak( sprintf(
						/* translators: %d: number of videos in this page of the Mux library */
						_n( '%d video loaded.', '%d videos loaded.', data.items.length, 'cueflag' ), data.items.length ), 'polite' );
				} )
				.catch( ( err ) => {
					if ( mine !== request.current ) {
						return;
					}
					const f = helpers.failure( err );
					setFailed( { cursor, rateLimited: f.rateLimited, until: Date.now() + f.retryAfter * 1000 } );
					setLeft( f.retryAfter );
					setStatus( 'error' );
					setPager( 'retry' );
					speak( helpers.failureText( { rateLimited: f.rateLimited }, f.retryAfter, i18n ), 'polite' );
				} );
		}

		useEffect( () => {
			load( '' );
			return () => {
				request.current++;
				if ( controller.current ) {
					controller.current.abort();
				}
			};
		}, [] );

		// The wait after a rate limit: the retry button is disabled until it's over.
		useEffect( () => {
			if ( ! failed || ! failed.rateLimited ) {
				return undefined;
			}
			const tick = () => setLeft( Math.max( 0, Math.ceil( ( failed.until - Date.now() ) / 1000 ) ) );
			const timer = setInterval( tick, 500 );
			return () => clearInterval( timer );
		}, [ failed ] );

		const shown = helpers.filterItems( items, query );
		useEffect( () => {
			if ( 'idle' === status && ! shown.length ) {
				speak( items.length ? __( 'No videos match your search.', 'cueflag' ) : __( 'No videos found in your Mux library.', 'cueflag' ), 'polite' );
			}
		}, [ status, shown.length, items.length ] );

		// After a page lands: Load more → the first new row; Try again on the first page → the search field.
		useEffect( () => {
			const target = focusAfter.current;
			if ( ! target || 'loading' === status ) {
				return;
			}
			focusAfter.current = null;
			// The author may have moved on while the page loaded (into the search field, onto a row): theirs.
			if ( ! helpers.mayMoveFocus( box.current ? box.current.ownerDocument.activeElement : null ) ) {
				return;
			}
			if ( 'search' === target ) {
				const input = box.current && box.current.querySelector( 'input' );
				if ( input ) {
					input.focus();
				}
			} else if ( list.current ) {
				const row = Array.prototype.find.call( list.current.querySelectorAll( 'button' ), ( b ) => b.getAttribute( 'data-asset-id' ) === target );
				if ( row ) {
					row.focus();
				}
			}
		}, [ items, status ] );

		// Step two takes focus to its heading; going back returns it to the search field.
		const wasPicking = useRef( false );
		useEffect( () => {
			if ( picking && heading.current ) {
				heading.current.focus();
			} else if ( wasPicking.current && box.current ) {
				const input = box.current.querySelector( 'input' );
				if ( input ) {
					input.focus();
				}
			}
			wasPicking.current = !! picking;
		}, [ picking ] );

		function choose( item, id ) {
			onChoose( helpers.chooseAttributes( attributes, item, id ) );
		}
		function pick( item ) {
			if ( ! helpers.isChoosable( item ) ) {
				return;
			}
			if ( item.playback_ids.length === 1 ) {
				choose( item, item.playback_ids[ 0 ].id );
			} else {
				setPicking( item );
			}
		}

		const waiting = failed && failed.rateLimited && left > 0;
		let body;
		if ( picking ) {
			body = el( 'div', null,
				el( 'p', { ref: heading, tabIndex: -1, style: { fontWeight: 600 } },
					sprintf(
						/* translators: %s: the video's title */
						__( 'Choose a playback ID for “%s”', 'cueflag' ), helpers.titleOf( picking ) || __( 'Untitled', 'cueflag' ) ) ),
				el( 'ul', { style: { listStyle: 'none', margin: '0 0 16px', padding: 0, display: 'grid', gap: '8px' } },
					picking.playback_ids.map( ( p ) => {
						const kind = helpers.needsToken( p.policy ) ? __( 'signed', 'cueflag' ) : __( 'public', 'cueflag' );
						return el( 'li', { key: p.id },
							el( 'button', { type: 'button', style: rowStyle, onClick: () => choose( picking, p.id ), 'aria-label': sprintf( /* translators: 1: playback ID, 2: public or signed */ __( '%1$s, %2$s', 'cueflag' ), p.id, kind ) },
								el( 'span', { style: { fontFamily: 'monospace', overflowWrap: 'anywhere' } }, p.id ),
								el( 'span', null, kind ) ) );
					} ) ),
				el( Button, { variant: 'tertiary', onClick: () => setPicking( null ), __next40pxDefaultSize: true }, __( 'Back to the list', 'cueflag' ) )
			);
		} else {
			body = el( Fragment, null,
				el( 'div', { ref: box }, text( {
					label: __( 'Search by title or ID', 'cueflag' ), type: 'search', value: query, onChange: setQuery,
				} ) ),
				el( 'div', { style: { marginTop: '12px' } },
					shown.length ? el( 'ul', {
						ref: list, 'aria-label': __( 'Mux videos', 'cueflag' ),
						style: { listStyle: 'none', margin: 0, padding: 0, display: 'grid', gap: '8px' },
					}, shown.map( ( item ) => {
						const ok = helpers.isChoosable( item );
						return el( 'li', { key: item.asset_id },
							el( 'button', {
								type: 'button', 'data-asset-id': item.asset_id, 'aria-label': helpers.rowName( item, i18n, formatDate ), 'aria-disabled': ok ? undefined : 'true',
								style: Object.assign( {}, rowStyle, ok ? { cursor: 'pointer' } : { opacity: 0.6, cursor: 'not-allowed' } ),
								onClick: () => pick( item ),
							}, ...helpers.rowContent( el, item, i18n, formatDate ) ) );
					} ) ) : null,
					'idle' === status && ! shown.length
						? el( 'p', null, items.length ? __( 'No videos match your search.', 'cueflag' ) : __( 'No videos found in your Mux library.', 'cueflag' ) )
						: null,
					'loading' === status ? el( 'p', { style: { display: 'flex', gap: '8px', alignItems: 'center' } }, el( Spinner ), __( 'Loading Mux videos…', 'cueflag' ) ) : null,
					'error' === status ? el( 'p', null, helpers.failureText( failed, left, i18n ) ) : null,
					pager ? el( Button, {
						variant: 'secondary', disabled: 'loading' === status || !! waiting, accessibleWhenDisabled: true, __next40pxDefaultSize: true,
						'data-cueflag-pager': '',
						style: { marginTop: '12px' },
						onClick: () => ( 'retry' === pager ? load( failed.cursor, 'retry' ) : load( next, 'more' ) ),
					}, 'retry' === pager ? __( 'Try again', 'cueflag' ) : __( 'Load more', 'cueflag' ) ) : null
				)
			);
		}
		return body;
	}

	/**
	 * The Bunny library: the same kind of list, but Bunny searches the whole library itself, so typing asks the
	 * server (after a pause) and starts a new list. A video still encoding can be chosen: its address won't change.
	 */
	function BunnyBrowser( { attributes, onChoose } ) {
		const [ query, setQuery ] = useState( '' );
		const [ items, setItems ] = useState( [] );
		const [ page, setPage ] = useState( { more: false, asked: 1, search: '' } );
		const [ status, setStatus ] = useState( 'loading' ); // loading | idle | error
		const [ failed, setFailed ] = useState( null ); // { rateLimited, until }
		const [ left, setLeft ] = useState( 0 );
		const request = useRef( 0 );
		const controller = useRef( null );
		const list = useRef( null );
		const box = useRef( null );
		const focusAfter = useRef( '' ); // the first video of a page the author asked for, or 'search'

		function load( number, search, asked ) {
			const mine = ++request.current;
			if ( controller.current ) {
				controller.current.abort();
			}
			controller.current = typeof AbortController === 'function' ? new AbortController() : null;
			setStatus( 'loading' );
			setFailed( null );
			setPage( { more: false, asked: number, search, pager: asked ? ( 'error' === status ? 'retry' : 'more' ) : '' } ); // the button pressed stays, disabled, and keeps the focus
			if ( 1 === number ) {
				setItems( [] ); // a new search: if it fails, the old list isn't its answer
			}
			speak( __( 'Loading Bunny videos…', 'cueflag' ), 'polite' );
			apiFetch( { path: helpers.bunnyVideosPath( number, search ), parse: false, signal: controller.current ? controller.current.signal : undefined } )
				.then( ( response ) => response.json() )
				.then( ( data ) => {
					if ( mine !== request.current ) {
						return;
					}
					if ( ! data || ! Array.isArray( data.items ) ) {
						throw new Error( 'bad page' );
					}
					const found = data.items.filter( ( i ) => i && helpers.videoSource( i.address ) );
					focusAfter.current = asked ? ( found.length ? found[ 0 ].id : 'search' ) : '';
					setItems( ( old ) => {
						const kept = number > 1 ? old : [];
						return kept.concat( found.filter( ( i ) => ! kept.some( ( k ) => k.id === i.id ) ) ); // a new upload moves the pages along
					} );
					setPage( { more: true === data.more, asked: number, search } );
					setStatus( 'idle' );
					speak( found.length || number > 1 ? sprintf(
						/* translators: %d: number of videos in this page of the Bunny library */
						_n( '%d video loaded.', '%d videos loaded.', found.length, 'cueflag' ), found.length ) : nothing( search ), 'polite' );
				} )
				.catch( ( err ) => {
					if ( mine !== request.current ) {
						return;
					}
					const f = helpers.failure( err );
					setFailed( { rateLimited: f.rateLimited, until: Date.now() + f.retryAfter * 1000 } );
					setLeft( f.retryAfter );
					setStatus( 'error' );
					speak( helpers.bunnyFailureText( f, f.retryAfter, i18n ), 'polite' );
				} );
		}
		const nothing = ( search ) => ( search ? __( 'No videos match your search.', 'cueflag' ) : __( 'No videos found in your Bunny library.', 'cueflag' ) );

		const first = useRef( true );
		useEffect( () => {
			const search = query.trim();
			if ( first.current ) {
				first.current = false;
				load( 1, search );
				return undefined;
			}
			if ( search === page.search ) {
				return undefined;
			}
			const timer = setTimeout( () => load( 1, search ), 500 );
			return () => clearTimeout( timer );
		}, [ query ] );
		useEffect( () => () => {
			request.current++;
			if ( controller.current ) {
				controller.current.abort();
			}
		}, [] );
		useEffect( () => {
			if ( ! failed || ! failed.rateLimited ) {
				return undefined;
			}
			const timer = setInterval( () => setLeft( Math.max( 0, Math.ceil( ( failed.until - Date.now() ) / 1000 ) ) ), 500 );
			return () => clearInterval( timer );
		}, [ failed ] );
		useEffect( () => {
			const wanted = focusAfter.current;
			focusAfter.current = '';
			const to = 'search' === wanted ? box.current && box.current.querySelector( 'input' )
				: wanted && list.current && list.current.querySelector( '[data-bunny-id="' + wanted + '"]' );
			if ( to && helpers.mayMoveFocus( to.ownerDocument.activeElement ) ) {
				to.focus();
			}
		}, [ items ] );

		const pager = 'error' === status ? 'retry' : 'loading' === status ? page.pager : page.more ? 'more' : '';
		return el( Fragment, null,
			el( 'div', { ref: box }, text( { label: __( 'Search by title', 'cueflag' ), type: 'search', value: query, onChange: setQuery } ) ),
			el( 'div', { style: { marginTop: '12px' } },
				items.length ? el( 'ul', {
					ref: list, 'aria-label': __( 'Bunny videos', 'cueflag' ),
					style: { listStyle: 'none', margin: 0, padding: 0, display: 'grid', gap: '8px' },
				}, items.map( ( item ) => {
					const problem = helpers.bunnyProblem( item, i18n );
					return el( 'li', { key: item.id },
						el( 'button', { type: 'button', 'data-bunny-id': item.id, style: Object.assign( {}, rowStyle, { cursor: 'pointer' } ), onClick: () => onChoose( helpers.chooseBunny( attributes, item ) ) },
							el( 'span', { style: { display: 'flex', flexDirection: 'column', gap: '2px', minWidth: 0 } },
								el( 'span', { style: { fontWeight: 600, overflowWrap: 'anywhere' } }, item.title || __( 'Untitled', 'cueflag' ) ),
								el( 'span', null, helpers.bunnyFacts( item, i18n, formatDate ).join( ' · ' ) ),
								problem && el( 'span', { style: { color: '#8a2424' } }, problem ) ) ) );
				} ) ) : null,
				'idle' === status && ! items.length ? el( 'p', null, nothing( page.search ) ) : null,
				'loading' === status ? el( 'p', { style: { display: 'flex', gap: '8px', alignItems: 'center' } }, el( Spinner ), __( 'Loading Bunny videos…', 'cueflag' ) ) : null,
				'error' === status ? el( 'p', null, helpers.bunnyFailureText( failed, left, i18n ) ) : null,
				pager ? el( Button, {
					variant: 'secondary', disabled: 'loading' === status || ( 'error' === status && failed.rateLimited && left > 0 ), accessibleWhenDisabled: true, __next40pxDefaultSize: true, style: { marginTop: '12px' },
					'data-cueflag-pager': '',
					onClick: () => load( 'retry' === pager ? page.asked : page.asked + 1, page.search, true ),
				}, 'retry' === pager ? __( 'Try again', 'cueflag' ) : __( 'Load more', 'cueflag' ) ) : null
			)
		);
	}

	/** The library window: Mux's list, Bunny's, or both in tabs. */
	function LibraryBrowser( { attributes, onChoose, onClose } ) {
		const show = ( name ) => el( 'bunny' === name ? BunnyBrowser : MuxBrowser, { attributes, onChoose } );
		const title = libraries.length > 1 ? __( 'Choose a video', 'cueflag' )
			: 'bunny' === libraries[ 0 ] ? __( 'Choose a Bunny video', 'cueflag' ) : __( 'Choose a Mux video', 'cueflag' );
		return el( Modal, { title, onRequestClose: onClose, size: 'medium' }, libraries.length > 1
			? el( wp.components.TabPanel, {
				tabs: [ { name: 'mux', title: __( 'Mux', 'cueflag' ) }, { name: 'bunny', title: __( 'Bunny Stream', 'cueflag' ) } ],
				initialTabName: bunny.first ? 'bunny' : 'mux',
			}, ( tab ) => el( 'div', { key: tab.name, style: { paddingTop: '16px' } }, show( tab.name ) ) )
			: show( libraries[ 0 ] ) );
	}

	const browseLabel = libraries.length > 1 ? __( 'Browse video library', 'cueflag' )
		: 'bunny' === libraries[ 0 ] ? __( 'Browse Bunny library', 'cueflag' ) : __( 'Browse Mux library', 'cueflag' );

	/** The button that opens it, only where the user may browse and the site can be called. */
	function browseButton( open ) {
		return canBrowse ? el( Button, { variant: 'secondary', onClick: open, __next40pxDefaultSize: true }, browseLabel ) : null;
	}

	/**
	 * What the site's Bunny library says of the video a block or field holds, or null: another library's
	 * video, or no answer (it may still play). While Bunny is encoding it, asked again every 30 seconds.
	 */
	function useBunnyVideo( value, wait ) {
		const path = typeof apiFetch === 'function' && bunny.lookup ? helpers.bunnyVideoPath( value, site.bunny_zone ) : '';
		const [ found, setFound ] = useState( null ); // { path, item }
		useEffect( () => {
			if ( ! path || wait ) {
				return undefined;
			}
			let timer = 0;
			let current = true;
			let misses = 0;
			const ask = () => apiFetch( { path } ).then( ( item ) => {
				if ( ! current || ! item || 'object' !== typeof item ) {
					return;
				}
				misses = 0;
				setFound( { path, item } );
				if ( 'processing' === item.status || 'waiting' === item.status ) {
					timer = setTimeout( ask, 30000 );
				}
			} ).catch( ( err ) => { // one failure mustn't leave "still encoding" on screen for good
				if ( current && helpers.bunnyLookupAgain( err, ++misses ) ) {
					timer = setTimeout( ask, 60000 );
				}
			} );
			timer = setTimeout( ask, LOOKUP_DELAY );
			return () => {
				current = false;
				clearTimeout( timer );
			};
		}, [ path, !! wait ] );
		return found && found.path === path && ! wait ? found.item : null;
	}

	/** A YouTube or Vimeo video's title, picture and plan, from WordPress's own embed lookup: null until it answers. */
	function useEmbed( source ) {
		const link = typeof apiFetch === 'function' ? helpers.embedLink( source ) : '';
		const [ found, setFound ] = useState( null ); // { link, details }
		useEffect( () => {
			if ( ! link ) {
				return undefined;
			}
			let current = true;
			const timer = setTimeout( () => {
				apiFetch( { path: '/oembed/1.0/proxy?url=' + encodeURIComponent( link ) } )
					.then( ( answer ) => current && setFound( { link, details: helpers.embedDetails( source, answer ) } ) )
					.catch( () => {} ); // private, or it can't be reached: the block goes by its ID
			}, LOOKUP_DELAY );
			return () => {
				current = false;
				clearTimeout( timer );
			};
		}, [ link ] );
		return link && found && found.link === link ? found.details : null;
	}

	/** "Choose video file": a video from the media library, by its address. Only what a browser plays. */
	function videoFileButton( onPick ) {
		return el( MediaUploadCheck, null, el( MediaUpload, {
			allowedTypes: [ 'video/mp4', 'video/webm', 'video/quicktime', 'video/x-m4v' ], onSelect: ( m ) => m && m.url && onPick( String( m.url ) ),
			render: ( { open } ) => el( Button, { variant: 'secondary', onClick: open, __next40pxDefaultSize: true }, __( 'Choose video file', 'cueflag' ) ),
		} ) );
	}

	/** The block's picture of a video that isn't on Mux: its poster or thumbnail, the file itself, or its name. */
	function SourcePreview( { source, poster } ) {
		const image = poster || source.thumbnail;
		const [ failed, setFailed ] = useState( '' ); // what didn't load: a Bunny video may have no thumbnail.jpg
		const box = { width: '100%', maxWidth: '640px', aspectRatio: '16 / 9', background: '#1e1e1e', color: '#fff' };
		if ( image && failed !== image ) {
			return el( 'img', { src: image, alt: '', onError: () => setFailed( image ), style: { maxWidth: '100%', aspectRatio: '16 / 9', objectFit: 'cover' } } );
		}
		if ( 'file' === source.provider && ! source.hls && failed !== source.src ) { // its first frame; nothing to operate
			return el( 'video', { src: source.src, preload: 'metadata', muted: true, playsInline: true, tabIndex: -1, 'aria-hidden': true, onError: () => setFailed( source.src ), style: Object.assign( { objectFit: 'contain' }, box ) } );
		}
		return el( 'div', { style: Object.assign( { display: 'grid', placeItems: 'center', textAlign: 'center', padding: '16px', boxSizing: 'border-box' }, box ) }, __( 'No preview of this video in the editor.', 'cueflag' ) );
	}

	// ---- The Captions panel: a Mux video's subtitle tracks (TrackRoutes), listed, added and deleted ----

	const { RadioControl, CheckboxControl } = wp.components;
	const useSelect = wp.data && wp.data.useSelect;
	const canCaptions = typeof apiFetch === 'function' && !! mux.tracks;
	// The user's language for labels (language names, origin lines); new tracks are named in their own language.
	const uiLocale = mux.userLocale || ( document.documentElement && document.documentElement.lang ) || undefined;
	const CAPTIONS_DELAY = 600; // ms after the playback ID last changed
	const captionTypes = [ 'text/vtt', 'text/plain' ];
	const smallStyle = { margin: '4px 0 0', fontSize: '12px', color: '#757575' };
	const trackRowStyle = { display: 'flex', gap: '8px', alignItems: 'center', justifyContent: 'space-between', padding: '8px 0', borderBottom: '1px solid #ddd' };

	/** A failed request: its status, REST error code and Retry-After, as trackFailure() reads them. apiFetch with parse:false rejects with the Response. */
	function readFailure( err ) {
		const status = err && typeof err === 'object' && 'number' === typeof err.status ? err.status : 0;
		const retry = err && err.headers && 'function' === typeof err.headers.get ? err.headers.get( 'Retry-After' ) : null;
		const body = err && 'function' === typeof err.json ? err.json().catch( () => ( {} ) ) : Promise.resolve( {} );
		return body.then( ( b ) => {
			const code = b && 'string' === typeof b.code ? b.code : '';
			return Object.assign( { code }, helpers.trackFailure( status, code, retry ) );
		} );
	}

	/** "Spanish (es)", or just the code when the browser has no name for it. Text only. */
	function languageText( code ) {
		const name = helpers.languageName( code, uiLocale );
		return name && name !== code ? name + ' (' + code + ')' : code;
	}

	/** The add dialog: one row per picked file. Every track name, language and file name is a text child. */
	function CaptionsDialog( { rows, tracks, sending, error, summary, siteLanguage, onChange, onRemove, onSend, onCancel } ) {
		const problem = rows.map( ( r ) => helpers.rowProblem( r, tracks, i18n, rows ) ).find( Boolean ) || '';
		const anyDone = rows.some( ( r ) => r.done );
		const box = useRef( null );
		// A removed row's focus goes to the next row's Remove button, else Send.
		function remove( row, index ) {
			const next = rows[ index + 1 ];
			onRemove( row.key );
			setTimeout( () => {
				const root = box.current;
				const target = root && ( ( next && root.querySelector( '[data-cueflag-row="' + next.key + '"] [data-cueflag-remove]' ) ) || root.querySelector( '[data-cueflag-send]' ) );
				if ( target ) {
					target.focus();
				}
			}, 0 );
		}
		return el( Modal, {
			title: __( 'Add captions files', 'cueflag' ), size: 'large', shouldCloseOnClickOutside: false,
			onRequestClose: () => {
				if ( ! sending ) {
					onCancel();
				}
			},
		},
		el( 'div', { ref: box },
		error && el( Notice, { status: 'error', isDismissible: false }, error ),
		summary && el( Notice, { status: 'warning', isDismissible: false }, summary ),
		rows.map( ( row, index ) => {
			const allConflicts = helpers.rowConflicts( row, rows, tracks );
			const conflicts = allConflicts.filter( ( c ) => ! c.synthetic );
			const alongside = allConflicts.filter( ( c ) => c.synthetic );
			const skipped = 'skip' === row.choice;
			const options = [
				helpers.canReplace( allConflicts ) && { label: __( 'Replace it', 'cueflag' ), value: 'replace' },
				{ label: __( 'Keep both', 'cueflag' ), value: 'keep' },
				{ label: __( 'Skip this file', 'cueflag' ), value: 'skip' },
			].filter( Boolean );
			return el( 'div', {
				key: row.key, role: 'group', 'aria-label': row.filename, 'data-cueflag-row': row.key,
				style: { borderBottom: '1px solid #ddd', padding: '12px 0', display: 'grid', gap: '12px' },
			},
			el( 'div', { style: { display: 'flex', gap: '8px', justifyContent: 'space-between', alignItems: 'center' } },
				el( 'strong', { style: { overflowWrap: 'anywhere' } }, row.filename ),
				el( Button, {
					variant: 'tertiary', __next40pxDefaultSize: true, disabled: sending, accessibleWhenDisabled: true, 'data-cueflag-remove': '',
					'aria-label': sprintf( /* translators: %s: a captions file's name */ __( 'Remove %s', 'cueflag' ), row.filename ),
					onClick: () => remove( row, index ),
				}, __( 'Remove', 'cueflag' ) ) ),
			row.done
				? el( 'p', { style: { margin: 0 } }, helpers.fileMessage( { code: 'added' }, {}, i18n ) )
				: el( Fragment, null,
					! skipped && select( {
						label: __( 'Language', 'cueflag' ), disabled: sending,
						value: row.custom ? helpers.OTHER_LANGUAGE : row.language,
						options: helpers.languageOptions( [ row.language, siteLanguage ], i18n, uiLocale ),
						onChange: ( v ) => onChange( row.key, helpers.languageChange( v ) ),
					} ),
					! skipped && row.custom && text( {
						label: __( 'Language code', 'cueflag' ), disabled: sending,
						help: __( 'A code such as en, pt-BR, or es-419.', 'cueflag' ),
						value: row.typed, onChange: ( v ) => onChange( row.key, helpers.typedLanguageChange( v ) ),
					} ),
					! skipped && el( CheckboxControl, {
						__nextHasNoMarginBottom: true, disabled: sending, checked: row.sdh,
						label: __( 'Includes sound descriptions for viewers who are deaf or hard of hearing (SDH)', 'cueflag' ),
						onChange: ( v ) => onChange( row.key, { sdh: !! v } ),
					} ),
					! skipped && text( {
						label: __( 'Track name', 'cueflag' ), disabled: sending, value: row.name,
						onChange: ( v ) => onChange( row.key, { name: v, nameEdited: true } ),
					} ),
					allConflicts.length > 0 && el( 'div', { style: { display: 'grid', gap: '8px' } },
						conflicts.length > 0 && el( 'p', { style: { margin: 0 } }, sprintf(
							/* translators: %s: the tracks already on the video, such as "English (Auto-generated by Mux)" */
							__( 'This video already has %s.', 'cueflag' ),
							conflicts.map( ( c ) => sprintf(
								/* translators: 1: a caption track's name, 2: where it came from, such as "Auto-generated by Mux" */
								__( '%1$s (%2$s)', 'cueflag' ), helpers.trackLabel( c, i18n, uiLocale ), helpers.originLabel( c.origin, i18n ) ) ).join( ', ' ) ) ),
						alongside.length > 0 && el( 'p', { style: { margin: 0 } }, sprintf(
							/* translators: %s: the name of another file being added in this dialog in the same language */
							__( 'You are also adding “%s” in that language.', 'cueflag' ), alongside.map( ( c ) => c.name ).join( ', ' ) ) ),
						el( RadioControl, {
							__nextHasNoMarginBottom: true, disabled: sending,
							label: __( 'What should happen?', 'cueflag' ), selected: row.choice, options,
							onChange: ( v ) => onChange( row.key, { choice: v } ),
						} ),
						'replace' === row.choice && el( 'p', { style: smallStyle }, __( 'The old captions are deleted first, so this video has none in that language for about a minute.', 'cueflag' ) )
					),
					row.error && el( Notice, { status: 'error', isDismissible: false }, row.error )
				)
			);
		} ),
		problem && ! sending && el( 'p', { style: smallStyle }, problem ),
		el( 'div', { style: { display: 'flex', gap: '8px', justifyContent: 'flex-end', alignItems: 'center', marginTop: '16px' } },
			sending && el( 'span', { style: { display: 'flex', gap: '8px', alignItems: 'center' } }, el( Spinner ), __( 'Sending to Mux…', 'cueflag' ) ),
			el( Button, { variant: 'tertiary', onClick: onCancel, disabled: sending, accessibleWhenDisabled: true, __next40pxDefaultSize: true }, anyDone ? __( 'Close', 'cueflag' ) : __( 'Cancel', 'cueflag' ) ),
			el( Button, {
				variant: 'primary', onClick: onSend, __next40pxDefaultSize: true, accessibleWhenDisabled: true, 'data-cueflag-send': '',
				disabled: sending || ! helpers.canSend( rows, tracks, i18n ),
			}, __( 'Send to Mux', 'cueflag' ) )
		) )
		);
	}

	/**
	 * The list and the Add and Delete controls for one Mux video. Answers for another video (or one
	 * asked before the panel unmounted) are dropped; polling stops on 429 and 409 busy and resumes
	 * after Retry-After, and never runs past 3 minutes.
	 */
	function MuxCaptions( { id, post, siteLanguage } ) {
		const [ list, setList ] = useState( null ); // listAnswer(), for the video `id`
		const [ status, setStatus ] = useState( 'loading' ); // loading | idle | error
		const [ problem, setProblem ] = useState( '' );
		const [ stalled, setStalled ] = useState( false ); // still processing after the polling window
		const [ dialog, setDialog ] = useState( null ); // { rows, sending, error, summary }
		const [ removing, setRemoving ] = useState( null ); // { track, busy, error }
		const now = useRef( { id, post } );
		const listSeq = useRef( 0 ); // each list request
		const writeSeq = useRef( 0 ); // each add or delete; bumped too when the video changes or the panel closes, so older answers are dropped
		const writing = useRef( false ); // an add or delete is in flight: a second click does nothing
		const awaiting = useRef( [] ); // IDs of tracks just added that the list doesn't show yet
		const problemNow = useRef( '' );
		const refreshButton = useRef( null );
		const latest = useRef( null ); // the list on screen
		const timer = useRef( 0 );
		const pollStart = useRef( 0 );
		const firstLoad = useRef( true );
		const listCall = useRef( null ); // AbortController of the list request
		const writeCall = useRef( null ); // and of an add or a delete
		const addButton = useRef( null );
		const listBox = useRef( null );
		const deleteButtons = useRef( {} );

		const sameVideo = ( sent, counter ) => helpers.isCurrentAnswer( sent, { id: now.current.id, seq: counter.current } );
		const controller = () => ( typeof AbortController === 'function' ? new AbortController() : null );
		const later = ( fn ) => setTimeout( fn, 0 );
		// A message is shown and announced once: a retry that fails the same way says nothing new.
		function say( message ) {
			if ( message === problemNow.current ) {
				return;
			}
			problemNow.current = message;
			setProblem( message );
			if ( message ) {
				speak( message, 'polite' );
			}
		}
		const finishWrite = ( sent ) => {
			if ( writeSeq.current === sent.seq ) {
				writing.current = false;
			}
		};

		// After a list: the next poll, if a track is still preparing.
		function schedule( tracks, wait ) {
			clearTimeout( timer.current );
			awaiting.current = helpers.stillAwaiting( awaiting.current, tracks );
			if ( helpers.isPending( tracks, awaiting.current ) ) {
				pollStart.current = pollStart.current || Date.now();
			} else {
				pollStart.current = 0;
			}
			const plan = helpers.nextPoll( tracks, pollStart.current, Date.now(), wait, awaiting.current );
			setStalled( 'expired' === plan.reason );
			if ( plan.poll ) {
				timer.current = setTimeout( () => load( true ), plan.delay );
			}
		}

		function load( quiet ) {
			clearTimeout( timer.current );
			if ( listCall.current ) {
				listCall.current.abort();
			}
			listCall.current = controller();
			const sent = { id: now.current.id, seq: ++listSeq.current };
			if ( ! quiet ) {
				say( '' );
				setStatus( 'loading' );
				speak( __( 'Loading captions…', 'cueflag' ), 'polite' );
			}
			// parse:false, so Retry-After is readable; every non-2xx rejects with the Response.
			apiFetch( { path: helpers.tracksPath( sent.id, now.current.post ), parse: false, signal: listCall.current ? listCall.current.signal : undefined } )
				.then( ( response ) => response.json() )
				.then( ( data ) => {
					if ( ! sameVideo( sent, listSeq ) ) {
						return;
					}
					const answer = helpers.listAnswer( data );
					if ( ! answer ) {
						throw new Error( 'bad list' ); // a 200 that isn't ours is a failure too
					}
					const done = helpers.finishedTracks( latest.current && latest.current.tracks, answer.tracks, i18n, uiLocale );
					done.ready.forEach( ( name ) => speak( sprintf( /* translators: %s: a caption track's name */ __( '%s captions are ready.', 'cueflag' ), name ), 'polite' ) );
					done.failed.forEach( ( name ) => speak( sprintf( /* translators: %s: a caption track's name */ __( '%s captions failed to process.', 'cueflag' ), name ), 'polite' ) );
					if ( ! quiet ) {
						speak( sprintf(
							/* translators: %d: number of caption tracks on the video */
							_n( '%d caption track.', '%d caption tracks.', answer.tracks.length, 'cueflag' ), answer.tracks.length ), 'polite' );
					}
					latest.current = answer;
					say( '' );
					setList( answer );
					setStatus( 'idle' );
					schedule( answer.tracks, 0 );
				} )
				.catch( ( err ) => {
					if ( ! sameVideo( sent, listSeq ) ) {
						return undefined;
					}
					return readFailure( err ).then( ( f ) => {
						if ( ! sameVideo( sent, listSeq ) ) {
							return;
						}
						const shown = latest.current;
						setStatus( shown ? 'idle' : 'error' );
						say( helpers.requestMessage( f.kind, f.code, i18n ) );
						// Wait out a 429 or a busy answer, but only while there's something to wait for.
						if ( f.resume && shown && helpers.isPending( shown.tracks, awaiting.current ) ) {
							schedule( shown.tracks, f.delay );
						}
					} );
				} );
		}

		// A new video (or post), or the panel closing: forget everything, drop what's in flight, and ask again.
		useEffect( () => {
			now.current = { id, post };
			latest.current = null;
			pollStart.current = 0;
			awaiting.current = [];
			problemNow.current = '';
			setList( null );
			setStatus( 'loading' );
			setProblem( '' );
			setStalled( false );
			setDialog( null );
			setRemoving( null );
			// The first list is asked for at once; later ones wait for the ID to stop changing.
			const wait = firstLoad.current ? 0 : CAPTIONS_DELAY;
			firstLoad.current = false;
			const start = setTimeout( () => load( false ), wait );
			return () => {
				clearTimeout( start );
				clearTimeout( timer.current );
				listSeq.current++;
				writeSeq.current++;
				writing.current = false;
				[ listCall, writeCall ].forEach( ( c ) => {
					if ( c.current ) {
						c.current.abort();
					}
				} );
			};
		}, [ id, post ] );

		const access = helpers.captionsAccess( list );
		const tracks = list ? list.tracks : [];

		function openDialog( medias ) {
			const rows = helpers.rowsFromMedia( medias, siteLanguage, tracks );
			if ( rows.length ) {
				setDialog( { rows, sending: false, error: '', summary: '' } );
			}
		}
		function closeDialog() {
			setDialog( null );
			later( () => addButton.current && addButton.current.focus() );
		}
		function removeRow( key ) {
			const rows = dialog.rows.filter( ( r ) => r.key !== key );
			if ( rows.length ) {
				setDialog( Object.assign( {}, dialog, { rows: helpers.updateRow( rows, -1, {}, tracks ), summary: '' } ) );
			} else {
				closeDialog();
			}
		}
		const changeRow = ( key, changes ) => setDialog( ( d ) => ( d ? Object.assign( {}, d, { summary: '', rows: helpers.updateRow( d.rows, key, changes, tracks ) } ) : d ) );

		function send() {
			if ( writing.current ) {
				return;
			}
			writing.current = true;
			const d = dialog;
			const rows = helpers.rowsToSend( d.rows );
			const body = helpers.buildRequest( now.current.post, d.rows, tracks );
			const names = helpers.trackNames( tracks, d.rows );
			const sent = { id: now.current.id, seq: ++writeSeq.current };
			if ( writeCall.current ) {
				writeCall.current.abort();
			}
			writeCall.current = controller();
			setDialog( Object.assign( {}, d, { sending: true, error: '', summary: '' } ) );
			apiFetch( { path: helpers.tracksPath( sent.id ), method: 'POST', data: body, parse: false, signal: writeCall.current ? writeCall.current.signal : undefined } )
				.then( ( response ) => response.json() )
				.then( ( data ) => {
					finishWrite( sent );
					if ( ! sameVideo( sent, writeSeq ) ) {
						return;
					}
					const results = data && Array.isArray( data.results ) ? data.results : null;
					const out = helpers.applyResults( d.rows, rows, results, names, i18n );
					if ( out.sent ) {
						pollStart.current = Date.now(); // the 3 minutes start now
						awaiting.current = awaiting.current.concat( helpers.addedIds( results ) ); // polled for until the list shows them
					}
					load( true ); // the list tells the truth, whatever the answers said
					if ( ! out.left ) {
						closeDialog();
						speak( __( 'Sent to Mux. The captions will be ready in a minute or two.', 'cueflag' ), 'polite' );
						return;
					}
					setDialog( {
						rows: out.rows, sending: false, error: '',
						summary: out.sent ? sprintf(
							/* translators: 1: number of files sent, 2: number of files that need attention */
							__( '%1$d sent to Mux. %2$d need your attention.', 'cueflag' ), out.sent, out.left ) : '',
					} );
				} )
				.catch( ( err ) => {
					finishWrite( sent );
					if ( ! sameVideo( sent, writeSeq ) ) {
						return undefined;
					}
					return readFailure( err ).then( ( f ) => {
						if ( sameVideo( sent, writeSeq ) ) {
							setDialog( Object.assign( {}, d, { sending: false, error: helpers.requestMessage( f.kind, f.code, i18n ) } ) );
							load( true );
						}
					} );
				} );
		}

		// A track is gone (deleted now, or already): out of the list, announced, focus kept somewhere sensible.
		function removed( track ) {
			setRemoving( null );
			if ( latest.current ) {
				latest.current = Object.assign( {}, latest.current, { tracks: latest.current.tracks.filter( ( t ) => t.id !== track.id ) } );
				setList( latest.current );
			}
			speak( sprintf( /* translators: %s: a caption track's name */ __( 'Deleted %s.', 'cueflag' ), helpers.trackLabel( track, i18n, uiLocale ) ), 'polite' );
			// The row is gone: the list if tracks remain, else Add, else Refresh.
			later( () => {
				const target = listBox.current || addButton.current || refreshButton.current;
				if ( target ) {
					target.focus();
				}
			} );
			load( true );
		}

		function confirmDelete() {
			if ( writing.current ) {
				return;
			}
			writing.current = true;
			const track = removing.track;
			const sent = { id: now.current.id, seq: ++writeSeq.current };
			if ( writeCall.current ) {
				writeCall.current.abort();
			}
			writeCall.current = controller();
			setRemoving( { track, busy: true, error: '' } );
			apiFetch( { path: helpers.trackPath( sent.id, track.id, now.current.post ), method: 'DELETE', parse: false, signal: writeCall.current ? writeCall.current.signal : undefined } )
				.then( () => {
					finishWrite( sent );
					if ( sameVideo( sent, writeSeq ) ) {
						removed( track );
					}
				} )
				.catch( ( err ) => {
					finishWrite( sent );
					if ( ! sameVideo( sent, writeSeq ) ) {
						return undefined;
					}
					return readFailure( err ).then( ( f ) => {
						if ( ! sameVideo( sent, writeSeq ) ) {
							return;
						}
						if ( 'cueflag_mux_track_not_found' === f.code ) {
							removed( track ); // somebody else deleted it first: the same end
							return;
						}
						setRemoving( { track, busy: false, error: helpers.requestMessage( f.kind, f.code, i18n ) } );
						load( true );
					} );
				} );
		}
		function cancelDelete() {
			const track = removing && removing.track;
			setRemoving( null );
			later( () => {
				const button = track && deleteButtons.current[ track.id ];
				if ( button ) {
					button.focus();
				}
			} );
		}

		const loading = 'loading' === status;
		return el( Fragment, null,
			el( 'p', { style: { fontWeight: 600, margin: '0 0 8px' } }, __( 'Captions on Mux', 'cueflag' ) ),
			loading && el( 'p', { style: { display: 'flex', gap: '8px', alignItems: 'center', margin: '0 0 8px' } }, el( Spinner ), __( 'Loading captions…', 'cueflag' ) ),
			list && list.live && el( 'p', null, __( 'Captions can’t be added to a live stream here.', 'cueflag' ) ),
			list && ! list.live && ! tracks.length && el( 'p', null, __( 'No captions on Mux yet.', 'cueflag' ) ),
			list && tracks.length > 0 && el( 'ul', {
				ref: listBox, tabIndex: -1, 'aria-label': __( 'Caption tracks on Mux', 'cueflag' ),
				style: { listStyle: 'none', margin: '0 0 12px', padding: 0 },
			}, tracks.map( ( track ) => {
				const label = helpers.trackLabel( track, i18n, uiLocale );
				return el( 'li', { key: track.id, style: trackRowStyle },
					el( 'div', { style: { minWidth: 0 } },
						el( 'strong', { style: { overflowWrap: 'anywhere' } }, label ),
						el( 'p', { style: smallStyle }, [
							languageText( track.language_code ),
							helpers.originLabel( track.origin, i18n ),
							track.closed_captions ? __( 'SDH', 'cueflag' ) : '',
							helpers.trackStatusLabel( track.status, i18n ),
						].filter( Boolean ).join( ' · ' ) ),
						helpers.trackProblemText( track, i18n ) && el( 'p', { style: smallStyle }, helpers.trackProblemText( track, i18n ) ) ),
					access.canDelete && el( Button, {
						variant: 'tertiary', isDestructive: true, __next40pxDefaultSize: true,
						ref: ( node ) => {
							deleteButtons.current[ track.id ] = node;
						},
						'aria-label': sprintf( /* translators: %s: a caption track's name */ __( 'Delete %s', 'cueflag' ), label ),
						onClick: () => setRemoving( { track, busy: false, error: '' } ),
					}, __( 'Delete', 'cueflag' ) ) );
			} ) ),
			list && ! post && mux.editTracks && el( 'p', null, __( 'Captions can be added from the WordPress post editor.', 'cueflag' ) ),
			problem && el( 'p', null, problem ),
			stalled && el( 'p', null, __( 'Mux is still processing these captions. Refresh the list in a minute.', 'cueflag' ) ),
			access.readOnly && el( 'p', null, __( 'To add or delete captions from WordPress, replace the Mux token with one that has Read and Write permission.', 'cueflag' ) ),
			access.unknown && el( 'p', null, __( 'Cueflag couldn’t tell whether the Mux token can add captions. Try again in a few minutes.', 'cueflag' ) ),
			access.loaded && access.mayChange && ! access.canAdd && ! access.live && el( 'p', null, __( 'Captions can’t be added until this video is ready on Mux.', 'cueflag' ) ),
			el( 'div', { style: { display: 'flex', gap: '8px', flexWrap: 'wrap', marginBottom: '16px' } },
				access.mayChange && el( MediaUploadCheck, null, el( MediaUpload, {
					allowedTypes: captionTypes, multiple: true, onSelect: openDialog, title: __( 'Choose captions files', 'cueflag' ),
					render: ( { open } ) => el( Button, {
						ref: addButton, variant: 'secondary', onClick: open, __next40pxDefaultSize: true, accessibleWhenDisabled: true,
						disabled: ! access.canAdd,
					}, __( 'Add captions file', 'cueflag' ) ),
				} ) ),
				el( Button, {
					ref: refreshButton, variant: 'tertiary', __next40pxDefaultSize: true, disabled: loading, accessibleWhenDisabled: true,
					onClick: () => {
						pollStart.current = 0;
						load( false );
					},
				}, __( 'Refresh list', 'cueflag' ) )
			),
			dialog && el( CaptionsDialog, {
				rows: dialog.rows, tracks, sending: dialog.sending, error: dialog.error, summary: dialog.summary, siteLanguage,
				onChange: changeRow, onRemove: removeRow, onSend: send, onCancel: closeDialog,
			} ),
			removing && el( Modal, {
				title: __( 'Delete captions?', 'cueflag' ), size: 'small', shouldCloseOnClickOutside: false,
				onRequestClose: () => {
					if ( ! removing.busy ) {
						cancelDelete();
					}
				},
			},
			el( 'p', null, sprintf(
				/* translators: %s: the name of a caption track, such as "English" */
				__( 'Delete “%s” from this video on Mux? It’s removed everywhere the video plays, and can’t be undone.', 'cueflag' ), helpers.trackLabel( removing.track, i18n, uiLocale ) ) ),
			removing.error && el( Notice, { status: 'error', isDismissible: false }, removing.error ),
			el( 'div', { style: { display: 'flex', gap: '8px', justifyContent: 'flex-end', marginTop: '16px' } },
				el( Button, { variant: 'tertiary', onClick: cancelDelete, disabled: removing.busy, accessibleWhenDisabled: true, __next40pxDefaultSize: true }, __( 'Cancel', 'cueflag' ) ),
				el( Button, {
					variant: 'primary', isDestructive: true, onClick: confirmDelete, isBusy: removing.busy, disabled: removing.busy, accessibleWhenDisabled: true, __next40pxDefaultSize: true,
				}, __( 'Delete', 'cueflag' ) )
			)
			)
		);
	}

	/**
	 * The Captions panel. The list is fetched when it opens, so a block that's never looked at asks
	 * Mux for nothing. The other two are here for every block (the search file, for every one that can be searched).
	 */
	function CaptionsPanel( { a, set, videoField, visible, elsewhere } ) {
		const [ open, setOpen ] = useState( false );
		const id = helpers.captionsId( a.playbackId );
		const post = Number( useSelect ? useSelect( ( select ) => {
			const editor = select( 'core/editor' );
			return editor && editor.getCurrentPostId ? editor.getCurrentPostId() : 0;
		}, [] ) : 0 ) || 0;
		return el( PanelBody, { title: __( 'Captions', 'cueflag' ), opened: open, onToggle: () => setOpen( ! open ) },
			open && canCaptions && id && ! videoField && el( MuxCaptions, { id, post, siteLanguage: mux.captionsLanguage } ),
			open && visible.captions && select( { label: __( 'Captions on at start', 'cueflag' ), value: a.captions, options: tri( 'captions_default' ), onChange: ( v ) => set( { captions: v } ) } ),
			open && visible.captionsFile && fileField( {
				label: elsewhere && ! helpers.embedLink( elsewhere ) ? __( 'Captions file', 'cueflag' ) : __( 'Captions file for search (optional)', 'cueflag' ),
				help: helpers.embedLink( elsewhere ) ? ( 'youtube' === elsewhere.provider
					? __( 'The player shows the captions the video has at YouTube. This file is only for a transcript set to `captions`.', 'cueflag' )
					: __( 'The player shows the captions the video has at Vimeo. Search needs a .vtt file of them: an https link or a media library ID.', 'cueflag' ) )
					: isBunny( elsewhere ) ? __( 'Blank = the captions Bunny has for the video, in the site’s language or English. A .vtt file here is used instead, for the player’s captions and for search.', 'cueflag' )
					: elsewhere ? __( 'A .vtt file, for the player’s captions and for search: an https link or a media library ID.', 'cueflag' )
						: __( 'Only needed when search can’t find the video’s captions.', 'cueflag' ),
				value: a.captionsFile, onChange: ( v ) => set( { captionsFile: v } ),
			}, ( v ) => set( { captionsFile: v } ), captionTypes, __( 'Choose captions file', 'cueflag' ) )
		);
	}

	// ---- "Custom fields": values read from the post the player is shown on, for page templates ----

	const OTHER = 'other:'; // not a source: a colon, and not "post:"
	// Not in FluentCommunity's lesson editor: a lesson isn't a post, so it has no fields.
	const inLesson = undefined !== ( window.cueflagEditor || {} ).fcLesson;
	const canFields = ! inLesson;
	const isOn = ( v ) => /^(1|on|yes|true)$/i.test( String( v == null ? '' : v ).trim() ); // as Settings::override_bool() reads it
	const fieldAttributes = [
		[ 'playbackId', __( 'Video', 'cueflag' ) ],
		[ 'title', __( 'Title', 'cueflag' ) ],
		[ 'poster', __( 'Poster', 'cueflag' ) ],
		[ 'transcript', __( 'Transcript', 'cueflag' ) ],
		[ 'chapters', __( 'Chapters', 'cueflag' ) ],
		[ 'captionsFile', __( 'Captions file', 'cueflag' ) ],
		[ 'signed', __( 'Signed playback', 'cueflag' ) ],
		[ 'autoplay', __( 'Autoplay (muted)', 'cueflag' ) ],
		[ 'loop', __( 'Loop', 'cueflag' ) ],
	];
	let fieldList = null; // the site's fields, asked for once per page load; a failure is asked again

	function loadFields() {
		if ( ! fieldList ) {
			fieldList = apiFetch( { path: '/cueflag/v1/fields' } ).then( ( answer ) => ( answer && Array.isArray( answer.fields ) ? answer.fields : [] ) );
			fieldList.catch( () => {
				fieldList = null;
			} );
		}
		return fieldList;
	}

	/** One value's source: nothing, one of the listed fields, or a name typed in. */
	function FieldSource( { attribute, label, source, list, onChange } ) {
		const [ other, setOther ] = useState( false );
		const options = helpers.fieldOptions( attribute, list, i18n );
		const listed = options.some( ( o ) => o.value === source );
		const typing = other || ( source !== '' && ! listed );
		return el( Fragment, null,
			select( {
				label,
				value: typing ? OTHER : source,
				options: [ { label: __( 'Not from a field', 'cueflag' ), value: '' } ].concat( options, [ { label: __( 'Another field, by name…', 'cueflag' ), value: OTHER } ] ),
				onChange: ( v ) => {
					setOther( v === OTHER );
					if ( v !== OTHER ) {
						onChange( v );
					}
				},
			} ),
			typing && text( {
				/* translators: %s: what the field fills, such as "Transcript" */
				label: sprintf( __( '%s: field name', 'cueflag' ), label ),
				value: source,
				onChange: ( v ) => {
					setOther( true ); // stay while it's cleared, or is part of the way to a listed name
					onChange( v );
				},
			} ),
			typing && helpers.fieldNameRefused( attribute, source ) && el( Notice, { status: 'error', isDismissible: false },
				__( 'Cueflag can’t read a field with this name. Use the field’s name, not its label or key: letters, numbers, _, and - only, not starting with _ or field_.', 'cueflag' ) )
		);
	}

	// The post's Cueflag fields (Integrations\Acf), when the site has a post type with them.
	const postFields = ( window.cueflagEditor || {} ).postFields;

	/** Fills `fields` with all of them, or those it lacks; nothing when there are none, or the block reads them already. */
	function postFieldsButton( a, set ) {
		return postFields && ! helpers.readsPostFields( a.fields, postFields ) ? el( Button, {
			variant: 'secondary', __next40pxDefaultSize: true, style: { marginBottom: '16px' },
			onClick: () => set( { fields: helpers.withPostFields( a.fields, postFields ) } ),
		}, __( 'Use the post’s Cueflag fields', 'cueflag' ) ) : null;
	}

	/** The Custom fields panel. `first`: it leads the side panel, open (a page template, or a block that reads fields). */
	function FieldsPanel( { a, set, first } ) {
		const fields = a.fields || {};
		const [ open, setOpen ] = useState( first );
		const [ list, setList ] = useState( null );
		const [ failed, setFailed ] = useState( false );
		useEffect( () => {
			if ( ! open || list || typeof apiFetch !== 'function' ) {
				return undefined;
			}
			let current = true;
			setFailed( false );
			loadFields().then( ( found ) => current && setList( found ), () => current && setFailed( true ) );
			return () => {
				current = false;
			};
		}, [ open ] );
		const change = ( v ) => set( { fields: v } );
		return el( PanelBody, { title: __( 'Custom fields', 'cueflag' ), opened: open, onToggle: () => setOpen( ! open ) },
			open && postFieldsButton( a, set ),
			open && el( 'p', null, __( 'For a page template: read values from the post the player is shown on. The block’s own values are used when a field is empty.', 'cueflag' ) ),
			open && failed && el( Notice, { status: 'warning', isDismissible: false }, __( 'The list of fields couldn’t be loaded. You can still type a field’s name.', 'cueflag' ) ),
			open && ( list || failed ) && fieldAttributes.map( ( [ attribute, label ] ) => el( FieldSource, {
				key: attribute, attribute, label, list, source: String( fields[ attribute ] || '' ),
				onChange: ( v ) => change( helpers.withField( fields, attribute, v ) ),
			} ) ),
			open && ! list && ! failed && el( Spinner )
		);
	}

	// ---- "Upload a video to Mux": a file picked, asked about, sent to Mux, then followed until the video is ready ----

	const uploadServices = typeof apiFetch !== 'function' ? [] : [ [ 'mux', mux ], [ 'bunny', bunny ] ]
		.filter( ( [ , s ] ) => s.upload && s.uploadModule && s.restRoot ).map( ( [ name ] ) => name );
	if ( bunny.first ) {
		uploadServices.reverse(); // the site's choice comes first, and is chosen to begin with
	}
	const canUpload = uploadServices.length > 0;
	const uploadLabel = uploadServices.length > 1 ? __( 'Upload a video', 'cueflag' )
		: 'bunny' === uploadServices[ 0 ] ? __( 'Upload a video to Bunny', 'cueflag' ) : __( 'Upload a video to Mux', 'cueflag' );
	const uploadDefaults = mux.uploadDefaults || {};
	const uploadMax = () => uploadDefaults.maxBytes || bunny.maxBytes;
	const uploadLanguages = Array.isArray( mux.uploadLanguages ) ? mux.uploadLanguages : [];
	const textStyle = { margin: '0 0 8px' };

	/** A failed call, read: the REST code and field (if any), and what helpers.failure() makes of its status and Retry-After. */
	function uploadFailure( err ) {
		const wait = helpers.failure( err );
		const body = err && 'function' === typeof err.json ? err.json().catch( () => ( {} ) ) : Promise.resolve( {} );
		return body.then( ( b ) => Object.assign( {
			status: err && 'number' === typeof err.status ? err.status : 0,
			code: b && 'string' === typeof b.code ? helpers.uploadCode( b.code ) : '',
			field: b && b.data && 'string' === typeof b.data.field ? b.data.field : '',
		}, wait ) );
	}

	/** One call to the upload routes. parse:false, so Retry-After is readable; every non-2xx rejects with the Response. */
	function uploadCall( options ) {
		return apiFetch( Object.assign( { parse: false }, options ) ).then( ( response ) => response.json() );
	}

	/** The dialog: the file, where it goes, its details there, and the options. onUpload gets the fields. */
	function UploadDialog( { file, onUpload, onCancel } ) {
		const [ service, setService ] = useState( uploadServices[ 0 ] );
		const toBunny = 'bunny' === service;
		const [ title, setTitle ] = useState( helpers.titleFromFileName( file.name ) );
		const [ creator, setCreator ] = useState( '' );
		const [ external, setExternal ] = useState( '' );
		const [ policy, setPolicy ] = useState( 'signed' === uploadDefaults.policy && ! mux.signing ? '' : uploadDefaults.policy ?? 'public' );
		const [ quality, setQuality ] = useState( 'plus' === uploadDefaults.quality ? 'plus' : 'basic' );
		const [ mp4, setMp4 ] = useState( !! uploadDefaults.mp4 );
		const [ muxCaptions, setMuxCaptions ] = useState( !! uploadDefaults.captions );
		const [ bunnyCaptions, setBunnyCaptions ] = useState( false ); // Bunny charges for them: always the author's own tick
		const [ bunnyLanguage, setBunnyLanguage ] = useState( bunny.language || 'en' );
		const [ language, setLanguage ] = useState( helpers.uploadCaptionsLanguage( uploadDefaults.captionsLanguage, uploadLanguages ) );
		const captions = muxCaptions;
		const setCaptions = setMuxCaptions;
		const fields = toBunny ? { service, title, captions: bunnyCaptions, captionsLanguage: bunnyLanguage.trim().toLowerCase() }
			: { service, title, creator_id: creator, external_id: external, policy, quality, mp4, captions, captionsLanguage: language };
		const problem = helpers.sizeProblem( file.size, uploadMax(), i18n ) || ( toBunny ? helpers.bunnyFieldProblem : helpers.fieldProblem )( fields, i18n )
			|| ( ! toBunny && ! policy ? __( 'This site’s uploads are signed, but its Mux signing key is missing or can’t be used (Settings → Cueflag). Choose Public only if anyone with the link may watch this video.', 'cueflag' ) : '' );
		return el( Modal, { title: uploadServices.length > 1 ? __( 'Upload a video', 'cueflag' ) : toBunny ? __( 'Upload to Bunny', 'cueflag' ) : __( 'Upload to Mux', 'cueflag' ), onRequestClose: onCancel, size: 'medium', shouldCloseOnClickOutside: false },
			el( 'p', { style: textStyle }, sprintf(
				/* translators: 1: a file name, 2: its size such as 1.5 GB */
				__( '%1$s (%2$s)', 'cueflag' ), file.name, helpers.sizeText( file.size, i18n ) ) ),
			problem && el( Notice, { status: 'error', isDismissible: false }, problem ),
			uploadServices.length > 1 && el( 'div', { style: { marginBottom: '16px' } }, el( RadioControl, {
				label: __( 'Send it to', 'cueflag' ), selected: service, onChange: setService,
				options: uploadServices.map( ( value ) => ( { value, label: 'bunny' === value ? __( 'Bunny Stream', 'cueflag' ) : __( 'Mux', 'cueflag' ) } ) ),
			} ) ),
			text( { label: __( 'Title', 'cueflag' ), value: title, onChange: setTitle } ),
			toBunny && el( 'div', { style: { display: 'grid', gap: '16px', marginTop: '16px' } },
				el( 'p', { style: { margin: 0 } }, helpers.bunnyPrivacyText( bunny.private, i18n ) ),
				el( CheckboxControl, {
					__nextHasNoMarginBottom: true, label: __( 'Generate captions', 'cueflag' ), checked: bunnyCaptions, onChange: setBunnyCaptions,
					help: __( 'Bunny charges for this, about $0.10 for each minute of video. Cueflag asks for them once the video is ready.', 'cueflag' ),
				} ),
				bunnyCaptions && text( { label: __( 'Language spoken in the video', 'cueflag' ), help: __( 'Two letters, for example en or fr.', 'cueflag' ), value: bunnyLanguage, onChange: setBunnyLanguage } ) ),
			! toBunny && el( Fragment, null,
			text( { label: __( 'Creator ID (optional)', 'cueflag' ), value: creator, onChange: setCreator } ),
			text( { label: __( 'External ID (optional)', 'cueflag' ), value: external, onChange: setExternal } ),
			el( 'p', { style: Object.assign( {}, smallStyle, { marginBottom: '16px' } ) }, __( 'Kept in your Mux account. Mux may show these in players, so don’t put private details here.', 'cueflag' ) ),
			// Native radios: RadioControl ignores a single option's `disabled`, and Signed must not be pickable without a signing key.
			el( 'fieldset', { style: { border: 0, margin: '0 0 16px', padding: 0 } },
				el( 'legend', { style: { fontWeight: 600, marginBottom: '8px' } }, __( 'Playback', 'cueflag' ) ),
				[ [ 'public', __( 'Public', 'cueflag' ), true ], [ 'signed', __( 'Signed', 'cueflag' ), !! mux.signing ] ].map( ( [ value, label, enabled ] ) =>
					el( 'label', { key: value, style: { display: 'block', marginBottom: '4px', opacity: enabled ? 1 : 0.6 } },
						el( 'input', {
							type: 'radio', name: 'cueflag-upload-policy', value, checked: policy === value, disabled: ! enabled,
							onChange: () => setPolicy( 'signed' === value && mux.signing ? 'signed' : 'public' ),
						} ),
						' ', label ) ),
				! mux.signing && el( 'p', { style: smallStyle }, __( 'Signed needs a signing key (Settings → Cueflag).', 'cueflag' ) )
			),
			el( RadioControl, {
				label: __( 'Quality', 'cueflag' ), selected: quality,
				options: [ { label: __( 'Basic', 'cueflag' ), value: 'basic' }, { label: __( 'Plus', 'cueflag' ), value: 'plus' } ],
				onChange: setQuality,
			} ),
			el( CheckboxControl, { __nextHasNoMarginBottom: true, label: __( 'Also make an MP4 copy', 'cueflag' ), checked: mp4, onChange: setMp4 } ),
			el( CheckboxControl, { __nextHasNoMarginBottom: true, label: __( 'Generate captions', 'cueflag' ), checked: captions, onChange: setCaptions } ),
			captions && select( {
				label: __( 'Captions language', 'cueflag' ), value: language, options: helpers.uploadLanguageOptions( uploadLanguages, i18n ), onChange: setLanguage,
			} ) ),
			el( 'div', { style: { display: 'flex', gap: '8px', justifyContent: 'flex-end', marginTop: '16px' } },
				el( Button, { variant: 'tertiary', onClick: onCancel, __next40pxDefaultSize: true }, __( 'Cancel', 'cueflag' ) ),
				el( Button, { variant: 'primary', onClick: () => onUpload( fields ), disabled: !! problem, accessibleWhenDisabled: true, __next40pxDefaultSize: true }, __( 'Upload', 'cueflag' ) )
			)
		);
	}

	/**
	 * The upload button, and everything after it. It stays mounted while the block has a playback ID,
	 * since the upload is followed until Mux has the video. The upload URL exists only inside begin():
	 * it's passed to send() and kept nowhere else (not in state, attributes, refs or the console).
	 *
	 * A job is one upload: `seq` tells it from the next, `stage` is starting | sending | cancelling |
	 * receiving | processing, `expected` is the playback ID the block should hold (blank until the asset
	 * exists). An answer is dropped if the job isn't the current one or the block's playback ID changed.
	 */
	function VideoUpload( { a, set, blank, onBusy } ) {
		const [ file, setFile ] = useState( null ); // the picked file, while the dialog is open
		const [ run, setRun ] = useState( null ); // { active, name, stage, percent, offline, message, level, wait }
		const [ hold, setHold ] = useState( 0 ); // when starting another upload is allowed again (ms), after "slow down"
		const [ left, setLeft ] = useState( 0 );
		const input = useRef( null );
		const progressBox = useRef( null );
		const cancelButton = useRef( null );
		const startButton = useRef( null );
		const noticeBox = useRef( null );
		const job = useRef( null );
		const seq = useRef( 0 );
		const alive = useRef( true );
		const latest = useRef( { a, set } );
		latest.current = { a, set };
		const post = Number( useSelect ? useSelect( ( select ) => {
			const editor = select( 'core/editor' );
			return editor && editor.getCurrentPostId ? editor.getCurrentPostId() : 0;
		}, [] ) : 0 ) || 0;
		const lesson = Number( ( window.cueflagEditor || {} ).fcLesson ) || 0;

		const show = ( patch ) => alive.current && setRun( ( r ) => Object.assign( {}, r, patch ) );
		const current = ( j ) => job.current === j;
		const later = ( fn ) => setTimeout( fn, 0 );
		// Focus follows the author's action, unless they've moved on to another control.
		function focusLater( pick ) {
			// React may not have committed the target yet: look again on the next frame, once.
			const move = ( again ) => {
				const target = alive.current && pick();
				if ( target ) {
					if ( helpers.mayMoveFocus( document.activeElement ) ) {
						target.focus();
					}
				} else if ( again && alive.current && 'function' === typeof requestAnimationFrame ) {
					requestAnimationFrame( () => move( false ) );
				}
			};
			later( () => move( true ) );
		}
		const restNonce = () => ( apiFetch.nonceMiddleware && apiFetch.nonceMiddleware.nonce ) || mux.restNonce || bunny.restNonce;
		/** A stage or failure in the words of the service this upload goes to. */
		const say = ( j, key, field ) => ( 'bunny' === j.service ? helpers.bunnyUploadMessage : helpers.uploadMessage )( key, i18n, field );

		/** The job is over: the message stays, the button may come back. */
		function finish( j, key, level, field ) {
			clearTimeout( j.timer );
			clearInterval( j.tick );
			if ( j.unlisten ) {
				j.unlisten();
			}
			if ( job.current === j ) {
				job.current = null;
			}
			const message = key ? say( j, key, field ) : '';
			show( { active: false, message, level: level || 'error', wait: 0 } );
			if ( message ) {
				focusLater( () => startButton.current || noticeBox.current ); // the Notice announces itself
			}
		}

		/** DELETE the upload. Its answer is { cancelled } or a failure; never rejects. */
		function removeUpload( j ) {
			return uploadCall( { path: helpers.uploadPath( j.id, j.service ), method: 'DELETE' } ).then( () => ( { ok: true } ), uploadFailure );
		}

		function schedule( j, wait ) {
			const plan = helpers.uploadPoll( j.phase, j.started, Date.now(), wait );
			if ( ! plan.poll ) {
				finish( j, 'find' === j.phase ? 'not_found_asset' : 'still_processing', 'info' );
				return;
			}
			j.started = plan.startedAt; // a Retry-After wait isn't counted against the window
			j.timer = setTimeout( () => read( j ), plan.delay );
		}

		function read( j ) {
			clearInterval( j.tick );
			if ( ! current( j ) ) {
				return;
			}
			show( { wait: 0 } );
			uploadCall( { path: helpers.uploadPath( j.id, j.service ) } ).then( ( answer ) => {
				if ( ! current( j ) ) {
					return;
				}
				follow( j, ( 'bunny' === j.service ? helpers.bunnyOutcome : helpers.uploadOutcome )( answer ) );
			}, ( err ) => uploadFailure( err ).then( ( f ) => {
				if ( ! current( j ) ) {
					return;
				}
				if ( f.rateLimited ) {
					const until = Date.now() + f.retryAfter * 1000;
					show( { wait: f.retryAfter } );
					j.tick = setInterval( () => show( { wait: Math.max( 0, Math.ceil( ( until - Date.now() ) / 1000 ) ) } ), 500 );
					schedule( j, f.retryAfter * 1000 );
				} else if ( 'retry' === helpers.uploadReadFailure( f.status, f.code ) ) {
					schedule( j, 0 ); // a dropped connection or a hiccup at Mux: try again while the window lasts
				} else {
					finish( j, helpers.uploadReadKey( f.code ), 'error', f.field );
				}
			} ) );
		}

		function follow( j, out ) {
			const assetKind = [ 'asset', 'ready', 'asset_errored' ].includes( out.kind );
			if ( assetKind && helpers.uploadMovedOn( helpers.heldVideo( latest.current.a.playbackId ), j.expected ) ) {
				// The author gave the block another video meanwhile: the upload is left alone, and says so.
				finish( j, 'asset_errored' === out.kind ? 'moved_on_errored' : 'moved_on', 'info' );
				return;
			}
			if ( 'asset' === out.kind || 'ready' === out.kind ) {
				if ( j.expected !== out.playbackId ) {
					// The block keeps the ID at once, so a save holds it even while Mux is still processing.
					j.expected = out.playbackId;
					latest.current.set( helpers.uploadAttributes( latest.current.a, out, j.title ) );
				}
				if ( 'ready' === out.kind ) {
					finish( j, out.trouble || 'ready', out.trouble ? 'warning' : 'success' );
					return;
				}
				if ( 'find' === j.phase ) {
					j.phase = 'process';
					j.started = Date.now();
					j.stage = 'processing';
					show( { stage: 'processing', message: say( j, 'asset' ) } );
					speak( say( j, 'asset' ), 'polite' );
				}
				schedule( j, 0 );
			} else if ( 'waiting' === out.kind ) {
				schedule( j, 0 );
			} else if ( 'asset_errored' === out.kind ) {
				if ( j.expected ) {
					latest.current.set( { playbackId: '' } ); // still the ID this upload set (checked above)
				}
				finish( j, 'asset_errored' );
			} else if ( 'bad' === out.kind ) {
				finish( j, 'generic' );
			} else {
				finish( j, out.kind ); // errored | timed_out | cancelled
			}
		}

		/** The last chunk is in: wait for the asset. */
		function receive( j ) {
			j.stage = 'receiving';
			j.phase = 'find';
			j.started = Date.now();
			show( { stage: 'receiving', percent: 100, offline: false, message: say( j, 'receiving' ) } );
			speak( say( j, 'receiving' ), 'polite' );
			schedule( j, 0 );
		}

		/** Asks for the cancel (a keepalive request, as the page unloads: apiFetch can't send one). */
		function leaveWith( j ) {
			const url = helpers.uploadUrl( ( 'bunny' === j.service ? bunny : mux ).restRoot, j.id, j.service );
			if ( url && 'function' === typeof fetch ) {
				fetch( url, { method: 'DELETE', keepalive: true, headers: { 'X-WP-Nonce': restNonce() } } ).catch( () => {} );
			}
		}

		function begin( picked, fields ) {
			const toBunny = 'bunny' === fields.service;
			const j = { seq: ++seq.current, service: fields.service, id: '', stage: 'starting', phase: 'find', started: 0, expected: '', title: fields.title.trim(), timer: 0, tick: 0, abort: null, unlisten: null, cancelled: false };
			job.current = j;
			setRun( { active: true, name: picked.name, stage: 'starting', percent: 0, offline: false, message: '', level: 'info', wait: 0 } );
			speak( __( 'Starting the upload…', 'cueflag' ), 'polite' );
			focusLater( () => cancelButton.current || progressBox.current );
			const where = { lesson, post, origin: window.location.origin };
			const body = ( toBunny ? helpers.bunnyStartBody : helpers.uploadStartBody )( where, picked.size, fields );
			uploadCall( { path: toBunny ? helpers.BUNNY_UPLOADS_PATH : helpers.UPLOADS_PATH, method: 'POST', data: body } ).then( ( made ) => {
				// The URL (Mux) or the signature (Bunny) lives in this closure alone.
				const url = made && 'string' === typeof made.url ? made.url : '';
				const allowed = toBunny ? !! ( made && made.signature && made.expires && made.library ) : !! url;
				j.id = made && 'string' === typeof made.id ? made.id : '';
				if ( ! allowed || ! helpers.uploadPath( j.id, j.service ) ) {
					finish( j, 'generic' );
					return undefined;
				}
				if ( j.cancelled ) {
					// Cancelled while the start was in flight: the upload exists now, so cancel that.
					removeUpload( j ).then( ( f ) => {
						const done = 'cancelled' === helpers.uploadCancelKey( f ); // nothing was sent, so too late isn't the file being in
						finish( j, done ? 'cancelled' : 'cancel_unconfirmed', done ? 'info' : 'warning' );
					} );
					return undefined;
				}
				return import( ( toBunny ? bunny : mux ).uploadModule ).then( ( mod ) => {
					if ( j.cancelled || job.current !== j ) {
						return undefined; // cancel() has asked Mux to cancel already
					}
					let last = 0;
					const sender = mod.send( Object.assign( toBunny ? { ticket: made, title: j.title } : { url }, {
						file: picked, maxBytes: uploadMax(),
						onProgress: ( percent ) => {
							const m = helpers.milestone( last, percent );
							last = percent;
							show( { percent } );
							if ( m ) {
								speak( sprintf( /* translators: %d: percent of the file sent */ __( '%d percent uploaded.', 'cueflag' ), m ), 'polite' );
							}
						},
						onOffline: ( offline ) => {
							show( { offline } );
							if ( offline ) {
								speak( __( 'Connection lost: waiting to continue', 'cueflag' ), 'polite' );
							}
						},
					} ) );
					j.abort = sender.abort;
					j.stage = 'sending';
					show( { stage: 'sending' } );
					// While the file is going, leaving asks first; leaving anyway stops the upload and asks Mux to cancel it.
					const warn = ( event ) => {
						event.preventDefault();
						event.returnValue = '';
					};
					const leave = ( event ) => {
						const kept = !! ( event && event.persisted ); // the page may come back from the back/forward cache
						if ( kept ) {
							j.cancelled = true;
						}
						sender.abort();
						leaveWith( j );
						if ( kept ) {
							finish( j, 'cancelled', 'info' );
						}
					};
					window.addEventListener( 'beforeunload', warn );
					window.addEventListener( 'pagehide', leave );
					j.unlisten = () => {
						window.removeEventListener( 'beforeunload', warn );
						window.removeEventListener( 'pagehide', leave );
						j.unlisten = null;
					};
					return sender.done.then( () => {
						if ( j.unlisten ) {
							j.unlisten();
						}
						j.abort = null;
						if ( job.current === j && ! j.cancelled ) {
							receive( j );
						}
					}, ( err ) => {
						if ( j.unlisten ) {
							j.unlisten();
						}
						j.abort = null;
						if ( j.cancelled || job.current !== j || ( err && 'aborted' === err.code ) ) {
							return;
						}
						removeUpload( j ); // tidy: no half-sent upload left waiting at Mux
						finish( j, err && 'too_large' === err.code ? 'too_large' : 'upload_failed' );
					} );
				} );
			} ).catch( ( err ) => {
				// A failed start (or a module that wouldn't load). err is a Response, or an Error; neither is shown.
				if ( job.current !== j ) {
					return undefined;
				}
				if ( j.id ) {
					removeUpload( j );
					finish( j, 'generic' );
					return undefined;
				}
				return uploadFailure( err ).then( ( f ) => {
					if ( job.current !== j ) {
						return;
					}
					if ( 'cueflag_mux_slow_down' === f.code ) {
						finish( j, '' ); // the warning and the disabled button come from `hold`
						setHold( Date.now() + f.retryAfter * 1000 );
						setLeft( f.retryAfter );
					} else {
						finish( j, helpers.uploadFailureKey( f.code ), 'error', f.field );
					}
				} );
			} );
		}

		/**
		 * Cancel: stop sending, and ask Mux to cancel. Too late means the file is in, so follow the
		 * asset; any other failure says the cancel wasn't confirmed.
		 */
		function cancel( quiet ) {
			const j = job.current;
			if ( ! j || ! [ 'starting', 'sending' ].includes( j.stage ) ) {
				return;
			}
			j.cancelled = true;
			j.stage = 'cancelling';
			if ( j.unlisten ) {
				j.unlisten();
			}
			if ( j.abort ) {
				j.abort();
				j.abort = null;
			}
			if ( ! j.id ) {
				// The start is still in flight: its answer is cancelled when it lands.
				show( { stage: 'cancelling' } );
				focusLater( () => progressBox.current );
				return;
			}
			if ( quiet ) {
				removeUpload( j );
				return;
			}
			show( { stage: 'cancelling' } );
			focusLater( () => progressBox.current );
			removeUpload( j ).then( ( f ) => {
				if ( job.current !== j ) {
					return;
				}
				const key = helpers.uploadCancelKey( f );
				if ( 'too_late' === key ) {
					j.cancelled = false;
					receive( j );
				} else {
					// Not confirmed (a 5xx, a rate limit, a dropped connection, a lost record): said so, not "cancelled".
					finish( j, key, 'cancelled' === key ? 'info' : 'warning' );
				}
			} );
		}

		useEffect( () => {
			alive.current = true;
			return () => {
				// The block was removed (or the editor closed): the same as Cancel, and nothing more is polled.
				alive.current = false;
				const j = job.current;
				if ( j ) {
					clearTimeout( j.timer );
					clearInterval( j.tick );
					cancel( true );
					if ( j.unlisten ) {
						j.unlisten();
					}
					job.current = null;
				}
			};
		}, [] );

		const busy = !! ( run && run.active );
		useEffect( () => {
			onBusy( busy );
		}, [ busy ] );
		useEffect( () => () => onBusy( false ), [] ); // gone: the block's own controls come back
		// After "slow down": the warning counts down, and the button comes back when the wait is over.
		useEffect( () => {
			if ( ! hold ) {
				return undefined;
			}
			const tick = () => {
				const seconds = Math.max( 0, Math.ceil( ( hold - Date.now() ) / 1000 ) );
				setLeft( seconds );
				if ( ! seconds ) {
					clearInterval( timer );
					setHold( 0 );
				}
			};
			const timer = setInterval( tick, 500 );
			return () => clearInterval( timer );
		}, [ hold ] );
		const button = blank && ! busy && ( post > 0 || lesson > 0 );
		let progress = null;
		if ( busy ) {
			const sending = 'starting' === run.stage || 'sending' === run.stage || 'cancelling' === run.stage;
			progress = el( 'div', { ref: progressBox, tabIndex: -1, style: { width: '100%' } },
				el( 'p', { style: textStyle }, run.name ),
				sending
					? el( Fragment, null,
						el( 'div', {
							role: 'progressbar', 'aria-label': __( 'Upload progress', 'cueflag' ), 'aria-valuemin': 0, 'aria-valuemax': 100, 'aria-valuenow': run.percent,
							style: { height: '8px', background: '#ddd', borderRadius: '4px', overflow: 'hidden' },
						}, el( 'div', { style: { height: '100%', width: run.percent + '%', background: 'var(--wp-admin-theme-color, #3858e9)' } } ) ),
						el( 'p', { style: smallStyle }, run.percent + '%' ),
						run.offline && el( 'p', null, __( 'Connection lost: waiting to continue', 'cueflag' ) ),
						'cancelling' === run.stage
							? el( 'p', { style: { display: 'flex', gap: '8px', alignItems: 'center' } }, el( Spinner ), __( 'Cancelling…', 'cueflag' ) )
							: el( Button, { ref: cancelButton, variant: 'secondary', onClick: () => cancel( false ), __next40pxDefaultSize: true }, __( 'Cancel upload', 'cueflag' ) ) )
					: el( 'p', { style: { display: 'flex', gap: '8px', alignItems: 'center' } }, el( Spinner ), run.message ),
				run.wait > 0 && el( 'p', null, helpers.uploadSlowText( run.wait, i18n ) )
			);
		}
		return el( Fragment, null,
			el( 'input', {
				ref: input, type: 'file', accept: uploadServices.includes( 'mux' ) ? 'video/*,audio/*' : 'video/*', style: { display: 'none' }, tabIndex: -1, 'aria-hidden': 'true',
				onChange: ( event ) => {
					const picked = event.target.files && event.target.files[ 0 ];
					event.target.value = ''; // the same file can be picked again
					if ( picked ) {
						setFile( helpers.ownFile( picked ) );
					}
				},
			} ),
			button && el( Button, { ref: startButton, variant: 'secondary', disabled: hold > 0, accessibleWhenDisabled: true, onClick: () => input.current && input.current.click(), __next40pxDefaultSize: true }, uploadLabel ),
			file && el( UploadDialog, {
				file,
				onCancel: () => setFile( null ),
				onUpload: ( fields ) => {
					const picked = file;
					setFile( null );
					begin( picked, fields );
				},
			} ),
			progress,
			hold > 0 && left > 0 && el( Notice, { status: 'warning', isDismissible: false }, helpers.uploadStartSlowText( left, i18n ) ),
			! busy && run && run.message && el( 'div', { ref: noticeBox, tabIndex: -1 },
				el( Notice, { status: run.level, onRemove: () => setRun( null ) }, run.message ) )
		);
	}

	/** The video of a Presto media hub item, once the editor has it: Presto's own block loads it to show it. */
	const prestoItem = ( { id } ) => {
		const store = id ? wp.data.select( 'core' ) : null;
		const record = store && store.getEntityRecord ? store.getEntityRecord( 'postType', 'pp_video_block', id ) : null;
		const content = record && record.content && record.content.raw;
		return content ? helpers.fromPrestoItem( parse( content ), zone() ) : null;
	};
	const zone = () => site.bunny_zone;
	// For the "Cueflag video" field (video-field.js), which picks and uploads as the block does, and the playlist block.
	window.cueflagEditorParts = { LibraryBrowser, VideoUpload, useBunnyVideo, useEmbed, browseLabel, canBrowse, canUpload, canLookup, prestoItem };
	const player = ( attributes ) => createBlock( 'cueflag/player', attributes );
	const shortcode = ( { text } ) => helpers.fromCueflagShortcode( text ) || helpers.fromPrestoShortcode( text, zone() );
	const from = ( blocks, read, make = player ) => ( {
		type: 'block',
		blocks,
		isMatch: ( attributes ) => !! read( attributes ),
		transform: ( attributes ) => make( read( attributes ) ),
	} );
	const withCaption = ( video ) => video.caption
		? [ player( video.attributes ), createBlock( 'core/paragraph', { content: video.caption } ) ]
		: player( video.attributes );
	// In the block's own Transform menu, when the author chooses it: nothing is converted by itself.
	const transforms = { from: [
		from( helpers.PRESTO_VIDEOS, ( a ) => helpers.fromPresto( a, zone() ) ),
		from( [ 'presto-player/reusable-display' ], prestoItem ),
		from( [ 'core/video' ], ( a ) => helpers.fromCoreVideo( a, zone() ), withCaption ),
		from( [ 'core/embed' ], helpers.fromCoreEmbed, withCaption ),
		from( [ 'core/shortcode' ], shortcode ),
		{
			type: 'raw',
			priority: 5, // before WordPress's embed, which takes any address
			isMatch: ( node ) => 'P' === node.nodeName && !! helpers.pastedVideo( node.textContent, zone() ),
			transform: ( node ) => player( { playbackId: helpers.pastedVideo( node.textContent, zone() ) } ),
		},
	] };

	registerBlockType( 'cueflag/player', {
		transforms,
		edit( { attributes: a, setAttributes, clientId } ) {
			// In a playlist: `row`, one line of its list, unless this is the player being worked on.
			const { inPlaylist, row } = useSelect ? useSelect( ( select ) => {
				const blocks = select( 'core/block-editor' );
				const list = !! blocks && 'cueflag/playlist' === blocks.getBlockName( blocks.getBlockRootClientId( clientId ) );
				return { inPlaylist: list, row: list && ! blocks.isBlockSelected( clientId ) };
			}, [ clientId ] ) : {};
			const [ last, setLast ] = useState( '' ); // the attribute changed last in the side panel: its control stays while it's cleared
			const set = ( patch ) => {
				setLast( Object.keys( patch )[ 0 ] || '' );
				setAttributes( patch );
			};
			// In a Kadence element (a page template) the post's fields are the usual choice, so they're offered in the block itself.
			const inElement = !! ( useSelect && useSelect( ( select ) => {
				const editor = select( 'core/editor' );
				return editor && editor.getCurrentPostType ? 'kadence_element' === editor.getCurrentPostType() : false;
			}, [] ) );
			// Decided once: a panel that moved when its first field is chosen would take the focus with it.
			const [ readsFields ] = useState( Object.keys( a.fields || {} ).length > 0 );
			const fieldsFirst = canFields && ( inElement || readsFields );
			const id = idFrom( a.playbackId );
			const elsewhere = helpers.videoSource( a.playbackId, site.bunny_zone ); // null: on Mux, or no video
			// Only the default when a custom field gives the video: the post's may be on Mux.
			const neverMux = !! elsewhere && ! ( canFields && a.fields && a.fields.playbackId );
			const atEmbed = useEmbed( elsewhere );
			const embed = helpers.embedKind( elsewhere, atEmbed );
			const service = 'youtube' === embed ? 'YouTube' : ( embed ? 'Vimeo' : '' );
			const visible = helpers.shownControls( a, site, inLesson, last, neverMux && ( embed || true ) );
			const [ browsing, setBrowsing ] = useState( false );
			const [ uploading, setUploading ] = useState( false ); // an upload is running: the ID form and Browse step aside
			const [ notice, setNotice ] = useState( null ); // { id, kind } from the lookup, until dismissed
			const [ filled, setFilled ] = useState( null ); // { lines, count }: chapters filled in from a transcript file
			const mounted = useRef( true );
			useEffect( () => {
				mounted.current = true; // again after StrictMode's test unmount
				return () => {
					mounted.current = false;
				};
			}, [] );
			// Not `set`: what an answer from the server fills in isn't the control being worked on.
			const latest = useRef( { a, set: setAttributes } );
			latest.current = { a, set: setAttributes };
			const atBunny = useBunnyVideo( a.playbackId, uploading );
			const bunnyWarning = atBunny ? helpers.bunnyProblem( atBunny, i18n ) : '';
			const lookupKey = canLookup ? helpers.lookupId( a.playbackId ) : '';
			const initialKey = useRef( lookupKey ); // the ID the block opened with: not looked up until it changes
			// Ask Mux about the ID the author typed or picked: a signed ID turns Signed playback on, a public one off. A
			// failure shows nothing (the ID still plays), and an answer for an ID that's since changed is ignored.
			useEffect( () => {
				setNotice( null );
				if ( null !== initialKey.current && lookupKey !== initialKey.current ) {
					initialKey.current = null;
				}
				if ( ! helpers.shouldLookUp( lookupKey, initialKey.current ) ) {
					return undefined;
				}
				let current = true;
				const controller = typeof AbortController === 'function' ? new AbortController() : null;
				const timer = setTimeout( () => {
					apiFetch( { path: helpers.playbackPath( lookupKey ), signal: controller ? controller.signal : undefined } )
						.then( ( answer ) => {
							if ( ! current ) {
								return;
							}
							const result = helpers.lookupResult( answer, isSigned( latest.current.a.signed ) );
							if ( result ) {
								if ( Object.keys( result.attributes ).length ) {
									latest.current.set( result.attributes );
								}
								setNotice( { id: lookupKey, kind: result.notice } );
							}
						} )
						.catch( () => {} );
				}, LOOKUP_DELAY );
				return () => {
					current = false;
					clearTimeout( timer );
					if ( controller ) {
						controller.abort();
					}
				};
			}, [ lookupKey ] );
			// Picking a cue points .json while the Chapters box is empty fills the box with the file's
			// chapters, read by the server as the player reads them. A failure shows nothing. If the
			// author typed chapters or picked another file while it loaded, the answer is dropped.
			const fillChapters = ( value, media ) => {
				if ( typeof apiFetch !== 'function' || ! helpers.shouldFillChapters( latest.current.a.chapters, media ) ) {
					return;
				}
				apiFetch( { path: helpers.chaptersPath( media.id ) } )
					.then( ( answer ) => {
						const now = latest.current;
						const lines = helpers.filledChapters( answer );
						if ( ! mounted.current || ! helpers.shouldApplyChapters( now.a, value, lines ) ) {
							return;
						}
						now.set( { chapters: lines } );
						setFilled( { lines, count: chapterSummary( lines ).kept } ); // its Notice is announced by WordPress
					} )
					.catch( () => {} );
			};
			const chooseFile = ( url ) => set( { playbackId: url, signed: '' } );
			const entered = a.playbackId.trim() !== '';
			const signed = isSigned( a.signed );
			// The video comes from the post's field, and the block's own is the default: nothing to upload or caption here.
			const videoField = canFields && a.fields && a.fields.playbackId ? String( a.fields.playbackId ) : '';
			// A signed video's Mux thumbnail needs a token: none here, so no request that would only fail.
			const thumb = previewImage( a.poster, id, signed );
			const rowImage = thumb || ( atEmbed && atEmbed.thumbnail ) || ( elsewhere && elsewhere.thumbnail ) || '';

			let instructions = __( 'Add a Mux playback ID, or a link to a video: a Bunny Stream, YouTube, or Vimeo link, or an https link to an .mp4, .m4v, .mov, .webm, or .m3u8 file.', 'cueflag' );
			if ( id ) {
				instructions = summary( id, a.chapters );
			} else if ( embed ) {
				instructions = service + ': ' + summary( ( atEmbed && atEmbed.title ) || elsewhere.name, a.chapters );
			} else if ( elsewhere ) {
				/* translators: %s: a Bunny Stream video's ID and "3 chapters" */
				instructions = isBunny( elsewhere ) ? sprintf( __( 'Bunny Stream: %s', 'cueflag' ), atBunny
					? [ atBunny.title ].concat( helpers.bunnyFacts( String( a.chapters ).trim() ? Object.assign( {}, atBunny, { chapters: helpers.chapterCount( a.chapters ) } ) : atBunny, i18n ) ).filter( Boolean ).join( ' · ' )
					: summary( elsewhere.name, a.chapters ) ) : summary( elsewhere.name, a.chapters );
			} else if ( entered && helpers.isBunnyEmbed( a.playbackId ) ) {
				instructions = __( 'This Bunny link doesn’t say which pull zone the video is in. Add the zone under Settings → Cueflag → Other sources, or paste the video’s HLS playlist URL. Until then visitors would see “This video is unavailable”.', 'cueflag' );
			} else if ( entered ) {
				instructions = __( 'Not a Mux playback ID or a link Cueflag can play; visitors would see “This video is unavailable”. Links must be https, to an .mp4, .m4v, .mov, .webm, or .m3u8 file or a Bunny Stream, YouTube, or Vimeo video.', 'cueflag' );
			}

			if ( ( id || elsewhere ) && namesTranscript( a.transcript ) ) {
				/* translators: %s: "<id> · 3 chapters" */
				instructions = sprintf( __( '%s · transcript', 'cueflag' ), instructions );
			}

			if ( videoField ) {
				/* translators: %s: a custom field's name */
				const from = sprintf( __( 'The video in the “%s” field of the post this is shown on.', 'cueflag' ), videoField );
				/* translators: 1: where the video comes from (a sentence), 2: "<id> · 3 chapters", or what is wrong with it */
				instructions = entered ? sprintf( __( '%1$s When it’s empty: %2$s', 'cueflag' ), from, instructions )
					/* translators: %s: where the video comes from (a sentence) */
					: sprintf( __( '%s When it’s empty, visitors see nothing here.', 'cueflag' ), from );
			}

			const fieldsPanel = canFields && el( FieldsPanel, { a, set, first: fieldsFirst } );
			const transcriptPanel = ( visible.transcript || visible.chapters || visible.transcriptBelow || visible.transcriptLoad || visible.search ) && el( PanelBody, {
				title: __( 'Transcript and chapters', 'cueflag' ), initialOpen: ! fieldsFirst,
			},
			visible.transcript && fileField( {
				label: __( 'Transcript', 'cueflag' ),
				help: embed ? __( 'A cue points .json or a .vtt file: an https link or a media library ID.', 'cueflag' ) // Cueflag can't read theirs
					: __( 'A cue points .json or a .vtt file: an https link or a media library ID. Or `captions`, for the video’s own captions.', 'cueflag' ),
				value: a.transcript, onChange: ( v ) => set( { transcript: v } ),
			}, ( v, m ) => {
				set( { transcript: v } );
				fillChapters( v, m );
			}, [ 'application/json', 'text/vtt' ], __( 'Choose transcript file', 'cueflag' ) ),
			// Only while the box still holds what was filled in: once edited, the note is stale.
			filled && filled.lines === a.chapters && el( Notice, {
				status: 'success', isDismissible: true, onRemove: () => setFilled( null ),
			}, sprintf(
				/* translators: %d: number of chapters filled in */
				_n( '%d chapter added from the transcript file. Edit or remove it here.', '%d chapters added from the transcript file. Edit or remove them here.', filled.count, 'cueflag' ), filled.count ) ),
			visible.chapters && el( TextareaControl, Object.assign( {}, modern, {
				label: __( 'Chapters', 'cueflag' ), rows: 12,
				help: __( 'One per line: 0:00 Introduction', 'cueflag' ),
				value: a.chapters, onChange: ( v ) => set( { chapters: v } ),
			} ) ),
			visible.transcriptBelow && select( { label: __( 'Show the transcript below the player', 'cueflag' ), value: a.transcriptBelow, options: tri( 'transcript_below' ), onChange: ( v ) => set( { transcriptBelow: v } ) } ),
			visible.transcriptLoad && select( { label: __( 'Load the transcript', 'cueflag' ), value: a.transcriptLoad, options: loadModes, onChange: ( v ) => set( { transcriptLoad: v } ) } ),
			visible.search && select( { label: __( 'Search button', 'cueflag' ), value: a.search, options: tri( 'search' ), onChange: ( v ) => set( { search: v } ) } )
			);
			const lessonPanel = ( visible.completion || visible.completionMode || visible.completionThreshold ) && el( PanelBody, { title: __( 'Lesson completion', 'cueflag' ), initialOpen: false },
				visible.completion && select( {
					label: __( 'Counts toward lesson completion', 'cueflag' ),
					help: __( 'In a FluentCommunity lesson: it can be completed only once this video has been watched.', 'cueflag' ),
					value: a.completion, options: tri( 'fc_require_end' ), onChange: ( v ) => set( { completion: v } ),
				} ),
				visible.completionMode && select( {
					label: __( 'Completion measure', 'cueflag' ),
					help: __( 'Plays to the end: a viewer can skip ahead. Seconds watched: skipping ahead doesn’t count.', 'cueflag' ),
					value: a.completionMode, options: completionModes, onChange: ( v ) => set( { completionMode: v } ),
				} ),
				visible.completionThreshold && text( {
					label: __( 'Completion threshold (%)', 'cueflag' ),
					help: site.fc_threshold
						/* translators: %d: the site's threshold, a percentage */
						? sprintf( __( 'How much of the video to watch, 1 to 100. Blank = the site default (%d).', 'cueflag' ), site.fc_threshold )
						: __( 'How much of the video to watch, 1 to 100. Blank = the site default.', 'cueflag' ),
					type: 'number', min: 1, max: 100,
					value: a.completionThreshold, onChange: ( v ) => set( { completionThreshold: v } ),
				} )
			);

			return el( Fragment, null,
				el( InspectorControls, null,
					fieldsFirst && fieldsPanel,
					el( PanelBody, { title: __( 'Video', 'cueflag' ) },
						text( {
							label: idLabel,
							help: videoField ? __( 'The default: it plays when the custom field is empty.', 'cueflag' ) : ( helpers.embedNote( embed, i18n ) || undefined ),
							value: a.playbackId, onChange: ( v ) => set( { playbackId: v } ),
						} ),
						buttonRow( el( 'div', { style: { display: 'flex', flexWrap: 'wrap', gap: '8px' } }, browseButton( () => setBrowsing( true ) ), videoFileButton( chooseFile ) ) ),
						select( {
							label: __( 'Title display', 'cueflag' ),
							help: neverMux && embed ? sprintf(
								/* translators: %s: YouTube or Vimeo */
								__( 'With “Mux title”, the title below shows, or the one the video has at %s.', 'cueflag' ), service )
								: neverMux && atBunny ? __( 'With “Mux title”, the title below shows, or the one in your Bunny library.', 'cueflag' )
								: neverMux ? __( 'This video has no Mux title: with that choice, the title below shows.', 'cueflag' ) : __( 'Custom lets you type a title. A saved title is also sent to Mux Data.', 'cueflag' ),
							value: a.titleDisplay, options: titleModes, onChange: ( v ) => set( { titleDisplay: v } ),
						} ),
						// Hidden, not cleared: a saved title is still Mux Data's video title.
						( inPlaylist || titleFieldVisible( a.titleDisplay, site.title_display, !! elsewhere ) ) && text( {
							label: __( 'Title', 'cueflag' ),
							help: inPlaylist ? __( 'Shown in the playlist. Blank = “Video 1”, “Video 2”, and so on.', 'cueflag' ) : ! neverMux && ! a.title.trim() ? __( 'Falls back to the Mux title.', 'cueflag' ) : undefined,
							value: a.title, onChange: ( v ) => set( { title: v } ),
						} ),
						text( {
							label: embed ? sprintf(
								/* translators: %s: YouTube or Vimeo */
								__( 'Poster URL (blank = %s thumbnail)', 'cueflag' ), service )
								: isBunny( elsewhere ) ? __( 'Poster URL (blank = Bunny thumbnail)', 'cueflag' ) : ( elsewhere ? __( 'Poster URL', 'cueflag' ) : __( 'Poster URL (blank = Mux thumbnail)', 'cueflag' ) ),
							value: a.poster, onChange: ( v ) => set( { poster: v } ),
						} ),
						el( MediaUploadCheck, null, el( MediaUpload, {
							allowedTypes: [ 'image' ], onSelect: ( m ) => set( { poster: m.url } ),
							render: ( { open } ) => buttonRow( el( Button, { variant: 'secondary', onClick: open, __next40pxDefaultSize: true }, __( 'Choose poster', 'cueflag' ) ) ),
						} ) )
					),
					transcriptPanel,
					( visible.captions || visible.captionsFile ) && el( CaptionsPanel, { a, set, videoField, visible, elsewhere } ),
					lessonPanel,
					el( PanelBody, { title: __( 'Playback', 'cueflag' ), initialOpen: false },
						visible.autoplay && el( ToggleControl, {
							__nextHasNoMarginBottom: true,
							label: __( 'Autoplay (muted)', 'cueflag' ),
							help: videoField
								? __( 'For the default video only. A post’s own video starts by itself only when the post says so.', 'cueflag' )
								: __( 'Starts without sound once it is in view. Not for visitors who ask their device for less motion.', 'cueflag' ),
							checked: isOn( a.autoplay ),
							onChange: ( v ) => set( { autoplay: v ? 'on' : '' } ),
						} ),
						visible.loop && ( ! inPlaylist || isOn( a.loop ) ) && el( ToggleControl, {
							__nextHasNoMarginBottom: true,
							label: __( 'Loop', 'cueflag' ),
							help: videoField ? __( 'For the default video only, as above.', 'cueflag' ) : __( 'Starts again when it ends.', 'cueflag' ),
							checked: isOn( a.loop ),
							onChange: ( v ) => set( { loop: v ? 'on' : '' } ),
						} ),
						visible.backToStart && select( { label: __( 'Back to start at end', 'cueflag' ), value: a.backToStart, options: tri( 'back_to_start' ), onChange: ( v ) => set( { backToStart: v } ) } ),
						select( { label: __( 'Pause other players', 'cueflag' ), value: a.pauseOthers, options: tri( 'pause_others' ), onChange: ( v ) => set( { pauseOthers: v } ) } ),
						visible.resume && select( { label: __( 'Resume where the viewer left off', 'cueflag' ), value: a.resume, options: tri( 'resume' ), onChange: ( v ) => set( { resume: v } ) } ),
						visible.sticky && select( { label: __( 'Sticky mini player', 'cueflag' ), value: a.sticky, options: tri( 'sticky' ), onChange: ( v ) => set( { sticky: v } ) } )
					),
					! fieldsFirst && fieldsPanel
				),
				// WordPress's own Advanced panel, which FluentCommunity's lesson editor has too.
				el( InspectorControls, { group: 'advanced' },
					text( {
						label: __( 'Player id (optional)', 'cueflag' ),
						help: __( 'For a link to this player: “Intro” is linked as #intro. Without one, the id can change when players are added or moved.', 'cueflag' ),
						value: a.playerId, onChange: ( v ) => set( { playerId: v } ),
					} ),
					visible.mode && select( {
						label: __( 'Stream type', 'cueflag' ),
						help: __( 'Live is for a Mux live stream’s playback ID. Live players have no chapters, search, or transcript.', 'cueflag' ),
						value: a.mode,
						options: [ { label: __( 'On demand', 'cueflag' ), value: '' }, { label: __( 'Live', 'cueflag' ), value: 'live' } ],
						onChange: ( v ) => set( { mode: v } ),
					} ),
					visible.signed && el( ToggleControl, {
						__nextHasNoMarginBottom: true,
						label: __( 'Signed playback', 'cueflag' ),
						help: neverMux ? __( 'Does nothing here: only a Mux video can be signed.', 'cueflag' ) : __( 'For a Mux playback ID with a signed policy. It plays for whoever can see this page, unless a membership plugin refuses it. Needs the signing key in wp-config.php.', 'cueflag' ),
						checked: signed,
						onChange: ( v ) => set( { signed: v ? 'on' : '' } ),
					} ),
					visible.muxData && select( {
						label: __( 'Mux Data', 'cueflag' ), value: a.muxData, options: offOnly( 'mux_data' ),
						help: __( 'Playback analytics. A player can turn this off, not on.', 'cueflag' ),
						onChange: ( v ) => set( { muxData: v } ),
					} ),
					visible.muxDataCookies && select( {
						label: __( 'Mux Data cookies', 'cueflag' ), value: a.muxDataCookies, options: offOnly( 'mux_data_cookies' ),
						help: __( 'A player can turn this off, not on.', 'cueflag' ),
						onChange: ( v ) => set( { muxDataCookies: v } ),
					} ),
					visible.muxDataConsent && select( {
						label: __( 'Mux Data waits for consent', 'cueflag' ), value: a.muxDataConsent,
						options: [ siteDefault( 'mux_data_consent' ), { label: __( 'Wait for consent', 'cueflag' ), value: 'on' } ],
						help: __( 'A player can ask to wait for consent, never to stop waiting.', 'cueflag' ),
						onChange: ( v ) => set( { muxDataConsent: v } ),
					} )
				),
				browsing && el( LibraryBrowser, {
					attributes: a,
					onChoose: ( attrs ) => {
						set( attrs );
						setBrowsing( false );
					},
					onClose: () => setBrowsing( false ),
				} ),
				el( 'div', useBlockProps(),
					row && ( id || elsewhere || videoField ) && ! uploading ? el( 'div', { className: 'cueflag-playlist-row', style: { display: 'flex', alignItems: 'center', gap: '12px', padding: '8px', border: '1px solid rgb(0 0 0 / 0.15)', borderRadius: '4px', fontFamily: 'sans-serif', fontSize: '13px' } },
						el( 'div', { style: { flex: 'none', inlineSize: '96px', aspectRatio: '16 / 9', borderRadius: '2px', background: '#1e1e1e center / cover no-repeat', backgroundImage: rowImage ? 'url("' + rowImage.replace( /["\\\n]/g, encodeURIComponent ) + '")' : undefined } } ),
						el( 'div', { style: { minInlineSize: 0, overflowWrap: 'anywhere' } },
							el( 'strong', null, a.title.trim() || ( atEmbed && atEmbed.title ) || ( atBunny && atBunny.title ) || __( 'No title', 'cueflag' ) ),
							el( 'div', { style: { opacity: 0.75 } }, videoField ? __( 'The video in the post’s custom field', 'cueflag' ) : summary( id || elsewhere.name, a.chapters ) ) )
					) : el( Fragment, null,
					notice && notice.id === lookupKey && el( Notice, {
						status: 'warning', isDismissible: true, onRemove: () => setNotice( null ),
					}, helpers.lookupNotice( notice.kind, i18n ) ),
					bunnyWarning && el( Notice, { status: 'failed' === atBunny.status ? 'error' : 'warning', isDismissible: false }, bunnyWarning ),
					el( Placeholder, { icon: 'video-alt3', label: __( 'Cueflag Player', 'cueflag' ), instructions },
						id
							? ( thumb
								? el( 'img', { src: thumb, alt: '', style: { maxWidth: '100%', aspectRatio: '16 / 9', objectFit: 'cover' } } )
								: signed ? el( 'div', {
									className: 'cueflag-player-signed-preview',
									style: { display: 'grid', placeItems: 'center', width: '100%', maxWidth: '640px', aspectRatio: '16 / 9', background: '#1e1e1e', color: '#fff', textAlign: 'center', padding: '16px', boxSizing: 'border-box' },
								}, __( 'Signed playback: no preview in the editor.', 'cueflag' ) ) : null )
							: elsewhere ? el( SourcePreview, { source: elsewhere, poster: a.poster || ( atEmbed && atEmbed.thumbnail ) } )
							: ( uploading || videoField ? null : el( Fragment, null,
								el( IdForm, { value: a.playbackId, onSubmit: ( v ) => set( { playbackId: v } ) } ),
								browseButton( () => setBrowsing( true ) ),
								videoFileButton( chooseFile ),
								inElement && canFields && postFieldsButton( a, set ) ) ),
						// A fixed second child, so it stays mounted while an upload is followed after the block gets its ID.
						canUpload ? el( VideoUpload, { a, set: setAttributes, blank: ! videoField && ! String( a.playbackId ).trim(), onBusy: setUploading } ) : null
					) )
				)
			);
		},
		save: () => null,
	} );
} )( window.wp, window.cueflagBlockHelpers );
