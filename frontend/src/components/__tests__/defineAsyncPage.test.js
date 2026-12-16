import { flushPromises, mount } from '@vue/test-utils';
import { KeepAlive, defineComponent, h, onActivated, onMounted, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineAsyncControl, defineAsyncPage } from '../defineAsyncPage.js';
import { installPageAssetRecovery } from '../../lib/pageAssetRecovery';

const skeleton = '[data-testid="at-skeleton"]';
const content = '[data-testid="page"]';
const Page = { setup: () => () => h('main', { 'data-testid': 'page' }, 'Page') };

// Mount a host so queries follow Vue when its async wrapper replaces its root node.
function mountPage(AsyncPage, options) {
  return mount({ render: () => h(AsyncPage) }, options);
}

function resolvesAfter(ms) {
  return () => new Promise((resolve) => setTimeout(() => resolve({ default: Page }), ms));
}

describe('async page skeleton', () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());

  it('skips the skeleton when the page loads in 200 ms', async () => {
    const wrapper = mountPage(defineAsyncPage(resolvesAfter(200)));
    expect(wrapper.find(skeleton).exists()).toBe(false);

    await vi.advanceTimersByTimeAsync(199);
    expect(wrapper.find(skeleton).exists()).toBe(false);
    expect(wrapper.find(content).exists()).toBe(false);

    await vi.advanceTimersByTimeAsync(1);
    expect(wrapper.find(skeleton).exists()).toBe(false);
    expect(wrapper.find(content).exists()).toBe(true);

    await vi.advanceTimersByTimeAsync(400);
    expect(wrapper.find(skeleton).exists()).toBe(false);
    wrapper.unmount();
  });

  it('keeps the skeleton for 300 ms when the page loads in 310 ms', async () => {
    const wrapper = mountPage(defineAsyncPage(resolvesAfter(310)));
    await vi.advanceTimersByTimeAsync(299);
    expect(wrapper.find(skeleton).exists()).toBe(false);

    await vi.advanceTimersByTimeAsync(1);
    expect(wrapper.get(skeleton).classes()).not.toContain('at-skeleton--delayed');

    await vi.advanceTimersByTimeAsync(299);
    expect(wrapper.find(skeleton).exists()).toBe(true);
    expect(wrapper.find(content).exists()).toBe(false);

    await vi.advanceTimersByTimeAsync(11);
    expect(wrapper.find(skeleton).exists()).toBe(false);
    expect(wrapper.find(content).exists()).toBe(true);
    wrapper.unmount();
  });

  it('clears the show timer when navigating away from a pending page', async () => {
    let resolvePage;
    const loader = vi.fn(() => new Promise((resolve) => { resolvePage = resolve; }));
    const AsyncPage = defineAsyncPage(loader);
    const wrapper = mountPage(AsyncPage);
    await vi.advanceTimersByTimeAsync(100);
    expect(vi.getTimerCount()).toBe(1);

    wrapper.unmount();
    expect(vi.getTimerCount()).toBe(0);
    resolvePage(Page);
    await flushPromises();

    const reopened = mountPage(AsyncPage);
    expect(reopened.find(content).exists()).toBe(true);
    expect(reopened.find(skeleton).exists()).toBe(false);
    expect(loader).toHaveBeenCalledTimes(1);
    reopened.unmount();
  });

  it('preserves the mounted page when using KeepAlive', async () => {
    const mounted = vi.fn();
    const activated = vi.fn();
    const loader = vi.fn().mockResolvedValue(defineComponent({
      setup() {
        onMounted(mounted);
        onActivated(activated);
        return () => h(Page);
      },
    }));
    const AsyncPage = defineAsyncPage(loader);
    const active = ref(true);
    const wrapper = mount({
      setup: () => () => h(KeepAlive, () => active.value ? h(AsyncPage) : null),
    });
    await flushPromises();
    expect(wrapper.find(content).exists()).toBe(true);

    expect(activated).toHaveBeenCalledTimes(1);
    active.value = false;
    await flushPromises();
    expect(wrapper.find(content).exists()).toBe(false);

    active.value = true;
    await flushPromises();
    expect(wrapper.find(content).exists()).toBe(true);
    expect(wrapper.find(skeleton).exists()).toBe(false);
    expect(activated).toHaveBeenCalledTimes(2);
    expect(mounted).toHaveBeenCalledTimes(1);
    expect(loader).toHaveBeenCalledTimes(1);
    wrapper.unmount();
  });

  it('reports a failed load through Vue and can retry on remount', async () => {
    const error = new Error('chunk failed to load');
    const loader = vi.fn().mockRejectedValueOnce(error).mockResolvedValueOnce(Page);
    const errorHandler = vi.fn();
    const AsyncPage = defineAsyncPage(loader);
    const wrapper = mountPage(AsyncPage, { global: { config: { errorHandler } } });

    await flushPromises();
    expect(errorHandler.mock.calls[0][0]).toBe(error);
    expect(vi.getTimerCount()).toBe(0);
    wrapper.unmount();

    const retry = mountPage(AsyncPage);
    await flushPromises();
    expect(retry.find(content).exists()).toBe(true);
    expect(loader).toHaveBeenCalledTimes(2);
    retry.unmount();
  });

  it('lets a visible skeleton finish its minimum display when the load fails', async () => {
    const error = new Error('chunk failed to load after showing the skeleton');
    const loader = () => new Promise((_, reject) => setTimeout(() => reject(error), 310));
    const errorHandler = vi.fn();
    const wrapper = mountPage(defineAsyncPage(loader), { global: { config: { errorHandler } } });

    await vi.advanceTimersByTimeAsync(300);
    expect(wrapper.find(skeleton).exists()).toBe(true);

    await vi.advanceTimersByTimeAsync(299);
    expect(wrapper.find(skeleton).exists()).toBe(true);
    expect(errorHandler).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(11);
    expect(wrapper.find(skeleton).exists()).toBe(false);
    expect(wrapper.find(content).exists()).toBe(false);
    expect(errorHandler.mock.calls[0][0]).toBe(error);
    wrapper.unmount();
  });

  it('shows a message and a reload button instead of an empty page when the load fails', async () => {
    const wrapper = mountPage(defineAsyncPage(() => Promise.reject(new Error('offline'))), { global: { config: { errorHandler: () => {} } } });
    await flushPromises();
    const box = wrapper.get('[data-testid="page-load-error"]');
    expect(box.attributes('role')).toBe('alert');
    expect(box.text()).toContain('頁面載入失敗');
    expect(box.get('button').text()).toBe('重新整理');
    wrapper.unmount();
  });
});

