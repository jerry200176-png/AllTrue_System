localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'e2e-alloc', token: 'e2e-alloc', user: { id: 9001, role: 'director' } }));
const [{ createApp, h }, , , { initTextSize }, { default: PaymentAllocation }] = await Promise.all([
  import('vue'), import('../../../src/styles.css'), import('../../../src/ui.css'),
  import('../../../src/composables/useTextSize.js'), import('../../../src/components/tuition/PaymentAllocation.vue'),
]);
initTextSize();
const contracts = [
  { id: 2, subject: '國中數學', start_date: '2026-09-01', end_date: '2026-12-31', owed: 12345678, invoice_id: 11 },
  { id: 3, subject: '高一英文閱讀', start_date: '2026-10-01', end_date: '2026-10-31', owed: 4800, invoice_id: 12 },
  { id: 4, subject: '國小作文', start_date: '2026-10-01', end_date: '2026-12-31', owed: 0, invoice_id: null },
];
createApp({ render: () => h('main', [h(PaymentAllocation, { studentName: '歐陽子安', contracts })]) }).mount('#app');
document.documentElement.dataset.pilotReady = '1';
