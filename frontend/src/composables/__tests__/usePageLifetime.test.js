import { expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { h, ref } from 'vue';
import fc from 'fast-check';
import { providePageScope, usePageLifetime } from '../usePageLifetime';

// F1/F15: once a page loses ownership, coming back never revives its old work.
it('only dispatches steps belonging to the original uninterrupted visit', async () => {
  const step = fc.constantFrom('refresh', 'switch-back', 'other-account', 'other-role', 'sign-out', 'close');
  await fc.assert(fc.asyncProperty(fc.array(step, { minLength: 1, maxLength: 15 }), async steps => {
    const revision = ref(0);
    const sent = [];
    const store = (id = 17, role = 'director') => localStorage.setItem('alltrue_session',
      JSON.stringify({ user: { id, role }, access_token: 'synthetic-' + sent.length }));
    store();
    let run;
    const page = { setup() {
      run = usePageLifetime().guardFetch(async i => { sent.push(i); });
      return () => null;
    } };
    const root = mount({ setup() {
      providePageScope(revision);
      return () => h(page);
    } });
    let closed = false;
    try {
      await run(0);
      const expected = [0];
      for (const [i, action] of steps.entries()) {
        if (action === 'close' && !closed) { root.unmount(); closed = true; }
        if (action === 'switch-back') revision.value += 2; // A → B → A without a render in between.
        if (action === 'other-account') store(42);
        if (action === 'other-role') store(17, 'teacher');
        if (action === 'sign-out') localStorage.removeItem('alltrue_session');
        if (action === 'refresh') store('17');
        const valid = steps.slice(0, i + 1).every(event => event === 'refresh');
        if (valid) { expected.push(i + 1); await run(i + 1); }
        else await expect(run(i + 1)).rejects.toMatchObject({ name: 'AbortError' });
        store();
      }
      expect(sent).toEqual(expected);
    } finally {
      if (!closed) root.unmount();
      localStorage.removeItem('alltrue_session');
    }
  }), { seed: 20261215, numRuns: 100 });
});
