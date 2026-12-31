import { describe, expect, it, vi } from 'vitest';
import { readConfig } from '../../src/fc/config';
import { containsPlayer, createLoader } from '../../src/fc/loader';

const good = { js: 'https://x.test/a/cueflag.js?ver=1', css: '/a/cueflag.css?ver=1', rest: 'https://x.test/wp-json/cueflag/v1/', i18n: { play: 'Play' } };
const origin = 'https://x.test';

describe('readConfig', () => {
  it('returns the four fields', () => {
    expect(readConfig(JSON.stringify(good), origin)).toEqual(good);
  });
  it.each([
    ['not json', '{'],
    ['an array', '[]'],
    ['a missing js', JSON.stringify({ ...good, js: undefined })],
    ['a missing css', JSON.stringify({ ...good, css: undefined })],
    ['a missing rest', JSON.stringify({ ...good, rest: undefined })],
    ['a missing i18n', JSON.stringify({ ...good, i18n: undefined })],
    ['a non-string js', JSON.stringify({ ...good, js: 5 })],
    ['another origin', JSON.stringify({ ...good, js: 'https://evil.test/a.js' })],
    ['http', JSON.stringify({ ...good, js: 'http://x.test/a.js' })],
    ['a protocol-relative url', JSON.stringify({ ...good, css: '//evil.test/a.css' })],
    ['a javascript: url', JSON.stringify({ ...good, js: 'javascript:alert(1)' })],
    ['a tab smuggled into //', JSON.stringify({ ...good, js: '/\t/evil.test/a.js' })],
    ['a newline smuggled into //', JSON.stringify({ ...good, js: '/\n/evil.test/a.js' })],
    ['a tab and backslash', JSON.stringify({ ...good, css: '/\t\\evil.test/a.css' })],
    ['a //host rest', JSON.stringify({ ...good, rest: '//evil.test/r' })],
    ['a backslash host', JSON.stringify({ ...good, js: '/\\evil.test/a.js' })],
    ['another port', JSON.stringify({ ...good, js: 'https://x.test:8443/a.js' })],
    ['a data: url', JSON.stringify({ ...good, css: 'data:text/css,a{}' })],
  ])('is null for %s', (_n, text) => expect(readConfig(text, origin)).toBeNull());
  it('is null for no text', () => expect(readConfig(null, origin)).toBeNull());
});

describe('readConfig with the loader\'s own origin (a CDN that rewrites asset URLs)', () => {
  const cdn = 'https://cdn.x.test';
  const onCdn = { ...good, js: 'https://cdn.x.test/a/cueflag.js?ver=1', css: 'https://cdn.x.test/a/cueflag.css?ver=1' };
  it('accepts js and css from the origin the loader came from', () => {
    expect(readConfig(JSON.stringify(onCdn), origin, cdn)).toEqual(onCdn);
  });
  it('still accepts js and css from the page origin', () => {
    expect(readConfig(JSON.stringify(good), origin, cdn)).toEqual(good);
  });
  it('refuses the CDN origin without it', () => {
    expect(readConfig(JSON.stringify(onCdn), origin)).toBeNull();
  });
  it('keeps rest to the page origin: it carries the nonce', () => {
    expect(readConfig(JSON.stringify({ ...good, rest: 'https://cdn.x.test/wp-json/cueflag/v1/' }), origin, cdn)).toBeNull();
  });
  it.each([
    ['a third origin', { js: 'https://evil.test/a.js' }],
    ['a protocol-relative url', { css: '//evil.test/a.css' }],
    ['a tab smuggled into //', { js: '/\t/evil.test/a.js' }],
    ['a newline smuggled into //', { js: '/\n/evil.test/a.js' }],
    ['a backslash host', { js: '/\\evil.test/a.js' }],
    ['the CDN host on another port', { js: 'https://cdn.x.test:8443/a.js' }],
    ['the CDN host over http', { js: 'http://cdn.x.test/a.js' }],
  ])('still refuses %s', (_n, patch) => {
    expect(readConfig(JSON.stringify({ ...onCdn, ...patch }), origin, cdn)).toBeNull();
  });
  it.each([
    ['an opaque ("null") loader origin', 'null'],
    ['an empty loader origin', ''],
    ['a non-http loader origin', 'blob:https://x.test'],
  ])('ignores %s, so a data: url stays refused', (_n, loaderOrigin) => {
    expect(readConfig(JSON.stringify({ ...good, css: 'data:text/css,a{}' }), origin, loaderOrigin)).toBeNull();
    expect(readConfig(JSON.stringify({ ...good, js: 'data:text/javascript,1' }), origin, loaderOrigin)).toBeNull();
  });
});

describe('createLoader', () => {
  it('adds the stylesheet, then imports once, however often load() is called', async () => {
    const order: string[] = [];
    const addStylesheet = vi.fn(async () => { order.push('css'); });
    const importModule = vi.fn(async () => { order.push('js'); return {}; });
    const loader = createLoader({ importModule, addStylesheet }, good);
    const a = loader.load();
    expect(loader.load()).toBe(a);
    await expect(a).resolves.toBe(true);
    await loader.load();
    expect(importModule).toHaveBeenCalledTimes(1);
    expect(addStylesheet).toHaveBeenCalledTimes(1);
    expect(addStylesheet).toHaveBeenCalledWith(good.css);
    expect(importModule).toHaveBeenCalledWith(good.js);
    expect(order).toEqual(['css', 'js']);
  });
  it('still imports when the stylesheet fails', async () => {
    const importModule = vi.fn(async () => ({}));
    const loader = createLoader({ importModule, addStylesheet: async () => { throw new Error('x'); } }, good);
    await expect(loader.load()).resolves.toBe(true);
    expect(importModule).toHaveBeenCalledTimes(1);
  });
  it('resolves false on a failed import, and a later load retries once', async () => {
    const importModule = vi.fn().mockRejectedValueOnce(new Error('net')).mockResolvedValue({});
    const loader = createLoader({ importModule, addStylesheet: async () => {} }, good);
    await expect(loader.load()).resolves.toBe(false);
    await expect(loader.load()).resolves.toBe(true);
    await loader.load();
    expect(importModule).toHaveBeenCalledTimes(2);
    expect(importModule.mock.calls[0][0]).toBe(good.js);
    expect(importModule.mock.calls[1][0]).toBe(good.js + '&r=1'); // a failed module fetch may be cached per URL
  });
  it('gives up after the one retry', async () => {
    const importModule = vi.fn().mockRejectedValue(new Error('net'));
    const loader = createLoader({ importModule, addStylesheet: async () => {} }, good);
    await loader.load();
    await loader.load();
    await expect(loader.load()).resolves.toBe(false);
    expect(importModule).toHaveBeenCalledTimes(2);
  });
});

describe('containsPlayer', () => {
  const el = (nodeType: number, matches: boolean, inner: boolean) => ({
    nodeType, matches: () => matches, querySelector: () => (inner ? {} : null),
  }) as unknown as Node;
  it('is true for a .cueflag element or one containing one', () => {
    expect(containsPlayer(el(1, true, false))).toBe(true);
    expect(containsPlayer(el(1, false, true))).toBe(true);
  });
  it('is false for other elements and for text nodes', () => {
    expect(containsPlayer(el(1, false, false))).toBe(false);
    expect(containsPlayer({ nodeType: 3 } as Node)).toBe(false);
  });
});
