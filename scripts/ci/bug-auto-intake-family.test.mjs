import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';

const wf = readFileSync(new URL('../../.github/workflows/bug-auto-intake.yml', import.meta.url), 'utf8');
assert.equal(wf.match(/^            scripts\/ci\/bug-auto-intake-output\.py$/gm)?.length, 2, 'both SSH jobs check out the contract');
assert.match(wf, /\[\[ "\$fam" =~ \^\[a-z\]\+\(-\[a-z\]\+\)\*\$ \]\]/, 'family must be a label-safe slug');
assert.match(wf, /\$DRY_RUN" != "true" \] && \[\[ "\$fam"/, 'dry-run writes nothing');
assert.match(wf, /cluster "\$id" "\$fam" "\$url" \|\| echo "::warning::/, 'clustering is advisory: failure never blocks intake');
const fn = wf.slice(wf.indexOf('cluster() {'), wf.indexOf('pairs=\'[]\''));
assert.match(fn, /family-link:\$\{num\}/, 'comment is idempotent via a marker');
assert.match(fn, /for who in "\$\{GITHUB_REPOSITORY_OWNER\}" app\/github-actions/, 'only trusted authors are linked');
assert.match(fn, /select\(\. != \$\{num\}\)/, 'never links an issue to itself');
assert.doesNotMatch(fn, /issue close|gh issue reopen|--state closed/, 'advisory only: never closes duplicates');
// Exercise the exact allow-list used before crossing the job boundary. A slug alone is not a safety code.
const sample = JSON.stringify({
  candidates: [
    { bug_id: 1, campus_id: 2, severity: 'Low', family: 'UI', safety_reasons: [] },
    { bug_id: 2, campus_id: 2, severity: 'High', family: 'Billing', safety_reasons: ['Secret_Token!'] },
    { bug_id: 3, campus_id: 2, severity: 'Low', family: 'UI' },
    { bug_id: 4, campus_id: 2, severity: 'Low', family: 'UI', safety_reasons: null },
    { bug_id: 5, campus_id: 2, severity: 'Low', family: 'UI', safety_reasons: false },
    { bug_id: 6, campus_id: 2, severity: 'Low', family: 'UI', safety_reasons: {} },
    { bug_id: 7, campus_id: 2, severity: 'Low', family: 'UI', safety_reasons: 'money_change' },
    { bug_id: 8, campus_id: 2, severity: 'Low', family: 'UI', safety_reasons: ['!!!'] },
  ],
});
const helper = new URL('bug-auto-intake-output.py', import.meta.url);
const result = execFileSync('python3', ['-ISB', helper.pathname, 'collect'], {input:sample,encoding:'utf8'});
const transformed = JSON.parse(result.split('\n').find(line => line.startsWith('json=')).slice(5));
assert.deepEqual(transformed.map(c => c.family), ['ui','billing','ui','ui','ui','ui','ui','ui']);
assert.deepEqual(
  transformed.map((c) => c.safety),
  [[], ['unscreened'], ['unscreened'], ['unscreened'], ['unscreened'], ['unscreened'], ['unscreened'], ['unscreened']],
  'screened-safe stays empty, unknown, missing and non-array codes all fail closed as unscreened'
);
assert.match(wf, /gh issue edit "\$url" --add-label "safety:review"/, 'flagged issue is labelled safety:review');
assert.match(wf, /safety_line=.*codes: \$\(jq -r '\(\.safety \/\/ \[\]\) \| join/, 'issue body shows codes only');
assert.match(wf, /fam=""\n\s+fi/, 'flagged reports skip family clustering');
console.log('bug-auto-intake family contract: PASS');

await import('./bug-auto-intake-canonical.test.mjs');
await import('./bug-auto-intake-reopen.test.mjs');
await import('./bug-auto-intake-output.test.mjs');
