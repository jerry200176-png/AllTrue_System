import { computed, ref, useId } from 'vue';
import { recipientCount } from '../lib/slipData.js';

export function useSlipDeliveryPreview(raw, sharedEstimate, notBound) {
  const summary = ref(null);
  const summaryId = useId();
  const invalidChannels = computed(() => {
    const channels = raw.value?.delivery_channels;
    return channels != null && (![channels.telegram, channels.line].every(n => Number.isSafeInteger(n) && n >= 0)
      || channels.telegram + channels.line !== recipientCount(raw.value));
  });
  // Keep the confirmation dialog for legacy previews without both server snapshots.
  const directSend = computed(() => {
    const count = recipientCount(raw.value);
    return !invalidChannels.value && !sharedEstimate.value && !notBound.value && Number.isSafeInteger(count) && count > 0
      && [raw.value?.recipient_snapshot, raw.value?.send_snapshot].every(value => typeof value === 'string' && value.trim());
  });
  return { summaryId, summary, invalidChannels, directSend };
}
