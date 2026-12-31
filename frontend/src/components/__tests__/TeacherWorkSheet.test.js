import { afterEach, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import AttendancePage from '../../pages/AttendancePage.vue';

const { getSession } = vi.hoisted(() => ({ getSession: vi.fn() }));
vi.mock('../../supabase', () => ({ supabase: { auth: { getSession } } }));
vi.mock('../../lib/adoptionTelemetry', () => ({ trackAdoptionEvent: vi.fn() }));

const root = '/api/v1/teacher-attendance/work-sheets';
const scope = { campus_id: 1, year_month: '2028-02', teacher_id: 12 };
const row = { date: '2028-02-29', start: '08:00', end: '12:30', reason: '整天缺卡', note: '' };
const result = (json, status = 200) => ({ ok: status < 300, status, json: async () => json });
const sheet = (version, entries = [row], latest = version) => result({
  ...scope, latest_version: latest,
  sheet: version ? { version, entries, saved_by: '合成主任', saved_at: '2028-02-29 15:00:00' } : null,
}, 200);
const token = { data: { session: { access_token: 'synthetic' } } };
const find = selector => document.querySelector(selector);
const button = label => [...document.querySelectorAll('button')].find(el => el.textContent.trim() === label);
const press = async label => { expect(button(label), label).toBeTruthy(); button(label).click(); await flushPromises(); };
const input = async (selector, value) => {
  const field = find(selector);
  field.value = value;
  field.dispatchEvent(new Event(field.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
  await flushPromises();
};
let page;
let writes;
async function open(handle = () => null, staff = [{ teacher_id: 12, name: '合成員工', version: 0 }]) {
  writes = [];
  getSession.mockReset().mockResolvedValue(token);
  localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 8, role: 'director' } }));
  vi.stubGlobal('fetch', vi.fn(async (url, options = {}) => {
    if (!url.startsWith(root)) return result({ data: [], current_page: 1, last_page: 1, total: 0 });
    if (options.method === 'POST') writes.push([url, JSON.parse(options.body)]);
    if (url.startsWith(root + '/staff?')) {
      return result({ campus_id: 1, campus_name: '東校', year_month: '2028-02',
        staff });
    }
    return handle(url, options) ?? sheet(0);
  }));
  page = mount(AttendancePage, {
    attachTo: document.body, props: { branchId: 1, userRole: 'director', userId: 8 },
    global: { stubs: { TeacherMonthlyAttendance: true, TeacherAdjustModal: true, TeacherCorrectionRequests: true } },
  });
  await flushPromises();
  await page.findAll('[role="tab"]').find(t => t.text() === '老師打卡').trigger('mousedown', { button: 0 });
  await flushPromises();
  await page.get('[aria-label="選擇匯出月份"]').setValue(scope.year_month);
  await flushPromises();
  expect(page.find('a[download="缺卡工時核對表-2028-02.csv"]').exists()).toBe(true);
  await press('線上填寫核對表');
  expect(document.body.textContent).toContain('東校');
  if (staff.length) await input('#work-sheet-staff', '12');
}

afterEach(() => {
  page?.unmount();
  document.body.innerHTML = '';
  localStorage.clear();
  vi.unstubAllGlobals();
});

it('saves only this employee and month without a punch and blocks repeated submits', async () => {
  await open((url, opts) => opts.method === 'POST' ? sheet(1) : null);
  expect(find('[role="dialog"]').textContent).toContain('不會更動打卡或薪資');
  await input('#work-date-0', row.date);
  await input('#work-start-0', row.start);
  await input('#work-end-0', row.end);
  await input('#work-reason-0', row.reason);
  const save = button('儲存新版');
  save.click();
  save.click();
  await flushPromises();
  expect(writes).toEqual([[root, { ...scope, base_version: 0, entries: [row] }]]);
  expect(document.body.textContent).toContain('已儲存第 1 版');
  expect(button('儲存新版').disabled).toBe(true);
});

it('views an earlier version without changing the current draft or writing the old revision', async () => {
  await open(url => url.includes('version=1') ? sheet(1, [{ ...row, reason: '第一版' }], 2) : sheet(2));
  await input('#work-note-0', '草稿');
  await press('查看前一版');
  expect(find('#work-reason-0').value).toBe('第一版');
  expect(find('#work-reason-0').disabled || find('#work-reason-0').readOnly).toBe(true);
  expect(button('儲存新版').disabled).toBe(true);
  await press('回到編輯');
  expect(find('#work-note-0').value).toBe('草稿');
  expect(writes).toHaveLength(0);
});

