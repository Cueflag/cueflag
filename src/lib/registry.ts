export class PlayerRegistry<T> {
  readonly #items = new Set<T>();
  add(item: T): void { this.#items.add(item); }
  delete(item: T): void { this.#items.delete(item); }
  others(item: T): T[] { return [...this.#items].filter((i) => i !== item); }
}
