/** The player's media element, as this uses it. */
export type PosterMedia = Pick<HTMLMediaElement, 'paused' | 'currentTime' | 'addEventListener' | 'removeEventListener'>;

const EVENTS = ['play', 'pause', 'seeking', 'seeked', 'timeupdate', 'loadedmetadata', 'emptied', 'ended'] as const;

/**
 * Shows the poster while the video stands at its start, and only then: again after it has gone back there
 * at its end, and not over the picture of a moment a link leads to. Video.js did so until 10.7; in 10.10
 * the poster goes with the first play and doesn't come back. src/cueflag.css acts on the mark, which
 * leaves the element's own `data-visible` alone.
 */
export function wirePoster(media: PosterMedia, poster: Element | null | undefined): () => void {
  if (!poster) return () => {};
  const update = () => {
    const shown = String(media.paused && !(media.currentTime > 0));
    if (poster.getAttribute('data-cueflag-shown') !== shown) poster.setAttribute('data-cueflag-shown', shown);
  };
  for (const type of EVENTS) media.addEventListener(type, update);
  update();
  return () => {
    for (const type of EVENTS) media.removeEventListener(type, update);
    poster.removeAttribute('data-cueflag-shown');
  };
}
