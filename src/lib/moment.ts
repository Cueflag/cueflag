/**
 * Links to a moment of a video, in the page's address: `#t=12:30` (the page's first player, or the
 * nearest one for a link in the page) and `#intro&t=12:30` (the player with that id). A time is
 * 12:30, 1:02:30, 750, 750s, 12m30s or 1h2m30s.
 */
export interface Moment { /** The player's id, lower case, or ''. */ id: string; /** Seconds. */ time: number }

const CLOCK = /^(?:(\d{1,3}):)?(\d{1,4}):([0-5]\d(?:\.\d{1,3})?)$/;
const UNITS = /^(?:(\d{1,3})h)?(?:(\d{1,4})m)?(?:(\d{1,6}(?:\.\d{1,3})?)s?)?$/i;

export function parseTime(text: string): number | null {
  const m = CLOCK.exec(text) ?? (text === '' ? null : UNITS.exec(text));
  if (!m) return null;
  return Number(m[1] ?? 0) * 3600 + Number(m[2] ?? 0) * 60 + Number(m[3] ?? 0);
}

/** @param hash a location.hash or URL.hash, "#" included */
export function parseMoment(hash: string): Moment | null {
  let text = hash.replace(/^#/, '');
  try { text = decodeURIComponent(text); } catch { return null; }
  const m = /^(?:([^&]+)&)?t=([^&]+)$/i.exec(text);
  const time = m ? parseTime(m[2]) : null;
  return m && time !== null ? { id: (m[1] ?? '').toLowerCase(), time } : null;
}