it('rejects overlapping intervals, keeps a failed save, and never retries a conflict over a newer version', async () => {
  await open((url, opts) => opts.method === 'POST'
    ? result({ latest_version: 2 }, writes.length === 1 ? 503 : 409)
    : url.includes('version=2') ? sheet(2, [{ ...row, note: '另一位已儲存' }]) : sheet(1));
  await press('新增時段');
  for (const [field, value] of Object.entries(row)) await input('#work-' + field + '-1', value);
  await press('儲存新版');
  expect(find('[role="dialog"]').textContent).toContain('重疊');
  expect(writes).toHaveLength(0);
  await input('#work-start-1', '13:00');
  await input('#work-end-1', '18:00');
  await press('儲存新版');
  expect(find('#work-start-1').value).toBe('13:00');
  await press('儲存新版');
  expect(writes).toHaveLength(2);
  expect(button('儲存新版').disabled).toBe(true);
  expect(find('#work-sheet-staff').selectedOptions[0].textContent).toContain('共 2 版');
  await press('查看新版');
  expect(find('#work-note-0').value).toBe('另一位已儲存');
  await press('回到編輯');
  expect(find('#work-start-1').value).toBe('13:00');
  expect(button('儲存新版').disabled).toBe(true);
});

it('keeps the withdrawn base distinct from a newer submission in another tab', async () => {
  await open((url, opts) => opts.method === 'POST' ? result({ latest_version: 3 }, 409)
    : url.includes('version=3') ? sheet(3) : result({
      ...scope, latest_version: 2, sheet: { version: 2, entries: [], withdrawn: true },
    }));
  for (const [field, value] of Object.entries(row)) await input('#work-' + field + '-0', value);
  await press('儲存新版');
  expect(find('#work-sheet-staff').selectedOptions[0].textContent).toContain('共 3 版');
  expect(find('[role="alert"]').textContent).toContain('已有其他人儲存第 3 版');
  expect(find('[role="dialog"]').textContent).not.toContain('本月核對表已撤回');
  await press('查看新版');
  expect(find('[role="dialog"]').textContent).toContain('唯讀 · 第 3 版');
  await press('回到編輯');
  expect(find('#work-reason-0').value).toBe(row.reason);
  expect(button('儲存新版').disabled).toBe(true);
});

it.each(['signed out', 'expired'])('preserves a draft and stops submission when the login is %s', async state => {
  await open((url, opts) => opts.method === 'POST' ? result({}, 401) : sheet(1));
  await input('#work-note-0', '剛核對的時間');
  if (state === 'signed out') getSession.mockResolvedValueOnce({ data: { session: null } });
  await press('儲存新版');
  expect(find('#work-note-0').value).toBe('剛核對的時間');
  expect(find('[role="alert"]').textContent).toContain('重新登入');
  expect(button('儲存新版').disabled).toBe(true);
  await press('儲存新版');
  expect(writes).toHaveLength(state === 'signed out' ? 0 : 1);
});

it('returns to the local draft if login expires while comparing a newer version', async () => {
  await open((url, opts) => opts.method === 'POST' ? result({ latest_version: 3 }, 409)
    : url.includes('version=3') ? result({}, 401) : sheet(2));
  await input('#work-note-0', '還沒送出的內容');
  await press('儲存新版');
  await press('查看新版');
  expect(find('#work-note-0').value).toBe('還沒送出的內容');
  expect(find('[role="alert"]').textContent).toContain('重新登入');
  expect(button('查看新版')).toBeUndefined();
  expect(button('儲存新版').disabled).toBe(true);
});

it.each([403, 404])('keeps a draft and asks to reselect the person instead of retrying a rejected save (%s)', async status => {
  await open((url, opts) => opts.method === 'POST' ? result({}, status) : sheet(1));
  await input('#work-note-0', '送出前帳號已重新連結');
  await press('儲存新版');
  expect(find('#work-note-0').value).toBe('送出前帳號已重新連結');
  expect(find('[role="dialog"]').textContent).toContain('重新選擇員工');
  expect(button('儲存新版').disabled).toBe(true);
  expect(writes).toHaveLength(1);
});

it('opens the linked director history read-only, keeping its version numbers separate from the draft', async () => {
  const history = [];
  await open(url => {
    if (!url.includes('director_history=1')) return sheet(1);
    history.push(url);
    const v = url.includes('version=1') ? 1 : 2;
    return result({ ...scope, director_history: true, latest_version: 2,
      sheet: { version: v, entries: [{ ...row, note: '主任舊表' + v }] } });
  }, [{ teacher_id: 12, name: '合成員工', version: 1, has_director_history: true }]);
  await input('#work-note-0', '這次修改');
  await press('查看主任帳號舊表');
  expect(find('#work-note-0').value).toBe('主任舊表2');
  expect(button('儲存新版').disabled).toBe(true);
  await press('查看前一版');
  expect(find('#work-note-0').value).toBe('主任舊表1');
  await press('查看下一版');
  await press('回到編輯');
  expect(find('#work-note-0').value).toBe('這次修改');
  expect(button('儲存新版').disabled).toBe(false);
  expect(find('#work-sheet-staff').selectedOptions[0].textContent).toContain('共 1 版');
  expect(history).toHaveLength(3);
  expect(writes).toHaveLength(0);
});

