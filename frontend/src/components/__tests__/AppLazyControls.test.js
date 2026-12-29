import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { flushPromises, mount } from '@vue/test-utils';
import { h } from 'vue';
import { describe, expect, it, vi } from 'vitest';
import { defineAsyncControl } from '../defineAsyncPage.js';

// #6195, #6801: the parent entry must not download staff-only controls.
// App.vue must keep loading them on demand, and each must still render.
const app = readFileSync(resolve(__dirname, '../../App.vue'), 'utf8');
const controls = {
  AmbientMusicPlayer: [() => import('../AmbientMusicPlayer.vue'), {}],
  BugReportLauncher: [() => import('../BugReportLauncher.vue'), { reporterId: '1', branchId: 1, currentPageKey: 'calendar' }],
  RoleFeatureMapSection: [() => import('../RoleFeatureMapSection.vue'), { role: 'teacher' }],
};

describe('staff controls loaded on demand by App.vue', () => {
  it.each(Object.keys(controls))('%s is not a static import and renders after its download', async (name) => {
    const options = name === 'BugReportLauncher' ? ", { retryLabel: '回報工具', retryChunk: 'BugReportLauncher', onRetry: () => reportAttempt.value++ }" : '';
    expect(app).toContain(`const ${name} = defineAsyncControl(() => import('./components/${name}.vue')${options});`);
    expect(app).not.toMatch(new RegExp(`^import ${name} from`, 'm'));

    const [loader, props] = controls[name];
    let release;
    const held = new Promise((resolve) => { release = resolve; });
    // Resolve the actual module before checking Vue's render. A cold transform
    // can take longer than the DOM polling window on a shared CI worker.
    const loaded = held.then(loader);
    const Control = defineAsyncControl(() => loaded);
    const wrapper = mount({ render: () => h('div', { 'data-testid': 'host' }, [h(Control, props)]) });
    await flushPromises();
    expect(wrapper.get('[data-testid="host"]').element.children).toHaveLength(0);

    release();
    await loaded;
    await flushPromises();
    await vi.waitFor(() => expect(wrapper.get('[data-testid="host"]').element.children.length).toBeGreaterThan(0));
    expect(wrapper.find('[data-testid="page-load-error"]').exists()).toBe(false);
    if (name === 'BugReportLauncher') {
      expect(wrapper.find('button[aria-label="提供意見與建議"]').exists()).toBe(true);
    }
    wrapper.unmount();
  });
});
