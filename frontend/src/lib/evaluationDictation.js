// #6726: one spoken paragraph -> the evaluation form's own fields. Code only: the form's labels split the
// paragraph, a choice is set only when its own word is said, and whatever matches nothing is handed back
// to the teacher instead of being put somewhere.
// ponytail: labels plus a table of common spoken phrases, no model. Other wording stays unmatched; add a
// row to SPOKEN when teachers really say it.

// Full labels match anywhere. Short everyday words match only at the start of a clause, because they
// also turn up inside ordinary sentences (「學習進度不錯」 must not start a new field).
const CUES = [
  ['NextWeekTestScope', ['下次週考範圍', '下週週考範圍', '下次考試範圍', '下週考試範圍', '下周考試範圍', '週考範圍', '考試範圍'], ['下次週考', '下次小考']],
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
// All that may be dropped from a whole-clause answer: 「他」「我」「學生」 can begin the subject itself (他動詞, 我國歷史).
const CONNECTIVE = /^(?:然後|還有|但是|可是|不過|\s)+/;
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
  ['NextHomework', /^(?:回家)?的?(?:作業|功課)(?:是(?!非)|要[寫做])(?![沒有只都不])(.+)$/],
  ['NextWeekTestScope', /^(?:下次|下回|下[週周]|下禮拜|下星期)[要會]?(?:週考|小考|考試|考)(?:要考|範圍)?(?:是(?!非|否))?(?!是(?!非)|[試卷前後完得好差不再會要看慮沒]|範圍|加油|取消|延)(?!.*[\d一二三四五六七八九十百]\s*分)(.+)$/],
  ['NextCheck', /^下次(?:上課)?[要會再先]*(?:檢查|驗收)(?!什麼|一下$)(.+)$/],
];
// No lookbehind in these patterns: Safari before 16.4 cannot parse it and the page would not load.
const NEXT = '下(?:次|回|個?(?:[週周]|禮拜|星期))[一二三四五六日天]?[要會]?';
// 「…下星期考…」 in the middle of a clause: the one place where a clause without a pause may be split.
const EXAM = new RegExp(`${NEXT}[週小]?考`);
// Joined words around that place mean it is not a new phrase (教了加法準備下星期考…, 下星期考的範圍).
const JOINED = /考|(?:為了|準備|如果|要是|以便|[下等到給在跟和或是說有的])$/;
// A second phrase or person inside the captured text: two things were said without a pause, so do not pick one.
const MIXED = new RegExp(`${NEXT}(?:(?:不(?:是|會|要)?|沒(?:有)?)?[週小]?考|$)|${/[教上講][了到]|不太會|不熟|卡在|搞不懂|多練|再講一次|補強|回家|(?:作業|功課)[是有沒只要]|考了|[週小]考|下次|專心|分心|(?:^|[^其吉])[他她]|但|可是|不過|然後|而且|所以|因為/.source}`);
// A pending scope is not an assignment, even when it follows a complete chapter list.
const PENDING_EXAM = /(?:沒(?:有)?|未|待|再|另行)\s*(?:確定|確認|決定|定案|訂定|排定|公布|公佈|宣布|通知)|(?:未|沒(?:有)?|待)定|還在(?:討論|確認|考慮)|暫時?不確定/;
const UNCERTAIN_EXAM = /還是(?:第|[0-9一二三四五六七八九十])|不是(?!非)|並非|不(?:一定|會|用|要|再|考|包含|確定|清楚|知道)|沒(?:有)?考|取消|延期|延後|可能|也許|暫定|大概|好像|應該|或許|說不定/;
const CLAUSE_END = /[，。．、；;,!！?？\r\n]/;
// 「下次考第二章，還沒確定」: a pause (or the comma added after each heard sentence) must not detach the doubt.
const DOUBT = `(?:但是?|可是|不過|因為|我|老師|學校|範圍|考試|目前|現在|都|也|還|[\\s])*(?:${PENDING_EXAM.source}|不太?(?:一定|確定|清楚|知道)|取消|延期|延後|暫定|可能|也許|大概|好像|應該|或許|說不定)[了喔的吧啦]?\\s*`;
const DOUBT_AFTER = new RegExp(`^${CLAUSE_END.source}+${DOUBT}(?:$|${CLAUSE_END.source})`);
const DOUBT_BEFORE = new RegExp(`(?:^|${CLAUSE_END.source})${DOUBT}${CLAUSE_END.source}+\\s*(?:${NEXT})?\\s*$`);
const uncertainExam = (text) => PENDING_EXAM.test(text) || UNCERTAIN_EXAM.test(text);
const QUESTION = /[?？嗎]|呢$|請問|可否|能否|是否|是不是|有沒有|要不要|能不能|可不可以|[什甚][麼么]|啥|哪(?!吒)|幾(?!何)/;
const UNCERTAIN_EXAM_PREFIX = new RegExp(`(?:不是|並非|不會|不用|不能|不|沒(?:有)?|別)(?:知道|確定|決定|說|提到|宣布|公布)?\\s*(?:${NEXT})?\\s*$|(?:聽說|可能|也許)\\s*(?:${NEXT})?\\s*$`);
const NEGATED_LABEL = /(?:不要|不可以|不能|不是|別|勿|並非|沒有)\s*(?:把|將|說|寫成|填成)?[\s，。．、；;,]*$/;

