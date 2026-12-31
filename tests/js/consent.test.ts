import { describe, expect, it } from 'vitest';
import { Consent, installConsent, sharedConsent, type ConsentWindow, WP_CONSENT_EVENT, WP_TYPE_EVENT } from '../../src/lib/consent';
import { consentRequired, startAnalytics, wireAnalytics } from '../../src/elements/analytics';
import { FakeDoc, FakeEl } from './fake-dom';

/** A page: Node's own EventTarget as the document, and a window to stub. */
function page(win: ConsentWindow = {}) {
  const doc = new EventTarget();
  const consent = new Consent();
  const uninstall = installConsent(consent, win, doc);
  const dispatch = (type: string, detail: unknown) => doc.dispatchEvent(new CustomEvent(type, { detail }));
  return { doc, consent, win, uninstall, dispatch };
}

describe('consent state', () => {
  it('starts unknown, and allows only players that do not require consent', () => {
    const { consent } = page();
    expect(consent.state).toBe('unknown');
    expect(consent.allows(false)).toBe(true);
    expect(consent.allows(true)).toBe(false);
  });

  it('window.Cueflag.analytics sets it, is idempotent, and keeps other keys', () => {
    const win: ConsentWindow = { Cueflag: { other: 1 } };
    const { consent } = page(win);
    let calls = 0;
    consent.subscribe(() => calls++);
    win.Cueflag!.analytics!(true);
    win.Cueflag!.analytics!(true);
    expect(consent.state).toBe('granted');
    expect(calls).toBe(1);
    expect(consent.allows(true)).toBe(true);
    win.Cueflag!.analytics!(false);
    expect(consent.state).toBe('denied');
    expect(consent.allows(false)).toBe(false);
    expect(win.Cueflag!.other).toBe(1);
  });

  it('creates window.Cueflag when absent', () => {
    const { win } = page();
    expect(typeof win.Cueflag?.analytics).toBe('function');
  });

  it('ignores anything but a boolean from analytics()', () => {
    const { consent, win } = page();
    (win.Cueflag!.analytics as (v: unknown) => void)('true');
    expect(consent.state).toBe('unknown');
  });

  it('the DOM event counts only with a real boolean detail.granted', () => {
    const { consent, dispatch } = page();
    for (const detail of [null, {}, { granted: 'yes' }, { granted: 1 }, 'x']) dispatch('cueflag:analytics-consent', detail);
    expect(consent.state).toBe('unknown');
    dispatch('cueflag:analytics-consent', { granted: true });
    expect(consent.state).toBe('granted');
    dispatch('cueflag:analytics-consent', { granted: false });
    expect(consent.state).toBe('denied');
  });

  it('the last signal wins across sources', () => {
    const { consent, dispatch, win } = page();
    dispatch('cueflag:analytics-consent', { granted: false });
    win.Cueflag!.analytics!(true);
    expect(consent.state).toBe('granted');
    dispatch(WP_CONSENT_EVENT, { statistics: 'deny' });
    expect(consent.state).toBe('denied');
  });

  it('can be unwired', () => {
    const { consent, dispatch, uninstall } = page();
    uninstall();
    dispatch('cueflag:analytics-consent', { granted: true });
    expect(consent.state).toBe('unknown');
  });
});

