import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../../pages/TeacherHomePage.vue'), 'utf8');

describe('TeacherHome controls accessibility', () => {
  it('uses the native clock-in button contents as its complete visible name', () => {
    expect(source).toContain('type="button"\n      class="th-clockin-card card"');
    const card = source.match(/<button\b[\s\S]*?class="th-clockin-card card"[\s\S]*?<\/button>/)?.[0];
    expect(card).toBeDefined();
    expect(card).not.toMatch(/aria-label(?:ledby)?=/);
    expect(card).toContain('aria-describedby="teacher-clockin-status"');
    expect(card).toContain('今日打卡狀態');
    expect(card).toContain('>簽到</span>');
    expect(card).toContain('>簽退</span>');
    expect(card).toContain('th-clockin-arrow" aria-hidden="true"');
    expect(source).toContain('id="teacher-clockin-title"');
    expect(source).toContain('id="teacher-clockin-status"');
    expect(source).toContain('aria-live="polite"');
    expect(source).not.toContain('role="button" tabindex="0"\n      @keydown.enter="goAttendance"');
  });

  it('gives icon-only schedule controls explicit button names', () => {
    expect(source).toContain('title="上一週" aria-label="上一週"');
    expect(source).toContain('title="下一週" aria-label="下一週"');
    expect(source).toContain(':aria-label="reportButtonLabel(ev.id)"');
    expect(source).toMatch(/<Button\s+v-if="!ev\.isProjected"\s+type="button"\s+class="th-report-btn"/);
  });

  it('does not present an incomplete work queue as an all-clear state', () => {
    expect(source).toContain('const teacherTasksError = computed');
    expect(source).toContain('今天的工作清單尚未完整載入');
    expect(source).toMatch(/<Alert v-else-if="teacherTasksError" tone="danger" title="今天的工作清單尚未完整載入"/);
    expect(source).toContain('重新整理今日待辦，確認是否還有點名或評量。');
    expect(source).toMatch(/<div v-else-if="teacherTasks\.length === 0"[^>]+>\s*<p role="status"[^>]+>今天沒有待完成工作/);
    expect(source).toContain('role="alert"');
    expect(source).toContain('重新整理今日任務');
  });
});
