import { describe, expect, it } from 'vitest';
import { DEFAULTS, parseConfig } from '../../src/lib/config';

describe('parseConfig', () => {
  it('returns defaults for missing or broken JSON', () => {
    expect(parseConfig(null)).toEqual(DEFAULTS);
    expect(parseConfig('{not json')).toEqual(DEFAULTS);
  });
  it('returns defaults when the JSON is not a plain object', () => {
    expect(parseConfig('null')).toEqual(DEFAULTS);
    expect(parseConfig('[]')).toEqual(DEFAULTS);
    expect(parseConfig('[{"startTime":0,"text":"A"}]')).toEqual(DEFAULTS);
    expect(parseConfig('42')).toEqual(DEFAULTS);
    expect(parseConfig('"x"')).toEqual(DEFAULTS);
  });
  it('returns a fresh object whose chapters a caller can mutate without touching DEFAULTS', () => {
    const c = parseConfig(null);
    expect(c).not.toBe(DEFAULTS);
    expect(c.chapters).not.toBe(DEFAULTS.chapters);
    c.chapters.push({ startTime: 1, text: 'x' });
    c.captionsDefault = false;
    expect(DEFAULTS.chapters).toEqual([]);
    expect(DEFAULTS.captionsDefault).toBe(true);
  });
  it('keeps valid chapters, sorted, and drops bad ones', () => {
    const c = parseConfig(JSON.stringify({ chapters: [
      { startTime: 221, text: 'B' }, { startTime: 0, text: 'A' },
      { startTime: -1, text: 'neg' }, { startTime: 5, text: '' }, { startTime: 'x', text: 'y' },
    ] }));
    expect(c.chapters).toEqual([{ startTime: 0, text: 'A' }, { startTime: 221, text: 'B' }]);
  });
  it('drops a start time that parses to Infinity', () => {
    expect(parseConfig('{"chapters":[{"startTime":1e999,"text":"x"},{"startTime":3,"text":"ok"}]}').chapters)
      .toEqual([{ startTime: 3, text: 'ok' }]);
  });
  it('treats non-array chapters as none', () => {
    expect(parseConfig('{"chapters":{"0":{"startTime":0,"text":"A"}}}').chapters).toEqual([]);
    expect(parseConfig('{"chapters":"A"}').chapters).toEqual([]);
  });
  it('keeps chapters with equal start times in input order', () => {
    expect(parseConfig(JSON.stringify({ chapters: [
      { startTime: 9, text: 'later' }, { startTime: 5, text: 'first' }, { startTime: 5, text: 'second' },
    ] })).chapters.map((c) => c.text)).toEqual(['first', 'second', 'later']);
  });
  it('keeps pauseOthers: false', () => {
    expect(parseConfig('{"pauseOthers":false}').pauseOthers).toBe(false);
  });
  it('only accepts booleans for flags', () => {
    expect(parseConfig('{"captionsDefault":"no","backToStart":false}')).toMatchObject({ captionsDefault: true, backToStart: false });
  });
  it('reads the fallback label, defaulting to "Video"', () => {
    expect(DEFAULTS.label).toBe('Video');
    expect(parseConfig('{"label":"Bulletproof Backups"}').label).toBe('Bulletproof Backups');
    expect(parseConfig('{"label":"  "}').label).toBe('Video');
    expect(parseConfig('{"label":42}').label).toBe('Video');
    expect(parseConfig(null).label).toBe('Video');
  });
});

