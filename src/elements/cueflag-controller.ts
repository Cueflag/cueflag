import { UIElement, selectPlayback, selectTextTrack, selectTime, type PropertyValues, type TextTrackHandle } from '@videojs/html';
import { PlayerController } from './player';
import { MEDIA, PLAYER } from '../lib/player-tag';
import { parseConfig, type CueflagConfig } from '../lib/config';
import { PlayerRegistry } from '../lib/registry';
import { chaptersWithin } from '../lib/chapters';
import { rewindSteps } from '../lib/ending';
import { endedEvent, justEnded } from '../lib/ended';
import { claimsPreload, precedesInDocument } from '../lib/preload';
import { nameSwitch, readNameState, type NameSource } from '../lib/name';
import { seekAndPlay, seekMedia, type PlayableMedia } from '../lib/seek';
import { refreshTokens, type RefreshOptions } from '../lib/tokens';
import { wirePoster } from './poster';
import { SignedPlayback, type SignedMedia } from './signed-playback';
import { createNotice } from './signed-notice';
import { ProgressStore } from '../lib/progress-store';
import { ProgressTracker, trackerFor, type TrackedMedia } from './progress';
import { Autoplay, type AutoplayMedia } from './autoplay';
import { ViewerChoices, type PacedMedia } from './viewer-choices';
import { claimMoment, listenForMoments, showPlayer, startAt, type StartMedia } from './moments';
import { calmErrorFocus } from './error-focus';
import { isEmbed, isWaiting, startEmbed, type EmbedMedia } from './embed';
import { createResumeChip } from './resume-chip';
import { CaptionsTrack } from './captions-track';
import { Unstick, type StickableMedia } from './unstick';
import { pageConsent, wireAnalytics } from './analytics';
import { createSticky, findPlayButton, mostRecent, StickyMap, stickyAware, type Sticky, type StickyMedia } from './sticky';

const players = new PlayerRegistry<CueflagController>();
/** One per signed media element, so a controller that reconnects carries on with the same source. */
const signedPlaybacks = new WeakMap<HTMLElement, SignedPlayback>();

/** One per player's media element, so a controller that reconnects (an SPA) carries on with the same progress. */
const trackers = new WeakMap<HTMLElement, ProgressTracker>();
/** One per player's media element, so a player moved in the page doesn't start by itself again. */
const autoplays = new WeakMap<HTMLElement, Autoplay>();
/** One sticky mini player per player wrapper: a second controller for it stops the first one's. */
const stickies = new StickyMap();
/** One browser store per site and account: players on the page share it. */
const progressStores = new Map<string, ProgressStore>();

function progressStore(site: string, account: string): ProgressStore {
  const key = `${site}:${account}`;
  let store = progressStores.get(key);
  if (!store) progressStores.set(key, store = new ProgressStore({ site, account }));
  return store;
}

/** Calls `near` once the player is within 200 px of the viewport. Without IntersectionObserver: never (the first play syncs). */
function observeNear(target: Element) {
  return (near: () => void): (() => void) => {
    if (typeof IntersectionObserver === 'undefined') return () => {};
    const observer = new IntersectionObserver((entries) => {
      if (entries.some((e) => e.isIntersecting)) near();
    }, { rootMargin: '200px' });
    observer.observe(target);
    return () => observer.disconnect();
  };
}

/** Calls `seen` once a quarter of the player is in view. Without IntersectionObserver: never (it waits for the viewer). */
function observeSeen(target: Element) {
  return (seen: () => void): (() => void) => {
    if (typeof IntersectionObserver === 'undefined') return () => {};
    const observer = new IntersectionObserver((entries) => {
      if (!entries.some((e) => e.isIntersecting && e.intersectionRatio >= 0.25)) return;
      observer.disconnect();
      seen();
    }, { threshold: [0.25] });
    observer.observe(target);
    return () => observer.disconnect();
  };
}

