// The Node side of the e2e tests (tsconfig types only the browser side, and @types/node isn't
// installed): just what the specs and wp.ts use.
declare const process: { env: Record<string, string | undefined>; pid: number; kill(pid: number, signal?: number): true };

declare module 'node:child_process' {
  export function execFileSync(
    file: string,
    args: readonly string[],
    options: { encoding: 'utf8'; env?: Record<string, string | undefined>; timeout?: number; stdio?: readonly ('pipe' | 'ignore' | 'inherit')[] },
  ): string;
}

declare module 'node:fs' {
  export function mkdirSync(path: string): void;
  export function readFileSync(path: string): { toString(): string };
  export function writeFileSync(path: string, data: string): void;
  export function rmSync(path: string, options?: { recursive?: boolean; force?: boolean }): void;
  export function statSync(path: string): { mtimeMs: number; isDirectory(): boolean };
  export function readdirSync(path: string): string[];
}
declare module 'node:os' {
  export function tmpdir(): string;
}
declare module 'node:path' {
  export function join(...parts: string[]): string;
}
declare const Buffer: { alloc(size: number, fill?: number): never };
interface NodeHash { update(data: string): NodeHash; digest(encoding: 'hex' | 'base64url'): string }
declare module 'node:crypto' {
  export function createHash(algorithm: 'sha256'): NodeHash;
  export function createHmac(algorithm: 'sha256', key: string): NodeHash;
}
