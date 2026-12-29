// review-gate: "LGTM on the final head". One rule shared by the land queue and the
// `review/final-head` check run (which GitHub native auto-merge waits on once the ruleset requires it).
// A PR head is reviewed only when, for that exact 40-hex SHA:
//   1. the Codex summary comment (author chatgpt-codex-connector[bot]) carries
//      `<!-- codex-review-state:v1 {...} -->` with code_review.commit_sha == head,
//      status == "completed" and has_unresolved_findings === false; or
//   2. fallback (Codex rate-limited / never ran): a PR comment by the repository owner account, posted through
//      another vendor's connector app (REVIEWER_APPS), containing
//      `<!-- independent-review:v1 sha=<head> verdict=pass -->`. The owner account is shared with agents, so the
//      login proves nothing; the app GitHub recorded on the comment is what shows a different vendor wrote it.
// R3/T3 (declared, or path-derived minimum; unknown/duplicate/odd declaration fails closed) additionally needs an owner `gate:security-data-reviewer:v1 sha=<head> verdict=pass`
// marker or the independent-review marker above; any owner `gate:<role>:v1 sha=<head> verdict=fail` marker vetoes every lane.
// Codex findings or an incomplete review on the head veto the fallback. Anything unknown or unparsable never passes.
// Runs from the default branch only; never checks out or executes PR code.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

export const REVIEW_CHECK = 'review/final-head';
export const CODEX_LOGIN = 'chatgpt-codex-connector[bot]';
// A pass marker counts only when GitHub itself recorded that the comment was posted through another vendor's
// connector app (`performed_via_github_app.slug`, set by GitHub, not by the author). A marker typed with the shared
// owner token (gh CLI: no app) cannot pass. Claude has a separate, exact-head path below.
// Fail markers keep counting from any owner comment (blocking is always safe).
const CODEX_APP = 'chatgpt-codex-connector';
export const REVIEWER_APPS = [CODEX_APP, 'meta-muse-ai'];
// The owner token can edit any owner comment and the app field survives the edit, so an edited comment is never pass
// evidence: created_at must be a readable time and equal updated_at (a reviewer posts a new comment per verdict).
// Timestamps have one-second resolution, so `unedited` must also be true: readReview sets it from GitHub's own edit
// record (GraphQL lastEditedAt / includesCreatedEdit); missing or unreadable means edited.
// authorApp: the connector the PR itself was opened through (null for the gh CLI); that vendor cannot pass its own PR.
const viaReviewer = (c, authorApp = null) => {
  const slug = c?.performed_via_github_app?.slug;
  return REVIEWER_APPS.includes(slug) && slug !== authorApp && c.unedited === true && Number.isFinite(isoMs(c.created_at)) && c.created_at === c.updated_at;
};
const SHA40 = /^[0-9a-f]{40}$/;
const STATE = /<!-- codex-review-state:v1 ([\s\S]*?) -->/g;
export const reviewMarker = (sha) => `<!-- independent-review:v1 sha=${sha} verdict=pass -->`;

