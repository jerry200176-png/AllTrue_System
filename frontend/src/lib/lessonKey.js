/** One lesson as read: contract, date, start and session id. Any change to them is another key. */
export const lessonKey = ({ studentClassId, date, startTime, id }) => `${studentClassId}|${date}|${String(startTime || '').slice(0, 5)}|${id || ''}`;
