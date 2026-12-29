<script setup>
import { computed, useId } from 'vue';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Alert } from '@/components/ui/alert';

const props = defineProps({
  edit: { type: Object, required: true },
  disabled: Boolean,
});
const prefix = useId();
const locked = computed(() => props.disabled || props.edit.saving || props.edit.uncertain);
</script>

<template>
  <div class="teacher-choice">
    <label v-if="edit.canPick" class="keep">
      <input type="checkbox" v-model="edit.keep" :disabled="locked" />
      不換老師
      <span v-if="edit.currentName" class="teacher-name">{{ edit.currentName }}</span>
    </label>
    <span v-else role="status">未找到對應堂次，暫時不能換老師。</span>
    <template v-if="!edit.keep && edit.canPick">
      <div v-if="edit.loading" role="status">正在查詢空堂…</div>
      <div v-else-if="edit.lookupError" role="alert" class="retry">
        {{ edit.lookupError }}
        <Button type="button" variant="outline" :disabled="locked" @click="edit.retry">重新查詢</Button>
      </div>
      <span v-if="!edit.slot" role="status">請選擇當天能上完整堂課的時間。</span>
      <span v-else-if="!edit.choices.length && !edit.loading && !edit.lookupError" role="status">這個時段沒有可換的老師</span>
      <template v-else-if="edit.choices.length">
        <Label :for="prefix + '-teacher'">改由誰上課</Label>
        <select class="tw:rounded-sm" :id="prefix + '-teacher'" data-testid="lesson-teacher" v-model="edit.selection" :disabled="locked">
          <option value="" disabled>{{ edit.correction ? '選擇實際授課老師' : '選擇有空的老師' }}</option>
          <option v-for="t of edit.choices" :key="t.id" :value="String(t.id)">
            {{ t.name }}{{ t.restore ? '（回正班老師）' : '' }}
          </option>
        </select>
        <Label :for="prefix + '-reason'">原因（選填）</Label>
        <Input :id="prefix + '-reason'" v-model="edit.reason" :disabled="locked" maxlength="255" />
      </template>
    </template>
    <Alert v-if="edit.uncertain" tone="warning">未能確認結果，請重新載入課表查核。</Alert>
    <Alert v-else-if="edit.error" tone="danger">{{ edit.error }}</Alert>
  </div>
</template>

<style scoped>
.teacher-choice { display: grid; gap: 8px; min-width: 0; margin-block: 4px; }
.keep, .retry { display: flex; align-items: center; gap: 10px; min-height: 44px; }
.keep { font-weight: 600; cursor: pointer; }
.keep input { width: 20px; height: 20px; margin: 0; accent-color: var(--ds-ink); }
.teacher-name { margin-inline-start: auto; max-width: 55%; overflow-wrap: anywhere; font-weight: 400; }
.teacher-choice select, .teacher-choice :deep(input:not([type="checkbox"])) {
  min-height: 44px; min-width: 0; width: 100%; font-size: var(--ds-font-size-lg); box-sizing: border-box;
}
.teacher-choice select {
  border: 1px solid var(--ui-input); color: var(--ui-foreground);
  background: var(--ui-background); padding-inline: 10px;
}
</style>
