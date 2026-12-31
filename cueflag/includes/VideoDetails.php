<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * What search engines are told about a video: schema.org VideoObject, printed with its player. So
 * whatever shows or withholds the player, a membership plugin that replaces the content at the last
 * moment say, does the same to this. Only for a video anyone may watch, on the page or post it
 * belongs to: script() is called after the player was allowed, and leaves out every render that
 * isn't a visitor's, a post with a password (its page may be cached for those without it) and widgets.
 */
final class VideoDetails {
	/** The address parameter a chapter's link uses: fragments (#t=) don't count for search engines. src/elements/moments.ts reads it. */
	public const TIME = 'cueflag_t';

	/** The media key of the first player rendered: a link to a moment opens the page's first player. */
	private static ?string $first = null;

	/** Test hook. */
	public static function reset(): void {
		self::$first = null;
	}

	/** @param list<array{time: int|float, title: string}> $chapters */
	public static function script( Media $media, Resource $resource, array $chapters, int $viewer ): string {
		self::$first ??= $media->key();
		if ( $viewer > 0 || $media->signed || $media->pending || $resource->signed || $resource->gated || $resource->live || '' !== $resource->scope || $resource->post_id <= 0
			|| ! is_singular() || (int) get_queried_object_id() !== $resource->post_id || '' !== (string) get_post_field( 'post_password', $resource->post_id )
			|| did_action( 'dynamic_sidebar_before' ) > did_action( 'dynamic_sidebar_after' ) || ! Settings::get()['video_details'] ) {
			return '';
		}
		$details = self::details( $media, $resource->post_id );
		/**
		 * What search engines are told about this video: schema.org VideoObject properties. Return
		 * them changed, or anything that isn't a non-empty array for none (an SEO plugin may describe
		 * the video already).
		 *
		 * @param array<string, mixed> $details
		 * @param Media                $media
		 * @param int                  $post_id
		 */
		$details = apply_filters( 'cueflag_video_details', $details, $media, $resource->post_id );
		if ( ! is_array( $details ) || array() === $details ) {
			return '';
		}
		// The chapters' links lead to the post's first page, and there to its first player.
		if ( ! isset( $details['hasPart'] ) && $media->key() === self::$first && (int) get_query_var( 'page' ) < 2 ) {
			$parts    = self::parts( $chapters, self::seconds( $media->key() ) );
			$details += $parts ? array( 'hasPart' => $parts ) : array();
		}
		return '<script type="application/ld+json" class="cueflag-video-details">' . Html::json( array( '@context' => 'https://schema.org', '@type' => 'VideoObject' ) + $details ) . '</script>';
	}

	/** @return array<string, mixed> empty when a property search engines require can't be filled */
	private static function details( Media $media, int $post_id ): array {
		// The library's own title isn't used: it may be a file name nobody meant to show.
		$name    = '' !== $media->title ? $media->title : trim( html_entity_decode( wp_strip_all_tags( (string) get_the_title( $post_id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$picture = self::picture( $media, $post_id );
		$date    = (string) get_post_time( 'c', true, $post_id );
		if ( '' === $name || '' === $picture || '' === $date ) {
			return array();
		}
		$details = array(
			'name'         => $name,
			'thumbnailUrl' => $picture,
			'uploadDate'   => $date, // when the page put it before the public
			$media->is_embed() ? 'embedUrl' : 'contentUrl' => $media->src,
		);
		if ( has_excerpt( $post_id ) ) {
			$details['description'] = trim( html_entity_decode( wp_strip_all_tags( (string) get_the_excerpt( $post_id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}
		$seconds = self::seconds( $media->key() );
		if ( null !== $seconds ) {
			$details['duration'] = sprintf( 'PT%dH%dM%dS', intdiv( $seconds, 3600 ), intdiv( $seconds % 3600, 60 ), $seconds % 60 );
		}
		return $details;
	}

	/** The author's poster, else the service's picture, else the post's featured image; '' for none. */
	private static function picture( Media $media, int $post_id ): string {
		$found = array( $media->poster, $media->thumbnail );
		if ( $media->is_mux() ) {
			$found[] = 'https://image.mux.com/' . $media->playback_id . '/thumbnail.jpg';
		}
		$found[] = (string) get_the_post_thumbnail_url( $post_id, 'full' );
		foreach ( $found as $url ) {
			$url = esc_url_raw( $url, array( 'https', 'http' ) );
			if ( 1 === preg_match( '~^https?://~i', $url ) ) {
				return $url;
			}
		}
		return '';
	}

	/** The video's length in whole seconds, when a cache knows it: never asked for here. */
	private static function seconds( string $key ): ?int {
		$length = match ( strstr( $key, ':', true ) ) {
			'mux'              => ( Mux\Client::cached( substr( $key, 4 ) )['duration_ds'] ?? 0 ) / 10,
			'bunny'            => Bunny\Client::known( $key )['length'] ?? 0,
			'youtube', 'vimeo' => Embed::known( $key )['length'] ?? 0,
			default            => 0,
		};
		return $length >= 1 ? (int) $length : null;
	}

	/**
	 * The chapters as "key moments", each with an address that opens the page there.
	 *
	 * @param list<array{time: int|float, title: string}> $chapters
	 * @return list<array<string, mixed>>
	 */
	private static function parts( array $chapters, ?int $seconds ): array {
		$page  = (string) get_permalink( (int) get_queried_object_id() );
		$parts = array();
		foreach ( '' === $page ? array() : $chapters as $i => $chapter ) {
			$start = (int) $chapter['time'];
			$end   = isset( $chapters[ $i + 1 ] ) ? (int) $chapters[ $i + 1 ]['time'] : $seconds;
			if ( null !== $seconds && $start >= $seconds ) {
				break;
			}
			$parts[] = array( '@type' => 'Clip', 'name' => $chapter['title'], 'startOffset' => $start )
				+ ( null !== $end && $end > $start ? array( 'endOffset' => null === $seconds ? $end : min( $end, $seconds ) ) : array() )
				+ array( 'url' => add_query_arg( self::TIME, $start, $page ) );
		}
		return $parts;
	}
}
