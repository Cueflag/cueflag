<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

final class Media {
	public function __construct(
		/** The ID within its provider: a Mux playback ID; for the others, VideoSource::parse()'s `id`. */
		public readonly string $playback_id,
		public readonly string $src,
		public readonly string $poster = '',
		public readonly string $title = '',
		public readonly string $transcript = '', // what the author typed; Sources::normalize() reads it
		public readonly string $captions = '',   // likewise: a captions file, for search, a captions transcript and (off Mux) the captions menu
		public readonly string $provider = 'mux', // mux, bunny, file, youtube or vimeo
		public readonly bool $signed = false,     // a signed Mux playback policy, or a private Bunny library's video: plays only with tokens (Resolver decides)
		public readonly bool $drm = false,        // the cache says a DRM playback policy: treated as signed, and editors are told it isn't supported
		public readonly bool $pending = false,    // unsigned only for want of an answer: the API is set up and the cache knows nothing yet (keep the render out of page caches)
		public readonly bool $hls = true,         // an HLS stream; false: a file the browser plays by itself
		public readonly string $thumbnail = '',   // the provider's own picture of it; '' = none, or (Mux) one <mux-video> finds
	) {}

	/** The media key Captions, progress and references use: "<provider>:<id>". */
	public function key(): string {
		return $this->provider . ':' . $this->playback_id;
	}

	/** The same video with this title. */
	public function titled( string $title ): self {
		return new self( $this->playback_id, $this->src, $this->poster, $title, $this->transcript, $this->captions, $this->provider, $this->signed, $this->drm, $this->pending, $this->hls, $this->thumbnail );
	}

	/** The same video with this picture from its provider ('' = none). */
	public function pictured( string $thumbnail ): self {
		return new self( $this->playback_id, $this->src, $this->poster, $this->title, $this->transcript, $this->captions, $this->provider, $this->signed, $this->drm, $this->pending, $this->hls, $thumbnail );
	}

	/** Whether it plays in its service's own frame: YouTube and Vimeo. */
	public function is_embed(): bool {
		return in_array( $this->provider, array( 'youtube', 'vimeo' ), true );
	}

	/** Whether it is Mux's: only then are there tokens, Mux Data, a Mux title and lookups by ID. */
	public function is_mux(): bool {
		return 'mux' === $this->provider;
	}
}
