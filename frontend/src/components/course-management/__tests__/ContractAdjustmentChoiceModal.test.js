import { describe, it, expect } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import ContractAdjustmentChoiceModal from '../ContractAdjustmentChoiceModal.vue';
import ContractAmendmentModal from '../ContractAmendmentModal.vue';
import ContractAmendmentRevertModal from '../ContractAmendmentRevertModal.vue';

describe('ContractAdjustmentChoiceModal', () => {
  it('explains the independent adjustment workflows without exposing their APIs', () => {
    const wrapper = mount(ContractAdjustmentChoiceModal, {
      props: { show: true, studentName: '測試學生', subject: 'math', paymentStatus: 'unpaid' },
    });

    expect(wrapper.text()).toContain('未付款，更正堂數');
    expect(wrapper.text()).toContain('搬移上課紀錄到另一份合約');
    expect(wrapper.text()).toContain('提前結束／調整合約總堂數');
    expect(wrapper.text()).toContain('不需要目標課程');
    expect(wrapper.text()).toContain('不改任何課程堂數或金額');
    expect(wrapper.text()).not.toContain('billing-correction');
    expect(wrapper.text()).not.toContain('transfer-sessions');
  });

  it.each(['paid', 'partial', 'pending_report', ''])('blocks billing correction for %s payment state', async (paymentStatus) => {
    const wrapper = mount(ContractAdjustmentChoiceModal, {
      props: { show: true, paymentStatus, billingAvailable: true },
    });
    const billing = wrapper.findAll('.choice-card')[0];
    expect(billing.attributes('disabled')).toBeDefined();
    await billing.trigger('click');
    expect(wrapper.emitted('choose')).toBeUndefined();
  });

  it('fails closed when tutoring or anomaly policy marks billing unavailable', async () => {
    const wrapper = mount(ContractAdjustmentChoiceModal, {
      props: { show: true, paymentStatus: 'unpaid', billingAvailable: false },
    });
    expect(wrapper.findAll('.choice-card')[0].attributes('disabled')).toBeDefined();
    expect(wrapper.text()).toContain('不適用未付款堂數更正');
  });

  it('routes each choice to the existing workflow', async () => {
    const wrapper = mount(ContractAdjustmentChoiceModal, {
      props: { show: true, studentName: '測試學生', subject: 'math', paymentStatus: 'unpaid' },
    });
    const choices = wrapper.findAll('.choice-card');

    await choices[0].trigger('click');
    await choices[1].trigger('click');
    await choices[2].trigger('click');

    expect(wrapper.emitted('choose')).toEqual([['billing'], ['amendment'], ['transfer']]);
  });

  it('offers 轉給手足 where directors look for it, only when the contract can be transferred (#6951)', async () => {
    const wrapper = mount(ContractAdjustmentChoiceModal, { props: { show: true, paymentStatus: 'paid' } });
    const card = wrapper.get('[data-testid="contract-adjust-sibling"]');
    expect(card.element.disabled).toBe(true);
    expect(card.text()).toContain('已繳清、還沒結案的合約才能轉給手足');
    await wrapper.setProps({ siblingTransferAvailable: true });
    await card.trigger('click');
    expect(wrapper.emitted('choose')).toEqual([['sibling-transfer']]);
  });

  it('can be dismissed without selecting an adjustment', async () => {
    const wrapper = mount(ContractAdjustmentChoiceModal, {
      props: { show: true },
    });

    await wrapper.find('button.ghost').trigger('click');

    expect(wrapper.emitted('close')).toHaveLength(1);
  });
});

const stubs = { global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } };

