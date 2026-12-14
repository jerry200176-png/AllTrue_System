<template>
  <section class="tf-ctx" data-testid="truefit-student-context" aria-label="既有學習脈絡">
    <details class="tf-ctx__details" :open="isOpen" @toggle="onToggle">
      <summary class="tf-ctx__summary" data-testid="truefit-context-toggle">
        <span class="tf-ctx__title">既有學習脈絡（評量／段考／進度／上次診斷）</span>
        <span v-if="contextData?.subject_name" class="tf-ctx__pill">{{ contextData.subject_name }}</span>
        <span v-if="status === 'ready'" class="tf-ctx__meta">
          評量 {{ records.length }}・段考 {{ exams.length }}・待辦 {{ pendingTasksCount }}
        </span>
      </summary>

      <div class="tf-ctx__body">
        <div class="tf-ctx__links">
          <a class="tf-ctx__link" href="/?app_page=learning" data-testid="truefit-link-learning">前往課表與評量</a>
          <a class="tf-ctx__link" href="/?app_page=exam-grades" data-testid="truefit-link-exams">前往段考成績</a>
        </div>

        <p v-if="status === 'loading'" class="tf-ctx__status" role="status">載入評量、段考與學習進度中…</p>

        <div v-else-if="status === 'error'" class="tf-ctx__error" role="alert">
          <span>{{ errorMessage }}</span>
          <button type="button" class="tf-ctx__retry" data-testid="truefit-context-retry" @click="loadContext">
            重新載入
          </button>
        </div>

        <div v-else-if="status === 'ready'" class="tf-ctx__grid">
          <article class="tf-ctx__card" data-testid="truefit-ctx-records">
            <h3 class="tf-ctx__card-title">近期評量</h3>
            <ul v-if="records.length" class="tf-ctx__list">
              <li v-for="rec in records.slice(0, 3)" :key="rec.id" class="tf-ctx__item">
                <div class="tf-ctx__row">
                  <strong>{{ rec.session_date || '—' }}</strong>
                  <span v-if="rec.quiz_score" class="tf-ctx__chip">小考 {{ rec.quiz_score }}</span>
                </div>
                <p v-if="rec.progress" class="tf-ctx__line">進度：{{ rec.progress }}</p>
                <p v-if="rec.stuck_points" class="tf-ctx__line">卡點：{{ rec.stuck_points }}</p>
                <p v-if="rec.remedy" class="tf-ctx__line">補強：{{ rec.remedy }}</p>
                <p v-if="rec.next_check" class="tf-ctx__line">下次檢核：{{ rec.next_check }}</p>
              </li>
            </ul>
            <p v-else class="tf-ctx__empty">尚無近期評量紀錄。</p>
          </article>

          <article class="tf-ctx__card" data-testid="truefit-ctx-exams">
            <h3 class="tf-ctx__card-title">同科段考成績</h3>
            <ul v-if="exams.length" class="tf-ctx__list">
              <li v-for="ex in exams.slice(0, 3)" :key="ex.id" class="tf-ctx__item">
                <div class="tf-ctx__row">
                  <strong>{{ ex.exam_title || ex.subject_name || '段考' }}</strong>
                  <span class="tf-ctx__score">
                    {{ ex.is_absent ? '缺考' : formatExamScore(ex) }}
                  </span>
                </div>
                <p v-if="ex.exam_date" class="tf-ctx__sub">{{ ex.exam_date }}・{{ ex.subject_name }}</p>
              </li>
            </ul>
            <p v-else class="tf-ctx__empty">尚無已發布的同科段考成績。</p>
          </article>

          <article class="tf-ctx__card" data-testid="truefit-ctx-plan">
            <h3 class="tf-ctx__card-title">學習計畫與每週任務</h3>
            <div v-if="studyPlan" class="tf-ctx__plan">
              <strong>{{ studyPlan.title }}</strong>
              <p class="tf-ctx__sub">
                單元進度 {{ studyPlan.units_done }}/{{ studyPlan.units_total }}（{{ studyPlan.plan_start }}～{{ studyPlan.plan_end }}）
              </p>
            </div>
            <div v-if="studyTasks.total > 0" class="tf-ctx__tasks">
              <p class="tf-ctx__line">
                任務完成 {{ studyTasks.done }}/{{ studyTasks.total }}
                <span v-if="studyTasks.overdue > 0" class="tf-ctx__warn">（逾期 {{ studyTasks.overdue }}）</span>
              </p>
              <ul v-if="studyTasks.pending_items?.length" class="tf-ctx__list">
                <li v-for="t in studyTasks.pending_items" :key="t.id" class="tf-ctx__item">
                  <span>{{ t.title }}</span>
                  <span class="tf-ctx__sub">到期 {{ t.due_date }}</span>
                </li>
              </ul>
            </div>
            <p v-if="!studyPlan && studyTasks.total === 0" class="tf-ctx__empty">尚無進行中的學習計畫或任務。</p>
          </article>

          <article class="tf-ctx__card" data-testid="truefit-ctx-prior">
            <h3 class="tf-ctx__card-title">先前 TrueFit 診斷與補強</h3>
            <div v-if="hasPriorTrueFit" class="tf-ctx__list">
              <div v-if="latestTrueFit.diagnosis" class="tf-ctx__item">
                <strong>診斷（{{ latestTrueFit.diagnosis.session_date }}）</strong>
                <p class="tf-ctx__line">{{ latestTrueFit.diagnosis.label || latestTrueFit.diagnosis.statement }}</p>
              </div>
              <div v-if="latestTrueFit.remediation" class="tf-ctx__item">
                <strong>補強（{{ latestTrueFit.remediation.session_date }}）</strong>
                <p class="tf-ctx__line">
                  {{ latestTrueFit.remediation.target_label }}
                  <span v-if="latestTrueFit.remediation.follow_up_window">・追蹤 {{ latestTrueFit.remediation.follow_up_window }}</span>
                </p>
              </div>
              <div v-if="latestTrueFit.mastery" class="tf-ctx__item">
                <strong>精熟檢核（{{ latestTrueFit.mastery.session_date }}）</strong>
                <p class="tf-ctx__line">
                  {{ latestTrueFit.mastery.target_label }}（{{ latestTrueFit.mastery.outcome || '已記錄' }}）
                </p>
              </div>
            </div>
            <p v-else class="tf-ctx__empty">此課程尚無先前的 TrueFit 診斷紀錄。</p>
          </article>
        </div>
      </div>
    </details>
  </section>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { fetchTrueFitStudentContext } from '../../lib/truefitStudentContextApi.js';

