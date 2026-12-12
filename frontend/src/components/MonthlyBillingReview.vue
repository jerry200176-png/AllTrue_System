<script setup>
import { computed, ref, watch, onBeforeUnmount } from 'vue';
import { ListChecks, Search } from '@lucide/vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { SectionCard, control, dataTable as t, toneText } from '@/components/ui/page';
import { trackedFetch } from '../lib/loadingBar';

const props = defineProps({ branchId: { type: [Number, String], default: null } });
const emit = defineEmits(['ledger', 'navigate']);
const courses = ref([]);
const loading = ref(false);
const error = ref('');
const name = ref('');
const appliedName = ref('');
const page = ref(1);
const lastPage = ref(1);
const reviews = computed(() => courses.value.filter(course => course.monthly_payment?.review_required));
const showPager = computed(() => lastPage.value > 1 || page.value > 1);
let requestVersion = 0;
let controller;
const money = value => value == null ? '待核對' : `NT$ ${Number(value).toLocaleString()}`;

async function reload() {
  const version = ++requestVersion;
  controller?.abort();
  controller = new AbortController();
  courses.value = [];
  error.value = '';
  loading.value = true;
  try {
    const token = JSON.parse(localStorage.getItem('alltrue_session') || 'null')?.access_token;
    if (!token) throw new Error('請先登入');
    const params = new URLSearchParams({ schedule_mode: 'date', status: 'active', per_page: '100', page: String(page.value) });
    if (props.branchId != null && props.branchId !== '') params.set('branch_id', String(props.branchId));
    if (appliedName.value) params.set('name', appliedName.value);
    const response = await trackedFetch(`/api/v1/student-classes?${params}`, {
      headers: { Accept: 'application/json', Authorization: `Bearer ${token}` }, signal: controller.signal,
    });
    if (!response.ok) throw new Error(`月結核對資料載入失敗（${response.status}）`);
    const data = await response.json();
    if (version !== requestVersion) return;
    courses.value = data.data || [];
    lastPage.value = Math.max(1, Number(data.last_page) || 1);
  } catch (failure) {
    if (version === requestVersion && failure.name !== 'AbortError') error.value = failure.message;
  } finally {
    if (version === requestVersion) loading.value = false;
  }
}
function search() { appliedName.value = name.value.trim(); page.value = 1; reload(); }
function changePage(next) { page.value = next; reload(); }
watch(() => props.branchId, () => { page.value = 1; lastPage.value = 1; reload(); }, { immediate: true });
onBeforeUnmount(() => { requestVersion += 1; controller?.abort(); });
defineExpose({ reload, loading });
</script>

