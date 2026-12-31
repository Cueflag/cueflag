import { runInNewContext } from 'node:vm';
import { describe, expect, it } from 'vitest';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';

/* The editor's Captions panel (helpers.js): messages, language guesses, conflicts, names, the request and polling. */

interface Track { id: string; name: string; language_code: string; closed_captions?: boolean; status: string; origin?: string; problem?: string }
interface Row {
  key: number; attachment: number; filename: string; language: string; custom: boolean; typed: string; sdh: boolean;
  name: string; nameEdited: boolean; choice: string; extra: Track[]; done: boolean; error: string;
}
type I18n = { __: (s: string) => string; _n: (a: string, b: string, n: number) => string; sprintf: (f: string, ...a: unknown[]) => string };
interface Helpers {
  tracksPath: (id: string, post: unknown) => string;
  trackPath: (id: string, track: string, post: unknown) => string;
  captionsId: (v: unknown) => string;
  isCurrentAnswer: (sent: { id: string; seq: number } | null, now: { id: string; seq: number } | null) => boolean;
  listAnswer: (d: unknown) => { tracks: Track[]; can_add: boolean; live: boolean; can_edit: boolean; write: string } | null;
  originLabel: (o: string, i: I18n) => string;
  trackStatusLabel: (s: string, i: I18n) => string;
  trackProblemText: (track: unknown, i: I18n) => string;
  hasPreparing: (t: Track[]) => boolean;
  sameLanguage: (a: string, b: string) => boolean;
  conflictsFor: (lang: string, tracks: Track[], extra?: Track[]) => Track[];
  languageHint: (name: string) => string | null;
  validLanguage: (c: string) => boolean;
  normalizeLanguage: (c: string) => string;
  initialLanguage: (name: string, site: string) => string;
  languageName: (c: string, locale?: string) => string;
  languageOptions: (inPlay: string[], i: I18n, locale?: string) => { label: string; value: string }[];
  trackLabel: (t: Partial<Track>, i: I18n) => string;
  keepBothName: (base: string, names: string[]) => string;
  freeName: (base: string, names: string[]) => string;
  rowsFromMedia: (m: unknown, site: string, tracks: Track[]) => Row[];
  updateRow: (rows: Row[], key: number, changes: Partial<Row>, tracks: Track[]) => Row[];
  languageChange: (v: string) => Partial<Row>;
  typedLanguageChange: (v: string) => Partial<Row>;
  canReplace: (c: Track[]) => boolean;
  rowProblem: (r: Row, tracks: Track[], i: I18n, rows?: Row[]) => string;
  endonym: (c: string) => string;
  rowConflicts: (r: Row, rows: Row[], tracks: Track[]) => (Track & { synthetic?: boolean })[];
  addedIds: (r: unknown) => string[];
  stillAwaiting: (a: string[], t: Track[]) => string[];
  isPending: (t: Track[], a?: string[]) => boolean;
  canSend: (rows: Row[], tracks: Track[], i: I18n) => boolean;
  buildRequest: (post: number, rows: Row[], tracks: Track[]) => { post: number; files: Record<string, unknown>[] };
  fileMessage: (r: Record<string, unknown>, names: Record<string, string>, i: I18n) => string;
  trackNames: (t: Track[], rows?: Row[]) => Record<string, string>;
  applyResults: (rows: Row[], sent: Row[], results: unknown, names: Record<string, string>, i: I18n) => { rows: Row[]; sent: number; left: number };
  requestMessage: (kind: string, code: string, i: I18n) => string;
  trackFailure: (status: number, code: string, retry: string | null, now?: number) => { kind: string; resume: boolean; delay: number };
  nextPoll: (t: Track[], startedAt: number, now: number, wait?: number, awaiting?: string[]) => { poll: boolean; delay: number; reason?: string };
  finishedTracks: (a: Track[], b: Track[], i: I18n) => { ready: string[]; failed: string[] };
  captionsAccess: (list: unknown) => Record<string, boolean>;
}
const window: { cueflagBlockHelpers?: Helpers } = {};
runInNewContext(helpersSource, { window, URL, Intl, Date }, { filename: 'helpers.js' });
const h = window.cueflagBlockHelpers!;

const i18n: I18n = {
  __: (s) => s,
  _n: (a, b, n) => (n === 1 ? a : b),
  sprintf: (f, ...a) => a.reduce<string>((s, v) => s.replace('%s', String(v)), f),
};
const t = (id: string, name: string, lang: string, extra: Partial<Track> = {}): Track => ({ id, name, language_code: lang, status: 'ready', origin: 'other', ...extra });
const auto = t('trk1', 'English', 'en', { origin: 'generated' });
const media = (id: number, filename: string) => ({ id, filename });