describe('parseConfig: live and signed (Phase 4)', () => {
  const jwt = (n: number) => `eyJhbGciOiJSUzI1NiJ9.eyJuIjo${n}fQ.c2ln${n}`;
  const ref = 'A'.repeat(39) + '-_x';
  const signed = {
    playbackId: 'SiHX00abc',
    tokens: { video: jwt(1), thumbnail: jwt(2), storyboard: jwt(3) },
    exp: 1_800_014_400,
    ttl: 14_400,
    endpoint: '/wp-json/cueflag/v1/token/',
    ref,
    nonce: 'abc123def4',
    i18n: { expired: 'Sitzung abgelaufen.', denied: 'Nicht verfügbar.', login: 'Bitte anmelden.', reload: 'Neu laden' },
  };
  const parse = (s: unknown, extra: Record<string, unknown> = {}) => parseConfig(JSON.stringify({ signed: s, ...extra }));
  const english = {
    expired: 'Session expired. Reload the page to keep watching.',
    denied: 'This video isn’t available to you any more.',
    login: 'Log in again to keep watching.',
    reload: 'Reload',
  };

  it('defaults to on demand and unsigned', () => {
    expect(DEFAULTS.live).toBe(false);
    expect(DEFAULTS.signed).toBeNull();
    expect(parseConfig('{}')).toMatchObject({ live: false, signed: null });
  });
  it('reads live only as a boolean', () => {
    expect(parseConfig('{"live":true}').live).toBe(true);
    expect(parseConfig('{"live":"yes"}').live).toBe(false);
    expect(parseConfig('{"live":1}').live).toBe(false);
  });
  it('reads the server shape, the tokens joined with their exp and ttl', () => {
    expect(parse(signed).signed).toEqual({
      provider: 'mux',
      playbackId: 'SiHX00abc',
      tokens: { video: jwt(1), thumbnail: jwt(2), storyboard: jwt(3), exp: 1_800_014_400, ttl: 14_400 },
      endpoint: '/wp-json/cueflag/v1/token/',
      ref,
      nonce: 'abc123def4',
      i18n: signed.i18n,
    });
  });
  it('takes a live player\'s empty storyboard', () => {
    expect(parse({ ...signed, tokens: { ...signed.tokens, storyboard: '' } }).signed?.tokens.storyboard).toBe('');
  });
  it('without a reference (it couldn\'t be sealed) or a nonce (a visitor) still plays, with nothing to refresh with', () => {
    const { endpoint: _e, ref: _r, nonce: _n, ...embedded } = signed;
    expect(parse(embedded).signed).toMatchObject({ endpoint: '', ref: '', nonce: '' });
    expect(parse({ ...signed, nonce: undefined }).signed?.nonce).toBe('');
    expect(parse({ ...signed, nonce: 42 }).signed?.nonce).toBe('');
  });
  it.each([
    ['another origin', 'https://evil.example/wp-json/cueflag/v1/token/'],
    ['a protocol-relative URL', '//evil.example/token/'],
    ['a backslash', '/\\evil.example/token/'],
    ['a tab', '/\t/evil.example/token/'],
    ['a relative path', 'wp-json/cueflag/v1/token/'],
    ['a number', 5],
  ])('drops an endpoint that is %s, and the reference with it', (_name, endpoint) => {
    expect(parse({ ...signed, endpoint }).signed).toMatchObject({ endpoint: '', ref: '' });
  });
  it.each([
    ['too short', 'A'.repeat(39)],
    ['too long', 'A'.repeat(2049)],
    ['not base64url', `${'A'.repeat(40)}+/`],
    ['padded', `${'A'.repeat(40)}=`],
    ['with a slash', `${'A'.repeat(20)}/${'A'.repeat(20)}`],
    ['a number', 12345],
  ])('drops a reference that is %s, and the endpoint with it', (_name, bad) => {
    expect(parse({ ...signed, ref: bad }).signed).toMatchObject({ endpoint: '', ref: '' });
  });
  it('keeps a reference of the longest length a sealed one can have', () => {
    expect(parse({ ...signed, ref: 'A'.repeat(2048) }).signed?.ref).toHaveLength(2048);
  });
  it('falls back to English for missing or empty strings', () => {
    expect(parse({ ...signed, i18n: undefined }).signed?.i18n).toEqual(english);
    expect(parse({ ...signed, i18n: { expired: '', denied: 3, login: '  ', reload: 'Neu laden' } }).signed?.i18n).toEqual({ ...english, reload: 'Neu laden' });
    expect(parse({ ...signed, i18n: 'x' }).signed?.i18n).toEqual(english);
  });
  it.each([
    ['not an object', 'signed'],
    ['an array', [signed]],
    ['null', null],
    ['without a playback ID', { ...signed, playbackId: undefined }],
    ['with a playback ID that isn\'t one', { ...signed, playbackId: 'abc/../x' }],
    ['with a playback ID too long', { ...signed, playbackId: 'a'.repeat(129) }],
    ['with an empty playback ID', { ...signed, playbackId: '' }],
    ['without tokens', { ...signed, tokens: undefined }],
    ['with tokens as a string', { ...signed, tokens: jwt(1) }],
    ['with tokens as an array', { ...signed, tokens: [jwt(1), jwt(2), jwt(3)] }],
    ['with a video token that isn\'t a JWT', { ...signed, tokens: { ...signed.tokens, video: 'abc' } }],
    ['with no thumbnail token', { ...signed, tokens: { ...signed.tokens, thumbnail: '' } }],
    ['with an exp in the tokens only', { ...signed, exp: undefined, tokens: { ...signed.tokens, exp: signed.exp } }],
    ['with a string ttl', { ...signed, ttl: '14400' }],
  ])('is null when signed is %s: no source, never an unsigned URL', (_name, s) => {
    expect(parse(s).signed).toBeNull();
  });
  describe('a private Bunny video', () => {
    const uuid = 'eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';
    const token = `bcdn_token=HS256-${'a'.repeat(43)}&token_path=%2F${uuid}%2F&expires=1800014400`;
    const bunny = { ...signed, provider: 'bunny', playbackId: `vz-1/${uuid}`, tokens: { video: token, thumbnail: '', storyboard: '' } };
    it('parses, with its one token', () => {
      expect(parse(bunny).signed).toMatchObject({ provider: 'bunny', playbackId: `vz-1/${uuid}`, tokens: { video: token, exp: 1_800_014_400 }, ref });
    });
    it.each([
      ['another video\'s token', { ...bunny, playbackId: `vz-1/${uuid.replace('eb1c', 'eb1d')}` }],
      ['a bare video ID', { ...bunny, playbackId: uuid }],
      ['Mux tokens', { ...bunny, tokens: signed.tokens }],
      ['no provider', { ...bunny, provider: undefined }],
      ['an unknown provider', { ...bunny, provider: 'vimeo' }],
      ['an exp that isn\'t the token\'s', { ...bunny, exp: 1_800_014_401 }],
      ['a zone with a path in it', { ...bunny, playbackId: `evil.example/x/${uuid}` }],
    ])('is null with %s', (_name, s) => expect(parse(s).signed).toBeNull());
  });
  it('lets nothing but the parsed fields through', () => {
    const c = parse({ ...signed, src: 'https://stream.mux.com/SiHX00abc.m3u8', tokens: { ...signed.tokens, extra: 'x' } });
    expect(Object.keys(c.signed ?? {}).sort()).toEqual(['endpoint', 'i18n', 'nonce', 'playbackId', 'provider', 'ref', 'tokens']);
    expect(Object.keys(c.signed?.tokens ?? {}).sort()).toEqual(['exp', 'storyboard', 'thumbnail', 'ttl', 'video']);
  });
});

