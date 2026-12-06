import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import { mount } from '@vue/test-utils';

vi.mock('../motion/fx/fxGate', () => ({
  fxAllowed: vi.fn(() => true),
}));

import LoginFx from '../motion/LoginFx.vue';
import { fxAllowed } from '../motion/fx/fxGate';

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

  it('silently falls back to AuroraBackground when the decorative Silk chunk fails to preload CSS', async () => {
    const errors = [];
    const loadSilk = vi.fn(() => Promise.reject(new Error('Unable to preload CSS for /assets/SilkBackground-test.css')));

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

    vi.advanceTimersByTime(300);
    await flushPromises();

    expect(loadSilk).toHaveBeenCalledTimes(1);
    expect(errors).toEqual([]);
    expect(wrapper.find('[data-testid="aurora-base"]').exists()).toBe(true);
    wrapper.unmount();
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
