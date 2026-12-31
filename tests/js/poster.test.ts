import { expect, test } from 'vitest';
import { wirePoster, type PosterMedia } from '../../src/elements/poster';

function setUp(currentTime = 0) {
  const media = Object.assign(new EventTarget(), { paused: true, currentTime });
  const marks = new Map<string, string>();
  const poster = {
    getAttribute: (n: string) => marks.get(n) ?? null, setAttribute: (n: string, v: string) => { marks.set(n, v); }, removeAttribute: (n: string) => { marks.delete(n); },
  } as unknown as Element;
  const stop = wirePoster(media as unknown as PosterMedia, poster);
  const now = (type: string, state: { paused?: boolean; currentTime?: number }) => { Object.assign(media, state); media.dispatchEvent(new Event(type)); return marks.get('data-cueflag-shown'); };
  return { now, stop, marks };
}

test('the poster shows at the start, and again once the video is back there', () => {
  const { now, marks } = setUp();
  expect(marks.get('data-cueflag-shown')).toBe('true');
  expect(now('play', { paused: false })).toBe('false');
  expect(now('pause', { paused: true, currentTime: 12 })).toBe('false');
  expect(now('seeking', { currentTime: 0 })).toBe('true');
  expect(now('play', { paused: false })).toBe('false');
});

test('not over a moment a link leads to, before the first play', () => {
  const { now, marks } = setUp();
  expect(now('seeking', { currentTime: 6 })).toBe('false');
  expect(setUp(6).marks.get('data-cueflag-shown')).toBe('false');
  expect(marks.size).toBe(1);
});

test('stopping leaves nothing behind; a player without a poster is no trouble', () => {
  const { now, stop, marks } = setUp();
  stop();
  expect(marks.size).toBe(0);
  expect(now('play', { paused: false })).toBeUndefined();
  expect(() => wirePoster(new EventTarget() as unknown as PosterMedia, null)()).not.toThrow();
});
