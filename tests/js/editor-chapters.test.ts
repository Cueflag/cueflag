import { runInNewContext } from 'node:vm';
import { describe, expect, it } from 'vitest';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';

/* Chapters filled in from a picked transcript file (helpers.js): when the editor asks, and what it keeps. */

interface Media { id?: unknown; mime?: string; subtype?: string; filename?: string; url?: string }
interface Helpers {
  shouldFillChapters: (chapters: unknown, media: Media | null | undefined) => boolean;
  chaptersPath: (id: unknown) => string;
  filledChapters: (answer: unknown) => string;
  shouldApplyChapters: (attributes: Record<string, unknown> | null, picked: string, lines: string) => boolean;
  chapterSummary: (text: string) => { kept: number; skipped: number };
}
const window: { cueflagBlockHelpers?: Helpers } = {};
runInNewContext(helpersSource, { window, URL }, { filename: 'helpers.js' });
const h = window.cueflagBlockHelpers!;

const json: Media = { id: 11994, mime: 'application/json', subtype: 'json', filename: 'training-647.cuepoints.json' };

describe('shouldFillChapters', () => {
  it('asks only while the Chapters box is empty', () => {
    expect(h.shouldFillChapters('', json)).toBe(true);
    expect(h.shouldFillChapters(' \n\t\n', json)).toBe(true);
    expect(h.shouldFillChapters(undefined, json)).toBe(true);
    expect(h.shouldFillChapters('0:00 Introduction', json)).toBe(false);
    expect(h.shouldFillChapters('not a chapter line, but the author wrote it', json)).toBe(false);
  });

  it('asks about a .json only: a .vtt has no chapters', () => {
    expect(h.shouldFillChapters('', { id: 5, mime: 'text/plain', filename: 'cues.JSON' })).toBe(true);
    expect(h.shouldFillChapters('', { id: 5, url: 'https://site.test/wp-content/uploads/t.json?ver=2' })).toBe(true);
    expect(h.shouldFillChapters('', { id: 5, subtype: 'json' })).toBe(true);
    expect(h.shouldFillChapters('', { id: 6, mime: 'text/vtt', subtype: 'vtt', filename: 'notes.vtt' })).toBe(false);
    expect(h.shouldFillChapters('', { id: 6, filename: 'json.vtt' })).toBe(false);
  });

  it('needs a media library ID', () => {
    for (const id of [undefined, 0, '07', 'abc', '1e3', -4]) {
      expect(h.shouldFillChapters('', { ...json, id }), String(id)).toBe(false);
    }
    expect(h.shouldFillChapters('', null)).toBe(false);
    expect(h.shouldFillChapters('', { ...json, id: '42' })).toBe(true);
  });
});

it('asks the editor route by ID', () => {
  expect(h.chaptersPath(11994)).toBe('/cueflag/v1/transcript-chapters/11994');
});

it('fills in only a non-empty string of lines', () => {
  expect(h.filledChapters({ chapters: '0:00 Introduction\n0:15 News', count: 2 })).toBe('0:00 Introduction\n0:15 News');
  for (const answer of [{ chapters: '', count: 0 }, { chapters: '  \n' }, { chapters: 3 }, {}, null, undefined, 'x']) {
    expect(h.filledChapters(answer), JSON.stringify(answer)).toBe('');
  }
});

it('counts the lines the server writes as the server reads them back (Chapters::editable_lines)', () => {
  // A fraction of a second, a title that starts with a digit, and the "time - title" form for a dash.
  expect(h.chapterSummary('0:00 Introduction\n0:15 News & <Notes>\n1:02.5 Q&amp;A\n1:02:03.04 - - dash first\n0:05 2024 plans'))
    .toEqual({ kept: 5, skipped: 0 });
});

it('drops an answer once the author has typed chapters or chosen another file', () => {
  const lines = '0:00 Introduction';
  expect(h.shouldApplyChapters({ chapters: '', transcript: '11994' }, '11994', lines)).toBe(true);
  expect(h.shouldApplyChapters({ chapters: '\n ', transcript: ' 11994 ' }, '11994', lines)).toBe(true);
  expect(h.shouldApplyChapters({ chapters: '0:00 Mine', transcript: '11994' }, '11994', lines)).toBe(false);
  expect(h.shouldApplyChapters({ chapters: '', transcript: '12000' }, '11994', lines)).toBe(false);
  expect(h.shouldApplyChapters({ chapters: '', transcript: '' }, '11994', lines)).toBe(false);
  expect(h.shouldApplyChapters({ chapters: '', transcript: '11994' }, '11994', '')).toBe(false);
  expect(h.shouldApplyChapters(null, '11994', lines)).toBe(false);
});
