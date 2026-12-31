import { isSpeed, readChoices, saveChoice } from '../lib/viewer-choices';

/** The media element as this uses it (a fake in the tests). */
export interface PacedMedia extends EventTarget { playbackRate: number }

export interface ViewerChoicesDeps {
  media: PacedMedia;
  /** The player: its menus and keys are where a viewer chooses. */
  player: EventTarget;
  storage: () => Storage | null;
  /** Whether captions show; null when the video has none (then nothing was chosen). */
  captionsShowing: () => boolean | null;
  /** The viewer has just turned captions on or off, or picked a language. */
  captionsChosen: () => void;
  /** A muted autoplay nobody has taken over: at its own speed. */
  preview: () => boolean;
}

/** How long after a click or key the player has acted on it. */
const SETTLE = 100;

const later = (fn: () => void): number => globalThis.setTimeout(fn, SETTLE) as unknown as number;

const within = (event: Event, selector: string): boolean =>
  !!(event.target as { closest?: (s: string) => unknown } | null)?.closest?.(selector);

/**
 * Remembers the speed and the captions a viewer chooses, and starts their next video the same way.
 * Only a choice made in the player counts: the browser also resets the speed to 1 whenever a video
 * loads (a new source, a renewed token), and that is put right here rather than remembered.
 */
export class ViewerChoices {
  readonly #d: ViewerChoicesDeps;
  #undo: AbortController | null = null;
  #timer = 0;
  #keyTimer = 0;
  #speedKey = false;

  constructor(deps: ViewerChoicesDeps) {
    this.#d = deps;
  }

  /** The viewer's own captions choice, or null. */
  get captions(): boolean | null {
    return readChoices(this.#d.storage).captions;
  }

  start(): void {
    this.stop();
    const undo = this.#undo = new AbortController();
    const { media, player, storage } = this.#d;
    const on = (target: EventTarget, type: string, fn: (event: Event) => void): void => target.addEventListener(type, fn, { signal: undo.signal });
    for (const type of ['loadedmetadata', 'playing']) on(media, type, () => this.apply());
    on(player, 'value-change', (event) => { // fired for a viewer's choice only, never when the player sets the value
      if (within(event, 'media-playback-rate-radio-group')) {
        const speed = Number((event as CustomEvent<{ value?: unknown } | undefined>).detail?.value);
        if (isSpeed(speed)) saveChoice(storage, { speed });
      } else if (within(event, 'media-captions-radio-group')) this.#saveCaptions();
    });
    on(player, 'click', (event) => { if (within(event, 'media-captions-button')) this.#saveCaptions(); });
    on(player, 'keydown', (event) => {
      const { key, ctrlKey, metaKey, altKey, shiftKey } = event as KeyboardEvent;
      if (ctrlKey || metaKey || altKey || within(event, 'input, textarea, select')) return;
      if (key === '<' || key === '>') {
        this.#speedKey = true;
        clearTimeout(this.#keyTimer);
        this.#keyTimer = later(() => { this.#speedKey = false; }); // at the fastest or slowest nothing changes
      } else if ((key.toLowerCase() === 'c' && !shiftKey) || (key === 'Enter' && within(event, 'media-captions-button'))) this.#saveCaptions();
    });
    on(player, 'keyup', (event) => { if ((event as KeyboardEvent).key === ' ' && within(event, 'media-captions-button')) this.#saveCaptions(); });
    on(media, 'ratechange', () => {
      if (this.#speedKey && isSpeed(media.playbackRate)) saveChoice(storage, { speed: media.playbackRate });
      this.#speedKey = false;
    });
  }

  stop(): void {
    this.#undo?.abort();
    this.#undo = null;
    clearTimeout(this.#timer);
    clearTimeout(this.#keyTimer);
    this.#speedKey = false;
  }

  /** At normal speed, which is also what a reload resets it to: the viewer's own speed. */
  apply(): void {
    const { media } = this.#d;
    const { speed } = readChoices(this.#d.storage);
    if (speed !== null && speed !== 1 && media.playbackRate === 1 && !this.#d.preview()) media.playbackRate = speed;
  }

  #saveCaptions(): void {
    if (this.#d.captionsShowing() !== null) this.#d.captionsChosen(); // with none loaded yet, the press did nothing
    clearTimeout(this.#timer);
    this.#timer = later(() => {
      const captions = this.#d.captionsShowing();
      if (captions !== null) saveChoice(this.#d.storage, { captions });
    });
  }
}
