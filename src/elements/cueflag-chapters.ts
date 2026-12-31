import { UIElement, selectTime, type MenuRadioGroupElement, type PropertyValues } from '@videojs/html';
import { activeChapterIndex, chaptersWithin } from '../lib/chapters';
import { PlayerController } from './player';
import { PLAYER } from '../lib/player-tag';

/**
 * Wraps the server-rendered chapter menu, a `<media-menu-radio-group>` whose
 * items' `value`s are start times in seconds. Seeks on choice, checks the
 * chapter under the playhead, and scrolls it into view when the menu opens.
 * Chapters at or past the video's duration are hidden and disabled; the menu's
 * keyboard navigation skips hidden items.
 */
export class CueflagChapters extends UIElement {
  readonly #store = new PlayerController(this);
  readonly #time = new PlayerController(this, selectTime);
  #group: MenuRadioGroupElement | null = null;
  /** Radio items and their start times, sorted ascending (`activeChapterIndex` needs that). */
  #items: HTMLElement[] = [];
  #starts: number[] = [];
  /** The duration the items' visibility was last set for; NaN forces a pass. */
  #duration = NaN;
  #active = -1;
  #disconnect: AbortController | null = null;

  override connectedCallback(): void {
    super.connectedCallback();
    if (this.destroyed) return;
    this.#disconnect = new AbortController();
    const signal = this.#disconnect.signal;
    // The radio group fires a bubbling `value-change` only for a viewer's
    // choice (pointer or Enter/Space), never when `value` is set from code,
    // so the playhead moving the check below can't seek.
    this.addEventListener('value-change', this.#onChoose, { signal });
    this.addEventListener('open-change', this.#onOpenChange, { signal });
    this.#read();
    if (!this.#items.length && document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', () => { this.#read(); this.requestUpdate(); }, { once: true, signal });
    }
  }

  override disconnectedCallback(): void {
    this.#disconnect?.abort();
    this.#disconnect = null;
    super.disconnectedCallback();
  }

  #read(): void {
    this.#group = this.querySelector('media-menu-radio-group');
    const items = [...this.querySelectorAll<HTMLElement>('media-menu-radio-item[value]')]
      .map((el) => ({ el, start: Number(el.getAttribute('value')) }))
      .filter(({ start }) => Number.isFinite(start))
      .sort((a, b) => a.start - b.start);
    this.#items = items.map(({ el }) => el);
    this.#starts = items.map(({ start }) => start);
    this.#duration = NaN;
  }

  /**
   * Hides and disables the items that start at or past `duration`. Until the
   * duration is known every item stays available: choosing one starts playback,
   * which loads it.
   */
  #applyDuration(duration: number): void {
    const known = Number.isFinite(duration) && duration > 0;
    const all = this.#items.map((el, i) => ({ el, startTime: this.#starts[i] }));
    const within = new Set(known ? chaptersWithin(all, duration) : all);
    for (const item of all) {
      const out = !within.has(item);
      item.el.hidden = out;
      if ('disabled' in item.el) (item.el as HTMLElement & { disabled: boolean }).disabled = out;
    }
  }

  readonly #onChoose = (event: Event): void => {
    const store = this.#store.value;
    if (!store || !this.#group || event.target !== this.#group) return;
    const time = Number((event as CustomEvent<{ value: string }>).detail.value);
    if (!Number.isFinite(time)) return;
    // This choice is the place to start from: the page's first play must not resume over it.
    (this.closest(PLAYER)?.querySelector('cueflag-controller') as { skipResume?: () => void } | null)?.skipResume?.();
    // Seek and play in the same task: a play() after an awaited seek can fall
    // outside iOS Safari's user-gesture window.
    store.seek(time).catch(() => {});
    store.play().catch(() => {});
  };

  /** `open-change` fires from `<media-menu>` before it opens; centre the checked chapter once it has. */
  readonly #onOpenChange = (event: Event): void => {
    const { detail, target } = event as CustomEvent<{ open: boolean }>;
    if (!detail?.open || !(target instanceof Element) || target.localName !== 'media-menu') return;
    requestAnimationFrame(() => {
      const item = this.#items[this.#active];
      const content = item?.closest<HTMLElement>('media-menu-content');
      if (!item || !content) return;
      // Layout offsets, not client rects: the popup may still be scaling in.
      let top = 0;
      let el: Element | null = item;
      while (el instanceof HTMLElement && el !== content) { top += el.offsetTop; el = el.offsetParent; }
      if (el !== content) return; // content isn't the items' containing block; leave the scroll alone
      content.scrollTop = top - (content.clientHeight - item.offsetHeight) / 2;
    });
  };

  protected override update(changed: PropertyValues): void {
    super.update(changed);
    if (!this.#group) return;
    const duration = this.#time.value?.duration ?? 0;
    if (duration !== this.#duration) {
      this.#duration = duration;
      this.#applyDuration(duration);
    }
    this.#active = activeChapterIndex(this.#starts, this.#time.value?.currentTime ?? 0);
    // The item's own value string, so "221.0" still matches. No chapter yet
    // (the playhead is before the first): '' matches no item.
    const value = this.#items[this.#active]?.getAttribute('value') ?? '';
    if (this.#group.value !== value) this.#group.value = value;
  }
}

customElements.define('cueflag-chapters', CueflagChapters);
