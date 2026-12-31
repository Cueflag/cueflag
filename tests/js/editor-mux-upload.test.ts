import { runInNewContext } from 'node:vm';
import { describe, expect, it } from 'vitest';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';

/* The editor's upload button (helpers.js): the dialog's checks, the requests, polling, and what each answer means. */

type I18n = { __: (s: string) => string; _n: (a: string, b: string, n: number) => string; sprintf: (f: string, ...a: unknown[]) => string };
type Outcome = { kind: string; playbackId?: string; policy?: string };
interface Helpers {
  titleFromFileName: (n: string) => string;
  codePoints: (s: string) => number;
  sizeText: (b: number, i: I18n) => string;
  uploadReadFailure: (status: number, code: string) => string;
  uploadMovedOn: (block: string, expected: string) => boolean;
  heldVideo: (value: unknown) => string;
  uploadStartSlowText: (n: number, i: I18n) => string;
  uploadSlowText: (n: number, i: I18n) => string;
  sizeProblem: (size: number, max: number, i: I18n) => string;
  fieldProblem: (f: Record<string, string>, i: I18n) => string;
  uploadStartBody: (where: Record<string, unknown>, size: number, f: Record<string, unknown>) => Record<string, unknown>;
  uploadCaptionsLanguage: (w: string, l: string[]) => string;
  uploadLanguageOptions: (l: string[], i: I18n) => { label: string; value: string }[];
  uploadUrl: (root: string, id: string) => string;
  uploadPath: (id: string) => string;
  milestone: (a: number, b: number) => number;
  uploadPoll: (phase: string, start: number, now: number, wait?: number) => { poll: boolean; delay: number; startedAt: number; reason?: string };
  uploadCancelKey: (answer: unknown) => string;
  uploadOutcome: (a: unknown) => Outcome;
  uploadAttributes: (a: Record<string, unknown>, o: Outcome, title: string) => Record<string, unknown>;
  uploadMessage: (k: string, i: I18n, field?: string) => string;
  uploadFailureKey: (c: string) => string;
  uploadReadKey: (c: string) => string;
  ownFile: (f: unknown) => unknown;
  isCurrentAnswer: (s: { id: string; seq: number } | null, n: { id: string; seq: number } | null) => boolean;
}
const window: { cueflagBlockHelpers?: Helpers } = {};
runInNewContext(helpersSource, { window, URL, Intl, Date, File, Blob }, { filename: 'helpers.js' });
const h = window.cueflagBlockHelpers!;
const i18n: I18n = {
  __: (s) => s,
  _n: (a, b, n) => (n === 1 ? a : b),
  sprintf: (f, ...a) => a.reduce<string>((s, v) => s.replace(/%[sd]/, String(v)), f),
};
const GB = 1024 ** 3;

describe('title from the file name', () => {
  it('drops the last extension only', () => {
    expect(h.titleFromFileName('lesson-1.final.mp4')).toBe('lesson-1.final');
    expect(h.titleFromFileName('Intro.MOV')).toBe('Intro');
  });
  it('leaves a name with no extension, a dotfile and dots only alone', () => {
    expect(h.titleFromFileName('lesson')).toBe('lesson');
    expect(h.titleFromFileName('.hidden')).toBe('.hidden');
    expect(h.titleFromFileName('...')).toBe('...');
    expect(h.titleFromFileName('')).toBe('');
  });
});

describe('lengths in code points', () => {
  it('counts an emoji once', () => {
    expect(h.codePoints('abc')).toBe(3);
    expect(h.codePoints('😀')).toBe(1);
    expect(h.codePoints('a😀b')).toBe(3);
    expect('😀'.length).toBe(2);
  });
  it('allows exactly the limits and names the field over them', () => {
    expect(h.fieldProblem({ title: '😀'.repeat(512), creator_id: '😀'.repeat(128), external_id: 'x'.repeat(128) }, i18n)).toBe('');
    expect(h.fieldProblem({ title: '😀'.repeat(513) }, i18n)).toContain('title');
    expect(h.fieldProblem({ creator_id: 'x'.repeat(129) }, i18n)).toContain('creator ID');
    expect(h.fieldProblem({ external_id: 'x'.repeat(129) }, i18n)).toContain('external ID');
  });
});