// A "not" and the words that soften it.
const SOFT_NOT = '[不沒](?:太|是|有|很|怎麼|夠|算|那麼)*';
const LABELS = { HomeworkStatus: '上次作業', Performance: '上課狀況' };
// The same limits as the backend's create and update rules (LearningRecordController): longer text cannot be saved.
const SCORE_LIMIT = 32;
const TEXT_LIMIT = 2000;
const BOUNDARY = /[\s，。．、；;,.!！?？:：]/;
const EDGES = /^[\s，。．、；;,.:：!！?？]+|[\s，．、；;,:：]+$/g;
// 「授課進度是：…」 and 「週考是 85」: here 是 only links. Anywhere else it may be content (是非題, 為什麼).
const LINK_BEFORE_SEPARATOR = /^\s*[是為](?=[\s，、；;,:：])/;
const LINK_BEFORE_NUMBER = /^[是為]\s*(?=[\d零一二兩三四五六七八九十百])/;
// Ordinary words that only begin like the short cues 今天上 and 今天教: a sentence, not a label.
const NOT_A_CUE = /^今天(?:上課(?!本)|上[午台學]|教室|[上教][了到])/;

function labelAt(text, i) {
  // 「今天上課…」 and 「今天教了…」 are sentences, not labels: SPOKEN decides, or they go back to the teacher.
  if (NOT_A_CUE.test(text.slice(i, i + 5))) return null;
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
  const whole = clause.replace(CONNECTIVE, '').replace(/[\s.:：]+$/, '');
  const body = whole.replace(OPENING, '');
  const found = [];
  for (const [field, pattern, keep] of SPOKEN) {
    const match = body.match(pattern);
    if (!match) continue;
    if (field === 'NextWeekTestScope' && (QUESTION.test(body) || uncertainExam(match[1]))) return null;
    if (match[1] && MIXED.test(match[1])) return null;
    found.push({ field, value: typeof keep === 'string' ? keep : (keep ? whole : match[1]).trim() });
  }
  return found.length && found.every(f => f.field === found[0].field) ? found[0] : null;
}

// A pause right after 「不太」「沒有很」: the next clause is what it negates, so neither is read as a phrase of its own.
const ENDS_WITH_NOT = new RegExp(`${SOFT_NOT}[\\s，。．、；;,!！?？]*$`);

function readList(text, i, end) {
  // 「、」 usually lists things inside one phrase (加法、減法), unless a later item is a phrase of its own.
  const clause = text.slice(i, end);
  const items = clause.split('、');
  for (let n = Math.min(items.length, 20); n > 0; n--) { // 20: a pasted endless list must not freeze the page
    const said = items.slice(0, n).join('、');
    const read = ENDS_WITH_NOT.test(said) ? null : readClause(said);
    // A qualification at the end of an exam list can apply to its earlier items.
    if (read?.field === 'NextWeekTestScope' && (QUESTION.test(clause) || uncertainExam(clause))) return null;
    if (read && items.slice(1, n).every(item => [undefined, read.field].includes(readClause(item)?.field))) {
      return { ...read, start: i, end: i + said.length };
    }
  }
  return null;
}

// 「教了加法下星期考第二章」: split before the exam only when both halves read on their own, else the teacher decides.
function splitBeforeExam(text, i, end) {
  const cut = i + 1 + text.slice(i + 1, end).search(EXAM);
  if (cut === i) return null;
  const said = text.slice(i, cut).trimEnd();
  const read = ENDS_WITH_NOT.test(said) ? null : readClause(said);
  const exam = readList(text, cut, end);
  if (!read || JOINED.test(read.value) || exam?.field !== 'NextWeekTestScope' || read.field === exam.field || exam.value.includes('的')) return null;
  return { ...read, start: i, end: i + said.length, split: true };
}

function nextBoundary(text, end) {
  while (end < text.length && (text[end] === '、' || !CLAUSE_END.test(text[end])) && !labelAt(text, end)) end++;
  return end;
}

