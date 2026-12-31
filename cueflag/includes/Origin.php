<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * Whose content a player is written in, and which post a query block is showing.
 *
 * Two players with the same attributes aren't equal: one in a Kadence element was put there by
 * someone who manages the site, one in a post by that post's author. Fields and typed file IDs are
 * read with the rights of whoever wrote the content, so this names every post that content comes
 * from: the post whose content is running, and any synced pattern, Kadence query or query card inside it.
 *
 * It fails closed. Only a widget area, a Kadence element and a block theme's template count as the
 * site's own. Content rendered any other way is of unknown origin, 0, and reads nothing: by a plugin's
 * own do_blocks(), a REST route, a filter without our markers, or by another plugin's shortcode or
 * block that brings in content of its own (a video or a form kept in a post), wherever that one sits.
 *
 * That is where a block is. A shortcode runs later, among text blocks have printed, so it says itself
 * where it was written: Stamp.
 */
final class Origin {
	/** Blocks that render their inner blocks once per post of a query: WordPress's, Kadence's and WooCommerce's. */
	private const ITEMS = array( 'core/post-template', 'kadence/query-card', 'woocommerce/product-template' );
	/** Blocks that render another post's content, and the attribute naming it. */
	private const EMBEDS = array( 'core/block' => 'ref', 'kadence/query' => 'id', 'kadence/query-card' => 'id' );
	/**
	 * Blocks that print other people's text: visitors' comments and names (a reply link and a picture name them
	 * too), what they search for (breadcrumbs say it), a member's own name on the comment form, other posts'
	 * titles (a link or a picture may name the post), text, terms and authors, terms' names (a Contributor may
	 * add a tag), another site's feed.
	 */
	private const OTHERS = array(
		'core/latest-comments', 'core/comment-content', 'core/comment-author-name', 'core/comment-reply-link', 'core/avatar',
		'core/post-comments', 'core/post-comments-form', 'core/comments-title', 'core/search', 'core/query-title', 'core/breadcrumbs',
		'core/latest-posts', 'core/post-title', 'core/post-excerpt', 'core/post-navigation-link',
		'core/post-comments-link', 'core/post-featured-image', 'core/read-more',
		'core/post-author', 'core/post-author-name', 'core/post-author-biography', 'core/rss',
		'core/post-content', 'core/footnotes', 'core/page-list', 'core/post-terms', 'core/tag-cloud', 'core/categories',
		'core/term-name', 'core/term-description',
		'kadence/posts', 'kadence/postgrid', 'kadence/portfoliogrid',
	);
	/** The old widgets that do, which core/legacy-widget holds; any other may print a shortcode on purpose. */
	private const OTHERS_WIDGETS = array( 'recent-comments', 'recent-posts', 'rss', 'search', 'tag_cloud', 'categories', 'pages' );
	/** WordPress's filters on a comment: a site may run shortcodes in them. */
	private const COMMENT_FILTERS = array( 'comment_text', 'get_comment_text', 'comment_excerpt', 'get_comment_excerpt', 'comment_author', 'get_comment_author' );
	/** Blocks that render a part of the theme, which only people who manage the site write. */
	private const THEME = array( 'core/template-part', 'core/pattern' );

	/**
	 * Every block rendering now, outermost first, and after one of EMBEDS its content's post: [ block name,
	 * 0 for one of unknown origin or the post embedded, the parsed block, or null for what EMBEDS and THEME
	 * hold, which is accounted for; true for that post, which embed() ends and leave() doesn't ].
	 *
	 * @var list<array{0: string, 1: list<int>, 2: ?array, 3?: bool}>
	 */
	private static array $stack = array();
	/**
	 * Requests to a REST route that renders a post's content once per post of a query, outside any content
	 * filter (Integrations\Kadence), innermost last: [ the request, those posts, marks() ].
	 *
	 * @var list<array{0: \WeakReference, 1: list<int>, 2: array{0: int, 1: int, 2: int}}>
	 */
	private static array $routes = array();
	/** Counts passes and routes as they begin, so the later is known. */
	private static int $began = 0;

	/** Test hook: a new request. */
	public static function reset(): void {
		self::$stack  = array();
		self::$routes = array();
	}

