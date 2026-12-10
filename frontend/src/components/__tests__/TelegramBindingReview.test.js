import { describe, it, expect, vi, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import TelegramBindingReview from '../TelegramBindingReview.vue';

vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: async () => ({ data: { session: { access_token: 't' } } }) } } }));
afterEach(() => vi.unstubAllGlobals());

describe('Telegram 綁定確認', () => {
  it('lists rows, falls back to 無法取得, and unbinds only after confirm', async () => {
    const list = { data: [{ student_id: 5, student_name: '合成學生', bindings: [{ slot: 0, fp: 'aaaaaaaaaaaaaaaa', telegram_name: null }, { slot: 2, fp: 'bbbbbbbbbbbbbbbb', telegram_name: 'Parent X' }] }] };
    const fetchMock = vi.fn(async () => ({ ok: true, json: async () => list }));
    vi.stubGlobal('fetch', fetchMock);
    const w = mount(TelegramBindingReview, { props: { branchId: 1 }, global: { stubs: { Teleport: true } } });
    await flushPromises();
    expect(w.text()).toContain('無法取得');
    expect(w.text()).toContain('Parent X');
    await w.findAll('[data-testid="tg-unbind"]')[1].trigger('click');
    expect(fetchMock.mock.calls.filter(([, o]) => o.method === 'POST')).toHaveLength(0);
    await w.find('[data-testid="tg-confirm"]').trigger('click');
    await flushPromises();
    const post = fetchMock.mock.calls.find(([, o]) => o.method === 'POST');
    expect(post[0]).toContain('/unbind');
    expect(JSON.parse(post[1].body)).toEqual({ student_id: 5, slot: 2, fp: 'bbbbbbbbbbbbbbbb', branch_id: 1 });
  });
  it.each([true, false])('reloads a stale binding and only offers the refreshed fingerprint (refresh succeeds: %s)', async (ok) => {
    const response = (name, fp) => ({ ok: true, json: async () => ({ data: [
      { student_id: 5, student_name: '合成學生', bindings: [{ slot: 0, fp, telegram_name: name }] },
    ] }) });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(response('原綁定', 'aaaaaaaaaaaaaaaa'))
      .mockResolvedValueOnce({ ok: false, status: 409 })
      .mockResolvedValueOnce(ok ? response('新綁定', 'bbbbbbbbbbbbbbbb') : { ok: false, status: 503 })
      .mockResolvedValue({ ok: true, json: async () => ({ data: [] }) });
    vi.stubGlobal('fetch', fetchMock);
    const w = mount(TelegramBindingReview, { props: { branchId: 1 } });
    await flushPromises();
    await w.get('[data-testid="tg-unbind"]').trigger('click');
    await w.get('[data-testid="tg-confirm"]').trigger('click');
    await flushPromises();
    expect(w.get('[role="alert"]').text()).toContain(ok ? '已重新整理' : '無法載入');
    expect(w.text()).not.toContain('原綁定');
    expect(w.find('[data-testid="tg-confirm"]').exists()).toBe(false);
    if (ok) {
      expect(w.get('table').text()).toContain('新綁定');
      await w.get('[data-testid="tg-unbind"]').trigger('click');
      await w.get('[data-testid="tg-confirm"]').trigger('click');
      await flushPromises();
      const posts = fetchMock.mock.calls.filter(([, o]) => o.method === 'POST');
      expect(posts.map(([, o]) => JSON.parse(o.body).fp)).toEqual(['aaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbb']);
    } else {
      expect(w.find('[data-testid="tg-unbind"]').exists()).toBe(false);
    }
    w.unmount();
  });

  it('#5029: a failed 解除 shows the error and keeps the table so the director can retry', async () => {
    const list = { ok: true, json: async () => ({ data: [{ student_id: 5, student_name: '合成學生', bindings: [{ slot: 0, fp: 'aaaaaaaaaaaaaaaa', telegram_name: 'Parent X' }] }] }) };
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(list).mockResolvedValueOnce({ ok: false, status: 500 }));
    const w = mount(TelegramBindingReview, { props: { branchId: 1 }, global: { stubs: { Teleport: true } } });
    await flushPromises();
    await w.find('[data-testid="tg-unbind"]').trigger('click');
    await w.find('[data-testid="tg-confirm"]').trigger('click');
    await flushPromises();
    expect(w.text()).toContain('解除失敗');
    expect(w.find('[data-testid="tg-unbind"]').exists()).toBe(true);
  });
  it('retains the selected campus when a previous conflict refresh returns late', async () => {
    const list = (name) => ({ ok: true, json: async () => ({ data: [
      { student_id: 5, student_name: name, bindings: [{ slot: 0, fp: 'aaaaaaaaaaaaaaaa', telegram_name: '家長' }] },
    ] }) });
    let finishOldRefresh;
    const deferred = new Promise((resolve) => { finishOldRefresh = resolve; });
    const fetchMock = vi.fn().mockResolvedValueOnce(list('原校學生')).mockResolvedValueOnce({ ok: false, status: 409 })
      .mockReturnValueOnce(deferred).mockResolvedValueOnce(list('新校學生'));
    vi.stubGlobal('fetch', fetchMock);
    const w = mount(TelegramBindingReview, { props: { branchId: 1 } });
    await flushPromises();
    await w.get('[data-testid="tg-unbind"]').trigger('click');
    await w.get('[data-testid="tg-confirm"]').trigger('click');
    await flushPromises();
    await w.setProps({ branchId: 2 });
    await flushPromises();
    finishOldRefresh(list('原校學生'));
    await flushPromises();
    expect(w.get('table').text()).toContain('新校學生');
    expect(w.text()).not.toContain('原校學生');
    expect(w.find('[role="alert"]').exists()).toBe(false);
    w.unmount();
  });

  it('waits for both the unbind and its refresh before another row can be unbound', async () => {
    const list = { ok: true, json: async () => ({ data: [{ student_id: 5, student_name: '合成學生', bindings: [
      { slot: 0, fp: 'aaaaaaaaaaaaaaaa' }, { slot: 1, fp: 'bbbbbbbbbbbbbbbb' },
    ] }] }) };
    let finishPost;
    let finishRefresh;
    const fetchMock = vi.fn().mockResolvedValueOnce(list)
      .mockReturnValueOnce(new Promise((resolve) => { finishPost = resolve; }))
      .mockReturnValueOnce(new Promise((resolve) => { finishRefresh = resolve; }));
    vi.stubGlobal('fetch', fetchMock);
    const w = mount(TelegramBindingReview, { props: { branchId: 1 } });
    await flushPromises();
    await w.findAll('[data-testid="tg-unbind"]')[0].trigger('click');
    await w.get('[data-testid="tg-confirm"]').trigger('click');
    const second = w.findAll('[data-testid="tg-unbind"]')[1];
    expect(second.element.disabled).toBe(true);
    await second.trigger('click');
    expect(w.find('[data-testid="tg-confirm"]').exists()).toBe(false);
    finishPost({ ok: false, status: 409 });
    await flushPromises();
    expect(w.find('[data-testid="tg-unbind"]').exists()).toBe(false);
    finishRefresh(list);
    await flushPromises();
    expect(w.findAll('[data-testid="tg-unbind"]')[1].element.disabled).toBe(false);
    expect(fetchMock.mock.calls.filter(([, o]) => o.method === 'POST')).toHaveLength(1);
    w.unmount();
  });

});
