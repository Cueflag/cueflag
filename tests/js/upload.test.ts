import { beforeEach, describe, expect, it, vi } from 'vitest';

type Handler = (e: { detail?: unknown }) => void;
const fake = vi.hoisted(() => ({
  handlers: {} as Record<string, Handler>,
  abort: vi.fn(),
  createUpload: vi.fn(),
}));

vi.mock('@mux/upchunk', () => ({ createUpload: fake.createUpload }));

import { send, UploadError } from '../../src/editor/upload';

const URL_SECRET = 'https://storage.googleapis.com/video-storage-xyz/secret-token-12345?upload_id=abc';
const file = (size: number) => ({ size, name: 'a.mp4' }) as unknown as File;
const emit = (name: string, detail?: unknown) => fake.handlers[name]({ detail });

function start(over: Partial<Parameters<typeof send>[0]> = {}) {
  const onProgress = vi.fn();
  const onOffline = vi.fn();
  const handle = send({ url: URL_SECRET, file: file(100), maxBytes: 1000, onProgress, onOffline, ...over });
  return { handle, onProgress, onOffline };
}

beforeEach(() => {
  fake.handlers = {};
  fake.abort.mockReset();
  fake.createUpload.mockReset();
  fake.createUpload.mockImplementation(() => ({
    on: (name: string, fn: Handler) => {
      fake.handlers[name] = fn;
    },
    abort: fake.abort,
  }));
});

describe('send', () => {
  it('creates the upload with the url, file and 5 attempts, and no chunk size', () => {
    const f = file(100);
    start({ file: f });
    expect(fake.createUpload).toHaveBeenCalledTimes(1);
    expect(fake.createUpload).toHaveBeenCalledWith({ endpoint: URL_SECRET, file: f, attempts: 5 });
  });

  it('maps progress to whole percents between 0 and 100', () => {
    const { onProgress } = start();
    emit('progress', 12.4);
    emit('progress', 99.6);
    emit('progress', 140);
    emit('progress', -3);
    emit('progress', 'x');
    expect(onProgress.mock.calls.map((c) => c[0])).toEqual([12, 100, 100, 0, 0]);
  });

  it('resolves ok on success', async () => {
    const { handle } = start();
    emit('success');
    await expect(handle.done).resolves.toBe('ok');
  });

  it('rejects with a fixed code on error, never UpChunk\'s message', async () => {
    const { handle } = start();
    emit('error', { message: `PUT ${URL_SECRET} failed`, chunkNumber: 2, attempts: 5 });
    const err = await handle.done.then(() => null, (e: unknown) => e);
    expect(err).toBeInstanceOf(UploadError);
    expect((err as UploadError).code).toBe('upload_failed');
    expect((err as UploadError).message).toBe('upload_failed');
    expect(JSON.stringify(err)).not.toContain('secret-token');
    expect(String((err as Error).stack)).not.toContain('secret-token');
  });

  it('rejects upload_failed when UpChunk throws while being created', async () => {
    fake.createUpload.mockImplementation(() => {
      throw new Error(`bad endpoint ${URL_SECRET}`);
    });
    const { handle } = start();
    const err = await handle.done.then(() => null, (e: unknown) => e);
    expect((err as UploadError).code).toBe('upload_failed');
    expect((err as Error).message).not.toContain('secret-token');
    expect(() => handle.abort()).not.toThrow();
  });

  it('aborts UpChunk once however often abort is called, and settles done', async () => {
    const { handle } = start();
    handle.abort();
    handle.abort();
    handle.abort();
    expect(fake.abort).toHaveBeenCalledTimes(1);
    const err = await handle.done.then(() => null, (e: unknown) => e);
    expect((err as UploadError).code).toBe('aborted');
  });

  it('keeps a success that came before abort', async () => {
    const { handle } = start();
    emit('success');
    handle.abort();
    await expect(handle.done).resolves.toBe('ok');
  });

  it('reports offline and online', () => {
    const { onOffline } = start();
    emit('offline');
    emit('online');
    expect(onOffline.mock.calls.map((c) => c[0])).toEqual([true, false]);
  });

  it('rejects too_large without creating an upload, and accepts exactly maxBytes', async () => {
    const { handle } = start({ file: file(1001), maxBytes: 1000 });
    const err = await handle.done.then(() => null, (e: unknown) => e);
    expect((err as UploadError).code).toBe('too_large');
    expect(fake.createUpload).not.toHaveBeenCalled();
    expect(() => handle.abort()).not.toThrow();
    expect(fake.abort).not.toHaveBeenCalled();

    start({ file: file(1000), maxBytes: 1000 });
    expect(fake.createUpload).toHaveBeenCalledTimes(1);
  });

  it('never puts the url in a rejection or a callback', async () => {
    const seen: unknown[] = [];
    const { handle } = start({ onProgress: (p) => seen.push(p), onOffline: (o) => seen.push(o) });
    emit('progress', 50);
    emit('offline');
    emit('error', { message: URL_SECRET });
    const err = await handle.done.then(() => null, (e: unknown) => e);
    seen.push(err, (err as Error).message, (err as UploadError).code);
    expect(JSON.stringify(seen.map(String))).not.toContain('secret-token');
    expect(JSON.stringify(seen)).not.toContain('googleapis');
  });

  it('does not log anything', async () => {
    const spies = (['log', 'info', 'warn', 'error', 'debug'] as const).map((m) => vi.spyOn(console, m).mockImplementation(() => {}));
    const { handle } = start();
    emit('progress', 10);
    emit('error', { message: URL_SECRET });
    await handle.done.catch(() => {});
    spies.forEach((s) => expect(s).not.toHaveBeenCalled());
    spies.forEach((s) => s.mockRestore());
  });

  it('leaves done rejected with aborted when error or success arrive after abort', async () => {
    const { handle } = start();
    handle.abort();
    emit('error', { message: 'x' });
    emit('success');
    const err = await handle.done.then(() => null, (e: unknown) => e);
    expect((err as UploadError).code).toBe('aborted');
  });

  it('calls back into the editor no more once settled', async () => {
    const ends: Array<(h: ReturnType<typeof send>) => void> = [() => emit('success'), () => emit('error', {}), (h) => h.abort()];
    for (const end of ends) {
      const { handle, onProgress, onOffline } = start();
      emit('progress', 10);
      end(handle);
      emit('progress', 90);
      emit('offline');
      emit('online');
      await handle.done.catch(() => {});
      expect(onProgress.mock.calls.map((c) => c[0])).toEqual([10]);
      expect(onOffline).not.toHaveBeenCalled();
    }
  });

  it('raises no unhandled rejection when nobody listens to done', async () => {
    const seen: unknown[] = [];
    const on = (r: unknown) => seen.push(r);
    const proc = process as unknown as { on(e: string, f: (r: unknown) => void): void; off(e: string, f: (r: unknown) => void): void };
    proc.on('unhandledRejection', on);
    try {
      send({ url: URL_SECRET, file: file(5000), maxBytes: 1000, onProgress() {}, onOffline() {} });
      start().handle.abort();
      start();
      emit('error', {});
      fake.createUpload.mockImplementation(() => {
        throw new Error('x');
      });
      start();
      await new Promise((r) => setTimeout(r, 20));
    } finally {
      proc.off('unhandledRejection', on);
    }
    expect(seen).toEqual([]);
  });
});
