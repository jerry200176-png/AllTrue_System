import { gzipSync } from 'node:zlib';

// The pinned bb5a25c53 deployment used 322,445 bytes. Reduce towards 150,000.
export const PARENT_STARTUP_LIMIT = 285_000;
// The Sentry vendor chunk varies by ~50 KB between CI and production.
// Enforce both caps so that this difference never hides an app regression.
export const PARENT_APP_LIMIT = 230_000;

// #6195: the standalone login loads the app and the parent route. Vite
// preloads static JS and CSS dependencies of both. Count each response once,
// including a shared module reached by two different paths. The browser checks
// separately cover any dynamic import triggered by the mounted page.
export function parentStartup(bundle, limit = PARENT_STARTUP_LIMIT, appLimit = PARENT_APP_LIMIT) {
  const invalid = file => { throw new Error(`Incomplete parent startup graph: ${file}`); };
  const chunks = Object.entries(bundle).filter(([, item]) => item.type === 'chunk');
  const entries = chunks.filter(([, chunk]) => chunk.isEntry);
  const parents = chunks.filter(([, chunk]) =>
    [chunk.facadeModuleId, ...Object.keys(chunk.modules ?? {})].some(id =>
      id?.replaceAll('\\', '/').endsWith('/src/pages/ParentPortal.vue')));
  if (entries.length !== 1 || parents.length !== 1) {
    invalid('expected one entry and ParentPortal.vue, found ' + entries.length + ' and ' + parents.length);
  }

  const seen = new Set();
  let bytes = 0;
  let appBytes = 0;
  function visit(file, expected) {
    const item = bundle[file];
    if (item?.type !== expected) invalid(file);
    if (seen.has(file)) return;
    seen.add(file);

    const data = item.type === 'chunk' ? item.code : item.source;
    if (!data?.length) invalid(file);
    const size = gzipSync(data, { level: 6 }).length;
    bytes += size;
    if (item.type !== 'chunk' || item.name !== 'vendor-sentry') appBytes += size;
    if (item.type === 'chunk') {
      const css = item.viteMetadata?.importedCss;
      if (!Array.isArray(item.imports) || !(css instanceof Set)) invalid(file);
      for (const js of item.imports) visit(js, 'chunk');
      for (const style of css) visit(style, 'asset');
    }
  }
  visit(entries[0][0], 'chunk');
  visit(parents[0][0], 'chunk');
  if (bytes > limit) throw new Error(`Parent startup exceeds budget: ${bytes} > ${limit} bytes (gzip)`);
  if (appBytes > appLimit) throw new Error(`Parent application exceeds budget: ${appBytes} > ${appLimit} bytes (gzip)`);
  return { files: seen.size, bytes, appBytes };
}
