const PATH = '/api/v1/assistant-sentences';

/**
 * #6468: keeps the shape of one sentence (sentenceShape: closed values and booleans), never the sentence itself.
 * `understood` is null when the timetable could not be read. Returns report(outcome): confirmed, changed, cancelled or not_opened.
 * It never throws and nobody waits for it: a lost record must not get in the director's way.
 */
export function recordSentence({ token, branchId, shape, understood, action = null }) {
  const send = async (method, path, body) => {
    try {
      const response = await fetch(path, {
        method,
        keepalive: true, // still sent when the page is left right after
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
        body: JSON.stringify({ branch_id: branchId, ...body }),
      });
      return response.ok ? await response.json() : null;
    } catch {
      return null;
    }
  };
  const saved = send('POST', PATH, { ...shape, understood, action });
  let last = saved; // outcomes go one after another, so a late save lands after "cancelled"
  return (outcome) => {
    last = last.then(async () => {
      const row = await saved;
      if (row?.id) await send('PATCH', `${PATH}/${row.id}`, { outcome, key: row.key });
    });
    return last;
  };
}
