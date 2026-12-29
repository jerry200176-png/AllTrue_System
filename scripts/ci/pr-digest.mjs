#!/usr/bin/env node
// pr-digest: one compact line per open PR (token saver for agents; replaces dumping check-run / PR JSON).
// Read-only: only GET requests to the GitHub REST API. Never prints the token.
//
// Usage:
//   node scripts/ci/pr-digest.mjs [--repo owner/name] [--pr N] [--json] [--max-lines N] [--triage]
//   --triage groups open PRs once per number by next action. Two reads per PR, no comments, patches or compare.
//   Token: GH_TOKEN or GITHUB_TOKEN. Repo: --repo or GITHUB_REPOSITORY.
//
// Line: #N sha8 [draft] ms:<mergeable_state> req:ok/total [fail:a,b] [pend:c] [miss:d] [adv:x] fh:<review> by:<opener> [reviewer:<vendor>] [mk:<markers>]
//       thr:<n|?> behind:<n> [wait:<reason>] L:<labels>
//   - req counts REQUIRED checks only (the ruleset list from land-queue's requiredChecks(); newest run per name wins;
//     success/neutral/skipped = ok; failure/cancelled/timed_out/... = fail; absent from the head = miss).
//   - fh: published GitHub Actions review/final-head state for this head. mk: owner markers naming this head (diagnostic only).
//   - by: GitHub-recorded opening connector or ?. reviewer: independent vendor for a verified opener awaiting review.
//   - thr: unresolved review threads. REST cannot read resolution state, so this is `?` (unknown), never a guess.
//   - wait:hold wins over queue membership. Otherwise unqueued autoland shows checks, review, threads, conflict or ?.
// Exit: non-zero on API/auth/usage errors other than the optional opener lookup, which displays ? when unavailable.
//
// Reused (not re-implemented): requiredChecks / checkStates (.github/scripts/land-queue.mjs),
// REVIEW_CHECK / reviewMarker (.github/scripts/review-gate.mjs).
// Limit: required checks are matched by name only (land-queue additionally pins the reporting app).
// land-queue / review-gate read REPO once at import time (only their `gh` helpers use it), so set it from --repo first.
const repoArg = process.argv.indexOf('--repo');
if (repoArg > 0 && process.argv[repoArg + 1]) process.env.REPO = process.argv[repoArg + 1];
const { ACTIONS_APP_ID, checkStates, unresolvedCount, requiredChecks, decide, neutral, queueHold } = await import('../../.github/scripts/land-queue.mjs');
const { REVIEW_CHECK, reviewMarker } = await import('../../.github/scripts/review-gate.mjs');

const WATCH_LABELS = ['queue', 'autoland', 'do-not-touch', 'needs-founder', 'hold', 'status:blocked'];
const SHA40 = /^[0-9a-f]{40}$/;
const REVIEW_ROUTE = new Map([
  // Route to a connector that can actually attest. A technical review alone cannot unlock a pending head.
  ['chatgpt-codex-connector', { opener: 'codex', reviewer: 'meta-muse-ai' }],
  ['meta-muse-ai', { opener: 'meta-muse-ai', reviewer: 'codex' }],
  ['claude', { opener: 'claude', reviewer: 'codex' }],
]);

// REST check runs + commit statuses -> the rollup node shape checkStates() reads.
export function toRollup(checkRuns, statuses) {
  return [
    ...(checkRuns || []).map((r) => ({ name: r.name, conclusion: String(r.conclusion || '').toUpperCase() || null,
      status: typeof r.status === 'string' ? r.status.toUpperCase() : null, startedAt: r.started_at || r.created_at })),
    ...(statuses || []).map((s) => ({ context: s.context, state: String(s.state || '').toUpperCase(), createdAt: s.created_at })),
  ];
}

// Marker kinds the owner left for exactly this head: ['review', 'gate:qa-lead', 'gate:x(fail)'].
export function markersOn(comments, head, owner) {
  if (!Array.isArray(comments) || !owner || !SHA40.test(head || '')) return [];
  const lower = owner.toLowerCase();
  const out = new Set();
  for (const c of comments) {
    if (c?.user?.login?.toLowerCase() !== lower) continue;
    const body = c.body || '';
    if (body.includes(reviewMarker(head))) out.add('review');
    for (const m of body.matchAll(/<!-- gate:([a-z-]+):v1 sha=([0-9a-f]{40}) verdict=(pass|fail) -->/g)) {
      if (m[2] === head) out.add(`gate:${m[1]}${m[3] === 'fail' ? '(fail)' : ''}`);
    }
  }
  return [...out].sort();
}

