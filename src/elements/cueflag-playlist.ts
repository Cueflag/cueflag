import { parseConfig } from '../lib/config';
import { parseMoment } from '../lib/moment';
import { answerFor, countText, nextPlayable, seenOf } from '../lib/playlist';
import { formatClock } from '../lib/progress';
import { ProgressStore } from '../lib/progress-store';
import { isEmbed } from './embed';
import { controllerOf, mediaOf } from './pair';

const ITEM = '.cueflag-playlist-item';
const PICK = '.cueflag-playlist-pick';

/**
 * A playlist (Playlist::view()): one player at a time, and a list to choose from. A player is in a
 * <template> until its video is chosen, so eighteen videos cost the page one. From then on it stays,
 * hidden while another is shown, and a video chosen again carries on where it was.
 */
export class CueflagPlaylist extends HTMLElement {
  #off: AbortController | null = null;
  #current = 0;
  #store: ProgressStore | null = null;
  readonly #left = new WeakMap<HTMLElement, number>(); // when each was put away

  connectedCallback(): void {
    this.#off?.abort();
    this.#off = new AbortController();
    const { signal } = this.#off;
    this.addEventListener('click', (e) => {
      const pick = (e.target as Element).closest(PICK);
      const index = pick ? this.#picks.indexOf(pick as HTMLElement) : -1;
      if (index >= 0) this.open(index, true, false);
    }, { signal });
    this.addEventListener('cueflag:ended', (e) => this.#ended(e.target as Element), { signal });
    // Media events don't bubble, but they are captured on the way down.
    this.addEventListener('play', (e) => {
      const index = this.#indexOf(e.target as Element);
      if (index < 0 || index === this.#current) return;
      // hls.js, starting a stream, may play it once more just after it was stopped; YouTube and Vimeo play
      // whenever they have loaded, and nobody can start one that isn't shown. It stays away. Otherwise it is
      // the viewer, from picture-in-picture or a media key: that video is back.
      if (isEmbed(e.target as Element) || performance.now() - (this.#left.get(this.#panels[index]) ?? 0) < 2000) (e.target as HTMLMediaElement).pause();
      else this.open(index, false);
    }, { signal, capture: true });
    this.addEventListener('durationchange', (e) => this.#length(e.target as HTMLMediaElement), { signal, capture: true });
    window.addEventListener('hashchange', () => this.#follow(), { signal });
    signal.addEventListener('abort', answerFor((id) => this.#reveal(id)));
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => this.#start(), { once: true, signal });
    else this.#start();
  }

  disconnectedCallback(): void {
    this.#off?.abort();
    this.#off = null;
  }

  get #panels(): HTMLElement[] { return [...this.querySelectorAll<HTMLElement>(ITEM)]; }
  get #picks(): HTMLElement[] { return [...this.querySelectorAll<HTMLElement>(PICK)]; }

  #indexOf(el: Element): number {
    const panel = el.closest<HTMLElement>(ITEM);
    return panel ? this.#panels.indexOf(panel) : -1;
  }

  #start(): void {
    this.#current = Math.max(0, this.#panels.findIndex((p) => !p.hidden));
    this.#mark();
    this.#follow();
  }

  /** Shows one video in place of the one showing, and plays it if asked. `say`: a screen reader is told which. */
  open(index: number, play: boolean, say = true): void {
    const panel = this.#panels[index];
    const old = this.#panels[this.#current];
    if (!panel) return;
    if (panel !== old) {
      const focused = old?.contains(document.activeElement) === true;
      if (old) this.#putAway(old);
      this.#current = index;
      panel.hidden = false;
      const template = panel.querySelector<HTMLTemplateElement>(':scope > template');
      if (template) template.replaceWith(document.importNode(template.content, true));
      this.#picks.forEach((pick, i) => {
        if (i === index) pick.setAttribute('aria-current', 'true');
        else pick.removeAttribute('aria-current');
      });
      const count = this.querySelector('.cueflag-playlist-count');
      if (count) count.textContent = countText(this.dataset.count ?? '', index + 1, this.#picks.length);
      this.#scrollTo(this.#picks[index]);
      if (focused) this.#picks[index]?.focus({ preventScroll: true }); // not lost with the player it was in
      const status = this.querySelector('.cueflag-playlist-status');
      if (status) status.textContent = say ? `${this.#picks[index]?.querySelector('.cueflag-playlist-name')?.textContent ?? ''}, ${count?.textContent ?? ''}` : '';
      this.#mark();
    }
    if (play) controllerOf(panel)?.play(() => !panel.hidden && this.isConnected);
  }

  #putAway(panel: HTMLElement): void {
    controllerOf(panel)?.pausePlayback();
    if (document.fullscreenElement && panel.contains(document.fullscreenElement)) void document.exitFullscreen().catch(() => {});
    panel.hidden = true;
    this.#left.set(panel, performance.now());
  }

  /** The list scrolls to it, never the page. */
  #scrollTo(pick: HTMLElement | undefined): void {
    const list = this.querySelector<HTMLElement>('.cueflag-playlist-list');
    if (!list || !pick) return;
    const [box, row] = [list.getBoundingClientRect(), pick.getBoundingClientRect()];
    if (row.top < box.top) list.scrollTop -= box.top - row.top;
    else if (row.bottom > box.bottom) list.scrollTop += row.bottom - box.bottom;
  }

  /** A video ended: it is watched, and the next one follows. */
  #ended(from: Element): void {
    const index = this.#indexOf(from);
    const pick = this.#picks[index];
    if (!pick) return;
    this.#watched(pick, { done: true, share: 1 });
    const next = nextPlayable(this.#picks.map((p) => p.dataset.player !== undefined), index);
    if (index !== this.#current || next < 0 || !this.hasAttribute('data-next')) return;
    const kind = mediaOf(this.#panels[index])?.localName;
    // Once what follows the end is done (back to start, a last progress report).
    setTimeout(() => {
      if (!this.isConnected || this.#current !== index || mediaOf(this.#panels[index])?.paused === false) return;
      this.open(next, false);
      const media = mediaOf(this.#panels[next]);
      // YouTube and Vimeo are asked for nothing before the viewer has played something of theirs here.
      if (media && (!isEmbed(media) || media.localName === kind)) this.open(next, true);
    }, 0);
  }

  /** Marks what has been watched: the server's word for a member is in the page, and this browser adds its own. */
  #mark(): void {
    if (!this.#store) { // a refused video, or one that isn't resumed, has no progress settings: the first that has
      for (const script of this.querySelectorAll('cueflag-controller > script[type="application/json"]')) {
        const { progress } = parseConfig(script.textContent);
        if (progress) { this.#store = new ProgressStore({ site: progress.site, account: progress.account }); break; }
      }
    }
    for (const pick of this.#picks) {
      const entry = pick.dataset.media ? this.#store?.get(pick.dataset.media) ?? null : null;
      const seen = seenOf(entry);
      if (seen) this.#watched(pick, seen);
      const time = pick.querySelector('.cueflag-playlist-time');
      if (time && !time.textContent && entry && entry.dur > 0) time.textContent = formatClock(entry.dur / 10);
    }
  }

  #watched(pick: HTMLElement, { done, share }: { done: boolean; share: number }): void {
    const mark = pick.querySelector<HTMLElement>('.cueflag-playlist-seen');
    if (done && mark) mark.hidden = false;
    const over = mark?.hidden === false;
    if (over) pick.style.removeProperty('--cueflag-watched');
    else if (share > Number(pick.style.getPropertyValue('--cueflag-watched') || 0)) pick.style.setProperty('--cueflag-watched', share.toFixed(3));
  }

  /** A length the server didn't know, once the video says it. */
  #length(media: HTMLMediaElement): void {
    const time = this.#picks[this.#indexOf(media)]?.querySelector('.cueflag-playlist-time');
    if (time && !time.textContent && Number.isFinite(media.duration) && media.duration > 0) time.textContent = formatClock(media.duration);
  }

  /** The address names a video of this playlist: "#intro", or "#intro&t=1:20". */
  #follow(): void {
    const { hash } = window.location;
    const moment = parseMoment(hash);
    if (moment) { this.#reveal(moment.id); return; } // its player goes to the moment
    let id = hash.slice(1).toLowerCase();
    try { id = decodeURIComponent(id); } catch { return; }
    if (this.#reveal(id)) this.scrollIntoView({ block: 'nearest' });
  }

  #reveal(id: string): boolean {
    const index = id === '' ? -1 : this.#picks.findIndex((p) => p.dataset.player?.toLowerCase() === id);
    if (index < 0) return false;
    if (index !== this.#current) this.open(index, false);
    return true;
  }
}

if (!customElements.get('cueflag-playlist')) customElements.define('cueflag-playlist', CueflagPlaylist);
