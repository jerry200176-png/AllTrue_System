// land-queue: self-hosted merge queue (GitHub native merge queue is
// unavailable for this user-owned repo: a merge_queue ruleset probe returned 422).
// Runs from the base branch only; it never checks out or executes PR code.
import { execFileSync } from 'node:child_process';
import { setTimeout as delay } from 'node:timers/promises';
import { readReview, REVIEW_CHECK } from './review-gate.mjs';

const FAILED = new Set(['FAILURE', 'TIMED_OUT', 'CANCELLED', 'ACTION_REQUIRED', 'STARTUP_FAILURE', 'ERROR']);
const PASSED = new Set(['SUCCESS', 'NEUTRAL', 'SKIPPED']);

// Every required context must be reported by a check run of the pinned app (the ruleset's integration_id,
// else GitHub Actions) whose workflow run belongs to THIS repository. A same-name check from another app,
// a plain commit status, or a run from a fork is never counted, pinned or not. pins: Map context -> id.
export const ACTIONS_APP_ID = 15368; // fallback only for a context the ruleset leaves unpinned
export const fromPinned = (nodes, pins, repo) => (nodes || []).filter((c) => {
  if (c.__typename !== 'CheckRun') return false;
  const app = c.checkSuite?.app?.databaseId;
  if (app !== (pins.get(c.name) ?? ACTIONS_APP_ID)) return false;
  return c.checkSuite?.repository?.nameWithOwner === repo;
});

// A required check or its latest retry can sit on any page. An incomplete
// connection must not leave the queue using an older, apparently green run.
export function readCheckPages(first, readNext) {
  const nodes = [];
  const cursors = new Set();
  let page = first;
  for (;;) {
    const info = page?.pageInfo;
    if (!Array.isArray(page?.nodes) || typeof info?.hasNextPage !== 'boolean') {
      throw new Error('Incomplete GitHub check connection');
    }
    nodes.push(...page.nodes);
    if (!info.hasNextPage) return nodes;
    const cursor = info.endCursor;
    if (typeof cursor !== 'string' || !cursor || cursors.has(cursor)) {
      throw new Error('Missing or repeated GitHub check cursor');
    }
    cursors.add(cursor);
    page = readNext(cursor);
  }
}

// A dispatch-only batch tip can have a null statusCheckRollup. Its check
// suites provide the same source metadata used by the pinned-app filter.
export const suiteRuns = (suites, readNextRuns) => suites.flatMap((suite) =>
  readCheckPages(suite.checkRuns, (cursor) => readNextRuns(suite.id, cursor)).map((run) =>
    ({ __typename: 'CheckRun', ...run, checkSuite: { app: suite.app, repository: suite.repository, workflowRun: suite.workflowRun } })));

// Authors whose branches may be executed by batch CI (dispatch runs PR code with repo secrets).
export const TRUSTED_AUTHORS = new Set(['OWNER', 'MEMBER', 'COLLABORATOR']);

// Why a batch must be discarded, or ''. current: Map PR number -> {sha, ready} for PRs still queued.
// Every member must still be queued at exactly the head the batch merged, and main must be the batch base.
export function staleReason(members, base, main, current) {
  if (!members.length) return 'no members';
  if (base !== main) return 'main moved';
  for (const m of members) {
    const c = current.get(m.n);
    if (!c) return `#${m.n} left the queue`;
    if (!m.sha || c.sha !== m.sha) return `#${m.n} head moved`;
    if (!c.ready) return `#${m.n} no longer ready`;
  }
  return '';
}

// Oldest label time first (PR number breaks ties). Only open, non-draft, base-main PRs.
export function orderQueue(prs) {
  return prs
    .filter((p) => !p.isDraft && p.baseRefName === 'main' && !p.isCrossRepository)
    .sort((a, b) => (a.labeledAt || '').localeCompare(b.labeledAt || '') || a.number - b.number);
}

// Latest run per context name.
function latestRuns(rollup) {
  const latest = new Map();
  for (const c of rollup || []) {
    const name = c.name || c.context;
    // A check still waiting for a runner (e.g. an accepted rerun) has no startedAt yet; it is the newest attempt (#4705).
    const at = c.startedAt || c.createdAt || ((c.__typename === 'CheckRun' || c.name) && c.status !== 'COMPLETED' ? '~' : '');
    if (name && (!latest.has(name) || at >= latest.get(name).at)) latest.set(name, { c, at });
  }
  return new Map([...latest].map(([n, v]) => [n, v.c]));
}

// Latest run per required context -> 'pass' | 'fail' | 'pending'.
export function checkStates(rollup, required) {
  const latest = latestRuns(rollup);
  return Object.fromEntries(required.map((name) => {
    const c = latest.get(name);
    if (!c) return [name, 'pending'];
    if ((c.__typename === 'CheckRun' || c.name) && c.status !== 'COMPLETED') return [name, 'pending'];
    const v = String(c.conclusion || c.state || '').toUpperCase();
    return [name, FAILED.has(v) ? 'fail' : PASSED.has(v) ? 'pass' : 'pending'];
  }));
}

// Open review threads from a reviewThreads(first:100) connection, or null when unknown
// (missing, a failed query, more than one page, or a thread without a comment count).
// A thread is open until it is resolved AND has a reply (2+ comments): resolving without
// replying does not clear it. Unknown never merges (fail closed).
export function unresolvedCount(conn) {
  if (!conn || !Array.isArray(conn.nodes) || conn.pageInfo?.hasNextPage !== false) return null;
  let open = 0;
  for (const t of conn.nodes) {
    const replies = t?.comments?.totalCount;
    if (!Number.isInteger(replies)) return null;
    if (!t.isResolved || replies < 2) open++;
  }
  return open;
}