describe('parseConfig: progress and resume (Phase 2)', () => {
  const REF = 'A'.repeat(60);
  const progress = {
    endpoint: '/wp-json/cueflag/v1/progress/', ref: REF, nonce: 'n0nce',
    account: '0123456789abcdef', site: 'a1b2c3d4',
    i18n: { resumed: 'Weiter bei %s', startOver: 'Neu starten' },
  };
  const parse = (p: unknown) => parseConfig(JSON.stringify({ progress: p })).progress;
  const english = { resumed: 'Resumed at %s', startOver: 'Start over' };

  it('is absent by default (resume off, or live)', () => {
    expect(DEFAULTS.progress).toBeNull();
    expect(parseConfig('{}').progress).toBeNull();
    expect(parse(null)).toBeNull();
    expect(parse('x')).toBeNull();
    expect(parse([])).toBeNull();
  });

  it('reads a member’s config: endpoint, reference, nonce, account, site and the strings', () => {
    expect(parse(progress)).toEqual(progress);
  });

  it('reads the local-only configs of a visitor and of a member without a reference', () => {
    expect(parse({ account: '', site: 'a1b2c3d4' })).toEqual({ account: '', site: 'a1b2c3d4', endpoint: '', ref: '', nonce: '', i18n: english });
    expect(parse({ account: '0123456789abcdef', site: 'a1b2c3d4' })).toMatchObject({ account: '0123456789abcdef', endpoint: '', ref: '' });
  });

  it('a visitor never gets server sync, even from a config that claims it', () => {
    expect(parse({ ...progress, account: '' })).toMatchObject({ account: '', endpoint: '', ref: '', nonce: '' });
  });

  it('needs a site of 8 hex digits and an account of 16 or none: otherwise no progress at all', () => {
    for (const site of ['', 'a1b2c3d', 'a1b2c3d4e', 'A1B2C3D4', 'a1b2c3dz', 4, null]) expect(parse({ ...progress, site })).toBeNull();
    for (const account of ['0123456789abcde', '0123456789abcdeff', '0123456789ABCDEF', 'user-7859', 7859, null]) expect(parse({ ...progress, account })).toBeNull();
    expect(parse({ site: 'a1b2c3d4' })).toBeNull();
  });

  it('drops the server half for an endpoint off this host or a reference that isn’t one', () => {
    for (const endpoint of ['https://evil.example/', '//evil.example/', 'wp-json/x/', '', 7]) {
      expect(parse({ ...progress, endpoint })).toMatchObject({ endpoint: '', ref: '', nonce: '' });
    }
    for (const ref of ['', 'short', 'has space ' + REF, 'A'.repeat(2049), 5]) {
      expect(parse({ ...progress, ref })).toMatchObject({ endpoint: '', ref: '', nonce: '' });
    }
  });

  it('a nonce that isn’t a string is empty', () => {
    expect(parse({ ...progress, nonce: 7 })?.nonce).toBe('');
  });

  it('takes the positional %1$s as the time too', () => {
    expect(parse({ ...progress, i18n: { resumed: 'Bei %1$s', startOver: 'Neu' } })?.i18n.resumed).toBe('Bei %1$s');
  });

  it('falls back to English for missing, empty or unusable strings, and needs %s in the resumed text', () => {
    expect(parse({ ...progress, i18n: undefined })?.i18n).toEqual(english);
    expect(parse({ ...progress, i18n: 'x' })?.i18n).toEqual(english);
    expect(parse({ ...progress, i18n: { resumed: 'Weiter', startOver: '  ' } })?.i18n).toEqual(english);
    expect(parse({ ...progress, i18n: { resumed: 'Weiter bei %s', startOver: 3 } })?.i18n).toEqual({ resumed: 'Weiter bei %s', startOver: 'Start over' });
  });

  it('resume: false (tracked only for an integration, Task 6) is kept; anything else means resume is on', () => {
    expect(parse({ ...progress, resume: false })).toEqual({ ...progress, resume: false });
    expect(parse({ account: '', site: 'a1b2c3d4', resume: false })?.resume).toBe(false);
    for (const resume of [true, 0, 'off', null, undefined]) expect(parse({ ...progress, resume })).not.toHaveProperty('resume');
  });
});