// Untrusted text (check/job names, labels, API strings) must not inject lines or terminal escapes into an agent's context.
export const clean = (v, max = 60) => {
  const t = String(v ?? '').replace(/[\x00-\x1f\x7f-\x9f\u2028\u2029]/g, '?');
  return t.length > max ? `${t.slice(0, max - 1)}~` : t;
};
export const ADVISORY = 'advisory digest: land-queue and review/final-head decide; thr:? = thread state not readable via REST; required checks matched by name only';

function publishedReview(checkRuns, head) {
  // The publisher creates a new check run per verdict. The ID orders runs even when timestamps tie.
  const latest = (checkRuns || [])
    .filter((run) => run.name === REVIEW_CHECK && run.head_sha === head && run.app?.id === ACTIONS_APP_ID)
    .sort((a, b) => b.id - a.id)[0];
  if (!latest) return 'none';
  if (latest.status !== 'completed') return 'pending';
  return latest.conclusion === 'success' ? 'pass' : 'fail';
}

// Why an `autoland` PR is not in the queue yet, from land-queue's own decide() (no second rule set). BEHIND is the
// queue's job (neutral()). REST cannot read thread resolution: with threads unknown we assume 0, so a PR that is
// otherwise mergeable is `wait:?` (threads or a gate decide() cannot see), never a guessed green.
export function autolandWait(labels, p) {
  if (queueHold(labels)) return 'wait:hold';
  if (!labels.includes('autoland') || labels.includes('queue')) return null;
  const known = Number.isInteger(p.threads);
  const d = decide(neutral({ ...p, unresolvedThreads: known ? p.threads : 0 }), p.required);
  if (d.reason === 'threads') return 'wait:threads';
  if (d.reason === 'conflict') return 'wait:conflict';
  if (d.reason === 'checks' || d.reason === 'rerun-once') return 'wait:checks';
  if (d.reason === 'review-pending') return 'wait:review';
  if (d.action === 'merge') return 'wait:?';
  return p.pending || p.missing ? 'wait:checks' : 'wait:?';
}

// Pure: API payloads in, one digest row out.
// in: {pr (pulls/N), checkRuns, statuses, comments (null = unreadable), behindBy (null = unknown), threads (GraphQL-shaped conn or null),
//      required: [names], owner, authorApp (GitHub's issues/N performed_via_github_app slug)}
export function summarizePr(i) {
  const head = i.pr.head?.sha || '';
  const rollup = toRollup(i.checkRuns, i.statuses);
  const present = new Set(rollup.map((c) => c.name || c.context));
  const req = i.required || [];
  const st = checkStates(rollup, req);
  const bad = (s) => req.filter((n) => present.has(n) && st[n] === s);
  const fail = bad('fail');
  const pending = bad('pending');
  const missing = req.filter((n) => !present.has(n));
  const okCount = req.filter((n) => present.has(n) && st[n] === 'pass').length;
  const others = [...present].filter((n) => !req.includes(n) && n !== REVIEW_CHECK);
  const ast = checkStates(rollup, others);
  const advisoryFail = others.filter((n) => ast[n] === 'fail');
  const finalHead = publishedReview(i.checkRuns, head);
  const review = { ok: finalHead === 'pass' };
  const route = REVIEW_ROUTE.get(i.authorApp);
  const labels = (i.pr.labels || []).map((l) => String(l.name).toLowerCase()).filter((n) => WATCH_LABELS.includes(n));
  const cl = (a) => a.map((x) => clean(x));
  const allLabels = (i.pr.labels || []).map((l) => l.name);
  const threads = unresolvedCount(i.threads); // null = unknown
  const wait = autolandWait(allLabels, { mergeStateStatus: String(i.pr.mergeable_state || '').toUpperCase(), behindBy: 0,
    rollup, review, sha: head, threads, required: req, pending: pending.length > 0, missing: missing.length > 0 });
  return {
    n: i.pr.number, sha: head.slice(0, 8), draft: !!i.pr.draft, labels,
    mergeable: clean(i.pr.mergeable_state || 'unknown', 20),
    req: { ok: okCount, total: req.length, fail: cl(fail), pending: cl(pending), missing: cl(missing) },
    advisoryFail: cl(advisoryFail), finalHead,
    review: finalHead === 'none' ? '?' : finalHead,
    opener: route?.opener ?? '?', reviewer: review.ok ? null : route?.reviewer ?? null,
    markers: markersOn(i.comments, head, i.owner),
    threads, wait,
    behind: Number.isInteger(i.behindBy) ? i.behindBy : null,
  };
}

const list = (a, max = 6) => (a.length > max ? `${a.slice(0, max).join(',')},+${a.length - max}` : a.join(','));

