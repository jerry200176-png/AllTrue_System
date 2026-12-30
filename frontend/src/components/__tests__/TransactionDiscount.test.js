import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

const { createUniversalClassSchedule } = vi.hoisted(() => ({ createUniversalClassSchedule: vi.fn() }));
vi.mock('../../lib/universalSchedulerApi', () => ({ createUniversalClassSchedule }));
vi.mock('../../lib/coursePackagesApi', () => ({ createMultiSubjectPackage: vi.fn() }));
vi.mock('../../lib/subjectsApi', () => ({ fetchSubjectOptions: vi.fn(async () => []) }));
vi.mock('../../lib/substituteApi.js', () => ({
  fetchTeacherAvailability: vi.fn(async () => []),
  previewTeacherLeaves: vi.fn(async () => ({ conflicts: [] })),
  batchSubstitute: vi.fn(async () => ({})),
  substitutionUndo: vi.fn(),
  fetchTeachersAvailability: vi.fn(),
}));
vi.mock('../../supabase', () => ({
  supabase: { auth: { getSession: vi.fn(async () => ({ data: { session: null } })) } },
}));
import {
  canApplyRenewalPreview,
  estimateMonthlyRenewalCharge,
  estimatePurchaseBatchCharge,
  getRenewalPreviewAmount,
} from '../../lib/coursePricing.js';
import UniversalClassScheduler from '../UniversalClassScheduler.vue';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));

describe('transaction pricing without discounts', () => {
  const mountScheduler = (props = {}) => mount(UniversalClassScheduler, {
    props: {
      branchId: 1,
      students: [{ id: 1, name: '學生' }],
      teachers: [{ id: 2, name: '老師' }],
      rooms: [],
      ...props,
    },
    global: { stubs: {
      SearchableSelect: { template: '<select><slot /></select>' },
      TeacherAvailabilityPlanner: { template: '<div />' },
      CoursePaymentDateField: { template: '<input />' },
    } },
  });

  // Founder 2026-10-14「不要有折扣功能了」: no screen offers a transaction discount, for any role.
  it('never renders a discount panel or sends a discount, even for a director mount', async () => {
    const director = mountScheduler({ allowFinancialDiscount: true });
    await flushPromises();
    expect(director.find('[data-testid="transaction-discount-panel"]').exists()).toBe(false);
    expect(director.text()).not.toContain('交易折扣');
    expect(director.vm.form.discount).toBeUndefined();
    director.unmount();
  });

  it('leaves no discount entry in course creation, purchase or monthly renewal', () => {
    const read = (rel) => readFileSync(resolve(__dirname, rel), 'utf8');
    for (const rel of [
      '../UniversalClassScheduler.vue',
      '../course-management/RenewMonthlyModal.vue',
      '../course-management/MonthlyBatchRenewModal.vue',
      '../../pages/StudentsList.vue',
      '../../pages/SmartCalendar.vue',
      '../../pages/CourseManagement.vue',
      '../../App.vue',
    ]) {
      const source = read(rel);
      expect(source, rel).not.toContain('交易折扣');
      expect(source, rel).not.toContain('打折');
      expect(source, rel).not.toContain('allow-financial-discount');
      expect(source, rel).not.toMatch(/discount: \{ type: 'NONE'/);
    }
  });

  it('uses the backend canonical hourly total for purchase and monthly renewal previews', () => {
    const hourly = { Rate: 500, rate_unit: 'hour', SessionDuration: 120, Charge: 9999, monthly_sessions: 2 };
    expect(estimatePurchaseBatchCharge(hourly, 2)).toBe(2000);
    expect(estimatePurchaseBatchCharge({ ...hourly, SessionDuration: 90 }, 3)).toBe(2500);
    expect(estimateMonthlyRenewalCharge(hourly)).toBe(2000);
  });

  it('uses date-specific server renewal-preview totals for different weekly periods', () => {
    const shorterPeriod = { requested_end_date: '2032-02-28', billing: { amount_due: 1500 } };
    const longerPeriod = { requested_end_date: '2032-03-31', billing: { amount_due: 2250 } };
    expect(getRenewalPreviewAmount(shorterPeriod)).toBe(1500);
    expect(getRenewalPreviewAmount(longerPeriod)).toBe(2250);
    expect(getRenewalPreviewAmount(shorterPeriod)).not.toBe(getRenewalPreviewAmount(longerPeriod));
  });

  it('rejects an out-of-order renewal preview before it can overwrite the latest period', async () => {
    let resolveOld;
    let resolveNew;
    const oldResponse = new Promise((resolve) => { resolveOld = resolve; });
    const newResponse = new Promise((resolve) => { resolveNew = resolve; });
    const currentRequestId = 2;
    const applied = [];
    const apply = async (response, requestId, endDate) => {
      const preview = await response;
      if (canApplyRenewalPreview({
        requestId,
        currentRequestId,
        courseId: 7,
        currentCourseId: 7,
        requestedEndDate: endDate,
        currentEndDate: '2032-03-31',
      })) applied.push(getRenewalPreviewAmount(preview));
    };
    const old = apply(oldResponse, 1, '2032-02-28');
    const latest = apply(newResponse, 2, '2032-03-31');
    resolveOld({ billing: { amount_due: 1500 } });
    await old;
    expect(applied).toEqual([]);
    resolveNew({ billing: { amount_due: 2250 } });
    await latest;
    expect(applied).toEqual([2250]);
  });
});