describe('parseConfig: sticky (Phase 2)', () => {
  it('is off unless the config has it', () => {
    expect(DEFAULTS.sticky).toBeNull();
    expect(parseConfig('{}').sticky).toBeNull();
    expect(parseConfig('{"sticky":true}').sticky).toBeNull();
    expect(parseConfig('{"sticky":[]}').sticky).toBeNull();
  });
  it('reads the title bar strings, with English fallbacks', () => {
    expect(parseConfig('{"sticky":{"i18n":{"back":"Zurück","close":"Schließen"}}}').sticky).toEqual({ i18n: { back: 'Zurück', close: 'Schließen' } });
    expect(parseConfig('{"sticky":{}}').sticky).toEqual({ i18n: { back: 'Back to video', close: 'Close mini player' } });
    expect(parseConfig('{"sticky":{"i18n":{"back":" ","close":3}}}').sticky).toEqual({ i18n: { back: 'Back to video', close: 'Close mini player' } });
  });
});

describe('parseConfig: muxDataConsent (Task 12)', () => {
  it('defaults to false', () => {
    expect(DEFAULTS.muxDataConsent).toBe(false);
    expect(parseConfig('{}').muxDataConsent).toBe(false);
  });
  it('is true only for a real true', () => {
    expect(parseConfig('{"muxDataConsent":true}').muxDataConsent).toBe(true);
    for (const v of ['"on"', '1', 'null', '[]']) expect(parseConfig(`{"muxDataConsent":${v}}`).muxDataConsent).toBe(false);
  });
});

it('autoplay and loop are on only for a literal true', () => {
  expect(parseConfig('{}')).toMatchObject({ autoplay: false, loop: false });
  expect(parseConfig('{"autoplay":true,"loop":true}')).toMatchObject({ autoplay: true, loop: true });
  expect(parseConfig('{"autoplay":"on","loop":1}')).toMatchObject({ autoplay: false, loop: false });
});

describe('parseConfig: captionsTrack (videos that are not on Mux)', () => {
  const ref = 'A'.repeat(39) + '-_x';
  const track = { endpoint: '/wp-json/cueflag/v1/cues/', ref, nonce: 'abc', label: 'Untertitel', own: true };
  const parse = (captionsTrack: unknown) => parseConfig(JSON.stringify({ captionsTrack })).captionsTrack;
  it('is null by default, and read whole', () => {
    expect(DEFAULTS.captionsTrack).toBeNull();
    expect(parse(track)).toEqual(track);
    expect(parse({ endpoint: track.endpoint, ref })).toEqual({ endpoint: track.endpoint, ref, nonce: '', label: 'Captions', own: false });
  });
  it('is null for another host, or without a reference', () => {
    for (const bad of [null, 'x', [], {}, { ...track, endpoint: 'https://evil.test/' }, { ...track, endpoint: '//evil.test/' }, { ...track, ref: 'x/../y' }, { ...track, ref: 7 }]) expect(parse(bad)).toBeNull();
  });
});
