// Fixture-only mount for the 提前結束／調整合約總堂數 and 撤銷調整 dialogs (課程查找). `?dialog=revert` opens the revert dialog.
localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'e2e-amendment', token: 'e2e-amendment', user: { id: 9001, role: 'director' } }));
const [{ createApp, h, ref }, , , { initTextSize }, { default: Amendment }, { default: Revert }] = await Promise.all([
  import('vue'), import('../../../src/styles.css'), import('../../../src/ui.css'),
  import('../../../src/composables/useTextSize.js'),
  import('../../../src/components/course-management/ContractAmendmentModal.vue'),
  import('../../../src/components/course-management/ContractAmendmentRevertModal.vue'),
]);
initTextSize();
const course = { id: 10, student_id: 1, student_name: '歐陽子安', subject: 'math', subject_name: '國中理化與生物綜合複習衝刺班', sessions_purchased: 80, remaining_sessions: 69 };
const amendmentPreview = {
  original_session_count: 80, new_session_count: 76, original_remaining_sessions: 69, new_remaining_sessions: 65, completed_sessions: 11,
  affected_future_scheduled_count: 4, affected_future_schedules_count: 1, forfeited_sessions: 4, closes_contract: false,
  affected_future_scheduled: [{ date: '2026-12-08', start_time: '19:00', end_time: '21:00' }, { date: '2026-12-15', start_time: '19:00', end_time: '21:00' }],
  financial: { invoice_count: 1, payment_count: 1, payment_report_count: 0 }, financial_note: '帳單、收款和收據不會改。',
  original_charge: 88000, new_charge: 83600, financial_mutation: 'charge',
};
const revertPreview = {
  current_session_count: 76, restored_session_count: 80, current_remaining_sessions: 65, restored_remaining_sessions: 69,
  restorable_sessions_count: 4, restorable_schedules_count: 1, unscheduled_remaining_sessions: 2,
  current_charge: 83600, restored_charge: 88000, financial_mutation: 'charge',
};
const which = new URLSearchParams(location.search).get('dialog');
createApp({ setup() {
  const show = ref(true);
  const props = { show: show.value, course, errorMessage: '這份合約已有其他調整，請重新整理後再試。', onClose: () => { show.value = false; } };
  return () => h('main', [which === 'revert'
    ? h(Revert, { ...props, show: show.value, preview: revertPreview })
    : h(Amendment, { ...props, show: show.value, preview: amendmentPreview })]);
} }).mount('#app');
document.documentElement.dataset.pilotReady = '1';
