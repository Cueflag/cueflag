<?php
namespace Cueflag\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * What a FluentCommunity lesson needs from its required video (FluentCommunity::requirement()):
 * the video's media key ('' for none), how it's measured, and, in seconds mode, the share of it
 * that must be watched.
 */
final class Requirement {
	/**
	 * @param string $key       "mux:<playback ID>", or '' when the lesson requires no video
	 * @param string $mode      'playhead' (plays to its end) or 'seconds' (enough of it watched)
	 * @param int    $threshold seconds mode: the share, in percent, 1–100
	 */
	public function __construct(
		public readonly string $key = '',
		public readonly string $mode = 'playhead',
		public readonly int $threshold = 70,
	) {}

	/** A required video measured in seconds watched. */
	public function seconds(): bool {
		return '' !== $this->key && 'seconds' === $this->mode;
	}
}