describe('codes to messages', () => {
  const codes = ['not_found', 'type', 'private', 'unreachable', 'bad_name', 'too_large', 'encoding', 'unparsable', 'no_cues',
    'not_allowed', 'bad_request', 'busy', 'live_stream', 'not_ready', 'asset_errored', 'conflict', 'name_taken', 'track_not_found',
    'not_tried', 'rate_limited', 'unauthorized', 'forbidden', 'unavailable', 'bad_response', 'read_only', 'rejected', 'bad_track', 'not_configured'];

  it('has its own words for every code, and none takes the server message', () => {
    const seen = new Set<string>();
    for (const code of codes) {
      const m = h.fileMessage({ code, message: 'Mux says <b>no</b>' }, {}, i18n);
      expect(m, code).not.toContain('Mux says');
      expect(m.length, code).toBeGreaterThan(10);
      seen.add(m);
    }
    expect(seen.size).toBeGreaterThan(codes.length - 6); // a few share words (the token ones)
  });

  it('shows busy as the owner worded it, for a file and for a whole request', () => {
    const busy = 'Someone else is changing this video’s captions. Try again in a moment.';
    expect(h.fileMessage({ code: 'busy' }, {}, i18n)).toBe(busy);
    expect(h.requestMessage('busy', 'cueflag_mux_busy', i18n)).toBe(busy);
  });

  it('names the deleted track from the list that was shown', () => {
    const names = h.trackNames([auto, t('trk2', 'English (2)', 'en')]);
    expect(h.fileMessage({ code: 'deleted_not_added', deleted: ['trk1'] }, names, i18n))
      .toBe('The old English track was deleted, and Mux didn’t accept the new file.');
    expect(h.fileMessage({ code: 'deleted_unconfirmed', deleted: ['trk1'] }, names, i18n))
      .toBe('The old English track was deleted. Mux didn’t confirm the new file: refresh the list to check.');
    expect(h.fileMessage({ code: 'deleted_not_added', deleted: ['trk1', 'trk2'] }, names, i18n)).toContain('The old English, English (2) tracks were deleted');
    expect(h.fileMessage({ code: 'deleted_not_added', deleted: ['gone'] }, names, i18n)).toBe('The old track was deleted, and Mux didn’t accept the new file.');
    expect(h.fileMessage({ code: 'deleted_unconfirmed' }, names, i18n)).toBe('The old track was deleted. Mux didn’t confirm the new file: refresh the list to check.');
  });

  it('keeps a track name as plain text in a message: nothing in it is interpreted', () => {
    const names = { x1: '<img src=x onerror=alert(1)> %s' };
    expect(h.fileMessage({ code: 'deleted_not_added', deleted: ['x1'] }, names, i18n)).toContain('<img src=x onerror=alert(1)> %s track');
  });

  it('falls back for an unknown code, and reads inherited keys as unknown', () => {
    expect(h.fileMessage({ code: 'toString' }, {}, i18n)).toBe('Mux couldn’t add this file. Try again.');
    expect(h.fileMessage({}, {}, i18n)).toBe('Mux couldn’t add this file. Try again.');
    expect(h.requestMessage('other', 'constructor', i18n)).toContain('Something went wrong');
  });

  it('maps whole-request REST codes', () => {
    expect(h.requestMessage('other', 'cueflag_mux_read_only', i18n)).toContain('Read and Write');
    expect(h.requestMessage('other', 'cueflag_forbidden', i18n)).toContain('You can’t add or delete');
    expect(h.requestMessage('slow', 'cueflag_mux_slow_down', i18n)).toContain('Too many captions requests');
    expect(h.requestMessage('slow', 'cueflag_mux_rate_limited', i18n)).toContain('slow down');
    expect(h.requestMessage('slow', '', i18n)).toContain('slow down');
  });
});

describe('origin and status labels', () => {
  it('labels each origin and status', () => {
    expect(h.originLabel('cueflag', i18n)).toBe('Added in WordPress');
    expect(h.originLabel('generated', i18n)).toBe('Auto-generated by Mux');
    expect(h.originLabel('embedded', i18n)).toBe('Embedded in the video');
    expect(h.originLabel('other', i18n)).toBe('Uploaded elsewhere');
    expect(h.originLabel('<b>x</b>', i18n)).toBe('Uploaded elsewhere');
    expect(h.trackStatusLabel('ready', i18n)).toBe('Ready');
    expect(h.trackStatusLabel('preparing', i18n)).toBe('Processing');
    expect(h.trackStatusLabel('errored', i18n)).toBe('Failed');
    expect(h.trackStatusLabel('skipped', i18n)).toBe('Failed');
    expect(h.trackStatusLabel('whatever', i18n)).toBe('Unknown');
  });
  it('says what to allow when Mux could not download a file sent from here, and nothing otherwise', () => {
    const track = { status: 'errored', problem: 'download_failed', origin: 'cueflag' };
    expect(h.trackProblemText(track, i18n)).toContain('allow requests from “curl/7.43.0 (Mux)”');
    for (const other of [{ status: 'ready' }, { problem: 'invalid_input' }, { problem: '' }, { origin: 'other' }]) expect(h.trackProblemText({ ...track, ...other }, i18n)).toBe('');
    expect(h.trackProblemText(null, i18n)).toBe('');
    expect(h.listAnswer({ tracks: [{ id: 'a1', problem: 'download_failed' }, { id: 'a2', problem: 7 }] })?.tracks.map((t) => t.problem)).toEqual(['download_failed', '']);
  });
});