it('requires confirmation for the selected employee, keeps past work and can file again after a withdrawal', async () => {
  await open((url, opts) => {
    if (opts.method === 'POST' && writes.length === 1) {
      return result({ ...scope, latest_version: 2,
        sheet: { version: 2, entries: [], withdrawn: true, saved_by: '合成主任', saved_at: '2028-02-29 16:30:00' } });
    }
    if (opts.method === 'POST') return sheet(3);
    return url.includes('version=1') ? sheet(1, [row], 2) : sheet(1);
  });
  await press('撤回本月核對表');
  expect(find('[role="alertdialog"]').textContent).toContain('合成員工');
  expect(find('[role="alertdialog"]').textContent).toContain(scope.year_month);
  await press('取消');
  expect(writes).toHaveLength(0);
  await press('撤回本月核對表');
  await press('確認撤回');
  expect(writes).toEqual([[root, { ...scope, base_version: 1, withdraw: true, entries: [] }]]);
  expect(find('[role="dialog"]').textContent).toContain('已撤回');
  expect(find('#work-sheet-staff').selectedOptions[0].textContent).toContain('共 2 版');
  expect(find('#work-date-0').value).toBe('');
  expect(button('儲存新版').disabled).toBe(true);
  expect(button('撤回本月核對表')).toBeUndefined();
  await press('查看前一版');
  expect(find('#work-reason-0').value).toBe(row.reason);
  await press('回到編輯');
  for (const [field, value] of Object.entries(row)) await input('#work-' + field + '-0', value);
  await press('儲存新版');
  expect(writes[1]).toEqual([root, { ...scope, base_version: 2, entries: [row] }]);
  expect(find('[role="dialog"]').textContent).toContain('已儲存第 3 版');
});

it('does not treat an invalid empty response as a withdrawn version', async () => {
  await open(() => sheet(2, []));
  expect(find('#work-date-0')).toBeNull();
  expect(button('儲存新版').disabled).toBe(true);
  expect(writes).toHaveLength(0);
});

it('keeps a campus with no eligible employees read-only and suggests what to check', async () => {
  await open(() => null, []);
  expect(find('[role="dialog"]').textContent).toContain('請確認分校與員工名單');
  expect(button('儲存新版').disabled).toBe(true);
  expect(find('#work-sheet-staff')).toBeNull();
  expect(writes).toHaveLength(0);
});

it('keeps namesakes distinguishable without displaying account details for everyone', async () => {
  await open(() => null, [
    { teacher_id: 12, name: '同名員工', version: 0 },
    { teacher_id: 13, name: '同名員工', version: 0 },
    { teacher_id: 14, name: '另位員工', version: 0 },
  ]);
  const labels = [...find('#work-sheet-staff').options].slice(1).map(option => option.textContent.trim());
  expect(new Set(labels).size).toBe(3);
  expect(labels[2]).toBe('另位員工');
  expect(writes).toHaveLength(0);
});

it('keeps an out-of-scope response off screen, then retries only the selected employee', async () => {
  const requested = [];
  await open(url => {
    requested.push(url);
    if (requested.length === 1) return result({ ...scope, teacher_id: 99, latest_version: 1,
      sheet: { version: 1, entries: [{ ...row, note: '其他人的紀錄' }] } });
    if (requested.length === 2) return result({ ...scope, campus_id: 2, latest_version: 0, sheet: null });
    return sheet(1);
  });
  expect(find('#work-note-0')).toBeNull();
  expect(button('儲存新版').disabled).toBe(true);
  await press('重新載入');
  expect(find('#work-note-0')).toBeNull();
  await press('重新載入');
  expect(find('#work-reason-0').value).toBe(row.reason);
  expect(requested).toEqual(Array(3).fill(root + '?' + new URLSearchParams(scope)));
  expect(writes).toHaveLength(0);
});

it.each(['campus', 'tab owner'])('sends nothing after a %s change during session lookup', async kind => {
  await open(() => sheet(1));
  await input('#work-note-0', '留在原分校');
  let release;
  getSession.mockImplementationOnce(() => new Promise(resolve => { release = resolve; }));
  button('儲存新版').click();
  await flushPromises();
  if (kind === 'campus') await page.setProps({ branchId: 2 });
  else localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 9, role: 'director' } }));
  release(token);
  await flushPromises();
  expect(writes).toHaveLength(0);
  expect(find('#work-note-0')).toBeNull();
});
