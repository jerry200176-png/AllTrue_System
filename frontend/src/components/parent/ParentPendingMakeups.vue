<script setup>
import { ref, watch } from 'vue';
import { Alert } from '@/components/ui/alert';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import ParentMakeupSlotPicker from './ParentMakeupSlotPicker.vue';

const props = defineProps({
  offers: { type: Array, default: null },
  token: { type: String, required: true },
  refreshing: { type: Boolean, default: false },
});
const emit = defineEmits(['picked', 'refresh']);
const opened = ref(new Set());
watch(() => props.token, () => opened.value.clear());

function show(id, event) {
  event.currentTarget.closest('li')?.focus({ preventScroll: true });
  opened.value.add(id);
}

function originalLesson(item) {
  const [, month, day] = item.session_date.split('-');
  return `原課堂 ${Number(month)}/${Number(day)} ${item.start_time}–${item.end_time}`;
}
</script>

<template>
  <Alert v-if="offers === null" tone="warning" title="待選補課載入失敗">
    <Button type="button" variant="outline" class="tw:mt-2 tw:min-h-11 tw:text-tpl-body"
      data-testid="retry-makeups" :disabled="refreshing" @click="emit('refresh')">
      {{ refreshing ? '載入中…' : '重新載入待選補課' }}
    </Button>
  </Alert>
  <Card v-else-if="offers.length" class="tw:gap-3 tw:py-5 tw:shadow-none" data-testid="pending-makeups">
    <CardHeader class="tw:px-5 tw:pb-0">
      <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">待選補課</CardTitle>
    </CardHeader>
    <CardContent class="tw:px-5">
      <ul class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:divide-y tw:divide-border tw:p-0">
        <li v-for="(offer, index) in offers" :key="offer.id" tabindex="-1"
          class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2 tw:py-4 tw:first:pt-0 tw:last:pb-0">
          <div>
            <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:wrap-anywhere">
              {{ offer.subject || '課程' }}<template v-if="offer.campus_name">・{{ offer.campus_name }}</template>
            </p>
            <p class="tw:m-0 tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">{{ originalLesson(offer) }}</p>
          </div>
          <!-- Keep the first choice one tap away. Don't fetch slots for every outstanding case at once. -->
          <ParentMakeupSlotPicker v-if="index === 0 || opened.has(offer.id)"
            :leave-case-id="offer.id" :token="token" @picked="emit('picked', $event)" />
          <Button v-else type="button" variant="outline" class="tw:min-h-11 tw:self-start tw:rounded-full tw:text-tpl-body"
            :data-testid="`show-makeup-${offer.id}`" :aria-label="`查看補課時段，${offer.subject || '課程'}，${originalLesson(offer)}`"
            @click="show(offer.id, $event)">
            查看補課時段
          </Button>
        </li>
      </ul>
    </CardContent>
  </Card>
</template>
