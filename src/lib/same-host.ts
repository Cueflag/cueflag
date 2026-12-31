/**
 * Whether a REST endpoint stays on this page's host: root-relative, with no backslash or control
 * character anywhere (the URL parser drops tabs and newlines and reads `\` as `/`, so
 * `/\t/evil.example/` is `//evil.example/`), and, in a browser, resolving to this page's origin.
 * The nonce travels with the request, so it must never leave the site.
 */
export function sameHost(endpoint: string): boolean {
  if (!endpoint.startsWith('/') || endpoint.startsWith('//') || /[\u0000-\u001F\u007F\\]/.test(endpoint)) return false;
  const here = (globalThis as { location?: Location }).location;
  if (!here?.href) return true; // not in a browser (tests): the string checks above stand
  try {
    return new URL(endpoint, here.href).origin === here.origin;
  } catch {
    return false;
  }
}
