import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import TrueFitWorkspacePage from '../../pages/TrueFitWorkspacePage.vue';

const date = '2026-12-13';
const session = (n, branch = 1) => ({
  class_session_id: n, student_class_id: 100 + n, session_date: date, start_time: '16:30:00',
  student_name: `練習課程 ${n}`, branch_id: branch, subject_name: '數學',
});
const saved = (row) => ({
  data: { id: 17, class_session_id: row.class_session_id, student_class_id: row.student_class_id,
    session_date: row.session_date, start_time: '16:30', campus_id: row.branch_id },
});
const response = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });
const list = (...rows) => response({ data: rows, meta: { date, count: rows.length } });
const pending = () => {
  let resolve;
  const promise = new Promise((done) => { resolve = done; });
  return { promise, resolve };
};
let calls;
let wrapper;
let timetable;
let stage;
const stages = () => calls.filter((q) => q.path !== 'today-sessions');
const render = async () => {
  wrapper = mount(TrueFitWorkspacePage, { props: { token: 'test-only', branchId: 1 } });
  await flushPromises();
};
const focus = () => wrapper.findAll('.tf-session-card__cta[data-variant="default"]');
const progress = () => wrapper.get('[data-testid="truefit-session-progress"]').text();
beforeEach(() => {
  calls = [];
  timetable = () => list(session(1));
  stage = () => response({ data: null });
  vi.stubGlobal('IntersectionObserver', undefined);
  vi.stubGlobal('fetch', vi.fn((url, options) => {
    const target = new URL(url, 'https://study.invalid');
    const req = {
      path: target.pathname.split('/').at(-1), params: Object.fromEntries(target.searchParams),
      signal: options.signal, method: options.method || 'GET',
    };
    calls.push(req);
    return Promise.resolve(req.path === 'today-sessions' ? timetable(req) : stage(req));
  }));
});
afterEach(() => {
  wrapper?.unmount();
  wrapper = null;
  vi.unstubAllGlobals();
});

