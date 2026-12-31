/**
 * Progress and resume for one player (Phase 2, Task 5). A ProgressTracker samples the media's own
 * events (the ones Video.js's store reads its time from: no timer of its own while paused), keeps
 * what was watched in the browser's store, resumes on the page's first play, and, for a member with
 * a reference, syncs with the server (design §6 "Progress"; plan Q6, Q7, Q13):
 *
 * - the sync starts when the player is within 200 px of the viewport or on first play, whichever
 *   comes first: a dirty entry is POSTed (with its `base`), otherwise the row is fetched;
 * - while playing, one POST a minute when the ranges grew; pause, ended and the tab going hidden POST
 *   with `keepalive`; `pagehide` sends a beacon; a disconnect saves locally and POSTs with keepalive;
 * - one request at a time: a trigger that finds one in flight is coalesced into one follow-up;
 * - 401, 403, 410 (and a nonce that stays refused): no more server writes this page, the entry stays
 *   dirty for the next load. 503 and network failures wait for the next trigger (and Retry-After).
 *   400 drops the server part of the entry, logged once. 403 cueflag_history_off (the member turned
 *   their watch history off after the page loaded) forgets this video's entry and notes nothing more,
 *   or it would be sent once history is on again; the next page keeps an entry of its own;
 * - a visitor's progress is local only and never uploaded, not even after they log in (Q6);
 * - after each answer from the server, a `cueflag:progress` event on the media element (bubbling,
 *   composed): the server's watched seconds and duration, or `ok: false` when a report failed and
 *   will be sent again (lib/progress-event.ts). FluentCommunity's seconds mode listens (Task 6);
 * - with `resume: false` in the config (resume off, tracked only because an integration needs the
 *   seconds watched) nothing seeks and no chip shows; everything else is the same.
 *
 * The server credits at most about three times real time since its credit clock: whatever it left
 * out stays in the local ranges and goes again later (the entry is dirty until the server's ranges
 * cover the local ones).
 */
import type { ProgressConfig } from '../lib/config';
import {
  added, bound, clip, formatClock, initialSample, length, reportBody, resumePosition, sample, sampled, toDs, union,
  type Range, type ReportBody, type SampleState,
} from '../lib/progress';
import { progressUrl, request, sendBeacon, type Outcome, type ProgressReply } from '../lib/progress-api';
import { progressEvent, type ProgressDetail } from '../lib/progress-event';
import type { Entry, ProgressStore } from '../lib/progress-store';
import { NONCE_RETRY_MS } from '../lib/tokens';
import { seekMedia, setMediaTime } from '../lib/seek';
import type { ResumeChip } from './resume-chip';

/** The media element as the tracker uses it (a fake in the tests). */
export interface TrackedMedia extends EventTarget {
  currentTime: number;
  readonly duration: number;
  readonly paused: boolean;
  readonly ended: boolean;
  readonly seeking: boolean;
  readonly playbackRate: number;
  readonly readyState: number;
  readonly localName?: string;
  play(): Promise<void> | void;
}

export interface TrackerDeps {
  media: TrackedMedia;
  /** The video's key in the store: the player's `data-cueflag-media`. */
  mediaKey: string;
  config: ProgressConfig;
  /** The player starts by itself, muted: nothing is the viewer's until engaged(). */
  preview?: boolean;
  store: ProgressStore;
  /** The resume chip, or null when the player has nowhere to put one. */
  chip?: ResumeChip | null;
  /** Calls `near` when the player is within 200 px of the viewport; returns the unsubscribe. Absent: only first play syncs. */
  observe?: (near: () => void) => () => void;
  /** Calls `hidden` when the tab goes hidden and `pagehide` as the page is left; returns the unsubscribe. */
  listen?: (handlers: { hidden: () => void; pagehide: () => void }) => () => void;
  fetcher?: typeof fetch;
  beacon?: (url: string, data: BodyInit) => boolean;
  /** FluentCommunity's live nonce and its renew event, on an FC page only (the controller's fcNonce()). */
  nonce?: { liveNonce?: () => string; renew?: () => void };
  wait?: (ms: number) => Promise<void>;
  /** Milliseconds, the client's clock (only for throttling and Retry-After, never sent). */
  now?: () => number;
  /** Logged once, for a 400. */
  log?: (message: string) => void;
}

