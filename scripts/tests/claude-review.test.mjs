// Cross-vendor evidence uses only synthetic receipts, never a real review or a network call.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { reviewGate, claudeMarker, CODEX_LOGIN, REVIEWER_APPS } from '../../.github/scripts/review-gate.mjs';

const who = 'jerry200176-png', url = 'https://api.github.com/repos/' + who + '/AllTrue_System';
const app = 'chatgpt-codex-connector';
const sha = 'a'.repeat(40), old = 'b'.repeat(40);
const at = (s) => '2026-12-28T05:30:' + s + 'Z';
const account = { login: who, id: 259058503 };
const stamp = (codex) => ({
  user: { ...account }, author_association: 'OWNER',
  performed_via_github_app: codex ? { id: 1144995, slug: app, owner: { id: 14957082 } }
    : { id: 1236702, slug: 'claude', owner: { id: 76263028 } },
});
const list = (nodes) => ({ totalCount: nodes.length, pageInfo: { hasNextPage: false }, nodes });
const comment = (n, id, body, t, codex) => ({
  ...stamp(codex), id, body, issue_url: url + '/issues/' + n, url: url + '/issues/comments/' + id,
  created_at: at(t), updated_at: at(t), unedited: true,
});
const node = (c) => ({ databaseId: c.id, body: c.body, lastEditedAt: null, includesCreatedEdit: false, isMinimized: false });
const bot = (status, unresolved, commit = sha) => ({
  id: 53, user: { login: CODEX_LOGIN }, updated_at: at(13), body: '<!-- codex-review-state:v1 ' + JSON.stringify({
    code_review: { commit_sha: commit, status, has_unresolved_findings: unresolved },
  }) + ' -->',
});
function fixture(scope = 'r3') {
  const review = comment(23, 7, claudeMarker(23, sha, scope), 15, false);
  const d = comment(6745, 6, 'Codex authorship v1. Claude did not write any part of the listed versions.\nPR 8 ' + old + '\nPR 23 ' + sha, 14, true);
  const issue = { ...stamp(true), number: 23, state: 'open', url: url + '/issues/23', pull_request: { url: url + '/pulls/23' } };
  const pr = { number: 23, baseRefName: 'main', state: 'OPEN', isDraft: false, isCrossRepository: false,
    headRefOid: sha, reviewDecision: null, reviewThreads: list([{ isResolved: true, comments: { totalCount: 2 } }]), latestReviews: list([{ state: 'COMMENTED' }]),
    commits: list([{ commit: { oid: sha, authors: list([{ name: 'Example', email: 'testing@example.org' }]) } }]) };
  const policy = { number: 6745, merged: true, state: 'closed', merged_at: at(12),
    head: { sha: old, repo: { id: 1152281113 } }, base: { ref: 'main', repo: { id: 1152281113 } } };
  const names = ['Control Plane Contract Lint', 'Docs Integrity Check', 'Golden scenarios report', 'PHPStan Advisory (php)',
    'PHPUnit Feature & Unit Tests', 'Presubmit Checks', 'Vite Frontend Build', 'gitleaks scan', 'review/final-head'];
  const checks = { total_count: names.length, check_runs: names.map((name, id) => ({
    id, name, head_sha: old, status: 'completed', conclusion: 'success', app: { id: 15368 }, completed_at: at(11),
  })) };
  const payload = { policy, checks, declarations: [d],
    repo: { databaseId: 1152281113, target: pr, policy: { number: 6745, comments: list([node(d)]) } } };
  const lane = { n: 23, issue, nodes: [node(review)], load: () => payload };
  const comments = [review];
  pr.comments = list([node(review)]);
  return { d, review, comments, lane, payload, issue, pr, policy, checks, run: (s = scope, a = app) =>
    reviewGate(comments, sha, who, s, () => true, a, lane) };
}

