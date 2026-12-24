<template>
  <Dialog :open="!!unit" @update:open="(open) => { if (!open) close(); }">
    <DialogContent
      class="tw:sm:max-w-sm tw:gap-4"
      @escape-key-down="(e) => { if (recovery.submitting) e.preventDefault(); }"
      @interact-outside="(e) => { if (recovery.submitting) e.preventDefault(); }"
    >
      <DialogHeader>
        <DialogTitle id="restore-cancelled-title">復原已取消的課</DialogTitle>
        <DialogDescription class="tw:text-sm tw:text-muted-foreground">
          同步檢查並復原這堂已取消課程的排課、評量／點名與堂數。
        </DialogDescription>
      </DialogHeader>

      <div class="tw:space-y-3">
        <p v-if="recovery.loading" class="tw:text-sm tw:text-muted-foreground" data-testid="restore-checking">
          正在檢查是否可安全復原…
        </p>
        <template v-else-if="recovery.available">
          <p class="tw:text-sm tw:text-foreground">
            取消前狀態：{{ recovery.previousStatusLabel || recovery.previous_status }}。會同步排課、評量／點名與堂數。
          </p>
          <div class="tw:space-y-1.5">
            <Label for="restore-cancelled-reason">復原原因</Label>
            <Input
              id="restore-cancelled-reason"
              v-model="recovery.reason"
              maxlength="255"
              placeholder="例如：主任誤取消"
              :disabled="recovery.submitting"
            />
          </div>
        </template>
        <p v-else class="tw:text-sm tw:text-muted-foreground" data-testid="restore-unavailable">
          {{ recovery.message || '這堂課目前無法復原。' }}
        </p>

        <Alert v-if="error" tone="danger" data-testid="restore-error">
          {{ error }}
        </Alert>
      </div>

      <DialogFooter class="tw:gap-2">
        <Button variant="outline" type="button" class="tw:min-h-11" :disabled="recovery.submitting" @click="close">
          關閉
        </Button>
        <Button
          v-if="recovery.available"
          type="button"
          class="tw:min-h-11"
          data-testid="restore-submit"
          :disabled="!recovery.reason?.trim() || recovery.submitting"
          :aria-busy="recovery.submitting || undefined"
          @click="submit"
        >
          {{ recovery.submitting ? '復原中...' : '復原這堂課' }}
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>

<script setup>
import { ref, watch } from 'vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useSessionRecovery } from '../../composables/useSessionRecovery.js';

const props = defineProps({ unit: { type: Object, default: null } });
const emit = defineEmits(['close', 'restored']);
const { recovery, reset, load, restore } = useSessionRecovery();
const error = ref('');

watch(() => props.unit?.id, (id) => {
  error.value = '';
  if (id) load(id); else reset();
}, { immediate: true });

const close = () => { if (!recovery.value.submitting) emit('close'); };
const submit = async () => {
  error.value = '';
  try {
    await restore(props.unit.id);
    emit('restored');
  } catch (e) {
    error.value = e.message || '復原失敗，請重新整理後再試';
  }
};
</script>
