import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import TeacherAssessmentFillRateCard from '../TeacherAssessmentFillRateCard.vue';

describe('TeacherAssessmentFillRateCard', () => {
  it('loads the selected branch and presents follow-up rows before stable rows', async () => {
    const fetchReport = vi.fn().mockResolvedValue({
      teachers: [
        { teacher_id: 1, teacher_name: '穩定老師', sessions_attended: 10, learning_records_filled: 10, fill_rate_pct: 100 },
        { teacher_id: 2, teacher_name: '待跟進老師', sessions_attended: 10, learning_records_filled: 2, fill_rate_pct: 20 },
      ],
    });
    const wrapper = mount(TeacherAssessmentFillRateCard, {
      props: { branchId: 9, fetchReport },
    });

    await flushPromises();

    expect(fetchReport).toHaveBeenCalledWith({ branch_id: 9, days: 14 });
    expect(wrapper.text()).toContain('待跟進老師');
    expect(wrapper.text()).toContain('需要跟進');
    expect(wrapper.find('tbody tr:first-child th').text()).toContain('待跟進老師');
    expect(wrapper.text()).toContain('穩定完成');
    expect(wrapper.text()).toContain('本分校填寫率');
    expect(wrapper.text()).toContain('待完成評量');
  });

  it('看未填評量 carries the unfilled filter, the report window and the campus (#4529 A)', async () => {
    const fetchReport = vi.fn().mockResolvedValue({
      start: '2026-11-16',
      end: '2026-11-29',
      days: 14,
      teachers: [
        { teacher_id: 2, teacher_name: '待跟進老師', sessions_attended: 10, learning_records_filled: 2, missing_evaluations: 3, fill_rate_pct: 20 },
      ],
    });
    const wrapper = mount(TeacherAssessmentFillRateCard, { props: { branchId: 9, fetchReport } });
    await flushPromises();

    await wrapper.get('[data-testid="tafr-view-learning"]').trigger('click');

    expect(wrapper.emitted('view-learning')).toEqual([[
      { onlyUnfilled: true, branchId: 9, startDate: '2026-11-16', endDate: '2026-11-29' },
    ]]);
  });

  it.each(['resolve', 'reject'])('ignores a superseded branch request that later settles via %s', async (settle) => {
    let resolveOld, rejectOld;
    const oldRequest = new Promise((resolve, reject) => { resolveOld = resolve; rejectOld = reject; });
    const report = (name, start) => ({ start, end: '2026-11-29', teachers: [
      { teacher_id: 1, teacher_name: name, sessions_attended: 3, missing_evaluations: 1 },
    ] });
    const fetchReport = vi.fn().mockReturnValueOnce(oldRequest).mockResolvedValueOnce(report('目前老師', '2026-11-16'));
    const wrapper = mount(TeacherAssessmentFillRateCard, { props: { branchId: 1, fetchReport } });
    await wrapper.setProps({ branchId: 2 });
    await flushPromises();
    if (settle === 'resolve') resolveOld(report('先前老師', '2026-11-01'));
    else rejectOld(new Error('舊分校載入失敗'));
    await flushPromises();
    expect(wrapper.text()).toContain('目前老師');
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
    await wrapper.get('[data-testid="tafr-view-learning"]').trigger('click');
    expect(wrapper.emitted('view-learning')).toEqual([[
      { onlyUnfilled: true, branchId: 2, startDate: '2026-11-16', endDate: '2026-11-29' },
    ]]);
  });

  it('says missing evaluations appear once the page fills in blanks', async () => {
    const fetchReport = vi.fn().mockResolvedValue({
      teachers: [{ teacher_id: 2, teacher_name: '待跟進老師', sessions_attended: 10, learning_records_filled: 2, missing_evaluations: 3 }],
    });
    const wrapper = mount(TeacherAssessmentFillRateCard, { props: { branchId: 9, fetchReport } });
    await flushPromises();
    expect(wrapper.text()).toContain('打開後會先建立空白評量，再列出還沒寫的');
    expect(wrapper.get('[data-testid="tafr-view-learning"]').text()).toBe('看未填評量');
  });

  it('shows a retry state when the report endpoint fails', async () => {
    const fetchReport = vi.fn().mockRejectedValue(new Error('服務暫時忙碌'));
    const wrapper = mount(TeacherAssessmentFillRateCard, {
      props: { branchId: 9, fetchReport },
    });

    await flushPromises();

    expect(wrapper.get('[role="alert"]').text()).toContain('服務暫時忙碌');
    expect(wrapper.get('button').text()).toContain('再試一次');
  });
});