function spokenAt(text, i) {
  if (ENDS_WITH_NOT.test(text.slice(Math.max(0, i - 20), i))) return null; // 20: enough for the longest one and its pause
  const end = nextBoundary(text, i + 1);
  if (/[?？]/.test(text[end] ?? '') || isQuestion(text.slice(i, end))) return null;
  const read = splitBeforeExam(text, i, end) ?? readList(text, i, end);
  if (read?.field === 'NextWeekTestScope'
    && (DOUBT_AFTER.test(text.slice(read.end)) || DOUBT_BEFORE.test(text.slice(Math.max(0, i - 48), i)))) return null;
  return read;
}

// Under a label the teacher has already said where it goes, so 「多做幾題」 and 「前幾課」 are content there.
// Only a clause that itself asks is held back; the exam scope and unlabelled speech keep the strict check.
const ASKS = /[?？]|[嗎呢]$|^(?:請問|可否|能否|是否|是不是|[什甚][麼么]|啥|哪(?!吒)|幾[頁課章題]$)|第幾/;
function isQuestion(value, field) {
  // An explicit parent-facing comment is prose. Its questions are part of the message.
  if (field === 'Comment') return false;
  // A past lesson can report an indefinite number of exercises or name an embedded topic.
  let content = value.trim()
    .replace(/^((?:今天\s*)?(?:教了|上了|講了)\s*)幾題(?=\s*(?:應用|練習|計算|選擇|是非)題)/, '$1')
    .replace(/^((?:今天\s*)?(?:教[了到]|上[了到]|講[了到]|卡在)\s*)為[什甚][麼么]/, '$1');
  if (field === 'Progress' || field === 'StuckPoints') {
    content = content.replace(/^\s*[:：]?\s*為[什甚][麼么]/, '');
  }
  if (field && field !== 'NextWeekTestScope') return ASKS.test(content.replace(EDGES, ''));
  return QUESTION.test(content);
}

function findCues(text) {
  const hits = [];
  let clauseStart = true;
  for (let i = 0; i < text.length; i++) {
    const open = hits[hits.length - 1];
    let label = labelAt(text, i);
    if (label) {
      // 「不要把上次作業寫成已完成」 describes a label, even without the word 評語.
      const prefix = text.slice(Math.max(0, i - 48), i);
      const explicit = label.full && /\s/.test(text[i - 1]) && /[:：]/.test(text[i + label.word.length]);
      if (NEGATED_LABEL.test(prefix) || (open?.field === 'Comment' && !clauseStart && !explicit)) label = null;
      if (label) {
        const start = i + label.word.length;
        const end = nextBoundary(text, start);
        const clause = text.slice(start, end);
        const before = text.slice(Math.max(open?.end ?? 0, i - 48), i).split(CLAUSE_END).pop();
        if (isQuestion(before, open?.field) || (label.field !== 'Comment' && /[?？]/.test(text[end] ?? ''))
          || isQuestion(clause, label.field)
          || (label.field === 'NextWeekTestScope' && (ENDS_WITH_NOT.test(prefix)
            || UNCERTAIN_EXAM_PREFIX.test(prefix) || DOUBT_BEFORE.test(prefix) || PENDING_EXAM.test(before) || uncertainExam(clause)))) label = null;
      }
    }
    const spoken = clauseStart && !/\s/.test(text[i]) ? spokenAt(text, i) : null;
    let useSpoken = Boolean(spoken);
    if (spoken && label) {
      useSpoken = Boolean(CHOICES[spoken.field]) || (!label.full && label.field === spoken.field);
    } else if (spoken && open && open.value === undefined) {
      // Under a label: a comment is free text, and a label with nothing after it yet still wants its content.
      const empty = !text.slice(open.end, i).replace(EDGES, '');
      // A choice label reads its own choice, so its whole answer is judged together.
      const same = open.field === spoken.field;
      useSpoken = open.field !== 'Comment' && (empty ? same : !(same && CHOICES[open.field]));
    }
    const hit = useSpoken ? spoken : label && { field: label.field, start: i, end: i + label.word.length };
    if (hit) {
      hits.push(hit);
      i = hit.end - 1;
      clauseStart = Boolean(hit.split);
    } else {
      clauseStart = CLAUSE_END.test(text[i]) || (clauseStart && /\s/.test(text[i]));
    }
  }
  return hits;
}

