// Sends a file to Bunny Stream over TUS (tus-js-client). The editor loads this module with
// import() only when an upload to Bunny starts, so tus-js-client reaches no other page.
//
// The signature lets its holder write one video for six hours: it goes into the request headers
// and nowhere else. Nothing here logs, nothing is kept in the browser's storage (so an upload
// doesn't resume after a reload), and a rejection carries only a fixed code: tus's own errors
// hold the request.
import { Upload, type DetailedError } from 'tus-js-client';
import { percentOf, quiet, UploadError, type UploadErrorCode } from './upload-errors';

export interface TusOptions {
  /** What POST /bunny/uploads answered. */
  ticket: { endpoint: string; library: string; id: string; signature: string; expires: number };
  file: File;
  title: string;
  maxBytes: number;
  onProgress(percent: number): void;
  onOffline(offline: boolean): void;
}

const ENDPOINT = 'https://video.bunnycdn.com/tusupload';
const RETRY = [0, 1000, 3000, 8000, 20000];

const online = () => typeof navigator === 'undefined' || navigator.onLine !== false;

export function send(opts: TusOptions): { done: Promise<'ok'>; abort(): void } {
  const refuse = (code: UploadErrorCode) => ({ done: quiet(Promise.reject<'ok'>(new UploadError(code))), abort() {} });
  if (opts.file.size > opts.maxBytes) return refuse('too_large');
  if (opts.ticket.endpoint !== ENDPOINT) return refuse('upload_failed'); // the file goes to Bunny or nowhere

  let settled = false;
  let paused = false;
  let resolveDone!: (v: 'ok') => void;
  let rejectDone!: (e: UploadError) => void;
  const done = quiet(
    new Promise<'ok'>((resolve, reject) => {
      resolveDone = resolve;
      rejectDone = reject;
    }),
  );
  const finish = (code?: UploadErrorCode) => {
    if (settled) return;
    settled = true;
    window.removeEventListener('offline', pause);
    window.removeEventListener('online', resume);
    if (code) rejectDone(new UploadError(code));
    else resolveDone('ok');
  };

  // A lost connection pauses the upload for as long as it lasts; tus asks Bunny how far it got, then goes on.
  function pause() {
    if (settled || paused) return;
    paused = true;
    opts.onOffline(true);
    void upload.abort(false).catch(() => {});
  }
  function resume() {
    if (settled || !paused) return;
    paused = false;
    opts.onOffline(false);
    upload.start();
  }

  const upload = new Upload(opts.file, {
    endpoint: opts.ticket.endpoint,
    headers: {
      AuthorizationSignature: opts.ticket.signature,
      AuthorizationExpire: String(opts.ticket.expires),
      LibraryId: opts.ticket.library,
      VideoId: opts.ticket.id,
    },
    metadata: { filetype: opts.file.type || 'video/mp4', title: opts.title },
    retryDelays: RETRY,
    storeFingerprintForResuming: false,
    onShouldRetry(error) {
      const status = (error as DetailedError).originalResponse?.getStatus() ?? 0;
      return online() && (status < 400 || status >= 500 || [409, 423, 429].includes(status));
    },
    onProgress(sent, total) {
      if (!settled && !paused) opts.onProgress(percentOf(total > 0 ? (sent / total) * 100 : 0));
    },
    onSuccess: () => finish(),
    onError() {
      if (online()) finish('upload_failed');
      else pause(); // the request failed before the browser said it was offline
    },
  });
  window.addEventListener('offline', pause);
  window.addEventListener('online', resume);
  if (online()) upload.start();
  else pause();

  return {
    done,
    abort() {
      if (settled) return;
      finish('aborted');
      // Only stops sending: the server deletes the video, once Bunny says it never got the whole file.
      void upload.abort(false).catch(() => {});
    },
  };
}
