/** The elements as this uses them (fakes in the tests). */
export interface FocusPlayer extends EventTarget {
  querySelector(selector: string): { focus(options?: FocusOptions): void } | null;
  contains(node: Node | null): boolean;
}

const CLOSE = 'media-error-dialog media-dialog-close';

/**
 * Video.js's error dialog puts the focus on its button as it opens, and the browser scrolls to it: a
 * video that can't load pulled the whole page down to itself, and the keyboard with it, before the
 * visitor had done anything. Here it takes the focus only from a viewer who is using that player, and
 * never scrolls. Otherwise the message simply shows, and its button is reached with Tab or a click.
 */
export function calmErrorFocus(player: FocusPlayer, active: () => Node | null = () => document.activeElement): () => void {
  const button = player.querySelector(CLOSE);
  if (!button) return () => {};
  const undo = new AbortController();
  let used = false;
  for (const type of ['pointerdown', 'keydown']) player.addEventListener(type, () => { used = true; }, { capture: true, signal: undo.signal });
  const focus = button.focus; // the element's own, from its prototype
  button.focus = (options) => {
    if (used || player.contains(active())) focus.call(button, { ...options, preventScroll: true });
  };
  return () => {
    undo.abort();
    delete (button as { focus?: unknown }).focus;
  };
}
