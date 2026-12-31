/**
 * The decisions of the sticky mini player (Phase 2 plan Task 11, Q9, Q10, R8): pure, so the wiring
 * (elements/sticky.ts) only gathers facts and applies the answer.
 */

/** The wrapper is "out of view" below this share visible (IntersectionObserver thresholds [0, 0.5]). */
export const STICK_BELOW = 0.5;
export const THRESHOLDS: readonly number[] = [0, 0.5];
/** On a phone a mini player would cover too much of the screen: off below this width (Q9). */
export const MIN_VIEWPORT = 640;
/** Short viewports too: a landscape phone (844×390) would have two thirds of it covered, and the title bar pushed off the top. */
export const MIN_VIEWPORT_HEIGHT = '30rem';
export const WIDE_QUERY = `(min-width: ${MIN_VIEWPORT}px) and (min-height: ${MIN_VIEWPORT_HEIGHT})`;

/** Everything that, when false, keeps a player from sticking or unsticks it. */
export interface Gates {
  /** The `sticky` setting for this player (and its wrapper attribute, which an integration may remove). */
  enabled: boolean;
  /** The viewport is wide and tall enough (WIDE_QUERY). */
  wide: boolean;
  fullscreen: boolean;
  /** Picture-in-picture, or Safari's presentation mode for it. */
  pip: boolean;
  /** The signed player's session notice is showing: a mini player would carry a notice nobody can read. */
  expired: boolean;
}

export interface StickyInput {
  stuck: boolean;
  playing: boolean;
  /** How much of the wrapper is visible, 0 to 1. */
  ratio: number;
  /** This is the most recently played player on the page. */
  recent: boolean;
  /** The viewer closed it, and it hasn't played since. */
  dismissed: boolean;
  gates: Gates;
}

export const gatesOpen = (g: Gates): boolean => g.enabled && g.wide && !g.fullscreen && !g.pip && !g.expired;

/**
 * Whether the player is in the stuck state. It sticks when it is playing and under half visible. Once
 * stuck it stays so while paused (pausing in the mini player must not throw it back into the page),
 * until it is back in view, closed, no longer the most recent player, or a gate shuts.
 */
export function shouldStick(i: StickyInput): boolean {
  if (!gatesOpen(i.gates) || !i.recent || i.dismissed) return false;
  if (i.ratio >= STICK_BELOW) return false;
  return i.stuck || i.playing;
}

/** What the observer saw, as far as it matters here. */
export interface SeenEntry { intersectionRatio: number; boundingClientRect: { width: number; height: number } }

/** A box with no area (display: none, a hidden tab) reads as fully visible: it never sticks. */
export const visibleRatio = (e: SeenEntry): number =>
  e.boundingClientRect.width === 0 || e.boundingClientRect.height === 0 ? 1 : e.intersectionRatio;

/** Closing dismisses it; its next play clears that. */
export const nextDismissed = (dismissed: boolean, event: 'play' | 'close'): boolean => (event === 'close' ? true : event === 'play' ? false : dismissed);

/** The player played last on the page: the only one that may stick (design §8). */
export class MostRecent<T> {
  #item: T | null = null;
  readonly #listeners = new Set<() => void>();
  is(item: T): boolean { return this.#item === item; }
  set(item: T): void {
    if (this.#item === item) return;
    this.#item = item;
    for (const fn of [...this.#listeners]) fn();
  }
  /** Forgets `item` if it is the one remembered (a player that left the page). */
  clear(item: T): void {
    if (this.#item !== item) return;
    this.#item = null;
    for (const fn of [...this.#listeners]) fn();
  }
  subscribe(fn: () => void): () => void {
    this.#listeners.add(fn);
    return () => { this.#listeners.delete(fn); };
  }
}

export interface EscapeEvent {
  stuck: boolean;
  key: string;
  defaultPrevented: boolean;
  composing: boolean;
  /** A menu or popover was open when the key went down (Video.js closes it on that Escape). */
  menuOpen: boolean;
}

/** Escape closes the mini player only when nothing else has taken it. */
export const escapeCloses = (e: EscapeEvent): boolean =>
  e.stuck && e.key === 'Escape' && !e.defaultPrevented && !e.composing && !e.menuOpen;

/** Where focus goes when the mini player closes or its title bar goes away with focus in it. */
export function focusTarget(f: { inside: boolean; hasPlayButton: boolean }): 'play' | 'container' | 'none' {
  if (!f.inside) return 'none';
  return f.hasPlayButton ? 'play' : 'container';
}
