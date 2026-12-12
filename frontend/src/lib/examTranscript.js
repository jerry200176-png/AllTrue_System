// #6225 歷年段考成績單: flat score rows -> one table per school term and kind of exam, newest term first.
// Row: { round_id, title, date, grade (1..12 = 小一..高三 at that time, or null), subject, score, max_score, is_absent }.
const GRADES = ['小一', '小二', '小三', '小四', '小五', '小六', '國一', '國二', '國三', '高一', '高二', '高三'];

const KINDS = ['段考', '模考', '小考'];
// Exam rounds have no kind field; the director's title says it. Anything not named otherwise is a 段考.
export const examKind = (title) => (/模擬?考|會考|學測/.test(title || '') ? '模考' : /小考|週考|隨堂/.test(title || '') ? '小考' : '段考');

// Taiwan school year: August to January is 上學期, February to July is 下學期. 2027-01 still belongs to 115 上.
export function schoolTerm(date) {
  const [y, m] = String(date || '').split('-').map(Number);
  if (!y || !m) return null;
  return { year: m >= 8 ? y - 1911 : y - 1912, semester: m >= 8 || m === 1 ? 1 : 2 };
}

const fmt = (n) => String(Number(Number(n).toFixed(2)));
// A missing row and an unfilled score are both 「—」, never 0.
export function scoreCell(row) {
  if (row?.is_absent) return '缺考';
  if (row?.score == null) return '—';
  return Number(row.max_score) === 100 || row.max_score == null ? fmt(row.score) : `${fmt(row.score)}/${fmt(row.max_score)}`;
}

export function buildTranscript(rows) {
  const groups = new Map();
  for (const r of rows || []) {
    const t = schoolTerm(r.date), kind = examKind(r.title);
    const key = `${t ? t.year : 0}-${t ? t.semester : 0}-${kind}`;
    if (!groups.has(key)) groups.set(key, { key, kind, order: t ? t.year * 10 + t.semester : 0, term: t, grade: null, exams: new Map(), subjects: new Map() });
    const g = groups.get(key), exam = r.round_id ?? `${r.date}|${r.title}`;
    g.grade ??= GRADES[r.grade - 1] || null;
    if (!g.exams.has(exam)) g.exams.set(exam, { id: exam, date: r.date || '', label: (r.title || '').match(/第\s*[一二三四五1-5]\s*次/)?.[0] || r.title || '未命名' });
    const name = r.subject || '未分科';
    if (!g.subjects.has(name)) g.subjects.set(name, new Map());
    g.subjects.get(name).set(exam, r);
  }
  return [...groups.values()].sort((a, b) => b.order - a.order || KINDS.indexOf(a.kind) - KINDS.indexOf(b.kind)).map((g) => {
    const exams = [...g.exams.values()].sort((a, b) => a.date.localeCompare(b.date));
    const half = g.term ? `${g.term.semester === 1 ? '上' : '下'}學期` : '日期未定';
    return {
      key: g.key, exams,
      title: [g.grade && g.term ? `${g.grade}${half}` : half, g.term && `${g.term.year} 學年`, g.kind !== '段考' && g.kind].filter(Boolean).join('・'),
      subjects: [...g.subjects].map(([name, cells]) => ({ name, cells: exams.map((e) => scoreCell(cells.get(e.id))) })),
    };
  });
}