describe('language hints, ported from TrackPolicy::language_hint()', () => {
  // The same cases as TrackPolicyTest::names().
  const cases: [string, string, string | null][] = [
    ['dot', 'lesson.en.vtt', 'en'], ['underscore', 'lesson_es.vtt', 'es'], ['hyphen: a word', 'lesson-es.vtt', null],
    ['underscore region', 'lesson_pt-BR.srt', 'pt-BR'], ['dot region', 'lesson.pt-BR.vtt', 'pt-BR'], ['underscore joiner', 'lesson.pt_br.vtt', 'pt-BR'],
    ['how-to', 'how-to.vtt', null], ['say-hi', 'say-hi.srt', null], ['part-ii', 'part-ii.vtt', null], ['learn_to-go', 'learn_to-go.vtt', null],
    ['intro-to-it', 'intro-to-it.vtt', null], ['unknown script', 'lesson.zh-abcd.vtt', null], ['unknown area', 'lesson.es-999.vtt', null],
    ['lower region', 'lesson.en-us.vtt', 'en-US'], ['area', 'lesson.es-419.vtt', 'es-419'], ['script', 'lesson.zh-hant.srt', 'zh-Hant'],
    ['upper', 'Lesson.FR.SRT', 'fr'], ['just the tag', 'de.vtt', 'de'], ['wordpress rename', 'lesson.es_.vtt', 'es'], ['wordpress region', 'lesson.pt-BR_.srt', 'pt-BR'], ['only underscore', '_.vtt', null], ['word, underscore', 'how-to_.vtt', null], ['none', 'lesson.vtt', null], ['not a language', 'lesson-xx.vtt', null],
    ['part of a word', 'lessonen.vtt', null], ['a word', 'my-lesson.vtt', null], ['a number', 'lesson-2.vtt', null],
    ['three letters', 'lesson-eng.vtt', null], ['not a region', 'lesson.en-x.vtt', null],
  ];
  it.each(cases)('%s: %s', (_label, name, hint) => {
    expect(h.languageHint(name)).toBe(hint);
    if (hint) {
      expect(h.validLanguage(hint)).toBe(true);
    }
  });

  it('starts a row from the hint, else the site default, else English', () => {
    expect(h.initialLanguage('lesson.es.vtt', 'en')).toBe('es');
    expect(h.initialLanguage('lesson.vtt', 'fr')).toBe('fr');
    expect(h.initialLanguage('lesson.vtt', 'pt-BR')).toBe('pt-BR');
    expect(h.initialLanguage('lesson.vtt', '')).toBe('en');
    expect(h.initialLanguage('lesson.vtt', 'English')).toBe('en');
  });

  it('checks a typed code by the pattern the server uses', () => {
    for (const ok of ['en', 'eng', 'pt-BR', 'es-419', 'zh-Hant', 'en-GB']) {
      expect(h.validLanguage(ok), ok).toBe(true);
    }
    for (const bad of ['', 'e', 'english', 'EN', 'en_US', 'en-', 'en-x', 'en-US-x', ' en', 'en\n']) {
      expect(h.validLanguage(bad), JSON.stringify(bad)).toBe(false);
    }
    expect(h.normalizeLanguage(' EN ')).toBe('en');
    expect(h.normalizeLanguage('pt_BR')).toBe('pt-BR');
    expect(h.normalizeLanguage('PT-br')).toBe('pt-br');
    expect(h.normalizeLanguage('klingon')).toBe('');
  });

  it('names a language with Intl.DisplayNames, else shows the code', () => {
    expect(h.languageName('en', 'en')).toBe('English');
    expect(h.languageName('es', 'en')).toBe('Spanish');
    expect(h.languageName('not a code!')).toBe('not a code!');
    expect(h.languageName('')).toBe('');
  });

  it('offers common languages, the codes in play first, and Other', () => {
    const opts = h.languageOptions(['pt-BR', 'EN'], i18n, 'en');
    expect(opts[0].value).toBe('pt-BR');
    expect(opts.filter((o) => o.value.toLowerCase() === 'en')).toHaveLength(1);
    expect(opts[opts.length - 1].value).toBe('__other');
    expect(opts.find((o) => o.value === 'es')!.label).toBe('Spanish (es)');
  });
});

describe('conflicts on the client list', () => {
  const tracks = [auto, t('trk2', 'Spanish', 'es'), t('trk3', 'English (UK)', 'en-GB')];

  it('matches the primary language subtag, as Tracks::same_language()', () => {
    expect(h.sameLanguage('en', 'en-US')).toBe(true);
    expect(h.sameLanguage('EN-gb', 'en')).toBe(true);
    expect(h.sameLanguage('en', 'es')).toBe(false);
    expect(h.sameLanguage('', '')).toBe(false);
    expect(h.sameLanguage('en', '')).toBe(false);
    expect(h.sameLanguage('eng', 'en')).toBe(false);
  });

  it('finds every track in the language, and the server’s fresh ones once', () => {
    expect(h.conflictsFor('en', tracks).map((x) => x.id)).toEqual(['trk1', 'trk3']);
    expect(h.conflictsFor('fr', tracks)).toEqual([]);
    expect(h.conflictsFor('en-US', tracks, [t('trk3', 'x', 'en'), t('trk9', 'New', 'en')]).map((x) => x.id)).toEqual(['trk1', 'trk3', 'trk9']);
  });
});

