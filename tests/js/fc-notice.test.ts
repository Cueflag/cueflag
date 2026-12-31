/**
 * The lesson notice (src/fc/notice-view.ts): its text in both measures, and the live-region rules
 * (R8). The suite has no jsdom: the fake DOM from Task 5 stands in for the few nodes involved.
 */
import { describe, expect, it } from 'vitest';
import type { Marker } from '../../src/fc/lesson';
import { buildNotice, counts, format, noticeView, paint, SECONDS_STRINGS, type El } from '../../src/fc/notice-view';
import { FakeDoc, FakeEl } from './fake-dom';

const PHASE3 = {
  pending: 'Watch this video to the end to complete this lesson.',
  done: 'Video watched. You can now complete this lesson.',
  completing: 'Video watched. The lesson will be marked complete.',
  retrying: 'Couldn’t save that you watched this video. Trying again…',
  failed: 'Couldn’t save that you watched this video. Reload the page and try again.',
};
const I18N: Record<string, string> = { ...PHASE3, ...SECONDS_STRINGS };
const playhead: Marker = { lesson: 21, course: 7, media: 'mux:abc', done: false, auto: true };
const secs = (watched: number, duration: number, threshold = 70): Marker => ({ ...playhead, seconds: { threshold, needed: 0, watched, duration } });

describe('format', () => {
  it('fills %s in order, %1$s by position, and prints %% as %', () => {
    expect(format('%s of %s', 3, 9)).toBe('3 of 9');
    expect(format('%2$s Minuten, davon %1$s gesehen', 3, 9)).toBe('9 Minuten, davon 3 gesehen');
    expect(format('at least %s%% of it', 70)).toBe('at least 70% of it');
    expect(format('%s and %s', 1)).toBe('1 and ');
  });
});

