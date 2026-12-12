<script setup>
// #4970 step3a: one student profile built from existing, authorized records only.
import { computed, ref, watch } from 'vue';
import { authedFetch } from '../../lib/authedFetch';
import { ymdInTaipei } from '../../lib/sessionDates';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../ui/dialog';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../ui/tabs';
import { Card, CardContent, CardHeader, CardTitle } from '../ui/card';
import { Badge } from '../ui/badge';
import { Button } from '../ui/button';
import StudentLearningPlanGantt from './StudentLearningPlanGantt.vue';
import StudentStudyWeek from './StudentStudyWeek.vue';
import ScoreTrendChart from './ScoreTrendChart.vue';
import ExamTranscript from '../exams/ExamTranscript.vue';
import StudentDiagnosisReport from './StudentDiagnosisReport.vue';
import { examKind } from '../../lib/examTranscript';
const props = defineProps({ show: Boolean, studentId: { type: [Number, String], default: null }, studentName: { type: String, default: '' }, branchId: { type: [Number, String], default: null }, studentGrade: { type: String, default: '' }, userRole: { type: String, default: '' } });
const emit = defineEmits(['close']);
const items = ref([]), subject = ref(''), from = ref(''), until = ref(''), tab = ref('overview');
const loading = ref(false), error = ref(''), schoolError = ref(false), schoolLoading = ref(false), nextExam = ref(null);
const coverage = ref({ limit_per_source: 300, capped_sources: [] });
const subjects = computed(() => [...new Set(items.value.map(i => i.subject).filter(Boolean))]);
const visible = computed(() => items.value.filter(i => (!subject.value || i.subject === subject.value)
  && (!from.value || i.date >= from.value) && (!until.value || i.date <= until.value)));
