<template>
  <PageShell>
    <PageHeader title="我的薪水" context="只有你自己看得到" />
    <div class="tw:mb-3 tw:flex tw:items-center tw:justify-between tw:gap-2" role="group" aria-label="選擇月份">
      <Button type="button" variant="outline" :class="control.row" @click="shift(-1)">上個月</Button>
      <strong class="tw:text-tpl-body tw:tabular-nums" aria-live="polite">{{ month.replace('-', ' 年 ') }} 月</strong>
      <Button type="button" variant="outline" :class="control.row" :disabled="month >= thisMonth" @click="shift(1)">下個月</Button>
    </div>
    <Alert v-if="error" tone="danger" :title="error">
      <Button type="button" variant="outline" :class="control.row" class="tw:mt-2" @click="load">重試</Button>
    </Alert>
    <div v-else-if="!pay" class="tw:grid tw:gap-2" role="status" aria-label="載入中" aria-busy="true">
      <Skeleton class="tw:h-20 tw:motion-reduce:animate-none" aria-hidden="true" />
    </div>
    <template v-else>
      <StatStrip aria-label="我的薪水">
        <StatItem :label="pay.locked ? '薪水（主任已結算）' : month === thisMonth ? '到目前薪水（還沒結算）' : '薪水（還沒結算）'" :value="`NT$ ${fmt(pay.salary)}`" :sub="`${pay.hours} 小時・${pay.lessons} 堂`" />
        <StatItem v-if="week && month === thisMonth" label="本週已上" :value="week.hours" unit="小時" :sub="`${week.lessons} 堂`" />
      </StatStrip>
      <p class="tw:mt-3 tw:text-tpl-body">{{ pay.locked ? '主任已結算，這是最後數字。有問題請找主任。' : '只算已點名的課。主任結算後才是最後數字；數字不對時，先看有沒有漏點名，再找主任。' }}</p>

      <SectionCard title="怎麼算的" class="tw:mt-4">
        <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:gap-3 tw:px-5 tw:pb-5 tw:text-tpl-body tw:tabular-nums tw:md:grid-cols-5">
          <div v-for="level in levels" :key="level.key"><dt :class="factLabel">{{ level.label }}時數</dt><dd class="tw:m-0 tw:font-semibold">{{ pay.level_hours?.[level.key] ?? 0 }} 小時</dd></div>
          <div>
            <dt :class="factLabel">行政加給</dt>
            <dd class="tw:m-0">{{ pay.admin_bonus > 0 ? `NT$ ${fmt(pay.admin_bonus)}` : '—' }}<span v-if="pay.admin_bonus_reason" class="tw:block tw:text-tpl-body tw:text-tpl-secondary">{{ pay.admin_bonus_reason }}</span></dd>
          </div>
        </dl>
      </SectionCard>

      <SectionCard v-if="pay.rules?.length" title="薪水規則" class="tw:mt-4">
        <div v-for="(rule, index) in pay.rules" :key="index" class="tw:px-5 tw:pb-5 tw:text-tpl-body">
          <p v-if="pay.rules.length > 1" class="tw:mt-0 tw:mb-2 tw:font-semibold">{{ rule.campus }}</p>
          <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:gap-3 tw:tabular-nums tw:md:grid-cols-4">
            <div v-for="level in levels" :key="level.key"><dt :class="factLabel">{{ level.label }}時薪</dt><dd class="tw:m-0 tw:font-semibold">NT$ {{ fmt(rule.base_rates[level.key]) }}</dd></div>
          </dl>
          <ul class="tw:mt-3 tw:mb-0 tw:pl-5">
            <li>每堂薪水 = 時數乘以時薪。時數照課程排定的長度算。</li>
            <li>同一時段同時上好幾堂（併堂）：這段時間只算一次，用最高的時薪，每多一堂每小時加 NT$ {{ fmt(rule.concurrency_bonus) }}。錢記在時薪最高那一堂，其他堂只算沒重疊的時間（整堂重疊就是 NT$ 0）。</li>
            <li>要點名完成的課才會算進來。</li>
          </ul>
        </div>
      </SectionCard>

      <SectionCard title="逐堂明細" :count="pay.sessions?.length ?? 0" class="tw:mt-4">
        <p v-if="!pay.sessions?.length" role="status" class="tw:m-0 tw:px-5 tw:pb-5 tw:text-tpl-body tw:text-tpl-secondary">本月還沒有已點名的課。</p>
        <ul v-else role="list" aria-label="逐堂薪資明細" class="tw:m-0 tw:list-none tw:divide-y tw:divide-border tw:px-5 tw:pt-0 tw:pb-3">
          <li v-for="(s, index) in pay.sessions" :key="index" class="tw:grid tw:grid-cols-[1fr_auto] tw:gap-x-3 tw:py-2 tw:[overflow-wrap:anywhere]">
            <span class="tw:text-tpl-body tw:font-semibold">{{ s.student_name }}</span>
            <span class="tw:text-right tw:text-tpl-body tw:font-semibold tw:tabular-nums">NT$ {{ fmt(s.session_salary) }}</span>
            <span class="tw:col-span-2 tw:text-tpl-body tw:text-tpl-secondary tw:tabular-nums tw:md:col-span-1">{{ String(s.session_date || "").slice(5) }} {{ s.start_time }}–{{ s.end_time }}・{{ s.subject }}・{{ s.level_label }}</span>
            <span class="tw:col-span-2 tw:text-tpl-body tw:text-tpl-secondary tw:tabular-nums tw:md:col-span-1 tw:md:text-right">{{ classTypeLabel(s.class_type) }}・{{ s.hours }} 小時<template v-if="s.concurrency_bonus_amount < 0 && Number(s.session_salary) === 0">・併堂，算在同時段另一堂</template><template v-else-if="s.concurrency_bonus_amount < 0">・併堂，只算沒重疊的時間</template><template v-else>，時薪 {{ fmt(s.effective_rate) }}<template v-if="s.concurrency_bonus_amount > 0"> + 併堂 {{ fmt(s.concurrency_bonus_amount) }}</template></template></span>
          </li>
        </ul>
      </SectionCard>
    </template>
  </PageShell>