const props = defineProps({
  session: { type: Object, default: null },
  token: { type: String, required: true },
});

const isOpen = ref(false);
const status = ref('idle');
const errorMessage = ref('');
const contextData = ref(null);
let requestSeq = 0;
let activeController = null;
let loadedKey = '';

const records = computed(() => contextData.value?.recent_learning_records || []);
const exams = computed(() => contextData.value?.recent_exam_scores || []);
const studyPlan = computed(() => contextData.value?.study_plan || null);
const studyTasks = computed(() => contextData.value?.study_tasks || { total: 0, done: 0, overdue: 0, pending_items: [] });
const pendingTasksCount = computed(() => Math.max(0, Number(studyTasks.value.total || 0) - Number(studyTasks.value.done || 0)));
const latestTrueFit = computed(() => contextData.value?.latest_truefit || { diagnosis: null, remediation: null, mastery: null });
const hasPriorTrueFit = computed(() => Boolean(
  latestTrueFit.value.diagnosis || latestTrueFit.value.remediation || latestTrueFit.value.mastery
));

function formatExamScore(ex) {
  if (ex.score === null || ex.score === undefined) return '—';
  return ex.max_score ? `${ex.score} / ${ex.max_score}` : `${ex.score}`;
}

function sessionLookupKey() {
  const s = props.session;
  if (!s) return '';
  const classSessionId = Number(s.class_session_id || 0);
  const studentClassId = Number(s.student_class_id || 0);
  if (classSessionId > 0) return `cs:${classSessionId}`;
  if (studentClassId > 0) return `sc:${studentClassId}`;
  return '';
}

async function loadContext() {
  const key = sessionLookupKey();
  if (activeController) {
    activeController.abort();
    activeController = null;
  }
  const seq = ++requestSeq;
  contextData.value = null;
  errorMessage.value = '';

  if (!key || !props.token) {
    status.value = 'idle';
    return;
  }

  const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
  activeController = controller;
  status.value = 'loading';

  try {
    const payload = await fetchTrueFitStudentContext({
      token: props.token,
      classSessionId: Number(props.session?.class_session_id || 0) || undefined,
      studentClassId: Number(props.session?.student_class_id || 0) || undefined,
      signal: controller?.signal,
    });
    if (seq !== requestSeq) return;
    contextData.value = payload?.data || null;
    loadedKey = key;
    status.value = 'ready';
  } catch (err) {
    if (seq !== requestSeq || err?.name === 'AbortError') return;
    errorMessage.value = err?.message || '既有學習脈絡載入失敗';
    status.value = 'error';
  } finally {
    if (activeController === controller) {
      activeController = null;
    }
  }
}

