import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, shallowMount } from '@vue/test-utils';
import { Alert } from '../ui/alert';
import { getPageSnapshot } from '../../lib/pageDiagnostics';
import { installUiRecorder, getRecentClicks, resetUiRecorderForTest } from '../../lib/recentApiFailures';

const { getSession, from } = vi.hoisted(() => ({ getSession: vi.fn(), from: vi.fn() }));
vi.mock('../../supabase', () => ({ supabase: { auth: { getSession }, from } }));
import StudentsList from '../../pages/StudentsList.vue';

const response = (body, status = 200) => ({ ok: status >= 200 && status < 300, status, json: async () => body });
const students = (count, offset = 0) => Array.from({ length: count }, (_, index) => ({
  id: offset + index + 1, name: `學生${offset + index + 1}`, grade: 'J1', status: 'active', RFID: `card-${offset + index + 1}`,
}));
const query = (data) => {
  const result = { select: vi.fn(() => result), eq: vi.fn(() => result), order: vi.fn(() => Promise.resolve({ data, error: null })) };
  return result;
};
const mountStudents = (attachTo) => shallowMount(StudentsList, { attachTo, props: { branchId: 11 }, global: { stubs: {
  Alert, AtFilterBar: { template: '<div><slot /></div>' },
}, renderStubDefaultSlot: true } });

