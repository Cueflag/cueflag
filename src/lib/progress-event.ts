/**
 * What a player's progress tracker tells the page after each answer from the progress route
 * (Phase 2, Task 6): FluentCommunity's seconds mode updates its notice from it and, once the server
 * has credited enough, asks for the lesson's completion. Seconds, as the route answers them.
 *
 * - `ok: true`: the server's own `watched` and `duration` for this member and video;
 * - `ok: false`: a report couldn't be saved and will be sent again (a later trigger on this page,
 *   or the next load); with `final: true`, not from this page: the tracker stopped (401, 403, 410,
 *   or a nonce that stayed refused), and only a reload sends it.
 */
export type ProgressDetail =
  | { media: string; ok: true; watched: number; duration: number }
  | { media: string; ok: false; final?: true };

/** Bubbles out of the player (composed: out of any shadow root too), like cueflag:ended. */
export function progressEvent(detail: ProgressDetail): CustomEvent<ProgressDetail> {
  return new CustomEvent<ProgressDetail>('cueflag:progress', { bubbles: true, composed: true, detail });
}
