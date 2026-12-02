import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ParentBillingTab from '../ParentBillingTab.vue';

describe('ParentBillingTab (Apple-style billing, #4986)', () => {
  it('shows gentle payment reminder and tabular invoice list without blame wording', () => {
    const w = mount(ParentBillingTab, {
      props: {
        paymentAlerts: [{ class_id: 10, subject: '英文', remaining_sessions: 2, paid: false }],
        invoices: [
          { id: 1, IssueDate: '2026-11-01', TotalAmount: 12000, Status: 'paid', campus_name: '興隆分校', reconciled_at: '2026-11-02' },
          { id: 2, IssueDate: '2026-12-01', TotalAmount: 8000, Status: 'unpaid', campus_name: '興隆分校' },
        ],
      },
    });
    expect(w.text()).toContain('繳費提醒');
    expect(w.text()).toContain('待繳費');
    expect(w.text()).toContain('$12,000');
    expect(w.text()).toContain('$8,000');
    expect(w.text()).toContain('已確認');
    expect(w.text()).not.toContain('欠');
  });

  it('shows calm empty state when no payment alerts exist', () => {
    const w = mount(ParentBillingTab, {
      props: { paymentAlerts: [], invoices: [] },
    });
    expect(w.text()).toContain('目前無待繳費項目');
  });
});
