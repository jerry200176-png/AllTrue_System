export const scheduleStudent = '歐陽思穎';
export const scheduleSubject = '高二數學多項式函數與空間向量總複習課程';
export const scheduleDates = { today: '2026-12-02', sunday: '2026-12-06' };

export async function mockLearningSchedule(page) {
  await page.clock.setFixedTime(new Date(2026, 11, 2, 18));
  const course = { id: 201, student_id: 401, student_name: scheduleStudent, subject: scheduleSubject };
  await page.route('**/api/v1/student-classes?**', route => route.fulfill({ json: { data: [course] } }));
  await page.route('**/api/v1/students?**', route => route.fulfill({ json: { data: [{ id: 401, name: scheduleStudent }] } }));
  const lesson = { student_class_id: 201, student_id: 401, teacher_id: 9001, branch_id: 1, learning_record_status: 'missing' };
  await page.route('**/api/v1/class-sessions?**', route => route.fulfill({ json: { data: [
    { ...lesson, id: 901, session_date: scheduleDates.today, start_time: '09:00', end_time: '10:00', status: 'attended' },
    { ...lesson, id: 902, session_date: scheduleDates.today, start_time: '13:00', end_time: '14:00', status: 'leave_requested' },
    { ...lesson, id: 903, session_date: scheduleDates.sunday, start_time: '15:00', end_time: '16:00', status: 'scheduled' },
  ], last_page: 1 } }));
}
