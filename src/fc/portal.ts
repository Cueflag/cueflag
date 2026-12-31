import { readConfig } from './config';
import { containsPlayer, createLoader } from './loader';
import { createLessons } from './notice';
import { sharedConsent } from '../lib/consent';
import type { ProgressDetail } from '../lib/progress-event';

const SETTLE_MS = 5000;

/** Resolves at once if the stylesheet is already linked; else appends it and waits for load, error or 5 s. */
export function addStylesheet(href: string): Promise<void> {
  const resolved = new URL(href, location.href).href;
  const linked = Array.from(document.querySelectorAll<HTMLLinkElement>('link[rel="stylesheet"]')).some((l) => l.href === resolved);
  if (linked) return Promise.resolve();
  return new Promise((resolve) => {
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = href;
    const done = () => { clearTimeout(timer); resolve(); };
    const timer = setTimeout(done, SETTLE_MS);
    link.addEventListener('load', done);
    link.addEventListener('error', done);
    document.head.append(link);
  });
}

const importModule = (url: string): Promise<unknown> => import(/* @vite-ignore */ url);

const count = (v: unknown): v is number => typeof v === 'number' && Number.isFinite(v) && v >= 0;

/** A cueflag:progress event's detail, checked (any script can dispatch one: it only moves the notice, the server decides). */
export function progressDetail(raw: unknown): ProgressDetail | null {
  if (!raw || typeof raw !== 'object') return null;
  const { media, ok, watched, duration, final } = raw as Record<string, unknown>;
  if (typeof media !== 'string') return null;
  if (ok === false) return final === true ? { media, ok: false, final: true } : { media, ok: false };
  return ok === true && count(watched) && count(duration) ? { media, ok: true, watched, duration } : null;
}

type AddedListener = (node: Element) => void;
const listeners = new Set<AddedListener>();

/** Task 6's seam: call back for every element added to the portal after this runs. Returns an unsubscribe. */
export function onAdded(callback: AddedListener): () => void {
  listeners.add(callback);
  return () => listeners.delete(callback);
}

/** Where this script was loaded from: a CDN may serve plugin assets from another origin than the page. */
function loaderOrigin(): string {
  try { return new URL(import.meta.url).origin; } catch { return ''; }
}

function start(): void {
  const script = document.getElementById('cueflag-fc-config');
  const config = script?.tagName === 'SCRIPT' && script.getAttribute('type') === 'application/json'
    ? readConfig(script.textContent, location.origin, loaderOrigin())
    : null;
  if (!config) {
    console.warn('Cueflag: the portal loader has no valid config, so players will not load.');
    return;
  }
  const loader = createLoader({ importModule, addStylesheet }, config);
  let loaded = false;
  if (document.querySelector('.cueflag, .cueflag-playlist')) { loaded = true; void loader.load().then((ok) => { loaded = ok; }); }
  const lessons = createLessons(config.rest, config.i18n);
  document.addEventListener('cueflag:ended', (event) => {
    const media = (event as CustomEvent<{ media?: unknown }>).detail?.media;
    if (typeof media === 'string') lessons.ended(event.target, media);
  });
  // Seconds mode: what the server credited, after each of the player's progress reports (lib/progress-event.ts).
  document.addEventListener('cueflag:progress', (event) => {
    const detail = progressDetail((event as CustomEvent<unknown>).detail);
    if (detail) lessons.progress(event.target, detail);
  });
  document.addEventListener('FComLessonVideoUnwatched', (event) => {
    const id = Number((event as CustomEvent<{ lessonId?: unknown }>).detail?.lessonId);
    if (Number.isSafeInteger(id) && id > 0) lessons.unwatched(id);
  });
  lessons.scan(document.body);
  new MutationObserver((records) => {
    for (const record of records) {
      for (const node of Array.from(record.addedNodes)) {
        if (node.nodeType !== 1) continue;
        if (!loaded && containsPlayer(node)) { loaded = true; void loader.load().then((ok) => { loaded = ok; }); }
        try { lessons.scan(node as Element); } catch (error) { console.error(error); }
        for (const listener of listeners) {
          try { listener(node as Element); } catch (error) { console.error(error); }
        }
      }
    }
  }).observe(document.body, { childList: true, subtree: true });
}

if (typeof document !== 'undefined') {
  // The main script loads lazily here, once a player appears: a consent signal sent before that would be
  // lost, and window.Cueflag.analytics would not exist. So the portal wires consent at page load, into
  // the same page-wide state the main script then finds (sharedConsent).
  sharedConsent(globalThis as unknown as Record<symbol, unknown>, window as unknown as Parameters<typeof sharedConsent>[1], document);
  start();
}
