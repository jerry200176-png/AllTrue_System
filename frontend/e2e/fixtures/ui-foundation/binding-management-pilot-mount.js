import { initTextSize } from '../../../src/composables/useTextSize.js';

initTextSize();

const [{ createApp, h, ref }, styles, ui, module] = await Promise.all([
  import('vue'),
  import('../../../src/styles.css'),
  import('../../../src/ui.css'),
  import('../../../src/pages/BindingManagementPage.vue'),
]);

void styles;
void ui;
const PageComponent = module.default;
createApp({
  name: 'BindingManagementPilotMount',
  setup() {
    const branchId = ref(1);
    if (new URLSearchParams(location.search).get('mode') === 'switch-branch') {
      window.__setBindingCampus = (id) => { branchId.value = id; };
    }
    return () => h(PageComponent, { branchId: branchId.value, userRole: 'director' });
  },
}).mount('#app');

document.documentElement.dataset.pilotPage = 'binding-management';
document.documentElement.dataset.pilotReady = '1';

