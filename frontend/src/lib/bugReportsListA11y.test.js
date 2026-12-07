#!/usr/bin/env node
import fs from 'node:fs';
import assert from 'node:assert/strict';

const source = fs.readFileSync(new URL('../pages/BugReportsPage.vue', import.meta.url), 'utf8');
const listBlock = source.match(/<ul role="list"[^>]*>[\s\S]*?<\/ul>/)?.[0] || '';
const rowButton = listBlock.match(/<button[^>]*class="bug-item\b[^"]*"[^>]*>[\s\S]*?<\/button>/)?.[0] || '';

assert.match(listBlock, /<li[^>]*v-for="\{ bug, title, pageLabel \} in reportRows"[^>]*>\s*<button/);
assert.match(rowButton, /<button[^>]*type="button"/);
assert.match(rowButton, /:aria-current="activeBug\?\.id === bug\.id \? 'true' : undefined"/);
assert.match(rowButton, /@click="selectBug\(bug, \$event\)"/);
assert.match(rowButton, /tw:focus-visible:ring-3\b/);
assert.doesNotMatch(listBlock, /<div[^>]*v-for="[^"]*reportRows"/);
assert.doesNotMatch(rowButton, /<div\b/);
assert.match(source, /<h3(?=[^>]*\bref="detailTitleEl")(?=[^>]*\btabindex="-1")[^>]*>/);
assert.match(source, /const focusDetail = event\?\.detail === 0;/);
assert.match(source, /detailTitleEl\.value\?\.focus\(\{ preventScroll: true \}\)/);

console.log('bugReportsListA11y.test.js: all assertions passed');
