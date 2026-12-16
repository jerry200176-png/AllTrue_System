import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { flushPromises, mount } from '@vue/test-utils';
import { h } from 'vue';
import { describe, expect, it, vi } from 'vitest';
import { defineAsyncControl } from '../defineAsyncPage.js';

// #6195: the parent entry no longer downloads these two staff-only controls.
// App.vue must keep loading them on demand, and each must still render.
const app = readFileSync(resolve(__dirname, '../../App.vue'), 'utf8');
const controls = {
  AmbientMusicPlayer: [() => import('../AmbientMusicPlayer.vue'), {}],
  RoleFeatureMapSection: [() => import('../RoleFeatureMapSection.vue'), { role: 'teacher' }],
};

describe('staff controls loaded on demand by App.vue', () => {
  it.each(Object.keys(controls))('%s is not a static import and renders after its download', async (name) => {
    expect(app).toContain(`const ${name} = defineAsyncControl(() => import('./components/${name}.vue'));`);
    expect(app).not.toMatch(new RegExp(`^import ${name} from`, 'm'));

    const [loader, props] = controls[name];
    let release;
    const held = new Promise((resolve) => { release = resolve; });
    const Control = defineAsyncControl(async () => { await held; return loader(); });
    const wrapper = mount({ render: () => h('div', { 'data-testid': 'host' }, [h(Control, props)]) });
    await flushPromises();
    expect(wrapper.get('[data-testid="host"]').element.children).toHaveLength(0);

    release();
    await vi.waitFor(() => expect(wrapper.get('[data-testid="host"]').element.children.length).toBeGreaterThan(0));
    expect(wrapper.find('[data-testid="page-load-error"]').exists()).toBe(false);
    wrapper.unmount();
  });
});
