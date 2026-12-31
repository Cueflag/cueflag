import { UIElement, selectPlayback, selectTime, type PropertyValues, type TextTrackHandle } from '@videojs/html';
import { PlayerController } from './player';
import { PLAYER } from '../lib/player-tag';
import { IndexLoader, markerRanges, parseSearchConfig, SearchSession, type SearchConfig } from '../lib/search-panel';
import { seekAndPlay } from '../lib/seek';
import type { CueflagController } from './cueflag-controller';

/** The markers' track label, which the skin's <media-time-slider-markers label="…"> draws. */
const TRACK = 'cueflag-search';

interface Parts {
  toggle: HTMLButtonElement; panel: HTMLElement; input: HTMLInputElement; count: HTMLElement;
  prev: HTMLButtonElement; next: HTMLButtonElement; close: HTMLButtonElement; status: HTMLElement;
}

/**
 * The Search button and its panel (SearchView.php prints the markup), top right in the player as in
 * Presto, and shown on the poster before the first play (decision 51). The cues load from the
 * player's reference on first open, once. Matches are drawn as markers on the time slider through
 * an app metadata track, Previous and Next (and Enter, Shift+Enter) seek to them and play, and
 * the counts are announced in a status region (decision 42).
 */
export class CueflagSearch extends UIElement {
  readonly #store = new PlayerController(this);
  readonly #time = new PlayerController(this, selectTime);
  readonly #playback = new PlayerController(this, selectPlayback);

  #config: SearchConfig | null = null;
  #session: SearchSession | null = null;
  #loader: IndexLoader | null = null;
  #parts: Parts | null = null;
  #track: TextTrackHandle | null = null;
  /** The matches and duration the markers were drawn for: redraw when either changes. */
  #drawn: { matches: readonly number[]; duration: number } | null = null;
  #releaseControls: (() => void) | null = null;
  #loading = false;
  #disconnect: AbortController | null = null;

  override connectedCallback(): void {
    super.connectedCallback();
    if (this.destroyed) return;
    this.#disconnect = new AbortController();
    // A tap on the panel (between its buttons, on the counter) isn't a tap on the video: the
    // skin's gestures would pause, or hide the controls on touch (assumption A2).
    this.setAttribute('data-interactive', '');
    if (!this.#init() && document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', () => { this.#init(); this.requestUpdate(); }, { once: true, signal: this.#disconnect.signal });
    }
    this.requestUpdate();
  }

  override disconnectedCallback(): void {
    this.#disconnect?.abort();
    this.#disconnect = null;
    this.#loader?.abort();
    this.#loader = null;
    this.#loading = false;
    this.#session?.dispose();
    this.#removeTrack();
    this.#releaseControls?.();
    this.#releaseControls = null;
    super.disconnectedCallback();
  }