describe('WP Consent API', () => {
  it('reads statistics at load: true is granted', () => {
    const asked: string[] = [];
    const { consent } = page({ wp_consent_type: 'optin', wp_has_consent: (c) => { asked.push(c); return true; } });
    expect(asked).toEqual(['statistics']);
    expect(consent.state).toBe('granted');
  });

  it('false at load stays unknown, not denied', () => {
    const { consent } = page({ wp_consent_type: 'optin', wp_has_consent: () => false });
    expect(consent.state).toBe('unknown');
    expect(consent.allows(false)).toBe(true);
    expect(consent.allows(true)).toBe(false);
  });

  it('a throwing or odd wp_has_consent leaves it unknown', () => {
    expect(page({ wp_consent_type: 'optin', wp_has_consent: () => { throw new Error('x'); } }).consent.state).toBe('unknown');
    expect(page({ wp_consent_type: 'optin', wp_has_consent: () => 'allow' }).consent.state).toBe('unknown');
  });

  it('a load-time yes with no consent type set means no consent tool yet: stays unknown', () => {
    expect(page({ wp_has_consent: () => true }).consent.state).toBe('unknown');
    expect(page({ wp_consent_type: '', wp_has_consent: () => true }).consent.state).toBe('unknown');
  });

  it('the API\'s fallback type counts as a consent type', () => {
    expect(page({ wp_fallback_consent_type: 'optout', wp_has_consent: () => true }).consent.state).toBe('granted');
    expect(page({ wp_consent_type: 'optin', wp_fallback_consent_type: '', wp_has_consent: () => true }).consent.state).toBe('granted');
  });

  it('re-reads on wp_consent_type_defined, once the type is set', () => {
    const win: ConsentWindow = { wp_has_consent: () => true };
    const { consent, dispatch } = page(win);
    expect(consent.state).toBe('unknown');
    dispatch(WP_TYPE_EVENT, undefined);
    expect(consent.state).toBe('unknown'); // still no type
    win.wp_consent_type = 'optin';
    dispatch(WP_TYPE_EVENT, undefined);
    expect(consent.state).toBe('granted');
  });

  it('a re-read never overrides an explicit signal', () => {
    const win: ConsentWindow = { wp_consent_type: 'optin', wp_has_consent: () => true };
    const { consent, dispatch } = page(win);
    win.Cueflag!.analytics!(false);
    dispatch(WP_TYPE_EVENT, undefined);
    expect(consent.state).toBe('denied');
  });

  it('follows wp_listen_for_consent_change for statistics only', () => {
    const { consent, dispatch } = page({ wp_consent_type: 'optin', wp_has_consent: () => false });
    dispatch(WP_CONSENT_EVENT, { marketing: 'allow' });
    expect(consent.state).toBe('unknown');
    const detail = Object.assign([], { statistics: 'allow' }); // the plugin builds an array with a string key
    dispatch(WP_CONSENT_EVENT, detail);
    expect(consent.state).toBe('granted');
    dispatch(WP_CONSENT_EVENT, { statistics: 'deny' });
    expect(consent.state).toBe('denied');
    dispatch(WP_CONSENT_EVENT, { statistics: 'maybe' });
    expect(consent.state).toBe('denied');
    dispatch(WP_CONSENT_EVENT, null);
    expect(consent.state).toBe('denied');
  });
});

/** A player with the template PHP prints: <div player><div container><template><mux-data/></template></div></div>. */
function playerWith() {
  const doc = new FakeDoc();
  const player = doc.createElement('div');
  const container = doc.createElement('div');
  const template = doc.createElement('template');
  template.content!.append(doc.createElement('mux-data'));
  const media = doc.createElement('video');
  player.append(container);
  container.append(media, template);
  return { player, container, template, media };
}

function analytics(opts: { required?: boolean; consent?: Consent; hasMedia?: boolean } = {}) {
  const p = playerWith();
  const consent = opts.consent ?? new Consent();
  let near: () => void = () => {};
  let disconnected = 0;
  const stop = startAnalytics({
    template: p.template as unknown as Parameters<typeof startAnalytics>[0]['template'],
    player: p.player,
    media: opts.hasMedia === false ? null : p.media,
    required: opts.required ?? false,
    consent,
    observe: (fn) => { near = fn; return () => { disconnected++; }; },
  });
  return { ...p, consent, stop, near: () => near(), disconnected: () => disconnected, count: () => p.player.querySelectorAll('mux-data').length };
}