// pr: {mergeStateStatus, behindBy, rollup, unresolvedThreads, review}. Spec order: BEHIND, DIRTY, threads, failed, merge, wait.
// review = reviewGate() for the exact head (review-gate.mjs): green + 0 threads still waits ('review-pending')
// until Codex completed clean on THIS head (or the independent-review fallback marker names it). Not ok = wait.
// Every review thread must be replied to and resolved before merge (AGENTS.md; FOUNDER_STANDING_DECISIONS ④):
// unresolvedThreads > 0 rejects; anything but a known 0 (null/undefined = unknown) never merges.
// behindBy keeps "head contains main" enforced here once the ruleset's strict policy is off
// (GitHub then stops reporting BEHIND). Batch eligibility passes behindBy: 0 on purpose.
// A hold is a stop signal, never a grant. Do not infer consent from issue prose.
const HOLDS = new Set(['hold', 'needs-founder', 'status:blocked', 'do-not-touch']);
export function queueHold(labels) {
  if (!Array.isArray(labels) || labels.some((name) => typeof name !== 'string' || !name)) return 'labels-unknown';
  return labels.some((name) => HOLDS.has(name.toLowerCase())) ? 'hold' : null;
}

export function queueSnapshot(p, intent, clear = queueClearance) {
  const labels = p?.labels?.pageInfo?.hasNextPage === false && Array.isArray(p.labels.nodes)
    ? p.labels.nodes.map((l) => l?.name) : null;
  const valid = p?.state === 'OPEN' && p.isDraft === false && p.baseRefName === 'main' && p.isCrossRepository === false;
  const queueBlock = queueHold(labels) || (!valid || !labels.includes(intent) ? 'intent-changed' : null);
  // Existing batches may predate a hold or contain an already enrolled migration. Drop ineligible
  // members before starting another CI run, as well as checking immediately before the write.
  if (!queueBlock && intent === 'queue' && labels.includes('autoland') && clear(p.number, p.headRefOid, intent) !== true) {
    return { labels, queueBlock: 'explicit-queue-required' };
  }
  return { labels, queueBlock };
}

export function decide(pr, required) {
  const stop = pr.queueBlock || queueHold(pr.labels === undefined ? [] : pr.labels);
  if (stop) return { action: 'wait', reason: stop };
  if (pr.mergeStateStatus === 'BEHIND' || (pr.behindBy > 0 && pr.mergeStateStatus !== 'DIRTY')) return { action: 'update' };
  if (pr.mergeStateStatus === 'DIRTY') return { action: 'reject', reason: 'conflict', text: 'conflict with main, please merge main and re-add `queue`' };
  const open = pr.unresolvedThreads;
  if (Number.isInteger(open) && open > 0) return { action: 'reject', reason: 'threads', text: `${open} unresolved review thread(s); reply to and resolve them, then re-add \`queue\`` };
  const states = checkStates(pr.rollup, required);
  const failed = Object.keys(states).filter((n) => states[n] === 'fail');
  if (failed.length) {
    // Only a runner startup failure supplies evidence for an unattended retry.
    // Failure, timeout and cancellation can be deterministic or intentional.
    const latest = latestRuns(pr.rollup);
    const runs = failed.map((n) => latest.get(n)?.checkSuite?.workflowRun?.databaseId);
    if (runs.every(Boolean) && failed.every((name) => latest.get(name)?.conclusion === 'STARTUP_FAILURE')) {
      return { action: 'rerun', reason: 'rerun-once', runs: [...new Set(runs)], text: `runner startup failed (${failed.join(', ')}); one retry may be attempted on this head.` };
    }
    return { action: 'reject', reason: 'checks', text: `required checks failed: ${failed.join(', ')}. Read the failed checks on this exact head, correct the cause, then re-add \`queue\`.` };
  }
  const allGreen = Object.values(states).every((s) => s === 'pass');
  // CLEAN = GitHub happy path. UNSTABLE = a non-required check failed/cancelled while
  // required contexts can still be green (e.g. advisory "Warn if production change lacks
  // tests" cancelled by concurrency). Land on required green only; keep waiting on BLOCKED.
  const statusOk = pr.mergeStateStatus === 'CLEAN' || pr.mergeStateStatus === 'UNSTABLE';
  if (statusOk && allGreen && open === 0 && pr.review?.ok !== true) return { action: 'wait', reason: 'review-pending', text: `waiting for an independent review of this exact head ${pr.sha} (${pr.review?.why || 'review state unknown'}). Codex re-reviews new commits; if it is rate-limited, the orchestrator's reviewer agent can record the fallback marker (see .github/scripts/review-gate.mjs). The label stays.` };
  if (statusOk && allGreen) return open === 0 ? { action: 'merge' } : { action: 'wait', reason: 'threads-unknown' };
  return { action: 'wait' };
}

export function waitingNotice(pr, required, decision, labeledAt, now, maxWaitMinutes) {
  if (decision.action !== 'wait' || decision.reason === 'review-pending') return null;
  const queuedAt = Date.parse(labeledAt);
  if (!Number.isFinite(queuedAt)) return null;
  const latest = latestRuns(pr.rollup);
  const recentChecks = required.map((name) => {
    const check = latest.get(name);
    return Date.parse(check?.startedAt || check?.createdAt || '');
  }).filter(Number.isFinite);
  const lastObserved = Math.max(queuedAt, ...recentChecks);
  if (now - lastObserved < maxWaitMinutes * 60_000) return null;
  const states = checkStates(pr.rollup, required);
  const pending = required.filter((name) => states[name] === 'pending');
  if (pending.length) {
    return { reason: 'checks-waiting-long', text: `required checks are still pending on this head: ${pending.join(', ')}. Open this PR's Checks tab and read the existing run before retrying. Queue stays in place.` };
  }
  return { reason: 'merge-waiting-long', text: 'required checks have finished, but the PR is still waiting. Check the merge box, native rules and review evidence for this head. Queue stays in place.' };
}

export function canRetryStartup(run, sha) {
  return run?.head_sha === sha && run?.status === 'completed' && run?.run_attempt === 1
    && ['startup_failure', 'failure'].includes(run?.conclusion);
}

export function queuedAtHead(current, sha) {
  return current?.head?.sha === sha && current.state === 'open' && current.draft === false
    && current.base?.ref === 'main' && Array.isArray(current.labels)
    && !queueHold(current.labels.map((label) => label?.name))
    && current.labels.some((label) => label?.name === 'queue');
}

