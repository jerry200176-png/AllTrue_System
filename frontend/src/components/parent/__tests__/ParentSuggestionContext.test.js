import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ParentPortal from '../../../pages/ParentPortal.vue';
import { effectScope, ref } from 'vue';
import fc from 'fast-check';
import { useParentSuggestion } from '../../../composables/useParentSuggestion';
import { getParentDashboard, parentLogin, parentSwitchStudent, submitParentFeedback } from '../../../api';

vi.mock('../../../api', () => ({
  getParentDashboard: vi.fn(),
  parentLogin: vi.fn(),
  parentSwitchStudent: vi.fn(),
  submitParentFeedback: vi.fn(),
  getParentNotificationPreferences: async () => ({}),
}));
vi.mock('../../../lib/adoptionTelemetry', () => ({ trackParentPortalEvent: vi.fn() }));

const first = { id: 10, name: '同學甲', campus_id: 9, campus_name: '新店' };
const second = { id: 11, name: '同學乙', campus_id: 16, campus_name: '木柵' };
const dashboard = (student = first, mode = 'actions') => ({
  student, students: [first, second], identity_group_id: 8, cross_campus_access: mode,
  enrollments: [first, { ...first, id: 15, campus_id: 15, campus_name: '大安' }]
    .map(s => ({ ...s, student_id: s.id })),
});
const content = '這週的複習課可以再多留一點提問時間嗎';
const newer = '希望增加下課後的休息時間';
let view;
const text = () => view.get('textarea[aria-label="建議內容"]');
const rating = () => view.get('[aria-label="4 顆星"]');
const button = label => view.findAll('button').find(b => b.text().trim() === label);
const submit = () => button('送出建議').trigger('click');
const done = () => view.text().includes('感謝您的寶貴建議');
async function open() {
  await view.get('#parent-tab-learning').trigger('click');
  await vi.waitFor(() => expect(view.find('[aria-label="建議內容"]').exists() || done()).toBe(true), { timeout: 3000 });
  await flushPromises();
}
async function start(data = dashboard()) {
  localStorage.setItem('parent_portal_token', 'one');
  getParentDashboard.mockResolvedValueOnce(data);
  view = mount(ParentPortal, { global: { stubs: {
    ParentHome: true, ParentStudyWeek: true, ParentExamResults: true, ParentLearningRecordsCard: true,
    SlidingIndicator: { template: '<div><slot /></div>' },
  } } });
  await flushPromises();
  await open();
}
async function fill(value = content) {
  await button('老師教學').trigger('click');
  await rating().trigger('click');
  await text().setValue(value);
}
function blank() {
  expect(text().element.value).toBe('');
  expect(rating().attributes('aria-pressed')).toBe('false');
  expect(button('送出建議').element.disabled).toBe(true);
  expect(done()).toBe(false);
}
async function change(student) {
  parentSwitchStudent.mockResolvedValueOnce({ token: student === first ? 'one' : 'two' });
  getParentDashboard.mockResolvedValueOnce(dashboard(student));
  await button(student.name).trigger('click');
  await flushPromises();
  await open();
}

beforeEach(() => vi.resetAllMocks());
afterEach(() => {
  view?.unmount();
  vi.useRealTimers();
  vi.restoreAllMocks();
  localStorage.removeItem('parent_portal_token');
});

