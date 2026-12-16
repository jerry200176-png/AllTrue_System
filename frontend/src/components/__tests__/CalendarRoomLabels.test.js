import { afterEach, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';
import SmartCalendar from '../../pages/SmartCalendar.vue';
import TeacherColumnHeader from '../calendar/TeacherColumnHeader.vue';
import { mapCalendarCourse } from '../../lib/calendarCourseLoad.js';
import fc from 'fast-check';
import { calendarRoomDirectory, calendarRoomOptions } from '../../lib/calendarRoomLabels.js';
import { buildDayGrid, filterPrintRows, projectPrintRows, serializePrintableRows } from '../../lib/calendarPrint.js';

const course = (id, room, teacher = id) => mapCalendarCourse({
  id, room_id: room, teacher_id: teacher, teacher_name: '老師' + teacher, subject: 'Math',
  student_id: id, day_of_week: 2, start_time: '15:00', end_time: '17:00', status: 'active',
});
let wrapper;
async function open(role = 'director', userId = 1) {
  vi.stubGlobal('fetch', vi.fn(async () => Response.json([])));
  vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  wrapper = shallowMount(SmartCalendar, {
    props: { userRole: role, userId, branchId: 9 },
    global: { stubs: { TeacherColumnHeader: false }, renderStubDefaultSlot: true },
  });
  await flushPromises();
  const s = wrapper.vm.$.setupState;
  s.hideEmptyTeacherColumns = false;
  s.teachers = [];
  return s;
}
async function openSignedIn() {
  // Mount with the same user who owns the subsequent request.
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'fixture', user: { id: 1, role: 'director' } }));
  const state = await open();
  fetch.mockClear(); // Ignore the initial load when checking the next request.
  return state;
}
afterEach(() => {
  wrapper?.unmount();
  vi.unstubAllGlobals();
  localStorage.clear();
});

it('matches numeric IDs, string IDs, aliases and the actual name in both directions', async () => {
  const s = await open();
  s.roomList = [{ id: '60', name: '藍天' }, { id: 64, name: '105' }];
  s.courses = [course(1, 60), { ...course(2, '60'), teacher_name: '老師1' }, course(3, '64')];
  await flushPromises();
  const select = wrapper.get('[aria-label="依教室篩選"]');
  expect(select.findAll('option').map(o => o.text()).sort()).toEqual(['全部教室', '藍天', '105'].sort());
  await select.setValue('60');
  expect(s.visibleTeachers.map(t => t.username)).toEqual(['老師1']);
  expect(s.visibleTeachers[0].alias_ids).toEqual([1, 2]);
  expect(wrapper.getComponent(TeacherColumnHeader).get('.teacher-col-room').text()).toBe('教室 藍天');
  s.editingCourseId = 1;
  expect(s.sessionEditSession.roomName).toBe('教室 藍天');
  await select.setValue('64');
  expect(s.visibleTeachers.map(t => t.username)).toEqual(['老師3']);
  await select.setValue('');
  expect(s.visibleTeachers).toHaveLength(2);
});

it('uses the shared picker label on screen and keeps the campus out of the printout (#385)', async () => {
  const s = await open();
  const c = mapCalendarCourse({ ...course(1, 60), room_name: '月亮' });
  s.courses = [c];
  expect(s.visibleTeachers[0].roomLabel).toBe('教室 月亮');
  s.pickerRoomList = [{ id: '60', name: '月亮（共用校）' }];
  expect(s.visibleTeachers[0].roomLabel).toBe('教室 月亮（共用校）');
  expect(s.roomList).toEqual([]);
  const [row] = projectPrintRows({
    courses: [c], rooms: s.roomList, range: { start: '2026-12-01', end: '2026-12-31' },
    sessions: [{ id: 1, student_class_id: 1, session_date: '2026-12-15', start_time: '15:00', end_time: '17:00' }],
  });
  expect(row.roomLabel).toBe('月亮');
});

