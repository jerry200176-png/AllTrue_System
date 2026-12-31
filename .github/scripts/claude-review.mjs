// ABOUTME: Decides whether claude-review.yml should spend a Claude review on a PR head, and checks the outcome afterwards.
// ABOUTME: Runs from the default branch only; reads the GitHub API and never checks out or executes PR code.
// decide: open, non-draft, same-repository PR to main whose head is the given SHA, every required check green on it,
// and no settled Claude App verdict on that head yet (one review per head). A fail marker settles the head; a pass
// marker settles it only once the run it cites is verified (bindRuns), so a review whose verification failed can be
// retried on the same head instead of locking it. Anything unreadable means no review.
// verify: the review job may end green only when the structured verdict is `pass` and claude[bot] (the Claude App
// identity GitHub recorded, not the job token) left exactly one comment for this run carrying the matching marker.
// review-gate.mjs trusts a claude[bot] pass marker only when the run it cites ended this way (#6858).
// R3/T3 (#6872): decide also reports the risk scope (review-gate's own classifier; anything but `lower` is R3), which
// starts the isolated test evidence job. verify then needs the comment to carry that job's evidence line unchanged and
// refuses a pass unless the evidence is `pass` for this run and head. A third verdict, `unverified`, records "no
// blocking finding, but the tests behind this change were not verified": it is neither a pass nor a veto.
// Reading the whole change (#6872): the reviewer reads one patch file per changed file (review-input.mjs) and its
// comment must say `Files read: X/Y`. Y is the job's own count; a pass needs X = Y.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import { checkStates, requiredChecks, rollupFor } from './land-queue.mjs';
import { CLAUDE_LOGIN, bindRuns, byClaude, claudeRunMarker, prScope, reviewMarker } from './review-gate.mjs';
import { filesReadLine } from './review-input.mjs';

const SHA40 = /^[0-9a-f]{40}$/;
const VERDICTS = ['pass', 'fail', 'unverified'];
const verdictMarker = (sha, verdict) => `<!-- independent-review:v1 sha=${sha} verdict=${verdict} -->`;

// states: checkStates() of the required contexts on head; comments: bindRuns() output (reviewRun, evidenceRun set);
// scope: prScope(). -> {run, why, scope}. For R3/T3 a verified pass settles the head only with evidence in its run.
export function decideReview({ pr, head, repo, states, comments, scope }) {
  const risk = scope === 'lower' ? 'lower' : 'r3';
  const skip = (why) => ({ run: false, why, scope: risk });
  if (!SHA40.test(head || '')) return skip('head SHA missing or malformed');
  if (!pr || typeof pr !== 'object') return skip('PR unreadable');
  if (pr.state !== 'open') return skip('PR is not open');
  if (pr.base?.ref !== 'main') return skip('base is not main');
  if (pr.draft !== false) return skip('draft PR');
  if (pr.head?.repo?.full_name !== repo) return skip('fork PR: secrets are never given to outside code');
  if (pr.head.sha !== head) return skip(`PR head is ${pr.head.sha}, not ${head}`);
  if (!Array.isArray(comments)) return skip('PR comments unreadable');
  const claude = comments.filter((c) => c?.user?.login === CLAUDE_LOGIN);
  if (claude.some((c) => (c.body || '').includes(verdictMarker(head, 'fail')))) return skip('already reviewed on this head (fail)');
  if (claude.some((c) => (c.body || '').includes(verdictMarker(head, 'unverified')))) return skip('already reviewed on this head (unverified)');
  if (claude.some((c) => c.reviewRun === true && (risk === 'lower' || c.evidenceRun === true) && (c.body || '').includes(reviewMarker(head)))) return skip('already reviewed on this head (verified pass)');
  const names = states && typeof states === 'object' ? Object.keys(states) : [];
  if (!names.length) return skip('required checks unreadable');
  const notGreen = names.filter((k) => states[k] !== 'pass');
  if (notGreen.length) return skip(`required checks not green: ${notGreen.map((k) => `${k}=${states[k]}`).join(', ')}`);
  return { run: true, why: 'required checks green; no Claude review on this head yet', scope: risk };
}

