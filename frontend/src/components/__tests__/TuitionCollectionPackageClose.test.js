// #5494: the paid package row is a pool; its representative member must not receive a fake whole-pool close.
import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';
import { confirmState, settleConfirm } from '../../composables/useConfirmDialog';
import TuitionCollectionPage from '../../pages/TuitionCollectionPage.vue';

vi.mock('../../lib/authedFetch.js', async (original) => ({ ...await original(), getAccessToken: async () => 'synthetic-token' }));
const json = body => ({ ok: true, status: 200, json: async () => body });
afterEach(() => { vi.unstubAllGlobals(); localStorage.clear(); });
async function pageWith(rows, role = 'director') {
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'synthetic-token', user: { role } }));
  const fetch = vi.fn(async input => json(String(input).includes('/api/v1/alerts/tuition') ? rows : []));
  vi.stubGlobal('fetch', fetch);
  const page = shallowMount(TuitionCollectionPage, { props: { branchId: 1 }, global: { renderStubDefaultSlot: true } });
  await flushPromises();
  return { page, fetch, ledger: page.findComponent({ name: 'AccountingLedgerModal' }) };
}
const row = (id, overrides = {}) => ({ id, student_id: id + 100, student_name: '合成學生', subject: '數學', schedule_mode: 'count', remaining_sessions: 0, payment_status: 'renew_needed', payable_outstanding: 0, ...overrides });
describe('Package close boundary from actual alert rows', () => {
  it.each(['renew_needed', 'monthly_due_soon'])('keeps %s pool visible and blocks a stale close event without sending a request', async payment_status => {
    const { page, fetch, ledger } = await pageWith([row(31, { package_id: 81, payment_status })]);
    try {
      const actions = ledger.props('rowActions')[31];
      expect(actions.settle).toBe(false);
      expect(actions.settleBlockedReason).toContain('共用方案');
      ledger.vm.$emit('row-action', { kind: 'settle', courseId: 31 });
      await flushPromises();
      expect(page.find('[data-testid="tc-settle-dialog"]').exists()).toBe(false);
      expect(fetch.mock.calls.every(([, options]) => !options?.method || options.method === 'GET')).toBe(true);
      expect(ledger.props('rowActions')[31]).toBeDefined();
    } finally { page.unmount(); }
  });
  it.each(['renew_needed', 'monthly_due_soon'])('preserves the existing standalone %s close dialog', async payment_status => {
    const { page, ledger } = await pageWith([row(41, { payment_status })]);
    try {
      expect(ledger.props('rowActions')[41].settle).toBe(true);
      ledger.vm.$emit('row-action', { kind: 'settle', courseId: 41 });
      await flushPromises();
      expect(page.find('[data-testid="tc-settle-dialog"]').text()).toContain('結案');
    } finally { page.unmount(); }
  });
  it.each([['director', true], ['teacher', false]])('ends the whole plan only for a permitted %s role; a monthly member still goes to HQ', async (role, allowed) => {
    const { page, fetch, ledger } = await pageWith([row(31, { package_id: 81 }), row(41)], role);
    const report = vi.fn();
    window.addEventListener('alltrue-open-bug-report', report);
    const writes = () => fetch.mock.calls.filter(([, options]) => options?.method === 'POST').map(([url, options]) => [String(url), JSON.parse(options.body)]);
    try {
      expect(ledger.props('canReportPackageClose')).toBe(allowed);
      ledger.vm.$emit('report-package-close', { branchId: 1, studentId: 131, courseId: 32, packageId: null });
      await flushPromises();
      expect(report).toHaveBeenCalledTimes(allowed ? 1 : 0);
      expect(writes()).toEqual([]);

      page.vm.$.setupState.ledgerOpen = true;
      fetch.mockImplementation(async input => json(String(input).includes('/course-packages/81/close')
        ? { eligible: false, refusals: [{ code: 'remaining_sessions_nonzero', message: '方案尚餘 2 堂，須為 0 才能整包結束' }] } : []));
      ledger.vm.$emit('report-package-close', { branchId: 1, studentId: 131, courseId: 31, packageId: 81 });
      await flushPromises();
      expect(writes()).toEqual(allowed ? [['/api/v1/course-packages/81/close', { dry_run: true }]] : []);
      if (!allowed) return;
      expect(confirmState.value.message).toContain('方案尚餘 2 堂');
      settleConfirm(true);
      await flushPromises();
      expect(report).toHaveBeenCalledTimes(2);
      expect(report.mock.calls[1][0].detail.relatedReference).toMatch(/app_page=course-mgmt&branch_id=1&student_id=131&course_id=31 共用方案編號 81$/);

      // The preview answers after the ledger was closed: nothing is asked, nothing is written.
      ledger.vm.$emit('report-package-close', { branchId: 1, studentId: 131, courseId: 31, packageId: 81 });
      page.vm.$.setupState.ledgerOpen = false;
      await flushPromises();
      expect(confirmState.value).toBeNull();
      expect(report).toHaveBeenCalledTimes(2);

      // Same when another student's ledger, opened by course (no list position), is on screen by then.
      const state = page.vm.$.setupState;
      Object.assign(state, { ledgerStudentClassId: 31, ledgerOpen: true });
      ledger.vm.$emit('report-package-close', { branchId: 1, studentId: 131, courseId: 31, packageId: 81 });
      state.ledgerOpen = false;
      Object.assign(state, { ledgerStudentClassId: 41, ledgerOpen: true });
      await flushPromises();
      expect(confirmState.value).toBeNull();
    } finally {
      window.removeEventListener('alltrue-open-bug-report', report);
      page.unmount();
    }
  });

  it('a preview that answers after the director left the kept-alive page asks nothing', async () => {
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'synthetic-token', user: { role: 'director' } }));
    vi.stubGlobal('fetch', vi.fn(async input => json(String(input).includes('/close')
      ? { eligible: false, refusals: [{ code: 'x', message: '方案尚餘 2 堂' }] } : [])));
    const app = shallowMount({ components: { TuitionCollectionPage }, data: () => ({ on: true }),
      template: '<KeepAlive><TuitionCollectionPage v-if="on" :branch-id="1" /></KeepAlive>' },
    { global: { stubs: { TuitionCollectionPage: false, KeepAlive: false }, renderStubDefaultSlot: true } });
    try {
      await flushPromises();
      const page = app.findComponent(TuitionCollectionPage);
      const end = () => page.findComponent({ name: 'AccountingLedgerModal' }).vm.$emit('report-package-close', { branchId: 1, studentId: 131, courseId: 31, packageId: 81 });
      page.vm.$.setupState.ledgerOpen = true;
      end();
      await flushPromises();
      expect(confirmState.value).not.toBeNull();
      settleConfirm(false);
      await flushPromises();
      end();
      await app.setData({ on: false });
      await flushPromises();
      expect(confirmState.value).toBeNull();
    } finally { app.unmount(); }
  });
});
