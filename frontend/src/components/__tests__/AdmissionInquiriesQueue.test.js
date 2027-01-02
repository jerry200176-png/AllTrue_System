import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import AdmissionInquiriesPage from '../../pages/AdmissionInquiriesPage.vue';

const row = (id, campus = 1, status = 'new') => ({
  id, campus_id: campus, status, student_name: '測試' + id, subject: '英文',
  parent_phone: '******1234', next_action: 'contact', preferred_slots: [], history: [],
});
const response = data => ({ ok: true, json: async () => data });
const delayed = () => {
  let done, fail;
  const promise = new Promise((resolve, reject) => { done = resolve; fail = reject; });
  return { promise, done: data => done(response(data)), fail: () => fail(new Error('讀取失敗')) };
};
let wrapper;
const button = name => wrapper.findAll('button').find(b => b.text().includes(name));
const list = (data, extra = {}) => response({ data, total: data.length, current_page: 1, last_page: 1, ...extra });

async function show(route) {
  vi.stubGlobal('fetch', vi.fn(async (url, opts) => {
    const parsed = new URL(url, 'http://localhost');
    const path = parsed.pathname.split('/api/v1/').at(-1);
    const result = route(path, parsed.searchParams, opts);
    if (result) return result;
    if (path === 'teachers') return response([]);
    if (path === 'trial-holds') return response({ data: [] });
    throw new Error('未預期的測試請求 ' + path);
  }));
  wrapper = mount(AdmissionInquiriesPage, { props: { branchId: 1, token: 'test', enabled: true } });
  await flushPromises();
}
afterEach(() => { wrapper?.unmount(); wrapper = null; vi.unstubAllGlobals(); vi.useRealTimers(); });