// structured: the action's structured_output JSON string; scope: decide's; evidence: {result, line} of the evidence
// job (empty when it did not run); input: {withPatch} the number of patch files review-input.mjs wrote, as the job
// output gave it (a caller that passes no input at all gets no check of the count). -> {ok, why}; ok only for a
// consistent pass.
export function verifyOutcome({ structured, comments, pr, head, runId, scope, evidence, input }) {
  const no = (why) => ({ ok: false, why });
  let verdict;
  try { verdict = JSON.parse(structured)?.verdict; } catch { verdict = undefined; }
  if (!VERDICTS.includes(verdict)) return no('no structured verdict from the reviewer (expected {"verdict":"pass"|"fail"|"unverified"})');
  const line = typeof evidence?.line === 'string' ? evidence.line : '';
  // tests=pass for this run and head, and a reverse run in which the changed tests failed without the fix
  const proven = evidence?.result === 'pass' && line.startsWith(`Evidence (isolated run ${runId}, head ${head}): tests=pass; `) && line.includes('; revert-to-red=red (');
  if (verdict === 'pass' && scope !== 'lower' && !proven) return no('R3/T3 pass without passing isolated test evidence for this run and head');
  const cited = (Array.isArray(comments) ? comments : []).filter((c) => (c?.body || '').includes(claudeRunMarker(runId)));
  if (!cited.length) return no(`no comment cites this run (${claudeRunMarker(runId)}); the reviewer did not post its verdict`);
  // A re-run of a failed attempt of this run posts again under the same run id: every such comment must hold up.
  const others = VERDICTS.filter((x) => x !== verdict);
  for (const c of cited) {
    if (!byClaude(c)) return no(`comment identity is ${c.user?.login} (${c.user?.type}) via app ${c.performed_via_github_app?.slug ?? 'none'}; expected ${CLAUDE_LOGIN} via the Claude GitHub App`);
    if (!c.body.includes(verdictMarker(head, verdict)) || others.some((x) => c.body.includes(`verdict=${x} -->`))) return no('posted marker does not match the structured verdict');
    if (line && !c.body.includes(line)) return no('the comment does not carry the evidence line unchanged');
    if (input !== undefined) {
      const total = typeof input?.withPatch === 'string' && /^[1-9]\d{0,5}$/.test(input.withPatch) ? Number(input.withPatch) : 0;
      if (!total) return no('the number of patch files the reviewer was given is missing or unreadable');
      const said = c.body.split(/\r?\n/).filter((l) => /^\s*Files read:/.test(l));
      if (said.length > 1) return no('the comment has more than one `Files read:` line');
      const read = /^Files read: (\d{1,6})\/(\d{1,6})$/.exec(said[0] || '');
      if (!read || Number(read[2]) !== total || Number(read[1]) > total) return no(`the comment has no line \`${filesReadLine('X', total)}\` (X = patch files read to the end)`);
      if (verdict === 'pass' && Number(read[1]) !== total) return no(`pass after the reviewer read ${Number(read[1])} of ${total} patch files`);
    }
  }
  if (pr?.head?.sha !== head) return no('head moved during the review');
  return verdict === 'pass' ? { ok: true, why: 'pass' } : no(`review verdict: ${verdict} (see the comment on the PR)`);
}

const REPO = process.env.REPO || process.env.GITHUB_REPOSITORY;
const gh = (...args) => execFileSync('gh', args, { encoding: 'utf8', maxBuffer: 64 << 20 });
const api = (path) => JSON.parse(gh('api', `/repos/${REPO}/${path}`));
const readComments = (n) => JSON.parse(gh('api', `/repos/${REPO}/issues/${n}/comments?per_page=100`, '--paginate', '--slurp')).flat();
const firstLine = (e) => String(e?.message).split('\n')[0];
const readRun = (id) => ({ run: api(`actions/runs/${id}`),
  jobs: JSON.parse(gh('api', `/repos/${REPO}/actions/runs/${id}/jobs?filter=all&per_page=100`, '--paginate', '--slurp')).flatMap((p) => p.jobs) });

function decide(n, head) {
  if (!/^[1-9]\d{0,9}$/.test(n)) return { run: false, why: 'no pull request for this run (fork, or a branch without a PR)', scope: 'r3' };
  try {
    const pr = api(`pulls/${n}`);
    const { required } = requiredChecks();
    return decideReview({ pr, head, repo: REPO, states: checkStates(rollupFor(head), required), comments: bindRuns(readComments(n), Number(n), head, REPO, readRun), scope: prScope(n, head) });
  } catch (e) { return { run: false, why: `unreadable (${firstLine(e)})`, scope: 'r3' }; }
}

function verify(n, head) {
  try {
    return verifyOutcome({ structured: process.env.STRUCTURED_OUTPUT, comments: readComments(n), pr: api(`pulls/${n}`), head, runId: Number(process.env.GITHUB_RUN_ID),
      scope: process.env.SCOPE, evidence: { result: process.env.EVIDENCE_RESULT, line: process.env.EVIDENCE_LINE }, input: { withPatch: process.env.INPUT_WITH_PATCH } });
  } catch (e) { return { ok: false, why: `unreadable (${firstLine(e)})` }; }
}

function main(mode) {
  const n = process.env.PR_NUMBER || '';
  const head = process.env.HEAD_SHA || '';
  if (mode === 'decide') {
    const d = decide(n, head);
    console.log(`claude-review #${n || '?'} ${head}: ${d.run ? 'review' : 'skip'} (${d.why}); risk scope ${d.scope}`);
    if (process.env.GITHUB_OUTPUT) fs.appendFileSync(process.env.GITHUB_OUTPUT, `run=${d.run}\nscope=${d.scope === 'lower' ? 'lower' : 'r3'}\n`);
  } else if (mode === 'verify') {
    const v = verify(n, head);
    console.log(`claude-review #${n} ${head}: ${v.why}`);
    if (!v.ok) { console.log(`::error::Claude review did not pass: ${v.why}`); process.exitCode = 1; }
  } else throw new Error('usage: claude-review.mjs decide|verify');
}

if (import.meta.url === `file://${process.argv[1]}`) main(process.argv[2]);
