import assert from 'node:assert/strict';
import test from 'node:test';
import { assessAutoQueue, autolandDecision } from '../../.github/scripts/autoland.mjs';

const req = ['A'];
const H = 'a'.repeat(40);
const run = (name, conclusion) => ({ name, conclusion, status: 'COMPLETED', startedAt: '1' });
const meta = (o = {}) => ({ labels: ['autoland'], isDraft: false, base: 'main', isCrossRepository: false, ...o });
const pr = (o = {}) => ({ mergeStateStatus: 'CLEAN', behindBy: 0, sha: H, rollup: [run('A', 'SUCCESS')], unresolvedThreads: 0, authorAssociation: 'OWNER', review: { ok: true, via: 'codex' }, ...o });

test('queues when checks, threads and review are green', () => {
  assert.deepEqual(autolandDecision(meta(), pr(), req), { action: 'queue', reason: 'all gates green' });
});
test('a BEHIND but otherwise green PR is queued (the queue does update-branch)', () => {
  assert.equal(autolandDecision(meta(), pr({ mergeStateStatus: 'BEHIND', behindBy: 3 }), req).action, 'queue');
});
test('waits on each unmet gate', () => {
  assert.equal(autolandDecision(meta(), pr({ rollup: [run('A', 'FAILURE')] }), req).action, 'wait');
  assert.equal(autolandDecision(meta(), pr({ rollup: [] }), req).action, 'wait');
  assert.equal(autolandDecision(meta(), pr({ unresolvedThreads: 1 }), req).action, 'wait');
  assert.equal(autolandDecision(meta(), pr({ unresolvedThreads: null }), req).action, 'wait');
  assert.equal(autolandDecision(meta(), pr({ review: { ok: false, why: 'R3 needs a security-data-reviewer marker' } }), req).reason, 'review-pending');
  assert.equal(autolandDecision(meta(), pr({ review: undefined }), req).action, 'wait');
  assert.equal(autolandDecision(meta(), pr({ mergeStateStatus: 'DIRTY' }), req).action, 'wait');
  assert.equal(autolandDecision(meta(), pr({ mergeStateStatus: 'BLOCKED' }), req).action, 'wait');
});
test('skips without the label, when already queued, drafts, forks, other bases, untrusted authors', () => {
  assert.equal(autolandDecision(meta({ labels: [] }), pr(), req).action, 'skip');
  assert.equal(autolandDecision(meta({ labels: ['autoland', 'queue'] }), pr(), req).action, 'skip');
  assert.equal(autolandDecision(meta({ isDraft: true }), pr(), req).action, 'skip');
  assert.equal(autolandDecision(meta({ isCrossRepository: true }), pr(), req).action, 'skip');
  assert.equal(autolandDecision(meta({ base: 'dev' }), pr(), req).action, 'skip');
  assert.equal(autolandDecision(meta(), pr({ authorAssociation: 'NONE' }), req).action, 'skip');
});

test('workflow: least privilege, default-branch checkout, no deployment or approval surface', async () => {
  const fs = await import('node:fs');
  const wf = fs.readFileSync(new URL('../../.github/workflows/autoland.yml', import.meta.url), 'utf8');
  assert.match(wf, /^permissions:\n  contents: read\n/m);
  assert.doesNotMatch(wf, /deployments:|id-token:|environment:|contents: write|\bgh (pr merge|api[^\n]*approv)/i);
  assert.doesNotMatch(wf, /secrets\./); // no PAT: permissions: must bound the token actually used
  assert.match(wf, /GH_TOKEN: \$\{\{ github\.token \}\}/);
  for (const perm of ['pull-requests: write', 'issues: write', 'actions: write', 'contents: read']) assert.ok(wf.includes(perm), perm);
  // Comment/review/check_suite triggers only prompt a sweep: no event payload reaches a run: step or env.
  assert.doesNotMatch(wf.replace(/^\s*if: .*$/gm, ''), /github\.event\.(?!repository\.default_branch)/);
  assert.match(wf, /ref: \$\{\{ github\.event\.repository\.default_branch \}\}/);
  assert.match(wf, /persist-credentials: false/);
  for (const ev of ['pull_request_target:', 'issue_comment:', 'pull_request_review:', 'check_suite:', 'schedule:', 'workflow_dispatch:']) assert.ok(wf.includes(`  ${ev}`), ev);
  assert.match(wf, /cron: "\*\/10 \* \* \* \*"/);
  const js = fs.readFileSync(new URL('../../.github/scripts/autoland.mjs', import.meta.url), 'utf8');
  assert.doesNotMatch(js, /gh\('pr', 'merge'|--squash|deployments|\/approve/); // label only
});

test('autoland respects a hold from either live snapshot, including mixed-case legacy labels', () => {
  for (const veto of ['hold', 'HOLD', 'needs-founder', 'status:blocked']) {
    const labels = ['autoland', veto];
    assert.equal(autolandDecision(meta({ labels }), pr(), req).action, 'wait');
    assert.equal(autolandDecision(meta(), pr({ labels }), req).action, 'wait');
  }
});

test('prefilter avoids duplicate review reads and rechecks the same head before adding queue', () => {
  const listed = { number: 9, isDraft: false, baseRefName: 'main', isCrossRepository: false, labels: [{ name: 'autoland' }] };
  const read = (n, intent) => {
    assert.deepEqual([n, intent], [9, 'autoland']);
    return pr({ labels: ['autoland'] });
  };
  for (const name of ['hold', 'do-not-touch', 'queue', 'status:blocked', 'needs-founder']) {
    const p = { ...listed, labels: [...listed.labels, { name }] };
    assert.equal(assessAutoQueue(p, req, () => assert.fail('unneeded read')).action, 'skip');
  }
  for (const result of [false, null, undefined, 'true', true]) {
    const d = assessAutoQueue(listed, req, read, (...args) => {
      assert.deepEqual(args, [9, H, 'autoland']);
      return result;
    });
    assert.equal(d.action, result === true ? 'queue' : 'wait');
  }
  for (const labels of [[], ['hold', 'autoland'], ['queue', 'autoland']]) {
    const d = assessAutoQueue(listed, req, () => pr({ labels }), () => assert.fail('ineligible'));
    assert.notEqual(d.action, 'queue');
  }
});
