import { afterEach, describe, expect, it, vi } from 'vitest';
import { seekAndPlay, seekMedia } from '../../src/lib/seek';

describe('seekAndPlay', () => {
  const store = () => {
    const calls: string[] = [];
    return {
      calls,
      seek: vi.fn((t: number) => { calls.push(`seek ${t}`); return new Promise(() => {}); }), // never settles
      play: vi.fn(() => { calls.push('play'); return Promise.resolve(); }),
    };
  };

  it('seeks and plays in the same task, without waiting for the seek', () => {
    const s = store();
    seekAndPlay(s, 42.5);
    expect(s.calls).toEqual(['seek 42.5', 'play']); // synchronously: the user gesture still holds
  });

  it('a negative time is the start', () => {
    const s = store();
    seekAndPlay(s, -3);
    expect(s.seek).toHaveBeenCalledWith(0);
  });

  it('a store with no media yet throws: nothing was done', () => {
    expect(seekAndPlay({ seek: () => { throw new Error('NO_TARGET'); }, play: () => { throw new Error('NO_TARGET'); } }, 5)).toBe(false);
  });

  it.each([NaN, Infinity, -Infinity])('does nothing for %s', (t) => {
    const s = store();
    seekAndPlay(s, t);
    expect(s.calls).toEqual([]);
  });

  it('does nothing without a store', () => expect(() => seekAndPlay(null, 1)).not.toThrow());

  it('swallows a refused seek or play (autoplay blocked, media detached)', () => {
    const refused = () => { const p = Promise.reject(new Error('no')); vi.spyOn(p, 'catch'); return p; };
    const s = { seek: vi.fn(refused), play: vi.fn(refused) };
    seekAndPlay(s, 1);
    expect(s.seek.mock.results[0].value.catch).toHaveBeenCalled();
    expect(s.play.mock.results[0].value.catch).toHaveBeenCalled();
  });
});

describe('seekAndPlay result', () => {
  it('true when it seeked, false with no store or no time', () => {
    const s = { seek: vi.fn(() => Promise.resolve()), play: vi.fn(() => Promise.resolve()) };
    expect(seekAndPlay(s, 3)).toBe(true);
    expect(seekAndPlay(null, 3)).toBe(false);
    expect(seekAndPlay(s, NaN)).toBe(false);
  });
});

describe('seekMedia (the fallback while the controller has no store yet)', () => {
  const media = () => {
    const calls: string[] = [];
    const m = { calls, _t: 0, get currentTime() { return this._t; }, set currentTime(v: number) { calls.push(`time ${v}`); this._t = v; }, play: vi.fn(() => { calls.push('play'); return Promise.resolve(); }) };
    return m;
  };

  it('sets the time and plays in the same task', () => {
    const m = media();
    expect(seekMedia(m, 12)).toBe(true);
    expect(m.calls).toEqual(['time 12', 'play']);
  });

  it('a negative time is the start', () => {
    const m = media();
    seekMedia(m, -1);
    expect(m.calls[0]).toBe('time 0');
  });

  it('no media or no time: false, nothing done', () => {
    const m = media();
    expect(seekMedia(null, 3)).toBe(false);
    expect(seekMedia(m, Infinity)).toBe(false);
    expect(m.calls).toEqual([]);
  });

  it('a play() that rejects (no gesture) or throws is swallowed', () => {
    expect(seekMedia({ currentTime: 0, play: () => Promise.reject(new Error('NotAllowed')) }, 1)).toBe(true);
    expect(seekMedia({ currentTime: 0, play: () => { throw new Error('x'); } }, 1)).toBe(true);
  });
});

describe('seekMedia and custom elements', () => {
  afterEach(() => vi.unstubAllGlobals());
  const el = (localName: string) => ({ localName, currentTime: 0, play: vi.fn(() => Promise.resolve()) });

  it('a custom media element that has not upgraded yet is left alone', () => {
    vi.stubGlobal('customElements', { get: () => undefined });
    const m = el('mux-video');
    expect(seekMedia(m, 5)).toBe(false);
    expect(m.currentTime).toBe(0);
    expect(m.play).not.toHaveBeenCalled();
  });

  it('once it is defined, it is seeked', () => {
    vi.stubGlobal('customElements', { get: (n: string) => (n === 'mux-video' ? class {} : undefined) });
    const m = el('mux-video');
    expect(seekMedia(m, 5)).toBe(true);
    expect(m.currentTime).toBe(5);
  });

  it('no custom element registry at all: a dashed name is not trusted', () => {
    vi.stubGlobal('customElements', undefined);
    expect(seekMedia(el('mux-video'), 5)).toBe(false);
  });

  it('a plain <video> needs no registry', () => {
    vi.stubGlobal('customElements', undefined);
    expect(seekMedia(el('video'), 5)).toBe(true);
  });
});
