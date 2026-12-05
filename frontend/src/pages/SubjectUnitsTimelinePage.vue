<template>
  <div class="tw:min-w-0 tw:text-foreground">
    <div class="tw:mb-4 tw:grid tw:min-w-0 tw:gap-3" data-guide="subject-units-header">
      <PageHeader title="科目數統計" context="按日期、分校與科目查看正課、輔導／試聽與核薪科目數的變化。">
        <template #actions>
          <div role="group" aria-label="按月查詢" class="tw:grid tw:w-full tw:grid-cols-3 tw:gap-2 tw:md:w-auto">
            <Button type="button" variant="outline" :class="control.row" class="tw:h-auto tw:min-h-11 tw:px-2 tw:whitespace-normal" @click="shiftMonth(-1)">上一個月份</Button>
            <Button type="button" variant="outline" :class="control.row" @click="setCurrentMonth">本月</Button>
            <Button type="button" variant="outline" :class="control.row" class="tw:h-auto tw:min-h-11 tw:px-2 tw:whitespace-normal" @click="shiftMonth(1)">下一個月份</Button>
          </div>
        </template>
      </PageHeader>
      <div role="group" aria-label="日期與分校" class="tw:grid tw:min-w-0 tw:grid-cols-1 tw:gap-3 tw:min-[375px]:grid-cols-2 tw:md:grid-cols-3">
        <label class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
          起日
          <input v-model="startDate" type="date" :class="rangeField" @change="loadData" />
        </label>
        <label class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
          迄日
          <input v-model="endDate" type="date" :class="rangeField" @change="loadData" />
        </label>
        <label v-if="branchOptions.length > 0" class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold tw:min-[375px]:col-span-2 tw:md:col-span-1">
          分校
          <select v-model="selectedBranchId" :class="rangeField" @change="loadData">
            <option value="all">全部可見分校</option>
            <option v-for="branch in branchOptions" :key="branch.id" :value="String(branch.id)">
              {{ branch.name }}
            </option>
          </select>
        </label>
      </div>
      <div ref="reportScope" class="tw:flex tw:min-w-0 tw:flex-wrap tw:items-baseline tw:gap-x-3 tw:gap-y-1 tw:text-tpl-caption tw:text-tpl-secondary" role="status" tabindex="-1">
        <span class="tw:[overflow-wrap:anywhere]">{{ scopeLabel }}</span>
        <span class="tw:tabular-nums">{{ periodLabel }}</span>
      </div>
    </div>

    <SectionCard v-if="loading" role="status" aria-label="正在載入科目數資料" aria-busy="true">
      <div class="tw:grid tw:gap-3 tw:p-4" aria-hidden="true">
        <Skeleton v-for="row in 6" :key="row" class="tw:h-12 tw:w-full tw:motion-reduce:animate-none" />
      </div>
    </SectionCard>

    <Alert v-else-if="errorMessage" tone="danger" title="科目數資料載入失敗" class="tw:text-tpl-body">
      <div class="tw:mt-2 tw:flex tw:flex-col tw:items-start tw:gap-3 tw:sm:flex-row tw:sm:flex-wrap tw:sm:items-center">
        <p class="tw:min-w-0 tw:text-tpl-body tw:[overflow-wrap:anywhere] tw:sm:flex-1">{{ errorMessage }}</p>
        <Button type="button" variant="outline" :class="control.row" @click="retryReport">重新載入</Button>
      </div>
    </Alert>

    <template v-else>
      <StatStrip class="tw:mb-4" data-guide="subject-units-summary" aria-label="科目數摘要">
        <StatItem
          label="完整區間核薪科目數"
          :value="formatCount(totals.final_payroll_subject_count)"
          :sub="`原始合計 ${formatCount(totals.payroll_subject_count)} · ${totals.session_count} 堂 · ${days.length} 個有資料日`"
        />
        <StatItem
          label="正課科目數（原始）"
          :value="formatCount(totals.regular_subject_count)"
          :sub="`${formatHours(totals.regular_hours)} 小時`"
        />
        <StatItem
          label="輔導／試聽科目數（原始）"
          :value="formatCount(totals.tutoring_trial_subject_count)"
          :sub="`${formatHours(totals.tutoring_trial_hours)} 小時`"
        />
        <StatItem
          label="明細列"
          :value="entries.length"
          sub="老師 × 日期 × 分校 × 科目"
        />
      </StatStrip>

      <SectionCard title="老師在目前範圍的科目數貢獻" class="tw:mb-4" data-guide="subject-units-contributions">
        <p class="tw:m-0 tw:px-5 tw:pb-3 tw:text-tpl-caption tw:text-tpl-secondary">原始科目數先完整加總，最後總計才 ÷ 8</p>
        <div v-if="teacherContributions.length === 0" :class="emptyReportState">
          <p class="tw:font-semibold">這段期間沒有老師貢獻資料</p>
          <p class="tw:text-tpl-caption tw:text-tpl-secondary">調整日期或分校範圍後再試。</p>
        </div>
        <template v-else>
          <div class="tw:md:hidden">
            <div v-if="showContributionSorting" role="group" aria-label="老師科目數排序" class="tw:grid tw:grid-cols-2 tw:gap-2 tw:border-t tw:border-border tw:px-4 tw:py-3">
              <Button
                v-for="column in contributionColumns"
                :key="column.key"
                type="button"
                :variant="contributionSortKey === column.key ? 'default' : 'outline'"
                :class="control.row"
                class="tw:min-w-0 tw:whitespace-normal"
                :aria-pressed="contributionSortKey === column.key"
                @click="toggleContributionSort(column.key)"
              >
                {{ column.sortLabel || column.label }}
                <template v-if="contributionSortKey === column.key">
                  <span aria-hidden="true">{{ contributionSortIndicator(column.key) }}</span>
                  <span class="tw:sr-only">{{ contributionSortDirection === 'desc' ? '（降冪）' : '（升冪）' }}</span>
                </template>
              </Button>
            </div>
            <ul role="list" aria-label="老師科目數貢獻" class="tw:m-0 tw:list-none tw:p-0">
              <li v-for="teacher in sortedTeacherContributions" :key="teacher.teacher_id" class="tw:border-t tw:border-border tw:px-4 tw:py-3">
                <h4 class="tw:text-tpl-body tw:font-semibold tw:[overflow-wrap:anywhere]">{{ teacher.teacher_name }}</h4>
                <dl class="tw:mt-2 tw:grid tw:grid-cols-2 tw:gap-2 tw:text-tpl-body tw:tabular-nums">
                  <div>
                    <dt class="tw:text-tpl-caption tw:text-tpl-secondary">原始科目數</dt>
                    <dd>{{ formatCount(teacher.raw_subject_count) }}</dd>
                  </div>
                  <div>
                    <dt class="tw:text-tpl-caption tw:text-tpl-secondary">核薪科目數（÷ 8）</dt>
                    <dd class="tw:font-semibold">{{ formatCount(teacher.payroll_subject_count) }}</dd>
                  </div>
                  <div v-if="showCampusProportion">
                    <dt class="tw:text-tpl-caption tw:text-tpl-secondary">占目前範圍</dt>
                    <dd>{{ formatPercent(teacher.campus_proportion_pct) }}</dd>
                  </div>
                </dl>
              </li>
            </ul>
          </div>
          <div class="tw:hidden tw:md:block">
            <table :class="dataTable.table" class="tw:w-full">
              <caption class="tw:sr-only">老師分校科目數貢獻</caption>
              <thead>
                <tr>
                  <th
                    v-for="column in contributionColumns"
                    :key="column.key"
                    scope="col"
                    :class="column.key === 'teacher' ? dataTable.head : dataTable.numHead"
                    :aria-sort="showContributionSorting && contributionSortKey === column.key ? contributionAriaSort() : undefined"
                  >
                    <Button
                      v-if="showContributionSorting"
                      type="button"
                      variant="ghost"
                      :class="[control.row, column.key === 'teacher' ? 'tw:justify-start' : 'tw:justify-end']"
                      class="tw:h-auto tw:min-h-11 tw:w-full tw:min-w-11 tw:px-0 tw:whitespace-normal"
                      :data-sort-key="column.key"
                      @click="toggleContributionSort(column.key)"
                    >{{ column.label }} <span aria-hidden="true">{{ contributionSortIndicator(column.key) }}</span></Button>
                    <span v-else>{{ column.label }}</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="teacher in sortedTeacherContributions" :key="teacher.teacher_id">
                  <th scope="row" :class="dataTable.cell" class="tw:text-left tw:font-semibold tw:[overflow-wrap:anywhere]">{{ teacher.teacher_name }}</th>
                  <td :class="dataTable.num">{{ formatCount(teacher.raw_subject_count) }}</td>
                  <td :class="dataTable.num"><strong>{{ formatCount(teacher.payroll_subject_count) }}</strong></td>
                  <td v-if="showCampusProportion" :class="dataTable.num">{{ formatPercent(teacher.campus_proportion_pct) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>
      </SectionCard>

      <SectionCard title="每日核薪科目數（原始）" class="tw:mb-4" data-guide="subject-units-trend">
        <template #actions>
          <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">選一天可快速聚焦下方明細</p>
        </template>
        <ul v-if="days.length > 0" role="list" aria-label="每日核薪科目數趨勢" class="tw:m-0 tw:grid tw:list-none tw:grid-cols-[repeat(auto-fill,minmax(4.25rem,1fr))] tw:gap-1 tw:px-4 tw:pb-4">
          <li v-for="day in days" :key="day.date" class="tw:min-w-0">
            <Button
              type="button"
              variant="ghost"
              class="tw:h-auto tw:min-h-11 tw:w-full tw:min-w-0 tw:flex-col tw:gap-1 tw:rounded-md tw:px-1 tw:py-2 tw:text-tpl-caption tw:whitespace-normal tw:tabular-nums tw:[overflow-wrap:anywhere]"
              :class="{ 'tw:bg-accent': focusedDate === day.date }"
              :aria-pressed="focusedDate === day.date"
              @click="toggleFocusedDate(day.date)"
            >
              <span class="tw:font-semibold">{{ formatCount(day.payroll_subject_count) }}</span>
              <span class="tw:flex tw:h-14 tw:w-full tw:items-end tw:justify-center tw:border-b tw:border-border tw:sm:h-20" aria-hidden="true">
                <span class="tw:w-5 tw:rounded-t-sm" :class="focusedDate === day.date ? 'tw:bg-foreground' : 'tw:bg-muted-foreground'" :style="{ height: `${barHeight(day.payroll_subject_count)}%` }" />
              </span>
              <span class="tw:text-tpl-secondary">{{ formatDate(day.date) }}</span>
              <span class="tw:sr-only">核薪科目數（原始）</span>
            </Button>
          </li>
        </ul>
        <div v-else :class="emptyReportState">
          <p class="tw:font-semibold">這段期間沒有已認列的科目數</p>
          <p class="tw:text-tpl-caption tw:text-tpl-secondary">可調整日期或分校範圍。</p>
        </div>
      </SectionCard>

      <SectionCard title="日明細" class="tw:mb-4" data-guide="subject-units-table">
        <template #actions>
          <span class="tw:text-tpl-caption tw:text-tpl-secondary" role="status">{{ filteredEntries.length }} 筆明細</span>
        </template>
        <div class="tw:grid tw:min-w-0 tw:items-end tw:gap-3 tw:px-4 tw:pb-4 tw:sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)] tw:lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_auto]">
          <label class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
            搜尋老師、分校或科目
            <input v-model.trim="searchQuery" type="search" :class="rangeField" />
          </label>
          <label class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
            顯示
            <select ref="detailCategory" v-model="categoryFilter" :class="rangeField">
              <option value="all">全部明細</option>
              <option value="regular">只看正課</option>
              <option value="tutoring_trial">只看輔導／試聽</option>
            </select>
          </label>
          <Button v-if="focusedDate" type="button" variant="outline" :class="control.row" class="tw:whitespace-normal" @click="clearFocusedDate">
            清除 {{ formatDate(focusedDate) }} 日期篩選
          </Button>
        </div>

        <div v-if="filteredEntries.length === 0" :class="emptyReportState">
          <p class="tw:font-semibold">找不到符合條件的明細</p>
          <p class="tw:text-tpl-caption tw:text-tpl-secondary">請調整搜尋或篩選條件。</p>
        </div>
        <template v-else>
          <div class="tw:hidden tw:overflow-auto tw:xl:block">
            <table :class="dataTable.table" class="tw:w-full">
              <caption class="tw:sr-only">科目數日明細</caption>
              <thead>
                <tr>
                  <th scope="col" :class="dataTable.head">日期</th>
                  <th scope="col" :class="dataTable.head">老師</th>
                  <th scope="col" :class="dataTable.head">分校</th>
                  <th scope="col" :class="dataTable.head">科目</th>
                  <th scope="col" :class="dataTable.numHead">正課（原始）</th>
                  <th scope="col" :class="dataTable.numHead">輔導／試聽（原始）</th>
                  <th scope="col" :class="dataTable.numHead">核薪（原始）</th>
                  <th scope="col" :class="dataTable.numHead">堂數</th>
                </tr>
              </thead>
              <tbody v-for="group in groupedEntries" :key="group.date">
                <tr>
                  <th colspan="4" scope="rowgroup" :class="dataTable.total" class="tw:text-left">
                    {{ formatDate(group.date) }}
                    <span class="tw:ml-2 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">{{ group.entries.length }} 個科目明細</span>
                  </th>
                  <td :class="dataTable.total" class="tw:text-right tw:tabular-nums">{{ formatCount(group.summary.regular_subject_count) }}</td>
                  <td :class="dataTable.total" class="tw:text-right tw:tabular-nums">{{ formatCount(group.summary.tutoring_trial_subject_count) }}</td>
                  <td :class="dataTable.total" class="tw:text-right tw:tabular-nums">{{ formatCount(group.summary.payroll_subject_count) }}</td>
                  <td :class="dataTable.total" class="tw:text-right tw:tabular-nums">{{ group.summary.session_count }}</td>
                </tr>
                <tr v-for="entry in group.entries" :key="entryKey(entry)" class="tw:hover:bg-muted/50">
                  <td :class="dataTable.cell" class="tw:tabular-nums">{{ formatDate(entry.date) }}</td>
                  <td :class="dataTable.cell" class="tw:font-semibold tw:[overflow-wrap:anywhere]">{{ entry.teacher_name }}</td>
                  <td :class="dataTable.cell" class="tw:[overflow-wrap:anywhere]">{{ entry.campus_name }}</td>
                  <td :class="dataTable.cell" class="tw:[overflow-wrap:anywhere]">{{ entry.subject_name }}</td>
                  <td :class="dataTable.num">{{ formatCount(entry.regular_subject_count) }}</td>
                  <td :class="dataTable.num">{{ formatCount(entry.tutoring_trial_subject_count) }}</td>
                  <td :class="dataTable.num"><strong>{{ formatCount(entry.payroll_subject_count) }}</strong></td>
                  <td :class="dataTable.cell" class="tw:text-right tw:tabular-nums">
                    <details v-if="entry.lessons?.length" class="tw:text-left tw:text-tpl-caption">
                      <summary class="tw:min-h-11 tw:cursor-pointer tw:rounded-md tw:py-3 tw:font-semibold tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50">{{ entry.session_count }}（看是哪幾堂）</summary>
                      <ul class="tw:m-0 tw:list-disc tw:space-y-1 tw:pl-5 tw:pb-2 tw:[overflow-wrap:anywhere]">
                        <li v-for="(lesson, i) in entry.lessons" :key="i">{{ lessonLine(lesson) }}</li>
                      </ul>
                    </details>
                    <template v-else>{{ entry.session_count }}</template>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <div class="tw:grid tw:gap-4 tw:px-4 tw:pb-4 tw:xl:hidden">
            <section v-for="group in groupedEntries" :key="group.date" class="tw:min-w-0" :aria-label="`${formatDate(group.date)} 日明細`">
              <h4 class="tw:m-0 tw:flex tw:flex-wrap tw:items-baseline tw:gap-x-3 tw:pb-2 tw:text-tpl-list tw:font-bold tw:tabular-nums">
                {{ formatDate(group.date) }}
                <span class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">{{ group.entries.length }} 個科目明細</span>
              </h4>
              <dl aria-label="當日小計" class="tw:mb-2 tw:hidden tw:grid-cols-4 tw:gap-2 tw:rounded-md tw:bg-muted tw:px-3 tw:py-2 tw:text-tpl-body tw:tabular-nums tw:min-[769px]:grid">
                <div><dt :class="detailLabel">正課（原始）</dt><dd>{{ formatCount(group.summary.regular_subject_count) }}</dd></div>
                <div><dt :class="detailLabel">輔導／試聽（原始）</dt><dd>{{ formatCount(group.summary.tutoring_trial_subject_count) }}</dd></div>
                <div><dt :class="detailLabel">核薪（原始）</dt><dd class="tw:font-bold">{{ formatCount(group.summary.payroll_subject_count) }}</dd></div>
                <div><dt :class="detailLabel">堂數</dt><dd>{{ group.summary.session_count }}</dd></div>
              </dl>
              <ul role="list" class="tw:m-0 tw:grid tw:list-none tw:gap-2 tw:p-0">
                <li v-for="entry in group.entries" :key="entryKey(entry)" class="tw:min-w-0 tw:rounded-md tw:border tw:border-border tw:px-3 tw:py-3 tw:[overflow-wrap:anywhere]">
                  <h5 class="tw:m-0 tw:text-tpl-body tw:font-semibold">{{ entry.subject_name }}</h5>
                  <p class="tw:mt-1 tw:mb-3 tw:text-tpl-caption tw:text-tpl-secondary">{{ entry.teacher_name }} · {{ entry.campus_name }}</p>
                  <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:gap-2 tw:text-tpl-body tw:tabular-nums">
                    <div><dt :class="detailLabel">正課（原始）</dt><dd>{{ formatCount(entry.regular_subject_count) }}</dd></div>
                    <div><dt :class="detailLabel">輔導／試聽（原始）</dt><dd>{{ formatCount(entry.tutoring_trial_subject_count) }}</dd></div>
                    <div><dt :class="detailLabel">核薪（原始）</dt><dd class="tw:font-bold">{{ formatCount(entry.payroll_subject_count) }}</dd></div>
                    <div><dt :class="detailLabel">堂數</dt><dd>{{ entry.session_count }}</dd></div>
                  </dl>
                  <details v-if="entry.lessons?.length" class="tw:mt-2 tw:border-t tw:border-border tw:text-tpl-body">
                    <summary class="tw:min-h-11 tw:cursor-pointer tw:rounded-md tw:py-3 tw:font-semibold tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50">看是哪幾堂</summary>
                    <ul class="tw:m-0 tw:list-disc tw:space-y-1 tw:pl-5 tw:pb-2">
                      <li v-for="(lesson, i) in entry.lessons" :key="i">{{ lessonLine(lesson) }}</li>
                    </ul>
                  </details>
                </li>
              </ul>
            </section>
          </div>
        </template>
      </SectionCard>

      <SectionCard class="tw:mb-4" data-guide="subject-units-formula">
        <CollapsibleGroup
          :expanded="showCalcGuide"
          toggle-id="subject-units-calc-guide-title"
          controls="subject-units-calc-guide-body"
          @toggle="showCalcGuide = !showCalcGuide"
        >
          <template #title>查看計算方式</template>
          <div
            v-show="showCalcGuide"
            id="subject-units-calc-guide-body"
            :class="explanationPanel"
            role="region"
            aria-labelledby="subject-units-calc-guide-title"
          >
            <p>本頁正課、輔導／試聽與核薪欄位都顯示加權後的原始科目數，方便按日、分校與科目追查；不在明細或區間統計逐筆除以 8。</p>
            <dl class="tw:m-0 tw:divide-y tw:divide-border">
              <div class="tw:py-2"><dt class="tw:font-semibold">正課</dt><dd>一對一 × 1.5 ＋ 一對二 × 0.75 ＋ 一對三 × 0.5</dd></div>
              <div class="tw:py-2"><dt class="tw:font-semibold">輔導／試聽</dt><dd>已認列到班時數 × 0.5</dd></div>
              <div class="tw:pt-2"><dt class="tw:font-semibold">月底核薪總科目數</dt><dd>整月符合既有核薪規則的原始科目數合計 ÷ 8</dd></div>
            </dl>
          </div>
        </CollapsibleGroup>
      </SectionCard>

      <SectionCard class="tw:mb-4" data-guide="subject-units-scope">
        <CollapsibleGroup
          :expanded="showLevelBreakdown"
          toggle-id="subject-units-level-breakdown-title"
          controls="subject-units-level-breakdown-body"
          @toggle="showLevelBreakdown = !showLevelBreakdown"
        >
          <template #title>分組與資料範圍</template>
          <div
            v-show="showLevelBreakdown"
            id="subject-units-level-breakdown-body"
            :class="explanationPanel"
            role="region"
            aria-labelledby="subject-units-level-breakdown-title"
          >
            <p>主任會看到自己分校權限內的老師；老師只會看到自己的資料。分校取學生目前所屬分校，避免同一堂跨校重複歸類。</p>
            <p>資料來源為已核准且未排除的評量，以及既有出勤認列規則；堂次只在同一個老師、日期、分校、科目列計一次。</p>
          </div>
        </CollapsibleGroup>
      </SectionCard>
    </template>
  </div>
</template>

<script setup>
import { trackedFetch as fetch } from '../lib/loadingBar';
import { computed, onMounted, ref, watch } from 'vue';
import { branches, loadBranches } from '../lib/useBranches';
import { Alert } from '../components/ui/alert';
import { Button } from '../components/ui/button';
import { CollapsibleGroup, PageHeader, SectionCard, StatItem, StatStrip, control, dataTable } from '../components/ui/page';
import { Skeleton } from '../components/ui/skeleton';

const props = defineProps({
  branchId: [String, Number],
  userRole: { type: String, default: '' },
});

const rangeField = 'tw:block tw:min-h-11 tw:min-w-0 tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-2.5 tw:text-tpl-body tw:font-normal tw:text-foreground tw:focus-visible:border-ring tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50';
const emptyReportState = 'tw:space-y-1 tw:border-t tw:border-border tw:px-4 tw:py-5 tw:text-tpl-body';
const detailLabel = 'tw:text-tpl-caption tw:text-tpl-secondary';
const explanationPanel = 'tw:space-y-2 tw:border-t tw:border-border tw:px-4 tw:py-3 tw:text-tpl-body tw:[overflow-wrap:anywhere]';

const loading = ref(true);
const errorMessage = ref('');
const entries = ref([]);
const days = ref([]);
const teacherContributions = ref([]);
const totals = ref({ regular_subject_count: 0, tutoring_trial_subject_count: 0, payroll_subject_count: 0, final_payroll_subject_count: 0, regular_hours: 0, tutoring_trial_hours: 0, session_count: 0 });
const currentDate = ref(new Date());
const startDate = ref(monthStart(currentDate.value));
const endDate = ref(monthEnd(currentDate.value));
const selectedBranchId = ref(props.branchId ? String(props.branchId) : 'all');
const searchQuery = ref('');
const detailCategory = ref(null);
const reportScope = ref(null);
const categoryFilter = ref('all');
const focusedDate = ref('');
const showCalcGuide = ref(false);
const showLevelBreakdown = ref(false);
const responseRole = ref('');
let requestSerial = 0;

const sessionCampusIds = computed(() => {
  try {
    const session = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
    return (Array.isArray(session?.user?.campuses) ? session.user.campuses : []).map((id) => Number(id)).filter((id) => Number.isFinite(id));
  } catch { return []; }
});

const branchOptions = computed(() => (branches.value || []).filter((branch) => {
  const id = Number(branch?.id);
  return Number.isFinite(id) && (props.userRole !== 'teacher' || sessionCampusIds.value.includes(id));
}).map((branch) => ({ id: Number(branch.id), name: branch.name || `分校 #${branch.id}` })));

const selectedBranchName = computed(() => selectedBranchId.value === 'all'
  ? '全部可見分校'
  : branchOptions.value.find((branch) => String(branch.id) === String(selectedBranchId.value))?.name || '所選分校');
const effectiveRole = computed(() => responseRole.value || props.userRole);
const showCampusProportion = computed(() => effectiveRole.value !== 'teacher');
const showContributionSorting = computed(() => effectiveRole.value !== 'teacher');
const contributionColumns = computed(() => [
  { key: 'teacher', label: '老師' },
  { key: 'raw', label: '原始科目數' },
  { key: 'payroll', label: '核薪科目數（÷ 8）', sortLabel: '核薪科目數' },
  ...(showCampusProportion.value ? [{ key: 'proportion', label: '占目前範圍' }] : []),
]);
const contributionSortKey = ref('');
const contributionSortDirection = ref('asc');
const scopeLabel = computed(() => effectiveRole.value === 'teacher' ? `只顯示我的資料 · ${selectedBranchName.value}` : `主任權限範圍 · ${selectedBranchName.value}`);
const periodLabel = computed(() => `${formatDate(startDate.value)} 至 ${formatDate(endDate.value)}`);

const contributionSortValue = (teacher, key) => {
  if (key === 'teacher') return String(teacher?.teacher_name || '');
  if (key === 'raw') return Number(teacher?.raw_subject_count || 0);
  if (key === 'payroll') return Number(teacher?.payroll_subject_count || 0);
  return Number(teacher?.campus_proportion_pct || 0);
};
const sortedTeacherContributions = computed(() => {
  const rows = [...teacherContributions.value];
  if (!showContributionSorting.value || !contributionSortKey.value) return rows;
  const direction = contributionSortDirection.value === 'desc' ? -1 : 1;
  const key = contributionSortKey.value;
  return rows.sort((left, right) => {
    const leftValue = contributionSortValue(left, key);
    const rightValue = contributionSortValue(right, key);
    const comparison = typeof leftValue === 'string'
      ? leftValue.localeCompare(rightValue, 'zh-Hant')
      : leftValue - rightValue;
    return (comparison || String(left?.teacher_name || '').localeCompare(String(right?.teacher_name || ''), 'zh-Hant')) * direction;
  });
});
function toggleContributionSort(key) {
  if (!showContributionSorting.value) return;
  if (contributionSortKey.value === key) {
    contributionSortDirection.value = contributionSortDirection.value === 'asc' ? 'desc' : 'asc';
  } else {
    contributionSortKey.value = key;
    contributionSortDirection.value = 'asc';
  }
}
function contributionAriaSort() {
  return contributionSortDirection.value === 'desc' ? 'descending' : 'ascending';
}
function contributionSortIndicator(key) {
  if (contributionSortKey.value !== key) return '↕';
  return contributionSortDirection.value === 'desc' ? '↓' : '↑';
}

const filteredEntries = computed(() => {
  const query = searchQuery.value.toLowerCase();
  return entries.value.filter((entry) => !focusedDate.value || entry.date === focusedDate.value)
    .filter((entry) => categoryFilter.value === 'all'
      || (categoryFilter.value === 'regular' && Number(entry.regular_subject_count) > 0)
      || (categoryFilter.value === 'tutoring_trial' && Number(entry.tutoring_trial_subject_count) > 0))
    .filter((entry) => !query || [entry.teacher_name, entry.campus_name, entry.subject_name].some((value) => String(value || '').toLowerCase().includes(query)))
    .sort((a, b) => a.date.localeCompare(b.date) || String(a.teacher_name).localeCompare(String(b.teacher_name), 'zh-Hant') || String(a.campus_name).localeCompare(String(b.campus_name), 'zh-Hant') || String(a.subject_name).localeCompare(String(b.subject_name), 'zh-Hant'));
});
const dayMap = computed(() => new Map(days.value.map((day) => [day.date, day])));
const groupedEntries = computed(() => {
  const groups = new Map();
  filteredEntries.value.forEach((entry) => {
    if (!groups.has(entry.date)) groups.set(entry.date, { date: entry.date, entries: [], summary: dayMap.value.get(entry.date) || emptyDay(entry.date) });
    groups.get(entry.date).entries.push(entry);
  });
  return Array.from(groups.values());
});
const maxDailyValue = computed(() => Math.max(0.01, ...days.value.map((day) => Number(day.payroll_subject_count) || 0)));

function monthStart(date) { return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-01`; }
function monthEnd(date) { return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(new Date(date.getFullYear(), date.getMonth() + 1, 0).getDate()).padStart(2, '0')}`; }
function emptyDay(date) { return { date, regular_subject_count: 0, tutoring_trial_subject_count: 0, payroll_subject_count: 0, session_count: 0 }; }
function formatCount(value) { const number = Number(value ?? 0); return (Number.isFinite(number) ? number : 0).toFixed(2); }
function formatPercent(value) { return `${formatCount(value)}%`; }
function formatHours(value) { const number = Number(value ?? 0); return (Number.isFinite(number) ? number : 0).toFixed(1); }
const LESSON_TYPE = { one_on_one: '一對一', one_on_two: '一對二', one_on_three: '一對三', tutoring: '輔導', trial: '試聽' };
function lessonLine(l) { return `${l.start_time} ${l.student_name || '（未命名學生）'}・${LESSON_TYPE[l.class_type] || l.class_type}・${formatHours(l.hours)} 小時 → ${formatCount(l.weighted)}`; }
function formatDate(value) { if (!value) return '—'; const [, month, day] = String(value).slice(0, 10).split('-'); return `${month}/${day}`; }
function entryKey(entry) { return `${entry.teacher_id}-${entry.date}-${entry.campus_id}-${entry.subject_id}`; }
function barHeight(value) { return Math.max(8, Math.round((Number(value || 0) / maxDailyValue.value) * 100)); }
function toggleFocusedDate(date) { focusedDate.value = focusedDate.value === date ? '' : date; }
function clearFocusedDate() {
  focusedDate.value = '';
  detailCategory.value?.focus();
}
function retryReport() {
  reportScope.value?.focus();
  loadData();
}

function setReportMonth(date) {
  currentDate.value = date;
  startDate.value = monthStart(date);
  endDate.value = monthEnd(date);
  focusedDate.value = '';
  loadData();
}

function shiftMonth(delta) {
  let date = new Date(`${startDate.value || endDate.value}T00:00:00`);
  if (Number.isNaN(date.getTime())) date = new Date(currentDate.value);
  date.setDate(1);
  date.setMonth(date.getMonth() + delta);
  setReportMonth(date);
}

function setCurrentMonth() { setReportMonth(new Date()); }

async function loadData() {
  const serial = ++requestSerial;
  if (!startDate.value || !endDate.value || startDate.value > endDate.value) {
    loading.value = false;
    errorMessage.value = '日期範圍無效，請確認起日與迄日。';
    return;
  }
  loading.value = true; errorMessage.value = '';
  try {
    const session = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
    const token = session?.access_token || '';
    const baseUrl = import.meta.env.VITE_API_BASE || '/api';
    const params = new URLSearchParams({ start: startDate.value, end: endDate.value });
    if (selectedBranchId.value !== 'all') params.set('branch_id', selectedBranchId.value);
    const response = await fetch(`${baseUrl}/v1/finance/subject-units/timeline?${params}`, { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
    if (!response.ok) throw new Error(response.status === 403 ? '您沒有查看此分校資料的權限。' : '請稍後再試。');
    const payload = await response.json();
    if (serial !== requestSerial) return;
    responseRole.value = payload?.scope?.role || props.userRole;
    entries.value = Array.isArray(payload.entries) ? payload.entries : [];
    days.value = Array.isArray(payload.days) ? payload.days : [];
    teacherContributions.value = Array.isArray(payload.teacher_contributions) ? payload.teacher_contributions : [];
    totals.value = { ...totals.value, ...(payload.totals || {}) };
  } catch (error) {
    if (serial !== requestSerial) return;
    entries.value = []; days.value = []; teacherContributions.value = []; errorMessage.value = error?.message || '網路連線逾時，請確認網路後重試。';
  } finally { if (serial === requestSerial) loading.value = false; }
}

watch(() => props.branchId, (value) => { selectedBranchId.value = value ? String(value) : 'all'; loadData(); });
onMounted(async () => { await loadBranches(); loadData(); });
</script>
