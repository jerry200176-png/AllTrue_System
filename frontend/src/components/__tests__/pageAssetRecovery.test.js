import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { installPageAssetRecovery } from '../../lib/pageAssetRecovery.js';

function openTab(storage, build) {
  const browser = new EventTarget();
  browser.sessionStorage = storage;
  browser.location = { reload: vi.fn() };
  installPageAssetRecovery(browser, build);
  return browser;
}

describe('page asset recovery', () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());

  it('preserves the rejection and shares one refresh between MIME and preload errors across navigation', () => {
    const storage = new Map();
    const tabStorage = { getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value) };
    const first = openTab(tabStorage, 'bundle-a');
    const event = new Event('vite:preloadError', { cancelable: true });
    expect(first.dispatchEvent(event)).toBe(true);
    vi.runAllTimers();
    expect(first.location.reload).toHaveBeenCalledTimes(1);
    first.dispatchEvent(new ErrorEvent('error', { message: 'invalid JavaScript MIME type' }));
    expect(first.location.reload).toHaveBeenCalledTimes(1);

    const refreshed = openTab(tabStorage, 'bundle-a');
    refreshed.dispatchEvent(new Event('vite:preloadError'));
    vi.runAllTimers();
    expect(refreshed.location.reload).not.toHaveBeenCalled();
    const next = openTab(tabStorage, 'bundle-b');
    next.dispatchEvent(new ErrorEvent('error', { message: 'unrelated' }));
    expect(next.location.reload).not.toHaveBeenCalled();
    next.dispatchEvent(new ErrorEvent('error', { message: 'invalid JavaScript MIME type' }));
    expect(next.location.reload).toHaveBeenCalledTimes(1);

    // A rollback or alternating cached builds must not restart the refresh cycle.
    for (const build of ['bundle-a', 'bundle-b']) {
      const revisited = openTab(tabStorage, build);
      revisited.dispatchEvent(new Event('vite:preloadError'));
      vi.runAllTimers();
      expect(revisited.location.reload).not.toHaveBeenCalled();
    }
  });

  it('keeps manual recovery available when tab storage is blocked', () => {
    const browser = openTab({ getItem() { throw new Error('storage blocked'); } }, 'bundle-a');
    expect(browser.dispatchEvent(new Event('vite:preloadError', { cancelable: true }))).toBe(true);
    vi.runAllTimers();
    expect(browser.location.reload).not.toHaveBeenCalled();
  });
});
