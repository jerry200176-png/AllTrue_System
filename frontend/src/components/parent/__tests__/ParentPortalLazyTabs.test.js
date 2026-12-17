import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import ParentPortal from '../../../pages/ParentPortal.vue';
import { getParentDashboard, parentSwitchStudent } from '../../../api';

vi.mock('../../../api', () => ({
  getParentDashboard: vi.fn(),
  parentSwitchStudent: vi.fn(),
  getParentNotificationPreferences: async () => ({}),
  getParentStudyTasks: async () => ({ data: [] }),
  getParentExamResults: async () => ({ data: [] }),
}));
vi.mock('../../../lib/adoptionTelemetry', () => ({ trackParentPortalEvent: vi.fn() }));

// Each navigation mounts the real panel. Hold its download without relying
// on a timer or a particular order of imports in the test runner.
let download;
vi.mock('../../defineAsyncPage', async (original) => {
  const lib = await original();
  return {
    ...lib,
    defineAsyncControl: (load, options) => lib.defineAsyncControl(async () => {
      if (options?.panel) await download.promise;
      return load();
    }, options),
  };
});

let wrapper;
let scrolled;
const saved = Element.prototype.scrollIntoView;
const originalUrl = window.location.href;
const lesson = {
  id: 32, Status: 'scheduled', SessionDate: '2027-02-03', StartTime: '17:00',
  is_past_or_started: false, is_late_leave: false,
};

beforeEach(() => {
  download = Promise.withResolvers();
  scrolled = [];
  Element.prototype.scrollIntoView = function () { scrolled.push(this.id); };
  localStorage.setItem('parent_portal_token', 'family-test');
  getParentDashboard.mockResolvedValue({
    student: { id: 10, campus_id: 9 }, upcoming_sessions: [lesson],
    students: [{ id: 10, name: '同學甲' }, { id: 11, name: '同學乙' }],
    learning_records: [], attendance_history: [],
  });
});

afterEach(async () => {
  wrapper?.unmount();
  download.resolve();
  await vi.dynamicImportSettled();
  localStorage.removeItem('parent_portal_token');
  window.history.replaceState({}, '', originalUrl);
  if (saved) Element.prototype.scrollIntoView = saved;
  else delete Element.prototype.scrollIntoView;
  vi.clearAllMocks();
});

async function open(target) {
  window.history.replaceState({}, '', '/?parent=1' + (target === 'attendance' ? '&tab=attendance' : ''));
  wrapper = mount(ParentPortal, {
    attachTo: document.body,
    global: { stubs: { SlidingIndicator: { template: '<div><slot /></div>' } } },
  });
  await flushPromises();
  if (target === 'leave') {
    await wrapper.get('[data-guide="parent-home-next-lesson"] button').trigger('click');
  }
  await flushPromises();
  expect(scrolled).toEqual([]);
}

async function finishLoading() {
  download.resolve();
  await flushPromises();
  await vi.dynamicImportSettled();
  await flushPromises();
}

// A slow module can activate the shared page skeleton's minimum display
// time. Resolving the import alone does not guarantee a mounted panel.
async function expectPanel(tab) {
  const selector = tab === 'learning' ? '[data-guide="parent-learning-card"]' : '#parent-panel-schedule';
  await vi.waitFor(() => expect(wrapper.find(selector).exists()).toBe(true), { timeout: 3000 });
}

it('waits for the learning records before scrolling to attendance exactly once', async () => {
  await open('attendance');
  expect(wrapper.find('[data-guide="parent-learning-card"]').exists()).toBe(false);
  expect(window.location.search).toBe('?parent=1');
  await finishLoading();
  await expectPanel('learning');
  expect(scrolled).toEqual(['pp-attendance-section']);
  await wrapper.get('#parent-tab-home').trigger('click');
  await wrapper.get('#parent-tab-learning').trigger('click');
  await flushPromises();
  expect(scrolled).toHaveLength(1);
  expect(getParentDashboard).toHaveBeenCalledTimes(1);
});

it('opens the requested leave form after its panel downloads', async () => {
  await open('leave');
  expect(wrapper.find('#parent-panel-schedule').exists()).toBe(false);
  await finishLoading();
  await expectPanel('schedule');
  const field = wrapper.get('#pp-leave-reason-32');
  await field.setValue('尚未送出');
  expect(field.element.value).toBe('尚未送出');
  expect(scrolled).toEqual(['parent-panel-schedule']);
});

it.each(['learning', 'schedule'])('discards the pending scroll after leaving %s', async (tab) => {
  await open(tab === 'learning' ? 'attendance' : 'leave');
  await wrapper.get('#parent-tab-home').trigger('click');
  await finishLoading();
  await wrapper.get('#parent-tab-' + tab).trigger('click');
  await expectPanel(tab);
  expect(wrapper.get('#parent-tab-' + tab).attributes('aria-selected')).toBe('true');
  expect(scrolled).toEqual([]);
});

it('a parent can still sign out on a shared phone if no further download completes', async () => {
  await open('home');
  await wrapper.get('[data-guide="parent-settings-button"]').trigger('click');
  const settings = wrapper.get('#parent-panel-settings');
  const logout = settings.findAll('button').find(button => button.text() === '登出');
  await logout.trigger('click');
  expect(localStorage.getItem('parent_portal_token')).toBeNull();
  expect(wrapper.find('#parent-login-name').exists()).toBe(true);
});

it('cancels the requested scroll as soon as a family starts switching children', async () => {
  const switching = Promise.withResolvers();
  parentSwitchStudent.mockReturnValueOnce(switching.promise);
  await open('attendance');
  await wrapper.findAll('[aria-labelledby="parent-student-switcher-label"] button')[1].trigger('click');
  expect(parentSwitchStudent).toHaveBeenCalledWith('family-test', 11);
  await finishLoading();
  const whileSwitching = scrolled.slice();
  // The new token reads the second child. A page that still returned the first child would be discarded.
  getParentDashboard.mockResolvedValue({
    student: { id: 11, campus_id: 9 }, upcoming_sessions: [],
    students: [{ id: 10, name: '同學甲' }, { id: 11, name: '同學乙' }],
  });
  switching.resolve({ token: 'family-second' });
  await flushPromises();
  expect(whileSwitching).toEqual([]);
  expect(wrapper.get('#parent-tab-home').attributes('aria-selected')).toBe('true');
  expect(scrolled).toEqual([]);
});
