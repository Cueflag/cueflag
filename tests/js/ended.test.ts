import { describe, expect, it } from 'vitest';
import { endedEvent, justEnded } from '../../src/lib/ended';

describe('justEnded', () => {
  it('is true only on the false -> true update', () => {
    expect(justEnded(false, true)).toBe(true);
    expect(justEnded(true, true)).toBe(false);
    expect(justEnded(false, false)).toBe(false);
    expect(justEnded(true, false)).toBe(false);
  });
});

describe('endedEvent', () => {
  it('bubbles out of the player and carries the media key', () => {
    const e = endedEvent('mux:abc');
    expect(e.type).toBe('cueflag:ended');
    expect(e.bubbles).toBe(true);
    expect(e.composed).toBe(true);
    expect(e.detail).toEqual({ media: 'mux:abc' });
  });
});
