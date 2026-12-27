// #6726: one spoken paragraph -> the evaluation form's own fields. Code only: the form's labels split the
// paragraph, a choice is set only when its own word is said, and whatever matches nothing is handed back
// to the teacher instead of being put somewhere.
// ponytail: labels plus a table of common spoken phrases, no model. Other wording stays unmatched; add a
// row to SPOKEN when teachers really say it.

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

// Casual speech with no label. Each row is tried on one whole clause (after OPENING is removed) and takes
// that clause only. Third item: a choice to set, true = keep the whole clause, none = keep the capture.
const OPENING = /^(?:然後|還有|但是|可是|不過|今天|這次|這堂課?|上課時?|課堂上|我們|老師|學生|孩子|同學|他們|[他她我也\s])+/;
const HOMEWORK = '^(?:上次|昨天|回家|的)*(?:作業|功課)(?:有帶(?:但是?|可是|不過)?|[他她都也])*';
const NUMBER = '([\\d.]+|[零〇一二兩三四五六七八九十百]+)';
const SPOKEN = [
  ['HomeworkStatus', new RegExp(`${HOMEWORK}(?:沒有?|忘記|忘了)帶了?$`), 'missing'],
  ['HomeworkStatus', new RegExp(`${HOMEWORK}(?:[只才][寫做]了?一半|沒有?[寫做]完)$`), 'partial'],
  ['HomeworkStatus', new RegExp(`${HOMEWORK}沒有?[寫做]$`), 'incomplete'],
  ['HomeworkStatus', new RegExp(`${HOMEWORK}有?[寫做]完了?$`), 'completed'],
  ['Performance', /^(?:很|都|一直|常常|容易)*(?:不專心|分心)$/, 'bad'],
  ['Performance', /^(?:表現)?(?:很|還算)?普通$/, 'average'],
  ['Performance', /^(?:都|很|非常|蠻|滿)*專心$/, 'good'],
  ['QuizScore', new RegExp(`^(?:週考|小考)?考了\\s*${NUMBER}\\s*分$`)],
  ['QuizScore', new RegExp(`^(?:週考|小考)\\s*${NUMBER}\\s*分$`)],
  ['Progress', /^(?:教了|教到|上了|上到|講了|講到)(?!很久|半天|一半|[\d一二兩三四五幾好]+次)(.+)$/],
  ['StuckPoints', /^(?:有點|一直|還是|都|會)*卡在(?=\S)(?!哪)(.+)$/],
  ['StuckPoints', /^(?!(?:還是|有點|完全|真的|[都也很])+(?:不|搞))(?!.*(?:上次|之前|以前|原本|本來|跟|沒|不會|不是))(.+?)(?:還是|有點|都)*(?:不太會|不太熟|不熟|搞不懂)$/, true],
  ['StuckPoints', /^(?:還是|有點|都)*(?:搞不懂|不太會[算用解背])(.+)$/, true],
  ['Remedy', /^(?:需要|[要會再先])*(?:多練習?|再講一次)(?!.*(?:就|還是))(.+)$/, true],
  ['Remedy', /^(?:需要|[要會再先])*補強(?=\S)(.+)$/],
  ['NextHomework', /^回家要?[寫做](?![了得的不完]|作業|功課)(.+)$/],
  ['NextHomework', /^(?:回家)?的?(?:作業|功課)(?:是|要[寫做])(?![沒有只都不])(.+)$/],
  ['NextWeekTestScope', /^(?:下次|下[週周]|下禮拜|下星期)[要會]?(?:週考|小考|考試|考)(?:要考|範圍)?是?(?![試卷前後完得好差不再會要看慮沒哪]|加油|取消|延)(?!.*[\d一二三四五六七八九十百]\s*分)(.+)$/],
  ['NextCheck', /^下次(?:上課)?[要會再先]*(?:檢查|驗收)(?!什麼|一下$)(.+)$/],
];
// No lookbehind in these patterns: Safari before 16.4 cannot parse it and the page would not load.
// A second phrase or person inside the captured text: two things were said without a pause, so do not pick one.
const MIXED = /教了|上了|講到|不太會|不熟|卡在|搞不懂|多練|再講一次|補強|回家|(?:作業|功課)[是有沒只要]|考了|[週小]考|下次|下[週周]考|專心|分心|(?:^|[^其吉])[他她]|但|可是|不過|然後|而且|所以|因為/;
const CLAUSE_END = /[，。、；;,!！?？\r\n]/;

