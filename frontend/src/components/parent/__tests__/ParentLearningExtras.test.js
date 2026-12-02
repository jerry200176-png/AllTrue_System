import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ParentLearningExtras from '../ParentLearningExtras.vue';

describe('ParentLearningExtras (Apple-style announcements, attendance & voice box, #4986)', () => {
  it('renders announcements when section=top and hides when empty', () => {
    const empty = mount(ParentLearningExtras, { props: { section: 'top', announcements: [] } });
    expect(empty.text().trim()).toBe('');

    const filled = mount(ParentLearningExtras, {
      props: {
        section: 'top',
        announcements: [{ id: 1, title: '段考提醒', content: '本週加強複習', created_at: '2026-11-28' }],
      },
    });
    expect(filled.text()).toContain('段考提醒');
    expect(filled.text()).toContain('本週加強複習');
  });

  it('renders attendance timeline items and keeps school suggestion box collapsed by default', () => {
    const w = mount(ParentLearningExtras, {
      props: {
        section: 'bottom',
        attendanceHistory: [{ id: 1, date: '2026-11-28', subject: '英文', Status: 'present' }],
        fbCategories: [{ key: 'praise', label: '表揚老師' }],
      },
    });
    expect(w.find('#pp-attendance-section').attributes('aria-labelledby')).toBe('parent-attendance-title');
    expect(w.findAll('.pp-timeline-item')).toHaveLength(1);
    expect(w.find('details').attributes('open')).toBeUndefined();
  });
});
