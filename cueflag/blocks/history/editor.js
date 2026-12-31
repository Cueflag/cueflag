/**
 * cueflag/history in the editor: a picture of what a member sees. Plain JS against the wp globals
 * (no build step). The front end is render.php (Progress\Choice), so nothing is saved here.
 */
( function ( wp ) {
	const { createElement: el } = wp.element;
	const { useBlockProps } = wp.blockEditor;
	const { __ } = wp.i18n;

	wp.blocks.registerBlockType( 'cueflag/history', {
		edit: () => el( 'div', useBlockProps(),
			el( 'p', null, el( 'strong', null, __( 'Your watch history is on.', 'cueflag' ) ) ),
			el( 'p', null, el( 'span', { className: 'wp-element-button', 'aria-hidden': true }, __( 'Turn watch history off', 'cueflag' ) ) ),
			el( 'p', { style: { fontSize: '13px' } }, __( 'Each signed-in member sees their own choice here. Visitors see nothing.', 'cueflag' ) )
		),
		save: () => null,
	} );
} )( window.wp );