describe('Keep both names', () => {
  it('suggests "(2)", then "(3)", skipping names on the video without regard to case', () => {
    expect(h.keepBothName('English', ['English'])).toBe('English (2)');
    expect(h.keepBothName('English', ['English', 'English (2)'])).toBe('English (2)'.replace('2', '3'));
    expect(h.keepBothName('English', ['english', 'ENGLISH (2)', ' english (3) '])).toBe('English (4)');
    expect(h.keepBothName('English', [])).toBe('English (2)');
  });

  it('keeps a long name within 64 characters', () => {
    const name = h.keepBothName('x'.repeat(80), []);
    expect(Array.from(name)).toHaveLength(64);
    expect(name.endsWith(' (2)')).toBe(true);
  });

  it('uses the plain name when free', () => {
    expect(h.freeName('English', ['Spanish'])).toBe('English');
    expect(h.freeName('English', ['english'])).toBe('English (2)');
  });

  it('prefills rows by language, and Replace frees the name while Keep both takes the next', () => {
    const tracks = [auto];
    let rows = h.rowsFromMedia([media(11, 'lesson.en.srt'), media(12, 'lesson.es.vtt')], 'en', tracks);
    expect(rows.map((r) => [r.language, r.name])).toEqual([['en', 'English (2)'], ['es', 'Español']]);
    rows = h.updateRow(rows, 0, { choice: 'replace' }, tracks);
    expect(rows[0].name).toBe('English');
    rows = h.updateRow(rows, 0, { choice: 'keep' }, tracks);
    expect(rows[0].name).toBe('English (2)');
    rows = h.updateRow(rows, 0, { choice: 'keep' }, [auto, t('trk5', 'English (2)', 'en')]);
    expect(rows[0].name).toBe('English (3)');
  });

  it('never overwrites a name the author typed, and avoids another row’s name', () => {
    let rows = h.rowsFromMedia([media(11, 'a.vtt'), media(12, 'b.vtt')], 'en', []);
    expect(rows.map((r) => r.name)).toEqual(['English', 'English (2)']);
    rows = h.updateRow(rows, 0, { name: 'Main', nameEdited: true }, []);
    rows = h.updateRow(rows, 0, h.languageChange('es'), []);
    expect(rows[0].name).toBe('Main');
    expect(rows[1].language).toBe('en');
  });
});

describe('the dialog’s rows', () => {
  const tracks = [auto];

  it('starts from picked media and skips what isn’t an attachment', () => {
    expect(h.rowsFromMedia([media(11, 'lesson.vtt'), { id: 'x' }, null], 'de', [])).toHaveLength(1);
    expect(h.rowsFromMedia({ id: 5, url: 'https://x.test/a/b/lesson_fr.srt?x=1' }, 'en', [])[0]).toMatchObject({ filename: 'lesson_fr.srt', language: 'fr' });
  });

  it('wants a choice for a language that exists, a valid language and a name', () => {
    let rows = h.rowsFromMedia([media(11, 'lesson.en.srt')], 'en', tracks);
    expect(h.canSend(rows, tracks, i18n)).toBe(false);
    expect(h.rowProblem(rows[0], tracks, i18n)).toContain('Choose what to do');
    rows = h.updateRow(rows, 0, { choice: 'keep' }, tracks);
    expect(h.canSend(rows, tracks, i18n)).toBe(true);
    rows = h.updateRow(rows, 0, h.languageChange('__other'), tracks);
    expect(rows[0]).toMatchObject({ custom: true, language: '' });
    expect(h.rowProblem(rows[0], tracks, i18n)).toContain('Choose a language');
    rows = h.updateRow(rows, 0, h.typedLanguageChange('sw'), tracks);
    expect(rows[0].language).toBe('sw');
    expect(h.canSend(rows, tracks, i18n)).toBe(true);
    rows = h.updateRow(rows, 0, { name: '  ', nameEdited: true }, tracks);
    expect(h.canSend(rows, tracks, i18n)).toBe(false);
    rows = h.updateRow(rows, 0, { name: 'x'.repeat(65) }, tracks);
    expect(h.canSend(rows, tracks, i18n)).toBe(false);
  });

  it('can’t send when every row is skipped, and a skipped row needs nothing', () => {
    let rows = h.rowsFromMedia([media(11, 'lesson.en.srt')], 'en', tracks);
    rows = h.updateRow(rows, 0, { choice: 'skip' }, tracks);
    expect(h.rowProblem(rows[0], tracks, i18n)).toBe('');
    expect(h.canSend(rows, tracks, i18n)).toBe(false);
  });

  it('offers Replace only for up to five tracks', () => {
    expect(h.canReplace([])).toBe(false);
    expect(h.canReplace([auto])).toBe(true);
    expect(h.canReplace(Array.from({ length: 6 }, (_v, i) => t('t' + i, 'n', 'en')))).toBe(false);
  });
});

