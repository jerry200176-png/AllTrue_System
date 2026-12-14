import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import DirectorDashboard from '../../pages/DirectorDashboard.vue';

const clearDay = '今天沒有需要主任處理的事';
const reply = (data, ok = true) => ({ ok, status: ok ? 200 : 503, json: async () => data });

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

describe('director roll call progress', () => {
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
    expect(view.get('.director-task__action').text()).toBe('核對待補點名');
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
});
