import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../../pages/AttendancePage.vue'), 'utf8');
const actionButtonTags = [...source.matchAll(/<[Bb]utton\b(?:[^>"']|"[^"]*"|'[^']*')*>/g)].map(([tag]) => tag);

describe('AttendancePage workspace accessibility', () => {
  it('connects director tabs to exactly one keyboard-focusable panel', () => {
    expect(source).toMatch(/<Tabs\s+as="main"\s+:model-value="isTeacher \? 'student' : activeTab"/);
    expect(source).toContain('@update:model-value="switchTab"');
    expect(source).toContain('<TabsList v-if="!isTeacher" aria-label="出缺勤工作區"');
    expect(source).toContain('<TabsTrigger value="student"');
    expect(source).toContain('<TabsTrigger value="teacher"');
    expect(source).toContain('value="teacher" tabindex="0"');
    expect(source).toContain(`:is="isTeacher ? 'section' : TabsContent"`);
    expect(source).toContain("role: 'region'");
    expect(source).toContain("'aria-labelledby': 'attendance-student-panel-title'");
    expect(source).toContain("{ value: 'student' }");
    expect(source).toContain('id="attendance-student-panel-title"');
    expect(source).toContain('tabindex="0"');
  });

  it('announces pending attendance status controls as pressed buttons', () => {
    const choices = readFileSync(resolve(__dirname, '../PendingAttendanceStatus.vue'), 'utf8');
    expect(source.match(/<PendingAttendanceStatus\s/g)).toHaveLength(2);
    expect(source.match(/:selected="pendingMarkStatus\[s.class_session_id\]"/g)).toHaveLength(2);
    expect(choices).toContain('role="group"');
    expect(choices).toContain('type="button"');
    expect(choices).toContain(':aria-pressed="selected === opt.value"');
    expect(choices).toContain(":aria-pressed=\"selected === 'absent'\"");
  });

  it('names the high-frequency records date and filter controls', () => {
    expect(source.match(/aria-label="查詢老師打卡日期"/g)).toHaveLength(1);
    expect(source.match(/aria-label="查詢出缺勤日期"/g)).toHaveLength(2);
    expect(source).toContain('aria-label="搜尋學生姓名"');
    expect(source).toContain('aria-label="依出缺勤狀態篩選"');
  });

  it('names pending-session selection checkboxes in desktop and mobile views', () => {
    expect(source.match(/:aria-label="'選取'.*' 的點名堂次'/g)).toHaveLength(2);
    expect(source.match(/@change="selection\.toggle\(s\.class_session_id\)"/g)).toHaveLength(2);
  });

  it('keeps every native and shared action button explicit as a non-submit control', () => {
    expect(actionButtonTags.length).toBeGreaterThan(20);
    expect(actionButtonTags.filter((tag) => !/\btype\s*=\s*["']button["']/.test(tag))).toEqual([]);
  });

  it('provides a prominent next action to learning records upon completion', () => {
    expect(source).toContain('data-test="attendance-next-action"');
    expect(source).toContain('goToLearningRecords');
    expect(source).toContain('下一步：填寫課堂評量');
    expect(source).toContain('emit(\'navigate-learning\'');
  });
});
