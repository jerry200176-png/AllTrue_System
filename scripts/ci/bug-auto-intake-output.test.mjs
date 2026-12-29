import assert from 'node:assert/strict';
import { readFileSync, writeFileSync, mkdtempSync, rmSync, existsSync, mkdirSync, copyFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';

// Exercise the exact list and ACK steps. No production network or GitHub connection.
const workflow = readFileSync(new URL('../../.github/workflows/bug-auto-intake.yml', import.meta.url), 'utf8');
const step = name => {
  const header = '      - name: ' + name;
  const i = workflow.indexOf(header);
  assert.ok(i >= 0);
  return workflow.slice(i).split('        run: |\n')[1].split(/\n(?=\S| {2}\w| {6}- )/)[0]
    .split('\n').map(line => line.replace(/^          /, '')).join('\n');
};
const list = step('List new reports');
const ack = step('Record intake and safety acknowledgement');
const project = 'owner/team.app';
const url = 'https://github.com/' + project + '/issues/809';
const pairs = [{ bug_id: 9, url }];
const person = 'synthprivate';
const row = { bug_id: 9, campus_id: 1, severity: 'high', family: 'attendance', safety_reasons: [] };
const reopened = { bug_id: 2, log_id: 7, at: '2026-10-30T09:00:00+08:00' };
const envelope = (fields = {}, changes = {}) => ({ candidates: [{ ...row, ...fields }], reopened: [reopened], ...changes });
const receipt = { bug_id: 9, status: 'new', ack: 'recorded', visibility: 'internal', issue: url };
const legacyPublic = { bug_id: 9, status: 'new', ack: 'posted', issue: url };
const publicReceipt = { bug_id: 9, status: 'new', ack: 'posted', visibility: 'public', issue: url };
function run(script, data, items = pairs, exit = 0, expected = String(items?.length ?? 0)) {
  const dir = mkdtempSync(join(tmpdir(), 'safe-intake-'));
  try {
    const dest = 'scripts/ci/bug-auto-intake-output.py';
    const src = new URL('../../' + dest, import.meta.url);
    mkdirSync(join(dir, 'scripts/ci'), { recursive: true });
    copyFileSync(src, join(dir, dest));
    const file = key => join(dir, key);
    const read = key => existsSync(file(key)) ? readFileSync(file(key), 'utf8') : '';
    writeFileSync(file('payload'), typeof data === 'string' ? data : JSON.stringify(data));
    writeFileSync(file('ssh'), '#!/bin/bash\nprintf "call\\n" >> calls\ncat >/dev/null\necho "synthprivate" >&2\ncat payload\nexit "$FAKE_EXIT"\n', { mode: 0o700 });
    const result = spawnSync('bash', ['--noprofile', '--norc', '-c', script], {
      cwd: dir, encoding: 'utf8', timeout: 8000,
      env: { PATH: dir + ':' + process.env.PATH, HOME: dir, GITHUB_REPOSITORY: project, GITHUB_OUTPUT: file('out'),
        PI_SSH_USER: 'synthetic', PI_SSH_HOST: '127.0.0.1', PAIRS: JSON.stringify(items), FAKE_EXIT: String(exit), EXPECTED_COUNT: expected },
    });
    assert.ifError(result.error);
    const output = read('out');
    assert.ok(![result.stdout, result.stderr, output].join('').toLowerCase().includes(person), 'no raw diagnostics or arbitrary strings');
    return { ok: result.status === 0, output, calls: read('calls').trim().split('\n').filter(Boolean).length };
  } finally { rmSync(dir, { recursive: true, force: true }); }
}
test('one valid candidate and reopened item, exact field projection and counts', () => {
  const result = run(list, envelope({ created_at: reopened.at }));
  assert.equal(result.ok, true);
  const o = Object.fromEntries(result.output.trim().split('\n').map(line => line.split('=')));
  assert.deepEqual(Object.keys(o).sort(), ['count', 'json', 'reopened', 'reopened_count']);
  assert.equal(o.count, '1');
  assert.equal(o.reopened_count, '1');
  assert.deepEqual(JSON.parse(o.json), [{bug_id: 9, severity: 'high', family: 'attendance', safety: []}]);
  assert.deepEqual(JSON.parse(o.reopened), [{ bug_id: 2, log_id: 7 }]);
  assert.equal(run(list, envelope({campus_id: 0})).ok, true);
  assert.ok(!result.output.includes(reopened.at));
});
test('all configured upstream codes pass, and both full queues fit in one job output', () => {
  const source = path => readFileSync(new URL('../../backend/' + path, import.meta.url), 'utf8');
  const classes = source('app/Services/BugSafetyScreen.php').match(/public const CODES = \[([^\]]+)\]/)[1];
  const safety_reasons = [...classes.matchAll(/'([a-z_]+)'/g)].map(m => m[1]);
  const families = [...source('config/bug_families.php').matchAll(/^        '([a-z-]+)' => \[/gm)].map(m => m[1]);
  assert.ok(families.length > 0 && safety_reasons.length > 0);
  const candidates = Array.from({length:50}, (_, i) => ({
    ...row, bug_id: 100 + i, safety_reasons, family: families[i % families.length],
  }));
  const result = run(list, {candidates, reopened: Array.from({length:200}, (_, i) => ({
    ...reopened, bug_id: 300 + i, log_id: 700 + i,
  }))});
  assert.ok(result.ok);
  const fields = Object.fromEntries(result.output.trim().split('\n').map(line => line.split('=')));
  assert.equal(fields.count, '50');
  assert.equal(fields.reopened_count, '200');
  assert.deepEqual(JSON.parse(fields.json).map(c => [c.family, c.safety]), candidates.map(c => [c.family, c.safety_reasons]));
  assert.ok(Buffer.byteLength(result.output, 'utf16le') < 1024 * 1024);
});

test('legacy missing list stays compatible and unknown codes never publish text', () => {
  for (const safety_reasons of [null, false, 'bad', undefined, {}, ['bad'], [person], ['!!!'], [4]]) {
    const x = run(list, { candidates: [{ ...row, family: person, safety_reasons }] });
    assert.equal(x.ok, true);
    assert.match(x.output, /"safety":\["unscreened"\]/);
    assert.match(x.output, /"family":""/);
    assert.match(x.output, /reopened_count=0/);
  }
});
test('ambiguous IDs, unknown data, impossible times, repeated, unbounded and partial responses stop the job', () => {
  for (const value of [
    '', '{}', 'prefix' + person, '{"candidates":[],"candidates":[]}', '{"candidates":[]}\n{"candidates":[]}',
    JSON.stringify(envelope()) + '\n' + person, envelope({ severity: person }), envelope({ arbitrary: person }),
    envelope({ bug_id: 1.5 }), envelope({ bug_id: true }), envelope({ bug_id: 0 }), envelope({ bug_id: '1' }),
    envelope({ bug_id: Number.MAX_SAFE_INTEGER + 1 }), envelope({ campus_id: -1 }), envelope({ campus_id: false }), envelope({ campus_id: 2**32 }),
    envelope({}, { reopened: null }), envelope({}, { reopened: [{ ...reopened, at: '2026-02-29T04:30:11+08:00' }] }),
    envelope({}, { reopened: [{ ...reopened, at: person }] }), envelope({}, { reopened: [reopened, reopened] }),
    envelope({}, { reopened: [{ ...reopened, bug_id: 9 }] }), envelope({}, { candidates: [row, row] }),
    envelope({}, { candidates: Array.from({length:51}, (_, i) => ({ ...row, bug_id: 50 + i })) }),
    envelope({}, { reopened: Array.from({length:201}, (_, i) => ({ ...reopened, bug_id: 50+i, log_id: 50+i })) }),
    ' '.repeat(270000) + '{"candidates":[]}',
  ]) assert.deepEqual(run(list, value), { ok: false, output: '', calls: 1 });
  assert.deepEqual(run(list, envelope(), pairs, 1), { ok: false, output: '', calls: 1 });
});
test('the whole batch is checked before the first acknowledgement on the production side', () => {
  for (const n of ['', '0', '2', '01', '1.0']) assert.deepEqual(run(ack, receipt, pairs, 0, n), {ok:false, output:'', calls:0});
  for (const bad of [[...pairs, ...pairs], [...pairs, {bug_id:9, url:url+'1'}], [{bug_id:9,url:url.replace('team.app','teamXapp')}],
    [{bug_id:9,url:url + '\n'}], [...pairs, {bug_id:22,url:'invalid'}], [{bug_id:0,url}], [], null, ['bad']]) {
    assert.deepEqual(run(ack, receipt, bad), {ok:false, output:'', calls:0});
  }
});
test('receipt is bound to the report and the issue and preserves both idempotent outcomes', () => {
  for (const data of [receipt, legacyPublic, publicReceipt, {bug_id:9,ack:'skipped',issue:url}, ...['triaged', 'in_progress', 'resolved', 'closed'].map(s => ({bug_id:9,skipped:'status_' + s}))])
    assert.deepEqual(run(ack,data), { ok:true,output:'',calls:1 });
  for (const data of [null, 'invalid ' + person, {...receipt,bug_id:12}, {...receipt,issue:url+'7'},
    {...receipt,extra:person}, {...receipt,ack:'unknown'}, {...legacyPublic,ack:'recorded'}, {...legacyPublic,status:'closed'}, {...receipt, visibility:'public'}, {...publicReceipt, visibility:'internal'}, {bug_id:9,skipped:'status_new'}])
    assert.deepEqual(run(ack,data), { ok:false,output:'',calls:1 });
  assert.deepEqual(run(ack,receipt,pairs,1), {ok:false,output:'',calls:1});
});
