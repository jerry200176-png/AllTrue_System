import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';

const wf = readFileSync(new URL('../../.github/workflows/bug-auto-intake.yml', import.meta.url), 'utf8');
assert.match(wf, /family: \(\(\.family \/\/ ""\)\|tostring\|ascii_downcase\|gsub\("\[\^a-z-\]";""\)\)/, 'family is sanitised before it leaves the candidates job');
assert.match(wf, /\[\[ "\$fam" =~ \^\[a-z\]\+\(-\[a-z\]\+\)\*\$ \]\]/, 'family must be a label-safe slug');
assert.match(wf, /\$DRY_RUN" != "true" \] && \[\[ "\$fam"/, 'dry-run writes nothing');
assert.match(wf, /cluster "\$id" "\$fam" "\$url" \|\| echo "::warning::/, 'clustering is advisory: failure never blocks intake');
const fn = wf.slice(wf.indexOf('cluster() {'), wf.indexOf('pairs=\'[]\''));
assert.match(fn, /family-link:\$\{num\}/, 'comment is idempotent via a marker');
assert.match(fn, /for who in "\$\{GITHUB_REPOSITORY_OWNER\}" app\/github-actions/, 'only trusted authors are linked');
assert.match(fn, /select\(\. != \$\{num\}\)/, 'never links an issue to itself');
assert.doesNotMatch(fn, /issue close|gh issue reopen|--state closed/, 'advisory only: never closes duplicates');
// L4 safety screen (#4957): codes are sanitised, flagged issues get the label before the ack, and clustering is skipped.
assert.match(wf, /\[\(\.safety_reasons \/\/ \[\]\)\[\] \| tostring \| ascii_downcase \| gsub\("\[\^a-z_\]";""\)\]/, 'safety codes are sanitised');
// #4967: a missing field is unscreened (older backend), so it is held, never read as safe.
assert.match(wf, /safety: \(if has\("safety_reasons"\) then .* else \["unscreened"\] end\)/, 'missing safety_reasons is held as unscreened');
const jqMatch = wf.match(/jq -c '(\[\.candidates\[\][\s\S]*?\])'/);
assert.ok(jqMatch, 'candidates jq transform present');
const sample = JSON.stringify({
  candidates: [
    { bug_id: 1, campus_id: 2, severity: 'Low', family: 'UI', safety_reasons: [] },
    { bug_id: 2, campus_id: 2, severity: 'High', family: 'Billing', safety_reasons: ['Secret_Token!'] },
    { bug_id: 3, campus_id: 2, severity: 'Low', family: 'UI' },
  ],
});
const transformed = JSON.parse(execFileSync('jq', ['-c', jqMatch[1]], { input: sample, encoding: 'utf8' }));
assert.deepEqual(transformed.map((c) => c.safety), [[], ['secret_token'], ['unscreened']], 'screened-safe stays empty, flagged sanitised, missing held as unscreened');
assert.match(wf, /gh issue edit "\$url" --add-label "safety:review"/, 'flagged issue is labelled safety:review');
assert.match(wf, /safety_line=.*codes: \$\(jq -r '\(\.safety \/\/ \[\]\) \| join/, 'issue body shows codes only');
assert.match(wf, /fam=""\n\s+fi/, 'flagged reports skip family clustering');
console.log('bug-auto-intake family contract: PASS');

await import('./bug-auto-intake-canonical.test.mjs');
await import('./bug-auto-intake-reopen.test.mjs');
