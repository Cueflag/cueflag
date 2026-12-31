import { runInNewContext } from 'node:vm';
import { describe, expect, it } from 'vitest';
import editorSource from '../../cueflag/blocks/player/editor.js?raw';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';

/* The Mux picker's pure parts (helpers.js): what editor.js decides, tested without WordPress. */

interface Item {
  asset_id: string; title: string; duration: number | null; status: string; created_at: number;
  playback_ids: { id: string; policy: string }[];
}
interface I18n { __: (s: string) => string; _n: (one: string, many: string, n: number) => string; sprintf: (f: string, ...a: unknown[]) => string }
interface Node { tag: string; props: Record<string, unknown> | null; children: unknown[] }
interface Helpers {
  formatDuration: (s: number | null, i: I18n) => string;
  rowName: (item: Item, i: I18n, date?: (t: number) => string) => string;
  shouldLookUp: (key: string, initial: string | null) => boolean;
  mergeItems: (old: Item[], incoming: Item[], replace: boolean) => Item[];
  failureText: (failed: { rateLimited: boolean } | null, left: number, i: I18n) => string;
  titleOf: (item: Item) => string;
  rowContent: (el: (tag: unknown, props: Record<string, unknown> | null, ...children: unknown[]) => Node, item: Item, i: I18n, date: (t: number) => string) => unknown[];
  thumbnailUrl: (item: Item) => string;
  assetsPath: (cursor: string) => string;
  playbackPath: (id: string) => string;
  retryAfterSeconds: (header: string | null, now: number) => number | null;
  failure: (err: unknown, now?: number) => { rateLimited: boolean; retryAfter: number };
  chooseAttributes: (a: Record<string, string>, item: Item, pid: string) => Record<string, string>;
  lookupResult: (answer: unknown, signedNow: boolean) => { attributes: Record<string, string>; notice: string } | null;
  lookupNotice: (kind: string, i: I18n) => string;
  filterItems: (items: Item[], q: string) => Item[];
  lookupId: (value: string) => string;
  isChoosable: (item: Item) => boolean;
  mayMoveFocus: (active: { tagName?: string; hasAttribute?: (name: string) => boolean } | null) => boolean;
}
const window: { cueflagBlockHelpers?: Helpers } = {};
runInNewContext(helpersSource, { window, URL }, { filename: 'helpers.js' });
const h = window.cueflagBlockHelpers!;

const sprintf = (f: string, ...a: unknown[]) => {
  let n = 0;
  return f.replace(/%(?:(\d)\$)?[sd]/g, (_m, pos) => String(a[pos ? Number(pos) - 1 : n++]));
};
const i18n: I18n = { __: (s) => s, _n: (one, many, n) => (n === 1 ? one : many), sprintf };

const item = (o: Partial<Item> = {}): Item => ({
  asset_id: 'asset1', title: 'Training 12', duration: 3840, status: 'ready', created_at: 1700000000,
  playback_ids: [{ id: 'pubId1', policy: 'public' }], ...o,
});

describe('formatDuration', () => {
  it('writes hours and minutes, minutes and seconds, or seconds', () => {
    expect(h.formatDuration(3840, i18n)).toBe('1 hour 4 minutes');
    expect(h.formatDuration(252, i18n)).toBe('4 minutes 12 seconds');
    expect(h.formatDuration(61, i18n)).toBe('1 minute 1 second');
    expect(h.formatDuration(45, i18n)).toBe('45 seconds');
    expect(h.formatDuration(7200, i18n)).toBe('2 hours');
    expect(h.formatDuration(3600 + 59.6, i18n)).toBe('1 hour 1 minute');
  });
  it('is empty when the length is unknown', () => {
    expect(h.formatDuration(null, i18n)).toBe('');
    expect(h.formatDuration(0, i18n)).toBe('');
    expect(h.formatDuration(NaN, i18n)).toBe('');
  });
});

