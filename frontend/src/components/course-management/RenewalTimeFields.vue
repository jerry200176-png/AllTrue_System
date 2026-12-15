<script setup>
import { computed, ref, watch } from 'vue';
import { authedFetchRetry401 } from '../../lib/authedFetch';
import { buildCreateTeacherOptions } from '../../lib/courseTeacherOptions';
import { Button } from '../ui/button';
import { Input } from '../ui/input';

const props = defineProps({
  form: { type: Object, required: true },
  disabled: Boolean,
  teachers: { type: Array, default: () => [] },
});
const partnerTeachers = ref([]);
const loading = ref(false);
const unavailable = ref(false);
const retry = ref(0);
const choices = computed(() => buildCreateTeacherOptions(
  props.form.teaching_campus_id ? partnerTeachers.value : props.teachers,
).filter(row => row.id !== props.form.original_teacher_id));

watch(() => [props.form, retry.value], async ([form], _, onCleanup) => {
  partnerTeachers.value = [];
  unavailable.value = false;
  loading.value = false;
  if (!form.teaching_campus_id) return;
  const controller = new AbortController();
  onCleanup(() => controller.abort());
  loading.value = true;
  try {
    const query = new URLSearchParams({ teaching_campus_id: form.teaching_campus_id, student_id: form.student_id });
    const res = await authedFetchRetry401('/api/v1/teachers?' + query, {
      headers: { Accept: 'application/json' }, signal: controller.signal,
    });
    const rows = res.ok ? await res.json() : null;
    if (!Array.isArray(rows)) throw new Error();
    if (!controller.signal.aborted) partnerTeachers.value = rows;
  } catch {
    if (!controller.signal.aborted) unavailable.value = true;
  } finally {
    if (!controller.signal.aborted) loading.value = false;
  }
}, { immediate: true });

function chooseTeacher(id) {
  const teacher = choices.value.find(row => row.id === Number(id));
  props.form.replacement = teacher ? { id: teacher.id, name: teacher.name } : null;
}

const days = ['一', '二', '三', '四', '五', '六', '日'];
const slots = computed(() => props.form.day_time_slots ?? props.form.original_slots ?? []);
function update(index, change) {
  props.form.day_time_slots = slots.value.map((slot, i) => i === index ? { ...slot, ...change } : slot);
}
function add() {
  const first = slots.value[0];
  props.form.day_time_slots = [...slots.value, { day: null, start_time: '', duration_minutes: first?.duration_minutes || 60 }];
}
function remove(index) {
  props.form.day_time_slots = slots.value.filter((_, i) => i !== index);
}
</script>

<template>
  <label class="tw:flex tw:min-w-0 tw:flex-col tw:gap-1">
    新批次老師
    <select aria-label="新批次老師" :disabled="disabled || loading" :value="form.replacement?.id ?? ''"
      class="tw:text-tpl-body tw:min-h-11 tw:w-full tw:min-w-0 tw:max-w-full" @change="chooseTeacher($event.target.value)">
      <option value="">{{ loading ? '載入上課分校老師…' : form.original_teacher ? '沿用原老師 · ' + form.original_teacher : '沿用原課程' }}</option>
      <option v-for="teacher in choices" :key="teacher.id" :value="teacher.id">{{ teacher.name }}</option>
    </select>
  </label>
  <Button v-if="unavailable" type="button" variant="outline" :disabled="disabled" @click="retry++">重新載入上課分校老師</Button>
  <fieldset :disabled="disabled" class="tw:m-0 tw:min-w-0 tw:space-y-2 tw:border-0 tw:p-0">
    <legend class="tw:font-semibold">新批次上課時段</legend>
    <div v-for="(slot, i) in slots" :key="i" class="tw:grid tw:min-w-0 tw:grid-cols-2 tw:items-end tw:gap-2">
      <label class="tw:flex tw:min-w-0 tw:flex-col">星期
        <select :value="slot.day ?? ''" class="tw:text-tpl-body tw:min-h-11 tw:max-w-full" @change="update(i, { day: Number($event.target.value) })">
          <option disabled value="">選擇星期</option>
          <option v-for="(day, j) in days" :key="day" :value="j + 1">星期{{ day }}</option>
        </select>
      </label>
      <label class="tw:min-w-0">開始時間
        <input type="time" :value="slot.start_time" class="tw:text-tpl-body tw:min-h-11 tw:w-full tw:min-w-0"
          @input="update(i, { start_time: $event.target.value })" />
      </label>
      <label class="tw:min-w-0">課長（分鐘）
        <Input class="tw:text-tpl-body tw:md:text-tpl-body tw:min-h-11" type="number" inputmode="numeric" min="30" max="480" :model-value="slot.duration_minutes"
          @update:model-value="update(i, { duration_minutes: Number($event) })" />
      </label>
      <Button class="tw:text-tpl-body" v-if="slots.length > 1" type="button" variant="ghost" :aria-label="`移除第 ${i + 1} 個時段`" @click="remove(i)">移除時段</Button>
    </div>
    <Button class="tw:text-tpl-body" v-if="slots.length < 7" type="button" variant="outline" @click="add">新增時段</Button>
    <Button class="tw:text-tpl-body" v-if="form.day_time_slots" type="button" variant="ghost" @click="form.day_time_slots = null">還原原課程時段</Button>
  </fieldset>
</template>