describe('the size check', () => {
  it('says the limit in GB', () => {
    expect(h.sizeProblem(11 * GB, 10 * GB, i18n)).toBe('This file is larger than the 10 GB limit set in Settings → Cueflag.');
    expect(h.sizeProblem(10 * GB, 10 * GB, i18n)).toBe('');
    expect(h.sizeProblem(1, 10 * GB, i18n)).toBe('');
  });
  it('refuses an empty file', () => {
    expect(h.sizeProblem(0, 10 * GB, i18n)).not.toBe('');
  });
  it('shows a size in KB, MB or GB', () => {
    expect(h.sizeText(2048, i18n)).toBe('2 KB');
    expect(h.sizeText(5 * 1048576, i18n)).toBe('5 MB');
    expect(h.sizeText(1.5 * GB, i18n)).toBe('1.5 GB');
  });
});

describe('the start request', () => {
  const fields = { title: ' My video ', creator_id: '', external_id: '  ', policy: 'public', quality: 'basic', mp4: false, captions: false, captionsLanguage: 'en' };
  it('leaves blank fields, mp4 and captions out', () => {
    expect(h.uploadStartBody({ post: 7, origin: 'https://x.test' }, 99, fields)).toEqual({
      post: 7, origin: 'https://x.test', size: 99, title: 'My video', policy: 'public', quality: 'basic',
    });
  });
  it('lets a lesson win over the post', () => {
    const body = h.uploadStartBody({ post: 7, lesson: 12, origin: 'https://x.test' }, 1, fields);
    expect(body.lesson).toBe(12);
    expect(body).not.toHaveProperty('post');
  });
  it('sends the options that are on', () => {
    const body = h.uploadStartBody({ post: 7, origin: 'o' }, 1, { ...fields, creator_id: 'me', external_id: 'x1', policy: 'signed', quality: 'plus', mp4: true, captions: true, captionsLanguage: 'auto' });
    expect(body).toMatchObject({ creator_id: 'me', external_id: 'x1', policy: 'signed', quality: 'plus', mp4: true, captions: 'auto' });
  });
});

describe('captions language', () => {
  const list = ['en', 'es', 'de', 'auto'];
  it('prefills a listed language, else detect', () => {
    expect(h.uploadCaptionsLanguage('de', list)).toBe('de');
    expect(h.uploadCaptionsLanguage('ja', list)).toBe('auto');
    expect(h.uploadCaptionsLanguage('en', [])).toBe('auto');
  });
  it('labels languages by their own names, with detect first', () => {
    const o = h.uploadLanguageOptions(list, i18n);
    expect(o[0]).toEqual({ label: 'Detect the language', value: 'auto' });
    expect(o.map((x) => x.value)).toEqual(['auto', 'en', 'es', 'de']);
    expect(o.find((x) => x.value === 'es')!.label).toBe('Español');
    expect(o.find((x) => x.value === 'de')!.label).toBe('Deutsch');
  });
});

describe('the cancel URL', () => {
  it('builds it for a pretty REST root and a plain one', () => {
    expect(h.uploadUrl('https://x.test/wp-json/', 'abc123')).toBe('https://x.test/wp-json/cueflag/v1/mux/uploads/abc123');
    expect(h.uploadUrl('https://x.test/?rest_route=/', 'abc123')).toBe('https://x.test/?rest_route=/cueflag/v1/mux/uploads/abc123');
    expect(h.uploadUrl('https://x.test/wp-json', 'abc123')).toBe('https://x.test/wp-json/cueflag/v1/mux/uploads/abc123');
    expect(h.uploadUrl('https://x.test/?rest_route=', 'abc123')).toBe('https://x.test/?rest_route=/cueflag/v1/mux/uploads/abc123');
  });
  it('keeps a query on the root', () => {
    expect(h.uploadUrl('https://x.test/wp-json/?lang=fr', 'abc123')).toBe('https://x.test/wp-json/cueflag/v1/mux/uploads/abc123?lang=fr');
    expect(h.uploadUrl('https://x.test/wp-json?lang=fr', 'abc123')).toBe('https://x.test/wp-json/cueflag/v1/mux/uploads/abc123?lang=fr');
    expect(h.uploadUrl('https://x.test/?rest_route=/&lang=fr', 'abc123')).toBe('https://x.test/?rest_route=/cueflag/v1/mux/uploads/abc123&lang=fr');
    expect(h.uploadUrl('https://x.test/?lang=fr&rest_route=%2F', 'abc123')).toBe('https://x.test/?lang=fr&rest_route=/cueflag/v1/mux/uploads/abc123');
  });
  it('refuses an ID that is not one', () => {
    expect(h.uploadUrl('https://x.test/wp-json/', '../x')).toBe('');
    expect(h.uploadUrl('', 'abc')).toBe('');
    expect(h.uploadPath('a/b')).toBe('');
    expect(h.uploadPath('abc')).toBe('/cueflag/v1/mux/uploads/abc');
  });
});