	/** init, from Block::register_slots() */
	public static function register(): void {
		add_filter( 'render_block_data', array( self::class, 'enter' ), PHP_INT_MAX, 3 );
		add_filter( 'render_block', array( self::class, 'leave' ), PHP_INT_MIN, 3 );
		// First: what a plugin adds to an embed here is the site's own. Not embed_handler_html, which is all code on
		// this site: WordPress's own makes a [video] of a link to a file there.
		add_filter( 'embed_oembed_html', array( self::class, 'embedded' ), PHP_INT_MIN );
		add_filter( 'block_bindings_source_value', array( self::class, 'bound' ), PHP_INT_MIN, 5 );
		add_action( 'init', array( self::class, 'wrap_embeds' ), PHP_INT_MAX );
	}

	/**
	 * init, last: marks EMBEDS' own render callbacks. Not a filter: a block that renders its inner blocks
	 * itself (a Navigation, a Widget Group) runs none before them.
	 */
	public static function wrap_embeds(): void {
		foreach ( self::EMBEDS as $name => $attribute ) {
			$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
			if ( $type && is_callable( $type->render_callback ) ) {
				$render                = $type->render_callback;
				$type->render_callback = static function ( $attributes = array(), ...$rest ) use ( $name, $attribute, $render ) {
					$id = is_array( $attributes ) ? $attributes[ $attribute ] ?? 0 : 0;
					return self::embed( $name, is_scalar( $id ) ? (int) $id : 0, static fn() => $render( $attributes, ...$rest ) );
				};
			}
		}
	}

	/** Runs $render, which renders post $id's content for a block of EMBEDS. */
	public static function embed( string $name, int $id, \Closure $render ): mixed {
		$at            = count( self::$stack );
		self::$stack[] = array( $name, array( $id ), null, true );
		try {
			return $render();
		} finally {
			array_splice( self::$stack, $at );
		}
	}

	/**
	 * render_block_data, last: a block is about to render (none that pre_render_block answered for).
	 *
	 * A query block runs a WP_Query of its own, which in_the_loop() can't see, so in a template
	 * Context::post_id() would answer with the page, or nothing. Block context doesn't say either:
	 * WordPress gives every block a `postId` (in a sidebar, whichever post the main query holds), and
	 * `queryId` doesn't reach the blocks in a Query Loop's items.
	 *
	 * @param mixed $block  the parsed block
	 * @param mixed $source as it was before this filter
	 * @param mixed $parent the block it is written in, null for one do_blocks() or render_block() was given
	 * @return mixed $block
	 */
	public static function enter( $block, $source = null, $parent = null ) {
		if ( ! is_array( $block ) ) {
			return $block;
		}
		$name    = (string) ( $block['blockName'] ?? '' ); // '' for text outside any block
		$foreign = null === $parent && self::from_block( 'cueflag/player' );
		$top     = null === $parent || isset( self::$stack[ count( self::$stack ) - 1 ][3] );
		$entry   = array( $name, $foreign ? array( 0 ) : array(), null );

		self::$stack[] = $entry;
		$block         = Stamp::add_to_block( $block, self::posts( '[cueflag' ), $top );
		array_pop( self::$stack );
		if ( '' !== $name ) {
			$entry[2]      = in_array( $name, self::THEME, true ) ? null : $block;
			self::$stack[] = $entry;
		}
		return $block;
	}

	/**
	 * embed_oembed_html, first: what another site answered for a link, its page's title or a post's text, say.
	 * WordPress puts it in the content before the blocks, and before any mark of ours, so it would pass for the
	 * author's own: a shortcode in it for theirs, and an unclosed one for the start of theirs (leave()).
	 */
	public static function embedded( mixed $html ): mixed {
		return is_string( $html ) ? self::plain( $html ) : $html;
	}