describe('optional controls in an active view (#6195)', () => {
  afterEach(() => vi.useRealTimers());
  it('does not mount the loader until shown and uses only the current props', async () => {
    const pending = Promise.withResolvers();
    const loader = vi.fn(() => pending.promise);
    const mounted = vi.fn();
    const View = defineAsyncControl(loader);
    const visible = ref(false);
    const child = ref('甲');
    const wrapper = mount({ render: () => visible.value ? h(View, { child: child.value }) : null });
    expect(loader).not.toHaveBeenCalled();
    visible.value = true;
    await flushPromises();
    expect(loader).toHaveBeenCalledTimes(1);
    expect(wrapper.find(skeleton).exists()).toBe(false);
    visible.value = false;
    await flushPromises();
    pending.resolve({ default: defineComponent({
      props: { child: String },
      setup(props) {
        onMounted(() => mounted(props.child));
        return () => h('span', props.child);
      },
    }) });
    await flushPromises();
    expect(mounted).not.toHaveBeenCalled();
    child.value = '乙';
    visible.value = true;
    await flushPromises();
    expect(loader).toHaveBeenCalledTimes(1);
    expect(mounted.mock.calls).toEqual([['乙']]);
    expect(wrapper.text()).toBe('乙');
    wrapper.unmount();
  });

  it.each([false, true])('a failed nested import preserves unsaved work (panel=%s)', async panel => {
    vi.useFakeTimers();
    const reload = vi.fn();
    const browser = Object.assign(new EventTarget(), {
      location: { reload },
      sessionStorage: { getItem: () => null, setItem: vi.fn() },
    });
    installPageAssetRecovery(browser, 'parent-start');
    const load = vi.fn(async () => {
      const error = new Error('missing optional component');
      browser.dispatchEvent(Object.assign(new Event('vite:preloadError'), { payload: error }));
      throw error;
    });
    const errorHandler = vi.fn();
    const view = mountPage(defineAsyncControl(load, { panel }), { global: { config: { errorHandler } } });
    await flushPromises();
    await vi.advanceTimersByTimeAsync(1);
    expect(view.get('[role="alert"]').text()).toContain('重新整理');
    expect(errorHandler).toHaveBeenCalledTimes(1);
    expect(reload).not.toHaveBeenCalled();
    view.unmount();
    // The existing protection for an unrelated page failure still runs.
    browser.dispatchEvent(Object.assign(new Event('vite:preloadError'), { payload: new Error('stale page') }));
    await vi.advanceTimersByTimeAsync(1);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('offers the existing recovery action on failure, retrying only on remount', async () => {
    const loader = vi.fn().mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce(Page);
    const errorHandler = vi.fn();
    const View = defineAsyncControl(loader);
    const wrapper = mountPage(View, { global: { config: { errorHandler } } });
    await flushPromises();
    expect(wrapper.get('[role="alert"]').text()).toContain('重新整理');
    expect(loader).toHaveBeenCalledTimes(1);
    expect(errorHandler).toHaveBeenCalledTimes(1);
    wrapper.unmount();
    const second = mountPage(View);
    await flushPromises();
    expect(second.find(content).exists()).toBe(true);
    expect(loader).toHaveBeenCalledTimes(2);
    second.unmount();
  });
});
