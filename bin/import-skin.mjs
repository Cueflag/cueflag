#!/usr/bin/env node
// Regenerate cueflag/templates/skin.html from the registry's skin.html.
// - every fixed vjs-* id becomes {{uid}}_N, so several players can share a page
//   (underscore: PHP's uids are [a-z0-9-] with -2, -3 suffixes, so _N can't collide)
// - the media placeholder becomes {{media}}
// - a < or > in an attribute value becomes &lt; or &gt;: wptexturize() finds a tag's
//   end by its first >, so keys=">" broke the markup after it
//
// The template is hand-edited after import (the Presto layout), and a rerun
// REPLACES it, so this refuses to overwrite an existing template unless you
// pass --force. After a forced rerun, re-apply the hand edits listed in
// docs/skin-edits.md.
//
//   npm run import-skin -- --force
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const src = path.join(root, 'src/components/videojs/video/skin.html');
const out = path.join(root, 'cueflag/templates/skin.html');
const rel = (p) => path.relative(root, p);

if (existsSync(out) && !process.argv.includes('--force')) {
  console.error(`${rel(out)} exists and may hold hand edits; rerun with --force to replace it.`);
  process.exit(1);
}

let html = readFileSync(src, 'utf8');

// Only ids and the attributes that point at them may carry vjs-* values
// (<media-tooltip trigger>, commandfor, for, aria-*). A vjs-* string anywhere
// else (say, a class) would be rewritten too, so refuse rather than guess.
const idAttr = /\b(?:id|for|commandfor|trigger|aria-[a-z]+)="vjs-[A-Za-z0-9_-]+"/g;
const stray = html.replace(idAttr, '').match(/vjs-[A-Za-z0-9_-]+/g);
if (stray) {
  throw new Error(`${rel(src)}: vjs-* outside id/reference attributes, restrict the replacement: ${[...new Set(stray)].join(', ')}`);
}

const ids = [...new Set(html.match(/vjs-[A-Za-z0-9_-]+/g) ?? [])].sort((a, b) => b.length - a.length);
ids.forEach((id, i) => { html = html.replaceAll(id, `{{uid}}_${i + 1}`); });

// The HTML parser decodes these in attribute values, so the elements see the same keys.
html = html.replace(/="([^"]*)"/g, (_, value) => `="${value.replaceAll('<', '&lt;').replaceAll('>', '&gt;')}"`);

const placeholder = '<!-- Add a compatible media component here. -->';
if (!html.includes(placeholder)) throw new Error(`No media placeholder in ${rel(src)}`);
html = html.replace(placeholder, '{{media}}');

// Every reference must point at an element id in the template. Any {{uid}}_<suffix>
// counts, not just the numbered ones: hand edits add ids such as {{uid}}_seek-back.
const uidRef = /\{\{uid\}\}_[A-Za-z0-9_-]+/g;
const defined = new Set([...html.matchAll(/\bid="([^"]*)"/g)].flatMap((m) => m[1].match(uidRef) ?? []));
const refs = [...html.matchAll(/\b(?:for|commandfor|trigger|aria-[a-z]+)="([^"]*)"/g)].flatMap((m) => m[1].match(uidRef) ?? []);
const dangling = [...new Set(refs.filter((r) => !defined.has(r)))];
if (dangling.length) throw new Error(`References with no matching id: ${dangling.join(', ')}`);

mkdirSync(path.dirname(out), { recursive: true });
writeFileSync(out, html);
console.log(`Wrote ${rel(out)}: ${ids.length} ids tokenized`);
