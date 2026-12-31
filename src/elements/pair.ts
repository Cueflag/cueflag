import { nearestPlayer, type Tree } from '../lib/pairing';
import { MEDIA } from '../lib/player-tag';
import { revealPlayer } from '../lib/playlist';
import { precedesInDocument } from '../lib/preload';
import { seekMedia } from '../lib/seek';
import type { CueflagController } from './cueflag-controller';

const dom: Tree<Element> = { parent: (n) => n.parentElement, contains: (a, b) => a.contains(b), precedes: precedesInDocument };

/**
 * A live player has no timeline: a transcript or a time stamp never pairs with one, by proximity or
 * by `for=` (Phase 4 plan, Task 14).
 */
export const PLAYERS = ".cueflag:not(.cueflag-unavailable):not([data-cueflag-mode='live'])";

/** The player each element paired with, so a later player inserted nearer doesn't take it over (R6). */
const remembered = new WeakMap<Element, WeakRef<HTMLElement>>();

/** In a playlist, a video that was put away. */
const isPutAway = (player: Element): boolean => player.matches?.('.cueflag-playlist-item[hidden] *') === true;

/**
 * The `.cueflag` wrapper this element belongs to: `for=` first (read on every call, so a changed
 * `for` is followed at once), then the player it paired with before while that is still in the
 * page, then proximity. The answer is remembered, so a player inserted nearer later (sticky mode
 * never moves the DOM, but an SPA or a late embed can add one) doesn't steal a transcript. Resolved
 * when it's needed (a click, or becoming visible), not at connect: a transcript above its player
 * connects before the player is parsed.
 */
export function pairedPlayer(el: Element): HTMLElement | null {
  const id = el.getAttribute('for');
  const named = id ? document.getElementById(id)?.closest<HTMLElement>(PLAYERS) : null;
  if (named) {
    remembered.set(el, new WeakRef(named));
    return named;
  }
  const kept = remembered.get(el)?.deref();
  // A time stamp or a link that names no player means the one showing; a transcript stays its video's.
  if (kept && kept.isConnected === true && (el.localName === 'cueflag-transcript' || !isPutAway(kept))) return kept;
  const players = [...document.querySelectorAll<HTMLElement>(PLAYERS)].filter((p) => !isPutAway(p));
  const found = nearestPlayer(el, players, dom) as HTMLElement | null;
  if (found) remembered.set(el, new WeakRef(found));
  else remembered.delete(el);
  return found;
}

export const controllerOf = (player: Element | null): CueflagController | null =>
  (player?.querySelector('cueflag-controller') as CueflagController | null) ?? null;

export const mediaOf = (player: Element | null): HTMLMediaElement | null =>
  player?.querySelector<HTMLMediaElement>(MEDIA) ?? null;

/**
 * Seeks the paired player and plays, in this task (seekTo), so iOS keeps the click's permission to
 * play. Never scrolls the page and never moves focus (decision 49). While the controller or its
 * store isn't ready, the media element itself is seeked and played (seekMedia). False when there's
 * no player, or nothing in it to seek.
 */
export function seekPaired(el: Element, time: number): boolean {
  if (!Number.isFinite(time)) return false;
  revealPlayer(el.getAttribute('for') ?? '');
  const player = pairedPlayer(el);
  if (!player) return false;
  if (isPutAway(player)) revealPlayer(player.id);
  const controller = controllerOf(player);
  if (controller && typeof controller.seekTo === 'function' && controller.seekTo(time) === true) return true;
  controller?.skipResume?.(); // the media is seeked directly: the first play must not resume over it
  return seekMedia(mediaOf(player), time);
}

const warned = new WeakSet<Element>();

/** A stamp with no player to seek: say so once per element, naming its `for`, and do nothing. */
export function warnUnpaired(el: Element): void {
  if (warned.has(el)) return;
  warned.add(el);
  const id = el.getAttribute('for');
  console.warn(id ? `Cueflag: no player with the id "${id}" for this ${el.localName}` : `Cueflag: no player found for this ${el.localName}`, el);
}
