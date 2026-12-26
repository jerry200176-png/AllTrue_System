<!-- #6223: home-page way into 我的 AI. Shown only to an account that may connect, so it never opens an empty page. -->
<template>
  <Button v-if="eligible" type="button" variant="outline" class="tw:min-h-12 tw:self-start tw:justify-self-start tw:px-5 tw:text-tpl-body" data-testid="ai-connect-entry" @click="$emit('open')">
    <Plug :size="20" :stroke-width="1.75" aria-hidden="true" />連接我的 AI
  </Button>
</template>

<script setup>
import { onActivated, onMounted, ref } from 'vue';
import { Plug } from 'lucide-vue-next';
import { Button } from './ui/button';
import { getSecuritySummary } from '../lib/profileService';
import { captureRequestScope } from '../lib/requestScope.js';

const props = defineProps({ getToken: { type: Function, required: true } });
defineEmits(['open']);
const eligible = ref(false);

let sameAccount = () => false;
async function check() {
  const mine = sameAccount = captureRequestScope();
  eligible.value = false;
  try {
    const body = await getSecuritySummary(props.getToken());
    if (mine === sameAccount && mine()) eligible.value = (body?.data ?? body)?.mcp?.eligible === true;
  } catch {
    // Unknown means not offered; 個人中心 still has the same screen.
  }
}
onMounted(check);
// The home page is kept alive: another account must not inherit this answer.
onActivated(() => { if (!sameAccount()) check(); });
</script>