describe('Mux Data insertion', () => {
  it('has no <mux-data> before activation, only the template content', () => {
    const a = analytics();
    expect(a.count()).toBe(0);
    expect(a.template.content!.children.length).toBe(1);
  });

  it('inserts exactly one, beside the template, when the player comes near, and stops observing', () => {
    const a = analytics();
    a.near();
    a.near();
    expect(a.count()).toBe(1);
    expect(a.container.children[a.container.children.indexOf(a.template) + 1].tag).toBe('mux-data');
    expect(a.template.content!.children.length).toBe(1); // cloned, not moved
    expect(a.disconnected()).toBe(1);
  });

  it('a play activates without nearness, once', () => {
    const a = analytics();
    a.media.dispatch('play');
    a.media.dispatch('play');
    expect(a.count()).toBe(1);
    expect(a.disconnected()).toBe(1);
  });

  it('works without a media element (nearness only)', () => {
    const a = analytics({ hasMedia: false });
    a.near();
    expect(a.count()).toBe(1);
  });

  it('with consent required: nothing until granted, even when near', () => {
    const a = analytics({ required: true });
    a.near();
    expect(a.count()).toBe(0);
    a.consent.set(true);
    expect(a.count()).toBe(1);
  });

  it('granted before activation waits for activation', () => {
    const consent = new Consent();
    consent.set(true);
    const a = analytics({ required: true, consent });
    expect(a.count()).toBe(0);
    a.media.dispatch('play');
    expect(a.count()).toBe(1);
  });

  it('grant, withdraw and regrant: removed, then re-inserted from the template, never two', () => {
    const a = analytics({ required: true });
    a.near();
    a.consent.set(true);
    a.consent.set(true);
    expect(a.count()).toBe(1);
    a.consent.set(false);
    expect(a.count()).toBe(0);
    a.consent.set(true);
    expect(a.count()).toBe(1);
    expect(a.template.content!.children.length).toBe(1);
  });

  it('a withdrawal removes it even where consent is not required, until granted again', () => {
    const a = analytics();
    a.near();
    expect(a.count()).toBe(1);
    a.consent.set(false);
    expect(a.count()).toBe(0);
    a.consent.set(true);
    expect(a.count()).toBe(1);
  });

  it('a withdrawal before activation keeps a not-required player empty when it activates', () => {
    const consent = new Consent();
    consent.set(false);
    const a = analytics({ consent });
    a.near();
    expect(a.count()).toBe(0);
  });

  it('a withdrawal does not un-activate: a later grant inserts without a new nearness', () => {
    const a = analytics({ required: true });
    a.near();
    a.consent.set(true);
    a.consent.set(false);
    a.consent.set(true);
    expect(a.count()).toBe(1);
  });

  it('never makes a second element when one is already in the player', () => {
    const a = analytics();
    a.container.append(new FakeEl('mux-data', new FakeDoc()));
    a.near();
    expect(a.count()).toBe(1);
  });

  it('stop unsubscribes from consent and releases the observer and the play listener', () => {
    const a = analytics({ required: true });
    a.stop();
    expect(a.disconnected()).toBe(1);
    a.consent.set(true);
    a.media.dispatch('play');
    expect(a.count()).toBe(0);
  });

  it('a reconnect (stop, then start again) while a <mux-data> is present and consent is denied removes it at the first sync', () => {
    const consent = new Consent();
    const a = analytics({ required: true, consent });
    a.near();
    consent.set(true);
    expect(a.count()).toBe(1);
    a.stop();
    consent.set(false); // withdrawn while no controller listened
    expect(a.count()).toBe(1);
    startAnalytics({
      template: a.template as unknown as Parameters<typeof startAnalytics>[0]['template'],
      player: a.player, media: a.media, required: true, consent, observe: () => () => {},
    });
    expect(a.count()).toBe(0);
  });

  it('players are independent', () => {
    const consent = new Consent();
    const one = analytics({ required: true, consent });
    const two = analytics({ consent });
    one.near();
    two.near();
    expect(one.count()).toBe(0);
    expect(two.count()).toBe(1);
    consent.set(true);
    expect(one.count()).toBe(1);
    expect(two.count()).toBe(1);
  });
});

describe('window.Cueflag guards and the pre-load hook', () => {
  it('reads a boolean window.Cueflag.analyticsConsent set before load as the first signal', () => {
    expect(page({ Cueflag: { analyticsConsent: true } }).consent.state).toBe('granted');
    expect(page({ Cueflag: { analyticsConsent: false } }).consent.state).toBe('denied');
    for (const v of ['true', 1, null, undefined, {}]) expect(page({ Cueflag: { analyticsConsent: v } }).consent.state).toBe('unknown');
  });

  it('an explicit pre-load signal is not overridden by the WP Consent API at load', () => {
    expect(page({ Cueflag: { analyticsConsent: false }, wp_consent_type: 'optin', wp_has_consent: () => true }).consent.state).toBe('denied');
  });

  it('does not throw when window.Cueflag is a primitive or frozen, and the other signals still work', () => {
    for (const Cueflag of ['x', 3, true, Object.freeze({ analyticsConsent: true })]) {
      const win = { Cueflag } as unknown as ConsentWindow;
      const { consent, dispatch } = page(win);
      dispatch('cueflag:analytics-consent', { granted: true });
      expect(consent.state).toBe('granted');
      dispatch(WP_CONSENT_EVENT, { statistics: 'deny' });
      expect(consent.state).toBe('denied');
    }
  });

  it('a frozen window.Cueflag without the hook leaves no analytics function and the state unknown', () => {
    const win: ConsentWindow = { Cueflag: Object.freeze({}) };
    expect(page(win).consent.state).toBe('unknown');
    expect(win.Cueflag!.analytics).toBeUndefined();
  });
});

