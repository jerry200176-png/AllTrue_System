const [{ createApp, h, ref }, , , { initTextSize }, { default: ReceiptModal }] = await Promise.all([
  import('vue'), import('../../../src/styles.css'), import('../../../src/ui.css'),
  import('../../../src/composables/useTextSize.js'), import('../../../src/components/ReceiptModal.vue'),
]);
initTextSize();
localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'pilot-token' }));
createApp({ setup() {
  const show = ref(false);
  return () => h('main', [
    h('button', { onClick: () => { show.value = true; } }, '開啟電子收據'),
    h(ReceiptModal, { show: show.value, reportId: 31, laterLabel: '稍後再開', onClose: () => { show.value = false; } }),
  ]);
} }).mount('#app');
document.documentElement.dataset.pilotReady = '1';
