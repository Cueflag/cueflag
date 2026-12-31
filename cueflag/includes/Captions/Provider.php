<?php
namespace Cueflag\Captions;

defined( 'ABSPATH' ) || exit;

/** Finds a media item's caption cues. One per hosting service; none needs credentials to exist. */
interface Provider {
	/** A short stable name, reported to the client as the source used ("mux-hls"). */
	public function name(): string;

	/** Whether this provider looks up captions for a media key such as "mux:abc". */
	public function handles( string $media_key ): bool;

	/**
	 * @return array{status: 'ok'|'none'|'error', language?: string, cues?: list<array{0: float, 1: float, 2: string, 3: string}>, error?: string}
	 */
	public function cues( string $media_key, string $locale ): array;
}
