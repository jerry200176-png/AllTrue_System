import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ParentLearningRecordsCard from '../ParentLearningRecordsCard.vue';

describe('ParentLearningRecordsCard (Apple-style learning records, #4986)', () => {
  it('renders subject heading, expandable record row, feedback box, and jump button hooks', () => {
    const record = {
      id: 10,
      Subject: '英文',
      session_number: 3,
      SessionDate: '2026-11-28',
      StartTime: '16:00:00',
      EndTime: '18:00:00',
      Performance: 'good',
      HomeworkStatus: 'completed',
      teacher_name: '林老師',
      QuizScore: 95,
      Progress: 'Unit 4',
    };
    const w = mount(ParentLearningRecordsCard, {
      props: {
        allLearningRecords: [record],
        learningRecordsBySubject: [['英文', [record]]],
        visibleLearningRecordGroups: [['英文', [record]]],
        lrTotal: 1,
        lrRecordsMissingFeedbackCount: 1,
        expandedRecords: new Set([10]),
        parentFeedbackStarters: ['謝謝老師的用心指導！'],
        feedbackLength: () => 0,
        canSubmitFeedback: () => false,
        formatFeedbackTime: (v) => String(v || ''),
      },
    });
    expect(w.find('.pp-lr-engage-jump').exists()).toBe(true);
    expect(w.find('.pp-lr-subject-heading').text()).toBe('英文');
    expect(w.find('.pp-report').exists()).toBe(true);
    expect(w.find('.pp-feedback-box').exists()).toBe(true);
    expect(w.text()).toContain('95');
    expect(w.text()).toContain('Unit 4');
  });

  it('renders truthful empty state with schedule button', async () => {
    const w = mount(ParentLearningRecordsCard, {
      props: {
        allLearningRecords: [],
        expandedRecords: new Set(),
        feedbackLength: () => 0,
        canSubmitFeedback: () => false,
        formatFeedbackTime: () => '',
      },
    });
    expect(w.find('[data-guide="parent-learning-empty"]').exists()).toBe(true);
    const btn = w.findAll('button').find((b) => b.text().includes('查看課表'));
    await btn.trigger('click');
    expect(w.emitted('goto-schedule')).toHaveLength(1);
  });
});
