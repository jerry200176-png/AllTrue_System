<script setup>
import { computed, ref } from 'vue';
import { safeHttpHref } from '../lib/safeHttpHref.js';
import { Button } from './ui/button';
import { control } from './ui/page/tones.js';
import { Dialog, DialogClose, DialogContent, DialogTitle, DialogTrigger } from './ui/dialog';

const props = defineProps({
  attachment: { type: Object, required: true },
  index: { type: Number, required: true },
});
const failed = ref(false);
const href = computed(() => safeHttpHref(props.attachment.url));
const downloadOnly = computed(() => failed.value || !href.value ||
  (props.attachment.mime_type && !props.attachment.mime_type.startsWith('image/')));
</script>

<template>
  <Dialog>
    <DialogTrigger as-child>
      <button type="button" class="attachment-thumb-link" :aria-label="`查看附件 ${index + 1}：${attachment.original_name || '檔案'}`">
        <span v-if="downloadOnly" class="tw:block tw:break-all tw:p-2 tw:text-tpl-caption">{{ attachment.original_name || '附件檔案' }}</span>
        <img v-else :src="attachment.url" @error="failed = true" alt="" class="attachment-thumb" loading="lazy" />
      </button>
    </DialogTrigger>
    <DialogContent :show-close-button="false" :aria-describedby="undefined" class="tw:grid-rows-[auto_minmax(0,1fr)] tw:max-h-[calc(100dvh-env(safe-area-inset-top)-env(safe-area-inset-bottom)-2rem)] tw:sm:max-w-4xl tw:p-3">
      <div class="tw:flex tw:min-w-0 tw:items-center tw:justify-between tw:gap-3">
        <DialogTitle class="tw:min-w-0 tw:break-all tw:line-clamp-2">{{ attachment.original_name || `附件 ${index + 1}` }}</DialogTitle>
        <DialogClose as-child><Button type="button" variant="outline" :class="control.row">返回回報</Button></DialogClose>
      </div>
      <div v-if="downloadOnly" class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
        <span>此附件無法預覽。</span>
        <Button v-if="href" as="a" :href="href" :download="attachment.original_name || true" variant="outline" :class="control.row">下載附件</Button>
      </div>
      <img v-else :src="attachment.url" @error="failed = true" :alt="attachment.original_name || '回報附件圖片'" class="tw:block tw:min-h-0 tw:w-full tw:h-full tw:object-contain" />
    </DialogContent>
  </Dialog>
</template>

<style scoped>
.attachment-thumb-link {
  display: block; padding: 0; cursor: pointer; width: 120px; height: 120px; border-radius: var(--ds-radius-lg); overflow: hidden;
  border: 1px solid var(--border); background: var(--ds-canvas-soft);
}
.attachment-thumb { width: 100%; height: 100%; object-fit: cover; }
</style>
