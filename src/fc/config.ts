export interface FcConfig { js: string; css: string; rest: string; i18n: Record<string, string> }

/**
 * On one of the allowed origins, judged the way the browser will resolve it against the page (it
 * strips tabs and newlines first).
 */
function isSafeUrl(value: string, origin: string, allowed: readonly string[]): boolean {
  try {
    return allowed.includes(new URL(value, origin).origin);
  } catch {
    return false;
  }
}

/** An http(s) origin, as `new URL(…).origin` gives it; '' for anything else (an opaque "null", say). */
function httpOrigin(value: string | undefined): string {
  if (!value) return '';
  try {
    const url = new URL(value);
    return (url.protocol === 'https:' || url.protocol === 'http:') && url.origin === value ? value : '';
  } catch {
    return '';
  }
}

/**
 * Parse the #cueflag-fc-config JSON. Null (so the loader does nothing) unless every field is valid.
 * `js` and `css` may be on the page's origin or on `assetOrigin`, the origin the loader itself came
 * from (a CDN that rewrites plugin asset URLs). `rest` carries the nonce: the page's origin only.
 */
export function readConfig(text: string | null | undefined, origin: string, assetOrigin?: string): FcConfig | null {
  if (!text) return null;
  let data: unknown;
  try { data = JSON.parse(text); } catch { return null; }
  if (!data || typeof data !== 'object' || Array.isArray(data)) return null;
  const { js, css, rest, i18n } = data as Record<string, unknown>;
  if (typeof js !== 'string' || typeof css !== 'string' || typeof rest !== 'string') return null;
  const loader = httpOrigin(assetOrigin);
  const assets = loader ? [origin, loader] : [origin];
  if (!isSafeUrl(js, origin, assets) || !isSafeUrl(css, origin, assets) || !isSafeUrl(rest, origin, [origin])) return null;
  if (!i18n || typeof i18n !== 'object' || Array.isArray(i18n)) return null;
  if (!Object.values(i18n).every((v) => typeof v === 'string')) return null;
  return { js, css, rest, i18n: i18n as Record<string, string> };
}