// A choice word with a "not" earlier in its clause, or a "not enough" right after it, is never taken: 「不太專心」「沒有很認真」「還沒全部寫完」 go back to the teacher. A pause can put a comma after 「不太」.
const NOT_ALREADY_A_WORD = /不錯|不過|不僅|不只/g;
const NEGATION = /[不沒無]|從未|並非|很少|很難|缺乏/;
const DANGLING_NOT = new RegExp(`(${SOFT_NOT})[\\s，、,]+`, 'g');
function saidPlainly(value, word) {
  const text = value.replace(DANGLING_NOT, '$1');
  const parts = text.split(word);
  return parts.length > 1 && parts.every((after, n) => {
    if (n === 0) return true;
    const clause = parts.slice(0, n).join(word).split(/[\s，。、；;,.!！?？:：]|但/).pop();
    return !NEGATION.test(clause.replace(NOT_ALREADY_A_WORD, '')) && !/^度?(?:不夠|不足|不了|不起來|不到)/.test(after);
  });
}

// The plain good words (always the last CHOICES entry) must all be meant; for the others one is enough.
function choiceIn(field, text) {
  const plain = CHOICES[field][CHOICES[field].length - 1];
  const other = CHOICES[field].find(entry => entry !== plain && entry[1].some(w => saidPlainly(text, w)));
  if (other) return other;
  const said = plain[1].filter(w => text.includes(w));
  return said.length && said.every(w => saidPlainly(text, w)) ? plain : null;
}

// Words that add nothing to a choice. A clause with anything else in it is also handed back whole.
const FILLER = /已經?|今天|上課|表現|作業|功課|全部|完成|非常|特別|十分|相當|[都很也還蠻滿算有是只才寫做的了\s.:：]/g;

/** @returns {{ choice: string, rest: string } | null} null: no choice, or two different ones; the teacher decides. */
function readChoice(field, value) {
  const choice = choiceIn(field, value);
  if (!choice) return null;
  const rest = [];
  for (const clause of value.split(/[，。、；;,!！?？\r\n]+/).filter(c => c.trim())) {
    const own = choiceIn(field, clause);
    if (own && own !== choice) return null;
    const extra = choice[1].reduce((left, w) => left.split(w).join(''), clause).replace(FILLER, '');
    if (!own || extra) rest.push(clause.trim());
  }
  return { choice: choice[0], rest: rest.join('，') };
}

const append = (now, value) => (String(now ?? '').trim() ? `${now}\n${value}` : value);

/**
 * `form` is what is already typed: spoken text goes under it, and both together must fit the field.
 * @returns {{ fields: Record<string, string>, unmatched: string }}
 */
export function splitDictation(spoken, form = {}) {
  const text = String(spoken ?? '').trim();
  const hits = findCues(text);
  const fields = {};
  const unmatched = [];
  const lead = text.slice(0, hits[0]?.start ?? text.length).replace(EDGES, '');
  if (lead) unmatched.push(lead);

  // One answer into its field, or `said` back to the teacher. A choice or score keeps its first answer: a second,
  // different one is for the teacher to settle. Text that would not fit the field stays whole.
  const put = (field, value, said) => {
    const one = CHOICES[field] || field === 'QuizScore';
    const next = one ? value : append(fields[field], value); // same text field twice: keep both
    const fits = one ? value.length <= SCORE_LIMIT : append(form[field], next).length <= TEXT_LIMIT;
    if (fits && !(one && fields[field] && fields[field] !== value)) fields[field] = next;
    else unmatched.push(said);
    return fields[field] === next;
  };

  hits.forEach((hit, n) => {
    const end = hits[n + 1]?.start ?? text.length;
    const said = text.slice(hit.start, end).replace(EDGES, '').replace(/。$/, '');
    let value = text.slice(hit.end, end).replace(LINK_BEFORE_SEPARATOR, '').replace(EDGES, '').replace(/。$/, '');
    if (hit.value !== undefined) {
      put(hit.field, hit.value, text.slice(hit.start, hit.end));
      if (value) unmatched.push(value); // the next clause was not recognised: it is not part of this one
      return;
    }
    if (!value) return;
    if (isQuestion(value, hit.field) || (hit.field === 'NextWeekTestScope' && uncertainExam(value))) {
      unmatched.push(said);
      return;
    }
    if (CHOICES[hit.field]) {
      const read = readChoice(hit.field, value);
      if (!read) unmatched.push(`${LABELS[hit.field]}：${value}`);
      else if (put(hit.field, read.choice, said) && read.rest) unmatched.push(read.rest);
      return;
    }
    if (hit.field === 'QuizScore') value = value.replace(LINK_BEFORE_NUMBER, '').replace(/\s*分$/, '');
    put(hit.field, value, hit.field === 'QuizScore' && value.length > SCORE_LIMIT ? value : said);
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
    form[field] = CHOICES[field] || field === 'QuizScore' ? value : append(form[field], value);
  }
}