describe('the suggestion belongs to the active student and enrollment (#4986)', () => {
  it('keeps an unsent draft while navigating the same child, never in storage', async () => {
    await start();
    await fill();
    await view.get('#parent-tab-home').trigger('click');
    await open();
    expect(text().element.value).toBe(content);
    expect(rating().attributes('aria-pressed')).toBe('true');
    expect(button('送出建議').element.disabled).toBe(false);
    expect(JSON.stringify(localStorage) + JSON.stringify(sessionStorage)).not.toContain(content);
  });

  it('never shows the previous child after the token changed but the new page failed to load', async () => {
    await start();
    parentSwitchStudent.mockResolvedValueOnce({ token: 'two' });
    getParentDashboard.mockRejectedValueOnce(new Error('offline'));
    await button(second.name).trigger('click');
    await flushPromises();
    expect(localStorage.getItem('parent_portal_token')).toBe('two');
    expect(view.text()).not.toContain(first.name);
    expect(view.find('[aria-label="建議內容"]').exists()).toBe(false);
    expect(submitParentFeedback).not.toHaveBeenCalled();
  });

  it('starts a fresh form on either side of a child round trip', async () => {
    await start();
    await fill();
    await change(second);
    blank();
    await text().setValue(newer);
    expect(button('送出建議').element.disabled).toBe(true);
    await change(first);
    blank();
    expect(submitParentFeedback).not.toHaveBeenCalled();
  });

  it.each([true, false])('blocks submission while switching campus and retains the draft only on failure (%s)', async ok => {
    await start();
    await fill();
    const pending = Promise.withResolvers();
    getParentDashboard.mockReturnValueOnce(pending.promise);
    await view.get('#parent-campus-scope').setValue('15');
    expect(button('送出建議').element.disabled).toBe(true);
    if (ok) pending.resolve({ ...dashboard(), active_scope: 'campus' });
    else pending.reject(new Error('切換失敗'));
    await flushPromises();
    if (ok) blank();
    else {
      expect(text().element.value).toBe(content);
      expect(button('送出建議').element.disabled).toBe(false);
    }
    expect(view.get('#parent-suggestion-recipient').text()).toContain('新店');
    expect(view.get('#parent-suggestion-recipient').text()).toContain('同學甲');
    expect(view.get('#parent-suggestion-recipient').text()).not.toContain('大安');
    expect(submitParentFeedback).not.toHaveBeenCalled();
  });

  it.each(['success', 'error'])('ignores a late %s and finally after a round trip, even with the original token', async outcome => {
    await start();
    await fill();
    const old = Promise.withResolvers();
    submitParentFeedback.mockReturnValueOnce(old.promise);
    await submit();
    await change(second);
    await change(first);
    blank();
    await fill(newer);
    const now = Promise.withResolvers();
    submitParentFeedback.mockReturnValueOnce(now.promise);
    await submit();
    if (outcome === 'success') old.resolve({});
    else old.reject(new Error('舊的問題'));
    await flushPromises();
    expect(text().element.value).toBe(newer);
    expect(view.text()).not.toContain('舊的問題');
    expect(button('送出中…').element.disabled).toBe(true);
    now.resolve({});
    await flushPromises();
    expect(done()).toBe(true);
    expect(submitParentFeedback).toHaveBeenCalledTimes(2);
  });

  it('keeps the same draft available after a failure and submits only once per attempt', async () => {
    await start();
    await fill();
    const firstTry = Promise.withResolvers();
    submitParentFeedback.mockReturnValueOnce(firstTry.promise);
    const send = button('送出建議');
    await Promise.all([send.trigger('click'), send.trigger('click')]);
    expect(submitParentFeedback).toHaveBeenCalledExactlyOnceWith('one', { category: 'teaching', content, rating: 4 });
    expect(text().element.matches(':disabled')).toBe(true);
    expect(rating().element.matches(':disabled')).toBe(true);
    firstTry.reject(new Error('沒有送出'));
    await flushPromises();
    expect(view.text()).toContain('沒有送出');
    expect(text().element.value).toBe(content);
    await text().setValue(newer);
    await submit();
    await flushPromises();
    expect(submitParentFeedback).toHaveBeenLastCalledWith('one', { category: 'teaching', content: newer, rating: 4 });
    expect(done()).toBe(true);
  });

  it('does not let a previous success timer dismiss the next student’s confirmation', async () => {
    await start();
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    await fill();
    await submit();
    await flushPromises();
    expect(done()).toBe(true);
    await vi.advanceTimersByTimeAsync(3500);
    await change(second);
    blank();
    await fill(newer);
    await submit();
    await flushPromises();
    await vi.advanceTimersByTimeAsync(1501);
    expect(done()).toBe(true);
    await vi.advanceTimersByTimeAsync(3499);
    blank();
  });

  it('keeps a new login clean even if a previous send completes after logout', async () => {
    await start();
    await fill();
    const old = Promise.withResolvers();
    submitParentFeedback.mockReturnValueOnce(old.promise);
    await submit();
    await view.get('[data-guide="parent-settings-button"]').trigger('click');
    await button('登出').trigger('click');
    parentLogin.mockResolvedValueOnce({ token: 'new' });
    getParentDashboard.mockResolvedValueOnce(dashboard(second));
    await view.get('#parent-login-name').setValue('同學乙');
    await view.get('#parent-login-phone').setValue('0900000000');
    await view.get('form').trigger('submit');
    await flushPromises();
    await open();
    blank();
    await fill(newer);
    old.resolve({});
    await flushPromises();
    expect(text().element.value).toBe(newer);
    expect(button('送出建議').element.disabled).toBe(false);
  });

  it('respects the read-only group even when the child emits a submission directly', async () => {
    await start(dashboard(first, 'readonly'));
    const panel = view.findAllComponents({ name: 'ParentLearningExtras' }).find(c => c.props('section') === 'bottom');
    panel.vm.$emit('update:fbCategory', 'teaching');
    panel.vm.$emit('update:fbContent', content);
    await flushPromises();
    panel.vm.$emit('submit-voice');
    await flushPromises();
    expect(submitParentFeedback).not.toHaveBeenCalled();
  });
});

