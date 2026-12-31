import { expect, it } from 'vitest';
import { PlayerRegistry } from '../../src/lib/registry';

it('returns every player but the one asked about', () => {
  const r = new PlayerRegistry<string>();
  r.add('a'); r.add('b'); r.add('c');
  expect(r.others('b')).toEqual(['a', 'c']);
  r.delete('a');
  expect(r.others('b')).toEqual(['c']);
});

it('returns every player for one that was never added', () => {
  const r = new PlayerRegistry<string>();
  r.add('a'); r.add('b');
  expect(r.others('z')).toEqual(['a', 'b']);
});