describe('progress announcements', () => {
  it('names the highest mark passed', () => {
    expect(h.milestone(0, 24)).toBe(0);
    expect(h.milestone(24, 25)).toBe(25);
    expect(h.milestone(10, 60)).toBe(50);
    expect(h.milestone(50, 60)).toBe(0);
    expect(h.milestone(90, 100)).toBe(100);
  });
});

describe('polling', () => {
  it('reads every 2 s for 2 minutes while finding the asset', () => {
    expect(h.uploadPoll('find', 0, 0)).toEqual({ poll: true, delay: 2000, startedAt: 0 });
    expect(h.uploadPoll('find', 0, 118000)).toEqual({ poll: true, delay: 2000, startedAt: 0 });
    expect(h.uploadPoll('find', 0, 118001)).toEqual({ poll: false, delay: 0, startedAt: 0, reason: 'expired' });
  });
  it('reads every 5 s for 15 minutes while Mux processes', () => {
    expect(h.uploadPoll('process', 0, 1000)).toEqual({ poll: true, delay: 5000, startedAt: 0 });
    expect(h.uploadPoll('process', 0, 895000).poll).toBe(true);
    expect(h.uploadPoll('process', 0, 895001).poll).toBe(false);
  });
  it('waits at least as long as Retry-After', () => {
    expect(h.uploadPoll('find', 0, 0, 30000).delay).toBe(30000);
  });
  it('a Retry-After wait in the find phase extends the window rather than ending it', () => {
    // 100 s into the 2 minutes, a 30 s wait would run past the end: it's not counted, so the read still happens.
    const plan = h.uploadPoll('find', 0, 100000, 30000);
    expect(plan).toEqual({ poll: true, delay: 30000, startedAt: 30000 });
    // The next reads go on against the moved start: the waited 30 s are added to the window.
    expect(h.uploadPoll('find', plan.startedAt, 130000)).toEqual({ poll: true, delay: 2000, startedAt: 30000 });
    expect(h.uploadPoll('find', plan.startedAt, 148000).poll).toBe(true);
    expect(h.uploadPoll('find', plan.startedAt, 148001).poll).toBe(false);
    // A wait doesn't revive a window that is already over.
    expect(h.uploadPoll('find', 0, 120001, 30000).poll).toBe(false);
  });
  it('a wait extends the processing window too', () => {
    expect(h.uploadPoll('process', 0, 899000, 60000)).toEqual({ poll: true, delay: 60000, startedAt: 60000 });
    expect(h.uploadPoll('process', 0, 899000, 0)).toEqual({ poll: false, delay: 0, startedAt: 0, reason: 'expired' });
  });
});

describe('status answers', () => {
  const asset = { status: 'asset_created', asset_status: 'preparing', playback_id: 'pb12345678', policy: 'public' };
  it('maps each answer', () => {
    expect(h.uploadOutcome({ status: 'waiting' }).kind).toBe('waiting');
    expect(h.uploadOutcome(asset)).toEqual({ kind: 'asset', playbackId: 'pb12345678', policy: 'public' });
    expect(h.uploadOutcome({ ...asset, asset_status: 'ready', policy: 'signed' })).toEqual({ kind: 'ready', playbackId: 'pb12345678', policy: 'signed' });
    expect(h.uploadOutcome({ ...asset, asset_status: 'errored' }).kind).toBe('asset_errored');
    expect(h.uploadOutcome({ status: 'errored', error_type: 'invalid_input' }).kind).toBe('errored');
    expect(h.uploadOutcome({ status: 'timed_out' }).kind).toBe('timed_out');
    expect(h.uploadOutcome({ status: 'cancelled' }).kind).toBe('cancelled');
  });
  it('keeps waiting while the asset has no usable playback ID, and rejects anything else', () => {
    expect(h.uploadOutcome({ ...asset, playback_id: null, policy: null }).kind).toBe('waiting');
    expect(h.uploadOutcome({ ...asset, asset_status: 'weird' }).kind).toBe('bad');
    expect(h.uploadOutcome({ status: 'other' }).kind).toBe('bad');
    expect(h.uploadOutcome(null).kind).toBe('bad');
    expect(h.uploadOutcome('<html>').kind).toBe('bad');
  });
  it('has its own words for every stage, never the server\'s', () => {
    const keys = ['receiving', 'asset', 'ready', 'asset_errored', 'still_processing', 'not_found_asset', 'timed_out', 'cancelled', 'cancel_unconfirmed', 'errored',
      'lost', 'upload_failed', 'too_large', 'read_only', 'too_long', 'bad_origin', 'no_signing_key', 'not_kept', 'not_allowed', 'off', 'unavailable', 'generic'];
    const seen = new Set(keys.map((k) => h.uploadMessage(k, i18n)));
    expect(seen.size).toBe(keys.length);
    expect(h.uploadMessage('asset_errored', i18n)).toBe('Mux couldn’t process this file. It’s still listed in your Mux account.');
    expect(h.uploadMessage('still_processing', i18n)).toBe('Mux is still processing the video. It will play once Mux finishes; you can save now.');
    expect(h.uploadMessage('too_long', i18n, 'creator_id')).toContain('creator ID');
  });
  it('keeps a lost upload apart from a generic failure, only when following one', () => {
    expect(h.uploadReadKey('cueflag_mux_not_found')).toBe('lost');
    expect(h.uploadReadKey('cueflag_mux_read_only')).toBe('read_only');
    expect(h.uploadReadKey('anything_else')).toBe('generic');
    expect(h.uploadFailureKey('cueflag_mux_not_found')).toBe('generic');
    expect(h.uploadMessage('lost', i18n)).toBe('Cueflag lost track of this upload. If it finished, the video is in your Mux library: check there before uploading again.');
  });
  it('keys REST codes to messages', () => {
    expect(h.uploadFailureKey('cueflag_mux_read_only')).toBe('read_only');
    expect(h.uploadFailureKey('cueflag_mux_too_long')).toBe('too_long');
    expect(h.uploadFailureKey('cueflag_mux_no_signing_key')).toBe('no_signing_key');
    expect(h.uploadFailureKey('anything_else')).toBe('generic');
  });
});