/** The local save is at most this often while playing (and always on pause, end and leaving). */
export const SAVE_MS = 5000;
/** A member's server write while playing, when the ranges grew (plan Q13). */
export const SYNC_MS = 60_000;
/** Resume only past this position (ds), and before 95 % of the duration. */
export const RESUME_AFTER_DS = 50;
/** A position that moved at least this much (ds) since the server last had it is worth sending. */
const MOVED_DS = 10;
/** A seek that lands more than this many seconds from where the resume put us hides the chip. */
const SEEK_HIDES_S = 1;
/** The playhead past this many seconds at first play means somebody already chose a place (a link, a search hit). */
const MOVED_S = 1;

const EVENTS = ['timeupdate', 'seeking', 'seeked', 'play', 'pause', 'ended', 'emptied', 'durationchange', 'loadedmetadata', 'canplay'] as const;
const sleep = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms));

export class ProgressTracker {
  readonly #d: TrackerDeps;
  readonly #now: () => number;
  readonly #wait: (ms: number) => Promise<void>;
  readonly #server: boolean;

  #entry: Entry;
  /** What was loaded or adopted, ds; the sampler's ranges join it. */
  #base: Range[];
  #sample: SampleState = initialSample();
  #started = false;
  #stopped = false;
  #cleanup: Array<() => void> = [];
  #timer: ReturnType<typeof setTimeout> | null = null;
  #lastSave = Number.NEGATIVE_INFINITY;
  /** The `at` of the stored entry as this tracker last read or wrote it. */
  #seenAt: number;

  /** A muted autoplay nobody has taken over yet (elements/autoplay.ts): not watched, no resume. */
  #preview: boolean;
  /** There was one: where its playhead got to is no place the viewer chose. */
  #previewed = false;
  /** It stands at its end: the next seek is its return to 0, not a place somebody chose. */
  #rewinds = false;

  /** The viewer has played since the page loaded. */
  #played = false;
  #resumeDone = false;
  #resumedAt: number | null = null;
  /** The resume's seek has been checked after the metadata loaded (a seek before it can be dropped). */
  #resumeVerified = true;
  /** The viewer seeked away from the resume point: leave the playhead alone. */
  #viewerSeeked = false;
  #ended = false;
  #durFromServer = false;

  // Server sync
  #synced = false;
  #off = false;
  /** Watch history was turned off: nothing is saved here either. */
  #forgotten = false;
  #triggered = false;
  #unobserve: (() => void) | null = null;
  #blockedUntil = 0;
  #inflight: { post: boolean; rev: number; pos: number } | null = null;
  #again = false;
  #againKeepalive = false;
  #serverRanges: Range[] = [];
  #loadedDirty: boolean;
  #logged = false;
  /** Bumped when the watched ranges grow or the video ends; what the server has acknowledged is #ackRev. */
  #rev = 0;
  #ackRev: number;
  /** The #rev of an end the server was, or will be, told of. */
  #endRev: number | null = null;
  #ackPos: number;
  #len: number;

  constructor(deps: TrackerDeps) {
    this.#d = deps;
    this.#preview = deps.preview === true;
    this.#now = deps.now ?? Date.now;
    this.#wait = deps.wait ?? sleep;
    const { config } = deps;
    this.#server = config.account !== '' && config.endpoint !== '' && config.ref !== '';
    const saved = deps.store.get(deps.mediaKey);
    this.#entry = saved ?? { pos: 0, dur: 0, ranges: [], base: null, dirty: false, at: 0 };
    this.#seenAt = saved?.at ?? -1;
    this.#base = [...this.#entry.ranges];
    this.#loadedDirty = this.#server && this.#entry.dirty;
    this.#ackRev = this.#loadedDirty ? -1 : 0;
    this.#ackPos = this.#entry.pos;
    this.#len = length(this.#base);
  }

