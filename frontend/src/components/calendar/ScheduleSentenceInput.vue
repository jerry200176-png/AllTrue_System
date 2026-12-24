<!-- #6468: type one sentence, get the usual 調課／請假 dialog filled in. Saves nothing itself. -->
<template>
  <form class="tw:mt-2.5 tw:min-w-0" data-testid="schedule-sentence" @submit.prevent="submit">
    <Input
      v-model="text"
      type="text"
      class="tw:h-11 tw:text-[length:var(--tpl-text-caption)]"
      placeholder="打一句話排課：王小明 週三 改 週五 18:00"
      aria-label="打一句話排課"
      autocomplete="off"
      enterkeyhint="go"
      @update:model-value="message = ''"
    />
    <p role="status" class="tw:m-0 tw:text-sm tw:text-foreground" :class="message && 'tw:mt-2'">{{ message }}</p>
  </form>
</template>

<script setup>
import { ref } from 'vue';
import { Input } from '../ui/input';
import { parseScheduleSentence } from '../../lib/scheduleSentence.js';
import { ymdInTaipei } from '../../lib/sessionDates.js';

const props = defineProps({
  lessons: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
});
const emit = defineEmits(['open']);
const text = ref('');
const message = ref('');

function submit() {
  if (props.loading) {
    message.value = '課表還在載入，請等一下再按一次。';
    return;
  }
  const result = parseScheduleSentence(text.value, props.lessons, ymdInTaipei());
  message.value = result.ok ? '' : result.message;
  if (!result.ok) return;
  text.value = '';
  emit('open', result);
}
</script>
