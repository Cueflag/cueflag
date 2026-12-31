interface Box { scrollTop: number; clientHeight: number; scrollHeight: number }

/** The scrollTop that centres an item in its scroll box, or null while it's inside the middle 60 %. */
export function followTarget(box: Box, item: { top: number; height: number }, margin = 0.2): number | null {
  const top = box.scrollTop + box.clientHeight * margin;
  const bottom = box.scrollTop + box.clientHeight * (1 - margin);
  if (item.top >= top && item.top + item.height <= bottom) return null;
  const target = item.top - (box.clientHeight - Math.min(item.height, box.clientHeight)) / 2;
  return Math.max(0, Math.min(Math.round(target), box.scrollHeight - box.clientHeight));
}

/** Follow only when it's on, the transcript is on screen, and the reader hasn't scrolled it for `quiet` ms. */
export const shouldFollow = (on: boolean, visible: boolean, now: number, lastUserScroll: number, quiet = 4000): boolean =>
  on && visible && now - lastUserScroll >= quiet;

/** A roving-focus index after a key: arrows step (clamped), Home and End jump; -1 for any other key. */
export function rovingIndex(current: number, count: number, key: string): number {
  if (!count) return -1;
  const c = Number.isInteger(current) ? Math.min(Math.max(current, -1), count - 1) : -1;
  switch (key) {
    case 'ArrowDown': case 'ArrowRight': return Math.min(count - 1, c + 1);
    case 'ArrowUp': case 'ArrowLeft': return Math.max(0, c - 1);
    case 'Home': return 0;
    case 'End': return count - 1;
    default: return -1;
  }
}
