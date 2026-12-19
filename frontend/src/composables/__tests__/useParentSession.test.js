import { mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vitest';
import fc from 'fast-check';
import { useParentSession } from '../useParentSession';
import { parentLogin, parentRequestLeave } from '../../api';

const key = 'parent_portal_token';
let view;

function open() {
  let session;
  view = mount({
    setup() {
      session = useParentSession(vi.fn());
      return () => null;
    },
  });
  return session;
}

afterEach(() => {
  view?.unmount();
  localStorage.removeItem(key);
  vi.unstubAllGlobals();
});

it('invalidates all earlier views on replacement even if a value is reused', () => {
  fc.assert(fc.property(fc.array(fc.constantFrom('first', 'second', 'leave'), { minLength: 1, maxLength: 15 }), steps => {
    localStorage.removeItem(key);
    const session = open();
    const pending = [];
    for (const action of steps) {
      const current = session.capture();
      expect(current()).toBe(true);
      pending.push(current);
      if (action === 'leave') session.leave();
      else session.enter(action);
      expect(pending.every(check => !check())).toBe(true);
      expect(session.token.value).toBe(localStorage.getItem(key) || '');
    }
    const last = session.capture();
    const before = session.token.value;
    view.unmount();
    view = null;
    expect(last()).toBe(false);
    expect(session.enter('unexpected')).toBe(false);
    session.leave();
    expect(localStorage.getItem(key) || '').toBe(before);
  }), { numRuns: 48, seed: 498612 });
});

it('recognizes a change away and back before the storage event is delivered', () => {
  localStorage.setItem(key, 'first');
  const session = open();
  const current = session.capture();
  window.dispatchEvent(new StorageEvent('storage', { key: 'other', newValue: 'something' }));
  expect(current()).toBe(true);
  window.dispatchEvent(new StorageEvent('storage', { key, oldValue: 'first', newValue: 'second' }));
  expect(current()).toBe(false);
  expect(session.changedElsewhere.value).toBe(true);
  expect(session.token.value).toBe('');
  expect(localStorage.getItem(key)).toBe('first');
});

it('keeps the current view on a malformed selection result', () => {
  localStorage.setItem(key, 'first');
  const session = open();
  expect(() => session.enter('   ')).toThrow();
  expect(session.token.value).toBe('first');
  expect(localStorage.getItem(key)).toBe('first');
});

it('signs out when the server refuses this login, but not for a sign-in attempt or an earlier login', async () => {
  localStorage.setItem(key, 'first');
  const session = open();
  const current = session.capture();
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ message: 'Unauthorized' }), { status: 401 })));
  await expect(parentLogin({ Name: '甲', Phone: '0900000000' })).rejects.toMatchObject({ status: 401 });
  await expect(parentRequestLeave('earlier', 5)).rejects.toMatchObject({ status: 401 });
  expect(current()).toBe(true);
  await expect(parentRequestLeave('first', 5)).rejects.toMatchObject({ status: 401 });
  expect(current()).toBe(false);
  expect(session.token.value).toBe('');
  expect(session.changedElsewhere.value).toBe(false);
  expect(localStorage.getItem(key)).toBeNull();
});
