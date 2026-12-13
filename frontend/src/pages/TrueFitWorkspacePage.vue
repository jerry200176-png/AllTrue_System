<template>
  <div class="tf-workspace-page">
    <AtPageHeader
      title="今日課程"
      description="備課 → 觀察 → 診斷 → 補救 → 精熟"
      icon="today"
    >
      <template #actions>
        <AtButton v-if="fixtureDemoEnabled" variant="secondary" shape="rect" icon="science" @click="openFixtureDemo">合成資料驗證</AtButton>
        <AtButton variant="ghost" shape="rect" icon="refresh" :loading="loading" @click="loadSessions">重新整理</AtButton>
      </template>
      <template #meta>
        <AtBadge tone="info" :label="metaDateLabel" />
      </template>
    </AtPageHeader>

    <AtInlineAlert v-if="error" tone="danger" role="alert">{{ error }}</AtInlineAlert>

    <div v-if="loading && !sessions.length" class="tf-loading">
      <AtSkeleton v-for="n in 3" :key="n" :rows="1" height="88px" />
    </div>

    <AtEmpty
      v-else-if="!loading && !sessions.length && !error"
      icon="event_available"
      title="今天沒有待備課的堂次"
      description="若您預期應有課程，請確認課表或稍後重新整理。"
    />

    <ul v-else-if="sessions.length" ref="sessionList" class="tf-session-list" aria-label="今日課程清單">
      <li v-for="{ session, progress, key } in cards" :key="key" class="tf-session-card">
        <div class="tf-session-card__main">
          <p class="tf-session-card__time">
            <span class="material-symbols-outlined" aria-hidden="true">schedule</span>
            {{ formatTimeRange(session) }}
          </p>
          <h3 class="tf-session-card__student">{{ session.student_name || '學生' }}</h3>
          <p class="tf-session-card__subject">{{ session.subject_name || '科目待確認' }}</p>
          <p v-if="session.campus_name" class="tf-session-card__campus">{{ session.campus_name }}</p>
          <p
            v-if="progress"
            class="tf-session-card__progress"
            data-testid="truefit-session-progress"
          >
            {{ progress.label }}
          </p>
        </div>
        <div class="tf-session-card__actions">
          <AtButton
            v-for="action in actions"
            :key="action.stage"
            :variant="progress?.next === action.stage ? 'primary' : 'ghost'"
            shape="rect"
            :icon="action.icon"
            class="tf-session-card__cta"
            @click="$emit(action.event, session)"
          >
            {{ progress?.next === action.stage ? '下一步 · ' : '' }}{{ action.label }}
          </AtButton>
        </div>
      </li>
    </ul>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AtPageHeader from '../components/design-system/AtPageHeader.vue';
import AtButton from '../components/design-system/AtButton.vue';
import AtBadge from '../components/design-system/AtBadge.vue';
import AtInlineAlert from '../components/design-system/AtInlineAlert.vue';
import AtEmpty from '../components/design-system/AtEmpty.vue';
import AtSkeleton from '../components/design-system/AtSkeleton.vue';
import {
  fetchTrueFitTodaySessions,
  fetchTrueFitLessonPrep,
  fetchTrueFitObservation,
  fetchTrueFitDiagnosis,
  fetchTrueFitRemediation,
  fetchTrueFitMastery,
} from '../lib/truefitApi.js';
import {
  deriveSessionStagePresence,
  suggestedSessionStage,
  formatSessionProgressStrip,
} from '../lib/truefitLoop.js';

/** Cap fan-out to first K sessions (Option A chatty-read mitigation). */
const PROGRESS_FIRST_K = 5;
const actions = [
  { stage: 'prep', event: 'prepare', label: '準備課程', icon: 'menu_book', read: fetchTrueFitLessonPrep },
  { stage: 'observe', event: 'observe', label: '課堂觀察', icon: 'visibility', read: fetchTrueFitObservation },
  { stage: 'diagnose', event: 'diagnose', label: '錯誤診斷', icon: 'psychology', read: fetchTrueFitDiagnosis },
  { stage: 'remediate', event: 'remediate', label: '補救計畫', icon: 'healing', read: fetchTrueFitRemediation },
  { stage: 'mastery', event: 'mastery', label: '精熟檢核', icon: 'verified', read: fetchTrueFitMastery },
];
const fixtureDemoEnabled = import.meta.env.DEV;
function openFixtureDemo() { window.location.hash = '#/truefit/paper-fixture'; }

