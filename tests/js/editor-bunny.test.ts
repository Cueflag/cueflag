import { runInNewContext } from 'node:vm';
import { describe, expect, it } from 'vitest';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';

/* Bunny Stream in the editor (helpers.js): the library list, a video's details, and uploads. */

const window: { cueflagBlockHelpers?: Record<string, any> } = {};
runInNewContext(helpersSource, { window, URL, Intl, Date, File, Blob }, { filename: 'helpers.js' });
const h = window.cueflagBlockHelpers!;
const plain = <T,>(v: T): T => JSON.parse(JSON.stringify(v));
const i18n = {
  __: (s: string) => s,
  _n: (a: string, b: string, n: number) => (n === 1 ? a : b),
  sprintf: (f: string, ...a: unknown[]) => a.reduce<string>((s, v) => s.replace(/%[sd]/, String(v)), f).replace(/%%/g, '%'),
};
const ID = 'eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';
const address = `https://vz-1.b-cdn.net/${ID}/playlist.m3u8`;
const item = { id: ID, address, title: 'Lesson one', duration: 252, status: 'ready', progress: 100, created_at: 0, captions: ['en', 'fr'], chapters: 3 };

describe('the library', () => {
  it('asks for a page and a search', () => {
    expect(h.bunnyVideosPath(1, '')).toBe('/cueflag/v1/bunny/videos?page=1');
    expect(h.bunnyVideosPath(3, ' a&b ')).toBe('/cueflag/v1/bunny/videos?page=3&search=a%26b');
  });
  it('looks up only this site\'s own library', () => {
    expect(h.bunnyVideoPath(address, 'vz-1')).toBe('/cueflag/v1/bunny/videos/' + ID);
    expect(h.bunnyVideoPath(address, 'vz-2')).toBe('');
    expect(h.bunnyVideoPath(address, '')).toBe('');
    expect(h.bunnyVideoPath('https://example.com/a.mp4', 'vz-1')).toBe('');
    expect(h.bunnyVideoPath('SiHX00abcdefgh', 'vz-1')).toBe('');
  });
  it('describes a video and says what is wrong with it', () => {
    expect(plain(h.bunnyFacts(item, i18n))).toEqual(['4 minutes 12 seconds', '3 chapters', 'captions: en, fr']);
    expect(plain(h.bunnyFacts({ duration: null, captions: [], chapters: 0 }, i18n))).toEqual([]);
    expect(h.bunnyProblem(item, i18n)).toBe('');
    expect(h.bunnyProblem({ status: 'processing', progress: 40 }, i18n)).toContain('(40%)');
    expect(h.bunnyProblem({ status: 'processing', progress: 0 }, i18n)).not.toContain('%');
    expect(h.bunnyProblem({ status: 'failed' }, i18n)).toContain('couldn’t process');
  });
  it('fills in the address, the title only when there is none, and never signed', () => {
    expect(plain(h.chooseBunny({ title: '', signed: 'on' }, item))).toEqual({ playbackId: address, title: 'Lesson one', signed: '' });
    expect(plain(h.chooseBunny({ title: 'Mine', signed: '' }, item))).toEqual({ playbackId: address });
  });
});

