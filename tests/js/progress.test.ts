import { describe, expect, it } from 'vitest';
import {
  formatClock, initialSample, rangesFromSeconds, rangesToSeconds, reportBody, sample, sampled, type Range, type SampleState,
} from '../../src/lib/progress';

/** Feeds `[time, playing, seeking, rate]` samples in order. */
function run(steps: Array<[number, boolean?, boolean?, number?]>, from: SampleState = initialSample()): SampleState {
  return steps.reduce((state, [t, playing = true, seeking = false, rate = 1]) => sample(state, t, playing, seeking, rate), from);
}

describe('sample', () => {
  it('credits the time played between samples as one range', () => {
    expect(sampled(run([[10], [10.25], [10.5], [10.75], [11]]))).toEqual([[100, 110]]);
  });

  it('starts a range at the first sample but credits nothing for it alone', () => {
    expect(sampled(run([[10]]))).toEqual([]);
  });

  it('never credits a forward seek: a jump past 1.5 s starts a new range', () => {
    expect(sampled(run([[10], [10.25], [10.5], [40], [40.25], [40.5]]))).toEqual([[100, 105], [400, 405]]);
  });

  it('never credits a backwards jump', () => {
    expect(sampled(run([[30], [30.25], [30.5], [5], [5.25]]))).toEqual([[50, 53], [300, 305]]);
  });

  it('never credits while seeking, whatever the times say', () => {
    expect(sampled(run([[10], [10.25], [10.5, true, true], [10.75, true, true], [11], [11.25]]))).toEqual([[100, 103], [110, 113]]);
  });

  it('after a seek the next sample only sets the new position', () => {
    const state = run([[10], [10.5], [90, true, true]]);
    expect(state.last).toBeNull();
    expect(sampled(sample(state, 90, true, false))).toEqual([[100, 105]]);
  });

  it('credits nothing while paused, and the position moves with a paused seek', () => {
    const state = run([[10], [10.5], [10.5, false], [60, false]]);
    expect(sampled(state)).toEqual([[100, 105]]);
    expect(sampled(run([[60.25], [60.5]], state))).toEqual([[100, 105], [600, 605]]);
  });

  it('accepts a jump of 1.5 s at rate 1 and refuses a bit more', () => {
    expect(sampled(run([[10], [11.5]]))).toEqual([[100, 115]]);
    expect(sampled(run([[10], [11.6]]))).toEqual([]);
  });

  it('accepts rate 3 jumps: up to 4.5 s between samples', () => {
    expect(sampled(run([[10, true, false, 3], [14.5, true, false, 3], [19, true, false, 3]]))).toEqual([[100, 190]]);
    expect(sampled(run([[10, true, false, 3], [14.6, true, false, 3]]))).toEqual([]);
    expect(sampled(run([[10], [14.5]]))).toEqual([]); // the same step at rate 1 is a seek
  });

  it('a rate that is not a positive number counts as 1', () => {
    expect(sampled(run([[10, true, false, 0], [14, true, false, Number.NaN]]))).toEqual([]);
  });

  it('ignores times that are not finite or are negative', () => {
    const state = run([[10], [10.5]]);
    expect(sample(state, Number.NaN, true, false)).toBe(state);
    expect(sample(state, -1, true, false)).toBe(state);
    expect(sample(state, Infinity, true, false)).toBe(state);
  });

  it('joins touching ranges when they close and keeps a gap a gap', () => {
    // 10→11, a seek back to 11 and on: [100,110] and [110,120] touch and join.
    expect(sampled(run([[10], [11], [30], [11], [12]]))).toEqual([[100, 120]]);
    expect(sampled(run([[10], [11], [30], [11.1], [12]]))).toEqual([[100, 110], [111, 120]]);
  });

  it('is pure: the state it was given is not changed', () => {
    const before = run([[10], [10.5]]);
    const copy = JSON.stringify(before);
    sample(before, 40, true, false);
    sample(before, 10.75, true, false);
    expect(JSON.stringify(before)).toBe(copy);
  });

  it('keeps no more than 100 closed ranges however often the viewer seeks', () => {
    let state = initialSample();
    for (let i = 0; i < 300; i++) {
      state = sample(state, i * 10, true, false);
      state = sample(state, i * 10 + 1, true, false);
    }
    expect(sampled(state).length).toBeLessThanOrEqual(100);
  });
});

describe('seconds and deciseconds', () => {
  it('turns ranges into the report’s seconds and back', () => {
    expect(rangesToSeconds([[123, 456], [500, 510]])).toEqual([[12.3, 45.6], [50, 51]]);
    expect(rangesFromSeconds([[12.3, 45.6], [50, 51]])).toEqual([[123, 456], [500, 510]]);
  });

  it('drops what the server could not have sent', () => {
    const bad: unknown[] = [[1, 2, 3], ['1', 2], [3, 3], [5, 4], null, 'x', [-1, 2], [Number.NaN, 2], [0, 10]];
    expect(rangesFromSeconds(bad)).toEqual([[0, 100]]);
    expect(rangesFromSeconds('nope')).toEqual([]);
    expect(rangesFromSeconds(undefined)).toEqual([]);
  });
});

describe('reportBody', () => {
  const base = { base: 4, position: 123, duration: 6000, ranges: [[0, 50]] as Range[], ended: false };

  it('is the route’s JSON: seconds, an integer base, ranges, ended', () => {
    expect(JSON.parse(JSON.stringify(reportBody(base)))).toEqual({ base: 4, position: 12.3, duration: 600, ranges: [[0, 5]], ended: false });
  });

  it('sends no duration it does not know, and base 0 for a first report', () => {
    expect(reportBody({ ...base, base: null, duration: 0 })).toMatchObject({ base: 0, duration: null });
  });

  it('bounds the ranges it sends to 100 and keeps them in time order', () => {
    const many: Range[] = Array.from({ length: 150 }, (_, i) => [i * 10, i * 10 + 5] as Range);
    const body = reportBody({ ...base, ranges: many });
    expect(body.ranges).toHaveLength(100);
    expect(JSON.stringify(body).length).toBeLessThan(4096); // far under the route's 16 KiB
  });

  it('reports 0 after the video ended', () => {
    expect(reportBody({ ...base, position: 0, ended: true })).toMatchObject({ position: 0, ended: true });
  });
});

describe('formatClock', () => {
  it.each([[0, '0:00'], [5, '0:05'], [754, '12:34'], [3599.9, '59:59'], [3600, '1:00:00'], [3725, '1:02:05'], [-3, '0:00'], [Number.NaN, '0:00']])(
    '%d s → %s', (seconds, text) => { expect(formatClock(seconds)).toBe(text); },
  );
});
