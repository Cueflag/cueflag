import type { SignedStrings } from '../lib/config';
import type { NoticeKind, SignedNotice } from './signed-playback';

/** How long the empty status region is in the page before its text: one added with its text isn't reliably read out. */
const ANNOUNCE_DELAY_MS = 150;

/** Kept from the player: a tap would play or pause it, Space or k would too, through the notice. */
const CONTAINED = ['pointerdown', 'pointerup', 'click', 'dblclick', 'keydown', 'keyup'];

/**
 * The notice a signed player shows when its session can't go on (design §7): "Session expired.
 * Reload the page to keep watching." (or the denied or login text) and a Reload button, over the
 * video and its controls, in the player's <media-container>. Made on first use, then shown and
 * hidden. Text goes in with textContent only. Focus isn't moved: the status region announces it.
 */
export function createNotice(container: Element, i18n: SignedStrings): SignedNotice {
  let box: HTMLElement | null = null;
  let text: HTMLElement | null = null;
  let timer: ReturnType<typeof setTimeout> | null = null;

  const make = (): HTMLElement => {
    const root = document.createElement('div');
    root.className = 'cueflag-expired';
    text = document.createElement('div');
    text.className = 'cueflag-expired-text';
    text.setAttribute('role', 'status');
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'cueflag-expired-reload';
    button.textContent = i18n.reload;
    button.addEventListener('click', () => location.reload());
    for (const type of CONTAINED) root.addEventListener(type, (event) => event.stopPropagation());
    root.append(text, button);
    return root;
  };

  return {
    show(kind: NoticeKind): void {
      box ??= make();
      if (box.parentNode !== container) container.append(box);
      box.hidden = false;
      const message = i18n[kind];
      if (timer !== null) clearTimeout(timer);
      timer = setTimeout(() => {
        timer = null;
        if (text && text.textContent !== message) text.textContent = message;
      }, ANNOUNCE_DELAY_MS);
    },
    clear(): void {
      if (timer !== null) clearTimeout(timer);
      timer = null;
      if (!box) return;
      box.hidden = true;
      if (text) text.textContent = '';
    },
  };
}
