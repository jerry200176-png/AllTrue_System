<!-- The small cards 今日工作台 shows above its tabs. Each one decides for itself whether it has anything to show. -->
<template>
  <ParentMessagesCard :branch-id="branchId" :get-token="getToken" :refreshing="refreshing" />
  <SeasonPlanCard :branch-id="branchId" :refreshing="refreshing" @open="$emit('navigate', { target: 'season-plan' })" />
  <AiConnectEntry :get-token="getToken" @open="$emit('navigate', { target: 'profile', section: 'ai' })" />
</template>

<script setup>
import AiConnectEntry from './AiConnectEntry.vue';
import ParentMessagesCard from './ParentMessagesCard.vue';
import SeasonPlanCard from './SeasonPlanCard.vue';

defineProps({
  branchId: { type: [Number, String], default: null },
  getToken: { type: Function, required: true },
  refreshing: { type: Boolean, default: false },
});
defineEmits(['navigate']);
</script>