describe('an upload', () => {
  it('starts for a lesson or a post, with captions only when asked for', () => {
    const f = { title: ' Talk ', captions: false, captionsLanguage: 'en' };
    expect(plain(h.bunnyStartBody({ lesson: 4, post: 9 }, 5, f))).toEqual({ lesson: 4, size: 5, title: 'Talk' });
    expect(plain(h.bunnyStartBody({ lesson: 0, post: 9 }, 5, { ...f, captions: true }))).toEqual({ post: 9, size: 5, title: 'Talk', captions: 'en' });
  });
  it('needs a title, and a two-letter language for captions', () => {
    const ok = { title: 'x', captions: true, captionsLanguage: 'en' };
    expect(h.bunnyFieldProblem(ok, i18n)).toBe('');
    expect(h.bunnyFieldProblem({ ...ok, title: ' ' }, i18n)).toContain('title');
    expect(h.bunnyFieldProblem({ ...ok, captionsLanguage: 'en-US' }, i18n)).toContain('two small letters');
    expect(h.bunnyFieldProblem({ ...ok, captions: false, captionsLanguage: '' }, i18n)).toBe('');
    expect(h.bunnyFieldProblem({ ...ok, title: 'x'.repeat(256) }, i18n)).toContain('255');
  });
  it('says when Bunny refused the captions', () => {
    const answer = { status: 'ready', address: 'https://vz-1.b-cdn.net/eb1c4f77-0cda-46be-b47d-1118ad7c2ffe/playlist.m3u8' };
    expect(h.bunnyOutcome({ ...answer, captions: 'refused' }).trouble).toBe('captions_refused');
    expect(h.bunnyOutcome({ ...answer, captions: 'unsure' }).trouble).toBe('captions_unsure');
    expect('trouble' in h.bunnyOutcome({ ...answer, captions: '' })).toBe(false);
    for (const key of ['captions_refused', 'captions_unsure']) expect(h.bunnyUploadMessage(key, i18n)).toContain('request for captions');
  });
  it('claims privacy only as this site knows it', () => {
    expect(h.bunnyPrivacyText('yes', i18n)).toContain('token authentication');
    expect(h.bunnyPrivacyText('broken', i18n)).toContain('can’t be used');
    expect(h.bunnyPrivacyText('no', i18n)).toContain('isn’t set up here as private');
  });
  it('asks again after a hiccup, not after a no, and not for ever', () => {
    const failed = (status?: number) => ({ data: { status } });
    expect([429, 502, 504, undefined].map((s) => h.bunnyLookupAgain(failed(s), 1))).toEqual([true, true, true, true]);
    expect([401, 403, 404].map((s) => h.bunnyLookupAgain(failed(s), 1))).toEqual([false, false, false]);
    expect(h.bunnyLookupAgain(new Error('offline'), 10)).toBe(true);
    expect(h.bunnyLookupAgain(new Error('offline'), 11)).toBe(false);
  });
  it('reads a status answer', () => {
    const kind = (status: string, a: unknown = address) => plain(h.bunnyOutcome({ status, address: a }));
    expect(kind('waiting').kind).toBe('waiting');
    expect(kind('processing')).toEqual({ kind: 'asset', playbackId: address, policy: 'public' });
    expect(kind('ready').kind).toBe('ready');
    expect(kind('failed').kind).toBe('asset_errored');
    for (const bad of [kind('toString'), kind('ready', 'javascript:1'), plain(h.bunnyOutcome(null))]) expect(bad).toEqual({ kind: 'bad' });
  });
  it('is followed and cancelled at its own address', () => {
    expect(h.uploadPath(ID, 'bunny')).toBe('/cueflag/v1/bunny/uploads/' + ID);
    expect(h.uploadPath(ID)).toBe('');
    expect(h.uploadPath('abc', 'bunny')).toBe('');
    expect(h.uploadPath('abc')).toBe('/cueflag/v1/mux/uploads/abc');
    expect(h.uploadUrl('https://x.test/wp-json/?lang=fr', ID, 'bunny')).toBe(`https://x.test/wp-json/cueflag/v1/bunny/uploads/${ID}?lang=fr`);
    expect(h.uploadUrl('https://x.test/?rest_route=/', ID, 'bunny')).toBe(`https://x.test/?rest_route=/cueflag/v1/bunny/uploads/${ID}`);
  });
  it('shares Mux\'s rules for failures, in its own words', () => {
    expect(h.uploadCode('cueflag_bunny_too_late')).toBe('cueflag_mux_too_late');
    expect(h.uploadCode('cueflag_bunny_not_configured')).toBe('cueflag_mux_off');
    expect(h.uploadCode('cueflag_forbidden')).toBe('cueflag_forbidden');
    for (const key of ['receiving', 'asset', 'ready', 'asset_errored', 'still_processing', 'lost', 'not_found_asset', 'cancelled', 'cancel_unconfirmed', 'upload_failed', 'too_large', 'read_only', 'not_kept', 'not_allowed', 'unauthorized', 'mux_busy', 'moved_on', 'moved_on_errored', 'off', 'unavailable', 'generic']) {
      expect(h.bunnyUploadMessage(key, i18n), key).not.toMatch(/Mux/);
      expect(h.bunnyUploadMessage(key, i18n), key).not.toBe('');
    }
  });
});
