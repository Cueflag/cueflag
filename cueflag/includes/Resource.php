<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * What a reference points at, as the server resolved it at render (R1). Built at render from what
 * the server resolved, or on a request from a reference's sealed claims: never from request input.
 */
final class Resource {
	/** A scope an integration owns: "<name>:<positive id>", e.g. fc_lesson:12 (Ref::SCOPE). */
	public const SCOPE = Ref::SCOPE;

	public function __construct(
		public readonly int $post_id,         // 0: rendered outside any post
		public readonly string $media,        // media key, e.g. "mux:<playback id>"; '' for a lone transcript
		public readonly string $transcript,   // Sources descriptor
		public readonly string $captions,     // Sources descriptor
		public readonly bool $gated = false,  // rendered inside a gating shortcode (Context)
		public readonly bool $signed = false, // signed playback
		public readonly string $scope = '',   // '' or a SCOPE, checked by the integration that owns it
		public readonly bool $live = false    // a live stream (mode="live")
	) {}

	/**
	 * The resource a reference's claims name. A visitor's ungated reference (`x` = 0) lives until
	 * the post's post_modified_gmt changes, so a protection change that doesn't touch it (WishList
	 * Member's Protect toggle, a membership level's rules) doesn't retire it: an integration
	 * enforces those through `cueflag_can_view`, which every request runs.
	 *
	 * @param array{p: int, m: string, t: string, c: string, g: int, k: string, s: int, l: int} $c claims Ref::open() returned
	 */
	public static function from_claims( array $c ): self {
		return new self( $c['p'], $c['m'], $c['t'], $c['c'], 1 === $c['g'], 1 === $c['s'], $c['k'], 1 === $c['l'] );
	}

	/**
	 * Sources' and Captions' `$owner`: the post's author, read now, so an author can only show
	 * attachments they could open themselves. Null without a post or an author: Sources then
	 * requires the attachment to be publicly viewable, and nothing asks `read_post` for user 0.
	 */
	public function owner(): ?int {
		$author = $this->post_id > 0 ? (int) get_post_field( 'post_author', $this->post_id ) : 0;
		return $author > 0 ? $author : null;
	}
}
