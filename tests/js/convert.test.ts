import { runInNewContext } from 'node:vm';
import { describe, expect, it } from 'vitest';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';

/* Another player's block, a shortcode or a pasted link as a Cueflag block (helpers.js; editor.js registers them). */

const window: { cueflagBlockHelpers?: Record<string, any>; location: { origin: string } } = { location: { origin: 'https://site.test' } };
runInNewContext(helpersSource, { window, URL, Intl, Date, File, Blob }, { filename: 'helpers.js' });
const h = window.cueflagBlockHelpers!;
const plain = <T,>(v: T): T => JSON.parse(JSON.stringify(v ?? null));
const MUX = 'https://stream.mux.com/edHv7ja5UaqIiHM7Oi815.m3u8';
const ID = 'edHv7ja5UaqIiHM7Oi815';
const BUNNY = 'https://vz-5d4c3b2a-104.b-cdn.net/3f2b1c4d-0cda-46be-b47d-1118ad7c2ffe/playlist.m3u8';

describe('which videos can be converted', () => {
  it('takes Mux, files, streams, Bunny, YouTube and Vimeo', () => {
    expect(h.convertibleVideo(MUX, '')).toBe(ID);
    for (const url of [BUNNY, 'https://example.com/a.mp4', 'https://example.com/live/a.m3u8', 'https://www.youtube.com/watch?v=RYlCVwxoL_g&feature=shared', 'https://vimeo.com/76979871']) expect(h.convertibleVideo(url, '')).toBe(url);
  });
  it('leaves clips, tokens, moments, playlists and nothing at all', () => {
    for (const url of [`${MUX}?asset_start_time=2641&asset_end_time=3214`, `${MUX}?token=abc`, 'https://youtu.be/RYlCVwxoL_g?t=42', 'https://www.youtube.com/watch?v=RYlCVwxoL_g&list=PL123', 'https://www.youtube.com/embed/RYlCVwxoL_g?start=9', 'https://vimeo.com/123#t=30s', 'https://www.youtube.com/@channel', '', undefined, null]) {
      expect(h.convertibleVideo(url, ''), String(url)).toBe('');
    }
  });
});

describe('a Presto Player block', () => {
  const block = {
    id: 32, src: MUX, preset: 6, poster: ' https://example.com/p.webp ', align: 'wide',
    chapters: [{ time: '0:32', title: 'Free u0026 Discount Days' }, { time: '1:33', title: '- I <3 it &amp; you' }, null],
    tracks: [{ src: 'https://example.com/c.vtt', label: 'English', srcLang: 'en' }],
  };
  it('keeps the video, poster, chapters and captions', () => {
    expect(plain(h.fromPresto(block, ''))).toEqual({
      align: 'wide', playbackId: ID, poster: 'https://example.com/p.webp', captionsFile: 'https://example.com/c.vtt',
      chapters: '0:32 Free & Discount Days\n1:33 - - I &lt;3 it &amp; you',
    });
    expect(plain(h.fromPresto({ src: BUNNY, tracks: [], chapters: [], poster: 'XXXX' }, ''))).toEqual({ playbackId: BUNNY });
  });
  it('is left alone when its overlays would be lost, or it can\'t play here', () => {
    expect(h.fromPresto({ ...block, overlays: [{ text: 'Click' }] }, '')).toBeNull();
    expect(h.fromPresto({ ...block, overlays: [] }, '')).not.toBeNull();
    expect(h.fromPresto({ ...block, visibility: 'private' }, '')).toBeNull();
    expect(h.fromPresto({ ...block, tracks: [block.tracks[0], block.tracks[0]] }, '')).toBeNull();
    expect(h.fromPresto({ ...block, mutedPreview: { enabled: true } }, '').autoplay).toBe('on');
    expect(h.fromPresto({ src: 'https://youtu.be/abc' }, '')).toBeNull();
    expect(h.fromPresto({}, '')).toBeNull();
  });
  it('for YouTube or Vimeo keeps the same, and is left alone when it plays by itself or has captions of its own', () => {
    const youtube = { ...block, src: 'https://www.youtube.com/watch?v=RYlCVwxoL_g', tracks: [] };
    expect(plain(h.fromPresto(youtube, ''))).toEqual({
      align: 'wide', playbackId: youtube.src, poster: 'https://example.com/p.webp', chapters: '0:32 Free & Discount Days\n1:33 - - I &lt;3 it &amp; you',
    });
    expect(h.fromPresto({ ...youtube, tracks: block.tracks }, '')).toBeNull();
    expect(h.fromPresto({ ...youtube, mutedPreview: { enabled: true } }, '')).toBeNull();
    expect(h.fromPresto({ ...youtube, mutedPreview: { enabled: false } }, '')).not.toBeNull();
  });
  it('is found inside a media hub item, when there is exactly one', () => {
    const inside = (...innerBlocks: unknown[]) => [{ name: 'presto-player/reusable-edit', attributes: {}, innerBlocks }];
    const video = { name: 'presto-player/self-hosted', attributes: { src: MUX }, innerBlocks: [] };
    expect(plain(h.fromPrestoItem(inside(video), ''))).toEqual({ playbackId: ID });
    expect(h.fromPrestoItem(inside(video, video), '')).toBeNull();
    expect(h.fromPrestoItem(inside({ name: 'presto-player/youtube', attributes: { src: MUX }, innerBlocks: [] }), '')).not.toBeNull();
    expect(h.fromPrestoItem(inside({ name: 'presto-player/audio', attributes: { src: MUX }, innerBlocks: [] }), '')).toBeNull();
    expect(h.fromPrestoItem([], '')).toBeNull();
  });
});