const NAMED = { quot: '"', amp: '&', lt: '<', gt: '>', apos: "'" };
export const decodeEntities = (s) => s.replace(/&(?:#(\d+)|#x([0-9a-f]+)|(quot|amp|lt|gt|apos));/gi,
  (_, d, h, n) => (n ? NAMED[n.toLowerCase()] : String.fromCodePoint(parseInt(d ?? h, d ? 10 : 16))));

const failOf = (sha) => new RegExp(`<!-- (?:gate:[a-z-]+|independent-review):v1 sha=${sha} verdict=fail -->`);
// Gerrit copyCondition changekind:TRIVIAL_REBASE. mine = owner comment bodies, oldest first. Newest pass marker
// (per `pass(body, sha)`) on an earlier head whose samePatch(old) holds, or null. Any fail marker on that sha, or any
// later owner FAIL, vetoes the candidate; a throwing samePatch means no carry. pass also gets the index into mine.
function carried(mine, head, pass, samePatch) {
  const seen = new Set();
  for (let i = mine.length - 1; i >= 0; i--) {
    for (const m of mine[i].matchAll(/sha=([0-9a-f]{40}) verdict=pass -->/g)) {
      const old = m[1];
      if (old === head || seen.has(old) || !pass(mine[i], old, i)) continue;
      seen.add(old);
      if (mine.some((b) => failOf(old).test(b)) || mine.slice(i + 1).some((b) => b.includes('verdict=fail'))) continue;
      try { if (samePatch(old)) return old; } catch { /* fail closed */ }
    }
  }
  return null;
}

// Strict UTC ISO timestamp -> ms, or NaN (anything else is unreadable and fails closed at the caller).
const isoMs = (stamp) => {
  const at = typeof stamp === 'string' ? Date.parse(stamp) : NaN;
  return typeof stamp === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?Z$/.test(stamp)
    && Number.isFinite(at) && new Date(at).toISOString().slice(0, 19) === stamp.slice(0, 19) ? at : NaN;
};

export const gateMarker = (role, sha, verdict = 'pass') => `<!-- gate:${role}:v1 sha=${sha} verdict=${verdict} -->`;
// comments: issue comments [{user:{login}, body, created_at, updated_at}] or null when unreadable.
// Returns {ok: true, via} or {ok: false, why}.
// scope: 'lower' only when scripts/governance/pr_requires_security.py cleared the PR; anything else is treated as R3.
// samePatch(oldSha, notRun) => true only when the PR's own diff at oldSha is byte-identical to head's and every SHA in
// notRun (Codex could-not-run states, see codexGate) is oldSha or its ancestor (I/O layer; fails closed).
// A carried verdict also names the reviewed SHA in full: {ok: true, via: '<kind>-carried:<sha7>', from: <sha40>}.
export function reviewGate(comments, head, owner, scope, samePatch = () => false, authorApp = null, lane = null) {
  const g = codexGate(comments, head, owner, samePatch, authorApp, scope, lane);
  if (!Array.isArray(comments) || !owner || !SHA40.test(head || '')) return g;
  const lower = owner.toLowerCase();
  const own = comments.filter((c) => c?.user?.login?.toLowerCase() === lower);
  const mine = own.map((c) => c.body || '');
  const r3Pass = (b, sha, i) => viaReviewer(own[i], authorApp) && (b.includes(gateMarker('security-data-reviewer', sha)) || b.includes(reviewMarker(sha)));
  if (mine.some((b) => failOf(head).test(b))) return { ok: false, why: `gate verdict=fail on ${head.slice(0, 7)}` };
  if (!g.ok || scope === 'lower' || g.via === 'claude-independent') return g;
  if (mine.some((b, i) => r3Pass(b, head, i))) return g;
  const old = carried(mine, head, r3Pass, samePatch);
  if (old) return { ok: true, via: `r3-carried:${old.slice(0, 7)}`, from: old };
  return { ok: false, why: `R3 needs a security-data-reviewer marker on ${head.slice(0, 7)}` };
}

function codexGate(comments, head, owner, samePatch, authorApp, scope, lane) {
  if (!SHA40.test(head || '')) return { ok: false, why: 'PR head SHA unknown' };
  if (!Array.isArray(comments) || !owner) return { ok: false, why: 'PR comments unreadable' };
  const short = head.slice(0, 7);
  const records = [];
  for (const c of comments) {
    if (c?.user?.login !== CODEX_LOGIN) continue;
    const body = c.body || '';
    if (!body.includes('<!-- codex-review-state:v1')) continue;
    const matches = [...body.matchAll(STATE)];
    if (matches.length !== 1 || body.split('<!-- codex-review-state:v1').length !== 2) return { ok: false, why: 'Codex review state unreadable' };
    let cr;
    try { cr = JSON.parse(decodeEntities(matches[0][1]))?.code_review; } catch { cr = undefined; }
    if (!cr || typeof cr !== 'object' || Array.isArray(cr)
        || typeof cr.commit_sha !== 'string' || !SHA40.test(cr.commit_sha)) {
      return { ok: false, why: 'Codex review state unreadable' };
    }
    const at = isoMs(c.updated_at || c.created_at);
    if (Number.isNaN(at)) return { ok: false, why: 'Codex review timestamp unreadable' };
    records.push({ cr, at });
  }
  // A late review of another head cannot erase current-head evidence. Validate
  // every record first; malformed or ambiguous evidence never opens the fallback.
  records.sort((a, b) => b.at - a.at || a.cr.commit_sha.localeCompare(b.cr.commit_sha));
  const current = records.filter((r) => r.cr.commit_sha === head);
  const latest = current[0];
  if (latest && current.some((r) => r.at === latest.at && (r.cr.status !== latest.cr.status
      || r.cr.has_unresolved_findings !== latest.cr.has_unresolved_findings))) {
    return { ok: false, why: 'Codex current-head review state ambiguous' };
  }
  const cr = latest?.cr || records[0]?.cr;
  // `failed` = Codex could not run on this head (e.g. usage limit). Its findings flag is carried over from an
  // earlier head, not a result, so it neither passes nor vetoes; open review threads are gated separately.
  const onHead = cr?.commit_sha === head && cr.status !== 'failed';
  const ownPr = authorApp === CODEX_APP; // opened through the Codex connector: Codex findings still veto, but its pass is self-review
  if (!ownPr && onHead && cr.status === 'completed' && cr.has_unresolved_findings === false) return { ok: true, via: 'codex' };
  if (onHead && (cr.has_unresolved_findings === true || (cr.status === 'completed' && cr.has_unresolved_findings !== false))) return { ok: false, why: `Codex reported unresolved findings on ${short}` };
  // A fallback is for absent/limited review capacity, not an override of an active
  // review. Otherwise the same head could merge before its pending findings arrive.
  const cleanOnHead = onHead && cr.status === 'completed' && cr.has_unresolved_findings === false; // only reachable when ownPr
  if (onHead && !cleanOnHead) return { ok: false, why: `Codex review ${cr.status ?? 'unknown'} on ${short}` };
  // Anything but an exact `false` findings flag on ANY record vetoes (null, missing or non-boolean fail closed), including the head's own `failed` sticky state (a usage-limited Codex rewrites its one
  // comment for the head but keeps the old findings flag).
  const vetoes = records.filter((r) => r.cr.has_unresolved_findings !== false || (r.cr.commit_sha !== head
    && !['completed', 'failed'].includes(r.cr.status)));
  const codexVeto = vetoes.length > 0;
  // TRIVIAL_REBASE: a clean completed Codex state on an earlier head carries when only main was merged in since,
  // unless any Codex record vetoes (this also covers tied or ambiguous records: one of them has a non-false flag).
  // Codex keeps one sticky comment, so findings on an intermediate head can already be overwritten; samePatch
  // (trivialRebase) also vetoes on any Codex PR review of a commit added after the old head.
  const stale = cr && !codexVeto && cr.commit_sha !== head && cr.status === 'completed' && cr.has_unresolved_findings === false;
  // A reviewer FAIL must not be cleared by an update-branch: any owner fail marker (old head, an in-between head or
  // later) blocks the Codex carry, same as carried() does for markers.
  const failed = comments.some((c) => c?.user?.login?.toLowerCase() === owner.toLowerCase() && (c.body || '').includes('verdict=fail'));
  try { if (!ownPr && stale && !failed && samePatch(cr.commit_sha)) return { ok: true, via: `codex-carried:${cr.commit_sha.slice(0, 7)}`, from: cr.commit_sha }; } catch { /* fail closed */ }
  const lower = owner.toLowerCase();
  const own = comments.filter((c) => c?.user?.login?.toLowerCase() === lower);
  const mine = own.map((c) => c.body || '');
  if (mine.some((b, i) => viaReviewer(own[i], authorApp) && b.includes(reviewMarker(head)))) return { ok: true, via: 'independent-review' };
  // No implicit approval, carry, or quota exception for the Claude lane.
  if (ownPr && lane && owner === 'jerry200176-png' && !codexVeto
      && records.every((r) => r.cr.status === 'completed' && r.cr.has_unresolved_findings === false)
      && !mine.some((b) => failOf(head).test(b))
      && claudeReview(lane.n, head, scope, lane.issue, comments, lane.nodes, lane.load)) {
    return { ok: true, via: 'claude-independent' };
  }
  // A marker carry takes the old head's whole verdict: any Codex record on another SHA with findings, an unfinished
  // review or an unreadable verdict vetoes it (the marker alone never overrides Codex findings).
  // One exception (#5210): a usage-limited Codex writes {status:'failed', has_unresolved_findings:true} without
  // reviewing anything. On the reviewed head that state never vetoed the marker; it must not start to after an
  // automatic merge of main. So when EVERY vetoing record is that literal could-not-run state on a SHA other than the
  // head, the carry is still tried, but only for a marker comment created after all of them (the reviewer had them in
  // view; an unreadable time fails closed), and samePatch must also prove each of those SHAs is the reviewed SHA or
  // its ancestor with no Codex PR review on the reviewed SHA. A could-not-run state on the head keeps vetoing: its
  // flag is copied from the previous state, which may be real findings on the reviewed SHA.
  const notRun = vetoes.every((r) => r.cr.status === 'failed' && r.cr.has_unresolved_findings === true && r.cr.commit_sha !== head);
  const seenAll = (i) => vetoes.every((r) => isoMs(own[i].created_at) > r.at); // NaN compares false
  const isMarker = (b, sha, i) => viaReviewer(own[i], authorApp) && b.includes(reviewMarker(sha));
  const old = !codexVeto ? carried(mine, head, isMarker, samePatch)
    : notRun ? carried(mine, head, (b, sha, i) => isMarker(b, sha, i) && seenAll(i), (sha) => samePatch(sha, [...new Set(vetoes.map((r) => r.cr.commit_sha))]))
      : null;
  if (old) return { ok: true, via: `independent-review-carried:${old.slice(0, 7)}`, from: old };
  if (!cr) return { ok: false, why: `no Codex review on ${short} yet` };
  // `failed` on the head itself leaves onHead false (so it never passes), but it is not "a different commit":
  // compare full SHAs (prefix-safe for a short one) so the message never calls two identical SHAs different.
  const crSha = String(cr.commit_sha || '');
  const sameCommit = crSha.length >= 7 && (head.startsWith(crSha) || crSha.startsWith(head));
  return { ok: false, why: onHead || sameCommit ? `Codex review ${cr.status ?? 'unknown'} on ${short}` : `Codex last reviewed ${crSha.slice(0, 7)}, not head ${short}` };
}

const REPO = process.env.REPO || process.env.GITHUB_REPOSITORY;
const gh = (...args) => execFileSync('gh', args, { encoding: 'utf8', maxBuffer: 64 << 20 });
// GitHub 404s `/repos/o/r/` (trailing slash), so the repo itself is `/repos/o/r`.
const api = (path, ...extra) => JSON.parse(gh('api', path ? `/repos/${REPO}/${path}` : `/repos/${REPO}`, ...extra) || 'null');

// Declared tier (body) and path-derived minimum, via the one Python parser; any failure means R3.
// Pure: 'lower' only when the head did not move while reading and the Python parser clears body + files.
export function classifyScope(head, before, files, after) {
  try {
    if (before?.head?.sha !== head || after?.head?.sha !== head) return 'r3';
    return execFileSync('python3', [new URL('../../scripts/governance/pr_requires_security.py', import.meta.url).pathname], { input: JSON.stringify({ body: before.body ?? '', files }), encoding: 'utf8', timeout: 10000 }).trim();
  } catch { return 'r3'; } // incl. spawn timeout
}
function prScope(n, head) {
  try {
    const before = api(`pulls/${n}`);
    const files = JSON.parse(gh('api', `/repos/${REPO}/pulls/${n}/files?per_page=100`, '--paginate', '--slurp')).flat();
    const after = api(`pulls/${n}`);
    if (before?.head?.sha !== head || after?.head?.sha !== head || !Array.isArray(files)
        || !Number.isSafeInteger(before.changed_files) || before.changed_files !== files.length
        || after.changed_files !== files.length || before.body !== after.body) return 'unknown';
    return classifyScope(head, before, files, after);
  } catch { return 'unknown'; }
}

// --- TRIVIAL_REBASE core (pure; unit-tested) ---
// `git patch-id --verbatim` (whitespace counts) of a plain diff, or null when it cannot be computed (never throws).
export function patchId(diff) {
  try {
    if (!diff || /^(Binary files |GIT binary patch)/m.test(diff)) return null; // blobs are not hashed by patch-id
    return execFileSync('git', ['patch-id', '--verbatim'], { input: diff, encoding: 'utf8' }).split(' ')[0] || null;
  } catch { return null; }
}
// --verbatim patch-id pins whitespace, every +/- line and the mode/rename lines; hunk line numbers (which main shifts) are free.
export const sameDiff = (a, b) => {
  const x = patchId(a), y = patchId(b);
  return x !== null && x === y;
};
// commits: compare(base...sha).commits of old and head, [{sha, parents:[{sha}]}]. True only when head contains old and
// every commit added since is a merge whose other parent is on main (outside the PR's own commit set).
export function onlyMainMerged(oldCommits, headCommits) {
  const own = new Set(headCommits.map((c) => c.sha));
  const before = new Set(oldCommits.map((c) => c.sha));
  if (![...before].every((sha) => own.has(sha))) return false; // old is not an ancestor of head
  return headCommits.filter((c) => !before.has(c.sha)).every((c) => c.parents?.length === 2 && c.parents.filter((p) => own.has(p.sha)).length === 1);
}

// Commits added since old, or null when the carry must not happen. reviews: pulls/N/reviews. Codex keeps ONE sticky
// state comment, so a late clean review of A overwrites B's findings; the durable trace is one PR review per commit_id.
// Any Codex PR review on a commit added after old therefore vetoes the carry. Unreadable reviews (not an array) = null.
export function carryChecks(oldCommits, headCommits, reviews) {
  if (!Array.isArray(reviews) || !onlyMainMerged(oldCommits, headCommits)) return null;
  const before = new Set(oldCommits.map((c) => c.sha));
  const added = headCommits.map((c) => c.sha).filter((sha) => !before.has(sha));
  return reviews.some((r) => r?.user?.login === CODEX_LOGIN && added.includes(r.commit_id)) ? null : added;
}
// TRIVIAL_REBASE proper: merge commit m must be the AUTOMATIC merge of its two parents (second parent on main), i.e.
// `git merge-tree --write-tree p1 p2` is conflict-free and yields exactly m's tree. A hand-edited or conflict-resolved
// merge (even one that keeps the same patch-id) is not. git: (...args) => stdout, throws on non-zero exit.
export function automaticMerge(git, m, main = 'origin/main') {
  try {
    const parents = git('rev-list', '--parents', '-n', '1', m).trim().split(' ').slice(1);
    if (parents.length !== 2) return false;
    git('merge-base', '--is-ancestor', parents[1], main);
    return git('merge-tree', '--write-tree', parents[0], parents[1]).split('\n')[0].trim() === git('rev-parse', `${m}^{tree}`).trim();
  } catch { return false; }
}
// Blobless throwaway bare repo with main and the PR head fetched (fetch only: nothing from the PR is checked out or run).
// exec(args) runs git with those args (injectable for tests). Caller removes dir.
export function carryRepo(n, base, repo = REPO, exec = (a) => execFileSync('git', a, { encoding: 'utf8', maxBuffer: 64 << 20, stdio: ['ignore', 'pipe', 'pipe'] })) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'trivial-rebase-'));
  const git = (...a) => exec(['-C', dir, ...a]);
  try {
    git('init', '--bare', '-q');
    git('config', 'credential.helper', '!gh auth git-credential'); // GH_TOKEN for the fetch and the lazy blob fetches
    git('fetch', '--no-tags', '--filter=blob:none', `https://github.com/${repo}.git`, `refs/heads/${base}:refs/remotes/origin/${base}`, `refs/pull/${n}/head:refs/pull/${n}/head`);
  } catch (e) { fs.rmSync(dir, { recursive: true, force: true }); throw e; }
  return { git, dir };
}

