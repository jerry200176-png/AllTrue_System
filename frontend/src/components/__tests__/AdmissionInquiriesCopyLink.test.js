import { describe, expect, it, vi, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';

vi.mock('../../api', () => ({
  admissionAction: vi.fn(),
  getAdmissionBranches: vi.fn(async () => [{ id: 1, name: '大安分校' }, { id: 2, name: '木柵分校' }]),
  getAdmissionTeachers: vi.fn(async () => []),
  getTrialHolds: vi.fn(async () => []),
  submitAdmissionInquiry: vi.fn(),
  getAdmissionInquiries: vi.fn(async () => ({ data: [] })),
}));
import AdmissionInquiriesPage from '../../pages/AdmissionInquiriesPage.vue';

const copyBtn = (w) => w.findAll('button').find((b) => /問班連結|請先選擇分校/.test(b.text()));

async function setup(branchId = 1) {
  const w = mount(AdmissionInquiriesPage, { props: { branchId, token: 't' } });
  await flushPromises();
  return w;
}

describe('staff copy-link success is bound to the branch it copied', () => {
  let resolveWrite, writes;
  beforeEach(() => {
    writes = [];
    Object.defineProperty(navigator, 'clipboard', {
      configurable: true,
      value: { writeText: vi.fn((t) => { writes.push(t); return new Promise((r) => { resolveWrite = r; }); }) },
    });
  });

  it('shows success for the copied branch', async () => {
    const w = await setup(1);
    await copyBtn(w).trigger('click');
    resolveWrite(); await flushPromises();
    expect(copyBtn(w).text()).toContain('已複製大安分校問班連結');
    expect(writes[0]).toContain('branch=1');
  });

  it('a clipboard write that finishes after switching branch does not mark the new branch copied', async () => {
    const w = await setup(1);
    await copyBtn(w).trigger('click');
    await w.setProps({ branchId: 2 }); await flushPromises();
    resolveWrite(); await flushPromises();
    expect(copyBtn(w).text()).toBe('複製木柵分校問班連結');
  });

  it('switching branch right after success clears the success text', async () => {
    const w = await setup(1);
    await copyBtn(w).trigger('click');
    resolveWrite(); await flushPromises();
    await w.setProps({ branchId: 2 }); await flushPromises();
    expect(copyBtn(w).text()).toBe('複製木柵分校問班連結');
  });

  it('a rejected clipboard write is not reported as success', async () => {
    navigator.clipboard.writeText = vi.fn(() => Promise.reject(new Error('denied')));
    const w = await setup(1);
    await copyBtn(w).trigger('click'); await flushPromises();
    expect(copyBtn(w).text()).toBe('複製大安分校問班連結');
    expect(w.text()).toContain('複製失敗');
  });

  it('does not start a second clipboard write while one is pending, even after switching branch', async () => {
    const w = await setup(1);
    await copyBtn(w).trigger('click');
    await w.setProps({ branchId: 2 }); await flushPromises();
    expect(copyBtn(w).attributes('disabled')).toBeDefined();
    await copyBtn(w).trigger('click');
    expect(writes).toHaveLength(1);
    resolveWrite(); await flushPromises();
    expect(copyBtn(w).attributes('disabled')).toBeUndefined();
    await copyBtn(w).trigger('click');
    resolveWrite(); await flushPromises();
    expect(writes).toHaveLength(2);
    expect(writes[1]).toContain('branch=2');
    expect(copyBtn(w).text()).toBe('已複製木柵分校問班連結');
  });

  it('two slow writes (second would finish first): both buttons stay locked, and the clipboard holds what the screen says', async () => {
    let clipboard = '';
    const finish = [];
    navigator.clipboard.writeText = vi.fn((t) => new Promise((r) => { finish.push(() => { clipboard = t; r(); }); }));
    const w = await setup(1);
    const buttons = () => w.findAll('button').filter((b) => /問班連結$/.test(b.text()));
    const locked = () => buttons().map((b) => b.attributes('disabled') !== undefined);
    expect(buttons()).toHaveLength(2); // page header and empty state
    await buttons()[0].trigger('click');
    expect(locked()).toEqual([true, true]);
    await w.setProps({ branchId: 2 }); await flushPromises();
    expect(locked()).toEqual([true, true]);
    // Skip the disabled attribute: the handler itself must refuse the second write too.
    void w.vm.$.setupState.copyPublicLink();
    await buttons()[1].trigger('click');
    // Second write first, first write last. With the lock there is no second write to finish.
    finish[1]?.(); await flushPromises();
    finish[0](); await flushPromises();
    expect(finish).toHaveLength(1);
    expect(clipboard).toContain('branch=1');
    expect(w.text()).not.toContain('已複製');
    expect(locked()).toEqual([false, false]);

    await buttons()[1].trigger('click');
    finish[1](); await flushPromises();
    expect(clipboard).toContain('branch=2');
    expect(buttons().map((b) => b.text())).toEqual(['已複製木柵分校問班連結', '已複製木柵分校問班連結']);
  });

  it('fallback: execCommand false is a failure and the textarea is removed; a throw also cleans up', async () => {
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: undefined });
    document.execCommand = vi.fn(() => false);
    const w = await setup(1);
    await copyBtn(w).trigger('click'); await flushPromises();
    expect(w.text()).toContain('複製失敗');
    expect(copyBtn(w).text()).toBe('複製大安分校問班連結');
    expect(document.querySelectorAll('textarea[style*="fixed"]')).toHaveLength(0);
    document.execCommand = vi.fn(() => { throw new Error('x'); });
    await copyBtn(w).trigger('click'); await flushPromises();
    expect(document.execCommand).toHaveBeenCalledTimes(1);
    expect(copyBtn(w).text()).toBe('複製大安分校問班連結');
    expect(document.querySelectorAll('textarea[style*="fixed"]')).toHaveLength(0);
    expect(copyBtn(w).attributes('disabled')).toBeUndefined();
  });

  it('a write still pending from a page that was left blocks the new page instance and cannot be overwritten', async () => {
    const a = await setup(1);
    await copyBtn(a).trigger('click');
    a.unmount();
    const b = await setup(2);
    expect(copyBtn(b).attributes('disabled')).toBeDefined();
    await copyBtn(b).trigger('click');
    expect(writes).toHaveLength(1);
    resolveWrite(); await flushPromises();
    expect(copyBtn(b).attributes('disabled')).toBeUndefined();
    expect(copyBtn(b).text()).toBe('複製木柵分校問班連結');
    await copyBtn(b).trigger('click');
    resolveWrite(); await flushPromises();
    expect(writes).toHaveLength(2);
    expect(writes[1]).toContain('branch=2');
    expect(copyBtn(b).text()).toBe('已複製木柵分校問班連結');
  });
});
