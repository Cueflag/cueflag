/** Where a player container's accessible name comes from. */
export type NameSource = 'title' | 'label';

/**
 * In mux mode the container is `aria-labelledby` its `<media-title>`. When the Mux asset has no
 * title that element stays empty, so the player has no name: Chromium doesn't fall back to an
 * `aria-label` beside an `aria-labelledby`. Given the title's text and where the name comes from
 * now, returns the source to switch to, or null to leave it as it is.
 */
export function nameSwitch(titleText: string | null | undefined, current: NameSource): NameSource | null {
  const hasTitle = (titleText ?? '').trim() !== '';
  if (current === 'title' && !hasTitle) return 'label';
  if (current === 'label' && hasTitle) return 'title';
  return null;
}

/**
 * A container's naming state, from its `aria-labelledby` and the title id a controller recorded
 * on it (`data-cueflag-title`), so a controller moved into another player can pick up a
 * container whose label an earlier controller already swapped in. Null: nothing to manage.
 */
export function readNameState(labelledby: string | null, remembered: string | null): { titleId: string; source: NameSource } | null {
  const titleId = remembered || labelledby || '';
  if (!titleId) return null;
  return { titleId, source: labelledby ? 'title' : 'label' };
}
