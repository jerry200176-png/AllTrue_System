import { describe, expect, it } from 'vitest';
import { ASSISTANT_EXAMPLES, readAssistantSentence } from './directorAssistant.js';

describe('readAssistantSentence (#6468)', () => {
  it.each([
    ['點名', 'attendance'], ['我要點名', 'attendance'], ['今天的點名', 'attendance'],
    ['排課', 'calendar'], ['看課表', 'calendar'], ['王小明 週五 排課', 'calendar'],
    ['帳單', 'tuition-collect'], ['王小明 繳費', 'tuition-collect'], ['修改帳單', 'tuition-collect'],
  ])('opens a page: %s', (text, target) => {
    expect(readAssistantSentence(text)).toMatchObject({ kind: 'open', open: { target } });
  });

  it.each(['請假', '家長請假', '今天有誰請假？', '幫我看請假的學生'])('shows the leave list: %s', (text) => {
    expect(readAssistantSentence(text).kind).toBe('leave-list');
  });

  it.each(['王小明 請假', '王小明 下週三 請假', '王小明 下週三 改 週五 18:00', '調課', '王小明 下週三'])('is about one lesson: %s', (text) => {
    expect(readAssistantSentence(text)).toEqual({ kind: 'lesson' });
  });

  it.each(['昨天', '昨天 請假', '王小明 前天 請假', '王小明 昨天 不請假'])('sends a past day to the lesson rules, which say it is over: %s', (text) => {
    expect(readAssistantSentence(text)).toEqual({ kind: 'lesson' });
  });

  it.each(['你好', '王小明', '點名和帳單', ''])('says what it can do instead of guessing: %s', (text) => {
    const result = readAssistantSentence(text);
    expect(result.kind).toBe('unknown');
    expect(result.answer).toContain('例如：');
  });

  it('offers at most three examples, and understands each', () => {
    expect(ASSISTANT_EXAMPLES.length).toBeLessThanOrEqual(3);
    for (const example of ASSISTANT_EXAMPLES) expect(readAssistantSentence(example).kind).not.toBe('unknown');
  });
});
