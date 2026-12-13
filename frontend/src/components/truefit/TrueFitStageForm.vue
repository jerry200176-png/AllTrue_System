<script setup>
import { onMounted, ref } from 'vue';
import { Button } from '../ui/button';
import { Alert } from '../ui/alert';
import { Skeleton } from '../ui/skeleton';

const props = defineProps({
  load: { type: Function, required: true },
  saving: Boolean,
});
defineEmits(['save']);

const state = ref('loading');
async function read() {
  state.value = 'loading';
  try {
    await props.load();
    state.value = 'ready';
  } catch {
    state.value = 'error';
  }
}
onMounted(read);
</script>

<template>
  <form :aria-busy="state === 'loading' || saving" :inert="saving"
    @submit.prevent="state === 'ready' && !saving && $emit('save')">
    <Skeleton v-if="state === 'loading'" class="tw:h-24" />
    <Alert v-else-if="state === 'error'" tone="danger">
      <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
        暫時無法確認這堂課的紀錄。
        <Button variant="outline" type="button" class="tw:min-h-11" @click="read">重新讀取</Button>
      </div>
    </Alert>
    <slot v-else />
  </form>
</template>