// One carry repo per process (#5051): the first check creates it, each PR's head (with main) is fetched once, and later
// checks reuse it; removed at process exit. A failed fetch throws (the caller's check fails closed) and is retried next time.
const carryShared = { repo: null, fetched: new Set() };
export function sharedCarryRepo(n, base, repo = REPO, exec = undefined, cache = carryShared) {
  const key = `${base}\0${n}`;
  if (!cache.repo) {
    cache.repo = { ...(exec ? carryRepo(n, base, repo, exec) : carryRepo(n, base, repo)), keep: true };
    const { dir } = cache.repo;
    process.once('exit', () => fs.rmSync(dir, { recursive: true, force: true }));
  } else if (!cache.fetched.has(key)) {
    cache.repo.git('fetch', '--no-tags', '--filter=blob:none', `https://github.com/${repo}.git`, `+refs/heads/${base}:refs/remotes/origin/${base}`, `+refs/pull/${n}/head:refs/pull/${n}/head`);
  }
  cache.fetched.add(key);
  return cache.repo;
}

// Runs fn(git) against a carry repo and removes it unless it is the shared one (also when fn or the fetch throws).
export function withCarryRepo(n, base, fn, open = carryRepo) {
  const repo = open(n, base);
  try { return fn(repo.git); } finally { if (!repo.keep) fs.rmSync(repo.dir, { recursive: true, force: true }); }
}

