// #6779 row 5: ending a shared plan uses the existing whole-plan endpoint; every refusal stays the server's.
import { beforeEach, describe, expect, it, vi } from 'vitest';

const authedFetch = vi.fn();
const getAccessToken = vi.fn();
vi.mock('../../lib/authedFetch', () => ({ authedFetch: (...a) => authedFetch(...a), getAccessToken: () => getAccessToken() }));
import { closeCourseNoRenew } from '../../lib/closeCourseNoRenew.js';

const URL_CLOSE = '/api/v1/course-packages/81/close';
const token = (c) => c.repeat(64);
const preview = (after = 'completed') => ({
  eligible: true, refusals: [], preview_token: token('a'), package: { before: { purchased_sessions: 6 } },
  members: [{ will_change: true, after: { closed_reason: after } }, { will_change: false, after: { closed_reason: 'completed' } }],
});
const reply = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });

function run(replies, answers, { PackageID = 81, owns } = {}) {
  const seen = { requests: [], confirms: [], alerts: [], closed: [], reloads: 0 };
  authedFetch.mockImplementation(async (url, options) => {
    seen.requests.push([url, JSON.parse(options.body)]);
    return replies.shift();
  });
  const done = closeCourseNoRenew({
    course: { id: 42, subject: '英文', PackageID }, studentName: '學生',
    getRemainingSessions: () => 0, getSubjectLabel: (s) => s, isCourseSettled: () => true,
    owns,
    onClosed: (info) => seen.closed.push(info),
    reloadCourses: async () => { seen.reloads += 1; },
    confirmImpl: (message) => { seen.confirms.push(message); return answers.shift(); },
    alertImpl: (message) => seen.alerts.push(message),
  });
  return done.then((result) => ({ result, ...seen }));
}

beforeEach(() => { authedFetch.mockReset(); getAccessToken.mockReset().mockResolvedValue('tok'); });

