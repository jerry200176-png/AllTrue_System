const [{ createApp, h, ref }, styles, ui, { initTextSize }, module] = await Promise.all([
  import('vue'),
  import('../../../src/styles.css'),
  import('../../../src/ui.css'),
  import('../../../src/composables/useTextSize.js'),
  import('../../../src/pages/ParttimePayrollPage.vue'),
]);

void styles;
void ui;
initTextSize();
const branchId = ref(1);
window.__setParttimePayrollBranch = value => { branchId.value = value; };
createApp({
  name: 'ParttimePayrollPilotMount',
  setup() {
    return () => h(module.default, { branchId: branchId.value, userRole: 'director' });
  },
}).mount('#app');

document.documentElement.dataset.pilotPage = 'parttime-payroll';
document.documentElement.dataset.pilotReady = '1';
