import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
const ITEMS = [
  { type: 'attendance', id: 3, date: '2026-10-15', subject: '數學', attendance: '缺席' },
  { type: 'assessment', id: 2, date: '2026-10-08', subject: '英文', title: '單元檢測', score: 80, max_score: 100 },
  { type: 'evaluation', id: 1, date: '2026-10-01', subject: '數學', attendance: '到班', approval_status: 'approved', homework_status: '完成', next_week_scope: '第三章', progress: '完成第二單元', content: '分數應用題', has_substantive_progress: true },
  { type: 'exam_score', id: 8, date: '2026-09-30', subject: '數學', title: '期中考', score: 0, max_score: 100, is_absent: false },
  { type: 'exam_score', id: 9, date: '2026-09-20', subject: '英文', title: '第一次段考', score: null, max_score: 100, is_absent: true },
];
vi.mock('../../lib/authedFetch', () => ({ authedFetch: vi.fn() }));
vi.mock('../../lib/sessionDates', () => ({ ymdInTaipei: () => '2026-11-10' }));
import { authedFetch } from '../../lib/authedFetch';
import StudentLearningTimeline from '../students/StudentLearningTimeline.vue';
import StudentLearningPlanGantt from '../students/StudentLearningPlanGantt.vue';
const response = body => ({ ok: true, json: async () => body });
const wrappers = [];
const profile = () => { const w = mount(StudentLearningTimeline, { props: { show: true, studentId: 1, studentName: '合成學生' }, global: { stubs: { DialogContent: { template: '<section><slot /></section>' } } } }); wrappers.push(w); return w; };
const tab = (w, text) => w.findAll('[role="tab"]').find(x => x.text() === text);
const activate = async (w, text) => { await tab(w, text).trigger('mousedown', { button: 0 }); await flushPromises(); };
beforeEach(() => {
  authedFetch.mockReset(); authedFetch.mockImplementation(async url => response(url.endsWith('/exam-periods')
    ? { data: [{ id: 1, label: '第二次段考', start_date: '2026-11-20', end_date: '2026-11-21' }] }
    : { items: ITEMS, coverage: { limit_per_source: 300, capped_sources: [] } }));
});
afterEach(() => { wrappers.splice(0).forEach(w => w.unmount()); });
describe('student learning profile (#4970 step3a)', () => {
  it.each([['director', true], ['super_admin', true], ['teacher', false], ['', false]])('passes only template manager roles to the plan (%s)', async (userRole, allowed) => {
    const w = profile();
    await w.setProps({ userRole, branchId: 9 }); await flushPromises();
    await activate(w, '學習計畫');
    expect(w.getComponent(StudentLearningPlanGantt).props('canManageTemplates')).toBe(allowed);
  });

  it('summarises the current subject in the existing progress card without fetching again or mixing dates', async () => {
    const sign = { type: 'attendance', date: '2026-11-09', attended: true, subject: '數學' };
    const items = [{ ...sign, id: 1 }, { ...sign, id: 2, subject: '英文', attended: false },
      { ...sign, id: 3, session_status: 'cancelled', attended: false }];
    const plan = { status: 'active', course_subject: '數學', units: [{}, {}], percent_done: 50, units_behind: 1 };
    const plans = [{ ...plan, id: 1 }, { ...plan, id: 2, course_subject: '英文', percent_done: 100, units_behind: 0 }];
    authedFetch.mockImplementation(async url => response(url.endsWith('/learning-timeline') ? { items }
      : { data: url.endsWith('/learning-plans') ? plans : url.includes('archived') ? [{ ...plan, id: 3, status: 'archived' }] : [] }));
    const w = profile(); await w.setProps({ userRole: 'teacher' }); await flushPromises();
    const summary = () => w.find('[data-testid="overview-progress"]');
    expect(summary().text()).toContain('計畫完成 75%');
    expect(summary().text()).toContain('落後 1 個單元');
    expect(summary().text()).toContain('我的課本月出席 1/2 堂');
    await w.get('[aria-label="科目"]').setValue('數學');
    expect(summary().text()).toContain('計畫完成 50%');
    expect(summary().text()).toContain('我的課本月出席 1/1 堂');
    await w.get('[aria-label="結束日期"]').setValue('2026-10-01');
    expect(summary().exists()).toBe(false);
    await w.get('[aria-label="結束日期"]').setValue('');
    await w.get('[aria-label="科目"]').setValue('英文');
    expect(summary().text()).toContain('計畫完成 100%');
    expect(summary().text()).not.toContain('落後');
    expect(summary().text()).toContain('出席 0/1 堂');
    expect(authedFetch).toHaveBeenCalledTimes(4);
  });
  it('does not show fabricated totals for a cut-off month or a missing plan', async () => {
    const items = [{ type: 'evaluation', id: 1, date: '2026-11-04', attended: true }];
    authedFetch.mockImplementation(async url => response(url.endsWith('/learning-timeline')
      ? { items, coverage: { limit_per_source: 300, capped_sources: ['evaluation'] } } : { data: [] }));
    const w = profile(); await flushPromises();
    expect(w.find('[data-testid="overview-progress"]').exists()).toBe(false);
    expect(w.text()).toContain('較早紀錄未包含');
  });
  it('applies both date limits before choosing the latest check and uses the actual Taipei teaching day', async () => {
    const check = { type: 'evaluation', subject: '數學', course_id: 10, checked_text: '通分', check_of_record_id: 2 };
    const items = [
      { ...check, id: 3, date: '2026-10-01', check_result: 'independent', checked_remedy: '舊做法' },
      { ...check, id: 4, date: '2026-10-02', check_result: 'hinted' },
      { ...check, id: 5, date: '2026-10-03', check_result: 'independent', checked_remedy: '後來的做法' },
    ];
    const plans = [{ id: 1, student_class_id: 10, title: '第一冊', units: [
      { title: '公因數', completed_at: '2026-10-01T15:00:00Z', completed_on: '2026-10-01' },
      { title: '公倍數', completed_at: '2026-10-01T16:00:00Z', completed_on: '2026-10-02' },
    ] }];
    authedFetch.mockImplementation(async url => response(url.endsWith('/learning-timeline') ? { items }
      : { data: url.endsWith('/learning-plans') ? plans : [] }));
    const w = profile(); await flushPromises();
    const mastery = () => w.get('[data-testid="mastery"]').text();
    await w.get('[aria-label="起始日期"]').setValue('2026-10-02');
    await w.get('[aria-label="結束日期"]').setValue('2026-10-02');
    expect(mastery()).toContain('10/02 · 通分（需要提示）');
    expect(mastery()).not.toContain('做法');
    expect(mastery()).toContain('公倍數');
    expect(mastery()).not.toContain('公因數');
    await w.get('[aria-label="結束日期"]').setValue('');
    expect(mastery()).toContain('後來的做法');
    expect(mastery()).not.toContain('舊做法');
  });
  it('uses the course, even without a lesson, for taught units and the next exam across all plans', async () => {
    const plan = { plan_start: '2026-09-01', plan_end: '2027-01-12', title: '第一冊' };
    const plans = [
      { ...plan, id: 1, student_class_id: 7, course_subject: '理化', units: [{ title: '原子', completed_at: '2026-10-03' }, { title: '分子' }] },
      { ...plan, id: 2, student_class_id: 10, units: [{ title: '整數', completed_at: '2026-10-03' }, { title: '分數' }] },
    ];
    authedFetch.mockImplementation(async url => response(url.endsWith('/learning-timeline')
      ? { items: [{ ...ITEMS[2], course_id: 10 }] }
      : { data: url.endsWith('/learning-plans') ? plans : url.endsWith('/exam-periods')
        ? [{ seq: 1, start_date: '2026-11-13', end_date: '2026-11-15', label: '段考' }] : [] }));
    const w = profile(); await flushPromises();
    const select = w.get('[data-testid="timeline-subject"]');
    await select.setValue('數學');
    expect(w.text()).not.toContain('原子');
    expect(w.get('[data-testid="before-exam"]').text()).toBe('考前還沒教完第一冊：分數');
    expect(select.text()).toContain('理化');
    await select.setValue('理化');
    expect(w.text()).toContain('原子');
    expect(w.text()).not.toContain('整數');
    expect(w.get('[data-testid="before-exam"]').text()).toBe('考前還沒教完第一冊：分子');
    await select.setValue('');
    expect(w.text()).toContain('原子');
    expect(w.text()).toContain('整數');
  });
  it('shows real progress and school dates, then filters class history', async () => {
    const w = profile(); await flushPromises();
    expect(w.text()).toContain('學習檔案'); expect(w.text()).toContain('完成第二單元'); expect(w.text()).toContain('第二次段考');
    expect(w.findAll('[role="tab"]').map(x => x.text())).toContain('學習計畫'); await activate(w, '上課紀錄');
    expect(w.findAll('[data-testid="timeline-row"]').map(r => r.text().slice(0, 10))).toEqual(['2026-10-15', '2026-10-01']);
    expect(w.text()).toContain('分數應用題'); await w.get('[aria-label="結束日期"]').setValue('2026-10-02');
    expect(w.findAll('[data-testid="timeline-row"]')).toHaveLength(1);
    await w.get('[data-testid="timeline-subject"]').setValue('英文'); expect(w.text()).toContain('尚無');
  });
  it('distinguishes zero points from absence and shows both score sources', async () => {
    const w = profile(); await flushPromises(); await activate(w, '成績');
    expect(w.get('[data-testid="exam-transcript"]').findAll('td').map(c => c.text())).toEqual(expect.arrayContaining(['0', '缺考', '—']));
    expect(w.findAll('[data-testid="timeline-row"]')).toHaveLength(1); expect(w.text()).toContain('單元檢測'); expect(w.text()).toContain('第一次');
  });
  it('keeps navigation before the filters and restores the selected subject after the unfiltered plan', async () => {
    const w = profile(); await flushPromises();
    const subject = '[data-testid="timeline-subject"]';
    const tabs = w.get('[data-testid="profile-tabs"]').element;
    expect(tabs.compareDocumentPosition(w.get(subject).element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    await w.get(subject).setValue('數學');
    await activate(w, '學習計畫');
    expect(w.find(subject).exists()).toBe(false);
    expect(w.find('[aria-label="起始日期"]').exists()).toBe(false);
    await activate(w, '成績');
    expect(w.get(subject).element.value).toBe('數學');
  });
  it('draws a 段考 trend only when a subject has two or more, as percent of full marks, and never mixes in 模考 or unit tests', async () => {
    const w = profile(); await flushPromises(); await activate(w, '成績');
    expect(w.find('[data-testid="score-trend"]').exists()).toBe(false);
    authedFetch.mockImplementation(async url => response(url.endsWith('/exam-periods') ? { data: [] } : { items: [
      { type: 'exam_score', id: 31, date: '2026-11-20', subject: '數學', title: '第二次段考', score: 45, max_score: 50 },
      { type: 'exam_score', id: 32, date: '2026-11-25', subject: '數學', title: '第一次模擬考', score: 10, max_score: 100 },
      { type: 'assessment', id: 30, date: '2026-10-20', subject: '數學', title: '單元檢測', score: 70, max_score: 100 }, ...ITEMS,
    ] }));
    const again = profile(); await flushPromises(); await activate(again, '成績');
    const chart = again.get('[data-testid="score-trend"]');
    expect(chart.get('svg').attributes('aria-label')).toContain('數學 最近 90 分');
    expect(chart.text()).toContain('↑90'); expect(chart.findAll('circle')).toHaveLength(2);
    expect(again.findAll('[data-testid="transcript-term"] summary').map(s => s.text())).toEqual(['上學期・115 學年', '上學期・115 學年・模考']);
  });
  it('orders two scores of the same day by id so the later one is the latest', async () => {
    authedFetch.mockImplementation(async url => response(url.endsWith('/exam-periods') ? { data: [] } : { items: [
      { type: 'exam_score', id: 41, date: '2026-11-20', subject: '數學', title: '第二張', score: 90, max_score: 100 },
      { type: 'exam_score', id: 40, date: '2026-11-20', subject: '數學', title: '第一張', score: 60, max_score: 100 },
    ] }));
    const w = profile(); await flushPromises(); await activate(w, '成績');
    expect(w.get('[data-testid="score-trend"] svg').attributes('aria-label')).toContain('數學 最近 90 分');
    expect(w.get('[data-testid="score-trend"]').text()).toContain('↑30');
  });
  it('writes a report for one subject: one skippable question when nothing says how the child works, text kept across tabs', async () => {
    const writeText = vi.fn(async () => {}); vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } });
    const w = profile(); await flushPromises(); await activate(w, '報告');
    const button = (text) => w.get('[data-testid="diagnosis-report"]').findAll('button').find(b => b.text() === text);
    await button('數學').trigger('click'); await button('產生報告').trigger('click');
    expect(w.get('[data-testid="report-question"]').findAll('button')).toHaveLength(3);
    await button('略過').trigger('click'); await flushPromises();
    const box = () => w.get('[data-testid="diagnosis-report"] textarea');
    expect(box().element.value).toContain('合成學生｜數學 學習診斷（2026-11-10）'); expect(box().element.value).toContain('能不能自己起手：下次課確認。');
    await box().setValue('老師改過的內容'); await activate(w, '成績'); await activate(w, '報告');
    expect(box().element.value).toBe('老師改過的內容');
    await button('複製').trigger('click'); await flushPromises();
    expect(writeText).toHaveBeenCalledWith('老師改過的內容'); expect(w.text()).toContain('已複製');
    expect(authedFetch.mock.calls.every(([, o]) => !o?.method || o.method === 'GET')).toBe(true); // nothing is saved or sent
    writeText.mockRejectedValue(new Error('blocked')); document.execCommand = vi.fn(() => false);
    await button('複製').trigger('click'); await flushPromises(); expect(w.text()).toContain('請長按文字自己複製');
    vi.unstubAllGlobals();
  });
  it('keeps one report per subject and drops them all with the next student', async () => {
    const w = profile(); await flushPromises(); await activate(w, '報告');
    const button = (text) => w.get('[data-testid="diagnosis-report"]').findAll('button').find(b => b.text() === text);
    const box = () => w.find('[data-testid="diagnosis-report"] textarea');
    await button('數學').trigger('click'); await button('產生報告').trigger('click'); await button('略過').trigger('click'); await box().setValue('數學的稿');
    await w.get('[data-testid="timeline-subject"]').setValue('英文'); expect(box().exists()).toBe(false);
    await w.get('[data-testid="timeline-subject"]').setValue('數學'); expect(box().element.value).toBe('數學的稿');
    await w.setProps({ studentId: 2, studentName: '另一位' }); await flushPromises(); await activate(w, '報告'); await button('數學').trigger('click');
    expect(box().exists()).toBe(false); expect(button('產生報告').exists()).toBe(true);
  });
  it('waits for plans and school dates, and says so when one failed', async () => {
    let finish; authedFetch.mockImplementation(async url => (url.includes('/learning-plans') ? { ok: false }
      : url.endsWith('/exam-periods') ? new Promise(r => { finish = () => r(response({ data: [] })); }) : response({ items: ITEMS })));
    const w = profile(); await flushPromises(); await activate(w, '報告');
    const report = w.get('[data-testid="diagnosis-report"]');
    await report.findAll('button').find(b => b.text() === '數學').trigger('click');
    const start = () => report.findAll('button').find(b => b.text() === '產生報告');
    expect(start().attributes('disabled')).toBeDefined();
    expect(report.text()).not.toContain('待審'); finish(); await flushPromises();
    expect(start().attributes('disabled')).toBeUndefined(); expect(report.text()).toContain('報告可能少一段');
  });
  it('keeps the latest system placeholder in history without replacing older real progress', async () => {
    authedFetch.mockImplementation(async url => response(url.endsWith('/exam-periods') ? { data: [] } : { items: [
      { type: 'evaluation', id: 20, date: '2026-10-20', content: '（系統自動核准）', approval_status: 'approved', has_substantive_progress: false }, ...ITEMS,
    ] }));
    const w = profile(); await flushPromises(); expect(w.text()).toContain('完成第二單元'); expect(w.text()).not.toContain('（系統自動核准）');
    await activate(w, '上課紀錄'); expect(w.text()).toContain('（系統自動核准）');
  });
  it('distinguishes submitted and reviewed assessments without giving school scores review badges', async () => {
    authedFetch.mockImplementation(async url => response(url.endsWith('/exam-periods') ? { data: [] } : { items: [
      { ...ITEMS[1], title: '待核單元', approval_status: 'submitted' },
      { ...ITEMS[1], id: 12, title: '已核單元', approval_status: 'reviewed' }, ITEMS[3],
    ] }));
    const w = profile(); await flushPromises(); await activate(w, '成績');
    const rows = w.findAll('[data-testid="timeline-row"]'); expect(rows[0].text()).toContain('已送出'); expect(rows[1].text()).toContain('已覆核');
    expect(w.get('[data-testid="exam-transcript"]').text()).toContain('期中考');
    expect(w.get('[data-testid="exam-transcript"]').text()).not.toMatch(/已送出|已覆核/);
  });
  it('keeps class history usable when school-date reading fails and explains the cap', async () => {
    authedFetch.mockImplementation(async url => url.endsWith('/exam-periods') ? { ok: false } : response({ items: ITEMS, coverage: { limit_per_source: 300, capped_sources: ['evaluation'] } }));
    const w = profile(); await flushPromises(); expect(w.text()).toContain('校考日期暫時無法載入'); expect(w.text()).toContain('300');
    await activate(w, '上課紀錄'); expect(w.text()).toContain('完成第二單元');
  });
  it('ignores superseded requests and stops before school dates when the primary read is refused', async () => {
    let resolveA; authedFetch.mockImplementationOnce(() => new Promise(r => { resolveA = r; }));
    const w = profile(); await w.setProps({ studentId: 2 }); await flushPromises();
    resolveA(response({ items: [{ type: 'attendance', id: 99, date: '2020-01-01' }] })); await flushPromises(); expect(w.text()).not.toContain('2020-01-01');
    authedFetch.mockReset(); authedFetch.mockResolvedValue({ ok: false }); await w.setProps({ studentId: 3 }); await flushPromises();
    expect(w.text()).toContain('載入失敗'); expect(authedFetch).toHaveBeenCalledTimes(1);
  });
  it('shows taught units (archived plans too), mastered checks, what is not yet mastered and the remedies that worked (TrueFit V1)', async () => {
    const loop = [
      { type: 'evaluation', id: 55, course_id: 7, date: '2026-10-22', subject: '數學', check_result: 'independent' }, // legacy: no link, skipped
      { type: 'evaluation', id: 53, course_id: 7, date: '2026-10-15', subject: '數學', check_result: 'not_yet', check_of_record_id: 52, checked_text: '去括號', next_check: '分配律' },
      { type: 'evaluation', id: 52, course_id: 7, date: '2026-10-08', subject: '數學', check_result: 'independent', check_of_record_id: 51, checked_text: '移項三題', checked_remedy: '天平圖', next_check: '去括號' },
      { type: 'evaluation', id: 51, course_id: 7, date: '2026-10-01', subject: '數學', next_check: '已改成別的驗收', remedy: '後來改的補強' },
      { type: 'evaluation', id: 56, course_id: 7, date: '2026-10-23', subject: '數學', check_result: 'independent', check_of_record_id: 53, checked_text: '分配律', session_status: 'cancelled' },
      { type: 'evaluation', id: 60, course_id: 8, date: '2026-10-09', subject: '英文', check_result: 'independent' },
    ];
    const plans = [{ id: 1, title: '數學計畫', units: [{ id: 1, title: '一元一次', completed_at: '2026-10-01' }, { id: 2, title: '二元一次', completed_at: null }] }];
    const archived = [{ id: 2, title: '舊計畫', status: 'archived', units: [{ id: 3, title: '整數運算', completed_at: '2026-09-01' }] }];
    authedFetch.mockImplementation(async url => response(url.endsWith('/exam-periods') ? { data: [] }
      : url.endsWith('/learning-plans') ? { data: plans } : url.endsWith('/learning-plans?status=archived') ? { data: archived } : { items: loop }));
    const w = profile(); await flushPromises();
    const text = w.get('[data-testid="mastery"]').text();
    expect(text).toContain('數學計畫：一元一次'); expect(text).not.toContain('二元一次'); expect(text).toContain('舊計畫：整數運算');
    // What was graded, as copied when graded; later edits of the earlier record do not count.
    expect(text).toContain('10/08 · 移項三題'); expect(text).toContain('天平圖（移項三題）'); expect(text).not.toContain('已改成別的驗收');
    expect(text).toContain('還沒掌握'); expect(text).toContain('10/15 · 去括號（還不會）');
    expect(text).not.toContain('分配律'); // only a cancelled lesson graded it
  });
  it('counts down to the next school exam and lists its units that are not taught yet (#6165)', async () => {
    const lastTerm = { id: 3, title: '上學期數學', status: 'active', plan_start: '2026-02-01', plan_end: '2026-06-30', units: [{ id: 8, sort_order: 1, title: '上學期沒教的', exam_sequence: 2, completed_at: null }] };
    const plans = [lastTerm, { id: 1, title: '國一數學', status: 'active', plan_start: '2026-09-01', plan_end: '2027-01-20', units: [
      { id: 6, sort_order: 0, title: '開學複習', exam_sequence: null, completed_at: null }, // ahead of every exam number
      { id: 1, sort_order: 1, title: '整數', exam_sequence: 1, completed_at: null }, // an earlier exam
      { id: 2, sort_order: 2, title: '一元一次方程式', exam_sequence: 2, completed_at: '2026-11-01T00:00:00Z' }, // taught
      { id: 3, sort_order: 3, title: '比例', exam_sequence: 2, completed_at: null },
      { id: 4, sort_order: 4, title: '線對稱', exam_sequence: null, completed_at: null }, // follows the unit before it
      { id: 5, sort_order: 5, title: '統計', exam_sequence: 3, completed_at: null }] }];
    const archived = [{ id: 2, title: '舊計畫', status: 'archived', units: [{ id: 9, sort_order: 1, title: '不該出現', exam_sequence: 2, completed_at: null }] }];
    authedFetch.mockImplementation(async url => response(url.endsWith('/exam-periods')
      ? { data: [{ id: 1, seq: 2, label: '第二次段考', start_date: '2026-11-20', end_date: '2026-11-21' }] }
      : url.endsWith('/learning-plans') ? { data: plans } : url.endsWith('/learning-plans?status=archived') ? { data: archived } : { items: ITEMS }));
    const w = profile(); await flushPromises(); await flushPromises();
    expect(w.text()).toContain('第二次段考・還有 10 天');
    expect(w.get('[data-testid="before-exam"]').text()).toBe('考前還沒教完國一數學：開學複習、比例、線對稱');
  });
  it('pairs a result with the check it graded, not the nearest earlier lesson (#6094 substitute case)', async () => {
    authedFetch.mockImplementation(async url => response(url.endsWith('/exam-periods') ? { data: [] } : url.includes('/learning-plans') ? { data: [] } : { items: [
      { type: 'evaluation', id: 73, course_id: 7, date: '2026-10-15', subject: '數學', check_result: 'independent', check_of_record_id: 71, checked_text: '正班老師的驗收', checked_remedy: '畫數線' },
      { type: 'evaluation', id: 72, course_id: 7, date: '2026-10-08', subject: '數學', next_check: '代課那堂的驗收' },
      { type: 'evaluation', id: 71, course_id: 7, date: '2026-10-01', subject: '數學', next_check: '正班老師的驗收', remedy: '畫數線' },
    ] }));
    const w = profile(); await flushPromises();
    const text = w.get('[data-testid="mastery"]').text();
    expect(text).toContain('10/15 · 正班老師的驗收'); expect(text).toContain('畫數線（正班老師的驗收）'); expect(text).not.toContain('代課那堂的驗收');
  });
  it('on one day the later lesson decides, whatever the record ids (#6094)', async () => {
    authedFetch.mockImplementation(async url => response(url.endsWith('/exam-periods') ? { data: [] } : url.includes('/learning-plans') ? { data: [] } : { items: [
      { type: 'evaluation', id: 90, course_id: 7, date: '2026-10-15', start_time: '09:00', subject: '數學', check_result: 'not_yet', check_of_record_id: 80, checked_text: '通分' },
      { type: 'evaluation', id: 85, course_id: 7, date: '2026-10-15', start_time: '18:00', subject: '數學', check_result: 'independent', check_of_record_id: 80, checked_text: '通分' },
      { type: 'evaluation', id: 80, course_id: 7, date: '2026-10-08', subject: '數學', next_check: '通分' },
    ] }));
    const w = profile(); await flushPromises();
    const text = w.get('[data-testid="mastery"]').text();
    expect(text).toContain('10/15 · 通分'); expect(text).not.toContain('通分（還不會）');
  });
  function mockStudy() {
    const current = {
      id: 7, title: '數學計畫', student_class_id: 8, course_subject: '數學', status: 'active', plan_start: '2026-10-01', plan_end: '2026-12-10',
      percent_done: 0, units_behind: 1,
      units: [{ id: 3, sort_order: 1, title: '約分', planned_start: '2026-10-01', planned_end: '2026-10-08', completed_at: null }],
    };
    const english = { ...current, id: 9, student_class_id: 10, course_subject: '英文', title: '英文計畫', units: [{ ...current.units[0], id: 4, title: '時態' }] };
    const study = { active: [english, current], reads: 0, archived: 0, submitted: 0, reply: null };
    authedFetch.mockImplementation(async (url, init) => {
      if (init?.method === 'PATCH') { study.submitted++; return study.reply; }
      if (url.endsWith('/learning-timeline')) return response({ items: [] });
      if (url.endsWith('/learning-plans')) { study.reads++; return response({ data: study.active }); }
      if (url.includes('archived')) study.archived++;
      return response({ data: [] });
    });
    return study;
  }

  it('opens the matching subject at its first late unit without ticking it', async () => {
    const study = mockStudy();
    const w = profile(); document.body.appendChild(w.element);
    try {
      await flushPromises();
      await w.get('[data-testid="timeline-subject"]').setValue('數學');
      await w.get('[data-testid="overview-progress"] button').trigger('click'); await flushPromises();
      expect(document.activeElement?.textContent).toContain('約分');
      expect(document.activeElement?.textContent).not.toContain('時態');
      expect(study.submitted).toBe(0);
      expect(w.findAll('input[type="checkbox"]').every(b => !b.element.checked)).toBe(true);
    } finally { w.element.remove(); }
  });

  it.each([false, true])('uses one updated current read for both views even if the teacher changes tabs (%s)', async leave => {
    const study = mockStudy();
    const w = profile(); await flushPromises();
    await activate(w, '學習計畫');
    let release;
    study.reply = new Promise(resolve => { release = resolve; });
    const { reads, archived } = study;
    await w.findAll('input[type="checkbox"]')[1].setValue(true);
    if (leave) await activate(w, '總覽');
    const math = study.active[1];
    const saved = { ...math, percent_done: 100, units_behind: 0, units: [{ ...math.units[0], completed_at: '2026-11-10' }] };
    study.active = [study.active[0], saved];
    release(response({ data: saved })); await flushPromises();
    if (!leave) {
      expect(w.findAll('input[type="checkbox"]')[1].element.checked).toBe(true);
      await activate(w, '總覽');
    }
    expect(w.get('[data-testid="mastery"]').text()).toContain('數學計畫：約分');
    expect(w.get('[data-testid="overview-progress"]').text()).toContain('完成 50%');
    expect(study.submitted).toBe(1);
    expect(study.reads - reads).toBe(1);
    expect(study.archived - archived).toBe(1);
  });

  it('clears the previous student report when the campus changes even with the same student id', async () => {
    const study = mockStudy();
    const w = profile(); await flushPromises();
    expect(w.get('[data-testid="overview-progress"]').text()).toContain('落後 2');
    study.active = [];
    await w.setProps({ branchId: 2 }); await flushPromises();
    expect(w.find('[data-testid="overview-progress"]').exists()).toBe(false);
    expect(study.reads).toBe(2);
  });

  it('shows a new overview after the selected plan was archived before opening the chart', async () => {
    const study = mockStudy();
    const w = profile(); await flushPromises();
    await w.get('[data-testid="timeline-subject"]').setValue('數學');
    study.active = study.active.slice(0, 1); // the other subject is still behind
    await w.get('[data-testid="overview-progress"] button').trigger('click'); await flushPromises();
    expect(w.text()).toContain('進度已變動');
    expect(study.submitted).toBe(0);
    await activate(w, '總覽');
    expect(w.find('[data-testid="overview-progress"] button').exists()).toBe(false);
    expect(study.reads).toBe(2);
    expect(study.archived).toBe(2); // recheck the archive only when the active set changed
  });

  it('refreshes the same unit in the overview without an extra archived read', async () => {
    const study = mockStudy();
    const w = profile(); await flushPromises();
    const math = study.active[1];
    study.active[1] = { ...math, percent_done: 100, units_behind: 0, units: [{ ...math.units[0], completed_at: '2026-11-10' }] };
    await activate(w, '學習計畫');
    await activate(w, '總覽');
    expect(w.get('[data-testid="mastery"]').text()).toContain('數學計畫：約分');
    expect(study.reads).toBe(2);
    expect(study.archived).toBe(1);
    expect(study.submitted).toBe(0);
  });

  it('tells loading and failed plan reads apart from no units, and re-reads after a plan edit (#6094)', async () => {
    let planBody = null; let release;
    const gate = new Promise(r => { release = r; });
    authedFetch.mockImplementation(async url => {
      if (url.endsWith('/exam-periods')) return response({ data: [] });
      if (url.includes('/learning-plans')) { await gate; return planBody ? response(planBody) : { ok: false, json: async () => ({}) }; }
      return response({ items: [] });
    });
    const w = profile(); await flushPromises();
    expect(w.get('[data-testid="mastery"]').text()).toContain('學習計畫載入中');
    release(); await flushPromises();
    expect(w.get('[data-testid="mastery"]').text()).toContain('暫時無法完整載入');
    expect(w.get('[data-testid="mastery"]').text()).not.toContain('還沒有勾選完成的單元');
    planBody = { data: [{ id: 1, title: '數學計畫', units: [{ id: 1, title: '一元一次', completed_at: '2026-12-01' }] }] };
    await activate(w, '學習計畫');
    w.findComponent(StudentLearningPlanGantt).vm.$emit('changed'); await flushPromises();
    await activate(w, '總覽');
    expect(w.get('[data-testid="mastery"]').text()).toContain('數學計畫：一元一次');
  });
});
