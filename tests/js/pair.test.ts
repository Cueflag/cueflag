import { afterEach, describe, expect, it, vi } from 'vitest';
import { PLAYERS, pairedPlayer } from '../../src/elements/pair';

/** A page that knows only which selectors it was asked, and answers from a table of what matches them. */
function page(matching: (selector: string) => boolean) {
  const asked: string[] = [];
  const player = { id: 'wrapper', closest: (s: string) => { asked.push(s); return matching(s) ? player : null; } };
  const doc = {
    getElementById: (id: string) => (id === 'p' ? { closest: player.closest } : null),
    querySelectorAll: (s: string) => { asked.push(s); return matching(s) ? [player] : []; },
  };
  vi.stubGlobal('document', doc);
  return { asked, player };
}

describe('pairedPlayer (live players)', () => {
  afterEach(() => vi.unstubAllGlobals());

  it('excludes live players and unavailable ones from the selector', () => {
    expect(PLAYERS).toContain(":not([data-cueflag-mode='live'])");
    expect(PLAYERS).toContain(':not(.cueflag-unavailable)');
  });

  it('asks for the same selector by `for=` and by proximity, so neither finds a live player', () => {
    const { asked } = page(() => false);
    const el = { getAttribute: (n: string) => (n === 'for' ? 'p' : null), parentElement: null, contains: () => false };
    expect(pairedPlayer(el as unknown as Element)).toBeNull();
    expect(asked).toEqual([PLAYERS, PLAYERS]);
  });

  it('pairs with a player that matches', () => {
    const { player } = page((s) => s === PLAYERS);
    const el = { getAttribute: (n: string) => (n === 'for' ? 'p' : null) };
    expect(pairedPlayer(el as unknown as Element)).toBe(player);
  });
});

/** A tiny tree: players in document order, an element's parent chain, and `for=` ids. */
function tree() {
  const player = (name: string) => {
    const p = { name, isConnected: true, contains: (n: unknown) => n === p, closest: () => p, parentElement: null as unknown, compareDocumentPosition: () => 4 /* the stamp follows it */ };
    return p;
  };
  const root = { parentElement: null as unknown, contains: (n: unknown): boolean => n === root || kids.some((k) => k === n || (k as { contains?: (x: unknown) => boolean }).contains?.(n)) };
  const kids: unknown[] = [];
  const state = { players: [] as ReturnType<typeof player>[], ids: new Map<string, ReturnType<typeof player>>() };
  const doc = {
    getElementById: (id: string) => { const p = state.ids.get(id); return p ? { closest: () => p } : null; },
    querySelectorAll: () => state.players.filter((p) => p.isConnected),
  };
  vi.stubGlobal('document', doc);
  return { player, state, root, kids };
}

describe('pairedPlayer (a playlist)', () => {
  afterEach(() => vi.unstubAllGlobals());

  it('a time stamp or a link means the video showing, a transcript the one it had', () => {
    const t = tree();
    vi.stubGlobal('Node', { DOCUMENT_POSITION_FOLLOWING: 4 });
    const [first, second] = ['first', 'second'].map((n) => ({ ...t.player(n), away: false, matches() { return this.away; } }));
    second.away = true;
    t.state.players = [first, second] as never;
    const el = (localName: string) => ({ localName, getAttribute: () => null, parentElement: t.root, contains: () => false }) as unknown as Element;
    const [stamp, link, transcript] = [el('cueflag-time'), el('a'), el('cueflag-transcript')];
    t.root.contains = () => true;
    expect([pairedPlayer(stamp), pairedPlayer(link), pairedPlayer(transcript)]).toEqual([first, first, first]);
    first.away = true;
    second.away = false;
    expect([pairedPlayer(stamp), pairedPlayer(link)]).toEqual([second, second]);
    expect(pairedPlayer(transcript)).toBe(first);
  });
});

describe('pairedPlayer (stable pairing, R6)', () => {
  afterEach(() => vi.unstubAllGlobals());

  // Proximity is stubbed through the real nearestPlayer: the transcript's parent is the root, which holds the players.
  function setup() {
    const t = tree();
    const first = t.player('first');
    const second = t.player('second');
    t.state.players = [first];
    const stamp = {
      getAttribute: (_n: string): string | null => null,
      parentElement: t.root,
      contains: () => false,
    };
    vi.stubGlobal('Node', { DOCUMENT_POSITION_FOLLOWING: 4 });
    t.root.contains = (n: unknown) => n === stamp || t.state.players.includes(n as never);
    return { ...t, first, second, stamp };
  }

  it('keeps its player after a second player is inserted nearer to it', () => {
    const { first, second, state, stamp } = setup();
    expect(pairedPlayer(stamp as unknown as Element)).toBe(first);
    state.players = [first, second]; // the second sits after the first and before the stamp: nearer
    expect(pairedPlayer(stamp as unknown as Element)).toBe(first);
  });

  it('re-pairs when its player is removed from the page', () => {
    const { first, second, state, stamp } = setup();
    expect(pairedPlayer(stamp as unknown as Element)).toBe(first);
    first.isConnected = false;
    state.players = [first, second];
    expect(pairedPlayer(stamp as unknown as Element)).toBe(second);
  });

  it('lets for= override the memo, and follows it when it changes', () => {
    const { first, second, state, stamp } = setup();
    expect(pairedPlayer(stamp as unknown as Element)).toBe(first);
    state.players = [first, second];
    state.ids.set('b', second);
    expect(pairedPlayer(stamp as unknown as Element)).toBe(first);
    stamp.getAttribute = (n: string) => (n === 'for' ? 'b' : null);
    expect(pairedPlayer(stamp as unknown as Element)).toBe(second);
    state.ids.delete('b'); // the named player is gone: the last answer stands while it is connected
    expect(pairedPlayer(stamp as unknown as Element)).toBe(second);
  });

  it('does not search the page again while the remembered player is still connected', () => {
    const { first, state, stamp } = setup();
    pairedPlayer(stamp as unknown as Element);
    const spy = vi.spyOn(document, 'querySelectorAll');
    pairedPlayer(stamp as unknown as Element);
    expect(spy).not.toHaveBeenCalled();
    expect(state.players[0]).toBe(first);
  });
});
