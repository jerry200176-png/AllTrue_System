// 帳務中心重整 G3: the AI activity card prints the server's counts and operations; it computes nothing but the top-8 cut.
import { describe, it, expect, vi, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import AiActivityCard from '../AiActivityCard.vue';

afterEach(() => vi.unstubAllGlobals());

const REPORT = {
  days: 30,
  reads: { total: 3, refused: 1, by_source: [{ name: 'Invoice', count: 2 }, { name: 'Payment', count: 1 }], by_day: [{ date: '2026-11-17', count: 3 }] },
  operations: [{ operation: 'billing.period_rekey', strategy: 'billing_period_rekey', status: 'executed', actor: 'github-actions', created_at: '2026-11-17 09:00:00', approval_events: 1 }],
};

describe('AI 做了什麼', () => {
  it('shows read counts, tables and governed operations', async () => {
    const fetchMock = vi.fn(async () => ({ ok: true, status: 200, json: async () => ({ data: REPORT }) }));
    vi.stubGlobal('fetch', fetchMock);
    const w = mount(AiActivityCard, { props: { token: 't' } });
    await flushPromises();
    expect(fetchMock.mock.calls[0][0]).toBe('/api/v1/admin/ai-activity');
    expect(w.get('[data-testid="aia-reads"]').text()).toBe('共記錄 3 次讀取，其中 1 次未成功。');
    expect(w.find('details').exists()).toBe(false);
    expect(w.get('[data-testid="aia-sources"]').findAll('li').map((li) => li.text())).toEqual(['Invoice：2 次', 'Payment：1 次']);
    const ops = w.findAll('[data-testid="aia-op"]');
    expect(ops).toHaveLength(1);
    expect(ops[0].findAll('td').map((td) => td.text())).toEqual(['2026-11-17 09:00', 'billing.period_rekey', 'executed', '1']);
  });

  const mountWith = async (reads) => {
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, json: async () => ({ data: { ...REPORT, reads: { ...REPORT.reads, ...reads } } }) })));
    const w = mount(AiActivityCard, { props: { token: 't' } });
    await flushPromises();
    return w;
  };
  const line = w => w.get('[data-testid="aia-reads"]').text();

  it('shows counted reasons and actions using only the known labels', async () => {
    const w = await mountWith({ total: 9, refused: 4, failure_counts: { access_denied: 2, service_error: 1, unknown: 0, unrecognized: 1 } });
    // A category this page does not know has no known cause: not the system's, not the AI's.
    expect(line(w)).toBe('共記錄 9 次讀取，其中 4 次未成功：系統失敗 1 次、原因不明 1 次、權限或憑證擋下 2 次。');
    expect(w.get('details').element.open).toBe(false);
    expect(w.get('summary').text()).toBe('查看原因');
    expect(w.get('[aria-label="未成功的原因"]').findAll('li').map((li) => li.text())).toEqual([
      '權限攔截（2 次）。請使用已授權的查詢範圍。',
      '服務讀取失敗（1 次）。若持續發生，請回報發生時間。',
    ]);
  });

  it('gives every backend category its own part, and the parts add up to the failed total', async () => {
    const failure_counts = { service_error: 1, rate_limited: 2, unknown: 4, invalid_request: 8, not_found: 16, access_denied: 32, credential: 64 };
    const w = await mountWith({ total: 200, refused: 127, failure_counts });
    expect(line(w)).toBe('共記錄 200 次讀取，其中 127 次未成功：系統失敗 1 次、查太頻繁被擋 2 次、原因不明 4 次、查詢條件有誤 8 次、查無可讀資料 16 次、權限或憑證擋下 96 次。');
    const [total, failed, ...parts] = line(w).match(/\d+/g).map(Number);
    expect(parts.reduce((a, b) => a + b, 0)).toBe(failed);
    expect(failed).toBeLessThanOrEqual(total);
  });

  it('never counts rate limiting or an unknown cause as the system failing', async () => {
    expect(line(await mountWith({ refused: 1, failure_counts: { rate_limited: 1 } }))).toBe('共記錄 3 次讀取，其中 1 次未成功：查太頻繁被擋 1 次。');
    expect(line(await mountWith({ refused: 2, failure_counts: { unknown: 1, constructor: 1 } }))).toBe('共記錄 3 次讀取，其中 2 次未成功：原因不明 2 次。');
  });

  it('reports a 404 without assigning blame', async () => {
    expect(line(await mountWith({ refused: 1, failure_counts: { not_found: 1 } }))).toBe('共記錄 3 次讀取，其中 1 次未成功：查無可讀資料 1 次。');
  });

  it('leaves out the parts that are zero', async () => {
    expect(line(await mountWith({ total: 16411, refused: 282, failure_counts: { invalid_request: 141, not_found: 119, credential: 22 } })))
      .toBe('共記錄 16411 次讀取，其中 282 次未成功：查詢條件有誤 141 次、查無可讀資料 119 次、權限或憑證擋下 22 次。');
    expect(line(await mountWith({ refused: 0, failure_counts: {} }))).toBe('共記錄 3 次讀取，其中 0 次未成功。');
  });

  it('prints no impossible numbers when the data does not add up', async () => {
    for (const failure_counts of [{ service_error: 1, unrecognized: 99 }, { service_error: 3, unknown: -2 }, { service_error: '1' }, [1], '1', null, {}]) {
      const w = await mountWith({ refused: 1, failure_counts });
      expect(line(w)).toBe('共記錄 3 次讀取，其中 1 次未成功。');
      expect(w.find('details').exists()).toBe(false);
    }
    for (const refused of [100, -1, 0.5, '1', null]) {
      const w = await mountWith({ refused, failure_counts: { service_error: 1 } });
      expect(line(w)).toBe('共記錄 3 次讀取。');
      expect(w.find('details').exists()).toBe(false);
    }
    for (const total of [-1, '3', null]) {
      expect(line(await mountWith({ total }))).toBe('讀取次數無法確認。');
    }
  });

  it('says there were none, and shows a failed request', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, status: 200, json: async () => ({ data: { ...REPORT, operations: [] } }) })));
    const w = mount(AiActivityCard, { props: { token: 't' } });
    await flushPromises();
    expect(w.get('[data-testid="aia-no-ops"]').text()).toBe('沒有。');

    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 403, json: async () => ({ message: 'Forbidden' }) })));
    const w2 = mount(AiActivityCard, { props: { token: 't' } });
    await flushPromises();
    expect(w2.get('[data-testid="aia-error"]').text()).toBe('Forbidden');
  });
});
