import { parseMoment } from '../lib/moment';
import { revealPlayer } from '../lib/playlist';
import { setMediaTime } from '../lib/seek';
import { controllerOf, pairedPlayer, PLAYERS } from './pair';

/** The hash that has been acted on: a player inserted later, or a click's own hashchange, doesn't act on it again. */
let done = '';
/** Whether `?cueflag_t=750`, the form a search engine's link to a chapter has (VideoDetails), has been acted on. */
let asked = false;

function byId(id: string): HTMLElement | null {
  revealPlayer(id); // it may be waiting in a playlist
  return [...document.querySelectorAll<HTMLElement>(PLAYERS)].find((p) => p.id.toLowerCase() === id) ?? null;
}

/**
 * Where the page's address asks this player to stand, once: null when it names another player, or
 * nothing. Called as each player is set up, so one an SPA inserts later is found too.
 */
export function claimMoment(wrapper: HTMLElement | null): number | null {
  const { hash } = window.location;
  let moment = hash === done ? null : parseMoment(hash);
  const query = !moment && !asked;
  if (query) moment = parseMoment(`#t=${new URLSearchParams(window.location.search).get('cueflag_t') ?? ''}`);
  if (!moment || !wrapper) return null;
  const target = moment.id === '' ? document.querySelector<HTMLElement>(PLAYERS) : byId(moment.id);
  if (target !== wrapper) return null;
  asked = true; // a hash comes first, and once
  if (!query) done = hash;
  return moment.time;
}

/** Brings the player into view, but not on a reload or a return: the browser puts the reader back where they were. */
export function showPlayer(wrapper: HTMLElement | null): void {
  const [entry] = performance.getEntriesByType?.('navigation') ?? [];
  const type = (entry as PerformanceNavigationTiming | undefined)?.type;
  if (type !== 'reload' && type !== 'back_forward') wrapper?.scrollIntoView({ block: 'center' });
}

/** An ordinary link in the page to one of its moments seeks and plays, as a [cueflag_time] does; it scrolls only to a player it names. */
function onClick(event: MouseEvent): void {
  if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
  const link = (event.target as Element | null)?.closest?.<HTMLAnchorElement>('a[href*="#"]');
  if (!link || (link.target && link.target !== '_self')) return;
  const { origin, pathname, search } = window.location;
  if (link.origin !== origin || link.pathname !== pathname || link.search !== search) return;
  const moment = parseMoment(link.hash);
  const player = moment && (moment.id === '' ? pairedPlayer(link) : byId(moment.id));
  if (!moment || !player || controllerOf(player)?.seekTo?.(moment.time) !== true) return;
  done = link.hash; // the address changes too, by itself
  if (moment.id !== '') player.scrollIntoView({ block: 'center' });
}

/** The address edited, or Back: no gesture to play with, so a paused player only moves. */
function onHashChange(): void {
  asked = true;
  for (const player of document.querySelectorAll<HTMLElement>(PLAYERS)) {
    const time = claimMoment(player);
    if (time === null) continue;
    controllerOf(player)?.startAt?.(time);
    player.scrollIntoView({ block: 'center' });
    return;
  }
  done = window.location.hash;
}

export function listenForMoments(): void {
  document.addEventListener('click', onClick);
  window.addEventListener('hashchange', onHashChange);
}

/** The media element as StartAt uses it (a fake in the tests). */
export interface StartMedia extends EventTarget { currentTime: number; readonly duration: number; readonly readyState: number; readonly localName?: string }

/** Further than this from the moment: not there. */
const NEAR = 1;

/**
 * Stands a player at a moment without playing it. A time set before the metadata is in may be
 * dropped, so it is set again once there is metadata, until the video plays from there or the viewer
 * chooses another place. A moment past the end is no moment.
 */
export function startAt(media: StartMedia, time: number): () => void {
  const undo = new AbortController();
  let there = false;
  const put = (): void => {
    if (media.readyState < 1) return;
    if (time >= media.duration) { undo.abort(); return; }
    if (Math.abs(media.currentTime - time) <= NEAR) there = true; // no seek, so no event will say so
    else setMediaTime(media, time);
  };
  const on = (type: string, fn: () => void): void => media.addEventListener(type, fn, { signal: undo.signal });
  for (const type of ['loadedmetadata', 'canplay', 'play']) on(type, put);
  // Somewhere else that isn't the start: the viewer's own seek, made before this one was done.
  on('seeking', () => { if (media.currentTime > NEAR && Math.abs(media.currentTime - time) > NEAR) undo.abort(); });
  on('seeked', () => {
    if (Math.abs(media.currentTime - time) <= NEAR) there = true;
    else if (there) undo.abort();
  });
  on('timeupdate', () => { if (there && media.currentTime > time + NEAR) undo.abort(); });
  put();
  return () => undo.abort();
}
