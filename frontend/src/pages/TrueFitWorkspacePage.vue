<template>
  <PageShell class="tf-workspace-page tw:max-w-3xl tw:px-0">
    <PageHeader title="今日課程">
      <template v-if="metaDate" #context>
        <time :datetime="metaDate" class="tw:tabular-nums">{{ metaDate }}</time>
        <span v-if="sessions.length" class="tw:tabular-nums"> · 共 {{ sessions.length }} 堂</span>
      </template>
      <template #actions>
        <Button
          type="button"
          variant="outline"
          :class="control.pageIcon"
          aria-label="重新整理"
          :disabled="loading"
          @click="loadSessions"
        >
          <RefreshCw aria-hidden="true" />
        </Button>
        <Button v-if="fixtureDemoEnabled" type="button" variant="outline" :class="control.page" @click="openFixtureDemo">
          <FlaskConical aria-hidden="true" />合成資料驗證
        </Button>
      </template>
    </PageHeader>

    <Alert v-if="error" tone="danger">{{ error }}</Alert>
    <div v-else-if="loading" class="tw:grid tw:gap-3" role="status" aria-label="讀取今日課程">
      <Skeleton v-for="n in 3" :key="n" class="tw:h-24" />
    </div>
    <Alert v-else-if="!sessions.length" title="今天沒有待備課的堂次">
      若您預期應有課程，請確認課表或稍後重新整理。
    </Alert>

    <ul
      v-else
      ref="sessionList"
      class="tw:m-0 tw:grid tw:list-none tw:gap-3 tw:p-0"
      aria-label="今日課程清單"
      aria-description="備課 → 觀察 → 診斷 → 補救 → 精熟"
    >
      <li v-for="({ session, progress, key }, i) in cards" :key="key" class="tf-session-card tw:min-w-0">
        <SectionCard class="tw:grid tw:items-center tw:gap-3 tw:p-4 tw:sm:grid-cols-[minmax(0,1fr)_13rem] tw:sm:p-5">
          <div class="tw:min-w-0">
            <p class="tw:flex tw:items-center tw:gap-2 tw:font-semibold tw:tabular-nums">
              <Clock aria-hidden="true" :size="16" />
              {{ formatTimeRange(session) }}
            </p>
            <h3 class="tw:mt-2 tw:text-tpl-list tw:font-bold tw:text-foreground">{{ session.student_name || '學生' }}</h3>
            <p class="tw:mt-1 tw:text-tpl-secondary">
              {{ session.subject_name || '科目待確認' }}<span v-if="session.campus_name"> · {{ session.campus_name }}</span>
            </p>
            <div
              v-if="i < PROGRESS_FIRST_K"
              class="tf-session-card__progress tw:mt-3 tw:grid tw:grid-cols-[repeat(auto-fit,minmax(5.5em,1fr))] tw:gap-1 tw:text-tpl-caption tw:text-tpl-secondary"
              :data-testid="progress ? 'truefit-session-progress' : undefined"
              :aria-busy="!progress"
            >
              <template v-if="progress">
                <span v-for="label in progress.labels" :key="label" class="tw:whitespace-nowrap">{{ label }}</span>
              </template>
              <template v-else>
                <Skeleton v-for="action in actions" :key="action.stage" class="tw:h-[1lh]" />
              </template>
            </div>
          </div>
          <div class="tw:grid tw:gap-1">
            <Button
              v-for="action in actions"
              :key="action.stage"
              type="button"
              :class="['tf-session-card__cta', control.row]"
              :variant="progress?.next === action.stage ? 'default' : 'ghost'"
              @click="$emit(action.event, session)"
            >
              <component :is="action.icon" aria-hidden="true" />
              {{ progress?.next === action.stage ? '下一步 · ' : '' }}{{ action.label }}
            </Button>
          </div>
        </SectionCard>
      </li>
    </ul>
  </PageShell>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { BadgeCheck, Bandage, BookOpen, Brain, Clock, Eye, FlaskConical, RefreshCw } from 'lucide-vue-next';
import { Alert } from '../components/ui/alert';
import { Button } from '../components/ui/button';
import { PageHeader, PageShell, SectionCard, control } from '../components/ui/page';
import { Skeleton } from '../components/ui/skeleton';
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
  { stage: 'prep', event: 'prepare', label: '準備課程', icon: BookOpen, read: fetchTrueFitLessonPrep },
  { stage: 'observe', event: 'observe', label: '課堂觀察', icon: Eye, read: fetchTrueFitObservation },
  { stage: 'diagnose', event: 'diagnose', label: '錯誤診斷', icon: Brain, read: fetchTrueFitDiagnosis },
  { stage: 'remediate', event: 'remediate', label: '補救計畫', icon: Bandage, read: fetchTrueFitRemediation },
  { stage: 'mastery', event: 'mastery', label: '精熟檢核', icon: BadgeCheck, read: fetchTrueFitMastery },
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
    labels: formatSessionProgressStrip(presence),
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