it('distinguishes two same-name rooms, an unnamed room and no assigned room', async () => {
  const s = await open();
  s.roomList = [{ id: 1, name: '藍天' }, { id: 2, name: '藍天' }];
  s.courses = [course(1, 1), course(2, 2), course(3, 777), course(4, null)];
  await flushPromises();
  const select = wrapper.get('[aria-label="依教室篩選"]');
  const names = select.findAll('option').map(o => o.text());
  expect(names).toContain('教室名稱待確認');
  expect(names.join(' ')).not.toContain('777');
  expect(new Set(names).size).toBe(4);
  expect(s.visibleTeachers.find(t => t.id === 4).roomLabel).toBe('');
  for (const id of [1, 2, 777]) {
    await select.setValue(String(id));
    expect(s.visibleTeachers.map(t => t.id)).toEqual([id === 777 ? 3 : id]);
  }
});

it('keeps the original teacher-only scope and never displays an unidentified room ID', async () => {
  const s = await open('teacher', 1);
  s.courses = [course(1, 60), course(2, 70)];
  expect(s.visibleTeachers.map(t => t.id)).toEqual([1]);
  expect(s.visibleTeachers[0].roomLabel).toBe('教室名稱待確認');
  expect(wrapper.find('[aria-label="依教室篩選"]').exists()).toBe(false);
});

it('drops a late campus list and the original room selection even when the next list fails', async () => {
  const s = await openSignedIn();
  s.roomList = [{ id: 60, name: '舊教室' }];
  s.pickerRoomList = [{ id: 61, name: '舊教室（共用校）' }];
  s.roomFilter = '60';
  let release;
  fetch.mockImplementation(async url => {
    if (String(url).endsWith('/rooms?branch_id=9')) {
      return new Promise(resolve => { release = () => resolve(Response.json([{ id: 60, name: '晚到舊教室' }])); });
    }
    if (String(url).includes('/rooms?')) return new Response('', { status: 503 });
    return Response.json([]);
  });
  const pending = s.loadRooms();
  await vi.waitFor(() => expect(release).toBeTypeOf('function'));
  await wrapper.setProps({ branchId: 15 });
  await flushPromises();
  release();
  await pending;
  expect(s.roomList).toEqual([]);
  expect(s.pickerRoomList).toEqual([]);
  expect(s.roomFilter).toBe('');
  expect(fetch.mock.calls.filter(([url]) => String(url).includes('rooms?branch_id=9&shared=1'))).toHaveLength(0);
});

it('accepts wrapped lists and keeps the shared display label out of the local room editor', async () => {
  const s = await openSignedIn();
  s.courses = [course(1, 65), course(2, '65')];
  fetch.mockImplementation(async url => Response.json({ data: String(url).includes('shared=1')
    ? [{ id: '65', name: '晨光（共用校）' }] : [{ id: 22, name: '本校' }] }));
  await s.loadRooms();
  expect(s.roomList.map(r => r.name)).toEqual(['本校']);
  expect(s.allRoomOptions).toEqual([{ id: '65', name: '晨光（共用校）' }]);
  expect(s.visibleTeachers.map(t => t.roomLabel)).toEqual(['教室 晨光（共用校）', '教室 晨光（共用校）']);
});

it('a renamed room updates the header and dialog without dropping the selected key', async () => {
  const s = await open();
  s.roomList = [{ id: 60, name: '舊名' }];
  s.courses = [course(1, 60)];
  s.roomFilter = '60';
  s.editingCourseId = 1;
  s.roomList = [{ id: 60, name: '橘色教室' }];
  await flushPromises();
  expect(s.visibleTeachers[0].roomLabel).toBe('橘色教室');
  expect(s.sessionEditSession.roomName).toBe('橘色教室');
  expect(wrapper.get('[aria-label="依教室篩選"]').element.value).toBe('60');
  expect(wrapper.text()).not.toContain('舊名');
});

it.each([[{ room_id: 64 }, '教室名稱待確認'], [{}, '未設定教室'], [{ room_id: 60, room_name: '105' }, '105']])(
  'keeps the printout distinct for a missing or numeric room name (%j)', (fields, expected) => {
    const [row] = projectPrintRows({
      courses: [{ id: 1, ...fields }], range: { start: '2026-12-01', end: '2026-12-31' },
      sessions: [{ id: 1, student_class_id: 1, session_date: '2026-12-15', start_time: '15:00', end_time: '17:00' }],
    });
    expect(row.roomLabel).toBe(expected);
  },
);

