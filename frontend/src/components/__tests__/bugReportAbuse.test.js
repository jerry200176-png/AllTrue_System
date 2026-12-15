// 意見與建議 anti-abuse: the 429 reads as one Chinese line in the form, and report text is never rendered as HTML.
import { describe, it, expect, vi, afterEach } from 'vitest';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { installActingAsFetchBridge } from '../../lib/staffActingContext.js';
import { submitBugReport, addBugComment, fetchOpenReportsOnPage, BUG_RATE_LIMIT_MESSAGE } from '../../lib/bugReportsApi.js';

afterEach(() => vi.unstubAllGlobals());

const tooMany = (body) => ({ ok: false, status: 429, json: async () => body });

describe('429 message', () => {
  it('submitBugReport rejects with the Chinese line even when the server sent the framework English one', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => tooMany({ message: 'Too Many Attempts.' })));
    await expect(submitBugReport({ branch_id: 1, title: 't', description: 'd' })).rejects.toThrow(BUG_RATE_LIMIT_MESSAGE);
  });
  it('comments and a body-less 429 get the same line', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 429, json: async () => { throw new Error('no body'); } })));
    await expect(addBugComment(1, 'x')).rejects.toThrow('回報有點多，請稍後再送；急事請直接找主任。');
  });
  it('other errors keep their own message', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 403, json: async () => ({ message: 'Forbidden' }) })));
    await expect(submitBugReport({ branch_id: 1, title: 't', description: 'd' })).rejects.toThrow('Forbidden');
  });
});

describe('active reporter at the request boundary', () => {
  it.each(['other', 'missing', 'malformed'])('does not issue a request when the stored reporter is %s', async state => {
    const send = vi.fn(async () => ({ ok: true, json: async () => ({ id: 1, data: [] }) }));
    vi.stubGlobal('fetch', send);
    const saved = state === 'other' ? JSON.stringify({ user: { id: 2 } }) : state === 'missing' ? null : '{';
    vi.stubGlobal('localStorage', { getItem: () => saved });
    await expect(submitBugReport({ title: 'example' }, '1')).rejects.toMatchObject({ code: 'report_session_changed' });
    await expect(fetchOpenReportsOnPage(9, 'attendance', '1')).rejects.toMatchObject({ code: 'report_session_changed' });
    expect(send).not.toHaveBeenCalled();
  });

  it('reads the account once per request and keeps the local identity out of the payload', async () => {
    const send = vi.fn(async () => ({ ok: true, json: async () => ({ id: 1, data: [] }) }));
    vi.stubGlobal('fetch', send);
    const getItem = vi.fn(() => JSON.stringify({ user: { id: 91 } }));
    vi.stubGlobal('localStorage', { getItem });
    await submitBugReport({ title: 'example' }, '91');
    await fetchOpenReportsOnPage(9, 'attendance', '91');
    expect(getItem).toHaveBeenCalledTimes(2);
    expect(JSON.parse(send.mock.calls[0][1].body)).toEqual({ title: 'example' });
    expect(send.mock.calls[1][0]).toBe('/api/v1/bugs/open-on-page?branch_id=9&page_key=attendance');
  });
});

describe('feedback with the application’s acting context enabled', () => {
  afterEach(() => {
    localStorage.clear();
    sessionStorage.clear();
  });

  it.each(['POST', 'GET'])('does not replay a %s or clear someone else’s role after a delayed role denial', async method => {
    const select = id => {
      if (id) localStorage.setItem('alltrue_session', JSON.stringify({ user: { id, campuses: [9] } }));
      else localStorage.removeItem('alltrue_session');
    };
    const denied = () => Response.json({ code: 'acting_context_denied' }, { status: 403 });
    select(1);
    sessionStorage.setItem('alltrue_acting_as', 'director');
    let finish;
    const send = vi.fn(async () => denied());
    send.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
    const target = { fetch: send, location: window.location, localStorage, sessionStorage };
    installActingAsFetchBridge(target);
    vi.stubGlobal('fetch', target.fetch);

    const operation = method === 'POST'
      ? submitBugReport({ branch_id: 9, files: [new File(['fixture'], 'test.png', { type: 'image/png' })] }, '1')
      : fetchOpenReportsOnPage(9, 'students', '1');
    const init = send.mock.calls[0][1];
    expect(init.headers.get('X-Acting-As')).toBe('director');
    if (method === 'POST') expect(init.body.has('attachments[]')).toBe(true);
    select(null);
    select(2);
    if (method === 'POST') select(1);
    sessionStorage.setItem('alltrue_acting_as', 'teacher');
    localStorage.setItem('alltrue_acting_as', 'teacher');
    finish(denied());
    await expect(operation).rejects.toMatchObject({ code: 'acting_context_denied' });
    expect(send).toHaveBeenCalledTimes(1);
    expect(sessionStorage.getItem('alltrue_acting_as')).toBe('teacher');
    expect(localStorage.getItem('alltrue_acting_as')).toBe('teacher');
  });
});