describe('a cancel\'s answer', () => {
  it('follows the asset when it is too late, and says cancelled only when Mux confirmed it', () => {
    expect(h.uploadCancelKey({ ok: true })).toBe('cancelled');
    expect(h.uploadCancelKey({ status: 409, code: 'cueflag_mux_too_late' })).toBe('too_late');
  });
  it('says the cancel was not confirmed for any other failure', () => {
    for (const f of [
      { status: 503, code: 'cueflag_mux_unavailable' },
      { status: 503, code: 'cueflag_mux_rate_limited', rateLimited: true },
      { status: 429, code: 'cueflag_mux_slow_down', rateLimited: true },
      { status: 404, code: 'cueflag_mux_not_found' },
      { status: 0, code: '' },
      null,
      undefined,
    ]) {
      expect(h.uploadCancelKey(f), JSON.stringify(f)).toBe('cancel_unconfirmed');
    }
  });
  it('has fixed, honest words for an unconfirmed cancel', () => {
    expect(h.uploadMessage('cancel_unconfirmed', i18n)).toBe('Cueflag stopped sending the file, but couldn’t confirm the cancel with Mux. If the video appears in your Mux library, you can delete it there.');
    expect(h.uploadMessage('cancel_unconfirmed', i18n)).not.toBe(h.uploadMessage('cancelled', i18n));
  });
  it('words not_kept as the server does: the upload was cancelled, not left unstarted', () => {
    expect(h.uploadMessage('not_kept', i18n)).toBe('Cueflag couldn’t keep track of the upload, so it was cancelled. Try again.');
  });
});

describe('stale answers', () => {
  it('drops an answer when the upload or the block\'s playback ID changed', () => {
    expect(h.isCurrentAnswer({ id: '', seq: 3 }, { id: '', seq: 3 })).toBe(true);
    expect(h.isCurrentAnswer({ id: '', seq: 3 }, { id: 'typed', seq: 3 })).toBe(false);
    expect(h.isCurrentAnswer({ id: 'pb1', seq: 3 }, { id: 'pb1', seq: 4 })).toBe(false);
    expect(h.isCurrentAnswer({ id: 'pb1', seq: 3 }, null)).toBe(false);
  });
});

describe('the block\'s attributes for a finished upload', () => {
  it('sets the ID and the title if blank; signed on for a signed policy', () => {
    const out = { kind: 'asset', playbackId: 'pb12345678', policy: 'signed' };
    expect(h.uploadAttributes({ title: '' }, out, 'My video')).toEqual({ playbackId: 'pb12345678', title: 'My video', signed: 'on' });
  });
  it('keeps a title the block has, and leaves a public upload unsigned', () => {
    const out = { kind: 'asset', playbackId: 'pb12345678', policy: 'public' };
    expect(h.uploadAttributes({ title: 'Mine' }, out, 'My video')).toEqual({ playbackId: 'pb12345678' });
  });
});

