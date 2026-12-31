# Cueflag

A WordPress video player for long videos that people come back to: lessons, talks, webinars. It has chapters, search inside the video, a transcript that follows along, and it remembers where each viewer stopped. It plays videos from Mux, Bunny Stream, YouTube, Vimeo, and plain files. (Bunny is experimental: it hasn't been used with many real libraries yet.)

- **Using it:** [the manual](cueflag/docs/manual.md)
- **How it works inside:** [docs/design.md](docs/design.md)
- **What changed:** [CHANGELOG.md](CHANGELOG.md)
- **Reporting a security problem:** [SECURITY.md](SECURITY.md)

The player is [Video.js 10](https://videojs.org/), with Cueflag's own skin.

## Requirements

WordPress 6.5 and PHP 8.2, or later. To build it: Node 22.12 or later, and Composer for the PHP tests.

## Build it

The scripts WordPress loads (`cueflag/assets/build`) aren't in this repository. They are built from `src`:

```bash
npm ci
npm run build
```

Then put the `cueflag` folder in a site's `wp-content/plugins`, or link it there:

```bash
bin/link.sh "/path/to/wordpress"
```

`npm run watch` rebuilds as you edit. `./compile.sh` builds a zip in `archives`, after checking that the version number is the same everywhere.

## What is where

| Folder | What it holds |
|---|---|
| `cueflag/` | The plugin: PHP, the blocks, the skin's templates. No build step for these. |
| `cueflag/blocks/` | The block editor's scripts, in plain JavaScript. |
| `src/` | The player's scripts and styles, in TypeScript. |
| `tests/php`, `tests/js` | Unit tests. |
| `bin/` | Small tools for the skin, the licenses, and releases. |

## Test it

```bash
composer install
composer test
npm test
npm run typecheck
```

## License

Cueflag is free software: GPL 2.0 or (at your option) any later version. See [LICENSE](LICENSE).

The player's skin comes from Video.js 10, under the Apache License 2.0, and has been changed here: `cueflag/templates/skin*.html` and `src/components/videojs`. [docs/skin-edits.md](docs/skin-edits.md) lists the changes.

The libraries built into its scripts are listed, with their licenses, in [cueflag/third-party-licenses.txt](cueflag/third-party-licenses.txt). Some, Video.js and hls.js among them, are under the Apache License 2.0, which fits GPL 3 but not GPL 2. So the source here is GPL 2.0 or later, and the built plugin as a whole is under GPL 3.0 or later, which is what its header and `readme.txt` say.
