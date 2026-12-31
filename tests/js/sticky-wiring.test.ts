import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createSticky, ENABLED, STUCK, StickyMap, findPlayButton, stickyAware, type Sticky, type StickyDeps, type StickyMedia } from '../../src/elements/sticky';
import { MostRecent } from '../../src/lib/sticky';
import { FakeDoc, FakeEl } from './fake-dom';
import source from '../../src/elements/sticky.ts?raw';
import skinSource from '../../cueflag/templates/skin.html?raw';

FakeEl.popoverSupport = false;
const STRINGS = { back: 'Back to video', close: 'Close mini player' };

class Media extends EventTarget {
  paused = true;
  ended = false;
  webkitPresentationMode: string | undefined;
  pause = vi.fn(() => { this.paused = true; this.emit('pause'); });
  emit(type: string): void { this.dispatchEvent(new Event(type)); }
  play(): void { this.paused = false; this.emit('play'); }
}

/** One player: wrapper, skin with a play button, media, and the stubs the observer and the viewport need. */
function player(recent: MostRecent<object>, doc: FakeDoc, over: { wide?: boolean; expired?: boolean; preview?: () => boolean } = {}) {
  const wrapper = doc.createElement('div');
  wrapper.setAttribute(ENABLED, '');
  wrapper.rectHeight = 400;
  const skin = doc.createElement('media-container');
  const play = doc.createElement('button');
  const other = doc.createElement('button');
  skin.append(play, other);
  wrapper.append(skin);
  const media = new Media();
  let seen: (entry: { intersectionRatio: number; boundingClientRect: { width: number; height: number } }) => void = () => {};
  const unobserve = vi.fn();
  let enabledChanged: () => void = () => {};
  const mq = { matches: over.wide ?? true, handlers: [] as Array<() => void>,
    addEventListener(_t: string, fn: () => void) { this.handlers.push(fn); },
    removeEventListener(_t: string, fn: () => void) { this.handlers = this.handlers.filter((h) => h !== fn); } };
  let reduced = false;
  const deps: StickyDeps = {
    wrapper: wrapper as unknown as HTMLElement,
    media: media as unknown as StickyMedia,
    strings: STRINGS,
    label: () => 'My video',
    playButton: () => play as unknown as HTMLElement,
    container: () => skin as unknown as HTMLElement,
    recent,
    doc: doc as unknown as Document,
    observe: (_t, cb) => { seen = cb; return unobserve; },
    watchEnabled: (_t, cb) => { enabledChanged = cb; return () => {}; },
    matchMedia: () => mq,
    reducedMotion: () => reduced,
    expired: over.expired,
    preview: over.preview,
  };
  const sticky: Sticky = createSticky(deps);
  return {
    wrapper, skin, play, other, media, sticky, mq, unobserve,
    ratio: (r: number) => seen({ intersectionRatio: r, boundingClientRect: { width: 640, height: 360 } }),
    enabledChanged: () => enabledChanged(),
    setReduced: (v: boolean) => { reduced = v; },
    bar: () => wrapper.find((e) => e.classes.includes('cueflag-sticky-bar')),
    back: () => wrapper.find((e) => e.classes.includes('cueflag-sticky-back')),
    close: () => wrapper.find((e) => e.classes.includes('cueflag-sticky-close')),
  };
}

let doc: FakeDoc;
let recent: MostRecent<object>;
beforeEach(() => { doc = new FakeDoc(); recent = new MostRecent<object>(); });

const stuck = (p: { wrapper: FakeEl }) => p.wrapper.hasAttribute(STUCK);