<template>
  <div class="monthly-review tw:mt-4 tw:flex tw:flex-col tw:gap-4">
    <form class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-4 tw:gap-y-3" @submit.prevent="search">
      <p :class="[t.sub, 'tw:m-0 tw:min-w-0 tw:basis-full tw:text-pretty']">這些月結課程的上課堂數和帳單對不上。</p>
      <Label for="monthly-review-name" class="tw:text-tpl-body">學生姓名</Label>
      <Input id="monthly-review-name" v-model="name" type="search" placeholder="搜尋學生" class="tw:h-11 tw:w-full tw:max-w-72 tw:text-tpl-body" />
      <Button type="submit" variant="outline" :class="control.row"><Search class="tw:size-4" aria-hidden="true" />搜尋</Button>
    </form>

    <SectionCard title="月結待核對課程" :count="loading || error ? null : reviews.length" data-testid="monthly-review-card">
      <div v-if="loading" class="tw:flex tw:flex-col tw:gap-3 tw:px-5 tw:pb-5" aria-busy="true" data-testid="monthly-review-loading">
        <Skeleton v-for="n in 4" :key="n" class="tw:h-14 tw:w-full" />
      </div>
      <div v-else-if="error" class="tw:px-5 tw:pb-5">
        <Alert tone="danger" title="無法載入月結待核對課程" class="tw:text-tpl-body">
          <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
            <span class="tw:min-w-0 tw:flex-1">{{ error }}</span>
            <Button variant="outline" :class="control.row" @click="reload">重新載入</Button>
          </div>
        </Alert>
      </div>
      <template v-else>
        <div v-if="!reviews.length" class="tw:flex tw:flex-col tw:items-center tw:gap-2 tw:px-5 tw:pb-8 tw:pt-4 tw:text-center" role="status">
          <ListChecks class="tw:size-6 tw:text-tpl-secondary" aria-hidden="true" />
          <p class="tw:m-0 tw:text-tpl-body tw:font-semibold">本頁沒有待核對的月結課程</p>
          <p :class="[t.sub, 'tw:m-0 tw:text-pretty']">可搜尋學生，或查看下一頁；本頁結果不代表所有月份都有帳單。</p>
        </div>
        <Table v-else :class="[t.table, t.stackTable]">
          <TableCaption class="tw:sr-only">月結待核對課程</TableCaption>
          <TableHeader :class="t.stackHead">
            <TableRow class="tw:hover:bg-transparent">
              <TableHead scope="col" :class="[t.head, 'tw:pl-5']">學生／課程</TableHead>
              <TableHead scope="col" :class="t.head">合約期間／登錄收款</TableHead>
              <TableHead scope="col" :class="t.head">上課月份與缺少帳單的堂次</TableHead>
              <TableHead scope="col" :class="[t.head, 'tw:pr-5']">下一步</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody :class="t.stackBody">
            <TableRow v-for="course in reviews" :key="course.ID" :class="['tw:hover:bg-muted/60', t.stackRow]">
              <TableCell :class="[t.cell, t.stackCell, t.stackWide, 'tw:pl-5 tw:align-top tw:whitespace-normal']">
                <span class="tw:block tw:font-semibold tw:whitespace-nowrap">{{ course.student_name }}</span>
                <span :class="t.sub"><span :class="t.fact">{{ course.subject_name }}</span> · <span :class="t.fact">{{ course.teacher_name }}</span></span>
              </TableCell>
              <TableCell :class="[t.cell, t.stackCell, t.stackWide, 'tw:align-top tw:whitespace-normal']" data-label="合約期間／登錄收款">
                <span :class="t.stackLabel">合約期間／登錄收款</span>
                <span :class="[t.fact, 'tw:tabular-nums']">{{ course.monthly_payment.contract_start }} ～ {{ course.monthly_payment.contract_end }}</span>
                <span :class="t.sub">系統登錄 <span :class="[t.fact, 'tw:tabular-nums']">{{ money(course.monthly_payment.registered_paid_amount) }}</span>，實收待核對</span>
                <span v-if="course.monthly_payment.periods?.some(period => period.amount_discrepancy)" :class="[t.sub, toneText.warning]">帳單總額與堂次試算不同，需核對約定</span>
              </TableCell>
              <TableCell :class="[t.cell, t.stackCell, t.stackWide, 'tw:align-top tw:whitespace-normal']" data-label="上課月份與帳單">
                <span :class="t.stackLabel">上課月份與缺少帳單的堂次</span>
                <div v-for="month in course.monthly_payment.session_review" :key="month.calendar_month" class="tw:mb-2 last:tw:mb-0">
                  <span class="tw:tabular-nums"><span :class="t.fact">{{ month.calendar_month }}</span> · <span :class="t.fact">已上 {{ month.completed_sessions }} 堂</span> · <span :class="t.fact">試算 {{ money(month.estimated_charge) }}</span></span>
                  <span v-if="month.uncovered_sessions" :class="[t.sub, toneText.warning]">{{ month.uncovered_sessions }} 堂沒有帳單</span>
                  <span v-if="month.outside_contract_sessions" :class="[t.sub, toneText.warning]">{{ month.outside_contract_sessions }} 堂超出合約日期</span>
                </div>
                <span :class="t.sub">估算，不等於帳單。</span>
              </TableCell>
              <TableCell :class="[t.cell, t.stackCell, t.stackWide, 'tw:pr-5 tw:align-top']" data-label="下一步">
                <div class="tw:flex tw:flex-wrap tw:gap-2 tw:lg:justify-end">
                  <Button variant="ghost" :class="control.row" :aria-label="`看收款：${course.student_name}`" @click="emit('ledger', { id: course.ID })">看收款</Button>
                  <Button variant="outline" :class="control.row" :aria-label="`前往課程核對：${course.student_name}`" @click="emit('navigate', { target: 'course-mgmt', studentId: course.StudentID, courseId: course.ID, studentName: course.student_name })">前往課程核對</Button>
                </div>
              </TableCell>
            </TableRow>
          </TableBody>
        </Table>
      </template>
      <template v-if="!loading && !error && showPager" #footer>
        <Button variant="ghost" :class="control.row" :disabled="page <= 1" @click="changePage(page - 1)">上一頁</Button>
        <span class="tw:tabular-nums">第 {{ page }} / {{ lastPage }} 頁（月結課程）</span>
        <Button variant="ghost" :class="control.row" :disabled="page >= lastPage" @click="changePage(page + 1)">下一頁</Button>
      </template>
    </SectionCard>
  </div>
</template>
