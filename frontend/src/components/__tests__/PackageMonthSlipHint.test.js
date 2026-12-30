import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import BillList from '../tuition/BillList.vue';

describe('finished package month slip menu (#6575)', () => {
  it('names the actual primary action and leaves sending disabled for this month', async () => {
    const month = {
      id: null, student_id: 1, student_name: '學生甲', subject: '月結整包', package_id: 7,
      package_month_period: '2026-10', schedule_mode: 'date', payment_status: 'unpaid',
      payable_status: 'unbilled', payable_outstanding: null, monthly_sessions: 3, estimated_amount: 4950,
    };
    const w = mount(BillList, {
      props: { alertRows: [month], canDocs: true, today: '2026-11-05' },
      global: { stubs: { teleport: true } },
    });
    try {
      const row = w.get('[data-testid="bill-row-p7-2026-10"]');
      const primary = row.get('[data-testid="bill-action-p7-2026-10"]');
      expect(primary.text()).toBe('開整包帳單');
      const more = row.get('[aria-haspopup="menu"]');
      await more.trigger('click');
      const slip = row.get('[role="menuitem"][data-action="slip"]');
      expect(slip.attributes('aria-disabled')).toBe('true');
      const reason = slip.get('span');
      expect(reason.text()).toBe(`請先按「${primary.text()}」`);
      expect(slip.attributes('aria-describedby')).toBe(reason.attributes('id'));
      await slip.trigger('click');
      expect(w.emitted('menu')).toBeUndefined();
      expect(w.emitted('action')).toBeUndefined();
      await more.trigger('click');
      await primary.trigger('click');
      expect(w.emitted('action')).toEqual([[expect.objectContaining({ package_id: 7, src: expect.objectContaining({ package_month_period: '2026-10' }) }), 'package-month-bill']]);
    } finally {
      w.unmount();
    }
  });
});