/** The tab going hidden, and the page being left (pagehide: also a bfcache navigation). */
function listenLeave({ hidden, pagehide }: { hidden: () => void; pagehide: () => void }): () => void {
  const visibility = () => { if (document.visibilityState === 'hidden') hidden(); };
  document.addEventListener('visibilitychange', visibility);
  window.addEventListener('pagehide', pagehide);
  return () => {
    document.removeEventListener('visibilitychange', visibility);
    window.removeEventListener('pagehide', pagehide);
  };
}

/**
 * On a FluentCommunity portal page: its live REST nonce (FC renews it in its SPA) and the way to ask
 * for a new one, for refreshTokens()'s one retry. Nothing elsewhere.
 */
function fcNonce(): Pick<RefreshOptions, 'liveNonce' | 'renew'> {
  const rest = () => (window as unknown as { fluentComAdmin?: { rest?: { nonce?: unknown } } }).fluentComAdmin?.rest;
  if (!rest()) return {};
  return {
    liveNonce: () => {
      const nonce = rest()?.nonce;
      return typeof nonce === 'string' ? nonce : '';
    },
    renew: () => document.dispatchEvent(new CustomEvent('fcom_renew_rest_nonce')),
  };
}

/** Calls `wake` when the page may have slept: the tab visible again, back from the bfcache, or back online. */
function watchPage(wake: () => void): () => void {
  const visible = () => {
    if (document.visibilityState === 'visible') wake();
  };
  const woke = () => wake();
  document.addEventListener('visibilitychange', visible);
  window.addEventListener('pageshow', woke);
  window.addEventListener('online', woke);
  return () => {
    document.removeEventListener('visibilitychange', visible);
    window.removeEventListener('pageshow', woke);
    window.removeEventListener('online', woke);
  };
}

const isCaptions = (t: { kind: string }): boolean => t.kind === 'captions' || t.kind === 'subtitles';

/**
 * Applies the server's config to the player it sits in: chapters, captions on,
 * back to start at the end, pausing other players when this one starts, and a
 * fallback name for the player when the title it is labelled by is empty.
 */
export class CueflagController extends UIElement {
  readonly #store = new PlayerController(this);
  readonly #playback = new PlayerController(this, selectPlayback);
  readonly #tracks = new PlayerController(this, selectTextTrack);
  readonly #time = new PlayerController(this, selectTime);

  #config: CueflagConfig = parseConfig(null);
  /** False until the server's config has been read: no side effects run on the defaults. */
  #configRead = false;
  /** The chapters track this element added; removed again when it disconnects. */
  #chapters: TextTrackHandle | null = null;
  #captionsApplied = false;
  /** Our captions were showing when the player was taken off the page: show them again once they're back. */
  #captionsBack = false;
  /** The captions this player loads itself while connected (a video that isn't on Mux), else null. */
  #captions: CaptionsTrack | null = null;
  #wasPaused = true;
  #wasEnded = false;
  /** The container named by a <media-title>; kept across reconnects within the same player. */
  #name: { container: Element; title: Element; titleId: string; source: NameSource } | null = null;
  #nameWatch: MutationObserver | null = null;
  /** No container is labelled by a title (hide mode): stop looking. */
  #noTitleName = false;
  /** This player's signed playback while connected (Phase 4), else null. */
  #signed: SignedPlayback | null = null;
  /** This player's progress and resume while connected (Phase 2), else null. */
  #progress: ProgressTracker | null = null;
  /** This player's muted autoplay while connected, else null. */
  #autoplay: Autoplay | null = null;
  /** The viewer's speed and captions, while connected and the site remembers them, else null. */
  #choices: ViewerChoices | null = null;
  /** Frees this player's video when it is loaded, playing and not moving, while connected; null for YouTube and Vimeo. */
  #unstick: Unstick | null = null;
  /** This viewer's captions choice from another video, read once; null: none, so the player's own setting. */
  #captionsWanted: boolean | null = null;
  /** Undoes the error dialog's quieter focus. */
  #calm: (() => void) | null = null;
  /** Undoes a YouTube or Vimeo video's set-up. */
  #embed: (() => void) | null = null;
  /** What the viewer asked of that video before its code had come: to play from a time (a chapter, a transcript line), or to play. */
  #askedFor: number | (() => void) | null = null;
  /** Undoes the wait to stand at a linked moment. */
  #startAt: (() => void) | null = null;
  /** Loop and back to start: the media has fired `ended` and hasn't moved since; and its listeners' undo. */
  #atEnd = false;
  #stopEnd: (() => void) | null = null;
  #poster: (() => void) | null = null;
  /** This player's sticky mini player while connected (Phase 2, Task 11), else null. */
  #sticky: Sticky | null = null;
  /** This player's Mux Data insertion while connected (Phase 2, Task 12), else null. */
  #analytics: (() => void) | null = null;

