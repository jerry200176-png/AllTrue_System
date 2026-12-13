import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import DirectorDashboard from '../../pages/DirectorDashboard.vue';
import { useDuplicateReview } from '../../composables/useDuplicateReview.js';

const clearDay = '今天沒有需要主任處理的事';
const reviews = { groups: [{ id: 'pair-a' }, { id: 'pair-b', manual_review: true }], total: 2 };
const reply = (data, ok = true) => ({ ok, status: ok ? 200 : 503, json: async () => data });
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
    'p2-review': { data: { groups: [], total: 0 } },
  };
}

let view;
let reads;
async function open(overrides = {}) {
  reads = [];
  vi.stubGlobal('fetch', vi.fn(async (url, options) => {
    const { pathname, searchParams } = new URL(url, 'https://example.invalid');
    const source = pathname.split('/').at(-1);
    if ((options?.method ?? 'GET') !== 'GET') return overrides[source]?.() ?? reply({ ok: true });
    const branch = Number(searchParams.get('branch_id') ?? searchParams.get('campus_id'));
    reads.push([source, branch]);
    return overrides[source]?.(branch, options?.signal) ?? reply(atRest(branch)[source]);
  }));
  view = mount(DirectorDashboard, {
    props: { branchId: 1 },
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
  view?.unmount();
  view = null;
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

describe('director home and the work behind each count', () => {
  it('separates all nine lessons from the five eligible for roll call and the three settled', async () => {
    const statuses = ['scheduled', 'completed', 'projected', 'leave', 'absent', 'scheduled', 'leave_requested', 'rescheduled', 'suspended'];
    const data = statuses.map((status, index) => ({
      id: status === 'projected' ? null : index + 1, student_class_id: index + 1, status, ended_unmarked: false, start_time: '10:00', end_time: '11:00',
    }));
    await open({ 'today-sessions': b => reply({ ...atRest(b)['today-sessions'], data: b === 1 ? data : [] }) });
    const hero = () => view.get('[data-testid="director-hero"]');
    expect(hero().get('[data-testid="hero-total"]').text()).toBe('9堂');
    expect(hero().text()).toContain('點名已處理 3 / 5');
    expect(hero().text()).toContain('還有 2 堂沒點名');
    const progress = hero().get('[role="progressbar"]');
    expect(progress.attributes('aria-valuenow')).toBe('3');
    expect(progress.attributes('aria-valuemax')).toBe('5');
    expect(progress.attributes('aria-valuetext')).toBe('正式 5 堂，已處理 3 堂');
    await hero().get('button').trigger('click');
    expect(view.emitted('navigate').at(-1)).toEqual([{ target: 'attendance' }]);
    await view.setProps({ branchId: 2 });
    await flushPromises();
    expect(hero().find('[role="progressbar"]').exists()).toBe(false);
    expect(hero().text()).not.toContain('3 / 5');
    expect(hero().text()).toContain('今天沒有課');
    expect(reads.filter(([type]) => type === 'today-sessions').map(([, branch]) => branch)).toEqual([1, 2]);
  });

  it('counts an ended lesson without a live sign-in just once, even when the course already says completed', async () => {
    const data = ['scheduled', 'completed', 'absent', 'attended', 'leave', 'scheduled'].map((status, index) => ({
      id: index + 3, student_class_id: index + 20, status, start_time: '06:00', end_time: '07:00',
      ended_unmarked: index < 3,
    }));
    await open({
      'today-sessions': b => reply({ ...atRest(b)['today-sessions'], data }),
      'ended-sessions': () => reply({ meta: { total: 11 } }),
    });
    const hero = view.get('[data-testid="director-hero"]');
    expect(hero.get('[data-testid="hero-total"]').text()).toBe('6堂');
    expect(hero.text()).toContain('點名已處理 2 / 6');
    expect(hero.get('[data-testid="hero-marked"]').text()).toBe('還有 4 堂沒點名，其中 3 堂已結束待補登');
    expect(hero.get('[role="progressbar"]').attributes('aria-valuenow')).toBe('2');
    expect(reads.filter(([type]) => type === 'today-sessions')).toHaveLength(1);
  });

  it('does not claim completion when only the course status is available from an older server', async () => {
    const data = [{ id: 7, student_class_id: 3, status: 'completed', start_time: '08:00', end_time: '09:00' }];
    await open({ 'today-sessions': b => reply({ ...atRest(b)['today-sessions'], data }) });
    const hero = view.get('[data-testid="director-hero"]');
    expect(hero.text()).toContain('課表已註記 1 / 1');
    expect(hero.get('[role="progressbar"]').attributes('aria-valuetext')).toBe('正式 1 堂，課表已註記 1 堂');
    expect(hero.text()).toContain('請另核對待補點名');
    expect(hero.text()).not.toContain('點名已處理完畢');
    expect(hero.get('button').text()).toBe('查看點名');
    expect(view.text()).not.toContain(clearDay);
    expect(view.text()).toContain('還有課程要核對');
  });

  it.each([['projected', true], ['leave', true], ['attended', 'false'], ['absent', null]])(
    'rejects an inconsistent %s lesson with ended_unmarked %j',
    async (status, ended_unmarked) => {
      const data = [{ id: status === 'projected' ? null : 1, student_class_id: 8, status, ended_unmarked, start_time: '08:00', end_time: '09:00' }];
      await open({ 'today-sessions': b => reply({ ...atRest(b)['today-sessions'], data }) });
      const hero = view.get('[data-testid="director-hero"]');
      expect(hero.get('[data-testid="hero-marked"]').text()).toBe('今日課表暫時無法載入');
      expect(hero.find('[role="progressbar"]').exists()).toBe(false);
    },
  );

  it('keeps the teaching day distinct from the overlapping multi-day queue', async () => {
    const data = [{ id: 7, student_class_id: 3, status: 'completed', ended_unmarked: true, start_time: '08:00', end_time: '09:00' }];
    await open({
      'today-sessions': b => reply({ ...atRest(b)['today-sessions'], data }),
      'ended-sessions': () => reply({ meta: { total: 11 } }),
    });
    const actions = view.findAll('.director-task__action').map(row => row.text().trim());
    expect(actions).toHaveLength(2);
    expect(actions).toContain('今天待點名1');
    expect(actions).toContain('待補點名（含前 7 天）11');
    expect(view.text()).not.toContain(clearDay);
  });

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