const history = computed(() => visible.value.filter(i => ['evaluation', 'attendance'].includes(i.type)));
const exams = computed(() => visible.value.filter(i => i.type === 'exam_score'));
const schoolExams = computed(() => exams.value.filter(i => examKind(i.title) === '段考')); // the trend never mixes 段考 with 模考 or 小考
const assessments = computed(() => visible.value.filter(i => i.type === 'assessment'));
const latest = computed(() => history.value.find(i => i.session_status !== 'cancelled' && i.has_substantive_progress === true));
const STATUS = { approved: '已核准', pending: '待審', submitted: '已送出', reviewed: '已覆核', rejected: '已退回', changes_requested: '待修改' };
const scoreText = i => i.is_absent ? '缺考' : i.score == null ? '未登記' : `${i.score}/${i.max_score}`;
// TrueFit V1 (#4970): a record's check_result grades the check its check_of_record_id names; checked_text / checked_remedy
// are the server's copies of that check and remedy when graded (#6094: stored, never re-derived from sort order or later
// edits). Rows without them, and results on cancelled lessons, are skipped. The latest result per check text decides
// mastered vs not yet.
const CHECK_LABEL = { independent: '獨立完成', hinted: '需要提示', not_yet: '還不會' };
const plans = ref([]), plansState = ref('loading');
const checks = computed(() => {
  const out = [];
  for (const r of items.value) {
    if (r.type !== 'evaluation' || !CHECK_LABEL[r.check_result] || !r.check_of_record_id || r.session_status === 'cancelled') continue;
    const text = String(r.checked_text || '').trim();
    if (text) out.push({ id: r.id, course: r.course_id, subject: r.subject, date: r.date, start: String(r.start_time || ''), result: r.check_result, text, remedy: String(r.checked_remedy || '').trim() });
  }
  return out.filter(c => !subject.value || c.subject === subject.value).sort((a, b) => b.date.localeCompare(a.date) || b.start.localeCompare(a.start) || b.id - a.id); // same day: later lesson wins
});
const latestChecks = computed(() => {
  const seen = new Set();
  return checks.value.filter(c => { const k = `${c.course}|${c.text}`; if (seen.has(k)) return false; seen.add(k); return true; });
});
const mastered = computed(() => latestChecks.value.filter(c => c.result === 'independent'));
const notYet = computed(() => latestChecks.value.filter(c => c.result !== 'independent'));
const remedies = computed(() => checks.value.filter(c => c.result === 'independent' && c.remedy));
const taughtUnits = computed(() => plans.value.map(p => ({ id: p.id, title: p.title, units: (p.units || []).filter(u => u.completed_at).map(u => u.title) })).filter(p => p.units.length));
// #6165 段考倒數: units of the student's current plans that belong to the next school exam and are not ticked yet.
// A unit with no exam of its own belongs to the one before it, the same rule LearningPlanScheduler dates them by.
const beforeExam = computed(() => {
  const seq = nextExam.value?.seq;
  if (!seq) return [];
  return plans.value.filter(p => p.status !== 'archived').map(p => {
    let cur = null;
    const units = [...(p.units || [])].sort((x, y) => x.sort_order - y.sort_order)
      .filter(u => { cur = u.exam_sequence ?? cur; return cur === seq && !u.completed_at; }).map(u => u.title);
    return { id: p.id, title: p.title, units };
  }).filter(p => p.units.length);
});
const daysToExam = computed(() => (nextExam.value ? Math.round((Date.parse(nextExam.value.start_date) - Date.parse(ymdInTaipei(new Date()))) / 86400000) : null));
// #6225 v3: the report reads the same lists as the tabs, for one subject. A plan belongs to a subject through its course.
const reportDrafts = ref({});
const reportSource = computed(() => {
  const courses = new Set(visible.value.filter(i => i.course_id).map(i => Number(i.course_id)));
  return {
    studentName: props.studentName, subject: subject.value, today: ymdInTaipei(new Date()), exams: schoolExams.value, lessons: visible.value,
    mastered: mastered.value, notYet: notYet.value, nextExam: nextExam.value,
    nextUnits: plans.value.filter(p => p.status !== 'archived' && courses.has(Number(p.student_class_id)))
      .flatMap(p => [...(p.units || [])].sort((x, y) => x.sort_order - y.sort_order).filter(u => !u.completed_at).map(u => u.title)),
  };
});
const md = ymd => String(ymd || '').slice(5, 10).replace('-', '/');
let seq = 0;
let opener;
// Plan units feed 已教過的單元 only; a failure shows as such and never blocks the profile. Archived plans too (#6094):
// their completed units were still taught. Same endpoint, same access checks. Re-read after a plan edit in this dialog.
let plansSeq = 0;
function loadPlans() {
  const mine = ++plansSeq, id = props.studentId;
  plansState.value = 'loading';
  const readPlans = query => Promise.resolve().then(() => authedFetch(`/api/v1/students/${id}/learning-plans${query}`, { headers: { Accept: 'application/json' } }))
    .then(r => (r.ok ? r.json() : null)).then(b => (Array.isArray(b?.data) ? b.data : null)).catch(() => null);
  Promise.all([readPlans(''), readPlans('?status=archived')]).then(([current, archived]) => {
    if (mine !== plansSeq) return;
    plans.value = [...(current || []), ...(archived || [])];
    plansState.value = current && archived ? 'ready' : 'error';
  });
}
function restoreFocus(event) { event.preventDefault(); if (opener?.isConnected) opener.focus(); }
async function load() {
  const mine = ++seq, id = props.studentId;
  loading.value = true; error.value = ''; schoolError.value = false; schoolLoading.value = false;
  items.value = []; plans.value = []; plansState.value = 'loading'; plansSeq += 1; nextExam.value = null; subject.value = ''; reportDrafts.value = {}; from.value = ''; until.value = ''; tab.value = 'overview';
  try {
    const res = await authedFetch(`/api/v1/students/${id}/learning-timeline`, { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error('refused');
    const body = await res.json();
    if (!Array.isArray(body.items)) throw new Error('invalid');
    if (mine !== seq) return;
    items.value = body.items;
    coverage.value = body.coverage || { limit_per_source: 300, capped_sources: [] };
    loading.value = false; schoolLoading.value = true;
    loadPlans();
    // Only read secondary school dates after this student's primary permission succeeds.
    try {
      const school = await authedFetch(`/api/v1/students/${id}/exam-periods`, { headers: { Accept: 'application/json' } });
      if (!school.ok) throw new Error('school dates unavailable');
      const data = await school.json();
      if (!Array.isArray(data.data)) throw new Error('invalid school dates');
      if (mine === seq) nextExam.value = data.data.filter(p => p.end_date >= ymdInTaipei(new Date()))
        .sort((a, b) => a.start_date.localeCompare(b.start_date))[0] || null;
    } catch { if (mine === seq) schoolError.value = true; }
  } catch { if (mine === seq) error.value = '載入失敗，請稍後再試'; }
  finally { if (mine === seq) { loading.value = false; schoolLoading.value = false; } }
}
watch(() => [props.show, props.studentId], () => { if (props.show && props.studentId) { opener = document.activeElement; load(); } else seq += 1; }, { immediate: true });
</script>

<template>
  <Dialog :open="show" @update:open="open => { if (!open) emit('close'); }">
    <DialogContent :show-close-button="false" @close-auto-focus="restoreFocus" :class="tab === 'plan' || tab === 'study' ? 'tw:sm:max-w-6xl' : 'tw:sm:max-w-3xl'" class="tw:max-w-[calc(100vw-1rem)] tw:max-h-[calc(100dvh-1rem)] tw:overflow-y-auto tw:p-4 tw:text-tpl-body tw:tabular-nums">
      <DialogHeader class="tw:flex-row tw:items-start tw:justify-between tw:gap-3">
        <div class="tw:min-w-0 tw:space-y-2"><DialogTitle class="tw:text-tpl-list tw:break-words">{{ studentName }} 學習檔案</DialogTitle>
        <DialogDescription class="tw:text-tpl-caption">依新到舊整理上課進度、出席與成績，並可安排每週讀書計畫。</DialogDescription></div>
        <Button variant="outline" aria-label="關閉學習檔案" class="tw:min-h-11 tw:shrink-0 tw:text-tpl-body" @click="emit('close')">關閉</Button>
      </DialogHeader>
      <p v-if="loading" role="status">載入中…</p>
      <div v-else-if="error" role="alert"><p>{{ error }}</p><Button variant="outline" class="tw:min-h-11 tw:text-tpl-body" @click="load">重新載入</Button></div>
      <template v-else>
        <div v-if="tab !== 'study'" class="tw:grid tw:gap-3 tw:sm:grid-cols-3">
          <label class="tw:grid tw:gap-1">科目
            <select v-model="subject" aria-label="科目" data-testid="timeline-subject" class="profile-filter"><option value="">全部</option><option v-for="s in subjects" :key="s" :value="s">{{ s }}</option></select>
          </label>
          <label class="tw:grid tw:gap-1">起始日期<input v-model="from" aria-label="起始日期" type="date" class="profile-filter" /></label>
          <label class="tw:grid tw:gap-1">結束日期<input v-model="until" aria-label="結束日期" type="date" class="profile-filter" /></label>
        </div>
        <p v-if="coverage.capped_sources?.length" role="status" class="tw:text-muted-foreground">各來源最多顯示最近 {{ coverage.limit_per_source }} 筆，較早紀錄未包含在本頁。</p>
        <Tabs v-model="tab" activation-mode="manual" class="tw:min-w-0">
          <TabsList class="tw:h-auto tw:min-h-12 tw:w-full tw:min-w-0 tw:max-w-full tw:justify-start tw:overflow-x-auto" data-testid="profile-tabs"><TabsTrigger value="overview" class="tw:text-tpl-body tw:min-h-11">總覽</TabsTrigger><TabsTrigger value="plan" class="tw:text-tpl-body tw:min-h-11">學習計畫</TabsTrigger><TabsTrigger value="study" class="tw:text-tpl-body tw:min-h-11">讀書計畫</TabsTrigger><TabsTrigger value="history" class="tw:text-tpl-body tw:min-h-11">上課紀錄</TabsTrigger><TabsTrigger value="scores" class="tw:text-tpl-body tw:min-h-11">成績</TabsTrigger><TabsTrigger value="report" class="tw:text-tpl-body tw:min-h-11">報告</TabsTrigger></TabsList>
          <TabsContent value="overview" class="tw:space-y-3">
            <Card><CardHeader><CardTitle class="tw:text-tpl-list">最近上課進度</CardTitle></CardHeader><CardContent class="tw:space-y-2 tw:break-words">
              <template v-if="latest"><p>{{ latest.date }} · {{ latest.subject }}</p><p v-if="latest.progress" class="tw:whitespace-pre-wrap">{{ latest.progress }}</p><p v-if="latest.content" class="tw:whitespace-pre-wrap">{{ latest.content }}</p></template>
              <p v-else>尚無符合篩選的上課進度。</p>
            </CardContent></Card>
            <Card data-testid="mastery"><CardHeader><CardTitle class="tw:text-tpl-list">掌握狀況</CardTitle></CardHeader><CardContent class="tw:space-y-3 tw:break-words">
              <section><h3 class="tw:font-semibold">已教過的單元</h3>
                <p v-for="p in taughtUnits" :key="p.id">{{ p.title }}：{{ p.units.join('、') }}</p>
                <p v-if="plansState === 'loading'" role="status" class="tw:text-muted-foreground">學習計畫載入中…</p>
                <p v-else-if="plansState === 'error'" role="status" class="tw:text-muted-foreground">學習計畫暫時無法完整載入，已教過的單元可能不齊。</p>
                <p v-else-if="!taughtUnits.length" class="tw:text-muted-foreground">學習計畫還沒有勾選完成的單元。</p></section>
              <section><h3 class="tw:font-semibold">已掌握</h3>
                <ul v-if="mastered.length" class="tw:list-none tw:p-0 tw:space-y-1"><li v-for="c in mastered" :key="c.id">{{ md(c.date) }} · {{ c.text }}</li></ul>
                <p v-else class="tw:text-muted-foreground">還沒有「獨立完成」的驗收。</p></section>
              <section v-if="notYet.length"><h3 class="tw:font-semibold">還沒掌握</h3>
                <ul class="tw:list-none tw:p-0 tw:space-y-1"><li v-for="c in notYet" :key="c.id">{{ md(c.date) }} · {{ c.text }}（{{ CHECK_LABEL[c.result] }}）</li></ul></section>
              <section v-if="remedies.length"><h3 class="tw:font-semibold">有效的補強</h3>
                <ul class="tw:list-none tw:p-0 tw:space-y-1"><li v-for="c in remedies" :key="c.id">{{ c.remedy }}（{{ c.text }}）</li></ul></section>
            </CardContent></Card>
            <Card><CardHeader><CardTitle class="tw:text-tpl-list">下一次校考</CardTitle></CardHeader><CardContent>
              <p v-if="schoolLoading" role="status">校考日期載入中…</p>
              <p v-else-if="schoolError" role="status">校考日期暫時無法載入；上課與成績紀錄仍可查閱。</p>
              <template v-else-if="nextExam"><p>{{ nextExam.label }}<template v-if="daysToExam > 0">・還有 {{ daysToExam }} 天</template></p><p>{{ nextExam.start_date }} 至 {{ nextExam.end_date }}</p>
                <section v-if="beforeExam.length" data-testid="before-exam"><h3 class="tw:font-semibold">考前還沒教完</h3>
                  <p v-for="p in beforeExam" :key="p.id">{{ p.title }}：{{ p.units.join('、') }}</p></section></template>
              <p v-else>目前沒有符合學校、年級與本學期的後續校考日期。</p>
            </CardContent></Card>
          </TabsContent>
          <TabsContent value="plan"><StudentLearningPlanGantt :student-id="studentId" :branch-id="branchId" :student-grade="studentGrade" @changed="loadPlans" /></TabsContent>
          <TabsContent value="study"><StudentStudyWeek :student-id="studentId" :timeline-items="items" :capped-sources="coverage.capped_sources || []" :teacher-scope="userRole === 'teacher'" /></TabsContent>
          <TabsContent value="history">
            <p v-if="!history.length">尚無符合篩選的上課紀錄。</p>
            <ul v-else class="tw:space-y-3 tw:list-none tw:p-0">
              <li v-for="i in history" :key="`${i.type}-${i.id}`" data-testid="timeline-row" class="tw:rounded-lg tw:border tw:p-3 tw:space-y-2 tw:break-words">
                <strong>{{ i.date }}</strong>
                <div class="tw:flex tw:flex-wrap tw:gap-2"><Badge class="tw:text-tpl-caption" variant="secondary">{{ i.type === 'attendance' ? '出席' : '授課紀錄' }}</Badge><Badge class="tw:text-tpl-caption" v-if="i.subject" variant="outline">{{ i.subject }}</Badge><Badge class="tw:text-tpl-caption" v-if="i.attendance" variant="outline">{{ i.attendance }}</Badge><Badge class="tw:text-tpl-caption" v-if="i.approval_status" variant="outline">{{ STATUS[i.approval_status] || i.approval_status }}</Badge><Badge class="tw:text-tpl-caption" v-if="i.session_status === 'cancelled'" variant="outline">堂次已取消，紀錄供核對</Badge></div>
                <p v-if="i.progress" class="tw:whitespace-pre-wrap">進度：{{ i.progress }}</p><p v-if="i.content" class="tw:whitespace-pre-wrap">內容：{{ i.content }}</p>
                <p v-if="i.homework_status">作業：{{ i.homework_status }}</p><p v-if="i.quiz">小考：{{ i.quiz }}</p><p v-if="i.next_week_scope">下週範圍：{{ i.next_week_scope }}</p>
              </li>
            </ul>
          </TabsContent>
          <TabsContent value="report"><StudentDiagnosisReport v-model:drafts="reportDrafts" :subject="subject" :subjects="subjects" :source="reportSource" :ready="plansState !== 'loading'" @pick="s => { subject = s; }" /></TabsContent>
          <TabsContent value="scores">
            <p v-if="!exams.length && !assessments.length">尚無符合篩選的可見成績。</p>
            <ExamTranscript :items="exams" class="tw:mb-3" />
            <ScoreTrendChart v-if="schoolExams.length" :items="schoolExams" class="tw:mb-3" />
            <ul v-if="assessments.length" class="tw:space-y-3 tw:list-none tw:p-0">
              <li v-for="i in assessments" :key="`${i.type}-${i.id}`" data-testid="timeline-row" class="tw:rounded-lg tw:border tw:p-3 tw:space-y-2 tw:break-words">
                <strong>{{ i.date }}</strong><div class="tw:flex tw:flex-wrap tw:gap-2"><Badge class="tw:text-tpl-caption" variant="secondary">單元測驗</Badge><Badge class="tw:text-tpl-caption" v-if="i.subject" variant="outline">{{ i.subject }}</Badge><Badge class="tw:text-tpl-caption" v-if="i.approval_status" variant="outline">{{ STATUS[i.approval_status] || i.approval_status }}</Badge></div>
                <p>{{ i.title }}</p><p class="tw:text-lg tw:font-semibold">{{ scoreText(i) }}</p>
              </li>
            </ul>
          </TabsContent>
        </Tabs>
      </template>
    </DialogContent>
  </Dialog>
</template>
<style scoped>
.profile-filter { width: 100%; min-width: 0; min-height: 44px; padding: 6px 8px; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-md); background: var(--ds-surface); color: inherit; font: inherit; }
</style>
