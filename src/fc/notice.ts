import { initial, next, parseMarker, report, type Effect, type LessonEvent, type LessonState, type NoticeKey } from './lesson';
import { buildNotice, noticeView, paint, type El, type Parts } from './notice-view';
import type { ProgressDetail } from '../lib/progress-event';

export const MARKER = 'template[data-cueflag-fc-lesson]';

interface Entry { state: LessonState; notice: Parts | null }

/**
 * Where the lesson's video is: the first player with this media key in the marker's content container, or
 * the playlist it is in, with its name there (its player may not be in the page yet: Playlist.php).
 */
function findVideo(marker: Element, media: string): { at: Element; name: string } | null {
  const container = marker.parentElement;
  if (!container) return null;
  for (const el of Array.from(container.querySelectorAll('.cueflag, .cueflag-playlist-pick'))) {
    const playlist = el.closest('.cueflag-playlist');
    if (el.matches('.cueflag')) {
      if (!playlist && el.getAttribute('data-cueflag-media') === media) return { at: el, name: '' };
    } else if (playlist && el.getAttribute('data-media') === media) {
      return { at: playlist, name: el.querySelector('.cueflag-playlist-name')?.textContent?.trim() ?? '' };
    }
  }
  return null;
}

/** An element as notice-view.ts writes to it. */
const el = (e: Element): El => e as unknown as El;

/** A notice already in the page, as Parts, when it has the shape this mode needs; else null. */
function adopt(root: HTMLElement, seconds: boolean): Parts | null {
  if (!seconds) return root.getAttribute('role') === 'status' ? { root: el(root), status: el(root), progress: null } : null;
  const status = root.querySelector(':scope > .cueflag-fc-notice-status');
  const progress = root.querySelector(':scope > .cueflag-fc-notice-progress');
  return status && progress ? { root: el(root), status: el(status), progress: el(progress) } : null;
}

/** The notice for this lesson, made on first use: after the player and any transcript under it, or the playlist. */
function ensureNotice(player: Element, media: string, seconds: boolean): Parts {
  let after: Element = player;
  const prefix = player.id ? player.id + '-transcript' : '';
  while (prefix && after.nextElementSibling?.classList.contains('cueflag-transcript') && after.nextElementSibling.id.startsWith(prefix)) {
    after = after.nextElementSibling;
  }
  const existing = after.nextElementSibling;
  if (existing?.classList.contains('cueflag-fc-notice') && existing.getAttribute('data-cueflag-media') === media) {
    const parts = adopt(existing as HTMLElement, seconds);
    if (parts) return parts;
    existing.remove(); // the other measure's shape: made again below
  }
  const parts = buildNotice(document as unknown as { createElement(tag: string): El }, media, seconds);
  after.after(parts.root as unknown as HTMLElement); // in the page first: a live region announces changes, not its first text
  return parts;
}

/** The marker of the content container an event's target sits in, or null. */
function markerFor(target: EventTarget | null): Element | null {
  for (let el = target instanceof Element ? target.parentElement : null; el; el = el.parentElement) {
    const marker = Array.from(el.children).find((c) => c.matches(MARKER));
    if (marker) return marker;
  }
  return null;
}

/** The viewer's live REST nonce: FC renews it in the SPA, so it's read on every request. */
function liveNonce(): string {
  const nonce = (window as unknown as { fluentComAdmin?: { rest?: { nonce?: unknown } } }).fluentComAdmin?.rest?.nonce;
  return typeof nonce === 'string' ? nonce : '';
}

/** Applies lesson.ts's effects to the page. One per portal. */
export function createLessons(rest: string, i18n: Record<string, string>) {
  const entries = new WeakMap<Element, Entry>();

  const show = (marker: Element, entry: Entry, key: NoticeKey): void => {
    if (!marker.isConnected) return;
    if (key === 'none') {
      (entry.notice?.root as HTMLElement | undefined)?.remove();
      entry.notice = null;
      return;
    }
    const { media, seconds } = entry.state.marker;
    const video = findVideo(marker, media);
    const view = noticeView(key, entry.state.marker, i18n, video?.name);
    if (!view) return;
    if (!entry.notice || !(entry.notice.root as unknown as HTMLElement).isConnected) {
      entry.notice = video && ensureNotice(video.at, media, seconds !== undefined);
    }
    if (entry.notice) paint(entry.notice, view); // unchanged text: not re-announced
  };

  const apply = (marker: Element, entry: Entry, effects: Effect[]): void => {
    for (const effect of effects) {
      switch (effect.type) {
        case 'notice': show(marker, entry, effect.key); break;
        case 'dispatch': document.dispatchEvent(new CustomEvent(effect.name, { detail: effect.detail })); break;
        case 'renew': document.dispatchEvent(new CustomEvent('fcom_renew_rest_nonce')); break;
        case 'wait': setTimeout(() => send(marker, { type: 'timer', token: effect.token }), effect.ms); break;
        case 'post':
          void report(fetch, rest, liveNonce(), entry.state.marker).then((r) =>
            send(marker, r.type === 'success' ? { type: 'success', token: effect.token, auto: r.auto, watched: r.watched } : { ...r, token: effect.token }));
          break;
      }
    }
  };

  const send = (marker: Element, event: LessonEvent): void => {
    const entry = entries.get(marker);
    if (!entry || !marker.isConnected) return; // Vue replaced the lesson: nothing left to update
    const result = next(entry.state, event);
    entry.state = result.state;
    apply(marker, entry, result.effects);
  };

  return {
    /** A marker appeared. Bad JSON or a marker already seen is ignored. */
    add(marker: Element): void {
      if (entries.has(marker)) return;
      const data = parseMarker(marker.getAttribute('data-cueflag-fc-lesson'));
      if (!data) return;
      const start = initial(data);
      const entry: Entry = { state: start.state, notice: null };
      entries.set(marker, entry);
      apply(marker, entry, start.effects);
    },
    /** cueflag:ended from a player: to the marker of the content container it sits in. */
    ended(target: EventTarget | null, media: string): void {
      const marker = markerFor(target);
      if (marker) send(marker, { type: 'ended', media });
    },
    /** cueflag:progress from a player's tracker (seconds mode): likewise. */
    progress(target: EventTarget | null, detail: ProgressDetail): void {
      const marker = markerFor(target);
      if (!marker) return;
      send(marker, detail.ok ? { type: 'progress', media: detail.media, watched: detail.watched, duration: detail.duration } : { type: 'unsaved', media: detail.media, final: detail.final === true });
    },
    /** FComLessonVideoUnwatched: every marker for that lesson. */
    unwatched(lessonId: number): void {
      for (const marker of Array.from(document.querySelectorAll(MARKER))) {
        const entry = entries.get(marker);
        if (entry && entry.state.marker.lesson === lessonId) send(marker, { type: 'unwatched' });
      }
    },
    /** Markers in an added node, the node included. */
    scan(node: Element): void {
      if (node.matches(MARKER)) this.add(node);
      for (const marker of Array.from(node.querySelectorAll(MARKER))) this.add(marker);
    },
  };
}