describe('one consent state per page', () => {
  const env = () => {
    const doc = new EventTarget();
    const win: ConsentWindow = {};
    const host: Record<symbol, unknown> = {};
    return { doc, win, host };
  };

  it('a second install reuses the first instance, listeners and API', () => {
    const { doc, win, host } = env();
    const first = sharedConsent(host, win, doc);
    const api = win.Cueflag!.analytics;
    const second = sharedConsent(host, win, doc);
    expect(second).toBe(first);
    expect(win.Cueflag!.analytics).toBe(api);
    doc.dispatchEvent(new CustomEvent('cueflag:analytics-consent', { detail: { granted: true } }));
    expect(first.state).toBe('granted');
  });

  it('analytics(false) after a second install still removes from players wired to the first', () => {
    const { doc, win, host } = env();
    const first = sharedConsent(host, win, doc);
    const a = analytics({ consent: first });
    a.near();
    expect(a.count()).toBe(1);
    sharedConsent(host, win, doc); // the FC loader's retry evaluates the module again
    win.Cueflag!.analytics!(false);
    expect(a.count()).toBe(0);
  });

  it('the pre-load hook is read only at the first install', () => {
    const { doc, win, host } = env();
    win.Cueflag = { analyticsConsent: true };
    const state = sharedConsent(host, win, doc);
    win.Cueflag!.analytics!(false);
    win.Cueflag!.analyticsConsent = true;
    sharedConsent(host, win, doc);
    expect(state.state).toBe('denied');
  });
});

describe('consent required', () => {
  const tpl = (value: string | null) => ({ getAttribute: (n: string) => (n === 'data-cueflag-mux-data' ? value : null) });
  it('is required when the config or the template says so', () => {
    expect(consentRequired(false, tpl(''))).toBe(false);
    expect(consentRequired(true, tpl(''))).toBe(true);
    expect(consentRequired(false, tpl('consent'))).toBe(true); // a config that failed to parse must not fail open
    expect(consentRequired(false, tpl(null))).toBe(false);
  });
});

describe('controller wiring', () => {
  function wired(opts: { muxDataConsent?: boolean; templateAttr?: string; noTemplate?: boolean; noWrapper?: boolean; consent?: Consent } = {}) {
    const p = playerWith();
    if (opts.templateAttr) p.template.setAttribute('data-cueflag-mux-data', opts.templateAttr);
    else p.template.setAttribute('data-cueflag-mux-data', '');
    if (opts.noTemplate) p.template.remove();
    const wrapper = new FakeEl('div', new FakeDoc());
    const targets: unknown[] = [];
    let near: () => void = () => {};
    const consent = opts.consent ?? new Consent();
    const stop = wireAnalytics({
      player: p.player as never,
      media: p.media as never,
      wrapper: opts.noWrapper ? null : (wrapper as never),
      muxDataConsent: opts.muxDataConsent ?? false,
      consent,
      observeNear: (target) => { targets.push(target); return (fn) => { near = fn; return () => {}; }; },
    });
    return { ...p, wrapper, targets, stop, consent, near: () => near(), count: () => p.player.querySelectorAll('mux-data').length };
  }

  it('does nothing without a template', () => {
    const w = wired({ noTemplate: true });
    expect(w.stop).toBeNull();
    expect(w.targets).toEqual([]);
  });

  it('finds the template by its attribute and observes the .cueflag wrapper, else the player', () => {
    const w = wired();
    expect(w.targets).toEqual([w.wrapper]);
    w.near();
    expect(w.count()).toBe(1);
    expect(wired({ noWrapper: true }).targets.length).toBe(1);
    const nw = wired({ noWrapper: true });
    expect(nw.targets[0]).toBe(nw.player);
  });

  it('muxDataConsent from the config makes the player wait for a grant', () => {
    const w = wired({ muxDataConsent: true });
    w.near();
    expect(w.count()).toBe(0);
    w.consent.set(true);
    expect(w.count()).toBe(1);
  });

  it('the template marker alone makes it wait, whatever the config says', () => {
    const w = wired({ muxDataConsent: false, templateAttr: 'consent' });
    w.near();
    expect(w.count()).toBe(0);
    w.consent.set(true);
    expect(w.count()).toBe(1);
  });
});
