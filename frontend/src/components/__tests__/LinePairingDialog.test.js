import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { readFileSync } from 'node:fs';
import { invalidateRequestScope } from '../../lib/requestScope.js';

// Only the network, the session and the QR drawing are faked; the real authedFetch builds the request.
const net = vi.fn();
vi.mock('../../lib/loadingBar', () => ({ trackedFetch: (...a) => net(...a) }));
const session = vi.fn();
const login = (id) => localStorage.setItem('alltrue_session', JSON.stringify({
  user: { id, role: 'director', campus_id: 1 }, access_token: 'tok-' + id,
}));
vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: () => session() } } }));
const drawn = [];
vi.mock('qrcode-generator', () => ({ default: () => ({ addData: (d) => drawn.push(d), make: () => {}, createSvgTag: () => '<svg data-qr="1"></svg>' }) }));
import LinePairingDialog from '../LinePairingDialog.vue';

const json = (status, body) => ({ ok: status < 300, status, json: async () => body });
const q = (id) => document.querySelector(`[data-testid="${id}"]`);
const URL_ = 'https://line.me/R/oaMessage/%40abc/?%E7%B6%81%E5%AE%9A%E7%A2%BC%20ABCDEFGHJKMNPQRS';
let w;
const open = async () => { w = mount(LinePairingDialog, { props: { student: { id: 5, name: '學生甲' } }, attachTo: document.body }); await flushPromises(); await flushPromises(); };

