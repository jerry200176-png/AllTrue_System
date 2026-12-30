import { authedFetch, getAccessToken } from './authedFetch.js';

const positive = (n) => Number.isSafeInteger(n) && n > 0;
const ids = (list) => [...new Set(list.map(Number).filter(positive))];
const validDate = (value) => typeof value === 'string' && /^\d{4}-\d\d-\d\d$/.test(value);
const validTime = (value) => typeof value === 'string' && /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(value);

export function heldQuery(branchId, studentId, names, options) {
  const branch = Number(branchId);
  const student = Number(studentId);
  const subjects = ids(options.filter(s => names.includes(s.value)
    && (s.campus_id == null || Number(s.campus_id) === branch)).map(s => s.id)).sort((a, b) => a - b);
  if (!positive(branch) || !positive(student) || !subjects.length || subjects.length > 20) return null;
  return { branch, student, subjects };
}

// Only the contracts returned by this creation are candidates. The server must
// independently list the same contract as an open, same-subject target.
export function createdContracts(result) {
  if (Array.isArray(result?.members)) return ids(result.members.map(m => m?.student_class_id));
  return ids([result?.student_class_id, ...(Array.isArray(result?.student_class_ids) ? result.student_class_ids : [])]);
}

async function request(path, context, body) {
  const { signal, current } = context;
  const check = () => {
    if (signal.aborted || !current()) throw new Error('scope');
  };
  check();
  const token = await getAccessToken();
  check();
  if (!token) throw new Error('session');
  const res = await authedFetch('/api/v1/' + path, {
    signal, cache: 'no-store', redirect: 'error',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    ...(body ? { method: 'POST', body: JSON.stringify(body) } : {}),
  }, token);
  check();
  if (!res.ok) throw new Error('unavailable');
  const data = await res.json();
  check();
  return data;
}

export async function readRecentLessons(query, context) {
  const params = new URLSearchParams({ branch_id: String(query.branch) });
  query.subjects.forEach(n => params.append('subject_ids[]', String(n)));
  const data = await request('students/' + query.student + '/recent-held-lessons?' + params, context);
  if (!Array.isArray(data?.data) || data.data.length > 50 || typeof data.truncated !== 'boolean'
    || !data.data.every(r => positive(r?.class_session_id) && positive(r.student_class_id)
      && typeof r.locked === 'boolean' && query.subjects.includes(r.subject_id) && validDate(r.date) && validDate(r.closed_on)
      && validTime(r.start_time) && validTime(r.end_time))) throw new Error('lessons');
  return data;
}

export async function previewHeldLesson(row, created, context, choice) {
  if (row.locked !== false) throw new Error('locked');
  const path = 'class-sessions/' + row.class_session_id + '/reassign-contract';
  const { data } = await request(path + '-targets', context);
  if (!Array.isArray(data)) throw new Error('targets');
  const matches = data.filter(t => t?.closed === false && (t.other_subject === undefined || t.other_subject === false)
    && t.id !== row.student_class_id && created.includes(t.id));
  if (!matches.length) throw new Error('unavailable');
  if (matches.length > 1 && choice == null) return { choices: matches.map(t => t.id) };
  const target = choice ?? matches[0].id;
  if (!positive(target) || !matches.some(t => t.id === target)) throw new Error('target');

  // This API defaults to a write. There is deliberately no commit option here.
  const p = await request(path, context, {
    new_student_class_id: target, dry_run: true, reason: '新建課程後預覽同科舊課改掛',
  });
  const validSummary = (v, id) => v?.id === id && Number.isSafeInteger(v.used_sessions)
    && Number.isSafeInteger(v.remaining_sessions);
  if (p?.dry_run !== true || p.class_session_id !== row.class_session_id
    || p.old_student_class_id !== row.student_class_id || p.new_student_class_id !== target
    || !Array.isArray(p.warnings) || ![p.before, p.after].every(s =>
      validSummary(s?.old, row.student_class_id) && validSummary(s?.new, target))) throw new Error('preview');
  return {
    warnings: p.warnings.length,
    changes: ['old', 'new'].map(key => ({ before: p.before[key], after: p.after[key] })),
  };
}
