import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import TrueFitApp from '../../pages/TrueFitApp.vue';

const day = '2026-12-13';
const lesson = (id) => ({
  class_session_id: id, student_class_id: 50 + id, student_name: `課程 ${id}`, subject_name: '數學',
  session_date: day, start_time: '10:30', branch_id: 1,
});
const stored = (id) => ({
  ...lesson(id), campus_id: 1, id: id + 11, observation: { student_moves: [`課堂筆記 ${id}`] },
});
const reply = (data, status = 200) => ({
  ok: status === 200, status, json: async () => ({ data, meta: { count: data?.length, date: day } }),
});
const defer = () => {
  let resolve;
  const promise = new Promise((done) => { resolve = done; });
  return { promise, resolve };
};

let wrapper, calls, read, today;
function url(route) {
  window.history.replaceState(null, '', '#/truefit' + (route ? `/${route}?d=${day}` : ''));
}
async function render(route = 'observe/1') {
  url(route);
  wrapper = mount(TrueFitApp, { props: { token: 'fixture', branchId: 1 } });
  await flushPromises();
}
async function navigate(route) {
  url(route);
  window.dispatchEvent(new Event('hashchange'));
  await flushPromises();
}
const moves = () => wrapper.findAll('.tf-obs-form textarea')[1].element.value;
const writes = () => calls.filter((item) => item.method !== 'GET');

beforeEach(() => {
  calls = [];
  today = () => reply([lesson(1), lesson(2)]);
  read = () => reply(null);
  vi.stubGlobal('IntersectionObserver', undefined);
  vi.stubGlobal('fetch', vi.fn(async (target, options) => {
    const req = new URL(target, 'https://study.invalid');
    const call = { path: req.pathname.split('/').at(-1), params: Object.fromEntries(req.searchParams),
      method: options.method || 'GET' };
    calls.push(call);
    return call.path === 'today-sessions' ? today(call) : read(call);
  }));
});
afterEach(() => {
  wrapper?.unmount();
  wrapper = null;
  url('');
  vi.unstubAllGlobals();
});

