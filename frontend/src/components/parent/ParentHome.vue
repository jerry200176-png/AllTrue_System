<script setup>
import { computed } from 'vue';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { BlurFade, NumberTicker, ShineBorder } from '@/components/motion';

// 首頁: exactly 3 cards, each fact once (#4986 step 1). `home` comes from lib/parentHome.js.
const props = defineProps({
  home: { type: Object, required: true },
});
defineEmits(['leave', 'pay', 'learning']);
// Normalize only for display so existing fractional amounts keep up to two digits.
const displayAmount = computed(() => Number(Number(props.home.due?.amount).toFixed(2)));
const amountDecimals = computed(() => String(displayAmount.value).split('.')[1]?.length ?? 0);
const feeHeading = computed(() => {
  const due = props.home.due;
  if (due?.review) return '學費';
  return (due?.count ?? 1) === 1 ? '本期學費' : '待繳學費';
});
const dueSubline = computed(() => [
  !props.home.due?.review && props.home.due?.count > 1 && `共 ${props.home.due.count} 筆`,
  props.home.due?.dueDateLabel && `繳費期限 ${props.home.due.dueDateLabel}`,
].filter(Boolean).join('・'));
</script>

<template>
  <div class="tw:flex tw:flex-col tw:gap-4" data-guide="parent-home">
    <BlurFade>
    <Card class="tw:gap-2 tw:py-5 tw:shadow-none" data-guide="parent-home-next-lesson">
      <CardContent class="tw:px-5">
        <p class="tw:text-tpl-caption tw:text-tpl-secondary">下一堂課</p>
        <template v-if="home.nextLesson">
          <p class="tw:text-tpl-page tw:font-bold tw:tracking-tight">
            {{ home.nextLesson.dateLabel }}（{{ home.nextLesson.weekday }}）{{ home.nextLesson.time }}
          </p>
          <p class="tw:text-tpl-caption tw:text-tpl-secondary">
            {{ [home.nextLesson.subject, home.nextLesson.teacher, home.nextLesson.daysLeft === 0 ? '今天' : `還有 ${home.nextLesson.daysLeft} 天`].filter(Boolean).join('・') }}
          </p>
          <Badge v-if="home.nextLesson.leaveRequested" variant="outline" class="tw:mt-2">請假確認中</Badge>
          <Button v-else-if="home.nextLesson.canLeave" variant="secondary" class="tw:mt-4 tw:h-14 tw:text-[length:var(--tpl-text-body)] tw:w-full" @click="$emit('leave', home.nextLesson.session)">請假</Button>
        </template>
        <p v-else class="tw:text-tpl-body">目前沒有排定的課，有安排會通知您</p>
      </CardContent>
    </Card>
    </BlurFade>

    <BlurFade :delay="60">
    <Card :class="['tw:gap-2 tw:py-5 tw:shadow-none', home.due && 'tw:border-[var(--ds-brand-ink)] tw:bg-[var(--ds-brand-ink)] tw:text-white']" data-guide="parent-home-money">
      <CardContent class="tw:px-5">
        <p :class="['tw:text-tpl-caption', home.due ? 'tw:text-white/60' : 'tw:text-tpl-secondary']">{{ feeHeading }}</p>
        <template v-if="home.due">
          <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
            <p :class="['tw:font-bold tw:leading-none tw:tracking-tighter', !home.due.review && home.due.amount != null ? 'tw:text-tpl-num-sm tw:min-[400px]:text-tpl-num' : 'tw:text-tpl-page']">
              <template v-if="home.due.review">帳務確認中</template>
              <template v-else-if="home.due.amount == null">有課程待繳</template>
              <template v-else>$<NumberTicker :value="displayAmount" :decimals="amountDecimals" /></template>
            </p>
            <Badge v-if="!home.due.review && (home.due.count ?? 1) === 1" variant="outline" class="tw:border-white/30 tw:text-white/80">待繳</Badge>
          </div>
          <p v-if="dueSubline" class="tw:text-tpl-caption tw:text-white/60">{{ dueSubline }}</p>
          <ShineBorder class="tw:mt-4" :colors="['white', 'var(--ds-brand-sun)']">
            <Button class="tw:h-14 tw:text-[length:var(--tpl-text-body)] tw:w-full tw:bg-[var(--ds-brand-sun)] tw:hover:bg-[var(--ds-brand-gold)] tw:font-bold tw:text-[color:var(--ds-brand-glyph)] tw:transition-transform tw:motion-safe:active:scale-[0.96]" @click="$emit('pay')">{{ home.due.review ? '查看帳務' : '繳費方式' }}</Button>
          </ShineBorder>
        </template>
        <p v-else class="tw:text-tpl-list tw:font-semibold">{{ home.noPaymentRequired ? '目前不用繳費' : '本期學費已繳清，謝謝您' }}</p>
      </CardContent>
    </Card>
    </BlurFade>

    <BlurFade :delay="120">
    <Card class="tw:gap-2 tw:py-5 tw:shadow-none" data-guide="parent-home-feedback">
      <CardContent class="tw:px-5">
        <div class="tw:flex tw:items-center tw:justify-between tw:gap-2">
          <p class="tw:text-tpl-caption tw:text-tpl-secondary">老師的新回饋</p>
          <Badge v-if="home.feedback?.isNew">新</Badge>
        </div>
        <p v-if="home.feedback" class="tw:text-tpl-body">
          {{ home.feedback.dateLabel }} {{ home.feedback.subject }}{{ home.feedback.text ? `：${home.feedback.text}` : '' }}
        </p>
        <p v-else class="tw:text-tpl-body">目前沒有新回饋</p>
        <Button variant="secondary" class="tw:mt-4 tw:h-14 tw:text-[length:var(--tpl-text-body)] tw:w-full" @click="$emit('learning')">查看回饋並回覆老師</Button>
      </CardContent>
    </Card>
    </BlurFade>
  </div>
</template>
