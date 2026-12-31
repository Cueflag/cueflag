<?php
namespace Cueflag\Captions;

defined( 'ABSPATH' ) || exit;

/**
 * A provider that can read a signed video's captions (Phase 4, Q11). Captions asks signed_cues()
 * only for a resource marked signed, after checking there is a signing key; a provider without
 * this interface is asked cues() as before, and its answer is cached in the signed namespace all
 * the same.
 */
interface SignedProvider extends Provider {
	/**
	 * As cues(), for a signed media key. A token it makes is used at once and forgotten: never
	 * returned, cached, logged or put in an error code.
	 *
	 * @return array{status: 'ok'|'none'|'error', language?: string, cues?: list<array{0: float, 1: float, 2: string, 3: string}>, error?: string}
	 */
	public function signed_cues( string $media_key, string $locale ): array;
}
