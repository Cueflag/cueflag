import { describe, expect, it, vi } from 'vitest';
import {
  MIN_VIEWPORT, MostRecent, STICK_BELOW, THRESHOLDS, WIDE_QUERY, escapeCloses, focusTarget, gatesOpen, nextDismissed, shouldStick, visibleRatio,
  type Gates, type StickyInput,
} from '../../src/lib/sticky';

const open: Gates = { enabled: true, wide: true, fullscreen: false, pip: false, expired: false };
const input = (over: Partial<StickyInput> = {}): StickyInput => ({
  stuck: false, playing: true, ratio: 0, recent: true, dismissed: false, ...over, gates: { ...open, ...over.gates },
});

describe('the constants', () => {
  it('are the plan\'s thresholds', () => {
    expect(THRESHOLDS).toEqual([0, 0.5]);
    expect(STICK_BELOW).toBe(0.5);
    expect(MIN_VIEWPORT).toBe(640);
    expect(WIDE_QUERY).toBe('(min-width: 640px) and (min-height: 30rem)'); // a landscape phone (844×390) is not roomy enough
  });
});

describe('shouldStick', () => {
  it('sticks a playing, most-recent player that is less than half visible', () => {
    expect(shouldStick(input())).toBe(true);
    expect(shouldStick(input({ ratio: 0.49 }))).toBe(true);
  });
  it('does not at half visible or more', () => {
    expect(shouldStick(input({ ratio: 0.5 }))).toBe(false);
    expect(shouldStick(input({ ratio: 1 }))).toBe(false);
  });
  it('does not stick a paused player that is not stuck yet', () => {
    expect(shouldStick(input({ playing: false }))).toBe(false);
  });
  it('keeps a stuck player stuck while it is paused, until it is back in view', () => {
    expect(shouldStick(input({ stuck: true, playing: false }))).toBe(true);
    expect(shouldStick(input({ stuck: true, playing: false, ratio: 0.5 }))).toBe(false);
  });
  it('only the most recently played player may stick', () => {
    expect(shouldStick(input({ recent: false }))).toBe(false);
    expect(shouldStick(input({ stuck: true, recent: false }))).toBe(false);
  });
  it('not after the viewer closed it', () => {
    expect(shouldStick(input({ dismissed: true }))).toBe(false);
    expect(shouldStick(input({ stuck: true, dismissed: true }))).toBe(false);
  });
  it.each([
    ['the setting is off', { enabled: false }],
    ['the viewport is narrow', { wide: false }],
    ['it is fullscreen', { fullscreen: true }],
    ['it is in picture-in-picture', { pip: true }],
    ['its session expired', { expired: true }],
  ])('not when %s, stuck or not', (_name, gates) => {
    expect(gatesOpen({ ...open, ...gates })).toBe(false);
    expect(shouldStick(input({ gates: { ...open, ...gates } }))).toBe(false);
    expect(shouldStick(input({ stuck: true, gates: { ...open, ...gates } }))).toBe(false);
  });
  it('an open gate set is open', () => {
    expect(gatesOpen(open)).toBe(true);
  });
});

describe('visibleRatio', () => {
  it('is the observer\'s ratio for a box with an area', () => {
    expect(visibleRatio({ intersectionRatio: 0.3, boundingClientRect: { width: 600, height: 340 } })).toBe(0.3);
  });
  it('is 1 (never stuck for it) for a box with no area, such as a hidden tab', () => {
    expect(visibleRatio({ intersectionRatio: 0, boundingClientRect: { width: 0, height: 0 } })).toBe(1);
  });
});

describe('nextDismissed', () => {
  it('close dismisses, and the next play clears it', () => {
    expect(nextDismissed(false, 'close')).toBe(true);
    expect(nextDismissed(true, 'play')).toBe(false);
    expect(nextDismissed(true, 'close')).toBe(true);
    expect(nextDismissed(false, 'play')).toBe(false);
  });
});

describe('MostRecent', () => {
  it('knows only the last player played', () => {
    const recent = new MostRecent<string>();
    expect(recent.is('a')).toBe(false);
    recent.set('a');
    expect(recent.is('a')).toBe(true);
    recent.set('b');
    expect([recent.is('a'), recent.is('b')]).toEqual([false, true]);
  });
  it('tells listeners when it changes, and not when it is set to itself', () => {
    const recent = new MostRecent<string>();
    const seen = vi.fn();
    const off = recent.subscribe(seen);
    recent.set('a');
    recent.set('a');
    recent.set('b');
    expect(seen).toHaveBeenCalledTimes(2);
    off();
    recent.set('c');
    expect(seen).toHaveBeenCalledTimes(2);
  });
  it('clear forgets only that player', () => {
    const recent = new MostRecent<string>();
    recent.set('a');
    recent.clear('b');
    expect(recent.is('a')).toBe(true);
    recent.clear('a');
    expect(recent.is('a')).toBe(false);
  });
});

describe('escapeCloses', () => {
  const esc = { stuck: true, key: 'Escape', defaultPrevented: false, composing: false, menuOpen: false };
  it('closes a stuck player on a plain Escape', () => {
    expect(escapeCloses(esc)).toBe(true);
  });
  it('not when the player is not stuck', () => {
    expect(escapeCloses({ ...esc, stuck: false })).toBe(false);
  });
  it('not for other keys', () => {
    expect(escapeCloses({ ...esc, key: 'Enter' })).toBe(false);
    expect(escapeCloses({ ...esc, key: 'Esc' })).toBe(false);
  });
  it('not when something already handled it, or a menu was open (Escape closes the menu first)', () => {
    expect(escapeCloses({ ...esc, defaultPrevented: true })).toBe(false);
    expect(escapeCloses({ ...esc, menuOpen: true })).toBe(false);
  });
  it('not while composing text', () => {
    expect(escapeCloses({ ...esc, composing: true })).toBe(false);
  });
});

describe('focusTarget', () => {
  it('leaves focus alone when it was not in the mini player', () => {
    expect(focusTarget({ inside: false, hasPlayButton: true })).toBe('none');
  });
  it('moves it to the play button when it was, or the player when there is none', () => {
    expect(focusTarget({ inside: true, hasPlayButton: true })).toBe('play');
    expect(focusTarget({ inside: true, hasPlayButton: false })).toBe('container');
  });
});
