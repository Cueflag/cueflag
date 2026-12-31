/** Index of the last entry at or before `value` in an ascending array; -1 if none (or NaN). */
export function lastAtOrBefore(sorted: readonly number[], value: number): number {
  let lo = 0, hi = sorted.length - 1, found = -1;
  while (lo <= hi) {
    const mid = (lo + hi) >> 1;
    if (sorted[mid] <= value) { found = mid; lo = mid + 1; } else { hi = mid - 1; }
  }
  return found;
}

/** Index of the chapter containing `time`, given ascending start times; -1 if none. */
export const activeChapterIndex = (starts: readonly number[], time: number): number => lastAtOrBefore(starts, time);

/**
 * The chapters that start before `duration`, in order. None until the duration
 * is known (finite and above 0). The controller's chapters track and the chapter
 * menu both filter through this, so they always agree.
 */
export function chaptersWithin<T extends { readonly startTime: number }>(chapters: readonly T[], duration: number): T[] {
  // Live streams can report an infinite duration: live mode (Phase 4) must handle that.
  if (!Number.isFinite(duration) || duration <= 0) return [];
  return chapters.filter((c) => c.startTime < duration);
}