describe('sticking', () => {
  it('sticks a playing player once it is under half visible, holding its height', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0.4);
    expect(stuck(p)).toBe(true);
    expect(p.sticky.stuck).toBe(true);
    expect(p.wrapper.style.minHeight).toBe(''); // the placeholder is CSS (aspect-ratio): nothing measured is written
  });

  it('does not stick while it is paused, or while more than half is visible', () => {
    const p = player(recent, doc);
    p.ratio(0.1);
    expect(stuck(p)).toBe(false);
    p.media.play();
    p.ratio(0.5);
    expect(stuck(p)).toBe(false);
  });

  it('never moves focus: not when sticking, not when unsticking by scrolling back', () => {
    const p = player(recent, doc);
    p.other.focus();
    p.other.focusCalls.length = 0;
    p.media.play();
    p.ratio(0);
    expect(doc.activeElement).toBe(p.other);
    p.ratio(1);
    expect(stuck(p)).toBe(false);
    expect(doc.activeElement).toBe(p.other);
    expect([p.play, p.other, p.skin].every((e) => e.focusCalls.length === 0 || e === p.other)).toBe(true);
    expect(p.play.focusCalls).toEqual([]);
  });

  it('stays stuck when paused, and leaves when it is back in view, restoring the height', () => {
    const p = player(recent, doc);
    p.wrapper.style.minHeight = '10px'; // the page's own: never touched
    p.media.play();
    p.ratio(0);
    p.media.pause();
    expect(stuck(p)).toBe(true);
    p.ratio(0.5);
    expect(stuck(p)).toBe(false);
    expect(p.wrapper.style.minHeight).toBe('10px');
  });

  it('does not stick a wrapper with no height (a hidden tab)', () => {
    const p = player(recent, doc);
    p.wrapper.rectHeight = 0;
    p.media.play();
    p.ratio(0);
    expect(stuck(p)).toBe(false);
  });

  it('a source swap (pause, then play again) neither unsticks nor sticks again', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    const before = p.bar();
    p.media.pause();
    expect(stuck(p)).toBe(true);
    p.media.play();
    expect(stuck(p)).toBe(true);
    expect(p.bar()).toBe(before);
  });

  it('starts as most recent when the media is already playing', () => {
    const media = new Media();
    media.paused = false;
    const wrapper = doc.createElement('div');
    wrapper.setAttribute(ENABLED, '');
    wrapper.rectHeight = 300;
    const sticky = createSticky({
      wrapper: wrapper as unknown as HTMLElement, media: media as unknown as StickyMedia, strings: STRINGS, label: () => '',
      playButton: () => null, container: () => null, recent, doc: doc as unknown as Document,
      observe: (_t, cb) => { cb({ intersectionRatio: 0, boundingClientRect: { width: 1, height: 1 } }); return () => {}; },
      watchEnabled: () => () => {}, matchMedia: () => ({ matches: true, addEventListener() {}, removeEventListener() {} }),
    });
    expect(sticky.stuck).toBe(true);
  });
});

describe('the gates', () => {
  it('a narrow viewport does not stick; widening it does (matchMedia reacts to resize)', () => {
    const p = player(recent, doc, { wide: false });
    p.media.play();
    p.ratio(0);
    expect(stuck(p)).toBe(false);
    p.mq.matches = true;
    p.mq.handlers.forEach((h) => h());
    expect(stuck(p)).toBe(true);
    p.mq.matches = false;
    p.mq.handlers.forEach((h) => h());
    expect(stuck(p)).toBe(false);
  });

  it('fullscreen unsticks, and leaving it sticks again', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    doc.fullscreenElement = {};
    doc.fire('fullscreenchange');
    expect(stuck(p)).toBe(false);
    doc.fullscreenElement = null;
    doc.fire('fullscreenchange');
    expect(stuck(p)).toBe(true);
  });

  it('picture-in-picture (the document\'s or Safari\'s) unsticks', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    doc.pictureInPictureElement = {};
    p.media.emit('enterpictureinpicture');
    expect(stuck(p)).toBe(false);
    doc.pictureInPictureElement = null;
    p.media.emit('leavepictureinpicture');
    expect(stuck(p)).toBe(true);
    p.media.webkitPresentationMode = 'picture-in-picture';
    p.media.emit('webkitpresentationmodechanged');
    expect(stuck(p)).toBe(false);
  });

  it('an expired session notice unsticks, and its clearing sticks again', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    p.sticky.setExpired(true);
    expect(stuck(p)).toBe(false);
    p.sticky.setExpired(false);
    expect(stuck(p)).toBe(true);
  });

  it('removing the wrapper\'s data-cueflag-sticky switches it off for this player', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    p.wrapper.removeAttribute(ENABLED);
    p.enabledChanged();
    expect(stuck(p)).toBe(false);
  });
});