describe('LinePairingDialog (PB-05, in-app #416)', () => {
  beforeEach(() => {
    net.mockReset(); drawn.length = 0; login(1);
    session.mockReset().mockResolvedValue({ data: { session: { access_token: 'tok-1' } } });
  });
  afterEach(() => { w?.unmount(); localStorage.removeItem('alltrue_session'); });

  it('issues one code on open, draws its link as a QR in the browser, copies the link and lists older unused codes', async () => {
    net.mockResolvedValueOnce(json(201, { id: 9, url: URL_, expires_at: '2026-12-17T10:00:00+08:00' }))
      .mockResolvedValueOnce(json(200, { codes: [{ id: 8, expires_at: '2026-12-15T10:00:00+08:00' }, { id: 9, expires_at: '2026-12-17T10:00:00+08:00' }] }));
    const writeText = vi.fn();
    Object.assign(navigator, { clipboard: { writeText } });
    await open();
    expect(net.mock.calls[0][0]).toBe('/api/v1/students/5/line-pairing-codes');
    expect(net.mock.calls[0][1].method).toBe('POST');
    expect(new Headers(net.mock.calls[0][1].headers).get('Authorization')).toBe('Bearer tok-1');
    expect(drawn).toEqual([URL_]);
    expect(q('line-pairing-qr').innerHTML).toContain('data-qr');
    q('line-pairing-copy').click();
    expect(writeText).toHaveBeenCalledWith(URL_);
    expect(q('line-pairing-revoke-8')).not.toBeNull(); // the older code
    expect(q('line-pairing-revoke-9')).toBeNull(); // the one on screen is not offered for revoke in the list

    net.mockResolvedValueOnce(json(200, {})).mockResolvedValueOnce(json(200, { codes: [{ id: 9, expires_at: '2026-12-17T10:00:00+08:00' }] }));
    q('line-pairing-revoke-8').click();
    await flushPromises(); await flushPromises();
    expect(net.mock.calls[2][0]).toBe('/api/v1/students/5/line-pairing-codes/8');
    expect(net.mock.calls[2][1].method).toBe('DELETE');
    expect(q('line-pairing-revoke-8')).toBeNull();
  });

  it('at the cap shows one line and the codes to revoke, and no QR', async () => {
    net.mockResolvedValueOnce(json(422, { code: 'ACTIVE_CREDENTIAL_CAP' }))
      .mockResolvedValueOnce(json(200, { codes: [1, 2, 3, 4].map((id) => ({ id, expires_at: '2026-12-15T10:00:00+08:00' })) }));
    await open();
    expect(q('line-pairing-error').textContent).toBe('最多 4 組，請先作廢一組');
    expect(q('line-pairing-qr')).toBeNull();
    expect(document.querySelectorAll('[data-testid^="line-pairing-revoke-"]')).toHaveLength(4);
  });

  const fresh = (id) => json(201, { id, url: URL_ + id, expires_at: '2099-01-01T01:00:00+08:00' });
  const listed = (...ids) => json(200, { codes: ids.map((id) => ({ id, expires_at: '2099-01-01T01:00:00+08:00' })) });
  const settle = async () => { await flushPromises(); await flushPromises(); };

  it('does not issue for the next director when the account changes before token resolution', async () => {
    let finish;
    session.mockImplementationOnce(() => new Promise((r) => { finish = r; }));
    await open();
    login(2);
    finish({ data: { session: { access_token: 'tok-2' } } });
    await settle();
    expect(net).not.toHaveBeenCalled();
    expect(w.emitted('close')).toHaveLength(1);
  });

  it('drops an older response before drawing and never reads codes with the next account', async () => {
    let finish;
    net.mockReturnValueOnce(new Promise((r) => { finish = r; }));
    await open();
    login(2); // storage event has not reached this tab
    finish(fresh(17));
    await settle();
    expect(drawn).toHaveLength(0);
    expect(net).toHaveBeenCalledTimes(1);
    expect(w.emitted('close')).toHaveLength(1);
  });

  it('checks the owner synchronously before copying an already issued link', async () => {
    net.mockResolvedValueOnce(fresh(9)).mockResolvedValueOnce(listed(8, 9));
    const writeText = vi.fn();
    Object.assign(navigator, { clipboard: { writeText } });
    await open();
    login(2);
    q('line-pairing-copy').click();
    await settle();
    expect(writeText).not.toHaveBeenCalled();
    expect(q('line-pairing-qr')).toBeNull();
    expect(q('line-pairing-revoke-8')).toBeNull();
  });

  it('checks the same owner after a slow token lookup before revocation', async () => {
    net.mockResolvedValueOnce(fresh(9)).mockResolvedValueOnce(listed(8, 9));
    await open();
    let finish;
    session.mockImplementationOnce(() => new Promise((r) => { finish = r; }));
    q('line-pairing-revoke-8').click();
    await settle();
    login(2);
    finish({ data: { session: { access_token: 'tok-2' } } });
    await settle();
    expect(net).toHaveBeenCalledTimes(2);
    expect(q('line-pairing-qr')).toBeNull();
  });

  it('hides a displayed code on sign-out even when the page remains mounted', async () => {
    net.mockResolvedValueOnce(fresh(9)).mockResolvedValueOnce(listed(8, 9));
    await open();
    expect(q('line-pairing-qr')).not.toBeNull();
    localStorage.removeItem('alltrue_session');
    window.dispatchEvent(new StorageEvent('storage', { key: 'alltrue_session' }));
    await settle();
    expect(q('line-pairing-qr')).toBeNull();
    expect(w.emitted('close')).toHaveLength(1);
  });

  it('drops a response even if the first account returned before delivery', async () => {
    let finish;
    net.mockReturnValueOnce(new Promise((r) => { finish = r; }));
    await open();
    invalidateRequestScope();
    finish(fresh(21));
    await settle();
    expect(drawn).toHaveLength(0);
    expect(net).toHaveBeenCalledTimes(1);
  });

  it('never sends an absent or mismatched in-memory access token', async () => {
    session.mockResolvedValueOnce({ data: { session: { access_token: 'stale-token' } } });
    await open();
    expect(net).not.toHaveBeenCalled();
    expect(w.emitted('close')).toHaveLength(1);
  });


  it('ignores a stale issue after closing and reopening even for the same student', async () => {
    let finish;
    net.mockReturnValueOnce(new Promise((r) => { finish = r; })).mockResolvedValueOnce(fresh(12)).mockResolvedValueOnce(listed(12));
    await open();
    await w.setProps({ student: null });
    await w.setProps({ student: { id: 5, branch_id: 7, name: '學生甲' } });
    await settle();
    expect(JSON.parse(net.mock.calls[1][1].body)).toEqual({ expected_campus_id: 7 });
    expect(net.mock.calls[2][0]).toMatch(/\/5\/line-pairing-codes\?expected_campus_id=7$/);
    finish(fresh(1));
    await settle();
    expect(drawn).toEqual([URL_ + 12]);
    expect(net).toHaveBeenCalledTimes(3);
  });

  it('does not list or revoke another student’s codes after a slow list', async () => {
    let finish;
    net.mockResolvedValueOnce(fresh(2)).mockReturnValueOnce(new Promise((r) => { finish = r; }))
      .mockResolvedValueOnce(fresh(5)).mockResolvedValueOnce(listed(5, 6));
    await open();
    await w.setProps({ student: { id: 9, name: '學生乙', branch_id: 3 } });
    await settle();
    finish(listed(2, 3));
    await settle();
    expect(q('line-pairing-revoke-3')).toBeNull();
    net.mockResolvedValueOnce(json(503, {})).mockResolvedValueOnce(json(409, {}));
    q('line-pairing-revoke-6').click();
    await settle();
    expect(net.mock.calls[4][0]).toBe('/api/v1/students/9/line-pairing-codes/6?expected_campus_id=3');
    expect(q('line-pairing-dialog').textContent).toContain('無法確認是否作廢');
    q('line-pairing-revoke-6').click();
    await settle();
    expect(q('line-pairing-qr')).toBeNull();
    expect(q('line-pairing-error').textContent).toContain('分校或權限已變更');
  });

  it('requires an explicit retry after revocation at the cap and tolerates a list failure', async () => {
    net.mockResolvedValueOnce(json(422, { code: 'ACTIVE_CREDENTIAL_CAP' })).mockResolvedValueOnce(listed(1, 2, 3, 4))
      .mockResolvedValueOnce(json(200, {})).mockResolvedValueOnce(listed(1, 2, 3))
      .mockResolvedValueOnce(fresh(9)).mockRejectedValueOnce(new Error('offline'));
    Object.assign(navigator, { clipboard: { writeText: vi.fn().mockRejectedValue(new Error('denied')) } });
    await open();
    const revoke = q('line-pairing-revoke-4');
    revoke.click(); revoke.click();
    await settle();
    expect(net).toHaveBeenCalledTimes(4);
    const retry = q('line-pairing-retry');
    retry.click(); retry.click();
    await settle();
    expect(net).toHaveBeenCalledTimes(6);
    expect(q('line-pairing-qr')).not.toBeNull();
    expect(q('line-pairing-dialog').textContent).toContain('暫時無法載入');
    q('line-pairing-copy').click();
    await settle();
    expect(q('line-pairing-dialog').textContent).toContain('無法複製連結');
    q('line-pairing-refresh').click();
    expect(w.emitted('close')).toHaveLength(1);
  });

  it('blocks malformed links and clears a code if the campus changes during the list request', async () => {
    net.mockResolvedValueOnce(json(201, { id: 1, url: 'https://example.invalid/', expires_at: '2099-01-01' }))
      .mockResolvedValueOnce(fresh(7)).mockResolvedValueOnce(json(409, {}));
    await open();
    expect(drawn).toHaveLength(0);
    await w.setProps({ student: { id: 6, name: '學生乙' } });
    await settle();
    expect(q('line-pairing-error').textContent).toContain('分校或權限已變更');
    expect(q('line-pairing-qr')).toBeNull();
  });

  it('the student editor shows the entry only when the server says the campus may issue codes', () => {
    const page = readFileSync('src/pages/StudentsList.vue', 'utf8');
    expect(page).toContain('<button v-if="canIssuePairingCode"');
    expect(page).toContain("guardians.value.some((g) => g.source !== 'pairing_qr')"); // a QR-only guardian never hides the registered parent
    expect(page).toContain('canIssuePairingCode.value = json.can_issue_pairing_code === true;');
    expect(readFileSync('src/components/LinePairingDialog.vue', 'utf8')).not.toMatch(/https?:\/\/(?!line\.me)[^'"`\s]*qr/i); // never an online QR service
  });
});