describe('rows', () => {
  it('names a row in full: title, length, signed', () => {
    expect(h.rowName(item(), i18n)).toBe('Training 12, 1 hour 4 minutes');
    expect(h.rowName(item({ playback_ids: [{ id: 's1', policy: 'signed' }] }), i18n)).toBe('Training 12, 1 hour 4 minutes, signed');
    expect(h.rowName(item({ playback_ids: [{ id: 's1', policy: 'drm' }] }), i18n)).toBe('Training 12, 1 hour 4 minutes, signed');
  });
  it('says Untitled, and why a row can\'t be chosen', () => {
    expect(h.rowName(item({ title: '  ', duration: null }), i18n)).toBe('Untitled');
    expect(h.rowName(item({ status: 'preparing' }), i18n)).toBe('Training 12, 1 hour 4 minutes, preparing, not available yet');
    expect(h.isChoosable(item())).toBe(true);
    expect(h.isChoosable(item({ status: 'errored' }))).toBe(false);
    expect(h.isChoosable(item({ playback_ids: [] }))).toBe(false);
  });
  it('renders a hostile title as text, never markup', () => {
    const title = '<img src=x onerror=alert(1)>';
    const el = (tag: unknown, props: Record<string, unknown> | null, ...children: unknown[]): Node => ({ tag: String(tag), props, children });
    const tree = h.rowContent(el, item({ title, playback_ids: [{ id: 's1', policy: 'signed' }] }), i18n, () => 'Nov 14, 2023');
    const seen: string[] = [];
    const walk = (n: unknown) => {
      if (typeof n === 'string') seen.push(n);
      else if (Array.isArray(n)) n.forEach(walk);
      else if (n && typeof n === 'object') {
        const node = n as Node;
        expect(Object.keys(node.props ?? {})).not.toContain('dangerouslySetInnerHTML');
        expect(Object.keys(node.props ?? {})).not.toContain('innerHTML');
        expect(node.tag).not.toBe('img'); // the title didn't become an element (a signed row has no thumbnail)
        node.children.forEach(walk);
      }
    };
    walk(tree);
    expect(seen).toContain(title);
  });
  it('never puts HTML-injecting APIs in the editor', () => {
    for (const bad of ['dangerouslySetInnerHTML', 'RawHTML', 'innerHTML', 'insertAdjacentHTML']) {
      expect(editorSource).not.toContain(bad);
      expect(helpersSource).not.toContain(bad);
    }
  });
});

describe('thumbnails', () => {
  it('shows only a public ID\'s 160 px image', () => {
    expect(h.thumbnailUrl(item())).toBe('https://image.mux.com/pubId1/thumbnail.webp?width=160');
  });
  it('never asks image.mux.com about a signed or drm ID', () => {
    expect(h.thumbnailUrl(item({ playback_ids: [{ id: 's1', policy: 'signed' }] }))).toBe('');
    expect(h.thumbnailUrl(item({ playback_ids: [{ id: 'd1', policy: 'drm' }] }))).toBe('');
    expect(h.thumbnailUrl(item({ playback_ids: [{ id: 'x1', policy: 'mystery' }] }))).toBe('');
    // a signed first ID doesn't hide a public second one
    expect(h.thumbnailUrl(item({ playback_ids: [{ id: 's1', policy: 'signed' }, { id: 'p2', policy: 'public' }] }))).toBe('https://image.mux.com/p2/thumbnail.webp?width=160');
  });
  it('refuses an ID that isn\'t [A-Za-z0-9]', () => {
    expect(h.thumbnailUrl(item({ playback_ids: [{ id: 'a/../b', policy: 'public' }] }))).toBe('');
  });
});

