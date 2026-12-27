import assert from 'node:assert/strict';
import test from 'node:test';
import { toRollup } from '../ci/pr-digest.mjs';
import { BATCH_BASE_MESSAGE, BATCH_MAX, batchSerial, guardedSquash, isBatchBase, TRUSTED_AUTHORS, contextRuns, fromPinned, kickChecksIfMissing, lateBatchMember, readCheckPages, rollupFor, suiteRuns, memberOf, staleReason, batchVerdict, canRetryStartup, checkStates, decide, marker, memberMessage, neutral, orderQueue, parseMember, planBatch, queuedAtHead, queueClearance, queueSnapshot, retryStartup, serialDecision, unresolvedCount, waitingNotice } from '../../.github/scripts/land-queue.mjs';
import { CODEX_LOGIN, REVIEW_CHECK, automaticMerge, carryChecks, carryRepo, sharedCarryRepo, trivialRebase, withCarryRepo, classifyScope, decodeEntities, gateMarker, onlyMainMerged, patchId, reviewGate, reviewMarker, bindEdits, sameDiff, samePatchFor, verdictText } from '../../.github/scripts/review-gate.mjs';
import './claude-review.test.mjs';
import fs from 'node:fs';
import os from 'node:os';
import { join } from 'node:path';
import { execFileSync } from 'node:child_process';

const req = ['A', 'B'];
const ok = ['A', 'B'].map((name) => ({ name, status: 'COMPLETED', conclusion: 'SUCCESS' }));
const pr = (o = {}) => ({ mergeStateStatus: 'CLEAN', rollup: ok, unresolvedThreads: 0, review: { ok: true, via: 'codex' }, ...o });

test('PR digest REST check runs agree with queue GraphQL states, including a queued retry', () => {
  const graph = [
    ok[0], { ...ok[1], conclusion: 'FAILURE' },
    { ...ok[0], name: 'retry', startedAt: '2026-11-10T01:00:00Z' },
    { name: 'retry', status: 'QUEUED' }, { name: 'running', status: 'IN_PROGRESS', conclusion: 'SUCCESS' },
    { name: 'unknown', status: 'FUTURE_STATE', conclusion: 'SUCCESS' }, { name: 'missing-status', conclusion: 'SUCCESS' },
  ];
  const rest = graph.map(c => ({ name: c.name, status: c.status?.toLowerCase(),
    conclusion: c.conclusion?.toLowerCase(), started_at: c.startedAt }));
  const names = [...req, 'retry', 'running', 'unknown', 'missing-status', 'absent'];
  assert.deepEqual(checkStates(toRollup(rest, []), names), checkStates(graph, names));
});

test('orderQueue: oldest label first, skips drafts and non-main', () => {
  const q = orderQueue([
    { number: 3, labeledAt: '2026-10-06T02:00Z', baseRefName: 'main' },
    { number: 1, labeledAt: '2026-10-06T03:00Z', baseRefName: 'main' },
    { number: 2, labeledAt: '2026-10-06T01:00Z', baseRefName: 'main', isDraft: true },
    { number: 4, labeledAt: '2026-10-06T00:00Z', baseRefName: 'dev' },
  ]);
  assert.deepEqual(q.map((p) => p.number), [3, 1]);
});

test('decide: BEHIND updates, DIRTY rejects', () => {
  assert.equal(decide(pr({ mergeStateStatus: 'BEHIND' }), req).action, 'update');
  assert.equal(decide(pr({ mergeStateStatus: 'DIRTY' }), req).reason, 'conflict');
});

test('decide: failed check names it; latest rerun wins', () => {
  const d = decide(pr({ rollup: [{ ...ok[0], conclusion: 'FAILURE', startedAt: '1' }, ok[1]] }), req);
  assert.equal(d.reason, 'checks');
  assert.match(d.text, /\bA\b/);
  const rerun = [{ ...ok[0], conclusion: 'FAILURE', startedAt: '1' }, { ...ok[0], startedAt: '2' }, ok[1]];
  assert.equal(decide(pr({ rollup: rerun }), req).action, 'merge');
});

test('decide: only observed runner startup failures can request an automatic retry', () => {
  const cx = (name, conclusion, id) => ({ name, status: 'COMPLETED', conclusion, startedAt: '1', checkSuite: { workflowRun: id ? { databaseId: id } : null } });
  const d = decide(pr({ rollup: [cx('A', 'STARTUP_FAILURE', 7), cx('B', 'STARTUP_FAILURE', 7)] }), req);
  assert.equal(d.action, 'rerun');
  assert.equal(d.reason, 'rerun-once');
  assert.deepEqual(d.runs, [7]); // one workflow run behind both contexts: rerun once
  assert.equal(decide(pr({ rollup: [cx('A', 'STARTUP_FAILURE', 7), cx('B', 'FAILURE', 8)] }), req).reason, 'checks');
  assert.equal(decide(pr({ rollup: [cx('A', 'STARTUP_FAILURE', null), ok[1]] }), req).reason, 'checks');
  for (const conclusion of ['FAILURE', 'CANCELLED', 'TIMED_OUT']) {
    assert.equal(decide(pr({ rollup: [cx('A', conclusion, 7), ok[1]] }), req).action, 'reject');
  }
  assert.equal(decide(pr({ unresolvedThreads: 1, rollup: [cx('A', 'CANCELLED', 7), ok[1]] }), req).reason, 'threads');
  // The accepted rerun is queued (no startedAt yet): it is the latest attempt, so wait instead of re-judging the cancel.
  const queued = { name: 'A', status: 'QUEUED', conclusion: null, startedAt: null, checkSuite: { workflowRun: { databaseId: 7 } } };
  assert.equal(decide(pr({ rollup: [cx('A', 'CANCELLED', 7), queued, ok[1]] }), req).action, 'wait');
  assert.deepEqual(checkStates([cx('A', 'CANCELLED', 7), queued], ['A']), { A: 'pending' });
  assert.deepEqual(checkStates([{ ...queued, conclusion: 'SUCCESS' }], ['A']), { A: 'pending' });
  for (const status of [undefined, null, false, '', 1]) {
    const incomplete = { ...ok[0], status };
    assert.equal(decide(pr({ rollup: [incomplete, ok[1]] }), req).action, 'wait');
    assert.deepEqual(checkStates([{ ...ok[0], startedAt: '1' }, incomplete], ['A']), { A: 'pending' });
  }
});

test('startup retry requires the original terminal attempt and exact head', () => {
  const sha = 'a'.repeat(40);
  const run = { head_sha: sha, status: 'completed', conclusion: 'failure', run_attempt: 1 };
  assert.equal(canRetryStartup(run, sha), true);
  for (const delta of [{ run_attempt: 2 }, { status: 'in_progress' }, { head_sha: 'b'.repeat(40) },
    { conclusion: 'cancelled' }, { conclusion: 'success' }]) {
    assert.equal(canRetryStartup({ ...run, ...delta }, sha), false);
  }
});

test('a lost rerun response is reconciled and never replays the request', () => {
  const sha = 'a'.repeat(40);
  const run = { head_sha: sha, status: 'completed', conclusion: 'startup_failure', run_attempt: 1 };
  let recorded = false;
  let reads = 0;
  let posts = 0;
  const transport = {
    readRun: () => { reads++; return run; },
    hasIntent: () => recorded,
    recordIntent: () => { recorded = true; },
    matchesCurrentHead: () => true,
    request: () => { posts++; assert.equal(recorded, true); throw new Error('lost response'); },
  };
  assert.equal(retryStartup(sha, transport), 'unconfirmed');
  assert.equal(reads, 2);
  assert.equal(retryStartup(sha, transport), 'ineligible');
  assert.equal(posts, 1);

  recorded = false;
  transport.request = () => { posts++; run.run_attempt++; run.status = 'queued'; throw new Error('lost response'); };
  assert.equal(retryStartup(sha, transport), 'accepted');
  assert.equal(retryStartup(sha, transport), 'wait');
  assert.equal(posts, 2);
});

test('startup retry does not POST if the PR head moved while recording the intent', () => {
  const sha = 'a'.repeat(40);
  const current = { head: { sha }, state: 'open', draft: false, base: { ref: 'main' }, labels: [{ name: 'queue' }] };
  assert.equal(queuedAtHead(current, sha), true);
  for (const delta of [{ head: null }, { draft: true }, { draft: undefined }, { draft: null },
    { state: 'closed' }, { base: { ref: 'other' } }, { labels: [] }, { labels: null }]) {
    assert.equal(queuedAtHead({ ...current, ...delta }, sha), false);
  }
  assert.equal(retryStartup(sha, {
    readRun: () => ({ head_sha: sha, status: 'completed', conclusion: 'startup_failure', run_attempt: 1 }),
    hasIntent: () => false,
    recordIntent: () => { current.head.sha = 'b'.repeat(40); },
    matchesCurrentHead: () => queuedAtHead(current, sha),
    request: () => assert.fail('must not send a rerun request for the previous head'),
  }), 'head-moved');
});

test('waiting notices allow a normal slow check and dedupe by reason and exact head', () => {
  const sha = 'a'.repeat(40);
  const labeled = '2026-11-21T08:00:00Z';
  const started = '2026-11-21T08:55:00Z';
  const pending = pr({ sha, rollup: [ok[0], { name: 'B', status: 'IN_PROGRESS', startedAt: started }] });
  const decision = decide(pending, req);
  assert.equal(waitingNotice(pending, req, decision, labeled, Date.parse('2026-11-21T09:12:00Z'), 60), null);
  const first = waitingNotice(pending, req, decision, labeled, Date.parse('2026-11-21T10:00:00Z'), 60);
  const next = waitingNotice(pending, req, decision, labeled, Date.parse('2026-11-21T10:05:00Z'), 60);
  assert.equal(first.reason, 'checks-waiting-long');
  assert.match(first.text, /Checks tab.*existing run/);
  assert.equal(marker(first.reason, sha), marker(next.reason, sha));
  assert.notEqual(marker(first.reason, sha), marker(next.reason, 'b'.repeat(40)));
  assert.equal(waitingNotice(pending, req, decision, '', Date.parse('2026-11-21T10:00:00Z'), 60), null);
});

test('decide: unresolved review threads reject; known zero keeps merge behavior', () => {
  const d = decide(pr({ unresolvedThreads: 2 }), req);
  assert.equal(d.action, 'reject');
  assert.equal(d.reason, 'threads');
  assert.match(d.text, /^2 unresolved review thread\(s\); reply to and resolve them, then re-add `queue`$/);
  assert.match(decide(pr({ unresolvedThreads: 7 }), req).text, /^7 unresolved/);
  // Threads reject even while checks are still pending (early feedback, label removed).
  assert.equal(decide(pr({ unresolvedThreads: 1, rollup: [ok[0]] }), req).reason, 'threads');
  // BEHIND / DIRTY are handled first.
  assert.equal(decide(pr({ unresolvedThreads: 1, behindBy: 2 }), req).action, 'update');
  assert.equal(decide(pr({ unresolvedThreads: 1, mergeStateStatus: 'DIRTY' }), req).reason, 'conflict');
  assert.equal(decide(pr({ unresolvedThreads: 0 }), req).action, 'merge');
});

test('decide: unknown thread count never merges (fail closed)', () => {
  for (const unresolvedThreads of [null, undefined, NaN, -1, 1.5, '0']) {
    const d = decide(pr({ unresolvedThreads }), req);
    assert.notEqual(d.action, 'merge', String(unresolvedThreads));
    assert.equal(d.action, 'wait');
  }
  // Failed checks still reject with their own reason when the thread count is unknown.
  assert.equal(decide(pr({ unresolvedThreads: null, rollup: [{ ...ok[0], conclusion: 'FAILURE' }, ok[1]] }), req).reason, 'checks');
});

test('unresolvedCount: a thread is open until resolved AND replied; otherwise unknown', () => {
  const page = (nodes, hasNextPage = false) => ({ nodes, pageInfo: { hasNextPage } });
  const t = (isResolved, replies) => ({ isResolved, comments: { totalCount: replies } });
  assert.equal(unresolvedCount(page([])), 0);
  assert.equal(unresolvedCount(page([t(true, 2), t(false, 2), t(false, 1)])), 2);
  assert.equal(unresolvedCount(page([t(true, 3)])), 0);
  // Resolved without a reply still blocks.
  assert.equal(unresolvedCount(page([t(true, 1)])), 1);
  assert.equal(unresolvedCount(page([t(true, 2), t(true, 1)])), 1);
  // Missing comment count is unknown, never zero.
  assert.equal(unresolvedCount(page([{ isResolved: true }])), null);
  assert.equal(unresolvedCount(page(Array(100).fill(t(true, 2)), true)), null); // >100 threads
  assert.equal(unresolvedCount({ nodes: [] }), null); // no pageInfo
  assert.equal(unresolvedCount(null), null);
  assert.equal(unresolvedCount(undefined), null);
});

test('batch eligibility honors the thread gate (neutral keeps unresolvedThreads)', () => {
  const behind = (o) => pr({ mergeStateStatus: 'BEHIND', behindBy: 3, ...o });
  assert.equal(decide(neutral(behind({ unresolvedThreads: 0 })), req).action, 'merge');
  assert.equal(decide(neutral(behind({ unresolvedThreads: 1 })), req).reason, 'threads');
  assert.equal(decide(neutral(behind({ unresolvedThreads: null })), req).action, 'wait');
  // A member whose thread opened after the batch was cut is no longer ready -> batch dropped.
  const ready = (h) => decide(neutral(h), req).action === 'merge';
  const members = [{ n: 1, sha: 'a' }, { n: 2, sha: 'b' }];
  const current = new Map([[1, { sha: 'a', ready: ready(pr({ unresolvedThreads: 0 })) }], [2, { sha: 'b', ready: ready(pr({ unresolvedThreads: 1 })) }]]);
  assert.equal(staleReason(members, 'm', 'm', current), '#2 no longer ready');
});

test('decide: pending or missing checks wait', () => {
  assert.equal(decide(pr({ rollup: [ok[0], { name: 'B', status: 'IN_PROGRESS', conclusion: null }] }), req).action, 'wait');
  assert.equal(decide(pr({ rollup: [ok[0]] }), req).action, 'wait');
  assert.equal(decide(pr({ mergeStateStatus: 'BLOCKED' }), req).action, 'wait');
});

test('decide: CLEAN and all green merges; helpers', () => {
  assert.equal(decide(pr(), req).action, 'merge');
  assert.deepEqual(checkStates([], ['A']), { A: 'pending' });
  assert.equal(marker('conflict', 'abc'), '<!-- land-queue:conflict:abc -->');
});