it('keeps identically named classrooms separate on the one-day print grid without printing ids or campuses', () => {
  const courses = [course(1, 717), course(2, '722'), course(3, 728), course(4, 734)];
  const rooms = [{ id: '717', name: '藍天' }, { id: 722, name: '藍天' }];
  const sessions = courses.map(c => ({ id: c.id, student_class_id: c.id, session_date: '2026-12-15',
    start_time: '15:00', end_time: '17:00' }));
  const rows = projectPrintRows({ courses, rooms, sessions, range: { start: '2026-12-15', end: '2026-12-15' } });
  const screen = calendarRoomOptions(courses, rooms, []).map(r => r.name);
  const gridFor = room => buildDayGrid(filterPrintRows(rows, { room }), { room });
  expect(gridFor('藍天').columns).toHaveLength(2);
  expect(gridFor('教室名稱待確認').columns).toHaveLength(2);
  expect(rows.map(r => r.roomLabel).sort()).toEqual(screen.sort());
  expect(rows.some(r => 'room_id' in r || 'room_name' in r)).toBe(false);
  expect(rows.map(r => r.roomLabel).join()).not.toMatch(/717|722|728|734/);
});

it('uses only the current teacher’s own rooms even if another teacher has the same display name', async () => {
  const s = await open('teacher', 1);
  s.roomList = [{ id: '60', name: '月亮' }, { id: '70', name: '藍天' }];
  s.courses = [course(1, 60), { ...course(2, 70), teacher_name: '老師1' }];
  expect(s.visibleTeachers.map(t => t.roomIds)).toEqual([['60']]);
  expect(s.visibleTeachers[0].roomLabel).toBe('教室 月亮');
});

it('gives each assigned room one stable label through sorting, duplicate rows and numeric/string ids', () => {
  const labels = fc.array(fc.constantFrom('藍天', '藍天（同名 1）', '晨光', '302', ''), { minLength: 2, maxLength: 15 });
  fc.assert(fc.property(labels, names => {
    const rooms = names.map((name, i) => ({ name, id: i + 1 }));
    const courses = rooms.flatMap(({ id }) => [{ room_id: id }, { room_id: String(id) }]);
    const rows = calendarRoomOptions(courses, rooms, []);
    expect(new Set(rows.map(r => r.id))).toEqual(new Set(rooms.map(r => String(r.id))));
    expect(new Set(rows.map(r => r.name)).size).toBe(names.length);
    expect(calendarRoomOptions([...courses].reverse(), [...rooms].reverse(), [])).toEqual(rows);
  }), { seed: 20261216, numRuns: 100 });
});

it('uses the same room number on a day with only the second and third rooms in use', () => {
  const courses = [course(1, 61), course(2, 62), course(3, 63)];
  const rooms = [61, 62, 63].map(id => ({ id, name: '藍天' }));
  const range = { start: '2026-12-15', end: '2026-12-15' };
  const sessions = courses.map(c => ({ id: c.id, student_class_id: c.id, student_name: '合成' + c.id,
    session_date: c.id === 1 ? '2026-12-16' : range.start, start_time: '14:00', end_time: '16:00' }));
  const pinnedRooms = calendarRoomOptions(courses, rooms, []);
  for (const rows of [
    projectPrintRows({ courses, sessions, rooms, range }),
    projectPrintRows({ courses: courses.slice(1), sessions: sessions.slice(1), rooms, range, pinnedRooms }),
  ]) {
    expect(filterPrintRows(rows, { room: pinnedRooms[1].name }).map(r => r.studentName)).toEqual(['合成2']);
    expect(filterPrintRows(rows, { room: pinnedRooms[0].name })).toEqual([]);
    expect(filterPrintRows(rows, { room: '藍天' })).toHaveLength(2);
    expect(rows.map(r => r.roomLabel)).toEqual(['藍天（同名 2）', '藍天（同名 3）']);
  }
});