// Gerrit changekind:TRIVIAL_REBASE for PR n: carry old's review to head only if the PR's diff against main is the same
// (verbatim patch-id) and every commit added since is an automatic merge of main. Reads the API only; any error = false.
// io = { gh, open } are injectable for tests (default: the gh CLI and carryRepo).
// notRun: SHAs of Codex could-not-run states (codexGate). Each must be old or an ancestor of old among the PR's own
// commits, and Codex must have left no PR review on old (that would be real findings on the reviewed SHA).
export function trivialRebase(n, head, old, io = {}, notRun = []) {
  const run = io.gh || gh;
  const get = (path, ...extra) => run('api', `/repos/${REPO}${path}`, ...extra);
  const json = (path, ...extra) => JSON.parse(get(path, ...extra) || 'null');
  const pages = (path) => JSON.parse(get(path, '--paginate', '--slurp'));
  try {
    const base = json('').default_branch;
    if (!base || json(`/pulls/${n}`).base?.ref !== base) return false;
    const commits = (sha) => pages(`/compare/${encodeURIComponent(base)}...${sha}?per_page=100`).flatMap((p) => p.commits || []);
    const prShas = pages(`/pulls/${n}/commits?per_page=100`).flat().map((c) => c.sha);
    const oldC = commits(old), headC = commits(head);
    const reviews = pages(`/pulls/${n}/reviews?per_page=100`).flat();
    const added = prShas.includes(old) && prShas.includes(head) ? carryChecks(oldC, headC, reviews) : null;
    if (!added) return false;
    if (!Array.isArray(notRun) || !notRun.every((sha) => oldC.some((c) => c.sha === sha))) return false;
    if (notRun.length && reviews.some((r) => r?.user?.login === CODEX_LOGIN && r.commit_id === old)) return false;
    if (added.length && !withCarryRepo(n, base, (git) => added.every((sha) => automaticMerge(git, sha, `origin/${base}`)), io.open || sharedCarryRepo)) return false;
    const diff = (sha) => get(`/compare/${encodeURIComponent(base)}...${sha}`, '-H', 'Accept: application/vnd.github.diff');
    return sameDiff(diff(old), diff(head));
  } catch { return false; }
}