describe('ContractAmendmentModal', () => {
  const course = {
    id: 77, student_name: '測試學生', subject_name: '數學',
    sessions_purchased: 8, remaining_sessions: 5,
  };

  it('requires a preview before confirming and shows the independent no-target flow', async () => {
    const wrapper = mount(ContractAmendmentModal, { props: { show: true, course }, ...stubs });
    expect(wrapper.text()).toContain('不需要目標課程');
    expect(wrapper.find('[data-testid="amendment-submit"]').attributes('disabled')).toBeDefined();

    await wrapper.find('#amendment-new-count').setValue(3);
    await wrapper.find('[data-testid="amendment-preview"]').trigger('click');
    expect(wrapper.emitted('preview')).toEqual([[3]]);
  });

  it('defaults new session count below the current total and above completed usage', async () => {
    const wrapper = mount(ContractAmendmentModal, {
      props: {
        show: true,
        course: { id: 88, student_name: '沈柏宇', subject_name: '英文', sessions_purchased: 4, remaining_sessions: 2 },
      },
      ...stubs,
    });
    await flushPromises();

    expect(Number(wrapper.find('#amendment-new-count').element.value)).toBe(3);
  });

  it('in-app #472: the revert preview shows the amount coming back instead of saying nothing changes', async () => {
    const preview = { current_session_count: 3, restored_session_count: 8, current_remaining_sessions: 0, restored_remaining_sessions: 5,
      restorable_sessions_count: 1, restorable_schedules_count: 0, unscheduled_remaining_sessions: 0,
      current_charge: 3300, restored_charge: 8800, financial_mutation: 'charge' };
    const wrapper = mount(ContractAmendmentRevertModal, { props: { show: true, course, preview }, ...stubs });
    await flushPromises();
    expect(wrapper.find('[data-testid="revert-charge"]').text()).toContain('合約金額 NT$3,300 → NT$8,800');
    expect(wrapper.text()).not.toContain('帳務資料不會變更');
  });

  it('in-app #472: shows the old and new contract amount when the count change moves it', async () => {
    const preview = {
      original_session_count: 80, new_session_count: 76, original_remaining_sessions: 69, new_remaining_sessions: 65,
      forfeited_sessions: 4, closes_contract: false, affected_future_scheduled: [],
      financial: { invoice_count: 1, payment_count: 0, payment_report_count: 0 },
      original_charge: 88000, new_charge: 83600, financial_mutation: 'charge',
    };
    const wrapper = mount(ContractAmendmentModal, { props: { show: true, course, preview }, ...stubs });
    await flushPromises();
    expect(wrapper.find('[data-testid="amendment-new-charge"]').text()).toBe('合約金額 NT$88,000 → NT$83,600');
    await wrapper.setProps({ preview: { ...preview, financial_mutation: 'none', new_charge: 88000 } });
    expect(wrapper.find('[data-testid="amendment-new-charge"]').exists()).toBe(false);
  });

  it('submits the new count and reason once a matching preview exists, and trims the reason', async () => {
    const preview = { original_session_count: 8, new_session_count: 3, original_remaining_sessions: 5, new_remaining_sessions: 0,
      forfeited_sessions: 0, affected_future_scheduled: [], financial: {}, financial_mutation: 'none' };
    const wrapper = mount(ContractAmendmentModal, { props: { show: true, course, preview }, ...stubs });
    await wrapper.find('#amendment-new-count').setValue(3);
    expect(wrapper.find('[data-testid="amendment-submit"]').attributes('disabled')).toBeDefined();
    await wrapper.find('#amendment-reason').setValue('   ');
    expect(wrapper.find('[data-testid="amendment-submit"]').attributes('disabled')).toBeDefined();
    await wrapper.find('#amendment-reason').setValue(' 學生不再繼續上課 ');
    expect(wrapper.find('[data-testid="amendment-submit"]').attributes('disabled')).toBeUndefined();
    await wrapper.find('form').trigger('submit');
    expect(wrapper.emitted('submit')).toEqual([[{ newSessionCount: 3, reason: '學生不再繼續上課' }]]);
  });

  it('shows the server error inside the dialog', () => {
    const wrapper = mount(ContractAmendmentModal, { props: { show: true, course, errorMessage: '這份合約已調整過' }, ...stubs });
    expect(wrapper.find('[data-testid="amendment-error"]').text()).toBe('這份合約已調整過');
  });

  it('shows forfeiture warning when preview closes the contract', async () => {
    const wrapper = mount(ContractAmendmentModal, {
      props: {
        show: true,
        course,
        preview: {
          original_session_count: 4,
          new_session_count: 2,
          original_remaining_sessions: 2,
          new_remaining_sessions: 0,
          forfeited_sessions: 2,
          closes_contract: true,
          affected_future_scheduled: [],
          financial: { invoice_count: 0, payment_count: 0, payment_report_count: 0 },
          financial_note: '帳務不變',
        },
      },
      ...stubs,
    });

    expect(wrapper.text()).toContain('放棄 2 堂未使用額度');
    expect(wrapper.text()).toContain('合約會提前結束');
  });

});

describe('ContractAmendmentRevertModal', () => {
  const preview = {
    current_session_count: 7, restored_session_count: 8,
    current_remaining_sessions: 0, restored_remaining_sessions: 1,
    restorable_sessions_count: 1, restorable_schedules_count: 0, unscheduled_remaining_sessions: 1,
  };

  it('shows before/after counts and requires a reason before submitting', async () => {
    const wrapper = mount(ContractAmendmentRevertModal, { props: { show: true, course: { id: 1 }, preview }, ...stubs });
    expect(wrapper.text()).toContain('7 堂');
    expect(wrapper.text()).toContain('8 堂');
    expect(wrapper.text()).toContain('尚未排課');
    expect(wrapper.find('[data-testid="revert-submit"]').attributes('disabled')).toBeDefined();

    await wrapper.find('#revert-reason').setValue('主任誤操作');
    await wrapper.find('form').trigger('submit');
    expect(wrapper.emitted('submit')).toEqual([['主任誤操作']]);
  });
});
