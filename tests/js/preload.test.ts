import { expect, it } from 'vitest';
import { claimsPreload } from '../../src/lib/preload';

// Positions stand in for elements: a precedes b when its position is lower.
const before = (a: number, b: number) => a < b;

it('claims the preload for the first player in document order', () => {
  expect(claimsPreload(1, [3, 1, 2], before)).toBe(true);
});

it("doesn't claim it for a later player, whatever order they connected or rendered in", () => {
  expect(claimsPreload(2, [2, 3, 1], before)).toBe(false);
  expect(claimsPreload(3, [3, 1, 2], before)).toBe(false);
});

it('claims it when alone, or when the list leaves itself out', () => {
  expect(claimsPreload(5, [5], before)).toBe(true);
  expect(claimsPreload(5, [], before)).toBe(true);
  expect(claimsPreload(1, [4, 2], before)).toBe(true);
  expect(claimsPreload(3, [4, 2], before)).toBe(false);
});
