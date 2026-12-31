<!-- 今日工作台's way into 假期加課. Not there at all unless this campus is switched on and there is somebody to act on. -->
<template>
  <button
    v-if="Object.values(counts).some(Boolean)"
    type="button"
    class="tpl-card tw:flex tw:min-h-18 tw:w-full tw:cursor-pointer tw:items-center tw:gap-4 tw:rounded-3xl tw:border-solid tw:px-5 tw:py-4 tw:text-left tw:text-tpl-body tw:text-foreground tw:shadow-tpl-card tw:outline-none tw:transition-transform tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:motion-safe:active:scale-[0.98]"
    data-testid="season-plan-card"
    @click="$emit('open')"
  >
    <span class="tpl-tile tpl-g-blue tw:rounded-[0.6875rem] tw:shadow-tpl-tile"><Snowflake :size="22" :stroke-width="1.5" aria-hidden="true" /></span>
    <span class="tw:flex tw:min-w-0 tw:flex-1 tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-x-4">
      <span class="tw:font-bold">{{ plan.season.name }}加課</span>
      <span class="tw:tabular-nums">要看 <b>{{ counts.open }}</b>・已核准 {{ counts.approved }}</span>
    </span>
    <ChevronRight :size="24" :stroke-width="2.4" class="tw:shrink-0 tw:text-tpl-secondary" aria-hidden="true" />
  </button>
</template>

<script setup>
import { watch } from 'vue';
import { ChevronRight, Snowflake } from 'lucide-vue-next';
import { useSeasonPlan } from '../composables/useSeasonPlan.js';

const props = defineProps({
  branchId: { type: [Number, String], default: null },
  refreshing: { type: Boolean, default: false }, // the home page's own 重新整理, also on every return to it
});
defineEmits(['open']);
const { plan, counts, load } = useSeasonPlan(() => props.branchId, { summary: true });
watch(() => props.refreshing, (now) => { if (now) load(); });
</script>
