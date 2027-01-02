import { readFileSync } from 'node:fs';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import DirectorDashboard from '../../pages/DirectorDashboard.vue';
import { useDuplicateReview } from '../../composables/useDuplicateReview.js';
import { confirmState, settleConfirm } from '../../composables/useConfirmDialog.js';

const clearDay = '今天沒有需要主任處理的事';
const reviews = { groups: [{ id: 'pair-a' }, { id: 'pair-b', manual_review: true }], total: 2 };
const reply = (data, ok = true) => ({ ok, status: ok ? 200 : 503, json: async () => data, text: async () => JSON.stringify(data) });
const pause = () => {
  let resume;
  const pending = new Promise((resolve) => { resume = resolve; });
  return { pending, resume };
};

function atRest(branch) {
  return {
    'today-sessions': { api_kind: 'director_today', completeness: 'full', branch_id: branch, date: '2026-11-12', data: [] },
    'operations-trust': { data: null },
    tuition: [],
    notifications: { data: [], unread_count: 0 },
    count: { notifications_unread: 0 },
    'exception-workflows': { data: [], meta: { count: 0 } },
    'learning-records': { data: [], total: 0 },
    'ended-sessions': { data: [], meta: { total: 0 } },
    summary: { pending: 0 },
    'pending-count': { pending: 0 }, // #1442 家長綁定待審核
    'schedule-chain': { enabled: false },
    'parent-messages': { enabled: false, total: 0, items: [] },
    'season-plan': { enabled: false },
    security: { data: { mcp: { eligible: false } } }, // #6223 the 連接我的 AI button
    'p2-review': { data: { groups: [], total: 0 } },
  };
}

let view;
let reads;
async function open(overrides = {}, cached = false) {
  reads = [];
  vi.stubGlobal('fetch', vi.fn(async (url, options) => {
    const { pathname, searchParams } = new URL(url, 'https://example.invalid');
    const source = pathname.split('/').at(-1);
    if ((options?.method ?? 'GET') !== 'GET') return overrides[source]?.() ?? reply({ ok: true });
    const branch = Number(searchParams.get('branch_id') ?? searchParams.get('campus_id'));
    reads.push([source, branch]);
    return overrides[source]?.(branch, options?.signal) ?? reply(atRest(branch)[source]);
  }));
  view = mount(cached ? {
    components: { DirectorDashboard },
    data: () => ({ active: true }),
    template: '<KeepAlive><DirectorDashboard v-if="active" :branch-id="1" /></KeepAlive>',
  } : DirectorDashboard, {
    props: cached ? {} : { branchId: 1 },
    global: { stubs: {
      teleport: true, OperationsQuickStart: true, TodayProgressCard: true, RecentSubstitutesCard: true,
      TeacherAssessmentFillRateCard: true, PaymentSlipModal: true,
      BlurFade: { template: '<div><slot /></div>' },
      NumberTicker: { props: ['value'], template: '<span>{{ value }}</span>' },
    } },
  });
  await flushPromises();
}

