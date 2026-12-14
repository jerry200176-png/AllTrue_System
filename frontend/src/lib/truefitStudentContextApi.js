import { trackedFetch as fetch } from './loadingBar.js';

export async function fetchTrueFitStudentContext({
  token,
  classSessionId,
  studentClassId,
  signal,
} = {}) {
  const params = new URLSearchParams();
  if (classSessionId) {
    params.set('class_session_id', String(classSessionId));
  } else if (studentClassId) {
    params.set('student_class_id', String(studentClassId));
  } else {
    throw new Error('缺少堂次或課程識別碼');
  }

  const res = await fetch(`/api/v1/truefit/student-context?${params.toString()}`, {
    headers: {
      Accept: 'application/json',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
    ...(signal ? { signal } : {}),
  });

  if (res.status === 404) {
    const err = new Error('TrueFit 尚未啟用');
    err.code = 'truefit_disabled';
    throw err;
  }
  if (res.status === 403) {
    const err = new Error('無法讀取此課程的既有學習脈絡');
    err.code = 'truefit_forbidden';
    throw err;
  }
  if (!res.ok) {
    throw new Error(`學習脈絡載入失敗（${res.status}）`);
  }
  return res.json();
}