test('decide: UNSTABLE with all required green merges (non-required cancel/fail)', () => {
  assert.equal(decide(pr({ mergeStateStatus: 'UNSTABLE' }), req).action, 'merge');
  assert.equal(decide(pr({ mergeStateStatus: 'UNSTABLE', unresolvedThreads: null }), req).action, 'wait');
  assert.equal(decide(pr({ mergeStateStatus: 'UNSTABLE', unresolvedThreads: 1 }), req).reason, 'threads');
  assert.equal(
    decide(pr({
      mergeStateStatus: 'UNSTABLE',
      rollup: [ok[0], { name: 'B', status: 'IN_PROGRESS', conclusion: null }],
    }), req).action,
    'wait',
  );
});

test('orderQueue: fork PRs never queue (batch merges heads into this repo)', () => {
  const q = orderQueue([{ number: 1, baseRefName: 'main', isCrossRepository: true }, { number: 2, baseRefName: 'main', isCrossRepository: false }]);
  assert.deepEqual(q.map((p) => p.number), [2]);
});

test('decide: a head behind main updates even when GitHub stops reporting BEHIND (strict off)', () => {
  assert.equal(decide(pr({ behindBy: 3 }), req).action, 'update');
  assert.equal(decide(pr({ behindBy: 0 }), req).action, 'merge');
});

test('planBatch: oldest first, max 4, one is enough, serial-only head of queue goes alone', () => {
  const c = (n, serial = false) => ({ n, serial });
  assert.deepEqual(planBatch([1, 2, 3, 4, 5, 6].map((n) => c(n))).map((x) => x.n), [1, 2, 3, 4]);
  assert.equal(BATCH_MAX, 4);
  assert.deepEqual(planBatch([c(1)]).map((x) => x.n), [1]); // a batch of one: test the merge, don't update the PR
  assert.deepEqual(planBatch([c(1, true), c(2), c(3)]), []);
  assert.deepEqual(planBatch([c(1), c(2), c(3, true), c(4)]).map((x) => x.n), [1, 2]);
});

test('member message round-trips; foreign commits do not parse', () => {
  const sha = 'a'.repeat(40);
  assert.deepEqual(parseMember(memberMessage(42, sha)), { n: 42, sha });
  assert.equal(parseMember('Merge branch main'), null);
  assert.equal(parseMember(`land-queue batch member #4 ${'a'.repeat(39)}`), null);
});

test('batchVerdict: only all-pass lands; any fail is red; pending waits then times out', () => {
  assert.equal(batchVerdict({ A: 'pass', B: 'pass' }, 0), 'land');
  assert.equal(batchVerdict({ A: 'pass', B: 'fail' }, 0), 'red');
  assert.equal(batchVerdict({ A: 'fail', B: 'pending' }, 0), 'red');
  assert.equal(batchVerdict({ A: 'pass', B: 'pending' }, 1000), 'wait');
  assert.equal(batchVerdict({ A: 'pass', B: 'pending' }, 3 * 3600e3), 'red');
  assert.equal(batchVerdict({}, 0), 'wait'); // no required contexts is never a vacuous pass
});

const m = (n, sha = String(n).repeat(40).slice(0, 40)) => ({ n, sha });
const cur = (...ms) => new Map(ms.map((x) => [x.n, { sha: x.sha, ready: true }]));

