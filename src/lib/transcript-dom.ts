import { cleanElement, type Slot, type TranscriptConfig } from './transcript';

/**
 * The REST body as nodes to put in the page. The server escaped every word (decision 39); the
 * HTML is parsed in a <template>, whose content is inert (no script runs, nothing loads, no
 * custom element upgrades). Then it is rebuilt from an allow-list of what TranscriptView::body()
 * prints (cleanElement()), with createElement and text nodes, so nothing else the server sent
 * reaches the page: no other element, attribute, namespace (svg, math) or nesting.
 * Needs a DOM (Vitest runs in node), so the browser check covers it with a hostile body.
 */
export function rebuildTranscript(html: string, level: TranscriptConfig['heading'], doc: Document = document): DocumentFragment {
  const tpl = doc.createElement('template');
  tpl.innerHTML = html;
  const out = doc.createDocumentFragment();
  copy(tpl.content, 'root', out, level, doc);
  return out;
}

const HTML_NS = 'http://www.w3.org/1999/xhtml';

/** Copies `from`'s children into `to`, keeping only what cleanElement() allows, and text as text. */
function copy(from: ParentNode, slot: Slot, to: Node, level: TranscriptConfig['heading'], doc: Document): void {
  for (const node of from.childNodes) {
    if (node.nodeType === Node.TEXT_NODE) {
      if (slot !== 'root') to.appendChild(doc.createTextNode((node as Text).data));
      continue;
    }
    if (node.nodeType !== Node.ELEMENT_NODE) continue;
    const el = node as Element;
    if (el.namespaceURI !== HTML_NS) continue; // <svg>, <math> and what they hold
    const attrs: Record<string, string> = {};
    for (const a of el.attributes) attrs[a.name] = a.value;
    const clean = cleanElement(slot, el.localName, attrs, level);
    if (!clean) continue;
    const made = doc.createElement(clean.tag);
    for (const [k, v] of Object.entries(clean.attrs)) made.setAttribute(k, v);
    copy(el, clean.kind, made, level, doc);
    to.appendChild(made);
  }
}