	/**
	 * block_bindings_source_value (WordPress 6.7): text a block takes from elsewhere. A term's name, or in a
	 * query's item a field of that post, is someone else's; that text only, not the block's, which may hold a
	 * gate of the author's own. An attribute can't open a shortcode in the text.
	 */
	public static function bound( mixed $value, mixed $source = '', mixed $args = array(), mixed $block = null, mixed $attribute = '' ): mixed {
		return is_string( $value ) && Block::in_pass() && in_array( $attribute, array( 'content', 'text', 'caption', 'label' ), true )
			&& ( 'core/term-data' === $source || ( 'core/pattern-overrides' !== $source && self::in_item() ) ) ? self::plain( $value ) : $value;
	}

	/**
	 * $html with its brackets as text. Not in a script, which a comment form may have: there it would be another
	 * program. Nor a player's slot. &#091; and not &#91;, which do_shortcode() makes a bracket again when it is
	 * done (unescape_invalid_shortcodes()): [embed] runs in one of its own, before the content's.
	 */
	private static function plain( string $html ): string {
		return preg_replace( '#<(script|style)\b[^<]*+(?:<(?!/\1\s*>)[^<]*+)*+</\1\s*>(*SKIP)(*FAIL)|\[(?!' . Block::SLOT . ' id="[0-9a-f]{32}"\])#i', '&#091;', $html ) ?? str_replace( '[', '&#091;', $html );
	}

	/** @param array<mixed> $attrs the block's */
	private static function prints_others( string $name, array $attrs ): bool {
		if ( 'core/image' === $name ) { // a dynamic gallery's, which it makes with the caption the picture has in the library
			$in = end( self::$stack );
			return $in && 'core/gallery' === $in[0] && ! empty( $in[2]['attrs']['dynamicContent'] );
		}
		// Kadence's, in a query's item: that post's title, terms and so on. Not a custom field, which may hold shortcodes on purpose.
		if ( 'kadence/dynamiclist' === $name ) {
			return 'tax' === ( $attrs['type'] ?? 'tax' ) && self::in_item();
		}
		if ( 'kadence/dynamichtml' === $name ) {
			return is_string( $attrs['field'] ?? null ) && ! str_contains( $attrs['field'], 'custom_field' ) && empty( $attrs['useRepeaterContext'] ) && self::in_item();
		}
		if ( 'core/comments' === $name ) { // in its old form it prints the theme's comments itself; the new one, only blocks that are asked about here
			return ! empty( $attrs['legacy'] );
		}
		if ( 'core/legacy-widget' === $name ) { // its kind, or in a widget area its ID: "recent-comments-2"
			$kind = $attrs['id'] ?? $attrs['idBase'] ?? '';
			return is_string( $kind ) && in_array( preg_replace( '/-\d+$/D', '', $kind ), self::OTHERS_WIDGETS, true );
		}
		return in_array( $name, self::OTHERS, true );
	}

	/**
	 * render_block, first: that block is done.
	 *
	 * While content is filtered, the brackets in what OTHERS print become text. WordPress would run them as
	 * shortcodes with the content's own, and an unclosed "[gallery" in a comment takes in the opener of a
	 * membership gate further down, so what the gate holds, a signed player say, shows to everyone. (Whole
	 * posts in a Latest Posts block have had their shortcodes run by now; a player's slot stays.)
	 *
	 * @param mixed $html
	 * @param mixed $block the parsed block
	 * @return mixed $html
	 */
	public static function leave( $html, $block = null ) {
		$block = is_array( $block ) ? $block : array();
		$name  = (string) ( $block['blockName'] ?? '' );
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		if ( is_string( $html ) && Block::in_pass() && self::prints_others( $name, $attrs ) ) {
			$html = self::plain( $html );
		}
		// The one with these attributes: a block rendered by its parent directly never entered, and mustn't end
		// another of its name. Failing that (a block that changed its own), one of its name that says nothing.
		// Never one outside an embed that is running: WordPress says a synced pattern is done when its blocks
		// are, and again when it is.
		foreach ( array( true, false ) as $same ) {
			for ( $i = count( self::$stack ) - 1; $i >= 0 && ! isset( self::$stack[ $i ][3] ); $i-- ) {
				[ $running, $posts, $was ] = self::$stack[ $i ];
				if ( $running === $name && ( $same ? null === $was || ( $was['attrs'] ?? array() ) === ( $block['attrs'] ?? array() ) : ! $posts ) ) {
					array_splice( self::$stack, $i ); // with any a caught throw left open inside it
					return $html;
				}
			}
		}
		return $html;
	}

