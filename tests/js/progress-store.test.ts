import { beforeEach, describe, expect, it } from 'vitest';
import { MAX_ENTRIES, ProgressStore, resetMemory, storageKey, type Entry } from '../../src/lib/progress-store';

class FakeStorage {
  readonly data = new Map<string, string>();
  fail: 'none' | 'get' | 'set' | 'all' = 'none';
  getItem(key: string): string | null {
    if (this.fail === 'get' || this.fail === 'all') throw new DOMException('blocked', 'SecurityError');
    return this.data.get(key) ?? null;
  }
  setItem(key: string, value: string): void {
    if (this.fail === 'set' || this.fail === 'all') throw new DOMException('full', 'QuotaExceededError');
    this.data.set(key, value);
  }
  removeItem(key: string): void { this.data.delete(key); }
}

const SITE = 'a1b2c3d4';
const ACCOUNT = '0123456789abcdef';
const entry = (over: Partial<Entry> = {}): Entry => ({ pos: 1230, dur: 6000, ranges: [[0, 1230]], base: null, dirty: false, at: 0, ...over });

let storage: FakeStorage;
let clock: number;
const make = (account = ACCOUNT, site = SITE) => new ProgressStore({ site, account, storage: () => storage as unknown as Storage, now: () => clock });

beforeEach(() => {
  storage = new FakeStorage();
  clock = 1_000;
  resetMemory();
});

describe('keys', () => {
  it('is cueflag:progress:<site>:<account>, and v for a visitor', () => {
    expect(storageKey(SITE, ACCOUNT)).toBe(`cueflag:progress:${SITE}:${ACCOUNT}`);
    expect(storageKey(SITE, '')).toBe(`cueflag:progress:${SITE}:v`);
  });

  it('keeps a visitor’s and a member’s progress apart, and one member’s from another’s', () => {
    make('').set('mux:abc', entry({ pos: 100 }));
    make(ACCOUNT).set('mux:abc', entry({ pos: 200 }));
    make('ffffffffffffffff').set('mux:abc', entry({ pos: 300 }));
    expect(make('').get('mux:abc')?.pos).toBe(100);
    expect(make(ACCOUNT).get('mux:abc')?.pos).toBe(200);
    expect(make('ffffffffffffffff').get('mux:abc')?.pos).toBe(300);
    expect([...storage.data.keys()].sort()).toEqual([
      `cueflag:progress:${SITE}:${ACCOUNT}`, `cueflag:progress:${SITE}:ffffffffffffffff`, `cueflag:progress:${SITE}:v`,
    ].sort());
  });

  it('keeps sites on one origin apart', () => {
    make(ACCOUNT, 'aaaaaaaa').set('mux:abc', entry({ pos: 1 }));
    expect(make(ACCOUNT, 'bbbbbbbb').get('mux:abc')).toBeNull();
  });

  it('never moves a visitor’s entry to a member: logging in finds nothing', () => {
    make('').set('mux:abc', entry());
    expect(make(ACCOUNT).get('mux:abc')).toBeNull();
  });
});