describe('paths', () => {
  it('asks for the first page with no cursor, empty or not', () => {
    expect(h.assetsPath('')).toBe('/cueflag/v1/mux/assets');
    expect(h.assetsPath(undefined as unknown as string)).toBe('/cueflag/v1/mux/assets');
  });
  it('percent-encodes a cursor so + / = survive', () => {
    const cursor = 'a+b/c==&d e';
    const path = h.assetsPath(cursor);
    expect(path).not.toMatch(/cursor=[^&]*[+/= ]/);
    const q = new URL(path, 'https://x.invalid').searchParams;
    expect(q.get('cursor')).toBe(cursor);
    expect([...q.keys()]).toEqual(['cursor']);
  });
  it('builds the lookup path from a valid ID only', () => {
    expect(h.playbackPath('abc123')).toBe('/cueflag/v1/mux/playback/abc123');
    expect(h.lookupId(' abc123 ')).toBe('abc123');
    expect(h.lookupId('https://stream.mux.com/abc123.m3u8')).toBe('abc123');
    expect(h.lookupId('a/b')).toBe('');
    expect(h.lookupId('')).toBe('');
    expect(h.lookupId('x'.repeat(128))).toBe('x'.repeat(128));
    expect(h.lookupId('x'.repeat(129))).toBe('');
  });
});

describe('failures', () => {
  const response = (status: number, retry?: string) => ({ status, headers: { get: (n: string) => (n.toLowerCase() === 'retry-after' && retry !== undefined ? retry : null) } });
  it('reads Retry-After as seconds or a date, bounded', () => {
    expect(h.retryAfterSeconds('12', 0)).toBe(12);
    expect(h.retryAfterSeconds(' 7 ', 0)).toBe(7);
    expect(h.retryAfterSeconds('0', 0)).toBe(1);
    expect(h.retryAfterSeconds('99999', 0)).toBe(300);
    expect(h.retryAfterSeconds('Wed, 21 Oct 2015 07:28:30 GMT', Date.parse('Wed, 21 Oct 2015 07:28:00 GMT'))).toBe(30);
    expect(h.retryAfterSeconds('Wed, 21 Oct 2015 07:28:30 GMT', Date.parse('Wed, 21 Oct 2015 09:00:00 GMT'))).toBe(1);
    expect(h.retryAfterSeconds('soon', 0)).toBeNull();
    expect(h.retryAfterSeconds('-5', 0)).toBeNull();
    expect(h.retryAfterSeconds('1.5', 0)).toBeNull();
    expect(h.retryAfterSeconds(null, 0)).toBeNull();
  });
  it('waits when Mux or the site asks us to', () => {
    expect(h.failure(response(429, '20'))).toEqual({ rateLimited: true, retryAfter: 20 });
    expect(h.failure(response(503, '60'))).toEqual({ rateLimited: true, retryAfter: 60 });
    expect(h.failure(response(429))).toEqual({ rateLimited: true, retryAfter: 5 }); // no header: a short default
  });
  it('treats everything else as an ordinary failure', () => {
    expect(h.failure(response(503))).toEqual({ rateLimited: false, retryAfter: 0 }); // cueflag_mux_off: no Retry-After
    for (const e of [response(502), response(504), response(403), response(401), response(400), response(404)]) {
      expect(h.failure(e)).toEqual({ rateLimited: false, retryAfter: 0 });
    }
    // apiFetch's invalid_json, a network TypeError, junk
    expect(h.failure({ code: 'invalid_json', message: 'x' })).toEqual({ rateLimited: false, retryAfter: 0 });
    expect(h.failure(new TypeError('Failed to fetch'))).toEqual({ rateLimited: false, retryAfter: 0 });
    expect(h.failure(undefined)).toEqual({ rateLimited: false, retryAfter: 0 });
    expect(h.failure(null)).toEqual({ rateLimited: false, retryAfter: 0 });
    expect(h.failure({ status: 429, headers: null })).toEqual({ rateLimited: true, retryAfter: 5 });
  });
});

