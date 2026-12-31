/**
 * What the lesson notice says, and how it's written into the page (R8). Kept apart from notice.ts
 * so it can be tested without a browser.
 *
 * Playhead mode (Phase 3): one paragraph, role="status", holding the text.
 * Seconds mode (Phase 2): the paragraph holds a role="status" span with the sentence ("Watch at
 * least 70% of this video to complete the lesson.") and, beside it, a span that isn't live with the
 * numbers ("3 of 9 minutes so far."). The numbers change every minute or so while the video plays:
 * only a change of state (pending, a save failure, done, completing, failed) is announced.
 */
import type { Marker, NoticeKey, Seconds } from './lesson';

/** English for the seconds-mode strings, when the page's config has none (FluentCommunity::config() prints them). */
export const SECONDS_STRINGS: Readonly<Record<'secondsPending' | 'secondsMinutes' | 'secondsSeconds' | 'unsaved' | 'unsavedStopped', string>> = Object.freeze({
  secondsPending: 'Watch at least %s%% of this video to complete the lesson.',
  secondsMinutes: '%1$s of %2$s minutes so far.',
  secondsSeconds: '%1$s of %2$s seconds so far.',
  unsaved: 'Your progress couldn’t be saved yet. It will try again.',
  unsavedStopped: 'Your progress couldn’t be saved. Reload the page to keep saving your progress.',
});

/** A video shorter than this many seconds is counted in seconds: "40 of 90 seconds", never "0 of 1 minutes". */
export const SHORT_S = 120;

/** sprintf's %s, %1$s and %% (what WordPress's translations use); a missing argument is ''. */
export function format(template: string, ...args: Array<string | number>): string {
  let next = 0;
  return template.replace(/%(?:(\d+)\$)?([s%])/g, (_m, n: string | undefined, kind: string) => {
    if (kind === '%') return '%';
    const value = n !== undefined ? args[Number(n) - 1] : args[next++];
    return value === undefined ? '' : String(value);
  });
}

const text = (i18n: Record<string, string>, key: keyof typeof SECONDS_STRINGS): string =>
  typeof i18n[key] === 'string' && i18n[key].trim() !== '' ? i18n[key] : SECONDS_STRINGS[key];

/**
 * "3 of 9 minutes so far." (or seconds, under SHORT_S): watched rounded down, so it never claims
 * more than was credited, and never past the length; the length to the nearest unit. '' while the
 * duration isn't known.
 */
export function counts(s: Seconds, i18n: Record<string, string>): string {
  if (!(s.duration > 0)) return '';
  const watched = Math.min(s.watched, s.duration);
  if (s.duration < SHORT_S) return format(text(i18n, 'secondsSeconds'), Math.floor(watched), Math.round(s.duration));
  return format(text(i18n, 'secondsMinutes'), Math.floor(watched / 60), Math.round(s.duration / 60));
}

/** What the notice holds: the live region's text, and the quiet numbers ('' for none). */
export interface View { status: string; progress: string }

/**
 * The notice for `key`. Seconds mode, pending, unsaved or stopped: the sentence (or the save
 * failure) and the numbers, from the marker until the first answer from the server, then from the answers.
 * Anything else: Phase 3's string alone. Null when that string is missing (nothing changes, as in
 * Phase 3). `name`: the video's, in a playlist, where "this video" may be another one.
 */
export function noticeView(key: Exclude<NoticeKey, 'none'>, marker: Marker, i18n: Record<string, string>, name = ''): View | null {
  const s = marker.seconds;
  const named = (k: string): string => (name !== '' && typeof i18n[k] === 'string' ? i18n[k] : '');
  if (s && (key === 'pending' || key === 'unsaved' || key === 'stopped')) {
    const status = key === 'pending' ? format(named('secondsPendingNamed') || text(i18n, 'secondsPending'), s.threshold, name) : text(i18n, key === 'stopped' ? 'unsavedStopped' : 'unsaved');
    return {
      status,
      progress: counts(s, i18n),
    };
  }
  const status = key === 'pending' && named('pendingNamed') ? format(named('pendingNamed'), name) : i18n[key];
  return typeof status === 'string' ? { status, progress: '' } : null;
}

/** The little of an element the notice uses (the fake DOM in the tests has the same). */
export interface El {
  textContent: string | null;
  className: string;
  hidden: boolean | 'until-found';
  setAttribute(name: string, value: string): void;
  append(...nodes: El[]): void;
}

/** The notice's nodes: the paragraph, its live region (the paragraph itself in playhead mode), and the numbers' span. */
export interface Parts { root: El; status: El; progress: El | null }

/** A new notice for this media key, not yet in the page. Insert it, then paint() it: a live region announces changes, not its first content. */
export function buildNotice(doc: { createElement(tag: string): El }, media: string, seconds: boolean): Parts {
  const root = doc.createElement('p');
  root.className = 'cueflag-fc-notice';
  root.setAttribute('data-cueflag-media', media);
  if (!seconds) {
    root.setAttribute('role', 'status');
    return { root, status: root, progress: null };
  }
  const status = doc.createElement('span');
  status.className = 'cueflag-fc-notice-status';
  status.setAttribute('role', 'status');
  const progress = doc.createElement('span');
  progress.className = 'cueflag-fc-notice-progress';
  progress.hidden = true;
  root.append(status, progress);
  return { root, status, progress };
}

/** Writes a view: each text only when it changed, so an unchanged sentence is never announced again. */
export function paint(parts: Parts, view: View): void {
  if (parts.status.textContent !== view.status) parts.status.textContent = view.status;
  if (!parts.progress) return;
  // The leading space keeps the two sentences apart when read as one paragraph.
  const numbers = view.progress === '' ? '' : ' ' + view.progress;
  if (parts.progress.textContent !== numbers) parts.progress.textContent = numbers;
  parts.progress.hidden = numbers === '';
}
