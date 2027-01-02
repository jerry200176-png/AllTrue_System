<script setup>
import { computed, nextTick, ref, useId, watch } from 'vue';
import { Minus, Plus, X } from 'lucide-vue-next';
import { Button } from '../ui/button';
import { Input } from '../ui/input';
import { control } from '../ui/page';

const props = defineProps({
  gradeIds: { type: Array, required: true },
  presets: { type: Array, required: true },
  editing: Boolean,
});
const subjects = defineModel({ type: Array, required: true });
const adjusted = ref(false);
const expanded = ref(false);
const choicesId = useId();
const fields = ref(null);
const defaults = computed(() => {
  if (!props.gradeIds.length) return [];
  // Same ordered rules as the API for a single round shared by all these grades.
  return props.presets.find(rule => props.gradeIds.every(id => id >= rule.from && id <= rule.through))?.names || [];
});
const extras = computed(() => {
  const picked = new Set(subjects.value.map(subject => subject.name.trim()));
  const names = [...defaults.value, '國語', '國文', '英文', '數學', '社會', '自然', '歷史', '地理', '公民', '生物', '理化', '物理', '化學', '地科'];
  return [...new Set(names)].filter(name => !picked.has(name));
});
function reset() {
  adjusted.value = false;
  expanded.value = false;
  subjects.value = defaults.value.map(name => ({ name, quick: true }));
}
watch(defaults, () => {
  if (!props.editing && !adjusted.value) reset();
}, { immediate: true });

function remove(index) {
  adjusted.value = true;
  subjects.value = subjects.value.filter((_, i) => i !== index);
}
async function add(name) {
  if (subjects.value.length >= 20) return;
  adjusted.value = true;
  subjects.value = [...subjects.value, { name, quick: !!name }];
  if (!name) {
    expanded.value = false;
    await nextTick();
    const inputs = fields.value?.querySelectorAll('input');
    inputs?.[inputs.length - 1]?.focus();
  }
}
</script>

<template>
  <fieldset class="tw:m-0 tw:min-w-0 tw:border-0 tw:p-0" data-testid="exam-subjects">
    <legend class="tw:mb-2 tw:p-0 tw:text-tpl-body tw:font-medium">考試科目</legend>
    <div class="tw:grid tw:min-w-0 tw:gap-2">
      <p v-if="!editing && !gradeIds.length && !adjusted" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary">勾選年級後會帶入常用科目。</p>
      <p v-else-if="!editing && !presets.length" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary">暫時讀不到年級預設，請按「加科目」選擇。</p>
      <p v-else-if="gradeIds.length > 1" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary">這些年級共用同一份科目。考科不同時，可分開建立場次。</p>
      <div ref="fields" class="tw:flex tw:min-w-0 tw:flex-wrap tw:gap-2" aria-live="polite">
        <template v-for="(subject, i) in subjects" :key="subject.id || 'new-' + i">
          <Button v-if="subject.quick" type="button" variant="outline" :class="control.row"
            data-testid="exam-chosen-subject" :aria-label="'移除' + subject.name" @click="remove(i)">
            {{ subject.name }} <X :size="16" aria-hidden="true" />
          </Button>
          <div v-else class="tw:flex tw:w-full tw:min-w-0 tw:items-center tw:gap-2">
            <Input v-model="subject.name" maxlength="40" :aria-label="'科目 ' + (i + 1)" placeholder="例如：生活"
              class="tw:h-11 tw:min-w-0 tw:text-tpl-body tw:md:text-tpl-body" />
            <Button type="button" variant="ghost" :class="control.row" :aria-label="'移除科目 ' + (i + 1)" @click="remove(i)">移除</Button>
          </div>
        </template>
      </div>
      <div class="tw:flex tw:flex-wrap tw:gap-2">
        <Button type="button" variant="outline" :class="control.row" :aria-expanded="expanded" :aria-controls="expanded ? choicesId : undefined"
          :disabled="subjects.length >= 20" @click="expanded = !expanded">
          <component :is="expanded ? Minus : Plus" :size="18" aria-hidden="true" />{{ expanded ? '收起選項' : '加科目' }}
        </Button>
        <Button v-if="!editing && adjusted && defaults.length" type="button" variant="ghost" :class="control.row" @click="reset">依年級重設</Button>
      </div>
      <p v-if="subjects.length >= 20" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary">每場最多 20 科。</p>
      <div v-if="expanded" :id="choicesId" class="tw:flex tw:flex-wrap tw:gap-2">
        <Button v-for="name in extras" :key="name" type="button" variant="secondary" :class="control.row"
          :disabled="subjects.length >= 20" @click="add(name)">{{ name }}</Button>
        <Button type="button" variant="outline" :class="control.row" :disabled="subjects.length >= 20" @click="add('')">自訂科目</Button>
      </div>
    </div>
  </fieldset>
</template>
