// What both senders (upload.ts for Mux, upload-tus.ts for Bunny) tell the editor.

export type UploadErrorCode = 'upload_failed' | 'too_large' | 'aborted';

/** What `done` rejects with: an Error whose message is its code, so nothing else can leak. */
export class UploadError extends Error {
  readonly code: UploadErrorCode;
  constructor(code: UploadErrorCode) {
    super(code);
    this.name = 'UploadError';
    this.code = code;
  }
}

/** Rounds into 0–100 whatever a sender reports. */
export function percentOf(detail: unknown): number {
  const n = typeof detail === 'number' && Number.isFinite(detail) ? detail : 0;
  return Math.min(100, Math.max(0, Math.round(n)));
}

/** A rejected promise nobody has awaited yet is logged as uncaught; this keeps it quiet. Callers still see the rejection. */
export function quiet<T>(promise: Promise<T>): Promise<T> {
  promise.catch(() => {});
  return promise;
}
