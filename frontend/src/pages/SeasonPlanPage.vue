<template>
  <PageShell>
    <PageHeader :title="`${plan?.season?.name ?? '假期'}加課`" :context="plan?.season ? `${md(plan.season.starts_on)}–${md(plan.season.ends_on)}` : ''" />

    <Alert v-if="failed" tone="danger" title="名單沒有載入">
      <Button variant="outline" class="tw:mt-2 tw:min-h-11 tw:text-tpl-body" :disabled="loading" @click="load">再試一次</Button>
    </Alert>

    <SectionCard v-else-if="!plan" aria-busy="true">
      <p class="tw:sr-only" role="status">正在載入名單</p>
      <div v-for="n in 3" :key="n" class="tw:grid tw:gap-3 tw:p-5"><Skeleton class="tw:h-6 tw:w-40" /><Skeleton class="tw:h-24 tw:w-full" /></div>
    </SectionCard>

    <SectionCard v-else-if="!plan.items.length">
      <p class="tw:m-0 tw:p-8 tw:text-center tw:text-tpl-body">{{ plan.enabled ? '目前沒有要加課的學生' : '這間分校還沒有開放' }}</p>
    </SectionCard>

    <template v-else>
      <div class="tw:flex tw:flex-wrap tw:gap-2">
        <FilterChip v-for="[key, label] in views" :key="key" :active="view === key" :count="counts[key]" @click="show(key)">{{ label }}</FilterChip>
      </div>
      <SectionCard>
        <p v-if="!rows.length" class="tw:m-0 tw:p-8 tw:text-center tw:text-tpl-body">{{ view === 'open' ? '都看完了' : '還沒有' }}</p>
        <ul v-else class="tw:m-0 tw:list-none tw:p-0">
          <li
            v-for="item in rows"
            :key="keyOf(item)"
            tabindex="-1"
            data-testid="season-row"
            class="tw:grid tw:gap-x-8 tw:gap-y-4 tw:border-border tw:p-5 tw:text-tpl-body tw:outline-none tw:lg:grid-cols-2 tw:[&+&]:border-t"
          >
            <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-3">
              <div>
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-3 tw:gap-y-1">
                  <h3 class="tw:m-0 tw:text-tpl-list tw:font-bold tw:whitespace-nowrap">{{ item.student_name }}</h3>
                  <StatusBadge v-if="stateOf(item)" :tone="stateOf(item)[1]">{{ stateOf(item)[0] }}</StatusBadge>
                  <Button v-if="item.decision" variant="ghost" :class="[BUTTON, 'tw:-my-2 tw:-mr-5 tw:ml-auto tw:text-foreground']" :disabled="item.saving" @click="act($event, item, item.parent_answer ? 'approved' : null)">復原</Button>
                </div>
                <p class="tw:m-0 tw:text-tpl-secondary">{{ [item.grade_label, item.subject, item.teacher_name, item.class_type_label].filter(Boolean).join('・') }}</p>
              </div>
              <template v-if="!closed(item)">
                <ul class="tw:m-0 tw:grid tw:list-none tw:gap-1 tw:p-0">
                  <li v-for="(reason, i) in item.reasons" :key="i" class="tw:flex tw:gap-3">
                    <span v-if="reason.on" class="tw:shrink-0 tw:text-tpl-secondary tw:tabular-nums">{{ md(reason.on) }}</span>
                    <span class="tw:min-w-0 tw:[overflow-wrap:anywhere]">{{ reason.text }}</span>
                  </li>
                </ul>
                <ul class="tw:m-0 tw:grid tw:list-none tw:gap-2 tw:p-0">
                  <li v-for="slot in item.slots" :key="`${slot.date} ${slot.start_time}`" class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-3 tw:font-semibold tw:tabular-nums" :class="{ 'tw:min-h-11': windowOf(item) && isLeft(slot) }">
                    <span class="tw:whitespace-nowrap">{{ md(slot.date) }}（{{ weekday(slot.date) }}）{{ slot.start_time }}–{{ slot.end_time }}</span>
                    <span v-if="slot.shared" class="tw:font-normal tw:text-tpl-secondary">加入現有班</span>
                    <span v-if="slot.booked" class="tw:ml-auto tw:font-normal tw:text-tpl-secondary">已排課</span>
                    <Button v-else-if="windowOf(item) && isLeft(slot)" variant="outline" :class="[OUTLINE, 'tw:ml-auto']" :disabled="item.saving" @click="book(item, slot)">排課</Button>
                  </li>
                </ul>
                <p v-if="toBook(item) && item.book === 'pull' && item.pulls.length" class="tw:m-0">堂數已排滿，會先用最後面的課：{{ pullsOf(item) }}</p>
              </template>
            </div>

            <div v-if="waiting(item) || item.error || (toBook(item) && (item.book === 'renew' || !item.slots.length))" class="tw:grid tw:min-w-0 tw:content-start tw:gap-3">
              <p v-if="waiting(item) && !item.slots.length" class="tw:m-0 tw:font-semibold">這些時間都被排走了</p>
              <p v-else-if="waiting(item)" class="tw:m-0 tw:rounded-2xl tw:bg-muted tw:p-4 tw:whitespace-pre-line tw:[overflow-wrap:anywhere]">{{ item.message }}</p>
              <p v-if="item.error" role="alert" class="tw:m-0 tw:font-semibold tw:text-[var(--ds-danger-text)]">{{ item.error }}</p>
              <div class="tw:flex tw:flex-wrap tw:gap-2">
                <template v-if="!item.decision">
                  <Button v-if="item.slots.length" :class="BUTTON" :disabled="item.saving" @click="act($event, item, 'approved')">核准</Button>
                  <Button variant="outline" :class="OUTLINE" :disabled="item.saving" @click="act($event, item, 'skipped')">略過</Button>
                </template>
                <template v-else-if="waiting(item) && item.slots.length">
                  <Button :class="[BUTTON, 'tw:max-sm:w-full']" :disabled="item.saving" @click="copy(item)">{{ copied === item.message ? '已複製' : '複製訊息' }}</Button>
                  <Button variant="outline" :class="[OUTLINE, 'tw:max-sm:flex-1']" :disabled="item.saving" @click="act($event, item, 'approved', 'yes')">家長答應</Button>
                  <Button variant="outline" :class="[OUTLINE, 'tw:max-sm:flex-1']" :disabled="item.saving" @click="act($event, item, 'approved', 'no')">家長不要</Button>
                </template>
                <Button v-else-if="toBook(item) && item.book === 'renew'" :class="BUTTON" :disabled="item.saving" @click="renew(item)">{{ RENEW_LESSONS_LABEL }}</Button>
                <Button v-else-if="windowOf(item) && !item.slots.length" variant="outline" :class="OUTLINE" :disabled="item.saving" @click="book(item)">排課</Button>
              </div>
            </div>
          </li>
        </ul>
      </SectionCard>
    </template>
  </PageShell>
