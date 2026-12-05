<template>
  <article class="learning-record-preview" aria-label="評量內容預覽">
    <h4 class="learning-record-preview__header">內容預覽</h4>

    <div v-if="preview.hasContent" class="learning-record-preview__body">
      <dl v-if="preview.signals.length" class="learning-record-preview__signals">
        <div v-for="signal in preview.signals" :key="signal.label">
          <dt>{{ signal.label }}</dt>
          <dd>{{ signal.value }}</dd>
        </div>
      </dl>

      <dl v-if="preview.details.length" class="learning-record-preview__details">
        <div v-for="detail in preview.details" :key="detail.label">
          <dt>{{ detail.label }}</dt>
          <dd>{{ detail.value }}</dd>
        </div>
      </dl>
    </div>

    <p v-else class="learning-record-preview__empty">尚未填寫評量內容</p>
  </article>
</template>

<script setup>
import { computed } from 'vue';
import { buildLearningRecordPreview } from '../../lib/learningRecordPreview';

const props = defineProps({
  record: {
    type: Object,
    required: true,
  },
});

const preview = computed(() => buildLearningRecordPreview(props.record));
</script>

<style scoped>
.learning-record-preview {
  margin-top: 12px;
  padding-top: 12px;
  border-top: 1px solid var(--ds-hairline);
  color: var(--ds-ink);
}

.learning-record-preview__header {
  margin: 0 0 12px;
  font-size: var(--tpl-text-list);
  line-height: 1.3;
  font-weight: 700;
}

.learning-record-preview__body {
  display: grid;
  gap: 12px;
}

.learning-record-preview dl {
  margin: 0;
}

.learning-record-preview__signals {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(5.5rem, 100%), 1fr));
  gap: 12px;
}

.learning-record-preview__signals > div {
  min-width: 0;
}

.learning-record-preview dt {
  color: var(--ds-ink-secondary);
  font-size: var(--tpl-text-caption);
  line-height: 1.4;
  font-weight: 600;
}

.learning-record-preview dd {
  margin: 0;
  font-size: var(--tpl-text-body);
  line-height: 1.5;
  overflow-wrap: anywhere;
  white-space: pre-wrap;
}

.learning-record-preview__signals dd {
  margin-top: 4px;
  font-weight: 600;
}

.learning-record-preview__details {
  display: grid;
  gap: 8px;
}

.learning-record-preview__details > div {
  display: grid;
  grid-template-columns: minmax(10rem, 25%) minmax(0, 1fr);
  gap: 12px;
  align-items: start;
}

.learning-record-preview__empty {
  margin: 0;
  color: var(--ds-ink-secondary);
  font-size: var(--tpl-text-body);
}

@media (max-width: 640px) {
  .learning-record-preview__details > div {
    grid-template-columns: minmax(0, 1fr);
    gap: 4px;
  }
}
</style>
