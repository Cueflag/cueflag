/**
 * The sticky mini player of one player (Phase 2 plan Task 11; Q9, Q10, R8): while it plays and its
 * wrapper scrolls under half out of view, the wrapper gets `data-cueflag-stuck` and CSS turns the
 * `<video-player>` into a fixed mini player. Nothing is moved in the DOM, so the media, its source,
 * tracks, the transcript pairing and focus stay where they are. The wrapper keeps its place with
 * `aspect-ratio: 16 / 9` in CSS (the skin's container is that ratio), so the page doesn't jump and
 * a resize while stuck is followed.
 *
 * The pure decisions are in lib/sticky.ts; this gathers the facts (the observer, the viewport width,
 * fullscreen, picture-in-picture, the media's events) and applies the answer. Only the most recently
 * played player on the page may be stuck. Stuck, a pause leaves it stuck (the plan's close and back
 * buttons are how it leaves); it leaves when scrolled back, closed, another player plays, or a gate shuts.
 *
 * The title bar ("Back to video", "Close mini player") is made here, inside the wrapper and outside
 * the skin, and only shows while stuck (CSS). Text goes in with textContent only.
 *
 * Focus: sticking never moves it, nor does unsticking by scrolling. Closing moves it to the play
 * button, in its place, if it was in the mini player; so does anything that takes the title bar away
 * with focus in it.
 */
import type { StickyStrings } from '../lib/config';
import type { SignedNotice } from './signed-playback';
import {
  MostRecent, THRESHOLDS, WIDE_QUERY, escapeCloses, focusTarget, nextDismissed, shouldStick, visibleRatio, type Gates, type SeenEntry,
} from '../lib/sticky';

export const STUCK = 'data-cueflag-stuck';
/** On the wrapper while sticky is on: PHP prints it, and an integration (FluentCommunity's portal) may remove it to switch sticky off for that player. */
export const ENABLED = 'data-cueflag-sticky';

/** The media element as sticky uses it (a fake in the tests). */
export interface StickyMedia extends EventTarget {
  readonly paused: boolean;
  readonly ended: boolean;
  pause(): void;
  /** Safari's picture-in-picture and fullscreen. */
  readonly webkitPresentationMode?: string;
  readonly webkitDisplayingFullscreen?: boolean;
}

export interface Sticky {
  readonly stuck: boolean;
  /** The signed player's session notice is showing (or gone): no mini player carries it. */
  setExpired(expired: boolean): void;
  /** The viewer took over a muted autoplay: if it plays, it is now the player played last. */
  engaged(): void;
  stop(): void;
}

export interface StickyDeps {
  wrapper: HTMLElement;
  media: StickyMedia;
  strings: StickyStrings;
  /** The video's name for the title bar: its title if it has one, else the label. */
  label(): string;
  /** The skin's play button, to give focus to when the mini player closes. */
  playButton(): HTMLElement | null;
  /** The player's container, for focus when there is no play button. */
  container(): HTMLElement | null;
  /** The signed notice is already showing when this is made (a reconnect). */
  expired?: boolean;
  /** True while what plays is a muted autoplay nobody asked for: it never becomes a mini player. */
  preview?(): boolean;
  /** Page-wide: the one player that may be stuck. */
  recent: MostRecent<object>;
  doc?: Document;
  /** Calls `seen` with the wrapper's visible share; returns the unsubscribe. Default: IntersectionObserver (root null). */
  observe?(target: Element, seen: (entry: SeenEntry) => void): () => void;
  /** Calls `changed` when the wrapper's `data-cueflag-sticky` changes; returns the unsubscribe. */
  watchEnabled?(target: Element, changed: () => void): () => void;
  matchMedia?(query: string): { matches: boolean; addEventListener(type: 'change', fn: () => void): void; removeEventListener(type: 'change', fn: () => void): void };
  reducedMotion?(): boolean;
}

const MEDIA_EVENTS = ['play', 'pause', 'ended', 'enterpictureinpicture', 'leavepictureinpicture', 'webkitpresentationmodechanged', 'webkitbeginfullscreen', 'webkitendfullscreen'];
const FULLSCREEN_EVENTS = ['fullscreenchange', 'webkitfullscreenchange'];

function observeIntersection(target: Element, seen: (entry: SeenEntry) => void): () => void {
  if (typeof IntersectionObserver === 'undefined') return () => {};
  const observer = new IntersectionObserver((entries) => {
    const last = entries[entries.length - 1];
    if (last) seen(last);
  }, { threshold: [...THRESHOLDS], root: null });
  observer.observe(target);
  return () => observer.disconnect();
}

function watchAttribute(target: Element, changed: () => void): () => void {
  if (typeof MutationObserver === 'undefined') return () => {};
  const observer = new MutationObserver(changed);
  observer.observe(target, { attributes: true, attributeFilter: [ENABLED] });
  return () => observer.disconnect();
}