describe('the notice text', () => {
  it('playhead mode: Phase 3\'s strings, no numbers', () => {
    expect(noticeView('pending', playhead, I18N)).toEqual({ status: PHASE3.pending, progress: '' });
    expect(noticeView('failed', playhead, I18N)).toEqual({ status: PHASE3.failed, progress: '' });
  });

  it('seconds mode, pending: the share to watch, then the minutes so far', () => {
    expect(noticeView('pending', secs(180, 540), I18N)).toEqual({
      status: 'Watch at least 70% of this video to complete the lesson.',
      progress: '3 of 9 minutes so far.',
    });
  });

  it('whole minutes: watched rounded down (never claims more), the length to the nearest, watched never past it', () => {
    expect(counts({ threshold: 70, needed: 0, watched: 179.9, duration: 545 }, I18N)).toBe('2 of 9 minutes so far.');
    expect(counts({ threshold: 70, needed: 0, watched: 600, duration: 540 }, I18N)).toBe('9 of 9 minutes so far.');
    expect(counts({ threshold: 70, needed: 0, watched: 0, duration: 120 }, I18N)).toBe('0 of 2 minutes so far.');
  });

  it('a video under two minutes counts in seconds, so it never reads "0 of 1 minutes"', () => {
    expect(counts({ threshold: 70, needed: 0, watched: 40.5, duration: 90 }, I18N)).toBe('40 of 90 seconds so far.');
    expect(counts({ threshold: 70, needed: 0, watched: 0, duration: 59.4 }, I18N)).toBe('0 of 59 seconds so far.');
    expect(counts({ threshold: 70, needed: 0, watched: 119, duration: 119.6 }, I18N)).toBe('119 of 120 seconds so far.');
  });

  it('no numbers while the duration isn\'t known', () => {
    expect(noticeView('pending', secs(0, 0), I18N)).toEqual({ status: 'Watch at least 70% of this video to complete the lesson.', progress: '' });
  });

  it('a sync failure replaces the sentence in the live region; the numbers stay', () => {
    expect(noticeView('unsaved', secs(180, 540), I18N)).toEqual({ status: 'Your progress couldn’t be saved yet. It will try again.', progress: '3 of 9 minutes so far.' });
  });

  it('a final sync failure asks for a reload; the numbers stay', () => {
    expect(noticeView('stopped', secs(180, 540), I18N)).toEqual({ status: 'Your progress couldn’t be saved. Reload the page to keep saving your progress.', progress: '3 of 9 minutes so far.' });
    expect(noticeView('stopped', secs(180, 540), {})?.status).toBe('Your progress couldn’t be saved. Reload the page to keep saving your progress.');
    expect(noticeView('stopped', secs(180, 540), { ...I18N, unsavedStopped: 'Neu laden.' })?.status).toBe('Neu laden.');
  });

  it('a video in a playlist is named: "this video" may be another one', () => {
    const named = { ...I18N, pendingNamed: 'Watch “%s” to the end.', secondsPendingNamed: 'Watch %1$s%% of “%2$s”.' };
    expect(noticeView('pending', playhead, named, '100% 1$s')?.status).toBe('Watch “100% 1$s” to the end.');
    expect(noticeView('pending', secs(180, 540), named, 'Part two')).toEqual({ status: 'Watch 70% of “Part two”.', progress: '3 of 9 minutes so far.' });
    expect([noticeView('pending', playhead, named)?.status, noticeView('pending', playhead, I18N, 'Part two')?.status]).toEqual([PHASE3.pending, PHASE3.pending]);
    expect(noticeView('done', playhead, named, 'Part two')?.status).toBe(PHASE3.done);
  });

  it('seconds mode, other states: Phase 3\'s strings, no numbers', () => {
    expect(noticeView('done', secs(400, 540), I18N)).toEqual({ status: PHASE3.done, progress: '' });
    expect(noticeView('completing', secs(400, 540), I18N)).toEqual({ status: PHASE3.completing, progress: '' });
    expect(noticeView('retrying', secs(400, 540), I18N)).toEqual({ status: PHASE3.retrying, progress: '' });
  });

  it('falls back to English for the seconds strings; a missing Phase 3 string shows nothing, as before', () => {
    expect(noticeView('pending', secs(180, 540), {})).toEqual({ status: 'Watch at least 70% of this video to complete the lesson.', progress: '3 of 9 minutes so far.' });
    expect(noticeView('unsaved', secs(180, 540), {})?.status).toBe('Your progress couldn’t be saved yet. It will try again.');
    expect(noticeView('pending', playhead, {})).toBeNull();
  });

  it('uses the translations it is given', () => {
    const de = { ...I18N, secondsPending: 'Sieh dir mindestens %s%% an.', secondsMinutes: '%2$s Minuten, davon %1$s gesehen.' };
    expect(noticeView('pending', secs(180, 540, 40), de)).toEqual({ status: 'Sieh dir mindestens 40% an.', progress: '9 Minuten, davon 3 gesehen.' });
  });
});

