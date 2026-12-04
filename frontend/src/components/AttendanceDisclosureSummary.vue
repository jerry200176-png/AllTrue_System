<script setup>
import { ChevronRight } from 'lucide-vue-next';

defineProps({ title: { type: String, required: true } });
</script>

<template>
  <summary class="tw:flex tw:min-h-11 tw:cursor-pointer tw:list-none tw:items-center tw:gap-3 tw:rounded-[inherit] tw:px-4 tw:py-3 tw:text-start tw:focus-visible:outline-2 tw:focus-visible:outline-ring tw:group-open:border-b tw:group-open:rounded-b-none tw:[&::-webkit-details-marker]:hidden">
    <ChevronRight aria-hidden="true" :size="20" class="tw:shrink-0 tw:text-tpl-secondary tw:group-open:rotate-90" />
    <span class="tw:flex tw:min-w-0 tw:flex-1 tw:flex-col tw:gap-1 tw:wrap-anywhere tw:md:flex-row tw:md:items-center tw:md:justify-between">
      <span class="tw:text-tpl-body tw:font-semibold tw:text-foreground">{{ title }}</span>
      <span class="tw:text-tpl-caption tw:text-tpl-secondary tw:empty:hidden"><slot /></span>
    </span>
  </summary>
</template>