test('only a fresh, exact dual attestation counts, with a specific security role for R3', () => {
  assert.equal(REVIEWER_APPS.includes('claude'), false);
  for (const s of ['lower', 'r3']) {
    const f = fixture(s);
    const summary = bot('completed', false);
    f.comments.unshift(summary);
    f.lane.nodes.unshift(node(summary));
    f.pr.comments = list(f.comments.map(node));
    assert.deepEqual(f.run(), { ok: true, via: 'claude-independent' });
    f.comments.shift();
    f.lane.nodes.shift();
    f.pr.comments = list(f.comments.map(node));
    for (const opener of ['claude', null, 'other']) assert.equal(f.run(s, opener).ok, false);
    assert.equal(f.run().via, 'claude-independent');
    assert.equal(f.run('unknown').ok, false);
  }
  assert.equal(fixture('lower').run('r3').ok, false);
  const f = fixture();
  f.lane.n = 6745;
  assert.equal(f.run().ok, false);
  f.lane.n = 23;
  f.lane.load = () => { throw new Error('rate limit'); };
  assert.equal(f.run().ok, false);
});

test('do not contact extra APIs on the old path or a generic Claude comment', () => {
  const f = fixture();
  let reads = 0;
  f.lane.load = () => { reads++; };
  f.review.body = f.review.body.split('\n')[1];
  f.lane.nodes = [node(f.review)];
  assert.equal(f.run().ok, false);
  assert.equal(reads, 0);
});

test('a fail marker, unfinished, failed, malformed or unresolved Codex review still blocks Claude', () => {
  for (const extra of [bot('pending', false), bot('failed', false), bot('failed', true), bot('completed', true),
    bot('completed', true, old), bot('completed', null), bot('unexpected', false, old),
    bot('completed', false, 'a'), { user: account, body: '<!-- gate:qa-lead:v1 sha=' + sha + ' verdict=fail -->' }]) {
    const f = fixture();
    f.comments.push({ id: 53, ...extra });
    f.lane.nodes = f.comments.map(node);
    f.pr.comments = list(f.comments.map(node));
    assert.equal(f.run().ok, false);
  }
});

test('same-second edits, mismatched bodies, missing fields and copied or malformed markers fail closed', () => {
  for (const author of [true, false]) {
    for (const mutate of [
      (c) => { c.created_at = at(11); c.updated_at = at(11); }, (c) => { c.updated_at = at(19); },
      (c) => { c.created_at = c.updated_at = '2026-02-30T12:00:01Z'; }, (c) => { c.url += '8'; },
      (c) => { c.issue_url += '7'; }, (c) => { c.author_association = 'MEMBER'; }, (c) => { c.id = null; },
      (c, g) => { g.databaseId += 1; }, (c, g) => { g.body += ' '; }, (c, g) => { delete g.lastEditedAt; },
      (c, g) => { g.includesCreatedEdit = true; }, (c, g) => { g.isMinimized = true; },
      (c, g) => { g.body = c.body = '> ' + c.body; }, (c, g) => { g.body = c.body += '\nWithdrawn.'; },
      (c, g) => { g.body = c.body = c.body.replace(sha, old); }, (c, g) => { g.body = c.body = c.body.replace('23', '24'); },
      (c, g) => { g.body = c.body = c.body.replace(sha, sha.slice(0, 10)); },
    ]) {
      const f = fixture();
      mutate(author ? f.d : f.review, author ? f.payload.repo.policy.comments.nodes[0] : f.lane.nodes[0]);
      assert.equal(f.run().ok, false, String(mutate));
    }
  }
});

test('the opener, declarant and reviewer must all have the pinned GitHub app and owner identity', () => {
  for (const field of ['issue', 'd', 'review']) {
    for (const mutate of [
      (c) => { c.user.id++; }, (c) => { c.user.login += '[bot]'; }, (c) => { c.performed_via_github_app.id++; },
      (c) => { c.performed_via_github_app.owner.id++; }, (c) => { c.performed_via_github_app.slug += '-other'; },
      (c) => { c.performed_via_github_app = null; },
    ]) {
      const f = fixture();
      mutate(f[field]);
      assert.equal(f.run().ok, false, field + String(mutate));
    }
  }
});