</template>

<script setup>
// #6460: a part-time teacher's own pay. The server returns the caller's own row only and asks for the PIN (page gate in App.vue).
import { onMounted, ref } from 'vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { PageHeader, PageShell, SectionCard, StatItem, StatStrip, control } from '@/components/ui/page';
import { classTypeLabel } from '../lib/calendarFormat.js';
import { getAccessToken as getToken } from '../lib/authedFetch.js';

const pay = ref(null);
const week = ref(null);
const error = ref('');
const ym = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
const thisMonth = ym(new Date());
const month = ref(thisMonth);
function shift(step) {
  const [y, m] = month.value.split('-').map(Number);
  month.value = ym(new Date(y, m - 1 + step, 1));
  pay.value = null;
  load();
}
const levels = [{ key: 'high', label: '高中' }, { key: 'junior', label: '國中' }, { key: 'elementary', label: '國小' }, { key: 'tutoring', label: '輔導' }];
const factLabel = 'tw:text-tpl-body tw:text-tpl-secondary';
const fmt = n => Number(n || 0).toLocaleString();

let latestLoad = 0;
async function load() {
  // Going back to the same month can leave two requests for it in flight.
  const request = ++latestLoad;
  const want = month.value;
  let needsPin = false;
  error.value = '';
  try {
    const token = await getToken();
    if (request !== latestLoad) return;
    async function read(path) {
      const res = await fetch(path, { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
      if (res.status === 423) needsPin = true;
      return res.ok ? res.json() : null;
    }
    const [monthPay, weekHours] = token ? await Promise.all([
      read(`/api/v1/me/month-pay?month=${want}`),
      read('/api/v1/me/week-hours'),
    ]) : [null, null];
    if (request !== latestLoad) return;
    week.value = weekHours;
    pay.value = monthPay;
    if (!monthPay) error.value = needsPin ? '要先輸入 PIN 才能看薪水。請重新打開這一頁並輸入 PIN。' : '薪水暫時讀不到，請稍後再試。';
  } catch {
    if (request !== latestLoad) return;
    error.value = '薪水暫時讀不到，請稍後再試。';
  }
}
onMounted(load);
</script>