beforeEach(() => {
  localStorage.clear();
  sessionStorage.clear();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date('2026-11-12T04:00:00Z'));
});
afterEach(() => {
  settleConfirm(false);
  view?.unmount();
  view = null;
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

describe('director payment notice review', () => {
  const tuition = () => reply([{ id: 11, student_id: 91, student_name: '測試學生', payment_status: 'unpaid', alert_type: 'unpaid' }]);
  const preview = { total_amount: 3600, student_name: '測試學生', parent_line_bound: 2, delivery_snapshot: 'server-version' };
  const clickSend = async () => {
    await view.get('button[role="tab"][aria-selected="false"]').trigger('keydown', { key: 'Enter' });
    await flushPromises();
    await view.findAll('.director-payment-row button').find(el => el.text() === '傳給家長').trigger('click');
  };

  it.each(['preview', 'send'])('unlocks a kept dashboard without letting its late %s clear the new prompt', async (stage) => {
    vi.stubGlobal('alert', vi.fn());
    const old = pause();
    const next = pause();
    let count = 0;
    await open({
      tuition,
      91: () => ++count > 1 ? next.pending : stage === 'preview' ? old.pending : reply(preview),
      send: () => old.pending,
    }, true);
    await clickSend();
    await flushPromises();
    if (stage === 'send') settleConfirm(true);
    await flushPromises();
    await view.setData({ active: false });
    await view.setData({ active: true });
    await flushPromises();
    const send = () => view.findAll('.director-payment-row button').find(el => el.text() === '傳給家長');
    expect(send().element.disabled).toBe(false);
    await send().trigger('click');
    await flushPromises();
    expect(count).toBe(2);
    old.resume(reply(stage === 'preview' ? preview : { sent: 2, bound: 2 }));
    await flushPromises();
    expect(send().element.disabled).toBe(true);
    expect(confirmState.value).toBeNull();
    expect(view.find('[data-testid="payment-delivery-result"]').exists()).toBe(false);
    expect(alert).not.toHaveBeenCalled();
    next.resume(reply(preview));
    await flushPromises();
    expect(confirmState.value?.message).toContain('3,600');
    settleConfirm(false);
    await flushPromises();
    expect(send().element.disabled).toBe(false);
  });

  it('does not copy a late notice after leaving and returning to the same dashboard', async () => {
    const message = pause();
    const writeText = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal('navigator', { clipboard: { writeText }, userAgent: navigator.userAgent });
    vi.stubGlobal('alert', vi.fn());
    const request = vi.fn(() => message.pending);
    await open({ tuition, 91: request }, true);
    await view.get('button[role="tab"][aria-selected="false"]').trigger('keydown', { key: 'Enter' });
    await flushPromises();
    await view.findAll('.director-payment-row button').find(el => el.text() === '複製通知').trigger('click');
    expect(request).toHaveBeenCalledTimes(1);
    await view.setData({ active: false });
    await view.setData({ active: true });
    message.resume(reply({ message: '先前的通知' }));
    await flushPromises();
    expect(writeText).not.toHaveBeenCalled();
    expect(alert).not.toHaveBeenCalled();
  });

  it('shows both routes and counts each guardian once before sending a notice', async () => {
    const routes = { ...preview, parent_line_bound: 1, recipient_count: 2,
      delivery_channels: { telegram: 1, line: 1 } };
    await open({ tuition, 91: () => reply(routes), send: () => reply({ sent: 2, bound: 2 }) });
    await clickSend();
    await flushPromises();
    expect(confirmState.value?.message).toContain('2 位已驗證家長（Telegram 1 位、LINE 1 位）');
    settleConfirm(true);
    await flushPromises();
    expect(view.text()).toContain('已傳給 2 位家長');
  });

  it('reviews the full notice and eligible recipients, posting only its opaque version', async () => {
    vi.stubGlobal('alert', vi.fn());
    await open({ tuition, 91: () => reply(preview), send: () => reply({ sent: 2, bound: 2 }) });
    await clickSend();
    await flushPromises();
    expect(confirmState.value?.message).toContain('3,600');
    expect(confirmState.value?.message).toContain('2 位');
    expect(fetch.mock.calls.some(([url]) => url.endsWith('/91/send'))).toBe(false);
    settleConfirm(true);
    await flushPromises();
    const posts = fetch.mock.calls.filter(([url]) => url.endsWith('/91/send'));
    expect(posts).toHaveLength(1);
    expect(JSON.parse(posts[0][1].body)).toEqual({ snapshot: 'server-version' });
    expect(alert).not.toHaveBeenCalled();
    const result = view.get('[data-testid="payment-delivery-result"]');
    expect(result.text()).toContain('已傳給 2 位家長');
    expect(result.attributes('role')).toBe('status');
    await result.get('button').trigger('click');
    expect(view.find('[data-testid="payment-delivery-result"]').exists()).toBe(false);
  });

  it('closes the open confirmation on a campus change and never posts its previous version', async () => {
    await open({ tuition, 91: () => reply(preview) });
    await clickSend();
    await flushPromises();
    expect(confirmState.value).toBeTruthy();
    await view.setProps({ branchId: 2 });
    await flushPromises();
    expect(confirmState.value).toBeNull();
    settleConfirm(true);
    await flushPromises();
    expect(fetch.mock.calls.some(([url]) => url.endsWith('/91/send'))).toBe(false);
  });

  it('presents the explanation for a shared estimate before asking for consent', async () => {
    vi.stubGlobal('alert', vi.fn());
    await open({ tuition, 91: () => reply({ message: '共用課待確認，請至帳務中心。' }, false) });
    await clickSend();
    await flushPromises();
    expect(confirmState.value).toBeNull();
    expect(alert).not.toHaveBeenCalled();
    const result = view.get('[data-testid="payment-delivery-result"]');
    expect(result.text()).toContain('共用課待確認，請至帳務中心。');
    expect(result.attributes('role')).toBe('alert');
    expect(fetch.mock.calls.some(([url]) => url.endsWith('/91/send'))).toBe(false);
    await view.setProps({ branchId: 2 });
    await flushPromises();
    expect(view.find('[data-testid="payment-delivery-result"]').exists()).toBe(false);
  });
});

describe('director home and the work behind each count', () => {
  it('starts the next source when a slot opens even if trust is still pending', async () => {
    const trust = pause();
    await open({ 'operations-trust': () => trust.pending, 'p2-review': () => reply({ data: reviews }) });
    expect(reads).toContainEqual(['p2-review', 1]);
    trust.resume(reply({}, false));
    await flushPromises();
    expect(view.text()).toContain('重疊的課要審');
    expect(view.get('.director-state[role="alert"]').text()).toContain('課表正確度');
  });

  it('never invents a perfect score from an incomplete decision center', async () => {
    await open({ 'operations-trust': () => reply({ data: { decision_center: {} } }) });
    expect(view.text()).not.toContain('100/100');
    expect(view.text()).not.toContain(clearDay);
    expect(view.get('.director-state[role="alert"]').text()).toContain('課表正確度');
  });

  // #6894: one routine to-do used to read as a red 45/100, which a director took for a mistake of their own.
  it('counts routine to-dos instead of scoring them, and names the course to open', async () => {
    const person = { student_class_id: 81, student_id: 91, student_name: '合成學生', subject_name: '數學', remaining_sessions: 3, why: '還有剩餘堂數，但沒有排未來的課' };
    const center = (decisions) => ({ data: { decision_center: { score: 45, max: 100, status: 'red', headline: '有例行待辦。', critical_count: 0, warning_count: decisions.length, decisions } } });
    const stranded = { key: 'stranded_paid', severity: 'warning', target: 'course-mgmt', title: '3 堂還有剩餘，但沒有排未來的課', why: '家長可能會來問。', next_step: '補固定時段。', action_label: '打開名單處理', has_drilldown: true, people_total: 1, people: [person] };
    await open({ 'operations-trust': () => reply(center([stranded])) });
    const card = view.get('.director-trust-note');
    expect(card.text()).not.toContain('/100');
    expect(card.get('summary strong').text()).toBe('1 件待處理');
    expect(card.get('summary strong').classes()).toEqual(expect.arrayContaining(['director-trust-note__count--neutral']));
    expect(card.html()).not.toContain('director-trust-note__score--red');
    expect(card.get('h3').text()).toBe('合成學生（數學）：還有堂數，沒排未來的課');
    // One student: the button is on the card, no list to open first.
    const go = card.findAll('article button').filter(button => button.text().includes('合成學生'));
    expect(go).toHaveLength(1);
    expect(go[0].text()).toContain('數學 · 剩 3 堂');
    expect(go[0].element.closest('details details')).toBeNull();
    await go[0].trigger('click');
    expect(view.emitted('navigate').at(-1)).toEqual([{ target: 'course-mgmt' }]);
    expect(JSON.parse(sessionStorage.getItem('alltrue_ops_trust_focus'))).toMatchObject({ student_id: 91, student_name: '合成學生', decision_key: 'stranded_paid' });
    view.unmount();

    // Two courses of one student: the button names both.
    await open({ 'operations-trust': () => reply(center([{ ...stranded, people: [person, { ...person, student_class_id: 82, subject_name: '英文', remaining_sessions: 5 }] }])) });
    expect(view.get('.director-trust-note article button').text()).toContain('數學 · 剩 3 堂');
    expect(view.get('.director-trust-note article button').text()).toContain('英文 · 剩 5 堂');
    view.unmount();

    await open({ 'operations-trust': () => reply(center([stranded, { key: 'calendar_duplicate', severity: 'warning', target: 'duplicate-review', title: '偵測到 1 組跨約重複堂', why: 'x', next_step: 'y', action_label: '去審核重疊課', has_drilldown: false, people: [] }])) });
    expect(view.get('.director-trust-note summary strong').text()).toBe('2 件待處理');
    expect(view.get('.director-trust-note summary strong').classes()).toEqual(expect.arrayContaining(['director-trust-note__count--warn']));
  });

  it('keeps the current campus in the review list even if the previous request finishes last', async () => {
    const first = pause();
    let requests = 0;
    await open();
    vi.stubGlobal('fetch', async () => ++requests === 1 ? first.pending : reply(atRest(2)['p2-review']));
    const list = useDuplicateReview();
    const old = list.load({ campusId: 1 });
    await list.load({ campusId: 2 });
    first.resume(reply({ data: reviews }));
    await old;
    expect(list.groups.value).toEqual([]);
    expect(list.total.value).toBe(0);
    expect(list.error.value).toBe('');
  });

  it.each([null, -1, '1', 1.5])('does not display invalid totals as known work (%s)', async (total) => {
    await open({ 'ended-sessions': () => reply({ meta: { total } }) });
    expect(view.get('.director-state[role="alert"]').text()).toContain('待補點名');
    expect(view.text()).not.toContain(clearDay);
  });

  it('shows server counts and reads the same campus endpoints after URL assembly', async () => {
    const data = Array.from({ length: 100 }, (_, n) => ({ id: n + 1, session_date: '2026-11-11' }));
    await open({
      'learning-records': () => reply({ data, total: 211 }),
      count: () => reply({ notifications_unread: 7 }),
    });
    const counts = view.findAll('.director-task__action').map(button => button.text());
    expect(counts).toEqual(expect.arrayContaining(['評量要審211', '新通知7']));
    const paths = vi.mocked(fetch).mock.calls.map(([url]) => new URL(url, 'https://example.invalid'));
    for (const tail of ['/v1/action-inbox/count', '/v1/director/today-sessions', '/v1/learning-records']) {
      const urls = paths.filter(u => u.pathname.endsWith(tail));
      expect(urls.map(u => u.searchParams.get('branch_id'))).toEqual(['1']);
    }
    expect(paths.some(u => u.pathname.endsWith('/v1/class-sessions'))).toBe(false);
  });

  it('can rely on the original explicit unread total but not a missing fallback', async () => {
    let fallback = { data: [], unread_count: 3 };
    await open({ notifications: () => reply(fallback), count: () => reply({}, false) });
    expect(view.get('.director-task__count').text()).toBe('3');
    fallback = { data: [] };
    await view.get('button[aria-label="重新整理"]').trigger('click');
    await flushPromises();
    expect(view.text()).not.toContain(clearDay);
    expect(view.get('.director-state[role="alert"]').text()).toContain('通知');
    expect(view.get('[data-testid="kpi-notifications"]').text()).toContain('尚未確認');
  });

  it('uses only active-campus leave requests', async () => {
    await open({ 'exception-workflows': () => reply({ data: [{ id: 7, campus_id: 2, status: 'open' }] }) });
    expect(view.get('.director-state[role="alert"]').text()).toContain('家長請假');
    expect(view.find('.director-task__action').exists()).toBe(false);
  });

  it.each([true, false])('keeps a late decision result out of another campus (accepted=%s)', async (accepted) => {
    const slow = pause();
    const decision = vi.fn(() => slow.pending);
    await open({
      'exception-workflows': branch => reply({ data: [{ id: branch * 10, campus_id: branch, status: 'open', student_class: { schedule_mode: 'date' } }] }),
      waive: decision,
    });
    await view.get('.director-task__action').trigger('click');
    await flushPromises();
    await view.get('#exception-workflow-10 .button--quiet').trigger('click');
    await view.get('.director-modal__actions .button--primary').trigger('click');
    expect(decision).toHaveBeenCalledTimes(1);
    await view.setProps({ branchId: 2 });
    await flushPromises();
    await view.get('#exception-workflow-20 .button--quiet').trigger('click');
    await view.get('.director-modal textarea').setValue('第二分校草稿');
    const count = reads.length;
    slow.resume(reply({ message: '第一分校回應' }, accepted));
    await flushPromises();
    expect(view.find('.director-toast').exists()).toBe(false);
    expect(view.get('.director-modal textarea').element.value).toBe('第二分校草稿');
    expect(view.text()).not.toContain('第一分校回應');
    expect(reads.length).toBe(count);
    expect(decision).toHaveBeenCalledTimes(1);
  });

  it('does not apply a late evaluation or copy a late notice after switching campuses', async () => {
    const evaluation = pause();
    const approve = vi.fn(() => evaluation.pending);
    const message = pause();
    const notice = vi.fn(() => message.pending);
    const writeText = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal('navigator', { clipboard: { writeText }, userAgent: navigator.userAgent });
    vi.stubGlobal('alert', vi.fn());
    vi.stubGlobal('confirm', vi.fn(() => true));
    await open({
      'exception-workflows': b => reply({ data: [{ id: b * 10, campus_id: b, status: 'open' }] }),
      'learning-records': b => reply({ data: [{ id: b, student_name: '評量' + b }], total: 1 }),
      tuition: b => reply([{ id: b, student_id: 91, student_name: '練習', alert_type: 'unpaid' }]),
      approve, 91: notice,
    });
    await view.get('.director-task__action').trigger('click');
    await flushPromises();
    await view.get('.director-evaluation-row .button--primary').trigger('click');
    await view.findAll('.director-payment-row button').find(el => el.text() === '複製通知').trigger('click');
    expect(approve).toHaveBeenCalledTimes(1);
    expect(notice).toHaveBeenCalledTimes(1);
    await view.setProps({ branchId: 2 });
    await flushPromises();
    const count = reads.length;
    evaluation.resume(reply({}));
    message.resume(reply({ message: '前一分校通知' }));
    await flushPromises();
    expect(writeText).not.toHaveBeenCalled();
    expect(alert).not.toHaveBeenCalled();
    expect(view.get('.director-evaluation-row').text()).toContain('評量2');
    expect(reads.length).toBe(count);
  });

  it('cancels outstanding reads on a switch without depending on cancellation', async () => {
    const slow = pause();
    await open({ 'today-sessions': b => b === 1 ? slow.pending : reply(atRest(b)['today-sessions']) });
    const signal = fetch.mock.calls.find(([url]) => String(url).includes('today-sessions'))[1].signal;
    expect(signal.aborted).toBe(false);
    await view.setProps({ branchId: 2 });
    await flushPromises();
    expect(signal.aborted).toBe(true);
    slow.resume(reply({}, false));
    await flushPromises();
    expect(view.text()).toContain(clearDay);
    expect(view.find('.director-state[role="alert"]').exists()).toBe(false);
  });

  it('keeps the existing confirmation in the same campus and reads the list just once afterwards', async () => {
    const decision = vi.fn(() => reply({ data: {} }));
    await open({
      'exception-workflows': () => reply({ data: decision.mock.calls.length ? [] : [{ id: 10, campus_id: 1, status: 'open', student_class: { schedule_mode: 'date' } }] }),
      waive: decision,
    });
    await view.get('.director-task__action').trigger('click');
    await flushPromises();
    await view.get('#exception-workflow-10 .button--quiet').trigger('click');
    expect(decision).not.toHaveBeenCalled();
    await view.get('.director-modal__actions .button--primary').trigger('click');
    await flushPromises();
    expect(decision).toHaveBeenCalledTimes(1);
    expect(view.get('.director-toast').text()).toContain('請假已核准');
    expect(view.find('#exception-workflow-10').exists()).toBe(false);
    expect(reads.filter(([name]) => name === 'exception-workflows')).toHaveLength(2);
  });

  it('refreshes the Taipei day even if this dashboard stayed mounted overnight', async () => {
    let date = '2026-11-12';
    await open({ 'today-sessions': () => reply({ ...atRest(1)['today-sessions'], date }) });
    expect(view.get('.director-workbench-v2__updated').text()).toContain('2026/11/12 (四)');
    vi.setSystemTime(new Date('2026-11-12T16:01:00Z'));
    date = '2026-11-13';
    await view.get('button[aria-label="重新整理"]').trigger('click');
    await flushPromises();
    expect(view.get('.director-workbench-v2__updated').text()).toContain('2026/11/13 (五)');
    expect(view.get('.director-workbench-v2__updated').text()).toContain('00:01');
    expect(view.text()).toContain(clearDay);
  });

  it('does not declare a fresh zero when the day changed during the read', async () => {
    const late = pause();
    await open({ 'p2-review': () => late.pending });
    vi.setSystemTime(new Date('2026-11-12T16:01:00Z'));
    late.resume(reply(atRest(1)['p2-review']));
    await flushPromises();
    expect(view.text()).not.toContain(clearDay);
    expect(view.get('.director-state[role="alert"]').text()).toContain('再試一次');
  });

  it('keeps known work and allows retry when another source times out', async () => {
    vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] });
    vi.setSystemTime(new Date('2026-11-12T04:00:00Z'));
    await open({
      'p2-review': () => reply({ data: reviews }),
      summary: (_branch, signal) => new Promise((_, reject) => {
        signal.addEventListener('abort', () => reject(new Error('timeout')), { once: true });
      }),
    });
    expect(view.text()).not.toContain(clearDay);
    expect(view.find('.director-state[role="alert"]').exists()).toBe(false);
    await vi.advanceTimersByTimeAsync(15000);
    await flushPromises();
    expect(view.get('.director-state[role="alert"]').text()).toContain('課表回報');
    expect(view.get('.director-task__action').text()).toContain('重疊的課要審');
    expect(view.get('.director-state[role="alert"] button').element.disabled).toBe(false);
  });

  it('opens the AI tab of 個人中心 from the home page', async () => {
    await open({ security: () => reply({ data: { mcp: { eligible: true } } }) });
    await view.get('[data-testid="ai-connect-entry"]').trigger('click');
    expect(view.emitted('navigate')).toEqual([[{ target: 'profile', section: 'ai' }]]);
    const app = readFileSync('src/App.vue', 'utf8');
    expect(app).toContain("target === 'profile' && ['notifications', 'ai'].includes(section)"); // the shell honours that section
  });

  it('only confirms an empty day once every task source has answered', async () => {
    const late = pause();
    await open({ 'p2-review': () => late.pending });
    expect(view.text()).not.toContain(clearDay);
    late.resume(reply(atRest(1)['p2-review']));
    await flushPromises();
    expect(view.text()).toContain(clearDay);
    expect(reads.map(([key]) => key).sort()).toEqual(Object.keys(atRest(1)).sort());
  });

  it.each([{ data: reviews }, reviews])('opens exactly the groups shown on the review page', async (payload) => {
    await open({ 'p2-review': () => reply(payload) });
    const list = useDuplicateReview();
    await list.load({ campusId: 1 });
    expect(list.pendingCount.value).toBe(2);
    const task = view.get('.director-task--warning button');
    expect(task.text()).toContain('重疊的課要審');
    expect(task.get('.director-task__count').text()).toBe(String(list.pendingCount.value));
    await task.trigger('click');
    expect(view.emitted('navigate').at(-1)[0]).toMatchObject({ target: 'duplicate-review' });
  });

  it.each(['today-sessions', 'tuition', 'exception-workflows', 'learning-records', 'ended-sessions', 'summary', 'p2-review'])(
    '%s unavailable or missing is different from zero', async (source) => {
      let attempt = 0;
      await open({ [source]: () => ++attempt === 1 ? reply({}, false) : reply({}) });
      for (const n of [1, 2]) {
        expect(view.text()).not.toContain(clearDay);
        expect(view.get('.director-state[role="alert"]').text()).toContain('再試一次');
        if (n === 1) {
          await view.get('.director-state[role="alert"] button').trigger('click');
          await flushPromises();
        }
      }
      expect(attempt).toBe(2);
    },
  );

  it('preserves known work beside a failed source and allows a clean retry', async () => {
    let available = false;
    await open({ 'p2-review': () => reply({ data: reviews }), 'today-sessions': () => available ? reply(atRest(1)['today-sessions']) : reply({}, false) });
    expect(view.text()).toContain('重疊的課要審');
    const alert = view.get('.director-state[role="alert"]');
    expect(alert.text()).toContain('今日課表');
    available = true;
    await alert.get('button').trigger('click');
    await flushPromises();
    expect(view.find('.director-state[role="alert"]').exists()).toBe(false);
    expect(view.text()).toContain('重疊的課要審');
  });

  it('does not count an inconsistent envelope as an empty review', async () => {
    await open({ 'p2-review': () => reply({ data: { groups: [], total: 2 } }) });
    expect(view.text()).not.toContain(clearDay);
    const list = useDuplicateReview();
    await list.load({ campusId: 1 });
    expect(list.error.value).toBeTruthy();
  });

  it.each(['p2-review', 'summary', 'learning-records', 'ended-sessions', 'tuition', 'exception-workflows'])(
    'ignores a previous campus response from %s including after a return', async (source) => {
      const response = {
        'p2-review': { data: reviews },
        summary: { pending: 3 },
        tuition: [{ id: 9, student_name: '前一分校', alert_type: 'unpaid' }],
        'learning-records': { data: [{ id: 10 }], total: 1 },
        'ended-sessions': { meta: { total: 1 } },
        'exception-workflows': { data: [{ id: 12, status: 'open' }] },
      };
      const first = pause();
      let calls = 0;
      await open({ [source]: (b) => ++calls === 1 ? first.pending : reply(atRest(b)[source]) });
      expect(calls).toBe(1);
      for (const branchId of [2, 1]) {
        await view.setProps({ branchId });
        await flushPromises();
        expect(view.text()).toContain(clearDay);
      }
      first.resume(reply(response[source]));
      await flushPromises();
      expect(view.text()).toContain(clearDay);
      expect(view.find('.director-task__action').exists()).toBe(false);
      expect(calls).toBe(3);
    },
  );
});