	/** This request starts rendering that post's content (0: unknown) for each post of a query. */
	public static function enter_route( object $request, int $post_id ): void {
		self::$routes[] = array( \WeakReference::create( $request ), array( $post_id ), self::marks() );
	}

	public static function leave_route( object $request ): void {
		foreach ( self::$routes as $i => $route ) {
			if ( $route[0]->get() === $request ) {
				array_splice( self::$routes, $i );
				return;
			}
		}
	}

	/** The innermost route rendering; one that threw is over once its request is gone. */
	private static function route(): ?array {
		self::$routes = array_values( array_filter( self::$routes, static fn( $r ) => null !== $r[0]->get() ) );
		return self::$routes ? self::$routes[ count( self::$routes ) - 1 ] : null;
	}

	/** @return array{0: int, 1: int, 2: int} how many shortcodes and blocks are running, and a number that only grows */
	public static function marks(): array {
		return array( Context::depth(), count( self::$stack ), ++self::$began );
	}

	/** Whether a shortcode or a block is running, other than WordPress's block for a post's content. */
	public static function inside_another(): bool {
		$at = count( self::$stack ) - 1;
		return $at >= 0 ? 'core/post-content' !== self::$stack[ $at ][0] : Context::depth() > 0;
	}

	/**
	 * Where the content being rendered began: [ its posts, marks() then ].
	 * A route may run inside a content filter (Kadence's query asks its own route for its first page).
	 */
	private static function base(): array {
		$pass  = Block::sources();
		$route = self::route();
		if ( $route && ( ! $pass || $route[2][2] > $pass[1][2] ) ) {
			return array( array_merge( $pass[0] ?? array(), $route[1] ), $route[2] );
		}
		return $pass ?? array( self::block_template() ? array() : array( 0 ), array( 0, 0, 0 ) );
	}

	/**
	 * Whether what renders now was brought in by the block that is running: one that began in this content,
	 * doesn't hold it as written, and isn't known to render a named post's or the theme's.
	 */
	private static function from_block( string $written ): bool {
		$at = count( self::$stack ) - 1;
		return $at >= 0 && $at >= self::base()[1][1] && null !== self::$stack[ $at ][2] && ! self::holds( self::$stack[ $at ][2], $written );
	}