// The gate's samePatch dependency for PR n at head (one wiring for the publisher and the tests).
export const samePatchFor = (n, head, io = {}) => (old, notRun) => trivialRebase(n, head, old, io, notRun);

// Marks each REST comment `unedited` only when GitHub's edit record (GraphQL node with the same database id) says it
// was never edited AND carries the very same body. The two reads are not one snapshot: an edit between them changes
// the body on one side, so a mismatch, a missing node or a missing field all mean edited (pure; fails closed).
export function bindEdits(comments, nodes) {
  const clean = new Map((Array.isArray(nodes) ? nodes : [])
    .filter((n) => n && n.lastEditedAt === null && n.includesCreatedEdit === false && typeof n.body === 'string')
    .map((n) => [n.databaseId, n.body]));
  return comments.map((c) => ({ ...c, unedited: clean.has(c.id) && clean.get(c.id) === c.body }));
}

// GitHub's edit record for every comment of the PR. Any failure returns no nodes, so marker lanes fail closed while
// the Codex lane (its own bot account, not editable with the owner token) keeps working.
function editNodes(n) {
  try {
    const [owner, name] = REPO.split('/');
    const query = 'query($owner:String!,$name:String!,$n:Int!,$endCursor:String){repository(owner:$owner,name:$name){pullRequest(number:$n){comments(first:100,after:$endCursor){nodes{databaseId body lastEditedAt includesCreatedEdit isMinimized} pageInfo{hasNextPage endCursor}}}}}';
    const pages = JSON.parse(gh('api', 'graphql', '--paginate', '--slurp', '-f', `query=${query}`, '-f', `owner=${owner}`, '-f', `name=${name}`, '-F', `n=${n}`));
    if (pages.some((p) => p.errors)) return [];
    return pages.flatMap((p) => p.data.repository.pullRequest.comments.nodes);
  } catch { return []; }
}

