/**
 * A very small DOM for the tests that run in Node (the suite has no jsdom): just what Cueflag's
 * own elements use of it. Not a general fake.
 */
type Listener = (event: FakeEvent) => void;

export class FakeEvent {
  stopped = false;
  constructor(readonly type: string, readonly init: Record<string, unknown> = {}) { Object.assign(this, init); }
  stopPropagation(): void { this.stopped = true; }
}

export class FakeEl {
  className = '';
  hidden = false;
  textContent = '';
  type = '';
  parentNode: FakeEl | null = null;
  children: FakeEl[] = [];
  attrs = new Map<string, string>();
  focused = false;
  focusCalls: unknown[] = [];
  listeners = new Map<string, Listener[]>();
  /** A <template>'s inert content (a '#fragment'), not part of `children`. */
  content: FakeEl | null = null;
  constructor(readonly tag: string, readonly doc: FakeDoc) {
    if (tag === 'template') this.content = new FakeEl('#fragment', doc);
  }
  /** A copy with its own children (deep) and attributes, not attached anywhere; a template keeps a copy of its content. */
  cloneNode(deep = false): FakeEl {
    const copy = new FakeEl(this.tag, this.doc);
    copy.attrs = new Map(this.attrs);
    copy.className = this.className;
    if (this.content) copy.content = this.content.cloneNode(deep);
    if (deep) for (const c of this.children) copy.append(c.cloneNode(true));
    return copy;
  }
  /** Inserts after this node, in its parent; a '#fragment' brings its children (as a real DocumentFragment does). */
  after(...nodes: FakeEl[]): void {
    const parent = this.parentNode;
    if (!parent) return;
    const flat = nodes.flatMap((n) => (n.tag === '#fragment' ? [...n.children] : [n]));
    for (const n of flat) n.remove();
    for (const n of flat) n.parentNode = parent;
    parent.children.splice(parent.children.indexOf(this) + 1, 0, ...flat);
  }
  /** Descendants with the given tag name (a plain tag selector only), in document order. */
  querySelectorAll(selector: string): FakeEl[] {
    const found: FakeEl[] = [];
    const walk = (el: FakeEl): void => { for (const c of el.children) { if (c.tag === selector) found.push(c); walk(c); } };
    walk(this);
    return found;
  }
  setAttribute(name: string, value: string): void { this.attrs.set(name, value); }
  getAttribute(name: string): string | null { return this.attrs.get(name) ?? null; }
  /** Whether `:popover-open` parses, as in current browsers (older ones throw). Tests set it. */
  static popoverSupport = false;
  /** The selectors Cueflag asks: `:popover-open` (an element with data-popover-open, or a throw where unsupported), an expanded trigger, and a comma list of classes or tag names (document order). */
  querySelector(selector: string): FakeEl | null {
    if (selector.includes(':popover-open')) {
      if (!FakeEl.popoverSupport) throw new SyntaxError('unsupported');
      return this.find((e) => e.attrs.has('data-popover-open'));
    }
    const withAttr = /^([a-z][\w-]*)\[([\w-]+)\]$/.exec(selector); // tag[attribute]
    if (withAttr) return this.find((e) => e.tag === withAttr[1] && e.attrs.has(withAttr[2]));
    if (selector.includes('aria-expanded')) return this.find((e) => e.attrs.get('aria-expanded') === 'true');
    const parts = selector.split(',').map((x) => x.trim());
    return this.find((e) => parts.some((x) => (x.startsWith('.') ? e.classes.includes(x.slice(1)) : e.tag === x)));
  }
  prepend(...nodes: FakeEl[]): void { for (const n of nodes) { n.remove(); n.parentNode = this; } this.children.unshift(...nodes); }
  removeAttribute(name: string): void { this.attrs.delete(name); }
  hasAttribute(name: string): boolean { return this.attrs.has(name); }
  style: Record<string, string> = { minHeight: '' };
  /** What getBoundingClientRect() reports. */
  rectHeight = 0;
  getBoundingClientRect(): { width: number; height: number } { return { width: 640, height: this.rectHeight }; }
  scrolls: unknown[] = [];
  scrollIntoView(options?: unknown): void { this.scrolls.push(options); }
  append(...nodes: FakeEl[]): void { for (const n of nodes) { n.remove(); n.parentNode = this; this.children.push(n); } }
  remove(): void {
    if (!this.parentNode) return;
    this.parentNode.children = this.parentNode.children.filter((c) => c !== this);
    this.parentNode = null;
    if (this.doc.activeElement && (this === this.doc.activeElement || this.contains(this.doc.activeElement))) this.doc.activeElement = null;
  }
  contains(node: FakeEl | null): boolean {
    for (let n = node; n; n = n.parentNode) if (n === this) return true;
    return false;
  }
  captureListeners = new Map<string, Listener[]>();
  addEventListener(type: string, fn: Listener, capture?: boolean): void {
    const map = capture ? this.captureListeners : this.listeners;
    map.set(type, [...(map.get(type) ?? []), fn]);
  }
  removeEventListener(type: string, fn: Listener, capture?: boolean): void {
    const map = capture ? this.captureListeners : this.listeners;
    map.set(type, (map.get(type) ?? []).filter((f) => f !== fn));
  }
  dispatch(type: string, init: Record<string, unknown> = {}): FakeEvent {
    const event = new FakeEvent(type, init);
    const path: FakeEl[] = [];
    for (let n: FakeEl | null = this; n; n = n.parentNode) path.push(n);
    for (const n of [...path].reverse()) for (const fn of n.captureListeners.get(type) ?? []) fn(event); // capture: from the top down
    for (const n of path) { if (event.stopped) break; for (const fn of n.listeners.get(type) ?? []) fn(event); }
    return event;
  }
  focus(options?: unknown): void { this.focusCalls.push(options); this.focused = true; this.doc.activeElement = this; }
  readonly classList = {
    add: (name: string): void => { if (!this.classes.includes(name)) this.className = [...this.classes, name].join(' '); },
    remove: (name: string): void => { this.className = this.classes.filter((c) => c !== name).join(' '); },
    contains: (name: string): boolean => this.classes.includes(name),
  };
  get classes(): string[] { return this.className.split(/\s+/).filter(Boolean); }
  find(predicate: (el: FakeEl) => boolean): FakeEl | null {
    for (const c of this.children) { if (predicate(c)) return c; const f = c.find(predicate); if (f) return f; }
    return null;
  }
}

export class FakeDoc {
  activeElement: FakeEl | null = null;
  fullscreenElement: unknown = null;
  pictureInPictureElement: unknown = null;
  readonly listeners = new Map<string, Array<() => void>>();
  addEventListener(type: string, fn: () => void): void { this.listeners.set(type, [...(this.listeners.get(type) ?? []), fn]); }
  removeEventListener(type: string, fn: () => void): void { this.listeners.set(type, (this.listeners.get(type) ?? []).filter((f) => f !== fn)); }
  fire(type: string): void { for (const fn of this.listeners.get(type) ?? []) fn(); }
  createElement(tag: string): FakeEl { return new FakeEl(tag, this); }
}
