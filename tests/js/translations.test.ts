import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { parseAst } from 'vite';
import { describe, expect, it } from 'vitest';

/*
 * Text a person reads has to go through WordPress's translations: __() in the editor's scripts, and a
 * string from PHP in the front end's. This reads every script and lists English that does neither.
 * (TranslationsTest does the same for PHP. The player's own controls are Video.js's, which has its
 * languages; src/components/videojs is its skin.)
 */

const files = (dir: string, kind = /\.(ts|js)$/): string[] => readdirSync(dir).flatMap((name) => {
  const path = join(dir, name);
  return statSync(path).isDirectory() ? (path.endsWith('videojs') ? [] : files(path, kind)) : kind.test(name) ? [path] : [];
});

/** Reads like text for a person: a capital and more words, or one capitalized word on its own. */
const READS = /(^|[^\w])[A-Z][a-z’]+ [a-z]{2,}|^[A-Z][a-z]{2,}[.…:]?$/;
const TRANSLATES = new Set(['__', '_n', '_x', '_nx']);

type Node = { type: string; start: number; [key: string]: unknown };
const isNode = (v: unknown): v is Node => typeof v === 'object' && v !== null && typeof (v as Node).type === 'string';

function untranslated(path: string): string[] {
  const code = readFileSync(path).toString();
  const out: string[] = [];
  const visit = (node: Node, known: boolean): void => {
    if (node.type === 'CallExpression') {
      const callee = node.callee as Node & { name?: string; property?: { name?: string } };
      known ||= TRANSLATES.has(callee.name ?? callee.property?.name ?? '');
    }
    const text = node.type === 'Literal' && typeof node.value === 'string' ? node.value
      : node.type === 'TemplateElement' ? (node.value as { cooked?: string }).cooked ?? '' : '';
    if (text && !known && READS.test(text)) out.push(text);
    for (const [key, value] of Object.entries(node)) {
      if (key === 'parent') continue;
      for (const child of Array.isArray(value) ? value : [value]) if (isNode(child)) visit(child, known);
    }
  };
  visit(parseAst(code, { lang: path.endsWith('.ts') ? 'ts' : 'js' }) as unknown as Node, false);
  return out;
}

/** Every text PHP translates: a front-end fallback is one of them, so the page is sent its translation. */
const php = files('cueflag/includes', /\.php$/).map((f) => readFileSync(f).toString()).join('\n');
const fromPhp = (text: string): boolean => php.includes(`__( '${text}', 'cueflag' )`);

/** Not text: keys of the keyboard, and a brand. */
const NOT_TEXT = new Set(['Enter', 'Escape', 'Home', 'End', 'Vimeo']);

describe('text that skips translation', () => {
  const left = (dir: string, fine: (text: string) => boolean): string[] => files(dir).flatMap((f) => untranslated(f).filter((t) => !NOT_TEXT.has(t) && !fine(t)).map((t) => `${f}: ${t}`));
  it('none in the editor scripts', () => {
    // "Playlist" and "Videos" are Presto's own headings, looked for. "Captions" is the name a new captions track starts with when its language has none: the author edits it, and viewers read it.
    expect(left('cueflag/blocks', (t) => ['Captions', 'Playlist', 'Videos'].includes(t))).toEqual([]);
  });
  it('none in the front end that PHP does not send translated', () => {
    expect(left('src', fromPhp)).toEqual([]);
  });
});