describe('the most recent player only', () => {
  it('the previous one unsticks when another plays, without pausing or moving focus', () => {
    const a = player(recent, doc);
    const b = player(recent, doc);
    a.media.play();
    a.ratio(0);
    a.other.focus();
    expect(stuck(a)).toBe(true);
    b.media.play();
    expect(stuck(a)).toBe(false);
    expect(a.media.pause).not.toHaveBeenCalled();
    expect(doc.activeElement).toBe(a.other);
    b.ratio(0);
    expect(stuck(b)).toBe(true);
    expect(stuck(a)).toBe(false);
  });

  it('a player that was not the most recent does not stick, even playing and out of view', () => {
    const a = player(recent, doc);
    const b = player(recent, doc);
    a.media.play();
    b.media.play();
    a.ratio(0);
    expect(stuck(a)).toBe(false);
  });
});

describe('the title bar', () => {
  it('has the video\'s name on a "Back to video" button, and a 44px-class close button with a name', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    expect(p.bar()?.parentNode).toBe(p.wrapper);
    expect(p.back()?.type).toBe('button');
    expect(p.back()?.getAttribute('aria-label')).toBe('Back to video: My video');
    expect(p.back()?.find((e) => e.classes.includes('cueflag-sticky-title'))?.textContent).toBe('My video');
    expect(p.close()?.type).toBe('button');
    expect(p.close()?.getAttribute('aria-label')).toBe('Close mini player');
    expect(p.close()?.textContent).toBe('×');
  });

  it('is made once and reused', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    const bar = p.bar();
    p.ratio(1);
    p.ratio(0);
    expect(p.bar()).toBe(bar);
    expect(p.wrapper.children.filter((c) => c.classes.includes('cueflag-sticky-bar')).length).toBe(1);
  });

  it('Back to video scrolls the placeholder to the centre, smoothly unless motion is reduced, and does not pause', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    p.back()?.dispatch('click');
    p.setReduced(true);
    p.back()?.dispatch('click');
    expect(p.wrapper.scrolls).toEqual([{ block: 'center', behavior: 'smooth' }, { block: 'center', behavior: 'auto' }]);
    expect(p.media.pause).not.toHaveBeenCalled();
    expect(stuck(p)).toBe(true); // it leaves when the scroll brings it into view
  });

  it('moves focus to the play button if the title bar goes away with focus in it', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    p.back()?.focus();
    p.ratio(1);
    expect(stuck(p)).toBe(false);
    expect(p.play.focusCalls).toEqual([{ preventScroll: true }]);
  });
});

describe('close', () => {
  it('pauses, unsticks, and does not stick again until the next play', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    p.close()?.dispatch('click');
    expect(p.media.pause).toHaveBeenCalledTimes(1);
    expect(stuck(p)).toBe(false);
    expect(p.wrapper.style.minHeight).toBe('');
    p.ratio(0.2);
    p.ratio(0);
    expect(stuck(p)).toBe(false);
    p.media.play();
    expect(stuck(p)).toBe(true);
  });

  it('moves focus to the play button, without scrolling, when it was in the mini player', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    p.close()?.focus();
    p.close()?.dispatch('click');
    expect(p.play.focusCalls).toEqual([{ preventScroll: true }]);
    expect(doc.activeElement).toBe(p.play);
  });

  it('also when focus was in the skin', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    p.other.focus();
    p.close()?.dispatch('click');
    expect(doc.activeElement).toBe(p.play);
  });

  it('leaves focus alone when it was outside the player', () => {
    const p = player(recent, doc);
    const outside = doc.createElement('input');
    p.media.play();
    p.ratio(0);
    outside.focus();
    p.close()?.dispatch('click');
    expect(doc.activeElement).toBe(outside);
    expect(p.play.focusCalls).toEqual([]);
  });
});

