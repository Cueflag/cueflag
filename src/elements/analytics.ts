import { sharedConsent, type Consent } from '../lib/consent';

/**
 * The page's one consent state, shared by every player and every evaluation of this script (see
 * sharedConsent). Created on first use, with the window.Cueflag.analytics API; needs a browser.
 */
export function pageConsent(): Consent {
  return sharedConsent(globalThis as unknown as Record<symbol, unknown>, window as unknown as Parameters<typeof sharedConsent>[1], document);
}

interface Removable { remove(): void }

export interface AnalyticsOptions {
  /** PHP's inert `<template data-cueflag-mux-data>`, inside the player. */
  template: { content: { cloneNode(deep: boolean): unknown }; after(...nodes: never[]): void };
  /** The player: where an existing `<mux-data>` is looked for. */
  player: { querySelectorAll(selector: string): ArrayLike<Removable> };
  /** The media element, for its first `play`. Null: only nearness activates. */
  media: { addEventListener(type: string, fn: () => void): void; removeEventListener(type: string, fn: () => void): void } | null;
  /** True when the player's config says Mux Data waits for consent. */
  required: boolean;
  consent: Consent;
  /** Calls `near` once the player is within 200 px of the viewport; returns the way to stop watching. */
  observe: (near: () => void) => () => void;
}

/**
 * Mux Data for one player (R9, R10). `<mux-data>` only monitors while it is in the DOM, so it is
 * inserted from the template once the player is activated (near the viewport, or played) and
 * consent allows, and removed again when consent is withdrawn. Activation latches. Never two
 * elements in one player. Returns the way to stop (consent unsubscribed, observer disconnected);
 * an element already inserted stays.
 *
 * Activation latches per call (per controller connection), not per player: a controller that
 * reconnects starts again from "not activated", and its first sync() removes a leftover `<mux-data>`
 * that consent no longer allows. After a fast detach and reattach, that `<mux-data>` reconnects
 * before the sync() removes it; that is safe only because both happen in one synchronous batch and
 * the extension starts monitoring on a microtask, so a removed element never starts.
 */
export function startAnalytics(options: AnalyticsOptions): () => void {
  const { template, player, media, required, consent: state, observe } = options;
  let activated = false;
  let stopObserving: (() => void) | null = null;

  const present = (): Removable[] => Array.from(player.querySelectorAll('mux-data'));
  const sync = (): void => {
    if (!state.allows(required)) {
      present().forEach((el) => el.remove());
    } else if (activated && present().length === 0) {
      template.after(template.content.cloneNode(true) as never);
    }
  };
  const release = (): void => {
    media?.removeEventListener('play', activate);
    stopObserving?.();
  };
  function activate(): void {
    if (activated) return;
    activated = true;
    release();
    sync();
  }

  media?.addEventListener('play', activate);
  stopObserving = observe(activate);
  if (activated) release(); // the observer reported at once, before it could be kept
  const stopConsent = state.subscribe(sync);
  sync(); // a withdrawal that came before this player connected
  return () => { stopConsent(); release(); };
}

/** Whether a player waits for consent: its config says so, or its template is marked (a config that failed to parse must not fail open). */
export function consentRequired(flag: boolean, template: { getAttribute(name: string): string | null }): boolean {
  return flag || template.getAttribute('data-cueflag-mux-data') === 'consent';
}

export interface WireOptions {
  player: { querySelector(selector: string): unknown; querySelectorAll(selector: string): ArrayLike<{ remove(): void }> };
  media: AnalyticsOptions['media'];
  /** The player's `.cueflag` wrapper, observed for nearness; the player itself when there is none. */
  wrapper: unknown;
  /** The config's `muxDataConsent`. */
  muxDataConsent: boolean;
  consent: Consent;
  observeNear: (target: never) => AnalyticsOptions['observe'];
}

/** The controller's side: finds the player's template and starts analytics for it. Null without a template. */
export function wireAnalytics(options: WireOptions): (() => void) | null {
  const { player, media, wrapper, muxDataConsent, consent: state, observeNear } = options;
  const template = player.querySelector('template[data-cueflag-mux-data]') as (AnalyticsOptions['template'] & { getAttribute(name: string): string | null }) | null;
  if (!template) return null;
  return startAnalytics({
    template,
    player,
    media,
    required: consentRequired(muxDataConsent, template),
    consent: state,
    observe: observeNear((wrapper ?? player) as never),
  });
}
