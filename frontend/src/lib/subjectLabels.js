/**
 * Normalize subject rows and disambiguate duplicate names across campuses
 * only when two or more visible options share the same name.
 */
export function formatSubjectOptions(rawSubjects, branches = []) {
  if (!Array.isArray(rawSubjects)) return [];

  const branchNameById = new Map();
  if (Array.isArray(branches)) {
    for (const b of branches) {
      const id = Number(b?.id);
      const name = String(b?.name || '').trim();
      if (Number.isFinite(id) && name) {
        branchNameById.set(id, name);
      }
    }
  }

  const normalized = rawSubjects
    .map((s) => {
      const id = Number(s?.id);
      const name = String(s?.name || s?.Subject_Name || '').trim();
      const rawCampus = s?.campus_id ?? s?.CampusID ?? null;
      const campusId = rawCampus === null || rawCampus === '' ? null : Number(rawCampus);
      return {
        id,
        name,
        campus_id: Number.isFinite(campusId) ? campusId : null,
      };
    })
    .filter((s) => Number.isFinite(s.id) && s.id > 0 && s.name !== '');

  const counts = new Map();
  for (const s of normalized) {
    counts.set(s.name, (counts.get(s.name) || 0) + 1);
  }

  return normalized.map((s) => {
    if ((counts.get(s.name) || 0) <= 1) {
      return { ...s, displayName: s.name };
    }
    if (s.campus_id === null) {
      return { ...s, displayName: `${s.name}（共用）` };
    }
    const branchName = branchNameById.get(s.campus_id);
    const suffix = branchName || `分校 #${s.campus_id}`;
    return { ...s, displayName: `${s.name}（${suffix}）` };
  });
}
