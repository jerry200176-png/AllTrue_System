// Mount a component whose overlay renders in a portal (Reka Dialog / Sheet): find/get/text/html/exists read the whole document,
// every other wrapper method (setProps, emitted, unmount, vm) stays on the mounted component.
import { DOMWrapper, mount } from '@vue/test-utils';
import { afterEach } from 'vitest';

const mounted = [];
afterEach(() => {
  mounted.splice(0).forEach((w) => { try { w.unmount(); } catch { /* already unmounted */ } });
  document.body.innerHTML = '';
});

export function portalMount(component, options = {}) {
  const wrapper = mount(component, { attachTo: document.body, ...options });
  mounted.push(wrapper);
  const body = () => new DOMWrapper(document.body);
  return new Proxy(wrapper, {
    get(target, prop) {
      if (['find', 'findAll', 'get', 'text', 'html', 'exists'].includes(prop)) {
        return (...args) => body()[prop](...args);
      }
      const value = Reflect.get(target, prop, target);
      return typeof value === 'function' ? value.bind(target) : value;
    },
  });
}
