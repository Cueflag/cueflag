import { mediaOf, pairedPlayer, seekPaired, warnUnpaired } from './pair';
import { selecting } from './cueflag-time';
import { activeChapterIndex } from '../lib/chapters';
import { followTarget, rovingIndex, shouldFollow } from '../lib/follow';
import {
  byTime, FOLLOW_KEY, HIGHLIGHT_KEY, parseTranscriptConfig, readChoice, seconds, TranscriptLoader, writeChoice, type Choice,
  type Failure, type LoadMode, type TranscriptConfig,
} from '../lib/transcript';
import { resizeHandle, type ResizeHandle } from './transcript-resize';
import { rebuildTranscript } from '../lib/transcript-dom';
import { capHeight, fitHeight, followBox, offScreen, readerScrolled, resizeAction } from '../lib/transcript-fit';

interface Parts {
  bar: HTMLElement; toggle: HTMLButtonElement; check: HTMLInputElement;
  status: HTMLElement; body: HTMLElement; script: HTMLScriptElement;
}

/** The media events that move the highlight (decision 41): no rAF loop. */
const MEDIA_EVENTS = ['timeupdate', 'seeked', 'play', 'loadeddata'] as const;
/** Matches the body's scroll-padding-block: 2rem. */
const PAD = 32;
/** How long the box takes to roll open or shut, in ms. */
const ROLL = 260;
/** How long "Transcript loaded." stays in the status region. */
const LOADED_FOR = 5000;
/** Auto-scroll changed in another transcript on this page (the storage event is for other tabs). */
const CHOICE_EVENT = 'cueflag-transcript-choice';
let ids = 0;
/**
 * hidden="until-found" (find in page reaches a collapsed eager body). Where it isn't supported the
 * attribute would act as plain hidden in the UA, but our display: block for it would show all of
 * it: so there the body uses plain hidden.
 */
const UNTIL_FOUND = typeof HTMLElement !== 'undefined' && 'onbeforematch' in HTMLElement.prototype;

const storage = (): Storage | null => { try { return window.localStorage; } catch { return null; } };
const reducedMotion = (): boolean => matchMedia('(prefers-reduced-motion: reduce)').matches;

/**
 * A transcript accordion (TranscriptView::shell() prints it): under each player, or wherever
 * [cueflag_transcript] puts it. A plain HTMLElement, outside <video-player>; it finds its player
 * by `for`, else by proximity (pair.ts), when it needs it.
 *
 * - Loading: `open` loads on the first open (or on intent: pointer or focus on the toggle),
 *   `visible` once it nears the viewport, `eager` never (its words are in the page). One request
 *   at a time; a disconnect aborts it silently, and a reconnect (a DOM move) picks up again.
 * - An open transcript fits on screen (decision 50), and its body is its own scroll box: following
 *   scrolls the box, never the page (decision 40). The one page scroll is the reveal on the
 *   reader's own open, when the box would otherwise be off screen.
 * - The reader can drag the box taller or shorter by its corner (transcript-resize.ts); it then keeps
 *   that height, closed and opened again too, until the page is left.
 * - The highlight follows the paired media while the transcript is open and on screen (decision
 *   41), and Auto-scroll keeps the live paragraph in view (decision 52).
 * - Clicking a piece, a stamp or a paragraph seeks and plays from there; the stamps are a roving
 *   tab stop (Up/Down/Home/End).
 */
export class CueflagTranscript extends HTMLElement {
  #parts: Parts | null = null;
  #config: TranscriptConfig | null | undefined;
  #mode: LoadMode = 'open';
  #off: AbortController | null = null;
  #loader: TranscriptLoader | null = null;
  #failed: Failure | null = null;
  #announced = false;
  #retry: HTMLButtonElement | null = null;
  #resize: ResizeHandle | null = null;
  /** The height the reader dragged the box to: fitting leaves it alone. */
  #dragged: number | null = null;

  /** Timed pieces, and the stamps of paragraphs with none, in time order, with their times. */
  #items: HTMLElement[] = [];
  #starts: number[] = [];
  #stamps: HTMLElement[] = [];
  #rover: HTMLElement | null = null;
  #active = -1;
  #para: HTMLElement | null = null;

  #media: HTMLMediaElement | null = null;
  #mediaOff: AbortController | null = null;
  #seen: IntersectionObserver | null = null;
  #near: IntersectionObserver | null = null;
  #visible = false;

