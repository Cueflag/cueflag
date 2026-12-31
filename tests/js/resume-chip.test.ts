import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createResumeChip, CHIP_MS, FADE_MS } from '../../src/elements/resume-chip';
import { FakeDoc, FakeEl } from './fake-dom';
import chipSource from '../../src/elements/resume-chip.ts?raw';

const STRINGS = { resumed: 'Resumed at %s', startOver: 'Start over' };
let doc: FakeDoc;
let container: FakeEl;
let reduced: boolean;

const make = () => createResumeChip(container as unknown as Element, STRINGS, { doc: doc as unknown as Document, reducedMotion: () => reduced });
const chipEl = () => container.find((el) => el.classes.includes('cueflag-resume'));
const button = () => container.find((el) => el.tag === 'button');
const text = () => container.find((el) => el.classes.includes('cueflag-resume-text'));

beforeEach(() => {
  vi.useFakeTimers();
  doc = new FakeDoc();
  container = doc.createElement('media-container');
  reduced = false;
});
afterEach(() => { vi.useRealTimers(); });

describe('the resume chip', () => {
  it('is a status region in the container with the time and a Start over button', async () => {
    const chip = make();
    chip.show('12:34', () => {});
    expect(chip.visible).toBe(true);
    expect(chipEl()?.getAttribute('role')).toBe('status');
    expect(chipEl()?.parentNode).toBe(container);
    expect(button()?.type).toBe('button');
    expect(button()?.textContent).toBe('Start over');
    await vi.advanceTimersByTimeAsync(200); // the text goes in after the region is in the page, so it is read out
    expect(text()?.textContent).toBe('Resumed at 12:34');
  });

  it('puts the time in with textContent only: a string with markup stays text, and $ patterns are not special', async () => {
    const chip = createResumeChip(container as unknown as Element, { resumed: '<b>$&</b> %s $1', startOver: 'Go' }, { doc: doc as unknown as Document, reducedMotion: () => false });
    chip.show('1:02:05', () => {});
    await vi.advanceTimersByTimeAsync(200);
    expect(text()?.textContent).toBe('<b>$&</b> 1:02:05 $1');
  });

  it('Start over calls back and the chip goes, focus to the player when it had it', async () => {
    const onStartOver = vi.fn();
    const chip = make();
    chip.show('12:34', onStartOver);
    button()?.focus();
    button()?.dispatch('click');
    expect(onStartOver).toHaveBeenCalledOnce();
    expect(chip.visible).toBe(false);
    expect(container.focused).toBe(true);
    expect(container.focusCalls[0]).toEqual({ preventScroll: true });
    await vi.advanceTimersByTimeAsync(FADE_MS + 1);
    expect(chipEl()).toBeNull();
  });

  it('hides itself after 8 s', async () => {
    const chip = make();
    chip.show('12:34', () => {});
    await vi.advanceTimersByTimeAsync(CHIP_MS - 1);
    expect(chip.visible).toBe(true);
    await vi.advanceTimersByTimeAsync(1);
    expect(chip.visible).toBe(false);
    expect(CHIP_MS).toBe(8000);
  });

  it('moves focus to the player only when it was inside the chip', () => {
    const other = doc.createElement('button');
    container.append(other);
    other.focus();
    const chip = make();
    chip.show('12:34', () => {});
    chip.hide();
    expect(doc.activeElement).toBe(other);
    expect(container.focused).toBe(false);
  });

  it('hide() is safe when never shown or already hidden', () => {
    const chip = make();
    expect(() => { chip.hide(); chip.hide(); }).not.toThrow();
    chip.show('1:00', () => {});
    chip.hide();
    expect(() => chip.hide()).not.toThrow();
  });

  it('fades out unless the viewer asked for reduced motion, which removes it at once', async () => {
    const chip = make();
    chip.show('12:34', () => {});
    chip.hide();
    expect(chipEl()?.classes).toContain('cueflag-resume--leaving');
    await vi.advanceTimersByTimeAsync(FADE_MS + 1);
    expect(chipEl()).toBeNull();

    reduced = true;
    chip.show('12:34', () => {});
    chip.hide();
    expect(chipEl()).toBeNull();
  });

  it('shown again, it is one chip, not two, and the 8 s start again', async () => {
    const chip = make();
    chip.show('1:00', () => {});
    await vi.advanceTimersByTimeAsync(5000);
    chip.show('2:00', () => {});
    await vi.advanceTimersByTimeAsync(5000);
    expect(chip.visible).toBe(true);
    expect(container.children.filter((c) => c.classes.includes('cueflag-resume') && !c.classes.includes('cueflag-resume--leaving'))).toHaveLength(1);
  });

  it('keeps taps and keys from reaching the player under it', () => {
    const chip = make();
    chip.show('12:34', () => {});
    const outer = vi.fn();
    container.addEventListener('click', outer);
    container.addEventListener('keydown', outer);
    button()?.dispatch('click');
    button()?.dispatch('keydown', { key: ' ' });
    chipEl()?.dispatch('pointerdown');
    expect(outer).not.toHaveBeenCalled();
  });

  it('has no innerHTML and no timer of its own while hidden', () => {
    expect(chipSource).not.toMatch(/innerHTML|insertAdjacentHTML/);
    const chip = make();
    chip.show('1:00', () => {});
    chip.hide();
    expect(vi.getTimerCount()).toBeLessThanOrEqual(1); // only the fade
  });

  it('the 8 s wait while the chip has focus or the pointer, and run on when they leave (WCAG 2.2.1)', async () => {
    const chip = make();
    chip.show('12:34', () => {});
    await vi.advanceTimersByTimeAsync(5000);
    chipEl()?.dispatch('focusin');
    await vi.advanceTimersByTimeAsync(60_000);
    expect(chip.visible).toBe(true);
    chipEl()?.dispatch('pointerenter');
    chipEl()?.dispatch('focusout');
    await vi.advanceTimersByTimeAsync(60_000); // the pointer is still on it
    expect(chip.visible).toBe(true);
    chipEl()?.dispatch('pointerleave');
    await vi.advanceTimersByTimeAsync(2999);
    expect(chip.visible).toBe(true);
    await vi.advanceTimersByTimeAsync(2);
    expect(chip.visible).toBe(false);
  });

  it('takes %1$s as well as %s for the time', async () => {
    const chip = createResumeChip(container as unknown as Element, { resumed: 'À %1$s', startOver: 'Go' }, { doc: doc as unknown as Document, reducedMotion: () => false });
    chip.show('1:00', () => {});
    await vi.advanceTimersByTimeAsync(200);
    expect(text()?.textContent).toBe('À 1:00');
  });
});
