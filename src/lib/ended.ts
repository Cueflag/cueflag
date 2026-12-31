/** True on the update where playback has just ended (false → true). */
export const justEnded = (wasEnded: boolean, ended: boolean): boolean => !wasEnded && ended;

export interface EndedDetail { media: string }

/** The event a player's controller dispatches when its video plays to the end. Bubbles out of the player. */
export function endedEvent(media: string): CustomEvent<EndedDetail> {
  return new CustomEvent<EndedDetail>('cueflag:ended', { bubbles: true, composed: true, detail: { media } });
}