it('keeps real names distinct from controls and pre-existing room suffixes', () => {
  const rooms = ['全部教室', '全部教室（同名 1）', '未設定教室'].map((name, i) => ({ id: i + 1, name }));
  const names = calendarRoomOptions(rooms.map(r => course(r.id, r.id)), rooms, []).map(r => r.name);
  expect(new Set(['全部教室', '未設定教室', ...names]).size).toBe(5);
  expect(names).toContain('全部教室（同名 1）');
});

it('allows ordinary text in named print fields and prevents disclosure of other fields', () => {
  const [row] = projectPrintRows({
    courses: [{ id: 1, room_id: 71, room_name: 'Online' }], sessions: [{ id: 1, student_class_id: 1,
      session_date: '2026-12-15', start_time: '13:00', end_time: '15:00' }],
    range: { start: '2026-12-15', end: '2026-12-15' },
  });
  expect(serializePrintableRows([row])[0].roomLabel).toBe('Online');
  for (const addition of [{ phone: 'hidden' }, { email: 'hidden' }, { student_id: 1 }, { room_id: 71 },
    { unknown: 'hidden' }, { markers: [{ note: 'hidden' }] }, { studentName: { address: 'hidden' } }]) {
    expect(() => serializePrintableRows([{ ...row, ...addition }])).toThrow(/forbidden field/);
  }
});

it('immediately discards the previous course names while the new campus is loading', async () => {
  const s = await openSignedIn();
  const old = { ...course(1, 61), room_name: '前校臨時教室' };
  s.courses = [old];
  s.allCoursesUnfiltered = [old];
  s.roomFilter = '61';
  s.showCalendarPrint = true;
  let release;
  fetch.mockImplementation(async url => {
    if (String(url).includes('/student-classes?')) {
      return new Promise(resolve => { release = () => resolve(Response.json([])); });
    }
    return Response.json([]);
  });
  await wrapper.setProps({ branchId: 15 });
  await vi.waitFor(() => expect(release).toBeTypeOf('function'));
  try {
    expect(s.allRoomOptions).toEqual([]);
    expect(s.roomFilter).toBe('');
    expect(s.showCalendarPrint).toBe(false);
    expect(s.allCoursesUnfiltered).toEqual([]);
    expect(wrapper.text()).not.toContain('前校臨時教室');
  } finally {
    release();
    await flushPromises();
  }
  expect(s.roomFilter).toBe('');
});

it('matches a numbered room exactly even when another numbered name ends with it', () => {
  const rows = ['藍天（同名 2）', '小藍天（同名 2）', '藍天（同名 2）西'].map(roomLabel => ({ roomLabel, markers: [] }));
  expect(filterPrintRows(rows, { room: rows[0].roomLabel })).toEqual([rows[0]]);
  expect(filterPrintRows(rows, { room: '藍天' })).toEqual(rows);
});

it('preserves each paper name and number for any dated subset of local and shared classrooms', () => {
  const input = fc.array(fc.record({
    name: fc.constantFrom('藍天', '小藍天', '藍天（同名 1）', '全部教室', '未設定教室', 'Online', 'online', '105', ''),
    shared: fc.boolean(), today: fc.boolean(),
  }), { minLength: 1, maxLength: 14 });
  fc.assert(fc.property(input, fixtures => {
    const courses = fixtures.map(({ name }, i) => ({ ...course(i + 1, 401 + i), room_name: name }));
    const local = [], shared = [];
    fixtures.forEach(({ name, shared: external }, i) => {
      if (external) shared.push({ id: 401 + i, label: name + '（共用校）' });
      else local.push({ id: 401 + i, name });
    });
    const { printable, options } = calendarRoomDirectory(courses, local, shared);
    for (const list of [options, printable]) {
      expect(new Set(['全部教室', '未設定教室', ...list.map(r => r.name)]).size).toBe(fixtures.length + 2);
    }
    const range = { start: '2026-12-15', end: '2026-12-15' };
    const subset = courses.filter((_, i) => fixtures[i].today).reverse();
    const sessions = subset.map(c => ({ id: c.id, student_class_id: c.id, student_name: '合成' + c.id,
      session_date: range.start, start_time: '14:00', end_time: '15:00' }));
    const rows = projectPrintRows({ courses: subset, sessions, rooms: local, pinnedRooms: printable, range });
    expect(rows).toHaveLength(subset.length);
    expect(JSON.stringify(serializePrintableRows(rows))).not.toContain('共用校');
    for (const c of subset) {
      const name = printable.find(r => r.id === String(c.room_id)).name;
      const student = '合成' + c.id;
      expect(rows.find(r => r.studentName === student)?.roomLabel).toBe(name);
      if (/（同名 \d+）$/.test(name)) {
        expect(filterPrintRows(rows, { room: name }).map(r => r.studentName)).toEqual([student]);
      }
    }
  }), { seed: 676, numRuns: 100 });
});