describe('Escape', () => {
  const key = (p: ReturnType<typeof player>, init: Record<string, unknown> = {}) => p.other.dispatch('keydown', { key: 'Escape', defaultPrevented: false, ...init });

  it('does what Close does while stuck, with focus inside', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    p.other.focus();
    key(p);
    expect(p.media.pause).toHaveBeenCalledTimes(1);
    expect(stuck(p)).toBe(false);
    expect(doc.activeElement).toBe(p.play);
  });

  it('does nothing when the player is not stuck', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(1);
    key(p);
    expect(p.media.pause).not.toHaveBeenCalled();
  });

  it('does nothing when the event was already handled', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    key(p, { defaultPrevented: true });
    expect(stuck(p)).toBe(true);
  });

  it('does nothing when a menu was open: Escape belongs to the menu, even if it has closed by the time ours runs', () => {
    const p = player(recent, doc);
    const trigger = doc.createElement('button');
    trigger.setAttribute('aria-expanded', 'true');
    p.skin.append(trigger);
    p.media.play();
    p.ratio(0);
    // Video.js's handler (on the way down, before ours on the way up) closes the menu:
    p.skin.addEventListener('keydown', () => trigger.setAttribute('aria-expanded', 'false'));
    key(p);
    expect(stuck(p)).toBe(true);
    expect(p.media.pause).not.toHaveBeenCalled();
    key(p); // the next one, with no menu open, closes
    expect(stuck(p)).toBe(false);
  });

  it('does nothing for other keys', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    key(p, { key: 'k' });
    expect(stuck(p)).toBe(true);
  });
});

describe('lifecycle', () => {
  it('stop() unsticks, removes the title bar and every listener, and forgets the player', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    p.sticky.stop();
    expect(stuck(p)).toBe(false);
    expect(p.wrapper.style.minHeight).toBe('');
    expect(p.bar()).toBeNull();
    expect(p.unobserve).toHaveBeenCalledTimes(1);
    expect(p.mq.handlers).toEqual([]);
    expect(doc.listeners.get('fullscreenchange')).toEqual([]);
    expect(p.wrapper.listeners.get('keydown')).toEqual([]);
    expect(p.wrapper.captureListeners.get('keydown')).toEqual([]);
    p.media.play(); // a late event reaches nothing
    expect(stuck(p)).toBe(false);
    expect(p.bar()).toBeNull();
  });

  it('stop() of the most recent player leaves no one most recent, so the next to play is', () => {
    const a = player(recent, doc);
    const b = player(recent, doc);
    a.media.play();
    a.sticky.stop();
    b.media.play();
    b.ratio(0);
    expect(stuck(b)).toBe(true);
  });

  it('stop() is safe twice', () => {
    const p = player(recent, doc);
    p.sticky.stop();
    expect(() => p.sticky.stop()).not.toThrow();
    expect(p.unobserve).toHaveBeenCalledTimes(1);
  });
});

