<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * Where a render happens: which post, and whether inside a gating shortcode (decision 34).
 *
 * The stack of running shortcodes is kept through do_shortcode_tag()'s two filters:
 *
 * - enter(), first on `pre_do_shortcode_tag`, pushes every tag about to run. First, so a filter
 *   that renders a gate's content itself and short-circuits (a bypass written that way) still
 *   renders it with the gate on the stack.
 * - settle(), last on `pre_do_shortcode_tag`, pops a tag that was short-circuited: its callback
 *   and `do_shortcode_tag` never run.
 * - leave(), last on `do_shortcode_tag`, pops it once its output is final.
 *
 * Both pops remove the tag's latest entry and everything above it. Shortcodes nest, so anything
 * still above a tag when it finishes is stale: a nested callback that threw and was caught, or a
 * tag short-circuited after settle() ran. A stale entry that nothing pops (a throw no shortcode
 * caught) stays for the rest of the request, and only ever makes renders count as gated: the safe
 * side, a shorter-lived reference and an uncached page. Nothing pops an entry early: leave() and
 * settle() pop only a tag that is on the stack, and do nothing for one that isn't.
 *
 * The stack fails open if the filters go: code that removes them (remove_all_filters(
 * 'pre_do_shortcode_tag'), a builder that runs shortcodes through its own parser) leaves it
 * empty, so renders inside a gate look ungated. Blocks render before shortcodes and would see an
 * empty stack too: Block::render() defers them to the shortcode pass for that reason.
 */
final class Context {
	/**
	 * Cueflag's own shortcodes. They hold players, chapters and timestamps, and never gate.
	 * cueflag_block_slot is where a block player renders in the shortcode pass (Block::render()).
	 * Shortcodes::timestamp_tags() (a [pptime] shim's tag, say) count as own too.
	 */
	public const OWN_TAGS = array( 'cueflag', 'cueflag_chapter', 'cueflag_transcript', 'cueflag_time', 'cueflag_playlist', 'cueflag_block_slot' );

	/**
	 * WordPress's own media shortcodes. They wrap or embed media and never gate, so a classic
	 * post with an image caption isn't taken for gated. The default list of
	 * `cueflag_transparent_shortcodes`, so a site can take any of them out.
	 */
	public const CORE_TRANSPARENT = array( 'caption', 'wp_caption', 'gallery', 'embed', 'audio', 'video', 'playlist' );

	/** @var list<string> shortcodes whose callbacks are running, outermost first */
	private static array $stack = array();
	/** @var list<string> what each of those encloses, as written */
	private static array $inner = array();

	/** init */
	public static function register(): void {
		add_filter( 'pre_do_shortcode_tag', array( self::class, 'enter' ), PHP_INT_MIN, 4 );
		add_filter( 'pre_do_shortcode_tag', array( self::class, 'settle' ), PHP_INT_MAX, 2 );
		add_filter( 'do_shortcode_tag', array( self::class, 'leave' ), PHP_INT_MAX, 2 );
	}

	/** pre_do_shortcode_tag, first. */
	public static function enter( mixed $return, mixed $tag, mixed $attr = null, mixed $m = null ): mixed {
		self::$stack[] = (string) $tag;
		self::$inner[] = is_array( $m ) && is_string( $m[5] ?? null ) ? $m[5] : '';
		return $return;
	}

	/** pre_do_shortcode_tag, last: a short-circuited tag never runs, and never reaches leave(). */
	public static function settle( mixed $return, mixed $tag ): mixed {
		if ( false !== $return ) {
			self::pop( (string) $tag );
		}
		return $return;
	}

	/** do_shortcode_tag, last. */
	public static function leave( mixed $output, mixed $tag ): mixed {
		self::pop( (string) $tag );
		return $output;
	}

	/** Removes $tag's latest entry and anything stale above it. */
	private static function pop( string $tag ): void {
		for ( $i = count( self::$stack ) - 1; $i >= 0; $i-- ) {
			if ( self::$stack[ $i ] === $tag ) {
				array_splice( self::$stack, $i );
				array_splice( self::$inner, $i );
				return;
			}
		}
	}

	/** How many shortcodes are running. */
	public static function depth(): int {
		return count( self::$stack );
	}

	/** The innermost shortcode running that isn't Cueflag's own; '' for none. */
	public static function outer(): string {
		$others = array_diff( self::$stack, self::OWN_TAGS );
		return $others ? end( $others ) : '';
	}