  override connectedCallback(): void {
    super.connectedCallback();
    if (this.destroyed) return;
    const script = this.querySelector('script[type="application/json"]');
    const ready = !!script || document.readyState !== 'loading';
    if (ready) {
      this.#readConfig(script);
    } else {
      // Connected before the parser reached our children: read them once it has.
      // Until then #configRead stays false, so the defaults never act.
      document.addEventListener('DOMContentLoaded', () => {
        this.#readConfig(this.querySelector('script[type="application/json"]'));
        if (this.isConnected) this.#configured();
        this.requestUpdate();
      }, { once: true });
    }
    // Moved into another <video-player> (an SPA reusing the element): manage that one's container.
    const player = this.closest(PLAYER);
    if (!this.#name || !player?.contains(this.#name.container)) {
      this.#name = null;
      this.#noTitleName = false;
    }
    players.add(this);
    if (ready) this.#configured();
    // Re-add the chapters track when the element is moved or re-inserted.
    this.requestUpdate();
  }

  override disconnectedCallback(): void {
    players.delete(this);
    this.#autoplay?.stop();
    this.#autoplay = null;
    this.#stopEnd?.();
    this.#poster?.();
    this.#poster = null;
    this.#unstick?.stop();
    this.#unstick = null;
    this.#calm?.();
    this.#calm = null;
    this.#embed?.();
    this.#embed = null;
    this.#choices?.stop();
    this.#choices = null;
    this.#startAt?.();
    this.#startAt = null;
    // An SPA took the player away: no timer, request or listener of the signed playback outlives it.
    this.#signed?.stop();
    this.#signed = null;
    // Saved, and a last report sent with keepalive: the next page's progress starts from it.
    this.#progress?.stop();
    this.#progress = null;
    // Unstuck, its observer, listeners and title bar gone, and no longer the most recent player.
    this.#stopSticky();
    // No consent subscription or observer outlives it. A <mux-data> already in the player goes with the player.
    this.#stopAnalytics();
    // An app track stays until it's removed, so take ours with us; otherwise a
    // reconnect (an SPA swapping the page back in) would add a second one.
    this.#chapters?.remove();
    this.#chapters = null;
    if (this.#captions?.added) {
      this.#captionsBack = this.#tracks.value?.textTrackList.some((t) => isCaptions(t) && t.mode === 'showing') ?? false;
    }
    this.#captions?.stop();
    this.#captions = null;
    this.#nameWatch?.disconnect();
    this.#nameWatch = null;
    super.disconnectedCallback();
  }