const LABELS = { HomeworkStatus: '上次作業', Performance: '上課狀況' };
const TEXT_LIMIT = { QuizScore: 32 };
const BOUNDARY = /[\s，。、；;,.!！?？:：]/;
const EDGES = /^[\s，。、；;,.:：是為]+|[\s，、；;,:：]+$/g;

function labelAt(text, i) {
  // 「今天上課…」 and 「今天教了…」 are sentences, not labels: SPOKEN decides, or they go back to the teacher.
  if (/^今天(?:上課(?!本)|[上教][了到])/.test(text.slice(i, i + 5))) return null;
  const atClauseStart = i === 0 || BOUNDARY.test(text[i - 1]);
  let best = null;
  for (const [field, anywhere, clauseStart] of CUES) {
    for (const word of atClauseStart ? [...anywhere, ...clauseStart] : anywhere) {
      if (text.startsWith(word, i) && (!best || word.length > best.word.length)) {
        best = { field, word, full: anywhere.includes(word) };
      }
    }
  }
  return best;
}

function readClause(clause) {
  const body = clause.replace(OPENING, '').replace(/[\s.:：]+$/, '');
  const found = [];
  for (const [field, pattern, keep] of SPOKEN) {
    const match = body.match(pattern);
    if (!match) continue;
    if (match[1] && MIXED.test(match[1])) return null;
    found.push({ field, value: typeof keep === 'string' ? keep : (keep ? body : match[1]).trim() });
  }
  return found.length && found.every(f => f.field === found[0].field) ? found[0] : null;
}

function spokenAt(text, i) {
  let end = i + 1;
  while (end < text.length && (text[end] === '、' || !CLAUSE_END.test(text[end])) && !labelAt(text, end)) end++;
  // 「、」 usually lists things inside one phrase (加法、減法), unless a later item is a phrase of its own.
  const items = text.slice(i, end).split('、');
  const whole = readClause(text.slice(i, end));
  if (whole && items.slice(1).every(item => [undefined, whole.field].includes(readClause(item)?.field))) {
    return { ...whole, start: i, end };
  }
  const first = readClause(items[0]);
  return first && { ...first, start: i, end: i + items[0].length };
}

function findCues(text) {
  const hits = [];
  let clauseStart = true;
  for (let i = 0; i < text.length; i++) {
    const label = labelAt(text, i);
    const spoken = clauseStart && !/\s/.test(text[i]) ? spokenAt(text, i) : null;
    const open = hits[hits.length - 1];
    let useSpoken = Boolean(spoken);
    if (spoken && label) {
      useSpoken = Boolean(CHOICES[spoken.field]) || (!label.full && label.field === spoken.field);
    } else if (spoken && open && open.value === undefined) {
      // Under a label: a comment is free text, and a label with nothing after it yet still wants its content.
      const empty = !text.slice(open.end, i).replace(EDGES, '');
      useSpoken = open.field !== 'Comment' && (!empty || open.field === spoken.field);
    }
    const hit = useSpoken ? spoken : label && { field: label.field, start: i, end: i + label.word.length };
    if (hit) {
      hits.push(hit);
      i = hit.end - 1;
      clauseStart = false;
    } else {
      clauseStart = CLAUSE_END.test(text[i]) || (clauseStart && /\s/.test(text[i]));
    }
  }
  return hits;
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
    if (hit.value !== undefined) {
      const single = CHOICES[hit.field] || hit.field === 'QuizScore';
      const clash = single && fields[hit.field] && fields[hit.field] !== hit.value;
      if (clash || hit.value.length > (TEXT_LIMIT[hit.field] ?? Infinity)) unmatched.push(text.slice(hit.start, hit.end));
      else fields[hit.field] = fields[hit.field] && !single ? `${fields[hit.field]}\n${hit.value}` : hit.value;
      if (value) unmatched.push(value); // the next clause was not recognised: it is not part of this one
      return;
    }
    if (!value) return;
    if (CHOICES[hit.field]) {
      const choice = CHOICES[hit.field].find(([, words]) => words.some(w => value.includes(w)));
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

/** Puts the split result into the form. Typed text is never replaced: spoken text goes on a new line under it. */
export function applyDictation(form, fields) {
  for (const [field, value] of Object.entries(fields)) {
    if (CHOICES[field] || field === 'QuizScore' || !String(form[field] ?? '').trim()) form[field] = value;
    else form[field] = `${form[field]}\n${value}`;
  }
}
