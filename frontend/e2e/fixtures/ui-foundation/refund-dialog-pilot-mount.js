localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'e2e-refund', token: 'e2e-refund', user: { id: 9001, role: 'director' } }));
const [{ createApp, h, ref }, , , { initTextSize }, { default: RefundDialog }] = await Promise.all([
  import('vue'), import('../../../src/styles.css'), import('../../../src/ui.css'),
  import('../../../src/composables/useTextSize.js'), import('../../../src/components/tuition/RefundDialog.vue'),
]);
initTextSize();
createApp({ setup() {
  const open = ref(true);
  return () => h('main', [
    h('button', { onClick: () => { open.value = true; } }, '退費'),
    h(RefundDialog, { open: open.value, courseId: 9, onClose: () => { open.value = false; }, onDone: () => { open.value = false; } }),
  ]);
} }).mount('#app');
document.documentElement.dataset.pilotReady = '1';
