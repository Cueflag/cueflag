import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ViewerChoices } from '../../src/elements/viewer-choices';
import { CHOICES_KEY, readChoices, saveChoice } from '../../src/lib/viewer-choices';

const memory = (start: Record<string, string> = {}) => {
  const kept = new Map(Object.entries(start));
  return { getItem: (k: string) => kept.get(k) ?? null, setItem: (k: string, v: string) => { kept.set(k, v); } } as unknown as Storage;
};

class Media extends EventTarget {
  #rate = 1;
  get playbackRate(): number { return this.#rate; }
  set playbackRate(v: number) { if (v !== this.#rate) { this.#rate = v; this.fire('ratechange'); } }
  fire(type: string): void { this.dispatchEvent(new Event(type)); }
}
/** An event in the player whose target is inside the elements named. */
const from = (type: string, inside: string, more: object = {}) => Object.defineProperty(Object.assign(new Event(type), more), 'target', {
  value: { closest: (selector: string) => (inside && selector.split(', ').includes(inside) ? {} : null) },
});

function setup(storage: Storage | null = memory(), { preview = false, captions = true as boolean | null } = {}) {
  const media = new Media();
  const player = new EventTarget();
  const state = { preview, captions };
  const captionsChosen = vi.fn();
  const choices = new ViewerChoices({ media, player, storage: () => storage, captionsShowing: () => state.captions, captionsChosen, preview: () => state.preview });
  choices.start();
  return { media, player, choices, state, storage, captionsChosen };
}
const menu = (value: unknown) => from('value-change', 'media-playback-rate-radio-group', { detail: { value } });

describe('what is kept', () => {
  it('is only what a player could offer, whatever is in storage', () => {
    for (const bad of ['', 'x', 'null', '5', '{"speed":"2","captions":1}', '{"speed":0}', '{"speed":99}']) {
      expect(readChoices(() => memory({ [CHOICES_KEY]: bad })), bad).toEqual({ speed: null, captions: null });
    }
    const s = memory();
    saveChoice(() => s, { speed: 1.5 });
    saveChoice(() => s, { captions: false });
    expect(readChoices(() => s)).toEqual({ speed: 1.5, captions: false });
  });
  it('is nothing when storage is refused', () => {
    const refuse = () => { throw new Error('SecurityError'); };
    expect(readChoices(refuse)).toEqual({ speed: null, captions: null });
    expect(() => saveChoice(refuse, { speed: 2 })).not.toThrow();
    expect(readChoices(() => null)).toEqual({ speed: null, captions: null });
  });
});

describe('speed', () => {
  it('chosen in the menu is used by the next video, and put back after a reload resets it', () => {
    const one = setup();
    one.player.dispatchEvent(menu('1.5'));
    const two = setup(one.storage);
    two.media.fire('loadedmetadata');
    expect(two.media.playbackRate).toBe(1.5);
    two.media.playbackRate = 1; // the browser's reset, as a new source loads
    two.media.fire('loadedmetadata');
    expect(two.media.playbackRate).toBe(1.5);
    expect(readChoices(() => one.storage).speed).toBe(1.5);
  });
  it('back to normal is a choice too', () => {
    const t = setup(memory({ [CHOICES_KEY]: '{"speed":2}' }));
    t.media.fire('loadedmetadata');
    t.player.dispatchEvent(menu('1'));
    t.media.playbackRate = 1;
    t.media.fire('playing');
    expect(t.media.playbackRate).toBe(1);
  });
  it('from the keyboard counts; a change nobody made doesn\'t', () => {
    const t = setup();
    t.media.playbackRate = 1.75; // a script
    expect(readChoices(() => t.storage).speed).toBeNull();
    t.player.dispatchEvent(from('keydown', '', { key: '>' }));
    t.media.playbackRate = 2;
    expect(readChoices(() => t.storage).speed).toBe(2);
    t.player.dispatchEvent(from('keydown', 'input', { key: '<' })); // typing in the search box
    t.media.playbackRate = 1.25;
    expect(readChoices(() => t.storage).speed).toBe(2);
  });
  it('isn\'t lost to a key that changed nothing', () => {
    vi.useFakeTimers();
    const t = setup(memory({ [CHOICES_KEY]: '{"speed":3}' }));
    t.media.playbackRate = 3;
    t.player.dispatchEvent(from('keydown', '', { key: '>' })); // the fastest already
    vi.runAllTimers();
    t.media.playbackRate = 1; // a renewed token's reload
    expect(readChoices(() => t.storage).speed).toBe(3);
    vi.useRealTimers();
  });
  it('isn\'t given to a muted autoplay until the viewer takes over', () => {
    const t = setup(memory({ [CHOICES_KEY]: '{"speed":2}' }), { preview: true });
    t.media.fire('playing');
    expect(t.media.playbackRate).toBe(1);
    t.state.preview = false;
    t.choices.apply();
    expect(t.media.playbackRate).toBe(2);
  });
});

describe('captions', () => {
  beforeEach(() => { vi.useFakeTimers(); });
  afterEach(() => { vi.useRealTimers(); });
  const chosen = (t: ReturnType<typeof setup>) => { vi.runAllTimers(); return t.choices.captions; };
  it('are kept as they stand after the button, the menu or the key', () => {
    const t = setup();
    t.state.captions = false;
    t.player.dispatchEvent(from('click', 'media-captions-button'));
    expect(chosen(t)).toBe(false);
    t.state.captions = true;
    t.player.dispatchEvent(from('value-change', 'media-captions-radio-group'));
    expect(chosen(t)).toBe(true);
    t.state.captions = false;
    t.player.dispatchEvent(from('keydown', '', { key: 'c', metaKey: true })); // copy
    expect(chosen(t)).toBe(true);
    t.player.dispatchEvent(from('keydown', '', { key: 'c' }));
    expect(chosen(t)).toBe(false);
  });
  it('are kept from the keyboard too, and the player hears of it at once', () => {
    const t = setup();
    t.state.captions = false;
    t.player.dispatchEvent(from('keydown', 'media-captions-button', { key: 'Enter' }));
    expect(t.captionsChosen).toHaveBeenCalledTimes(1);
    expect(chosen(t)).toBe(false);
    t.state.captions = true;
    t.player.dispatchEvent(from('keyup', 'media-captions-button', { key: ' ' }));
    expect(chosen(t)).toBe(true);
    t.state.captions = false;
    t.player.dispatchEvent(from('keydown', '', { key: 'C' })); // Caps Lock
    expect(chosen(t)).toBe(false);
    t.player.dispatchEvent(from('keyup', '', { key: ' ' }));
    expect(t.captionsChosen).toHaveBeenCalledTimes(3);
  });
  it('of a video without any are no choice, nor is anything after it stops', () => {
    const t = setup(memory(), { captions: null });
    t.player.dispatchEvent(from('click', 'media-captions-button'));
    expect(chosen(t)).toBeNull();
    expect(t.captionsChosen).not.toHaveBeenCalled();
    t.state.captions = true;
    t.player.dispatchEvent(from('click', 'media-captions-button'));
    t.choices.stop();
    expect(chosen(t)).toBeNull();
  });
});
