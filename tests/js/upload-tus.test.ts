import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const fake = vi.hoisted(() => ({ made: [] as { file: unknown; o: Record<string, any>; start: any; abort: any }[] }));
vi.mock('tus-js-client', () => ({
  Upload: class {
    start = vi.fn();
    abort = vi.fn(() => Promise.resolve());
    constructor(file: unknown, o: Record<string, any>) {
      fake.made.push({ file, o, start: this.start, abort: this.abort });
    }
  },
}));

import { send } from '../../src/editor/upload-tus';
import { UploadError } from '../../src/editor/upload-errors';

const ticket = { endpoint: 'https://video.bunnycdn.com/tusupload', library: '7', id: 'eb1c4f77-0cda-46be-b47d-1118ad7c2ffe', signature: 'secret-signature', expires: 1800000000 };
const listeners = new Map<string, Set<() => void>>();
const network = { onLine: true };
const go = (name: 'online' | 'offline') => {
  network.onLine = name === 'online';
  [...(listeners.get(name) ?? [])].forEach((fn) => fn());
};

function start(over: Record<string, unknown> = {}) {
  const onProgress = vi.fn();
  const onOffline = vi.fn();
  const file = { size: 100, name: 'a.mov', type: 'video/quicktime' } as unknown as File;
  const handle = send({ ticket, file, title: 'My talk', maxBytes: 1000, onProgress, onOffline, ...over });
  return { handle, onProgress, onOffline, tus: fake.made[0] };
}
const code = (p: Promise<unknown>) => p.then(() => 'ok', (e: UploadError) => e.code);
const refused = (status: number) => ({ originalResponse: { getStatus: () => status } });

beforeEach(() => {
  fake.made = [];
  listeners.clear();
  network.onLine = true;
  vi.stubGlobal('navigator', network);
  vi.stubGlobal('window', {
    addEventListener: (n: string, f: () => void) => listeners.set(n, (listeners.get(n) ?? new Set()).add(f)),
    removeEventListener: (n: string, f: () => void) => listeners.get(n)?.delete(f),
  });
});
afterEach(() => vi.unstubAllGlobals());

describe('sending a file to Bunny', () => {
  it('signs the request for that one video and keeps nothing in the browser', () => {
    const { tus } = start();
    expect(tus.o).toMatchObject({
      endpoint: ticket.endpoint,
      storeFingerprintForResuming: false,
      metadata: { filetype: 'video/quicktime', title: 'My talk' },
      headers: { AuthorizationSignature: 'secret-signature', AuthorizationExpire: '1800000000', LibraryId: '7', VideoId: ticket.id },
    });
    expect(tus.start).toHaveBeenCalledTimes(1);
  });

  it('sends nothing for a file too large, or to any other address', async () => {
    expect(await code(start({ maxBytes: 99 }).handle.done)).toBe('too_large');
    expect(await code(start({ ticket: { ...ticket, endpoint: 'https://example.com/' } }).handle.done)).toBe('upload_failed');
    expect(fake.made).toHaveLength(0);
  });

  it('reports whole percents, then success', async () => {
    const { handle, tus, onProgress } = start();
    tus.o.onProgress(1, 3);
    tus.o.onProgress(0, 0);
    tus.o.onSuccess();
    tus.o.onProgress(3, 3);
    expect(onProgress.mock.calls).toEqual([[33], [0]]);
    expect(await code(handle.done)).toBe('ok');
  });

  it('retries what can pass, not a refusal', () => {
    const retry = (s: number) => start().tus.o.onShouldRetry(refused(s));
    expect([0, 409, 423, 429, 500, 503].map(retry)).toEqual([true, true, true, true, true, true]);
    expect([400, 401, 403, 404, 413].map(retry)).toEqual([false, false, false, false, false]);
    network.onLine = false;
    expect(retry(500)).toBe(false);
  });

  it('fails with a fixed code: the signature is in no error', async () => {
    const { handle, tus } = start();
    tus.o.onError(new Error('failed: secret-signature'));
    const e = await handle.done.catch((x: UploadError) => x);
    expect(String(e) + JSON.stringify(e) + (e as Error).stack).not.toContain('secret-signature');
    expect((e as UploadError).code).toBe('upload_failed');
  });

  it('waits while offline, then goes on from where it was', async () => {
    const { handle, tus, onOffline } = start();
    network.onLine = false;
    tus.o.onError(new Error('network')); // before the browser says so
    go('offline');
    expect(onOffline.mock.calls).toEqual([[true]]);
    go('online');
    expect(onOffline.mock.calls).toEqual([[true], [false]]);
    expect(tus.start).toHaveBeenCalledTimes(2);
    tus.o.onSuccess();
    expect(await code(handle.done)).toBe('ok');
    go('offline');
    expect(onOffline).toHaveBeenCalledTimes(2);
  });

  it('stops for good when cancelled, offline or not', async () => {
    const { handle, tus } = start();
    go('offline');
    handle.abort();
    handle.abort();
    go('online');
    expect(tus.start).toHaveBeenCalledTimes(1);
    expect(tus.abort).toHaveBeenLastCalledWith(false); // never asks Bunny to delete: the server does
    expect(await code(handle.done)).toBe('aborted');
  });
});