describe('building the request', () => {
  const tracks = [auto, t('trk2', 'English (UK)', 'en-GB'), t('trk3', 'Spanish', 'es')];

  it('sends each unskipped row with its choice', () => {
    let rows = h.rowsFromMedia([media(11, 'a.en.srt'), media(12, 'b.es.vtt'), media(13, 'c.fr.vtt'), media(14, 'd.de.vtt')], 'en', tracks);
    rows = h.updateRow(rows, 0, { choice: 'replace' }, tracks);
    rows = h.updateRow(rows, 1, { choice: 'keep', sdh: true }, tracks);
    rows = h.updateRow(rows, 3, { choice: 'skip' }, tracks);
    expect(h.buildRequest(42, rows, tracks)).toEqual({
      post: 42,
      files: [
        { attachment: 11, language: 'en', name: 'English', sdh: false, replace: ['trk1', 'trk2'], keep_both: false },
        { attachment: 12, language: 'es', name: 'Español (2)', sdh: true, replace: [], keep_both: true },
        { attachment: 13, language: 'fr', name: 'Français', sdh: false, replace: [], keep_both: false },
      ],
    });
  });

  it('trims the name, and leaves done rows out (a retry sends what’s left)', () => {
    let rows = h.rowsFromMedia([media(11, 'a.fr.vtt'), media(12, 'b.de.vtt')], 'en', []);
    rows = h.updateRow(rows, 0, { done: true }, []);
    rows = h.updateRow(rows, 1, { name: '  Deutsch ', nameEdited: true }, []);
    const req = h.buildRequest(7, rows, []);
    expect(req.files).toHaveLength(1);
    expect(req.files[0]).toMatchObject({ attachment: 12, name: 'Deutsch' });
  });

  it('ignores a stale Keep both or Replace when nothing is in that language any more', () => {
    let rows = h.rowsFromMedia([media(11, 'a.fr.vtt')], 'en', []);
    rows = h.updateRow(rows, 0, { choice: 'keep' }, []);
    expect(h.buildRequest(7, rows, []).files[0]).toMatchObject({ keep_both: false, replace: [] });
    rows = h.updateRow(rows, 0, { choice: 'replace' }, []);
    expect(h.buildRequest(7, rows, []).files[0]).toMatchObject({ keep_both: false, replace: [] });
  });
});

describe('the server’s answers, row by row', () => {
  const tracks = [auto];
  const names = h.trackNames(tracks);

  it('marks added rows done, reopens a conflict with the fresh tracks, and says why the rest failed', () => {
    let rows = h.rowsFromMedia([media(11, 'a.en.srt'), media(12, 'b.es.vtt'), media(13, 'c.fr.vtt'), media(14, 'd.de.vtt')], 'en', tracks);
    rows = h.updateRow(rows, 0, { choice: 'keep' }, tracks);
    const sent = rows; // all four go out
    const results = [
      { attachment: 11, ok: true, code: 'added', message: 'Sent' },
      { attachment: 12, ok: false, code: 'conflict', message: 'x', tracks: [t('trk7', 'Spanish', 'es')] },
      { attachment: 13, ok: false, code: 'deleted_not_added', deleted: ['trk1'], message: 'x' },
      { attachment: 14, ok: false, code: 'private', message: 'Mux says no' },
    ];
    const out = h.applyResults(rows, sent, results, names, i18n);
    expect(out.sent).toBe(1);
    expect(out.left).toBe(3);
    expect(out.rows[0].done).toBe(true);
    expect(out.rows[1].extra.map((x) => x.id)).toEqual(['trk7']);
    expect(out.rows[1].choice).toBe('');
    expect(out.rows[1].error).toContain('captions changed');
    expect(out.rows[2].error).toBe('The old English track was deleted, and Mux didn’t accept the new file.');
    expect(out.rows[3].error).toContain('private');
    // The reopened row now has a conflict to decide.
    expect(h.rowProblem(out.rows[1], tracks, i18n)).toContain('Choose what to do');
  });

  it('counts a missing result as a failure', () => {
    const rows = h.rowsFromMedia([media(11, 'a.fr.vtt'), media(12, 'b.de.vtt')], 'en', []);
    const out = h.applyResults(rows, rows, [{ ok: true, code: 'added' }], {}, i18n);
    expect(out.sent).toBe(1);
    expect(out.rows[1].error).toContain('Mux couldn’t add');
    expect(h.applyResults(rows, rows, null, {}, i18n).sent).toBe(0);
  });
});