const props = defineProps({
  token: { type: String, required: true },
  branchId: { type: [Number, String, null], default: null },
});

defineEmits(['prepare', 'observe', 'diagnose', 'remediate', 'mastery']);

const loading = ref(false);
const error = ref('');
const sessions = ref([]);
const metaDate = ref('');
const sessionList = ref(null);
const progressByKey = ref({});

const metaDateLabel = computed(() => (
  metaDate.value ? `日期：${metaDate.value}` : '今日'
));

function formatTimeRange(session) {
  const start = String(session?.start_time || '').slice(0, 5);
  const end = String(session?.end_time || '').slice(0, 5);
  if (start && end) return `${start} – ${end}`;
  return start || '時間待確認';
}

function sessionListKey(session) {
  if (session?.class_session_id) return `s-${session.class_session_id}`;
  const classId = session?.student_class_id || 0;
  const start = String(session?.start_time || '').slice(0, 5);
  return `p-${classId}-${session.session_date}-${start}`;
}

function sessionQuery(session) {
  const s = session || {};
  if (s.class_session_id) {
    return { classSessionId: s.class_session_id };
  }
  return {
    studentClassId: s.student_class_id,
    sessionDate: s.session_date,
    startTime: String(s.start_time || '').slice(0, 5),
  };
}

const cards = computed(() => sessions.value.map((session) => {
  const key = sessionListKey(session);
  return { key, session, progress: progressByKey.value[key] };
}));

// A stalled stage must not block every later card or the refresh control.
async function withReadDeadline(parent, read) {
  const request = new AbortController();
  const cancel = () => request.abort();
  const timer = setTimeout(cancel, 15000);
  parent.addEventListener('abort', cancel, { once: true });
  try {
    return await read(request.signal);
  } finally {
    clearTimeout(timer);
    parent.removeEventListener('abort', cancel);
  }
}

async function loadProgressForSession(session, signal) {
  if (signal.aborted) return;
  const query = { token: props.token, ...sessionQuery(session) };
  const pairs = await withReadDeadline(signal, (readSignal) =>
    Promise.all(actions.map(async ({ stage, read }) => [
      stage, await read({ ...query, signal: readSignal }).catch(() => undefined),
    ])));
  if (signal.aborted) return;
  const payloads = Object.fromEntries(pairs);
  const presence = deriveSessionStagePresence(payloads, session);
  progressByKey.value[sessionListKey(session)] = {
    label: formatSessionProgressStrip(presence),
    next: suggestedSessionStage(presence, payloads),
  };
}

function loadProgressFanout(signal) {
  if (signal.aborted || !sessionList.value) return;
  // Queue visible cards once per refresh. One lesson at a time, five GETs at most.
  let queue = Promise.resolve();
  const enqueue = (session) => {
    queue = queue.then(() => loadProgressForSession(session, signal));
  };
  const targets = sessions.value.slice(0, PROGRESS_FIRST_K);
  if (typeof IntersectionObserver !== 'function') {
    targets.forEach(enqueue);
    return;
  }

  const pending = new Map(targets.map((session, i) => [sessionList.value.children[i], session]));
  const observer = new IntersectionObserver((entries) => {
    for (const { target, isIntersecting } of entries) {
      if (signal.aborted || !isIntersecting || !pending.has(target)) continue;
      enqueue(pending.get(target));
      pending.delete(target);
      observer.unobserve(target);
    }
  });
  signal.addEventListener('abort', () => observer.disconnect(), { once: true });
  for (const node of pending.keys()) observer.observe(node);
}

