// The one Node API the parity test needs; the project has no @types/node.
declare module 'node:vm' {
  export function runInNewContext(code: string, context?: object, options?: { filename?: string }): unknown;
}
