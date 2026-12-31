/**
 * Analytics consent (Phase 2, Task 12; design §13 R9). Cueflag stores no consent: this is the
 * page's current state, three-valued, and every page load starts from "unknown".
 *
 * Signals, last one wins (the contract, stable for 0.x):
 *  - `window.Cueflag.analytics(granted: boolean)`;
 *  - `document.dispatchEvent(new CustomEvent('cueflag:analytics-consent', { detail: { granted } }))`
 *    (only a real boolean `detail.granted` counts);
 *  - the WP Consent API, for its `statistics` category.
 *
 * WP Consent API shape relied on (WordPress.org plugin "wp-consent-api", assets/js/wp-consent-api.js,
 * read from plugins.svn.wordpress.org/wp-consent-api/trunk, 2026-12):
 *  - `window.wp_has_consent(category: string): boolean`. True when no consent type is configured or,
 *    in an opt-out region, when nothing was chosen yet; otherwise only when the category is 'allow'.
 *  - `wp_listen_for_consent_change`: a CustomEvent dispatched on `document`. Its `detail` maps
 *    category to the new value, 'allow' or 'deny' (built as an array with one string key, so it is
 *    read as `detail.statistics`). It fires only when the value changed.
 *  - `wp_has_consent` is true whenever no consent type is set (no consent tool), and tools may set
 *    `window.wp_consent_type` after this module runs. So a load-time `true` counts as granted only when
 *    `window.wp_consent_type ?? window.wp_fallback_consent_type` is truthy; `false` stays "unknown", not
 *    "denied": in an opt-in region it only means "not yet", and "unknown" keeps today's behaviour on
 *    sites that don't require consent.
 *  - `wp_consent_type_defined`: a CustomEvent on `document` (no detail) that a consent tool dispatches after
 *    it sets `window.wp_consent_type` in JavaScript. Confirmed in the WP Consent API's own readme.txt
 *    ("javascript, consent management plugin", plugins.svn.wordpress.org/wp-consent-api/trunk). Not checked
 *    in Complianz's source; we re-read on it either way, which is harmless.
 *
 * The first signal can also come from the page, before Cueflag loads: a boolean
 * `window.Cueflag.analyticsConsent` (true granted, false denied, anything else ignored). Read once.
 *
 * One state per page: every evaluation of this module (the FluentCommunity loader's retry imports the main
 * script again) shares the instance on `globalThis[Symbol.for('cueflag.consent')]`; see sharedConsent().
 */
export type ConsentState = 'unknown' | 'granted' | 'denied';

export const CONSENT_EVENT = 'cueflag:analytics-consent';
export const WP_CONSENT_EVENT = 'wp_listen_for_consent_change';
export const WP_TYPE_EVENT = 'wp_consent_type_defined';
export const WP_CATEGORY = 'statistics';
const SHARED = Symbol.for('cueflag.consent');

type Listener = () => void;

export class Consent {
  #state: ConsentState = 'unknown';
  readonly #listeners = new Set<Listener>();

  get state(): ConsentState { return this.#state; }

  /** A signal: granted or withdrawn. Idempotent; listeners hear only a change. */
  set(granted: boolean): void {
    const next: ConsentState = granted ? 'granted' : 'denied';
    if (next === this.#state) return;
    this.#state = next;
    for (const fn of [...this.#listeners]) fn();
  }

  subscribe(fn: Listener): () => void {
    this.#listeners.add(fn);
    return () => { this.#listeners.delete(fn); };
  }

  /** Whether a player may report: with consent required only once granted, else unless withdrawn. */
  allows(required: boolean): boolean {
    return required ? this.#state === 'granted' : this.#state !== 'denied';
  }
}

export interface CueflagGlobal { analytics?: (granted: boolean) => void; analyticsConsent?: unknown; [key: string]: unknown }

export interface ConsentWindow {
  Cueflag?: CueflagGlobal;
  wp_consent_type?: unknown;
  wp_fallback_consent_type?: unknown;
  wp_has_consent?: (category: string) => unknown;
}

export interface ConsentDocument {
  addEventListener(type: string, fn: (event: Event) => void): void;
  removeEventListener(type: string, fn: (event: Event) => void): void;
}

/** Wires the signals to `consent`. Returns the way to unwire the listeners (for tests). */
export function installConsent(consent: Consent, win: ConsentWindow, doc: ConsentDocument): () => void {
  // The pre-load hook, read before window.Cueflag is touched: the page's own first signal.
  const hook = win.Cueflag && typeof win.Cueflag === 'object' ? win.Cueflag.analyticsConsent : undefined;
  if (typeof hook === 'boolean') consent.set(hook);

  // Never clobber other keys a page keeps on window.Cueflag; a primitive or frozen one is left alone.
  try {
    if (win.Cueflag === undefined || win.Cueflag === null) win.Cueflag = {};
    if (typeof win.Cueflag === 'object') {
      win.Cueflag.analytics = (granted: boolean): void => {
        if (typeof granted === 'boolean') consent.set(granted);
      };
    }
  } catch { /* frozen: the event and the WP Consent API still work */ }

  const onCueflag = (event: Event): void => {
    const granted = (event as CustomEvent<{ granted?: unknown } | null>).detail?.granted;
    if (typeof granted === 'boolean') consent.set(granted);
  };
  const onWp = (event: Event): void => {
    const value = (event as CustomEvent<Record<string, unknown> | null>).detail?.[WP_CATEGORY];
    if (value === 'allow') consent.set(true);
    else if (value === 'deny') consent.set(false);
  };
  /** A "yes" from the WP Consent API, only with a consent type set, and never over an explicit signal. */
  const read = (): void => {
    if (consent.state !== 'unknown' || typeof win.wp_has_consent !== 'function') return;
    if (!(win.wp_consent_type ?? win.wp_fallback_consent_type)) return;
    try {
      if (win.wp_has_consent(WP_CATEGORY) === true) consent.set(true);
    } catch { /* a broken consent tool: stay "unknown" */ }
  };
  doc.addEventListener(CONSENT_EVENT, onCueflag);
  doc.addEventListener(WP_CONSENT_EVENT, onWp);
  doc.addEventListener(WP_TYPE_EVENT, read);
  read();
  return () => {
    doc.removeEventListener(CONSENT_EVENT, onCueflag);
    doc.removeEventListener(WP_CONSENT_EVENT, onWp);
    doc.removeEventListener(WP_TYPE_EVENT, read);
  };
}

/**
 * The page's one Consent. Created, with its document listeners and window.Cueflag.analytics, only the
 * first time; any later evaluation of this module (a retry import, the portal entry and the main script)
 * reuses it, so the API and the players always talk to the same state.
 */
export function sharedConsent(host: Record<symbol, unknown>, win: ConsentWindow, doc: ConsentDocument): Consent {
  const existing = host[SHARED] as Consent | undefined;
  if (existing) return existing;
  const consent = new Consent();
  host[SHARED] = consent; // before installing: a signal during install finds it
  installConsent(consent, win, doc);
  return consent;
}
