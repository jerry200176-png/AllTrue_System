// A selected learner is an identity. Only a typed search should match similar names.
export function applyLearningStudent(params, id, name) {
  if (id) params.set('student_id', String(id));
  else if (name) params.set('student_name', name);
}

// Reject mixed pages during an older-server rollout, including any page of an export.
export function matchesLearningStudent(rows, id) {
  return Array.isArray(rows) && (!id || rows.every(row => Number(row?.student_id) === Number(id)));
}
