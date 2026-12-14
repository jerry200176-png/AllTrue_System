import fs from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';

const SRC_ROOT = path.resolve(__dirname, '../..');
const INDEX_HTML = path.resolve(SRC_ROOT, '../index.html');

function collectFiles(dir) {
  const out = [];
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    if (entry.name === '__tests__' || entry.name === 'node_modules') continue;
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) out.push(...collectFiles(full));
    else if (/\.(vue|js|mjs|ts)$/.test(entry.name) && !/\.test\./.test(entry.name)) out.push(full);
  }
  return out;
}

describe('CSP inline-script guard (#6195 / #6305)', () => {
  it('contains no embedded <script> tags or inline HTML event handlers in frontend source', () => {
    const violations = [];
    for (const file of collectFiles(SRC_ROOT)) {
      const content = fs.readFileSync(file, 'utf8');
      const rel = path.relative(SRC_ROOT, file);
      const lines = content.split('\n');
      for (let i = 0; i < lines.length; i += 1) {
        const line = lines[i];
        // Ignore top-level Vue SFC <script> / <script setup> block openers.
        if (rel.endsWith('.vue') && /^\s*<script(?:\s+setup)?(?:\s+lang="[^"]+")?\s*>\s*$/.test(line)) {
          continue;
        }
        if (/<script\b/i.test(line)) {
          violations.push(`${rel}:${i + 1}: embedded <script> tag`);
        }
        if (/<[^>]+\s+on(?:error|load|click|change|submit)\s*=\s*["']/i.test(line)) {
          violations.push(`${rel}:${i + 1}: inline HTML event handler`);
        }
      }
    }

    const html = fs.readFileSync(INDEX_HTML, 'utf8');
    expect(html).not.toMatch(/<script(?![^>]*\bsrc=)[^>]*>/i);
    expect(violations).toEqual([]);
  });
});
