import { describe, expect, it } from 'vitest';
import {
  ACTING_AS_HEADER,
  actingAsHeaders,
  canSwitchStaffMode,
  installActingAsFetchBridge,
  normalizeActingAs,
  readStoredActingAs,
  writeStoredActingAs,
} from '../../lib/staffActingContext.js';
describe('staffActingContext', () => {
  it('normalizes only director/teacher', () => {
    expect(normalizeActingAs('Director')).toBe('director');
    expect(normalizeActingAs('teacher')).toBe('teacher');
    expect(normalizeActingAs('super_admin')).toBe(null);
    expect(normalizeActingAs('')).toBe(null);
  });
  it('persists acting_as and builds context header only when set', () => {
    const store = new Map();
    const storage = {
      getItem: (k) => (store.has(k) ? store.get(k) : null),
      setItem: (k, v) => { store.set(k, String(v)); },
      removeItem: (k) => { store.delete(k); },
    };
    expect(actingAsHeaders(null)).toEqual({});
    writeStoredActingAs('teacher', storage);
    expect(readStoredActingAs(storage)).toBe('teacher');
    expect(actingAsHeaders(readStoredActingAs(storage))).toEqual({
      [ACTING_AS_HEADER]: 'teacher',
    });
    writeStoredActingAs(null, storage);
    expect(readStoredActingAs(storage)).toBe(null);
  });
  it('mode switch only when both capabilities are present', () => {
    expect(canSwitchStaffMode(['director', 'teacher'])).toBe(true);
    expect(canSwitchStaffMode(['director'])).toBe(false);
    expect(canSwitchStaffMode([])).toBe(false);
    expect(canSwitchStaffMode(null)).toBe(false);
  });
  it('adds the selected context to direct same-origin API calls only', () => {
    const store = new Map([
      ['alltrue_session', JSON.stringify({ access_token: 'synthetic' })],
      ['alltrue_acting_as', 'teacher'],
    ]);
    const storage = {
      getItem: (key) => (store.has(key) ? store.get(key) : null),
    };
    const calls = [];
    const target = {
      Headers,
      location: { origin: 'https://app.test', href: 'https://app.test/' },
      localStorage: storage,
      fetch: (...args) => {
        calls.push(args);
        return args;
      },
    };
    installActingAsFetchBridge(target);
    target.fetch('/api/v1/students', { headers: { Accept: 'application/json' } });
    expect(calls[0][1].headers.get(ACTING_AS_HEADER)).toBe('teacher');
    target.fetch('https://cdn.example.test/widget.js', { headers: {} });
    expect(calls[1][1].headers[ACTING_AS_HEADER]).toBeUndefined();
  });
  it('clears a stale acting context and retries once without the header on acting_context_denied', async () => {
    const store = new Map([
      ['alltrue_session', JSON.stringify({ access_token: 'synthetic' })],
      ['alltrue_acting_as', 'teacher'],
    ]);
    const storage = {
      getItem: (key) => (store.has(key) ? store.get(key) : null),
      removeItem: (key) => store.delete(key),
    };
    const seen = [];
    const target = {
      Headers,
      location: { origin: 'https://app.test', href: 'https://app.test/' },
      localStorage: storage,
      fetch: async (_input, init) => {
        seen.push(new Headers(init.headers).get(ACTING_AS_HEADER));
        return seen.length === 1
          ? new Response(JSON.stringify({ message: 'Forbidden', code: 'acting_context_denied' }), { status: 403 })
          : new Response('{}', { status: 200 });
      },
    };
    installActingAsFetchBridge(target);
    const resp = await target.fetch('/api/v1/me', {});
    expect(resp.status).toBe(200);
    expect(seen).toEqual(['teacher', null]);
    expect(store.has('alltrue_acting_as')).toBe(false);
  });
  it('does not replay a Request-object input on acting_context_denied (body may be consumed)', async () => {
    const store = new Map([
      ['alltrue_session', JSON.stringify({ access_token: 'synthetic' })],
      ['alltrue_acting_as', 'teacher'],
    ]);
    const storage = {
      getItem: (key) => (store.has(key) ? store.get(key) : null),
      removeItem: (key) => store.delete(key),
    };
    let calls = 0;
    const target = {
      Headers,
      location: { origin: 'https://app.test', href: 'https://app.test/' },
      localStorage: storage,
      fetch: async () => {
        calls += 1;
        return new Response(JSON.stringify({ message: 'Forbidden', code: 'acting_context_denied' }), { status: 403 });
      },
    };
    installActingAsFetchBridge(target);
    const req = new Request('https://app.test/api/v1/students', { method: 'POST', body: '{}' });
    const resp = await target.fetch(req);
    expect(resp.status).toBe(403);
    expect(calls).toBe(1);
    expect(store.has('alltrue_acting_as')).toBe(false);
  });
});

