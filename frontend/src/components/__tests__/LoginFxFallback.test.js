import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import { mount } from '@vue/test-utils';

vi.mock('../motion/fx/fxGate', () => ({
  fxAllowed: vi.fn(() => true),
}));

import LoginFx from '../motion/LoginFx.vue';
import { fxAllowed } from '../motion/fx/fxGate';
import { installPageAssetRecovery } from '../../lib/pageAssetRecovery';

async function flushPromises() {
  await nextTick();
  await Promise.resolve();
  await Promise.resolve();
  await nextTick();
}

describe('LoginFx (#5848 preload fallback)', () => {
  const originalRequestIdle = window.requestIdleCallback;
  const originalCancelIdle = window.cancelIdleCallback;

  beforeEach(() => {
    vi.useFakeTimers();
    fxAllowed.mockReturnValue(true);
    window.requestIdleCallback = undefined;
    window.cancelIdleCallback = undefined;
  });

  afterEach(() => {
    vi.useRealTimers();
    window.requestIdleCallback = originalRequestIdle;
    window.cancelIdleCallback = originalCancelIdle;
  });

  async function verifyFallbackWithoutReload(message) {
    const errors = [];
    const browser = new EventTarget();
    browser.sessionStorage = { getItem: vi.fn(), setItem: vi.fn() };
    browser.location = { reload: vi.fn() };
    installPageAssetRecovery(browser, 'test-build');
    const loadSilk = vi.fn(async () => {
      const error = new Error(message);
      browser.dispatchEvent(Object.assign(new Event('vite:preloadError', { cancelable: true }), { payload: error }));
      throw error;
    });

    const wrapper = mount(LoginFx, {
      props: { loadSilk },
      global: {
        config: {
          errorHandler(err) {
            errors.push(err);
          },
        },
        stubs: {
          AuroraBackground: defineComponent({ render: () => h('div', { 'data-testid': 'aurora-base' }) }),
        },
      },
    });

    expect(wrapper.find('[data-testid="aurora-base"]').exists()).toBe(true);

    await vi.runAllTimersAsync();

    expect(loadSilk).toHaveBeenCalledTimes(1);
    expect(errors).toEqual([]);
    expect(wrapper.find('[data-testid="aurora-base"]').exists()).toBe(true);
    expect(browser.location.reload).not.toHaveBeenCalled();
    expect(browser.sessionStorage.setItem).not.toHaveBeenCalled();

    const requiredError = new Error(message);
    browser.dispatchEvent(Object.assign(new Event('vite:preloadError', { cancelable: true }), { payload: requiredError }));
    await vi.runAllTimersAsync();
    expect(browser.location.reload).toHaveBeenCalledTimes(1);
    wrapper.unmount();
  }

  it('silently falls back to AuroraBackground when the decorative Silk chunk fails to preload CSS', async () => {
    await verifyFallbackWithoutReload('Unable to preload CSS for /assets/SilkBackground-test.css');
  });

  it('falls back without reloading when the decorative Silk module fails to import', async () => {
    await verifyFallbackWithoutReload('Importing a module script failed.');
  });

  it('renders Silk when the async chunk resolves cleanly and cancels idle timer on unmount', async () => {
    const FakeSilk = defineComponent({ render: () => h('div', { 'data-testid': 'silk-layer' }) });
    const loadSilk = vi.fn(() => Promise.resolve(FakeSilk));

    const earlyWrapper = mount(LoginFx, {
      props: { loadSilk },
      global: {
        stubs: { AuroraBackground: true },
      },
    });
    earlyWrapper.unmount();
    vi.advanceTimersByTime(300);
    await flushPromises();
    expect(loadSilk).not.toHaveBeenCalled();

    const wrapper = mount(LoginFx, {
      props: { loadSilk },
      global: {
        stubs: { AuroraBackground: true },
      },
    });
    vi.advanceTimersByTime(300);
    await flushPromises();

    expect(loadSilk).toHaveBeenCalledTimes(1);
    expect(wrapper.find('[data-testid="silk-layer"]').exists()).toBe(true);
    wrapper.unmount();
  });
});