  start(): void {
    if (this.#started) return;
    this.#started = true;
    this.#stopped = false;
    const { media } = this.#d;
    for (const type of EVENTS) {
      const handler = () => this.#on(type);
      media.addEventListener(type, handler);
      this.#cleanup.push(() => media.removeEventListener(type, handler));
    }
    if (this.#d.listen) this.#cleanup.push(this.#d.listen({ hidden: () => this.#hidden(), pagehide: () => this.#pagehide() }));
    if (this.#server && !this.#triggered && this.#d.observe) {
      const unobserve = this.#d.observe(() => this.#trigger());
      this.#unobserve = unobserve;
      this.#cleanup.push(unobserve);
    }
    this.#readDuration();
    if (!this.#preview && media.paused === false && !media.ended) { // already playing (autoplay): nothing to resume
      this.#played = true;
      this.#resumeDone = true;
      this.#trigger();
      this.#arm();
    }
  }

  /** The player left the page (a disconnect): save, send a last report, let go of everything. Safe to call twice. */
  stop(): void {
    if (!this.#started) return;
    this.#started = false;
    this.#stopped = true;
    for (const undo of this.#cleanup.splice(0)) undo();
    this.#disarm();
    this.#d.chip?.hide();
    this.#settle();
    this.#save(true);
    this.#flush(true);
  }

  /** The viewer took over a muted autoplay: from here it is their play, resumed like any first play (unless skipResume()). */
  engaged(): void {
    if (!this.#preview) return;
    this.#preview = false;
    this.#previewed = true;
    this.#sample = initialSample();
    const m = this.#d.media;
    if (!m.paused && !m.ended) this.#onPlay();
  }

  // ---- the media's events -------------------------------------------------------------------------------

  #on(type: (typeof EVENTS)[number]): void {
    if (this.#preview) {
      if (type === 'loadedmetadata' || type === 'canplay' || type === 'durationchange') this.#readDuration();
      if (type === 'ended') this.#rewinds = true;
      if (type === 'seeking') this.#rewinds = false;
      return;
    }
    switch (type) {
      case 'timeupdate':
        this.#tick({});
        this.#save(false);
        return;
      case 'seeking':
        if (!this.#played && !this.#rewinds) this.#resumeDone = true; // somebody chose a place before playing (a slider, a link): no resume
        this.#rewinds = false;
        this.#tick({ seeking: true });
        this.#maybeHideChip();
        this.#save(false);
        return;
      case 'seeked':
        this.#tick({ seeking: false, playing: false });
        return;
      case 'loadedmetadata':
      case 'canplay':
        this.#readDuration();
        this.#verifyResume(type === 'canplay');
        return;
      case 'emptied':
        this.#sample = sample(this.#sample, 0, false, true); // a new source: the next sample only sets the position
        return;
      case 'play':
        this.#onPlay();
        return;
      case 'pause':
        if (this.#d.media.ended) return; // `ended` follows and does the work
        this.#settle();
        this.#disarm();
        this.#save(true);
        this.#flush(true);
        return;
      case 'ended':
        this.#onEnded();
        return;
      default:
        this.#readDuration();
    }
  }

  /** One look at the player. `playing` and `seeking` default to what the media says. */
  #tick({ playing, seeking }: { playing?: boolean; seeking?: boolean }): void {
    if (this.#preview) return;
    const m = this.#d.media;
    const time = m.currentTime;
    if (!Number.isFinite(time) || m.readyState < 1) return; // no timeline: a source being swapped reads 0 and must not become the position
    this.#sample = sample(this.#sample, time, playing ?? (!m.paused && !m.ended), seeking ?? m.seeking, m.playbackRate);
    // The position follows the playhead only once the viewer has played: before that a timeupdate at
    // 0 (preload="metadata", a first frame) would wipe the position the first play resumes from.
    if (this.#played) this.#entry.pos = this.#ended ? 0 : resumePosition(Math.round(time * 10), this.#entry.dur);
    const len = length(this.#ranges());
    if (len !== this.#len) { this.#len = len; this.#rev++; }
  }

  /** The last stretch up to now counts, then the open range closes. */
  #settle(): void {
    this.#tick({ playing: true });
    this.#tick({ playing: false });
  }

  #ranges(): Range[] {
    return this.#fit(union(this.#base, sampled(this.#sample)));
  }

  /** Once the server has fixed the duration, nothing past it counts (or the entry would never be covered). */
  #fit(ranges: readonly Range[]): Range[] {
    return bound(this.#durFromServer && this.#entry.dur > 0 ? clip(ranges, this.#entry.dur) : ranges);
  }

  #readDuration(): void {
    const ds = toDs(this.#d.media.duration);
    if (ds !== null && ds > 0 && !this.#durFromServer) this.#entry.dur = ds;
  }

  #onPlay(): void {
    this.#ended = false;
    const first = !this.#played;
    this.#played = true;
    if (first) this.#resume();
    this.#trigger();
    this.#arm();
  }

  #onEnded(): void {
    this.#tick({ playing: true });
    this.#tick({ playing: false });
    this.#ended = true;
    this.#entry.pos = 0;
    // An end is news once. A loop's later ones are only while the server lacks something watched (it
    // credits so many seconds at a time), or, by #needs(), when its position has moved.
    const lacking = this.#synced && added(this.#serverRanges, this.#ranges()).length > 0;
    if (this.#endRev === null || this.#ackRev < this.#endRev || lacking) this.#endRev = ++this.#rev;
    this.#disarm();
    this.#save(true);
    this.#flush(true);
  }

  // ---- resume (plan Q7) ---------------------------------------------------------------------------------

  /** On the page's first play: seek to the saved position in this same task, and show the chip. */
  #resume(): void {
    if (this.#resumeDone) return;
    this.#resumeDone = true;
    if (this.#d.config.resume === false) return; // tracked for an integration only: never seek
    const m = this.#d.media;
    // This tracker may have sat idle since the page loaded while another player of the video was
    // played: resume from what is stored now, not from what was there at construction.
    const stored = this.#d.store.get(this.#d.mediaKey);
    if (stored && stored.at !== this.#seenAt) this.#refresh(stored);
    const pos = this.#entry.pos;
    const dur = this.#entry.dur || toDs(m.duration) || 0;
    if (m.currentTime > MOVED_S && !this.#previewed) return; // somebody already chose a place
    if (pos <= RESUME_AFTER_DS || resumePosition(pos, dur) === 0) return;
    if (!setMediaTime(m, pos / 10)) return; // a plain assignment: the play is already under way
    this.#sample = initialSample(); // the jump is not watching
    this.#resumedAt = pos / 10;
    this.#viewerSeeked = false;
    this.#resumeVerified = m.readyState >= 1; // before the metadata the browser or hls.js may drop it

    this.#d.chip?.show(formatClock(pos / 10), () => this.#startOver());
  }

  /**
   * A link, a chapter or a search hit chose the place: no resume on this page. Called before the
   * seek, which may only happen once the metadata is in (after the first play).
   */
  skipResume(): void {
    this.#resumeDone = true;
  }

  /** A time set before the metadata loaded may have been dropped (hls.js, native HLS in WebKit): once, set it again. */
  #verifyResume(final: boolean): void {
    const m = this.#d.media;
    const at = this.#resumedAt;
    if (at === null || this.#resumeVerified || this.#viewerSeeked) return;
    if (final) this.#resumeVerified = true;
    if (Math.abs(m.currentTime - at) > SEEK_HIDES_S && setMediaTime(m, at)) this.#sample = initialSample();
  }

  #startOver(): void {
    seekMedia(this.#d.media, 0);
    this.#sample = initialSample();
    this.#resumedAt = null;
  }

  #maybeHideChip(): void {
    const chip = this.#d.chip;
    if (this.#resumedAt === null || !chip?.visible) return;
    // The resume's own seek lands within a second of the resume point; anything else is the viewer's.
    if (Math.abs(this.#d.media.currentTime - this.#resumedAt) > SEEK_HIDES_S) {
      this.#viewerSeeked = true;
      chip.hide();
    }
  }

  // ---- the browser's store ------------------------------------------------------------------------------

  #dirty(): boolean {
    if (!this.#server) return false;
    return this.#needs() || (this.#synced ? added(this.#serverRanges, this.#ranges()).length > 0 : this.#loadedDirty);
  }

  #save(force: boolean): void {
    if (this.#forgotten) return;
    const now = this.#now();
    if (!force && now - this.#lastSave < SAVE_MS) return;
    this.#lastSave = now;
    // Joined with what is stored: a stopped tracker, or a second player of the same video, never drops ranges.
    const stored = this.#d.store.get(this.#d.mediaKey);
    // Someone else wrote this video's entry since this tracker last did (another player of the same
    // video that was played, say): a tracker nobody has played takes theirs rather than write its
    // stale position over it.
    if (stored && stored.at !== this.#seenAt && !this.#played) {
      this.#refresh(stored);
      return;
    }
    // Another player's unsent ranges become this tracker's to send: the entry stays dirty until the
    // server's ranges cover them too.
    if (this.#server && stored?.dirty && stored.at !== this.#seenAt) {
      this.#base = bound(union(this.#base, stored.ranges));
      this.#rev++;
    }
    const ranges = this.#fit(union(stored?.ranges ?? [], this.#ranges()));
    this.#d.store.set(this.#d.mediaKey, { ...this.#entry, ranges, dirty: this.#dirty() });
    this.#seenAt = this.#d.store.get(this.#d.mediaKey)?.at ?? this.#seenAt;
  }

  /** Takes another player's newer entry for this video: its position, duration, base and ranges (dirty ones stay to be sent). */
  #refresh(stored: Entry): void {
    this.#seenAt = stored.at;
    this.#entry = { ...this.#entry, pos: stored.pos, dur: stored.dur || this.#entry.dur, base: stored.base ?? this.#entry.base };
    this.#base = bound(union(this.#base, stored.ranges));
    if (this.#server && stored.dirty) this.#rev++;
  }

  // ---- the server ---------------------------------------------------------------------------------------

  /** Something the server hasn't acknowledged: ranges that grew, the end, or a position that moved. */
  #needs(): boolean {
    return this.#rev !== this.#ackRev || Math.abs(this.#entry.pos - this.#ackPos) >= MOVED_DS;
  }

  #nonce(): string {
    return this.#d.nonce?.liveNonce?.() || this.#d.config.nonce;
  }

  #url(): string {
    return progressUrl(this.#d.config.endpoint, this.#d.config.ref);
  }

  #build(): ReportBody {
    // What the server hasn't got: before the first answer, everything.
    const uncovered = this.#synced ? added(this.#serverRanges, this.#ranges()) : this.#ranges();
    return reportBody({ base: this.#entry.base, position: this.#entry.pos, duration: this.#entry.dur, ranges: uncovered, ended: this.#ended });
  }

  /** The first sync: the player is near, or it was played, whichever comes first. */
  #trigger(): void {
    if (!this.#server || this.#triggered) return;
    this.#triggered = true;
    this.#unobserve?.(); // one sync is enough: the viewport no longer matters
    this.#unobserve = null;
    this.#flush(false);
  }

  /** The 60 s timer: only while playing, and only a POST when the ranges grew (or a sync still waits). */
  #arm(): void {
    if (!this.#server || this.#timer !== null || this.#off) return;
    this.#timer = setTimeout(() => {
      this.#timer = null;
      const m = this.#d.media;
      if (m.paused || m.ended || !this.#started) return;
      this.#tick({});
      this.#save(true);
      if (!this.#synced || this.#rev !== this.#ackRev) this.#flush(false);
      this.#arm();
    }, SYNC_MS);
  }

  #disarm(): void {
    if (this.#timer !== null) clearTimeout(this.#timer);
    this.#timer = null;
  }

  #hidden(): void {
    if (!this.#started) return;
    this.#tick({});
    this.#save(true);
    this.#flush(true);
  }

  #pagehide(): void {
    if (!this.#started) return;
    this.#tick({});
    this.#save(true);
    if (!this.#server || this.#off || !this.#needs() || this.#now() < this.#blockedUntil) return;
    const out = this.#inflight;
    if (out?.post && out.rev === this.#rev && Math.abs(out.pos - this.#entry.pos) < MOVED_DS) return; // that POST has all of it
    sendBeacon(this.#url(), this.#nonce(), this.#build(), this.#d.beacon);
  }

  /**
   * Starts a request if one is due: a POST when something is unacknowledged, a GET for the first
   * sync otherwise (never as the page is leaving: `keepalive`). One at a time: a trigger that finds
   * one in flight is remembered and runs once when it ends.
   */
  #flush(keepalive: boolean): void {
    if (!this.#server || this.#off) return;
    if (!this.#played) { // an idle tracker sends what another player left, not what it loaded
      const stored = this.#d.store.get(this.#d.mediaKey);
      if (stored && stored.at !== this.#seenAt) this.#refresh(stored);
    }
    if (this.#inflight) {
      this.#again = true;
      this.#againKeepalive ||= keepalive;
      return;
    }
    if (this.#now() < this.#blockedUntil) return;
    const post = this.#needs();
    if (!post && (this.#synced || keepalive)) return;
    void this.#send(post, keepalive);
  }

  async #send(post: boolean, keepalive: boolean): Promise<void> {
    const rev = this.#rev;
    const pos = this.#entry.pos;
    const body = post ? this.#build() : null;
    const url = this.#url();
    const first = this.#nonce();
    this.#inflight = { post, rev, pos };
    let out = await request(url, first, body, { fetcher: this.#d.fetcher, keepalive });
    if (!out.ok && out.failure.kind === 'nonce') out = await this.#renewed(url, body, first, out, keepalive);
    this.#inflight = null;
    if (!out.ok && out.failure.kind === 'off') this.#forget(); // the player may be gone, but what it saved isn't
    if (this.#stopped) { // the player is gone: nothing to adopt or write, and no follow-up
      this.#again = false;
      this.#againKeepalive = false;
      return;
    }
    this.#settled(out, post, rev, pos, keepalive);
    if (this.#again) {
      const leaving = this.#againKeepalive;
      this.#again = false;
      this.#againKeepalive = false;
      this.#flush(leaving);
    }
  }

  /** Watch history was turned off: no more reports, and nothing left here that a later page could send. */
  #forget(): void {
    this.#off = true;
    this.#forgotten = true;
    this.#disarm();
    this.#d.store.remove(this.#d.mediaKey);
  }

  /** FluentCommunity renews its REST nonce in its SPA: once, ask it to, wait, and go again with the new one. */
  async #renewed(url: string, body: ReportBody | null, first: string, out: Outcome, keepalive: boolean): Promise<Outcome> {
    const { liveNonce, renew } = this.#d.nonce ?? {};
    if (!liveNonce || !renew) return out;
    renew();
    await this.#wait(NONCE_RETRY_MS);
    const renewed = liveNonce();
    if (!renewed || renewed === first) return out; // FC renewed nothing: the same nonce fails the same way
    return request(url, renewed, body, { fetcher: this.#d.fetcher, keepalive });
  }

  #settled(out: Outcome, post: boolean, rev: number, pos: number, keepalive: boolean): void {
    if (out.ok) {
      this.#adopt(out.reply, post, rev, pos);
      this.#tell({ media: this.#d.mediaKey, ok: true, watched: out.reply.watched / 10, duration: out.reply.duration / 10 });
      return;
    }
    const { failure } = out;
    // Saved later (this page, or the next load with a new reference): say so. A 400 never will be.
    // Final: nothing more is sent from this page (the cases below that turn the tracker off).
    const final = failure.kind === 'stop' || failure.kind === 'off' || (failure.kind === 'nonce' && !keepalive);
    if (failure.kind !== 'drop') this.#tell(final ? { media: this.#d.mediaKey, ok: false, final: true } : { media: this.#d.mediaKey, ok: false });
    switch (failure.kind) {
      case 'nonce':
        if (keepalive) { // sent as the page was leaving: the nonce may just be old, the next trigger tries again
          this.#blockedUntil = this.#now();
          return;
        }
        // falls through: still refused after the one retry
      case 'stop':
        this.#off = true; // the entry stays dirty (nothing was acknowledged): the next load, with a new reference, sends it
        this.#disarm();
        this.#save(true);
        return;
      case 'off':
        return; // #forget() has run
      case 'drop':
        this.#off = true;
        this.#disarm();
        if (!this.#logged) {
          this.#logged = true;
          this.#d.log?.(`Cueflag: the server refused this video's progress report (${failure.status}); progress stays in this browser.`);
        }
        this.#entry.base = null;
        this.#serverRanges = [];
        this.#synced = false;
        this.#loadedDirty = false;
        this.#ackRev = rev;
        this.#ackPos = pos;
        this.#save(true);
        return;
      default:
        this.#blockedUntil = this.#now() + failure.retryAfter * 1000;
    }
  }

  /** The page hears what the server answered (lib/progress-event.ts). A listener that throws doesn't stop the tracker. */
  #tell(detail: ProgressDetail): void {
    try { this.#d.media.dispatchEvent(progressEvent(detail)); } catch { /* not ours to handle */ }
  }

  /** The server's row: its version, its ranges joined to ours, its position unless the viewer has played since load. */
  #adopt(reply: ProgressReply, post: boolean, rev: number, pos: number): void {
    this.#entry.base = reply.version;
    this.#serverRanges = reply.ranges;
    this.#base = bound(union(this.#base, reply.ranges));
    if (reply.duration > 0) {
      this.#entry.dur = reply.duration;
      this.#durFromServer = true;
    }
    if (post) {
      this.#ackRev = rev;
      this.#ackPos = pos;
    }
    if (!this.#played && !this.#ended) {
      this.#entry.pos = resumePosition(reply.position, this.#entry.dur);
      this.#ackPos = this.#entry.pos;
    }
    this.#synced = true;
    this.#loadedDirty = false;
    this.#len = length(this.#ranges()); // the server's ranges are not the viewer's doing
    this.#save(true);
  }
}

/** The media's tracker, made once: a controller that reconnects (an SPA) carries on with the same one. */
export function trackerFor<K extends object>(map: WeakMap<K, ProgressTracker>, media: K, create: () => ProgressTracker): ProgressTracker {
  let tracker = map.get(media);
  if (!tracker) map.set(media, tracker = create());
  return tracker;
}
