import { dragHeight, edgeSpeed, MIN_HEIGHT } from '../lib/transcript-fit';

/** An arrow key's step. */
const STEP = 40;

/** What scrolls the page around `el`: a scrolling ancestor (FluentCommunity's portal has one), else the document. */
function scrollerOf(el: HTMLElement): HTMLElement {
  for (let up = el.parentElement; up && up !== document.body; up = up.parentElement) {
    if (/auto|scroll/.test(getComputedStyle(up).overflowY) && up.scrollHeight > up.clientHeight) return up;
  }
  return (document.scrollingElement as HTMLElement | null) ?? document.documentElement;
}

export interface ResizeHandle { root: HTMLElement; stop(): void; /** The box or its words changed: say its height again. */ describe(): void }

/**
 * The strip under an open transcript, with the corner to drag: down for a taller box, up for a
 * shorter one. From 6rem to the whole transcript, never past its last line. An open box reaches the
 * bottom of the screen already, so holding the pointer near an edge of it scrolls the page along.
 * By keyboard it is a separator: Up and Down, Home and End. A mouse, a finger or a pen all drag it.
 */
export function resizeHandle(body: HTMLElement, label: string, signal: AbortSignal, sized: (height: number) => void): ResizeHandle {
  const root = document.createElement('div');
  root.className = 'cueflag-transcript-resize';
  root.tabIndex = 0;
  root.setAttribute('role', 'separator');
  root.setAttribute('aria-orientation', 'horizontal');
  root.setAttribute('aria-label', label);
  root.setAttribute('aria-controls', body.id);
  root.innerHTML = '<svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16"><path fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" d="M14 4 4 14M14 9l-5 5"/></svg>';

  let drag: { id: number; y: number; from: number; grip: number; frame: number; at: number; scroller: HTMLElement; anchor: string } | null = null;

  const set = (height: number): void => {
    const next = dragHeight(height, body.scrollHeight); // a box taller than its words: its own height
    if (Math.abs(next - body.offsetHeight) >= 1) sized(next);
  };
  const describe = (): void => {
    const room = body.scrollHeight - MIN_HEIGHT;
    const now = room > 0 ? Math.round((100 * (body.offsetHeight - MIN_HEIGHT)) / room) : 100;
    root.setAttribute('aria-valuenow', String(Math.min(100, Math.max(0, now))));
  };
  const follow = (): void => { if (drag) set(drag.y - drag.grip - body.getBoundingClientRect().top); };

  /** The browser's scroll anchoring would scroll by the box's growth as well, on top of ours: off for the drag. */
  const scrollWith = (scroller: HTMLElement): { scroller: HTMLElement; anchor: string } => {
    const anchor = scroller.style.overflowAnchor;
    scroller.style.overflowAnchor = 'none';
    return { scroller, anchor };
  };

  /** Near an edge of what scrolls, scroll a little each frame, and let the box follow the pointer. */
  const tick = (now: number): void => {
    if (!drag) return;
    const ms = drag.at ? Math.min(50, now - drag.at) : 0;
    drag.at = now;
    const s = drag.scroller;
    const box = s === document.scrollingElement || s === document.documentElement ? { top: 0, bottom: window.innerHeight } : s.getBoundingClientRect();
    const by = Math.round((edgeSpeed(drag.y, drag.from, Math.max(0, box.top), Math.min(window.innerHeight, box.bottom)) * ms) / 1000);
    const height = body.offsetHeight;
    // Not once the box is as tall or as short as it goes.
    if (by && dragHeight(height + by, body.scrollHeight) !== height) {
      // Taller first: at the end of the page, that is what makes room to scroll.
      if (by > 0) set(height + by);
      const scroller = scrollerOf(root); // a short lesson's scroller only overflows once the box has grown
      if (scroller !== drag.scroller) {
        drag.scroller.style.overflowAnchor = drag.anchor;
        Object.assign(drag, scrollWith(scroller));
      }
      drag.scroller.scrollBy({ top: by, behavior: 'instant' });
      follow();
    }
    drag.frame = requestAnimationFrame(tick);
  };
  const stop = (): void => {
    if (!drag) return;
    cancelAnimationFrame(drag.frame);
    if (root.hasPointerCapture(drag.id)) root.releasePointerCapture(drag.id);
    drag.scroller.style.overflowAnchor = drag.anchor;
    drag = null;
    root.removeAttribute('data-dragging');
  };

  root.addEventListener('pointerdown', (e) => {
    if (e.button !== 0 || !e.isPrimary) return;
    stop();
    e.preventDefault(); // no text selection
    root.focus({ preventScroll: true });
    root.setPointerCapture(e.pointerId);
    drag = { id: e.pointerId, y: e.clientY, from: e.clientY, grip: e.clientY - body.getBoundingClientRect().bottom, frame: 0, at: 0, ...scrollWith(scrollerOf(root)) };
    root.setAttribute('data-dragging', '');
  }, { signal });
  root.addEventListener('pointermove', (e) => {
    if (!drag || e.pointerId !== drag.id || e.clientY === drag.y) return;
    drag.y = e.clientY;
    if (!drag.frame) drag.frame = requestAnimationFrame(tick); // from the first move: a press alone scrolls nothing
    follow();
  }, { signal });
  for (const type of ['pointerup', 'pointercancel', 'lostpointercapture'] as const) {
    root.addEventListener(type, (e) => { if (e.pointerId === drag?.id) stop(); }, { signal }); // not a second finger's
  }
  root.addEventListener('keydown', (e) => {
    if (e.altKey || e.ctrlKey || e.metaKey) return;
    const now = body.offsetHeight;
    const to = { ArrowDown: now + STEP, ArrowUp: now - STEP, Home: 0, End: Infinity }[e.key];
    if (to === undefined) return;
    e.preventDefault();
    set(to);
    root.scrollIntoView({ block: 'nearest', behavior: 'instant' });
  }, { signal });
  signal.addEventListener('abort', stop);
  return { root, stop, describe };
}