  /** Reads the config and the parts, and wires them. False until the parser has reached them. */
  #init(): boolean {
    const q = <T extends Element>(sel: string) => this.querySelector<T>(sel);
    const script = q('script.cueflag-search-config');
    const parts = {
      toggle: q<HTMLButtonElement>('.cueflag-search-toggle'), panel: q<HTMLElement>('.cueflag-search-panel'),
      input: q<HTMLInputElement>('.cueflag-search-input'), count: q<HTMLElement>('.cueflag-search-count'),
      prev: q<HTMLButtonElement>('.cueflag-search-prev'), next: q<HTMLButtonElement>('.cueflag-search-next'),
      close: q<HTMLButtonElement>('.cueflag-search-close'), status: q<HTMLElement>('.cueflag-search-status'),
    };
    if (!script || Object.values(parts).some((p) => !p)) return false;
    this.#parts = parts as Parts;
    // A config we can't trust (or none): no Search button, rather than one that can't work.
    this.#config ??= parseSearchConfig(script.textContent);
    if (!this.#config) {
      this.hidden = true;
      return true;
    }
    this.#session ??= new SearchSession(this.#config, {
      changed: () => this.#changed(),
      say: (text) => this.#say(text),
      seek: (time) => this.#seek(time),
    });

    const signal = this.#disconnect!.signal;
    const { toggle, input, prev, next, close } = this.#parts;
    toggle.addEventListener('click', () => (this.#isOpen ? this.#close() : this.#open()), { signal });
    close.addEventListener('click', () => this.#close(), { signal });
    prev.addEventListener('click', () => this.#step(-1), { signal });
    next.addEventListener('click', () => this.#step(1), { signal });
    input.addEventListener('input', () => {
      this.#load();
      this.#session?.input(input.value);
      this.#refresh();
    }, { signal });
    input.addEventListener('keydown', (event) => {
      if (event.key !== 'Enter' || event.isComposing) return;
      event.preventDefault();
      if (event.repeat) return; // a held Enter would step ~30 times a second
      this.#step(event.shiftKey ? -1 : 1);
    }, { signal });
    this.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' || !this.#isOpen) return;
      event.preventDefault();
      event.stopPropagation(); // ours: nothing else in the player should also act on it
      this.#close();
    }, { signal });
    // Reconnected with the panel still open (moved within two frames: DestroyMixin destroys an
    // element left detached longer, see node_modules/@videojs/element/dist/dev/destroy-mixin.js,
    // and a destroyed one never reconnects). Hold the controls again, restart the load the
    // disconnect aborted, and pick up the query's timers the disconnect stopped (only what was
    // still pending: a move mustn't repeat the count or lose the current match).
    if (this.#isOpen) {
      this.#holdControls();
      this.#load();
      this.#session.resume();
    }
    return true;
  }

  get #isOpen(): boolean { return !!this.#parts && !this.#parts.panel.hidden; }

  #now(): number { return this.#time.value?.currentTime ?? 0; }

  /**
   * Previous / Next: from the playhead, or from before the first match before the first play
   * (SearchSession chains quick steps while our seek lands).
   */
  #step(dir: 1 | -1): void {
    const now = this.#now();
    // Not the store's `started`: that is false at a moment a link leads to, and stays true back at the start.
    this.#session?.step(dir, now > 0 || this.#playback.value?.paused === false ? now : -Infinity);
  }

  #open(): void {
    const p = this.#parts;
    if (!p) return;
    this.removeAttribute('data-cueflag-failed');
    p.panel.hidden = false;
    p.toggle.setAttribute('aria-expanded', 'true');
    // Opening never plays: it only shows the panel and starts loading the cues.
    p.input.focus({ preventScroll: true });
    this.#holdControls();
    this.#load();
    this.#refresh();
  }

  #close(): void {
    const p = this.#parts;
    if (!p) return;
    p.input.value = '';
    this.#session?.clear();
    this.#removeTrack();
    p.status.textContent = '';
    this.removeAttribute('data-cueflag-failed'); // the next open tries again
    p.panel.hidden = true;
    p.toggle.setAttribute('aria-expanded', 'false');
    p.toggle.focus({ preventScroll: true });
    this.#releaseControls?.();
    this.#releaseControls = null;
    this.#refresh();
  }

  /**
   * While the panel is open the controls stay up (assumption A1), so the markers and the panel
   * don't fade out under someone reading or typing.
   */
  #holdControls(): void {
    if (this.#releaseControls) return;
    const store = this.#store.value as { requestControlsLock?: () => () => void } | undefined;
    this.#releaseControls = store?.requestControlsLock?.() ?? null;
  }

  /**
   * Lazy and single-flight (the loader shares one request). After a failure the panel says so and
   * stops asking: the next open tries again, not every keystroke.
   */
  #load(): void {
    const cfg = this.#config;
    const session = this.#session;
    if (!cfg || !session || session.index || this.#loading || this.hasAttribute('data-cueflag-failed')) return;
    this.#loader ??= new IndexLoader(cfg);
    const loader = this.#loader;
    this.#loading = true;
    this.#refresh();
    void loader.load().then((result) => {
      if (loader !== this.#loader) return; // disconnected meanwhile
      this.#loading = false;
      if (result.ok) {
        this.dataset.cueflagSource = result.source;
        session.setIndex(result.index);
      } else {
        this.dataset.cueflagSource = 'none';
        // Closed while it loaded: say nothing (and show nothing) now; the next open retries.
        if (result.message !== null && this.#isOpen) {
          // Visible and announced once. The input stays, so the panel doesn't collapse under focus.
          this.setAttribute('data-cueflag-failed', '');
          this.#say(result.message);
        }
      }
      this.#refresh();
    });
  }

  #seek(time: number): void {
    const controller = this.closest(PLAYER)?.querySelector('cueflag-controller') as CueflagController | null;
    if (controller && typeof controller.seekTo === 'function') controller.seekTo(time);
    else seekAndPlay(this.#store.value, time);
  }

  #changed(): void {
    this.#drawn = null; // redraw the markers in the next update, once the duration is known
    this.requestUpdate();
    this.#refresh();
  }

  /**
   * Replaces the status region's text. The region is always in the page (outside the panel, never
   * display: none), so a change is announced; the same message twice gets a trailing no-break
   * space, so it changes and is announced again.
   */
  #say(text: string): void {
    const status = this.#parts?.status;
    if (!status) return;
    status.textContent = status.textContent === text ? `${text}\u00a0` : text;
  }

  /** The counter, the loading note and Previous / Next, from the session and the playhead. */
  #refresh(): void {
    const p = this.#parts;
    const session = this.#session;
    if (!p || !session || !this.#config) return;
    const loadingNote = this.#loading && session.query.trim() !== '';
    const text = loadingNote ? (this.#config.i18n.loading ?? '…') : session.counter(this.#now());
    if (p.count.textContent !== text) p.count.textContent = text;
    p.count.toggleAttribute('data-loading', loadingNote);
    const none = !session.starts.length;
    if (p.prev.disabled !== none) p.prev.disabled = none;
    if (p.next.disabled !== none) p.next.disabled = none;
  }

  #removeTrack(): void {
    this.#track?.remove();
    this.#track = null;
    this.#drawn = null;
  }

  protected override update(changed: PropertyValues): void {
    super.update(changed);
    const session = this.#session;
    if (!session || !this.isConnected) return;
    this.#refresh();

    // Markers wait for the duration (with preload="none", until playback starts), and are redrawn
    // when the matches or the duration change. Each draw replaces the track (decision 43).
    const duration = this.#time.value?.duration ?? 0;
    const store = this.#store.value;
    if (!store || !session.index) return;
    if (this.#drawn && this.#drawn.matches === session.matches && this.#drawn.duration === duration) return;
    this.#track?.remove();
    this.#track = null;
    this.#drawn = { matches: session.matches, duration };
    const cues = markerRanges(session.index.cues, session.matches, duration);
    if (cues.length) this.#track = store.addTextTrack({ kind: 'metadata', label: TRACK, cues });
  }
}

customElements.define('cueflag-search', CueflagSearch);
