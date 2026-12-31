import { describe, expect, it } from 'vitest';
import { buildVersion, versionHash } from '../../bin/build-version.mjs';

describe('the build version (assets/build/version, which Assets reads)', () => {
  it('is 8 hex characters of md5(md5(cueflag.js) . md5(cueflag.css)), as PHP once worked out per request', () => {
    expect(versionHash('import "./a-123.js";', 'a{}')).toBe('3ca76290'); // php: substr(md5(md5($js).md5($css)),0,8)
  });
  it('changes with either file', () => {
    const a = versionHash('import "./a-123.js";', 'a{}');
    expect(versionHash('import "./a-456.js";', 'a{}')).not.toBe(a);
    expect(versionHash('import "./a-123.js";', 'b{}')).not.toBe(a);
  });
  it('is written by a build-only plugin, after the bundle is on disk', () => {
    const plugin = buildVersion();
    expect(plugin.apply).toBe('build');
    expect(typeof plugin.writeBundle).toBe('function');
  });
});

describe('the build version with the portal loader', () => {
  it('equals the two-file hash when the third file is absent', () => {
    expect(versionHash('a', 'b', undefined)).toBe(versionHash('a', 'b'));
  });
  it('changes with the loader', () => {
    const a = versionHash('a', 'b', 'x');
    expect(a).not.toBe(versionHash('a', 'b'));
    expect(a).not.toBe(versionHash('a', 'b', 'y'));
  });
});

describe('the build version with the upload module', () => {
  it('equals the earlier hash when the fourth file is absent', () => {
    expect(versionHash('a', 'b', 'x', undefined)).toBe(versionHash('a', 'b', 'x'));
  });
  it('changes with the upload module', () => {
    const a = versionHash('a', 'b', 'x', 'u');
    expect(a).not.toBe(versionHash('a', 'b', 'x'));
    expect(a).not.toBe(versionHash('a', 'b', 'x', 'v'));
  });
});
