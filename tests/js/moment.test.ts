import { afterEach, describe, expect, it, vi } from 'vitest';
import { parseMoment, parseTime } from '../../src/lib/moment';
import { claimMoment, startAt } from '../../src/elements/moments';

describe('a moment in an address', () => {
  it('reads the usual ways to write a time', () => {
    const cases: [string, number | null][] = [['12:30', 750], ['1:02:30', 3750], ['750', 750], ['750s', 750], ['12m30s', 750], ['12m', 720], ['1h2m30s', 3750], ['0:01.5', 1.5], ['0', 0],
      ['', null], ['12:75', null], ['-5', null], ['abc', null], ['1:2:3:4', null], ['12:', null], ['1e3', null]];
    for (const [text, seconds] of cases) expect(parseTime(text), text).toBe(seconds);
  });
  it('reads the player\'s id too, and nothing else', () => {
    expect(parseMoment('#t=12:30')).toEqual({ id: '', time: 750 });
    expect(parseMoment('#Intro&t=90')).toEqual({ id: 'intro', time: 90 });
    expect(parseMoment('#t%3D12%3A30')).toEqual({ id: '', time: 750 });
    for (const hash of ['', '#', '#intro', '#t=', '#t=x', '#a&b&t=1', '#tab=2', '#part=3', '#%E0%A4%A']) expect(parseMoment(hash), hash).toBeNull();
  });
});

describe('which player it is for', () => {
  afterEach(() => vi.unstubAllGlobals());
  const page = (hash: string, search = '') => {
    const one = { id: 'cueflag-abc' } as HTMLElement;
    const two = { id: 'intro' } as HTMLElement;
    vi.stubGlobal('window', { location: { hash, search } });
    vi.stubGlobal('document', { querySelector: () => one, querySelectorAll: () => [one, two] });
    return { one, two };
  };
  it('the first, or the one named, and once', () => {
    let { one, two } = page('#t=5');
    expect([claimMoment(two), claimMoment(one), claimMoment(one)]).toEqual([null, 5, null]);
    ({ one, two } = page('#INTRO&t=6'));
    expect([claimMoment(one), claimMoment(two), claimMoment(two), claimMoment(null)]).toEqual([null, 6, null, null]);
    ({ one, two } = page('#other&t=7'));
    expect([claimMoment(one), claimMoment(two)]).toEqual([null, null]);
    ({ one, two } = page('#intro'));
    expect([claimMoment(one), claimMoment(two)]).toEqual([null, null]);
  });
});

describe('a search engine’s link to a chapter', () => {
  afterEach(() => { vi.unstubAllGlobals(); vi.resetModules(); });
  const load = async (hash: string, search: string) => {
    vi.resetModules();
    const one = { id: 'cueflag-abc' } as HTMLElement;
    const two = { id: 'intro' } as HTMLElement;
    vi.stubGlobal('window', { location: { hash, search } });
    vi.stubGlobal('document', { querySelector: () => one, querySelectorAll: () => [one, two] });
    return { one, two, claim: (await import('../../src/elements/moments')).claimMoment };
  };
  it('means the first player, once', async () => {
    const { one, two, claim } = await load('', '?a=1&cueflag_t=750');
    expect([claim(two), claim(one), claim(one)]).toEqual([null, 750, null]);
  });
  it('comes after a moment in the hash, and beside another kind of hash', async () => {
    let { one, claim } = await load('#t=5', '?cueflag_t=750');
    expect([claim(one), claim(one)]).toEqual([5, null]);
    ({ one, claim } = await load('#comments', '?cueflag_t=750'));
    expect([claim(one), claim(one)]).toEqual([750, null]);
  });
  it('is nothing when it is no time', async () => {
    for (const search of ['', '?cueflag_t=', '?cueflag_t=abc', '?cueflag_t=5%26t%3D9', '?t=750']) {
      const { one, claim } = await load('', search);
      expect(claim(one), search).toBeNull();
    }
  });
});

class Media extends EventTarget {
  currentTime = 0;
  duration = NaN;
  readyState = 0;
  fire(type: string): void { this.dispatchEvent(new Event(type)); }
  ready(duration = 100): void { this.duration = duration; this.readyState = 1; this.fire('loadedmetadata'); }
  seeked(to: number): void { this.currentTime = to; this.fire('seeked'); }
}

describe('standing there', () => {
  it('waits for the metadata, and sets it again if the first try was dropped', () => {
    const m = new Media();
    startAt(m, 30);
    expect(m.currentTime).toBe(0);
    m.ready();
    expect(m.currentTime).toBe(30);
    m.currentTime = 0; // dropped
    m.fire('canplay');
    expect(m.currentTime).toBe(30);
  });
  it('lets go once the viewer seeks elsewhere or plays on', () => {
    const m = new Media();
    startAt(m, 30);
    m.ready();
    m.seeked(30);
    m.seeked(70);
    m.fire('play');
    expect(m.currentTime).toBe(70);

    const n = new Media();
    startAt(n, 30);
    n.ready();
    n.seeked(30);
    n.currentTime = 32;
    n.fire('timeupdate');
    n.currentTime = 0; // the end's return to the start, say
    n.fire('play');
    expect(n.currentTime).toBe(0);
  });
  it('lets go when the viewer is already there, or chooses a place before it is reached', () => {
    const m = new Media();
    startAt(m, 0);
    m.ready();
    m.currentTime = 50;
    m.fire('timeupdate');
    m.fire('play');
    expect(m.currentTime).toBe(50);

    const n = new Media();
    startAt(n, 30);
    n.ready();
    n.currentTime = 70; // the slider, while the first seek is still loading
    n.fire('seeking');
    n.fire('canplay');
    n.fire('play');
    expect(n.currentTime).toBe(70);
  });
  it('ignores a moment past the end, and stops when undone', () => {
    const m = new Media();
    startAt(m, 300);
    m.ready(100);
    expect(m.currentTime).toBe(0);
    m.fire('play');
    expect(m.currentTime).toBe(0);
    const n = new Media();
    startAt(n, 30)();
    n.ready();
    expect(n.currentTime).toBe(0);
  });
});
