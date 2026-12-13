import { addDays, formatMd } from './learningPlanGantt';
import { dayLabel, weekRangeText, weekStartOf, weekTaskProgress } from './studyWeek';

const weeks = { 上週: -7, 本週: 0, 下週: 7 };
const days = { 昨天: -1, 今天: 0, 明天: 1, 後天: 2 };
const help = '想看哪一天或哪一週的讀書任務？可以問「這週還有哪些功課沒做？」';

// Interpret a small set of family questions locally. Reject unknown qualifiers rather than dropping them.
export function studyQuestion(raw, today, previous = null) {
  const text = raw.normalize('NFKC').replace(/[\s，,。！？!?、]/g, '')
    .replace(/禮拜|星期|周/g, '週').replace(/個週/g, '週').replace(/這一?週/g, '本週')
    .replace(/([上下])一週/g, '$1週');
  if (previous?.confirmDue) {
    if (/^(?:好啊?|是的?|對|可以|想看)$/.test(text)) return previous.confirmDue;
    previous = null;
  }
  if (/請假|補課|幫我(改|送|填|做|完成)|打勾|標記|取消|刪除/.test(text)) {
    return { message: '這裡只能查讀書任務，沒有送出或更改資料。' };
  }
  if (!text || /孩子們|其他|別人|同學|哥哥|弟弟|姊姊|姐姐|妹妹|所有孩子/.test(text)) {
    return { message: '一次只查目前孩子的任務。要查其他孩子，請先切換孩子。' };
  }

  const dates = text.match(/上週|本週|下週|昨天|今天|明天|後天/g) ?? [];
  if (dates.length > 1) return { message: '一次可以看一天或一週，想先看哪個日期？' };
  const request = text.replace(dates[0] ?? '', '')
    .replace(/^(?:請問|我想知道|想看|幫我查|請幫我查|那|換成|改看|再看|看看)/, '')
    .replace(/(?:我家|我的)?孩子/, '').replace(/[呢嗎啊呀吧了的]/g, '');
  const rest = request.replace(/(讀書任務|讀書|任務|作業|功課|進度|幾項|幾個|幾件|哪些|多少|什麼|怎麼樣|如何|還有|還|有|全部|都|已經|已|尚未|未|沒|完成|做完|寫完|做|寫|要|需要|可以|看|一共|總共|項|個|件|剩下|剩|到期|安排|是|了)/g, '');
  if (rest) return { message: help };
  const unfinished = /(?:沒有?|未)(?:完成|做完?|寫完?)/g;
  const pending = /剩|還有|要做|要寫/.test(request) || unfinished.test(request);
  const completed = /已(?:經)?(?:完成|做完|寫完)|(?:完成|做完|寫完)(?:幾|多少|哪些|什麼)/.test(request.replace(unfinished, ''));
  if (pending && completed) return { message: '要先看還沒完成，還是已經完成的任務？' };
  const summary = /進度|全部|都|功課|讀書|任務|作業|安排|完成|到期/.test(request);
  const intent = pending ? 'pending' : completed ? 'completed' : summary ? 'summary' : null;
  if (!intent && (request || !previous || !dates.length)) return { message: help };

  const date = dates[0];
  const day = date in days ? addDays(today, days[date]) : !date ? previous?.day : null;
  const start = day ? weekStartOf(day)
    : date in weeks ? addDays(weekStartOf(today), weeks[date]) : previous?.start;
  if (!start) return { message: help, clarify: { intent } };
  const query = { intent: intent || previous.intent, start, day: day || null };
  // The API filters by due_date. A task completed today may be absent from this entire week.
  if (date && completed && !request.includes('到期')) {
    const between = text.slice(text.indexOf(date) + date.length, text.search(/完成|做完|寫完/));
    if (!/功課|作業|任務/.test(between)) {
      return { message: `改查 ${day ? formatMd(day) : weekRangeText(start)} 到期的任務`, clarify: { confirmDue: query } };
    }
  }
  return query;
}

const duePeriod = ({ day, start }) => `${day ? dayLabel(day) : weekRangeText(start)} 到期`;

function dayRows(tasks, day) {
  return day ? tasks.filter((row) => row.due_date === day) : tasks;
}

// One local choice from this child's visible list. No title, lookup key or generated markup in the decision.
export function studyFocus(tasks, start, today) {
  const dueToday = weekTaskProgress(dayRows(tasks, today));
  const day = dueToday.status === 'ok' && dueToday.done < dueToday.total ? today : null;
  const progress = day ? dueToday : weekTaskProgress(tasks);
  if (progress.status !== 'ok' || progress.done === progress.total) return null;
  return {
    label: `${day ? `${dayLabel(day)} ` : '這一週'}還有 ${progress.total - progress.done} 項未完成`,
    question: { intent: 'pending', start, day },
  };
}

export function studyAnswer(question, tasks, partial, compact = false) {
  const { intent, day } = question;
  const period = duePeriod(question);
  if (partial) return `${period} 的清單不完整，暫時無法確認完成情況。`;
  const rows = dayRows(tasks, day);
  const progress = weekTaskProgress(rows);
  if (progress.status !== 'ok') return `沒有安排 ${period}的讀書任務。`;
  const { done, total } = progress;
  if (intent === 'summary') return `${period} 共 ${total} 項，完成 ${done} 項，還有 ${total - done} 項。`;
  const finished = intent === 'completed';
  const matches = rows.filter((t) => Boolean(t.done_at) === finished);
  if (!matches.length) return finished ? `${period} 有 ${total} 項任務，目前完成 0 項。` : `${period} 的 ${total} 項任務都完成了。`;
  const first = matches.slice(0, 3).map((t) => `${day ? '' : dayLabel(t.due_date) + ' '}${t.title}`).join('、');
  const names = `${first}${matches.length > 3 ? '。其餘請看下方清單。' : '。'}`;
  if (compact) return names;
  return `${period} ${finished ? '已完成' : '還有'} ${matches.length} 項${finished ? '' : '沒完成'}。\n${names}`;
}