// A narrow, non-carrying exception. Never put Claude in REVIEWER_APPS. PR #6745 itself must
// land through the *old* trust path. A shared owner login or a commit author alone proves nothing.
const ORIGIN = 'jerry200176-png/AllTrue_System';
const PROJECT = 1152281113, POLICY = 6745;
const ENDPOINT = 'https://api.github.com/repos/' + ORIGIN;
const DECLARE = 'Codex authorship v1. Claude did not write any part of the listed versions.';
const policyChecks = ['Control Plane Contract Lint', 'Docs Integrity Check', 'Golden scenarios report',
  'PHPStan Advisory (php)', 'PHPUnit Feature & Unit Tests', 'Presubmit Checks', 'Vite Frontend Build',
  'gitleaks scan', REVIEW_CHECK];

function policyReady(pr, checks) {
  const merged = isoMs(pr?.merged_at);
  if (pr?.number !== POLICY || !pr.merged || pr.state !== 'closed' || pr.base?.ref !== 'main'
      || pr.base?.repo?.id !== PROJECT || pr.head?.repo?.id !== PROJECT || !SHA40.test(pr.head?.sha || '')
      || !(merged > isoMs('2026-12-27T15:26:16Z')) || checks?.total_count !== checks?.check_runs?.length
      || !Array.isArray(checks?.check_runs)) return false;
  return policyChecks.every((key) => {
    const runs = checks.check_runs.filter((r) => r.name === key && r.head_sha === pr.head.sha && r.app?.id === 15368)
      .sort((a, b) => b.id - a.id);
    return runs.length && runs[0].status === 'completed' && runs[0].conclusion === 'success'
      && isoMs(runs[0].completed_at) <= merged;
  });
}

function official(v, codex) {
  const app = v?.performed_via_github_app;
  return v?.author_association === 'OWNER' && v.user?.id === 259058503 && v.user.login === 'jerry200176-png'
    && app?.id === (codex ? 1144995 : 1236702) && app.slug === (codex ? CODEX_APP : 'claude')
    && app.owner?.id === (codex ? 14957082 : 76263028);
}

function receipt(c, nodes, n, codex) {
  if (!official(c, codex) || c.issue_url !== ENDPOINT + '/issues/' + n || !Number.isSafeInteger(c.id) || c.id <= 0
      || c.url !== ENDPOINT + '/issues/comments/' + c.id || !Number.isFinite(isoMs(c.created_at))
      || c.updated_at !== c.created_at || typeof c.body !== 'string') return false;
  const m = nodes.filter((x) => x.databaseId === c.id);
  return m.length === 1 && m[0].body === c.body && m[0].isMinimized === false
    && m[0].lastEditedAt === null && m[0].includesCreatedEdit === false;
}

export function claudeMarker(n, head, scope) {
  const proof = scope === 'lower' ? reviewMarker(head) : gateMarker('security-data-reviewer', head);
  return 'Claude independent review v1 for PR ' + n + '. I did not author any part of this version. Approved.\n' + proof;
}