it('protects the new form regardless of how previous campus and student requests finish', async () => {
  const step = fc.record({
    change: fc.constantFrom('login', 'student', 'filter', 'campus', 'group', 'permission'),
    reject: fc.boolean(), order: fc.integer(),
  });
  await fc.assert(fc.asyncProperty(fc.array(step, { minLength: 1, maxLength: 8 }), async steps => {
    const scope = effectScope();
    const state = { token: ref('one'), dashboard: ref(dashboard({ ...first })), appliedCampusScope: ref('all'),
      switchingCampus: ref(false), switchingStudent: ref(false), crossCampusActionsEnabled: ref(true) };
    submitParentFeedback.mockReset();
    const form = scope.run(() => useParentSuggestion(state));
    try {
      const pending = steps.map(({ change, reject, order }, i) => {
        const request = Promise.withResolvers();
        state.dashboard.value = { ...state.dashboard.value };
        Object.assign(form.draft.value, { category: 'other', content });
        submitParentFeedback.mockReturnValueOnce(request.promise);
        const result = form.submit();
        expect(form.draft.value.submitting).toBe(true);
        if (change === 'login') state.token.value = 'login-' + i;
        if (change === 'student') state.dashboard.value.student.id = 100 + i;
        if (change === 'filter') state.appliedCampusScope.value = String(100 + i);
        if (change === 'campus') state.dashboard.value.student.campus_id = 100 + i;
        if (change === 'group') state.dashboard.value.identity_group_id = 100 + i;
        if (change === 'permission') {
          state.crossCampusActionsEnabled.value = false;
          state.crossCampusActionsEnabled.value = true;
        }
        expect(form.draft.value.content).toBe('');
        expect(form.draft.value.submitting).toBe(false);
        return { result, order, finish: () => reject ? request.reject(new Error('舊錯誤')) : request.resolve({}) };
      });
      Object.assign(form.draft.value, { category: 'teaching', rating: 5, content: newer });
      const current = { ...form.draft.value };
      for (const previous of pending.sort((a, b) => a.order - b.order)) {
        previous.finish();
        await previous.result;
        expect(form.draft.value).toEqual(current);
      }
      expect(submitParentFeedback).toHaveBeenCalledTimes(steps.length);
    } finally {
      scope.stop();
    }
  }), { numRuns: 48, seed: 498617 });
});
