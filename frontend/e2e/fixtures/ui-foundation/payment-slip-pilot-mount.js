const [{ createApp, h, ref }, , , { initTextSize }, { default: PaymentSlipModal }] = await Promise.all([
  import('vue'), import('../../../src/styles.css'), import('../../../src/ui.css'),
  import('../../../src/composables/useTextSize.js'), import('../../../src/components/PaymentSlipModal.vue'),
]);
initTextSize();
createApp({ setup() {
  const show = ref(false);
  return () => h('main', [
    h('button', { onClick: () => { show.value = true; } }, '預覽繳費通知'),
    h(PaymentSlipModal, { show: show.value, studentClassId: 9, onClose: () => { show.value = false; } }),
  ]);
} }).mount('#app');
document.documentElement.dataset.pilotReady = '1';