describe('TrueFit today workspace', () => {
  it('keeps the current template, a dated header and one keyboard action for each stage', async () => {
    await render();
    const header = wrapper.get('[data-slot="page-header"]');
    expect(header.get('time').attributes('datetime')).toBe(date);
    expect(header.get('button[aria-label="重新整理"]').attributes('disabled')).toBeUndefined();
    const card = wrapper.get('[data-slot="section-card"]');
    const buttons = card.findAll('button[data-slot="button"]');
    expect(buttons.map((b) => b.text())).toEqual([
      '下一步 · 準備課程', '課堂觀察', '錯誤診斷', '補救計畫', '精熟檢核',
    ]);
    for (const [i, event] of ['prepare', 'observe', 'diagnose', 'remediate', 'mastery'].entries()) {
      await buttons[i].trigger('click');
      expect(wrapper.emitted(event)).toEqual([[session(1)]]);
    }
    expect(calls).toHaveLength(6);
  });

  it('keeps the empty timetable separate from an error and permits a manual retry', async () => {
    timetable = () => list();
    await render();
    expect(wrapper.get('[role="status"]').text()).toContain('今天沒有待備課');
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
    timetable = () => list(session(2));
    await wrapper.get('button[aria-label="重新整理"]').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('練習課程 2');
    expect(stages()).toHaveLength(5);
  });

  it('proposes one existing action only after a confirmed prefix of saved work, without another read', async () => {
    stage = (q) => response(['lesson-preps', 'observations'].includes(q.path) ? saved(session(1)) : { data: null });
    await render();
    expect(stages()).toHaveLength(5);
    expect(stages().every((q) => q.method === 'GET' && q.params.class_session_id === '1')).toBe(true);
    expect(progress()).toContain('觀察·已存');
    expect(progress()).toContain('診斷·尚未');
    expect(focus()).toHaveLength(1);
    expect(focus()[0].text()).toContain('錯誤診斷');
    expect(wrapper.emitted('diagnose')).toBeUndefined();
    await focus()[0].trigger('click');
    expect(wrapper.emitted('diagnose')).toEqual([[session(1)]]);
    expect(calls).toHaveLength(6);
  });

  it.each([
    ['failed request', () => Promise.reject(new Error('private message'))],
    ['unavailable', () => response({}, 503)],
    ['missing key', () => response({})],
    ['invalid record', () => response({ data: { id: 0 } })],
    ['another class', () => response(saved(session(3)))],
  ])('does not reinterpret %s as an unsaved observation', async (_, bad) => {
    stage = (q) => {
      if (q.path === 'observations') return bad();
      return response(q.path === 'lesson-preps' ? saved(session(1)) : { data: null });
    };
    await render();
    expect(progress()).toContain('備課·已存');
    expect(progress()).toContain('觀察·待確認');
    expect(progress()).not.toContain('觀察·尚未');
    expect(wrapper.text()).not.toContain('private message');
    expect(focus()).toHaveLength(0);
    const actions = wrapper.findAll('.tf-session-card__cta');
    expect(actions).toHaveLength(5);
    await actions[1].trigger('click');
    expect(wrapper.emitted('observe')).toEqual([[session(1)]]);
  });

  it('keeps a gap or a completed cycle out of suggested actions', async () => {
    timetable = () => list(session(1), session(2));
    stage = ({ params, path }) => {
      const id = Number(params.class_session_id);
      return response(id === 2 || path === 'diagnoses' ? saved(session(id)) : { data: null });
    };
    await render();
    expect(wrapper.findAll('.tf-session-card__cta')).toHaveLength(10);
    expect(focus()).toHaveLength(0);
  });

  it.each([
    ['pending', 'pending', false], ['edited', 'edited', false], ['rejected', 'rejected', false],
    ['rejected', 'accepted', false], ['accepted', 'accepted', true],
  ])('requires an accepted diagnosis before suggesting remediation (%s, %s)', async (decision, content, allowed) => {
    stage = ({ path }) => {
      if (path === 'diagnoses') return response({ data: {
        ...saved(session(1)).data, teacher_decision: decision, diagnosis: { teacher_decision: content },
      } });
      return response(['lesson-preps', 'observations'].includes(path) ? saved(session(1)) : { data: null });
    };
    await render();
    expect(progress()).toContain('診斷·已存');
    expect(focus()).toHaveLength(allowed ? 1 : 0);
    expect(wrapper.findAll('.tf-session-card__cta')).toHaveLength(5);
    if (allowed) expect(focus()[0].text()).toContain('補救計畫');
  });

  it('keys projected lessons by course, day and start time', async () => {
    const projected = { ...session(4), class_session_id: null };
    timetable = () => list(projected);
    stage = ({ path }) => response(path === 'lesson-preps' ? saved(projected) : { data: null });
    await render();
    expect(stages()).toHaveLength(5);
    for (const call of stages()) {
      expect(call.params).toEqual({ student_class_id: '104', session_date: date, start_time: '16:30' });
    }
    expect(focus()[0].text()).toContain('課堂觀察');
  });

  it('shows an unavailable schedule instead of an empty schedule on invalid data', async () => {
    timetable = () => response({ data: {} });
    await render();
    expect(wrapper.text()).not.toContain('沒有待備課');
    expect(wrapper.get('[role="alert"]').text()).toContain('課程');
    expect(stages()).toHaveLength(0);
  });

  it('shows the date and suggests preparation only for five confirmed empty stages', async () => {
    await render();
    expect(wrapper.get('time').text()).toContain(date);
    expect(focus()).toHaveLength(1);
    expect(focus()[0].text()).toContain('準備課程');
  });

  it.each([
    { ...session(1), student_class_id: null },
    { ...session(1), session_date: '2026-12-12' },
    { ...session(1), branch_id: 2 },
    { ...session(1), start_time: null },
    null,
  ])('does not start reads for a conflicting schedule %j', async (row) => {
    timetable = () => list(row);
    await render();
    expect(wrapper.get('[role="alert"]').text()).toContain('課程');
    expect(stages()).toHaveLength(0);
  });

  it('does not combine two courses sharing an ambiguous key', async () => {
    timetable = () => list(session(1), { ...session(1), student_class_id: 107 });
    await render();
    expect(wrapper.findAll('.tf-session-card')).toHaveLength(0);
    expect(stages()).toHaveLength(0);
  });

  it('does not infer a saved stage from another projected time or campus', async () => {
    const row = { ...session(4), class_session_id: null };
    timetable = () => list(row);
    stage = ({ path }) => {
      if (path === 'lesson-preps') return response({ data: { ...saved(row).data, start_time: '18:00' } });
      if (path === 'observations') return response(saved({ ...row, branch_id: 3 }));
      return response({ data: null });
    };
    await render();
    expect(progress()).toContain('備課·待確認');
    expect(progress()).toContain('觀察·待確認');
    expect(focus()).toHaveLength(0);
  });

  it('stops waiting for a stalled read so another visible lesson can load', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    try {
      timetable = () => list(session(1), session(2));
      stage = ({ signal, params, path }) => {
        if (params.class_session_id !== '1' || path !== 'observations') return response({ data: null });
        return new Promise((_, reject) => signal.addEventListener('abort', () => reject(new Error('timeout'))));
      };
      await render();
      expect(stages()).toHaveLength(5);
      await vi.advanceTimersByTimeAsync(15000);
      await flushPromises();
      expect(progress()).toContain('觀察·待確認');
      expect(stages()).toHaveLength(10);
      expect(focus()).toHaveLength(1);
      expect(focus()[0].element.closest('li').textContent).toContain('練習課程 2');
    } finally {
      vi.useRealTimers();
    }
  });

  it('discards late schedules, including when the user returns to the same branch', async () => {
    const old = pending();
    timetable = () => old.promise;
    await render();
    timetable = () => list(session(2, 2));
    await wrapper.setProps({ branchId: 2 }); await flushPromises();
    expect(wrapper.text()).toContain('練習課程 2');
    timetable = () => list(session(3));
    await wrapper.setProps({ branchId: 1 }); await flushPromises();
    old.resolve(list(session(1))); await flushPromises();
    expect(wrapper.text()).toContain('練習課程 3');
    expect(wrapper.text()).not.toContain('練習課程 1');
    expect(stages().some((q) => q.params.class_session_id === '1')).toBe(false);
    expect(calls[0].signal.aborted).toBe(true);
  });

  it('clears the old list immediately and ignores stale stages after a change of user', async () => {
    const old = pending(), current = pending();
    timetable = () => list(session(1), session(2));
    stage = () => old.promise;
    await render();
    expect(stages()).toHaveLength(5);
    timetable = () => current.promise;
    stage = () => response({ data: null });
    await wrapper.setProps({ token: 'another-fixture' }); await flushPromises();
    expect(wrapper.text()).not.toContain('練習課程 1');
    current.resolve(list(session(1))); await flushPromises();
    old.resolve(response(saved(session(1)))); await flushPromises();
    expect(progress()).toContain('備課·尚未');
    expect(stages()).toHaveLength(10);
    expect(stages().slice(0, 5).every((q) => q.signal.aborted)).toBe(true);
  });

  it('loads visible rows once, keeps the concurrency cap and stops on exit', async () => {
    const rows = [], wait = pending();
    let notify;
    vi.stubGlobal('IntersectionObserver', class {
      constructor(cb) { notify = (...nodes) => cb(nodes.map((target) => ({ target, isIntersecting: true }))); }
      observe(node) { rows.push(node); }
      unobserve() {}
      disconnect() {}
    });
    timetable = () => list(...Array.from({ length: 8 }, (_, i) => session(i + 1)));
    stage = () => wait.promise;
    await render();
    expect(stages()).toHaveLength(0);
    expect(rows).toHaveLength(5);
    expect(wrapper.findAll('.tf-session-card')).toHaveLength(8);
    expect(wrapper.findAll('.tf-session-card__progress[aria-busy="true"]')).toHaveLength(5);
    expect(wrapper.findAll('[data-slot="skeleton"]')).toHaveLength(25);
    notify(rows[0], rows[1]); notify(rows[0]); await flushPromises();
    expect(stages()).toHaveLength(5);
    expect(wrapper.get('header button:last-child').attributes('disabled')).toBeUndefined();
    wait.resolve(response({ data: null })); await flushPromises();
    expect(stages()).toHaveLength(10);
    expect(wrapper.findAll('.tf-session-card__progress[aria-busy="false"]')).toHaveLength(2);
    expect(wrapper.findAll('[data-slot="skeleton"]')).toHaveLength(15);
    notify(rows[0]); await flushPromises();
    expect(stages()).toHaveLength(10);
    wrapper.unmount(); wrapper = null;
    notify(rows[2]); await flushPromises();
    expect(stages()).toHaveLength(10);
  });
});