  #follow = true;
  #userScrolledAt = -Infinity;
  /** The body's scrollTop as we last set it (read back): any other is the reader's. */
  #ownScroll = 0;
  #glideFrame = 0;
  #fitFrame = 0;
  /** The viewport the box was last fitted to: a phone toolbar's resize doesn't re-fit it. */
  #fitView = { w: 0, h: 0 };
  /** The reader opened it themselves (or pressed Try again): only then is the status announced. */
  #userOpened = false;
  #loadedTimer: ReturnType<typeof setTimeout> | undefined;
  /** Waiting for the paired player's media to exist (it renders with the player). */
  #attachRetry = false;
  /** The one next-frame retry was spent; reset once attached. */
  #retriedFrame = false;
  /** The body's size was set by fit(): keep it fitted on resize, clear it on close. */
  #fitted = false;
  /** This open was fitted (the reader's own, or find in page), so a retried load fits again. */
  #wasFitted = false;
  /** The box rolling open or shut, and what is left to do when it has. */
  #roll: { motion: Animation; done: () => void } | null = null;

  connectedCallback(): void {
    this.#off?.abort();
    this.#off = new AbortController();
    if (!this.#init() && document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', () => this.#init(), { once: true, signal: this.#off.signal });
    }
  }

  disconnectedCallback(): void {
    this.#settle();
    this.#off?.abort();
    this.#off = null;
    this.#loader?.abort();
    this.#loader = null;
    this.#parts?.body.removeAttribute('aria-busy');
    this.#detach();
    this.#seen?.disconnect();
    this.#seen = null;
    this.#near?.disconnect();
    this.#near = null;
    this.#visible = false;
    cancelAnimationFrame(this.#glideFrame);
    cancelAnimationFrame(this.#fitFrame);
    clearTimeout(this.#loadedTimer);
    this.#attachRetry = false;
  }

  /** Reads the config and the parts, and wires them. False until the parser has reached them. */
  #init(): boolean {
    const signal = this.#off?.signal;
    if (!signal) return true; // disconnected meanwhile
    const q = <T extends Element>(sel: string) => this.querySelector<T>(sel);
    const parts = {
      bar: q<HTMLElement>('.cueflag-transcript-bar'), toggle: q<HTMLButtonElement>('.cueflag-transcript-toggle'),
      check: q<HTMLInputElement>('.cueflag-transcript-follow input'),
      status: q<HTMLElement>('.cueflag-transcript-status'), body: q<HTMLElement>('.cueflag-transcript-body'),
      script: q<HTMLScriptElement>('script.cueflag-transcript-config'),
    };
    if (Object.values(parts).some((p) => !p)) return false;
    const p = (this.#parts = parts as Parts);
    const load = this.getAttribute('load');
    this.#mode = load === 'visible' || load === 'eager' ? load : 'open';
    if (this.#config === undefined) {
      // A config we can't trust: no transcript, rather than a toggle that can't work.
      this.#config = parseTranscriptConfig(p.script.textContent, this.#mode);
      this.#follow = readChoice(storage(), FOLLOW_KEY);
      p.check.checked = this.#follow;
      this.#setHighlight(readChoice(storage(), HIGHLIGHT_KEY));
    }
    if (!this.#config) {
      this.hidden = true;
      return true;
    }

    // The box is a region named by its toggle ("Transcript"): the config carries no video title.
    if (!p.toggle.id) p.toggle.id = `${this.id || `cueflag-transcript-${++ids}`}-toggle`;
    p.body.setAttribute('role', 'region');
    p.body.setAttribute('aria-labelledby', p.toggle.id);

    p.toggle.addEventListener('click', () => (this.#isOpen ? this.#close() : this.#open(true)), { signal });
    // Intent, never idle prefetch (decision 19).
    const intent = () => this.#load();
    p.toggle.addEventListener('pointerenter', intent, { signal });
    p.toggle.addEventListener('focusin', intent, { signal });
    if (this.#mode === 'eager' && p.body.getAttribute('hidden') === 'until-found' && !UNTIL_FOUND) p.body.setAttribute('hidden', '');
    // Find in page reached a collapsed eager body (hidden="until-found", assumption A5). The
    // browser scrolls to the match after this, so fit again once that scroll has settled.
    p.body.addEventListener('beforematch', () => {
      this.#open(false);
      this.#refitAfterScroll();
    }, { signal });
    const choose = (key: Choice, box: HTMLInputElement | null) => box?.addEventListener('change', () => {
      this.#set(key, box.checked);
      writeChoice(storage(), key, box.checked);
      document.dispatchEvent(new CustomEvent(CHOICE_EVENT, { detail: { key, on: box.checked, from: this } }));
    }, { signal });
    choose(FOLLOW_KEY, p.check);
    choose(HIGHLIGHT_KEY, this.#highlightBox);
    // The same choice everywhere: other transcripts on this page, and other tabs.
    document.addEventListener(CHOICE_EVENT, (e) => {
      const d = (e as CustomEvent<{ key: Choice; on: boolean; from: unknown }>).detail;
      if (d && d.from !== this) this.#set(d.key, d.on === true);
    }, { signal });
    window.addEventListener('storage', (e) => {
      for (const key of [FOLLOW_KEY, HIGHLIGHT_KEY] as const) if (e.key === key || e.key === null) this.#set(key, readChoice(storage(), key));
    }, { signal });

    p.body.addEventListener('click', (e) => this.#clicked(e), { signal });
    p.body.addEventListener('keydown', (e) => this.#keyed(e), { signal });
    // The wheel and a finger say so before the box moves (so a glide stops at once); any scroll
    // we didn't make (keys, the scrollbar, middle-click, find in page) says so when it lands.
    const user = () => this.#userScrolled();
    p.body.addEventListener('wheel', user, { passive: true, signal });
    p.body.addEventListener('touchmove', user, { passive: true, signal });
    p.body.addEventListener('scroll', () => {
      if (readerScrolled(p.body.scrollTop, this.#ownScroll)) {
        this.#userScrolled();
        this.#ownScroll = p.body.scrollTop;
      }
    }, { passive: true, signal });
    window.addEventListener('resize', () => {
      if (!this.#fitted) return;
      this.#settle();
      if (this.#dragged !== null) { this.#size(this.#dragged); return; } // the reader's height stays
      const now = { w: window.innerWidth, h: window.innerHeight };
      if (resizeAction(this.#fitView, now, matchMedia('(pointer: coarse)').matches) === 'cap') {
        // A phone's toolbar: don't re-fit (the box would jump under the reader), only never let
        // it run past the screen. Measured from the last fit, so small steps don't add up unseen.
        const cur = parseFloat(p.body.style.blockSize) || p.body.offsetHeight;
        p.body.style.setProperty('block-size', `${capHeight(cur, now.h, this.#around().bar + this.#around().foot)}px`);
        return;
      }
      cancelAnimationFrame(this.#fitFrame);
      this.#fitFrame = requestAnimationFrame(() => { if (this.#isOpen && this.#fitted) this.#fit(false); });
    }, { passive: true, signal });

    if (!this.#retry) {
      const retry = document.createElement('button');
      retry.type = 'button';
      retry.className = 'cueflag-transcript-retry';
      retry.hidden = true;
      retry.textContent = this.#config.i18n.retry ?? 'Try again';
      p.status.after(retry);
      this.#retry = retry;
    }
    this.#resize?.root.remove(); // connected again: its listeners went with the disconnect
    this.#resize = resizeHandle(p.body, this.#config.i18n.resize ?? 'Transcript height', signal, (height) => {
      this.#dragged = height;
      this.#size(height);
    });
    p.body.after(this.#resize.root);
    this.#retry.addEventListener('click', () => {
      this.#userOpened = true; // the reader asked: say how it went
      // It hides while loading: keep focus on the toggle, not lost to the page.
      p.toggle.focus({ preventScroll: true });
      this.#clearFailure();
      this.#load();
    }, { signal });

    this.#seen = new IntersectionObserver((entries) => {
      const last = entries[entries.length - 1];
      if (!last) return;
      this.#visible = last.isIntersecting;
      this.#updateAttach();
    });
    this.#seen.observe(this);
    if (this.#mode === 'visible' && !this.#hasContent) {
      this.#near = new IntersectionObserver((entries) => {
        if (!entries.some((e) => e.isIntersecting)) return;
        this.#near?.disconnect();
        this.#near = null;
        this.#load();
      }, { rootMargin: '300px' });
      this.#near.observe(this);
    }

    if (this.#hasContent && !this.#items.length) this.#index();
    this.#showChoices(this.#isOpen && this.#failed?.none !== true);
    this.#showResize();
    // Reconnected while open (a DOM move): restart the load the disconnect aborted.
    if (this.#isOpen && this.#mode === 'open') this.#load();
    return true;
  }

  get #isOpen(): boolean { return this.#parts?.toggle.getAttribute('aria-expanded') === 'true'; }

  get #hasContent(): boolean { return !!this.#parts?.body.querySelector('.cueflag-transcript-para'); }

  /** `user`: the reader's own click on the toggle, the only open that may bring the box into view. */
  #open(user: boolean): void {
    const p = this.#parts;
    if (!p || this.#isOpen) return;
    const from = this.offsetHeight; // rolling shut still: from where it is
    this.#settle();
    p.body.removeAttribute('hidden');
    p.toggle.setAttribute('aria-expanded', 'true');
    this.#showChoices(true);
    this.#showResize();
    if (user) this.#userOpened = true;
    this.#ownScroll = p.body.scrollTop; // shown again: wherever it is now is ours
    this.#fit(user);
    // Only the reader's own click: find in page is about to scroll to its match.
    if (user) {
      this.#rollTo(from, this.offsetHeight, () => {
        // While it was short, the end of the page may have held back the reveal's scroll.
        if (this.#isOpen && this.#fitted) this.#intoView();
      });
    }
    this.#load();
    this.#updateAttach();
  }

  #close(): void {
    const p = this.#parts;
    if (!p) return;
    const focusInside = p.body.contains(document.activeElement);
    const from = this.offsetHeight;
    p.toggle.setAttribute('aria-expanded', 'false'); // before settling: an opening roll cut short mustn't bring the box into view
    this.#settle();
    this.#showChoices(false);
    this.#resize?.stop();
    this.#fitted = false;
    this.#wasFitted = false;
    this.#userOpened = false;
    cancelAnimationFrame(this.#glideFrame);
    this.#clearFailure(); // the next open tries again
    this.#updateAttach();
    if (focusInside) p.toggle.focus({ preventScroll: true });
    // On its way out: Tab, a press on the strip and a screen reader pass it by.
    const parts = [p.body, this.#resize?.root];
    for (const el of parts) if (el) el.inert = true;
    // Down to the bar; the words and the strip go once they are out of sight.
    const bar = p.bar.getBoundingClientRect().bottom - this.getBoundingClientRect().top + this.clientTop;
    this.#rollTo(from, bar, () => {
      // Eager keeps until-found, so find in page still reaches the words.
      p.body.setAttribute('hidden', this.#mode === 'eager' && UNTIL_FOUND ? 'until-found' : '');
      p.body.style.removeProperty('block-size');
      p.body.style.removeProperty('max-block-size');
      this.#showResize();
      for (const el of parts) if (el) el.inert = false; // find in page skips what is inert
    });
  }

  /**
   * Rolls the box open or shut like a blind. Only the element's own height moves, clipping what is in
   * it: the words are laid out at their full size from the start, so fitting, following and the drag
   * corner measure the same as without it. `done` runs at the end, or at once with reduced motion.
   */
  #rollTo(from: number, to: number, done: () => void): void {
    if (Math.abs(to - from) < 1 || typeof this.animate !== 'function' || matchMedia('(prefers-reduced-motion: reduce)').matches) {
      done();
      return;
    }
    const motion = this.animate({ blockSize: [`${from}px`, `${to}px`] }, { duration: ROLL, easing: 'cubic-bezier(0.2, 0, 0, 1)' });
    this.#roll = { motion, done };
    motion.onfinish = () => this.#settle();
  }

  /** Ends the roll now, wherever it is: before anything measures or sizes the box. */
  #settle(): void {
    const roll = this.#roll;
    if (!roll) return;
    this.#roll = null;
    roll.motion.onfinish = null;
    roll.motion.cancel();
    roll.done();
  }

  /**
   * Decision 50: as much as fits between the body's top and the bottom of the viewport. Then, on
   * the reader's own open only, if the box is still off screen, bring it into view once.
   */
  #fit(reveal: boolean): void {
    const p = this.#parts;
    if (!p) return;
    this.#settle();
    const rem = parseFloat(getComputedStyle(document.documentElement).fontSize) || 16;
    const top = p.body.getBoundingClientRect().top;
    this.#size(this.#dragged ?? fitHeight({ top, viewport: window.innerHeight, ...this.#around(), rem }));
    this.#wasFitted = true;
    this.#fitView = { w: window.innerWidth, h: window.innerHeight };
    if (reveal) this.#intoView();
  }

  #intoView(): void {
    if (offScreen(this.getBoundingClientRect().bottom, window.innerHeight)) this.scrollIntoView({ block: 'nearest' });
  }

  #size(height: number): void {
    const p = this.#parts;
    if (!p) return;
    this.#settle();
    p.body.style.setProperty('block-size', `${height}px`);
    // The stylesheet's min(70vh, 36rem) is for a transcript that starts open: an opened one
    // shows as much as fits (the owner's "as much of the transcript as it can").
    p.body.style.setProperty('max-block-size', 'none');
    // Taller than the screen, its strip can be out of reach: a swipe at its end must scroll the page.
    p.body.style.setProperty('overscroll-behavior', height > window.innerHeight - this.#around().foot ? 'auto' : 'contain');
    this.#fitted = true;
    this.#ownScroll = p.body.scrollTop; // a smaller box may have clamped it
    this.#resize?.describe();
  }

  /** What the box has above and under its body: the bar, the strip with the drag corner, the border. */
  #around(): { bar: number; foot: number } {
    const box = this.getBoundingClientRect();
    const body = this.#parts?.body.getBoundingClientRect();
    return body ? { bar: body.top - box.top, foot: box.bottom - body.bottom } : { bar: 0, foot: 0 };
  }

  /** The drag corner goes with an open box that has, or is about to have, words in it. */
  #showResize(): void {
    if (!this.#resize) return;
    const show = this.#isOpen && !this.#failed;
    if (!show) this.#resize.stop();
    this.#resize.root.hidden = !show;
    if (show) this.#resize.describe();
  }

  /**
   * After find in page opened the box: fit again on the next frame, and once the browser's scroll
   * to the match has settled (scrollend, or 150 ms without a scroll where that isn't supported, as
   * a theme's smooth scrolling can take a while), and finally after 2 s.
   */
  #refitAfterScroll(): void {
    const off = this.#off?.signal;
    if (!off) return;
    const stop = new AbortController();
    let quiet: ReturnType<typeof setTimeout> | undefined;
    const refit = () => { if (!off.aborted && this.#isOpen && this.#fitted) this.#fit(false); };
    requestAnimationFrame(refit);
    window.addEventListener('scrollend', refit, { signal: stop.signal });
    window.addEventListener('scroll', () => { clearTimeout(quiet); quiet = setTimeout(refit, 150); }, { passive: true, signal: stop.signal });
    setTimeout(() => { stop.abort(); clearTimeout(quiet); refit(); }, 2000);
  }

  /** Lazy and single-flight. After a shown failure, nothing loads until it's cleared (close, Try again). */
  #load(): void {
    const cfg = this.#config;
    const p = this.#parts;
    if (!cfg || !p || this.#mode === 'eager' || this.#hasContent || this.#failed || !this.#off) return;
    this.#loader ??= new TranscriptLoader(cfg);
    const loader = this.#loader;
    if (loader.pending) return;
    p.body.setAttribute('aria-busy', 'true');
    void loader.load().then((result) => {
      if (loader !== this.#loader) return; // disconnected meanwhile: the reconnect starts over
      p.body.removeAttribute('aria-busy');
      if (result.ok) {
        if (this.#insert(result.html)) {
          this.dataset.cueflagSource = result.source;
          if (this.#isOpen && !this.#fitted && this.#wasFitted) this.#fit(false); // after Try again
          this.#loaded();
          return;
        }
        this.#loader = null; // what came was unusable: a later open asks again
        this.#fail({ kind: 'unavailable', message: cfg.i18n.none ?? 'This video has no transcript.', retry: false, none: true });
        return;
      }
      // Closed (a prefetch on intent) or our abort: say nothing now; the next open tries again.
      if (result.failure && this.#isOpen) this.#fail(result.failure);
    });
  }

  /** The REST body into the box, rebuilt from an allow-list (rebuildTranscript()). */
  #insert(html: string): boolean {
    const p = this.#parts;
    const cfg = this.#config;
    if (!p || !cfg) return false;
    const out = rebuildTranscript(html, cfg.heading);
    if (!out.querySelector('.cueflag-transcript-para')) return false;
    p.body.replaceChildren(out);
    this.#resize?.describe();
    this.#ownScroll = p.body.scrollTop;
    this.#index();
    return true;
  }

  /**
   * "Transcript loaded.", once, and only for a reader who opened it (R8: restrained): a `visible`
   * transcript loading as it scrolls into view says nothing. Cleared after a few seconds.
   */
  #loaded(): void {
    if (!this.#isOpen || !this.#userOpened || this.#announced) return;
    this.#announced = true;
    const text = this.#config?.i18n.loaded ?? 'Transcript loaded.';
    this.#say(text, true);
    this.#loadedTimer = setTimeout(() => {
      const status = this.#parts?.status;
      if (status && status.textContent?.trim() === text && !this.#failed) status.textContent = '';
    }, LOADED_FOR);
  }

  #fail(f: Failure): void {
    const p = this.#parts;
    if (!p) return;
    this.#settle();
    this.#failed = f;
    this.setAttribute('data-cueflag-failed', f.kind);
    if (this.#retry) this.#retry.hidden = !f.retry;
    this.#showResize();
    // An empty fitted box would only push the page down under the message: let it collapse,
    // and fit again once the words arrive.
    p.body.style.removeProperty('block-size');
    p.body.style.removeProperty('max-block-size');
    this.#fitted = false;
    if (f.none) {
      // Decision 47: say so, and hide the toggle (there's nothing to open). Focus on it moves to
      // the message, which is then visible, rather than being lost to the page.
      this.dataset.cueflagSource = 'none';
      const hadFocus = document.activeElement === p.toggle;
      p.toggle.hidden = true;
      this.#showChoices(false);
      p.body.setAttribute('hidden', '');
      this.#updateAttach();
      if (hadFocus) {
        p.status.tabIndex = -1;
        p.status.focus({ preventScroll: true });
      }
    }
    // Shown always; announced only to a reader who asked (opened it, or pressed Try again).
    this.#say(f.message, this.#userOpened);
  }

  #clearFailure(): void {
    if (!this.#failed || this.#failed.none) return;
    this.#failed = null;
    this.removeAttribute('data-cueflag-failed');
    this.#showResize();
    if (this.#retry) this.#retry.hidden = true;
    if (this.#parts) this.#parts.status.textContent = '';
  }

  /**
   * The status region is always in the page (visually hidden unless it holds a failure), so a
   * change is announced; the same message twice gets a trailing no-break space so it's heard again.
   */
  #say(text: string, announce: boolean): void {
    const status = this.#parts?.status;
    if (!status) return;
    clearTimeout(this.#loadedTimer);
    // role="status" is polite; aria-live="off" shows the words without speaking them.
    if (announce) status.removeAttribute('aria-live');
    else status.setAttribute('aria-live', 'off');
    status.textContent = status.textContent === text ? `${text}\u00a0` : text;
  }

  /** Null on a page cached before there was one: it then highlights, as there is no way to turn it back on. */
  get #highlightBox(): HTMLInputElement | null { return this.querySelector<HTMLInputElement>('.cueflag-transcript-highlight input'); }

  /** The checkboxes at the end of the bar go with an open box. */
  #showChoices(show: boolean): void {
    for (const label of this.querySelectorAll<HTMLElement>('.cueflag-transcript-follow')) label.hidden = !show;
  }

  #set(key: Choice, on: boolean): void {
    if (key === FOLLOW_KEY) this.#setFollow(on);
    else this.#setHighlight(on);
  }

  /** Only what shows: the live words are still tracked, as Auto-scroll and aria-current go by them. */
  #setHighlight(on: boolean): void {
    const box = this.#highlightBox;
    if (box) box.checked = on;
    this.toggleAttribute('data-cueflag-plain', !!box && !on);
  }

  #setFollow(on: boolean): void {
    const p = this.#parts;
    if (!p) return;
    p.check.checked = on;
    if (on === this.#follow) return;
    this.#follow = on;
    if (on) {
      this.#userScrolledAt = -Infinity;
      this.#followNow();
    } else {
      cancelAnimationFrame(this.#glideFrame);
    }
  }

  /** The timeline: timed pieces, and the stamps of paragraphs with none, by time. */
  #index(): void {
    const body = this.#parts?.body;
    if (!body) return;
    const candidates: HTMLElement[] = [...body.querySelectorAll<HTMLElement>('.cueflag-seg[data-t]')];
    for (const para of body.querySelectorAll<HTMLElement>('.cueflag-transcript-para')) {
      if (para.querySelector('.cueflag-seg[data-t]')) continue;
      const stamp = para.querySelector<HTMLElement>('.cueflag-transcript-stamp[data-t]');
      if (stamp) candidates.push(stamp);
    }
    const { items, starts } = byTime(candidates, (el) => seconds(el.dataset.t));
    this.#items = items;
    this.#starts = starts;
    this.#stamps = [...body.querySelectorAll<HTMLElement>('.cueflag-transcript-stamp')];
    this.#active = -1;
    this.#para = null;
    for (const s of this.#stamps) s.tabIndex = -1;
    this.#rover = null;
    this.#rove(this.#stamps[0] ?? null);
    this.#mediaOff?.abort(); // re-attach to the new timeline
    this.#mediaOff = null;
    this.#updateAttach();
  }

  /** Listen to the media only while open, on screen and with something to highlight (decision 41). */
  #updateAttach(): void {
    const want = this.#isOpen && this.#visible && this.#items.length > 0 && !!this.#off;
    if (!want) { this.#detach(); return; }
    if (this.#mediaOff) return;
    const player = pairedPlayer(this);
    const media = mediaOf(player);
    if (!media) { this.#retryAttach(player); return; }
    this.#media = media;
    this.#retriedFrame = false;
    this.#mediaOff = new AbortController();
    for (const type of MEDIA_EVENTS) media.addEventListener(type, this.#sync, { signal: this.#mediaOff.signal });
    this.#sync();
  }

  /**
   * The media renders with the player, so it may not exist yet. Try again once on the next frame;
   * after that, once the controller is defined (if it isn't yet), and when the player's media
   * loads or plays (capture: those events don't bubble). Never a polling loop.
   */
  #retryAttach(player: HTMLElement | null): void {
    const signal = this.#off?.signal;
    if (this.#attachRetry || !signal) return;
    this.#attachRetry = true;
    const again = () => {
      if (!this.#attachRetry || signal.aborted) return;
      this.#attachRetry = false;
      this.#updateAttach();
    };
    if (!this.#retriedFrame) {
      this.#retriedFrame = true;
      requestAnimationFrame(again);
      return;
    }
    if (!customElements.get('cueflag-controller')) void customElements.whenDefined('cueflag-controller').then(() => requestAnimationFrame(again));
    for (const type of ['loadeddata', 'play'] as const) player?.addEventListener(type, again, { capture: true, once: true, signal });
  }

  #detach(): void {
    this.#mediaOff?.abort();
    this.#mediaOff = null;
    this.#media = null;
  }

  #sync = (): void => {
    const media = this.#media;
    if (!media || !this.#starts.length) return;
    const i = activeChapterIndex(this.#starts, media.currentTime);
    if (i === this.#active) return;
    this.#items[this.#active]?.classList.remove('is-on');
    const seg = this.#items[i];
    seg?.classList.add('is-on');
    const para = seg?.closest<HTMLElement>('.cueflag-transcript-para') ?? null;
    const changed = para !== this.#para;
    if (changed) {
      this.#para?.classList.remove('is-live');
      this.#para?.removeAttribute('aria-current');
      para?.classList.add('is-live');
      para?.setAttribute('aria-current', 'true');
      this.#rove(para?.querySelector<HTMLElement>('.cueflag-transcript-stamp') ?? null);
      this.#para = para;
    }
    this.#active = i;
    // A new paragraph, or a new piece of one too tall for the box (followBox() then follows the
    // piece, so the words being spoken stay in view in a short box).
    const body = this.#parts?.body;
    const tall = !!para && !!body && para.offsetHeight > body.clientHeight * 0.6;
    if (para && (changed || tall) && shouldFollow(this.#follow, this.#visible, Date.now(), this.#userScrolledAt)) this.#followNow();
  };

  /** Bring the live paragraph (in a tall one, the live piece) to the middle of the box, if it's outside its middle 60 %. */
  #followNow(): void {
    const body = this.#parts?.body;
    const para = this.#para;
    if (!body || !para || !this.#isOpen) return;
    // The body is position: relative, so offsetTop is measured from it, in its scroll content.
    const piece = this.#items[this.#active];
    const box = followBox(
      { top: para.offsetTop, height: para.offsetHeight },
      piece && para.contains(piece) ? { top: piece.offsetTop, height: piece.offsetHeight } : null,
      body.clientHeight,
    );
    const target = followTarget(body, box);
    if (target !== null) this.#glide(target);
  }

  /** Scroll the box (never the page), remembering where, so this scroll isn't taken for the reader's. */
  #setScroll(to: number): void {
    const body = this.#parts?.body;
    if (!body) return;
    // Instant even under a theme's scroll-behavior: smooth (which would make the read-back lag and
    // our scroll look like the reader's). Older engines that refuse 'instant' take the property.
    try {
      body.scrollTo({ top: to, behavior: 'instant' });
    } catch {
      body.scrollTop = to;
    }
    this.#ownScroll = body.scrollTop; // as read back: clamped and rounded
  }

  /** Never scrollIntoView({behavior:'smooth'}): it silently does nothing in some engines. */
  #glide(to: number): void {
    const body = this.#parts?.body;
    if (!body) return;
    cancelAnimationFrame(this.#glideFrame);
    if (reducedMotion()) { this.#setScroll(to); return; }
    const from = body.scrollTop, t0 = performance.now();
    const step = (now: number) => {
      const k = Math.min(1, Math.max(0, (now - t0) / 300));
      this.#setScroll(from + (to - from) * (k < 0.5 ? 2 * k * k : 1 - (-2 * k + 2) ** 2 / 2));
      if (k < 1) this.#glideFrame = requestAnimationFrame(step);
    };
    this.#glideFrame = requestAnimationFrame(step);
  }

  #userScrolled(): void {
    this.#userScrolledAt = Date.now();
    cancelAnimationFrame(this.#glideFrame);
  }

  /** The roving tab stop: one stamp is in the tab order. */
  #rove(stamp: HTMLElement | null): void {
    if (!stamp || stamp === this.#rover) return;
    if (this.#rover) this.#rover.tabIndex = -1;
    stamp.tabIndex = 0;
    this.#rover = stamp;
  }

  #clicked(e: MouseEvent): void {
    const body = this.#parts?.body;
    const hit = (e.target as Element).closest<HTMLElement>('.cueflag-transcript-stamp, .cueflag-seg, .cueflag-transcript-para');
    if (!body || !hit || !body.contains(hit)) return;
    // The most specific wins: a click halfway down a paragraph lands halfway. Selecting words
    // (a drag) isn't asking to play them; a stamp is a button, so it always plays.
    if (!hit.classList.contains('cueflag-transcript-stamp') && selecting(body)) return;
    const time = seconds(hit.dataset.t);
    if (time === null) return;
    if (!seekPaired(this, time)) warnUnpaired(this);
  }

  #keyed(e: KeyboardEvent): void {
    const target = e.target as HTMLElement;
    if (this.#stamps.includes(target) && !e.altKey && !e.ctrlKey && !e.metaKey) {
      const next = rovingIndex(this.#stamps.indexOf(target), this.#stamps.length, e.key);
      if (next !== -1) {
        e.preventDefault();
        const stamp = this.#stamps[next];
        this.#rove(stamp);
        this.#userScrolled(); // the reader is moving through it: don't pull the box away
        stamp.focus({ preventScroll: true });
        this.#reveal(stamp);
      }
    }
    // PageDown, Space and the rest scroll the box themselves: the scroll event counts them.
  }

  /** Scroll the box (never the page) so a focused stamp is inside it. */
  #reveal(stamp: HTMLElement): void {
    const body = this.#parts?.body;
    if (!body) return;
    const top = stamp.offsetTop, bottom = top + stamp.offsetHeight;
    if (top < body.scrollTop + PAD) this.#setScroll(Math.max(0, top - PAD));
    else if (bottom > body.scrollTop + body.clientHeight - PAD) this.#setScroll(bottom - body.clientHeight + PAD);
  }
}

if (!customElements.get('cueflag-transcript')) customElements.define('cueflag-transcript', CueflagTranscript);
