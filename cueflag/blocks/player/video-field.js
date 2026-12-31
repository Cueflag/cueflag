/**
 * ACF's "Cueflag video" field in the block editor (Integrations\AcfVideoField): upload a video,
 * pick one from the library (Mux's or Bunny's), or type an ID or a link. Plain JS against the wp and acf globals. The dialogs are the
 * player block's own (editor.js); what they set is kept as "<ID>", "<ID> signed" or the link in the text input
 * the server printed, which is hidden here and is what ACF saves. Without this script (or without
 * editor.js's parts) that input is the field.
 */
( function ( wp, acf, helpers, parts ) {
	if ( ! acf || ! acf.Field || ! helpers || ! parts || ! wp.element.createRoot ) {
		return;
	}
	const { createElement: el, Fragment, useState, useEffect, useRef } = wp.element;
	const { Button, Notice, TextControl } = wp.components;
	const { __, _n, sprintf } = wp.i18n;
	const i18n = { __, _n, sprintf };
	const { LibraryBrowser, VideoUpload, useBunnyVideo, useEmbed, browseLabel, canBrowse, canUpload, canLookup } = parts;
	const zone = ( ( window.cueflagEditor || {} ).site || {} ).bunny_zone;

	function VideoField( { initial, onChange } ) {
		const [ video, setVideo ] = useState( () => helpers.parseVideo( initial, zone ) );
		const [ info, setInfo ] = useState( null ); // { id, title, duration } from Mux, or the title from the picker
		const [ browsing, setBrowsing ] = useState( false );
		const [ busy, setBusy ] = useState( false ); // an upload is running
		// What was saved but isn't a video (typed elsewhere) is shown, to be put right; never dropped unseen.
		const [ typed, setTyped ] = useState( video.id ? '' : String( initial || '' ) );
		const [ wrong, setWrong ] = useState( !! typed );
		const [ noImage, setNoImage ] = useState( false ); // Mux has no picture of it yet (or at all)
		const now = useRef( video ); // read at once by set(), before React renders again
		const written = useRef( String( initial || '' ) ); // what the input ACF saves holds
		const box = useRef( null );
		const moveFocus = useRef( false );

		function write( value ) {
			if ( value !== written.current ) {
				written.current = value;
				onChange( value );
			}
		}

		function set( attributes ) {
			const next = helpers.nextVideo( now.current, attributes, zone );
			if ( attributes.title && next.id ) {
				setInfo( { id: next.id, title: attributes.title, duration: null } );
			}
			if ( next.id !== now.current.id || next.signed !== now.current.signed ) {
				now.current = next;
				setVideo( next );
			}
			write( helpers.formatVideo( next ) );
			setTyped( '' );
			setWrong( false );
		}

		const elsewhere = helpers.videoSource( video.id, zone ); // null: on Mux, or no video
		const atBunny = useBunnyVideo( video.id, busy );
		const atEmbed = useEmbed( elsewhere );
		const bunnyWarning = atBunny ? helpers.bunnyProblem( atBunny, i18n ) : '';

		// What Mux calls the video, so the author can tell which one it is; and whether a new one is signed.
		const opened = useRef( video.id ); // the saved video isn't changed by only opening the post
		useEffect( () => {
			if ( video.id !== opened.current ) {
				opened.current = null;
			}
			if ( ! video.id || elsewhere || ! canLookup ) {
				return undefined;
			}
			let current = true;
			wp.apiFetch( { path: helpers.playbackPath( video.id ) } ).then( ( answer ) => {
				if ( ! current || ! answer || 'object' !== typeof answer ) {
					return;
				}
				setInfo( ( old ) => ( {
					id: video.id,
					title: answer.title || ( old && old.id === video.id ? old.title : '' ),
					duration: answer.duration,
				} ) );
				const found = helpers.lookupResult( answer, now.current.signed );
				if ( found && null === opened.current ) {
					set( found.attributes );
				}
			} ).catch( () => {} ); // the video still plays; it only has no name here
			return () => {
				current = false;
			};
		}, [ video.id ] );

		// The control that was used is gone once a video is chosen or removed: focus stays in the field.
		useEffect( () => {
			if ( moveFocus.current && box.current ) {
				moveFocus.current = false;
				box.current.focus();
			}
		}, [ video.id ] );

		// A video just uploaded has no picture until Mux is done with it: ask again when the upload ends.
		useEffect( () => setNoImage( false ), [ video.id, busy ] );

		function useTyped() {
			const { id, signed } = helpers.parseVideo( typed, zone );
			if ( id ) {
				moveFocus.current = true;
				set( { playbackId: id, signed: signed ? 'on' : '' } );
			} else {
				setWrong( true );
			}
		}

		const thumb = elsewhere ? ( atEmbed && atEmbed.thumbnail ) || elsewhere.thumbnail : helpers.previewImage( '', video.id, video.signed );
		const known = info && info.id === video.id ? info : {};
		const details = atBunny ? helpers.bunnyFacts( atBunny, i18n ).join( ' · ' ) : [ known.duration ? helpers.formatDuration( known.duration, i18n ) : '', video.signed ? __( 'Signed', 'cueflag' ) : '' ].filter( Boolean ).join( ' · ' );
		const row = { display: 'flex', gap: '8px', flexWrap: 'wrap', alignItems: 'flex-end' };

		return el( 'div', { ref: box, tabIndex: -1, style: { display: 'grid', gap: '12px', outline: 'none' } },
			video.id ? el( 'div', { style: { display: 'flex', gap: '16px', alignItems: 'center', flexWrap: 'wrap' } },
				noImage || ( elsewhere && ! thumb ) ? null : thumb
					? el( 'img', { key: String( busy ), src: thumb, alt: '', width: 192, height: 108, onError: () => setNoImage( true ), style: { objectFit: 'cover', background: '#f0f0f0' } } )
					: el( 'div', { style: { display: 'grid', placeItems: 'center', width: '192px', height: '108px', padding: '8px', boxSizing: 'border-box', background: '#1e1e1e', color: '#fff', textAlign: 'center' } }, __( 'Signed playback: no preview in the editor.', 'cueflag' ) ),
				el( 'div', { style: { display: 'grid', gap: '4px', justifyItems: 'start', minWidth: 0 } },
					el( 'strong', null, elsewhere ? ( 'bunny' === elsewhere.provider ? ( ( atBunny || known ).title || __( 'Bunny Stream video', 'cueflag' ) ) : ( atEmbed && atEmbed.title ) || elsewhere.name ) : ( known.title || __( 'Mux video', 'cueflag' ) ) ),
					details && el( 'span', null, details ),
					bunnyWarning && el( 'span', { role: 'status', style: { color: '#8a2424' } }, bunnyWarning ),
					el( 'code', { style: { overflowWrap: 'anywhere' } }, video.id ),
					! busy && el( Button, { variant: 'secondary', isDestructive: true, __next40pxDefaultSize: true, onClick: () => {
						moveFocus.current = true;
						set( { playbackId: '' } );
					} }, __( 'Remove video', 'cueflag' ) )
				)
			) : null,
			// A fixed second child: it stays mounted while an upload is followed after the field gets its ID.
			el( 'div', { style: row },
				canUpload ? el( VideoUpload, { a: { playbackId: video.id, title: '', signed: video.signed ? 'on' : '' }, set, blank: ! video.id, onBusy: setBusy } ) : null,
				canBrowse && ! video.id && ! busy ? el( Button, { variant: 'secondary', __next40pxDefaultSize: true, onClick: () => setBrowsing( true ) }, browseLabel ) : null
			),
			! video.id && ! busy ? el( Fragment, null,
				el( 'div', { style: row },
					el( 'div', { style: { flex: '1 1 280px' } }, el( TextControl, {
						__nextHasNoMarginBottom: true, __next40pxDefaultSize: true,
						label: canUpload || canBrowse ? __( 'Or a Mux playback ID or video link', 'cueflag' ) : __( 'Mux playback ID or video link', 'cueflag' ),
						value: typed,
						onChange: ( v ) => {
							setTyped( v );
							setWrong( false );
							write( v.trim() ); // saved as typed, even without "Use this video"; the server checks it
						},
						onKeyDown: ( event ) => {
							if ( 'Enter' === event.key ) {
								event.preventDefault(); // the box sits in WordPress's own form
								useTyped();
							}
						},
					} ) ),
					el( Button, { variant: 'secondary', __next40pxDefaultSize: true, disabled: ! typed.trim(), accessibleWhenDisabled: true, onClick: useTyped }, __( 'Use this video', 'cueflag' ) )
				),
				wrong && el( Notice, { status: 'error', isDismissible: false }, helpers.isBunnyEmbed( typed )
					? __( 'This Bunny link doesn’t say which pull zone the video is in. An administrator can add the zone under Settings → Cueflag → Other sources, or paste the video’s HLS playlist URL here instead.', 'cueflag' )
					: __( 'That isn’t a Mux playback ID or a link to a video Cueflag can play: a Bunny Stream, YouTube, or Vimeo link, or an https link to an .mp4, .m4v, .mov, .webm, or .m3u8 file.', 'cueflag' ) )
			) : null,
			browsing && el( LibraryBrowser, {
				attributes: { title: '' },
				onChoose: ( attributes ) => {
					moveFocus.current = true;
					set( attributes );
					setBrowsing( false );
				},
				onClose: () => setBrowsing( false ),
			} )
		);
	}

	acf.registerFieldType( acf.Field.extend( {
		type: 'cueflag_video',
		events: { removeField: 'onRemove' },
		$control() {
			return this.$( '.cueflag-video-field' );
		},
		$input() {
			return this.$( '.cueflag-video-field > .acf-input-wrap input' );
		},
		initialize() {
			const input = this.$input()[ 0 ];
			const place = this.$( '.cueflag-video-ui' )[ 0 ];
			if ( ! input || ! place ) {
				return;
			}
			place.textContent = ''; // a duplicated repeater row brings a copy of the other row's controls
			input.parentNode.hidden = true;
			this.cueflagRoot = wp.element.createRoot( place );
			this.cueflagRoot.render( el( VideoField, {
				initial: input.value,
				onChange: ( value ) => {
					input.value = value;
					input.dispatchEvent( new Event( 'change', { bubbles: true } ) ); // how ACF, and so the Save button, hears of it
				},
			} ) );
		},
		onRemove() {
			if ( this.cueflagRoot ) {
				this.cueflagRoot.unmount();
				this.cueflagRoot = null;
			}
		},
	} ) );
} )( window.wp, window.acf, window.cueflagBlockHelpers, window.cueflagEditorParts );
