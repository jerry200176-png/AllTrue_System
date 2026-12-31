// ABOUTME: in-app #705 (#6934) — lesson notes written by the system must not be printed to teachers or directors.
// ABOUTME: Covers the shared note helper and the two pages that use it (attendance marked list, course management).
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { isSystemNotePart, isUserNote, userNoteText } from '../../lib/sessionNoteDisplay.js';

const page = (name) => readFileSync(resolve(__dirname, '../../pages', name), 'utf8');

describe('userNoteText', () => {
  it('shows nothing for an empty note', () => {
    expect(userNoteText('')).toBe('');
    expect(userNoteText(null)).toBe('');
    expect(userNoteText(undefined)).toBe('');
    expect(userNoteText('   ')).toBe('');
  });

  it('shows nothing for a note made only of system parts', () => {
    expect(userNoteText('leave')).toBe('');
    expect(userNoteText('請假自動順延')).toBe('');
    expect(userNoteText('leave-policy-shift; retro-leave')).toBe('');
  });

  it('hides the leave extension marker with its parameters', () => {
    expect(userNoteText('auto-extended-after-leave:ld=2026-11-12:ls=1')).toBe('');
  });

  it('hides a generated-lesson marker followed by a status marker', () => {
    expect(userNoteText('系統向前生成 #1062; leave')).toBe('');
  });

  it('keeps only the human parts of a mixed note', () => {
    expect(userNoteText('auto-extended-after-leave:ld=2026-11-12:ls=1; 家長來電改時間')).toBe('家長來電改時間');
    expect(userNoteText('家長來電改時間; leave; 下次補作業')).toBe('家長來電改時間; 下次補作業');
    expect(userNoteText('系統向前生成 #1062;家長來電改時間')).toBe('家長來電改時間');
  });

  it('leaves a human note untouched', () => {
    expect(userNoteText('家長來電改時間')).toBe('家長來電改時間');
    expect(userNoteText('今日加課 1 小時，已收費')).toBe('今日加課 1 小時，已收費');
    expect(userNoteText('請假系統外通知')).toBe('請假系統外通知');
  });
});

describe('isUserNote / isSystemNotePart', () => {
  it('classifies parts the way course management always did', () => {
    expect(isSystemNotePart(' 系統重建堂次 ')).toBe(true);
    expect(isSystemNotePart('cancelled-after-attended')).toBe(true);
    expect(isSystemNotePart('revert-to-scheduled')).toBe(true);
    expect(isSystemNotePart('leave early')).toBe(false);
    expect(isUserNote('')).toBe(false);
    expect(isUserNote(null)).toBe(false);
    expect(isUserNote('leave; 系統調整堂次')).toBe(false);
    expect(isUserNote('leave; 家長來電')).toBe(true);
  });
});

describe('pages', () => {
  it('attendance marked list prints only the human part of the status note', () => {
    const source = page('AttendancePage.vue');
    expect(source).not.toContain('{{ s.status_note }}');
    expect(source).toContain('<p v-if="userNoteText(s.status_note)"');
    expect(source).toContain('{{ userNoteText(s.status_note) }}');
  });

  it('course management uses the shared helper instead of its own copy', () => {
    const source = page('CourseManagement.vue');
    expect(source).toContain("from '../lib/sessionNoteDisplay'");
    expect(source).not.toContain('const SYSTEM_NOTE_PATTERNS');
    expect(source).not.toContain('const isUserNote =');
  });
});
