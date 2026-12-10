import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../../pages/TuitionCollectionPage.vue'), 'utf8');

describe('tuition collection viewport containment', () => {
  it('allows the page and panel wrapper to shrink inside the app shell', () => {
    expect(source).toContain('min-width: 0;');
    expect(source).toContain('max-width: 100%;');
    expect(source).toContain('tw:min-w-0');
  });

  it('uses responsive grid columns for accounting filters without clipping', () => {
    expect(source).toContain('tw:sm:grid-cols-2 tw:lg:grid-cols-4');
    expect(source).toContain('tw:flex-wrap');
    expect(source).toContain('tw:sm:grid-cols-3');
  });

  it('stacks accounting tables and wraps actions cleanly on touch layouts', () => {
    expect(source).toContain('dataTable.stackTable');
    expect(source).toContain('dataTable.stackRow');
    expect(source).toContain('SelectionBar');
  });

  it('keeps accounting row actions aligned on desktop and wrapped on mobile', () => {
    expect(source).toContain('tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 tw:lg:flex-nowrap tw:lg:justify-end');
    expect(source).toContain('dataTable.stackWide');
    expect(source).toContain('dataTable.stackHead');
    expect(source).toContain('dataTable.stackBody');
  });
});
