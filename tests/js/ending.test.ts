import { expect, it } from 'vitest';
import { rewindSteps } from '../../src/lib/ending';

it('seeks to the start once playback has ended and paused', () => {
  expect(rewindSteps(false, { ended: true, paused: true })).toEqual(['seek']);
});

it('pauses first when ended turns true before the element pauses itself', () => {
  // WebKit: seeking in that moment carried on playing from 0 instead of stopping there.
  expect(rewindSteps(false, { ended: true, paused: false })).toEqual(['pause', 'seek']);
});

it('does nothing before the end, or again while still ended', () => {
  expect(rewindSteps(false, { ended: false, paused: false })).toEqual([]);
  expect(rewindSteps(false, { ended: false, paused: true })).toEqual([]);
  expect(rewindSteps(true, { ended: true, paused: true })).toEqual([]);
  expect(rewindSteps(true, { ended: true, paused: false })).toEqual([]);
});