describe('ending a shared plan from one of its subjects', () => {
  it('previews, asks once, then ends the whole plan with the preview token; never the single-subject endpoint', async () => {
    const r = await run([reply(preview()), reply({ eligible: true, refusals: [], correlation_id: 'c1' })], [true, false]);
    expect(r.result).toBe(true);
    expect(r.requests).toEqual([[URL_CLOSE, { dry_run: true }], [URL_CLOSE, { dry_run: false, preview_token: token('a') }]]);
    expect(r.confirms[0]).toContain('2 門課');
    expect(r.confirms[0]).not.toContain('尚未完成繳費');
    expect(r.reloads).toBe(1);
  });

  it('says so when a subject is still unpaid, and writes nothing when the director cancels', async () => {
    const r = await run([reply(preview('settled_pending'))], [false]);
    expect(r.result).toBe(false);
    expect(r.confirms[0]).toContain('尚未完成繳費');
    expect(r.requests).toHaveLength(1);
    expect(r.reloads).toBe(0);
  });

  it.each([['settled_pending', true], ['completed', false]])('tells the page whether its own course ended %s', async (reason, pendingReconciliation) => {
    const members = [{ student_class_id: 42, after: { closed_reason: reason } }, { student_class_id: 43, after: { closed_reason: 'settled_pending' } }];
    const r = await run([reply(preview(reason)), reply({ eligible: true, refusals: [], correlation_id: 'c1', members })], [true, false]);
    expect(r.closed).toEqual([{ pendingReconciliation }]);
  });

  it('shows every server reason and offers HQ, without a write', async () => {
    const report = vi.fn();
    window.addEventListener('alltrue-open-bug-report', report);
    const refusals = [{ code: 'remaining_sessions_nonzero', message: '方案尚餘 2 堂' }, { code: 'has_future_sessions', message: '仍有 3 堂未來排課' }];
    const r = await run([reply({ eligible: false, refusals })], [true]);
    window.removeEventListener('alltrue-open-bug-report', report);
    expect(r.result).toBe(false);
    expect(r.confirms[0]).toContain('方案尚餘 2 堂');
    expect(r.confirms[0]).toContain('仍有 3 堂未來排課');
    expect(r.requests).toHaveLength(1);
    expect(report.mock.calls[0][0].detail.relatedReference).toContain('共用方案編號 81');
  });

  it.each([
    [reply({ eligible: false, code: 'stale_preview', message: '方案狀態已於預覽後變動' }, 409), 'alerts', '方案狀態已於預覽後變動'],
    [reply({ eligible: false, refusals: [{ code: 'has_future_sessions', message: '仍有 1 堂未來排課' }] }, 422), 'confirms', '仍有 1 堂未來排課'],
    [reply({ message: 'Forbidden' }, 403), 'alerts', '只有這個分校的主任'],
  ])('a refusal at the write itself is never reported as ended', async (second, where, text) => {
    const r = await run([reply(preview()), second], [true, false]);
    expect(r.result).toBe(false);
    expect(r[where].join()).toContain(text);
    expect(r.confirms.join()).not.toContain('已結束');
  });

  it('a mistaken end can be undone at once through the audited undo of that same close', async () => {
    const undo = { eligible: true, refusals: [], preview_token: token('b') };
    const r = await run([reply(preview()), reply({ eligible: true, refusals: [], correlation_id: 'c1' }), reply(undo), reply({ eligible: true, refusals: [] })], [true, true]);
    expect(r.result).toBe(false);
    expect(r.requests.slice(2).map(([url, b]) => [url, b.correlation_id, b.dry_run, b.preview_token])).toEqual([
      [`${URL_CLOSE}/undo`, 'c1', true, undefined], [`${URL_CLOSE}/undo`, 'c1', false, token('b')],
    ]);
    expect(r.alerts.join()).toContain('已復原');
    expect(r.closed).toEqual([]);
    expect(r.reloads).toBe(1);
  });

  // The login token is fetched again after the confirm; the page or the account can change while that is pending.
  it.each([
    ['the plan close', 81, [reply(preview())], [true], 2, 1],
    ['the plan undo', 81, [reply(preview()), reply({ eligible: true, refusals: [], correlation_id: 'c1' }), reply({ eligible: true, refusals: [], preview_token: token('b') })], [true, true], 4, 3],
    ['a single course close', 0, [], [true], 1, 0],
  ])('never sends %s once its page is gone while the token is pending', async (_, PackageID, replies, answers, tokenCall, sent) => {
    let here = true;
    getAccessToken.mockImplementation(async () => {
      if (getAccessToken.mock.calls.length === tokenCall) { here = false; return 'another-account'; }
      return 'tok';
    });
    const r = await run(replies, answers, { PackageID, owns: () => here });
    expect(r.requests).toHaveLength(sent);
    expect(r.alerts).toEqual([]);
  });

  const cutOff = { ok: true, status: 200, json: async () => { throw new TypeError('terminated'); } };
  const unclear = [
    ['no reply', () => Promise.reject(new TypeError('Failed to fetch'))],
    ['a reply cut off halfway', () => cutOff],
    ['a gateway error', () => ({ ok: false, status: 504, json: async () => { throw new SyntaxError('html'); } })],
  ];
  it.each(unclear)('%s to the close never claims the plan was not ended, and refreshes', async (_, answer) => {
    const r = await run([reply(preview()), answer()], [true]);
    expect(r.result).toBe(false);
    expect(r.alerts).toEqual([expect.stringContaining('無法確認方案是否已結束')]);
    expect(r.reloads).toBe(1);
  });

  it.each(unclear)('%s to the undo never claims it was not undone, and refreshes', async (_, answer) => {
    const r = await run([reply(preview()), reply({ eligible: true, refusals: [], correlation_id: 'c1' }), reply({ eligible: true, refusals: [], preview_token: token('b') }), answer()], [true, true]);
    expect(r.alerts).toEqual([expect.stringContaining('無法確認是否已復原')]);
    expect(r.closed).toEqual([]);
    expect(r.reloads).toBe(1);
  });

  it('a preview that fails is a plain failure: nothing was sent to change the plan', async () => {
    const r = await run([cutOff], []);
    expect(r.alerts).toEqual([expect.stringContaining('沒有結束方案')]);
    expect(r.reloads).toBe(0);
  });
});