export function retryStartup(sha, { readRun, hasIntent, recordIntent, matchesCurrentHead, request }) {
  let run;
  try { run = readRun(); } catch { return 'ineligible'; }
  if (run?.head_sha === sha && (['queued', 'pending', 'in_progress', 'waiting', 'requested'].includes(run.status)
      || run.conclusion === 'success')) return 'wait';
  if (!canRetryStartup(run, sha) || hasIntent()) return 'ineligible';
  const priorAttempt = run.run_attempt;
  recordIntent(); // no native write without durable intent
  try {
    if (!matchesCurrentHead()) return 'head-moved';
  } catch { return 'unconfirmed'; }
  try {
    request();
    return 'accepted';
  } catch {
    let observed;
    try { observed = readRun(); } catch { return 'unconfirmed'; }
    return observed?.head_sha === sha && observed?.run_attempt > priorAttempt ? 'accepted' : 'unconfirmed';
  }
}

// Batch: up to BATCH_MAX oldest eligible PRs (one is enough) tested together on a branch cut from the main tip.
// cands: [{n, serial}] in queue order, already eligible. A PR whose batch went red is serial-only
// (until re-queued); if the oldest candidate is serial-only it goes first, alone, no batch.
export const BATCH_MAX = 4;
// Serial-only (never batched): untrusted authors (their code must not run in batch CI), PRs whose batch already
// went red since they were queued, and `intentional-revert` PRs: presubmit CHECK 0d on a batch branch has no PR
// to read that label from, so such a batch would stay red and block every PR behind it (2026-10-07).
export function batchSerial(pr, failedBatchSinceQueued) {
  return !TRUSTED_AUTHORS.has(pr.authorAssociation) || failedBatchSinceQueued || (pr.labels || []).includes('intentional-revert');
}
export const BATCH_PREFIX = 'chore/land-queue-batch-'; // chore/ passes Presubmit CHECK 1
export const BATCH_BASE_MESSAGE = 'land-queue batch base';
// A ref is queue-owned only if walking its member merges ends at the queue's own base commit: exact message,
// one parent, and the parent's tree unchanged (an empty commit). The name prefix alone proves nothing (#3746 review).
export function isBatchBase(commit, parentTree) {
  return commit?.message === BATCH_BASE_MESSAGE && commit.parents?.length === 1 && commit.tree?.sha === parentTree;
}
export function planBatch(cands) {
  const batch = [];
  for (const c of cands) { if (c.serial || batch.length === BATCH_MAX) break; batch.push(c); }
  return batch;
}
// Batching on: a batchable PR is tested merged onto the main tip (a batch of one is fine), so being behind main
// costs nothing, while updating its branch would restart its CI and void the review on its head (the bors /
// GitHub merge queue model: test the merge, never rewrite the PR). Only serial-only PRs update and merge serially.
// A head that already contains main was tested as-is, so it still merges serially with no extra CI run.
export const isBehind = (pr) => pr.behindBy > 0 || pr.mergeStateStatus === 'BEHIND';
export function serialDecision(pr, required, batchable) {
  if (!batchable || !isBehind(pr)) return decide(pr, required);
  const d = decide(neutral(pr), required);
  return d.action === 'merge' ? { action: 'wait', reason: 'batch-next' } : d;
}

