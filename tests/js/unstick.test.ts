import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Unstick, WAITS } from '../../src/elements/unstick';

/** A media element whose playhead only moves when a test says so. Counts the times it is set. */
class Media extends EventTarget {
  paused = true; ended = false; seeking = false; readyState = 4;
  ranges: Array<[number, number]> = [[0.048, 60]];
  time = 0.148;
  sets: number[] = [];
  /** What setting the time does: frees it, or nothing. */
  onSet = (): void => {};
  get currentTime(): number { return this.time; }
  set currentTime(v: number) { this.sets.push(v); this.time = v; this.onSet(); }
  get buffered() { return { length: this.ranges.length, start: (i: number) => this.ranges[i][0], end: (i: number) => this.ranges[i][1] }; }
  fire(type: string): void { this.dispatchEvent(new Event(type)); }
  play(): void { this.paused = false; this.fire('play'); this.fire('playing'); }
}
let hidden = false;
let media: Media;
let unstick: Unstick;
const all = WAITS.reduce((a, b) => a + b, 0) + 100;

beforeEach(() => { vi.useFakeTimers(); hidden = false; media = new Media(); unstick = new Unstick(media, () => hidden); unstick.start(); });
afterEach(() => { unstick.stop(); vi.useRealTimers(); });

describe('a video that is loaded and playing but stands still', () => {
  it('has its time set to what it is, after a second', () => {
    media.play();
    vi.advanceTimersByTime(WAITS[0] - 1);
    expect(media.sets).toEqual([]);
    vi.advanceTimersByTime(1);
    expect(media.sets).toEqual([0.148]);
  });
  it('is left alone once that has freed it', () => {
    media.onSet = () => { setInterval(() => { media.time += 0.1; }, 100); };
    media.play();
    vi.advanceTimersByTime(all);
    expect(media.sets).toHaveLength(1);
  });
  it('gets no new tries when each one only shifts it a little', () => {
    media.onSet = () => { media.time += 0.02; media.fire('seeked'); };
    media.play();
    vi.advanceTimersByTime(60_000);
    expect(media.sets).toHaveLength(WAITS.length);
  });
  it('is tried three times, then left alone, however often the browser says it plays', () => {
    media.onSet = () => { media.fire('seeked'); media.fire('canplay'); media.fire('playing'); };
    media.play();
    vi.advanceTimersByTime(all * 3);
    expect(media.sets).toHaveLength(WAITS.length);
    media.fire('playing');
    vi.advanceTimersByTime(all * 3);
    expect(media.sets).toHaveLength(WAITS.length);
  });
  it('has its tries back after a pause, or a seek elsewhere', () => {
    media.play();
    vi.advanceTimersByTime(all);
    media.paused = true;
    media.fire('pause');
    media.play();
    vi.advanceTimersByTime(WAITS[0]);
    expect(media.sets).toHaveLength(WAITS.length + 1);
    vi.advanceTimersByTime(all);
    media.time = 30;
    media.fire('seeked');
    vi.advanceTimersByTime(WAITS[0]);
    expect(media.sets.at(-1)).toBe(30);
  });
  it('is freed when it was playing before start(): the player was moved in the page', () => {
    unstick.stop();
    media.paused = false;
    unstick.start();
    vi.advanceTimersByTime(WAITS[0]);
    expect(media.sets).toEqual([0.148]);
  });
  it('is freed when the tab is seen again, or enough has loaded, though no event says so', () => {
    hidden = true;
    media.play();
    vi.advanceTimersByTime(all * 2);
    expect(media.sets).toEqual([]);
    hidden = false;
    media.ranges = [[0.048, 0.9]];
    vi.advanceTimersByTime(all * 2);
    expect(media.sets).toEqual([]);
    media.ranges = [[0.048, 30]];
    vi.advanceTimersByTime(WAITS[0]);
    expect(media.sets).toEqual([0.148]);
  });
  it('is freed when it moves a little and then stops', () => {
    media.play();
    vi.advanceTimersByTime(500);
    media.time = 0.3;
    vi.advanceTimersByTime(500 + WAITS[0]);
    expect(media.sets).toEqual([0.3]);
  });
  it('gets longer when a seek is still under way', () => {
    media.seeking = true;
    media.readyState = 1;
    media.play();
    vi.advanceTimersByTime(WAITS[0]);
    expect(media.sets).toEqual([]);
    vi.advanceTimersByTime(WAITS[1]);
    expect(media.sets).toEqual([0.148]);
  });
});

describe('what is never touched', () => {
  const still = () => { vi.advanceTimersByTime(all * 2); expect(media.sets).toEqual([]); };
  it('a video that moves', () => {
    media.play();
    vi.advanceTimersByTime(500);
    const timer = setInterval(() => { media.time += 0.05; }, 50);
    still();
    clearInterval(timer);
  });
  it('one that is paused, or paused meanwhile', () => {
    media.fire('canplay');
    vi.advanceTimersByTime(all);
    media.play();
    vi.advanceTimersByTime(500);
    media.paused = true;
    media.fire('pause');
    still();
  });
  it('one that is loading: nothing, or too little, ahead of the playhead', () => {
    media.ranges = [];
    media.play();
    vi.advanceTimersByTime(all);
    media.ranges = [[0, 0.5]];
    media.fire('canplay');
    vi.advanceTimersByTime(all);
    media.ranges = [[20, 60]];
    still();
  });
  it('one that has ended', () => {
    media.play();
    media.ended = true;
    media.fire('ended');
    still();
  });
  it('one in a hidden tab', () => {
    hidden = true;
    media.play();
    still();
  });
  it('one whose source is being swapped', () => {
    media.play();
    media.fire('emptied');
    still();
  });
  it('anything after stop()', () => {
    media.play();
    unstick.stop();
    media.fire('playing');
    still();
  });
  it('an element whose code has not come yet', () => {
    Object.assign(media, { paused: undefined });
    media.fire('play');
    still();
  });
});