test('policy self-activation, untrusted checks, stale declarations, unknown reviews and coauthors block', () => {
  for (const mutate of [
    (f) => { f.policy.merged = false; }, (f) => { f.policy.number++; }, (f) => { f.policy.base.ref = 'other'; },
    (f) => { f.policy.base.repo.id++; }, (f) => { f.policy.head.repo.id++; }, (f) => { f.policy.merged_at = at(14); },
    (f) => { f.policy.merged_at = '2026-12-27T15:26:16Z'; }, (f) => { f.checks.check_runs.pop(); },
    (f) => { f.checks.check_runs.at(-1).conclusion = 'failure'; }, (f) => { f.checks.check_runs[0].app.id++; },
    (f) => { f.checks.check_runs[3].completed_at = at(18); }, (f) => { f.checks.check_runs[2].status = 'queued'; },
    (f) => { f.review.created_at = f.review.updated_at = at(14); }, (f) => { f.payload.repo.databaseId++; },
    (f) => { f.d.body += '\nPR 23 ' + old; f.payload.repo.policy.comments.nodes = [node(f.d)]; },
    (f) => { f.payload.repo.policy.comments.pageInfo.hasNextPage = true; }, (f) => { f.payload.declarations.length = 0; },
    (f) => { f.pr.headRefOid = old; }, (f) => { f.pr.baseRefName = 'feature'; }, (f) => { f.pr.isDraft = true; },
    (f) => { f.pr.isCrossRepository = true; }, (f) => { f.pr.reviewDecision = 'CHANGES_REQUESTED'; },
    (f) => { delete f.pr.reviewDecision; }, (f) => { f.pr.reviewThreads.nodes[0].isResolved = false; },
    (f) => { f.pr.reviewThreads.nodes[0].comments.totalCount = 1; },
    (f) => { f.pr.latestReviews.nodes[0].state = 'CHANGES_REQUESTED'; }, (f) => { f.pr.commits.totalCount++; },
    (f) => { f.pr.commits.nodes[0].commit.oid = old; }, (f) => { f.pr.commits.nodes[0].commit.authors.pageInfo.hasNextPage = true; },
    (f) => { f.pr.commits.nodes[0].commit.authors.nodes.push({ name: 'Claude', email: 'c@example.org' });
      f.pr.commits.nodes[0].commit.authors.totalCount++; }, (f) => { f.pr.commits.nodes[0].commit.authors.nodes[0].email = 'noreply@anthropic.com'; },
  ]) {
    const f = fixture();
    mutate(f);
    assert.equal(f.run().ok, false, String(mutate));
  }
});


test('the whole target discussion must still match REST at both GraphQL reads', () => {
  for (const latest of [false, true]) {
    for (const change of [
      (nodes) => nodes.push(node(comment(23, 90, '<!-- gate:qa-lead:v1 sha=' + sha + ' verdict=fail -->', 16, true))),
      (nodes) => { nodes[1].body = bot('completed', true).body; },
      (nodes) => { nodes[1].databaseId = 7; },
      (nodes) => nodes.pop(),
    ]) {
      const f = fixture();
      f.comments.push(bot('completed', false));
      f.lane.nodes = f.comments.map(node);
      f.pr.comments = list(f.comments.map(node));
      assert.equal(f.run().via, 'claude-independent');
      change(latest ? f.pr.comments.nodes : f.lane.nodes);
      f.pr.comments.totalCount = f.pr.comments.nodes.length;
      assert.equal(f.run().ok, false, String(change));
    }
  }
  const f = fixture();
  f.pr.comments.pageInfo.hasNextPage = true;
  assert.equal(f.run().ok, false);
});
