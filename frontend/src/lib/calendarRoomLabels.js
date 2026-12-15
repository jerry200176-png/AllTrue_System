// Keep a stable string key for the <select> and a separately verified name (#676).
export const unknownRoomName = '教室名稱待確認';

export function roomKey(value) {
  const key = String(value ?? '').trim();
  return key === '0' ? '' : key;
}

export function roomNames(rooms) {
  const labels = new Map();
  for (const room of rooms) {
    const id = roomKey(room?.id ?? room?.room_id);
    const name = [room?.name, room?.label, room?.room_name].map(v => String(v ?? '').trim()).find(Boolean);
    if (id && name) labels.set(id, name);
  }
  return labels;
}

export const courseRoomKey = course => roomKey(course?.room_id || course?.RoomID);

// The shared picker can qualify a name with its campus. It is for the screen only (#385).
export function calendarRoomOptions(courses, rooms, shared) {
  const names = roomNames([...shared, ...rooms]);
  const keys = new Set();
  for (const course of courses) {
    const id = courseRoomKey(course);
    if (!id) continue;
    keys.add(id);
    const name = String(course.room_name ?? '').trim();
    if (name && !names.has(id)) names.set(id, name);
  }
  const counts = new Map();
  const options = [...keys].map(id => {
    const name = names.get(id) || unknownRoomName;
    counts.set(name, (counts.get(name) || 0) + 1);
    return { id, name };
  });
  options.sort((a, b) => a.name.localeCompare(b.name, 'zh-Hant', { numeric: true }) || a.id.localeCompare(b.id));
  // A real room may itself be named e.g. 藍天（同名 1）. Reserve those names too.
  const reserved = new Set(counts.keys());
  const seen = new Map();
  for (const option of options) {
    const name = option.name;
    if (counts.get(name) < 2) continue;
    let n = seen.get(name) || 0;
    do {
      n += 1;
      option.name = name + '（同名 ' + n + '）';
    } while (reserved.has(option.name));
    seen.set(name, n);
  }
  return options;
}

export function roomCaption(ids, labels) {
  const names = ids.map(id => labels.get(id) || unknownRoomName);
  if (!names.length) return '';
  const label = names.join('、');
  return label.includes('教室') ? label : '教室 ' + label;
}
