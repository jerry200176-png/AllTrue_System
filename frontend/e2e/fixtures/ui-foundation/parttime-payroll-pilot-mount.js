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
const branchNames = { 1: '內湖分校', 2: '大安分校' };
const mountKey = ref(0);
const userRole = new URLSearchParams(location.search).get('role') === 'super_admin' ? 'super_admin' : 'director';
window.__setParttimePayrollBranch = value => { branchId.value = value; };
window.__remountParttimePayroll = () => { mountKey.value += 1; };
createApp({
  name: 'ParttimePayrollPilotMount',
  setup() {
    return () => h(module.default, {
      key: mountKey.value,
      branchId: branchId.value,
      branchName: branchNames[branchId.value],
      userRole,
    });
  },
}).mount('#app');

document.documentElement.dataset.pilotPage = 'parttime-payroll';
document.documentElement.dataset.pilotReady = '1';
