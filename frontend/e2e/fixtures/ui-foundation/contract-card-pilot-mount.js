localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'e2e-contract', token: 'e2e-contract', user: { id: 9001, role: 'director' } }));
const [{ createApp, h }, , , { initTextSize }, { default: ContractCard }] = await Promise.all([
  import('vue'), import('../../../src/styles.css'), import('../../../src/ui.css'),
  import('../../../src/composables/useTextSize.js'), import('../../../src/components/tuition/ContractCard.vue'),
]);
initTextSize();
const course = { id: 9, subject: '國中數學', start_date: '2026-11-02', end_date: '2026-12-28', schedule_mode: 'date', paid: false };
createApp({ render: () => h('main', { style: 'max-width:420px;padding:0 16px' }, [
  h(ContractCard, { course, expanded: true, canViewDocs: true, outstanding: 3200, pendingReport: { report_id: 77, amount: 3200, date: '2026-12-10' }, amounts: { due: 6400, received: 3200, owed: 3200 } }),
]) }).mount('#app');
document.documentElement.dataset.pilotReady = '1';
