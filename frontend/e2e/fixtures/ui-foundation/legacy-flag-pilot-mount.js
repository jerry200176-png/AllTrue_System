localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'e2e-legacy', token: 'e2e-legacy', user: { id: 9001, role: 'director' } }));
const [{ createApp, h }, , , { initTextSize }, { default: LegacyPaidFlagActions }] = await Promise.all([
  import('vue'), import('../../../src/styles.css'), import('../../../src/ui.css'),
  import('../../../src/composables/useTextSize.js'), import('../../../src/components/tuition/LegacyPaidFlagActions.vue'),
]);
initTextSize();
createApp({ render: () => h('main', [h(LegacyPaidFlagActions, { courseId: 9, sharedPackage: true })]) }).mount('#app');
document.documentElement.dataset.pilotReady = '1';
