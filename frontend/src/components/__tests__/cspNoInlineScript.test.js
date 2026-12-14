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
    else if (/\.(vue|js|mjs|ts)$/.test(entry.name) && !/\.(test|spec)\./.test(entry.name)) out.push(full);
  }
  return out;
}

// Match real Vue SFC top-level <script ...> openers (supports setup, lang, generic in any order).
const VUE_SFC_SCRIPT_RE = /<script(?:\s+(?:setup|lang=["'][^"']+["']|generic=["'][^"']+["']))*\s*>/gi;
const EMBEDDED_SCRIPT_TAG_RE = /<script(?:\s[^>]*)?>/gi;
const INLINE_HANDLER_TAG_RE = /<[a-z][^>]*\s+on[a-z]+\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi;

function stripVueSfcRootScripts(source) {
  let seen = 0;
  return source.replace(VUE_SFC_SCRIPT_RE, (match, offset) => {
    // Only strip top-level SFC <script> openers at line start (at most 2: normal + setup).
    const atLineStart = offset === 0 || source[offset - 1] === '\n';
    if (atLineStart && seen < 2) {
      seen += 1;
      return '';
    }
    return match;
  });
}

describe('CSP inline-script guard (#6195 / #6305)', () => {
  it('contains no embedded <script> tags or inline HTML event handlers in frontend source or index.html', () => {
    const violations = [];
    for (const file of collectFiles(SRC_ROOT)) {
      const raw = fs.readFileSync(file, 'utf8');
      const rel = path.relative(SRC_ROOT, file);
      const body = rel.endsWith('.vue') ? stripVueSfcRootScripts(raw) : raw;

      for (const match of body.matchAll(EMBEDDED_SCRIPT_TAG_RE)) {
        const line = body.slice(0, match.index).split('\n').length;
        violations.push(`${rel}:${line}: embedded <script> tag`);
      }
      for (const match of body.matchAll(INLINE_HANDLER_TAG_RE)) {
        const line = body.slice(0, match.index).split('\n').length;
        violations.push(`${rel}:${line}: inline HTML event handler`);
      }
    }

    const html = fs.readFileSync(INDEX_HTML, 'utf8');
    // Every <script> in index.html must carry an actual src= attribute (not data-src=).
    for (const match of html.matchAll(/<script\b[^>]*>/gi)) {
      if (!/\s+src\s*=\s*["'][^"']+["']/i.test(match[0])) {
        violations.push(`index.html: inline <script> without src=`);
      }
    }
    for (const match of html.matchAll(INLINE_HANDLER_TAG_RE)) {
      violations.push(`index.html: inline HTML event handler (${match[0].slice(0, 40)})`);
    }

    expect(violations).toEqual([]);
  });
});