function validSchedule({ data, meta } = {}) {
  if (!Array.isArray(data) || meta?.count !== data.length || !/^\d{4}-\d{2}-\d{2}$/.test(meta.date)) return false;
  const keys = new Set();
  for (const row of data) {
    if (!row || !Number.isSafeInteger(row.student_class_id) || row.student_class_id <= 0
      || (row.class_session_id !== null && !(Number.isSafeInteger(row.class_session_id) && row.class_session_id > 0))
      || typeof row.start_time !== 'string' || !/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/.test(row.start_time)
      || (Number(props.branchId) > 0 && row.branch_id != null && row.branch_id !== Number(props.branchId))
      || row.session_date !== meta.date) return false;
    const key = sessionListKey(row);
    if (keys.has(key)) return false;
    keys.add(key);
  }
  return true;
}

let active;
async function loadSessions() {
  active?.abort();
  active = new AbortController();
  const { signal } = active;
  loading.value = true;
  error.value = '';
  sessions.value = [];
  metaDate.value = '';
  progressByKey.value = {};
  try {
    const payload = await withReadDeadline(signal, (readSignal) => fetchTrueFitTodaySessions({
      token: props.token,
      branchId: props.branchId,
      signal: readSignal,
    }));
    if (signal.aborted) return;
    if (!validSchedule(payload)) throw new Error();
    sessions.value = payload.data;
    metaDate.value = payload.meta.date;
  } catch (e) {
    if (!signal.aborted) {
      error.value = ['truefit_disabled', 'truefit_forbidden'].includes(e?.code)
        ? e.message : '暫時無法確認今日課程，請重新整理。';
    }
    return;
  } finally {
    if (!signal.aborted) loading.value = false;
  }
  await nextTick();
  loadProgressFanout(signal);
}

onMounted(loadSessions);
onBeforeUnmount(() => active?.abort());
watch(() => [props.token, props.branchId], loadSessions);
</script>

<style scoped>
.tf-workspace-page {
  max-width: 720px;
  margin: 0 auto;
}

.tf-loading {
  display: grid;
  gap: var(--ds-space-3);
}

.tf-session-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: var(--ds-space-3);
}

.tf-session-card {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--ds-space-3);
  padding: var(--ds-space-4);
  border: 1px solid var(--ds-hairline);
  border-radius: var(--ds-radius-md);
  background: var(--ds-surface-0);
  box-shadow: var(--ds-shadow-sm);
}

.tf-session-card__main {
  min-width: 0;
  flex: 1 1 12rem;
  overflow-wrap: anywhere;
}

.tf-session-card__time {
  display: flex;
  align-items: center;
  gap: var(--ds-space-1);
  margin: 0 0 var(--ds-space-2);
  font-size: var(--ds-font-size-sm);
  color: var(--ds-text-secondary);
  font-weight: var(--ds-font-weight-semibold);
}

.tf-session-card__time .material-symbols-outlined {
  font-size: 18px;
}

.tf-session-card__student {
  margin: 0;
  font-size: var(--ds-font-size-lg);
  color: var(--ds-text-primary);
}

.tf-session-card__subject {
  margin: var(--ds-space-1) 0 0;
  color: var(--ds-text-secondary);
}

.tf-session-card__campus {
  margin: var(--ds-space-1) 0 0;
  font-size: var(--ds-font-size-sm);
  color: var(--ds-text-tertiary);
}

.tf-session-card__progress {
  margin: var(--ds-space-2) 0 0;
  font-size: var(--ds-font-size-sm);
  line-height: 1.45;
  color: var(--ds-text-secondary);
}

.tf-session-card__actions {
  display: flex;
  flex-direction: column;
  gap: var(--ds-space-2);
  align-self: center;
  flex-shrink: 0;
}

.tf-session-card__cta {
  flex-shrink: 0;
}

@media (max-width: 560px) {
  .tf-session-card {
    flex-direction: column;
    align-items: stretch;
  }

  .tf-session-card__main {
    flex-basis: auto;
    min-height: 9.5rem;
  }

  .tf-session-card__actions {
    width: 100%;
  }

  .tf-session-card__cta {
    width: 100%;
    min-height: var(--ds-control-height-touch);
  }
}
</style>
