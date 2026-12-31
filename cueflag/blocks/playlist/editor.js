/**
 * cueflag/playlist in the editor: Cueflag players, one under the other. Plain JS against the wp
 * globals (no build step). The front end is render.php, so only the players in it are saved.
 */
( function ( wp, helpers ) {
	const { registerBlockType, createBlock } = wp.blocks;
	const { createElement: el, Fragment } = wp.element;
	const { InspectorControls, InnerBlocks, useBlockProps, useInnerBlocksProps } = wp.blockEditor;
	const { PanelBody, TextControl, ToggleControl } = wp.components;
	const { useSelect } = wp.data;
	const { __, _n, sprintf } = wp.i18n;
	const PLAYER = 'cueflag/player';
	const PRESTO = 'presto-player/playlist';
	const { prestoItem } = window.cueflagEditorParts || {};
	const player = ( attributes ) => createBlock( PLAYER, attributes );

	const fromPresto = ( attributes, inner ) => prestoItem ? helpers.fromPrestoPlaylist( attributes, inner, prestoItem ) : null;

	registerBlockType( 'cueflag/playlist', {
		transforms: {
			from: [
				{ // one player or several: an author's way to start a playlist from what is there
					type: 'block', isMultiBlock: true, blocks: [ PLAYER ],
					transform: ( list ) => createBlock( 'cueflag/playlist', {}, list.map( player ) ),
				},
				{
					type: 'block', blocks: [ PRESTO ],
					isMatch: ( attributes, block ) => !! fromPresto( attributes, block && block.innerBlocks ),
					transform: ( attributes, inner ) => {
						const list = fromPresto( attributes, inner );
						return createBlock( 'cueflag/playlist', list.attributes, list.players.map( player ) );
					},
				},
			],
			to: [ {
				type: 'block', blocks: [ PLAYER ],
				isMatch: ( attributes, block ) => !! ( block && block.innerBlocks && block.innerBlocks.length ),
				transform: ( attributes, inner ) => inner.map( ( b ) => player( b.attributes ) ),
			} ],
		},
		edit( { attributes: a, setAttributes, clientId } ) {
			const count = useSelect( ( select ) => select( 'core/block-editor' ).getBlockCount( clientId ), [ clientId ] );
			const props = useBlockProps( { style: { border: '1px solid rgb(0 0 0 / 0.2)', borderRadius: '4px', padding: '12px' } } );
			const inner = useInnerBlocksProps( {}, {
				allowedBlocks: [ PLAYER ],
				template: [ [ PLAYER ] ],
				defaultBlock: { name: PLAYER },
				directInsert: true, // "+" adds a video, with nothing to choose first
				renderAppender: InnerBlocks.ButtonBlockAppender,
			} );
			return el( Fragment, null,
				el( InspectorControls, null,
					el( PanelBody, { title: __( 'Playlist', 'cueflag' ) },
						el( TextControl, {
							__nextHasNoMarginBottom: true, __next40pxDefaultSize: true,
							label: __( 'Title', 'cueflag' ),
							help: __( 'Above the list. Blank = “Playlist”.', 'cueflag' ),
							value: a.title, onChange: ( title ) => setAttributes( { title } ),
						} ),
						el( ToggleControl, {
							__nextHasNoMarginBottom: true,
							label: __( 'Play the next video when one ends', 'cueflag' ),
							checked: ! /^(0|off|no|false)$/i.test( String( a.next ).trim() ),
							onChange: ( on ) => setAttributes( { next: on ? '' : 'off' } ),
						} )
					)
				),
				el( 'div', props,
					el( 'p', { style: { margin: '0 0 12px', fontFamily: 'sans-serif', fontSize: '13px' } },
						el( 'strong', null, String( a.title ).trim() || __( 'Playlist', 'cueflag' ) ), ' · ',
						/* translators: %d: how many videos are in the playlist */
						sprintf( _n( '%d video', '%d videos', count, 'cueflag' ), count ) ),
					el( 'div', inner )
				)
			);
		},
		save: () => el( InnerBlocks.Content ),
	} );

	// A Presto playlist names its videos by their media hub items: loaded here, so that its Transform menu can offer Cueflag's.
	if ( prestoItem && wp.hooks && wp.compose ) {
		const Loader = ( { ids } ) => {
			useSelect( ( select ) => {
				ids.forEach( ( id ) => select( 'core' ).getEntityRecord( 'postType', 'pp_video_block', id ) );
			}, [ ids.join() ] );
			return null;
		};
		const ofItem = ( { clientId } ) => {
			const ids = useSelect( ( select ) => helpers.prestoPlaylistItems( ( select( 'core/block-editor' ).getBlock( clientId ) || {} ).innerBlocks ).map( ( item ) => item.id ).join(), [ clientId ] );
			return ids ? el( Loader, { ids: ids.split( ',' ).map( Number ) } ) : null;
		};
		wp.hooks.addFilter( 'editor.BlockEdit', 'cueflag/presto-playlist', wp.compose.createHigherOrderComponent( ( BlockEdit ) => ( props ) =>
			PRESTO === props.name ? el( Fragment, null, el( BlockEdit, props ), el( ofItem, { clientId: props.clientId } ) ) : el( BlockEdit, props ), 'withCueflagPrestoPlaylist' ) );
	}
} )( window.wp, window.cueflagBlockHelpers );
