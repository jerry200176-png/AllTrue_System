<template>
  <section v-if="reviewing || lessons.length || failed" class="held-review" aria-label="同科舊課">
    <template v-if="reviewing">
      <div class="held-review-heading">
        <h3 ref="heading" tabindex="-1">已建立課程，請核對同科舊課</h3>
        <button type="button" class="primary" @click="finish">完成</button>
      </div>
      <p v-if="loading" role="status">正在核對舊課，現在也可以直接完成。</p>
      <p v-else-if="failed" role="alert">暫時無法核對舊課。課程已建立，請從課表查看，勿重複建立。</p>
      <template v-else>
        <p v-if="lessons.some(r => !r.locked)">每次只預覽一堂，堂數變化不累加。需要改掛時，請從課表開啟原堂次，選「改到其他合約」。</p>
        <p v-if="truncated">僅列最近 50 堂，其餘請查課表。</p>
        <ul>
          <li v-for="row in lessons" :key="row.class_session_id">
            <div class="held-review-heading">
              <div>
                <strong>{{ label(row) }} {{ row.date }} {{ row.start_time }}–{{ row.end_time }}</strong>
                <p>原合約 #{{ row.student_class_id }} · {{ row.closed_on }} 結束</p>
              </div>
              <p v-if="row.locked">原合約帳務已鎖定，請先核對，不能改掛或重複補登。</p>
              <button v-else type="button" class="ghost" :aria-label="label(row) + row.date + row.start_time + ' 預覽改掛'" :disabled="busy" @click="preview(row)">預覽改掛</button>
            </div>
            <div v-if="selected === row.class_session_id" aria-live="polite">
              <p v-if="busy">核對原課和新合約中…</p>
              <p v-else-if="unavailable" role="alert">無法確認這堂能否改掛，請從課表核對原課和新合約。請勿重複補登。</p>
              <div v-else-if="result?.choices">
                <p>有多份同科新合約，請選擇要預覽的合約。</p>
                <button v-for="id in result.choices" :key="id" type="button" class="ghost" @click="preview(row, id)">預覽 #{{ id }}</button>
              </div>
              <div v-else-if="result?.changes" class="held-delta">
                <strong>預覽結果，尚未改掛</strong>
                <p v-for="(change, i) in result.changes" :key="change.before.id">
                  {{ i === 0 ? '原合約' : '新合約' }} #{{ change.before.id }} · 已用 {{ change.before.used_sessions }} → {{ change.after.used_sessions }}
                  · 剩餘 {{ change.before.remaining_sessions }} → {{ change.after.remaining_sessions }}
                </p>
                <p v-if="result.warnings">這堂有額外提醒，請先從課表核對再決定。</p>
              </div>
            </div>
          </li>
        </ul>
      </template>
    </template>
    <p v-else-if="failed" role="status">暫時無法核對舊課。補登之前請先查看課表。</p>
    <p v-else role="status">最近 7 天內結束的同科合約已有{{ truncated ? '至少 ' : ' ' }}{{ lessons.length }} 堂已上課。{{ lessons.some(r => !r.locked) ? '建立後可預覽改掛' : '原合約帳務已鎖定，不能改掛' }}，請勿重複補登。</p>
  </section>
</template>

<script setup>
import { nextTick, onUnmounted, ref, watch } from 'vue';
import { captureRequestScope } from '../lib/requestScope.js';
import { createdContracts, previewHeldLesson, readRecentLessons } from '../lib/recentHeldLessons.js';

const props = defineProps({ query: Object, subjects: Array, reviewing: Boolean });
const emit = defineEmits(['done', 'dismiss']);
const heading = ref(null);
const lessons = ref([]);
const loading = ref(false);
const failed = ref(false);
const truncated = ref(false);
const busy = ref(false);
const selected = ref(null);
const result = ref(null);
const unavailable = ref(false);
let context;
let contracts = [];
const label = row => props.subjects.find(s => Number(s.id) === row.subject_id)?.label || '同科課程';

function finish() {
  const valid = context?.current();
  context?.controller.abort();
  emit(valid ? 'done' : 'dismiss');
}

watch(() => JSON.stringify(props.query), (_key, _last, cleanup) => {
  if (props.reviewing) {
    emit('dismiss');
    return;
  }
  const query = props.query;
  lessons.value = [];
  failed.value = false;
  loading.value = !!query;
  context = null;
  if (!query) return;
  const controller = new AbortController();
  const current = captureRequestScope();
  const own = { controller, signal: controller.signal, current };
  context = own;
  const timer = setTimeout(async () => {
    try {
      const data = await readRecentLessons(query, own);
      if (own.signal.aborted || !current()) return;
      lessons.value = data.data;
      truncated.value = data.truncated;
    } catch {
      if (!own.signal.aborted && current()) failed.value = true;
    } finally {
      if (!own.signal.aborted) {
        loading.value = false;
        if (props.reviewing && (!current() || (!lessons.value.length && !failed.value))) finish();
      }
    }
  }, 180);
  cleanup(() => { clearTimeout(timer); controller.abort(); });
}, { immediate: true });

// Bind the response to this exact selection, even after A → B → A.
function captureOffer() {
  const start = context;
  return (created) => {
    if (!start || start !== context || start.signal.aborted || !start.current()) return false;
    contracts = createdContracts(created);
    return !!contracts.length && (loading.value || !!lessons.value.length);
  };
}
defineExpose({ captureOffer });
watch(() => props.reviewing, async (open) => {
  if (open) {
    await nextTick();
    heading.value?.focus();
  }
});

async function preview(row, choice) {
  if (busy.value || !props.reviewing) return;
  if (!context?.current()) return finish();
  const own = context;
  busy.value = true;
  unavailable.value = false;
  selected.value = row.class_session_id;
  result.value = null;
  try {
    // A lesson could have changed between form selection and creation.
    const latest = await readRecentLessons(props.query, own);
    if (!latest.data.some(r => ['class_session_id', 'student_class_id', 'subject_id', 'locked', 'closed_on', 'date', 'start_time', 'end_time']
      .every(key => r[key] === row[key]))) throw new Error('changed');
    const response = await previewHeldLesson(row, contracts, own, choice);
    if (!own.signal.aborted && own.current()) result.value = response;
  } catch {
    if (!own.signal.aborted && own.current()) unavailable.value = true;
  } finally {
    if (!own.signal.aborted) {
      busy.value = false;
      if (!own.current()) finish();
    }
  }
}

onUnmounted(() => context?.controller.abort());
</script>

<style scoped>
.held-review { margin: 12px 16px; padding: 16px; background: var(--ds-primary-wash); border-radius: var(--ds-radius-lg); color: var(--ds-ink); }
.held-review-heading { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; }
.held-review :is(p, h3) { margin: 4px 0; overflow-wrap: anywhere; line-height: 1.6; }
.held-review ul { padding: 0; margin: 12px 0 0; list-style: none; }
.held-review li { padding: 12px; margin-top: 8px; background: var(--ds-canvas-soft); border-radius: var(--ds-radius-md); }
.held-delta { padding-top: 8px; color: var(--ds-ink); }
</style>
