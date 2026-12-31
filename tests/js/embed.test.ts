import { describe, expect, it, vi } from 'vitest';
import { embedEngine, isEmbed, isWaiting, startEmbed, type EmbedMedia } from '../../src/elements/embed';

/* YouTube's and Vimeo's elements (elements/embed.ts): loaded, set up once, and played by the start button. */

function setup(localName: string, { start = true, defined = true } = {}) {
  const attributes = new Map([['src', 'https://service.test/video']]);
  const frame = { title: '', focus: vi.fn(), setAttribute: (_: string, v: string) => { frame.title = v; } };
  const media = Object.assign(new EventTarget(), {
    localName, source: null as unknown, play: vi.fn(() => Promise.resolve()),
    getAttribute: (n: string) => attributes.get(n) ?? null, setAttribute: (n: string, v: string) => attributes.set(n, v), hasAttribute: (n: string) => attributes.has(n),
    matches: () => defined, shadowRoot: { querySelector: () => frame },
  });
  const doc = { activeElement: null as unknown };
  const button = Object.assign(new EventTarget(), { isConnected: true, ownerDocument: doc, remove() { button.isConnected = false; doc.activeElement = null; } });
  let loaded!: () => void;
  let lost!: () => void;
  const code = new Promise<void>((resolve, reject) => { loaded = resolve; lost = () => reject(new Error('offline')); });
  const ready = vi.fn();
  const failed = vi.fn();
  const stop = startEmbed(media as unknown as EmbedMedia, start ? button as unknown as HTMLElement : null, { label: 'Talk', origin: 'https://site.test', load: () => code, ready, failed });
  return { media, attributes, frame, button, doc, ready, failed, stop, lose: async () => { lost(); await code.catch(() => {}); await Promise.resolve(); await Promise.resolve(); }, arrive: async () => { loaded(); await code; await Promise.resolve(); } };
}
const say = (target: EventTarget, ...types: string[]) => types.forEach((t) => target.dispatchEvent(new Event(t)));

describe('startEmbed', () => {
  it('gives the element its source and the frame a name, then says so, once the code is there', async () => {
    const s = setup('youtube-video');
    expect([s.media.source, s.ready.mock.calls.length]).toEqual([null, 0]);
    await s.arrive();
    expect(s.media.source).toEqual({ src: 'https://service.test/video', engine: { youtube: { controls: 1, origin: 'https://site.test' } } });
    expect([s.frame.title, s.ready.mock.calls.length, s.media.play.mock.calls.length]).toEqual(['Talk', 1, 0]);
  });

  it('plays from the start button, pressed before the code came or after', async () => {
    const early = setup('youtube-video');
    say(early.button, 'click');
    expect(early.media.play).not.toHaveBeenCalled();
    await early.arrive();
    expect(early.media.play).toHaveBeenCalledTimes(1);
    expect(early.ready.mock.invocationCallOrder[0]).toBeLessThan(early.media.play.mock.invocationCallOrder[0]);
    const late = setup('youtube-video');
    await late.arrive();
    say(late.button, 'click');
    expect(late.media.play).toHaveBeenCalledTimes(1);
  });

  it('the button goes when the service\'s player comes, however it was started, and takes the keyboard there only if it had it', async () => {
    for (const focused of [true, false]) {
      const s = setup('vimeo-video');
      await s.arrive();
      if (focused) s.doc.activeElement = s.button;
      say(s.media, 'loadstart');
      expect([s.button.isConnected, s.attributes.has('controls')]).toEqual([false, true]);
      expect(s.frame.focus.mock.calls).toEqual(focused ? [[{ preventScroll: true }]] : []);
    }
  });

  it('does nothing once stopped, or when the code didn\'t come', async () => {
    const stopped = setup('youtube-video');
    stopped.stop();
    await stopped.arrive();
    const undefinedYet = setup('youtube-video', { defined: false });
    await undefinedYet.arrive();
    for (const s of [stopped, undefinedYet]) expect([s.media.source, s.ready.mock.calls.length]).toEqual([null, 0]);
  });

  it('waits until its code comes, and says so when it can\'t', async () => {
    const s = setup('vimeo-video');
    expect(isWaiting(s.media as unknown as Element)).toBe(true);
    await s.arrive();
    expect([isWaiting(s.media as unknown as Element), s.failed.mock.calls.length]).toEqual([false, 0]);
    const lost = setup('vimeo-video');
    await lost.lose();
    expect([isWaiting(lost.media as unknown as Element), lost.failed.mock.calls.length, lost.ready.mock.calls.length]).toEqual([true, 1, 0]);
    const gone = setup('vimeo-video');
    gone.stop();
    await gone.lose();
    expect(gone.failed).not.toHaveBeenCalled();
  });

  it('a Vimeo video has ended only until it plays or moves again', async () => {
    const { media } = setup('vimeo-video', { start: false }) as unknown as { media: EventTarget & { ended: boolean } };
    const seen = ['ended', 'play', 'ended', 'seeking'].map((type) => { say(media, type); return media.ended; });
    expect(seen).toEqual([true, false, true, false]);
  });
});

it('Vimeo is told not to track, and shows its own controls only when it keeps them', () => {
  expect(embedEngine('vimeo-video', true, 'x')).toEqual({ vimeo: { dnt: true, controls: true } });
  expect(embedEngine('vimeo-video', false, 'x')).toEqual({ vimeo: { dnt: true } });
  expect(['youtube-video', 'vimeo-video', 'mux-video', 'video', 'toString'].map((localName) => isEmbed({ localName } as Element))).toEqual([true, true, false, false, false]);
});
