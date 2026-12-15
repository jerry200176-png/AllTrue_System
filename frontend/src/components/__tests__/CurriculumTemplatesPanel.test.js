import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

vi.mock('../../supabase', () => ({
  supabase: { auth: { getSession: async () => ({ data: { session: { access_token: 't' } } }) } },
}));
import axe from 'axe-core';
import Panel from '../CurriculumTemplatesPanel.vue';

afterEach(() => {
  vi.unstubAllGlobals();
  document.body.innerHTML = '';
});
const dialogBtn = () => document.querySelector('[data-testid="confirm-dialog-confirm"]');

const TEMPLATE = { id: 5, title: '七上數學範本', subject: 'Math', grade: 'J1', publisher: '測試出版社', status: 'active', units_count: 2 };
const DETAIL = {
  ...TEMPLATE,
  units: [{ id: 1, title: '第一章', note: null, exam_sequence: 1 }, { id: 2, title: '第二章', note: null, exam_sequence: null }],
};

function stub() {
  const fetchMock = vi.fn(async (input, options = {}) => {
    const url = String(input);
    const method = options.method || 'GET';
    let body = { data: [TEMPLATE] };
    if (method === 'GET' && /curriculum-templates\/5$/.test(url)) body = { data: DETAIL };
    else if (method === 'POST') body = { data: { id: 9 } };
    else if (method === 'PUT') body = { data: DETAIL };
    return { ok: true, json: async () => body };
  });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

const btn = (w, text) => w.findAll('button').find((b) => b.text() === text);
const bodyOf = (f, method) => JSON.parse(f.mock.calls.find(([, o]) => o?.method === method)[1].body);

describe('教材範本庫 panel', () => {
  it('creates units in one transaction on a capable campus and never follows with a destructive PUT', async () => {
    const f = vi.fn(async (input, options = {}) => ({
      ok: true, json: async () => options.method === 'POST'
        ? { data: { ...JSON.parse(options.body), id: 46 } } : { data: [], can_create_with_units: true },
    }));
    vi.stubGlobal('fetch', f);
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    await w.get('.ctp-editor input').setValue('一本書');
    await btn(w, '加單元').trigger('click');
    await w.get('input[aria-label="單元 1 名稱"]').setValue('加法');
    await btn(w, '儲存').trigger('click'); await flushPromises();
    expect(f.mock.calls.filter(([, o]) => o?.method === 'POST')).toHaveLength(1);
    expect(bodyOf(f, 'POST')).toMatchObject({ campus_id: 1, title: '一本書', units: [{ title: '加法' }] });
    expect(f.mock.calls.some(([, o]) => o?.method === 'PUT')).toBe(false);
    expect(w.find('.ctp-editor').exists()).toBe(false);
  });

  it('requires a usable list before creating, including after a failed request and retry', async () => {
    let release;
    const f = vi.fn()
      .mockImplementationOnce(() => new Promise(resolve => { release = resolve; }))
      .mockResolvedValueOnce({ ok: true, json: async () => ({}) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ data: [], can_create_with_units: true }) });
    vi.stubGlobal('fetch', f);
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    expect(btn(w, '新增範本').element.disabled).toBe(true);
    release({ ok: false, status: 503, json: async () => ({ message: '請稍後再試' }) });
    await flushPromises();
    expect(btn(w, '新增範本').element.disabled).toBe(true);
    await btn(w, '重新載入範本').trigger('click'); await flushPromises();
    expect(btn(w, '新增範本').element.disabled).toBe(true);
    await btn(w, '重新載入範本').trigger('click'); await flushPromises();
    expect(btn(w, '新增範本').element.disabled).toBe(false);
    expect(f.mock.calls.every(([, init]) => !init.method)).toBe(true);
  });

  it('does not treat an explicit capability denial as a legacy API', async () => {
    const f = vi.fn(async () => ({ ok: true, json: async () => ({ data: [], can_create_with_units: false }) }));
    vi.stubGlobal('fetch', f);
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    expect(btn(w, '新增範本').element.disabled).toBe(true);
    expect(w.text()).not.toContain('按「新增範本」建立第一份');
  });

  async function createActiveOnLegacy(w) {
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    await w.get('.ctp-editor input').setValue('單元試排');
    await w.findAll('.ctp-editor select').find(s => s.element.value === 'draft').setValue('active');
    await btn(w, '加單元').trigger('click');
    await w.get('input[aria-label="單元 1 名稱"]').setValue('分數');
    await btn(w, '儲存').trigger('click'); await flushPromises();
  }

  it('publishes an active legacy template only after its units have been stored', async () => {
    const f = vi.fn(async (_, o = {}) => ({
      ok: true, json: async () => ({ data: o.method ? { id: 9, ...JSON.parse(o.body) } : [] }),
    }));
    vi.stubGlobal('fetch', f);
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await createActiveOnLegacy(w);
    expect(bodyOf(f, 'POST').status).toBe('draft');
    expect(f.mock.calls.map(([, o]) => o.method).filter(Boolean)).toEqual(['POST', 'PUT', 'PATCH']);
    expect(bodyOf(f, 'PATCH').status).toBe('active');
  });

  it.each(['POST', 'PUT'])('keeps a legacy template as a draft if the campus changes during %s', async step => {
    let release;
    const f = vi.fn(async (_, o = {}) => {
      if (o.method === step) await new Promise(resolve => { release = resolve; });
      return { ok: true, json: async () => ({ data: o.method ? { id: 41 } : [] }) };
    });
    vi.stubGlobal('fetch', f);
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await createActiveOnLegacy(w);
    await w.setProps({ branchId: 2 }); await flushPromises();
    release?.(); await flushPromises();
    expect(bodyOf(f, 'POST')).toMatchObject({ status: 'draft', campus_id: 1 });
    expect(f.mock.calls.map(([, o]) => o.method).filter(Boolean)).toEqual(step === 'POST' ? ['POST'] : ['POST', 'PUT']);
    expect(w.find('.ctp-editor').exists()).toBe(false);
  });

  it('saves the units again before activation on a failed legacy PUT without a second POST', async () => {
    let first = true;
    const f = vi.fn(async (_, o = {}) => {
      if (o.method === 'PUT' && first) {
        first = false;
        return { ok: false, status: 422, json: async () => ({ message: '請核對單元' }) };
      }
      return { ok: true, json: async () => ({ data: o.method ? { id: 9, ...JSON.parse(o.body) } : [] }) };
    });
    vi.stubGlobal('fetch', f);
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await createActiveOnLegacy(w);
    expect(f.mock.calls.map(([, o]) => o.method).filter(Boolean)).toEqual(['POST', 'PUT']);
    await btn(w, '儲存').trigger('click'); await flushPromises();
    expect(f.mock.calls.map(([, o]) => o.method).filter(Boolean)).toEqual(['POST', 'PUT', 'PUT', 'PATCH']);
    expect(bodyOf(f, 'PATCH').status).toBe('active');
  });

  it('never activates a reopened draft whose units could not be confirmed', async () => {
    const draft = { ...DETAIL, status: 'draft' };
    const f = vi.fn(async (url, o = {}) => {
      const data = o.method === 'PUT' ? { ...draft, units: [] } : /templates\/5$/.test(url) ? draft : [draft];
      return { ok: true, json: async () => ({ data }) };
    });
    vi.stubGlobal('fetch', f);
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '編輯').trigger('click'); await flushPromises();
    await w.findAll('.ctp-editor select').find(s => s.element.value === 'draft').setValue('active');
    await btn(w, '儲存').trigger('click'); await flushPromises();
    expect(f.mock.calls.map(([, o]) => o.method).filter(Boolean)).toEqual(['PUT']);
    expect(w.text()).toContain('未確認單元已儲存');
  });

  it('does not continue saving after the panel has unmounted', async () => {
    let release;
    const f = vi.fn(async (_, o = {}) => {
      if (o.method === 'POST') await new Promise(resolve => { release = resolve; });
      return { ok: true, json: async () => ({ data: o.method ? { id: 8, ...JSON.parse(o.body) } : [] }) };
    });
    vi.stubGlobal('fetch', f);
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await createActiveOnLegacy(w);
    w.unmount(); release(); await flushPromises();
    expect(f.mock.calls.map(([, o]) => o.method).filter(Boolean)).toEqual(['POST']);
  });

  it('refreshes the library even when cancelling after an uncertain POST', async () => {
    let loads = 0;
    const f = vi.fn(async (_, o = {}) => {
      if (o.method === 'POST') return { ok: false, status: 408, json: async () => ({}) };
      loads++;
      return { ok: true, json: async () => ({ data: loads === 1 ? [] : [TEMPLATE] }) };
    });
    vi.stubGlobal('fetch', f);
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await createActiveOnLegacy(w);
    expect(btn(w, '新增範本').element.disabled).toBe(true);
    expect(btn(w, '儲存')).toBeUndefined();
    await btn(w, '取消').trigger('click'); await flushPromises();
    expect(w.text()).toContain(TEMPLATE.title);
    expect(loads).toBe(2);
    expect(f.mock.calls.map(([, o]) => o.method).filter(Boolean)).toEqual(['POST']);
  });

  it('lists templates with unit count and filters by subject', async () => {
    const f = stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    expect(w.text()).toContain('七上數學範本');
    expect(w.text()).toContain('數學');
    expect(w.text()).toContain('2 個單元');
    await w.find('select[aria-label="科目"]').setValue('English');
    await flushPromises();
    expect(String(f.mock.calls.at(-1)[0])).toContain('subject=English');
    expect(String(f.mock.calls.at(-1)[0])).toContain('campus_id=1');
  });

  it('creates a template, then saves units in the order shown', async () => {
    const f = stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    await w.find('input[placeholder^="例如"]').setValue('八上國文範本');
    await btn(w, '加單元').trigger('click');
    await btn(w, '加單元').trigger('click');
    const titles = w.findAll('input[placeholder="單元名稱"]');
    await titles[0].setValue('甲課');
    await titles[1].setValue('乙課');
    await w.find('select[aria-label="單元 2 對應段考"]').setValue(2);
    await btn(w, '儲存').trigger('click');
    await flushPromises();
    expect(bodyOf(f, 'POST')).toMatchObject({ title: '八上國文範本', campus_id: 1, subject: 'Chinese', grade: 'P1' });
    expect(bodyOf(f, 'PUT').units.map((u) => [u.title, u.exam_sequence])).toEqual([['甲課', null], ['乙課', 2]]);
    expect(w.find('.ctp-editor').exists()).toBe(false);
  });

  it('fills a new template from a publisher catalog entry, still editable, and saves it through the normal save', async () => {
    const f = stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await w.find('select[aria-label="科目"]').setValue('Math');
    await w.find('select[aria-label="年級"]').setValue('J1');
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    const pick = w.find('select[aria-label="從出版社目錄帶入"]');
    expect(pick.text()).toContain('七年級上學期數學（康軒）');
    await pick.setValue('Math-J1-1-翰林');
    await btn(w, '帶入').trigger('click');
    expect(w.find('input[aria-label="單元 1 名稱"]').element.value).toBe('1-1 正數與負數');
    await w.find('input[aria-label="單元 1 名稱"]').setValue('1-1 我改過');
    await btn(w, '儲存').trigger('click');
    await flushPromises();
    expect(bodyOf(f, 'POST')).toMatchObject({ title: '七年級上學期數學（翰林）', publisher: '翰林', subject: 'Math', grade: 'J1', status: 'draft' });
    const units = bodyOf(f, 'PUT').units;
    expect(units.length).toBe(11);
    expect(units[0]).toEqual({ title: '1-1 我改過', note: '第一章 數與數線', exam_sequence: null });
  });

  it('imports the reviewed social studies outline into an editable draft without assigning exam dates', async () => {
    const f = stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await w.get('select[aria-label="科目"]').setValue('Social');
    await w.get('select[aria-label="年級"]').setValue('J1');
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    await w.get('select[aria-label="從出版社目錄帶入"]').setValue('Social-J1-1-翰林');
    await btn(w, '帶入').trigger('click');
    expect(w.get('input[aria-label="單元 1 名稱"]').element.value).toBe('第一章 認識位置與地圖');
    expect(f.mock.calls.every(([, opts]) => !opts.method || opts.method === 'GET')).toBe(true);
    await w.get('input[aria-label="單元 1 名稱"]').setValue('本校補充');
    await btn(w, '儲存').trigger('click');
    await flushPromises();
    expect(bodyOf(f, 'POST')).toMatchObject({ title: '七年級上學期社會（翰林）', grade: 'J1', subject: 'Social', status: 'draft', campus_id: 1 });
    const units = bodyOf(f, 'PUT').units;
    expect(units).toHaveLength(19);
    expect(units[0]).toEqual({ title: '本校補充', note: '第一篇 臺灣的環境（上）', exam_sequence: null });
    expect(units.every(u => u.exam_sequence === null)).toBe(true);
  });

  it('offers just the verified final semester for ninth grade social studies and never saves on import', async () => {
    const f = stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await w.get('select[aria-label="科目"]').setValue('Social');
    await w.get('select[aria-label="年級"]').setValue('J3');
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    const menu = w.get('select[aria-label="從出版社目錄帶入"]');
    expect(menu.findAll('option').filter(o => o.element.value).map(o => o.text())).toEqual(['九年級下學期社會（康軒）']);
    await menu.setValue('Social-J3-2-康軒');
    await btn(w, '帶入').trigger('click');
    expect(w.get('input[aria-label="單元 7 名稱"]').element.value).toBe('第2課 全球化與國際參與');
    expect(f.mock.calls.every(([, opts]) => !opts.method || opts.method === 'GET')).toBe(true);
  });

  it('keeps edits until replacement is confirmed and clears stale catalog choices', async () => {
    const f = stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true }, attachTo: document.body });
    await flushPromises();
    await w.find('select[aria-label="科目"]').setValue('Math');
    await w.find('select[aria-label="年級"]').setValue('J1');
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    const pick = w.find('select[aria-label="從出版社目錄帶入"]');
    await pick.setValue('Math-J1-1-翰林');
    const apply = async () => { await btn(w, '帶入').trigger('click'); await flushPromises(); };
    await apply();
    const first = () => w.find('input[aria-label="單元 1 名稱"]');
    await first().setValue('手動調整');
    await apply();
    expect(first().element.value).toBe('手動調整');
    document.querySelector('[data-testid="confirm-dialog-cancel"]').click();
    await flushPromises();
    expect(first().element.value).toBe('手動調整');
    await apply();
    dialogBtn().click();
    await flushPromises();
    expect(first().element.value).toBe('1-1 正數與負數');
    await w.findAll('.ctp-editor select').find((s) => s.element.value === 'J1').setValue('J2');
    expect(btn(w, '帶入').element.disabled).toBe(true);
    expect(f.mock.calls.some(([, o]) => o?.method === 'POST')).toBe(false);
    w.unmount();
  });

  it('offers no catalog picker when the subject and grade have no catalog, or when editing', async () => {
    stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    expect(w.find('select[aria-label="從出版社目錄帶入"]').exists()).toBe(false); // default subject is 國文
    await btn(w, '編輯').trigger('click');
    await flushPromises();
    expect(w.find('select[aria-label="從出版社目錄帶入"]').exists()).toBe(false);
  });

  it('reorders units with up/down and sends the new order', async () => {
    const f = stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '編輯').trigger('click');
    await flushPromises();
    expect(w.findAll('input[placeholder="單元名稱"]').map((i) => i.element.value)).toEqual(['第一章', '第二章']);
    expect(w.find('button[aria-label="單元 1 上移"]').attributes('disabled')).toBeDefined();
    await w.find('button[aria-label="單元 1 下移"]').trigger('click');
    expect(w.findAll('input[placeholder="單元名稱"]').map((i) => i.element.value)).toEqual(['第二章', '第一章']);
    await btn(w, '儲存').trigger('click');
    await flushPromises();
    expect(bodyOf(f, 'PUT').units.map((u) => u.title)).toEqual(['第二章', '第一章']);
    expect(f.mock.calls.some(([, o]) => o?.method === 'PATCH')).toBe(true);
  });

  it('blocks save with a message when a name is empty', async () => {
    const f = stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    await btn(w, '儲存').trigger('click');
    expect(w.text()).toContain('請填範本名稱');
    await w.find('input[placeholder^="例如"]').setValue('某範本');
    await btn(w, '加單元').trigger('click');
    await btn(w, '儲存').trigger('click');
    expect(w.text()).toContain('單元名稱不能空白');
    expect(f.mock.calls.some(([, o]) => o?.method === 'POST')).toBe(false);
  });

  it('teacher can view but not edit or archive', async () => {
    stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: false } });
    await flushPromises();
    expect(btn(w, '新增範本')).toBeUndefined();
    expect(btn(w, '封存')).toBeUndefined();
    await btn(w, '查看').trigger('click');
    await flushPromises();
    expect(w.find('input[placeholder="單元名稱"]').attributes('disabled')).toBeDefined();
    expect(btn(w, '儲存')).toBeUndefined();
  });

  it('shows an error and the empty state when loading fails', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 500, json: async () => ({ message: '伺服器忙碌' }) })));
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    expect(w.find('[role="alert"]').text()).toContain('伺服器忙碌');
  });

  it('archives only after the confirm dialog', async () => {
    const f = stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true }, attachTo: document.body });
    await flushPromises();
    await btn(w, '封存').trigger('click');
    await flushPromises();
    expect(f.mock.calls.some(([, o]) => o?.method === 'POST')).toBe(false);
    dialogBtn().click();
    await flushPromises();
    expect(f.mock.calls.some(([u, o]) => o?.method === 'POST' && String(u).endsWith('/curriculum-templates/5/archive'))).toBe(true);
    w.unmount();
  });

  it('removes a unit only after confirm', async () => {
    stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true }, attachTo: document.body });
    await flushPromises();
    await btn(w, '編輯').trigger('click');
    await flushPromises();
    await w.find('button[aria-label="移除單元 1"]').trigger('click');
    await flushPromises();
    expect(w.findAll('input[placeholder="單元名稱"]')).toHaveLength(2);
    dialogBtn().click();
    await flushPromises();
    expect(w.findAll('input[placeholder="單元名稱"]')).toHaveLength(1);
    w.unmount();
  });

  it('keeps the new template id when the units PUT fails, so a retry does not create a second one', async () => {
    const calls = [];
    vi.stubGlobal('fetch', vi.fn(async (input, options = {}) => {
      const method = options.method || 'GET';
      calls.push(method);
      if (method === 'PUT' && calls.filter((m) => m === 'PUT').length === 1) {
        return { ok: false, status: 422, json: async () => ({ message: '單元有誤' }) };
      }
      return { ok: true, json: async () => (method === 'POST' ? { data: { id: 9 } } : { data: [] }) };
    }));
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    await w.find('input[placeholder^="例如"]').setValue('某範本');
    await btn(w, '儲存').trigger('click');
    await flushPromises();
    expect(w.text()).toContain('單元有誤');
    await btn(w, '儲存').trigger('click');
    await flushPromises();
    expect(calls.filter((m) => m === 'POST')).toHaveLength(1);
    expect(calls.filter((m) => m === 'PATCH')).toHaveLength(1);
    expect(w.find('.ctp-editor').exists()).toBe(false);
  });

  it('shows a plain message on 403', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 403, json: async () => ({ message: 'Forbidden' }) })));
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    expect(w.find('[role="alert"]').text()).toContain('沒有');
    expect(w.text()).not.toContain('Forbidden');
  });

  it.each([['active', 'archived'], ['archived', 'active']])(
    'keeps units and visibility in one request when leaving mid-edit from %s to %s', async (status, nextStatus) => {
      const revision = 'b'.repeat(64);
      let release;
      const f = vi.fn(async (url, o = {}) => {
        const item = { ...DETAIL, campus_id: 1, status };
        if (o.method) {
          await new Promise(resolve => { release = resolve; });
          return { ok: true, json: async () => ({ data: { ...item, ...JSON.parse(o.body) } }) };
        }
        return { ok: true, json: async () => /templates\/5$/.test(url) ? { data: item, edit_revision: revision } : { data: [item] } };
      });
      vi.stubGlobal('fetch', f);
      const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
      await flushPromises();
      await btn(w, '編輯').trigger('click'); await flushPromises();
      await w.findAll('.ctp-editor select').find(s => s.element.value === status).setValue(nextStatus);
      await w.get('input[aria-label="單元 1 名稱"]').setValue('本次編輯');
      await btn(w, '儲存').trigger('click'); await flushPromises();
      await w.setProps({ branchId: 2 }); await flushPromises();
      release(); await flushPromises();
      expect(f.mock.calls.map(([, o]) => o.method).filter(Boolean)).toEqual(['PATCH']);
      expect(bodyOf(f, 'PATCH')).toMatchObject({
        status: nextStatus, edit_revision: revision, units: [{ title: '本次編輯' }, { title: '第二章' }],
      });
      expect(w.find('.ctp-editor').exists()).toBe(false);
    },
  );

  it.each(['active', 'archived'])('never sends metadata to a rolled-back server when editing an archived template to %s', async next => {
    const item = { ...DETAIL, campus_id: 1, status: 'archived' };
    const f = vi.fn(async (url, o = {}) => {
      if (o.method) return { ok: false, status: 405, json: async () => ({}) };
      return { ok: true, json: async () => /templates\/5$/.test(url) ? { data: item, edit_revision: 'c'.repeat(64) } : { data: [item] } };
    });
    vi.stubGlobal('fetch', f);
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises(); await btn(w, '編輯').trigger('click'); await flushPromises();
    await w.findAll('.ctp-editor select').find(s => s.element.value === 'archived').setValue(next);
    await btn(w, '儲存').trigger('click'); await flushPromises();
    expect(f.mock.calls.filter(([, o]) => o.method).map(([url]) => url)).toEqual(['/api/v1/curriculum-templates/5/outline']);
    expect(bodyOf(f, 'PATCH').units?.length).toBe(next === 'active' ? 2 : undefined);
    expect(w.text()).toContain('服務版本已變更');
    expect(btn(w, '儲存')).toBeUndefined();
    expect(btn(w, '重新載入範本')).toBeDefined();
  });

  it('requires a fresh read if another director edited the same template', async () => {
    const f = vi.fn(async (url, o = {}) => {
      if (o.method) return { ok: false, status: 409, json: async () => ({ message: '範本已變動，請重新載入' }) };
      return { ok: true, json: async () => /templates\/5$/.test(url) ? { data: DETAIL, edit_revision: 'd'.repeat(64) } : { data: [TEMPLATE] } };
    });
    vi.stubGlobal('fetch', f);
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises(); await btn(w, '編輯').trigger('click'); await flushPromises();
    await btn(w, '儲存').trigger('click'); await flushPromises();
    expect(btn(w, '儲存')).toBeUndefined();
    expect(w.text()).toContain('範本已變動');
    expect(btn(w, '重新載入範本')).toBeDefined();
    expect(f.mock.calls.map(([, o]) => o.method).filter(Boolean)).toEqual(['PATCH']);
  });

  it.each([['active', 'archived', 'PUT', 'PATCH'], ['archived', 'active', 'PATCH', 'PUT']])(
    'completes the existing legacy edit on the same ID if leaving during %s to %s', async (status, nextStatus, first, second) => {
      let release;
      const f = vi.fn(async (url, o = {}) => {
        const data = { ...DETAIL, campus_id: 1, status };
        if (o.method === first) await new Promise(resolve => { release = resolve; });
        return { ok: true, json: async () => ({ data: /templates\/5$/.test(url) || o.method ? data : [data] }) };
      });
      vi.stubGlobal('fetch', f);
      const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
      await flushPromises(); await btn(w, '編輯').trigger('click'); await flushPromises();
      await w.findAll('.ctp-editor select').find(s => s.element.value === status).setValue(nextStatus);
      await btn(w, '儲存').trigger('click'); await flushPromises();
      await w.setProps({ branchId: 2 }); await flushPromises();
      release(); await flushPromises();
      const writes = f.mock.calls.filter(([, o]) => o.method);
      expect(writes.map(([, o]) => o.method)).toEqual([first, second]);
      for (const [url, o] of writes) {
        expect(url).toBe('/api/v1/curriculum-templates/5' + (o.method === 'PUT' ? '/units' : ''));
      }
      expect(w.find('.ctp-editor').exists()).toBe(false);
    },
  );

  it('archiving from the editor saves units first, then the status, without error', async () => {
    const f = stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '編輯').trigger('click');
    await flushPromises();
    await w.findAll('select').find((s) => s.text().includes('已封存') && s.element.value === 'active').setValue('archived');
    await btn(w, '儲存').trigger('click');
    await flushPromises();
    const order = f.mock.calls.map(([, o]) => o?.method).filter((m) => m === 'PUT' || m === 'PATCH');
    expect(order).toEqual(['PUT', 'PATCH']);
    expect(w.find('[role="alert"]').exists()).toBe(false);
    expect(w.find('.ctp-editor').exists()).toBe(false);
  });

  it('renaming an archived template sends PATCH only and locks the unit editor', async () => {
    const archived = { ...DETAIL, status: 'archived' };
    const f = vi.fn(async (input, options = {}) => {
      const url = String(input);
      const body = /templates\/5$/.test(url) && !options.method ? { data: archived } : { data: [{ ...TEMPLATE, status: 'archived' }] };
      return { ok: true, json: async () => body };
    });
    vi.stubGlobal('fetch', f);
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await w.find('select[aria-label="狀態"]').setValue('archived');
    await flushPromises();
    await btn(w, '編輯').trigger('click');
    await flushPromises();
    expect(w.find('input[placeholder="單元名稱"]').attributes('disabled')).toBeDefined();
    expect(w.text()).toContain('已封存的範本不能改單元');
    await w.find('input[placeholder^="例如"]').setValue('改名後');
    await btn(w, '儲存').trigger('click');
    await flushPromises();
    const methods = f.mock.calls.map(([, o]) => o?.method).filter(Boolean);
    expect(methods).toEqual(['PATCH']);
    expect(w.find('[role="alert"]').exists()).toBe(false);
  });

  it('discards a pending detail load when the branch changes', async () => {
    let release;
    const gate = new Promise((r) => { release = r; });
    vi.stubGlobal('fetch', vi.fn(async (input, options = {}) => {
      const url = String(input);
      if (!options.method && /templates\/5$/.test(url)) {
        await gate;
        return { ok: true, json: async () => ({ data: DETAIL }) };
      }
      return { ok: true, json: async () => ({ data: [TEMPLATE] }) };
    }));
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '編輯').trigger('click');
    await w.setProps({ branchId: 2 });
    release();
    await flushPromises();
    expect(w.find('.ctp-editor').exists()).toBe(false);
  });

  it('disables create, edit, cancel and list actions while saving, and keeps the editor state', async () => {
    let release;
    const gate = new Promise((r) => { release = r; });
    vi.stubGlobal('fetch', vi.fn(async (input, options = {}) => {
      if (options.method === 'PUT') await gate;
      const body = options.method === 'POST' ? { data: { id: 9 } } : { data: [TEMPLATE] };
      return { ok: true, json: async () => body };
    }));
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    await w.find('input[placeholder^="例如"]').setValue('某範本');
    await btn(w, '儲存').trigger('click');
    await flushPromises();
    for (const label of ['新增範本', '編輯', '封存', '取消']) {
      expect(btn(w, label).attributes('disabled')).toBeDefined();
    }
    release();
    await flushPromises();
    expect(w.find('.ctp-editor').exists()).toBe(false);
    expect(btn(w, '新增範本').attributes('disabled')).toBeUndefined();
  });

  it('clears old-campus cards at once on branch switch and ignores a late old response', async () => {
    const resolvers = [];
    vi.stubGlobal('fetch', vi.fn(() => {
      if (resolvers.length === 0) {
        resolvers.push(null);
        return Promise.resolve({ ok: true, json: async () => ({ data: [TEMPLATE] }) });
      }
      return new Promise((resolve) => resolvers.push(resolve));
    }));
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    expect(w.text()).toContain('七上數學範本');
    await w.setProps({ branchId: 2 });
    await flushPromises();
    expect(w.text()).not.toContain('七上數學範本');
    expect(w.find('[aria-busy="true"]').exists()).toBe(true);
    resolvers[1]({ ok: true, json: async () => ({ data: [{ ...TEMPLATE, id: 7, title: '乙校範本' }] }) });
    await flushPromises();
    expect(w.text()).toContain('乙校範本');
    expect(w.text()).not.toContain('七上數學範本');
  });

  it('disables every editor control while saving', async () => {
    let release;
    const gate = new Promise((r) => { release = r; });
    vi.stubGlobal('fetch', vi.fn(async (input, options = {}) => {
      if (options.method === 'PUT') await gate;
      return { ok: true, json: async () => (options.method === 'POST' ? { data: { id: 9 } } : { data: [TEMPLATE] }) };
    }));
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    await w.find('input[placeholder^="例如"]').setValue('某範本');
    await btn(w, '加單元').trigger('click');
    await w.find('input[placeholder="單元名稱"]').setValue('甲');
    await btn(w, '儲存').trigger('click');
    await flushPromises();
    expect(w.find('.ctp-editor fieldset').attributes('disabled')).toBeDefined();
    release();
    await flushPromises();
  });

  it('cancel invalidates a pending detail load', async () => {
    let release;
    const gate = new Promise((r) => { release = r; });
    vi.stubGlobal('fetch', vi.fn(async (input, options = {}) => {
      if (!options.method && /templates\/5$/.test(String(input))) {
        await gate;
        return { ok: true, json: async () => ({ data: DETAIL }) };
      }
      return { ok: true, json: async () => ({ data: [TEMPLATE] }) };
    }));
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    await btn(w, '編輯').trigger('click');
    await btn(w, '取消').trigger('click');
    release();
    await flushPromises();
    expect(w.find('.ctp-editor').exists()).toBe(false);
  });

  it('has no axe violations in the list and in the open editor', async () => {
    stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true }, attachTo: document.body });
    await flushPromises();
    await btn(w, '編輯').trigger('click');
    await flushPromises();
    const res = await axe.run(w.element, { rules: { 'color-contrast': { enabled: false } } });
    expect(res.violations.map((v) => v.id)).toEqual([]);
    w.unmount();
  });

  it('trims names before validating and saving', async () => {
    const f = stub();
    const w = mount(Panel, { props: { branchId: 1, isDirector: true } });
    await flushPromises();
    await btn(w, '新增範本').trigger('click');
    await w.find('input[placeholder^="例如"]').setValue('   ');
    await btn(w, '儲存').trigger('click');
    expect(w.text()).toContain('請填範本名稱');
    await w.find('input[placeholder^="例如"]').setValue('  某範本  ');
    await btn(w, '儲存').trigger('click');
    await flushPromises();
    expect(bodyOf(f, 'POST').title).toBe('某範本');
  });
});
