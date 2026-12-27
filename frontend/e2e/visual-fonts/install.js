// @ts-check
// Reuse the app font families offline in the visual suite and attendance fixtures.
// Direct Playwright callers can prepare these with npm run pretest:e2e:ui-foundation.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

function localFonts() {
  const files = new Map();
  const body = ['inter', 'noto-sans-tc'].map((id) => {
    const root = new URL('./node_modules/@fontsource-variable/' + id + '/', import.meta.url);
    const css = readFileSync(new URL('index.css', root), 'utf8');
    // Fontsource names its variable faces "Inter Variable" and "Noto Sans TC Variable".
    // The URLs in its CSS are relative to the intercepted stylesheet.
    for (const [_, file] of css.matchAll(/url\(\.\/files\/([\w-]+\.woff2)\)/g)) {
      files.set('/files/' + file, fileURLToPath(new URL('files/' + file, root)));
    }
    return css.replaceAll(" Variable'", "'");
  }).join('\n');
  return { body, files };
}

/** @type {ReturnType<typeof localFonts> | undefined} */
let fonts;

/** @param {{page: import('@playwright/test').Page}} fixture */
export async function installVisualFonts({ page }) {
  const { body, files } = fonts ??= localFonts();
  await page.route('https://fonts.googleapis.com/**', (route) => {
    const { pathname } = new URL(route.request().url());
    if (pathname === '/css2') return route.fulfill({ contentType: 'text/css', body });
    const path = files.get(pathname);
    if (!path) return route.abort();
    return route.fulfill({ path, contentType: 'font/woff2', headers: { 'access-control-allow-origin': '*' } });
  });
}
