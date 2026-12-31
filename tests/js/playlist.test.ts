import { runInNewContext } from 'node:vm';
import { describe, expect, it, vi } from 'vitest';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';
import { answerFor, countText, nextPlayable, revealPlayer, seenOf } from '../../src/lib/playlist';
import type { Entry } from '../../src/lib/progress-store';

const entry = (dur: number, ...ranges: [number, number][]): Entry => ({ pos: 0, dur, ranges, base: null, dirty: false, at: 0 });

describe('a playlist', () => {
  it('knows what this browser has seen of a video: how much, and whether its end', () => {
    expect(seenOf(entry(1000, [0, 200], [400, 500]))).toEqual({ done: false, share: 0.3 });
    expect(seenOf(entry(1000, [0, 100], [900, 950]))).toEqual({ done: true, share: 0.15 });
    expect([seenOf(null), seenOf(entry(0, [0, 100])), seenOf(entry(1000))]).toEqual([null, null, null]);
  });

  it('goes on to the next video that can play, and ends after the last', () => {
    expect([nextPlayable([true, false, true], 0), nextPlayable([true, true], 1), nextPlayable([true, false], 0)]).toEqual([2, -1, -1]);
  });

  it('says where it is, in the language\'s own order', () => {
    expect([countText('%1$s of %2$s', 2, 11), countText('%2$s 中的 %1$s', 2, 11)]).toEqual(['2 of 11', '11 中的 2']);
  });

  it('is asked for a player by its id, in lower case, until it leaves the page', () => {
    const reveal = vi.fn();
    const stop = answerFor(reveal);
    revealPlayer('Intro');
    revealPlayer('');
    stop();
    revealPlayer('intro');
    expect(reveal.mock.calls).toEqual([['intro']]);
  });
});

describe('a Presto playlist', () => {
  const window: { cueflagBlockHelpers?: Record<string, any>; location: { origin: string } } = { location: { origin: 'https://site.test' } };
  runInNewContext(helpersSource, { window, URL, Intl, Date, File, Blob }, { filename: 'helpers.js' });
  const h = window.cueflagBlockHelpers!;
  const plain = <T,>(v: T): T => JSON.parse(JSON.stringify(v ?? null));
  const list = (...items: object[]) => [
    { name: 'presto-player/playlist-preview', attributes: {}, innerBlocks: [] },
    { name: 'presto-player/playlist-list', attributes: {}, innerBlocks: items.map((attributes) => ({ name: 'presto-player/playlist-list-item', attributes, innerBlocks: [] })) },
  ];
  const media: Record<number, object> = { 5: { playbackId: 'abc', chapters: '0:00 Hi', playerId: 'old', align: 'wide' }, 6: { playbackId: 'def', title: 'Its own' } };
  const read = ({ id }: { id: number }) => media[id] ?? null;

  it('keeps every video, in order, by the name it had in the list', () => {
    expect(plain(h.fromPrestoPlaylist({ align: 'wide', listTextPlural: 'Trainings', selectedItem: 6 }, list({ id: 5, title: 'Writing u0026 <b>Productivity</b>', duration: '55:16' }, { id: 6 }), read))).toEqual({
      attributes: { align: 'wide', title: 'Trainings' },
      players: [{ playbackId: 'abc', chapters: '0:00 Hi', title: 'Writing & Productivity' }, { playbackId: 'def', title: 'Its own' }],
    });
    expect(plain(h.fromPrestoPlaylist({ heading: 'Course', listTextPlural: 'Trainings' }, list({ id: 5 }), read)).attributes).toEqual({ title: 'Course' });
    expect(plain(h.fromPrestoPlaylist({ heading: 'Playlist', listTextPlural: 'Videos' }, list({ id: 5 }), read)).attributes).toEqual({});
  });

  it('stays as it is when one of them can\'t be a player here, or there are none', () => {
    expect([h.fromPrestoPlaylist({}, list({ id: 5 }, { id: 7 }), read), h.fromPrestoPlaylist({}, list(), read), h.fromPrestoPlaylist({}, undefined, read)]).toEqual([null, null, null]);
  });
});