	/**
	 * Whether a shortcode begun after the first $from doesn't enclose $written, so what renders now came
	 * out of that shortcode (another post's content, say), not from what its author wrote inside it.
	 */
	public static function from_shortcode( int $from, string $written ): bool {
		for ( $i = $from; $i < count( self::$stack ); $i++ ) {
			if ( ! in_array( self::$stack[ $i ], self::OWN_TAGS, true ) && ! str_contains( self::$inner[ $i ], $written ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True when the render runs inside another shortcode, one that isn't Cueflag's own or listed
	 * as transparent. Membership plugins gate with enclosing shortcodes. Every running shortcode
	 * counts, the innermost too: a PHP caller (a block, a template, another plugin's shortcode
	 * callback) is called from whatever is on top, and that may be the gate. So a plugin whose own
	 * shortcode calls Render::player(), such as a [presto_player] shim, lists that shortcode as
	 * transparent. PHP callers whose gate is a block or a template pass `'gated' => true`.
	 */
	public static function gated( array $args ): bool {
		if ( ! empty( $args['gated'] ) ) {
			return true;
		}
		return array() !== array_diff( self::$stack, self::OWN_TAGS, Shortcodes::timestamp_tags(), self::transparent() );
	}

	/**
	 * The fallback where the stack can't see the gate: a block rendered outside the shortcode
	 * pass (a widget, a template, a filter that never runs shortcodes). True when the current
	 * post's raw content opens any registered shortcode that isn't Cueflag's own or transparent,
	 * wherever it sits: the render may be between a gate's halves.
	 */
	public static function content_gated(): bool {
		$post    = get_post();
		$content = $post && isset( $post->post_content ) ? (string) $post->post_content : '';
		if ( ! str_contains( $content, '[' ) ) {
			return false;
		}
		preg_match_all( '#\[([^<>&/\[\]\x00-\x20=]+)#', $content, $m ); // openers only: a name can't start with "/"
		$tags = array_filter( array_unique( $m[1] ), static fn( $t ) => shortcode_exists( $t ) );
		return array() !== array_diff( $tags, self::OWN_TAGS, Shortcodes::timestamp_tags(), self::transparent() );
	}

	/** @return list<string> */
	private static function transparent(): array {
		/**
		 * Shortcodes that only lay content out, or call Cueflag, and never gate it, e.g.
		 * jjtranscript or an accordion shortcode. Anything not listed counts as a gate: failing
		 * safe costs only a shorter-lived reference and an uncached page.
		 *
		 * @param list<string> $tags Context::CORE_TRANSPARENT: WordPress's media shortcodes
		 */
		return array_values( array_filter( (array) apply_filters( 'cueflag_transparent_shortcodes', self::CORE_TRANSPARENT ), 'is_string' ) );
	}

	/**
	 * The explicit `post_id` (PHP callers only); else, in content (the loop, `the_content`, or a
	 * REST request, which renders content outside the loop), the current post; else the singular
	 * queried post; else 0. A wrong 0 is the unsafe answer: a reference with no post skips every
	 * post check, password protection included.
	 */
	public static function post_id( array $args ): int {
		$explicit = $args['post_id'] ?? null;
		if ( ( is_int( $explicit ) || is_string( $explicit ) ) && preg_match( '/^[1-9][0-9]{0,17}$/D', (string) $explicit ) ) {
			return (int) $explicit;
		}
		$rest = function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request();
		if ( in_the_loop() || doing_filter( 'the_content' ) || $rest ) {
			$id = (int) get_the_ID();
			if ( $id > 0 ) {
				return $id;
			}
		}
		return is_singular() ? max( 0, (int) get_queried_object_id() ) : 0;
	}

	/**
	 * The scope a render belongs to, for integrations that own something WordPress doesn't (a
	 * FluentCommunity lesson): a PHP caller's `scope`, else the cueflag_render_scope filter's
	 * answer, else ''. Anything not matching Ref::SCOPE is ''. A scoped reference needs a literal
	 * true from cueflag_can_view on every request, from the integration that owns the scope.
	 *
	 * Never from an author: Shortcodes::args() and Block::args() don't pass `scope`, so content
	 * can't choose a reference's scope. Only PHP callers and the filter do.
	 */
	public static function scope( array $args ): string {
		$given    = $args['scope'] ?? null;
		$explicit = is_string( $given ) ? $given : '';
		if ( 1 === preg_match( Ref::SCOPE, $explicit ) ) {
			return $explicit;
		}
		if ( null !== $given && '' !== $given && ! self::$scope_flagged ) { // a caller meant a scope and it's malformed
			self::$scope_flagged = true; // once per request; the message never holds the value
			_doing_it_wrong( 'cueflag_player', esc_html__( 'The scope argument must look like "name:123" (lower-case letters, digits, and underscores, a colon, then a positive whole number). It was ignored.', 'cueflag' ), esc_html( CUEFLAG_VERSION ) );
		}
		/**
		 * The scope of this render, for an integration that owns it ("<name>:<positive id>", e.g.
		 * fc_lesson:12): it goes into the references the render mints, and the integration must
		 * then answer cueflag_can_view for it. Answer only while rendering something you own.
		 * Anything not matching Resource::SCOPE counts as none.
		 *
		 * @param string $scope '' (none)
		 * @param array  $args  the player's or transcript's arguments
		 */
		$scope = apply_filters( 'cueflag_render_scope', '', $args );
		return is_string( $scope ) && 1 === preg_match( Ref::SCOPE, $scope ) ? $scope : '';
	}

	/** Whether this request has flagged a malformed explicit scope. */
	private static bool $scope_flagged = false;

	/** Test hook. */
	public static function reset(): void {
		self::$scope_flagged = false;
		self::$stack = array();
		self::$inner = array();
	}
}
