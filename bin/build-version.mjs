// The build's version file: 8 hex characters of md5(md5(cueflag.js) . md5(cueflag.css) [. md5(cueflag-fc.js)] [. md5(cueflag-upload.js)]), written
// next to them. Assets::version_of() reads it into the asset URLs' ?ver=, so a rebuild changes
// them; hashing the 1 MB entry script in PHP cost every request.
import { createHash } from 'node:crypto';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const md5 = (data) => createHash('md5').update(data).digest('hex');

/**
 * @param {string | Uint8Array} js
 * @param {string | Uint8Array} css
 * @param {string | Uint8Array} [fc] the portal loader; absent, the hash is the two-file one
 * @param {string | Uint8Array} [upload] the editor's upload module; absent, it adds nothing to the hash
 */
export function versionHash(js, css, fc, upload) {
  return md5(md5(js) + md5(css) + (fc === undefined ? '' : md5(fc)) + (upload === undefined ? '' : md5(upload))).slice(0, 8);
}

/** A Vite plugin: once the bundle is on disk, hash the files and write `version`. */
export function buildVersion() {
  return {
    name: 'cueflag-build-version',
    apply: 'build',
    /** @param {{ dir?: string }} options */
    writeBundle(options) {
      const dir = options.dir ?? '';
      const loader = join(dir, 'cueflag-fc.js');
      const uploader = join(dir, 'cueflag-upload.js');
      const hash = versionHash(
        readFileSync(join(dir, 'cueflag.js')),
        readFileSync(join(dir, 'cueflag.css')),
        existsSync(loader) ? readFileSync(loader) : undefined,
        existsSync(uploader) ? readFileSync(uploader) : undefined,
      );
      writeFileSync(join(dir, 'version'), hash + '\n');
    },
  };
}
