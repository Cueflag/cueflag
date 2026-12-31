/** A playlist's decisions (U-14); elements/cueflag-playlist.ts is the wiring. */
import type { Entry } from './progress-store';

/** Seen to within this share of its end, a video counts as watched: credits needn't be. */
export const NEAR_END = 0.95;

export interface Seen { /** Its end was reached. */ done: boolean; /** The share watched, 0 to 1. */ share: number }

/** What this browser knows of a video, or null: nothing, or not how long it is. */
export function seenOf(entry: Entry | null): Seen | null {
  if (!entry || entry.dur <= 0 || !entry.ranges.length) return null;
  const watched = entry.ranges.reduce((sum, [from, to]) => sum + (to - from), 0);
  return { done: entry.ranges.some(([, to]) => to >= entry.dur * NEAR_END), share: Math.min(1, watched / entry.dur) };
}

/** The next video after `from` that can play, or -1: a playlist ends after its last. */
export const nextPlayable = (playable: readonly boolean[], from: number): number => playable.findIndex((can, i) => can && i > from);

/** "%1$s of %2$s" */
export const countText = (template: string, place: number, total: number): string =>
  template.replace(/%([12])\$s/g, (_, n: string) => String(n === '1' ? place : total));

/** Shows the playlist's video that has this player id, if one does and it isn't showing. */
type Reveal = (id: string) => void;
const lists = new Set<Reveal>();

/** Playlists answer to the ids of players that aren't in the page until they are chosen. */
export function answerFor(reveal: Reveal): () => void {
  lists.add(reveal);
  return () => { lists.delete(reveal); };
}

/** Something names a player (a link to a moment, a timestamp's `for`): if a playlist has it, it is shown. */
export function revealPlayer(id: string): void {
  if (id !== '') for (const reveal of lists) reveal(id.toLowerCase());
}
