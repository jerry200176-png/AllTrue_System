import { describe, expect, it } from 'vitest';
import { studyAnswer, studyFocus, studyQuestion } from '../../../lib/parentStudyAnswer';

const today = '2026-12-13'; // Sunday in Taipei
const ask = (text, last) => studyQuestion(text, today, last);
const rows = [
  { title: '訂正習題', due_date: '2026-12-11', done_at: '2026-12-12' },
  { title: '預習第二章', due_date: today, done_at: null },
  { title: '數學習作', due_date: today, done_at: null },
];

describe('parent study questions', () => {
  it('suggests only one relevant view backed by the current list', () => {
    const start = '2026-12-07';
    const extra = { title: '背單字', due_date: '2026-12-09', done_at: null };
    const all = [extra, ...rows];
    const focus = studyFocus(all, start, today);
    expect(focus.question).toEqual({ intent: 'pending', start, day: today });
    expect(focus.label).toContain('2 項未完成');
    expect(studyAnswer(focus.question, all, false)).not.toContain('背單字');
    expect(studyFocus([extra, rows[0]], start, today).label).toBe('這一週還有 1 項未完成');
    expect(studyFocus([], start, today)).toBeNull();
    expect(studyFocus([rows[0]], start, today)).toBeNull();
  });

  it('carries only the period and intent across turns', () => {
    const current = ask('這週還有哪些功課沒做？');
    expect(current).toEqual({ start: '2026-12-07', day: null, intent: 'pending' });
    const reply = studyAnswer(current, rows, false);
    expect(reply).toContain('還有 2 項');
    expect(reply).toContain('預習第二章');
    expect(reply).not.toContain('訂正習題');
    const last = ask('那上星期呢？', current);
    expect(last).toEqual({ start: '2026-11-30', day: null, intent: 'pending' });
    expect(ask('已經完成幾項？', last)).toEqual({ ...last, intent: 'completed' });
    expect(ask('上週呢？').message).toBeTruthy();
  });

  it('asks for missing dates and accepts only a single explicit follow-up period', () => {
    const next = ask('還剩幾項功課沒做？');
    expect(next.message).toContain('哪一天');
    expect(next.intent).toBeUndefined();
    expect(next.clarify).toEqual({ intent: 'pending' });
    expect(ask('那明天呢', next.clarify)).toEqual({ intent: 'pending', day: '2026-12-14', start: '2026-12-14' });
    expect(ask('明天和昨天', next.clarify).message).toBeTruthy();
  });

  it.each([
    ['今天還沒完成幾項作業？', 'pending', '2026-12-07', '2026-12-13'],
    ['本週有哪些還沒做完的任務？', 'pending', '2026-12-07', null],
    ['這週尚未完成幾項？', 'pending', '2026-12-07', null],
    ['昨天的作業已經做完哪些', 'completed', '2026-12-07', '2026-12-12'],
    ['本週到期的作業完成幾項', 'completed', '2026-12-07', null],
    ['這週到期的任務還剩多少', 'pending', '2026-12-07', null],
    ['今天有幾項到期', 'summary', '2026-12-07', '2026-12-13'],
    ['請問本週功課都寫完了嗎？', 'summary', '2026-12-07', null],
    ['今天有什麼作業', 'summary', '2026-12-07', '2026-12-13'],
    ['這禮拜的進度如何？', 'summary', '2026-12-07', null],
    ['這一週全部都做完了嗎', 'summary', '2026-12-07', null],
    ['明天要做什麼？', 'pending', '2026-12-14', '2026-12-14'],
    ['下個星期還有幾項任務？', 'pending', '2026-12-14', null],
    ['請問本週的任務已經完成了幾項', 'completed', '2026-12-07', null],
    ['上週沒有寫完的作業有哪些', 'pending', '2026-11-30', null],
  ])('recognizes %s', (text, intent, start, day) => {
    expect(ask(text)).toEqual({ intent, start, day });
  });

  it('distinguishes no assignment, zero completed, a partial list and a finished week', () => {
    expect(studyAnswer(ask('昨天有功課嗎'), rows, false)).toContain('沒有安排');
    expect(studyAnswer(ask('今天的作業完成幾項'), rows, false)).toContain('完成 0 項');
    expect(studyAnswer(ask('本週進度'), rows, true)).toContain('清單不完整');
    expect(studyAnswer(ask('這週哪些功課沒做'), rows.slice(0, 1), false)).toContain('都完成');
    expect(studyAnswer(ask('今天進度'), rows, false)).toContain('共 2 項，完成 0 項');
  });

  it.each(['今天完成幾項', '昨天已經做完的作業有哪些', '這週寫完哪些功課', '上週完成了什麼？', '孩子今天完成多少？', '請問本週已經完成了幾項'])(
    'clarifies a completion-date request before counting by due date for %s', (text) => {
      const turn = ask(text, ask('這週進度'));
      expect(turn.message).toContain('到期');
      expect(turn.intent).toBeUndefined();
      expect(ask('好', turn.clarify).intent).toBe('completed');
      expect(ask('不要', turn.clarify).intent).toBeUndefined();
      expect(ask('換成下週功課', turn.clarify)).toEqual({ start: '2026-12-14', day: null, intent: 'summary' });
      expect(ask('好').intent).toBeUndefined();
    });

  it('labels the due window, even when a different week contains the completion', () => {
    const monday = { title: '整理錯題', due_date: '2026-12-07', done_at: '2026-12-06' };
    const reply = studyAnswer(ask('本週的作業已完成幾項'), [...rows, monday], false);
    expect(reply).toContain('12/07 – 12/13 到期');
    expect(reply).toContain('已完成 2 項');
    expect(reply).toContain('整理錯題');
  });

  it.each(['哥哥這週的作業？', '今天數學作業做完了嗎', '明年有作業嗎', '上週和下週進度', '幫我請假',
    '幫我把這週任務標記完成', '下週考試嗎', '這週成績', '這週五的功課', '我想補課', '今天幫我完成任務'])('clarifies unsupported scope or refuses a change for %s', (text) => {
    const turn = ask(text, ask('本週讀書進度'));
    expect(turn.message).toBeTruthy();
    expect(turn.intent).toBeUndefined();
  });
});
