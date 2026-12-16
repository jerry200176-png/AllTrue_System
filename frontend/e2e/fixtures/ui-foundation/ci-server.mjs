// The normal UI evidence shards visit the same Vue modules in hundreds of
// isolated contexts. Bundle those fixtures once. Do not build or serve the app dist.
import { mkdtempSync, readdirSync, rmSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { build, preview } from 'vite';

const root = fileURLToPath(new URL('.', import.meta.url));
const input = readdirSync(root, { withFileTypes: true })
  .filter((file) => file.isFile() && file.name.endsWith('.html'))
  .map((file) => join(root, file.name))
  .sort();
const outDir = mkdtempSync(join(tmpdir(), 'ui-foundation-'));
process.on('exit', () => rmSync(outDir, { recursive: true, force: true }));
process.once('SIGTERM', () => process.exit(0));
process.once('SIGINT', () => process.exit(130));

// Match Vite dev's Vue warnings, feature flags and development-only code.
process.env.NODE_ENV = 'development';
const common = {
  configFile: fileURLToPath(new URL('../../../vite.ui-foundation.config.js', import.meta.url)),
  mode: 'development',
  logLevel: 'warn',
};
await build({
  ...common,
  // Every fixture uses the base stylesheet. Load it up front so an offline
  // font @import cannot reject Vite's dynamic CSS preload and abort the page.
  plugins: [{
    name: 'fixture-base-style',
    transformIndexHtml: {
      order: 'pre',
      handler: (html) => html.replace('</head>', '<link rel="stylesheet" href="@/styles.css"></head>'),
    },
  }],
  build: {
    outDir,
    emptyOutDir: false,
    minify: false,
    cssMinify: false,
    reportCompressedSize: false,
    // Keep lazy page styles (especially TrueFit's global @page) off other fixtures.
    // Vite preloads the associated CSS before evaluating a dynamic import.
    cssCodeSplit: true,
    rollupOptions: {
      input,
      output: {
        manualChunks(id) {
          if (id.includes('/node_modules/')) return 'vendor';
        },
      },
    },
  },
});

for (const file of input) {
  if (!statSync(join(outDir, basename(file))).isFile()) throw new Error(`Missing fixture: ${file}`);
}
await preview({
  ...common,
  build: { outDir },
  preview: { host: '127.0.0.1', port: 5177, strictPort: true },
});
