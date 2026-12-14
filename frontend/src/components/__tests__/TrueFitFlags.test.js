import { describe, it, expect, beforeEach, vi } from 'vitest';
import {
  isTrueFitFeatureEnabled,
  loadTrueFitBackendFlag,
  resetTrueFitBackendFlag,
} from '../../lib/truefitFlags.js';

describe('truefitFlags four-branch runtime gate', () => {
  beforeEach(() => {
    resetTrueFitBackendFlag();
    vi.restoreAllMocks();
  });

  it('starts false (fail-closed) until backend confirms 200', () => {
    expect(isTrueFitFeatureEnabled()).toBe(false);
  });

  it('enables TrueFit only when backend returns 200 OK', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, status: 200 }));
    const enabled = await loadTrueFitBackendFlag('tok-pilot');
    expect(enabled).toBe(true);
    expect(isTrueFitFeatureEnabled()).toBe(true);
  });

  it('stays disabled on 403 (non-pilot campus or non-teacher) and 404 (kill-switch)', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 403 }));
    expect(await loadTrueFitBackendFlag('tok-other')).toBe(false);
    expect(isTrueFitFeatureEnabled()).toBe(false);

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 404 }));
    expect(await loadTrueFitBackendFlag('tok-off')).toBe(false);
    expect(isTrueFitFeatureEnabled()).toBe(false);
  });

  it('resets to disabled on logout or missing token', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, status: 200 }));
    await loadTrueFitBackendFlag('tok-pilot');
    expect(isTrueFitFeatureEnabled()).toBe(true);

    resetTrueFitBackendFlag();
    expect(isTrueFitFeatureEnabled()).toBe(false);
    expect(await loadTrueFitBackendFlag('')).toBe(false);
  });

  it('ignores stale in-flight 200 responses after logout or user switch', async () => {
    let resolveSlow;
    const slowPromise = new Promise((resolve) => { resolveSlow = resolve; });
    vi.stubGlobal('fetch', vi.fn().mockReturnValueOnce(slowPromise));

    const pending = loadTrueFitBackendFlag('tok-pilot-slow');
    resetTrueFitBackendFlag();
    resolveSlow({ ok: true, status: 200 });
    await pending;

    expect(isTrueFitFeatureEnabled()).toBe(false);
  });
});