describe('choosing', () => {
  const a = { playbackId: '', title: '', signed: '' };
  it('sets the ID, and the title only when it is empty', () => {
    expect(h.chooseAttributes(a, item(), 'pubId1')).toEqual({ playbackId: 'pubId1', title: 'Training 12' });
    expect(h.chooseAttributes({ ...a, title: '  ' }, item(), 'pubId1').title).toBe('Training 12');
    expect(h.chooseAttributes({ ...a, title: 'Mine' }, item(), 'pubId1')).toEqual({ playbackId: 'pubId1' });
    expect(h.chooseAttributes(a, item({ title: ' ' }), 'pubId1')).toEqual({ playbackId: 'pubId1' });
  });
  it('turns signed on for a signed or drm ID, and off for a public one', () => {
    const it2 = item({ playback_ids: [{ id: 's1', policy: 'signed' }, { id: 'p1', policy: 'public' }] });
    expect(h.chooseAttributes(a, it2, 's1').signed).toBe('on');
    expect(h.chooseAttributes(a, it2, 'p1')).not.toHaveProperty('signed');
    expect(h.chooseAttributes({ ...a, signed: 'on' }, it2, 'p1').signed).toBe('');
    const odd = item({ playback_ids: [{ id: 'o1', policy: 'later' }] }); // a policy we don't know leaves it alone
    expect(h.chooseAttributes({ ...a, signed: 'on' }, odd, 'o1').signed).not.toBe('');
    expect(h.chooseAttributes(a, item({ playback_ids: [{ id: 'd1', policy: 'drm' }] }), 'd1').signed).toBe('on');
  });
});

describe('lookup answers', () => {
  it('signed turns signed on, and says so once', () => {
    expect(h.lookupResult({ policy: 'signed' }, false)).toEqual({ attributes: { signed: 'on' }, notice: 'signed' });
    expect(h.lookupResult({ policy: 'signed' }, true)).toBeNull(); // already on: nothing to say
  });
  it('drm is treated as signed, and the author is told it is unsupported', () => {
    expect(h.lookupResult({ policy: 'drm' }, false)).toEqual({ attributes: { signed: 'on' }, notice: 'drm' });
    expect(h.lookupResult({ policy: 'drm' }, true)).toEqual({ attributes: {}, notice: 'drm' });
  });
  it('public turns signed off, and says so once', () => {
    expect(h.lookupResult({ policy: 'public' }, true)).toEqual({ attributes: { signed: '' }, notice: 'public' });
    expect(h.lookupNotice('public', i18n)).toBe('This playback ID is public: Signed playback is off.');
  });
  it('public on an unsigned player, and junk, change nothing', () => {
    expect(h.lookupResult({}, true)).toBeNull();
    expect(h.lookupResult({ policy: 'public' }, false)).toBeNull();
    expect(h.lookupResult({}, false)).toBeNull();
    expect(h.lookupResult(null, false)).toBeNull();
    expect(h.lookupResult('x', false)).toBeNull();
  });
  it('words the notices', () => {
    expect(h.lookupNotice('signed', i18n)).toBe('This playback ID is signed: Signed playback is on.');
    expect(h.lookupNotice('drm', i18n)).toContain('DRM playback IDs aren\u2019t supported');
  });
});

describe('search', () => {
  const items = [
    item({ asset_id: 'a1', title: 'Training 12', playback_ids: [{ id: 'AbC123', policy: 'public' }] }),
    item({ asset_id: 'a2', title: 'Welcome', playback_ids: [{ id: 'zzz999', policy: 'signed' }] }),
    item({ asset_id: 'a3', title: '', playback_ids: [] }),
  ];
  it('matches title, playback ID or asset ID, ignoring case and padding', () => {
    expect(h.filterItems(items, 'train')).toEqual([items[0]]);
    expect(h.filterItems(items, ' abc12 ')).toEqual([items[0]]);
    expect(h.filterItems(items, 'ZZZ')).toEqual([items[1]]);
    expect(h.filterItems(items, 'a3')).toEqual([items[2]]);
    expect(h.filterItems(items, '')).toEqual(items);
    expect(h.filterItems(items, 'nope')).toEqual([]);
  });
});

