import type { ProgressStrings } from '../lib/config';

/** How long the chip stays: "Resumed at 12:34 · Start over" (plan Q7). */
export const CHIP_MS = 8000;
/** How long the fade-out takes (cueflag.css: .cueflag-resume--leaving), unless motion is reduced. */
export const FADE_MS = 200;
/** How long the empty status region is in the page before its text: one added with its text isn't reliably read out. */
const ANNOUNCE_DELAY_MS = 150;
/** Kept from the player: a tap would play or pause it, Space or k would too. */
const CONTAINED = ['pointerdown', 'pointerup', 'click', 'dblclick', 'keydown', 'keyup'];

export interface ResumeChip {
  /** Whether the chip is showing (a fading one is not). */
  readonly visible: boolean;
  /** Shows "Resumed at <time>" and a button that calls `onStartOver`, then goes away. */
  show(time: string, onStartOver: () => void): void;
  hide(): void;
}

export interface ChipDeps {
  doc?: Document;
  reducedMotion?: () => boolean;
  /** Where focus goes when the chip goes with it: the container, unless that can't take it. */
  focusOn?: () => HTMLElement | null;
}

/**
 * The resume chip, in the player's container: a `role="status"` region with the text and a
 * "Start over" button. It goes after CHIP_MS, on Start over, or when the tracker hides it (a seek).
 * Text goes in with textContent only. When it goes while focus is inside it, focus moves to the
 * container (the player), so a keyboard user isn't dropped on the page. The fade is CSS; with
 * reduced motion it is removed at once.
 */
export function createResumeChip(container: Element, i18n: ProgressStrings, deps: ChipDeps = {}): ResumeChip {
  const doc = deps.doc ?? document;
  const reducedMotion = deps.reducedMotion ?? (() => !!globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches);
  let root: HTMLElement | null = null;
  let announce: ReturnType<typeof setTimeout> | null = null;
  let expire: ReturnType<typeof setTimeout> | null = null;
  let fade: ReturnType<typeof setTimeout> | null = null;
  /** The 8 s run down while the chip has focus or the pointer (WCAG 2.2.1): when it started, and what was left. */
  let expireStart = 0;
  let remaining = CHIP_MS;
  let holds = 0;

  const clear = (timer: ReturnType<typeof setTimeout> | null) => { if (timer !== null) clearTimeout(timer); return null; };

  const drop = (el: HTMLElement) => {
    fade = clear(fade);
    el.remove();
  };

  const chip: ResumeChip = {
    get visible() { return root !== null; },

    show(time, onStartOver) {
      chip.hide();
      // A previous chip may still be fading out: it goes now.
      fade = clear(fade);
      for (const old of Array.from((container as ParentNode).children ?? [])) {
        if (old.classList?.contains('cueflag-resume')) old.remove();
      }
      const el = doc.createElement('div');
      el.className = 'cueflag-resume';
      el.setAttribute('role', 'status');
      const text = doc.createElement('span');
      text.className = 'cueflag-resume-text';
      const button = doc.createElement('button');
      button.type = 'button';
      button.className = 'cueflag-resume-start';
      button.textContent = i18n.startOver;
      button.addEventListener('click', () => {
        onStartOver();
        chip.hide();
      });
      for (const type of CONTAINED) el.addEventListener(type, (event) => event.stopPropagation());
      // Time to read it and reach the button: the countdown waits while it has focus or the pointer.
      const hold = () => {
        if (holds++ > 0 || expire === null) return;
        remaining = Math.max(0, remaining - (Date.now() - expireStart));
        expire = clear(expire);
      };
      const release = () => {
        if (holds === 0 || --holds > 0 || root !== el) return;
        expireStart = Date.now();
        expire = setTimeout(() => chip.hide(), remaining);
      };
      el.addEventListener('focusin', hold);
      el.addEventListener('pointerenter', hold);
      el.addEventListener('focusout', release);
      el.addEventListener('pointerleave', release);
      el.append(text, button);
      container.append(el);
      root = el;
      announce = setTimeout(() => {
        announce = null;
        text.textContent = i18n.resumed.replace(/%(?:1\$)?s/, () => time);
      }, ANNOUNCE_DELAY_MS);
      holds = 0;
      remaining = CHIP_MS;
      expireStart = Date.now();
      expire = setTimeout(() => chip.hide(), CHIP_MS);
    },

    hide() {
      announce = clear(announce);
      expire = clear(expire);
      const el = root;
      if (!el) return;
      root = null;
      const active = doc.activeElement;
      if (active && el.contains(active)) (deps.focusOn ? deps.focusOn() : container as HTMLElement)?.focus?.({ preventScroll: true });
      if (reducedMotion()) { drop(el); return; }
      el.classList.add('cueflag-resume--leaving');
      fade = setTimeout(() => drop(el), FADE_MS);
    },
  };
  return chip;
}
