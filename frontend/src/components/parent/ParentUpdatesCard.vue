<script setup>
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { listActiveParentUpdates } from '../../lib/parentReleaseNotes';

defineProps({
  parentReleaseNotes: { type: Array, default: () => listActiveParentUpdates() },
});
</script>

<template>
  <Card v-if="parentReleaseNotes.length" class="tw:gap-0 tw:py-5 tw:shadow-none" data-guide="parent-updates">
    <CardHeader class="tw:px-5 tw:pb-2">
      <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">與您有關的更新</CardTitle>
    </CardHeader>
    <CardContent class="tw:px-5">
      <ul class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:divide-y tw:divide-border tw:p-0">
        <li v-for="note in parentReleaseNotes" :key="note.id" class="tw:py-3 tw:first:pt-1 tw:last:pb-1">
          <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-foreground">{{ note.title }}</p>
          <p class="tw:m-0 tw:mt-1 tw:text-tpl-caption tw:text-tpl-secondary">{{ note.summary }}</p>
        </li>
      </ul>
    </CardContent>
  </Card>
</template>