describe('polling', () => {
  const preparing = [t('a1', 'English', 'en', { status: 'preparing' })];
  const start = 1_000_000;

  it('polls every 5 seconds while a track is preparing', () => {
    expect(h.nextPoll(preparing, start, start, 0)).toEqual({ poll: true, delay: 5000 });
    expect(h.nextPoll(preparing, start, start + 100_000)).toEqual({ poll: true, delay: 5000 });
  });

  it('stops when nothing is preparing, and after 3 minutes', () => {
    expect(h.nextPoll([auto], start, start)).toMatchObject({ poll: false, reason: 'idle' });
    expect(h.nextPoll([], start, start)).toMatchObject({ poll: false, reason: 'idle' });
    expect(h.nextPoll(preparing, start, start + 176_000)).toMatchObject({ poll: false, reason: 'expired' });
    expect(h.nextPoll(preparing, start, start + 181_000)).toMatchObject({ poll: false, reason: 'expired' });
  });

  it('waits out a Retry-After instead of hammering, and stops if that passes the end', () => {
    expect(h.nextPoll(preparing, start, start + 10_000, 30_000)).toEqual({ poll: true, delay: 30_000 });
    expect(h.nextPoll(preparing, start, start + 10_000, 1_000)).toEqual({ poll: true, delay: 5000 });
    expect(h.nextPoll(preparing, start, start + 170_000, 30_000)).toMatchObject({ poll: false, reason: 'expired' });
  });

  it('resumes after 429 and 409 busy, on the Retry-After, never sooner than 5 seconds', () => {
    expect(h.trackFailure(429, 'cueflag_mux_slow_down', '120')).toEqual({ kind: 'slow', resume: true, delay: 120_000 });
    expect(h.trackFailure(429, 'cueflag_mux_slow_down', null)).toEqual({ kind: 'slow', resume: true, delay: 30_000 });
    expect(h.trackFailure(503, 'cueflag_mux_rate_limited', '60')).toEqual({ kind: 'slow', resume: true, delay: 60_000 });
    expect(h.trackFailure(409, 'cueflag_mux_busy', '5')).toEqual({ kind: 'busy', resume: true, delay: 5000 });
    expect(h.trackFailure(409, 'cueflag_mux_busy', null)).toEqual({ kind: 'busy', resume: true, delay: 5000 });
    expect(h.trackFailure(409, 'cueflag_mux_busy', '1')).toEqual({ kind: 'busy', resume: true, delay: 5000 });
    expect(h.trackFailure(429, '', '99999')).toEqual({ kind: 'slow', resume: true, delay: 300_000 });
  });

  it('stops for anything else: another 409, 503 without a Retry-After, 500, a network error', () => {
    expect(h.trackFailure(409, 'cueflag_mux_live_stream', '5').resume).toBe(false);
    expect(h.trackFailure(503, 'cueflag_mux_off', null).resume).toBe(false);
    expect(h.trackFailure(500, '', null).resume).toBe(false);
    expect(h.trackFailure(0, '', null).resume).toBe(false);
    expect(h.trackFailure(403, 'cueflag_forbidden', null).kind).toBe('other');
  });

  it('says which tracks finished since the last list', () => {
    const before = [t('a1', 'English', 'en', { status: 'preparing' }), t('a2', 'Spanish', 'es', { status: 'preparing' }), t('a3', 'French', 'fr', { status: 'preparing' })];
    const after = [t('a1', 'English', 'en'), t('a2', 'Spanish', 'es', { status: 'errored' }), t('a3', 'French', 'fr', { status: 'preparing' }), t('a4', 'New', 'de')];
    expect(h.finishedTracks(before, after, i18n)).toEqual({ ready: ['English'], failed: ['Spanish'] });
    const skipped = [t('a1', 'English', 'en', { status: 'skipped' })];
    expect(h.finishedTracks([t('a1', 'English', 'en', { status: 'preparing' })], skipped, i18n)).toEqual({ ready: [], failed: ['English'] });
    expect(h.finishedTracks(null as unknown as Track[], after, i18n)).toEqual({ ready: [], failed: [] });
  });
});

describe('dropping a stale answer', () => {
  it('keeps an answer only for the same video and the same request', () => {
    expect(h.isCurrentAnswer({ id: 'abc', seq: 3 }, { id: 'abc', seq: 3 })).toBe(true);
    expect(h.isCurrentAnswer({ id: 'abc', seq: 3 }, { id: 'abd', seq: 3 })).toBe(false);
    expect(h.isCurrentAnswer({ id: 'abc', seq: 3 }, { id: 'abc', seq: 4 })).toBe(false);
    expect(h.isCurrentAnswer(null, { id: 'abc', seq: 3 })).toBe(false);
  });

  it('reads the list answer defensively', () => {
    expect(h.listAnswer(null)).toBeNull();
    expect(h.listAnswer({ tracks: 'x' })).toBeNull();
    const a = h.listAnswer({ tracks: [{ id: 'ok1', name: 7, language_code: 'en', status: 'ready', origin: 'generated' }, { id: '../x' }, null], can_add: 'yes', write: 'maybe', can_edit: true })!;
    expect(a.tracks).toHaveLength(1);
    expect(a.tracks[0].name).toBe('');
    expect(a.can_add).toBe(false);
    expect(a.write).toBe('unknown');
    expect(a.can_edit).toBe(true);
  });

  it('builds the paths, with only a plausible ID and post', () => {
    expect(h.tracksPath('abc123XYZ', 42)).toBe('/cueflag/v1/mux/tracks/abc123XYZ?post=42');
    expect(h.tracksPath('abc123XYZ', 0)).toBe('/cueflag/v1/mux/tracks/abc123XYZ');
    expect(h.trackPath('abc123XYZ', 'trk1', 42)).toBe('/cueflag/v1/mux/tracks/abc123XYZ/trk1?post=42');
    expect(h.captionsId('https://stream.mux.com/abcdefgh12345.m3u8')).toBe('abcdefgh12345');
    expect(h.captionsId('abc')).toBe('');
    expect(h.captionsId('')).toBe('');
  });
});

