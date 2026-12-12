import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { readFileSync } from 'node:fs';

// Only the network, the session and the QR drawing are faked; the real authedFetch builds the request.
const net = vi.fn();
vi.mock('../../lib/loadingBar', () => ({ trackedFetch: (...a) => net(...a) }));
vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: async () => ({ data: { session: { access_token: 'tok-1' } } }) } } }));
const drawn = [];
vi.mock('qrcode-generator', () => ({ default: () => ({ addData: (d) => drawn.push(d), make: () => {}, createSvgTag: () => '<svg data-qr="1"></svg>' }) }));
import LinePairingDialog from '../LinePairingDialog.vue';

const json = (status, body) => ({ ok: status < 300, status, json: async () => body });
const q = (id) => document.querySelector(`[data-testid="${id}"]`);
const URL_ = 'https://line.me/R/oaMessage/%40abc/?%E7%B6%81%E5%AE%9A%E7%A2%BC%20ABCDEFGHJKMNPQRS';
let w;
const open = async () => { w = mount(LinePairingDialog, { props: { student: { id: 5, name: '學生甲' } }, attachTo: document.body }); await flushPromises(); await flushPromises(); };

describe('LinePairingDialog (PB-05, in-app #416)', () => {
  beforeEach(() => { net.mockReset(); drawn.length = 0; });
  afterEach(() => { w?.unmount(); });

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

  it('the student editor shows the entry only when the server says the campus may issue codes', () => {
    const page = readFileSync('src/pages/StudentsList.vue', 'utf8');
    expect(page).toContain('<button v-if="canIssuePairingCode"');
    expect(page).toContain("guardians.value.some((g) => g.source !== 'pairing_qr')"); // a QR-only guardian never hides the registered parent
    expect(page).toContain('canIssuePairingCode.value = json.can_issue_pairing_code === true;');
    expect(readFileSync('src/components/LinePairingDialog.vue', 'utf8')).not.toMatch(/https?:\/\/(?!line\.me)[^'"`\s]*qr/i); // never an online QR service
  });
});
