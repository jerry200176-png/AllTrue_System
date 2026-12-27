import assert from 'node:assert/strict';
import test from 'node:test';
import { summarizePr, formatRow, markersOn, toRollup, run, redact, parseArgs, makeClient, clean, ADVISORY, nextAction } from './pr-digest.mjs';

const HEAD = 'a'.repeat(40);
const OLD = 'b'.repeat(40);
const OWNER = 'octo';
const pr = (over = {}) => ({ number: 7, draft: false, mergeable_state: 'clean', head: { sha: HEAD }, labels: [{ name: 'queue' }, { name: 'bug' }], ...over });
const cr = (name, conclusion, started = '2026-11-10T01:00:00Z', status = 'completed') => ({ name, conclusion, status, started_at: started });
const finalCheck = (conclusion, over = {}) => ({ ...cr('review/final-head', conclusion), head_sha: HEAD, app: { id: 15368 }, id: 1, ...over });
// Owner markers are displayed as diagnostics, including when the published review is missing.
const owner = (body) => ({ user: { login: OWNER }, unedited: true, performed_via_github_app: { slug: 'chatgpt-codex-connector' }, body, created_at: '2026-11-10T00:00:00Z', updated_at: '2026-11-10T00:00:00Z' });
const base = (over = {}) => ({ pr: pr(), checkRuns: [], statuses: [], comments: [], behindBy: 0, threads: null, required: ['A', 'B'], owner: OWNER, ...over });

test('duplicate check names keep the newest run', () => {
  const r = summarizePr(base({ checkRuns: [cr('A', 'failure', '2026-11-10T01:00:00Z'), cr('A', 'success', '2026-11-10T02:00:00Z'), cr('B', 'success')] }));
  assert.deepEqual(r.req, { ok: 2, total: 2, fail: [], pending: [], missing: [] });
  const r2 = summarizePr(base({ checkRuns: [cr('A', 'success', '2026-11-10T01:00:00Z'), cr('A', 'failure', '2026-11-10T02:00:00Z'), cr('B', 'success')] }));
  assert.deepEqual(r2.req.fail, ['A']);
});

test('skipped and neutral count as ok', () => {
  const r = summarizePr(base({ checkRuns: [cr('A', 'skipped'), cr('B', 'neutral')] }));
  assert.equal(r.req.ok, 2);
  assert.equal(r.req.fail.length + r.req.pending.length + r.req.missing.length, 0);
});

test('cancelled, timed_out and failure are failing', () => {
  const r = summarizePr(base({ required: ['A', 'B', 'C'], checkRuns: [cr('A', 'cancelled'), cr('B', 'timed_out'), cr('C', 'failure')] }));
  assert.deepEqual(r.req.fail, ['A', 'B', 'C']);
  assert.equal(r.req.ok, 0);
});

test('in-progress is pending, absent required check is missing and never ok', () => {
  const r = summarizePr(base({ checkRuns: [cr('A', null, '2026-11-10T01:00:00Z', 'in_progress')] }));
  assert.deepEqual(r.req.pending, ['A']);
  assert.deepEqual(r.req.missing, ['B']);
  assert.equal(r.req.ok, 0);
  assert.match(formatRow(r), /req:0\/2 pend:A miss:B/);
});

test('commit statuses satisfy a required context; advisory failure is listed apart', () => {
  const r = summarizePr(base({ required: ['A'], statuses: [{ context: 'A', state: 'success', created_at: 'x' }], checkRuns: [cr('lint', 'failure')] }));
  assert.equal(r.req.ok, 1);
  assert.deepEqual(r.advisoryFail, ['lint']);
  assert.deepEqual(toRollup([], [{ context: 'A', state: 'error' }])[0].state, 'ERROR');
});

test('review/final-head state is reported and not treated as a required miss', () => {
  const r = summarizePr(base({ checkRuns: [cr('A', 'success'), cr('B', 'success'), finalCheck(null, { status: 'in_progress' })] }));
  assert.equal(r.finalHead, 'pending');
  assert.equal(r.review, 'pending');
  assert.equal(r.req.ok, 2);
  assert.equal(summarizePr(base()).finalHead, 'none');
});