describe('delayed acting context refusals', () => {
  it.each(['unchanged GET', 'unchanged PUT', 'role', 'other tab', 'account', 'refresh', 'explicit role'])(
    'only recovers an unchanged read (%s)', async (kind) => {
      const store = new Map([['alltrue_session', JSON.stringify({ user: { id: 1 }, access_token: 'fixture' })],
        ['alltrue_acting_as', 'director']]);
      const tab = new Map([['alltrue_acting_as', 'director']]);
      const storage = m => ({ getItem: key => m.get(key), removeItem: key => m.delete(key) });
      let calls = 0;
      const target = {
        Headers, location: { origin: 'https://app.test', href: 'https://app.test/' },
        localStorage: storage(store), sessionStorage: storage(tab),
        fetch: async () => {
          if (++calls > 1) return new Response('{}');
          if (kind === 'role') tab.set('alltrue_acting_as', 'teacher');
          if (kind === 'other tab') store.set('alltrue_acting_as', 'teacher');
          if (kind === 'account' || kind === 'refresh') {
            store.set('alltrue_session', JSON.stringify({ user: { id: kind === 'refresh' ? 1 : 2 }, access_token: 'next' }));
          }
          return new Response('{"code":"acting_context_denied"}', { status: 403 });
        },
      };
      installActingAsFetchBridge(target);
      const res = await target.fetch('/api/v1/students', {
        method: kind === 'unchanged PUT' ? 'PUT' : 'GET',
        headers: kind === 'explicit role' ? { [ACTING_AS_HEADER]: 'teacher' } : {},
      });
      const retry = kind === 'unchanged GET';
      const revoked = retry || kind === 'unchanged PUT';
      expect(res.status).toBe(retry ? 200 : 403);
      expect(calls).toBe(retry ? 2 : 1);
      expect(tab.get('alltrue_acting_as')).toBe(revoked ? undefined : kind === 'role' ? 'teacher' : 'director');
      expect(store.get('alltrue_acting_as')).toBe(revoked ? undefined : kind === 'other tab' ? 'teacher' : 'director');
    });
});

describe('bridge with per-tab sessionStorage', () => {
  const mk = (local) => ({
    getItem: (k) => (k in local ? local[k] : null),
    removeItem: (k) => { delete local[k]; },
    setItem: (k, v) => { local[k] = String(v); },
  });
  it('prefers sessionStorage over localStorage', () => {
    const local = { alltrue_session: '{"a":1}', alltrue_acting_as: 'director' };
    const tab = { alltrue_acting_as: 'teacher' };
    const calls = [];
    const target = {
      Headers, location: { origin: 'https://app.test', href: 'https://app.test/' },
      localStorage: mk(local), sessionStorage: mk(tab),
      fetch: (...a) => { calls.push(a); return a; },
    };
    installActingAsFetchBridge(target);
    target.fetch('/api/v1/students', {});
    expect(calls[0][1].headers.get(ACTING_AS_HEADER)).toBe('teacher');
  });
  it('403 acting_context_denied retry clears both storages', async () => {
    const local = { alltrue_session: '{"a":1}', alltrue_acting_as: 'teacher' };
    const tab = { alltrue_acting_as: 'teacher' };
    let n = 0;
    const target = {
      Headers, location: { origin: 'https://app.test', href: 'https://app.test/' },
      localStorage: mk(local), sessionStorage: mk(tab),
      fetch: async () => (++n === 1
        ? new Response('{"code":"acting_context_denied"}', { status: 403 })
        : new Response('{}', { status: 200 })),
    };
    installActingAsFetchBridge(target);
    expect((await target.fetch('/api/v1/me', {})).status).toBe(200);
    expect(local.alltrue_acting_as).toBeUndefined();
    expect(tab.alltrue_acting_as).toBeUndefined();
  });
});