export function formatRow(r, verbose = false) {
  if (r.error) return `#${r.n} ERROR ${clean(r.error, 160)}`;
  const p = [`#${r.n}`, r.sha];
  if (r.draft) p.push('draft');
  p.push(`ms:${r.mergeable}`, `req:${r.req.ok}/${r.req.total}`);
  if (r.req.fail.length) p.push(`fail:${list(r.req.fail)}`);
  if (r.req.pending.length) p.push(`pend:${list(r.req.pending)}`);
  if (r.req.missing.length) p.push(`miss:${list(r.req.missing)}`);
  if (r.advisoryFail.length) p.push(`adv:${list(r.advisoryFail, 3)}`);
  p.push(`fh:${r.finalHead}`, `by:${r.opener}`);
  if (r.reviewer) p.push(`reviewer:${r.reviewer}`);
  if (r.markers.length) p.push(`mk:${r.markers.join(',')}`);
  p.push(`thr:${r.threads ?? '?'}`, `behind:${r.behind ?? '?'}`);
  if (r.wait) p.push(r.wait);
  if (r.labels.length) p.push(`L:${r.labels.join(',')}`);
  let line = p.join(' ');
  if (verbose) {
    const jobs = [...r.req.fail, ...r.advisoryFail];
    line += `\n  failing jobs: ${jobs.length ? jobs.join('; ') : 'none'}`;
  }
  return line;
}

export const redact = (s, token) => (token ? String(s).split(token).join('***') : String(s));

export function parseArgs(argv) {
  const o = { json: false, pr: null, repo: null, maxLines: Infinity };
  for (let k = 0; k < argv.length; k++) {
    const a = argv[k];
    const val = () => { const v = argv[++k]; if (v === undefined) throw new Error(`${a} needs a value`); return v; };
    if (a === '--json') o.json = true;
    else if (a === '--triage') o.triage = true;
    else if (a === '--pr') { o.pr = Number(val()); if (!Number.isInteger(o.pr) || o.pr < 1) throw new Error('--pr needs a PR number'); }
    else if (a === '--repo') o.repo = val();
    else if (a === '--max-lines') { o.maxLines = Number(val()); if (!Number.isInteger(o.maxLines) || o.maxLines < 1) throw new Error('--max-lines needs a positive integer'); }
    else throw new Error(`unknown argument ${a}`);
  }
  return o;
}

// GET-only REST client with Link-header pagination. Throws on any non-2xx (fail closed).
export function makeClient(repo, token, fetchImpl = globalThis.fetch, maxPages = 50) {
  const base = 'https://api.github.com';
  const get = async (path) => {
    let url = `${base}/repos/${repo}/${path}`;
    const pages = [];
    for (let guard = 0; url && guard < maxPages; guard++) {
      const res = await fetchImpl(url, { method: 'GET', headers: { Authorization: `Bearer ${token}`,
        Accept: 'application/vnd.github+json', 'X-GitHub-Api-Version': '2022-11-28', 'User-Agent': 'pr-digest' } });
      if (!res.ok) throw new Error(`GET ${path} -> HTTP ${res.status}`);
      pages.push(await res.json());
      url = /<([^>]+)>;\s*rel="next"/.exec(res.headers?.get?.('link') || '')?.[1] || null;
      // The Bearer token must only ever go to the API host.
      if (url && new URL(url).origin !== base) throw new Error(`GET ${path}: refusing to follow next link to another origin`);
    }
    if (url) throw new Error(`GET ${path}: more than ${maxPages} pages, result truncated`);
    return pages;
  };
  return {
    one: async (path) => (await get(path))[0],
    all: async (path, key) => {
      const pages = await get(path);
      const items = pages.flatMap((p) => (key ? p[key] : p) || []);
      // total_count (check-runs, combined status) proves the read is complete; a short read never renders as ok.
      const total = key ? pages[0]?.total_count : undefined;
      if (Number.isInteger(total) && items.length < total) throw new Error(`GET ${path}: read ${items.length} of ${total} ${key}, result truncated`);
      return items;
    },
  };
}

// A single owner/action for each PR. This is a snapshot for dispatch, never merge evidence.
export function nextAction(r) {
  if (r.error) return 'unreadable';
  if (r.draft || r.wait === 'wait:hold') return 'hold';
  if (r.req.fail.length || r.mergeable === 'dirty' || r.threads > 0) return 'fix';
  if (r.req.pending.length || r.req.missing.length) return 'checks';
  if (r.finalHead !== 'pass') return 'review/' + (r.reviewer || 'unassigned');
  return r.labels.includes('queue') ? 'in-queue' : 'verify';
}

