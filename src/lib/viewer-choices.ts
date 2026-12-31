/**
 * What a viewer chose in the player's menus, for their next video: the speed, and captions on or
 * off. Kept in this browser only, for the whole site; never sent anywhere. Storage that is blocked,
 * full or holds something else means no choice.
 */
export interface Choices { speed: number | null; captions: boolean | null }

export const CHOICES_KEY = 'cueflag:choices';

/** Speeds the menu could have. */
export const isSpeed = (v: unknown): v is number => typeof v === 'number' && Number.isFinite(v) && v >= 0.1 && v <= 4;

export function readChoices(storage: () => Storage | null): Choices {
  let raw: unknown = null;
  try { raw = JSON.parse(storage()?.getItem(CHOICES_KEY) ?? 'null'); } catch { /* no choice */ }
  const c = (typeof raw === 'object' && raw !== null ? raw : {}) as Record<string, unknown>;
  return { speed: isSpeed(c.speed) ? c.speed : null, captions: typeof c.captions === 'boolean' ? c.captions : null };
}

export function saveChoice(storage: () => Storage | null, choice: Partial<Choices>): void {
  try { storage()?.setItem(CHOICES_KEY, JSON.stringify({ ...readChoices(storage), ...choice })); } catch { /* not remembered */ }
}
