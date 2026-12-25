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
});
