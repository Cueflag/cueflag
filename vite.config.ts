import path from 'node:path';
import { Features } from 'lightningcss';
import { defineConfig } from 'vitest/config';
import { buildVersion } from './bin/build-version.mjs';

export default defineConfig({
  // Writes assets/build/version, the hash Assets puts in the asset URLs.
  plugins: [buildVersion()],
  // public/ holds the public repository's own files (bin/export-public.sh). Vite would copy it into the build.
  publicDir: false,
  resolve: { alias: { '@': path.resolve(import.meta.dirname, './src') } },
  // Lightning CSS 1.33 rewrites light-dark() and :dir() even inside the skin's
  // @supports guards, which breaks its colours; the skin handles both itself.
  // See @videojs/html docs/guides/browser-support.md.
  css: { lightningcss: { exclude: Features.LightDark | Features.DirSelector } },
  build: {
    outDir: 'cueflag/assets/build',
    emptyOutDir: true,
    // Maps for local debugging only: no sourceMappingURL comment, and compile.sh leaves them out.
    sourcemap: 'hidden',
    lib: {
      entry: {
        cueflag: 'src/cueflag.ts',
        'cueflag-fc': 'src/fc/portal.ts',
        // The editor's upload button import()s this; it bundles UpChunk and nothing else loads it.
        'cueflag-upload': 'src/editor/upload.ts',
        // The same for an upload to Bunny Stream, with tus-js-client.
        'cueflag-upload-tus': 'src/editor/upload-tus.ts',
      },
      formats: ['es'],
      fileName: (_format, name) => `${name}.js`,
      cssFileName: 'cueflag',
    },
    // Lib mode keeps whitespace in ES output; this is a page script, so minify it.
    rolldownOptions: { output: { minify: true } },
  },
  test: { environment: 'node', include: ['tests/js/**/*.test.ts'] },
});
