import { expect, it } from 'vitest';
import { followTarget, rovingIndex, shouldFollow } from '../../src/lib/follow';

const box = { scrollTop: 0, clientHeight: 400, scrollHeight: 5000 };
it('leaves a paragraph that sits comfortably in view', () => expect(followTarget(box, { top: 150, height: 60 })).toBeNull());
it('centres one outside the middle band, within bounds', () => {
  expect(followTarget(box, { top: 1000, height: 60 })).toBe(830);
  expect(followTarget(box, { top: 4950, height: 60 })).toBe(4600);
  expect(followTarget({ ...box, scrollTop: 900 }, { top: 10, height: 60 })).toBe(0);
});
it('follows only when on, visible, and the reader has been still for 4 s', () => {
  expect(shouldFollow(true, true, 10_000, 5_000)).toBe(true);
  expect(shouldFollow(true, true, 10_000, 7_000)).toBe(false);
  expect(shouldFollow(false, true, 10_000, 0)).toBe(false);
  expect(shouldFollow(true, false, 10_000, 0)).toBe(false);
});
it('moves a roving index by arrow, Home and End, and ignores other keys', () => {
  expect([rovingIndex(2, 5, 'ArrowDown'), rovingIndex(4, 5, 'ArrowDown'), rovingIndex(0, 5, 'ArrowUp'), rovingIndex(3, 5, 'Home'), rovingIndex(1, 5, 'End'), rovingIndex(1, 5, 'a')])
    .toEqual([3, 4, 0, 0, 4, -1]);
});
it('clamps a stale or NaN roving index first', () => {
  expect(rovingIndex(10, 5, 'ArrowUp')).toBe(3);
  expect(rovingIndex(10, 5, 'ArrowDown')).toBe(4);
  expect(rovingIndex(NaN, 5, 'ArrowDown')).toBe(0);
  expect(rovingIndex(NaN, 5, 'ArrowUp')).toBe(0);
  expect(rovingIndex(-7, 5, 'ArrowDown')).toBe(0);
});