/**
 * Whether a menu, popover or tooltip is open inside `root`: Video.js closes it on Escape, which then
 * isn't ours. Tooltips and hover popovers count on purpose (WCAG 1.4.13: Escape dismisses them): after
 * a menu closes, focus returns to its button and the tooltip reopens, so the second Escape closes that
 * and a third closes the mini player. That layering is intended.
 */
function menuIsOpen(root: Element): boolean {
  try {
    if (root.querySelector(':popover-open')) return true;
  } catch { /* no :popover-open here */ }
  return !!root.querySelector('[aria-expanded="true"]');
}

/** The control bar's play button: the skin also has a centre one (first in the document) that is transparent once playing. */
export function findPlayButton(root: ParentNode): HTMLElement | null {
  return root.querySelector<HTMLElement>('.video-controls-play-button') ?? root.querySelector<HTMLElement>('media-play-button');
}

/** One sticky per player wrapper, and whether its signed notice is showing (the sticky is made after the signed playback). */
export class StickyMap {
  readonly #stickies = new WeakMap<HTMLElement, Sticky>();
  readonly #expired = new WeakSet<HTMLElement>();
  get(wrapper: HTMLElement): Sticky | undefined { return this.#stickies.get(wrapper); }
  /** Makes `sticky` the wrapper's, stopping any other it had. */
  replace(wrapper: HTMLElement, sticky: Sticky): void {
    const old = this.#stickies.get(wrapper);
    if (old && old !== sticky) old.stop();
    this.#stickies.set(wrapper, sticky);
  }
  /** Forgets `sticky` if it is still the wrapper's: a stale controller's cleanup leaves a newer one be. */
  release(wrapper: HTMLElement, sticky: Sticky): void {
    if (this.#stickies.get(wrapper) === sticky) this.#stickies.delete(wrapper);
  }
  isExpired(wrapper: HTMLElement): boolean { return this.#expired.has(wrapper); }
  setExpired(wrapper: HTMLElement, expired: boolean): void {
    if (expired) this.#expired.add(wrapper); else this.#expired.delete(wrapper);
    this.#stickies.get(wrapper)?.setExpired(expired);
  }
}

/**
 * A signed player's notice that also tells the wrapper's sticky mini player: while it shows, none is
 * carried. Looked up when called, as the sticky is made after the signed playback.
 */
export function stickyAware(notice: SignedNotice, wrapper: HTMLElement | null, map: StickyMap): SignedNotice {
  return {
    show(kind) { notice.show(kind); if (wrapper) map.setExpired(wrapper, true); },
    clear() { notice.clear(); if (wrapper) map.setExpired(wrapper, false); },
  };
}

export function createSticky(deps: StickyDeps): Sticky {
  const { wrapper, media, strings, recent } = deps;
  const doc = deps.doc ?? document;
  const token = {};
  const matchMedia = deps.matchMedia ?? globalThis.matchMedia?.bind(globalThis);
  const reducedMotion = deps.reducedMotion ?? (() => !!globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches);
  const wide = matchMedia?.(WIDE_QUERY);

  let stuck = false;
  let playing = !media.paused && !media.ended;
  let ratio = 1;
  let dismissed = false;
  let expired = deps.expired === true;
  let bar: HTMLElement | null = null;
  let back: HTMLButtonElement | null = null;
  let backText: HTMLElement | null = null;
  let stopped = false;
  /** Whether a menu was open when the Escape went down: Video.js's own handler may have closed it by the time ours runs. */
  let menuAtKeydown = false;

  const gates = (): Gates => {
    const d = doc as Document & { webkitFullscreenElement?: Element | null };
    return {
      enabled: wrapper.hasAttribute(ENABLED),
      wide: wide?.matches === true,
      fullscreen: !!(d.fullscreenElement ?? d.webkitFullscreenElement) || media.webkitDisplayingFullscreen === true,
      pip: !!doc.pictureInPictureElement || media.webkitPresentationMode === 'picture-in-picture',
      expired,
    };
  };

  const insideMini = () => !!doc.activeElement && wrapper.contains(doc.activeElement);
  const insideBar = () => !!doc.activeElement && !!bar?.contains(doc.activeElement);

  const moveFocus = () => {
    const play = deps.playButton();
    const target = focusTarget({ inside: true, hasPlayButton: !!play });
    if (target === 'play') play?.focus({ preventScroll: true });
    else if (target === 'container') deps.container()?.focus({ preventScroll: true });
  };

  const makeBar = (): HTMLElement => {
    const root = doc.createElement('div');
    root.className = 'cueflag-sticky-bar';
    const backButton = doc.createElement('button');
    back = backButton;
    back.type = 'button';
    back.className = 'cueflag-sticky-back';
    back.setAttribute('title', strings.back);
    const arrow = doc.createElement('span');
    arrow.className = 'cueflag-sticky-arrow';
    arrow.setAttribute('aria-hidden', 'true');
    arrow.textContent = '↑';
    backText = doc.createElement('span');
    backText.className = 'cueflag-sticky-title';
    back.append(arrow, backText);
    back.addEventListener('click', () => {
      // The page goes to the player's place; nothing is paused. Unsticking follows by itself.
      wrapper.scrollIntoView({ block: 'center', behavior: reducedMotion() ? 'auto' : 'smooth' });
    });
    const close = doc.createElement('button');
    close.type = 'button';
    close.className = 'cueflag-sticky-close';
    close.setAttribute('aria-label', strings.close);
    close.setAttribute('title', strings.close);
    close.textContent = '×';
    close.addEventListener('click', () => closeMini());
    root.append(back, close);
    // First, so tab order is the visual order (the bar is above the video); nothing existing moves.
    wrapper.prepend(root);
    return root;
  };

  const labelBar = () => {
    const title = deps.label().trim();
    if (backText) backText.textContent = title !== '' ? title : strings.back;
    back?.setAttribute('aria-label', title !== '' ? `${strings.back}: ${title}` : strings.back);
  };

  const stick = () => {
    if (!(wrapper.getBoundingClientRect().height > 0)) return; // not laid out (a hidden tab): nothing to hold the place of
    bar ??= makeBar();
    labelBar();
    wrapper.setAttribute(STUCK, '');
    stuck = true;
  };

  /** `closing`: the viewer closed it, so focus anywhere in it moves; otherwise only focus in the title bar (about to go) does. */
  const unstick = (closing = false) => {
    if (!stuck) return;
    const moves = closing ? insideMini() : insideBar();
    stuck = false;
    wrapper.removeAttribute(STUCK);
    if (moves) moveFocus();
  };

  const evaluate = () => {
    if (stopped) return;
    const want = shouldStick({ stuck, playing, ratio, recent: recent.is(token), dismissed, gates: gates() });
    if (want === stuck) return;
    if (want) stick(); else unstick();
  };

  function closeMini() {
    dismissed = nextDismissed(dismissed, 'close');
    const hadFocus = insideMini();
    // Unstick first: the pause event it causes would otherwise unstick it without the focus rule.
    if (stuck) unstick(hadFocus);
    playing = false;
    try { media.pause(); } catch { /* detached meanwhile */ }
  }

  const onMedia = (event: Event) => {
    if (event.type === 'play') {
      dismissed = nextDismissed(dismissed, 'play');
      playing = true;
      if (!deps.preview?.()) recent.set(token); // notifies every sticky, this one included
    } else if (event.type === 'pause' || event.type === 'ended') {
      playing = !media.paused && !media.ended;
    }
    evaluate();
  };

  const onKeydownCapture = (event: Event) => {
    if ((event as KeyboardEvent).key === 'Escape') menuAtKeydown = stuck && menuIsOpen(wrapper);
  };
  const onKeydown = (event: Event) => {
    const e = event as KeyboardEvent;
    if (!escapeCloses({ stuck, key: e.key, defaultPrevented: e.defaultPrevented, composing: e.isComposing === true, menuOpen: menuAtKeydown })) return;
    e.preventDefault?.();
    closeMini();
  };

  for (const type of MEDIA_EVENTS) media.addEventListener(type, onMedia);
  for (const type of FULLSCREEN_EVENTS) doc.addEventListener(type, evaluate);
  wrapper.addEventListener('keydown', onKeydownCapture, true);
  wrapper.addEventListener('keydown', onKeydown);
  const onWide = () => evaluate();
  wide?.addEventListener('change', onWide);
  const offRecent = recent.subscribe(evaluate);
  const offSeen = (deps.observe ?? observeIntersection)(wrapper, (entry) => {
    ratio = visibleRatio(entry);
    evaluate();
  });
  const offEnabled = (deps.watchEnabled ?? watchAttribute)(wrapper, evaluate);
  if (playing && !deps.preview?.()) recent.set(token);

  return {
    get stuck() { return stuck; },
    setExpired(value) {
      if (expired === value) return;
      expired = value;
      evaluate();
    },
    engaged() {
      if (!stopped && playing) recent.set(token);
    },
    stop() {
      if (stopped) return;
      stopped = true;
      for (const type of MEDIA_EVENTS) media.removeEventListener(type, onMedia);
      for (const type of FULLSCREEN_EVENTS) doc.removeEventListener(type, evaluate);
      wrapper.removeEventListener('keydown', onKeydownCapture, true);
      wrapper.removeEventListener('keydown', onKeydown);
      wide?.removeEventListener('change', onWide);
      offRecent();
      offSeen();
      offEnabled();
      if (stuck) {
        stuck = false;
        wrapper.removeAttribute(STUCK);
          }
      bar?.remove();
      bar = back = backText = null;
      recent.clear(token);
    },
  };
}

/** Page-wide: the player played last. */
export const mostRecent = new MostRecent<object>();
