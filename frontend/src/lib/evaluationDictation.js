// #6726: one spoken paragraph -> the evaluation form's own fields. Code only: the form's labels split the
// paragraph, a choice is set only when its own word is said, and whatever matches nothing is handed back
// to the teacher instead of being put somewhere.
// ponytail: cue words only. Free speech with no label ("今天教了…他不太會…") stays unmatched; add the
// model fallback (same shape as ScheduleSentenceModel) when teachers really talk that way.

// Full labels match anywhere. Short everyday words match only at the start of a clause, because they
// also turn up inside ordinary sentences (「學習進度不錯」 must not start a new field).
const CUES = [
  ['NextWeekTestScope', ['下次週考範圍', '下週週考範圍', '週考範圍', '考試範圍'], ['下次週考', '下次小考']],
  ['NextHomework', ['本次作業範圍', '這次作業範圍', '作業範圍'], ['本次作業', '這次作業', '回家作業', '今天作業']],
  ['HomeworkStatus', ['上次作業', '上次功課'], []],
  ['QuizScore', ['週考成績', '小考成績'], ['週考', '小考']],
  ['Progress', ['授課進度', '上課內容'], ['進度', '今天上', '今天教']],
  ['StuckPoints', ['卡在哪裡'], ['卡在', '卡關']],
  ['Remedy', ['這次怎麼補強', '怎麼補強'], ['補強']],
  ['NextCheck', ['下次要驗收什麼', '下次要驗收', '下次驗收'], ['驗收']],
  ['Performance', ['上課狀況', '上課表現', '課堂表現'], ['表現']],
  ['Comment', ['學習進度與家長溝通', '家長溝通', '給家長的話'], ['評語', '備註']],
];

// First match wins, so the negative and partial words come before the plain one they contain.
const CHOICES = {
  HomeworkStatus: [
    ['missing', ['未攜帶', '沒帶', '沒有帶', '忘記帶', '忘了帶']],
    ['partial', ['部分', '一半', '沒寫完', '沒有寫完', '沒做完']],
    ['incomplete', ['未完成', '沒完成', '沒有完成', '沒寫', '沒有寫', '沒做', '沒有做']],
    ['completed', ['完成', '寫完', '有寫', '做完', '有做']],
  ],
  Performance: [
    ['bad', ['不良', '不好', '不佳', '不專心', '很差']],
    ['average', ['普通', '還好', '尚可', '一般']],
    ['good', ['良好', '很好', '不錯', '專心', '認真']],
  ],
};

const LABELS = { HomeworkStatus: '上次作業', Performance: '上課狀況' };
const TEXT_LIMIT = { QuizScore: 32 };
const BOUNDARY = /[\s，。、；;,.!！?？:：]/;
const EDGES = /^[\s，。、；;,.:：是為]+|[\s，、；;,:：]+$/g;

function findCues(text) {
  const hits = [];
  for (let i = 0; i < text.length; i++) {
    const atClauseStart = i === 0 || BOUNDARY.test(text[i - 1]);
    let best = null;
    for (const [field, anywhere, clauseStart] of CUES) {
      for (const word of atClauseStart ? [...anywhere, ...clauseStart] : anywhere) {
        if (text.startsWith(word, i) && (!best || word.length > best.word.length)) best = { field, word };
      }
    }
    if (best) {
      hits.push({ field: best.field, start: i, end: i + best.word.length });
      i += best.word.length - 1;
    }
  }
  return hits;
}

// A plain good word (always the last CHOICES entry) with a "not" earlier in its clause, or a "not enough" right after
// it, is never taken: 「不太專心」「沒有很認真」「還沒全部寫完」 go back to the teacher. A pause can put a comma after 「不太」.
const NOT_ALREADY_A_WORD = /不錯|不過|不僅|不只/g;
const NEGATION = /[不沒無]|從未|並非|很少|很難|缺乏/;
const DANGLING_NOT = /([不沒](?:太|是|有|很|怎麼|夠|算|那麼)*)[\s，、,]+/g;
function saidPlainly(value, word) {
  const text = value.replace(DANGLING_NOT, '$1');
  const parts = text.split(word);
  return parts.length > 1 && parts.every((after, n) => {
    if (n === 0) return true;
    const clause = parts.slice(0, n).join(word).split(/[\s，。、；;,.!！?？:：]|但/).pop();
    return !NEGATION.test(clause.replace(NOT_ALREADY_A_WORD, '')) && !/^度?(?:不夠|不足|不了|不起來|不到)/.test(after);
  });
}

/** @returns {{ fields: Record<string, string>, unmatched: string }} */
export function splitDictation(spoken) {
  const text = String(spoken ?? '').trim();
  const hits = findCues(text);
  const fields = {};
  const unmatched = [];
  const lead = text.slice(0, hits[0]?.start ?? text.length).replace(EDGES, '');
  if (lead) unmatched.push(lead);

  hits.forEach((hit, n) => {
    let value = text.slice(hit.end, hits[n + 1]?.start ?? text.length).replace(EDGES, '').replace(/。$/, '');
    if (!value) return;
    if (CHOICES[hit.field]) {
      const plain = CHOICES[hit.field][CHOICES[hit.field].length - 1];
      const choice = CHOICES[hit.field].find(entry => entry !== plain && entry[1].some(w => value.includes(w)))
        ?? (plain[1].some(w => value.includes(w)) && plain[1].every(w => !value.includes(w) || saidPlainly(value, w)) ? plain : null);
      if (choice) fields[hit.field] = choice[0];
      else unmatched.push(`${LABELS[hit.field]}：${value}`);
      return;
    }
    if (hit.field === 'QuizScore') value = value.replace(/\s*分$/, '');
    if (TEXT_LIMIT[hit.field] && value.length > TEXT_LIMIT[hit.field]) {
      unmatched.push(value);
      return;
    }
    fields[hit.field] = fields[hit.field] ? `${fields[hit.field]}\n${value}` : value; // same label twice: keep both
  });

  return { fields, unmatched: unmatched.join('；') };
}

/** The score and choices already in the form that these fields would change; the teacher confirms them first. */
export function dictationOverwrites(form, fields) {
  return Object.keys(fields).filter(field => {
    const now = String(form[field] ?? '').trim();
    return (CHOICES[field] || field === 'QuizScore') && now && now !== fields[field];
  });
}

/** Puts the split result into the form. Typed text is never replaced: spoken text goes on a new line under it. */
export function applyDictation(form, fields) {
  for (const [field, value] of Object.entries(fields)) {
    if (CHOICES[field] || field === 'QuizScore' || !String(form[field] ?? '').trim()) form[field] = value;
    else form[field] = `${form[field]}\n${value}`;
  }
}
