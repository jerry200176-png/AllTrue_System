import { beforeEach, describe, expect, it, vi } from 'vitest';
import { supabase } from '../../supabase.js';

describe('API compatibility query builder', () => {
  beforeEach(() => {
    localStorage.clear();
    vi.restoreAllMocks();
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
