export interface EndState {
  readonly ended: boolean;
  readonly paused: boolean;
}

/**
 * Back to start: what to do on an update, given whether the player was already ended.
 * Once playback ends, seek to 0, pausing first if the element hasn't paused itself yet.
 * `ended` can turn true a moment before the element pauses (WebKit reports it ahead of its
 * pause and ended events), and a seek in that moment carries on playing from 0.
 */
export function rewindSteps(wasEnded: boolean, now: EndState): Array<'pause' | 'seek'> {
  if (wasEnded || !now.ended) return [];
  return now.paused ? ['seek'] : ['pause', 'seek'];
}
