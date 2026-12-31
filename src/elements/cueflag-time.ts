import { seekPaired, warnUnpaired } from './pair';
import { seconds } from '../lib/transcript';

/**
 * [cueflag_time] (decision 49): the stamp button (keyboard and screen readers) and a click anywhere
 * on the content seek the paired player and play. Nothing here scrolls the page or moves focus:
 * the reader stays where they are, and can pop the video out with picture-in-picture.
 */
export class CueflagTime extends HTMLElement {
  #off: AbortController | null = null;

  connectedCallback(): void {
    this.#off?.abort();
    this.#off = new AbortController();
    this.addEventListener('click', (e) => {
      const target = e.target as Element;
      const stamp = target.closest('.cueflag-time-stamp');
      // The author's own links and controls inside the content keep their behaviour.
      const control = target.closest('a, button, input, select, textarea, label, summary, [contenteditable]');
      if (control && control !== stamp) return;
      // Selecting words in the content isn't asking to play them.
      if (!stamp && selecting(this)) return;
      const time = seconds(this.getAttribute('time'));
      if (time === null) return;
      if (!seekPaired(this, time)) warnUnpaired(this);
    }, { signal: this.#off.signal });
  }

  disconnectedCallback(): void {
    this.#off?.abort();
    this.#off = null;
  }
}

/** Whether the reader has selected text inside `el` (a drag, not a click). */
export function selecting(el: Element): boolean {
  const sel = el.ownerDocument.getSelection();
  return !!sel && !sel.isCollapsed && sel.rangeCount > 0 && sel.getRangeAt(0).intersectsNode(el);
}

if (!customElements.get('cueflag-time')) customElements.define('cueflag-time', CueflagTime);
