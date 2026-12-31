import { getJson, LoadError, type GetJsonOptions } from '../lib/load';
import { parseCues } from '../lib/search';
import type { CaptionsTrackConfig } from '../lib/config';

export interface TrackCue { startTime: number; endTime: number; text: string }

/** The player's media element, as this uses it. */
export type CaptionedMedia = Pick<HTMLMediaElement, 'paused' | 'readyState' | 'addEventListener' | 'removeEventListener'>;

export interface CaptionsTrackHooks {
  /** Whether the stream has brought captions of its own. */
  hasCaptions(): boolean;
  /** Puts the track in the captions menu; the answer takes it out again. */
  add(track: { label: string; language: string; cues: TrackCue[] }): (() => void) | null;
  /** The page's languages, for naming the track's. */
  locales?: string[];
  options?: Pick<GetJsonOptions, 'fetcher' | 'timeoutMs'>;
}

/** Cue text comes decoded; a WebVTT cue reads "<" and "&" as markup. */
export const cueText = (text: string): string => text.replace(/&/g, '&amp;').replace(/</g, '&lt;');

/** "en" as "English", in the page's language; `fallback` when the language isn't known. */
export function languageLabel(language: string, fallback: string, locales: string[] = []): string {
  if (!language) return fallback;
  try {
    return new Intl.DisplayNames(locales, { type: 'language', fallback: 'none' }).of(language) ?? fallback;
  } catch {
    return fallback;
  }
}

/**
 * Puts captions in the menu of a player whose stream doesn't bring them (Render::captions_track(): a
 * video that isn't on Mux). Nothing is fetched until the video plays, so a page of players costs
 * nothing. The author's own file is always added; the host's are added only when the stream turns out to have none,
 * which is known once its metadata is. A failure is quiet (the video plays on) and tried again at
 * the next play.
 */
export class CaptionsTrack {
  readonly #media: CaptionedMedia;
  readonly #config: CaptionsTrackConfig;
  readonly #hooks: CaptionsTrackHooks;
  #abort: AbortController | null = null;
  #busy = false;
  #settled = false;
  #remove: (() => void) | null = null;

  constructor(media: CaptionedMedia, config: CaptionsTrackConfig, hooks: CaptionsTrackHooks) {
    this.#media = media;
    this.#config = config;
    this.#hooks = hooks;
  }

  /** Whether its track is in the menu. */
  get added(): boolean {
    return this.#remove !== null;
  }

  start(): void {
    if (this.#abort) return;
    this.#abort = new AbortController();
    this.#media.addEventListener('play', this.#wake);
    this.#media.addEventListener('loadedmetadata', this.#wake);
    this.#wake();
  }

  /** Aborts what is loading and takes the track away; start() begins again. */
  stop(): void {
    this.#abort?.abort();
    this.#abort = null;
    this.#media.removeEventListener('play', this.#wake);
    this.#media.removeEventListener('loadedmetadata', this.#wake);
    this.#remove?.();
    this.#remove = null;
    this.#settled = false;
  }

  readonly #wake = (): void => {
    if (this.#busy || this.#settled || !this.#abort || this.#media.paused !== false) return;
    if (!this.#config.own && !(this.#media.readyState >= 1)) return; // loadedmetadata comes next
    void this.#load(this.#abort.signal);
  };

  async #load(signal: AbortSignal): Promise<void> {
    if (!this.#config.own && this.#hooks.hasCaptions()) {
      this.#settled = true;
      return;
    }
    this.#busy = true;
    try {
      const { endpoint, ref, nonce, label } = this.#config;
      const payload = await getJson(endpoint + encodeURIComponent(ref), nonce, { ...this.#hooks.options, signal });
      if (signal.aborted) return;
      const cues = parseCues(payload)
        .filter((c) => c.end > c.start) // one without a length never shows
        .map((c) => ({ startTime: c.start, endTime: c.end, text: cueText(c.text) }));
      this.#settled = true;
      const { language } = payload as { language?: unknown };
      const tag = typeof language === 'string' && /^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/.test(language) ? language : '';
      if (cues.length) this.#remove = this.#hooks.add({ label: languageLabel(tag, label, this.#hooks.locales), language: tag, cues });
    } catch (e: unknown) {
      if (e instanceof LoadError && e.kind === 'unavailable') this.#settled = true; // there are none: don't ask at every play
    } finally {
      this.#busy = false;
      if (this.#abort && this.#abort.signal !== signal) this.#wake(); // stopped and started meanwhile
    }
  }
}
