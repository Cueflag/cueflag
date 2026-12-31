import { runInNewContext } from 'node:vm';
import { describe, expect, it } from 'vitest';
import blockJson from '../../cueflag/blocks/player/block.json';
import editorSource from '../../cueflag/blocks/player/editor.js?raw';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';

/* The block's side panel: which controls show (a control that can't do anything is hidden), and what "Site default" says. */

type Shown = Record<string, boolean>;
type I18n = { __(t: string): string; sprintf(f: string, v: string): string };
const window: { cueflagBlockHelpers?: {
  shownControls(a: object, site: object | null | undefined, lesson: boolean, last: string, elsewhere?: boolean | string): Shown;
  siteDefaultLabel(value: unknown, names: Record<string, string> | undefined, i18n: I18n): string;
} } = {};
runInNewContext(helpersSource, { window }, { filename: 'helpers.js' });
const { shownControls, siteDefaultLabel } = window.cueflagBlockHelpers!;

const SITE = { mux_data: true, mux_data_cookies: false, mux_data_consent: false, fc_require_end: true, fc_completion: 'playhead', fc_threshold: 70 };
const TIMELINE = ['transcript', 'chapters', 'transcriptBelow', 'transcriptLoad', 'search', 'captionsFile', 'loop', 'backToStart', 'resume'];
const LESSON = ['completion', 'completionMode', 'completionThreshold'];
const MUX = ['muxData', 'signed'];
const ALWAYS = ['autoplay', 'captions', 'mode', 'sticky']; // but for YouTube and Vimeo
const names = (shown: Shown) => Object.keys(shown).filter((n) => shown[n] && !ALWAYS.includes(n)).sort();
const show = (a: object = {}, site: object | null = SITE, lesson = false, last = '') => names(shownControls(a, site, lesson, last));

describe('shownControls', () => {
  it('on demand, outside a lesson: the timeline settings and consent, no lesson completion, no cookies the site does not allow', () => {
    expect(show()).toEqual([...TIMELINE, ...MUX, 'muxDataConsent'].sort());
  });

  it('live: nothing that needs a timeline, however the mode is spelled', () => {
    for (const mode of ['live', ' LIVE ']) expect(show({ mode })).toEqual([...MUX, 'muxDataConsent'].sort());
    expect(show({ mode: 'other' })).toEqual(show());
  });

  it('a saved value always shows, whatever hides its control', () => {
    const saved = { mode: 'live', chapters: '0:00 Intro', transcript: '12', loop: 'on', resume: 'off', completion: 'off', completionThreshold: '80', muxDataCookies: 'off' };
    expect(show(saved)).toEqual(['chapters', 'transcript', 'loop', 'resume', 'completion', 'completionThreshold', 'muxDataCookies', 'muxDataConsent', ...MUX].sort());
    for (const name of [...TIMELINE, ...LESSON]) expect(shownControls({ mode: 'live', [name]: 'x' }, SITE, false, '')[name], name).toBe(true);
    expect(shownControls({ mode: 'live', chapters: ' \n' }, SITE, false, '').chapters).toBe(false); // blank is empty
  });

  it('the control just changed stays while its value is cleared, and goes with the next change', () => {
    expect(shownControls({ mode: 'live', chapters: '' }, SITE, false, 'chapters').chapters).toBe(true);
    expect(shownControls({ mode: 'live', chapters: '' }, SITE, false, 'mode').chapters).toBe(false);
  });

  it('in a lesson: completion, and the threshold only when seconds are the measure in effect', () => {
    const lesson = (a: object, site: object = SITE) => show(a, site, true).filter((n) => LESSON.includes(n));
    expect(lesson({})).toEqual(['completion', 'completionMode']);
    expect(lesson({ completionMode: 'seconds' })).toEqual([...LESSON]);
    expect(lesson({ completionMode: 'bogus' }, { ...SITE, fc_completion: 'seconds' })).toEqual([...LESSON]);
    expect(lesson({ completionMode: 'playhead' }, { ...SITE, fc_completion: 'seconds' })).toEqual(['completion', 'completionMode']);
    expect(lesson({ mode: 'live' })).toEqual([]);
  });

  it('in a lesson: no measure for a video that does not count', () => {
    const lesson = (a: object, site: object = SITE) => show(a, site, true).filter((n) => LESSON.includes(n));
    for (const completion of ['off', 'NO', '0', 'false']) expect(lesson({ completion })).toEqual(['completion']);
    expect(lesson({}, { ...SITE, fc_require_end: false })).toEqual(['completion']);
    expect(lesson({ completion: 'on' }, { ...SITE, fc_require_end: false })).toEqual(['completion', 'completionMode']);
    expect(lesson({ completion: 'maybe' })).toEqual(['completion', 'completionMode']); // not an on/off word: the site's
  });

  it('analytics: cookies only when the site allows them, consent only when the site does not already wait', () => {
    expect(shownControls({}, { ...SITE, mux_data_cookies: true }, false, '').muxDataCookies).toBe(true);
    expect(shownControls({}, { ...SITE, mux_data_consent: true }, false, '').muxDataConsent).toBe(false);
    expect(shownControls({ muxDataConsent: 'on' }, { ...SITE, mux_data_consent: true }, false, '').muxDataConsent).toBe(true);
  });

  it('a video that is not on Mux: no signing and no Mux Data, but what is saved still shows', () => {
    const elsewhere = (a: object = {}) => names(shownControls(a, { ...SITE, mux_data_cookies: true }, false, '', true));
    expect(elsewhere()).toEqual([...TIMELINE].sort());
    expect(elsewhere({ signed: 'on', muxData: 'off', muxDataCookies: 'off', muxDataConsent: 'on' })).toEqual([...TIMELINE, ...MUX, 'muxDataCookies', 'muxDataConsent'].sort());
  });

  it('YouTube and Vimeo: only what their players leave to Cueflag', () => {
    const at = (kind: boolean | string, a: object = {}) => { const s = shownControls(a, { ...SITE, fc_completion: 'seconds' }, true, '', kind); return Object.keys(s).filter((n) => s[n]).sort(); };
    const all = [...ALWAYS, ...TIMELINE, ...LESSON];
    const less = (...gone: string[]) => all.filter((n) => !gone.includes(n)).sort();
    expect(at(true)).toEqual(less());
    expect(at('vimeo')).toEqual(less('autoplay', 'mode'));
    expect(at('vimeo-framed')).toEqual(less('autoplay', 'mode', 'sticky', 'captions', 'captionsFile', 'search', 'backToStart'));
    expect(at('youtube')).toEqual(less('autoplay', 'mode', 'sticky', 'captions', 'captionsFile', 'search', 'backToStart', ...LESSON));
    expect(at('youtube', { autoplay: 'on', search: 'on' })).toEqual(expect.arrayContaining(['autoplay', 'search']));
  });

  it('hides nothing on account of a site setting it does not know', () => {
    for (const site of [null, {}]) {
      expect(show({}, site, true)).toEqual([...TIMELINE, ...LESSON, ...MUX, 'muxDataConsent', 'muxDataCookies'].sort());
    }
  });
});

