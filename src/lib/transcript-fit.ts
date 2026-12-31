export interface FitInput {
  /** The body's top, from getBoundingClientRect(), once it's shown. */
  top: number;
  /** The viewport's height (innerHeight: the dynamic viewport on phones). */
  viewport: number;
  /** The toggle bar's height, with the border above it. */
  bar: number;
  /** What is under the body in the box: the strip with the drag corner, and the border. */
  foot?: number;
  /** One rem in px. */
  rem: number;
}

/**
 * An open transcript's body height (decision 50): from its top to the bottom of the viewport, less
 * a 1rem margin and what is under it in the box, at least 12rem, and at most the viewport less those. When the viewport
 * is too short for both, the cap wins: the box never runs off the screen.
 */
export function fitHeight({ top, viewport, bar, foot = 0, rem }: FitInput): number {
  const r = Number.isFinite(rem) && rem > 0 ? rem : 16;
  const cap = viewport - bar - foot;
  const room = viewport - top - foot - r;
  return Math.max(0, Math.round(Math.min(cap, Math.max(12 * r, room))));
}

/** Whether a box's bottom is below the viewport (half a pixel of rounding slack). */
export const offScreen = (bottom: number, viewport: number): boolean => bottom > viewport + 0.5;

/**
 * Whether a scroll event on the body box was the reader's: its scrollTop isn't the one we last
 * set (read back after setting, so a clamp or a rounding doesn't count). That covers the wheel,
 * keys (PageDown on a stamp too), the scrollbar, middle-click autoscroll and find in page.
 */
export const readerScrolled = (scrollTop: number, ours: number): boolean => Math.abs(scrollTop - ours) > 1;

interface Box { top: number; height: number }

/**
 * What following keeps in view: the live paragraph, unless it's taller than 60 % of the box (a
 * short box on a phone), when the live piece is followed instead, so the words being spoken stay
 * on screen.
 */
export const followBox = <T extends Box>(para: T, piece: T | null, clientHeight: number): T =>
  piece && para.height > clientHeight * 0.6 ? piece : para;

/**
 * A resize to ignore while open: the width is the same and the height moved by less than 120px,
 * a phone's toolbar showing or hiding as the reader scrolls. Re-fitting then would make the box
 * jump under them.
 */
export const toolbarResize = (before: { w: number; h: number }, after: { w: number; h: number }): boolean =>
  before.w === after.w && Math.abs(before.h - after.h) < 120;

/**
 * What a resize does to an open, fitted box. On a touch screen, a height-only change under 120px
 * is its toolbar showing or hiding as the reader scrolls: re-fitting would make the box jump, so
 * it is only capped (capHeight()). Anything else, and any resize with a mouse (a desktop window
 * made a little shorter), fits it again.
 */
export const resizeAction = (before: { w: number; h: number }, after: { w: number; h: number }, coarse: boolean): 'refit' | 'cap' =>
  coarse && toolbarResize(before, after) ? 'cap' : 'refit';

/** The box's height after a toolbar resize: unchanged, or less, never more than the viewport less the bar. */
export const capHeight = (current: number, viewport: number, bar: number): number => Math.max(0, Math.min(current, Math.round(viewport - bar)));

/** The shortest a reader can drag the box: about three lines. */
export const MIN_HEIGHT = 96;

/** The height a drag asks for, kept between MIN_HEIGHT and the whole transcript (`content`). */
export const dragHeight = (wanted: number, content: number): number => Math.round(Math.max(MIN_HEIGHT, Math.min(wanted, Math.max(content, MIN_HEIGHT))));

/** Within this many px of an edge of the screen, dragging scrolls the page. */
const EDGE = 48;

/**
 * How fast to scroll, in px a second, with the pointer at `y`: 0 away from the edges, up to 600 at
 * or past one. Only the way it was dragged from `from`, and only nearer the edge than that: a box
 * that opened down to the bottom edge starts its drag there, where the first few px must be slow and
 * moving up mustn't scroll down.
 */
export function edgeSpeed(y: number, from: number, top: number, bottom: number): number {
  const near = (distance: number, start: number): number => {
    const zone = Math.max(8, Math.min(EDGE, start));
    return distance >= zone ? 0 : (600 * (zone - Math.max(0, distance))) / zone;
  };
  if (y > from) return near(bottom - y, bottom - from);
  return y < from ? 0 - near(y - top, from - top) : 0;
}
