export interface Seekable { seek(time: number): Promise<unknown>; play(): Promise<unknown> }

/**
 * Seek, then play, both in this task: iOS Safari keeps a user gesture's permission to play only
 * then, so never await the seek first. Nothing here moves focus or scrolls the page. No store yet, one
 * with no media yet (it throws), or a time that isn't a number does nothing (false); a negative time is the start.
 */
export function seekAndPlay(store: Seekable | null | undefined, time: number): boolean {
  if (!store || !Number.isFinite(time)) return false;
  try {
    store.seek(Math.max(0, time)).catch(() => {});
    store.play().catch(() => {});
  } catch { return false; }
  return true;
}

export interface PlayableMedia { currentTime: number; play(): Promise<unknown> | void; localName?: string }

/**
 * The same on the media element itself, for when the player's store isn't ready yet (the
 * controller hasn't connected): set the time and play, in this task. False with no media or time,
 * or a custom media element (<mux-video>, <hlsjs-video>) not upgraded yet: a currentTime written to it then would
 * shadow the property it gets on upgrade.
 */
export function seekMedia(media: PlayableMedia | null | undefined, time: number): boolean {
  if (!setMediaTime(media, time)) return false;
  try { void Promise.resolve(media!.play()).catch(() => {}); } catch { /* not playable yet */ }
  return true;
}

/** Only the time: the guards of seekMedia() without the play (for a seek made inside a play event). */
export function setMediaTime(media: Pick<PlayableMedia, 'currentTime' | 'localName'> | null | undefined, time: number): boolean {
  if (!media || !Number.isFinite(time)) return false;
  const name = media.localName ?? '';
  if (name.includes('-') && !(globalThis as { customElements?: CustomElementRegistry }).customElements?.get(name)) return false;
  media.currentTime = Math.max(0, time);
  return true;
}
