import { describe, expect, it, vi } from 'vitest';
import { CaptionsTrack, cueText, languageLabel, type TrackCue } from '../../src/elements/captions-track';

const config = { endpoint: '/cues/', ref: 'r'.repeat(42), nonce: '', label: 'Captions', own: true };
const cues = { cues: [[0, 2, 'One & <two>'], [2, 2, 'no length'], [3, 5, 'Three']], language: 'en' };
const answer = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
const settle = async () => { for (let i = 0; i < 20; i++) await Promise.resolve(); await new Promise((r) => setTimeout(r, 0)); };

class Media extends EventTarget {
  paused = true;
  readyState = 0;
  play(readyState = this.readyState) { this.paused = false; this.readyState = readyState; this.dispatchEvent(new Event('play')); }
  metadata() { this.readyState = 1; this.dispatchEvent(new Event('loadedmetadata')); }
}

function setup(own = true, fetcher = vi.fn(async () => answer(cues)) as ReturnType<typeof vi.fn>) {
  const media = new Media();
  const remove = vi.fn();
  const add = vi.fn((_: { label: string; language: string; cues: TrackCue[] }) => remove as () => void);
  const has = vi.fn(() => false);
  const track = new CaptionsTrack(media as unknown as HTMLVideoElement, { ...config, own }, {
    hasCaptions: has, add, locales: ['en'], options: { fetcher: fetcher as unknown as typeof fetch },
  });
  track.start();
  return { media, add, remove, has, track, fetcher };
}

describe('CaptionsTrack', () => {
  it('asks for nothing until the video plays, then adds the cues once', async () => {
    const { media, add, fetcher } = setup();
    media.metadata();
    await settle();
    expect(fetcher).not.toHaveBeenCalled();
    media.play();
    await settle();
    media.play();
    await settle();
    expect(fetcher).toHaveBeenCalledTimes(1);
    expect(fetcher.mock.calls[0][0]).toBe('/cues/' + config.ref);
    expect(add).toHaveBeenCalledTimes(1);
    expect(add.mock.calls[0][0]).toEqual({ label: 'English', language: 'en', cues: [
      { startTime: 0, endTime: 2, text: 'One &amp; &lt;two>' }, { startTime: 3, endTime: 5, text: 'Three' },
    ] });
  });

  it('the host\'s captions wait for the metadata, and only for a stream with none of its own', async () => {
    const none = setup(false);
    none.media.play();
    await settle();
    expect(none.fetcher).not.toHaveBeenCalled();
    none.media.metadata();
    await settle();
    expect(none.add).toHaveBeenCalledTimes(1);

    const some = setup(false);
    some.has.mockReturnValue(true);
    some.media.play(1);
    await settle();
    expect(some.fetcher).not.toHaveBeenCalled();
  });

  it('the author\'s file is added whatever the stream has', async () => {
    const { media, has, add } = setup(true);
    has.mockReturnValue(true);
    media.play();
    await settle();
    expect(add).toHaveBeenCalledTimes(1);
  });

  it('asks again at the next play after a failure, but not when there are none', async () => {
    const failing = vi.fn().mockRejectedValueOnce(new TypeError('offline')).mockImplementation(async () => answer(cues));
    const a = setup(true, failing);
    a.media.play();
    await settle();
    expect(a.add).not.toHaveBeenCalled();
    a.media.play();
    await settle();
    expect(a.add).toHaveBeenCalledTimes(1);

    const b = setup(true, vi.fn(async () => answer({ code: 'cueflag_no_cues' }, 404)));
    b.media.play();
    await settle();
    b.media.play();
    await settle();
    expect(b.fetcher).toHaveBeenCalledTimes(1);
    expect(b.add).not.toHaveBeenCalled();
  });

  it('stop() takes the track away, drops an answer on its way, and start() loads again', async () => {
    const { media, add, remove, track, fetcher } = setup();
    media.play();
    track.stop();
    await settle();
    expect(add).not.toHaveBeenCalled();
    track.start(); // still playing
    await settle();
    expect(add).toHaveBeenCalledTimes(1);
    expect(track.added).toBe(true);
    track.stop();
    expect(track.added).toBe(false);
    expect(remove).toHaveBeenCalledTimes(1);
    media.play();
    await settle();
    expect(fetcher).toHaveBeenCalledTimes(2);
  });

  it('stopped and started while an answer is on its way: loads for the new start', async () => {
    const { media, add, track } = setup();
    media.play();
    track.stop();
    track.start();
    await settle();
    expect(add).toHaveBeenCalledTimes(1);
  });

  it('adds no empty track', async () => {
    const { media, add } = setup(true, vi.fn(async () => answer({ cues: [] })));
    media.play();
    await settle();
    expect(add).not.toHaveBeenCalled();
  });
});

it('names a language in the page\'s, else falls back', () => {
  expect(languageLabel('pt-BR', 'Captions', ['en'])).toBe('Brazilian Portuguese');
  expect(languageLabel('en', 'Untertitel', ['de'])).toBe('Englisch');
  for (const tag of ['', 'qqq', 'not a tag']) expect(languageLabel(tag, 'Captions', ['en'])).toBe('Captions');
  expect(cueText('a < b && c > d')).toBe('a &lt; b &amp;&amp; c > d');
});
