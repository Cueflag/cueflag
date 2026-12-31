/**
 * Muted autoplay for one player: it starts, muted, the first time enough of it is in view, and is
 * "active" (a preview nobody asked for) until the viewer does something with the player: unmutes it,
 * clicks or presses a key in it, or seeks it from outside (a chapter link, the transcript). While it
 * is active the others keep out of its way (cueflag-controller): nothing is recorded as watched, no
 * resume, no "ended" event, other players aren't paused, and there is no mini player.
 *
 * - A looping preview loops natively (no gap). Once the viewer is watching, the controller loops it
 *   instead, so the end of the video is still an end for progress and lessons.
 * - A preview that plays to its end gets its sound back: the next play is the viewer's.
 * - The browser may refuse (a phone saving power): the player is then as if autoplay were off.
 * - Whoever makes one checks prefers-reduced-motion first: there is none for those viewers.
 */

/** The media element as autoplay uses it (a fake in the tests). */
export interface AutoplayMedia extends EventTarget {
  muted: boolean;
  loop: boolean;
  readonly paused: boolean;
  readonly ended: boolean;
  play(): Promise<void> | void;
}

/** 'seek': the viewer chose a place, so a saved position must not replace it. */
export type Engaged = 'play' | 'seek';

export interface AutoplayDeps {
  media: AutoplayMedia;
  /** The player: a click or key press in it is the viewer's. */
  player: EventTarget;
  loop: boolean;
  /** Calls `seen` once the player is in view; returns the unsubscribe. */
  observe(seen: () => void): () => void;
  /**
   * The preview is over, by the viewer or because the browser refused it. Called before the player
   * acts on the click or key that did it (which may be a pause): what depends on it playing, wait a task.
   */
  engaged(how: Engaged): void;
}

/** Not the chapters menu: opening it chooses no place, and a chapter chosen in it says so itself (skipResume). */
const SEEKS = 'media-time-slider, media-seek-button';
/** Where a seek key is for something else: a level, or text. */
const NOT_SEEKS = 'media-volume-slider, input, textarea';
/** The skin's hotkeys, and Enter. Space is told at keyup, when a button it presses acts. Any other key (Tab, Page Down) is the page's. */
const SEEK_KEYS = /^(?:Arrow(?:Left|Right)|Home|End|[jl0-9])$/i;
const PLAY_KEYS = /^(?:Enter|Arrow(?:Up|Down)|[kmfci<>])$/i;

/** What a click, pointer press or key press in the player says, or null when it says nothing. */
export function meaning(event: Event): Engaged | null {
  const target = event.target as { closest?: (selector: string) => unknown } | null;
  if (event.type === 'keydown' || event.type === 'keyup') {
    const { key, ctrlKey, metaKey, altKey } = event as KeyboardEvent;
    if (ctrlKey || metaKey || altKey) return null;
    if (event.type === 'keyup') return key === ' ' ? 'play' : null;
    if (SEEK_KEYS.test(key)) return target?.closest?.(NOT_SEEKS) ? 'play' : 'seek';
    return PLAY_KEYS.test(key) ? 'play' : null;
  }
  const seeks = !!target?.closest?.(SEEKS);
  // A press on the slider seeks before there is a click; any other press may be the start of a scroll.
  if (event.type === 'pointerdown') return seeks ? 'seek' : null;
  return seeks ? 'seek' : 'play';
}

export class Autoplay {
  readonly #d: AutoplayDeps;
  #phase: 'waiting' | 'playing' | 'ended' | 'over' = 'waiting';
  #wasMuted = false;
  #started = false;
  /** Paused from outside the player (a media key, picture-in-picture): the next play is the viewer's. */
  #paused = false;
  #cleanup: Array<() => void> = [];

  constructor(deps: AutoplayDeps) {
    this.#d = deps;
  }

  /** Until the viewer takes over: what plays, if anything, is a preview. */
  get active(): boolean {
    return this.#phase !== 'over';
  }

  /** Safe to call again after stop() (a player moved in the page): it carries on where it was. */
  start(): void {
    if (!this.active || this.#started) return;
    this.#started = true;
    this.#paused = false;
    const { media, player } = this.#d;
    const viewer = (event: Event) => {
      const how = meaning(event);
      if (how) this.engage(how);
    };
    // Capture: before the player's own handler acts, so what it does (a play, a seek) is the viewer's.
    for (const type of ['pointerdown', 'click', 'keydown', 'keyup']) this.#listen(player, type, viewer, true);
    this.#listen(media, 'volumechange', () => {
      if (this.#phase === 'playing' && !media.muted) this.engage('play');
    });
    this.#listen(media, 'ended', () => {
      if (this.#phase !== 'playing') return;
      this.#phase = 'ended';
      media.muted = this.#wasMuted;
    });
    // Not the end's pause, nor one in a hidden tab (the browser's own); a new source (a signed token) starts over.
    this.#listen(media, 'pause', () => { this.#paused = !media.ended && !globalThis.document?.hidden; });
    this.#listen(media, 'emptied', () => { this.#paused = false; });
    this.#listen(media, 'enterpictureinpicture', () => this.engage('play'));
    this.#listen(media, 'play', () => {
      if (this.#phase !== 'playing' || this.#paused) this.engage('play'); // a media key, or the page's own script
    });
    if (this.#phase === 'waiting') this.#cleanup.push(this.#d.observe(() => this.#begin()));
    else if (this.#phase === 'playing' && media.paused) this.#play(true); // out of the page and back
  }

  stop(): void {
    this.#started = false;
    for (const undo of this.#cleanup.splice(0)) undo();
  }

  engage(how: Engaged): void {
    if (!this.active) return;
    this.#phase = 'over';
    this.stop();
    this.#d.media.loop = false; // the controller's, from here
    this.#d.engaged(how);
  }

  #listen(target: EventTarget, type: string, handler: (event: Event) => void, capture = false): void {
    target.addEventListener(type, handler, { capture });
    this.#cleanup.push(() => target.removeEventListener(type, handler, { capture }));
  }

  #begin(): void {
    if (this.#phase !== 'waiting') return;
    const { media, loop } = this.#d;
    this.#phase = 'playing';
    this.#wasMuted = media.muted;
    media.muted = true;
    media.loop = loop;
    this.#play(true);
  }

  #play(again: boolean): void {
    Promise.resolve().then(() => (this.#phase === 'playing' ? this.#d.media.play() : undefined)).catch((error: unknown) => {
      // Stopped: start() plays it again. Paused while it loaded (another player was played): it stays so, for the viewer.
      if (this.#phase !== 'playing' || !this.#started || this.#paused) return;
      if (again && (error as { name?: unknown } | null)?.name === 'AbortError') { // its source was still being set: once more, when it can play
        const { media } = this.#d;
        const ready = () => { media.removeEventListener('canplay', ready); if (media.paused && !this.#paused) this.#play(false); };
        this.#listen(media, 'canplay', ready);
        return;
      }
      this.#d.media.muted = this.#wasMuted;
      this.engage('play');
    });
  }
}
