// Writes cueflag/third-party-licenses.txt: every library built into the plugin's scripts, with its
// license. Run it after `npm run build` (it reads the source maps to see what really went in).
//   node bin/licenses.mjs           writes the file
//   node bin/licenses.mjs --check   fails if the file is out of date, or a license isn't on the list
import { existsSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import path from 'node:path';

const root = path.join(import.meta.dirname, '..');
const build = path.join(root, 'cueflag/assets/build');
const out = path.join(root, 'cueflag/third-party-licenses.txt');
/** Licenses that may be combined into a "GPL 2 or later" work. Apache 2.0 needs the "or later": it fits GPL 3. */
const FINE = ['MIT', 'ISC', 'BSD-2-Clause', 'BSD-3-Clause', 'BlueOak-1.0.0', 'Apache-2.0', '0BSD', 'Zlib'];
/**
 * Published as one file, with other people's code inside that our source maps don't show. Read instead:
 * their dependencies, their own source map, and the copyright notices in the file. What isn't
 * installed here has its license in licenses/inside.json, for one version of the library it is in.
 */
const PREBUILT = {
  '@mux/upchunk': ['dist/upchunk.mjs', 'dist/upchunk.mjs.map'],
  '@vimeo/player': ['dist/player.es.js', 'dist/player.js.map'],
  'hls.js': ['dist/hls.mjs', 'dist/hls.mjs.map'],
  'mux-embed': ['dist/mux.mjs', null],
};
const known = JSON.parse(readFileSync(path.join(import.meta.dirname, 'licenses/inside.json'), 'utf8'));

const maps = existsSync(build) ? readdirSync(build).filter((f) => f.endsWith('.map')) : [];
if (!maps.length) throw new Error('No source maps in cueflag/assets/build: run `npm run build` first.');
const read = (name) => JSON.parse(readFileSync(path.join(root, 'node_modules', name, 'package.json'), 'utf8'));
const names = new Set();
const problems = [];
/** The packages a source map names. "src" is event-target-shim's own folder, in upchunk's. */
const named = (file) => JSON.parse(readFileSync(file, 'utf8')).sources
  .map((source) => [...source.matchAll(/node_modules\/((?:@[^/]+\/)?[^/]+)/g)].at(-1)?.[1])
  .filter((name) => name && name !== 'src');
for (const map of maps) for (const name of named(path.join(build, map))) names.add(name);
const inside = (name) => {
  for (const dependency of Object.keys(read(name).dependencies ?? {})) {
    if (names.has(dependency)) continue;
    names.add(dependency);
    inside(dependency);
  }
};
const extra = new Set();
const notices = [];
for (const [name, [file, map]] of Object.entries(PREBUILT)) {
  if (!names.has(name)) continue;
  inside(name);
  const dir = path.join(root, 'node_modules', name);
  const here = `${name} ${read(name).version}`;
  for (const other of map ? named(path.join(dir, map)) : []) {
    if (existsSync(path.join(root, 'node_modules', other))) names.add(other);
    else if (known[other]) extra.add(other);
    else problems.push(`${other}, inside ${here}: add its license to bin/licenses/inside.json`);
  }
  for (const [other, { inside: host }] of Object.entries(known)) {
    if (!host.startsWith(`${name} `)) continue;
    if (host === here) extra.add(other);
    else problems.push(`${other} was checked for ${host}, and this is ${here}: check it again`);
  }
  for (const [comment] of readFileSync(path.join(dir, file), 'utf8').matchAll(/\/\*[\s\S]*?\*\//g)) {
    if (/copyright|\(c\)/i.test(comment)) notices.push(`In ${here}:\n\n${comment.replace(/^[ \t]+\*/gm, ' *')}`);
  }
}

const parts = [...names].sort().map((name) => {
  const dir = path.join(root, 'node_modules', name);
  const { version, license, licenses, homepage, repository } = read(name);
  const file = readdirSync(dir).find((f) => /^(licen[cs]e|copying)/i.test(f));
  const kind = license ?? licenses?.map?.((l) => l.type).join(' OR ') ?? '';
  const text = file ? readFileSync(path.join(dir, file), 'utf8').trim() : '';
  if (!FINE.includes(kind) && !/permission is hereby granted, free of charge/i.test(text)) problems.push(`${name}: license "${kind || 'not stated'}"`);
  const where = homepage ?? (typeof repository === 'string' ? repository : repository?.url) ?? '';
  return { name, head: `${name} ${version}\n${kind || 'MIT (its license file)'}${where ? `\n${where}` : ''}`, text: text || `(No license file in the package. Its package.json says ${kind || 'nothing'}.)`, kind };
});
for (const name of extra) {
  const { version, inside: host, license, homepage, text } = known[name];
  if (!FINE.includes(license)) problems.push(`${name}: license "${license}"`);
  parts.push({ name, head: `${name} ${version}, inside ${host}\n${license}\n${homepage}`, text, kind: license });
}
if (problems.length) throw new Error(`Check these licenses by hand:\n${problems.join('\n')}`);

// Packages with the very same text (Video.js's, all Apache 2.0) share one copy of it.
const groups = new Map();
for (const p of parts) groups.set(p.text, [...(groups.get(p.text) ?? []), p.head]);
const line = '='.repeat(78);
const text = `Libraries built into Cueflag's scripts (assets/build), and their licenses.
Made by bin/licenses.mjs. Cueflag itself is GPL 2.0 or later. Because some of these are under
the Apache License 2.0, the built plugin as a whole is distributed under GPL 3.0 or later.

The player's skin (templates/skin.html, skin-live.html and skin-embed.html, and the styles built
from src/components/videojs) comes from Video.js 10, Copyright 2025-present Video.js contributors,
under the Apache License 2.0 below. Cueflag's authors have changed it. docs/skin-edits.md, in the
plugin's repository, lists how.

${[...groups].map(([body, heads]) => `${line}\n${heads.join('\n\n')}\n${line}\n\n${body}\n`).join('\n')}
${line}
Notices inside the libraries above
${line}

${notices.join('\n\n')}
`;
if (process.argv.includes('--check')) {
  if (!existsSync(out) || readFileSync(out, 'utf8') !== text) {
    console.error('cueflag/third-party-licenses.txt is out of date: run `node bin/licenses.mjs`.');
    process.exit(1);
  }
} else {
  writeFileSync(out, text);
}
console.log(`${parts.length} libraries: ${parts.map((p) => p.name).join(', ')}`);
