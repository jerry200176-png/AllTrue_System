import { beforeEach, describe, expect, it, vi } from 'vitest';
import { supabase } from '../../supabase.js';

describe('API compatibility query builder', () => {
  beforeEach(() => {
    localStorage.clear();
    vi.restoreAllMocks();
  });

  it.each(['signInWithPassword', 'chooseAccount', 'signUp'])('does not publish an obsolete %s session', async method => {
    const before = supabase.auth._session;
    const saved = JSON.stringify({ user: { id: 19, role: 'teacher' }, access_token: 'offline-new' });
    const notify = vi.spyOn(supabase.auth, '_notify');
    const request = vi.spyOn(globalThis, 'fetch').mockImplementation(async () => {
      localStorage.setItem('alltrue_session', saved);
      return Response.json({ data: { session: { user: { id: 17 }, access_token: 'offline-late' } } });
    });
    try {
      const result = await supabase.auth[method]({ account: 'fixture', choiceId: 1 });
      expect(request).toHaveBeenCalledTimes(1);
      expect(result.error?.message).toContain('登入狀態已變更');
      expect(result.data).toBeNull();
      expect(localStorage.getItem('alltrue_session')).toBe(saved);
      expect(supabase.auth._session).toBe(before);
      expect(notify).not.toHaveBeenCalled();
    } finally {
      supabase.auth._session = before;
    }
  });

  it('a pending account choice cannot replace the login from a different tab', async () => {
    const saved = JSON.stringify({ user: { id: 33 }, access_token: 'offline-other-tab' });
    localStorage.setItem('alltrue_session', saved);
    const request = vi.spyOn(globalThis, 'fetch').mockResolvedValue(Response.json({ data: {} }));
    const result = await supabase.auth.chooseAccount({ choiceId: 1 });
    expect(request).not.toHaveBeenCalled();
    expect(result.error?.message).toContain('登入狀態已變更');
    expect(localStorage.getItem('alltrue_session')).toBe(saved);
  });

  it('completes an unchanged login and notifies the page exactly once', async () => {
    const session = { user: { id: 17 }, access_token: 'offline-valid' };
    const before = supabase.auth._session;
    const notify = vi.spyOn(supabase.auth, '_notify');
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(Response.json({ data: { session } }));
    try {
      const result = await supabase.auth.signInWithPassword({ account: 'fixture' });
      expect(result.data.session).toEqual(session);
      expect(JSON.parse(localStorage.getItem('alltrue_session'))).toEqual(session);
      expect(notify).toHaveBeenCalledTimes(1);
      expect(notify).toHaveBeenCalledWith('SIGNED_IN', session);
    } finally {
      supabase.auth._session = before;
    }
  });

  it('keeps POST semantics for insert().select().single()', async () => {
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify({
      id: 5984,
      status: 'rescheduled',
    }), { status: 201, headers: { 'Content-Type': 'application/json' } }));

    const { data, error } = await supabase
      .from('schedules')
      .insert([{ status: 'rescheduled' }])
      .select('id')
      .single();

    expect(error).toBeNull();
    expect(data.id).toBe(5984);
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(fetchMock.mock.calls[0][1].method).toBe('POST');
  });

  it('supports select().maybeSingle() for idempotent schedule lookup', async () => {
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify({
      data: [{ id: 5984 }],
    }), { status: 200, headers: { 'Content-Type': 'application/json' } }));

    const { data, error } = await supabase
      .from('schedules')
      .select('id')
      .eq('status', 'rescheduled')
      .maybeSingle();

    expect(error).toBeNull();
    expect(data).toEqual({ id: 5984 });
    expect(fetchMock.mock.calls[0][1].method).toBe('GET');
  });

  it.each([401, 419])('does not clear a new login for a late %s from a calendar write', async status => {
    const session = { user: { id: 17 }, access_token: 'offline-first' };
    const next = JSON.stringify({ user: { id: 42 }, access_token: 'offline-next' });
    localStorage.setItem('alltrue_session', JSON.stringify(session));
    const notify = vi.spyOn(supabase.auth, '_notify');
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async () => {
      localStorage.setItem('alltrue_session', next);
      return new Response('{}', { status });
    });
    const { error } = await supabase.from('schedules').delete().eq('id', 42);
    expect(error?.message).toBeTruthy();
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(notify).not.toHaveBeenCalled();
    expect(localStorage.getItem('alltrue_session')).toBe(next);
  });

  it.each([401, 419])('does not log out the replacement role after an old %s with the same token', async status => {
    const session = { user: { id: 17, role: 'director' }, access_token: 'offline-same' };
    const next = JSON.stringify({ ...session, user: { id: 17, role: 'teacher' } });
    localStorage.setItem('alltrue_session', JSON.stringify(session));
    const notify = vi.spyOn(supabase.auth, '_notify');
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () => {
      localStorage.setItem('alltrue_session', next);
      return new Response('{}', { status });
    });
    const { error } = await supabase.from('schedules').select('id');
    expect(error?.message).toBeTruthy();
    expect(notify).not.toHaveBeenCalled();
    expect(localStorage.getItem('alltrue_session')).toBe(next);
  });

  it.each([401, 419])('still signs out the current session on %s', async status => {
    const session = { user: { id: 17 }, access_token: 'offline-current' };
    localStorage.setItem('alltrue_session', JSON.stringify(session));
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response('{}', { status }));
    const notify = vi.spyOn(supabase.auth, '_notify');
    const { error } = await supabase.from('schedules').select('id');
    expect(error?.message).toBeTruthy();
    expect(notify).toHaveBeenCalledWith('SIGNED_OUT', null);
    expect(localStorage.getItem('alltrue_session')).toBeNull();
  });
});
