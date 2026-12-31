import { describe, expect, it, vi } from 'vitest';
import { Autoplay, meaning, type AutoplayMedia } from '../../src/elements/autoplay';

class FakeMedia extends EventTarget implements AutoplayMedia {
  muted = false;
  loop = false;
  paused = true;
  ended = false;
  refuse: unknown[] = [];
  play = vi.fn(() => {
    const error = this.refuse.shift();
    if (error) return Promise.reject(error);
    this.paused = false;
    this.fire('play');
    return Promise.resolve();
  });
  fire(type: string): void { this.dispatchEvent(new Event(type)); }
}
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

function setup({ loop = false } = {}) {
  const media = new FakeMedia();
  const player = new EventTarget();
  const engaged = vi.fn();
  let seen = () => {};
  const unobserve = vi.fn();
  const autoplay = new Autoplay({ media, player, loop, engaged, observe: (fn) => { seen = fn; return unobserve; } });
  autoplay.start();
  return { media, player, engaged, autoplay, unobserve, see: async () => { seen(); await settle(); } };
}
const key = (k: string, more = {}) => Object.assign(new Event('keydown'), { key: k, ...more });
const within = (event: Event, ...inside: string[]) => Object.defineProperty(event, 'target', { value: { closest: (s: string) => (inside.some((i) => s.includes(i)) ? {} : null) } });
const on = (type: string, match: boolean) => within(new Event(type), ...(match ? ['media-time-slider'] : []));

describe('muted autoplay', () => {
  it('waits to be seen, then plays muted, and is a preview until the viewer acts', async () => {
    const t = setup({ loop: true });
    expect(t.media.play).not.toHaveBeenCalled();
    await t.see();
    expect([t.media.paused, t.media.muted, t.media.loop, t.autoplay.active]).toEqual([false, true, true, true]);
    t.media.fire('volumechange'); // its own muting
    expect(t.engaged).not.toHaveBeenCalled();
  });

  it('is the viewer\'s once unmuted, and once only; the native loop ends there', async () => {
    const t = setup({ loop: true });
    await t.see();
    t.media.muted = false;
    t.media.fire('volumechange');
    t.player.dispatchEvent(new Event('click'));
    t.autoplay.engage('seek');
    expect(t.engaged.mock.calls).toEqual([['play']]);
    expect([t.media.loop, t.autoplay.active]).toEqual([false, false]);
  });

  it('a viewer who plays it before it is seen gets a normal play, with sound', async () => {
    const t = setup();
    t.player.dispatchEvent(new Event('click'));
    await t.see();
    expect(t.media.play).not.toHaveBeenCalled();
    expect(t.media.muted).toBe(false);
  });

  it('played to its end, it has its sound back, and the next play is the viewer\'s', async () => {
    const t = setup();
    await t.see();
    t.media.paused = true;
    t.media.fire('ended');
    t.media.fire('volumechange'); // its own again
    expect([t.media.muted, t.autoplay.active]).toEqual([false, true]);
    expect(t.engaged).not.toHaveBeenCalled();
    t.media.fire('play');
    expect(t.engaged).toHaveBeenCalledWith('play');
  });

  it('refused by the browser: as if it were off, sound included', async () => {
    const t = setup({ loop: true });
    t.media.refuse = [Object.assign(new Error('no'), { name: 'NotAllowedError' })];
    await t.see();
    expect([t.media.muted, t.media.loop, t.autoplay.active, t.media.play.mock.calls.length]).toEqual([false, false, false, 1]);
  });

  it('interrupted while its source was set: once more when it can play, then no more', async () => {
    const abort = () => Object.assign(new Error('load'), { name: 'AbortError' });
    const t = setup();
    t.media.refuse = [abort(), abort()];
    await t.see();
    expect(t.autoplay.active).toBe(true);
    t.media.fire('canplay');
    await settle();
    t.media.fire('canplay');
    await settle();
    expect([t.media.play.mock.calls.length, t.autoplay.active]).toEqual([2, false]);
  });

  it('paused from outside the player, the next play is the viewer\'s; the end, a new source or a hidden tab is not', async () => {
    const t = setup();
    await t.see();
    t.media.fire('pause');
    t.media.fire('emptied'); // a signed token swapped in
    t.media.fire('play');
    t.media.ended = true;
    t.media.fire('pause');
    t.media.ended = false;
    t.media.fire('play');
    vi.stubGlobal('document', { hidden: true });
    t.media.fire('pause');
    vi.unstubAllGlobals();
    t.media.fire('play');
    expect(t.engaged).not.toHaveBeenCalled();
    t.media.fire('pause'); // a media key
    expect(t.engaged).not.toHaveBeenCalled();
    t.media.fire('play');
    expect(t.engaged.mock.calls).toEqual([['play']]);
  });

  it('picture-in-picture from the browser\'s own controls is the viewer\'s', async () => {
    const t = setup();
    await t.see();
    t.media.fire('enterpictureinpicture');
    expect(t.engaged).toHaveBeenCalledWith('play');
  });

  it('paused by another player while it loads, it stays paused, a preview, until the viewer plays it', async () => {
    for (const pausedFirst of [true, false]) {
      const t = setup();
      t.media.refuse = [Object.assign(new Error('paused'), { name: 'AbortError' })];
      const seen = t.see();
      if (pausedFirst) t.media.fire('pause');
      await seen;
      t.media.fire('pause');
      t.media.fire('canplay');
      await settle();
      expect([t.media.play.mock.calls.length, t.engaged.mock.calls.length]).toEqual([1, 0]);
      t.media.fire('play');
      expect(t.engaged).toHaveBeenCalledWith('play');
    }
  });

  it('out of the page while its play is pending, it plays when it is back, and still hears the viewer', async () => {
    const t = setup();
    t.media.refuse = [Object.assign(new Error('gone'), { name: 'AbortError' })];
    const seen = t.see();
    await Promise.resolve();
    t.autoplay.stop();
    await seen;
    t.autoplay.start();
    await settle();
    expect(t.media.paused).toBe(false);
    t.player.dispatchEvent(new Event('click'));
    expect(t.engaged.mock.calls).toEqual([['play']]);
  });

  it('stopped and started again (a player moved in the page), it carries on; over, it never restarts', async () => {
    const t = setup();
    t.autoplay.stop();
    expect(t.unobserve).toHaveBeenCalled();
    t.player.dispatchEvent(new Event('click'));
    expect(t.autoplay.active).toBe(true);
    t.autoplay.start();
    await t.see();
    expect(t.media.play).toHaveBeenCalledTimes(1);
    t.autoplay.engage('play');
    t.autoplay.start();
    await t.see();
    expect(t.media.play).toHaveBeenCalledTimes(1);
  });
});

