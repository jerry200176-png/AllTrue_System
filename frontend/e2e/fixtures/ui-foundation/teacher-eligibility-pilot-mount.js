import { createApp, h } from 'vue';
import { initTextSize } from '../../../src/composables/useTextSize.js';
import '../../../src/styles.css';
import '../../../src/ui.css';
import PageComponent from '../../../src/pages/TeacherEligibilityPage.vue';
import ToastStack from '../../../src/components/app-overlay/ToastStack.vue';

// Static imports let navigation wait for the fixture, while the report can still be loading.
initTextSize();

createApp({
  name: 'TeacherEligibilityPilotMount',
  setup() {
    return () => h('main', [h(PageComponent, { branchId: 1, userRole: new URLSearchParams(location.search).get('role') === 'super_admin' ? 'super_admin' : 'director' }), h(ToastStack)]);
  },
}).mount('#app');

document.documentElement.dataset.pilotPage = 'teacher-eligibility';
document.documentElement.dataset.pilotReady = '1';
