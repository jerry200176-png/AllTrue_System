// Keep a stable string key for the <select> and a separately verified name (#676).
export const unknownRoomName = '教室名稱待確認';

// Preserve real numeric room names without stringifying arrays or objects from a malformed response.
export function roomText(value) {
  if (typeof value === 'string') return value.trim();
  return Number.isFinite(value) ? String(value) : '';
}

export function roomKey(value) {
  const key = roomText(value);
  return key === '0' ? '' : key;
}

export function roomNames(rooms) {
  const labels = new Map();
  for (const room of rooms) {
    const id = roomKey(room?.id ?? room?.room_id);
    const name = [room?.name, room?.label, room?.room_name].map(roomText).find(Boolean);
    if (id && name) labels.set(id, name);
  }
  return labels;
}

export const courseRoomKey = course => roomKey(course?.room_id || course?.RoomID);

// The screen may show a shared campus. Paper uses only the local or course name (#385).
// Give both forms of each name the same suffix before projecting a date range (#676).
export function calendarRoomDirectory(courses, rooms, shared = [], pinnedRooms = []) {
  const local = roomNames(rooms);
  const picker = roomNames(shared);
  const pinned = roomNames(pinnedRooms);
  const assigned = new Map();
  for (const course of courses) {
    const id = courseRoomKey(course);
    if (!id) continue;
    if (!assigned.get(id)) assigned.set(id, roomText(course.room_name));
  }

  const counts = new Map();
  const records = [...assigned].map(([id, fallback]) => {
    const paper = local.get(id) || fallback || unknownRoomName;
    const screen = local.get(id) || picker.get(id) || paper;
    for (const name of new Set([screen, paper])) counts.set(name, (counts.get(name) || 0) + 1);
    return { id, screen, paper };
  });
  // Real names can include the suffix. Also reserve the select's reset option and the unassigned label.
  const taken = new Set(['全部教室', '未設定教室', ...pinned.values()]);
  const options = [];
  const printable = [];
  const nextNumber = new Map();
  for (const { id, screen, paper } of records.sort((a, b) => a.id.localeCompare(b.id, 'en', { numeric: true }))) {
    const fixed = pinned.get(id);
    let suffix = '';
    if (!fixed && [screen, paper].some(name => counts.get(name) > 1 || taken.has(name))) {
      let n = nextNumber.get(paper) || 0;
      do {
        n += 1;
        suffix = '（同名 ' + n + '）';
      } while ([screen, paper].some(name => counts.has(name + suffix) || taken.has(name + suffix)));
      nextNumber.set(paper, n);
    }
    options.push({ id, name: fixed || screen + suffix });
    printable.push({ id, name: fixed || paper + suffix });
    taken.add(screen + suffix);
    taken.add(paper + suffix);
  }
  options.sort((a, b) => a.name.localeCompare(b.name, 'zh-Hant', { numeric: true }) || a.id.localeCompare(b.id));
  return { options, printable };
}

export function calendarRoomOptions(courses, rooms, shared) {
  return calendarRoomDirectory(courses, rooms, shared).options;
}

export function roomCaption(ids, labels) {
  const names = ids.map(id => labels.get(id) || unknownRoomName);
  if (!names.length) return '';
  const label = names.join('、');
  return label.includes('教室') ? label : '教室 ' + label;
}