// Members live in the batch's first-parent merge commits: "land-queue batch member #N <sha>".
export const memberMessage = (n, sha) => `land-queue batch member #${n} ${sha}`;
export const parseMember = (msg) => { const m = /^land-queue batch member #(\d+) ([0-9a-f]{40})$/.exec(msg || ''); return m ? { n: +m[1], sha: m[2] } : null; };
// A batch member is a two-parent merge whose second parent is exactly the recorded head; an ordinary
// main commit (e.g. a squash whose title mimics the message) is never metadata.
export function memberOf(commit) {
  const m = parseMember(commit.message);
  return m && commit.parents?.length === 2 && commit.parents[1].sha === m.sha ? { ...m, tree: commit.tree.sha } : null;
}

// Any required context failed -> red; all pass -> land; otherwise wait (red once older than ttl).
export function batchVerdict(states, ageMs, ttlMs = 2 * 3600e3) {
  const v = Object.values(states);
  if (v.includes('fail')) return 'red';
  if (v.length && v.every((s) => s === 'pass')) return 'land';
  return ageMs > ttlMs ? 'red' : 'wait';
}

// Thread counts and review state read by load() can be stale by the time a PR is squashed (a reviewer may open a
// thread or Codex may report findings in between). Re-read both immediately before every squash, serial or batch;
// only a known 0 threads AND a passing final-head review of exactly `sha` squash. Returns whether it squashed.
export function guardedSquash(n, sha, readThreads, readReviewOf, doSquash, log = console.log, checkIntent = queueClearance) {
  const open = readThreads(n);
  if (open !== 0) { log(`#${n}: review threads ${Number.isInteger(open) ? open + ' open' : 'unknown'} right before squash; not merging`); return false; }
  const review = readReviewOf(n, sha);
  if (review?.ok !== true) { log(`#${n}: no final-head review of ${sha} right before squash (${review?.why || 'unknown'}); not merging`); return false; }
  if (checkIntent(n, sha, 'queue') !== true) { log('#' + n + ': queue consent changed or unreadable; not merging'); return false; }
  doSquash(n, sha);
  return true;
}

export const marker = (reason, sha) => `<!-- land-queue:${reason}:${sha} -->`;

const REPO = process.env.REPO || process.env.GITHUB_REPOSITORY;
let PINS = new Map(); // set by requiredChecks() from the live ruleset
const gh = (...args) => execFileSync('gh', args, { encoding: 'utf8', maxBuffer: 64 << 20 });
const api = (path, ...extra) => JSON.parse(gh('api', `/repos/${REPO}/${path}`, ...extra) || 'null');
const apiPages = (path) => JSON.parse(gh('api', `/repos/${REPO}/${path}`, '--paginate', '--slurp')).flat();

// Final read immediately before a write. GitHub can pin the head for squash, but cannot atomically pin labels.
// A broad autoland label is never sufficient for a schema/control-plane change. Require the normal explicit
// queue path after the applicable review/owner decision. This helper cannot grant or emulate that approval.
export function queueClearance(n, sha, intent, read = api, filesFor = apiPages) {
  if (!Number.isSafeInteger(n) || n < 1 || !/^[0-9a-f]{40}$/.test(sha || '')) return false;
  const live = () => {
    const pr = read('pulls/' + n);
    const repo = pr?.base?.repo?.id;
    if (!Number.isSafeInteger(repo) || repo <= 0 || repo !== pr?.head?.repo?.id) return null;
    if (intent === 'queue') return queuedAtHead(pr, sha) ? pr : null;
    if (intent !== 'autoland' || pr.head.sha !== sha || pr.state !== 'open' || pr.draft !== false || pr.base.ref !== 'main') return null;
    const labels = pr.labels?.map((l) => l?.name);
    return !queueHold(labels) && labels.includes('autoland') && !labels.includes('queue') ? pr : null;
  };
  try {
    const pr = live();
    if (!pr) return false;
    if (!pr.labels.some((l) => l.name === 'autoland')) return true;
    const count = pr.changed_files;
    if (!Number.isSafeInteger(count) || count < 1 || count > 300) return false;
    const files = filesFor('pulls/' + n + '/files?per_page=100');
    if (!Array.isArray(files) || files.length !== count) return false;
    const paths = new Set();
    for (const f of files) {
      if (!['added', 'removed', 'modified', 'renamed', 'copied', 'changed'].includes(f?.status)
        || typeof f.filename !== 'string' || !f.filename || paths.has(f.filename)) return false;
      paths.add(f.filename);
      if (['renamed', 'copied'].includes(f.status) || f.previous_filename !== undefined) {
        if (typeof f.previous_filename !== 'string' || !f.previous_filename) return false;
        paths.add(f.previous_filename);
      }
    }
    const classifier = new URL('../../scripts/governance/pr_requires_security.py', import.meta.url).pathname;
    const result = execFileSync('python3', [classifier, '--auto-queue'], {
      input: JSON.stringify({ paths: [...paths] }), encoding: 'utf8', timeout: 10000,
    }).trim();
    return result === 'eligible' && live()?.changed_files === count;
  } catch { return false; }
}

// strict: the ruleset still demands up-to-date branches. Batching only runs when it is off
// (a batch merges PR heads that are behind main, which strict would refuse).
export function requiredChecks() {
  const rules = api('rules/branches/main').filter((r) => r.type === 'required_status_checks');
  const checks = rules.flatMap((r) => r.parameters.required_status_checks);
  // REVIEW_CHECK is evaluated in-process by reviewGate (same module); batch branches have no PR and never get it.
  const ctx = checks.map((c) => c.context).filter((c) => c !== REVIEW_CHECK);
  PINS = new Map(checks.map((c) => [c.context, c.integration_id]));
  if (!ctx.length) throw new Error('no required status checks found; refusing to merge');
  return { required: [...new Set(ctx)], strict: rules.some((r) => r.parameters.strict_required_status_checks_policy) };
}

function labeledAt(n) {
  const ev = apiPages(`issues/${n}/events?per_page=100`).filter((e) => e.event === 'labeled' && e.label?.name === 'queue');
  return ev.length ? ev[ev.length - 1].created_at : '';
}

const PAGE_INFO = 'pageInfo{hasNextPage endCursor}';
const RUN_FIELDS = 'name conclusion status startedAt';
const CONTEXT_FIELDS = `${PAGE_INFO} nodes{
  __typename ... on CheckRun{${RUN_FIELDS} checkSuite{app{databaseId} repository{nameWithOwner} workflowRun{databaseId}}}
  ... on StatusContext{context state createdAt}
}`;
const Q = `query($o:String!,$r:String!,$n:Int!){repository(owner:$o,name:$r){pullRequest(number:$n){
  mergeStateStatus headRefName headRefOid authorAssociation
  number state isDraft baseRefName isCrossRepository
  labels(first:100){nodes{name} pageInfo{hasNextPage}}
  commits(last:1){nodes{commit{oid statusCheckRollup{contexts(first:100){${CONTEXT_FIELDS}}}}}}
}}}`;

const QC = `query($o:String!,$r:String!,$s:GitObjectID!,$after:String){
  repository(owner:$o,name:$r){object(oid:$s){... on Commit{oid statusCheckRollup{contexts(first:100,after:$after){${CONTEXT_FIELDS}}}}}}
}`;

const QS = `query($o:String!,$r:String!,$s:GitObjectID!,$after:String){
  repository(owner:$o,name:$r){object(oid:$s){... on Commit{oid checkSuites(first:50,after:$after){${PAGE_INFO} nodes{
    id app{databaseId} repository{nameWithOwner} workflowRun{databaseId}
    checkRuns(first:100){${PAGE_INFO} nodes{${RUN_FIELDS}}}
  }}}}}
}`;

const QR = `query($id:ID!,$after:String!){
  node(id:$id){... on CheckSuite{id commit{oid} checkRuns(first:100,after:$after){${PAGE_INFO} nodes{${RUN_FIELDS}}}}}
}`;

function readGitHubGraph(query, ...variables) {
  return JSON.parse(gh('api', 'graphql', '-f', `query=${query}`, ...variables));
}

function graphData(response) {
  if (!response?.data || typeof response.data !== 'object' || Array.isArray(response.data)
      || (response.errors !== undefined && (!Array.isArray(response.errors) || response.errors.length > 0))) {
    throw new Error('Incomplete GitHub check response');
  }
  return response.data;
}

function commitCheckObject(repo, query, sha, cursor, read = readGitHubGraph) {
  const [o, r] = repo.split('/');
  const after = cursor ? ['-f', `after=${cursor}`] : [];
  const data = graphData(read(query, '-F', `o=${o}`, '-F', `r=${r}`, '-F', `s=${sha}`, ...after));
  const commit = data.repository?.object;
  if (commit?.oid !== sha) throw new Error('GitHub check response does not match the requested commit');
  return commit;
}

export function contextRuns(sha, commit, readNext = (cursor) => commitCheckObject(REPO, QC, sha, cursor)) {
  if (commit?.oid !== sha || !commit.statusCheckRollup) return [];
  return readCheckPages(commit.statusCheckRollup.contexts, (cursor) => {
    const next = readNext(cursor);
    if (next?.oid !== sha) throw new Error('GitHub check page does not match the requested commit');
    return next.statusCheckRollup?.contexts;
  });
}

export function rollupFor(sha, read = readGitHubGraph, repo = REPO) {
  const loadPage = (query, cursor) => commitCheckObject(repo, query, sha, cursor, read);
  const commit = loadPage(QC);
  if (commit.statusCheckRollup) {
    return fromPinned(contextRuns(sha, commit, (cursor) => loadPage(QC, cursor)), PINS, repo);
  }
  const suites = readCheckPages(loadPage(QS).checkSuites, (cursor) => loadPage(QS, cursor).checkSuites);
  const nodes = suiteRuns(suites, (id, cursor) => {
    if (typeof id !== 'string' || !id) throw new Error('GitHub check suite identity is missing');
    const { node } = graphData(read(QR, '-f', `id=${id}`, '-f', `after=${cursor}`));
    if (node?.id !== id || node.commit?.oid !== sha) {
      throw new Error('GitHub check run page does not match the requested suite and commit');
    }
    return node.checkRuns;
  });
  return fromPinned(nodes, PINS, repo);
}

// Separate query so a failure yields "unknown" (no merge) instead of aborting the whole queue run.
const QT = `query($o:String!,$r:String!,$n:Int!){repository(owner:$o,name:$r){pullRequest(number:$n){
  reviewThreads(first:100){nodes{isResolved comments{totalCount}} pageInfo{hasNextPage}}}}}`;
function unresolvedThreads(n) {
  const [o, r] = REPO.split('/');
  try {
    const t = JSON.parse(gh('api', 'graphql', '-f', `query=${QT}`, '-F', `o=${o}`, '-F', `r=${r}`, '-F', `n=${n}`)).data?.repository?.pullRequest?.reviewThreads;
    return unresolvedCount(t);
  } catch (e) { console.log(`#${n}: review threads unknown (${e.message}); not merging`); return null; }
}

export function load(n, intent = 'queue') {
  const [o, r] = REPO.split('/');
  const p = graphData(readGitHubGraph(Q, '-F', `o=${o}`, '-F', `r=${r}`, '-F', `n=${n}`)).repository.pullRequest;
  const snapshot = queueSnapshot(p, intent);
  if (snapshot.queueBlock) return { ...snapshot, sha: p.headRefOid };
  const commit = p.commits.nodes[0]?.commit;
  return {
    behindBy: api(`compare/main...${p.headRefOid}`).behind_by,
    mergeStateStatus: p.mergeStateStatus,
    headRefName: p.headRefName,
    sha: p.headRefOid,
    rollup: fromPinned(contextRuns(p.headRefOid, commit), PINS, REPO),
    authorAssociation: p.authorAssociation,
    ...snapshot,
    unresolvedThreads: unresolvedThreads(n),
    review: readReview(n, p.headRefOid),
  };
}

const seen = (n, m) => apiPages(`issues/${n}/comments?per_page=100`).some((c) => c.body?.includes(m));

function note(n, sha, reason, text) {
  const m = marker(reason, sha);
  if (!seen(n, m)) gh('pr', 'comment', String(n), '--repo', REPO, '--body', `land-queue: ${text}\n\n${m}`);
}

function reject(n, sha, d) {
  if (!queueClearance(n, sha, 'queue')) return;
  const m = marker(d.reason, sha);
  if (!seen(n, m)) gh('pr', 'comment', String(n), '--repo', REPO, '--body', `land-queue: ${d.text}\n\n${m}`);
  try { gh('pr', 'edit', String(n), '--repo', REPO, '--remove-label', 'queue'); } catch (e) { console.log(`label removal: ${e.message}`); }
}

// GITHUB_TOKEN pushes (update-branch) do not fire pull_request workflows, so a fresh
// head has no checks. Dispatch the required-check workflows on the PR branch once;
// each guards that pr_number's head equals the dispatched SHA and its base is main.
const CHECK_WORKFLOWS = ['ci.yml', 'presubmit.yml', 'docs-integrity.yml', 'secret-scan.yml'];
// Required check "PHPStan Advisory (php)" comes from Security Scan, which takes no pr_number
// (PRs run it natively), so only batch branches dispatch it.
const BATCH_ONLY_WORKFLOWS = ['codeql.yml'];
// A batch has no pr_number. Its member heads and main base identify the snapshot to test.
export function kickChecksIfMissing(n, { sha, headRefName }, batch, {
  read = api, filesFor = apiPages, log = console.log,
  request = (wf, ref, n) => gh('workflow', 'run', wf, '--repo', REPO, '--ref', ref, ...(n ? ['-f', `pr_number=${n}`] : [])),
} = {}) {
  const isBatch = n === undefined;
  const label = isBatch ? 'batch' : '#' + n;
  const members = isBatch ? batch?.members : [{ n, sha }];
  if (!members?.length || !/^[0-9a-f]{40}$/.test(sha ?? '') || typeof headRefName !== 'string' || !headRefName
      || (isBatch && !/^[0-9a-f]{40}$/.test(batch.base ?? ''))) return;
  const atHead = (branch, expected) => {
    const ref = read(`git/ref/heads/${branch.split('/').map(encodeURIComponent).join('/')}`);
    return ref?.ref === `refs/heads/${branch}` && ref.object?.sha === expected;
  };
  const readMember = (path) => {
    const member = read(path);
    if (!isBatch && member?.head?.ref !== headRefName) return null;
    return isBatch && !TRUSTED_AUTHORS.has(member?.author_association) ? null : member;
  };
  // Per workflow: any workflow with no run at all on this sha is dispatched (a partial earlier dispatch heals).
  for (const wf of isBatch ? [...CHECK_WORKFLOWS, ...BATCH_ONLY_WORKFLOWS] : CHECK_WORKFLOWS) {
    try {
      const runs = read(`actions/workflows/${wf}/runs?head_sha=${sha}&per_page=1`);
      if (!Number.isSafeInteger(runs?.total_count) || runs.total_count < 0
          || (runs.incomplete_results !== undefined && runs.incomplete_results !== false)
          || !Array.isArray(runs.workflow_runs) || runs.workflow_runs.length !== Math.min(runs.total_count, 1)) {
        throw new Error('incomplete workflow run lookup');
      }
      if (runs.total_count > 0) continue;
      // Revalidate after the lookup, even if an earlier workflow was dispatched. GitHub takes a mutable ref.
      if (!members.every((m) => queueClearance(m.n, m.sha, 'queue', readMember, filesFor))
          || (isBatch && !atHead('main', batch.base)) || !atHead(headRefName, sha)) {
        log(`${label}: queue consent or ref changed before ${wf} dispatch on ${sha}`);
        return;
      }
    } catch (e) { log(`${label}: ${wf} dispatch blocked for ${sha}: ${e.message}`); return; }
    log(`${label}: no ${wf} run on ${sha}; dispatching on ${headRefName}`);
    request(wf, headRefName, n);
  }
}

// Owner-token merges already trigger push CI; GITHUB_TOKEN merges need fallback.
// Allow push-run indexing at 0/5/15 seconds before deciding. Unknown data blocks
// dispatch; failed/cancelled historical runs do not prove the tip is being tested.
export async function ciForMainTip({ readApi = api, wait = delay, log = console.log,
  dispatch = () => gh('workflow', 'run', 'ci.yml', '--repo', REPO, '--ref', 'main') } = {}) {
  let sha;
  try {
    sha = readApi('git/ref/heads/main')?.object?.sha;
    if (!/^[a-f0-9]{40}$/.test(sha ?? '')) throw new Error('invalid main SHA');
    for (const pause of [0, 5000, 10000]) {
      if (pause) await wait(pause);
      const data = readApi(`actions/workflows/ci.yml/runs?branch=main&head_sha=${sha}&per_page=100`);
      if (!Array.isArray(data?.workflow_runs) || !Number.isSafeInteger(data.total_count) || data.total_count !== data.workflow_runs.length || data.incomplete_results) throw new Error('incomplete CI run lookup');
      for (const run of data.workflow_runs) {
        if (!Number.isSafeInteger(run.id) || run.id <= 0 || !['head_sha', 'head_branch', 'path', 'event', 'status'].every((key) => typeof run[key] === 'string')) throw new Error('invalid CI run metadata');
        if (run.head_sha !== sha || run.head_branch !== 'main' || run.path.split('@')[0] !== '.github/workflows/ci.yml' || !['push', 'workflow_dispatch'].includes(run.event)) continue;
        if (!['queued', 'pending', 'waiting', 'requested', 'in_progress', 'completed'].includes(run.status) || (run.status === 'completed' && typeof run.conclusion !== 'string')) throw new Error('unknown CI run status');
        if (run.status !== 'completed' || run.conclusion === 'success') {
          if (readApi('git/ref/heads/main')?.object?.sha !== sha) throw new Error('main moved during CI lookup');
          log(`main ${sha}: reusing ci.yml run #${run.id} (${run.status}/${run.conclusion ?? 'pending'}); no fallback dispatch`);
          return { action: 'reuse', sha, runId: run.id };
        }
      }
    }
    if (readApi('git/ref/heads/main')?.object?.sha !== sha) throw new Error('main moved during CI lookup');
  } catch (error) {
    throw new Error(`main CI fallback blocked before dispatch (${sha ?? 'unknown SHA'}): ${error.message}`, { cause: error });
  }
  log(`no active/successful CI after three reads; dispatching CI on main ${sha}`);
  // Never retry an ambiguous dispatch failure: it may already have been accepted.
  try { dispatch(); } catch (error) {
    throw new Error(`main CI dispatch outcome unknown (${sha}); inspect existing runs before retry: ${error.message}`, { cause: error });
  }
  return { action: 'dispatch', sha };
}

let merged = false;
const mainTip = () => api('git/ref/heads/main').object.sha;
const squash = (n, sha) => { gh('pr', 'merge', String(n), '--repo', REPO, '--squash', '--delete-branch', '--match-head-commit', sha); merged = true; };
const dropBranch = (name) => { try { gh('api', '-X', 'DELETE', `/repos/${REPO}/git/refs/heads/${name}`); } catch (e) { console.log(`branch delete: ${e.message}`); } };
// Batch eligibility = what decide() calls "merge", ignoring how far behind main the head is.
export const neutral = (pr) => ({ ...pr, behindBy: 0, mergeStateStatus: pr.mergeStateStatus === 'BEHIND' ? 'CLEAN' : pr.mergeStateStatus });

// A batch that went red is not retried as a group: members go serial (update-branch, wait, merge).
// Comment is unconditional on purpose: its time vs the latest `queue` label scopes the serial-only flag.
const FAILED_MARK = '<!-- land-queue:batch-failed -->';
function serialOnly(n, since) {
  return apiPages(`issues/${n}/comments?per_page=100`).some((c) => c.body?.includes(FAILED_MARK) && c.created_at >= since);
}

// Walk the batch's first-parent merge commits (newest first) back to the main commit it was cut from.
function readBatch(tip) {
  const members = [];
  let sha = tip;
  for (;;) {
    const c = api(`git/commits/${sha}`);
    const m = memberOf(c);
    // c is the batch's empty base commit (one parent: the main tip it was cut from) or a foreign commit.
    if (!m) return { members: members.reverse(), base: c.parents[0]?.sha ?? sha, root: sha };
    members.push(m);
    sha = c.parents[0].sha;
  }
}

function failBatch(name, members, why) {
  console.log(`batch ${name} red: ${why}`);
  for (const m of members) gh('pr', 'comment', String(m.n), '--repo', REPO, '--body', `land-queue: batch ${name} failed (${why}); this PR now lands on its own (update-branch, wait, merge).\n\n${FAILED_MARK}`);
  dropBranch(name);
}

// Tree equality is the proof that squashing the members in order produced exactly what the batch tested.
function landBatch(name, base, members) {
  const tree = (sha) => api(`git/commits/${sha}`).tree.sha;
  let expect = base;
  for (const m of members) {
    if (mainTip() !== expect) { console.log('main moved while landing; remaining members re-batch next run'); break; }
    // Thread counts were read when the batch was assessed; a reviewer may have opened one since. Re-read right
    // before each squash and stop (remaining members re-batch next run) unless it is still a known 0.
    if (!guardedSquash(m.n, m.sha, unresolvedThreads, readReview, squash)) { console.log('stopping batch'); break; }
    expect = api(`pulls/${m.n}`).merge_commit_sha;
    console.log(`batch landed #${m.n} -> ${expect}`);
    // GitHub offers no compare-and-swap on the base, so verify right after each merge: the landed tree must be
    // the tree the batch tested at this member. On a mismatch stop landing, fail loudly and leave the rest queued.
    if (tree(expect) !== m.tree) { console.error(`::error::#${m.n} landed tree ${tree(expect)} differs from tested batch tree ${m.tree}; halting, check main`); process.exitCode = 1; break; }
  }
  dropBranch(name);
}

// Returns true when a batch is in flight (or just landed/failed) and the serial loop must not run.
function stepBatch(name, tipSha, queue, required) {
  const { members, base } = readBatch(tipSha);
  const heads = new Map(queue.map((p) => [p.number, load(p.number)]));
  const current = new Map([...heads].map(([n, h]) => [n, {
    sha: h.sha, ready: TRUSTED_AUTHORS.has(h.authorAssociation) && decide(neutral(h), required).action === 'merge',
  }]));
  const stale = staleReason(members, base, mainTip(), current);
  if (stale) { console.log(`batch ${name} dropped: ${stale}`); dropBranch(name); return false; }
  const pr = { sha: tipSha, headRefName: name, rollup: rollupFor(tipSha) };
  const age = Date.now() - Date.parse(api(`git/commits/${tipSha}`).committer.date);
  const v = batchVerdict(checkStates(pr.rollup, required), age);
  console.log(`batch ${name} [${members.map((m) => '#' + m.n).join(' ')}] -> ${v}`);
  if (v === 'red') failBatch(name, members, 'a required check failed or timed out on the combined branch');
  else if (v === 'land') landBatch(name, base, members);
  else kickChecksIfMissing(undefined, pr, { members, base });
  return true;
}

// A head can become ready between the existing batch scan and serial scan after main moves.
// Reuse the second read only if no first-pass candidate was ready. Never overtake a serial-only
// candidate, retry a failed batch build, or carry a decision across heads. No polling or third scan.
export function lateBatchMember(waiting, n, pr, decision) {
  if (decision.action !== 'wait' || decision.reason !== 'batch-next' || !pr.sha || waiting.get(n) !== pr.sha) return null;
  return { n, pr, serial: false };
}

function startBatch(queue, required, waiting) {
  const cands = [];
  for (const p of queue) {
    const pr = load(p.number);
    const d = decide(neutral(pr), required);
    if (d.action === 'wait') {
      console.log('#' + p.number + ' not ready for batch: ' + (d.reason || pr.mergeStateStatus));
      if (!pr.queueBlock) waiting.set(p.number, pr.sha);
    }
    // Untrusted authors are serial-only: their branch is never executed by batch CI.
    if (d.action === 'reject') reject(p.number, pr.sha, d);
    else if (d.action === 'merge') cands.push({ n: p.number, pr, serial: !TRUSTED_AUTHORS.has(pr.authorAssociation) || serialOnly(p.number, p.labeledAt) });
  }
  for (const c of cands) c.serial = batchSerial(c.pr, c.serial); // adds the intentional-revert rule
  if (cands.length) waiting.clear();
  const batch = planBatch(cands);
  if (!batch.length || (batch.length === 1 && !isBehind(batch[0].pr))) return false; // up to date: serial merge, no extra CI
  return cutBatch(batch);
}

function cutBatch(batch) {
  const base = mainTip();
  const name = `${BATCH_PREFIX}${process.env.GITHUB_RUN_ID || Date.now()}`;
  // Cut from an empty child of main, not main itself: the merges API fast-forwards when a head descends
  // from the base, which would create no two-parent member commit (and so no recorded head/tree).
  const root = JSON.parse(gh('api', '-X', 'POST', `/repos/${REPO}/git/commits`, '-f', `message=${BATCH_BASE_MESSAGE}`, '-f', `tree=${api(`git/commits/${base}`).tree.sha}`, '-f', `parents[]=${base}`)).sha;
  gh('api', '-X', 'POST', `/repos/${REPO}/git/refs`, '-f', `ref=refs/heads/${name}`, '-f', `sha=${root}`);
  let tip = root;
  const included = [];
  for (const c of batch) {
    if (!queueClearance(c.n, c.pr.sha, 'queue')) {
      console.log('#' + c.n + ' omitted: queue intent or head changed before batch');
      continue;
    }
    try {
      const r = JSON.parse(gh('api', '-X', 'POST', `/repos/${REPO}/merges`, '-f', `base=${name}`, '-f', `head=${c.pr.sha}`, '-f', `commit_message=${memberMessage(c.n, c.pr.sha)}`) || 'null');
      if (r?.sha && r.sha !== tip) { tip = r.sha; included.push({ n: c.n, sha: c.pr.sha }); }
    } catch (e) {
      console.log(`#${c.n} left out of batch: ${e.message}`);
      if (/409|conflict/i.test(e.message)) note(c.n, c.pr.sha, 'batch-conflict', `conflicts with other queued PRs in batch ${name}; it stays queued and lands after them or on its own.`);
    }
  }
  if (tip === root) { dropBranch(name); return false; }
  console.log(`batch ${name} cut from ${base}: ${included.map((m) => '#' + m.n).join(' ')}`);
  kickChecksIfMissing(undefined, { sha: tip, headRefName: name }, { members: included, base });
  return true;
}

function processQueue() {
  const { required, strict } = requiredChecks();
  const listed = JSON.parse(gh('pr', 'list', '--repo', REPO, '--label', 'queue', '--state', 'open', '--base', 'main', '--json', 'number,isDraft,baseRefName,isCrossRepository'));
  const configuredWait = Number(process.env.LAND_QUEUE_ATTENTION_MINUTES);
  const maxWaitMinutes = Number.isInteger(configuredWait) && configuredWait >= 15 && configuredWait <= 360 ? configuredWait : 60;
  const queue = orderQueue(listed.map((p) => ({ ...p, labeledAt: labeledAt(p.number) })));
  console.log(`queue: ${queue.map((p) => '#' + p.number).join(' ') || '(empty)'}; batching ${strict ? 'off (strict up-to-date still required)' : 'on'}`);
  const open = api(`git/matching-refs/heads/${BATCH_PREFIX}`).filter((b) => {
    const { root, base } = readBatch(b.object.sha);
    const owned = isBatchBase(api(`git/commits/${root}`), api(`git/commits/${base}`).tree.sha);
    if (!owned) console.log(`${b.ref}: not a land-queue batch (no queue base commit); left untouched`);
    return owned;
  });
  const waiting = new Map();
  const late = [];
  if (strict) open.forEach((b) => dropBranch(b.ref.replace('refs/heads/', ''))); // ruleset flipped back: abandon batches
  else {
    for (const b of open.slice(1)) dropBranch(b.ref.replace('refs/heads/', '')); // one batch at a time
    if (open.length ? stepBatch(open[0].ref.replace('refs/heads/', ''), open[0].object.sha, queue, required) : false) return;
    if (startBatch(queue, required, waiting)) return;
  }
  for (const { number: n, labeledAt } of queue) {
    const pr = load(n);
    if (pr.queueBlock) { console.log('#' + n + ' waiting: ' + pr.queueBlock); continue; }
    const d = serialDecision(pr, required, !strict && !batchSerial(pr, serialOnly(n, labeledAt)));
    console.log(`#${n} ${pr.mergeStateStatus} -> ${d.action}${d.reason ? ' (' + d.reason + ')' : ''}`);
    if (d.action === 'update') {
      if (!queueClearance(n, pr.sha, 'queue')) continue;
      try {
        gh('api', '-X', 'PUT', `/repos/${REPO}/pulls/${n}/update-branch`, '-f', `expected_head_sha=${pr.sha}`);
      } catch (e) {
        // GITHUB_TOKEN cannot write .github/workflows; without LAND_QUEUE_TOKEN the merge from main is refused.
        if (!/workflows` permission|workflows permission/.test(String(e.message))) throw e;
        note(n, pr.sha, 'needs-manual-update', 'main changed workflow files, which the queue token may not merge. Merge main into this branch yourself (`gh pr update-branch`); the queue keeps the label and continues once it is up to date. (Set secret LAND_QUEUE_TOKEN to let the queue do this.)');
        continue; // keep the label; try the next queued PR
      }
      return;
    }
    if (d.action === 'reject') { reject(n, pr.sha, d); continue; }
    if (d.action === 'rerun') {
      // Record intent before the request. A lost response must never cause a
      // second POST. Read the native attempt again before deciding the outcome.
      const key = (id) => `${pr.sha}:${id}`;
      const needsReview = [];
      let headMoved = false;
      for (const id of d.runs) {
        const endpoint = `actions/runs/${id}`;
        const result = retryStartup(pr.sha, {
          readRun: () => api(endpoint),
          hasIntent: () => seen(n, marker(d.reason, key(id))),
          recordIntent: () => note(n, key(id), d.reason, `${d.text} (run ${id})`),
          matchesCurrentHead: () => queueClearance(n, pr.sha, 'queue'),
          request: () => gh('api', '-X', 'POST', `/repos/${REPO}/${endpoint}/rerun-failed-jobs`),
        });
        if (result === 'head-moved') { headMoved = true; break; }
        if (result === 'ineligible') needsReview.push(id);
        if (result === 'unconfirmed') {
          note(n, key(id), 'rerun-unconfirmed', `retry result could not be confirmed. Inspect https://github.com/${REPO}/actions/runs/${id} before taking any further action.`);
        }
      }
      if (needsReview.length && !headMoved) {
        reject(n, pr.sha, { reason: 'checks', text: `inspect ${needsReview.map((id) => `https://github.com/${REPO}/actions/runs/${id}`).join(', ')}. An automatic retry is not available for this head. Confirm the existing run, resolve the failure, then re-add \`queue\`.` });
      }
      continue;
    }
    // One serial merge per run: main moved, so every other head's behindBy is stale (strict used to refuse them).
    // load()'s thread count may be stale; guardedSquash re-reads it and skips this PR unless it is still 0.
    if (d.action === 'merge') { if (guardedSquash(n, pr.sha, unresolvedThreads, readReview, squash)) return; continue; }
    const member = lateBatchMember(waiting, n, pr, d);
    if (member) { late.push(member); continue; }
    if (d.reason === 'review-pending') note(n, pr.sha, d.reason, d.text); // once per head SHA
    const notice = waitingNotice(pr, required, d, labeledAt, Date.now(), maxWaitMinutes);
    if (notice) note(n, pr.sha, notice.reason, notice.text);
    kickChecksIfMissing(n, pr);
    continue; // wait: don't block the PRs behind it (no head-of-line blocking)
  }
  if (!strict && late.length) cutBatch(planBatch(late));
}

async function main() {
  try { processQueue(); } finally { if (merged) await ciForMainTip(); } // even if a later PR throws
}

if (import.meta.url === `file://${process.argv[1]}`) await main();