describe('entries', () => {
  it('round-trips an entry and stamps `at` from the clock', () => {
    const store = make();
    store.set('mux:abc', entry({ base: 4, dirty: true }));
    clock = 5_000;
    store.set('mux:def', entry());
    expect(make().get('mux:abc')).toEqual(entry({ base: 4, dirty: true, at: 1_000 }));
    expect(make().get('mux:def')?.at).toBe(5_000);
  });

  it('writes the value as { entries: { … } }', () => {
    make().set('mux:abc', entry());
    expect(JSON.parse(storage.data.get(storageKey(SITE, ACCOUNT)) ?? '')).toEqual({ entries: { 'mux:abc': entry({ at: 1_000 }) } });
  });

  it('removes one entry', () => {
    const store = make();
    store.set('mux:abc', entry());
    store.remove('mux:abc');
    expect(store.get('mux:abc')).toBeNull();
  });

  it('keeps at most 200 entries and evicts the oldest `at`', () => {
    const store = make();
    for (let i = 0; i < MAX_ENTRIES; i++) { clock = 1_000 + i; store.set(`mux:v${i}`, entry()); }
    clock = 1_000 + MAX_ENTRIES;
    store.get('mux:v0'); // reading does not refresh
    store.set('mux:new', entry());
    const keys = Object.keys((JSON.parse(storage.data.get(storageKey(SITE, ACCOUNT)) ?? '') as { entries: object }).entries);
    expect(keys).toHaveLength(MAX_ENTRIES);
    expect(keys).not.toContain('mux:v0');
    expect(keys).toContain('mux:v1');
    expect(keys).toContain('mux:new');
  });

  it('rewriting an entry makes it the newest', () => {
    const store = make();
    for (let i = 0; i < MAX_ENTRIES; i++) { clock = 1_000 + i; store.set(`mux:v${i}`, entry()); }
    clock = 5_000;
    store.set('mux:v0', entry({ pos: 7 }));
    clock = 5_001;
    store.set('mux:new', entry());
    expect(store.get('mux:v0')?.pos).toBe(7);
    expect(store.get('mux:v1')).toBeNull();
  });

  it('bounds the ranges of an entry to 100, as the server does', () => {
    const many = Array.from({ length: 150 }, (_, i) => [i * 10, i * 10 + 5] as const);
    const store = make();
    store.set('mux:abc', entry({ ranges: many }));
    expect(store.get('mux:abc')?.ranges).toHaveLength(100);
  });

  it('reads defensively: damaged JSON, wrong shapes and bad numbers are dropped, not thrown', () => {
    const key = storageKey(SITE, ACCOUNT);
    storage.data.set(key, '{not json');
    expect(make().get('mux:abc')).toBeNull();
    storage.data.set(key, JSON.stringify({ entries: { 'mux:a': { pos: 'x' }, 'mux:b': null, 'mux:c': entry({ pos: -5, dur: 1.5 }), 'mux:d': { ...entry(), ranges: [[5, 1], 'x', [1, 2]], base: 'z', dirty: 'yes' } } }));
    const store = make();
    expect(store.get('mux:a')).toBeNull();
    expect(store.get('mux:b')).toBeNull();
    expect(store.get('mux:c')).toBeNull();
    expect(store.get('mux:d')).toEqual({ pos: 1230, dur: 6000, ranges: [[1, 2]], base: null, dirty: false, at: 0 });
    storage.data.set(key, JSON.stringify([1, 2]));
    expect(make().get('mux:abc')).toBeNull();
  });

  it('is safe with a media key like __proto__', () => {
    const store = make();
    store.set('__proto__', entry({ pos: 9 }));
    expect(store.get('__proto__')?.pos).toBe(9);
    expect(({} as { pos?: number }).pos).toBeUndefined();
  });
});

describe('storage that fails', () => {
  it('blocked storage (the getter throws) falls back to memory for the page', () => {
    const store = new ProgressStore({ site: SITE, account: ACCOUNT, storage: () => { throw new DOMException('denied', 'SecurityError'); }, now: () => clock });
    expect(() => store.set('mux:abc', entry())).not.toThrow();
    expect(store.get('mux:abc')?.pos).toBe(1230);
  });

  it('no storage at all (null) is memory too', () => {
    const store = new ProgressStore({ site: SITE, account: ACCOUNT, storage: () => null, now: () => clock });
    store.set('mux:abc', entry());
    expect(store.get('mux:abc')?.pos).toBe(1230);
  });

  it('a read that throws falls back to memory without losing what was written', () => {
    const store = make();
    store.set('mux:abc', entry({ pos: 50 }));
    storage.fail = 'all';
    expect(() => store.get('mux:abc')).not.toThrow();
    expect(() => store.set('mux:def', entry({ pos: 60 }))).not.toThrow();
    expect(store.get('mux:def')?.pos).toBe(60);
  });

  it('a full storage (setItem throws) keeps the entry in memory, and the next reads use it', () => {
    const store = make();
    storage.fail = 'set';
    store.set('mux:abc', entry({ pos: 70 }));
    storage.fail = 'none';
    expect(store.get('mux:abc')?.pos).toBe(70);
    expect(storage.data.size).toBe(0); // storage came back, but memory stays the page's truth
  });

  it('removeItem is never needed: remove() with failing storage does not throw', () => {
    const store = make();
    store.set('mux:abc', entry());
    storage.fail = 'all';
    expect(() => store.remove('mux:abc')).not.toThrow();
  });

  it('every storage call is inside a try', () => {
    const calls: string[] = [];
    const spy = {
      getItem: () => { calls.push('get'); throw new Error('x'); },
      setItem: () => { calls.push('set'); throw new Error('x'); },
    } as unknown as Storage;
    const store = new ProgressStore({ site: SITE, account: '', storage: () => spy, now: () => clock });
    expect(() => { store.set('mux:abc', entry()); store.get('mux:abc'); store.remove('mux:abc'); }).not.toThrow();
    expect(calls.length).toBeGreaterThan(0);
  });
});
