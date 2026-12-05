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
    const params = new URLSearchParams(location.search);
    const branchId = ref(1);
    const mountKey = ref(0);
    if (params.get('mode') === 'switch-branch') {
      window.__setBindingCampus = (id) => { branchId.value = id; };
      window.__remountBindingDirectory = () => { mountKey.value += 1; };
    }
    return () => h(PageComponent, {
      key: mountKey.value,
      branchId: branchId.value,
      userRole: params.get('role') || 'director',
    });
  },
}).mount('#app');

document.documentElement.dataset.pilotPage = 'binding-management';
document.documentElement.dataset.pilotReady = '1';

