localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'e2e-entry', token: 'e2e-entry', user: { id: 9001, role: 'director' } }));
const [{ createApp, h, ref }, , , { initTextSize }, { default: PaymentEntryModal }] = await Promise.all([
  import('vue'), import('../../../src/styles.css'), import('../../../src/ui.css'),
  import('../../../src/composables/useTextSize.js'), import('../../../src/components/PaymentEntryModal.vue'),
]);
initTextSize();
const placement = new URLSearchParams(location.search).get('placement') === 'right' ? 'right' : 'center';
const row = {
  id: 5, student_name: '司徒雅婷', subject: '國中數學進階衝刺班', charge: 12345678, billing_period: '2026-12',
  billing_period_start: '2026-11-29', billing_period_end: '2026-12-27',
  payable_status: 'invoiced', payable_amount: 12345678, payable_outstanding: 9876543, payable_invoice_id: 77,
};
createApp({ setup() {
  const open = ref(false);
  setTimeout(() => { open.value = true; }, 0); // the form fills its defaults when it opens
  return () => h('main', [
    h('button', { onClick: () => { open.value = true; } }, '登記收款'),
    h(PaymentEntryModal, { show: open.value, row, placement, nextOffer: placement === 'right', onClose: () => { open.value = false; } }),
  ]);
} }).mount('#app');
document.documentElement.dataset.pilotReady = '1';
