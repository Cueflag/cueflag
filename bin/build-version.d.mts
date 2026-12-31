// Types for bin/build-version.mjs, which tests/js/build-version.test.ts imports.
export function versionHash(js: string | Uint8Array, css: string | Uint8Array, fc?: string | Uint8Array, upload?: string | Uint8Array): string;
export function buildVersion(): { name: string; apply: 'build'; writeBundle(options: { dir?: string }): void };
