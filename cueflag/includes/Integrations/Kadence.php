<?php
namespace Cueflag\Integrations;

use Cueflag\Block;
use Cueflag\Origin;
use Cueflag\Shortcodes;

defined( 'ABSPATH' ) || exit;

/**
 * Kadence Pro's elements (its page templates and hooked content): everything Cueflag does for
 * them. An element's blocks run through Kadence's own filter, `ktp_the_content` (do_blocks at 10,
 * do_shortcode at 11), not the_content. Marked as a content pass, a player block there waits for the
 * shortcodes around it as one in a post does, so a membership shortcode in Shortcode blocks around
 * it is seen as its gate (Block::render()). An unclosed [cueflag] is closed there too.
 *
 * The filter is Kadence's internal one and may change: when its two passes aren't found where
 * expected, nothing is hooked, and a block in an element renders in do_blocks, as in any template.
 */
final class Kadence {
	public const HOOK      = 'ktp_the_content';
	public const CODE_HOOK = 'ktp_code_the_content'; // the same for its "HTML/script" elements

	private const QUERY_ROUTE = '#^/wp/v2/kadence_query(?:_card)?/query$#Di';

	/**
	 * rest_request_before_callbacks: Kadence's Query loads its next page and filtered results through a
	 * route that renders the query's card itself, with no block or content filter to tell by. The card is
	 * a post, so its players are that post's content.
	 *
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request
	 * @return mixed $response
	 */
	public static function enter_route( $response, $handler = null, $request = null ) {
		if ( $request instanceof \WP_REST_Request && 1 === preg_match( self::QUERY_ROUTE, $request->get_route() ) ) {
			$id   = $request->get_param( 'ql_id' );
			$post = is_scalar( $id ) && (int) $id > 0 ? get_post( (int) $id ) : null;
			Origin::enter_route( $request, $post ? self::card( parse_blocks( (string) $post->post_content ) ) : 0 );
		}
		return $response;
	}

	/**
	 * rest_request_after_callbacks
	 *
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request
	 * @return mixed $response
	 */
	public static function leave_route( $response, $handler = null, $request = null ) {
		if ( $request instanceof \WP_REST_Request ) {
			Origin::leave_route( $request );
		}
		return $response;
	}

	/** The first query card's ID in these blocks, as Kadence finds it; 0 for none. */
	private static function card( array $blocks ): int {
		foreach ( $blocks as $block ) {
			$id = 'kadence/query-card' === ( $block['blockName'] ?? '' ) ? (int) ( $block['attrs']['id'] ?? 0 ) : self::card( $block['innerBlocks'] ?? array() );
			if ( $id > 0 ) {
				return $id;
			}
		}
		return 0;
	}

	/** init, 20: Kadence adds its filters at 9, and Block::blocks_done() must follow its do_blocks. */
	public static function boot(): void {
		add_filter( 'rest_request_before_callbacks', array( self::class, 'enter_route' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'leave_route' ), 10, 3 );
		foreach ( array( self::HOOK, self::CODE_HOOK ) as $hook ) {
			$blocks     = has_filter( $hook, 'do_blocks' );
			$shortcodes = has_filter( $hook, 'do_shortcode' );
			if ( is_int( $blocks ) && is_int( $shortcodes ) && $blocks >= 9 && $blocks <= 10 && 11 === $shortcodes ) {
				Block::add_pass( $hook );
				add_filter( $hook, array( Shortcodes::class, 'close_unclosed' ), 10 );
			}
		}
	}
}