describe('siteDefaultLabel', () => {
  const i18n: I18n = { __: (t) => t, sprintf: (f, v) => f.replace('%s', v) };
  const LOADS = { open: 'When opened', eager: 'With the page' };
  it('says what the site default is', () => {
    expect(siteDefaultLabel(true, undefined, i18n)).toBe('Site default (On)');
    expect(siteDefaultLabel(false, undefined, i18n)).toBe('Site default (Off)');
    expect(siteDefaultLabel('open', LOADS, i18n)).toBe('Site default (When opened)');
  });
  it('is plain when that is not known', () => {
    expect(siteDefaultLabel(undefined, undefined, i18n)).toBe('Site default');
    expect(siteDefaultLabel('later', LOADS, i18n)).toBe('Site default');
  });
});

describe('editor.js', () => {
  it('has the approved panels, in order, and puts the rest in WordPress\'s Advanced panel', () => {
    const at = (text: string) => { const i = editorSource.indexOf(text); expect(i, text).toBeGreaterThan(-1); return i; };
    const inspector = editorSource.slice(at("fieldsFirst && fieldsPanel,"), at("{ group: 'advanced' }"));
    const order = ["title: __( 'Video', 'cueflag' )", 'transcriptPanel,', 'el( CaptionsPanel,', 'lessonPanel,', "title: __( 'Playback', 'cueflag' )", '! fieldsFirst && fieldsPanel'].map((t) => inspector.indexOf(t));
    expect(order.every((i) => i > -1)).toBe(true);
    expect([...order].sort((x, y) => x - y)).toEqual(order);
    const advanced = editorSource.slice(at("{ group: 'advanced' }"), at('browsing && el( LibraryBrowser'));
    for (const name of ['playerId', 'mode', 'signed', 'muxData', 'muxDataCookies', 'muxDataConsent']) expect(advanced).toContain(`set( { ${name}: `);
    for (const gone of ['Behavior', 'Analytics', 'Transcript and search']) expect(editorSource).not.toContain(`__( '${gone}', 'cueflag' )`);
  });

  it('offers a control for every attribute', () => {
    for (const name of Object.keys(blockJson.attributes)) expect(editorSource, name).toMatch(new RegExp(`set\\( \\{ ${name}: `));
  });

  it('asks only for what shownControls() decides', () => {
    const used = new Set([...editorSource.matchAll(/\bvisible\.(\w+)/g)].map((m) => m[1]));
    expect([...used].sort()).toEqual(Object.keys(shownControls({}, SITE, false, '')).sort());
  });
});

it('editor.js treats a player as off Mux only when no custom field can give it a Mux video', () => {
  expect(editorSource).toContain('const neverMux = !! elsewhere && ! ( canFields && a.fields && a.fields.playbackId );');
  expect(editorSource).toContain('helpers.shownControls( a, site, inLesson, last, neverMux && ( embed || true ) )');
});