</template>

<script setup>
import { computed, nextTick, ref, shallowRef, watch } from 'vue';
import { Alert } from '../components/ui/alert';
import { Button } from '../components/ui/button';
import { FilterChip, PageHeader, PageShell, SectionCard, StatusBadge } from '../components/ui/page';
import { Skeleton } from '../components/ui/skeleton';
import { useSeasonPlan, viewOf } from '../composables/useSeasonPlan.js';
import { buildStudentsCommercialNav } from '../lib/authoritativeMutationRoutes.js';
import { copyTextExclusive } from '../lib/clipboardLock.js';
import { RENEW_LESSONS_LABEL } from '../lib/courseIntent.js';
import { ymdInTaipei } from '../lib/sessionDates.js';

const props = defineProps({ branchId: { type: [Number, String], default: null } });
const emit = defineEmits(['navigate']);
const { plan, loading, failed, counts, load, decide } = useSeasonPlan(() => props.branchId);

const VIEWS = [['open', '要看'], ['approved', '已核准'], ['skipped', '略過'], ['closure_only', '過年停課']];
const views = computed(() => VIEWS.filter(([key]) => key !== 'closure_only' || counts.value[key] || view.value === key));
const BUTTON = 'tw:min-h-11 tw:px-5 tw:text-tpl-body tw:font-semibold';
const OUTLINE = `${BUTTON} tw:text-foreground`;
const keyOf = (item) => `${item.student_id}-${item.course_id}`;
const booking = (item) => item.parent_answer === 'yes';
const closed = (item) => item.decision === 'skipped' || item.parent_answer === 'no'; // nothing left to do: one short row
const windowOf = (item) => toBook(item) && item.book !== 'renew' && { 'add-session': 'quick-add', 'manual-sessions': 'manual-session' }[item.book_via];
const waiting = (item) => !closed(item) && !booking(item); // for the director, or for the parent's answer
// item.book: 'open' = room for the dates, 'pull' = full, so booking uses the last planned lessons (item.pulls), 'renew' = nothing left to use.
const isLeft = (slot) => !slot.booked && slot.date >= ymdInTaipei();
const toBook = (item) => booking(item) && (!item.slots.length || item.slots.some(isLeft));
// A shared package can use another subject's lesson: 「英文 3/31、3/24」.
const pullsOf = (item) => item.pulls.map(({ date, subject = item.subject }, i) => (
  subject === (i ? item.pulls[i - 1].subject ?? item.subject : item.subject) ? md(date) : `${subject} ${md(date)}`)).join('、');
const stateOf = (item) => ({ yes: ['家長答應', 'success'], no: ['家長不要', 'neutral'] }[item.parent_answer]
  ?? { approved: ['已核准', 'success'], skipped: ['已略過', 'neutral'] }[item.decision]);
const md = (ymd) => String(ymd).slice(5, 10).split('-').map(Number).join('/');
const weekday = (ymd) => '日一二三四五六'[new Date(`${ymd}T00:00:00Z`).getUTCDay()];

// The rows picked when the chip was pressed: a row that was just decided stays put, because its next step is right there.
const view = ref('open');
const rows = shallowRef([]);
function show(key) {
  view.value = key;
  rows.value = plan.value.items.filter((item) => viewOf(item) === key);
}
watch(plan, (now) => { if (now) show(['open', 'approved', 'closure_only'].find((key) => counts.value[key]) ?? 'open'); });

async function act(event, item, decision, parentAnswer) {
  const row = event.currentTarget.closest('li');
  decide(item, decision, parentAnswer);
  await nextTick();
  row.focus(); // the pressed button is gone; the keyboard stays on this student
}

const copied = ref('');
async function copy(item) {
  const done = await copyTextExclusive(item.message);
  if (done === null) return;
  copied.value = done ? item.message : '';
  item.error = done ? '' : '沒有複製到，請選取上面的文字複製。';
}

const book = (item, slot) => emit('navigate', { target: 'course-mgmt', intent: windowOf(item), studentId: item.student_id, courseId: item.course_id, date: slot?.date, startTime: slot?.start_time, endTime: slot?.end_time });
const renew = (item) => emit('navigate', buildStudentsCommercialNav(item, { intent: 'purchase' }));
</script>