describe('the live region (R8)', () => {
  /** Counts what is written to an element's text: a live region announces each change. */
  function watchText(el: FakeEl): { writes: string[] } {
    const log = { writes: [] as string[] };
    let value = el.textContent;
    Object.defineProperty(el, 'textContent', { get: () => value, set: (v: string) => { value = v; log.writes.push(v); }, configurable: true });
    return log;
  }
  const doc = new FakeDoc();
  const build = (seconds: boolean) => buildNotice(doc as unknown as { createElement(tag: string): El }, 'mux:abc', seconds);

  it('playhead mode: one paragraph that is the status region, as in Phase 3', () => {
    const parts = build(false);
    const root = parts.root as unknown as FakeEl;
    expect(root.tag).toBe('p');
    expect(root.className).toBe('cueflag-fc-notice');
    expect(root.getAttribute('role')).toBe('status');
    expect(root.getAttribute('data-cueflag-media')).toBe('mux:abc');
    expect(parts.status).toBe(parts.root);
    expect(parts.progress).toBeNull();
    paint(parts, { status: PHASE3.pending, progress: '' });
    expect(root.textContent).toBe(PHASE3.pending);
  });

  it('seconds mode: the sentence in a status span, the numbers in a span beside it that is not live', () => {
    const parts = build(true);
    const root = parts.root as unknown as FakeEl;
    const status = parts.status as unknown as FakeEl;
    const progress = parts.progress as unknown as FakeEl;
    expect(root.getAttribute('role')).toBeNull();
    expect(root.children).toEqual([status, progress]);
    expect(status.getAttribute('role')).toBe('status');
    expect(status.className).toBe('cueflag-fc-notice-status');
    expect(progress.className).toBe('cueflag-fc-notice-progress');
    expect(progress.getAttribute('role')).toBeNull();
    expect(progress.getAttribute('aria-live')).toBeNull();
    expect(status.contains(progress)).toBe(false);
  });

  it('new numbers change only the quiet span; the sentence is written once, and again only when the state changes', () => {
    const parts = build(true);
    const status = watchText(parts.status as unknown as FakeEl);
    const progress = parts.progress as unknown as FakeEl;
    paint(parts, noticeView('pending', secs(180, 540), I18N)!);
    paint(parts, noticeView('pending', secs(240, 540), I18N)!);
    paint(parts, noticeView('pending', secs(300, 540), I18N)!);
    expect(status.writes).toEqual(['Watch at least 70% of this video to complete the lesson.']);
    expect(progress.textContent).toBe(' 5 of 9 minutes so far.');
    expect(progress.hidden).toBe(false);
    paint(parts, noticeView('unsaved', secs(300, 540), I18N)!);
    paint(parts, noticeView('unsaved', secs(300, 540), I18N)!);
    paint(parts, noticeView('pending', secs(360, 540), I18N)!);
    paint(parts, noticeView('completing', secs(400, 540), I18N)!);
    expect(status.writes).toEqual([
      'Watch at least 70% of this video to complete the lesson.',
      'Your progress couldn’t be saved yet. It will try again.',
      'Watch at least 70% of this video to complete the lesson.',
      PHASE3.completing,
    ]);
    expect(progress.textContent).toBe('');
    expect(progress.hidden).toBe(true);
  });
});

describe('cueflag:progress as the portal reads it', () => {
  it('takes the tracker\'s two shapes', async () => {
    const { progressDetail } = await import('../../src/fc/portal');
    const { progressEvent } = await import('../../src/lib/progress-event');
    const ok = progressEvent({ media: 'mux:abc', ok: true, watched: 12.5, duration: 540 });
    expect(ok.bubbles && ok.composed).toBe(true);
    expect(progressDetail(ok.detail)).toEqual({ media: 'mux:abc', ok: true, watched: 12.5, duration: 540 });
    expect(progressDetail(progressEvent({ media: 'mux:abc', ok: false }).detail)).toEqual({ media: 'mux:abc', ok: false });
    expect(progressDetail(progressEvent({ media: 'mux:abc', ok: false, final: true }).detail)).toEqual({ media: 'mux:abc', ok: false, final: true });
    expect(progressDetail({ media: 'mux:abc', ok: false, final: 'yes' })).toEqual({ media: 'mux:abc', ok: false });
  });

  it('refuses anything else (any script can dispatch one; it only moves the notice, the server decides)', async () => {
    const { progressDetail } = await import('../../src/fc/portal');
    for (const raw of [null, 'x', {}, { media: 5, ok: true, watched: 1, duration: 2 }, { media: 'mux:abc', ok: 'yes' }, { media: 'mux:abc', ok: true, watched: -1, duration: 2 }, { media: 'mux:abc', ok: true, watched: 1, duration: Number.NaN }, { media: 'mux:abc', ok: true, watched: '1', duration: 2 }]) {
      expect(progressDetail(raw)).toBeNull();
    }
  });
});