test('the latest published review is bound to the head and reporting app', () => {
  const pending = finalCheck(null, { id: 2, status: 'in_progress' });
  const checkRuns = [pending, finalCheck('success'), finalCheck('success', { id: 3, head_sha: OLD }), finalCheck('success', { id: 4, app: { id: 100 } })];
  const statuses = [{ context: 'review/final-head', state: 'success', created_at: '2026-11-11T01:00:00Z' }];
  assert.equal(summarizePr(base({ checkRuns, statuses })).finalHead, 'pending');
  assert.equal(summarizePr(base({ checkRuns: [finalCheck('success')], comments: null })).review, 'pass');
  assert.equal(summarizePr(base({ checkRuns: [finalCheck('neutral')] })).review, 'fail');
  assert.equal(summarizePr(base({ statuses })).review, '?');
});

test('owner marker hints identify the exact head without supplying a published verdict', () => {
  const mk = (sha) => `<!-- independent-review:v1 sha=${sha} verdict=pass -->`;
  const now = summarizePr(base({ comments: [owner(mk(HEAD))] }));
  assert.equal(now.review, '?');
  assert.deepEqual(now.markers, ['review']);
  const old = summarizePr(base({ comments: [owner(mk(OLD))] }));
  assert.deepEqual(old.markers, []);
  const stranger = summarizePr(base({ comments: [{ user: { login: 'someone' }, body: mk(HEAD) }] }));
  assert.deepEqual(stranger.markers, []);
  assert.deepEqual(markersOn([owner(`<!-- gate:qa-lead:v1 sha=${HEAD} verdict=fail --> <!-- gate:tech-lead:v1 sha=${OLD} verdict=pass -->`)], HEAD, OWNER), ['gate:qa-lead(fail)']);
});

test('unreadable comments never read as reviewed', () => {
  const r = summarizePr(base({ comments: null }));
  assert.equal(r.review, '?');
});

test('unknown thread count prints ?, known count prints a number', () => {
  assert.match(formatRow(summarizePr(base())), /thr:\?/);
  const conn = { nodes: [{ isResolved: false, comments: { totalCount: 1 } }, { isResolved: true, comments: { totalCount: 2 } }], pageInfo: { hasNextPage: false } };
  assert.match(formatRow(summarizePr(base({ threads: conn }))), /thr:1/);
});

