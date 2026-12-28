import { mount } from '@vue/test-utils';
import PendingAttendanceStatus from '../PendingAttendanceStatus.vue';
import { statusOptions } from '../../lib/attendanceStatusChoices';
import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const attendance = read('../../pages/AttendancePage.vue');
const notifications = read('../../pages/NotificationsCenter.vue');
const students = read('../../pages/StudentsList.vue');

describe('row actions density', () => {
  it('attendance: unrecorded status renders neutral until explicitly chosen', async () => {
    const group = mount(PendingAttendanceStatus, { props: { student: '測試學生', options: statusOptions } });
    try {
      expect(group.findAll('[aria-pressed="true"]')).toHaveLength(0);
      await group.get('button').trigger('click');
      expect(group.emitted('choose')).toEqual([['present']]);
      await group.setProps({ selected: 'present' });
      expect(group.get('[aria-pressed="true"]').text()).toBe('到班');
      await group.setProps({ selected: undefined });
      expect(group.findAll('[aria-pressed="true"]')).toHaveLength(0);
    } finally {
      group.unmount();
    }
    expect(attendance).toContain('tw:flex tw:flex-row tw:flex-nowrap tw:justify-end');
  });
  it('notifications: one primary action, rest in menu, no duplicated summary', () => {
    expect(notifications).not.toContain('>前往處理</AtButton>');
    expect(notifications).toContain('primaryActionLabel(item)');
    expect(notifications).toContain('<AtRowMenu');
    expect(notifications).toContain('!title.includes(payload.student_name)');
  });
  it('students: delete lives last in the row menu, as danger, and RFID never wraps', () => {
    expect(students).toMatch(/studentMenuGroups = \[\{[^\]]*\{ id: 'delete', label: '刪除學生', danger: true \}\] \}\];/);
    expect(students).toMatch(/id === 'delete'\) deleteStudent\(student\)/);
    expect(students).toContain('<ActionMenu :groups="studentMenuGroups"');
    expect(students).toContain('class="tw:whitespace-nowrap tw:text-tpl-secondary">未綁定');
  });
});