const allNodes = (x) => x?.pageInfo?.hasNextPage === false && Array.isArray(x.nodes) && x.nodes.length === x.totalCount;
// Compare every comment, including vetoes added or edited between reads. Order is immaterial.
function sameDiscussion(comments, nodes) {
  if (!Array.isArray(nodes) || nodes.length !== comments.length) return false;
  const bodies = new Map(nodes.map((v) => [v.databaseId, v.body]));
  return bodies.size === nodes.length && comments.every((c) => Number.isSafeInteger(c.id) && c.id > 0
    && typeof c.body === 'string' && bodies.get(c.id) === c.body && bodies.delete(c.id));
}

function cleanDiscussion(pr, n, head) {
  if (pr?.number !== n || pr.baseRefName !== 'main' || pr.state !== 'OPEN' || pr.isDraft !== false
      || pr.isCrossRepository !== false || pr.headRefOid !== head || ![null, 'APPROVED'].includes(pr.reviewDecision)
      || !allNodes(pr.reviewThreads) || !pr.reviewThreads.nodes.every((t) => t.isResolved === true
        && Number.isSafeInteger(t.comments?.totalCount) && t.comments.totalCount >= 2)
      || !allNodes(pr.latestReviews) || !pr.latestReviews.nodes.every((r) => ['COMMENTED', 'APPROVED'].includes(r.state))
      || !allNodes(pr.commits) || pr.commits.nodes.at(-1)?.commit?.oid !== head) return false;
  // This is only a veto. Both parties must still attest to the work history.
  return pr.commits.nodes.every(({ commit: c }) => SHA40.test(c?.oid || '') && allNodes(c.authors)
    && c.authors.nodes.length > 0 && c.authors.nodes.every((a) => typeof a.name === 'string' && a.name.trim()
      && typeof a.email === 'string' && !/claude|anthropic/i.test([a.name, a.email, a.user?.login].join(' '))));
}

function claudeReview(n, head, scope, issue, comments, nodes, load) {
  try {
    if (!Number.isSafeInteger(n) || n <= 0 || n === POLICY || !SHA40.test(head || '') || !official(issue, true)
        || issue.number !== n || issue.state !== 'open' || issue.url !== ENDPOINT + '/issues/' + n
        || issue.pull_request?.url !== ENDPOINT + '/pulls/' + n || !['lower', 'r3'].includes(scope)) return false;
    const reviews = comments.filter((c) => c?.body === claudeMarker(n, head, scope) && receipt(c, nodes, n, false));
    if (!reviews.length || !sameDiscussion(comments, nodes)) return false; // No additional requests on normal reads.
    const { policy, checks, declarations, repo } = load(n);
    if (!policyReady(policy, checks) || repo?.databaseId !== PROJECT || !cleanDiscussion(repo.target, n, head)
        || repo.policy?.number !== POLICY || !allNodes(repo.policy.comments)
        || !sameDiscussion(declarations, repo.policy.comments.nodes) || !allNodes(repo.target.comments)
        || !sameDiscussion(comments, repo.target.comments.nodes)
        || !reviews.every((c) => receipt(c, repo.target.comments.nodes, n, false))) return false;
    const line = 'PR ' + n + ' ' + head;
    const trusted = declarations.filter((d) => {
      if (!receipt(d, repo.policy.comments.nodes, POLICY, true) || !(isoMs(d.created_at) > isoMs(policy.merged_at))) return false;
      const [title, ...rows] = d.body.split('\n');
      return title === DECLARE && rows.length <= 32 && rows.every((r) => /^PR [1-9]\d* [0-9a-f]{40}$/.test(r))
        && new Set(rows.map((r) => r.split(' ')[1])).size === rows.length && rows.includes(line);
    });
    return trusted.some((d) => reviews.some((r) => isoMs(r.created_at) > isoMs(d.created_at)));
  } catch { return false; }
}

const list = 'totalCount pageInfo{hasNextPage}';
const edits = 'databaseId body isMinimized lastEditedAt includesCreatedEdit';
function claudeInputs(n) {
  if (REPO !== ORIGIN) throw new Error('unexpected repository');
  const policy = api('pulls/' + POLICY);
  if (!policy?.merged || !SHA40.test(policy.head?.sha || '')) throw new Error('policy inactive');
  const checks = api('commits/' + policy.head.sha + '/check-runs?filter=latest&per_page=100');
  const declarations = api('issues/' + POLICY + '/comments?per_page=100');
  const query = `query($n:Int!) {repository(owner:"jerry200176-png",name:"AllTrue_System"){
    databaseId policy:pullRequest(number:6745){number comments(first:100){${list} nodes{${edits}}}}
    target:pullRequest(number:$n){number state baseRefName headRefOid isDraft isCrossRepository reviewDecision
      comments(first:100){${list} nodes{${edits}}}
      latestReviews(first:100){${list} nodes{state}} reviewThreads(first:100){${list} nodes{isResolved comments{totalCount}}}
      commits(first:100){${list} nodes{commit{oid authors(first:10){${list} nodes{name email user{login}}}}}}}}}`;
  const result = JSON.parse(gh('api', 'graphql', '-f', 'query=' + query, '-F', 'n=' + n));
  if (result.errors) throw new Error('partial review metadata');
  return { policy, checks, declarations, repo: result.data.repository };
}