describe('WordPress\'s Video block', () => {
  it('keeps what a player has, and hands back the caption', () => {
    expect(plain(h.fromCoreVideo({ src: 'https://example.com/a.mp4', autoplay: true, muted: true, loop: true, caption: 'By <em>me</em>', anchor: 'talk', poster: '/p.jpg', tracks: [{ kind: 'subtitles', src: 'https://example.com/c.vtt' }] }, ''))).toEqual({
      attributes: { playerId: 'talk', poster: 'https://site.test/p.jpg', playbackId: 'https://example.com/a.mp4', captionsFile: 'https://example.com/c.vtt', autoplay: 'on', loop: 'on' }, caption: 'By <em>me</em>',
    });
    expect(plain(h.fromCoreVideo({ src: 'https://example.com/a.mp4', autoplay: true }, '')).attributes).toEqual({ playbackId: 'https://example.com/a.mp4' }); // with sound: Cueflag never does
    const two = [{ kind: 'subtitles', src: 'https://example.com/en.vtt' }, { kind: 'subtitles', src: 'https://example.com/fr.vtt' }];
    expect(h.fromCoreVideo({ src: 'https://example.com/a.mp4', tracks: two }, '')).toBeNull(); // a player keeps one
    expect(h.fromCoreVideo({ src: 'https://example.com/a.mp4', tracks: [{ kind: 'chapters', src: 'https://example.com/x.vtt' }] }, '')).toBeNull();
    const one = (src: string) => h.fromCoreVideo({ src: 'https://example.com/a.mp4', tracks: [{ kind: 'subtitles', src }] }, '');
    expect(one('/c.vtt').attributes.captionsFile).toBe('https://site.test/c.vtt');
    expect([one('/c.srt'), one('http://site.test/up/c.srt')]).toEqual([null, null]); // the server takes this site's own as .vtt only
    expect(one('https://example.com/c.srt').attributes.captionsFile).toBe('https://example.com/c.srt');
    expect(h.fromCoreVideo({ src: 'https://example.com/a.mp4', anchor: 'My_Talk' }, '')).toBeNull(); // links to it would break
    expect(h.fromCoreVideo({ src: 'blob:https://example.com/1' }, '')).toBeNull();
  });
});

describe('WordPress\'s YouTube and Vimeo embeds', () => {
  it('keep their place and hand back the caption', () => {
    expect(plain(h.fromCoreEmbed({ url: 'https://youtu.be/RYlCVwxoL_g', type: 'video', providerNameSlug: 'youtube', responsive: true, align: 'wide', className: 'mine wp-embed-aspect-16-9 wp-has-aspect-ratio', caption: 'By <em>me</em>', anchor: 'talk' }))).toEqual({
      attributes: { align: 'wide', className: 'mine', playerId: 'talk', playbackId: 'https://youtu.be/RYlCVwxoL_g' }, caption: 'By <em>me</em>',
    });
    expect(plain(h.fromCoreEmbed({ url: 'https://vimeo.com/76979871', className: 'wp-embed-aspect-4-3 wp-has-aspect-ratio' }))).toEqual({ attributes: { playbackId: 'https://vimeo.com/76979871' }, caption: '' });
  });
  it('are left alone when they are something else', () => {
    for (const a of [undefined, {}, { url: 'https://x.com/a/status/1' }, { url: 'https://example.com/a.mp4' }, { url: 'https://youtu.be/RYlCVwxoL_g?t=4' }, { url: 'https://youtu.be/RYlCVwxoL_g', anchor: 'My_Talk' }]) expect(h.fromCoreEmbed(a)).toBeNull();
  });
});