describe('row names carry the visible date', () => {
  it('adds the date after the length when it can write one', () => {
    const date = () => 'Nov 14, 2023';
    expect(h.rowName(item(), i18n, date)).toBe('Training 12, 1 hour 4 minutes, Nov 14, 2023');
    expect(h.rowName(item({ playback_ids: [{ id: 's1', policy: 'signed' }] }), i18n, date)).toBe('Training 12, 1 hour 4 minutes, Nov 14, 2023, signed');
    expect(h.rowName(item({ created_at: 0 }), i18n, date)).toBe('Training 12, 1 hour 4 minutes');
  });
});

describe('when to look an ID up', () => {
  it('waits for 8 characters', () => {
    expect(h.shouldLookUp('abc1234', null)).toBe(false);
    expect(h.shouldLookUp('abc12345', null)).toBe(true);
    expect(h.shouldLookUp('', null)).toBe(false);
  });
  it('never looks up the ID the block opened with, until it has changed', () => {
    expect(h.shouldLookUp('abc12345', 'abc12345')).toBe(false); // on load
    expect(h.shouldLookUp('abc12345', null)).toBe(true); // changed away and back: initial cleared
    expect(h.shouldLookUp('zzz99999', 'abc12345')).toBe(true);
  });
});

describe('merging pages', () => {
  const a = item({ asset_id: 'a' }), b = item({ asset_id: 'b' }), c = item({ asset_id: 'c' });
  it('drops repeats across pages and within one page', () => {
    expect(h.mergeItems([a, b], [b, c, c], false).map((i) => i.asset_id)).toEqual(['a', 'b', 'c']);
    expect(h.mergeItems([], [a, a, b], true).map((i) => i.asset_id)).toEqual(['a', 'b']);
  });
  it('replaces on the first page', () => {
    expect(h.mergeItems([a], [b], true)).toEqual([b]);
  });
});

describe('failure text', () => {
  it('names the wait only while there is one', () => {
    expect(h.failureText({ rateLimited: true }, 20, i18n)).toBe('Mux asked us to slow down. Try again in 20 seconds.');
    expect(h.failureText({ rateLimited: true }, 1, i18n)).toBe('Mux asked us to slow down. Try again in 1 second.');
    const plain = 'We couldn\u2019t load your Mux videos. Please try again.';
    expect(h.failureText({ rateLimited: true }, 0, i18n)).toBe(plain);
    expect(h.failureText({ rateLimited: false }, 9, i18n)).toBe(plain);
    expect(h.failureText(null, 0, i18n)).toBe(plain);
  });
});

describe('mayMoveFocus: the focus effect after a page loads', () => {
  const at = (tagName: string, attrs: string[] = []) => ({ tagName, hasAttribute: (name: string) => attrs.includes(name) });

  it('moves focus when it is still on the paging button that started the load', () => {
    expect(h.mayMoveFocus(at('BUTTON', ['data-cueflag-pager']))).toBe(true);
  });

  it('moves focus when nothing has it (the button went away with the last page): the page or the modal frame', () => {
    expect(h.mayMoveFocus(null)).toBe(true);
    expect(h.mayMoveFocus(at('BODY'))).toBe(true);
    expect(h.mayMoveFocus(at('DIV'))).toBe(true);
  });

  it('leaves focus alone when the author moved into the search field or onto a row while the page loaded', () => {
    expect(h.mayMoveFocus(at('INPUT'))).toBe(false);
    expect(h.mayMoveFocus(at('BUTTON', ['data-asset-id']))).toBe(false);
    expect(h.mayMoveFocus(at('TEXTAREA'))).toBe(false);
    expect(h.mayMoveFocus(at('SELECT'))).toBe(false);
    expect(h.mayMoveFocus(at('A'))).toBe(false);
  });
});
