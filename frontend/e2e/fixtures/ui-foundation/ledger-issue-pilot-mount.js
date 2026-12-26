localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'e2e-ledger', token: 'e2e-ledger', user: { id: 9001, role: 'director' } }));
const [{ createApp, h }, , , { initTextSize }, { default: AccountingLedgerModal }] = await Promise.all([
  import('vue'), import('../../../src/styles.css'), import('../../../src/ui.css'),
  import('../../../src/composables/useTextSize.js'), import('../../../src/components/AccountingLedgerModal.vue'),
]);
initTextSize();
// 學生帳務 with a ready draft: initialAction='issue' opens the 開立這期帳單 question over the ledger.
// `?plain` shows the ledger itself (header, step buttons, 要先處理, 合約) with nothing opened on top.
const plain = new URLSearchParams(location.search).has('plain');
createApp({ render: () => h(AccountingLedgerModal, plain ? { show: true, studentClassId: 11, branchId: 1, canStep: true } : { show: true, studentClassId: 11, branchId: 1, initialAction: 'issue' }) }).mount('#app');
document.documentElement.dataset.pilotReady = '1';