describe('failed status reads', () => {
  it('tries again after a dropped connection, a 5xx or a Mux hiccup', () => {
    expect(h.uploadReadFailure(0, '')).toBe('retry');
    expect(h.uploadReadFailure(500, '')).toBe('retry');
    expect(h.uploadReadFailure(504, 'cueflag_mux_unavailable')).toBe('retry');
    expect(h.uploadReadFailure(502, 'cueflag_mux_bad_response')).toBe('retry');
    expect(h.uploadReadFailure(200, 'cueflag_mux_unavailable')).toBe('retry');
  });
  it('stops when a retry cannot help', () => {
    for (const code of ['cueflag_forbidden', 'cueflag_login', 'cueflag_mux_off', 'cueflag_mux_not_found', 'cueflag_mux_unauthorized']) {
      expect(h.uploadReadFailure(code === 'cueflag_mux_off' ? 503 : 403, code), code).toBe('stop');
    }
    expect(h.uploadReadFailure(404, 'cueflag_mux_not_found')).toBe('stop');
    expect(h.uploadReadFailure(400, 'cueflag_bad_request')).toBe('stop');
  });
});

describe('a block that changed video during the upload', () => {
  it('is moved on when its ID is not the one expected', () => {
    expect(h.uploadMovedOn('', '')).toBe(false);
    expect(h.uploadMovedOn('other', '')).toBe(true);
    expect(h.uploadMovedOn('pb1', 'pb1')).toBe(false);
    expect(h.uploadMovedOn('', 'pb1')).toBe(true);
    // A link chosen while the upload runs, one with no pull zone set included, is another video.
    for (const link of ['https://media.example.com/a.mp4', 'https://iframe.mediadelivery.net/embed/7/x']) expect(h.uploadMovedOn(h.heldVideo(link), '')).toBe(true);
    expect(h.heldVideo(' https://stream.mux.com/pb1.m3u8 ')).toBe('pb1');
    for (const none of ['', ' ', null, 'two words']) expect(h.uploadMovedOn(h.heldVideo(none), '')).toBe(false);
    expect(h.uploadMessage('moved_on', i18n)).toBe('The upload finished, but this block now uses another video. The uploaded video is in your Mux library.');
    expect(h.uploadMessage('moved_on_errored', i18n)).toBe('Mux couldn’t process the uploaded file, and this block now uses another video. The file is still listed in your Mux account.');
  });
});

describe('waiting messages and fixed text', () => {
  it('counts the wait in seconds', () => {
    // Neutral: the limit may be Cueflag's own per-user one, not Mux's.
    expect(h.uploadSlowText(1, i18n)).toBe('Pausing the status checks for a moment. Checking again in 1 second.');
    expect(h.uploadSlowText(30, i18n)).toBe('Pausing the status checks for a moment. Checking again in 30 seconds.');
    expect(h.uploadSlowText(30, i18n)).not.toContain('Mux');
    expect(h.uploadStartSlowText(1, i18n)).toContain('1 second.');
    expect(h.uploadStartSlowText(45, i18n)).toBe('You’ve started several uploads in the last few minutes. Try again in 45 seconds.');
  });
  it('never echoes text it was handed', () => {
    const evil = '<b>Mux says https://upload.example/secret</b>';
    for (const key of ['too_long', evil, 'unauthorized', 'mux_busy']) {
      expect(h.uploadMessage(key, i18n, evil)).not.toContain('secret');
    }
    expect(h.uploadMessage(evil, i18n, evil)).toBe(h.uploadMessage('generic', i18n));
    expect(h.uploadFailureKey(evil)).toBe('generic');
    expect(h.uploadFailureKey('cueflag_mux_unauthorized')).toBe('unauthorized');
    expect(h.uploadFailureKey('cueflag_mux_rate_limited')).toBe('mux_busy');
  });
});

describe('the picked file belongs to this window', () => {
  it('keeps a File of this window as it is', () => {
    const f = new File(['abc'], 'a.mp4', { type: 'video/mp4' });
    expect(h.ownFile(f)).toBe(f);
  });
  it('wraps a file from another frame (the editor canvas iframe) over the same bytes, so UpChunk\'s instanceof File passes', () => {
    // A foreign File is a Blob to the new File only if it is one: here a real Blob stands in for the bytes.
    const blob = Object.assign(new Blob(['abc'], { type: 'video/mp4' }), { name: 'b.mp4', lastModified: 5 });
    const out = h.ownFile(blob) as File;
    expect(out instanceof File).toBe(true);
    expect([out.name, out.type, out.size, out.lastModified]).toEqual(['b.mp4', 'video/mp4', 3, 5]);
  });
  it('passes null through', () => {
    expect(h.ownFile(null)).toBeNull();
  });
});