describe('分校問班（#6223）', () => {
  async function chooseFrom(count) {
    const calls = [];
    const day = '2026-12-14';
    const item = (id) => ({ ...row(id), owner_id: null, follow_up_at: id === 1 ? '2026-12-13T16:00:00Z' : null });
    await show((path, query, opts) => {
      expect(opts?.method ?? 'GET').toBe('GET');
      if (path !== 'admission-inquiries') {
        if (path.startsWith('admission-inquiries/')) return response(item(Number(path.split('/')[1])));
        return;
      }
      const work = query.get('work') ?? '';
      calls.push([work, query.get('page') || '1']);
      return list(work === 'due' ? [item(1)] : Array.from({ length: Math.min(50, count) }, (_, i) => item(count - i)), {
        total: work === 'due' ? 1 : count, last_page: work === 'due' ? 1 : Math.ceil(count / 50), per_page: 50,
        work_filter: work, follow_up_through: day, summary: { due: 1, unclaimed: count, this_week: 8 },
      });
    });
    const pick = async kind => {
      await wrapper.get('button.' + kind).trigger('click');
      await flushPromises();
    };
    return { calls, pick };
  }

  it('opens the 151st inquiry without requesting intervening pages', async () => {
    const { calls, pick } = await chooseFrom(151);
    expect(wrapper.findAll('.admission-rows button')).toHaveLength(50);
    expect(wrapper.get('.admission-detail h2').text()).toBe('測試151');
    await pick('urgent');
    expect(wrapper.get('button.urgent').attributes('aria-pressed')).toBe('true');
    expect(wrapper.get('.admission-detail h2').text()).toBe('測試1');
    expect(wrapper.get('.admission-queue .today').text()).toBe('今日需追蹤');
    expect(wrapper.find('.admission-pages').exists()).toBe(false);
    expect(wrapper.text()).toContain('本週新問班 8 筆');
    expect(wrapper.text()).toContain('151 筆待認領');
    expect(calls).toEqual([['', '1'], ['due', '1']]);
  });

  it('switches between overlapping views and returns to the full queue on the second click', async () => {
    const { calls, pick } = await chooseFrom(8);
    await pick('urgent');
    expect(wrapper.findAll('.admission-rows button')).toHaveLength(1);
    await pick('unassigned');
    expect(wrapper.findAll('.admission-rows button')).toHaveLength(8);
    expect(wrapper.get('button.urgent').attributes('aria-pressed')).toBe('false');
    expect(wrapper.get('button.unassigned').attributes('aria-pressed')).toBe('true');
    expect(wrapper.get('.admission-detail h2').text()).toBe('測試1');
    await pick('unassigned');
    expect(calls).toEqual([['', '1'], ['due', '1'], ['unclaimed', '1'], ['', '1']]);
    expect(wrapper.get('button.unassigned').attributes('aria-pressed')).toBe('false');
  });

  it.each([
    ['server ignores work', { work_filter: '' }],
    ['bad count', { total: 2 }],
    ['wrong day', { follow_up_through: '2026-02-30' }],
    ['missing day', { follow_up_through: null }],
    ['closed inquiry', { data: [{ ...row(8, 1, 'lost'), follow_up_at: '2026-12-14' }] }],
    ['unknown status', { data: [{ ...row(8, 1, 'unverified'), follow_up_at: '2026-12-14' }] }],
    ['duplicate row', { data: [8, 8].map(id => ({ ...row(id), follow_up_at: '2026-12-14' })), total: 2, summary: { due: 2, unclaimed: 2 } }],
    ['wrong page', { current_page: 2, last_page: 2, per_page: 1, total: 2, summary: { due: 2, unclaimed: 2 } }],
    ['invalid id', { data: [{ ...row([8]), follow_up_at: '2026-12-14' }] }],
    ['not due', { data: [{ ...row(8), follow_up_at: '2026-12-15' }] }],
  ])('does not offer an unrelated detail when the %s', async (_label, bad) => {
    const details = [];
    const marked = { ...row(8), follow_up_at: '2026-12-14' };
    await show((path, query) => {
      if (path === 'admission-inquiries') {
        const work = query.get('work') ?? '';
        return list([marked], {
          per_page: 50, work_filter: work, follow_up_through: '2026-12-14',
          summary: { this_week: 1, unclaimed: 1, due: 1 }, ...(work ? bad : {}),
        });
      }
      if (path.startsWith('admission-inquiries/')) { details.push(path); return response(marked); }
    });
    await wrapper.get('button.urgent').trigger('click');
    await flushPromises();
    expect(wrapper.get('[role="alert"]').text()).toContain('核對');
    expect(wrapper.find('.admission-detail h2').exists()).toBe(false);
    expect(details).toEqual(['admission-inquiries/8']);
    await button('查看全部詢問').trigger('click');
    await flushPromises();
    expect(wrapper.get('.admission-detail h2').text()).toBe('測試8');
  });

  it.each([
    { due: 5, unclaimed: 1 }, { due: 1, unclaimed: '1' }, { due: 1, unclaimed: -1 },
  ])('rejects an impossible workload instead of prompting the director with it (%j)', async summary => {
    await show(path => {
      if (path === 'admission-inquiries') return list([row(4)], { summary, work_filter: '', follow_up_through: '2026-12-14' });
    });
    expect(wrapper.get('[role="alert"]').text()).toContain('核對');
    expect(wrapper.find('.admission-stat-chip').exists()).toBe(false);
    expect(wrapper.find('.admission-detail').exists()).toBe(false);
  });

  it.each(['list', 'detail'])('keeps the selected inquiry stage when the %s changes', async changed => {
    const marked = { ...row(8), owner_id: null, follow_up_at: '2026-12-14' };
    const advanced = { ...marked, status: 'contacted' };
    let filtered = false;
    const requests = [];
    await show((path, query) => {
      if (path === 'admission-inquiries') {
        const work = query.get('work') || '';
        requests.push([work, query.get('status')]);
        filtered = work === 'due';
        return list([filtered && changed === 'list' ? advanced : marked], {
          work_filter: work, per_page: 50, follow_up_through: '2026-12-14', summary: { due: 1, unclaimed: 1 },
        });
      }
      if (path === 'admission-inquiries/8') return response(filtered ? advanced : marked);
    });
    await wrapper.get('#admission-status-filter').setValue('new');
    await flushPromises();
    await wrapper.get('button.urgent').trigger('click');
    await flushPromises();
    expect(requests.at(-1)).toEqual(['due', 'new']);
    expect(wrapper.get('[role="alert"]').text()).toMatch(changed === 'list' ? /核對/ : /條件已變更/);
    expect(wrapper.find('.admission-detail h2').exists()).toBe(false);
    expect(button('由我負責')).toBeUndefined();
  });

  it('does not offer work shortcuts on a previous server', async () => {
    await show((path) => {
      if (path === 'admission-inquiries') return list([row(12)], { summary: { due: 1, unclaimed: 1 } });
      if (path === 'admission-inquiries/12') return response(row(12));
    });
    expect(wrapper.find('button.urgent').exists()).toBe(false);
    expect(wrapper.find('button.unassigned').exists()).toBe(false);
    expect(wrapper.text()).toContain('1 筆需盡速聯絡');
    expect(wrapper.get('.admission-detail h2').text()).toBe('測試12');
  });

  it('discards an older lookup and a held detail after the director changes branches', async () => {
    const held = delayed(), old = delayed(), requests = [];
    const marked = (id, campus = 1) => ({ ...row(id, campus), owner_id: null, follow_up_at: '2026-12-13' });
    const payload = (work, id, campus = 1) => ({
      data: [marked(id, campus)], work_filter: work, total: 1, current_page: 1, last_page: 1, per_page: 50,
      follow_up_through: '2026-12-14', summary: { due: 1, unclaimed: 1, this_week: 1 },
    });
    let second = false;
    await show((path, query) => {
      if (path === 'admission-inquiries') {
        const work = query.get('work') || '';
        const campus = Number(query.get('campus_id'));
        requests.push([campus, work]);
        if (work === 'due' && !second) return old.promise;
        if (work === 'due') return response(payload(work, 8));
        return response(payload('', campus, campus));
      }
      if (path === 'admission-inquiries/8') return held.promise;
      if (path.startsWith('admission-inquiries/')) {
        const id = Number(path.split('/')[1]);
        return response(marked(id, id));
      }
    });
    await wrapper.get('button.urgent').trigger('click');
    await wrapper.setProps({ branchId: 2 });
    await flushPromises();
    old.done(payload('due', 10));
    await flushPromises();
    expect(wrapper.get('.admission-detail h2').text()).toBe('測試2');
    second = true;
    await wrapper.setProps({ branchId: 1 });
    await flushPromises();
    await wrapper.get('button.urgent').trigger('click');
    await flushPromises();
    await wrapper.setProps({ branchId: 2 });
    await flushPromises();
    held.done(marked(8));
    await flushPromises();
    expect(wrapper.get('.admission-detail h2').text()).toBe('測試2');
    expect(wrapper.get('button.urgent').attributes('aria-pressed')).toBe('false');
    expect(requests).toEqual([[1, ''], [1, 'due'], [2, ''], [1, ''], [1, 'due'], [2, '']]);
  });

  it('refreshes a view that just became empty without presenting the setup workflow', async () => {
    let listed = 0;
    const marked = { ...row(4), owner_id: null, follow_up_at: '2026-12-14' };
    await show((path, query) => {
      if (path === 'admission-inquiries') {
        const work = query.get('work') || '';
        const empty = work === 'due' && ++listed > 1;
        return list(empty ? [] : [marked], {
          per_page: 50, work_filter: work, follow_up_through: '2026-12-14',
          summary: { this_week: 1, due: empty ? 0 : 1, unclaimed: 1 },
        });
      }
      if (path === 'admission-inquiries/4') return response(marked);
    });
    await wrapper.get('button.urgent').trigger('click');
    await flushPromises();
    await button('重新整理').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('目前沒有符合篩選的待辦');
    expect(wrapper.text()).not.toContain('公開問班送出後');
    expect(wrapper.find('.admission-detail h2').exists()).toBe(false);
    expect(wrapper.get('button.urgent').attributes('aria-pressed')).toBe('true');
    await button('查看全部詢問').trigger('click');
    await flushPromises();
    expect(wrapper.get('.admission-detail h2').text()).toBe('測試4');
  });

  it('prevents an action if another colleague already claimed the inquiry before detail arrives', async () => {
    let selected = false;
    const item = { ...row(6), owner_id: null };
    await show((path, query) => {
      if (path === 'admission-inquiries') {
        const work = query.get('work') || '';
        selected = work === 'unclaimed';
        return list([item], { work_filter: work, per_page: 50, follow_up_through: '2026-12-14',
          summary: { this_week: 0, due: 0, unclaimed: 1 } });
      }
      if (path === 'admission-inquiries/6') return response({ ...item, owner_id: selected ? 42 : null });
    });
    await wrapper.get('button.unassigned').trigger('click');
    await flushPromises();
    expect(wrapper.get('[role="alert"]').text()).toContain('待辦條件已變更');
    expect(wrapper.find('.admission-detail h2').exists()).toBe(false);
    expect(button('由我負責')).toBeUndefined();
  });

  it('shows the week and all matches, preserves pagination and resets it when filtering', async () => {
    const requests = [];
    await show((path, params) => {
      if (path === 'admission-inquiries') {
        const page = Number(params.get('page') || 1);
        const status = params.get('status');
        requests.push([page, status, params.get('campus_id')]);
        return list(status ? [] : [row(page)], {
          current_page: page, total: status ? 0 : 51, last_page: status ? 1 : 2,
          summary: { this_week: 12, unclaimed: status ? 0 : 36, due: status ? 0 : 4 },
        });
      }
      if (path.startsWith('admission-inquiries/')) return response(row(Number(path.split('/')[1])));
    });
    expect(wrapper.text()).toContain('共 51 筆詢問');
    expect(wrapper.text()).toContain('本週新問班 12 筆');
    expect(wrapper.text()).toContain('36 筆待認領');
    expect(wrapper.text()).toContain('4 筆需盡速聯絡');
    await button('下一頁').trigger('click');
    await flushPromises();
    expect(wrapper.get('.admission-detail h2').text()).toBe('測試2');
    expect(button('下一頁').element.disabled).toBe(true);
    await wrapper.get('#admission-status-filter').setValue('lost');
    await flushPromises();
    expect(wrapper.text()).toContain('本週新問班 12 筆');
    expect(wrapper.text()).toContain('沒有「暫不繼續」的詢問');
    expect(wrapper.find('.admission-pages').exists()).toBe(false);
    await button('查看全部詢問').trigger('click');
    await flushPromises();
    expect(requests).toEqual([[1, null, '1'], [2, null, '1'], [1, 'lost', '1'], [1, null, '1']]);
  });

  it('round-trips Taipei midnight on the same date with a single refresh', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-12-13T16:05:00Z'));
    const data = { ...row(8), follow_up_at: '2026-12-13T16:00:00.000000Z', staff_notes: '已約好' };
    const writes = [];
    let details = 0;
    await show((path, params, opts) => {
      if (path === 'admission-inquiries') return list([data]);
      if (path === 'admission-inquiries/8') { details++; return response(data); }
      if (path.endsWith('/follow-up')) { writes.push(JSON.parse(opts.body)); return response({}); }
    });
    expect(wrapper.get('.admission-queue .today').text()).toBe('今日需追蹤');
    expect(wrapper.get('input[aria-label="下次追蹤日期"]').element.value).toBe('2026-12-14');
    await button('儲存追蹤').trigger('click');
    await flushPromises();
    expect(writes).toEqual([{ follow_up_at: '2026-12-14', staff_notes: '已約好' }]);
    expect(details).toBe(2);
  });

  it('ignores a stale list, a late detail, and a mismatched campus', async () => {
    const oldList = delayed(), oldDetail = delayed();
    await show((path, params) => {
      if (path === 'admission-inquiries') {
        return params.get('campus_id') === '1' ? oldList.promise : list([row(21, 2), row(22, 2), row(23, 2)]);
      }
      if (path.endsWith('/21')) return response(row(21, 2));
      if (path.endsWith('/22')) return oldDetail.promise;
      if (path.endsWith('/23')) return response(row(23, 2));
    });
    await wrapper.setProps({ branchId: 2 });
    await flushPromises();
    oldList.done({ data: [row(11)] });
    await flushPromises();
    expect(wrapper.text()).not.toContain('測試11');
    await wrapper.findAll('.admission-queue-item')[1].trigger('click');
    expect(wrapper.find('.admission-detail').exists()).toBe(false);
    await wrapper.findAll('.admission-queue-item')[2].trigger('click');
    oldDetail.done(row(22, 2));
    await flushPromises();
    expect(wrapper.get('.admission-detail h2').text()).toBe('測試23');
    await wrapper.setProps({ branchId: 3 });
    await flushPromises();
    expect(wrapper.get('[role="alert"]').text()).toContain('分校');
    expect(wrapper.find('.admission-queue-item').exists()).toBe(false);
    expect(wrapper.find('.admission-empty').exists()).toBe(false);
    await wrapper.setProps({ branchId: null });
    await flushPromises();
    expect(wrapper.find('.admission-detail').exists()).toBe(false);
  });

  it.each(['teachers', 'trial-holds'])('protects the trial picker from late %s responses', async step => {
    const late = delayed();
    let old = true;
    await show((path, params) => {
      if (path === 'admission-inquiries') {
        const campus = Number(params.get('campus_id'));
        return list([row(campus, campus, 'contacted')]);
      }
      if (path.startsWith('admission-inquiries/')) {
        const campus = Number(path.split('/')[1]);
        return response(row(campus, campus, 'contacted'));
      }
      if (path === step && old) { old = false; return late.promise; }
      if (path === 'teachers') return response([{ id: 10, name: '新分校老師' }]);
      if (path === 'trial-holds') return response({ data: [{ id: 20, campus_id: 2, teacher_name: '新暫留' }] });
    });
    await wrapper.setProps({ branchId: 2 });
    await flushPromises();
    late.done(step === 'teachers' ? [{ id: 1, name: '舊分校老師' }] : { data: [] });
    await flushPromises();
    expect(wrapper.text()).toContain('新分校老師');
    expect(wrapper.text()).not.toContain('舊分校老師');
    expect(wrapper.text()).toContain('新暫留');
  });

  it.each(['success', 'failure'])('keeps the latest holds after a booking when the first request is a late %s', async result => {
    const initial = delayed();
    let loads = 0;
    const target = row(1, 1, 'contacted');
    await show((path) => {
      if (path === 'admission-inquiries') return list([target]);
      if (path === 'admission-inquiries/1') return response(target);
      if (path === 'admission-inquiries/1/trial') return response({});
      if (path === 'teachers') return response([{ id: 1, name: '測試老師' }]);
      if (path === 'trial-holds') {
        if (++loads === 1) return initial.promise;
        return response({ data: [{ id: 2, campus_id: 1, teacher_name: '最新暫留' }] });
      }
    });
    await wrapper.get('select[required]').setValue('1');
    await wrapper.get('input[aria-label="試聽日期"]').setValue('2026-12-18');
    await button('建立試聽').trigger('click');
    await flushPromises();
    expect(loads).toBe(2);
    expect(wrapper.text()).toContain('最新暫留');
    if (result === 'success') initial.done({ data: [{ id: 1, campus_id: 1, teacher_name: '舊暫留' }] });
    else initial.fail();
    await flushPromises();
    expect(wrapper.text()).toContain('最新暫留');
    expect(wrapper.text()).not.toContain('舊暫留');
  });

  it('books a trial by its end time and still sends minutes (#6951)', async () => {
    const target = row(1, 1, 'contacted');
    const sent = [];
    await show((path, _query, opts) => {
      if (path === 'admission-inquiries') return list([target]);
      if (path === 'admission-inquiries/1') return response(target);
      if (path === 'teachers') return response([{ id: 5, name: '老師甲' }]);
      if (path === 'admission-inquiries/1/trial') { sent.push(JSON.parse(opts.body)); return response({}); }
    });
    const start = () => wrapper.get('input[aria-label="開始時間"]');
    const end = () => wrapper.get('input[aria-label="結束時間"]');
    expect(wrapper.find('input[aria-label="分鐘數"]').exists()).toBe(false);
    expect([start().element.value, end().element.value]).toEqual(['16:00', '18:00']);
    await wrapper.get('select[aria-label="試聽老師"]').setValue(5);
    await wrapper.get('input[aria-label="試聽日期"]').setValue('2027-01-02');

    await end().setValue('16:00');
    expect(button('建立試聽').element.disabled).toBe(true);
    expect(wrapper.text()).toContain('結束時間要比開始時間晚 30 分鐘到 8 小時');
    await end().setValue('17:30');
    expect(button('建立試聽').element.disabled).toBe(false);
    await start().setValue('10:00'); // moving the start keeps the length
    expect(end().element.value).toBe('11:30');

    await button('建立試聽').trigger('click');
    await flushPromises();
    expect(sent).toEqual([{ teacher_id: 5, trial_date: '2027-01-02', start_time: '10:00', duration_minutes: 90, trial_hold_id: null }]);
  });

  it('lets a closed inquiry be picked up again (#6951)', async () => {
    let status = 'lost';
    const sent = [];
    await show((path, _query, opts) => {
      if (path === 'admission-inquiries') return list([row(1, 1, status)]);
      if (path === 'admission-inquiries/1') return response({ ...row(1, 1, status), history: [{ reason_code: 'reopened', occurred_at: '2026-12-31 15:00:00' }] });
      if (path === 'admission-inquiries/1/follow-up') { sent.push(JSON.parse(opts.body)); status = 'contacted'; return response({ status }); }
    });
    expect(button('標為暫不繼續')).toBeUndefined();
    await wrapper.get('input[aria-label="回訪日期"]').setValue('2027-01-05');
    await button('恢復這筆詢問').trigger('click');
    await flushPromises();
    expect(sent).toEqual([{ reopen: true, follow_up_at: '2027-01-05' }]);
    expect(button('建立試聽')).toBeDefined();
    expect(wrapper.text()).toContain('已重新開啟');
  });

  it.each(['no_show', 'cancelled', 'not_suitable', null])('does not offer or start conversion after %s', async trial_result => {
    const trial = { ...row(1, 1, 'trial_completed'), trial_student_class_id: 11, trial_result };
    const sent = [];
    await show((path, params, opts) => {
      if (opts.method === 'POST') sent.push(path);
      if (path === 'admission-inquiries') return list([trial]);
      if (path === 'admission-inquiries/1') return response(trial);
    });
    expect(button('轉正式報名')).toBeUndefined();
    expect(wrapper.find('input[aria-label="正式開課日"]').exists()).toBe(false);
    expect(button('標為暫不繼續')).toBeDefined();
    expect(sent).toEqual([]);
  });

  it('interprets legacy history times as Taipei even on a device abroad', async () => {
    const history = [
      { reason_code: 'submit', occurred_at: '2026-12-14 23:30:00' },
      { reason_code: 'contacted', occurred_at: '2026-12-14T15:30:00Z' },
    ];
    await show(path => {
      if (path === 'admission-inquiries') return list([row(1)]);
      if (path === 'admission-inquiries/1') return response({ ...row(1), history });
    });
    const times = wrapper.findAll('.admission-history time').map(t => t.text());
    expect(times).toHaveLength(2);
    expect(times[0]).toBe(times[1]);
    expect(times[0]).toContain('12/14');
  });

  it('keeps a scheduled trial at the result step until the outcome is recorded', async () => {
    const target = { ...row(1, 1, 'trial_scheduled'), trial_student_class_id: 11 };
    await show(path => {
      if (path === 'admission-inquiries') return list([target]);
      if (path === 'admission-inquiries/1') return response(target);
    });
    expect(button('標為暫不繼續')).toBeUndefined();
    expect(wrapper.get('select[aria-label="試聽結果"]').element.value).toBe('attended');
    expect(button('儲存結果')).toBeDefined();
  });

  it.each(['acknowledged', 'reply lost'])('enrolls once when conversion is %s', async mode => {
    const sent = [];
    let detailReads = 0;
    const target = { ...row(1, 1, 'trial_completed'), trial_result: 'attended', trial_student_class_id: 11 };
    await show((path, params, opts) => {
      if (opts.method === 'POST') {
        sent.push([path, JSON.parse(opts.body)]);
        target.status = 'enrolled';
        target.next_action = 'done';
        target.enrolled_student_class_id = 71;
        if (mode === 'reply lost') throw new TypeError('連線中斷');
        return response({ new_course: { id: 71 }, admission_inquiry: { id: 1, status: 'enrolled', student_class_id: 71 } });
      }
      if (path === 'admission-inquiries') return list([target]);
      if (path === 'admission-inquiries/1') { detailReads++; return response({ ...target }); }
    });
    await wrapper.get('input[aria-label="正式開課日"]').setValue('2026-12-19');
    await button('轉正式報名').trigger('click');
    await flushPromises();
    expect(sent).toEqual([['student-classes/11/convert-trial', {
      sessions: 8, start_date: '2026-12-19', class_type: 'one_on_one', admission_inquiry_id: 1,
    }]]);
    expect(detailReads).toBe(mode === 'reply lost' ? 3 : 2);
    expect(wrapper.text()).toContain('已連結正式課程');
    expect(wrapper.find('.admission-action-box').exists()).toBe(false);
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
  });

  it.each(['inquiry', 'course', 'missing', 'offline', 'other campus', 'different saved course'])('never guesses an enrollment from an inconsistent response (%s)', async mode => {
    const target = { ...row(1, 1, 'trial_completed'), trial_result: 'attended', trial_student_class_id: 11 };
    const sent = [];
    await show((path, params, opts) => {
      if (opts.method === 'POST') {
        sent.push(path);
        if (mode === 'offline' || mode === 'other campus') throw new TypeError('連線中斷');
        if (mode === 'missing') return response({});
        return response({ new_course: { id: 71 }, admission_inquiry: {
          id: mode === 'inquiry' ? 2 : 1, status: 'enrolled', student_class_id: mode === 'inquiry' ? 71 : 72,
        } });
      }
      if (path === 'admission-inquiries') return list([target]);
      if (path === 'admission-inquiries/1') {
        if (sent.length && mode === 'offline') throw new TypeError('連線中斷');
        if (sent.length && mode === 'other campus') {
          return response({ ...target, campus_id: 2, status: 'enrolled', enrolled_student_class_id: 71 });
        }
        if (sent.length && mode === 'different saved course') {
          return response({ ...target, status: 'enrolled', enrolled_student_class_id: 72 });
        }
        return response(target);
      }
    });
    await wrapper.get('input[aria-label="正式開課日"]').setValue('2026-12-19');
    await button('轉正式報名').trigger('click');
    await flushPromises();
    expect(sent).toEqual(['student-classes/11/convert-trial']);
    expect(wrapper.get('[role="alert"]').text()).toContain('重新整理');
    expect(wrapper.text()).not.toContain('已連結正式課程');
    expect(wrapper.get('input[aria-label="正式開課日"]').element.value).toBe('2026-12-19');
  });

  it.each(['acknowledged', 'missing', 'incomplete', 'other course', 'read back'])('checks the legacy enrollment reply without repeating either write (%s)', async mode => {
    const target = { ...row(1, 1, 'trial_completed'), trial_result: 'attended', trial_student_class_id: 11 };
    const sent = [];
    const saved = ['acknowledged', 'read back'].includes(mode);
    await show((path, params, opts) => {
      if (opts.method === 'POST') {
        sent.push(path);
        if (path.endsWith('convert-trial')) return response({ new_course: { id: 71 } });
        if (saved) Object.assign(target, { status: 'enrolled', enrolled_student_class_id: 71, next_action: 'done' });
        if (mode === 'missing' || mode === 'read back') return response({});
        return response({ status: mode === 'incomplete' ? 'trial_completed' : 'enrolled', student_class_id: mode === 'other course' ? 72 : 71 });
      }
      if (path === 'admission-inquiries') return list([target]);
      if (path === 'admission-inquiries/1') return response({ ...target });
    });
    await wrapper.get('input[aria-label="正式開課日"]').setValue('2026-12-19');
    await button('轉正式報名').trigger('click');
    await flushPromises();
    expect(sent).toEqual(['student-classes/11/convert-trial', 'admission-inquiries/1/enroll']);
    expect(wrapper.text().includes('已連結正式課程')).toBe(saved);
    if (saved) expect(wrapper.find('[role="alert"]').exists()).toBe(false);
    else expect(wrapper.get('[role="alert"]').text()).toContain('重新整理');
  });

  it('keeps both legacy enrollment requests on the original record across a campus change', async () => {
    const converting = delayed(), sent = [];
    await show((path, params, opts) => {
      if (path === 'admission-inquiries') {
        const campus = Number(params.get('campus_id'));
        return list([row(campus, campus, 'trial_completed')]);
      }
      if (opts.method === 'POST') {
        sent.push([path, JSON.parse(opts.body)]);
        return path.endsWith('convert-trial') ? converting.promise : response({});
      }
      if (path.startsWith('admission-inquiries/')) {
        const campus = Number(path.split('/')[1]);
        return response({ ...row(campus, campus, 'trial_completed'), trial_result: 'attended', trial_student_class_id: 10 + campus });
      }
    });
    await wrapper.get('input[aria-label="正式開課日"]').setValue('2026-12-19');
    await button('轉正式報名').trigger('click');
    await wrapper.setProps({ branchId: 2 });
    await flushPromises();
    converting.done({ new_course: { id: 71 } });
    await flushPromises();
    expect(sent).toEqual([
      ['student-classes/11/convert-trial', { sessions: 8, start_date: '2026-12-19', class_type: 'one_on_one', admission_inquiry_id: 1 }],
      ['admission-inquiries/1/enroll', { student_class_id: 71 }],
    ]);
    expect(wrapper.get('.admission-detail h2').text()).toBe('測試2');
    expect(wrapper.get('input[aria-label="正式開課日"]').element.value).toBe('');
  });
});