describe('a YouTube or Vimeo video in the editor', () => {
  const i18n = { __: (t: string) => t };
  const youtube = h.videoSource('https://youtu.be/RYlCVwxoL_g', '');
  const vimeo = h.videoSource('https://player.vimeo.com/video/76979871?h=0a1b2c3d4e', '');
  it('is asked about by its page, and only it', () => {
    expect([youtube, vimeo, h.videoSource('https://example.com/a.mp4', ''), null].map(h.embedLink)).toEqual(['https://www.youtube.com/watch?v=RYlCVwxoL_g', 'https://vimeo.com/76979871/0a1b2c3d4e', '', '']);
  });
  it('says whose controls it has', () => {
    const plan = (account_type?: unknown) => h.embedKind(vimeo, h.embedDetails(vimeo, { title: ' T ', account_type }));
    expect(['pro', 'enterprise', 'Basic', 'free', '', undefined].map(plan)).toEqual(['vimeo', 'vimeo', 'vimeo-framed', 'vimeo-framed', 'vimeo-framed', 'vimeo-framed']);
    expect([h.embedKind(vimeo, null), h.embedKind(youtube, null), h.embedKind(null, null)]).toEqual(['vimeo', 'youtube', '']);
    expect(plain(h.embedDetails(youtube, { title: ' T ', thumbnail_url: 'https://evil.example/x.jpg', account_type: 'pro' }))).toEqual({ title: 'T', thumbnail: '', controls: false });
    expect(plain(h.embedDetails(vimeo, null))).toEqual({ title: '', thumbnail: '', controls: false });
    expect(h.embedNote('vimeo', i18n)).toBe('');
    expect(h.embedNote('youtube', i18n)).toContain('YouTube');
  });
});

describe('a Shortcode block', () => {
  it('becomes the same Cueflag player', () => {
    expect(plain(h.fromCueflagShortcode(`\n[cueflag playback_id="${ID}" title='A "b"' captions="yes" resume=no id="intro" poster_field="post:featured_image"]\n[cueflag_chapter time="0:00" title="Start"]\n[cueflag_chapter time="1:30" title="Next"]\n[/cueflag]\n`))).toEqual({
      playbackId: ID, title: 'A "b"', captions: 'on', resume: 'off', playerId: 'intro', chapters: '0:00 Start\n1:30 Next', fields: { poster: 'post:featured_image' },
    });
    expect(plain(h.fromCueflagShortcode(`[cueflag playback_id="${ID}" signed captions="/c.vtt" captions_default="off" /]`))).toEqual({ playbackId: ID, signed: 'on', captionsFile: '/c.vtt', captions: 'off' });
    expect(plain(h.fromCueflagShortcode('[cueflag playback_id_field="video"]'))).toEqual({ fields: { playbackId: 'video' } });
  });
  it('is left alone when a block couldn\'t say the same', () => {
    expect(plain(h.fromCueflagShortcode(`[cueflag playback_id="${ID}"][cueflag_chapter time="0:00" title="Q&amp;A"][/cueflag]`)).chapters).toBe('0:00 Q&amp;A'); // decoded once either way
    for (const text of [`[cueflag playback_id="${ID}"][cueflag_chapter time=“1:00” title=“Intro”][/cueflag]`, '', 'hello', '[cueflag]', '[cueflag title="x"]', `[cueflag playback_id="${ID}" transcript_collapsed="no"]`, `[cueflag playback_id="${ID}"] and more[/cueflag]`,
      `[cueflag playback_id="${ID}"] [cueflag playback_id="${ID}"]`, `[wlm_private "x"][cueflag playback_id="${ID}"][/wlm_private]`, `[cueflag playback_id=“${ID}” x"]`, `[cueflag_time time="1:00"]x[/cueflag_time]`,
      `[cueflag playback_id="${ID}" search="maybe"]`, `[cueflag playback_id="${ID}" /] text`]) {
      expect(h.fromCueflagShortcode(text), text).toBeNull();
    }
  });
  it('reads a Presto one with an address', () => {
    expect(plain(h.fromPrestoShortcode(`[presto_player src="${MUX}" preset="6" poster="XXXX"]\n\t\t[presto_player_chapter time="0:00" title="About"]\n[presto_player_chapter time="0:20" title="Lists"]\n[/presto_player]`, ''))).toEqual({ playbackId: ID, chapters: '0:00 About\n0:20 Lists' });
    expect(plain(h.fromPrestoShortcode(`[presto_player src="${MUX}" preset="6" Xposter_path="YYYY" subtitle_path="https://example.com/a.srt"]`, ''))).toEqual({ playbackId: ID, captionsFile: 'https://example.com/a.srt' });
    for (const text of ['[presto_player id=12]', '[presto_player src="https://www.youtube.com/watch?v=RYlCVwxoL_g&t=9" preset="6"]\n[/presto_player]', `[presto_player src="${MUX}"][/presto_player]\n[jjtranscript]x[/jjtranscript]`, `[presto_playlist src="${MUX}"]`, `[presto_player src="${MUX}" autoplay="true"]`]) {
      expect(h.fromPrestoShortcode(text, ''), text).toBeNull();
    }
  });
});

describe('a pasted link', () => {
  it('is a player when it is a stream, and WordPress\'s when it isn\'t', () => {
    expect(h.pastedVideo(` ${MUX} `, '')).toBe(ID);
    expect(h.pastedVideo(BUNNY, '')).toBe(BUNNY);
    for (const text of [ID, 'https://example.com/a.mp4', `${MUX} is good`, `${MUX}?asset_start_time=3`, 'https://example.com/', '']) expect(h.pastedVideo(text, ''), text).toBe('');
  });
});
