import { describe, expect, it } from 'vitest';
import { activeChapterIndex, chaptersWithin, lastAtOrBefore } from '../../src/lib/chapters';

describe('activeChapterIndex', () => {
  const starts = [0, 221, 341, 523];
  it.each([[0, 0], [220.9, 0], [221, 1], [600, 3], [10_000, 3]])('at %s → %s', (t, i) => {
    expect(activeChapterIndex(starts, t)).toBe(i);
  });
  it('is -1 before the first chapter or with none', () => {
    expect(activeChapterIndex([10, 20], 5)).toBe(-1);
    expect(activeChapterIndex([], 5)).toBe(-1);
  });
  it('picks the last of duplicate starts', () => {
    expect(activeChapterIndex([0, 100, 100, 200], 150)).toBe(2);
  });
  it('is -1 for a NaN time', () => {
    expect(activeChapterIndex(starts, NaN)).toBe(-1);
  });
  it('gives the last index exactly at the last start', () => {
    expect(activeChapterIndex(starts, 523)).toBe(3);
  });
  it('handles a single chapter', () => {
    expect(activeChapterIndex([30], 29)).toBe(-1);
    expect(activeChapterIndex([30], 30)).toBe(0);
    expect(activeChapterIndex([30], 1e6)).toBe(0);
  });
});

describe('chaptersWithin', () => {
  const chapters = [{ startTime: 0 }, { startTime: 221 }, { startTime: 3761 }, { startTime: 4979 }];
  it('keeps chapters that start before the duration', () => {
    expect(chaptersWithin(chapters, 4979).map((c) => c.startTime)).toEqual([0, 221, 3761]);
    expect(chaptersWithin(chapters, 600).map((c) => c.startTime)).toEqual([0, 221]);
  });
  it('drops a chapter starting exactly at the end', () => {
    expect(chaptersWithin([{ startTime: 10 }], 10)).toEqual([]);
  });
  it.each([0, -1, NaN, Infinity])('gives none until the duration is known (%s)', (d) => {
    expect(chaptersWithin(chapters, d)).toEqual([]);
  });
  it('returns the same objects, in order, without touching the input', () => {
    const out = chaptersWithin(chapters, 1000);
    expect(out[1]).toBe(chapters[1]);
    expect(chapters).toHaveLength(4);
  });
});

it('lastAtOrBefore is the generic form of activeChapterIndex', () => {
  expect(lastAtOrBefore([1, 5, 9], 5)).toBe(1);
  expect(lastAtOrBefore([1, 5, 9], 0)).toBe(-1);
});