describe('the source', () => {
  it('moves nothing in the DOM and writes text with textContent only', () => {
    expect(source).not.toMatch(/innerHTML|insertAdjacent|\.before\(|\.after\(|insertBefore|replaceWith|appendChild/);
  });
});

describe('the title bar comes first in tab order', () => {
  it('is put before the skin, and nothing existing is moved', () => {
    const p = player(recent, doc);
    p.media.play();
    p.ratio(0);
    expect(p.wrapper.children[0]).toBe(p.bar());
    expect(p.wrapper.children[1]).toBe(p.skin);
    expect(p.skin.parentNode).toBe(p.wrapper);
  });
  it('the source uses prepend, never a re-parenting call', () => {
    expect(source).toMatch(/wrapper\.prepend\(/);
  });
});

describe('an expired session when the sticky is made', () => {
  it('starts out blocked, and clearing the notice lets it stick', () => {
    const p = player(recent, doc, { expired: true });
    p.media.play();
    p.ratio(0);
    expect(stuck(p)).toBe(false);
    p.sticky.setExpired(false);
    expect(stuck(p)).toBe(true);
  });
});

describe('menus that Escape belongs to', () => {
  it('a native popover that is open counts (:popover-open), where the browser has it', () => {
    FakeEl.popoverSupport = true;
    try {
      const p = player(recent, doc);
      const pop = doc.createElement('div');
      pop.setAttribute('data-popover-open', '');
      p.skin.append(pop);
      p.media.play();
      p.ratio(0);
      p.other.dispatch('keydown', { key: 'Escape', defaultPrevented: false });
      expect(stuck(p)).toBe(true);
      pop.remove();
      p.other.dispatch('keydown', { key: 'Escape', defaultPrevented: false });
      expect(stuck(p)).toBe(false);
    } finally {
      FakeEl.popoverSupport = false;
    }
  });
});

describe('the play button focus goes to', () => {
  it('is the control bar\'s, not the centre one that is transparent once playing, in the real skin\'s order', () => {
    const root = new FakeDoc().createElement('media-container');
    const d = root.doc;
    for (const m of skinSource.matchAll(/<media-play-button class="([^"]*)"/g)) {
      const b = d.createElement('media-play-button');
      b.className = m[1];
      root.append(b);
    }
    expect(root.children.length).toBeGreaterThanOrEqual(2);
    expect(root.children[0].classes).toContain('video-controls-center-play'); // the centre one comes first in the document
    const found = findPlayButton(root as unknown as ParentNode) as unknown as FakeEl;
    expect(found.classes).toContain('video-controls-play-button');
  });
  it('falls back to any play button, then null', () => {
    const d = new FakeDoc();
    const root = d.createElement('media-container');
    expect(findPlayButton(root as unknown as ParentNode)).toBeNull();
    const only = d.createElement('media-play-button');
    root.append(only);
    expect(findPlayButton(root as unknown as ParentNode)).toBe(only);
  });
});

describe('StickyMap and the notice (the controller\'s wiring)', () => {
  const stub = () => ({ stuck: false, setExpired: vi.fn(), stop: vi.fn() }) as unknown as Sticky & { setExpired: ReturnType<typeof vi.fn>; stop: ReturnType<typeof vi.fn> };
  const notice = () => ({ show: vi.fn(), clear: vi.fn() });
  const wrap = (d: FakeDoc) => d.createElement('div') as unknown as HTMLElement;

  it('a second sticky for the same wrapper stops the first', () => {
    const map = new StickyMap();
    const w = wrap(doc);
    const a = stub();
    const b = stub();
    map.replace(w, a);
    map.replace(w, b);
    expect(a.stop).toHaveBeenCalledTimes(1);
    expect(b.stop).not.toHaveBeenCalled();
    expect(map.get(w)).toBe(b);
  });

  it('release removes only the sticky that is current', () => {
    const map = new StickyMap();
    const w = wrap(doc);
    const a = stub();
    const b = stub();
    map.replace(w, a);
    map.replace(w, b);
    map.release(w, a); // a stale controller's cleanup
    expect(map.get(w)).toBe(b);
    map.release(w, b);
    expect(map.get(w)).toBeUndefined();
  });

  it('stickyAware passes the notice through and tells the current sticky', () => {
    const map = new StickyMap();
    const w = wrap(doc);
    const inner = notice();
    const aware = stickyAware(inner, w, map);
    const s = stub();
    map.replace(w, s);
    aware.show('expired');
    expect(inner.show).toHaveBeenCalledWith('expired');
    expect(s.setExpired).toHaveBeenLastCalledWith(true);
    aware.clear();
    expect(inner.clear).toHaveBeenCalled();
    expect(s.setExpired).toHaveBeenLastCalledWith(false);
  });

  it('remembers a notice that showed before the sticky existed, for the one made later', () => {
    const map = new StickyMap();
    const w = wrap(doc);
    const aware = stickyAware(notice(), w, map);
    expect(map.isExpired(w)).toBe(false);
    aware.show('login');
    expect(map.isExpired(w)).toBe(true);
    aware.clear();
    expect(map.isExpired(w)).toBe(false);
  });

  it('works with no wrapper', () => {
    const aware = stickyAware(notice(), null, new StickyMap());
    expect(() => { aware.show('denied'); aware.clear(); }).not.toThrow();
  });
});

describe('a muted autoplay', () => {
  it('is no mini player, and takes the place of none, until the viewer takes over', () => {
    const watched = player(recent, doc);
    watched.media.play();
    watched.ratio(0);
    let preview = true;
    const auto = player(recent, doc, { preview: () => preview });
    auto.media.play();
    auto.ratio(0);
    expect([stuck(watched), stuck(auto)]).toEqual([true, false]);
    preview = false;
    auto.sticky.engaged();
    expect([stuck(watched), stuck(auto)]).toEqual([false, true]);
  });
});
