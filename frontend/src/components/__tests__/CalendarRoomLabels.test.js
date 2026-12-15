import { afterEach, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';
import SmartCalendar from '../../pages/SmartCalendar.vue';
import TeacherColumnHeader from '../calendar/TeacherColumnHeader.vue';
import { mapCalendarCourse } from '../../lib/calendarCourseLoad.js';
import fc from 'fast-check';
import { calendarRoomOptions } from '../../lib/calendarRoomLabels.js';
import { buildDayGrid, filterPrintRows, projectPrintRows } from '../../lib/calendarPrint.js';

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