// Reads the PR's comments and evaluates the head; any read failure is unknown (never passes).
export function readReview(n, head) {
  try {
    const scope = prScope(n, head);
    const comments = JSON.parse(gh('api', `/repos/${REPO}/issues/${n}/comments?per_page=100`, '--paginate', '--slurp')).flat();
    const issue = api(`issues/${n}`);
    const authorApp = issue.performed_via_github_app?.slug ?? null; // unreadable -> throws -> never passes
    // REST first, edit record second: an edit after the REST read cannot add a marker to what was read; one before
    // the GraphQL read shows up there as edited or as a different body.
    const nodes = editNodes(n);
    return reviewGate(bindEdits(comments, nodes), head, REPO.split('/')[0], scope, samePatchFor(n, head), authorApp,
      { n, issue, nodes, load: claudeInputs });
  } catch (e) { return { ok: false, why: `PR comments unreadable (${e.message.split('\n')[0]})` }; }
}

// Check-run text for a verdict (pure). A carried verdict says which reviewed SHA it came from.
export function verdictText(head, g) {
  const kind = { 'codex-carried': 'Codex review', 'independent-review-carried': 'independent-review marker', 'r3-carried': 'R3 review marker' }[String(g.via).split(':')[0]];
  const carriedOver = kind && SHA40.test(g.from || '') ? ` The ${kind} for ${g.from} carried over base merges to ${head}: every commit added since is an automatic merge of the base branch and the PR's own diff is unchanged.` : '';
  return {
    title: g.ok ? `reviewed (${g.via})` : 'waiting for review on this head',
    summary: g.ok ? `Final-head review present for ${head}.${carriedOver}` : `${g.why}. Merge waits for a completed clean review of ${head}.`,
  };
}

// Publish the verdict as a check run on the head (success or in_progress; never failure, so a pending review
// does not read as a red check). Skip when the latest run already says the same thing.
function publish(head, g) {
  const { title, summary } = verdictText(head, g);
  const last = api(`commits/${head}/check-runs?check_name=${encodeURIComponent(REVIEW_CHECK)}&filter=latest`).check_runs?.[0];
  const same = last && (g.ok ? last.conclusion === 'success' : last.status !== 'completed') && last.output?.summary === summary;
  if (same) return;
  const args = ['-f', `name=${REVIEW_CHECK}`, '-f', `head_sha=${head}`, '-f', `output[title]=${title}`, '-f', `output[summary]=${summary}`];
  gh('api', '-X', 'POST', `/repos/${REPO}/check-runs`, ...args, ...(g.ok ? ['-f', 'status=completed', '-f', 'conclusion=success'] : ['-f', 'status=in_progress']));
}

// Until the ruleset requires REVIEW_CHECK, native auto-merge would not wait for it: switch it off on unreviewed heads.
const rulesetRequires = () => api('rules/branches/main').some((r) => r.type === 'required_status_checks'
  && r.parameters.required_status_checks.some((c) => c.context === REVIEW_CHECK));

function main() {
  const one = process.env.PR_NUMBER;
  const prs = one ? [Number(one)] : JSON.parse(gh('pr', 'list', '--repo', REPO, '--state', 'open', '--base', 'main', '--limit', '200', '--json', 'number')).map((p) => p.number);
  const required = rulesetRequires();
  for (const n of prs) {
    const pr = api(`pulls/${n}`);
    if (pr.state !== 'open' || pr.base?.ref !== 'main') continue;
    const g = readReview(n, pr.head.sha);
    console.log(`#${n} ${pr.head.sha}: ${g.ok ? 'reviewed via ' + g.via + (g.from ? ` (from ${g.from})` : '') : 'pending: ' + g.why}`);
    if (api(`pulls/${n}`).head?.sha !== pr.head.sha) { console.log(`#${n}: head moved; skipping publish`); continue; }
    publish(pr.head.sha, g);
    if (!g.ok && pr.auto_merge && !required) {
      console.log(`#${n}: auto-merge disabled until ${REVIEW_CHECK} is a required check (use the queue label)`);
      gh('pr', 'merge', String(n), '--repo', REPO, '--disable-auto');
    }
  }
}

if (import.meta.url === `file://${process.argv[1]}`) main();
