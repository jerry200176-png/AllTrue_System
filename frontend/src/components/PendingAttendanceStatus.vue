<script setup>
import { Ellipsis } from 'lucide-vue-next';
import { Button } from './ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from './ui/dropdown-menu';

defineProps({
  student: String,
  options: { type: Array, required: true },
  selected: String,
});
const emit = defineEmits(['choose']);
</script>

<template>
  <div role="group" :aria-label="(student || '學生') + '點名狀態'">
    <Button
      v-for="opt in options" :key="opt.value"
      type="button"
      :aria-pressed="selected === opt.value"
      :variant="selected === opt.value ? 'default' : 'outline'"
      class="tw:h-11 tw:min-w-11 tw:px-2 tw:text-tpl-caption"
      @click="emit('choose', opt.value)"
    >{{ opt.label }}</Button>
    <DropdownMenu>
      <DropdownMenuTrigger as-child>
        <Button
          type="button"
          :aria-label="selected === 'absent' ? '已選缺席，更多點名狀態' : '更多點名狀態'"
          :aria-pressed="selected === 'absent'"
          :variant="selected === 'absent' ? 'default' : 'ghost'"
          class="tw:h-11 tw:min-w-11 tw:px-2 tw:text-tpl-caption"
        >
          <template v-if="selected === 'absent'">缺席</template>
          <Ellipsis v-else aria-hidden="true" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" aria-label="更多點名狀態">
        <DropdownMenuItem class="tw:min-h-11 tw:gap-2" @select="emit('choose', 'absent')">
          缺席<span class="tw:text-tpl-body tw:text-tpl-secondary">不扣堂、不順延</span>
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  </div>
</template>
