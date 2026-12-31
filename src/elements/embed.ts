/**
 * YouTube and Vimeo (U-13): videos that play in the service's own frame. Their elements are in files
 * of their own, loaded only for a player that needs one, and ask nothing of the service until the
 * viewer plays the video.
 */

/** The media element as this uses it (a fake in the tests). */
export interface EmbedMedia extends HTMLElement {
  source: unknown;
  readonly shadowRoot: ShadowRoot | null;
  play(): Promise<unknown> | void;
}

const ELEMENTS: Record<string, () => Promise<unknown>> = {
  'youtube-video': () => import('@videojs/html/media/youtube-video'),
  'vimeo-video': () => import('@videojs/html/media/vimeo-video'),
};

/** Whether a media element is one of these: raising its `preload` would load the service's player. */
export const isEmbed = (media: Element | null | undefined): boolean => !!media && Object.hasOwn(ELEMENTS, media.localName);

/** Whether a media element can't be played yet: one of these whose code hasn't come (startEmbed()). */
export const isWaiting = (media: Element | null | undefined): boolean => isEmbed(media) && !media!.hasAttribute('data-cueflag-ready');

/**
 * The service's own options for the frame. `controls`: with its own controls. `dnt`: Vimeo sets no
 * cookies of its own for tracking; YouTube's address ("nocookie") says as much. `origin`: the page
 * YouTube should take commands from.
 */
export function embedEngine(name: string, controls: boolean, origin: string): Record<string, unknown> {
  return name === 'youtube-video'
    ? { youtube: { controls: 1, origin } }
    : { vimeo: { dnt: true, ...(controls ? { controls: true } : {}) } };
}

export interface EmbedDeps {
  /** The player's name, for the frame. */
  label: string;
  /** The element works as a video's now; a press of the start button that came before is played after this. */
  ready?: () => void;
  /** Its code didn't come: the player can't play. */
  failed?: () => void;
  origin?: string;
  load?: (name: string) => Promise<unknown>;
}

/**
 * Sets up an embed's element once its code is there. A player with a start button (Render's
 * "cueflag-embed" template) keeps the service's own controls: the button plays it and goes as soon as
 * the service's player is there, so nothing is ever in front of that. However the video is started (the
 * button, a chapter, a timestamp), the frame says so with `loadstart`.
 */
export function startEmbed(media: EmbedMedia, start: HTMLElement | null, deps: EmbedDeps): () => void {
  const name = media.localName;
  const undo = new AbortController();
  const { signal } = undo;
  const load = deps.load ?? ((element: string) => ELEMENTS[element]!());
  let ready = false;
  let wanted = false;
  const play = (): void => { try { void Promise.resolve(media.play()).catch(() => {}); } catch { /* gone meanwhile */ } };

  media.addEventListener('loadstart', () => {
    if (!start?.isConnected) return;
    media.setAttribute('controls', ''); // clicks reach the frame: its element lets them through only then
    const focused = start === start.ownerDocument.activeElement;
    start.remove();
    if (focused) media.shadowRoot?.querySelector('iframe')?.focus({ preventScroll: true });
  }, { signal });
  if (name === 'vimeo-video') keepEnded(media, signal);
  start?.addEventListener('click', () => {
    wanted = true;
    if (ready) play();
  }, { signal });

  void load(name).then(() => {
    if (signal.aborted || !media.matches(':defined')) return;
    const src = media.getAttribute('src') ?? '';
    // Once only: a controller that reconnects must not load the video again.
    if (!media.hasAttribute('data-cueflag-ready')) {
      media.source = { src, engine: embedEngine(name, start !== null, deps.origin ?? window.location.origin) };
      media.setAttribute('data-cueflag-ready', '');
    }
    media.shadowRoot?.querySelector('iframe')?.setAttribute('title', deps.label);
    ready = true;
    deps.ready?.();
    if (wanted) play();
  }).catch(() => { if (!signal.aborted && !ready) deps.failed?.(); });
  return () => undo.abort();
}

/**
 * Vimeo's element says `ended` for good once the video has ended, so its second end would go unseen:
 * here it is over only until the video plays or moves.
 */
function keepEnded(media: EmbedMedia, signal: AbortSignal): void {
  let ended = false;
  const says = (value: boolean) => () => { ended = value; };
  media.addEventListener('ended', says(true), { capture: true, signal });
  for (const type of ['play', 'playing', 'seeking', 'emptied']) media.addEventListener(type, says(false), { capture: true, signal });
  Object.defineProperty(media, 'ended', { configurable: true, get: () => ended });
}
