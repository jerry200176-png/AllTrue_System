<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { authedFetch } from '../../lib/authedFetch.js';
import { captureRequestScope } from '../../lib/requestScope.js';
import { classTypeLabel } from '../../lib/calendarFormat.js';
import { Button } from '../ui/button';
import { Input } from '../ui/input';

const props = defineProps({ courseId: { type: [Number, String], required: true } });
const emit = defineEmits(['saved']);
const url = `/api/v1/student-classes/${props.courseId}/contract-amendment/price`;
const types = ['one_on_one', 'one_on_two', 'one_on_three'];
const control = 'tw:min-h-11 tw:w-full tw:min-w-0 tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-2 tw:text-tpl-body';
const amount = n => n.toLocaleString('zh-TW');
const offer = ref(null);
const boundary = ref(null);
const action = 'tw:h-14 tw:px-5 tw:text-[length:var(--tpl-text-body)]';
const editing = ref(false);
const busy = ref(false);
const error = ref('');
const firstType = ref('');
const nextType = ref('');
const start = ref('');
const rate = ref('');
const saved = ref(null);
const inScope = captureRequestScope();
let closed = false;
const current = () => !closed && inScope();
onBeforeUnmount(() => { closed = true; });

const choices = computed(() => offer.value?.lessons?.map((s, index, lessons) => ({
  ...s, index, firstOfDay: index > 0 && lessons[index - 1].date !== s.date,
})).filter(s => s.firstOfDay) ?? []);
const preview = computed(() => {
  const from = choices.value.find(s => s.id === Number(start.value));
  if (!from || !firstType.value || !/^[1-9]\d{0,5}$/.test(rate.value) || Number(rate.value) === offer.value.rate) return null;
  const first = from.index;
  const rest = offer.value.lessons.length - first;
  return [
    { class_type: firstType.value, sessions: first, unit_price: offer.value.rate, amount: first * offer.value.rate },
    { class_type: nextType.value, sessions: rest, unit_price: Number(rate.value), amount: rest * Number(rate.value) },
  ];
});
const lines = computed(() => saved.value || (editing.value ? preview.value : null));
const total = computed(() => lines.value?.reduce((sum, line) => sum + line.amount, 0) ?? 0);

async function request(body) {
  if (!current() || busy.value) return;
  busy.value = true;
  error.value = '';
  try {
    const res = await authedFetch(url, {
      credentials: 'include', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      method: body ? 'POST' : 'GET', body: body && JSON.stringify(body),
    }, undefined, current);
    const data = await res.json();
    if (!current()) return;
    if (!res.ok) {
      error.value = data?.message || '請重新開啟帳務核對。';
    } else if (!body) {
      offer.value = data;
      saved.value = data.price_segments;
    } else if (data.charge === body.expected_charge) {
      saved.value = preview.value;
      editing.value = false;
      emit('saved');
    } else {
      error.value = '無法確認改價結果，請重新開啟帳務核對。';
    }
  } catch {
    if (current()) error.value = '無法讀取最新價格，請重新開啟帳務核對。';
  } finally {
    busy.value = false;
  }
}

async function open() {
  firstType.value = start.value = rate.value = '';
  nextType.value = offer.value.class_type;
  error.value = '';
  editing.value = true;
  await nextTick();
  boundary.value?.focus({ preventScroll: true });
  boundary.value?.scrollIntoView?.({ block: 'start' });
}

function save() {
  if (!editing.value || !preview.value || total.value > 999999) return;
  request({
    version: offer.value.version, class_session_id: Number(start.value), first_type: firstType.value,
    next_type: nextType.value, next_rate: Number(rate.value), expected_charge: total.value,
  });
}

onMounted(() => request());
</script>

<template>
  <Button v-if="offer?.available && !editing && !saved" type="button" variant="secondary" :class="action" @click="open">從某堂起改價</Button>
  <form v-else-if="editing || saved || error" class="tw:w-full tw:min-w-0 tw:tabular-nums" @submit.prevent="save">
    <template v-if="editing">
      <fieldset class="tw:m-0 tw:grid tw:min-w-0 tw:gap-3 tw:border-0 tw:p-0" :disabled="busy">
        <legend class="tw:mb-2 tw:font-semibold">從某堂起改價</legend>
        <select ref="boundary" v-model="start" :class="control" class="tw:scroll-mt-10" aria-label="開始改價的堂次" required>
          <option value="" disabled>選擇開始改價的堂次</option>
          <option v-for="s in choices" :key="s.id" :value="s.id">第 {{ s.index + 1 }} 堂起 · {{ s.date.replaceAll('-', '/') }}</option>
        </select>
        <p v-if="choices.length < offer.lessons.length - 1">同一天有多堂課時，只能從當天第一堂起改價。</p>
        <div class="tw:grid tw:grid-cols-2 tw:items-end tw:gap-3">
          <label>原計價班型
            <select v-model="firstType" :class="control" aria-label="原計價班型" required>
              <option value="" disabled>請選擇</option>
              <option v-for="t in types" :key="t" :value="t">{{ classTypeLabel(t) }}</option>
            </select>
          </label>
          <div>原單價<div class="tw:flex tw:min-h-11 tw:items-center">{{ amount(offer.rate) }} 元／堂</div></div>
          <label>新計價班型
            <select v-model="nextType" :class="control" aria-label="新計價班型">
              <option v-for="t in types" :key="t" :value="t">{{ classTypeLabel(t) }}</option>
            </select>
          </label>
          <label class="tw:min-w-0">新單價（元／堂）
            <Input v-model="rate" inputmode="numeric" class="tw:min-h-11 tw:text-tpl-body" placeholder="輸入金額" required />
          </label>
        </div>
      </fieldset>
      <p v-if="rate && !/^[1-9]\d{0,5}$/.test(rate)" role="alert">請輸入正整數金額。</p>
      <p v-else-if="Number(rate) === offer.rate" role="alert">新單價與原單價相同。</p>
      <p v-else-if="total > 999999" role="alert">合計不可超過 999,999 元。</p>
      <p v-else-if="preview" class="tw:mt-2">只調整學費。確認後無法再次改價。</p>
    </template>
    <div v-if="lines" class="tw:mt-3 tw:grid tw:gap-2 tw:rounded-xl tw:bg-muted tw:p-3" aria-live="polite">
      <div v-for="(line, i) in lines" :key="i" class="tw:flex tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-1">
        <span class="tw:text-[length:var(--tpl-text-caption)]">{{ classTypeLabel(line.class_type) }} {{ line.sessions }} 堂，每堂 {{ amount(line.unit_price) }} 元</span>
        <span class="tw:ml-auto tw:whitespace-nowrap">{{ amount(line.amount) }} 元</span>
      </div>
      <strong class="tw:flex tw:justify-between"><span>合計</span>{{ amount(total) }} 元</strong>
    </div>
    <p v-if="error" role="alert" class="tw:mt-3 tw:text-destructive">{{ error }}</p>
    <div v-if="editing" class="tw:mt-3 tw:flex tw:justify-end tw:gap-2">
      <Button type="button" variant="secondary" :class="action" :disabled="busy" @click="editing = false; error = ''">取消</Button>
      <Button v-if="preview && total <= 999999" type="submit" :class="action" :disabled="busy">{{ busy ? '儲存中…' : '確認改價' }}</Button>
    </div>
  </form>
</template>
