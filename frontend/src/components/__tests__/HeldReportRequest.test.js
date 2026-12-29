import { afterEach, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { computed, h, ref } from 'vue';
import { defineAsyncControl } from '../defineAsyncPage.js';
import { useHeldReportRequest } from '../../composables/useHeldReportRequest.js';
import BugReportLauncher from '../BugReportLauncher.vue';

vi.mock('../../lib/bugReportsApi', async (importOriginal) => ({
  ...(await importOriginal()), fetchOpenReportsOnPage: vi.fn(async () => []),
}));

let app;
afterEach(() => { app?.unmount(); app = null; localStorage.clear(); document.body.innerHTML = ''; });

const ask = (description, target = window) => target.dispatchEvent(
  new CustomEvent('alltrue-open-bug-report', { detail: { description, relatedReference: '帳單ID 7' }, bubbles: true }));
const openForms = () => [...document.querySelectorAll('textarea')].map((el) => el.value).filter(Boolean);

function start(page = 'tuition-collect', failOnce = false) {
  localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 419, campuses: [15, 9] }, access_token: 'offline-fixture' }));
  const state = { user: ref(419), role: ref('director'), branch: ref(15), page: ref(page), shown: ref(true) };
  let load;
  const loaded = new Promise((resolve) => { load = () => resolve(BugReportLauncher); });
  const reportAttempt = ref(0);
  const Launcher = defineAsyncControl(() => {
    if (failOnce) {
      failOnce = false;
      return Promise.reject(new Error('offline'));
    }
    return loaded;
  }, { retryLabel: '回報工具', onRetry: () => reportAttempt.value++ });
  app = mount({
    setup() {
      const screen = computed(() => !state.user.value ? null : `${state.user.value}|${state.role.value}|${state.branch.value}|${state.page.value}`);
      const held = useHeldReportRequest(() => screen.value);
      return () => h('div', [
        h('button', { 'data-calendar-feedback': '' }),
        state.shown.value && h(Launcher, {
          key: reportAttempt.value, reporterId: '419', branchId: state.branch.value, currentPageKey: state.page.value,
          onReady: held.launcherReady, onGone: held.launcherGone,
        })]);
    },
  }, { attachTo: document.body, global: { config: { errorHandler(error) { if (error.message !== 'offline') throw error; } } } });
  return { ...state, async finish() { load(); await flushPromises(); await flushPromises(); } };
}

it('opens the prefilled report once the launcher has loaded', async () => {
  const app = start();
  ask('更正帳單時被擋');
  expect(openForms()).toEqual([]);
  await app.finish();
  expect(openForms()).toContain('更正帳單時被擋');
});

it('keeps only the latest early request', async () => {
  const app = start();
  ask('第一次'); ask('第二次');
  await app.finish();
  expect(openForms()).toEqual(['第二次']);
});

it.each([['branch', 9], ['page', 'calendar']])('drops the request after the %s changes', async (key, value) => {
  const app = start();
  ask('舊畫面的內容');
  app[key].value = value;
  await app.finish();
  expect(document.querySelector('textarea')).toBeNull();
});

it('drops the request when the launcher is removed before it loads', async () => {
  const app = start();
  ask('登出前的內容');
  app.shown.value = false;
  await app.finish();
  expect(document.querySelector('textarea')).toBeNull();
});

it('leaves requests to the launcher after it has loaded and does not repeat them', async () => {
  const app = start();
  await app.finish();
  ask('載入後');
  await flushPromises();
  expect(openForms()).toEqual(['載入後']);
  app.shown.value = false;
  await flushPromises();
  app.shown.value = true;
  await flushPromises();
  expect(document.querySelector('textarea')).toBeNull();
});

it('keeps the calendar button as the trigger', async () => {
  const app = start('calendar');
  ask('', document.querySelector('[data-calendar-feedback]'));
  await app.finish();
  expect(document.querySelector('textarea')).not.toBeNull();
});

it.each([['user', 420], ['user', null], ['role', 'teacher'], ['branch', 9], ['page', 'calendar']])(
  'never restores an old request after leaving and returning via %s', async (key, value) => {
    const app = start();
    ask('不要帶到下一個畫面');
    const original = app[key].value;
    app[key].value = value;
    app[key].value = original;
    await app.finish();
    expect(document.querySelector('textarea')).toBeNull();
  },
);

it('retries the failed download without losing the request or reloading the page', async () => {
  const app = start('tuition-collect', true);
  ask('網路中斷');
  await flushPromises();
  const retry = document.querySelector('[role="alert"] button');
  expect(retry.textContent).toContain('重新載入工具');
  retry.click();
  await app.finish();
  expect(openForms()).toEqual(['網路中斷']);
  expect(document.body.contains(retry)).toBe(false);
});
