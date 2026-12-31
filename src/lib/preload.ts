/**
 * Whether this player is the one on the page that preloads metadata (design §13 R10): the first
 * Cueflag player in document order. PHP can't tell, because the_content renders blocks before
 * shortcodes, so it prints preload="none" everywhere and the first player in the page claims it.
 *
 * @param self    this player's media element (or anything `precedes` can order)
 * @param others  the other Cueflag players' media elements; `self` may be among them
 * @param precedes whether `a` comes before `b` in the document
 */
export function claimsPreload<T>(self: T, others: readonly T[], precedes: (a: T, b: T) => boolean): boolean {
  return others.every((other) => other === self || precedes(self, other));
}

/** Document order for DOM nodes. */
export const precedesInDocument = (a: Node, b: Node): boolean =>
  !!(a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING);
