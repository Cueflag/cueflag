// Sends a file to a Mux direct-upload URL with UpChunk. The editor loads this module with
// import() only when an upload starts, so UpChunk reaches no other page.
//
// The URL is a bearer secret: it is handed to UpChunk and nowhere else. Nothing here logs it,
// and a rejection carries only one of the fixed codes below, never UpChunk's message (which can
// hold the URL).
import { createUpload } from '@mux/upchunk';
import { percentOf, quiet, UploadError, type UploadErrorCode } from './upload-errors';

export { UploadError, type UploadErrorCode };

export interface SendOptions {
  /** The Mux upload URL, used once and never logged. */
  url: string;
  file: File;
  maxBytes: number;
  onProgress(percent: number): void;
  onOffline(offline: boolean): void;
}

const ATTEMPTS = 5;

export function send(opts: SendOptions): { done: Promise<'ok'>; abort(): void } {
  if (opts.file.size > opts.maxBytes) {
    return { done: quiet(Promise.reject(new UploadError('too_large'))), abort() {} };
  }

  let settled = false;
  let resolveDone!: (v: 'ok') => void;
  let rejectDone!: (e: UploadError) => void;
  const done = quiet(
    new Promise<'ok'>((resolve, reject) => {
      resolveDone = resolve;
      rejectDone = reject;
    }),
  );
  /** Once settled, nothing more reaches the editor, whatever the browser or UpChunk still say. */
  const finish = (code?: UploadErrorCode) => {
    if (settled) return;
    settled = true;
    if (code) rejectDone(new UploadError(code));
    else resolveDone('ok');
  };

  let upload: ReturnType<typeof createUpload>;
  try {
    upload = createUpload({ endpoint: opts.url, file: opts.file, attempts: ATTEMPTS });
  } catch {
    finish('upload_failed');
    return { done, abort() {} };
  }

  upload.on('progress', (e) => {
    if (!settled) opts.onProgress(percentOf(e.detail));
  });
  upload.on('offline', () => {
    if (!settled) opts.onOffline(true);
  });
  upload.on('online', () => {
    if (!settled) opts.onOffline(false);
  });
  upload.on('success', () => finish());
  upload.on('error', () => finish('upload_failed'));

  let aborted = false;
  return {
    done,
    abort() {
      if (aborted) return;
      aborted = true;
      upload.abort();
      // UpChunk raises no event on abort; without this `done` would never settle.
      finish('aborted');
    },
  };
}