test('staleReason: batch survives only if main, every member head and readiness are unchanged', () => {
  const ms = [m(1), m(2)];
  assert.equal(staleReason(ms, 'b', 'b', cur(...ms)), '');
  assert.equal(staleReason([], 'b', 'b', cur()), 'no members');
  assert.equal(staleReason(ms, 'b', 'c', cur(...ms)), 'main moved');
  assert.match(staleReason(ms, 'b', 'b', cur(m(1))), /#2 left the queue/);
  assert.match(staleReason(ms, 'b', 'b', cur(m(1), m(2, 'f'.repeat(40)))), /#2 head moved/);
  const notReady = cur(...ms); notReady.get(1).ready = false;
  assert.match(staleReason(ms, 'b', 'b', notReady), /#1 no longer ready/);
  assert.match(staleReason([{ n: 1, sha: '' }], 'b', 'b', cur(m(1))), /head moved/); // head not pinned by a merge parent
});

const checkPage = (nodes, endCursor = null) => ({ nodes, pageInfo: { hasNextPage: endCursor !== null, endCursor } });

test('required check after 100 contexts is included, and a newer queued run still blocks', () => {
  const repo = 'o/r';
  const name = 'Vite Frontend Build';
  const run = (fields, source = repo) => ({
    __typename: 'CheckRun',
    name,
    status: 'COMPLETED',
    checkSuite: { app: { databaseId: 15368 }, repository: { nameWithOwner: source } },
    ...fields,
  });
  const pins = new Map([[name, 15368]]);
  const first = checkPage(Array.from({ length: 100 }, (_, i) => run({ name: `other-${i}`, conclusion: 'SUCCESS' })), 'second');
  const success = run({ conclusion: 'SUCCESS', startedAt: '2026-11-20T13:00:00Z' });
  const queued = run({ status: 'QUEUED', conclusion: null, startedAt: null });
  const foreign = run({ conclusion: 'FAILURE', startedAt: '2026-11-20T13:01:00Z' }, 'elsewhere/fork');
  const commit = (contexts, oid = H) => ({ oid, statusCheckRollup: { contexts } });
  const load = (later) => fromPinned(contextRuns(H, commit(first), (cursor) => {
    assert.equal(cursor, 'second');
    return commit(checkPage(later));
  }), pins, repo);
  assert.deepEqual(checkStates(load([success, foreign]), [name]), { [name]: 'pass' });
  assert.equal(decide(pr({ rollup: load([success, foreign]) }), [name]).action, 'merge');
  assert.deepEqual(checkStates(load([success, queued, foreign]), [name]), { [name]: 'pending' });
  assert.equal(decide(pr({ rollup: load([success, queued]) }), [name]).action, 'wait');
  assert.deepEqual(contextRuns(H, commit(first, 'moved'), () => assert.fail('stale head was read')), []);
  assert.deepEqual(contextRuns(H, { oid: H }), []);
  assert.throws(() => contextRuns(H, commit(first), () => commit(checkPage([success]), 'moved')), /does not match the requested commit/);
});

test('check pagination refuses incomplete pages, missing cursors, and repeated cursors', () => {
  const first = checkPage([{ name: 'A', conclusion: 'SUCCESS', status: 'COMPLETED' }], 'second');
  assert.throws(() => readCheckPages(first, () => null), /Incomplete GitHub check connection/);
  assert.throws(() => readCheckPages(first, () => ({ nodes: [] })), /Incomplete GitHub check connection/);
  assert.throws(() => readCheckPages(first, () => ({ nodes: [], pageInfo: {} })), /Incomplete GitHub check connection/);
  assert.throws(() => readCheckPages(first, () => ({ pageInfo: { hasNextPage: false } })), /Incomplete GitHub check connection/);
  let calls = 0;
  assert.throws(() => readCheckPages(first, () => calls++ === 0 ? checkPage([], 'second') : checkPage([])), /Missing or repeated GitHub check cursor/);
  assert.throws(() => readCheckPages(first, () => { throw new Error('GitHub unavailable'); }), /GitHub unavailable/);
  assert.throws(() => readCheckPages({ nodes: [], pageInfo: { hasNextPage: true } }), /Missing or repeated GitHub check cursor/);
  assert.throws(() => readCheckPages(checkPage([], ''), () => checkPage([])), /Missing or repeated GitHub check cursor/);
  assert.throws(() => readCheckPages(checkPage([], 42), () => checkPage([])), /Missing or repeated GitHub check cursor/);
  assert.deepEqual(readCheckPages(checkPage(ok), () => assert.fail('fetched an extra page')), ok);
});

test('suiteRuns: a dispatch-only batch tip (no statusCheckRollup) is judged from its check suites', () => {
  // 2026-10-28: batch chore/land-queue-batch-40631598403 had every required check green and waited for the timeout.
  const suite = (id, app, repo, runs, after = null) => ({
    id,
    app: { databaseId: app },
    repository: { nameWithOwner: repo },
    workflowRun: { databaseId: 42 },
    checkRuns: checkPage(runs, after),
  });
  const suites = readCheckPages(checkPage([
    suite('a', 15368, 'o/r', [{ name: 'A', conclusion: 'SUCCESS', status: 'COMPLETED', startedAt: '2026-10-28T04:20:00Z' }]),
    suite('other-app', 999, 'o/r', [{ name: 'C', conclusion: 'SUCCESS', status: 'COMPLETED' }]),
    suite('fork', 15368, 'evil/fork', [{ name: 'C', conclusion: 'SUCCESS', status: 'COMPLETED' }]),
    suite('queued', 1, 'o/r', []),
  ], 'more-suites'), (cursor) => {
    assert.equal(cursor, 'more-suites');
    return checkPage([suite('b', 15368, 'o/r', [], 'more-runs')]);
  });
  const runs = suiteRuns(suites, (id, cursor) => {
    assert.equal(id, 'b');
    assert.equal(cursor, 'more-runs');
    return checkPage([{ name: 'B', conclusion: 'SUCCESS', status: 'COMPLETED', startedAt: '2026-10-28T04:21:00Z' }]);
  });
  const pins = new Map([['A', 15368], ['B', 15368], ['C', 15368]]);
  const pinned = fromPinned(runs, pins, 'o/r');
  assert.deepEqual(checkStates(pinned, ['A', 'B', 'C']), { A: 'pass', B: 'pass', C: 'pending' });
  assert.equal(batchVerdict(checkStates(pinned, ['A', 'B']), 0), 'land');
  assert.equal(pinned.find((run) => run.name === 'B').checkSuite.workflowRun.databaseId, 42);
  assert.deepEqual(suiteRuns([]), []);
});

test('batch fallback reads both paginations and rejects incomplete or misbound GitHub results', () => {
  const repo = 'o/r';
  const suite = {
    id: 'suite-on-head',
    app: { databaseId: 15368 },
    repository: { nameWithOwner: repo },
    checkRuns: checkPage([{ name: 'A', conclusion: 'SUCCESS', status: 'COMPLETED' }], 'next-run'),
  };
  const commit = (fields, oid = H) => ({ data: { repository: { object: { oid, ...fields } } } });
  const read = (fault) => (query, ...args) => {
    if (query.includes('statusCheckRollup')) {
      if (fault === 'missing-data') return { data: null };
      if (fault === 'wrong-type') return { data: [] };
      return commit({ statusCheckRollup: null }, fault === 'wrong-rollup-head' ? 'wrong' : H);
    }
    if (query.includes('checkSuites')) {
      assert.ok(args.includes(`s=${H}`));
      const next = args.includes('after=next-suite');
      const node = next && fault === 'missing-suite-id' ? { ...suite, id: null } : suite;
      const oid = fault === (next ? 'wrong-next-suite-head' : 'wrong-first-suite-head') ? 'wrong' : H;
      const response = commit({ checkSuites: next ? checkPage([node]) : checkPage([], 'next-suite') }, oid);
      return fault === 'partial-errors' ? { ...response, errors: [{ message: 'unavailable' }] } : response;
    }
    assert.ok(args.includes('id=suite-on-head') && args.includes('after=next-run'));
    return { data: { node: fault === 'missing-suite' ? null : {
      id: fault === 'wrong-suite' ? 'different-suite' : suite.id,
      commit: fault === 'missing-suite-commit' ? null : { oid: fault === 'wrong-suite-commit' ? 'wrong' : H },
      checkRuns: checkPage([{ name: 'B', conclusion: 'SUCCESS', status: 'COMPLETED' }]),
    } } };
  };

  assert.deepEqual(checkStates(rollupFor(H, read(), repo), ['A', 'B']), { A: 'pass', B: 'pass' });
  for (const fault of ['missing-data', 'wrong-type', 'partial-errors']) {
    assert.throws(() => rollupFor(H, read(fault), repo), /Incomplete GitHub check response/, fault);
  }
  for (const fault of ['wrong-rollup-head', 'wrong-first-suite-head', 'wrong-next-suite-head']) {
    assert.throws(() => rollupFor(H, read(fault), repo), /does not match the requested commit/, fault);
  }
  assert.throws(() => rollupFor(H, read('missing-suite-id'), repo), /suite identity is missing/);
  for (const fault of ['missing-suite', 'wrong-suite', 'missing-suite-commit', 'wrong-suite-commit']) {
    assert.throws(() => rollupFor(H, read(fault), repo), /does not match the requested suite and commit/, fault);
  }
});

test('fromPinned: only check runs of the pinned app from this repo count, pinned or not', () => {
  const run = (id, name = 'A', repo = 'o/r') => ({ __typename: 'CheckRun', name, status: 'COMPLETED', conclusion: 'SUCCESS', checkSuite: { app: { databaseId: id }, repository: { nameWithOwner: repo } } });
  const pins = new Map([['A', 15368], ['U', null]]);
  const kept = fromPinned([run(15368), run(999), { __typename: 'StatusContext', context: 'A', state: 'SUCCESS' }, { __typename: 'CheckRun', name: 'A' }], pins, 'o/r');
  assert.equal(kept.length, 1);
  assert.deepEqual(checkStates(fromPinned([run(999)], pins, 'o/r'), ['A']), { A: 'pending' });
  // unpinned in the ruleset: still bound to GitHub Actions, never name-only
  assert.equal(fromPinned([run(999, 'U'), { __typename: 'StatusContext', context: 'U', state: 'SUCCESS' }], pins, 'o/r').length, 0);
  assert.equal(fromPinned([run(15368, 'U')], pins, 'o/r').length, 1);
  // run from another repository (fork) on the same name/app does not count
  assert.equal(fromPinned([run(15368, 'A', 'evil/fork')], pins, 'o/r').length, 0);
  assert.deepEqual(checkStates(fromPinned([run(999)], new Map([['A', 999]]), 'o/r'), ['A']), { A: 'pass' }); // repinned in the ruleset
});

test('memberOf: only a two-parent merge whose 2nd parent is the recorded head is batch metadata', () => {
  const sha = 'a'.repeat(40);
  const c = (o = {}) => ({ message: memberMessage(7, sha), parents: [{ sha: 'b'.repeat(40) }, { sha }], tree: { sha: 't1' }, ...o });
  assert.deepEqual(memberOf(c()), { n: 7, sha, tree: 't1' });
  assert.equal(memberOf(c({ parents: [{ sha: 'b'.repeat(40) }] })), null); // squash whose title mimics the message
  assert.equal(memberOf(c({ parents: [{ sha: 'b'.repeat(40) }, { sha: 'c'.repeat(40) }] })), null);
  assert.equal(memberOf(c({ message: `${memberMessage(7, sha)} (#12)\n\nbody` })), null);
});

test('decide: DIRTY wins over behindBy (update cannot fix a conflict; queue must reject)', () => {
  assert.equal(decide(pr({ mergeStateStatus: 'DIRTY', behindBy: 4 }), req).reason, 'conflict');
});

test('forks and non-owner authors: forks never queue, only trusted associations may be batched', () => {
  assert.deepEqual(orderQueue([{ number: 1, baseRefName: 'main', isCrossRepository: true }]), []);
  assert.deepEqual([...TRUSTED_AUTHORS].sort(), ['COLLABORATOR', 'MEMBER', 'OWNER']);
  assert.ok(!TRUSTED_AUTHORS.has('CONTRIBUTOR') && !TRUSTED_AUTHORS.has('NONE'));
});

test('isBatchBase: only the queue-made empty base commit proves batch ownership (prefix alone does not)', () => {
  const base = (o = {}) => ({ message: BATCH_BASE_MESSAGE, parents: [{ sha: 'p' }], tree: { sha: 't' }, ...o });
  assert.equal(isBatchBase(base(), 't'), true);
  assert.equal(isBatchBase(base({ message: 'wip on my branch' }), 't'), false); // a developer's chore/land-queue-batch-* branch
  assert.equal(isBatchBase(base(), 'other-tree'), false); // not an empty commit
  assert.equal(isBatchBase(base({ parents: [{ sha: 'a' }, { sha: 'b' }] }), 't'), false);
  assert.equal(isBatchBase(undefined, 't'), false);
});

test('batchSerial: intentional-revert, untrusted author or an earlier red batch keep a PR out of batches', () => {
  const trusted = [...TRUSTED_AUTHORS][0];
  assert.equal(batchSerial({ authorAssociation: trusted, labels: ['queue'] }, false), false);
  assert.equal(batchSerial({ authorAssociation: trusted, labels: ['queue', 'intentional-revert'] }, false), true);
  assert.equal(batchSerial({ authorAssociation: trusted, labels: ['queue'] }, true), true); // red batch is not rebuilt with it
  assert.equal(batchSerial({ authorAssociation: 'NONE', labels: [] }, false), true);
  assert.equal(batchSerial({ authorAssociation: trusted }, false), false);
});

test('guardedSquash: re-reads threads right before squash; only a known 0 merges (serial and batch)', () => {
  const run = (reading) => {
    const calls = [];
    const logs = [];
    const did = guardedSquash(7, 'abc', (n) => { calls.push(['read', n]); return reading; }, () => ({ ok: true }), (n, sha) => calls.push(['squash', n, sha]), (m) => logs.push(m), () => true);
    return { did, calls, logs };
  };
  const ok = run(0);
  assert.equal(ok.did, true);
  assert.deepEqual(ok.calls, [['read', 7], ['squash', 7, 'abc']]); // read happens before squash
  for (const reading of [1, 3, null, undefined]) {
    const r = run(reading);
    assert.equal(r.did, false);
    assert.deepEqual(r.calls, [['read', 7]]); // never squashed
    assert.equal(r.logs.length, 1);
    assert.match(r.logs[0], /^#7: review threads (\d+ open|unknown) right before squash; not merging$/);
  }
});

// ---- Final-head review gate (Founder 2026-10-21: green CI alone must not merge an unreviewed head) ----
const H = 'a'.repeat(40);
const OLD = 'b'.repeat(40);
const OWNER = 'jerry200176-png';
const codex = (cr, o = {}) => ({ user: { login: CODEX_LOGIN }, updated_at: '2026-10-21T05:00:00Z', body: `<!-- codex-pull-request-review-summary -->\n<!-- codex-review-state:v1 ${JSON.stringify({ code_review: cr, security_review: { commit_sha: null, status: null } })} -->\n## Codex Review Summary`, ...o });
const clean = (sha = H, o = {}) => ({ commit_sha: sha, has_any_findings: false, has_unresolved_findings: false, status: 'completed', ...o });
// Owner comments in these fixtures arrive through another vendor's connector, as a real review does.
const VIA = { unedited: true, performed_via_github_app: { slug: 'chatgpt-codex-connector' }, created_at: '2026-10-21T04:00:00Z', updated_at: '2026-10-21T04:00:00Z' };
const fallback = (sha, login = OWNER) => ({ ...VIA, user: { login }, body: `independent /code-review: no findings\n${reviewMarker(sha)}` });
const gateOf = (comments, scope = 'lower') => reviewGate(comments, H, OWNER, scope);
const decideWith = (comments) => decide(pr({ sha: H, review: gateOf(comments) }), req);

test('review gate: green + 0 threads + Codex running -> wait review-pending', () => {
  const d = decideWith([codex(clean(H, { status: 'running', has_unresolved_findings: null }))]);
  assert.equal(d.action, 'wait');
  assert.equal(d.reason, 'review-pending');
  assert.match(d.text, new RegExp(H));
  assert.equal(decideWith([]).reason, 'review-pending'); // Codex never ran
});

test('review gate: Codex completed clean on an older SHA -> wait', () => {
  const g = gateOf([codex(clean(OLD))]);
  assert.equal(g.ok, false);
  assert.match(g.why, /not head/);
  assert.equal(decideWith([codex(clean(OLD))]).reason, 'review-pending');
});

test('review gate: Codex failed on the head itself never says "last reviewed X, not head X"', () => {
  const g = gateOf([codex(clean(H, { status: 'failed' }))]);
  assert.equal(g.ok, false);
  assert.doesNotMatch(g.why, /not head/);
  assert.match(g.why, /Codex review failed on/);
  assert.match(gateOf([codex(clean(OLD))]).why, /last reviewed .*, not head/);
});

test('review gate: completed with unresolved findings on head -> wait, and vetoes the fallback marker', () => {
  const findings = codex(clean(H, { has_any_findings: true, has_unresolved_findings: true }));
  assert.equal(decideWith([findings]).action, 'wait');
  assert.match(gateOf([findings]).why, /unresolved findings/);
  assert.equal(gateOf([findings, fallback(H)]).ok, false);
  // completed but findings flag missing is unknown -> also a veto
  assert.equal(gateOf([codex(clean(H, { has_unresolved_findings: null })), fallback(H)]).ok, false);
});

test('review gate: Codex completed clean on head -> merge (latest summary wins)', () => {
  assert.deepEqual(gateOf([codex(clean())]), { ok: true, via: 'codex' });
  assert.equal(decideWith([codex(clean())]).action, 'merge');
  const older = codex(clean(OLD), { updated_at: '2026-10-21T04:00:00Z' });
  assert.equal(gateOf([codex(clean()), older]).ok, true);
  // HTML-entity encoded state (e.g. &#123;) is decoded before parsing
  const enc = codex(clean());
  enc.body = enc.body.replace(/\{/g, '&#123;').replace(/\}/g, '&#125;').replace(/"/g, '&quot;');
  assert.equal(gateOf([enc]).ok, true);
  assert.equal(decodeEntities('&#123;&#x7d;&quot;&amp;'), '{}"&');
});

test('review gate: fallback marker by the owner with the exact head SHA -> merge', () => {
  assert.deepEqual(gateOf([fallback(H)]), { ok: true, via: 'independent-review' });
  assert.equal(decideWith([codex(clean(OLD)), fallback(H)]).action, 'merge'); // Codex stale/rate-limited
  assert.equal(gateOf([fallback(H, 'JERRY200176-PNG')]).ok, true); // logins are case-insensitive
});

test('review gate: incomplete current-head Codex cannot be overridden by an owner fallback', () => {
  for (const status of ['running', 'queued', 'pending', 'cancelled', 'unknown', null, undefined]) {
    const comments = [codex(clean(H, { status, has_unresolved_findings: null })), fallback(H)];
    assert.equal(gateOf(comments).ok, false, String(status));
    assert.equal(decideWith(comments).reason, 'review-pending', String(status));
  }
  assert.equal(gateOf([codex(clean(H, { status: 'running' })), fallback(H)]).ok, false);
  // A rate-limit notice without an on-head review state does not erase an actual independent review.
  assert.equal(gateOf([{ user: { login: CODEX_LOGIN }, body: 'Code review could not start: rate limit exceeded.' }, fallback(H)]).ok, true);
});

test('review gate: a failed (could-not-run) current-head Codex state neither passes nor vetoes', () => {
  // Usage-limited Codex rewrites its sticky state as failed and keeps the old findings flag.
  const failed = codex(clean(H, { status: 'failed', has_any_findings: true, has_unresolved_findings: true }));
  assert.deepEqual(gateOf([failed, fallback(H)]), { ok: true, via: 'independent-review' });
  assert.equal(decideWith([failed, fallback(H)]).action, 'merge');
  assert.equal(gateOf([failed]).ok, false); // still needs an actual independent review
  assert.equal(gateOf([failed, fallback(OLD)]).ok, false);
  assert.equal(gateOf([codex(clean(H, { status: 'failed', has_unresolved_findings: false }))]).ok, false); // never a Codex pass
});

test('review gate: fallback marker with a mismatched SHA or another author -> wait', () => {
  assert.equal(decideWith([fallback(OLD)]).reason, 'review-pending');
  assert.equal(gateOf([fallback(H.slice(0, 39) + 'b')]).ok, false);
  assert.equal(gateOf([fallback(H, 'someone-else')]).ok, false);
  assert.equal(gateOf([fallback(H, 'github-actions[bot]')]).ok, false);
  assert.equal(gateOf([{ ...VIA, user: { login: OWNER }, body: `<!-- independent-review:v1 sha=${H} verdict=fail -->` }]).ok, false);
  // A Codex-looking state from a non-Codex author is ignored.
  assert.equal(gateOf([{ ...codex(clean()), user: { login: OWNER } }]).ok, false);
});

test('review gate: malformed / unknown never merges (fail closed)', () => {
  const bad = codex(clean());
  bad.body = '<!-- codex-review-state:v1 {"code_review": {oops -->';
  assert.match(gateOf([bad]).why, /unreadable/);
  assert.equal(decideWith([bad]).action, 'wait');
  assert.equal(gateOf([bad, fallback(H)]).ok, false); // malformed state is not overridden
  assert.equal(gateOf([codex(null)]).ok, false); // code_review missing
  assert.equal(reviewGate(null, H, OWNER).ok, false); // comments unreadable
  assert.equal(reviewGate([codex(clean())], undefined, OWNER).ok, false);
  assert.equal(reviewGate([codex(clean(H.slice(0, 7)))], H.slice(0, 7), OWNER).ok, false); // short SHA
  assert.equal(reviewGate([codex(clean(H.toUpperCase()))], H.toUpperCase(), OWNER).ok, false);
  for (const review of [undefined, null, {}, { ok: 'true' }, { ok: false, why: 'x' }]) assert.equal(decide(pr({ review }), req).action, 'wait');
  // Review-pending never strips the label and never outranks a real rejection.
  assert.equal(decide(pr({ review: undefined, unresolvedThreads: 1 }), req).reason, 'threads');
  assert.equal(decide(pr({ review: undefined, mergeStateStatus: 'BLOCKED' }), req).reason, undefined);
});

test('review gate: malformed structured Codex identity vetoes owner fallback', () => {
  for (const commit_sha of [undefined, null, '', 'not-a-sha', H.slice(0, 7), H.toUpperCase(), 42]) {
    for (const state of [clean(commit_sha, { status: 'running' }), clean(commit_sha, { has_unresolved_findings: true })]) {
      // clean() defaults undefined to H; explicitly exercise an absent property.
      if (commit_sha === undefined) delete state.commit_sha;
      const comments = [codex(state), fallback(H)];
      assert.equal(gateOf(comments).ok, false, `invalid native SHA ${String(commit_sha)}`);
      assert.equal(decideWith(comments).action, 'wait');
    }
  }
  assert.equal(gateOf([codex([]), fallback(H)]).ok, false);
  assert.equal(gateOf([codex(clean(OLD)), fallback(H)]).ok, true, 'valid stale identity still allows fallback');
});

test('review gate: a later stale summary never erases the latest current-head review', () => {
  const stale = codex(clean(OLD), { updated_at: '2026-10-21T07:00:00Z' });
  const fresh = codex(clean(), { updated_at: '2026-10-21T06:00:00Z' });
  for (const state of [clean(H, { status: 'running', has_unresolved_findings: null }), clean(H, { has_unresolved_findings: true })]) {
    const current = codex(state);
    for (const native of [[current, stale], [stale, current]]) {
      assert.equal(gateOf([...native, fallback(H)]).ok, false, state.status);
      assert.equal(decideWith([...native, fallback(H)]).reason, 'review-pending');
      assert.deepEqual(gateOf([...native, fresh, fallback(H)]), { ok: true, via: 'codex' }, 'newer current-head clean may supersede an older current review');
    }
  }
  assert.deepEqual(gateOf([fresh, stale, fallback(H)]), { ok: true, via: 'codex' });
});

test('review gate: later stale summaries cannot hide malformed structured evidence', () => {
  const stale = codex(clean(OLD), { updated_at: '2026-10-21T07:00:00Z' });
  const missing = clean(); delete missing.commit_sha;
  const malformed = [codex(missing), codex([]), codex(clean('not-a-sha')),
    codex(clean(), { body: '<!-- codex-review-state:v1 {"code_review": {oops -->' }),
    codex(clean(), { body: '<!-- codex-review-state:v1 {"code_review":' })];
  for (const bad of malformed) {
    for (const native of [[bad, stale], [stale, bad]]) {
      assert.equal(gateOf([...native, fallback(H)]).ok, false);
      assert.equal(decideWith([...native, fallback(H)]).reason, 'review-pending');
    }
  }
});

test('review gate: ambiguous current summaries and unknown timestamps fail closed regardless of order', () => {
  const cleanCurrent = codex(clean());
  const stale = codex(clean(OLD), { updated_at: '2026-10-21T07:00:00Z' });
  for (const state of [clean(H, { status: 'running' }), clean(H, { has_unresolved_findings: true })]) {
    const conflicting = codex(state); // same update time as cleanCurrent
    for (const pair of [[cleanCurrent, conflicting], [conflicting, cleanCurrent]]) {
      assert.equal(gateOf([...pair, stale, fallback(H)]).ok, false);
    }
  }
  for (const updated_at of [undefined, '', 'invalid', '2026-02-30T05:00:00Z']) {
    assert.equal(gateOf([codex(clean(), { updated_at }), stale, fallback(H)]).ok, false, String(updated_at));
  }
  const duplicate = codex(clean(), { body: cleanCurrent.body + '\n' + stale.body });
  assert.equal(gateOf([duplicate, fallback(H)]).ok, false, 'multiple markers are ambiguous');
  assert.deepEqual(gateOf([cleanCurrent, codex(clean()), stale]), { ok: true, via: 'codex' }, 'equivalent duplicate evidence agrees');
  const created = codex(clean(), { updated_at: undefined, created_at: '2026-10-21T05:00:00Z' });
  assert.deepEqual(gateOf([created, stale]), { ok: true, via: 'codex' }, 'created_at supplies a known timestamp');
});

test('guardedSquash: re-reads the final-head review for the exact SHA before squash (serial and batch)', () => {
  for (const [review, did] of [[{ ok: true }, true], [{ ok: false, why: 'Codex review running' }, false], [null, false], [undefined, false]]) {
    const calls = [];
    const r = guardedSquash(7, H, () => 0, (n, sha) => { calls.push(['review', n, sha]); return review; }, (n, sha) => calls.push(['squash', n, sha]), () => {}, () => true);
    assert.equal(r, did);
    assert.deepEqual(calls, did ? [['review', 7, H], ['squash', 7, H]] : [['review', 7, H]]);
  }
  // Batch eligibility (neutral) honors the review gate too.
  assert.equal(decide(neutral(pr({ mergeStateStatus: 'BEHIND', behindBy: 2, review: { ok: false } })), req).action, 'wait');
});

test('review gate workflows: default-branch script only; auto-merge waits on the required check', () => {
  const wf = fs.readFileSync(new URL('../../.github/workflows/review-gate.yml', import.meta.url), 'utf8');
  assert.match(wf, /ref: \$\{\{ github\.event\.repository\.default_branch \}\}/);
  assert.doesNotMatch(wf, /head\.sha|head\.ref|pull_request\.head/);
  assert.match(wf, /run: node \.github\/scripts\/review-gate\.mjs/);
  assert.match(wf, /checks: write/);
  assert.match(wf, /if: \$\{\{ steps\.installation\.outputs\.installed == 'true' \}\}/);
  const am = fs.readFileSync(new URL('../../.github/workflows/auto-merge-safe.yml', import.meta.url), 'utf8');
  assert.ok(am.includes(`index("${REVIEW_CHECK}")`));
  assert.ok(am.indexOf(REVIEW_CHECK) < am.indexOf('gh pr merge "$PR_NUMBER"'));
  const lq = fs.readFileSync(new URL('../../.github/scripts/land-queue.mjs', import.meta.url), 'utf8');
  assert.match(lq, /filter\(\(c\) => c !== REVIEW_CHECK\)/); // batch branches have no PR review; gated per member
});

test('review publisher bootstrap never substitutes for a missing required verdict', async () => {
  const { spawnSync } = await import('node:child_process');
  const { tmpdir } = await import('node:os');
  const { join } = await import('node:path');
  const wf = fs.readFileSync(new URL('../../.github/workflows/review-gate.yml', import.meta.url), 'utf8');
  const step = wf.split('      - name: Check default-branch publisher installation\n')[1]?.split('      - name: Evaluate final-head review\n')[0];
  assert.ok(step, 'installation is checked before any evaluation');
  const script = step.split('        run: |\n')[1].replace(/^ {10}/gm, '');
  const dir = fs.mkdtempSync(join(tmpdir(), 'review-bootstrap-'));
  try {
    fs.mkdirSync(join(dir, 'bin'));
    fs.mkdirSync(join(dir, '.github/scripts'), { recursive: true });
    fs.writeFileSync(join(dir, 'bin/gh'), '#!/bin/sh\nprintf "%s\\n" "$*" >> "$CALLS"\ncat "$RULES_FIXTURE"\nexit "$API_RC"\n', { mode: 0o755 });
    const run = (rules, apiRc = 0, present = false) => {
      const publisher = join(dir, '.github/scripts/review-gate.mjs');
      if (present) fs.writeFileSync(publisher, 'throw Error("must not execute in bootstrap");');
      else fs.rmSync(publisher, { force: true });
      fs.writeFileSync(join(dir, 'rules'), typeof rules === 'string' ? rules : JSON.stringify(rules));
      fs.writeFileSync(join(dir, 'out'), ''); fs.writeFileSync(join(dir, 'calls'), '');
      const result = spawnSync('bash', ['-e', '-c', script], { cwd: dir, encoding: 'utf8',
        env: { PATH: `${join(dir, 'bin')}:${process.env.PATH}`, RUNNER_TEMP: dir, REPO: 'o/r',
          RULES_FIXTURE: join(dir, 'rules'), API_RC: String(apiRc), CALLS: join(dir, 'calls'), GITHUB_OUTPUT: join(dir, 'out') } });
      return { ...result, output: fs.readFileSync(join(dir, 'out'), 'utf8'), calls: fs.readFileSync(join(dir, 'calls'), 'utf8') };
    };
    const installed = run(null, 7, true);
    assert.equal(installed.status, 0); assert.equal(installed.output, 'installed=true\n'); assert.equal(installed.calls, '');
    for (const rules of [[], [{ type: 'pull_request' }], [{ type: 'required_status_checks', parameters: { required_status_checks: [{ context: 'CI' }] } }]]) {
      const result = run(rules);
      assert.equal(result.status, 0); assert.equal(result.output, 'installed=false\n');
      assert.match(result.stdout, /not installed.*no review verdict published/);
      assert.equal(result.calls, 'api repos/o/r/rules/branches/main\n');
    }
    for (const rules of [null, {}, '{', [{}], [{ type: 'required_status_checks' }],
      [{ type: 'required_status_checks', parameters: { required_status_checks: {} } }],
      [{ type: 'required_status_checks', parameters: { required_status_checks: [{}] } }],
      [{ type: 'required_status_checks', parameters: { required_status_checks: [{ context: REVIEW_CHECK, integration_id: 99 }] } }]]) {
      const result = run(rules);
      assert.notEqual(result.status, 0); assert.equal(result.output, '', 'unknown or pinned gate cannot bootstrap');
      assert.equal(result.calls, 'api repos/o/r/rules/branches/main\n', 'only a rules read is authorized');
    }
    const failed = run([], 7);
    assert.notEqual(failed.status, 0); assert.equal(failed.output, '');
    assert.equal(fs.readdirSync(dir).filter((name) => name.startsWith('review-gate-rules.')).length, 0);
    assert.doesNotMatch(script, /check-runs|statuses|node /);
  } finally { fs.rmSync(dir, { recursive: true, force: true }); }
});

test('review gate publications serialize sweep and PR events across refs without dropping pending runs', () => {
  const wf = fs.readFileSync(new URL('../../.github/workflows/review-gate.yml', import.meta.url), 'utf8');
  const concurrency = wf.match(/^concurrency:\n((?:  [^\n]*\n)+)/m)?.[1];
  assert.ok(concurrency, 'all check publishers need one workflow lock');
  const group = concurrency.match(/^  group:\s*(\S[^\n]*)$/m)?.[1];
  assert.ok(group);
  for (const varyingContext of ['github.event', 'github.run_id', 'github.run_attempt', 'github.ref', 'github.sha']) {
    assert.ok(!group.includes(varyingContext), `concurrent publishers must not split by ${varyingContext}`);
  }
  assert.match(concurrency, /^  cancel-in-progress:\s*false\s*$/m);
  assert.match(concurrency, /^  queue:\s*max\s*$/m);
});

test('review gate refreshes withdrawn evidence through the deleted issue-comment event', () => {
  const wf = fs.readFileSync(new URL('../../.github/workflows/review-gate.yml', import.meta.url), 'utf8');
  const types = wf.match(/\n  issue_comment:\n    types: \[([^\]]+)\]/)?.[1].split(',').map((s) => s.trim());
  assert.deepEqual(types?.sort(), ['created', 'deleted', 'edited']);
});

test('merge SOP is the one owner of the final-head review gate; policy keeps approval continuity', () => {
  const policy = fs.readFileSync(new URL('../../docs/governance/RISK_BASED_MERGE_POLICY.md', import.meta.url), 'utf8');
  const sop = fs.readFileSync(new URL('../../docs/sop/MERGE_SOP.md', import.meta.url), 'utf8');
  assert.ok(sop.includes(REVIEW_CHECK), 'SOP must identify the gate native auto-merge waits on');
  assert.match(sop, /review-pending/, 'SOP must describe pending review as a wait');
  for (const [name, doc] of [['policy', policy], ['SOP', sop]]) {
    assert.match(doc, /approval continuity/i, `${name} must preserve existing scoped approvals`);
  }
});

test('review gate: R3 needs an owner security marker on the exact head; fail marker vetoes; unknown tier is R3', () => {
  const owner = (b) => ({ ...VIA, user: { login: OWNER }, body: b });
  const R3 = 'r3';
  const sec = (sha, v = 'pass') => owner(gateMarker('security-data-reviewer', sha, v));
  assert.equal(gateOf([codex(clean())], R3).ok, false);
  assert.match(gateOf([codex(clean())], R3).why, /security-data-reviewer/);
  assert.equal(gateOf([codex(clean()), sec(H)], R3).ok, true);
  assert.equal(gateOf([codex(clean()), sec(OLD)], R3).ok, false);
  assert.equal(gateOf([codex(clean()), fallback(H)], R3).ok, true); // independent-review stays valid
  assert.equal(gateOf([codex(clean()), sec(H), sec(H, 'fail')], R3).ok, false);
  assert.equal(gateOf([codex(clean()), owner(gateMarker('qa-lead', H, 'fail'))]).ok, false); // any role, any lane
  assert.equal(gateOf([codex(clean()), { user: { login: 'someone' }, body: gateMarker('qa-lead', H, 'fail') }]).ok, true); // non-owner ignored
  assert.equal(gateOf([codex(clean()), sec(H)], R3).via, 'codex');
  assert.equal(gateOf([codex(clean())], 'lower').ok, true);
  for (const b of ['', null, 'r3', 'Risk-Class: R1']) assert.equal(gateOf([codex(clean())], b).ok, false); // only 'lower' passes
});

test('guardedSquash re-reads the review (PR body/tier included) at merge time and holds a held head', () => {
  let reads = 0;
  const did = guardedSquash(7, 'abc', () => 0, () => { reads++; return { ok: false, why: 'R3 needs a security-data-reviewer marker on abc' }; }, () => assert.fail('squashed'), () => {});
  assert.equal(did, false);
  assert.equal(reads, 1);
});

test('review gate: R3 marker carries across update-branch only when samePatch', () => {
  const owner = (body) => ({ ...VIA, user: { login: OWNER }, body });
  const sec = (sha, v = 'pass') => owner(gateMarker('security-data-reviewer', sha, v));
  const R3 = (cs, same) => reviewGate(cs, H, OWNER, 'r3', same);
  const seenShas = [];
  assert.deepEqual(R3([codex(clean()), sec(OLD)], (s) => { seenShas.push(s); return true; }), { ok: true, via: `r3-carried:${OLD.slice(0, 7)}`, from: OLD });
  assert.deepEqual(seenShas, [OLD]);
  assert.equal(R3([codex(clean()), sec(OLD)], () => false).ok, false); // patch differs / missing patch / sha not in PR -> samePatch false
  assert.equal(R3([codex(clean()), sec(OLD)]).ok, false); // default dependency fails closed
  assert.equal(R3([codex(clean()), sec(OLD), sec(H, 'fail')], () => true).ok, false); // fail on head vetoes
  assert.equal(R3([codex(clean()), sec(OLD, 'fail'), sec(OLD)], () => true).ok, false); // earlier fail on the carried sha
  assert.equal(R3([codex(clean()), owner(`${gateMarker('qa-lead', OLD, 'fail')}\n${gateMarker('security-data-reviewer', OLD)}`)], () => true).ok, false); // fail in the same comment
  assert.equal(R3([codex(clean()), sec(OLD), owner('FAIL: found a hole, verdict=fail')], () => true).ok, false); // later unmarked fail
  assert.equal(R3([codex(clean()), sec(OLD), owner(`<!-- independent-review:v1 sha=${'c'.repeat(40)} verdict=fail -->`)], () => true).ok, false);
  assert.equal(R3([codex(clean()), sec(OLD), owner(`<!-- independent-review:v1 sha=${H} verdict=fail -->`)], () => true).ok, false); // fail on head
  assert.equal(reviewGate([codex(clean()), owner(`<!-- independent-review:v1 sha=${H} verdict=fail -->`)], H, OWNER, 'lower').ok, false);
  assert.equal(R3([codex(clean()), sec(OLD), sec('c'.repeat(40), 'fail')], () => true).ok, false); // newer fail vetoes
  assert.equal(R3([codex(clean()), sec('c'.repeat(40), 'fail'), sec(OLD)], () => true).ok, true); // older fail does not
  assert.equal(R3([codex(clean()), { user: { login: 'someone' }, body: gateMarker('security-data-reviewer', OLD) }], () => true).ok, false); // non-owner
  assert.equal(R3([codex(clean()), owner(reviewMarker(OLD))], () => true).via, `r3-carried:${OLD.slice(0, 7)}`);
  assert.equal(R3([codex(clean(OLD))], () => true).ok, false); // Codex gating unchanged
  assert.equal(reviewGate([codex(clean())], H, OWNER, 'lower', () => assert.fail('called')).via, 'codex'); // lower unaffected
});

const DIFF = (line, hunk = '@@ -1,2 +1,2 @@') => `diff --git a/x.js b/x.js\nindex 111..222 100644\n--- a/x.js\n+++ b/x.js\n${hunk}\n ctx\n-old\n+${line}\n`;

test('TRIVIAL_REBASE: identical patch-id carries (hunk line numbers may shift); a changed line does not', () => {
  assert.ok(patchId(DIFF('new')));
  assert.equal(sameDiff(DIFF('new'), DIFF('new', '@@ -40,2 +45,2 @@')), true); // main shifted the lines
  assert.equal(sameDiff(DIFF('new'), DIFF('newer')), false); // conflict-resolution edit
  assert.equal(sameDiff(DIFF('new'), DIFF('new ')), false); // whitespace-only edit: patch-id ignores it, exact lines do not
  assert.equal(sameDiff(DIFF('new'), 'Binary files a/x and b/x differ\n'), false);
  assert.equal(sameDiff('', ''), false); // unreadable diff fails closed
  assert.equal(sameDiff(DIFF('new'), DIFF('new').replace('100644', '100755').replace('index', 'old mode 100644\nnew mode 100755\nindex')), false); // mode change
});

test('TRIVIAL_REBASE: only merges from main may sit between old and head', () => {
  const c = (sha, ...parents) => ({ sha, parents: parents.map((sha) => ({ sha })) });
  const A = c('a1', 'main0'), B = c('b1', 'a1');
  const merge = c('m1', 'b1', 'main9'); // second parent is on main (not a PR commit)
  assert.equal(onlyMainMerged([A, B], [A, B, merge]), true);
  assert.equal(onlyMainMerged([A, B], [A, B]), true);
  assert.equal(onlyMainMerged([A, B], [A, B, c('n1', 'b1')]), false); // non-merge commit
  assert.equal(onlyMainMerged([A, B], [A, B, c('m2', 'b1', 'other', 'x')]), false); // octopus
  assert.equal(onlyMainMerged([A, B], [A, B, c('m3', 'b1', 'n9'), c('n9', 'a1')]), false); // merges another PR-side branch
  assert.equal(onlyMainMerged([A, B], [A, c('b2', 'a1')]), false); // old not an ancestor of head
});

test('TRIVIAL_REBASE: Codex state and independent-review marker carry only through samePatch', () => {
  const owner = (body) => ({ ...VIA, user: { login: OWNER }, body });
  const G = (cs, same) => reviewGate(cs, H, OWNER, 'lower', same);
  assert.deepEqual(G([codex(clean(OLD))], () => true), { ok: true, via: `codex-carried:${OLD.slice(0, 7)}`, from: OLD });
  assert.equal(G([codex(clean(OLD))], () => false).ok, false);
  assert.equal(G([codex(clean(OLD))]).ok, false); // default fails closed
  assert.equal(G([codex(clean(OLD))], () => { throw new Error('api'); }).ok, false);
  assert.equal(G([codex(clean(OLD, { has_unresolved_findings: true }))], () => true).ok, false); // findings never carry
  assert.equal(G([codex(clean(OLD, { status: 'in_progress' }))], () => true).ok, false);
  assert.equal(G([codex(clean(H, { has_unresolved_findings: true }))], () => true).ok, false); // head findings veto
  assert.equal(G([codex(clean(OLD)), owner(`<!-- independent-review:v1 sha=${H} verdict=fail -->`)], () => true).ok, false);
  assert.equal(G([owner(reviewMarker(OLD))], () => true).via, `independent-review-carried:${OLD.slice(0, 7)}`);
  assert.equal(G([owner(reviewMarker(OLD))], () => false).ok, false);
  assert.equal(G([owner(reviewMarker(OLD)), owner(`<!-- independent-review:v1 sha=${OLD} verdict=fail -->`)], () => true).ok, false);
  assert.equal(G([{ user: { login: 'someone' }, body: reviewMarker(OLD) }], () => true).ok, false); // non-owner
});

test('TRIVIAL_REBASE: only an automatic merge of main carries; a hand-built merge moving a reviewed hunk does not', () => {
  const dir = fs.mkdtempSync(join(os.tmpdir(), 'evil-merge-'));
  const git = (...a) => execFileSync('git', ['-C', dir, '-c', 'user.email=t@t', '-c', 'user.name=t', ...a], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
  const body = (name, check) => `function ${name}(user) {\n  log(1);\n  log(2);\n  log(3);\n${check ? '  if (!user.isAdmin) throw new Error("no");\n' : ''}  log(4);\n  log(5);\n  log(6);\n}\n`;
  const write = (f, txt) => fs.writeFileSync(join(dir, f), txt);
  const both = (a, b) => body('deleteStudent', a) + '\n' + body('legacyDeleteDraft', b);
  git('init', '-q', '-b', 'main');
  write('h.js', both(true, true)); write('other.txt', 'a\n');
  git('add', '-A'); git('commit', '-q', '-m', 'base');
  git('checkout', '-q', '-b', 'pr');
  write('h.js', both(true, false)); git('commit', '-qam', 'reviewed: drop check in legacyDeleteDraft');
  const OLDC = git('rev-parse', 'HEAD').trim();
  git('checkout', '-q', 'main'); write('other.txt', 'a\nb\n'); git('commit', '-qam', 'main moves');
  git('update-ref', 'refs/remotes/origin/main', 'HEAD');
  git('checkout', '-q', 'pr');
  git('merge', '-q', '--no-edit', 'main');
  const auto = git('rev-parse', 'HEAD').trim();
  assert.equal(automaticMerge(git, auto), true); // plain merge of main
  // Hand-built merge: same parents, but the removal is moved to the other (identical-looking) function.
  const tree = (() => { git('checkout', '-q', auto); write('h.js', both(false, true)); git('add', '-A'); return git('write-tree').trim(); })();
  const evil = git('commit-tree', tree, '-p', OLDC, '-p', 'refs/remotes/origin/main', '-m', 'evil').trim();
  assert.equal(automaticMerge(git, evil), false);
  assert.equal(automaticMerge(git, OLDC), false); // not a merge
  assert.equal(automaticMerge(git, auto, `${OLDC}`), false); // second parent not on the given main
  // The evil diff is still "the same" to patch-id --verbatim + exact lines: only the merge-tree check stops it.
  const diff = (c) => git('diff', `origin/main...${c}`.replace('origin/main', 'refs/remotes/origin/main'));
  assert.equal(sameDiff(diff(OLDC), diff(evil)), true);
});

test('TRIVIAL_REBASE: conflicting equal-timestamp Codex records on the carried SHA are ambiguous, not carried', () => {
  const G = (cs) => reviewGate(cs, H, OWNER, 'lower', () => true);
  const bad = codex(clean(OLD, { has_unresolved_findings: true }));
  assert.equal(G([codex(clean(OLD)), bad]).ok, false);
  assert.equal(G([bad, codex(clean(OLD))]).ok, false); // order independent
  assert.equal(G([codex(clean(OLD)), codex(clean(OLD))]).ok, true); // agreeing duplicates are fine
});

test('TRIVIAL_REBASE: Codex findings on the old SHA veto every carry of its marker (lower tier and R3)', () => {
  const owner = (body) => ({ ...VIA, user: { login: OWNER }, body });
  const MID = 'c'.repeat(40);
  const found = (sha) => codex(clean(sha, { has_unresolved_findings: true }));
  for (const scope of ['lower', 'r3']) {
    const G = (cs) => reviewGate(cs, H, OWNER, scope, () => true);
    assert.equal(G([found(OLD), owner(reviewMarker(OLD))]).ok, false);
    assert.equal(G([found(MID), owner(reviewMarker(OLD))]).ok, false); // newer record with findings on an in-between head
    assert.equal(G([codex(clean(OLD, { status: 'in_progress' })), owner(reviewMarker(OLD))]).ok, false); // unfinished
    assert.equal(G([codex(clean(OLD)), owner(reviewMarker(OLD))]).ok, true); // clean old head still carries
  }
});

test('TRIVIAL_REBASE: a tie between different SHAs fails closed whatever the SHA sort order', () => {
  const G = (cs) => reviewGate(cs, H, OWNER, 'lower', () => true);
  for (const other of ['0'.repeat(40), 'c'.repeat(40)]) {
    assert.equal(G([codex(clean(OLD)), codex(clean(other, { has_unresolved_findings: true }))]).ok, false);
    assert.equal(G([codex(clean(other, { has_unresolved_findings: true })), codex(clean(OLD))]).ok, false);
  }
});

test('TRIVIAL_REBASE: the head\'s failed sticky Codex state keeps the old findings flag and still vetoes the marker carry', () => {
  const owner = (body) => ({ ...VIA, user: { login: OWNER }, body });
  for (const scope of ['lower', 'r3']) {
    const G = (cs) => reviewGate(cs, H, OWNER, scope, () => true);
    const sticky = codex(clean(H, { status: 'failed', has_any_findings: true, has_unresolved_findings: true }));
    assert.equal(G([sticky, owner(reviewMarker(OLD))]).ok, false);
    assert.equal(G([sticky, owner(reviewMarker(H))]).ok, true); // a direct marker on the head still passes (failed neither passes nor vetoes)
  }
});

test('TRIVIAL_REBASE: a null, missing or non-boolean findings flag vetoes the marker carry (fail closed)', () => {
  const owner = (body) => ({ ...VIA, user: { login: OWNER }, body });
  for (const scope of ['lower', 'r3']) {
    const G = (cs) => reviewGate(cs, H, OWNER, scope, () => true);
    const rec = (flag) => { const cr = clean(OLD); if (flag === undefined) delete cr.has_unresolved_findings; else cr.has_unresolved_findings = flag; return codex(cr); };
    for (const flag of [null, undefined, 'false', 0]) assert.equal(G([rec(flag), owner(reviewMarker(OLD))]).ok, false, `flag ${String(flag)}`);
    assert.equal(G([rec(false), owner(reviewMarker(OLD))]).ok, true);
  }
});

test('TRIVIAL_REBASE: findings on an intermediate head B veto the Codex carry of a delayed clean review of A', () => {
  const A = 'a1'.repeat(20), B = 'b2'.repeat(20);
  const at = (t, sha, o = {}) => codex(clean(sha, o), { updated_at: t });
  for (const scope of ['lower', 'r3']) {
    const G = (cs) => reviewGate(cs, H, OWNER, scope, () => true);
    // B (findings) reviewed first; the clean review of its predecessor A lands later; main is then merged into B -> H.
    assert.equal(G([at('2026-10-21T05:00:00Z', B, { has_unresolved_findings: true }), at('2026-10-21T05:05:00Z', A)]).ok, false);
    assert.equal(G([at('2026-10-21T05:05:00Z', A), at('2026-10-21T05:00:00Z', B, { has_unresolved_findings: true })]).ok, false);
    if (scope === 'lower') assert.equal(G([at('2026-10-21T05:05:00Z', A)]).ok, true); // A alone still carries
  }
});

test('TRIVIAL_REBASE: Codex keeps ONE sticky state, so a Codex PR review on a commit after old vetoes the carry', () => {
  const c = (sha, ...parents) => ({ sha, parents: parents.map((sha) => ({ sha })) });
  const A = 'a1'.repeat(20), B = 'b2'.repeat(20);
  const oldC = [c(A, 'main0')];
  const headC = [c(A, 'main0'), c(B, A, 'main1'), c(H, B, 'main2')]; // B and H are automatic merges of main
  const review = (commit_id, login = CODEX_LOGIN) => ({ user: { login }, commit_id });
  assert.deepEqual(carryChecks(oldC, headC, []), [B, H]);
  assert.equal(carryChecks(oldC, headC, [review(B)]), null); // B's review survives the sticky overwrite
  assert.equal(carryChecks(oldC, headC, [review(H)]), null);
  assert.deepEqual(carryChecks(oldC, headC, [review(A), review('f'.repeat(40)), review(B, 'someone')]), [B, H]); // old's own, unrelated, non-Codex
  assert.equal(carryChecks(oldC, headC, undefined), null); // unreadable reviews fail closed
  // End to end through the gate: the sticky comment was overwritten by A's late clean review, B's findings are gone.
  const sticky = codex(clean(A, { has_any_findings: false }));
  for (const [reviews, expected] of [[[], true], [[review(B)], false]]) {
    assert.equal(reviewGate([sticky], H, OWNER, 'lower', () => carryChecks(oldC, headC, reviews) !== null).ok, expected);
  }
});

test('TRIVIAL_REBASE mutants: old not an ancestor of head; mode-only and rename-only differences', () => {
  const c = (sha, ...parents) => ({ sha, parents: parents.map((sha) => ({ sha })) });
  const A = c('a1', 'm0'), B = c('b1', 'a1');
  assert.equal(onlyMainMerged([A, B], [A, c('mg', 'a1', 'main9')]), false); // head is a merge of main into A, B is not an ancestor
  const withLines = (extra) => DIFF('new').replace('index 111..222 100644', `${extra}index 111..222 100644`);
  assert.equal(sameDiff(DIFF('new'), withLines('')), true);
  assert.equal(sameDiff(DIFF('new'), withLines('old mode 100644\nnew mode 100755\n')), false); // mode-only
  assert.equal(sameDiff(DIFF('new'), withLines('rename from y.js\nrename to x.js\n')), false); // rename-only
});

test('trivialRebase end to end (fake gh + fake git): each guard is load-bearing', () => {
  const A = 'a1'.repeat(20), M = 'd4'.repeat(20);
  const c = (sha, ...parents) => ({ sha, parents: parents.map((sha) => ({ sha })) });
  const base = {
    base: 'main', prShas: [A, M], oldC: [c(A, 'main0')], headC: [c(A, 'main0'), c(M, A, 'main1')], reviews: [],
    diffOld: DIFF('new'), diffHead: DIFF('new', '@@ -40,2 +45,2 @@'), automatic: true,
  };
  const run = (o = {}) => {
    const w = { ...base, ...o };
    const gh = (_api, url, ...rest) => {
      if (/^\/repos(\/[^/]+){0,2}$/.test(url)) return JSON.stringify({ default_branch: 'main' });
      if (/\/pulls\/7$/.test(url)) return JSON.stringify({ base: { ref: w.base } });
      if (url.includes('/pulls/7/commits')) return JSON.stringify([w.prShas.map((sha) => ({ sha }))]);
      if (url.includes('/pulls/7/reviews')) return JSON.stringify([w.reviews]);
      if (rest.includes('Accept: application/vnd.github.diff')) return url.endsWith(`...${A}`) ? w.diffOld : w.diffHead;
      if (url.includes('/compare/')) return JSON.stringify([{ commits: url.includes(`...${A}?`) ? w.oldC : w.headC }]);
      throw new Error(`unexpected ${url}`);
    };
    const open = () => ({ dir: fs.mkdtempSync(join(os.tmpdir(), 'tr-')), git: (...a) => {
      if (a[0] === 'rev-list') return `${M} ${A} main1\n`;
      if (a[0] === 'merge-base') return '';
      if (a[0] === 'merge-tree') return 'TREE\n';
      if (a[0] === 'rev-parse') return w.automatic ? 'TREE\n' : 'OTHER\n';
      throw new Error(`unexpected git ${a[0]}`);
    } });
    return trivialRebase(7, M, A, { gh, open });
  };
  assert.equal(run(), true);
  assert.equal(run({ automatic: false }), false); // hand-edited merge (kills: drop automaticMerge)
  assert.equal(run({ reviews: [{ user: { login: CODEX_LOGIN }, commit_id: M }] }), false); // Codex review after old (kills: drop veto)
  assert.equal(run({ diffHead: DIFF('different') }), false); // changed line (kills: old diff compared to itself)
  assert.equal(run({ prShas: [M] }), false); // old not a PR commit (kills: drop PR-commit check)
  assert.equal(run({ base: 'evil' }), false); // retargeted base (kills: drop base check)
  assert.equal(run({ headC: [c(A, 'main0'), c('e5'.repeat(20), A)] , prShas: [A, M, 'e5'.repeat(20)] }), false); // non-merge added commit
});

test('withCarryRepo removes the temp repo when the check passes, fails or throws', () => {
  const mk = () => { const dir = fs.mkdtempSync(join(os.tmpdir(), 'wcr-')); return { git: () => '', dir }; };
  for (const fn of [() => true, () => false, () => { throw new Error('boom'); }]) {
    let dir;
    const open = () => { const r = mk(); dir = r.dir; return r; };
    try { withCarryRepo(1, 'main', fn, open); } catch { /* expected for the throwing case */ }
    assert.equal(fs.existsSync(dir), false);
  }
});

test('carryRepo: sets the gh credential helper before fetching, and cleans up when the fetch fails', () => {
  const calls = [];
  const { git, dir } = carryRepo(7, 'main', 'o/r', (a) => { calls.push(a.slice(2)); return ''; });
  assert.ok(fs.existsSync(dir));
  fs.rmSync(dir, { recursive: true, force: true });
  const names = calls.map((a) => a[0]);
  assert.ok(names.indexOf('config') >= 0 && names.indexOf('config') < names.indexOf('fetch'));
  assert.deepEqual(calls.find((a) => a[0] === 'config'), ['config', 'credential.helper', '!gh auth git-credential']);
  let made;
  assert.throws(() => carryRepo(7, 'main', 'o/r', (a) => { made = a[1]; if (a[2] === 'fetch') throw new Error('net'); return ''; }), /net/);
  assert.equal(fs.existsSync(made), false); // temp repo removed on failure
});

test('sharedCarryRepo (#5051): one repo per run, each PR fetched once, kept by withCarryRepo, a failed fetch retried', () => {
  const calls = [];
  let fail = false;
  const exec = (a) => { calls.push(a.slice(2)); if (fail && a[2] === 'fetch') throw new Error('net'); return ''; };
  const cache = { repo: null, fetched: new Set() };
  const open = (n, base) => sharedCarryRepo(n, base, 'o/r', exec, cache);
  const fetches = () => calls.filter((a) => a[0] === 'fetch').length;
  const first = open(7, 'main');
  assert.equal(withCarryRepo(7, 'main', () => true, open), true);
  assert.equal(open(7, 'main'), first);
  assert.equal(fetches(), 1); // same PR again: no new fetch
  assert.equal(calls.filter((a) => a[0] === 'init').length, 1);
  assert.ok(fs.existsSync(first.dir)); // the shared repo survives withCarryRepo
  open(8, 'main');
  assert.equal(fetches(), 2); // another PR: one incremental fetch into the same repo
  assert.ok(calls.at(-1).includes('+refs/pull/8/head:refs/pull/8/head'));
  fail = true;
  assert.throws(() => open(9, 'main'), /net/);
  fail = false;
  open(9, 'main');
  assert.equal(fetches(), 4); // the failed PR is fetched again next time
  fs.rmSync(first.dir, { recursive: true, force: true });
});

test('TRIVIAL_REBASE: an owner fail marker on the old head or any in-between head blocks the Codex carry', () => {
  const owner = (body) => ({ ...VIA, user: { login: OWNER }, body });
  const MID = 'c'.repeat(40);
  const G = (cs) => reviewGate(cs, H, OWNER, 'lower', () => true);
  assert.equal(G([codex(clean(OLD))]).ok, true);
  assert.equal(G([codex(clean(OLD)), owner(`<!-- independent-review:v1 sha=${OLD} verdict=fail -->`)]).ok, false);
  assert.equal(G([codex(clean(OLD)), owner(gateMarker('security-data-reviewer', OLD, 'fail'))]).ok, false);
  assert.equal(G([codex(clean(OLD)), owner(gateMarker('qa-lead', MID, 'fail'))]).ok, false); // in-between head
  assert.equal(G([owner(reviewMarker(OLD)), owner(gateMarker('qa-lead', MID, 'fail'))]).ok, false); // marker lane too
  assert.equal(G([{ user: { login: 'someone' }, body: gateMarker('qa-lead', OLD, 'fail') }, codex(clean(OLD))]).ok, true); // non-owner ignored
});

// --- #5201: the independent-review marker survives a base merge when Codex could not run ---
// The literal state a usage-limited Codex writes without reviewing anything (#5208: one commit, no PR review).
const limited = (sha, o = {}, cr = {}) => codex(clean(sha, { status: 'failed', has_any_findings: true, has_unresolved_findings: true, ...cr }), o);
const markerAt = (sha, created_at = '2026-10-21T06:00:00Z', login = OWNER) => ({ ...VIA, user: { login }, created_at, updated_at: created_at, body: `independent review: pass\n${reviewMarker(sha)}` });

test('marker carry: a Codex could-not-run state on or before the reviewed SHA no longer stops it (#5210)', () => {
  const ANC = 'c'.repeat(40);
  for (const scope of ['lower', 'r3']) {
    const via = scope === 'r3' ? 'r3-carried' : 'independent-review-carried';
    for (const at of [OLD, ANC]) { // #5208 shape (on the reviewed SHA) and #5210 shape (on an earlier PR commit)
      const calls = [];
      const g = reviewGate([limited(at), markerAt(OLD)], H, OWNER, scope, (old, notRun) => { calls.push([old, notRun]); return true; });
      assert.deepEqual(g, { ok: true, via: `${via}:${OLD.slice(0, 7)}`, from: OLD });
      assert.deepEqual(calls[0], [OLD, [at]], 'the I/O layer is told which SHAs it must prove are at or before the reviewed SHA');
    }
    // The proof is load-bearing: an I/O layer that cannot place the could-not-run SHA at or before the reviewed SHA refuses.
    assert.equal(reviewGate([limited(ANC), markerAt(OLD)], H, OWNER, scope, (_old, notRun) => notRun === undefined).ok, false);
    assert.equal(reviewGate([limited(ANC), markerAt(OLD)], H, OWNER, scope, () => { throw new Error('api'); }).ok, false);
    assert.equal(reviewGate([limited(ANC), markerAt(OLD)], H, OWNER, scope).ok, false); // default dependency fails closed
  }
});

test('marker carry: the could-not-run exception is exact; everything else still needs a fresh review', () => {
  const ANC = 'c'.repeat(40);
  for (const scope of ['lower', 'r3']) {
    const G = (cs) => reviewGate(cs, H, OWNER, scope, () => true);
    assert.equal(G([limited(ANC), markerAt(OLD)]).ok, true); // control
    // Written before (or at the same second as) the Codex state, or at an unreadable time: the reviewer may not have seen it.
    assert.equal(G([limited(ANC), markerAt(OLD, '2026-10-21T04:59:59Z')]).ok, false);
    assert.equal(G([limited(ANC), markerAt(OLD, '2026-10-21T05:00:00Z')]).ok, false);
    for (const t of [null, '', 'yesterday', '2026-10-21 06:00:00', 1792562400000]) assert.equal(G([limited(ANC), markerAt(OLD, t)]).ok, false, `created_at ${String(t)}`);
    assert.equal(G([limited(ANC), { ...VIA, user: { login: OWNER }, body: reviewMarker(OLD) }]).ok, false); // no created_at at all
    assert.equal(G([limited(ANC, { updated_at: '2026-10-21T07:00:00Z' }), markerAt(OLD)]).ok, false); // Codex state rewritten after the marker
    // Only the literal {failed, true} state: any other flag on a failed record, or any other status, keeps vetoing.
    for (const flag of [null, 'true', 1]) assert.equal(G([limited(ANC, {}, { has_unresolved_findings: flag }), markerAt(OLD)]).ok, false, `flag ${String(flag)}`);
    for (const status of ['completed', 'in_progress', 'queued', undefined]) assert.equal(G([limited(ANC, {}, { status }), markerAt(OLD)]).ok, false, `status ${status}`);
    // One real-findings (or unfinished) record anywhere poisons the set.
    assert.equal(G([limited(ANC), codex(clean(OLD, { has_unresolved_findings: true }), { updated_at: '2026-10-21T04:00:00Z' }), markerAt(OLD)]).ok, false);
    assert.equal(G([limited(ANC), codex(clean('d'.repeat(40), { status: 'in_progress' }), { updated_at: '2026-10-21T04:00:00Z' }), markerAt(OLD)]).ok, false);
    // On the head the flag is copied from the previous state (possibly real findings on the reviewed SHA): still a veto.
    assert.equal(G([limited(H), markerAt(OLD)]).ok, false);
    assert.equal(G([limited(ANC), limited(H, { updated_at: '2026-10-21T05:30:00Z' }), markerAt(OLD)]).ok, false);
    // Several could-not-run records: the marker must be newer than every one of them.
    assert.equal(G([limited(ANC, { updated_at: '2026-10-21T04:00:00Z' }), limited(OLD), markerAt(OLD)]).ok, true);
    assert.equal(G([limited(ANC), limited(OLD, { updated_at: '2026-10-21T07:00:00Z' }), markerAt(OLD)]).ok, false);
    // Marker rules unchanged: owner only, exact pass marker, fail markers veto.
    assert.equal(G([limited(ANC), markerAt(OLD, undefined, 'someone')]).ok, false);
    assert.equal(G([limited(ANC), markerAt(OLD), { ...VIA, user: { login: OWNER }, created_at: '2026-10-21T06:01:00Z', body: `<!-- independent-review:v1 sha=${OLD} verdict=fail -->` }]).ok, false);
    assert.equal(G([limited(ANC), markerAt(OLD), { ...VIA, user: { login: OWNER }, created_at: '2026-10-21T06:01:00Z', body: 'verdict=fail' }]).ok, false);
    assert.equal(G([limited(ANC), { ...markerAt(OLD), body: `<!-- independent-review:v1 sha=${OLD} verdict=Pass -->` }]).ok, false);
  }
});

test('trivialRebase: could-not-run SHAs must be the reviewed SHA or its PR ancestors, with no Codex PR review on it', () => {
  const P = 'c3'.repeat(20), A = 'a1'.repeat(20), M = 'd4'.repeat(20), X = 'e5'.repeat(20);
  const c = (sha, ...parents) => ({ sha, parents: parents.map((sha) => ({ sha })) });
  const run = (notRun, reviews = []) => trivialRebase(7, M, A, {
    gh: (_api, url, ...rest) => {
      if (/^\/repos(\/[^/]+){0,2}$/.test(url)) return JSON.stringify({ default_branch: 'main' });
      if (/\/pulls\/7$/.test(url)) return JSON.stringify({ base: { ref: 'main' } });
      if (url.includes('/pulls/7/commits')) return JSON.stringify([[P, A, M].map((sha) => ({ sha }))]);
      if (url.includes('/pulls/7/reviews')) return JSON.stringify([reviews]);
      if (rest.includes('Accept: application/vnd.github.diff')) return DIFF('new');
      if (url.includes('/compare/')) return JSON.stringify([{ commits: url.includes(`...${A}?`) ? [c(P, 'main0'), c(A, P)] : [c(P, 'main0'), c(A, P), c(M, A, 'main1')] }]);
      throw new Error(`unexpected ${url}`);
    },
    open: () => ({ dir: fs.mkdtempSync(join(os.tmpdir(), 'tr-')), git: (...a) => ({ 'rev-list': `${M} ${A} main1\n`, 'merge-base': '', 'merge-tree': 'TREE\n', 'rev-parse': 'TREE\n' })[a[0]] }),
  }, notRun);
  const codexReview = (commit_id) => ({ user: { login: CODEX_LOGIN }, commit_id });
  assert.equal(run(undefined), true);
  assert.equal(run([]), true);
  assert.equal(run([A]), true); // on the reviewed SHA
  assert.equal(run([P]), true); // on its ancestor inside the PR
  assert.equal(run([P, A]), true);
  assert.equal(run([M]), false); // on the merge added after the review
  assert.equal(run([A, X]), false); // one SHA that is not in the reviewed history at all
  assert.equal(run(['main0']), false); // a base-branch commit is not a PR commit
  for (const bad of [null, 'x', { 0: A }]) assert.equal(run(bad), false, `notRun ${JSON.stringify(bad)}`);
  assert.equal(run([P], [codexReview(A)]), false); // Codex reviewed the reviewed SHA: its findings are real
  assert.equal(run([], [codexReview(A)]), true); // unchanged when no could-not-run state is involved
  assert.equal(run([P], [codexReview(P), { user: { login: 'someone' }, commit_id: A }]), true); // earlier commit / not Codex
});

test('verdictText: a carried verdict names the reviewed SHA and the head; other verdicts read as before', () => {
  for (const [via, kind] of [['independent-review-carried', 'independent-review marker'], ['r3-carried', 'R3 review marker'], ['codex-carried', 'Codex review']]) {
    const t = verdictText(H, { ok: true, via: `${via}:${OLD.slice(0, 7)}`, from: OLD });
    assert.equal(t.title, `reviewed (${via}:${OLD.slice(0, 7)})`);
    assert.ok(t.summary.startsWith(`Final-head review present for ${H}.`));
    assert.ok(t.summary.includes(`${kind} for ${OLD} carried over base merges to ${H}`), t.summary);
  }
  assert.deepEqual(verdictText(H, { ok: true, via: 'independent-review' }), { title: 'reviewed (independent-review)', summary: `Final-head review present for ${H}.` });
  assert.deepEqual(verdictText(H, { ok: true, via: 'codex' }), { title: 'reviewed (codex)', summary: `Final-head review present for ${H}.` });
  assert.equal(verdictText(H, { ok: true, via: 'independent-review', from: OLD }).summary, `Final-head review present for ${H}.`); // not a carry
  assert.equal(verdictText(H, { ok: true, via: `r3-carried:${OLD.slice(0, 7)}`, from: 'abc' }).summary, `Final-head review present for ${H}.`); // no full SHA, no claim
  assert.deepEqual(verdictText(H, { ok: false, why: 'no Codex review on aaaaaaa yet' }), { title: 'waiting for review on this head', summary: `no Codex review on aaaaaaa yet. Merge waits for a completed clean review of ${H}.` });
});

// Real git objects end to end: a temp repo plays GitHub (commit lists, three-dot diffs) and the carry repo. No network.
test('marker carry end to end on real git history: only clean merges of the base branch keep the review', () => {
  const dir = fs.mkdtempSync(join(os.tmpdir(), 'carry-e2e-'));
  const git = (...a) => execFileSync('git', ['-C', dir, '-c', 'user.email=t@t', '-c', 'user.name=t', '-c', 'commit.gpgsign=false', ...a], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
  const write = (f, txt) => fs.writeFileSync(join(dir, f), txt);
  const commit = (msg, ...flags) => { git('add', '-A'); git('commit', '-q', ...flags, '-m', msg); return git('rev-parse', 'HEAD').trim(); };
  const app = (mid) => `one\ntwo\n${mid}\nfour\nfive\n`;
  try {
    git('init', '-q', '-b', 'main');
    write('app.txt', app('three')); write('notes.txt', 'n0\n'); commit('base');
    git('checkout', '-q', '-b', 'pr'); write('app.txt', app('THREE (pr)')); const R = commit('reviewed change');
    git('checkout', '-q', '-b', 'other-pr', 'main'); write('other.txt', 'someone else\n'); const OTHER = commit('another PR');
    git('checkout', '-q', '-b', 'side', 'main'); write('side.txt', 'side\n'); commit('side feature (not on main)');
    git('checkout', '-q', 'main');
    write('notes.txt', 'n0\nn1\n'); const M1 = commit('main 1');
    write('notes.txt', 'n0\nn1\nn2\n'); const M2 = commit('main 2');
    write('app.txt', app('three (main)')); commit('main 3 touches the reviewed line');
    git('update-ref', 'refs/remotes/origin/main', 'main');
    const branch = (name, from = R) => git('checkout', '-q', '-B', name, from);
    const tip = () => git('rev-parse', 'HEAD').trim();
    const heads = {};
    branch('c1'); git('merge', '-q', '--no-edit', M1); heads.oneMerge = tip();
    git('merge', '-q', '--no-edit', M2); heads.twoMerges = tip();
    branch('c2'); git('merge', '-q', '--no-edit', M1); write('app.txt', app('THREE (pr) + smuggled')); git('add', '-A'); git('commit', '-q', '--amend', '--no-edit'); heads.evilMerge = tip();
    branch('c3'); assert.throws(() => git('merge', '-q', '--no-edit', 'main')); write('app.txt', app('THREE (pr)')); heads.conflictResolved = commit('resolve conflict keeping the PR side');
    branch('c4'); git('merge', '-q', '--no-edit', 'side'); heads.mergeOfFeatureBranch = tip();
    branch('c5'); write('app.txt', app('THREE (pr) v2')); heads.normalCommit = commit('one more change');
    branch('c6'); heads.emptyCommit = commit('retrigger', '--allow-empty');
    branch('c7'); git('merge', '-q', '--no-edit', M1, 'side'); heads.octopus = tip();
    branch('c8', M1); write('app.txt', app('THREE (pr)')); heads.rebased = commit('reviewed change'); git('merge', '-q', '--no-edit', M2); heads.rebasedThenMerged = tip();
    for (const [name, parents] of [['oneMerge', 2], ['evilMerge', 2], ['conflictResolved', 2], ['mergeOfFeatureBranch', 2], ['normalCommit', 1], ['emptyCommit', 1], ['octopus', 3], ['rebased', 1]]) {
      assert.equal(git('rev-list', '--parents', '-n', '1', heads[name]).trim().split(' ').length - 1, parents, `${name} has the intended shape`);
    }
    assert.equal(git('rev-parse', `${heads.emptyCommit}^{tree}`), git('rev-parse', `${R}^{tree}`)); // truly empty
    assert.equal(git('diff', `main...${R}`), git('diff', `main...${heads.rebased}`)); // rebased onto main: same PR diff, but R left the history
    assert.throws(() => git('merge-base', '--is-ancestor', R, heads.rebasedThenMerged));
    for (const [name, automatic] of [['oneMerge', true], ['twoMerges', true], ['evilMerge', false], ['conflictResolved', false]]) {
      assert.equal(automaticMerge(git, heads[name]), automatic, `${name}: tree ${automatic ? 'equals' : 'differs from'} the automatic merge`);
    }

    const commitsOf = (sha) => git('rev-list', '--reverse', '--parents', `main..${sha}`).trim().split('\n').filter(Boolean).map((l) => { const [s, ...ps] = l.split(' '); return { sha: s, parents: ps.map((p) => ({ sha: p })) }; });
    const gate = (head, markerSha = R, comments = [markerAt(markerSha)]) => {
      const gh = (_api, url, ...rest) => {
        if (/^\/repos(\/[^/]+){0,2}$/.test(url)) return JSON.stringify({ default_branch: 'main' });
        if (/\/pulls\/7$/.test(url)) return JSON.stringify({ base: { ref: 'main' } });
        if (url.includes('/pulls/7/commits')) return JSON.stringify([commitsOf(head)]);
        if (url.includes('/pulls/7/reviews')) return JSON.stringify([[]]);
        const sha = url.match(/\/compare\/main\.\.\.([0-9a-f]{40})/)?.[1];
        if (sha && rest.includes('Accept: application/vnd.github.diff')) return git('diff', `main...${sha}`);
        if (sha) return JSON.stringify([{ commits: commitsOf(sha) }]);
        throw new Error(`unexpected ${url}`);
      };
      const open = () => ({ dir: fs.mkdtempSync(join(os.tmpdir(), 'carry-e2e-tmp-')), git });
      return reviewGate(comments, head, OWNER, 'r3', samePatchFor(7, head, { gh, open })); // the publisher's own wiring
    };
    for (const name of ['oneMerge', 'twoMerges']) {
      assert.deepEqual(gate(heads[name]), { ok: true, via: `r3-carried:${R.slice(0, 7)}`, from: R }, name);
    }
    for (const name of ['evilMerge', 'conflictResolved', 'mergeOfFeatureBranch', 'normalCommit', 'emptyCommit', 'octopus', 'rebased', 'rebasedThenMerged']) {
      const g = gate(heads[name]);
      assert.equal(g.ok, false, name);
      assert.match(g.why, /no Codex review on/, name); // refused for want of a review on this head, not by an error elsewhere
    }
    assert.equal(gate(heads.oneMerge, OTHER).ok, false); // a marker naming another PR's commit
    assert.equal(gate(heads.oneMerge, 'f'.repeat(40)).ok, false); // a marker naming a commit that does not exist
    assert.equal(gate(R).via, 'independent-review'); // the reviewed head itself: direct, not carried
    // #5210 replay: Codex could not run on the reviewed SHA, the marker came later, then main was merged in.
    assert.deepEqual(gate(heads.twoMerges, R, [limited(R), markerAt(R)]), { ok: true, via: `r3-carried:${R.slice(0, 7)}`, from: R });
    assert.equal(gate(heads.twoMerges, R, [limited(heads.oneMerge), markerAt(R)]).ok, false); // could-not-run state on a commit after the review
    assert.equal(gate(heads.evilMerge, R, [limited(R), markerAt(R)]).ok, false); // the exception never relaxes the structural proof
  } finally { fs.rmSync(dir, { recursive: true, force: true }); }
});

test('classifyScope: lower only with a stable head and complete, non-R3 evidence', () => {
  const pr = (sha = H, body = 'Risk-Class: R0\nAutonomy-Tier: T0') => ({ head: { sha }, body });
  const doc = { filename: 'docs/x.md', patch: '+x' };
  assert.equal(classifyScope(H, pr(), [doc], pr()), 'lower');
  assert.equal(classifyScope(H, pr(), [doc], pr(OLD)), 'r3'); // head moved after reading files
  assert.equal(classifyScope(H, pr(OLD), [doc], pr()), 'r3'); // body/files belong to another head
  assert.equal(classifyScope(H, pr(), [{ filename: 'docs/y.md', previous_filename: '.github/workflows/deploy.yml', patch: '+x' }], pr()), 'r3'); // rename from R3 path
  assert.equal(classifyScope(H, pr(), [{ filename: 'docs/x.md' }], pr()), 'r3'); // missing patch
  assert.equal(classifyScope(H, pr(), Array.from({ length: 300 }, (_, i) => ({ filename: `docs/${i}.md`, patch: '+x' })), pr()), 'r3'); // 300-file cap
  assert.equal(classifyScope(H, pr(), [], pr()), 'r3');
});

test('serialDecision: batchable PRs are never updated; ready ones wait for the batch', () => {
  const behind = pr({ mergeStateStatus: 'BEHIND', behindBy: 3 });
  assert.equal(serialDecision(behind, req, false).action, 'update'); // serial-only / strict: update as before
  assert.deepEqual(serialDecision(behind, req, true), { action: 'wait', reason: 'batch-next' }); // ready: no rewrite, no serial merge
  assert.equal(serialDecision(pr({ behindBy: 2 }), req, true).action, 'wait');
  assert.equal(serialDecision(pr({ behindBy: 0 }), req, true).action, 'merge'); // already contains main: merge now, no extra CI
  assert.equal(serialDecision(pr({ behindBy: 2, unresolvedThreads: 1 }), req, true).action, 'reject'); // gates still apply
  assert.equal(serialDecision(pr({ mergeStateStatus: 'DIRTY', behindBy: 2 }), req, true).reason, 'conflict');
  const failed = (conclusion) => pr({ behindBy: 2, rollup: [
    { ...ok[0], conclusion, startedAt: '1', checkSuite: { workflowRun: { databaseId: 9 } } }, ok[1],
  ] });
  assert.equal(serialDecision(failed('STARTUP_FAILURE'), req, true).action, 'rerun');
  assert.equal(serialDecision(failed('FAILURE'), req, true).action, 'reject');
});

// --- cross-vendor review: the pass must come through another vendor's connector, not the shared owner token ---
const T0 = '2026-12-24T01:00:00Z';
const posted = (body, app, o = {}) => ({ user: { login: OWNER }, body, unedited: true, created_at: T0, updated_at: T0, ...(app ? { performed_via_github_app: { slug: app } } : {}), ...o });

test('review gate: a pass marker counts only when another vendor connector posted it', () => {
  for (const app of ['chatgpt-codex-connector', 'meta-muse-ai']) assert.equal(gateOf([posted(reviewMarker(H), app)]).ok, true, app);
  // typed with the owner token (gh CLI), posted through the author's own app, or through an unknown app: never passes
  for (const app of [null, 'claude', 'some-other-app']) assert.equal(gateOf([posted(reviewMarker(H), app)]).ok, false, String(app));
  // R3: the security marker follows the same rule
  const r3 = (app) => [posted(reviewMarker(H), 'chatgpt-codex-connector'), posted(gateMarker('security-data-reviewer', H), app)];
  assert.equal(reviewGate([posted(reviewMarker(H)), posted(gateMarker('security-data-reviewer', H))], H, OWNER, 'r3').ok, false);
  assert.equal(reviewGate(r3('meta-muse-ai'), H, OWNER, 'r3').ok, true);
  // a fail typed with the owner token still blocks a connector pass (blocking is always allowed)
  assert.equal(gateOf([posted(reviewMarker(H), 'chatgpt-codex-connector'), posted(`<!-- independent-review:v1 sha=${H} verdict=fail -->`)]).ok, false);
  // an old-head marker typed with the owner token is not carried either
  assert.equal(reviewGate([posted(reviewMarker('b'.repeat(40)))], H, OWNER, 'lower', () => true).ok, false);
});

test('review gate: an edited connector comment is never pass evidence (the owner token can edit it)', () => {
  const edited = { updated_at: '2026-12-24T01:05:00Z' };
  const OLDH = 'b'.repeat(40);
  assert.equal(gateOf([posted(reviewMarker(H), 'meta-muse-ai', edited)]).ok, false); // head marker
  const r3 = (o) => reviewGate([codex(clean()), posted(gateMarker('security-data-reviewer', H), 'meta-muse-ai', o)], H, OWNER, 'r3').ok; // Codex clean, R3 marker
  assert.equal(r3(edited), false);
  assert.equal(r3({}), true);
  assert.equal(reviewGate([posted(reviewMarker(OLDH), 'meta-muse-ai', edited)], H, OWNER, 'lower', () => true).ok, false); // carry
  assert.equal(reviewGate([posted(reviewMarker(OLDH), 'meta-muse-ai')], H, OWNER, 'lower', () => true).ok, true); // unedited carry still works
  // unreadable or missing times fail closed
  // GitHub's own edit record wins over equal timestamps (a same-second edit); missing record = edited
  for (const o of [{ unedited: false }, { unedited: undefined }, { created_at: undefined }, { updated_at: undefined }, { created_at: 'yesterday', updated_at: 'yesterday' }]) assert.equal(gateOf([posted(reviewMarker(H), 'meta-muse-ai', o)]).ok, false);
});

test('review gate: a vendor cannot pass a PR opened through its own connector', () => {
  const by = (app, authorApp) => reviewGate([posted(reviewMarker(H), app)], H, OWNER, 'lower', () => false, authorApp);
  assert.equal(by('chatgpt-codex-connector', 'chatgpt-codex-connector').ok, false);
  assert.equal(by('meta-muse-ai', 'chatgpt-codex-connector').ok, true);
  assert.equal(by('chatgpt-codex-connector', null).ok, true); // opened with the gh CLI (Claude)
  // the Codex lane is the same vendor: its clean review, fresh or carried, cannot pass its own connector's PR
  const OLDH = 'b'.repeat(40);
  const viaCodex = (comments, authorApp) => reviewGate(comments, H, OWNER, 'lower', () => true, authorApp);
  assert.equal(viaCodex([codex(clean())], 'chatgpt-codex-connector').ok, false);
  assert.equal(viaCodex([codex(clean(OLDH))], 'chatgpt-codex-connector').ok, false);
  assert.equal(viaCodex([codex(clean()), posted(reviewMarker(H), 'meta-muse-ai')], 'chatgpt-codex-connector').ok, true); // another vendor passes it
  assert.equal(viaCodex([codex(clean())], null).ok, true);
});

test('review gate: the edit record is bound to the comment body (two reads are not one snapshot)', () => {
  const rest = (body) => ({ id: 7, user: { login: OWNER }, body, created_at: T0, updated_at: T0, performed_via_github_app: { slug: 'meta-muse-ai' } });
  const node = (o = {}) => ({ databaseId: 7, body: `ok\n${reviewMarker(H)}`, lastEditedAt: null, includesCreatedEdit: false, ...o });
  const pass = (comments, nodes) => gateOf(bindEdits(comments, nodes)).ok;
  assert.equal(pass([rest(`ok\n${reviewMarker(H)}`)], [node()]), true);
  // same-second edit between the reads: the record still says unedited, but for a different body
  assert.equal(pass([rest(`ok\n${reviewMarker(H)}`)], [node({ body: 'ok' })]), false);
  assert.equal(pass([rest(`ok\n${reviewMarker(H)}`)], [node({ lastEditedAt: '2026-12-24T01:00:00Z' })]), false);
  assert.equal(pass([rest(`ok\n${reviewMarker(H)}`)], [node({ includesCreatedEdit: true })]), false);
  // missing node, missing fields, wrong id, unreadable record: all fail closed
  for (const nodes of [[], null, undefined, [node({ databaseId: 8 })], [node({ lastEditedAt: undefined })], [node({ includesCreatedEdit: undefined })], [node({ body: undefined })], [null]]) {
    assert.equal(pass([rest(`ok\n${reviewMarker(H)}`)], nodes), false);
  }
});

const livePR = (o = {}) => ({
  state: 'open', draft: false, base: { ref: 'main', repo: { id: 9 } },
  head: { sha: H, repo: { id: 9 } }, labels: [{ name: 'queue' }], changed_files: 1, ...o,
});
const liveLabels = (...names) => names.map((name) => ({ name }));

function missingCheckDispatch(isBatch, intercept = () => undefined) {
  const base = 'b'.repeat(40);
  const sha = isBatch ? 'c'.repeat(40) : H;
  const other = 'd'.repeat(40);
  const headRefName = isBatch ? 'chore/land-queue-batch-1' : 'fix/example';
  const member = { n: 7, sha: H };
  const batch = isBatch ? { base, members: [member, { n: 8, sha: other }] } : undefined;
  const prs = {
    7: livePR({ author_association: 'MEMBER', head: { ref: headRefName, sha: H, repo: { id: 9 } } }),
    8: livePR({ head: { sha: other, repo: { id: 9 } }, author_association: 'OWNER' }),
  };
  const refs = { main: base, [headRefName]: sha };
  const posts = [];
  kickChecksIfMissing(isBatch ? undefined : 7, { sha, headRefName }, batch, {
    log: () => {},
    request: (...args) => posts.push(args),
    filesFor: () => [{ filename: 'backend/database/migrations/change.php', status: 'added' }],
    read: (path) => {
      const response = intercept({ path, prs, refs, headRefName });
      if (response !== undefined) return response;
      if (path.startsWith('actions/workflows/')) {
        assert.ok(path.endsWith(`/runs?head_sha=${sha}&per_page=1`));
        return { total_count: 0, workflow_runs: [] };
      }
      if (path.startsWith('pulls/')) return prs[path.slice(6)];
      const branch = path.slice('git/ref/heads/'.length);
      return { ref: `refs/heads/${branch}`, object: { sha: refs[branch] } };
    },
  });
  return posts;
}

test('a workflow lookup can invalidate serial PR intent, head or dispatch ref', () => {
  for (const change of [
    ({ prs }) => prs[7].labels = liveLabels('queue', 'hold'),
    ({ prs }) => prs[7].labels = [],
    ({ prs }) => prs[7].labels = liveLabels('queue', 'autoland'),
    ({ prs }) => prs[7].head.sha = 'f'.repeat(40),
    ({ prs }) => prs[7].head.ref = 'fix/renamed',
    ({ refs, headRefName }) => refs[headRefName] = 'f'.repeat(40),
    ({ prs }) => delete prs[7],
  ]) {
    assert.deepEqual(missingCheckDispatch(false, (state) => {
      if (state.path.includes('/ci.yml/runs')) change(state);
    }), []);
  }
  assert.deepEqual(missingCheckDispatch(false, ({ path }) => path.includes('/ci.yml/runs')
    ? { total_count: 1, workflow_runs: [{ id: 19 }] } : undefined),
  ['presubmit.yml', 'docs-integrity.yml', 'secret-scan.yml'].map((wf) => [wf, 'fix/example', 7]));
});

test('every missing batch workflow revalidates all members and both refs', () => {
  for (const change of [
    ({ prs }) => prs[8].labels = liveLabels('queue', 'do-not-touch'),
    ({ prs }) => prs[8].labels = [],
    ({ prs }) => prs[8].head.sha = 'f'.repeat(40),
    ({ prs }) => prs[8].author_association = 'CONTRIBUTOR',
    ({ refs }) => refs.main = 'f'.repeat(40),
    ({ refs, headRefName }) => delete refs[headRefName],
  ]) {
    for (const wf of ['ci.yml', 'presubmit.yml']) {
      assert.deepEqual(missingCheckDispatch(true, (state) => {
        if (state.path.includes(`/${wf}/runs`)) change(state);
      }), wf === 'ci.yml' ? [] : [['ci.yml', 'chore/land-queue-batch-1', undefined]]);
    }
  }
  assert.deepEqual(missingCheckDispatch(true),
    ['ci.yml', 'presubmit.yml', 'docs-integrity.yml', 'secret-scan.yml', 'codeql.yml']
      .map((wf) => [wf, 'chore/land-queue-batch-1', undefined]));
});

test('missing-check dispatch stops on an unknown lookup or ref', () => {
  for (const incomplete of [null, {}, { total_count: 0 }, { total_count: -1, workflow_runs: [] },
    { total_count: 0, workflow_runs: [], incomplete_results: true }, { total_count: 0, workflow_runs: [{ id: 1 }] }]) {
    assert.deepEqual(missingCheckDispatch(false, ({ path }) => path.includes('/ci.yml/runs') ? incomplete : undefined), []);
  }
  assert.deepEqual(missingCheckDispatch(false, ({ path }) => {
    if (path.startsWith('git/ref/heads/')) throw new Error('ref unavailable');
  }), []);
  assert.deepEqual(missingCheckDispatch(false, ({ path }) => path.startsWith('git/ref/heads/')
    ? { ref: 'refs/heads/fix/another', object: { sha: H } } : undefined), []);
});

test('a hold takes precedence over update, conflict, retry, batch and serial merge', () => {
  for (const veto of ['hold', 'HOLD', 'do-not-touch', 'needs-founder', 'status:blocked']) {
    for (const status of ['CLEAN', 'BEHIND', 'DIRTY', 'UNSTABLE']) {
      const p = pr({ mergeStateStatus: status, labels: ['queue', veto] });
      for (const d of [decide(p, req), serialDecision(p, req, true), decide(neutral(p), req)]) {
        assert.deepEqual(d, { action: 'wait', reason: 'hold' });
      }
    }
    assert.equal(queuedAtHead(livePR({ labels: liveLabels('queue', veto) }), H), false);
  }
});

test('the live queue snapshot rejects missing, partial or malformed intent before starting work', () => {
  const labels = { nodes: liveLabels('queue'), pageInfo: { hasNextPage: false } };
  const p = { state: 'OPEN', isDraft: false, baseRefName: 'main', isCrossRepository: false, labels };
  assert.deepEqual(queueSnapshot(p, 'queue'), { labels: ['queue'], queueBlock: null });
  for (const delta of [{ state: 'CLOSED' }, { isDraft: true }, { baseRefName: 'dev' }, { isCrossRepository: true },
    { labels: null }, { labels: { ...labels, nodes: [null] } }, { labels: { ...labels, nodes: [] } },
    { labels: { ...labels, pageInfo: null } }, { labels: { ...labels, pageInfo: { hasNextPage: true } } }]) {
    const snapshot = queueSnapshot({ ...p, ...delta }, 'queue');
    assert.equal(decide(pr(snapshot), req).action, 'wait');
  }
  assert.equal(queueSnapshot(p, 'autoland').queueBlock, 'intent-changed');
  assert.equal(queueSnapshot({ ...p, labels: { ...labels, nodes: liveLabels('queue', 'hold') } }, 'queue').queueBlock, 'hold');
});

test('a head becoming batch-ready on the serial read can join this run without a third scan', () => {
  const waiting = new Map([[19, H]]);
  const fresh = pr({ sha: H, behindBy: 1, authorAssociation: 'OWNER', labels: ['queue'] });
  const ready = (p, strict = false, serial = false) => serialDecision(p, req, !strict && !batchSerial(p, serial));
  const member = (p, ...args) => lateBatchMember(waiting, 19, p, ready(p, ...args));
  assert.equal(ready({ ...fresh, mergeStateStatus: 'UNKNOWN' }).action, 'wait');
  assert.deepEqual(member(fresh), { n: 19, pr: fresh, serial: false });
  assert.equal(member(fresh, true), null);
  assert.equal(member(fresh, false, true), null);
  for (const delta of [{ labels: ['queue', 'hold'] }, { labels: ['queue', 'intentional-revert'] },
    { authorAssociation: 'NONE' }, { queueBlock: 'intent-changed' }, { sha: 'b'.repeat(40) },
    { sha: null }, { review: { ok: false } }, { unresolvedThreads: 1 }, { unresolvedThreads: null },
    { rollup: [] }, { behindBy: 0 }, { mergeStateStatus: 'UNKNOWN' }, { mergeStateStatus: 'DIRTY' }]) {
    assert.equal(member({ ...fresh, ...delta }), null);
  }
  assert.equal(lateBatchMember(waiting, 18, fresh, ready(fresh)), null);
  waiting.clear(); // first pass had an eligible candidate, including a serial-only one
  assert.equal(member(fresh), null);
});

test('serial and batch squash require live intent after threads and final review', () => {
  for (const ok of [true, false, null, undefined, 'yes']) {
    const calls = [];
    const landed = guardedSquash(72, H, () => (calls.push('threads'), 0),
      () => (calls.push('review'), { ok: true }), () => calls.push('merge'), () => {},
      (n, sha) => (calls.push([n, sha]), ok));
    assert.equal(landed, ok === true);
    assert.deepEqual(calls, ['threads', 'review', [72, H], ...(ok === true ? ['merge'] : [])]);
  }
});

test('a dropped queue request, changed head/base, fork, hold or read failure stops the last write', () => {
  const check = (read) => queueClearance(7, H, 'queue', read, () => assert.fail('manual queue needs no file scan'));
  assert.equal(check((path) => { assert.equal(path, 'pulls/7'); return livePR(); }), true);
  for (const o of [{ labels: [] }, { labels: [null, { name: 'queue' }] }, { labels: liveLabels('queue', 'hold') },
    { head: { sha: H, repo: { id: 44 } } }, { head: { sha: H, repo: null } },
    { head: { sha: 'b'.repeat(40), repo: { id: 9 } } }, { state: 'closed' }, { draft: true },
    { base: { ref: 'dev', repo: { id: 9 } } }]) assert.equal(check(() => livePR(o)), false);
  assert.equal(check(() => { throw new Error('offline'); }), false);
});

test('broad autoland cannot opt migrations or control-plane changes in, even when already queued', () => {
  const file = { filename: 'frontend/src/view.js', status: 'modified' };
  for (const intent of ['autoland', 'queue']) {
    const labels = intent === 'queue' ? liveLabels('queue', 'autoland') : liveLabels('autoland');
    const p = livePR({ labels });
    const eligible = (files, after = p) => {
      let reads = 0;
      return queueClearance(7, H, intent, () => ++reads === 1 ? p : after, () => files);
    };
    assert.equal(eligible([file]), true);
    for (const filename of ['backend/database/migrations/change.php', '.github/scripts/review-gate.mjs',
      '.github/workflows/ship.yml', '.github/labels.yml', 'scripts/governance/autonomy_gate.py', 'AGENTS.md',
      'scripts/production-deploy/release.sh', 'scripts/ops/recover.py', '.claude/hooks/guard.py',
      'backend/app/Console/Commands/RepairCourse.php', 'backend/app/Http/Middleware/Campus.php']) {
      assert.equal(eligible([{ ...file, filename }]), false);
      assert.equal(eligible([{ ...file, status: 'renamed', previous_filename: filename }]), false);
    }
    for (const incomplete of [null, [], [file, { ...file, filename: 'another.js' }], [file, file], [null], [{}], [{ ...file, status: 'renamed' }]]) {
      assert.equal(eligible(incomplete), false);
    }
    for (const after of [{ ...p, changed_files: 2 }, { ...p, labels: [...labels, { name: 'hold' }] },
      { ...p, head: { sha: 'b'.repeat(40), repo: { id: 9 } } }, { ...p, labels: [] }]) {
      assert.equal(eligible([file], after), false);
    }
  }
  assert.equal(queueClearance(7, H, 'autoland', () => livePR(), () => [file]), false);
  assert.equal(queueClearance(7, H, 'autoland', () => livePR({ labels: liveLabels('autoland', 'queue') }), () => [file]), false);
});

test('malformed label, file count and truncated path metadata never opt a PR in', () => {
  const labels = liveLabels('autoland');
  const auto = (p, files) => queueClearance(77, H, 'autoland', () => livePR({ labels, ...p }), () => files);
  const f = { status: 'added', filename: 'backend/app/Service.php' };
  for (const changed_files of [undefined, 0, -1, 0.1, '1', 301]) assert.equal(auto({ changed_files }, [f]), false);
  assert.equal(auto({ changed_files: 2 }, [f, f]), false);
  for (const path of ['backend\\database\\migrations\\test.php', '.github\\actions\\trust\\action.yml', 'governance/x.yml']) {
    assert.equal(auto({}, [{ ...f, filename: path }]), false);
  }
  for (const bad of [{ status: 'renamed' }, { status: 'copied', previous_filename: '' }, { status: 'unknown' },
    { filename: {} }, { previous_filename: null }, { filename: '' }]) assert.equal(auto({}, [{ ...f, ...bad }]), false);
  assert.equal(auto({}, [{ ...f, status: 'renamed', previous_filename: 'backend/app/Old.php' }]), true);
  for (const bad of [{ labels: undefined }, { labels: [...labels, { name: 5 }] }, { draft: true }, { state: 'closed' },
    { head: { sha: 'b'.repeat(40), repo: { id: 9 } } }, { base: { ref: 'release', repo: { id: 9 } } }]) {
    assert.equal(auto(bad, [f]), false);
  }
  assert.equal(queueClearance(7, H, 'unexpected', () => livePR({ labels }), () => [f]), false);
});

test('already enrolled automatic candidates must still qualify before batch CI is scheduled', () => {
  const labels = { nodes: liveLabels('queue', 'autoland'), pageInfo: { hasNextPage: false } };
  const p = { number: 7, headRefOid: H, state: 'OPEN', isDraft: false, baseRefName: 'main', isCrossRepository: false, labels };
  for (const result of [true, false, null]) {
    const snap = queueSnapshot(p, 'queue', (...args) => {
      assert.deepEqual(args, [7, H, 'queue']);
      return result;
    });
    assert.equal(decide(pr(snap), req).action, result === true ? 'merge' : 'wait');
  }
  for (const [n, head] of [[undefined, H], [7, undefined], [0, H], [7, 'abc']]) {
    assert.equal(queueClearance(n, head, 'queue', () => assert.fail('invalid intent')), false);
  }
});
