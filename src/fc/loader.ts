export interface LoaderDeps {
  importModule: (url: string) => Promise<unknown>;
  addStylesheet: (href: string) => Promise<unknown>;
}

/**
 * Loads the stylesheet, then the player module, once. A failed import resolves false and the next
 * load() tries once more; after that the failure sticks.
 */
export function createLoader({ importModule, addStylesheet }: LoaderDeps, { js, css }: { js: string; css: string }) {
  let promise: Promise<boolean> | null = null;
  let failed = false;
  let retried = false;
  const attempt = (url: string): Promise<boolean> => {
    failed = false;
    const run = (async () => {
      try { await addStylesheet(css); } catch { /* the module still works unstyled */ }
      try { await importModule(url); return true; } catch { return false; }
    })().then((ok) => { failed = !ok; return ok; });
    return run;
  };
  return {
    load(): Promise<boolean> {
      if (!promise) promise = attempt(js);
      else if (failed && !retried) { retried = true; promise = attempt(js + (js.includes('?') ? '&' : '?') + 'r=1'); }
      return promise;
    },
  };
}

/** True for an element that is, or contains, a Cueflag player, or a playlist (whose first player may be a refusal). */
export function containsPlayer(node: Node): boolean {
  if (node.nodeType !== 1) return false;
  const el = node as Element;
  return el.matches('.cueflag, .cueflag-playlist') || el.querySelector('.cueflag, .cueflag-playlist') !== null;
}