describe('what the panel shows', () => {
  const list = (over: Record<string, unknown> = {}) => ({ tracks: [], can_add: true, live: false, can_edit: true, write: 'yes', ...over });

  it('shows neither the read-only note nor Add and Delete until the list has loaded', () => {
    expect(h.captionsAccess(null)).toMatchObject({ loaded: false, mayChange: false, canAdd: false, canDelete: false, readOnly: false });
  });

  it('then goes by the list’s own per-post answer', () => {
    expect(h.captionsAccess(list())).toMatchObject({ canAdd: true, canDelete: true, readOnly: false });
    expect(h.captionsAccess(list({ can_edit: false }))).toMatchObject({ canAdd: false, canDelete: false, readOnly: false });
    expect(h.captionsAccess(list({ write: 'no' }))).toMatchObject({ canAdd: false, canDelete: false, readOnly: true });
    expect(h.captionsAccess(list({ write: 'no', can_edit: false }))).toMatchObject({ readOnly: false });
    expect(h.captionsAccess(list({ write: 'unknown' }))).toMatchObject({ canAdd: false, canDelete: false, unknown: true });
  });

  it('lets a video that isn’t ready be deleted from but not added to, and a live stream neither', () => {
    expect(h.captionsAccess(list({ can_add: false }))).toMatchObject({ canAdd: false, canDelete: true });
    expect(h.captionsAccess(list({ live: true }))).toMatchObject({ canAdd: false, canDelete: false, live: true });
  });

  it('labels a track by its name, else its language, else a fixed word', () => {
    expect(h.trackLabel({ name: ' Main ', language_code: 'en' }, i18n)).toBe('Main');
    expect(h.trackLabel({ name: '', language_code: 'fr' }, i18n)).toMatch(/^(French|fr)$/);
    expect(h.trackLabel({}, i18n)).toBe('Untitled track');
  });

  it('knows a preparing track', () => {
    expect(h.hasPreparing([auto, t('p', 'x', 'en', { status: 'preparing' })])).toBe(true);
    expect(h.hasPreparing([auto])).toBe(false);
  });
});

describe('names in their own language, labels in the user’s', () => {
  it('names tracks with the language’s own name, capitalised', () => {
    expect(h.endonym('en')).toBe('English');
    expect(h.endonym('es')).toBe('Español');
    expect(h.endonym('de')).toBe('Deutsch');
    expect(h.endonym('fr')).toBe('Français');
    expect(h.endonym('not a code!')).toBe('not a code!');
  });

  it('keeps the user’s locale for labels', () => {
    expect(h.languageName('de', 'en')).toBe('German');
    expect(h.languageName('de', 'es')).toBe('alemán');
    expect(h.languageOptions([], i18n, 'en').find((o) => o.value === 'de')!.label).toBe('German (de)');
  });
});

describe('every server code has its own message', () => {
  // TrackRoutes::STATUS's REST codes, plus the permission and limit codes and WordPress's own.
  const codes = ['cueflag_mux_off', 'cueflag_mux_unauthorized', 'cueflag_mux_forbidden', 'cueflag_mux_not_found', 'cueflag_mux_rate_limited',
    'cueflag_mux_unavailable', 'cueflag_mux_bad_response', 'cueflag_mux_read_only', 'cueflag_mux_rejected', 'cueflag_mux_bad_track',
    'cueflag_forbidden', 'cueflag_bad_request', 'cueflag_mux_busy', 'cueflag_mux_live_stream', 'cueflag_mux_not_ready', 'cueflag_mux_asset_errored',
    'cueflag_mux_track_not_found', 'cueflag_login', 'cueflag_mux_slow_down', 'rest_invalid_param', 'rest_missing_callback_param', 'rest_cookie_invalid_nonce', 'rest_forbidden'];
  const generic = h.requestMessage('other', 'no_such_code', i18n);

  it.each(codes)('%s', (code) => {
    expect(h.requestMessage('other', code, i18n)).not.toBe(generic);
  });

  it('tells an expired session what to do', () => {
    expect(h.requestMessage('other', 'rest_cookie_invalid_nonce', i18n)).toBe('Your session expired. Reload the editor and try again.');
  });
});

