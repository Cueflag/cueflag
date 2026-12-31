export interface Tree<N> { parent(n: N): N | null; contains(a: N, b: N): boolean; precedes(a: N, b: N): boolean }

/**
 * The player a transcript or timestamp belongs to . Walk out from
 * it; in the first ancestor that holds any player, take the closest one before it, else the first
 * after it. The only player on the page is the last resort. `players` is in document order.
 * Pairing by proximity never needs ids, so the same video twice, or a transcript given only a
 * `src`, still finds the right half. `for=` overrides it (in the element).
 */
export function nearestPlayer<N>(from: N, players: readonly N[], tree: Tree<N>): N | null {
  if (!players.length) return null;
  for (let node = tree.parent(from); node !== null; node = tree.parent(node)) {
    const inside = players.filter((p) => tree.contains(node as N, p));
    if (!inside.length) continue;
    const before = inside.filter((p) => tree.precedes(p, from));
    return before.length ? before[before.length - 1] : inside[0];
  }
  return players.length === 1 ? players[0] : null;
}