describe('what the viewer meant', () => {
  it('a click or key is a play, or a seek where it chooses a place', () => {
    expect(meaning(on('click', false))).toBe('play');
    expect(meaning(on('click', true))).toBe('seek');
    expect(meaning(on('pointerdown', true))).toBe('seek');
    expect(meaning(on('pointerdown', false))).toBeNull(); // maybe the start of a scroll
    for (const k of ['ArrowLeft', 'l', 'J', '5', 'Home']) expect(meaning(key(k)), k).toBe('seek');
    for (const k of ['k', 'm', 'Enter', 'ArrowUp', '>']) expect(meaning(key(k)), k).toBe('play');
    for (const k of ['Tab', 'Shift', 'Escape', 'PageDown', 'F5', 'ContextMenu', 'x']) expect(meaning(key(k)), k).toBeNull(); // the page's
    expect(meaning(key(' '))).toBeNull(); // told at keyup, when a button acts on it
    expect(meaning(Object.assign(new Event('keyup'), { key: ' ' }))).toBe('play');
    expect(meaning(Object.assign(new Event('keyup'), { key: 'Tab' }))).toBeNull();
    expect(meaning(within(key('ArrowLeft'), 'media-volume-slider'))).toBe('play');
    expect(meaning(within(key('5'), 'input'))).toBe('play'); // typed in a search
    expect(meaning(within(new Event('click'), 'cueflag-chapters'))).toBe('play'); // opening the menu chooses no place
    expect(meaning(key('l', { metaKey: true }))).toBeNull(); // the browser's
  });
});