describe('a row’s problems', () => {
  const tracks = [auto];

  it('refuses control and direction characters in a name', () => {
    let rows = h.rowsFromMedia([media(11, 'a.fr.vtt')], 'en', []);
    for (const bad of ['a\u0000b', 'a\nb', 'a‮b', 'a⁧b', 'a\u007Fb', 'a\u0085b']) {
      const r = h.updateRow(rows, 0, { name: bad, nameEdited: true }, []);
      expect(h.rowProblem(r[0], [], i18n, r), JSON.stringify(bad)).toContain('control');
    }
    rows = h.updateRow(rows, 0, { name: 'Français ❤', nameEdited: true }, []);
    expect(h.rowProblem(rows[0], [], i18n, rows)).toBe('');
  });

  it('refuses a name taken on the video (not by a track being replaced) or by another row, without regard to case', () => {
    let rows = h.rowsFromMedia([media(11, 'a.fr.vtt')], 'en', tracks);
    rows = h.updateRow(rows, 0, { name: 'ENGLISH', nameEdited: true }, tracks);
    expect(h.rowProblem(rows[0], tracks, i18n, rows)).toContain('already has a captions track with that name');
    let en = h.rowsFromMedia([media(11, 'a.en.vtt')], 'en', tracks);
    en = h.updateRow(en, 0, { choice: 'replace', name: 'english', nameEdited: true }, tracks);
    expect(h.rowProblem(en[0], tracks, i18n, en)).toBe('');
    let two = h.rowsFromMedia([media(11, 'a.fr.vtt'), media(12, 'b.de.vtt')], 'en', []);
    two = h.updateRow(two, 0, { name: 'Main', nameEdited: true }, []);
    two = h.updateRow(two, 1, { name: ' main', nameEdited: true }, []);
    expect(h.rowProblem(two[1], [], i18n, two)).toContain('already has a captions track');
    expect(h.rowProblem(two[0], [], i18n, two)).toBe(''); // the duplicate lands on the later row
  });

  it('refuses Replace when more than five tracks are in that language', () => {
    const many = Array.from({ length: 6 }, (_v, i) => t('m' + i, 'Track ' + i, 'en'));
    let rows = h.rowsFromMedia([media(11, 'a.en.vtt')], 'en', many);
    rows = h.updateRow(rows, 0, { choice: 'replace' }, many);
    expect(h.rowProblem(rows[0], many, i18n, rows)).toContain('can’t be replaced');
    rows = h.updateRow(rows, 0, { choice: 'keep' }, many);
    expect(h.rowProblem(rows[0], many, i18n, rows)).toBe('');
  });

  it('counts an earlier unsent row in the same primary language as a conflict: Keep both or Skip only', () => {
    let rows = h.rowsFromMedia([media(11, 'a.es.vtt'), media(12, 'b.es-419.vtt')], 'en', []);
    expect(h.rowConflicts(rows[0], rows, [])).toEqual([]);
    const c = h.rowConflicts(rows[1], rows, []);
    expect(c.map((x) => [x.id, x.synthetic])).toEqual([['row0', true]]);
    expect(h.canReplace(c)).toBe(false);
    expect(h.rowProblem(rows[1], [], i18n, rows)).toContain('Choose what to do');
    rows = h.updateRow(rows, 1, { choice: 'replace' }, []);
    expect(h.rowProblem(rows[1], [], i18n, rows)).toContain('can’t be replaced');
    rows = h.updateRow(rows, 1, { choice: 'keep' }, []);
    expect(rows[1].name).toBe('Español latinoamericano (2)');
    expect(h.rowProblem(rows[1], [], i18n, rows)).toBe('');
    expect(h.buildRequest(1, rows, []).files[1]).toMatchObject({ language: 'es-419', replace: [], keep_both: true });
    // Skipping the earlier row removes the conflict.
    rows = h.updateRow(rows, 0, { choice: 'skip' }, []);
    expect(h.rowConflicts(rows[1], rows, [])).toEqual([]);
  });

  it('names the tracks a conflict reopened with, in the deleted-track messages', () => {
    const rows = h.rowsFromMedia([media(11, 'a.en.vtt')], 'en', []);
    rows[0].extra = [t('x9', 'Mine', 'en')];
    expect(h.trackNames([auto], rows)).toEqual({ trk1: 'English', x9: 'Mine' });
  });
});

describe('waiting for what was just added', () => {
  const added = [{ ok: true, code: 'added', track: { id: 'n1', status: 'preparing' } }, { ok: false, code: 'private' }, { ok: true, track: { id: 'n2' } }];

  it('lists the IDs the add created, and keeps polling until the list shows them', () => {
    expect(h.addedIds(added)).toEqual(['n1', 'n2']);
    expect(h.addedIds(null)).toEqual([]);
    expect(h.stillAwaiting(['n1', 'n2'], [t('n1', 'x', 'en')])).toEqual(['n2']);
    expect(h.isPending([auto], ['n9'])).toBe(true);
    expect(h.isPending([auto, t('n9', 'x', 'en')], ['n9'])).toBe(false);
    expect(h.nextPoll([auto], 0, 1000, 0, ['n9'])).toEqual({ poll: true, delay: 5000 });
    expect(h.nextPoll([auto], 0, 1000, 0, [])).toMatchObject({ poll: false, reason: 'idle' });
    expect(h.nextPoll([auto], 0, 200_000, 0, ['n9'])).toMatchObject({ poll: false, reason: 'expired' });
  });
});

describe('suggested names', () => {
  it('never change an earlier row when a later row\u2019s name is edited', () => {
    let rows = h.rowsFromMedia([media(11, 'a.fr.vtt'), media(12, 'b.fr.vtt')], 'en', []);
    const before = rows[0].name;
    expect(before).toBe('Fran\u00e7ais');
    expect(rows[1].name).toBe('Fran\u00e7ais (2)');
    for (const name of ['Fran\u00e7ais', 'Fran\u00e7ais (2)', 'x', '']) {
      rows = h.updateRow(rows, 1, { name, nameEdited: true }, []);
      expect(rows[0].name).toBe(before);
    }
  });
});