describe('StudentsList complete paginated loading (#4490)', () => {
  let wrapper;
  beforeEach(() => {
    vi.clearAllMocks();
    getSession.mockResolvedValue({ data: { session: { access_token: 'synthetic-token' } } });
    from.mockImplementation(() => query(students(1, 9000)));
    vi.spyOn(console, 'warn').mockImplementation(() => {});
  });
  afterEach(() => { wrapper?.unmount(); vi.useRealTimers(); vi.restoreAllMocks(); vi.unstubAllGlobals(); });

  it.each([0, 1, 500, 501, 1001])('loads every matching student for %i rows with bounded, authenticated pages', async (count) => {
    const fixture = students(count);
    const calls = [];
    vi.stubGlobal('fetch', vi.fn(async (input, init) => {
      const url = new URL(String(input), 'https://fixture.invalid');
      if (url.pathname === '/api/v1/students') {
        if (url.searchParams.get('per_page') === '1') return response({ total: count });
        calls.push({ url, headers: new Headers(init.headers) });
        const page = Number(url.searchParams.get('page') || 1);
        return response({ data: fixture.slice((page - 1) * 500, page * 500), total: count, last_page: Math.max(1, Math.ceil(count / 500)) });
      }
      return response({ data: [] });
    }));
    wrapper = mountStudents();
    await flushPromises();
    const rows = wrapper.findAll('[data-testid="student-row"]');
    expect(rows).toHaveLength(count);
    if (count) expect(rows.at(-1).text()).toContain(`學生${count}`);
    expect(calls).toHaveLength(Math.max(1, Math.ceil(count / 500)));
    for (const { url, headers } of calls) {
      expect(url.searchParams.get('branch_id')).toBe('11');
      expect(url.searchParams.get('status')).toBe('active');
      expect(url.searchParams.get('per_page')).toBe('500');
      expect(headers.get('Authorization')).toBe('Bearer synthetic-token');
    }
    expect(from).not.toHaveBeenCalledWith('students');
  });

  it.each(['later page unavailable', 'page budget exceeded', 'malformed first page'])('shows a recoverable error for %s without accepting fallback rows', async (failure) => {
    vi.stubGlobal('fetch', vi.fn(async (input) => {
      const url = new URL(String(input), 'https://fixture.invalid');
      if (url.pathname !== '/api/v1/students') return response({ data: [] });
      if (url.searchParams.get('per_page') === '1') return response({ total: 501 });
      if (failure === 'malformed first page') return response({ data: {} });
      if (url.searchParams.get('page') === '2') return response({}, 503);
      return response({ data: students(500), total: failure === 'page budget exceeded' ? 25001 : 501, last_page: failure === 'page budget exceeded' ? 51 : 2 });
    }));
    wrapper = mountStudents();
    await flushPromises();
    expect(wrapper.find('.students-list-state--error').text()).toContain('學生清單暫時無法載入');
    expect(wrapper.findAll('[data-testid="student-row"]')).toHaveLength(0);
    expect(from).not.toHaveBeenCalledWith('students');
  });

  it('keeps same-name students and cards distinct on fallback without a second unfiltered roster lookup', async () => {
    const twins = students(2).map(s => ({ ...s, name: '同名測試', branch_id: 11 }));
    from.mockReturnValue(query(twins));
    let lookups = 0;
    vi.stubGlobal('fetch', vi.fn(async input => {
      const url = new URL(String(input), 'https://fixture.invalid');
      if (url.pathname !== '/api/v1/students') return response({ data: [] });
      if (url.searchParams.get('per_page') === '1') return response({ total: 2 });
      return ++lookups === 1 ? response({}, 503) : response({ data: twins });
    }));
    wrapper = mountStudents();
    await flushPromises();
    expect(from).toHaveBeenCalledWith('students');
    expect(wrapper.vm.students.map(s => [s.id, s._laravelId, s.rfid])).toEqual([
      [1, 1, 'card-1'], [2, 2, 'card-2'],
    ]);
    expect(lookups).toBe(1);
  });

  it('reports only the single currently expanded student ID and forgets closed or unavailable rows', async () => {
    const fixture = students(2).map(s => ({ ...s, branch_id: 11, name: '同名測試', phone: 'private', notes: 'private' }));
    vi.stubGlobal('fetch', vi.fn(async input => {
      const url = new URL(String(input), 'https://fixture.invalid');
      return response({ data: url.pathname === '/api/v1/students' ? fixture : [], total: 2, last_page: 1 });
    }));
    installUiRecorder();
    resetUiRecorderForTest();
    wrapper = mountStudents(document.body);
    await flushPromises();
    const snapshot = () => getPageSnapshot('students');
    expect(snapshot()).toBeNull();
    const rows = wrapper.findAll('[data-testid="student-row"]');
    const toggle = rows[0].find('[data-testid="student-row-toggle"]');
    expect(toggle.attributes('aria-label')).toContain('同名測試');
    await toggle.trigger('click');
    await flushPromises();
    expect(getRecentClicks()).toEqual([]);
    expect(snapshot()).toEqual({ studentId: 1 });
    await rows[1].trigger('click');
    await flushPromises();
    expect(snapshot()).toEqual({ studentId: 2 });
    await rows[1].trigger('click');
    expect(snapshot()).toBeNull();
    wrapper.vm.expandedId = 2;
    for (const flag of ['studentsLoading', 'showSchoolMerge', 'showStudentModal']) {
      wrapper.vm[flag] = true;
      expect(snapshot()).toBeNull();
      wrapper.vm[flag] = false;
    }
    wrapper.vm.studentsPageActive = false;
    expect(snapshot()).toBeNull();
    wrapper.vm.studentsPageActive = true;
    wrapper.vm.studentsLoadError = '暫時無法讀取';
    expect(snapshot()).toBeNull();
    wrapper.vm.studentsLoadError = '';
    expect(snapshot()).toEqual({ studentId: 2 });
    wrapper.vm.timelineStudent = wrapper.vm.students[0];
    expect(snapshot()).toEqual({ studentId: 1 });
    wrapper.vm.timelineStudent = null;
    wrapper.vm.showStudentModal = true;
    wrapper.vm.editingStudentId = 1;
    expect(snapshot()).toEqual({ studentId: 1 });
    wrapper.vm.pairingStudent = wrapper.vm.students[0];
    expect(snapshot()).toBeNull();
    wrapper.vm.pairingStudent = null;
    wrapper.vm.showStudentModal = false;
    for (const invalid of [0, -1, '02', '2', [2], 1.1, ' ', 2 ** 53]) {
      wrapper.vm.expandedId = invalid;
      expect(snapshot()).toBeNull();
    }
    wrapper.vm.expandedId = 2;
    wrapper.vm.students.push({ ...wrapper.vm.students[1] });
    expect(snapshot()).toBeNull();
    wrapper.vm.students.pop();
    wrapper.vm.students[1].branch_id = 12;
    expect(snapshot()).toBeNull();
    wrapper.vm.students = [];
    expect(snapshot()).toBeNull();
    wrapper.vm.students = fixture;
    expect(snapshot()).toEqual({ studentId: 2 });
    wrapper.unmount();
    wrapper = null;
    expect(snapshot()).toBeNull();
  });

  it('keeps names in student selectors accessible but out of recorded clicks', async () => {
    installUiRecorder();
    resetUiRecorderForTest();
    vi.stubGlobal('fetch', vi.fn(async () => response({ data: [], total: 0, last_page: 1 })));
    wrapper = mount(StudentsList, { props: { branchId: 11 }, attachTo: document.body });
    await flushPromises();
    wrapper.vm.identityStudents = [{ student_id: 4, name: '關聯測試', campus_name: '測試校區' }];
    wrapper.vm.showIdentityModal = true;
    await flushPromises();
    const candidate = wrapper.find('.identity-candidate');
    expect(candidate.text()).toContain('關聯測試');
    await candidate.trigger('click');
    expect(wrapper.vm.selectedIdentityStudentIds).toContain(4);
    wrapper.vm.showIdentityModal = false;
    wrapper.vm.gradePromotionRows = [{ student_id: 5, name: '升級測試', actionable: true, current_grade: 'J1', next_grade: 'J2' }];
    wrapper.vm.showGradePromotion = true;
    await flushPromises();
    const checkbox = document.querySelector('[aria-label="選取 升級測試"]');
    expect(checkbox).toBeTruthy();
    checkbox.click();
    await flushPromises();
    expect(wrapper.vm.gradePromotionExcluded.has(5)).toBe(true);
    expect(getRecentClicks()).toEqual([]);
  });

  it('refuses an ambiguous full fallback page instead of presenting its first 500 rows as complete', async () => {
    const fallback = query(students(500));
    from.mockReturnValue(fallback);
    vi.stubGlobal('fetch', vi.fn(async (input) => {
      const url = new URL(String(input), 'https://fixture.invalid');
      if (url.pathname === '/api/v1/students' && url.searchParams.get('per_page') === '1') return response({ total: 501 });
      return url.pathname === '/api/v1/students' ? response({}, 503) : response({ data: [] });
    }));
    wrapper = mountStudents();
    await flushPromises();
    expect(fallback.eq).toHaveBeenCalledWith('per_page', 500);
    expect(wrapper.find('.students-list-state--error').exists()).toBe(true);
    expect(wrapper.findAll('[data-testid="student-row"]')).toHaveLength(0);
  });

  it('retains school search and grade filters on every page after changing filters', async () => {
    const calls = [];
    vi.stubGlobal('fetch', vi.fn(async (input) => {
      const url = new URL(String(input), 'https://fixture.invalid');
      if (url.pathname !== '/api/v1/students') return response({ data: [] });
      if (url.searchParams.get('per_page') === '1') return response({ total: 501 });
      calls.push(url);
      const page = Number(url.searchParams.get('page') || 1);
      return response({ data: students(page === 1 ? 500 : 1, (page - 1) * 500), total: 501, last_page: 2 });
    }));
    wrapper = mountStudents();
    await flushPromises();
    vi.useFakeTimers();
    await wrapper.find('#students-name-filter').setValue('光華');
    await wrapper.find('#students-grade-filter').setValue('J1');
    await flushPromises();
    let filteredCalls = calls.filter(url => url.searchParams.get('class_id') === '7');
    expect(filteredCalls.map(url => url.searchParams.get('page'))).toEqual(['1', '2']);
    // Grade refreshes immediately; search also schedules its existing 300 ms
    // refresh. Control that clock so coverage/slow rendering cannot race this assertion.
    await vi.advanceTimersByTimeAsync(300);
    await flushPromises();
    filteredCalls = calls.filter(url => url.searchParams.get('class_id') === '7');
    expect(filteredCalls.map(url => url.searchParams.get('page'))).toEqual(['1', '2', '1', '2']);
    expect(wrapper.findAll('[data-testid="student-row"]')).toHaveLength(501);
    for (const url of filteredCalls) {
      expect(url.searchParams.get('search')).toBe('光華');
      expect(url.searchParams.get('branch_id')).toBe('11');
      expect(url.searchParams.get('status')).toBe('active');
    }
  });

  it('drops old student actions while the new campus is pending, after a failed load and on a late selection', async () => {
    let finish;
    vi.stubGlobal('fetch', vi.fn(async input => {
      const url = new URL(String(input), 'https://fixture.invalid');
      if (url.pathname !== '/api/v1/students') return response({ data: [] });
      if (url.searchParams.get('per_page') === '1') return response({ total: 1 });
      if (url.searchParams.get('branch_id') === '12') return new Promise(resolve => { finish = resolve; });
      return response({ data: [{ ...students(1)[0], branch_id: 11 }], total: 1, last_page: 1 });
    }));
    wrapper = mountStudents(); await flushPromises();
    const vm = wrapper.vm;
    const previous = vm.students[0];
    vm.runStudentMenu('timeline', { ...previous });
    expect(vm.timelineStudent).toBeNull();
    previous.branch_id = 12;
    vm.runStudentMenu('timeline', previous);
    expect(vm.timelineStudent).toBeNull();
    previous.branch_id = 11;
    vm.runStudentMenu('timeline', previous);
    expect(vm.timelineStudent.id).toBe(previous.id);
    vm.selectedStudentIds = [previous.id];
    vm.expandedId = previous.id;
    await wrapper.setProps({ branchId: 12 }); await flushPromises();
    expect(finish).toBeTypeOf('function');
    expect(wrapper.findAll('[data-testid="student-row"]')).toHaveLength(0);
    expect(vm.selectedStudentIds).toEqual([]);
    expect(vm.expandedId).toBeNull();
    expect(vm.timelineStudent).toBeNull();
    vm.runStudentMenu('timeline', previous);
    expect(vm.timelineStudent).toBeNull();
    finish(response({ data: null })); await flushPromises();
    expect(vm.studentsLoadError).toBeTruthy();
    expect(vm.students).toEqual([]);
    expect(wrapper.findAll('[data-testid="student-row"]')).toHaveLength(0);
  });

  it('keeps the new branch list when an old branch later finishes its remaining page', async () => {
    let finishOldPage;
    vi.stubGlobal('fetch', vi.fn(async (input) => {
      const url = new URL(String(input), 'https://fixture.invalid');
      if (url.pathname !== '/api/v1/students') return response({ data: [] });
      if (url.searchParams.get('per_page') === '1') return response({ total: 501 });
      if (url.searchParams.get('branch_id') === '12') return response({ data: [{ id: 7001, name: '新分校學生', status: 'active' }], total: 1, last_page: 1 });
      if (url.searchParams.get('page') === '2') return new Promise(resolve => { finishOldPage = resolve; });
      return response({ data: students(500), total: 501, last_page: 2 });
    }));
    wrapper = mountStudents();
    await flushPromises();
    expect(finishOldPage).toBeTypeOf('function');
    await wrapper.setProps({ branchId: 12 });
    await flushPromises();
    expect(wrapper.findAll('[data-testid="student-row"]')).toHaveLength(1);
    expect(wrapper.find('[data-testid="student-row"]').text()).toContain('新分校學生');
    finishOldPage(response({ data: students(1, 500), total: 501, last_page: 2 }));
    await flushPromises();
    expect(wrapper.findAll('[data-testid="student-row"]')).toHaveLength(1);
    expect(wrapper.find('[data-testid="student-row"]').text()).toContain('新分校學生');
  });
});