	/** Whether a block named $written, or text with it, is written in this block. */
	private static function holds( array $block, string $written ): bool {
		if ( $written === ( $block['blockName'] ?? '' ) || str_contains( (string) ( $block['innerHTML'] ?? '' ), $written ) ) {
			return true;
		}
		foreach ( (array) ( $block['innerBlocks'] ?? array() ) as $inner ) {
			if ( is_array( $inner ) && self::holds( $inner, $written ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The posts whose content is being rendered; every one's author must be allowed what a player
	 * asks for. Empty: the site's own template, a widget or an element. 0 in it: unknown.
	 *
	 * @param string $written how what asks is written: 'wp:cueflag/player', or '[cueflag' for a block's text.
	 *                        '' for PHP code, which is written nowhere: a shortcode's callback may be it
	 * @return list<int>
	 */
	public static function posts( string $written = '' ): array {
		[ $posts, $began ] = self::base();
		if ( '' !== $written && Context::from_shortcode( $began[0], $written ) ) {
			$posts[] = 0;
		}
		return array_values( array_unique( array_merge( $posts, ...array_column( self::$stack, 1 ) ) ) );
	}

	/**
	 * The posts a running shortcode is written in; unknown for one that wasn't stamped, so didn't come from there.
	 *
	 * @return list<int>
	 */
	public static function of_shortcode( mixed $atts, string $tag ): array {
		$stamped = Stamp::origin( $atts, $tag );
		if ( null !== $stamped ) {
			return $stamped;
		}
		// A block theme's template, and its parts, run their shortcodes first, before any block prints a thing.
		$running = end( self::$stack );
		$theme   = null === Block::sources() && ! self::route() && self::block_template() && ( ! $running || in_array( $running[0], self::THEME, true ) );
		return $theme && ! Context::from_shortcode( 0, '[cueflag' ) ? array() : array( 0 );
	}

	/**
	 * Whether a block theme's template is rendering, by itself: template-canvas.php calls do_blocks() on it
	 * before wp_head with no hook running. Anything that renders in an action or a filter isn't it.
	 */
	private static function block_template(): bool {
		return '' !== (string) ( $GLOBALS['_wp_current_template_content'] ?? '' )
			&& false === current_filter() && 0 === did_action( 'wp_head' ) && wp_is_block_theme();
	}

	/**
	 * A block's or shortcode's arguments, bound to where it is written: `origin` (posts(), for its
	 * fields), and in a query's item `post_id`, the item's post. Bound now: a block's player may render
	 * later, in the shortcode pass, when the query has moved on.
	 *
	 * The player's reference checks a typed media ID against the author of the post it is for, who may be
	 * able to read more than whoever wrote the player: in a query's item, in a synced pattern, or in text a
	 * block or shortcode brought in (a visitor's comment). So everyone who may have written it must be
	 * able to read the file, or it is left out.
	 *
	 * While content or a block theme's template renders, `signed_by` says likewise who must be allowed signed
	 * videos, and what printed it (Access::source_allows()). Not outside them: there it is a theme's or a
	 * plugin's own PHP that asks.
	 *
	 * @param list<string> $files  the arguments that name a file
	 * @param list<int>    $origin the posts it is written in
	 */
	public static function bind( array $args, array $files, array $origin ): array {
		$item = self::in_item();
		if ( $item ) {
			$args['post_id'] = (int) get_the_ID();
		}
		if ( ! empty( $args['fields'] ) ) {
			$args['origin'] = $origin;
		}
		$content = null !== self::route() || null !== Block::sources() || self::block_template() || self::in_comment();
		if ( $content ) {
			$args['signed_by'] = array( $origin, self::printed_by() );
		}
		if ( ! $item && ! ( $content && $origin && array_diff( $origin, array( (int) get_the_ID() ) ) ) ) {
			return $args; // its own post's: Resource::owner() is the content's author
		}
		foreach ( $files as $name ) {
			$file = Sources::normalize( $args[ $name ] ?? '' );
			if ( null === $file || ! str_starts_with( $file, 'a:' ) ) {
				continue;
			}
			foreach ( $origin as $post ) {
				if ( ! Sources::attachment_readable( (int) substr( $file, 2 ), self::author( $post ) ) ) {
					$args[ $name ] = '';
				}
			}
		}
		return $args;
	}

	/** Whether what renders is an item of a query. */
	private static function in_item(): bool {
		return null !== self::route() || array_filter( self::$stack, static fn( $s ) => in_array( $s[0], self::ITEMS, true ) );
	}

	/** Whether a comment is being shown, outside a post's content: a filter there may run shortcodes in it. */
	private static function in_comment(): bool {
		return (bool) array_intersect( self::COMMENT_FILTERS, (array) ( $GLOBALS['wp_current_filter'] ?? array() ) );
	}

	/**
	 * What prints a player now, for cueflag_signed_source_allowed: the shortcode or else the block running
	 * around it, or 'php' for a plugin's code in the content's filters, before its blocks. '' for the content's
	 * own shortcode pass, whose text may be anyone's.
	 */
	private static function printed_by(): string {
		$tag = Context::outer();
		$at  = count( self::$stack ) - 1;
		return '' !== $tag ? $tag : ( $at >= 0 ? self::$stack[ $at ][0] : ( Block::before_blocks() && ! self::in_comment() ? 'php' : '' ) );
	}

	/**
	 * Whether the content's authors may read this post's fields: its own post, or one they can edit.
	 *
	 * @param list<int> $origin
	 */
	public static function may_read_fields( array $origin, int $post_id ): bool {
		foreach ( $origin as $post ) {
			$author = self::author( $post );
			if ( $post !== $post_id && ( null === $author || ! user_can( $author, 'edit_post', $post_id ) ) ) {
				return false;
			}
		}
		return true;
	}

	private static function author( int $post ): ?int {
		$author = $post > 0 ? (int) get_post_field( 'post_author', $post ) : 0;
		return $author > 0 ? $author : null;
	}
}
