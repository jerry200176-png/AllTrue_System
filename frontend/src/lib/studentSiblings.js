/** #6951: students of this campus who share a parent with this one (same parent phone, or the same linked guardian). */
export async function fetchSiblings(branchId, studentId, fetcher, headers = { Accept: 'application/json' }) {
  const query = new URLSearchParams({ branch_id: String(branchId), siblings_of: String(studentId), per_page: '20' });
  const res = await fetcher(`/api/v1/students?${query}`, { credentials: 'include', headers });
  if (!res.ok) throw new Error('siblings');
  const json = await res.json();
  return (Array.isArray(json) ? json : json?.data ?? []).filter((s) => Number(s?.id) > 0);
}
