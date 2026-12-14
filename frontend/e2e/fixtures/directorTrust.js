export const TRUST_STUDENTS = [
  { student_class_id: 8110, student_id: 9110, student_name: '合成甲乙', remaining_sessions: 3 },
  { student_class_id: 8120, student_id: 9120, student_name: '合成排課學生乙長姓名用來驗證手機版可完整顯示', remaining_sessions: 2 },
];

export const TRUST_CENTER = {
  score: 45,
  max: 100,
  status: 'red',
  headline: '今天有 1 件 Critical 必須先處理（分數已被硬門檻封頂）。',
  critical_count: 1,
  warning_count: 2,
  decisions: [
    { key: 'stranded_paid', severity: 'critical', target: 'course-mgmt', title: '兩堂已付款課程待排課', why: '行事曆還沒有這兩堂課。', next_step: '選擇學生後核對固定上課時段。', action_label: '打開名單處理', has_drilldown: true, people_total: 2, people: TRUST_STUDENTS },
    { key: 'calendar_duplicate', severity: 'warning', target: 'duplicate-review', title: '兩組重疊課程待審核', why: '同一時段有兩筆課程。', next_step: '到重疊課程審核逐組核對。', action_label: '去審核重疊課', has_drilldown: true, people_total: 2, people: TRUST_STUDENTS },
    { key: 'dormant_hold', severity: 'warning', target: 'course-mgmt', title: '休眠學生待聯繫', why: '暫停期間仍保留上課資格。', next_step: '先聯繫家長確認是否恢復上課。', action_label: '打開聯繫名單', has_drilldown: true, people_total: 0, people: [] },
  ],
};