test('row carries draft flag, watched labels only, behind count, short sha', () => {
  const line = formatRow(summarizePr(base({ pr: pr({ draft: true }), behindBy: 3, checkRuns: [cr('A', 'success'), cr('B', 'success')] })));
  assert.match(line, /^#7 aaaaaaaa draft ms:clean req:2\/2 /);
  assert.match(line, /behind:3/);
  assert.match(line, /L:queue$/);
  assert.doesNotMatch(line, /bug/);
  assert.match(formatRow(summarizePr(base({ behindBy: null }))), /behind:\?/);
});

test('--pr verbose adds failing job names', () => {
  const line = formatRow(summarizePr(base({ checkRuns: [cr('A', 'failure'), cr('B', 'success'), cr('lint', 'failure')] })), true);
  assert.match(line, /\n {2}failing jobs: A; lint$/);
});

test('parseArgs validates input', () => {
  assert.deepEqual(parseArgs(['--json', '--pr', '5', '--max-lines', '3', '--repo', 'o/r']), { json: true, pr: 5, repo: 'o/r', maxLines: 3 });
  assert.throws(() => parseArgs(['--pr', 'x']));
  assert.throws(() => parseArgs(['--bogus']));
});

// --- run(): injected API, no network ---
const TOKEN = 'ghp_SECRET_TOKEN_VALUE';
const env = { GH_TOKEN: TOKEN, GITHUB_REPOSITORY: 'octo/repo' };
const fakeApi = (handlers) => ({
  one: async (p) => { for (const [k, v] of handlers) if (p.startsWith(k)) return typeof v === 'function' ? v(p) : v; throw new Error(`unexpected ${p}`); },
  all: async (p, key) => { for (const [k, v] of handlers) if (p.startsWith(k)) { const x = typeof v === 'function' ? v(p) : v; return key ? x[key] : x; } throw new Error(`unexpected ${p}`); },
});
const required = () => ({ required: ['A', 'B'] });
const happy = () => fakeApi([
  ['pulls?', [{ number: 7 }, { number: 8 }]],
  ['pulls/', (p) => pr({ number: Number(p.split('/')[1]) })],
  ['commits/' + HEAD + '/check-runs', { check_runs: [cr('A', 'success'), cr('B', 'failure')] }],
  ['commits/' + HEAD + '/status', { statuses: [] }],
  ['issues/', []],
  ['compare/', { behind_by: 2 }],
]);

test('run: one line per PR, max-lines truncates, json is compact', async () => {
  const r = await run([], env, { api: happy(), requiredChecks: required });
  assert.equal(r.code, 0);
  assert.equal(r.stdout.split('\n').length, 3); // 2 PR lines + advisory footer
  assert.equal(r.stdout.split('\n').at(-1), ADVISORY);
  assert.match(r.stdout, /#7 aaaaaaaa .*req:1\/2 fail:B/);
  const t = await run(['--max-lines', '1'], env, { api: happy(), requiredChecks: required });
  assert.match(t.stdout, /\.\.\. 1 more/);
  const j = await run(['--json', '--pr', '7'], env, { api: happy(), requiredChecks: required });
  const rows = JSON.parse(j.stdout).rows;
  assert.equal(JSON.parse(j.stdout).advisory, ADVISORY);
  assert.equal(rows.length, 1);
  assert.equal(rows[0].n, 7);
  assert.equal(j.stdout.includes('\n'), false);
});

test('run: route review from GitHub issue metadata and leave unreadable openers unknown', async () => {
  const fallback = happy();
  for (const [slug, opener, reviewer] of [
    ['chatgpt-codex-connector', 'codex', 'meta-muse-ai'],
    ['meta-muse-ai', 'meta-muse-ai', 'codex'],
    ['claude', 'claude', 'codex'],
    ['unrecognized-app', '?', null],
    [null, '?', null],
  ]) {
    const api = { ...fallback, one: async (p) => {
      if (p !== 'issues/7') return fallback.one(p);
      if (slug === null) throw new Error('GET issues/7 -> HTTP 403');
      return { performed_via_github_app: { slug } };
    } };
    const r = await run(['--json', '--pr', '7'], env, { api, requiredChecks: required });
    assert.equal(r.code, 0);
    assert.deepEqual(JSON.parse(r.stdout).rows.map((row) => [row.opener, row.reviewer]), [[opener, reviewer]]);
  }
});

test('run: API error is non-zero and never renders as green', async () => {
  const bad = fakeApi([['pulls?', [{ number: 7 }]], ['pulls/', () => { throw new Error(`GET pulls/7 -> HTTP 502 ${TOKEN}`); }]]);
  const r = await run([], env, { api: bad, requiredChecks: required });
  assert.equal(r.code, 1);
  assert.match(r.stdout, /#7 ERROR/);
  assert.doesNotMatch(r.stdout, /req:\d+\/\d+/);
  const list = fakeApi([['pulls?', () => { throw new Error('GET pulls -> HTTP 401'); }]]);
  const r2 = await run([], env, { api: list, requiredChecks: required });
  assert.equal(r2.code, 1);
  assert.match(r2.stderr, /HTTP 401/);
});

test('run: no token, no repo and empty required list all fail closed', async () => {
  assert.equal((await run([], { GITHUB_REPOSITORY: 'o/r' }, {})).code, 1);
  assert.equal((await run([], { GH_TOKEN: TOKEN }, { api: happy(), requiredChecks: required })).code, 1);
  assert.equal((await run([], env, { api: happy(), requiredChecks: () => ({ required: [] }) })).code, 1);
  assert.equal((await run([], env, { api: happy(), requiredChecks: () => { throw new Error('gh failed'); } })).code, 1);
});

test('token never appears in stdout or stderr', async () => {
  const bad = fakeApi([['pulls?', [{ number: 7 }]], ['pulls/', () => { throw new Error(`boom ${TOKEN}`); }]]);
  for (const deps of [{ api: bad, requiredChecks: required }, { api: happy(), requiredChecks: required }, { api: happy(), requiredChecks: () => { throw new Error(`x ${TOKEN}`); } }]) {
    const r = await run([], env, deps);
    assert.equal((r.stdout + r.stderr).includes(TOKEN), false);
  }
  assert.equal(redact(`a ${TOKEN} b`, TOKEN), 'a *** b');
});

// --- client: truncation, origin, sanitising ---
const res = (body, link) => ({ ok: true, status: 200, json: async () => body, headers: { get: (h) => (h === 'link' ? link : null) } });
const fetchSeq = (...rs) => { let k = 0; const calls = []; const f = async (url, opt) => { calls.push({ url, opt }); return rs[Math.min(k++, rs.length - 1)]; }; f.calls = calls; return f; };
const next = (u) => `<${u}>; rel="next"`;

test('pagination: a next link left after the page limit throws (never silently truncates)', async () => {
  const f = fetchSeq(res([1], next('https://api.github.com/repos/o/r/x?page=2')));
  await assert.rejects(makeClient('o/r', 't', f, 3).all('x'), /truncated/);
  assert.equal(f.calls.length, 3);
  const ok = fetchSeq(res([1], next('https://api.github.com/repos/o/r/x?page=2')), res([2]));
  assert.deepEqual(await makeClient('o/r', 't', ok, 3).all('x'), [1, 2]);
});

test('check-runs and statuses shorter than total_count throw; complete reads pass', async () => {
  const short = fetchSeq(res({ total_count: 150, check_runs: new Array(100).fill({}) }));
  await assert.rejects(makeClient('o/r', 't', short).all('c', 'check_runs'), /100 of 150/);
  const shortSt = fetchSeq(res({ total_count: 101, statuses: new Array(100).fill({}) }));
  await assert.rejects(makeClient('o/r', 't', shortSt).all('s', 'statuses'), /100 of 101/);
  const full = fetchSeq(res({ total_count: 2, check_runs: [{}, {}] }));
  assert.equal((await makeClient('o/r', 't', full).all('c', 'check_runs')).length, 2);
});

test('truncated read becomes ERROR for that PR and a non-zero exit', async () => {
  const api = { ...happy(), all: async (p, key) => { if (key === 'check_runs') throw new Error('read 100 of 150 check_runs, result truncated'); return happy().all(p, key); } };
  const r = await run([], env, { api, requiredChecks: required });
  assert.equal(r.code, 1);
  assert.match(r.stdout, /#7 ERROR .*truncated/);
  assert.doesNotMatch(r.stdout, /req:\d/);
});

test('a next link to another origin is never followed with the token', async () => {
  const f = fetchSeq(res([1], next('https://evil.example.com/steal')), res([2]));
  await assert.rejects(makeClient('o/r', 'tok', f).all('x'), /another origin/);
  assert.equal(f.calls.length, 1);
  assert.ok(f.calls.every((c) => c.url.startsWith('https://api.github.com/')));
});

test('control characters and long names are neutralised in text and json', async () => {
  const evil = 'bad\n#99 ERROR fake\x1b[31m' + 'x'.repeat(200);
  const r = summarizePr(base({ checkRuns: [cr('A', 'success'), cr('B', 'success'), cr(evil, 'failure')], pr: pr({ mergeable_state: 'x\ny' }) }));
  const line = formatRow(r, true);
  assert.equal(line.split('\n').length, 2); // row + failing jobs only
  assert.doesNotMatch(line, /[\x00-\x09\x0b-\x1f\x1b]/);
  assert.ok(r.advisoryFail[0].length <= 60);
  assert.doesNotMatch(r.mergeable, /\n/);
  assert.equal(clean('a\u0085b\u2028c'), 'a?b?c');
  assert.doesNotMatch(formatRow({ n: 1, error: 'x\ny' }), /\n/);
  assert.equal(JSON.parse(JSON.stringify([r]))[0].advisoryFail[0], r.advisoryFail[0]);
});

test('text output ends with the advisory footer', async () => {
  const r = await run([], env, { api: happy(), requiredChecks: required });
  assert.equal(r.stdout.split('\n').at(-1), ADVISORY);
});

// --- autoland wait reason (#5201): reuses land-queue decide(), REST cannot read thread resolution ---
const green = [cr('A', 'success'), cr('B', 'success')];
const al = (labels = ['autoland'], over = {}) => base({ pr: pr({ labels: labels.map((name) => ({ name })), ...over }) });
const reviewed = [...green, finalCheck('success')];

test('autoland: no label, or already queued, shows no wait reason', () => {
  assert.equal(summarizePr(base({ checkRuns: green })).wait, null);
  const q = summarizePr({ ...al(['autoland', 'queue']), checkRuns: green });
  assert.equal(q.wait, null);
  assert.doesNotMatch(formatRow(q), /wait:/);
});

test('autoland: failing, pending or missing required checks -> wait:checks', () => {
  assert.equal(summarizePr({ ...al(), checkRuns: [cr('A', 'failure'), cr('B', 'success')] }).wait, 'wait:checks');
  assert.equal(summarizePr({ ...al(), checkRuns: [cr('A', null, '2026-11-10T01:00:00Z', 'in_progress'), cr('B', 'success')] }).wait, 'wait:checks');
  assert.equal(summarizePr(al()).wait, 'wait:checks'); // both missing
});

test('autoland: green checks without a review for this head -> wait:review', () => {
  assert.equal(summarizePr({ ...al(), checkRuns: green }).wait, 'wait:review');
});

test('autoland: a Codex-authored PR waits while final-head review is pending, even with a clean Codex summary', () => {
  const comments = [{ user: { login: 'chatgpt-codex-connector[bot]' }, updated_at: '2026-11-10T01:00:00Z',
    body: `<!-- codex-review-state:v1 {"code_review":{"commit_sha":"${HEAD}","status":"completed","has_unresolved_findings":false}} -->` }];
  const r = summarizePr({ ...al(), authorApp: 'chatgpt-codex-connector', comments,
    checkRuns: [...green, finalCheck(null, { status: 'in_progress' })] });
  assert.equal(r.review, 'pending');
  assert.match(formatRow(r), /fh:pending by:codex reviewer:meta-muse-ai .*wait:review/);
});

test('autoland: known unresolved threads -> wait:threads; conflict -> wait:conflict', () => {
  const conn = { pageInfo: { hasNextPage: false }, nodes: [{ isResolved: false, comments: { totalCount: 1 } }] };
  assert.equal(summarizePr({ ...al(), checkRuns: reviewed, threads: conn }).wait, 'wait:threads');
  assert.equal(summarizePr({ ...al(['autoland'], { mergeable_state: 'dirty' }), checkRuns: reviewed }).wait, 'wait:conflict');
});

test('autoland: all else green but thread state unreadable via REST -> wait:?', () => {
  assert.equal(summarizePr({ ...al(), checkRuns: reviewed }).wait, 'wait:?');
});

test('autoland: one line per PR carries the reason', () => {
  const line = formatRow(summarizePr({ ...al(), checkRuns: green }));
  assert.equal(line.split('\n').length, 1);
  assert.match(line, / wait:review /);
});

test('triage groups each open number once, never downloads comments, diffs or full PRs', async () => {
  const reads = [];
  const api = {
    all: async (path) => {
      reads.push(path);
      if (path.startsWith('pulls?')) return [pr(), pr(), pr({ number: 8 })];
      assert.equal(path, 'commits/' + HEAD + '/check-runs?per_page=100');
      return [finalCheck('success', { name: 'A' }), finalCheck('success', { name: 'B' }),
        finalCheck('success', { head_sha: OLD }), finalCheck('success', { app: { id: 22 } })];
    },
    one: async (path) => {
      reads.push(path);
      assert.match(path, /^issues\/[78]$/);
      return { number: Number(path.slice(-1)), state: 'open', labels: path === 'issues/8' ? [{ name: 'HOLD' }] : [],
        performed_via_github_app: { slug: 'claude' } };
    },
  };
  const report = await run(['--triage'], env, { api, requiredChecks: required });
  assert.equal(report.code, 0);
  assert.equal(reads.length, 5);
  assert.match(report.stdout, /^hold \(1\) 8\nreview\/codex \(1\) 7\n/);
  const j = await run(['--triage', '--json'], env, { api, requiredChecks: required });
  assert.deepEqual(JSON.parse(j.stdout).rows.map((r) => [r.n, r.action]), [[7, 'review/codex'], [8, 'hold']]);
  const bad = await run(['--triage'], env, { api: { ...api, one: async () => ({ state: 'closed' }) }, requiredChecks: required });
  assert.equal(bad.code, 1);
  assert.match(bad.stdout, /^unreadable \(2\) 7,8/);
});

test('triage never labels unknown, failing, held, draft or running PRs ready', () => {
  const done = summarizePr(base({ checkRuns: [...green, finalCheck('success')] }));
  assert.equal(nextAction(done), 'in-queue');
  assert.equal(nextAction({ ...done, labels: [] }), 'verify');
  assert.equal(nextAction({ ...done, draft: true }), 'hold');
  assert.equal(nextAction({ ...done, threads: 1 }), 'fix');
  assert.equal(nextAction({ ...done, mergeable: 'dirty' }), 'fix');
  assert.equal(nextAction({ ...done, finalHead: 'none' }), 'review/unassigned');
  assert.equal(nextAction(summarizePr(base())), 'checks');
  assert.equal(nextAction(summarizePr(base({ checkRuns: [cr('B', 'failure')] }))), 'fix');
});