async function triageOne(api, pr, ctx) {
  const full = pr.head ? pr : await api.one('pulls/' + pr.number);
  if (!SHA40.test(full.head?.sha || '') || full.number !== pr.number) throw new Error('missing head');
  const head = full.head.sha;
  const [runs, issue] = await Promise.all([
    api.all('commits/' + head + '/check-runs?per_page=100', 'check_runs'),
    api.one('issues/' + pr.number),
  ]);
  if (issue?.number !== pr.number || issue.state !== 'open' || !Array.isArray(issue.labels)) throw new Error('PR changed or unreadable');
  // Ignore foreign/mismatched runs. No inferred success from text, names of statuses or comments.
  const checks = runs.filter((r) => r.head_sha === head && r.app?.id === ACTIONS_APP_ID);
  return summarizePr({ pr: { ...full, labels: issue.labels }, checkRuns: checks,
    required: ctx.required, owner: ctx.owner, authorApp: issue.performed_via_github_app?.slug });
}

export function triageGroups(rows) {
  const grouped = new Map();
  for (const r of rows) {
    const action = nextAction(r);
    if (!grouped.has(action)) grouped.set(action, []);
    grouped.get(action).push(r.n);
  }
  return [...grouped.entries()].sort(([a], [b]) => a.localeCompare(b))
    .map(([action, ids]) => action + ' (' + ids.length + ') ' + ids.sort((a, b) => a - b).join(','));
}

async function digestOne(api, pr, ctx) {
  const n = pr.number;
  const full = await api.one(`pulls/${n}`);
  const head = full.head.sha;
  const [checkRuns, statuses, comments, cmp, issue] = await Promise.all([
    api.all(`commits/${head}/check-runs?per_page=100`, 'check_runs'),
    api.all(`commits/${head}/status?per_page=100`, 'statuses'),
    api.all(`issues/${n}/comments?per_page=100`),
    api.one(`compare/${encodeURIComponent(full.base?.ref || 'main')}...${head}?per_page=1`),
    api.one(`issues/${n}`).catch(() => null),
  ]);
  return summarizePr({ pr: full, checkRuns, statuses, comments,
    behindBy: cmp?.behind_by, threads: null, required: ctx.required, owner: ctx.owner,
    authorApp: issue?.performed_via_github_app?.slug });
}

// deps: {api, requiredChecks} injectable for tests. Returns {code, stdout, stderr}; never throws.
export async function run(argv, env = process.env, deps = {}) {
  const token = env.GH_TOKEN || env.GITHUB_TOKEN || '';
  const out = [];
  const err = [];
  try {
    const o = parseArgs(argv);
    const repo = o.repo || env.GITHUB_REPOSITORY;
    if (!/^[\w.-]+\/[\w.-]+$/.test(repo || '')) throw new Error('repo unknown: pass --repo owner/name or set GITHUB_REPOSITORY');
    if (!token && !deps.api) throw new Error('no token: set GH_TOKEN or GITHUB_TOKEN');
    const api = deps.api || makeClient(repo, token);
    process.env.GH_TOKEN = token; // requiredChecks() shells out to `gh api` (GET) which reads GH_TOKEN
    const required = (deps.requiredChecks || requiredChecks)().required;
    if (!Array.isArray(required) || !required.length) throw new Error('no required checks found');
    const ctx = { required, owner: repo.split('/')[0] };
    const prs = o.pr ? [{ number: o.pr }] : await api.all('pulls?state=open&base=main&per_page=100');
    const rows = [];
    const digest = o.triage ? triageOne : digestOne;
    const seen = new Set();
    let failed = false;
    for (const pr of prs) {
      if (seen.has(pr.number)) continue;
      seen.add(pr.number);
      try { rows.push(await digest(api, pr, ctx)); } catch (e) { failed = true; rows.push({ n: pr.number, error: String(e.message).split('\n')[0] }); }
    }
    if (o.triage && o.json) out.push(JSON.stringify({ advisory: ADVISORY,
      rows: rows.map((r) => ({ n: r.n, sha: r.sha, by: r.opener, action: nextAction(r) })) }));
    else if (o.triage) out.push(...triageGroups(rows), ADVISORY);
    else if (o.json) out.push(JSON.stringify({ advisory: ADVISORY, rows }));
    else {
      const shown = rows.slice(0, o.maxLines);
      for (const r of shown) out.push(formatRow(r, o.pr !== null));
      if (rows.length > shown.length) out.push(`... ${rows.length - shown.length} more (raise --max-lines)`);
      if (!rows.length) out.push('no open PRs to main');
      out.push(ADVISORY);
    }
    return { code: failed ? 1 : 0, stdout: redact(out.join('\n'), token), stderr: '' };
  } catch (e) {
    err.push(`pr-digest: ${clean(e.message, 300)}`);
    return { code: 1, stdout: redact(out.join('\n'), token), stderr: redact(err.join('\n'), token) };
  }
}

if (import.meta.url === `file://${process.argv[1]}`) {
  const r = await run(process.argv.slice(2));
  if (r.stdout) console.log(r.stdout);
  if (r.stderr) console.error(r.stderr);
  process.exitCode = r.code;
}