it('matches the original case of a numbered room, but lets an unnumbered keyword match both', () => {
  const rooms = ['Online', 'Online', 'online', 'online'].map((name, i) => ({ id: i + 1, name }));
  const courses = rooms.map(({ id }) => course(id, id));
  const range = { start: '2026-12-15', end: '2026-12-15' };
  const sessions = [1, 3].map(id => ({ id, student_class_id: id, student_name: '合成' + id,
    session_date: range.start, start_time: '14:00', end_time: '16:00' }));
  const rows = projectPrintRows({ courses, sessions, rooms, range });
  expect(filterPrintRows(rows, { room: ' Online（同名 1） ' }).map(r => r.studentName)).toEqual(['合成1']);
  expect(filterPrintRows(rows, { room: 'online（同名 1）' }).map(r => r.studentName)).toEqual(['合成3']);
  expect(filterPrintRows(rows, { room: 'ONL' })).toHaveLength(2);
});

it('never turns nested keys or names into a room assignment or a printable value', () => {
  const range = { start: '2026-12-15', end: '2026-12-15' };
  const sessions = [{ id: 1, student_class_id: 1, session_date: range.start, start_time: '14:00', end_time: '16:00' }];
  for (const invalid of [['內部文字'], { note: '內部文字' }, true]) {
    const c = { id: 1, room_id: 61, room_name: invalid };
    expect(mapCalendarCourse(c).room_name).toBe('');
    expect(calendarRoomOptions([{ room_id: [61] }], [{ id: 61, name: '內部文字' }])).toEqual([]);
    for (const rooms of [[], [{ id: 61, name: invalid }], [{ id: [61], name: '內部文字' }]]) {
      const rows = projectPrintRows({ courses: [c], sessions, rooms, range });
      expect(serializePrintableRows(rows)[0].roomLabel).toBe('教室名稱待確認');
    }
    const rows = projectPrintRows({ courses: [], sessions: [{ ...sessions[0], room_name: invalid }], range });
    expect(serializePrintableRows(rows)[0].roomLabel).toBe('未設定教室');
  }
  expect(mapCalendarCourse({ room_name: 105 }).room_name).toBe('105');
});

it('shows only the substitute’s own visible occurrence, even when the contract teacher has more rooms', async () => {
  const s = await open('teacher', 99);
  const date = s.getDisplayDateFull(2);
  const assigned = { ...course(503, 61, 41), room_name: '藍天' };
  const other = { ...course(504, 62, 41), room_name: '另一間' };
  s.courses = [assigned, other];
  s.allCoursesUnfiltered = s.courses;
  s.teachers = [{ id: 99, username: '代課老師' }];
  s.sessionDatesByCourseId = { 503: [{ id: 8201, session_date: date, start_time: '15:00', end_time: '17:00',
    status: 'scheduled', teacher_id: 99, teacher_name: '代課老師', substitute_teacher_id: 99 }] };
  s.exceptions = [{ id: 9101, status: 'scheduled', schedule_date: date, student_course_id: 503, student_id: 503,
    start_time: '15:00', end_time: '17:00', teacher_id: 99, original_schedule_id: 9100 }];
  expect(s.filteredCourses.map(c => [c.student_course_id, c.teacher_id])).toEqual([[503, 99]]);
  s.editingCourseId = 503;
  expect(s.sessionEditSession.roomName).toBe('教室 藍天');
  expect(s.visibleTeachers.map(t => t.roomIds)).toEqual([['61']]);
  expect(s.allRoomOptions).toEqual([{ id: '61', name: '藍天' }]);
  s.sessionDatesByCourseId = {};
  s.exceptions = [];
  expect(s.allRoomOptions).toEqual([]);
});