describe('TrueFit lesson navigation', () => {
  it('hydrates a direct link once and clears fields when another lesson is empty', async () => {
    read = ({ params }) => reply(params.class_session_id === '1' ? stored(1) : null);
    await render();
    expect(moves()).toBe('課堂筆記 1');
    await navigate('observe/2');
    expect(wrapper.text()).toContain('課程 2');
    expect(moves()).toBe('');
    expect(calls.map((c) => c.path)).toEqual(['today-sessions', 'observations', 'today-sessions', 'observations']);
  });

  it('ignores a late form from the previous lesson', async () => {
    const old = defer();
    read = ({ params }) => params.class_session_id === '1' ? old.promise : reply(stored(2));
    await render();
    await navigate('observe/2');
    expect(moves()).toBe('課堂筆記 2');
    old.resolve(reply(stored(1))); await flushPromises();
    expect(moves()).toBe('課堂筆記 2');
  });

  it('uses the selected card instead of loading more timetables on click or continue', async () => {
    read = () => reply(stored(1));
    await render('');
    calls = [];
    await wrapper.findAll('.tf-session-card__cta')[1].trigger('click');
    await flushPromises();
    await navigate('observe/1');
    expect(moves()).toBe('課堂筆記 1');
    await wrapper.get('[data-testid="truefit-next-diagnose"]').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('課程 1');
    expect(calls.map((c) => c.path)).toEqual(['observations', 'diagnoses', 'observations']);
  });

  it.each(['branchId', 'token'])('drops the lesson immediately on %s change and detaches the listener', async (key) => {
    read = () => reply(stored(1));
    await render();
    today = () => reply([]);
    await wrapper.setProps({ [key]: key === 'branchId' ? 2 : 'fixture-two' });
    await flushPromises();
    expect(wrapper.find('.tf-obs-form').exists()).toBe(false);
    expect(wrapper.text()).toContain('今日課程');
    wrapper.unmount(); wrapper = null;
    calls = [];
    await navigate('observe/1');
    expect(calls).toHaveLength(0);
  });

  it('does not let a later response replace the start of a draft', async () => {
    const slow = defer();
    read = () => slow.promise;
    await render();
    expect(wrapper.find('textarea').exists()).toBe(false);
    slow.resolve(reply(stored(1))); await flushPromises();
    expect(moves()).toBe('課堂筆記 1');
    expect(writes()).toHaveLength(0);
  });

  it.each([
    ['observe', 'observations'], ['diagnose', 'diagnoses'], ['remediate', 'remediations'],
    ['mastery', 'mastery-evidence'],
  ])('only exposes %s after a confirmed read, retrying only on request', async (view, endpoint) => {
    read = ({ path }) => path === endpoint ? reply(null, 503) : reply(null);
    await render(view + '/1');
    expect(wrapper.find('[type="submit"]').exists()).toBe(false);
    expect(writes()).toHaveLength(0);
    read = () => reply(null);
    await wrapper.get('[role="alert"] button').trigger('click'); await flushPromises();
    expect(wrapper.get('[type="submit"]').attributes('disabled')).toBeUndefined();
    expect(calls.filter((c) => c.path === endpoint)).toHaveLength(2);
    expect(writes()).toHaveLength(0);
  });

  it.each([undefined, {}, stored(2), { ...stored(1), observation: [] }])('rejects missing or mismatched work %#', async (row) => {
    read = () => reply(row);
    await render();
    expect(wrapper.find('textarea').exists()).toBe(false);
    expect(wrapper.find('[role="alert"]').exists()).toBe(true);
  });

  it('protects preparation while loading and keeps a saved brief when only the unit list failed', async () => {
    const menu = defer();
    read = ({ path }) => path === 'material-units' ? menu.promise
      : reply({ ...stored(1), material_unit_key: 'unit-1', brief: { material_title: '示範單元' } });
    await render('prep/1');
    expect(calls.map((q) => q.path)).toContain('lesson-preps');
    expect(wrapper.get('.tf-prep-form button.at-btn').attributes('disabled')).toBeDefined();
    menu.resolve(reply(null, 503)); await flushPromises();
    expect(wrapper.get('[role="alert"]').text()).toContain('教材');
    expect(wrapper.text()).toContain('示範單元');
    expect(wrapper.get('.tf-prep-form button.at-btn').attributes('disabled')).toBeDefined();
    expect(writes()).toHaveLength(0);
  });

  it('keeps generation disabled until a failed prep can be read', async () => {
    const units = [{ key: 'unit-1', subject_hint: '數學', unit_label: 'A', title: '第一節' }];
    read = ({ path }) => path === 'material-units' ? reply(units) : reply(null, 503);
    await render('prep/1');
    expect(wrapper.get('.tf-prep-form button.at-btn').attributes('disabled')).toBeDefined();
    read = ({ path }) => path === 'material-units' ? reply(units)
      : reply({ ...stored(1), material_unit_key: 'unit-1', brief: { material_title: '示範單元' } });
    await wrapper.get('[role="alert"] button').trigger('click'); await flushPromises();
    expect(wrapper.get('.tf-prep-form button.at-btn').attributes('disabled')).toBeUndefined();
    expect(wrapper.text()).toContain('示範單元');
    expect(writes()).toHaveLength(0);
  });

  it('accepts a verified observation once and allows continuing with the same lesson', async () => {
    read = ({ path, method }) => method === 'POST' || (path === 'observations' && writes().length)
      ? reply(stored(1)) : reply(null);
    await render();
    await wrapper.get('form').trigger('submit'); await flushPromises();
    expect(writes()).toHaveLength(1);
    expect(wrapper.text()).toContain('觀察已儲存');
    await wrapper.get('[data-testid="truefit-next-diagnose"]').trigger('click'); await flushPromises();
    expect(wrapper.get('.tf-diag-context').text()).toContain('課程 1');
    expect(wrapper.get('.tf-diag-form [type="submit"]').exists()).toBe(true);
    expect(calls.filter((c) => c.path === 'today-sessions')).toHaveLength(1);
  });

  it('does not copy the prior observation when it belongs to a different class', async () => {
    read = ({ path }) => path === 'observations' ? reply({ ...stored(2), observation: {
      misconception_hypotheses: [{ label: '另一堂課', what_to_check_next: '舊提示' }],
    } }) : reply(null);
    await render('diagnose/1');
    const values = wrapper.findAll('input,textarea').map((field) => field.element.value);
    expect(values).not.toContain('另一堂課');
    expect(values).not.toContain('舊提示');
    expect(wrapper.get('.tf-diag-form [type="submit"]').exists()).toBe(true);
  });

  it.each([
    ['diagnose', 'diagnoses', 'diagnosis'], ['remediate', 'remediations', 'remediation'],
    ['mastery', 'mastery-evidence', 'mastery'],
  ])('keeps %s editable when its stored decision matches even if the previous stage failed', async (view, path, field) => {
    const row = { ...stored(1), teacher_decision: 'pending', [field]: { teacher_decision: 'pending' } };
    read = (q) => q.path === path ? reply(row) : reply(null, 503);
    await render(view + '/1');
    expect(wrapper.find('[type="submit"]').exists()).toBe(true);
    expect(writes()).toHaveLength(0);
  });

  it('never displays conflicting decision data as an editable diagnosis', async () => {
    read = () => reply({ ...stored(1), teacher_decision: 'rejected', diagnosis: { teacher_decision: 'accepted' } });
    await render('diagnose/1');
    expect(wrapper.find('[role="alert"]').exists()).toBe(true);
    expect(wrapper.find('[type="submit"]').exists()).toBe(false);
  });

  it('ignores slow incoming links when a different lesson is opened before labels arrive', async () => {
    const old = defer();
    today = () => old.promise;
    await render();
    today = () => reply([lesson(2)]);
    await navigate('observe/2');
    old.resolve(reply([lesson(1)])); await flushPromises();
    expect(wrapper.text()).toContain('課程 2');
    expect(calls.some((q) => q.params.class_session_id === '1')).toBe(false);
  });

  it('deduplicates submit and never confirms an invalid response', async () => {
    const slow = defer();
    read = ({ method }) => method === 'GET' ? reply(null) : slow.promise;
    await render();
    const form = wrapper.get('form');
    await Promise.all([form.trigger('submit'), form.trigger('submit')]);
    expect(writes()).toHaveLength(1);
    slow.resolve(reply(null)); await flushPromises();
    expect(wrapper.text()).not.toContain('觀察已儲存');
    expect(wrapper.find('[role="alert"]').exists()).toBe(true);
    expect(writes()).toHaveLength(1);
  });
});