  #readConfig(script: Element | null): void {
    this.#config = parseConfig(script?.textContent);
    this.#configRead = true;
  }

  /**
   * Once the config is read. A YouTube or Vimeo element's code comes a moment later, and until then it
   * has none of a video's properties (`paused` isn't even false): the rest waits for it.
   */
  #configured(): void {
    const media = this.media;
    this.#embed?.();
    this.#embed = null;
    if (!media || !isEmbed(media)) return this.#setUp();
    const start = this.closest(PLAYER)?.querySelector<HTMLElement>('.cueflag-embed-start') ?? null;
    this.#embed = startEmbed(media as EmbedMedia, start, {
      label: this.#config.label,
      ready: () => {
        this.#setUp();
        const asked = this.#askedFor;
        this.#askedFor = null;
        if (typeof asked === 'function') asked();
        if (typeof asked !== 'number') return;
        this.skipResume();
        seekMedia(media as unknown as PlayableMedia, asked);
      },
      failed: () => this.#showFailure(start),
    });
  }

  /** The code of a YouTube or Vimeo video's element couldn't be loaded: says so, in the words a player that never starts has. */
  #showFailure(start: HTMLElement | null): void {
    const player = this.closest<HTMLElement>(PLAYER);
    const box = player?.querySelector('media-container');
    const text = player?.dataset.cueflagFallback;
    if (!box || !text || box.querySelector('.cueflag-embed-failed')) return;
    const note = document.createElement('p');
    note.className = 'cueflag-embed-failed';
    note.setAttribute('role', 'status');
    note.textContent = text;
    start?.setAttribute('disabled', '');
    box.append(note);
  }

  /** A signed player's source first (its whole `source`, before anything can load it), then the preload claim. */
  #setUp(): void {
    this.#makeAutoplay(); // first: progress and the mini player ask whether what plays is the viewer's
    this.#startSigned();
    this.#startProgress();
    this.#startSticky();
    this.#startEnd(); // after both: it acts on the same `ended`, last
    this.#poster?.();
    this.#poster = this.media ? wirePoster(this.media as HTMLMediaElement, this.closest(PLAYER)?.querySelector('media-poster')) : null;
    this.#startAnalytics();
    this.#startCaptions();
    this.#startUnstick();
    this.#calm?.();
    const shell = this.closest<HTMLElement>(PLAYER);
    this.#calm = shell && calmErrorFocus(shell);
    this.#startChoices();
    this.#claimPreload();
    const moment = this.#config.live ? null : claimMoment(this.closest<HTMLElement>('.cueflag'));
    if (moment !== null) {
      this.startAt(moment);
      showPlayer(this.closest<HTMLElement>('.cueflag'));
    }
    this.#startAutoplay();
  }

  /** The speed and captions this viewer chose in another video. */
  #startChoices(): void {
    const media = this.media;
    const player = this.closest(PLAYER);
    this.#choices?.stop();
    this.#choices = null;
    if (!this.#config.remember || this.#config.live || !media || !player) return;
    this.#choices = new ViewerChoices({
      media: media as unknown as PacedMedia,
      player,
      storage: () => window.localStorage,
      captionsShowing: () => {
        const tracks = this.#tracks.value?.textTrackList.filter(isCaptions) ?? [];
        return tracks.length ? tracks.some((t) => t.mode === 'showing') : null;
      },
      captionsChosen: () => { this.#captionsApplied = true; }, // from here on they are as the viewer leaves them
      preview: () => this.#autoplay?.active === true,
    });
    this.#captionsWanted = this.#choices.captions;
    this.#choices.start();
  }

  /** Muted autoplay (elements/autoplay.ts): only when the config asks, and never for a viewer who asks for less motion. */
  #makeAutoplay(): void {
    const media = this.media;
    const player = this.closest(PLAYER);
    if (!this.#config.autoplay || !media || !player) return;
    let autoplay = autoplays.get(media);
    if (!autoplay) {
      if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return;
      autoplay = new Autoplay({
        media: media as unknown as AutoplayMedia,
        player,
        loop: this.#config.loop,
        observe: observeSeen(player),
        engaged: (how) => {
          // Looked up: the controller may have been replaced since (an SPA).
          const controller = player.querySelector('cueflag-controller');
          if (controller instanceof CueflagController) controller.#engaged(how);
        },
      });
      autoplays.set(media, autoplay);
    }
    this.#autoplay = autoplay;
  }

  /** Captions the stream doesn't bring (elements/captions-track.ts): in the menu once the video plays. */
  #startCaptions(): void {
    const config = this.#config.captionsTrack;
    const media = this.media as HTMLMediaElement | null;
    this.#captions?.stop();
    this.#captions = null;
    if (!config || this.#config.live || !media) return;
    this.#captions = new CaptionsTrack(media, config, {
      hasCaptions: () => this.#tracks.value?.textTrackList.some(isCaptions) ?? false,
      add: (track) => {
        const handle = this.#store.value?.addTextTrack({ kind: 'captions', ...track });
        return handle ? () => handle.remove() : null;
      },
      locales: [document.documentElement.lang, navigator.language].filter(Boolean),
    });
    this.#captions.start();
  }

  /** A video that is loaded and playing but doesn't move (elements/unstick.ts). YouTube and Vimeo run their own players. */
  #startUnstick(): void {
    const media = this.media;
    this.#unstick?.stop();
    this.#unstick = media && !isEmbed(media) ? new Unstick(media as unknown as StickableMedia) : null;
    this.#unstick?.start();
  }

  #startAutoplay(): void {
    const autoplay = this.#autoplay;
    const media = this.media;
    if (!autoplay || !media) return;
    if (media.localName.includes('-') && !media.matches(':defined')) { // `muted` set now would hide the element's own
      void customElements.whenDefined(media.localName).then(() => {
        if (this.isConnected && this.#autoplay === autoplay) autoplay.start();
      });
      return;
    }
    autoplay.start();
  }

  /** The viewer took over the muted autoplay: it is a play like any other from here. */
  #engaged(how: 'play' | 'seek'): void {
    if (how === 'seek') this.#progress?.skipResume();
    // After the click or key that did it has acted: it may be a pause, which resumes nothing and stops no other player.
    setTimeout(() => {
      if (!this.isConnected) return;
      this.#progress?.engaged();
      this.#sticky?.engaged();
      this.#choices?.apply();
      const media = this.media as HTMLMediaElement | null;
      if (media?.paused === false && this.#config.pauseOthers) players.others(this).forEach((p) => p.pausePlayback());
    }, 0);
  }

  /**
   * What follows the end: Loop (a muted autoplay loops natively and has none), or back to start. Not
   * before both the media's own `ended`, whose listeners above settle progress and the signed source,
   * and the store's, which cueflag:ended goes by: either can be first. In WebKit the store's is, and a
   * seek made then cancels the media's event.
   */
  #startEnd(): void {
    this.#stopEnd?.();
    const media = this.media as HTMLMediaElement | null;
    if (!(this.#config.loop || this.#config.backToStart) || this.#config.live || !media) return;
    const ended = () => { this.#atEnd = true; if (this.#wasEnded) this.#afterEnd(); };
    const seeking = () => { this.#atEnd = false; };
    media.addEventListener('ended', ended);
    media.addEventListener('seeking', seeking);
    this.#stopEnd = () => {
      media.removeEventListener('ended', ended);
      media.removeEventListener('seeking', seeking);
      this.#atEnd = false;
      this.#stopEnd = null;
    };
  }

  #afterEnd(): void {
    this.#atEnd = false;
    const store = this.#store.value;
    if (this.#config.loop) {
      seekAndPlay(store, 0);
      return;
    }
    const paused = (this.media as HTMLMediaElement | null)?.paused === true;
    for (const step of rewindSteps(false, { ended: true, paused })) {
      if (step === 'pause') {
        try { store?.pause(); } catch { /* detached meanwhile */ }
      } else {
        store?.seek(0).catch(() => {});
      }
    }
  }

  /**
   * Mux Data (Phase 2 Task 12, R9/R10): PHP prints `<mux-data>` inert in a template. It is inserted
   * once the player is within 200 px of the viewport or played, and consent allows; see startAnalytics().
   */
  #startAnalytics(): void {
    this.#stopAnalytics();
    const player = this.closest(PLAYER);
    if (!player) return;
    this.#analytics = wireAnalytics({
      player,
      media: this.media,
      wrapper: this.closest<HTMLElement>('.cueflag'),
      muxDataConsent: this.#config.muxDataConsent,
      consent: pageConsent(),
      observeNear,
    });
  }

  #stopAnalytics(): void {
    this.#analytics?.();
    this.#analytics = null;
  }

  /**
   * The sticky mini player (Phase 2 plan Task 11): only when the config has `sticky` (PHP prints it,
   * and `data-cueflag-sticky` on the wrapper, when the setting is on for this player). CSS does the
   * rest; nothing moves.
   */
  #startSticky(): void {
    const config = this.#config.sticky;
    const media = this.media;
    const player = this.closest(PLAYER);
    const wrapper = this.closest<HTMLElement>('.cueflag');
    if (!config || !media || !player || !wrapper) return;
    this.#stopSticky();
    const label = this.#config.label;
    const sticky = createSticky({
      wrapper,
      media: media as unknown as StickyMedia,
      strings: config.i18n,
      label: () => player.querySelector('media-title')?.textContent?.trim() || label,
      playButton: () => findPlayButton(player),
      container: () => player.querySelector<HTMLElement>('media-container'),
      recent: mostRecent,
      expired: stickies.isExpired(wrapper),
      preview: () => this.#autoplay?.active === true,
    });
    stickies.replace(wrapper, sticky); // stops another controller's for the same wrapper (an SPA that kept it)
    this.#sticky = sticky;
  }

  #stopSticky(): void {
    const sticky = this.#sticky;
    if (!sticky) return;
    sticky.stop();
    this.#sticky = null;
    const wrapper = this.closest<HTMLElement>('.cueflag');
    if (wrapper) stickies.release(wrapper, sticky);
  }

  /**
   * Resume and progress (Phase 2): the config's `progress`, never for live, with the player's media
   * key (`data-cueflag-media`). One tracker per media element; it syncs for a member with a
   * reference and keeps the browser's store for everyone.
   */
  #startProgress(): void {
    const config = this.#config.progress;
    const media = this.media;
    const player = this.closest(PLAYER);
    const key = this.closest<HTMLElement>('.cueflag')?.dataset.cueflagMedia ?? '';
    if (!config || this.#config.live || !media || !player || key === '') return;
    // Nothing may be in front of a service's own player (YouTube's rules): there the note goes under it.
    const framed = player.querySelector('.cueflag-embed') && player.parentElement;
    const container = framed || (player.querySelector('media-container') ?? media.parentElement ?? media);
    const tracker = trackerFor(trackers, media, () => new ProgressTracker({
      media: media as unknown as TrackedMedia,
      mediaKey: key,
      config,
      preview: this.#autoplay?.active === true,
      store: progressStore(config.site, config.account),
      chip: createResumeChip(container, config.i18n, framed ? { focusOn: () => player.querySelector<HTMLElement>('media-container') } : {}),
      observe: observeNear(player),
      listen: listenLeave,
      nonce: fcNonce(),
      log: (message) => console.warn(message),
    }));
    this.#progress = tracker;
    tracker.start();
  }

  /**
   * Signed playback (Phase 4): only for a <mux-video>, or a private Bunny video's <hlsjs-video>, that
   * PHP printed signed (no src) with a signed config that parsed. Anything else gets no source from here: never an unsigned URL (R2).
   */
  #startSigned(): void {
    const signed = this.#config.signed;
    const media = this.media;
    const tag = signed?.provider === 'bunny' ? 'hlsjs-video' : 'mux-video';
    if (!signed || !media || media.localName !== tag || !media.hasAttribute('data-cueflag-signed')) return;
    if (!media.matches(':defined')) {
      // A `source` set now would be a plain property that hides the element's own once it upgrades.
      void customElements.whenDefined(tag).then(() => {
        if (this.isConnected && !this.#signed) this.#startSigned();
      });
      return;
    }
    let playback = signedPlaybacks.get(media);
    if (!playback) {
      const container = this.closest(PLAYER)?.querySelector('media-container') ?? media.parentElement ?? media;
      const { endpoint, ref, nonce } = signed;
      playback = new SignedPlayback(media as unknown as SignedMedia, signed.playbackId, signed.tokens, endpoint !== '' && ref !== '', this.#config.live, {
        fetchTokens: (signal) => refreshTokens(endpoint, ref, nonce, { signal, timeoutMs: 15_000, provider: signed.provider, ...fcNonce() }),
        notice: stickyAware(createNotice(container, signed.i18n), this.closest<HTMLElement>('.cueflag'), stickies),
        watchPage,
      }, signed.provider);
      signedPlaybacks.set(media, playback);
    }
    this.#signed = playback;
    playback.start();
  }

  /**
   * While the title the container is labelled by is empty (the Mux asset has none, or it hasn't
   * resolved yet), name the container with the config's label instead, and switch back as soon
   * as the title has text. Hide mode prints an aria-label and no title: nothing to do there.
   */
  #watchName(): void {
    if (!this.#name) {
      const container = this.closest(PLAYER)?.querySelector('media-container[data-cueflag-title], media-container[aria-labelledby]');
      const state = container ? readNameState(container.getAttribute('aria-labelledby'), container.getAttribute('data-cueflag-title')) : null;
      const root = container?.getRootNode() as Document | ShadowRoot | undefined;
      const title = state ? root?.getElementById?.(state.titleId) : null;
      if (!container || !state || !title) {
        this.#noTitleName = true;
        return;
      }
      container.setAttribute('data-cueflag-title', state.titleId); // so a later controller can find it labelled
      this.#name = { container, title, titleId: state.titleId, source: state.source };
    }
    if (!this.#nameWatch) {
      this.#nameWatch = new MutationObserver(() => this.#syncName());
      this.#nameWatch.observe(this.#name.title, { childList: true, characterData: true, subtree: true });
    }
    this.#syncName();
  }

  #syncName(): void {
    const name = this.#name;
    if (!name) return;
    const next = nameSwitch(name.title.textContent, name.source);
    if (next === 'label') {
      name.container.removeAttribute('aria-labelledby');
      name.container.setAttribute('aria-label', this.#config.label);
    } else if (next === 'title') {
      name.container.removeAttribute('aria-label');
      name.container.setAttribute('aria-labelledby', name.titleId);
    }
    if (next) name.source = next;
    // A controller moved in from another player brings its own label.
    if (name.source === 'label' && name.container.getAttribute('aria-label') !== this.#config.label) {
      name.container.setAttribute('aria-label', this.#config.label);
    }
  }

  /** This player's media element, if it has one yet. */
  get media(): HTMLElement | null {
    return this.closest(PLAYER)?.querySelector<HTMLElement>(MEDIA) ?? null;
  }

  /**
   * PHP prints preload="none" on every player: the first Cueflag player in document order
   * switches its media to "metadata" here, so it shows its duration and chapters before playing.
   * Controllers connect in document order as the page upgrades, so the first one sees no player
   * before it. Only "none" is raised: an author's or another script's choice stays.
   * A player inserted later above one already connected (an SPA, say) claims "metadata" too, and
   * the earlier claim isn't taken back, so two players preload: an accepted bandwidth edge case.
   */
  #claimPreload(): void {
    const media = this.media;
    if (!media || media.getAttribute('preload') !== 'none' || isEmbed(media)) return; // YouTube and Vimeo load nothing before the viewer plays them
    const others = players.others(this).map((p) => p.media).filter((m): m is HTMLElement => !!m);
    if (claimsPreload<Node>(media, others, precedesInDocument)) media.setAttribute('preload', 'metadata');
  }

  /** Pauses this player if it's playing. Never throws: a store not attached to media yet would. */
  pausePlayback(): void {
    const store = this.#store.value;
    if (!store?.target || store.paused) return;
    try { store.pause(); } catch { /* detached or destroyed meanwhile */ }
  }

  /**
   * Plays, from where the viewer left off: a playlist's video was chosen. `wanted` says whether it
   * still is, for a source that takes a moment.
   */
  play(wanted: () => boolean = () => true): void {
    const media = this.media as HTMLMediaElement | null;
    if (!media) return;
    if (isWaiting(media)) {
      this.#askedFor = () => this.play(wanted);
      return;
    }
    const play = (tries: number): void => {
      if (!this.isConnected || !wanted()) return;
      new Promise((done) => { done(media.play()); }).catch((error: unknown) => {
        // Its stream was still being attached, which stops a play: again, once it is. Refused by the browser: the viewer presses play.
        if (tries > 1 && (error as { name?: unknown } | null)?.name === 'AbortError') setTimeout(() => { if (media.paused) play(tries - 1); }, 50);
      });
    };
    play(4);
  }

  /** A seek chose the place (a chapter, a link, a search hit): the page's first play must not resume over it. */
  skipResume(): void {
    this.#autoplay?.engage('seek');
    this.#progress?.skipResume();
    this.#startAt?.(); // a linked moment not reached yet gives way too
    this.#startAt = null;
  }

  /**
   * Seeks to `time` and plays, for search, transcripts and timestamps. Both in the same task, as the
   * chapter menu does: iOS Safari keeps the user gesture only then. Never scrolls the page.
   * False when the player's store isn't ready yet (or the time isn't a number): nothing was done.
   */
  seekTo(time: number): boolean {
    this.skipResume();
    if (isWaiting(this.media)) { // its code comes in a moment, and with it something to play
      if (!Number.isFinite(time)) return false;
      this.#askedFor = time;
      return true;
    }
    return seekAndPlay(this.#store.value, time);
  }

  /** Stands at `time` without playing it (a link to a moment): the viewer presses play. */
  startAt(time: number): void {
    const media = this.media;
    if (!media || !Number.isFinite(time)) return;
    this.skipResume();
    if (media.getAttribute('preload') === 'none' && !isEmbed(media)) media.setAttribute('preload', 'metadata'); // to have a place to stand
    this.#startAt = startAt(media as unknown as StartMedia, time);
  }

  protected override update(changed: PropertyValues): void {
    super.update(changed);
    if (!this.#configRead) return;
    const store = this.#store.value;
    if (!store || !this.isConnected) return;

    // Wait for the duration, then add only the chapters that start inside the video
    // (the menu hides the rest through the same helper). With preload="none" that
    // is once playback starts.
    if (!this.#chapters && !this.#config.live && this.#config.chapters.length) {
      const cues = chaptersWithin(this.#config.chapters, this.#time.value?.duration ?? 0);
      if (cues.length) {
        this.#chapters = store.addTextTrack({ kind: 'chapters', label: 'Chapters', cues });
      }
    }

    // From the first update, not once the media loads: a preload="none" player loads nothing
    // until it plays, and would have no name until then. The title, once it has text, wins back.
    if (!this.#nameWatch && !this.#noTitleName) this.#watchName();

    const tracks = this.#tracks.value;
    const captionsOn = this.#captionsApplied ? false : this.#captionsWanted ?? this.#config.captionsDefault;
    if ((this.#captionsBack || captionsOn) && tracks?.textTrackList.some(isCaptions)) {
      store.toggleSubtitles(true);
      this.#captionsBack = false;
      this.#captionsApplied = true; // once: never fight a viewer who turns them off
    }

    const playback = this.#playback.value;
    if (!playback) return;
    // Pausing another player only sets its `paused`, which it never acts on,
    // so this can't loop back.
    const preview = this.#autoplay?.active === true;
    // One a playlist put away before it had loaded starts only to be stopped (cueflag-playlist.ts): it stops nobody else.
    if (this.#wasPaused && !playback.paused && this.#config.pauseOthers && !preview && !this.closest('.cueflag-playlist-item[hidden]')) {
      players.others(this).forEach((p) => p.pausePlayback());
    }
    const ended = justEnded(this.#wasEnded, playback.ended);
    if (ended && !preview) {
      this.dispatchEvent(endedEvent(this.closest<HTMLElement>('.cueflag')?.dataset.cueflagMedia ?? ''));
    }
    this.#wasPaused = playback.paused;
    this.#wasEnded = playback.ended;
    if (ended && this.#atEnd) this.#afterEnd();
  }
}

customElements.define('cueflag-controller', CueflagController);
listenForMoments();