function onToggle(event) {
  const nextOpen = Boolean(event?.target?.open);
  const wasOpen = isOpen.value;
  isOpen.value = nextOpen;
  if (nextOpen && !wasOpen && loadedKey !== sessionLookupKey() && status.value !== 'loading') {
    loadContext();
  }
}

watch(
  () => [sessionLookupKey(), props.token],
  () => {
    requestSeq += 1;
    if (activeController) {
      activeController.abort();
      activeController = null;
    }
    loadedKey = '';
    contextData.value = null;
    errorMessage.value = '';
    status.value = 'idle';
    if (isOpen.value) {
      loadContext();
    }
  },
  { immediate: true }
);

onBeforeUnmount(() => {
  requestSeq += 1;
  if (activeController) {
    activeController.abort();
    activeController = null;
  }
});
</script>

<style scoped>
.tf-ctx {
  margin-top: var(--ds-space-4);
  border: 1px solid var(--ds-hairline);
  border-radius: var(--ds-radius-lg);
  background: var(--ds-surface-0);
}

.tf-ctx__summary {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--ds-space-2);
  padding: var(--ds-space-3) var(--ds-space-4);
  cursor: pointer;
  list-style: none;
  min-height: 48px;
}

.tf-ctx__summary::-webkit-details-marker {
  display: none;
}

.tf-ctx__title {
  font-size: var(--ds-font-size-md);
  font-weight: 700;
  color: var(--ds-ink);
}

.tf-ctx__pill {
  padding: 2px var(--ds-space-2);
  border-radius: var(--ds-radius-pill);
  font-size: var(--ds-font-size-xs);
  font-weight: 600;
  background: var(--ds-primary-wash);
  color: var(--ds-primary-text);
}

.tf-ctx__meta {
  margin-left: auto;
  font-size: var(--ds-font-size-xs);
  color: var(--ds-ink-secondary);
  font-variant-numeric: tabular-nums;
}

.tf-ctx__body {
  padding: 0 var(--ds-space-4) var(--ds-space-4);
  border-top: 1px solid var(--ds-hairline);
}

.tf-ctx__links {
  display: flex;
  flex-wrap: wrap;
  gap: var(--ds-space-2);
  padding: var(--ds-space-3) 0;
}

.tf-ctx__link,
.tf-ctx__retry {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  padding: 0 var(--ds-space-3);
  border-radius: var(--ds-radius-lg);
  border: 1px solid var(--ds-hairline);
  background: var(--ds-canvas);
  color: var(--ds-ink);
  font-size: var(--ds-font-size-xs);
  font-weight: 600;
  text-decoration: none;
  cursor: pointer;
}

.tf-ctx__status,
.tf-ctx__empty {
  margin: 0;
  font-size: var(--ds-font-size-xs);
  color: var(--ds-ink-secondary);
}

.tf-ctx__error {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--ds-space-2);
  padding: var(--ds-space-2) var(--ds-space-3);
  border-radius: var(--ds-radius-lg);
  background: var(--ds-danger-wash);
  color: var(--ds-danger-text);
  font-size: var(--ds-font-size-xs);
}

.tf-ctx__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: var(--ds-space-3);
}

.tf-ctx__card {
  padding: var(--ds-space-3);
  border-radius: var(--ds-radius-lg);
  border: 1px solid var(--ds-hairline);
  background: var(--ds-canvas);
}

.tf-ctx__card-title {
  margin: 0 0 var(--ds-space-2);
  font-size: var(--ds-font-size-sm);
  font-weight: 700;
  color: var(--ds-ink);
}

.tf-ctx__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: var(--ds-space-2);
}

.tf-ctx__item {
  display: grid;
  gap: 2px;
  padding-top: var(--ds-space-1);
  border-top: 1px solid var(--ds-hairline);
}

.tf-ctx__item:first-child {
  padding-top: 0;
  border-top: 0;
}

.tf-ctx__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--ds-space-2);
  font-size: var(--ds-font-size-xs);
}

.tf-ctx__line {
  margin: 0;
  font-size: var(--ds-font-size-xs);
  color: var(--ds-ink);
  word-break: break-word;
}

.tf-ctx__sub {
  margin: 0;
  font-size: var(--ds-font-size-xs);
  color: var(--ds-ink-secondary);
}

.tf-ctx__chip {
  padding: 1px var(--ds-space-2);
  border-radius: var(--ds-radius-pill);
  background: var(--ds-surface-2);
  color: var(--ds-ink-secondary);
  font-variant-numeric: tabular-nums;
}

.tf-ctx__score {
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  color: var(--ds-ink);
}

.tf-ctx__warn {
  color: var(--ds-danger-text);
  font-weight: 600;
}

.tf-ctx__plan {
  margin-bottom: var(--ds-space-2);
}
</style>
