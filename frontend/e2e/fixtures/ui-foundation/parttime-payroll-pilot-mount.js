const [{ createApp, h }, styles, ui, { initTextSize }, module] = await Promise.all([
  import('vue'),
  import('../../../src/styles.css'),
  import('../../../src/ui.css'),
  import('../../../src/composables/useTextSize.js'),
  import('../../../src/pages/ParttimePayrollPage.vue'),
]);

void styles;
void ui;
initTextSize();
createApp({
  name: 'ParttimePayrollPilotMount',
  setup() {
    return () => h(module.default, { branchId: 1, userRole: 'director' });
  },
}).mount('#app');

document.documentElement.dataset.pilotPage = 'parttime-payroll';
document.documentElement.dataset.pilotReady = '1';