describe('uncertain submission acknowledgements', () => {
  const draft = { branch_id: 1, title: 't', description: 'd' };
  it.each([408, 500, 502, 503, 504])('does not interpret HTTP %i as proof that nothing was stored', async status => {
    const send = vi.fn(async () => ({ ok: false, status, json: async () => ({ message: 'interrupted' }) }));
    vi.stubGlobal('fetch', send);
    await expect(submitBugReport(draft)).rejects.toMatchObject({ code: 'report_unconfirmed' });
    expect(send).toHaveBeenCalledTimes(1);
  });

  it('distinguishes a dropped connection or truncated receipt from a rejected form', async () => {
    const send = vi.fn().mockRejectedValueOnce(new TypeError('offline'))
      .mockResolvedValueOnce({ ok: true, status: 201, json: async () => { throw new SyntaxError(); } })
      .mockResolvedValueOnce({ ok: false, status: 422, json: async () => ({ errors: { title: ['請填標題'] } }) })
      .mockResolvedValueOnce({ ok: false, status: 403, json: async () => ({ code: 'campus_not_authorized', allowed_campus_ids: [2] }) });
    vi.stubGlobal('fetch', send);
    await expect(submitBugReport(draft)).rejects.toMatchObject({ code: 'report_unconfirmed' });
    await expect(submitBugReport(draft)).rejects.toMatchObject({ code: 'report_unconfirmed' });
    await expect(submitBugReport(draft)).rejects.toThrow('請填標題');
    await expect(submitBugReport(draft)).rejects.toMatchObject({ code: 'campus_not_authorized', allowed_campus_ids: [2] });
    expect(send).toHaveBeenCalledTimes(4);
  });

  it('releases a stalled upload and a stalled confirmation lookup without another write', async () => {
    vi.useFakeTimers();
    try {
      const send = vi.fn((_, options) => new Promise((resolve, reject) => {
        options.signal?.addEventListener('abort', () => reject(new DOMException('expired', 'AbortError')));
      }));
      vi.stubGlobal('fetch', send);
      const write = submitBugReport(draft);
      const lookup = fetchOpenReportsOnPage(1, 'attendance');
      const settled = Promise.allSettled([write, lookup]);
      await vi.advanceTimersByTimeAsync(120_000);
      expect(send.mock.calls.map(c => c[1].signal?.aborted)).toEqual([true, true]);
      const [a,b] = await settled;
      expect(a.reason.code).toBe('report_unconfirmed');
      expect(b.status).toBe('rejected');
      expect(send).toHaveBeenCalledTimes(2);
    } finally { vi.useRealTimers(); }
  });

  it('does not turn missing or malformed lookup data into an empty list', async () => {
    const send = vi.fn().mockResolvedValueOnce({ ok: true, json: async () => ({}) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ data: [{ id: null }] }) });
    vi.stubGlobal('fetch', send);
    await expect(fetchOpenReportsOnPage(1, 'attendance')).rejects.toThrow();
    await expect(fetchOpenReportsOnPage(1, 'attendance')).rejects.toThrow();
  });

  it('does not wait indefinitely for optional release diagnostics', async () => {
    vi.useFakeTimers();
    try {
      const get = vi.fn((_, options) => new Promise((resolve, reject) => {
        options.signal?.addEventListener('abort', () => reject(new DOMException('expired', 'AbortError')));
      }));
      vi.stubGlobal('fetch', get);
      const { getBuildSha } = await import('../../lib/recentApiFailures.js');
      const sha = getBuildSha();
      await vi.advanceTimersByTimeAsync(3000);
      expect(get.mock.calls[0][1].signal?.aborted).toBe(true);
      await expect(sha).resolves.toBeNull();
    } finally { vi.useRealTimers(); }
  });
});

describe('report text is never HTML', () => {
  const walk = (dir) => readdirSync(dir).flatMap((f) => {
    const p = join(dir, f);
    return statSync(p).isDirectory() ? (f === '__tests__' || f === 'node_modules' ? [] : walk(p)) : [p];
  });
  const bugFiles = walk(join(process.cwd(), 'src')).filter((p) => /\.vue$/.test(p) && /bug|triage|notificationscenter/i.test(p));

  it('finds the staff list, detail and launcher files', () => {
    expect(bugFiles.some((p) => /BugReportsPage\.vue$/.test(p))).toBe(true);
    expect(bugFiles.some((p) => /BugReportLauncher\.vue$/.test(p))).toBe(true);
  });
  it.each(bugFiles.map((p) => [p.replace(/^.*\/src\//, 'src/'), p]))('%s has no v-html or innerHTML', (_name, path) => {
    const src = readFileSync(path, 'utf8');
    expect(src).not.toMatch(/v-html|\.innerHTML|insertAdjacentHTML/);
  });
});
