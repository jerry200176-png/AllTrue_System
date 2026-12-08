import { beforeEach, describe, expect, it } from 'vitest';
import { applyDraftToForm, clearDraft, listDrafts, loadDraft, saveDraft, removeDraftByKey, clearAllDraftsByTeacher } from '../../lib/learningRecordDrafts';

const form = { HomeworkStatus: 'incomplete', Comment: '隔離內容' };
const meta = { studentName: '測試學生', sessionDate: '2026-09-11' };

describe('learning record draft scope', () => {
  beforeEach(() => localStorage.clear());
  it('restores intentionally cleared content without replacing identity', () => {
    const scope = { teacherId: 7, branchId: 1, classSessionId: 101 };
    expect(saveDraft({ ...scope, form: { id: 33, Comment: '' } }).saved).toBe(true);
    const restored = { id: 33, TeacherID: 7, Comment: 'server content' };
    applyDraftToForm(loadDraft(scope).draft, restored);
    expect(restored).toMatchObject({ id: 33, TeacherID: 7, Comment: '' });
  });
  it('isolates actor, branch and class session', () => {
    saveDraft({ teacherId: 7, branchId: 1, classSessionId: 101, form, meta });
    saveDraft({ teacherId: 7, branchId: 2, classSessionId: 101, form: { ...form, Comment: '另一分校' }, meta });
    expect(loadDraft({ teacherId: 7, branchId: 1, classSessionId: 101 }).draft.Comment).toBe('隔離內容');
    expect(loadDraft({ teacherId: 7, branchId: 2, classSessionId: 101 }).draft.Comment).toBe('另一分校');
    expect(loadDraft({ teacherId: 8, branchId: 1, classSessionId: 101 }).draft).toBeNull();
    expect(loadDraft({ teacherId: 7, branchId: 1, classSessionId: 102 }).draft).toBeNull();
    expect(listDrafts(7)).toEqual([]);
    const otherKey = listDrafts(7, 2)[0].key;
    removeDraftByKey(otherKey, { teacherId: 7, branchId: 1 });
    expect(loadDraft({ teacherId: 7, branchId: 2, classSessionId: 101 }).draft).not.toBeNull();
    expect(listDrafts(7, 1)).toHaveLength(1);
    clearDraft({ teacherId: 7, branchId: 1, classSessionId: 101 });
    expect(loadDraft({ teacherId: 7, branchId: 2, classSessionId: 101 }).draft).not.toBeNull();
    clearAllDraftsByTeacher(7);
    expect(listDrafts(7, 2)).toEqual([]);
  });
  it('does not guess a legacy/new-record scope without class session', () => {
    expect(saveDraft({ teacherId: 7, branchId: 1, classSessionId: 0, form, meta })).toMatchObject({ saved: false, error: 'no_key' });
    localStorage.setItem('lr_draft_7_55_2026-09-11', JSON.stringify({ Comment: 'legacy' }));
    expect(loadDraft({ teacherId: 7, branchId: 1, classSessionId: 0 }).draft).toBeNull();
    expect(localStorage.getItem('lr_draft_7_55_2026-09-11')).not.toBeNull();
    expect(saveDraft({teacherId:7,classSessionId:101,form}).saved).toBe(false);
    localStorage.setItem('lr_draft_v1_7_101', JSON.stringify({Comment:'legacy'}));
    expect(loadDraft({teacherId:7,branchId:1,classSessionId:101}).draft).toBeNull();
    expect(localStorage.getItem('lr_draft_v1_7_101')).not.toBeNull();
  });
  it('keeps ticked plan units in the draft, even with no text, and treats old drafts as no ticks (#4970 step 5)', () => {
    const scope = { teacherId: 7, branchId: 1, classSessionId: 101 };
    expect(saveDraft({ ...scope, form: {}, planUnitIds: null }).saved).toBe(false);
    expect(saveDraft({ ...scope, form: {}, planUnitIds: [4, '6', 0, 'x'] }).saved).toBe(true);
    expect(loadDraft(scope).draft._planUnitIds).toEqual([4, 6]);
    // Removing every tick is an edit too, and must be told apart from a draft that keeps no selection.
    expect(saveDraft({ ...scope, classSessionId: 103, form: {}, planUnitIds: [] }).saved).toBe(true);
    expect(loadDraft({ ...scope, classSessionId: 103 }).draft._planUnitIds).toEqual([]);
    clearDraft({ ...scope, classSessionId: 103 });
    expect(listDrafts(7, 1)).toHaveLength(1);
    // The evaluation fields applied to the form are unchanged by the new field.
    const restored = { Comment: 'x' };
    applyDraftToForm(loadDraft(scope).draft, restored);
    expect(Object.keys(restored).sort()).toEqual(['CheckOfRecordID', 'CheckResult', 'CheckText', 'Comment', 'HomeworkStatus', 'NextCheck', 'NextHomework', 'NextWeekTestScope', 'Performance', 'Progress', 'QuizScore', 'Remedy', 'StuckPoints']);
    // A draft written before this field existed has no ticks and still loads.
    localStorage.setItem('lr_draft_v1_7_branch_1_102', JSON.stringify({ _version: 1, _savedAt: Date.now(), Comment: '舊草稿' }));
    expect(loadDraft({ ...scope, classSessionId: 102 }).draft._planUnitIds).toBeUndefined();
  });
  it('keeps the learning-loop fields, and an old draft leaves them alone (TrueFit V1 #4970)', () => {
    const scope = { teacherId: 7, branchId: 1, classSessionId: 104 };
    expect(saveDraft({ ...scope, form: { CheckResult: 'not_yet' } }).saved).toBe(true);
    const loop = { StuckPoints: '移項變號', Remedy: '天平圖', NextCheck: '移項三題', CheckResult: 'hinted', CheckOfRecordID: 400, CheckText: '移項三題' };
    saveDraft({ ...scope, form: loop });
    const restored = {};
    applyDraftToForm(loadDraft(scope).draft, restored);
    expect(restored).toMatchObject(loop);
    localStorage.setItem('lr_draft_v1_7_branch_1_105', JSON.stringify({ _version: 1, _savedAt: Date.now(), Comment: '舊草稿' }));
    const kept = { NextCheck: '伺服器內容' };
    applyDraftToForm(loadDraft({ ...scope, classSessionId: 105 }).draft, kept);
    expect(kept.NextCheck).toBe('伺服器內容');
  });
});
