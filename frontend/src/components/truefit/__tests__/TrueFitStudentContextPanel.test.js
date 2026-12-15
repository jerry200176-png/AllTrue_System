import { describe, expect, it, vi, beforeEach } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import TrueFitStudentContextPanel from '../TrueFitStudentContextPanel.vue';
import { fetchTrueFitStudentContext } from '../../../lib/truefitStudentContextApi.js';

vi.mock('../../../lib/truefitStudentContextApi.js', () => ({
  fetchTrueFitStudentContext: vi.fn(),
}));

const samplePayload = {
  data: {
    student_id: 101,
    student_class_id: 202,
    campus_id: 9,
    subject_name: '物理',
    recent_learning_records: [
      {
        id: 1,
        session_date: '2026-12-10',
        progress: '牛頓第二定律',
        quiz_score: '82',
        stuck_points: '受力圖漏畫摩擦力',
        remedy: '重畫斜面受力分解',
        next_check: '斜面加速度計算 3 題',
      },
    ],
    recent_exam_scores: [
      {
        id: 11,
        exam_title: '第二次段考',
        exam_date: '2026-11-28',
        subject_name: '物理',
        score: 76,
        max_score: 100,
        is_absent: false,
      },
    ],
    study_plan: {
      id: 5,
      title: '期末物理衝刺',
      plan_start: '2026-12-01',
      plan_end: '2026-12-31',
      units_done: 3,
      units_total: 6,
    },
    study_tasks: {
      total: 4,
      done: 2,
      overdue: 1,
      pending_items: [{ id: 8, title: '完成 Ch3 習題', due_date: '2026-12-15' }],
    },
    latest_truefit: {
      diagnosis: { id: 31, session_date: '2026-12-10', label: '受力分解漏項', statement: '未列出正向力與摩擦力' },
      remediation: { id: 32, session_date: '2026-12-10', target_label: '受力分解漏項', follow_up_window: '下次上課前' },
      mastery: { id: 33, session_date: '2026-12-12', target_label: '受力分解漏項', outcome: 'partial' },
    },
  },
};

async function openDetails(wrapper) {
  const details = wrapper.get('details');
  details.element.open = true;
  await details.trigger('toggle');
  await flushPromises();
}

describe('TrueFitStudentContextPanel', () => {
  beforeEach(() => {
    vi.resetAllMocks();
  });

  it('loads on demand when opened and renders assessments, exam scores, plan/tasks, prior TrueFit, and deep links', async () => {
    fetchTrueFitStudentContext.mockResolvedValueOnce(samplePayload);
    const wrapper = mount(TrueFitStudentContextPanel, {
      props: {
        token: 'tok-1',
        session: { class_session_id: 55, student_class_id: 202 },
      },
    });
    expect(fetchTrueFitStudentContext).not.toHaveBeenCalled();

    await openDetails(wrapper);

    expect(fetchTrueFitStudentContext).toHaveBeenCalledWith(expect.objectContaining({
      token: 'tok-1',
      classSessionId: 55,
      studentClassId: 202,
    }));
    expect(wrapper.get('[data-testid="truefit-ctx-records"]').text()).toContain('受力圖漏畫摩擦力');
    expect(wrapper.get('[data-testid="truefit-ctx-exams"]').text()).toContain('76 / 100');
    expect(wrapper.get('[data-testid="truefit-ctx-plan"]').text()).toContain('期末物理衝刺');
    expect(wrapper.get('[data-testid="truefit-ctx-plan"]').text()).toContain('逾期 1');
    expect(wrapper.get('[data-testid="truefit-ctx-prior"]').text()).toContain('受力分解漏項');
    expect(wrapper.get('[data-testid="truefit-link-learning"]').attributes('href')).toBe('/?app_page=learning');
    expect(wrapper.get('[data-testid="truefit-link-exams"]').attributes('href')).toBe('/?app_page=exam-grades');
  });

  it('ignores stale responses when switching sessions while open', async () => {
    let resolveFirst;
    const firstPromise = new Promise((r) => { resolveFirst = r; });
    fetchTrueFitStudentContext
      .mockReturnValueOnce(firstPromise)
      .mockResolvedValueOnce({
        data: {
          ...samplePayload.data,
          subject_name: '化學',
          recent_learning_records: [],
          recent_exam_scores: [],
          study_plan: null,
          study_tasks: { total: 0, done: 0, overdue: 0, pending_items: [] },
          latest_truefit: { diagnosis: null, remediation: null, mastery: null },
        },
      });

    const wrapper = mount(TrueFitStudentContextPanel, {
      props: { token: 'tok-1', session: { class_session_id: 1 } },
    });
    await openDetails(wrapper);
    await wrapper.setProps({ session: { class_session_id: 2 } });
    await flushPromises();
    resolveFirst(samplePayload);
    await flushPromises();

    expect(wrapper.text()).toContain('化學');
    expect(wrapper.text()).not.toContain('受力圖漏畫摩擦力');
  });

  it('shows retryable error state on failure', async () => {
    fetchTrueFitStudentContext
      .mockRejectedValueOnce(new Error('網路暫時異常'))
      .mockResolvedValueOnce(samplePayload);

    const wrapper = mount(TrueFitStudentContextPanel, {
      props: { token: 'tok-1', session: { class_session_id: 9 } },
    });
    await openDetails(wrapper);
    expect(wrapper.text()).toContain('網路暫時異常');

    await wrapper.get('[data-testid="truefit-context-retry"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="truefit-ctx-records"]').text()).toContain('牛頓第二定律');
  });
});
