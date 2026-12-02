<template>
  <div ref="pageEl" :class="['tc-page', pageShell]">
    <PageHeader title="帳務中心" :context="`處理未繳、${REPORT_STATUS_LABELS.pending}與確認入帳。`" data-guide="tuition-header">
      <template #actions>
        <Button variant="outline" :class="[control.page, 'tw:max-md:flex-1']" :disabled="loading" @click="startGuide"><CircleHelp class="tw:size-4" :stroke-width="2" aria-hidden="true" />操作導覽</Button>
        <Button variant="outline" size="icon" :class="control.pageIcon" aria-label="重新整理" :aria-busy="activeTabLoading ? 'true' : undefined" :disabled="activeTabLoading" @click="refreshActiveTab()"><RefreshCw :class="['tw:size-5', { 'tw:animate-spin': activeTabLoading }]" :stroke-width="2" aria-hidden="true" /></Button>
      </template>
    </PageHeader>

    <div :class="pageTabs.list" role="tablist" aria-label="帳務中心分頁" data-guide="tuition-tabs">
      <button
        v-for="tab in visibleAccountingTabs"
        :key="tab.key"
        type="button"
        :class="pageTabs.tab(activeTopTab === tab.key)"
        role="tab"
        :id="`tuition-accounting-tab-${tab.key}`"
        :aria-controls="`tuition-accounting-panel-${tab.key}`"
        :aria-selected="activeTopTab === tab.key"
        @click="activeAccountingTab = tab.key"
      >{{ tab.label }}</button>
    </div>

    <!-- 帳單、月對帳表與已結清 sit straight on the page; remaining legacy tabs keep their panel until retired. -->
    <div :class="['students', 'roster', 'settled'].includes(activeTopTab) ? 'tw:contents' : 'tc-page__body'">
    <div v-if="tuitionFocusMessage" class="tc-focus-context tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:rounded-2xl tw:border tw:border-border tw:bg-[var(--ds-primary-wash)] tw:px-4 tw:py-2 tw:text-tpl-caption tw:text-foreground" role="status">
      <Crosshair class="tw:size-4 tw:shrink-0 tw:text-foreground" :stroke-width="2" aria-hidden="true" />
      <span class="tw:min-w-0 tw:flex-1">{{ tuitionFocusMessage }}</span>
      <Button variant="ghost" :class="[control.row, 'tw:ml-auto tw:text-foreground']" @click="clearTuitionFocus">清除定位</Button>
    </div>

    <!-- in-app #480: 已結清 is a tuition list; on 收款紀錄 / 代收代付 it read like a status of that page. -->
    <nav v-if="!['students', 'roster', 'payments', 'fees'].includes(activeAccountingTab)" class="tc-reminders tw:m-0 tw:flex tw:flex-wrap tw:gap-2" aria-label="其他清單" data-testid="tc-reminders">
      <FilterChip v-if="!['students', 'monthly', 'payments', 'fees'].includes(activeAccountingTab)" :toggle="false" @click="activeAccountingTab = 'students'"><ArrowLeft class="tw:mr-1 tw:size-4" :stroke-width="2" aria-hidden="true" />回帳單清單</FilterChip>
      <FilterChip
        v-for="v in REMINDER_VIEWS"
        :key="v.key"
        :active="activeAccountingTab === v.key"
        :data-testid="`tc-reminder-${v.key}`"
        @click="activeAccountingTab = v.key"
      >{{ v.label }}</FilterChip>
    </nav>

    <section v-if="activeAccountingTab === 'roster'" id="tuition-accounting-panel-roster" role="tabpanel" aria-labelledby="tuition-accounting-tab-roster" tabindex="0">
      <MonthlyRosterPanel ref="roster" :branch-id="branchId" @open="openLedgerForStudent" />
    </section>

    <section v-if="activeTopTab === 'students'" id="tuition-accounting-panel-students" role="tabpanel" aria-labelledby="tuition-accounting-tab-students" tabindex="0">
    <Tabs :model-value="activeAccountingTab" activation-mode="manual" class="tw:gap-3" @update:model-value="activeAccountingTab = $event">
      <TabsList aria-label="帳單與收款檢視" class="tw:h-auto tw:w-full tw:sm:w-fit">
        <TabsTrigger value="students" class="tw:min-h-11 tw:px-4">帳單</TabsTrigger>
        <TabsTrigger value="payments" class="tw:min-h-11 tw:px-4">收款紀錄</TabsTrigger>
      </TabsList>
      <!-- Keep the bill search and its filters when switching to receipts and back. -->
      <TabsContent
        v-show="activeAccountingTab === 'students'"
        value="students"
        force-mount
      >
      <!-- 智慧登帳引導: the same 要處理 rows, one at a time (the list stays mounted underneath). -->
      <BillingGuide
        v-if="billingGuideOpen"
        :bills="guideBills"
        :branch-id="branchId"
        :can-docs="canWaive"
        :row-actions="ledgerRowActions"
        :reload="reloadForGuide"
        @close="billingGuideOpen = false"
        @ledger="openBillLedger"
        @reject="(b) => openQuick(b, true)"
        @renew="(b) => onBillAction(b, 'renew')"
        @settle="(b) => onLedgerRowAction({ kind: 'settle', courseId: b.class_id })"
        @waive="(b) => onLedgerRowAction({ kind: 'waive', courseId: b.class_id })"
      />
      <!-- The list has several root nodes, so the wrapper hides it. -->
      <div v-show="!billingGuideOpen">
      <BillList
        ref="billList"
        :alert-rows="rows"
        :students="campusStudents"
        :loading="loading"
        :error="error"
        :preset-filter="listFilter"
        :batch-modes="billBatchModes"
        :row-actions="ledgerRowActions"
        :can-docs="canWaive"
        :export-disabled="csvExporting"
        @batch="onBillBatch"
        @export="exportBills"
        @student="(b) => openBillLedger(b, null)"
        @documents="openBillDocuments"
        @quick="onBillQuick"
        @action="onBillAction"
        @menu="onBillMenu"
        @retry="loadAlerts"
      >
        <template v-if="guideTodoCount > 0" #actions>
          <Button :class="control.row" data-testid="billing-guide-start" @click="billingGuideOpen = true">開始登帳引導（{{ guideTodoCount }} 筆要處理）</Button>
        </template>
      </BillList>
      </div>
    <!-- 已結清課程 keeps its own list (the bill list has no stopped, fully paid contracts); entry is this quiet link. -->
    <nav v-if="activeAccountingTab === 'students'" class="tc-reminders tc-reminders--below tw:m-0 tw:flex tw:flex-wrap tw:gap-2" aria-label="其他清單" data-testid="tc-reminders">
      <FilterChip v-for="v in REMINDER_VIEWS" :key="v.key" :toggle="false" :data-testid="`tc-reminder-${v.key}`" @click="activeAccountingTab = v.key">{{ v.label }}</FilterChip>
    </nav>
    </TabsContent>

    <TabsContent
      v-show="activeAccountingTab === 'payments'"
      force-mount
      as="section"
      value="payments"
      class="acct-panel"
    >
      <div v-if="activeAccountingTab === 'payments'" class="tw:flex tw:flex-col tw:gap-4">
      <Alert v-if="accountingError" tone="danger" title="收據紀錄載入失敗" class="tw:text-tpl-body">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
          <span class="tw:min-w-0 tw:flex-1 tw:text-tpl-body">{{ accountingError }}</span>
          <Button variant="outline" :class="control.row" :disabled="accountingLoading" @click="loadAccountingPayments">重新載入</Button>
        </div>
      </Alert>

      <SectionCard v-else-if="accountingLoading && !accountingRows.length" role="status" aria-label="載入收款紀錄中" data-testid="at-skeleton">
        <div class="tw:flex tw:flex-col tw:gap-3 tw:p-5">
          <Skeleton v-for="n in 6" :key="n" class="tw:h-14 tw:w-full" />
        </div>
      </SectionCard>

      <template v-else>
        <StatStrip>
          <StatItem label="現金" :value="formatCurrency(accountingSummary.cash_total || 0)" />
          <StatItem label="匯款" :value="formatCurrency(accountingSummary.transfer_total || 0)" />
          <StatItem label="合計" :value="formatCurrency(accountingSummary.grand_total || 0)" tone="success" class="tw:max-md:col-span-2" data-testid="acct-grand-total" />
        </StatStrip>

        <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty" data-testid="acct-count-line">
          已確認 {{ accountingSummary.total_count || 0 }} 筆收款・涵蓋 {{ accountingSummary.unique_paid_course_count || 0 }} 門課・預收 {{ accountingSummary.prepaid_count || 0 }} 筆<template v-if="(accountingSummary.duplicate_payment_course_count || 0) > 0">・<strong class="tw:font-semibold tw:text-[var(--ds-danger-text)]">同課程多筆收款 {{ accountingSummary.duplicate_payment_course_count }} 門</strong>（請逐筆撤銷錯的那筆，不要刪除原紀錄）</template>。作廢紀錄不計入合計，可開啟繳費明細追蹤。
        </p>

        <!-- 日期、進階篩選與匯出工具列（與帳單頁一致，直接置於清單卡上方） -->
        <div class="tw:flex tw:flex-col tw:gap-3">
          <div class="tw:flex tw:flex-wrap tw:items-end tw:gap-2.5">
            <label class="tw:flex tw:min-w-0 tw:flex-1 tw:flex-col tw:gap-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary tw:sm:flex-none">
              起日
              <input v-model="accountingFilters.start" type="date" class="tw:h-11 tw:w-full tw:rounded-full tw:border tw:border-border tw:bg-card tw:px-3.5 tw:text-tpl-caption tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:sm:w-40" />
            </label>
            <label class="tw:flex tw:min-w-0 tw:flex-1 tw:flex-col tw:gap-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary tw:sm:flex-none">
              迄日
              <input v-model="accountingFilters.end" type="date" class="tw:h-11 tw:w-full tw:rounded-full tw:border tw:border-border tw:bg-card tw:px-3.5 tw:text-tpl-caption tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:sm:w-40" />
            </label>
            <div class="acct-filter-actions tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:sm:ml-auto tw:max-sm:w-full">
              <Button variant="outline" :class="[control.row, 'tw:text-foreground tw:max-sm:flex-1']" :disabled="accountingLoading" data-testid="acct-query-btn" @click="loadAccountingPayments()">
                <RefreshCw :class="['tw:size-4', { 'tw:animate-spin': accountingLoading }]" :stroke-width="2" aria-hidden="true" />
                查詢
              </Button>
              <Button variant="outline" :class="[control.row, 'tw:text-foreground tw:max-sm:flex-1']" :disabled="!accountingRows.length || accountingExporting" @click="exportAccountingCSV">
                <Download class="tw:size-4" :stroke-width="2" aria-hidden="true" />
                匯出 CSV
              </Button>
              <Button variant="outline" :class="[control.row, 'tc-btn--receipt tw:text-foreground tw:max-sm:flex-1']" :disabled="!accountingRows.length || accountingExporting" data-testid="acct-export-pdf" @click="exportAccountingPDF">
                <FileText class="tw:size-4" :stroke-width="2" aria-hidden="true" />
                匯出 PDF
              </Button>
            </div>
          </div>

          <details class="tw:group" data-testid="acct-more-filters">
            <summary class="tw:inline-flex tw:min-h-11 tw:cursor-pointer tw:list-none tw:items-center tw:gap-2 tw:rounded-full tw:border tw:border-border tw:bg-card tw:px-4 tw:text-tpl-caption tw:font-semibold tw:text-foreground tw:transition-colors tw:hover:bg-muted tw:focus-visible:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50">
              <SlidersHorizontal class="tw:size-4 tw:text-tpl-secondary" :stroke-width="2" aria-hidden="true" />
              <span>篩選</span>
              <span v-if="moreFiltersActive" class="tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:bg-primary tw:px-1.5 tw:text-xs tw:font-bold tw:text-primary-foreground">{{ moreFiltersActive }}</span>
            </summary>
            <div class="tw:mt-2.5 tw:grid tw:grid-cols-1 tw:gap-3 tw:rounded-2xl tw:border tw:border-border tw:bg-card tw:p-4 tw:sm:grid-cols-2 tw:lg:grid-cols-4">
              <label class="tw:flex tw:flex-col tw:gap-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">
                學生
                <input v-model="accountingFilters.student" type="text" placeholder="搜尋學生姓名" class="tw:h-11 tw:rounded-xl tw:border tw:border-border tw:bg-background tw:px-3 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50" />
              </label>
              <label class="tw:flex tw:flex-col tw:gap-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">
                科目
                <input v-model="accountingFilters.subject" type="text" placeholder="全部科目" class="tw:h-11 tw:rounded-xl tw:border tw:border-border tw:bg-background tw:px-3 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50" />
              </label>
              <label class="tw:flex tw:flex-col tw:gap-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">
                收據狀態
                <select v-model="accountingFilters.status" aria-label="收據狀態" class="tw:h-11 tw:rounded-xl tw:border tw:border-border tw:bg-background tw:px-3 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50">
                  <option value="confirmed">有效收據</option>
                  <option value="voided">已作廢紀錄</option>
                  <option value="all">全部（含作廢）</option>
                </select>
              </label>
              <label class="tw:flex tw:flex-col tw:gap-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">
                付款方式
                <select v-model="accountingFilters.payment_method" class="tw:h-11 tw:rounded-xl tw:border tw:border-border tw:bg-background tw:px-3 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50">
                  <option value="">全部</option>
                  <option value="cash">現金</option>
                  <option value="transfer">匯款</option>
                </select>
              </label>
            </div>
          </details>
        </div>

        <SectionCard v-if="!accountingRows.length" data-testid="acct-payments-empty">
          <div class="tw:flex tw:flex-col tw:items-center tw:gap-2 tw:px-5 tw:py-12 tw:text-center" role="status">
            <ReceiptText class="tw:size-8 tw:text-tpl-secondary" :stroke-width="1.75" aria-hidden="true" />
            <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-foreground tw:text-pretty">
              {{ accountingFilters.status === 'confirmed' ? '此區間尚無已核帳收款' : '此區間尚無符合狀態的收據紀錄' }}
            </p>
            <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty">調整日期或篩選條件，或回到待處理查看尚未完成的收款。</p>
            <Button variant="outline" :class="[control.row, 'tw:mt-2 tw:text-foreground']" @click="activeAccountingTab = 'students'">回學生清單</Button>
          </div>
        </SectionCard>

        <SectionCard v-else>
          <SelectionBar v-if="receiptSelection.count > 0" :announce="`已選取 ${receiptSelection.count} 筆`">
            <span>已選取 {{ receiptSelection.count }} 筆</span>
            <template #actions>
              <Button variant="ghost" :class="control.row" @click="receiptSelection.clear()">取消選取</Button>
              <Button :class="control.row" @click="exportSelectedAccountingCSV">
                <Download class="tw:size-4" :stroke-width="2" aria-hidden="true" />
                匯出已選取
              </Button>
            </template>
          </SelectionBar>

          <!-- 手機／平板排序與全選列 -->
          <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-border tw:px-4 tw:py-2.5 tw:lg:hidden" aria-label="收據行動版清單控制">
            <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-tpl-caption tw:whitespace-nowrap tw:text-tpl-secondary">
              排序
              <select :value="accountingSortKey" aria-label="收據排序" class="tw:h-11 tw:cursor-pointer tw:rounded-full tw:border-0 tw:bg-transparent tw:pr-2 tw:pl-1 tw:text-tpl-caption tw:font-semibold tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50" @change="chooseMobileAccountingSort($event.target.value)">
                <option value="payment_date">繳費日期／收據編號</option>
                <option value="student_name">學生</option>
                <option value="total_amount">合計</option>
              </select>
            </label>
            <label class="tw:inline-flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-2 tw:text-tpl-caption tw:font-semibold tw:text-foreground">
              <Checkbox
                :model-value="receiptSelection.all ? true : receiptSelection.mixed ? 'indeterminate' : false"
                :disabled="receiptSelection.empty"
                class="tw:relative tw:size-5 tw:after:absolute tw:after:-inset-3.5 tw:after:content-['']"
                aria-label="行動版全選收據"
                @update:model-value="(v) => receiptSelection.toggleAll(v === true)"
              />
              全選
            </label>
          </div>

          <Table :class="[dataTable.table, dataTable.stackTable, 'acct-table acct-table--payments']">
            <TableCaption class="tw:sr-only">收款紀錄清單</TableCaption>
            <TableHeader :class="dataTable.stackHead">
              <TableRow class="tw:hover:bg-transparent">
                <TableHead scope="col" :class="[dataTable.head, 'tw:w-12 tw:pr-0 tw:pl-4 tw:md:pl-5']">
                  <Checkbox
                    :model-value="receiptSelection.all ? true : receiptSelection.mixed ? 'indeterminate' : false"
                    :disabled="receiptSelection.empty"
                    class="tw:relative tw:size-5 tw:after:absolute tw:after:-inset-3.5 tw:after:content-['']"
                    aria-label="全選收據"
                    @update:model-value="(v) => receiptSelection.toggleAll(v === true)"
                  />
                </TableHead>
                <TableHead scope="col" :class="[dataTable.head, 'tw:cursor-pointer tw:select-none']" role="button" tabindex="0" @click="toggleAccountingSort('payment_date')" @keydown.enter.prevent="toggleAccountingSort('payment_date')" @keydown.space.prevent="toggleAccountingSort('payment_date')">
                  繳費日期／收據編號
                  <span v-if="accountingSortKey === 'payment_date'" class="tw:ml-1 tw:text-xs">{{ accountingSortDir === 'asc' ? '▲' : '▼' }}</span>
                </TableHead>
                <TableHead scope="col" :class="[dataTable.head, 'tw:cursor-pointer tw:select-none']" role="button" tabindex="0" @click="toggleAccountingSort('student_name')" @keydown.enter.prevent="toggleAccountingSort('student_name')" @keydown.space.prevent="toggleAccountingSort('student_name')">
                  學生
                  <span v-if="accountingSortKey === 'student_name'" class="tw:ml-1 tw:text-xs">{{ accountingSortDir === 'asc' ? '▲' : '▼' }}</span>
                </TableHead>
                <TableHead scope="col" :class="dataTable.head">科目／第一堂課</TableHead>
                <TableHead scope="col" :class="dataTable.numHead">現金</TableHead>
                <TableHead scope="col" :class="dataTable.numHead">匯款</TableHead>
                <TableHead scope="col" :class="[dataTable.numHead, 'tw:cursor-pointer tw:select-none']" role="button" tabindex="0" @click="toggleAccountingSort('total_amount')" @keydown.enter.prevent="toggleAccountingSort('total_amount')" @keydown.space.prevent="toggleAccountingSort('total_amount')">
                  合計
                  <span v-if="accountingSortKey === 'total_amount'" class="tw:ml-1 tw:text-xs">{{ accountingSortDir === 'asc' ? '▲' : '▼' }}</span>
                </TableHead>
                <TableHead scope="col" :class="dataTable.head">標籤／核帳人</TableHead>
                <TableHead scope="col" :class="[dataTable.head, 'tw:pr-4 tw:md:pr-5']"><span class="tw:sr-only">操作</span></TableHead>
              </TableRow>
            </TableHeader>
            <TableBody :class="dataTable.stackBody">
              <TableRow
                v-for="row in sortedAccountingRows"
                :key="row.report_id"
                class="acct-row-clickable tw:cursor-pointer"
                :class="[dataTable.stackRow, receiptSelection.has(row.report_id) ? 'acct-row-selected tw:bg-[color-mix(in_srgb,var(--ds-primary-wash)_55%,transparent)] tw:hover:bg-[var(--ds-primary-wash)]' : 'tw:hover:bg-muted/60']"
                @click="row.status === 'voided' ? openLedgerForReport(row) : openReceiptByReport(row.report_id)"
              >
                <TableCell :class="[dataTable.cell, dataTable.stackCell, dataTable.stackBeside, 'tw:w-12 tw:pr-0 tw:pl-4 tw:md:pl-5']" @click.stop>
                  <Checkbox
                    :model-value="receiptSelection.has(row.report_id)"
                    class="tw:relative tw:size-5 tw:after:absolute tw:after:-inset-3.5 tw:after:content-['']"
                    :aria-label="`選取 ${humanizeDocumentRef(row.receipt_no)}`"
                    @update:model-value="receiptSelection.toggle(row.report_id)"
                  />
                </TableCell>
                <TableCell :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide]">
                  <div class="tw:font-semibold tw:tabular-nums tw:text-foreground">{{ row.payment_date || '—' }}</div>
                  <div :class="dataTable.sub">{{ humanizeDocumentRef(row.receipt_no) }}</div>
                  <div v-if="row.account_last5 || row.note" :class="[dataTable.sub, 'tw:line-clamp-2 tw:break-words']" :title="row.note || undefined">
                    <template v-if="row.account_last5">後5碼 {{ row.account_last5 }}</template>
                    <template v-if="row.account_last5 && row.note"> · </template>
                    <template v-if="row.note">備註：{{ row.note }}</template>
                  </div>
                </TableCell>
                <TableCell :class="[dataTable.name, dataTable.stackCell, 'tw:max-lg:col-start-1 tw:max-lg:row-start-1 tw:max-lg:whitespace-normal tw:max-lg:break-words']">{{ row.student_name }}</TableCell>
                <TableCell :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide, 'tw:min-w-0 tw:break-words']">
                  <div>{{ formatAccountingReceiptSubject(row).primary }}</div>
                  <div v-if="formatAccountingReceiptSubject(row).secondary" :class="dataTable.sub">{{ formatAccountingReceiptSubject(row).secondary }}</div>
                  <div v-if="formatAccountingFirstSession(row).date || formatAccountingFirstSession(row).note" :class="dataTable.sub">
                    {{ formatAccountingFirstSession(row).date || formatAccountingFirstSession(row).note }}
                  </div>
                </TableCell>
                <TableCell :class="[dataTable.num, dataTable.stackCell, 'tw:max-lg:text-left']">
                  <span :class="dataTable.stackLabel">現金</span>
                  {{ formatCurrency(row.cash_amount || 0) }}
                </TableCell>
                <TableCell :class="[dataTable.num, dataTable.stackCell, 'tw:max-lg:text-left']">
                  <span :class="dataTable.stackLabel">匯款</span>
                  {{ formatCurrency(row.transfer_amount || 0) }}
                </TableCell>
                <TableCell :class="[dataTable.num, dataTable.stackCell, 'tw:font-semibold tw:max-lg:text-left']">
                  <span :class="dataTable.stackLabel">合計</span>
                  {{ formatCurrency(row.total_amount || 0) }}
                </TableCell>
                <TableCell :class="[dataTable.cell, dataTable.stackCell]">
                  <span :class="dataTable.stackLabel">標籤／核帳人</span>
                  <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                    <StatusBadge v-if="formatAccountingZeroChip(row)" tone="neutral">{{ formatAccountingZeroChip(row) }}</StatusBadge>
                    <StatusBadge v-if="row.status === 'voided'" tone="neutral">已作廢</StatusBadge>
                    <StatusBadge v-if="row.is_prepaid" tone="warning">預收</StatusBadge>
                    <StatusBadge v-if="row.is_backfilled" tone="neutral">補建</StatusBadge>
                    <StatusBadge v-if="row.course_lifecycle === 'history_completed' || row.course_lifecycle === 'history_settled'" tone="neutral">{{ row.course_lifecycle_label }}</StatusBadge>
                    <span v-if="!formatAccountingTagLine(row)" class="tw:text-tpl-caption tw:text-tpl-secondary">—</span>
                  </div>
                  <div :class="dataTable.sub">{{ row.confirmed_by_name || '—' }}</div>
                </TableCell>
                <TableCell :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide, 'tw:pr-4 tw:md:pr-5']" @click.stop>
                  <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 tw:lg:flex-nowrap tw:lg:justify-end">
                    <Button variant="outline" :class="[control.row, 'tw:text-foreground']" :aria-label="`查看繳費明細 ${humanizeDocumentRef(row.receipt_no)}`" @click="openLedgerForReport(row)">
                      <Landmark class="tw:size-4" :stroke-width="2" aria-hidden="true" />
                      繳費明細
                    </Button>
                    <Button v-if="row.status === 'confirmed'" variant="outline" :class="[control.row, 'tw:text-foreground']" :aria-label="`查看 ${humanizeDocumentRef(row.receipt_no)}`" @click="openReceiptByReport(row.report_id)">
                      <ReceiptText class="tw:size-4" :stroke-width="2" aria-hidden="true" />
                      查看收據
                    </Button>
                    <Button
                      v-if="canVoid && row.status === 'confirmed'"
                      variant="ghost"
                      :class="[control.row, 'tw:text-[var(--ds-danger-text)]']"
                      :disabled="voidLoading"
                      :aria-label="`撤銷 ${humanizeDocumentRef(row.receipt_no)}`"
                      @click="openVoidDialog(row)"
                    >
                      <Undo2 class="tw:size-4" :stroke-width="2" aria-hidden="true" />
                      撤銷
                    </Button>
                  </div>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </SectionCard>
      </template>
      </div>
    </TabsContent>
    </Tabs>
    </section>

    <!-- 月結: the bills still to issue this month and the monthly bills to check. -->
    <section v-if="activeAccountingTab === 'monthly'" id="tuition-accounting-panel-monthly" role="tabpanel" aria-labelledby="tuition-accounting-tab-monthly" tabindex="0">
      <MonthlyDraftsPanel v-if="canVoid" ref="monthlyDrafts" :branch-id="branchId" />
      <MonthlyBillingReview ref="monthlyReview" :branch-id="branchId" @ledger="openLedgerForClass" @navigate="emit('navigate', $event)" />
    </section>

    <section v-if="activeAccountingTab === 'fees' && canVoid" id="tuition-accounting-panel-fees" role="tabpanel" aria-labelledby="tuition-accounting-tab-fees" tabindex="0">
      <FeeLedgerPanel ref="feeLedger" :branch-id="branchId" :students="campusStudents" />
    </section>

    <section
      v-if="activeAccountingTab === 'settled'"
      id="tuition-accounting-panel-settled"
      class="tw:flex tw:flex-col tw:gap-4"
      role="tabpanel"
      aria-labelledby="tuition-accounting-tab-settled"
      tabindex="0"
    >
      <div class="tw:flex tw:flex-wrap tw:items-end tw:gap-2.5">
        <label class="tw:flex tw:min-w-0 tw:flex-1 tw:flex-col tw:gap-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary tw:sm:flex-none">
          學生
          <input v-model="accountingFilters.student" type="text" placeholder="搜尋學生姓名" class="tw:h-11 tw:w-full tw:rounded-full tw:border tw:border-border tw:bg-card tw:px-4 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:sm:w-52" />
        </label>
        <label class="tw:flex tw:min-w-0 tw:flex-1 tw:flex-col tw:gap-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary tw:sm:flex-none">
          科目
          <input v-model="accountingFilters.subject" type="text" placeholder="全部科目" class="tw:h-11 tw:w-full tw:rounded-full tw:border tw:border-border tw:bg-card tw:px-4 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:sm:w-52" />
        </label>
        <div class="tw:flex tw:items-center tw:gap-2 tw:sm:ml-auto tw:max-sm:w-full">
          <Button variant="outline" :class="[control.row, 'tw:text-foreground tw:max-sm:w-full']" :disabled="settledLoading" @click="loadSettledCourses()">
            <RefreshCw :class="['tw:size-4', { 'tw:animate-spin': settledLoading }]" :stroke-width="2" aria-hidden="true" />
            查詢
          </Button>
        </div>
      </div>

      <Alert v-if="settledError" tone="danger" title="已結清課程載入失敗" class="tw:text-tpl-body">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
          <span class="tw:min-w-0 tw:flex-1 tw:text-tpl-body">{{ settledError }}</span>
          <Button variant="outline" :class="control.row" :disabled="settledLoading" @click="loadSettledCourses">重新載入</Button>
        </div>
      </Alert>

      <template v-else>
        <StatStrip>
          <StatItem label="已結案課程" :value="settledSummary.course_count || 0" />
          <StatItem label="已收" :value="formatCurrency(settledSummary.paid_total || 0)" tone="success" />
          <StatItem :label="STATUS_CONFIG.pending_reconciliation.label" :value="settledSummary.pending_reconciliation_count || 0" :tone="(settledSummary.pending_reconciliation_count || 0) > 0 ? 'warning' : 'neutral'" />
          <StatItem label="舊制無帳單" :value="settledSummary.legacy_count || 0" :tone="(settledSummary.legacy_count || 0) > 0 ? 'warning' : 'neutral'" />
          <StatItem label="例外待處理" :value="settledSummary.exception_count || 0" :tone="(settledSummary.exception_count || 0) > 0 ? 'warning' : 'neutral'" />
          <StatItem label="多收" :value="formatCurrency(settledSummary.overpaid_total || 0)" />
        </StatStrip>

        <div class="tw:flex tw:flex-col tw:gap-1">
          <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty">「已結案課程」包含已收與課已結束、尚未收款的結案課程；「收據紀錄」是一筆筆收款與更正紀錄，兩邊統計方式不同。</p>
          <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty" role="note" aria-label="帳務標籤說明">
            舊制無帳單：課程已標記繳費，但目前沒有有效帳單。例外待處理：至少一張有效帳單的淨收款超過帳單金額。
            請從同一列的「繳費明細」查看既有紀錄，再與帳務負責人核對；標籤本身不會自動處理款項。
            確定是舊標記：在繳費明細的課程卡，已收過就按「已收過，補登收款」，其實沒收就按「其實沒收，改成未繳」（月結、共用方案也一樣）。
          </p>
        </div>

        <SectionCard v-if="settledLoading && !settledRows.length" role="status" aria-label="載入已結清課程中" data-testid="at-skeleton">
          <div class="tw:flex tw:flex-col tw:gap-3 tw:p-5">
            <Skeleton v-for="n in 4" :key="n" class="tw:h-14 tw:w-full" />
          </div>
        </SectionCard>
        <SectionCard v-else-if="!settledRows.length">
          <div class="tw:flex tw:flex-col tw:items-center tw:gap-2 tw:px-5 tw:py-12 tw:text-center" role="status">
            <CheckCircle2 class="tw:size-8 tw:text-tpl-secondary" :stroke-width="1.75" aria-hidden="true" />
            <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-foreground">目前查無已結清課程</p>
            <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty">符合目前篩選條件的課程會顯示在這裡。</p>
          </div>
        </SectionCard>
        <SectionCard v-else>
          <Table :class="[dataTable.table, dataTable.stackTable, 'acct-table acct-table--settled']">
            <TableCaption class="tw:sr-only">已結清課程清單</TableCaption>
            <TableHeader :class="dataTable.stackHead">
              <TableRow class="tw:hover:bg-transparent">
                <TableHead scope="col" :class="[dataTable.head, 'tw:pl-4 tw:md:pl-5']">課程</TableHead>
                <TableHead scope="col" :class="dataTable.head">學生</TableHead>
                <TableHead scope="col" :class="dataTable.head">科目</TableHead>
                <TableHead scope="col" :class="dataTable.head">模式</TableHead>
                <TableHead scope="col" :class="dataTable.numHead">已收</TableHead>
                <TableHead scope="col" :class="dataTable.head">最近付款</TableHead>
                <TableHead scope="col" :class="dataTable.head">標籤</TableHead>
                <TableHead scope="col" :class="[dataTable.head, 'tw:pr-4 tw:md:pr-5']"><span class="tw:sr-only">操作</span></TableHead>
              </TableRow>
            </TableHeader>
            <TableBody :class="dataTable.stackBody">
              <TableRow v-for="row in settledRows" :key="row.student_class_id" :class="[dataTable.stackRow, 'tw:hover:bg-muted/60']">
                <TableCell :class="[dataTable.cell, dataTable.stackCell, dataTable.stackBeside, 'tw:pl-4 tw:tabular-nums tw:md:pl-5 tw:max-lg:text-tpl-caption tw:max-lg:text-tpl-secondary']">{{ row.course_ref }}</TableCell>
                <TableCell :class="[dataTable.name, dataTable.stackCell, 'tw:max-lg:col-start-1 tw:max-lg:row-start-1 tw:max-lg:whitespace-normal tw:max-lg:break-words']">{{ row.student_name }}</TableCell>
                <TableCell :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide, 'tw:min-w-0 tw:break-words']">{{ row.subject }}</TableCell>
                <TableCell :class="[dataTable.cell, dataTable.stackCell]">
                  <span :class="dataTable.stackLabel">模式</span>
                  {{ row.schedule_mode === 'date' ? '月結' : '堂數' }}
                </TableCell>
                <TableCell :class="[dataTable.num, dataTable.stackCell, 'tw:font-semibold tw:max-lg:text-left']">
                  <span :class="dataTable.stackLabel">已收</span>
                  {{ formatCurrency(row.paid_amount || 0) }}
                </TableCell>
                <TableCell :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide, 'tw:tabular-nums']">
                  <span :class="dataTable.stackLabel">最近付款</span>
                  {{ row.last_paid_at || '—' }}
                </TableCell>
                <TableCell :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide]">
                  <span :class="dataTable.stackLabel">標籤</span>
                  <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                    <StatusBadge v-if="row.legacy_paid_without_invoice" tone="neutral">舊制無帳單</StatusBadge>
                    <StatusBadge v-if="row.has_exception" tone="warning">例外待處理</StatusBadge>
                    <StatusBadge v-if="row.pending_reconciliation" tone="warning">{{ row.closed_reason ? ENDED_PENDING_LABEL : PAUSED_PENDING_LABEL }}</StatusBadge>
                    <StatusBadge v-if="row.payment_review_required" tone="warning" :title="REVIEW_REQUIRED_LABEL">{{ REVIEW_REQUIRED_SHORT_LABEL }}</StatusBadge>
                    <StatusBadge v-if="row.closed_reason === 'waived'" tone="neutral">{{ WAIVED_LABEL }}</StatusBadge>
                    <span v-else-if="!row.legacy_paid_without_invoice && !row.has_exception && !row.pending_reconciliation && !row.payment_review_required" class="tw:text-tpl-caption tw:text-tpl-secondary">正常</span>
                  </div>
                  <template v-if="row.payment_review_required">
                    <div v-for="r in reviewReasonFixes(row.review_reasons)" :key="r.code" :class="[dataTable.sub, 'tw:mt-1']" :data-testid="`tc-review-fix-${row.student_class_id}-${r.code}`">需核對：{{ r.label }}。怎麼處理：{{ r.text }}</div>
                  </template>
                </TableCell>
                <TableCell :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide, 'tw:pr-4 tw:md:pr-5']">
                  <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 tw:lg:flex-nowrap tw:lg:justify-end">
                    <Button variant="outline" :class="[control.row, 'tw:text-foreground']" title="查看學生繳費明細" @click="openLedgerForClass(row)">
                      <Landmark class="tw:size-4" :stroke-width="2" aria-hidden="true" />
                      繳費明細
                    </Button>
                    <Button v-if="row.payment_review_required && reviewNeeds(row, 'course')" variant="outline" :class="[control.row, 'tw:text-foreground']" :data-testid="`tc-review-course-${row.student_class_id}`" @click="emit('navigate', { target: 'course-mgmt', studentId: row.student_id, courseId: row.student_class_id, studentName: row.student_name })">
                      <CalendarCog class="tw:size-4" :stroke-width="2" aria-hidden="true" />
                      到課程處理
                    </Button>
                    <Button v-if="row.payment_review_required && reviewAsksHq(row)" variant="outline" :class="[control.row, 'tw:text-foreground']" :data-testid="`tc-review-hq-${row.student_class_id}`" @click="askHq(row)">
                      <Headset class="tw:size-4" :stroke-width="2" aria-hidden="true" />
                      回報給總部
                    </Button>
                    <Button v-if="row.payment_review_required && row.outstanding_amount === 0" variant="outline" :class="[control.row, 'tw:text-foreground']" :data-testid="`tc-review-check-${row.student_class_id}`" @click="checkReviewed(row)">
                      <CheckCircle2 class="tw:size-4" :stroke-width="2" aria-hidden="true" />
                      已核對
                    </Button>
                  </div>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </SectionCard>
      </template>
    </section>

    <!-- Modals -->
    <Dialog :open="batchPreviewOpen" @update:open="(v) => { if (!v && !batchBusy) closeBatchPreview(); }">
      <DialogContent
        v-if="batchPreviewOpen"
        role="dialog"
        aria-modal="true"
        data-testid="tc-batch-preview-dialog"
        class="tw:flex tw:max-h-[90dvh] tw:flex-col tw:gap-4 tw:sm:max-w-xl"
      >
        <DialogHeader>
          <DialogTitle class="tw:text-tpl-list tw:font-bold">送出前確認</DialogTitle>
          <DialogDescription class="tw:text-tpl-caption tw:text-tpl-secondary">
            {{ batchPreviewMode === 'confirm' ? '確認後算「已收」。' : '請先核對本批次資料；送出後先列為待確認入帳，不會直接算已收。' }}
          </DialogDescription>
        </DialogHeader>

        <div class="tw:grid tw:grid-cols-2 tw:gap-2 tw:rounded-2xl tw:bg-muted tw:p-3.5 tw:sm:grid-cols-3" aria-label="批次摘要">
          <div class="tw:flex tw:flex-col">
            <span class="tw:text-tpl-caption tw:text-tpl-secondary">筆課程</span>
            <strong class="tw:text-tpl-list tw:font-bold tw:tabular-nums tw:text-foreground">{{ batchPreviewRows.length }}</strong>
          </div>
          <div class="tw:flex tw:flex-col">
            <span class="tw:text-tpl-caption tw:text-tpl-secondary">{{ batchPreviewMode === 'confirm' ? '待確認金額' : '回報金額' }}</span>
            <strong class="tw:text-tpl-list tw:font-bold tw:tabular-nums tw:text-foreground">{{ formatCurrency(batchPreviewTotal) }}</strong>
          </div>
          <div v-if="batchPreviewMode === 'report'" class="tw:flex tw:flex-col">
            <span class="tw:text-tpl-caption tw:text-tpl-secondary">付款方式</span>
            <strong class="tw:text-tpl-list tw:font-bold tw:text-foreground">{{ batchForm.payment_method === 'transfer' ? '匯款' : '現金' }}</strong>
          </div>
        </div>

        <!-- F-5a2: the 回報 fields live here now (they used to be in the table's batch bar). -->
        <div v-if="batchPreviewMode === 'report'" class="tw:grid tw:grid-cols-1 tw:gap-2.5 tw:sm:grid-cols-3" data-testid="batch-report-fields">
          <label class="tw:flex tw:flex-col tw:gap-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">
            繳費日
            <input v-model="batchForm.payment_date" type="date" :max="todayYmd" class="tw:h-11 tw:rounded-xl tw:border tw:border-border tw:bg-card tw:px-3 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50" />
          </label>
          <label class="tw:flex tw:flex-col tw:gap-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">
            方式
            <select v-model="batchForm.payment_method" class="tw:h-11 tw:rounded-xl tw:border tw:border-border tw:bg-card tw:px-3 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50">
              <option value="transfer">匯款</option>
              <option value="cash">現金</option>
            </select>
          </label>
          <label class="tw:flex tw:flex-col tw:gap-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">
            備註
            <input v-model="batchForm.note" type="text" maxlength="500" placeholder="選填" class="tw:h-11 tw:rounded-xl tw:border tw:border-border tw:bg-card tw:px-3 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50" />
          </label>
        </div>

        <div class="tw:min-h-0 tw:flex-1 tw:divide-y tw:divide-border tw:overflow-y-auto tw:rounded-2xl tw:border tw:border-border" role="list" aria-label="選取的課程">
          <div v-for="row in batchPreviewRows" :key="row.id" class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:px-4 tw:py-3" role="listitem">
            <div class="tw:flex tw:min-w-0 tw:flex-1 tw:flex-col tw:gap-1">
              <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                <strong class="tw:text-tpl-body tw:font-semibold tw:text-foreground">{{ row.student_name }}</strong>
                <span class="tw:text-tpl-caption tw:text-tpl-secondary">{{ row.subject }}<template v-if="row.course_start_date || row.course_end_date"> · {{ row.course_start_date || '—' }} ~ {{ row.course_end_date || '—' }}</template></span>
              </div>
              <input
                v-if="batchPreviewMode === 'report' && batchForm.payment_method === 'transfer'"
                v-model="batchLast5ById[row.id]"
                class="tw:h-11 tw:w-32 tw:rounded-xl tw:border tw:border-border tw:bg-card tw:px-3 tw:text-tpl-caption tw:tabular-nums tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50"
                type="text"
                inputmode="numeric"
                maxlength="5"
                placeholder="後5碼"
                :aria-label="`${row.student_name} 匯款帳號後5碼`"
              />
            </div>
            <div class="tw:flex tw:shrink-0 tw:items-center tw:gap-2">
              <StatusBadge :tone="row.payment_status === 'pending_report' ? 'warning' : 'danger'" :title="legacyPaidOnly(row) ? LEGACY_FLAG_UNVERIFIED_HELP : undefined">{{ statusLabel(row) }}</StatusBadge>
              <strong class="tw:text-tpl-body tw:font-semibold tw:tabular-nums tw:text-foreground">{{ formatCurrency(row.payable_outstanding ?? row.payable_amount ?? 0) }}</strong>
            </div>
          </div>
        </div>

        <div class="tw:flex tw:items-start tw:gap-2 tw:rounded-2xl tw:bg-[var(--ds-warning-wash)] tw:px-4 tw:py-3 tw:text-tpl-caption tw:text-[var(--ds-warning-text)]" role="note">
          <Info class="tw:mt-0.5 tw:size-4 tw:shrink-0" :stroke-width="2" aria-hidden="true" />
          <span>{{ batchPreviewMode === 'confirm' ? '只處理上面這幾筆。確認後算「已收」。' : '只會處理上方未繳／繳了一部分的課程；取消後可重新選取。' }}</span>
        </div>

        <DialogFooter class="tw:gap-2">
          <Button variant="outline" :class="[control.row, 'tw:text-foreground']" :disabled="batchBusy" @click="closeBatchPreview">返回修改</Button>
          <Button :class="control.row" :disabled="batchBusy || (batchPreviewMode === 'report' && !batchForm.payment_date)" @click="confirmBatchPreview">
            <Loader2 v-if="batchBusy" class="tw:size-4 tw:animate-spin" :stroke-width="2" aria-hidden="true" />
            {{ batchPreviewMode === 'confirm' ? '確認入帳' : '確認送出回報' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <ReceiptModal
      :show="receiptOpen"
      :report-id="receiptReportId"
      @close="receiptOpen = false"
    />

    <AccountingLedgerModal
      ref="ledgerModal"
      :show="ledgerOpen"
      :student-class-id="ledgerStudentClassId"
      :report-id="ledgerReportId"
      :student-id="ledgerStudentId"
      :initial-action="ledgerInitialAction"
      :sheet-entry="ledgerSheetEntry"
      :next-offer="ledgerSheetEntry"
      @save-next="onSaveNext"
      :row-actions="ledgerRowActions"
      :can-report-package-close="canWaive"
      :branch-id="branchId"
      :can-step="ledgerNavStudentId != null"
      :student-wide="ledgerNavStudentId != null && (ledgerInitialAction !== 'documents' || ledgerStudentClassId == null)"
      @close="ledgerOpen = false"
      @step="stepLedger"
      @changed="onLedgerChanged"
      @row-action="onLedgerRowAction"
      @report-package-close="openPackageCloseReport"
    />

    <BillQuickView
      :open="Boolean(quickBill)"
      :bill="quickBill"
      :branch-id="branchId"
      :menu-groups="quickMenuGroups"
      :reject-wanted="quickReject"
      @close="closeQuick"
      @menu="onQuickMenu"
      @record="onQuickRecord"
      @done="onQuickDone"
    />
    <PaymentSlipModal :show="slipOpen" :student-class-id="slipClassId" :invoice-id="slipInvoiceId" :return-focus-to="pageEl" @close="slipOpen = false" />
    <RefundDialog v-if="refundCourseId" :open="Boolean(refundCourseId)" :course-id="refundCourseId" @close="refundCourseId = null" @done="onRefundDone" />

    <!-- Void Confirmation Dialog -->
    <Dialog :open="voidDialogOpen" @update:open="(v) => { if (!v && !voidLoading) voidDialogOpen = false; }">
      <DialogContent v-if="voidDialogOpen" data-testid="tc-void-dialog" class="tw:flex tw:flex-col tw:gap-4 tw:sm:max-w-md">
        <DialogHeader>
          <DialogTitle class="tw:text-tpl-list tw:font-bold">撤銷收款確認</DialogTitle>
          <DialogDescription class="tw:text-tpl-caption tw:text-tpl-secondary">撤銷後這筆不算已收，紀錄會保留。用於重複、金額錯、誤確認。</DialogDescription>
        </DialogHeader>
        <div v-if="voidTarget" class="tw:flex tw:flex-col tw:gap-1 tw:rounded-2xl tw:bg-muted tw:px-4 tw:py-3">
          <span class="tw:text-tpl-body tw:font-semibold tw:text-foreground">{{ voidTarget.student_name }} — {{ voidTarget.subject }}</span>
          <small v-if="voidTarget.receipt_no" class="tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">
            {{ humanizeDocumentRef(voidTarget.receipt_no) }} · {{ voidTarget.payment_date || '未記錄日期' }} · {{ formatCurrency(voidTarget.total_amount || voidTarget.reported_amount || 0) }}
          </small>
        </div>
        <div class="tw:flex tw:flex-col tw:gap-1.5">
          <label class="tw:text-tpl-caption tw:font-semibold tw:text-foreground" for="tc-void-reason">撤銷原因（必填）</label>
          <textarea id="tc-void-reason" v-model="voidReason" class="tw:w-full tw:rounded-xl tw:border tw:border-border tw:bg-card tw:p-3 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50" placeholder="請輸入撤銷原因…" maxlength="500" rows="3"></textarea>
          <div class="tw:text-right tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">{{ voidReason.length }} / 500</div>
        </div>
        <DialogFooter class="tw:gap-2">
          <Button variant="outline" :class="[control.row, 'tw:text-foreground']" :disabled="voidLoading" @click="voidDialogOpen = false">取消</Button>
          <Button variant="destructive" :class="control.row" :disabled="!voidReason.trim() || voidLoading" @click="confirmVoid">
            <Loader2 v-if="voidLoading" class="tw:size-4 tw:animate-spin" :stroke-width="2" aria-hidden="true" />
            確認撤銷
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <!-- Waive (確認不收) Dialog -->
    <Dialog :open="waiveDialogOpen" @update:open="(v) => { if (!v && !waiveLoading) waiveDialogOpen = false; }">
      <DialogContent v-if="waiveDialogOpen" data-testid="tc-waive-dialog" class="tw:flex tw:flex-col tw:gap-4 tw:sm:max-w-md">
        <DialogHeader>
          <DialogTitle class="tw:text-tpl-list tw:font-bold">改成「{{ WAIVED_LABEL }}」</DialogTitle>
          <DialogDescription class="tw:text-tpl-caption tw:text-tpl-secondary">這筆改成「{{ WAIVED_LABEL }}」，不再列入未繳。紀錄會保留。</DialogDescription>
        </DialogHeader>
        <div v-if="waiveTarget" class="tw:flex tw:flex-col tw:gap-1 tw:rounded-2xl tw:bg-muted tw:px-4 tw:py-3">
          <span class="tw:text-tpl-body tw:font-semibold tw:text-foreground">{{ waiveTarget.student_name }} — {{ waiveTarget.subject }}</span>
          <small class="tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">{{ waivableAmount === null ? '金額載入中…' : `不收金額 ${formatCurrency(waivableAmount)}` }}</small>
        </div>
        <div class="tw:flex tw:flex-col tw:gap-1.5">
          <label class="tw:text-tpl-caption tw:font-semibold tw:text-foreground" for="tc-waive-reason">不收原因（必填）</label>
          <textarea id="tc-waive-reason" v-model="waiveReason" class="tw:w-full tw:rounded-xl tw:border tw:border-border tw:bg-card tw:p-3 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50" placeholder="請輸入不收原因…" maxlength="200" rows="3"></textarea>
          <div class="tw:text-right tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">{{ waiveReason.length }} / 200</div>
        </div>
        <DialogFooter class="tw:gap-2">
          <Button variant="outline" :class="[control.row, 'tw:text-foreground']" :disabled="waiveLoading" @click="waiveDialogOpen = false">取消</Button>
          <Button variant="destructive" :class="control.row" :disabled="waiveReason.trim().length < 2 || waiveLoading || waivableAmount === null" @click="confirmWaive">
            <Loader2 v-if="waiveLoading" class="tw:size-4 tw:animate-spin" :stroke-width="2" aria-hidden="true" />
            改成「{{ WAIVED_LABEL }}」
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <!-- Settle (Close) Confirmation Dialog -->
    <Dialog :open="settleDialogOpen" @update:open="(v) => { if (!v && !settleLoading) settleDialogOpen = false; }">
      <DialogContent v-if="settleDialogOpen" data-testid="tc-settle-dialog" class="tw:flex tw:flex-col tw:gap-4 tw:sm:max-w-md">
        <DialogHeader>
          <DialogTitle class="tw:text-tpl-list tw:font-bold">確認結案此課程</DialogTitle>
          <DialogDescription class="tw:text-tpl-caption tw:text-tpl-secondary">結案後此課程將從催繳名單移除，不再追蹤；已收款與已上課紀錄會保留。</DialogDescription>
        </DialogHeader>
        <div v-if="settleTarget" class="tw:flex tw:flex-col tw:gap-1 tw:rounded-2xl tw:bg-muted tw:px-4 tw:py-3">
          <div class="tw:text-tpl-body tw:text-foreground"><strong class="tw:font-semibold">{{ settleTarget.student_name }}</strong> — {{ settleTarget.subject }}</div>
          <div class="tw:text-tpl-caption tw:text-tpl-secondary">{{ settleSummary.primary }}</div>
          <div v-if="settleSummary.techId" class="tw:text-xs tw:text-tpl-secondary" aria-hidden="true">{{ settleSummary.techId }}</div>
        </div>
        <div v-if="settleTargetStillOwesSessions" class="tw:flex tw:items-start tw:gap-2 tw:rounded-2xl tw:bg-[var(--ds-warning-wash)] tw:px-4 tw:py-3 tw:text-tpl-caption tw:text-[var(--ds-warning-text)]">
          <Info class="tw:mt-0.5 tw:size-4 tw:shrink-0" :stroke-width="2" aria-hidden="true" />
          <span>還有 {{ Number(settleTarget.remaining_sessions) }} 堂未上；確認結案會取消未來排課並放棄這些剩餘額度。若仍要上課，請先取消並改從課程管理排課。</span>
        </div>
        <div v-if="settleTarget?.has_newer_course" class="tw:flex tw:items-start tw:gap-2 tw:rounded-2xl tw:bg-[var(--ds-success-wash)] tw:px-4 tw:py-3 tw:text-tpl-caption tw:text-[var(--ds-success-text)]">
          <CheckCircle2 class="tw:mt-0.5 tw:size-4 tw:shrink-0" :stroke-width="2" aria-hidden="true" />
          <span>{{ settleNewerHint.primary }}</span>
        </div>
        <div v-else class="tw:flex tw:items-start tw:gap-2 tw:rounded-2xl tw:bg-[var(--ds-warning-wash)] tw:px-4 tw:py-3 tw:text-tpl-caption tw:text-[var(--ds-warning-text)]">
          <Info class="tw:mt-0.5 tw:size-4 tw:shrink-0" :stroke-width="2" aria-hidden="true" />
          <span>未偵測到同科目新課程，關閉後此課程不再追蹤</span>
        </div>
        <DialogFooter class="tw:gap-2">
          <Button variant="outline" :class="[control.row, 'tw:text-foreground']" :disabled="settleLoading" @click="settleDialogOpen = false">取消</Button>
          <Button :class="control.row" data-testid="tc-settle-confirm" :disabled="settleLoading" @click="confirmSettle">
            <Loader2 v-if="settleLoading" class="tw:size-4 tw:animate-spin" :stroke-width="2" aria-hidden="true" />
            確認結案
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <!-- Session Detail Modal -->
    <Dialog :open="sessionDetailOpen" @update:open="(v) => { if (!v) sessionDetailOpen = false; }">
      <DialogContent class="tw:flex tw:max-h-[90dvh] tw:flex-col tw:gap-4 tw:sm:max-w-xl">
        <DialogHeader>
          <DialogTitle class="tw:text-tpl-list tw:font-bold">上課紀錄查核</DialogTitle>
          <DialogDescription v-if="sessionDetailRow" class="tw:text-tpl-caption tw:text-tpl-secondary">
            {{ sessionDetailRow.student_name }} — {{ sessionDetailRow.subject }}
          </DialogDescription>
          <DialogDescription v-else class="tw:sr-only">查看課程上課紀錄明細</DialogDescription>
        </DialogHeader>

        <!-- Summary bar -->
        <div v-if="sessionDetailRow" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:rounded-2xl tw:bg-muted tw:px-4 tw:py-2.5 tw:text-tpl-caption tw:text-tpl-secondary tw:tabular-nums">
          <span class="tw:font-semibold tw:text-foreground"><strong>{{ sessionDetailAttended }}</strong> 堂已上</span>
          <span>／</span>
          <span>購買 <strong class="tw:text-foreground">{{ sessionDetailRow.sessions_purchased }}</strong> 堂</span>
          <span>·</span>
          <span>剩餘 <strong class="tw:text-foreground">{{ sessionDetailRow.remaining_sessions }}</strong> 堂</span>
        </div>

        <div class="tw:min-h-0 tw:flex-1 tw:overflow-y-auto">
          <div v-if="sessionDetailLoading" class="tw:flex tw:flex-col tw:gap-2.5" role="status" aria-label="載入上課紀錄中">
            <Skeleton v-for="n in 4" :key="n" class="tw:h-11 tw:w-full" />
          </div>
          <div v-else-if="!sessionDetailList.length" class="tw:flex tw:flex-col tw:items-center tw:gap-2 tw:py-10 tw:text-center" role="status">
            <CalendarOff class="tw:size-8 tw:text-tpl-secondary" :stroke-width="1.75" aria-hidden="true" />
            <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-foreground">尚無上課紀錄</p>
          </div>
          <Table v-else :class="dataTable.table">
            <TableCaption class="tw:sr-only">上課紀錄明細</TableCaption>
            <TableHeader>
              <TableRow class="tw:hover:bg-transparent">
                <TableHead scope="col" :class="dataTable.head">日期</TableHead>
                <TableHead scope="col" :class="dataTable.head">時間</TableHead>
                <TableHead scope="col" :class="dataTable.head">老師</TableHead>
                <TableHead scope="col" :class="dataTable.head">狀態</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="s in sessionDetailList" :key="s.id" :class="[sessionRowClass(s.status), 'tw:hover:bg-muted/60']">
                <TableCell :class="[dataTable.cell, 'tw:tabular-nums tw:whitespace-nowrap']">{{ s.session_date }}</TableCell>
                <TableCell :class="[dataTable.cell, 'tw:tabular-nums tw:whitespace-nowrap']">{{ s.start_time }}–{{ s.end_time }}</TableCell>
                <TableCell :class="dataTable.name">{{ s.teacher_name || '—' }}</TableCell>
                <TableCell :class="dataTable.cell">
                  <StatusBadge :tone="s.status === 'attended' || s.status === 'completed' ? 'success' : s.status === 'absent' ? 'danger' : 'neutral'">{{ sessionStatusLabel(s.status) }}</StatusBadge>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>

        <DialogFooter>
          <Button variant="outline" :class="[control.row, 'tw:text-foreground']" @click="sessionDetailOpen = false">關閉</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <!-- Toast -->
    <!-- issue 708：本地 toast 已改用全站統一 AtToast（App.vue 掛載），此處移除。 -->
    <!-- #4798: askConfirm() needs a host on this page; App.vue mounts pages without a shared one. -->
    <ConfirmDialogHost />
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, nextTick, onActivated } from 'vue';
import { isDirectorRole } from '../lib/roleCapabilities.js';
import { summarizeBatchResults } from '../lib/batchResultSummary.js';
import { useToast } from '../composables/useToast';
import { authedFetch } from '../lib/authedFetch.js';
import { exportBillsXlsx } from '../lib/billExport.js';
import * as paymentActions from '../lib/paymentActions.js';
import MonthlyBillingReview from '../components/MonthlyBillingReview.vue';
import MonthlyDraftsPanel from '../components/tuition/MonthlyDraftsPanel.vue';
import FeeLedgerPanel from '../components/tuition/FeeLedgerPanel.vue';
import ReceiptModal from '../components/ReceiptModal.vue';
import AccountingLedgerModal from '../components/AccountingLedgerModal.vue';
import BillList from '../components/tuition/BillList.vue';
import MonthlyRosterPanel from '../components/tuition/MonthlyRosterPanel.vue';
import BillQuickView from '../components/tuition/BillQuickView.vue';
import BillingGuide from '../components/tuition/BillingGuide.vue';
import { guideQueue } from '../lib/billingGuide.js';
import { billMenuGroups, billRows } from '../lib/billRows.js';
import { buildCourseFocusUrl } from '../lib/appNavigationHistory.js';
import { buildStudentsCommercialNav } from '../lib/authoritativeMutationRoutes.js';
import PaymentSlipModal from '../components/PaymentSlipModal.vue';
import RefundDialog from '../components/tuition/RefundDialog.vue';
import { slipAvailability } from '../lib/billingDocState.js';
import { useSelection } from '../composables/useSelection';
import { askConfirm } from '../composables/useConfirmDialog';
import ConfirmDialogHost from '../components/course-management/ConfirmDialogHost.vue';
import { ArrowLeft, CalendarCog, CalendarOff, CheckCircle2, CircleHelp, Crosshair, Download, FileText, Headset, Info, Landmark, Loader2, ReceiptText, RefreshCw, SlidersHorizontal, Undo2 } from '@lucide/vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { FilterChip, PageHeader, SectionCard, SelectionBar, StatItem, StatStrip, StatusBadge, control, dataTable, pageShell, pageTabs } from '@/components/ui/page';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { adoptionErrorType, trackWorkflowEvent } from '../lib/adoptionTelemetry.js';
import {
  formatTuitionSettleSummary,
  formatTuitionNewerCourseHint,
  humanizeDocumentRef,
  formatAccountingReceiptSubject,
  formatAccountingFirstSession,
  formatAccountingZeroChip,
  formatAccountingTagLine,
  buildAccountingCsvRows,
  ACCOUNTING_CSV_HEADERS,
} from '../lib/studentClassDisplay.js';
import { humanizeApiErrorMessage } from '../lib/humanizeApiErrorMessage.js';
import { normalizeNavigationId, resolveTuitionFocusRow } from '../lib/workflowNavigationContext.js';
import { isLegacyPaidFlagOnly, LEGACY_FLAG_UNVERIFIED_LABEL, TUITION_STATUS_CONFIG, REPORT_STATUS_LABELS, REVIEW_REQUIRED_LABEL, REVIEW_REQUIRED_SHORT_LABEL, LEGACY_FLAG_UNVERIFIED_HELP, reviewReasonFixes, WAIVED_LABEL, ENDED_PENDING_LABEL, PAUSED_PENDING_LABEL } from '../lib/courseMoneyState.js';

const props = defineProps({
  branchId: { type: [Number, String], default: null },
  initialTab: { type: String, default: '' },
  initialStudentId: { type: [Number, String], default: null },
  initialCourseId: { type: [Number, String], default: null },
});

const emit = defineEmits(['navigate', 'clear-initial-tab', 'clear-initial-context', 'start-guide']);

const loading = ref(false);
const error = ref('');

const ACCOUNTING_TABS = [
  // 月對帳表 (Founder 2026-11-17) goes first; 帳單與收款 stays the default until the e2e suites move with it.
  { key: 'roster', label: '月對帳表', icon: 'table_view' },
  { key: 'students', label: '帳單與收款', icon: 'receipt' },
  { key: 'monthly', label: '月結', icon: 'event_repeat' },
  // In-app #439: pass-through fees have their own ledger, so they get their own tab, not a tuition list filter.
  { key: 'fees', label: '代收代付', icon: 'menu_book', directorOnly: true },
];
const REMINDER_VIEWS = [
  { key: 'settled', label: '已結清課程' },
];
const activeAccountingTab = ref('students');
const activeTopTab = computed(() => activeAccountingTab.value === 'payments' ? 'students' : activeAccountingTab.value);
const campusStudents = ref([]);
let campusStudentsSeq = 0; // a slow reply for the previous campus must not refill the picker
async function loadCampusStudents() {
  const seq = ++campusStudentsSeq;
  campusStudents.value = [];
  try {
    const params = new URLSearchParams({ per_page: '1000' });
    if (props.branchId != null && props.branchId !== '') params.set('branch_id', String(Number(props.branchId)));
    const resp = await authedFetch(`/api/v1/students?${params}`, { headers: { Accept: 'application/json' } });
    const json = await resp.json().catch(() => ({}));
    const list = Array.isArray(json) ? json : (json.data || []);
    if (seq === campusStudentsSeq) campusStudents.value = list.filter((st) => st && st.id && st.enable !== 0).map((st) => ({ id: st.id, name: st.name || st.Name || '', status: st.status }));
  } catch {
    if (seq === campusStudentsSeq) campusStudents.value = [];
  }
}
// ↑/↓ in the drawer: the student list decides who is adjacent (current filter and sort).
const billList = ref(null);
const pageEl = ref(null);
const listFilter = ref({ key: 'todo' }); // a new object per deep link, so the same chip is re-applied; the list owns it in between
const ledgerNavStudentId = ref(null);
let documentLookupOpener = null;
function stepLedger(dir) {
  const next = (activeAccountingTab.value === 'roster' ? roster : billList).value?.neighbor(ledgerNavStudentId.value, dir);
  if (next) openLedgerForStudent(next);
}
// F-2: the row button opens the drawer on the contract the action is about, with that step already open.
function openLedgerForStudent(r, action = null) {
  documentLookupOpener = null;
  ledgerSheetEntry.value = false;
  ledgerNavStudentId.value = r.student_id;
  ledgerInitialAction.value = action?.kind || null;
  ledgerStudentClassId.value = action?.classId || r.first_class_id || null;
  ledgerStudentId.value = ledgerStudentClassId.value ? null : r.student_id;
  ledgerReportId.value = null;
  ledgerOpen.value = true;
}
const monthlyReview = ref(null);
const monthlyDrafts = ref(null);
const feeLedger = ref(null);
const accountingLoading = ref(false);
const accountingExporting = ref(false);
const accountingError = ref('');
const accountingRows = ref([]);
const settledLoading = ref(false);
const settledError = ref('');
const settledRows = ref([]);
const settledSummary = ref({ course_count: 0, legacy_count: 0, exception_count: 0, paid_total: 0, overpaid_total: 0 });
const accountingSummary = ref({
  total_count: 0,
  cash_total: 0,
  transfer_total: 0,
  grand_total: 0,
  prepaid_count: 0,
});
const accountingFilters = ref(defaultAccountingFilters());
const moreFiltersActive = computed(() => {
  const f = accountingFilters.value;
  return [f.student.trim(), f.subject.trim(), f.status !== 'confirmed', f.payment_method].filter(Boolean).length;
});

// Sortable + selectable 收據紀錄 table (mirrors mature accounting-software list
// patterns: click a header to sort, checkbox rows to bulk-export a subset).
const accountingSortKey = ref('payment_date');
const accountingSortDir = ref('desc');
// Selections of receipts that leave the list (reload, filter) drop out on their own.
const receiptSelection = useSelection(accountingRows, { key: 'report_id' });

const ACCOUNTING_SORT_ACCESSORS = {
  payment_date: (r) => r.payment_date || '',
  student_name: (r) => r.student_name || '',
  total_amount: (r) => Number(r.total_amount || 0),
};

function toggleAccountingSort(key) {
  if (!ACCOUNTING_SORT_ACCESSORS[key]) return;
  if (accountingSortKey.value === key) {
    accountingSortDir.value = accountingSortDir.value === 'asc' ? 'desc' : 'asc';
  } else {
    accountingSortKey.value = key;
    accountingSortDir.value = key === 'total_amount' ? 'desc' : 'asc';
  }
}

function chooseMobileAccountingSort(key) {
  if (accountingSortKey.value !== key) toggleAccountingSort(key);
}

const sortedAccountingRows = computed(() => {
  const accessor = ACCOUNTING_SORT_ACCESSORS[accountingSortKey.value];
  if (!accessor) return accountingRows.value;
  const dir = accountingSortDir.value === 'asc' ? 1 : -1;
  return [...accountingRows.value].sort((a, b) => {
    const av = accessor(a);
    const bv = accessor(b);
    if (av < bv) return -1 * dir;
    if (av > bv) return 1 * dir;
    return 0;
  });
});


function downloadAccountingCsv(rows, filenameSuffix) {
  const bom = '﻿';
  const csv = bom + [ACCOUNTING_CSV_HEADERS, ...buildAccountingCsvRows(rows)].map((row) => row.map((c) => `"${String(c).replace(/"/g, '""')}"`).join(',')).join('\n');
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `收據流水紀錄_${filenameSuffix}.csv`;
  a.click();
  URL.revokeObjectURL(url);
}

function exportSelectedAccountingCSV() {
  const rows = accountingRows.value.filter((r) => receiptSelection.has(r.report_id));
  if (!rows.length) {
    showToast('請先勾選要匯出的收據', 'warning');
    return;
  }
  downloadAccountingCsv(rows, `已選取${rows.length}筆`);
  showToast(`已匯出 ${rows.length} 筆選取的收據`);
}

const activeTabLoading = computed(() => (
  activeAccountingTab.value === 'roster' ? Boolean(roster.value?.loading) : activeAccountingTab.value === 'monthly' ? Boolean(monthlyDrafts.value?.loading || monthlyReview.value?.loading) : activeAccountingTab.value === 'fees' ? Boolean(feeLedger.value?.loading) : activeAccountingTab.value === 'students' ? loading.value : activeAccountingTab.value === 'settled' ? settledLoading.value : accountingLoading.value
));

function getToken() {
  const session = JSON.parse(localStorage.getItem('alltrue_session') || 'null');
  return session?.access_token;
}

function getAuthRole() {
  const session = JSON.parse(localStorage.getItem('alltrue_session') || 'null');
  return session?.user?.role || session?.role || '';
}

const canVoid = computed(() => {
  const role = getAuthRole();
  return isDirectorRole(role);
});
const visibleAccountingTabs = computed(() => ACCOUNTING_TABS.filter((t) => !t.directorOnly || canVoid.value));
function formatTodayYmd() {
  const d = new Date();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${d.getFullYear()}-${m}-${day}`;
}
const todayYmd = computed(() => formatTodayYmd());

const billingWorkflowStarts = new Map();
function startBillingWorkflow(step) {
  const startedAt = Date.now();
  billingWorkflowStarts.set(step, startedAt);
  void trackWorkflowEvent('billing', 'started', props.branchId, { step }, startedAt);
  return startedAt;
}
function finishBillingWorkflow(step, phase = 'completed', meta = {}) {
  const startedAt = billingWorkflowStarts.get(step);
  billingWorkflowStarts.delete(step);
  void trackWorkflowEvent('billing', phase, props.branchId, { step, ...meta }, startedAt);
}
function billingWorkflowError(step, errorOrStatus) {
  finishBillingWorkflow(step, 'error', { error_type: adoptionErrorType(errorOrStatus) });
}

const selectedIds = ref([]);
const batchBusy = ref(false);
const batchPreviewOpen = ref(false);
const batchPreviewMode = ref('report');
const batchLast5ById = ref({});
const batchForm = ref({
  payment_date: formatTodayYmd(),
  payment_method: 'transfer',
  note: '',
});

const selectedIdSet = computed(() => new Set(selectedIds.value));

// A batch report needs a real amount: unbilled rows with a null/0 payable would be sent as amount 0.
const hasBatchAmount = (r) => Number(r?.payable_outstanding ?? r?.payable_amount ?? 0) > 0;

const selectedRows = computed(() => rows.value.filter((r) => selectedIdSet.value.has(r.id)));
const batchMode = computed(() => {
  const modes = new Set(selectedRows.value.map((r) => r.payment_status === 'pending_report' ? 'confirm' : 'report'));
  if (modes.size > 1) return 'mixed';
  return modes.has('confirm') ? 'confirm' : 'report';
});
const batchPreviewRows = computed(() => {
  if (batchPreviewMode.value === 'confirm') {
    return selectedRows.value.filter((r) => r.payment_status === 'pending_report' && r.latest_payment_report_id);
  }
  return selectedRows.value.filter((r) => (r.payment_status === 'unpaid' || r.payment_status === 'partial' || r.payment_status === 'pending_reconciliation') && hasBatchAmount(r));
});
const batchPreviewTotal = computed(() => batchPreviewRows.value.reduce((total, row) => total + Number(row.payable_outstanding ?? row.payable_amount ?? 0), 0));

const batchRowLabel = (r) => [r.student_name, r.subject].filter(Boolean).join(' ') || `課程 ${r.id}`;

function clearSelection() {
  selectedIds.value = [];
  billList.value?.clearSelection?.();
}

function openBatchPreview() {
  const mode = batchMode.value;
  if (mode === 'mixed') {
    showToast('一次只能選同一種：未繳，或待確認入帳。', 'warning');
    billingWorkflowError('report', 'validation');
    return;
  }
  const rows = mode === 'confirm'
    ? selectedRows.value.filter((r) => r.payment_status === 'pending_report' && r.latest_payment_report_id)
    : selectedRows.value.filter((r) => (r.payment_status === 'unpaid' || r.payment_status === 'partial' || r.payment_status === 'pending_reconciliation') && hasBatchAmount(r));
  if (!rows.length) {
    showToast(mode === 'confirm' ? `請先勾選${REPORT_STATUS_LABELS.pending}的課程` : '請先勾選未繳課程', 'warning');
    billingWorkflowError(mode === 'confirm' ? 'confirm' : 'report', 'validation');
    return;
  }
  if (rows.length > 40) {
    showToast('一次最多 40 筆', 'warning');
    billingWorkflowError(mode === 'confirm' ? 'confirm' : 'report', 'validation');
    return;
  }
  batchPreviewMode.value = mode;
  batchPreviewOpen.value = true;
  if (!billingWorkflowStarts.has(mode)) startBillingWorkflow(mode);
}

function closeBatchPreview() {
  if (batchBusy.value) return;
  if (batchPreviewOpen.value) {
    const step = batchPreviewMode.value;
    finishBillingWorkflow(step, 'returned', { result: 'cancelled' });
    void trackWorkflowEvent('billing', 'returned', props.branchId, { step, target: 'queue' });
  }
  batchPreviewOpen.value = false;
  // A cancelled list batch leaves no hidden pick behind for the table (the list keeps its own checked students).
  if (batchFromList) { selectedIds.value = []; batchFromList = false; }
}

function confirmBatchPreview() {
  if (batchPreviewMode.value === 'confirm') submitBatchConfirm();
  else submitBatchReport();
}

watch(activeAccountingTab, () => {
  selectedIds.value = [];
  billList.value?.clearSelection?.();
  batchFromList = false;
});

// F-5a2: batch actions from the student list. Which contracts a student brings follows the table's rules:
// 回報 = invoiced and still owing with an amount; 確認入帳 = a parent report is waiting.
const isBatchReportable = (r) => ['unpaid', 'partial', 'pending_reconciliation'].includes(r.payment_status) && r.payable_status === 'invoiced' && hasBatchAmount(r);
const isBatchConfirmable = (r) => r.payment_status === 'pending_report' && Boolean(r.latest_payment_report_id);
// Billing v3: { [contractId]: 'confirm' | 'report' } for the contracts the batch preview accepts (BillList picks same-kind rows).
const billBatchModes = computed(() => {
  const out = {};
  for (const r of rows.value) {
    if (r.id == null) continue;
    const mode = isBatchConfirmable(r) ? 'confirm' : isBatchReportable(r) ? 'report' : null;
    if (mode) out[r.id] = mode;
  }
  return out;
});
let batchFromList = false;
function onBillBatch(mode, classIds) {
  batchFromList = true;
  selectedIds.value = [...classIds];
  openBatchPreview();
}

// Billing v3: the clicked row's own contract goes to the drawer / entry action, never "the first owing contract".
const BILL_LEDGER_ACTION = { confirm: 'confirm', record: 'record', issue: 'issue', open: null };
function openBillLedger(b, kind) {
  const classId = b.class_id ?? null;
  openLedgerForStudent({ student_id: b.student_id, first_class_id: classId }, kind && classId ? { kind, classId } : null);
}
function openBillDocuments(b) {
  const opener = document.activeElement;
  openLedgerForStudent({ student_id: b.student_id, first_class_id: b.class_id ?? null }, { kind: 'documents', classId: b.class_id ?? null });
  documentLookupOpener = opener instanceof HTMLElement ? opener : null;
}
const billingGuideOpen = ref(false);
async function reloadForGuide() { await loadAlerts({ quiet: true }); return !error.value; }
watch(() => props.branchId, () => { billingGuideOpen.value = false; }); // another campus = another queue
const guideBills = computed(() => billRows(rows.value));
const guideTodoCount = computed(() => guideQueue(guideBills.value).length);
// Billing v3 step 2: the quick view of THAT contract's bill (row click, 確認入帳 / 核對 primaries, row ⋯ 退回).
const quickBill = ref(null);
const quickReject = ref(false);
const quickMenuGroups = computed(() => (quickBill.value
  ? billMenuGroups(quickBill.value, { rowActions: ledgerRowActions.value, canDocs: canWaive.value })
    .map((g) => ({ ...g, items: g.items.filter((i) => i.id !== 'reject') })) : []));
function openQuick(b, reject = false) { quickReject.value = reject; quickBill.value = b; }
function closeQuick() { quickBill.value = null; quickReject.value = false; }
// A package row has no contract to read a ledger for: it keeps opening the student drawer.
function onBillQuick(b) { if (b.class_id == null) openBillLedger(b, null); else openQuick(b); }
function onQuickMenu(id) { const b = quickBill.value; closeQuick(); if (b) onBillMenu(b, id); }
function onQuickRecord() { const b = quickBill.value; closeQuick(); if (b) openBillSheet(b); }
function onQuickDone({ action, reportId }) {
  closeQuick();
  loadAlerts();
  if (action === 'confirm') _toast.success('已確認入帳', { action: { label: '看收據', onClick: () => openReceiptByReport(reportId) } });
  else showToast('已退回這筆回報');
}
// Billing v3 step 3: 登記收款 opens the right-side payment sheet for THAT row's contract. The owing rows in list order are
// remembered when it opens, so 儲存並看下一筆未繳 follows the list as the director sees it (current filter and sort).
let recordQueue = [];
function openBillSheet(b, kind = 'record') {
  if (b.class_id == null) { openBillLedger(b, 'record'); return; }
  recordQueue = billList.value?.owingQueue?.(kind === 'record-unbilled' ? Number(b.class_id) : null) || [];
  openLedgerForStudent({ student_id: b.student_id, first_class_id: b.class_id }, { kind, classId: b.class_id });
  ledgerNavStudentId.value = null;
  ledgerSheetEntry.value = true;
}
function onSaveNext() {
  const cur = Number(ledgerStudentClassId.value);
  const owing = new Map(billRows(rows.value).filter((x) => x.kind === 'owing').map((x) => [Number(x.class_id), x]));
  const currentIndex = recordQueue.indexOf(cur);
  const after = currentIndex < 0 && ledgerInitialAction.value === 'record-unbilled' ? [] : recordQueue.slice(currentIndex + 1);
  const next = after.map((id) => owing.get(Number(id))).find(Boolean);
  if (next) { ledgerInitialAction.value = 'record'; ledgerStudentClassId.value = next.class_id; ledgerReportId.value = null; return; }
  ledgerOpen.value = false;
  showToast('已經是最後一筆未繳了');
}
function onBillAction(b, action) {
  if (action === 'renew') {
    if (!canWaive.value) return;
    const target = buildStudentsCommercialNav({ id: b.class_id, student_id: b.student_id }, { intent: 'purchase' });
    if (target.studentId && target.courseId) emit('navigate', target);
  } else if (action === 'confirm') onBillQuick(b);
  else if (action === 'record' || action === 'record-unbilled') openBillSheet(b, action);
  else if (action === 'slip') openBillSlip(b);
  else if (action === 'package-month-bill') issuePackageMonthBill(b);
  else openBillLedger(b, BILL_LEDGER_ACTION[action]);
}
// #5866: one bill for a finished month of a monthly package. The server prices it (held lessons) and says why when it refuses.
async function issuePackageMonthBill(b) {
  const period = b.src.package_month_period;
  if (!await askConfirm({ title: '開整包帳單？', message: `${b.student_name}「${b.subject}」會開成一張帳單（${b.hint}）。開好後在同一個清單登記收款。`, confirmLabel: '開帳單' })) return;
  try {
    const resp = await authedFetch(`/api/v1/course-packages/${b.package_id}/month-bill`, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ billing_period: period }),
    }, getToken());
    const json = await resp.json().catch(() => ({}));
    if (!resp.ok) { showToast(json.message || '開帳單失敗，請稍後再試。', 'error'); return; }
    showToast('帳單開好了，可以登記收款。');
    await loadAlerts({ quiet: true });
  } catch {
    showToast('開帳單失敗，請稍後再試。', 'error');
  }
}
function openBillSlip(b) {
  if (!slipAvailability({ ...b.src, id: b.class_id }, canWaive.value).ok) return;
  slipInvoiceId.value = b.src.payable_invoice_id ? Number(b.src.payable_invoice_id) : null;
  slipClassId.value = slipInvoiceId.value ? null : b.class_id;
  slipOpen.value = true;
}
const slipOpen = ref(false);
const slipClassId = ref(null);
const slipInvoiceId = ref(null);
const refundCourseId = ref(null);
function onRefundDone() {
  refundCourseId.value = null;
  showToast('已退費');
  loadAlerts();
}
function onBillMenu(b, id) {
  if (id === 'student') openBillLedger(b, null);
  else if (id === 'reject') { if (b.class_id == null) openBillLedger(b, null); else openQuick(b, true); }
  else if (id === 'sessions') openSessionDetail(b.src);
  else if (id === 'report-bill') openBillReport(b);
  else if (id === 'slip') openBillSlip(b);
  else if (id === 'refund') refundCourseId.value = b.class_id;
  else onLedgerRowAction({ kind: id, courseId: b.class_id });
}

function openBillReport(bill) {
  openCourseReport({
    branchId: bill.src.campus_id ?? props.branchId,
    studentId: bill.student_id,
    courseId: bill.class_id,
    packageId: bill.package_id,
  });
}

function openPackageCloseReport(course) {
  openCourseReport({
    ...course,
    description: '想處理共用方案中的課程結案，請總部一併核對方案其他課程、已排堂次及剩餘堂數。',
  });
}

function openCourseReport({ branchId, studentId, courseId, packageId, description }) {
  if (!canWaive.value) return;
  const courseLink = buildCourseFocusUrl(window.location.href, { branchId, studentId, courseId });
  if (!courseLink) return;
  const id = Number(packageId);
  const relatedReference = Number.isSafeInteger(id) && id > 0
    ? `${courseLink} 共用方案編號 ${id}`
    : courseLink;
  window.dispatchEvent(new CustomEvent('alltrue-open-bug-report', { detail: { relatedReference, description } }));
}

async function submitBatchReport() {
  const workflowStep = 'report';
  if (!batchPreviewOpen.value) return;
  const rows = selectedRows.value.filter((r) => (r.payment_status === 'unpaid' || r.payment_status === 'partial' || r.payment_status === 'pending_reconciliation') && hasBatchAmount(r));
  if (!rows.length) {
    showToast('請先勾選未繳課程', 'warning');
    billingWorkflowError(workflowStep, 'validation');
    return;
  }
  if (rows.length > 40) {
    showToast('一次最多 40 筆', 'warning');
    billingWorkflowError(workflowStep, 'validation');
    return;
  }
  if (!billingWorkflowStarts.has(workflowStep)) startBillingWorkflow(workflowStep);
  batchBusy.value = true;
  let responseStatus = null;
  try {
    const token = getToken();
    const resp = await authedFetch('/api/v1/payment-reports/director-record-batch', {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({
        payment_date: batchForm.value.payment_date,
        payment_method: batchForm.value.payment_method,
        note: batchForm.value.note || undefined,
        entries: rows.map((r) => ({
          student_class_id: r.id,
          amount: Number(r.payable_outstanding ?? r.payable_amount ?? 0),
          // #3875: the bill this row shows; without it the backend fallback may pick an older one.
          invoice_id: r.payable_invoice_id || undefined,
          account_last5: batchForm.value.payment_method === 'transfer' ? (batchLast5ById.value[r.id] || undefined) : undefined,
        })),
      }),
    }, token);
    responseStatus = resp.status;
    const json = await resp.json().catch(() => ({}));
    if (!resp.ok && resp.status !== 207) {
      throw new Error(humanizeApiErrorMessage(json.message || `送出失敗（${resp.status}）`));
    }
    const partial = resp.status === 207 ? summarizeBatchResults(json, rows, (r) => r.id, batchRowLabel) : null;
    showToast(partial?.text ? `${json.message}\n${partial.text}` : (json.message || `已送出，狀態改為「${REPORT_STATUS_LABELS.pending}」`), partial?.text ? 'warning' : 'success');
    batchPreviewOpen.value = false;
    // Keep the entries that did not go through selected so the director can see and retry them.
    if (partial?.failedRowIds.length) selectedIds.value = partial.failedRowIds; else clearSelection();
    loadAlerts();
    finishBillingWorkflow(workflowStep, 'completed', { result: resp.status === 207 ? 'partial' : 'ok' });
    void trackWorkflowEvent('billing', 'returned', props.branchId, { step: workflowStep, target: 'queue' });
  } catch (e) {
    showToast(e.message || '批次回報失敗', 'error');
    billingWorkflowError(workflowStep, responseStatus || e);
  } finally {
    batchBusy.value = false;
  }
}

async function submitBatchConfirm() {
  const workflowStep = 'confirm';
  if (!batchPreviewOpen.value) return;
  const rows = selectedRows.value.filter((r) => r.payment_status === 'pending_report' && r.latest_payment_report_id);
  if (!rows.length) {
    showToast(`請先勾選${REPORT_STATUS_LABELS.pending}的課程`, 'warning');
    billingWorkflowError(workflowStep, 'validation');
    return;
  }
  if (rows.length > 40) {
    showToast('一次最多 40 筆', 'warning');
    billingWorkflowError(workflowStep, 'validation');
    return;
  }
  if (!billingWorkflowStarts.has(workflowStep)) startBillingWorkflow(workflowStep);
  batchBusy.value = true;
  let responseStatus = null;
  try {
    const token = getToken();
    const resp = await authedFetch('/api/v1/payment-reports/confirm-batch', {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ ids: rows.map((r) => r.latest_payment_report_id) }),
    }, token);
    responseStatus = resp.status;
    const json = await resp.json().catch(() => ({}));
    if (!resp.ok && resp.status !== 207) {
      throw new Error(humanizeApiErrorMessage(json.message || `確認失敗（${resp.status}）`));
    }
    const partial = resp.status === 207 ? summarizeBatchResults(json, rows, (r) => r.latest_payment_report_id, batchRowLabel) : null;
    showToast(partial?.text ? `${json.message}\n${partial.text}` : (json.message || `已確認，狀態改為「${TUITION_STATUS_CONFIG.paid.label}」`), partial?.text ? 'warning' : 'success');
    batchPreviewOpen.value = false;
    if (partial?.failedRowIds.length) selectedIds.value = partial.failedRowIds; else clearSelection();
    loadAlerts();
    finishBillingWorkflow(workflowStep, 'completed', { result: resp.status === 207 ? 'partial' : 'ok' });
    void trackWorkflowEvent('billing', 'returned', props.branchId, { step: workflowStep, target: 'queue' });
  } catch (e) {
    showToast(e.message || '批次確認失敗', 'error');
    billingWorkflowError(workflowStep, responseStatus || e);
  } finally {
    batchBusy.value = false;
  }
}

// ═══ Payment Status Helpers ═══
const STATUS_CONFIG = TUITION_STATUS_CONFIG;

// #4114 (Founder Q3): `paid` by the legacy flag alone (no Payment) reads 需核對 in amber, never green 已收.
const legacyPaidOnly = (r) => r.payment_status === 'paid' && isLegacyPaidFlagOnly(r);
// #4174 review: a flag-only row has no receipt to void (the void would end in 找不到此課程的已確認核帳紀錄),
// so 撤銷 shows only when the row names a confirmed receipt.
const hasVoidableReceipt = (r) => !isLegacyPaidFlagOnly(r)
  || r.has_confirmed_receipt === true || Number(r.receipt_report_id || 0) > 0 || Number(r.report_id || 0) > 0;

function statusLabel(r) {
  const ps = r.payment_status;
  if (legacyPaidOnly(r)) return LEGACY_FLAG_UNVERIFIED_LABEL;
  if (ps && STATUS_CONFIG[ps]) return STATUS_CONFIG[ps].label;
  return r.paid ? TUITION_STATUS_CONFIG.paid.label : TUITION_STATUS_CONFIG.unpaid.label;
}

function statusClass(r) {
  const ps = r.payment_status;
  if (legacyPaidOnly(r)) return 'st-pending';
  if (ps && STATUS_CONFIG[ps]) return STATUS_CONFIG[ps].cls;
  return r.paid ? 'st-paid' : 'st-unpaid';
}

function formatCurrency(v) {
  if (v == null || isNaN(v)) return '—';
  return 'NT$ ' + Number(v).toLocaleString('zh-TW');
}

function defaultAccountingFilters() {
  const now = new Date();
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const last = new Date(y, now.getMonth() + 1, 0).getDate();
  return {
    start: `${y}-${m}-01`,
    end: `${y}-${m}-${String(last).padStart(2, '0')}`,
    student: '',
    subject: '',
    payment_method: '',
    status: 'confirmed',
  };
}

function openReceiptByReport(reportId) {
  receiptReportId.value = Number(reportId);
  receiptOpen.value = true;
}

// The guide's steps point at the student list; other tabs don't render it, and the tour drops absent targets (Codex P2 on #4889).
// The button is disabled while the list loads, since the list hides its targets until then.
async function startGuide() {
  activeAccountingTab.value = 'students';
  await nextTick();
  emit('start-guide');
}

const roster = ref(null);
function refreshActiveTab() {
  if (activeAccountingTab.value === 'roster') {
    roster.value?.reload();
  } else if (activeAccountingTab.value === 'monthly') {
    monthlyDrafts.value?.reload();
    monthlyReview.value?.reload();
  } else if (activeAccountingTab.value === 'fees') {
    feeLedger.value?.reload();
  } else if (activeAccountingTab.value === 'students') {
    loadCampusStudents();
    loadAlerts();
  } else if (activeAccountingTab.value === 'settled') {
    loadSettledCourses();
  } else {
    loadAccountingPayments();
  }
}

// ═══ Alerts ═══
const rows = ref([]);
const ledgerOpenedFromDeepLink = ref(false);
const tuitionFocusMessage = ref('');
const consumedTuitionFocusKey = ref('');

function tuitionFocusKey() {
  return `${props.initialStudentId || ''}:${props.initialCourseId || ''}`;
}

function clearTuitionFocus() {
  tuitionFocusMessage.value = '';
  consumedTuitionFocusKey.value = tuitionFocusKey();
  emit('clear-initial-context');
}

async function applyTuitionFocus() {
  const key = tuitionFocusKey();
  if (!key || key === ':' || key === consumedTuitionFocusKey.value || !rows.value.length) return;
  consumedTuitionFocusKey.value = key;
  const openedLedger = ledgerOpenedFromDeepLink.value;
  ledgerOpenedFromDeepLink.value = false;
  const row = resolveTuitionFocusRow(rows.value, {
    studentId: props.initialStudentId,
    courseId: props.initialCourseId,
  });
  if (!row) {
    tuitionFocusMessage.value = openedLedger
      ? '這門課目前沒有待處理項目，已直接打開學生帳務。'
      : '通知對象目前沒有待處理項目，請到學生清單搜尋。';
    emit('clear-initial-context');
    return;
  }
  tuitionFocusMessage.value = `已定位：${row.student_name || '指定學生'}${row.subject ? `／${row.subject}` : ''}`;
  emit('clear-initial-context');
  // The table row is gone: show the contract in the student drawer instead.
  if (!openedLedger) openLedgerForClass({ id: Number(row.id || row.student_class_id) || null });
}

const ledgerOpen = ref(false);
const ledgerStudentClassId = ref(null);
const ledgerReportId = ref(null);
const ledgerStudentId = ref(null);
const ledgerInitialAction = ref(null);
const ledgerSheetEntry = ref(false); // 登記收款 from the bill list: only the right-side form shows (the #4905 sheet), for that one contract
// Closing returns focus to the row of the student last viewed, not the one first opened.
watch(ledgerOpen, async (open) => {
  if (open || ledgerNavStudentId.value == null) return;
  const id = ledgerNavStudentId.value;
  const opener = documentLookupOpener;
  documentLookupOpener = null;
  ledgerNavStudentId.value = null;
  await nextTick();
  if (opener?.isConnected) { opener.focus(); return; }
  document.querySelector(`[data-testid^="bill-name-"][data-student="${id}"], [data-testid^="roster-name-"][data-student="${id}"]`)?.focus();
});

function openLedgerForClass(row) {
  ledgerSheetEntry.value = false;
  ledgerNavStudentId.value = null;
  ledgerInitialAction.value = null;
  ledgerStudentId.value = null;
  ledgerStudentClassId.value = row?.id || row?.student_class_id || null;
  ledgerReportId.value = null;
  ledgerOpen.value = true;
}

function openLedgerForReport(row) {
  ledgerSheetEntry.value = false;
  ledgerNavStudentId.value = null;
  ledgerInitialAction.value = null;
  ledgerStudentId.value = null;
  ledgerStudentClassId.value = row?.student_class_id || null;
  ledgerReportId.value = row?.report_id || null;
  ledgerOpen.value = true;
}

// ═══ CSV Export ═══
const csvExporting = ref(false);
async function exportBills(payload) {
  if (!payload.items.length || csvExporting.value) return;
  csvExporting.value = true;
  try {
    await exportBillsXlsx({ branchId: props.branchId, ...payload });
    showToast(`已匯出 ${payload.items.length} 筆`);
  } catch (e) {
    showToast(humanizeApiErrorMessage(e.message, '匯出失敗'), 'error');
  } finally {
    csvExporting.value = false;
  }
}

async function loadAlerts({ quiet = false } = {}) {
  loading.value = !quiet;
  error.value = '';
  try {
    const token = getToken();
    if (!token) { error.value = '請先登入'; return; }

    const params = new URLSearchParams();
    if (props.branchId != null && props.branchId !== '') {
      params.set('branch_id', String(Number(props.branchId)));
    }

    const resp = await authedFetch(`/api/v1/alerts/tuition?${params}`, {
      headers: { Accept: 'application/json' },
    }, token);
    if (!resp.ok) throw new Error(`載入失敗（${resp.status}）`);
    const json = await resp.json();
    const list = Array.isArray(json) ? json : [];

    const statusPriority = { unpaid: 0, partial: 1, pending_report: 2, pending_reconciliation: 2, monthly_due_soon: 3, renew_needed: 4, paid: 5 };
    rows.value = list.sort((a, b) => {
      const pa = statusPriority[a.payment_status] ?? 3;
      const pb = statusPriority[b.payment_status] ?? 3;
      if (pa !== pb) return pa - pb;
      const da = a.days_until_settlement ?? 999;
      const db = b.days_until_settlement ?? 999;
      return da - db;
    });
    await applyTuitionFocus();
  } catch (e) {
    error.value = humanizeApiErrorMessage(e.message, '載入失敗');
  } finally {
    loading.value = false;
  }
}

async function loadAccountingPayments() {
  accountingLoading.value = true;
  accountingError.value = '';
  receiptSelection.clear();
  try {
    const token = getToken();
    if (!token) { accountingError.value = '請先登入'; return; }

    const params = new URLSearchParams({
      start: accountingFilters.value.start,
      end: accountingFilters.value.end,
      per_page: '200',
      status: accountingFilters.value.status,
    });
    if (props.branchId != null && props.branchId !== '') params.set('branch_id', String(Number(props.branchId)));
    if (accountingFilters.value.student.trim()) params.set('student', accountingFilters.value.student.trim());
    if (accountingFilters.value.subject.trim()) params.set('subject', accountingFilters.value.subject.trim());
    if (accountingFilters.value.payment_method) params.set('payment_method', accountingFilters.value.payment_method);

    const resp = await authedFetch(`/api/v1/accounting/payments?${params}`, {
      headers: { Accept: 'application/json' },
    }, token);
    if (!resp.ok) {
      const err = await resp.json().catch(() => ({}));
      throw new Error(err.message || `載入失敗（${resp.status}）`);
    }
    const json = await resp.json();
    accountingRows.value = Array.isArray(json.data) ? json.data : [];
    accountingSummary.value = json.summary || accountingSummary.value;
  } catch (e) {
    accountingError.value = e.message || '載入失敗';
  } finally {
    accountingLoading.value = false;
  }
}

async function loadSettledCourses() {
  settledLoading.value = true;
  settledError.value = '';
  try {
    const token = getToken();
    if (!token) { settledError.value = '請先登入'; return; }
    const params = new URLSearchParams();
    if (props.branchId != null && props.branchId !== '') params.set('branch_id', String(Number(props.branchId)));
    if (accountingFilters.value.student.trim()) params.set('student', accountingFilters.value.student.trim());
    if (accountingFilters.value.subject.trim()) params.set('subject', accountingFilters.value.subject.trim());
    const resp = await authedFetch(`/api/v1/accounting/settled-courses?${params}`, {
      headers: { Accept: 'application/json' },
    }, token);
    if (!resp.ok) {
      const err = await resp.json().catch(() => ({}));
      throw new Error(err.message || `載入失敗（${resp.status}）`);
    }
    const json = await resp.json();
    settledRows.value = Array.isArray(json.data) ? json.data : [];
    settledSummary.value = json.summary || settledSummary.value;
  } catch (e) {
    settledError.value = e.message || '載入失敗';
  } finally {
    settledLoading.value = false;
  }
}

async function onLedgerChanged() {
  await Promise.all([loadAlerts(), loadAccountingPayments(), loadSettledCourses(), roster.value?.reload()]);
}

async function fetchAccountingExportRows() {
  const token = getToken();
  if (!token) throw new Error('請先登入');
  const params = new URLSearchParams({
    start: accountingFilters.value.start,
    end: accountingFilters.value.end,
    status: accountingFilters.value.status,
  });
  if (props.branchId != null && props.branchId !== '') params.set('branch_id', String(Number(props.branchId)));
  if (accountingFilters.value.student.trim()) params.set('student', accountingFilters.value.student.trim());
  if (accountingFilters.value.subject.trim()) params.set('subject', accountingFilters.value.subject.trim());
  if (accountingFilters.value.payment_method) params.set('payment_method', accountingFilters.value.payment_method);

  const resp = await authedFetch(`/api/v1/accounting/payments/export?${params}`, {
    headers: { Accept: 'application/json' },
  }, token);
  if (!resp.ok) {
    const err = await resp.json().catch(() => ({}));
    throw new Error(err.message || `匯出失敗（${resp.status}）`);
  }
  return resp.json();
}

async function exportAccountingCSV() {
  accountingExporting.value = true;
  try {
    const payload = await fetchAccountingExportRows();
    const data = payload.data || [];
    if (!data.length) {
      showToast('目前篩選條件沒有可匯出的收據流水紀錄', 'warning');
      return;
    }
    downloadAccountingCsv(data, `${accountingFilters.value.start}_${accountingFilters.value.end}`);
    showToast('已匯出 CSV');
  } catch (e) {
    showToast(e.message || 'CSV 匯出失敗', 'error');
  } finally {
    accountingExporting.value = false;
  }
}

async function exportAccountingPDF() {
  accountingExporting.value = true;
  const printWindow = window.open('', '_blank');
  if (!printWindow) {
    showToast('瀏覽器封鎖了 PDF 視窗，請允許彈出視窗後重試', 'warning');
    accountingExporting.value = false;
    return;
  }
  printWindow.opener = null;
  printWindow.document.write('<!doctype html><meta charset="utf-8"><title>收據流水紀錄報表</title><p style="font-family:sans-serif;padding:24px">正在產生收據流水紀錄報表...</p>');
  printWindow.document.close();

  try {
    const payload = await fetchAccountingExportRows();
    const data = payload.data || [];
    if (!data.length) {
      printWindow.close();
      showToast('目前篩選條件沒有可匯出的收據流水紀錄', 'warning');
      return;
    }
    if (data.length > 500) {
      printWindow.close();
      showToast('PDF 最多匯出 500 筆，請縮小日期區間或改用 CSV', 'warning');
      return;
    }
    const summary = payload.summary || {};
    const rowsHtml = data.map(r => `
      <tr>
        <td>${escapeHtml(r.receipt_no || '')}</td>
        <td>${escapeHtml(r.payment_date || '')}</td>
        <td>${escapeHtml(r.student_name || '')}</td>
        <td>${escapeHtml(formatAccountingReceiptSubject(r).primary)}</td>
        <td>${escapeHtml(formatAccountingFirstSession(r).date || formatAccountingFirstSession(r).note)}</td>
        <td class="num">${Number(r.cash_amount || 0).toLocaleString('zh-TW')}</td>
        <td class="num">${Number(r.transfer_amount || 0).toLocaleString('zh-TW')}</td>
        <td class="num">${Number(r.total_amount || 0).toLocaleString('zh-TW')}</td>
        <td>${escapeHtml(formatAccountingTagLine(r))}</td>
        <td>${escapeHtml(r.confirmed_by_name || '')}</td>
      </tr>
    `).join('');
    printWindow.document.open();
    printWindow.document.write(`
      <!doctype html>
      <html>
      <head>
        <meta charset="utf-8" />
        <title>收據流水紀錄 ${escapeHtml(accountingFilters.value.start)}_${escapeHtml(accountingFilters.value.end)}</title>
        <style>
          body { font-family: "Noto Sans TC", Arial, sans-serif; color: #1f2937; margin: 28px; }
          h1 { margin: 0; font-size: 24px; color: #14532d; }
          .subtitle { margin: 6px 0 20px; color: #6b7280; }
          .summary { display: grid; grid-template-columns: repeat(5, 1fr); gap: 10px; margin-bottom: 18px; }
          .card { border: 1px solid #d1d5db; border-radius: 12px; padding: 10px; background: #f8fafc; }
          .card strong { display: block; font-size: 18px; margin-bottom: 4px; }
          table { width: 100%; border-collapse: collapse; font-size: 12px; }
          th { background: #14532d; color: white; text-align: left; padding: 8px; }
          td { border-bottom: 1px solid #e5e7eb; padding: 7px 8px; }
          .num { text-align: right; font-variant-numeric: tabular-nums; }
          .footer { margin-top: 18px; color: #6b7280; font-size: 11px; text-align: right; }
          @media print { body { margin: 18mm; } button { display: none; } }
        </style>
      </head>
      <body>
        <h1>台北全真一對一補習班｜收據流水紀錄報表</h1>
        <div class="subtitle">區間：${escapeHtml(accountingFilters.value.start)} 至 ${escapeHtml(accountingFilters.value.end)}</div>
        <div class="summary">
          <div class="card"><strong>${summary.total_count || 0}</strong>筆數</div>
          <div class="card"><strong>NT$ ${Number(summary.cash_total || 0).toLocaleString('zh-TW')}</strong>現金</div>
          <div class="card"><strong>NT$ ${Number(summary.transfer_total || 0).toLocaleString('zh-TW')}</strong>匯款</div>
          <div class="card"><strong>NT$ ${Number(summary.grand_total || 0).toLocaleString('zh-TW')}</strong>合計</div>
          <div class="card"><strong>${summary.prepaid_count || 0}</strong>預收</div>
        </div>
        <table>
          <thead><tr><th>收據編號</th><th>繳費日期</th><th>學生</th><th>科目</th><th>第一堂課</th><th>現金</th><th>匯款</th><th>合計</th><th>標籤</th><th>核帳人</th></tr></thead>
          <tbody>${rowsHtml}</tbody>
        </table>
        <div class="footer">產生時間：${new Date().toLocaleString('zh-TW')}</div>
        <script>window.onload = () => setTimeout(() => window.print(), 250);<\/script>
      </body>
      </html>
    `);
    printWindow.document.close();
    showToast('已開啟 PDF 列印報表');
  } catch (e) {
    if (!printWindow.closed) {
      printWindow.close();
    }
    showToast(e.message || 'PDF 匯出失敗', 'error');
  } finally {
    accountingExporting.value = false;
  }
}

function escapeHtml(value) {
  return String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

// ═══ Toast ═══
const _toast = useToast();

// issue 708：改用統一 toast（useToast / AtToast）；繳費錯誤等場景全站一致。
function showToast(msg, type = 'success') {
  ({ error: _toast.error, warning: _toast.warning, success: _toast.success }[type] || _toast.success)(msg);
}

// ═══ Waive (確認不收) Dialog — director only ═══
const canWaive = computed(() => isDirectorRole(getAuthRole()));
const waiveDialogOpen = ref(false);
const waiveTarget = ref(null);
const waiveReason = ref('');
const waiveLoading = ref(false);
const waivableAmount = ref(null); // 由後端 settled-courses 的 waivable_amount 提供（與確認不收同一算法）

async function openWaiveDialog(row) {
  waiveTarget.value = row;
  waiveReason.value = '';
  waivableAmount.value = null;
  waiveDialogOpen.value = true;
  try {
    const resp = await authedFetch(`/api/v1/accounting/settled-courses?course_id=${encodeURIComponent(row.id)}`, {
      headers: { Accept: 'application/json' },
    }, getToken());
    const match = resp.ok ? ((await resp.json()).data || [])[0] : null;
    if (match) waivableAmount.value = Number(match.waivable_amount ?? 0);
    else showToast('無法取得不收金額', 'error');
  } catch (e) {
    showToast('無法取得不收金額', 'error');
  }
}

const reviewNeeds = (row, action) => reviewReasonFixes(row.review_reasons).some((r) => r.action === action);
// 帳務重整 §3: what only HQ can fix opens the in-app report, prefilled with the reasons and IDs.
const reviewAsksHq = (row) => reviewReasonFixes(row.review_reasons).some((r) => r.hq);
function askHq(row) {
  const why = reviewReasonFixes(row.review_reasons).filter((r) => r.hq).map((r) => r.label).join('、');
  window.dispatchEvent(new CustomEvent('alltrue-open-bug-report', { detail: {
    description: `學費收款「需核對：${why}」，需要總部更正或補開帳單。`,
    relatedReference: `學生ID ${row.student_id || '-'} / 課程ID ${row.student_class_id}`,
  } }));
}
async function checkReviewed(row) {
  if (!await askConfirm({ title: '已核對？', message: '確認這門課的帳都對了？標記後就不再列在待核對。', confirmLabel: '已核對' })) return;
  try {
    const resp = await authedFetch(`/api/v1/student-classes/${row.student_class_id}/payment-review/check`, {
      method: 'POST',
      headers: { Accept: 'application/json' },
    }, getToken());
    const json = await resp.json().catch(() => ({}));
    if (!resp.ok) throw new Error(json.message || `操作失敗（${resp.status}）`);
    showToast(json.message || '已標記為已核對。', 'success');
    await Promise.all([loadAlerts(), loadSettledCourses()]);
  } catch (e) {
    showToast(e.message || '操作失敗', 'error');
  }
}

async function confirmWaive() {
  const reason = waiveReason.value.trim();
  if (!waiveTarget.value || reason.length < 2 || waivableAmount.value === null) return;
  waiveLoading.value = true;
  try {
    const resp = await authedFetch(`/api/v1/accounting/courses/${waiveTarget.value.id}/waive`, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ reason, expected_amount: waivableAmount.value }),
    }, getToken());
    if (!resp.ok) {
      const err = await resp.json().catch(() => ({}));
      throw new Error(err.message || `操作失敗（${resp.status}）`);
    }
    waiveDialogOpen.value = false;
    showToast(`已改成「${WAIVED_LABEL}」，移至歷史`, 'warning');
    await Promise.all([loadAlerts(), loadSettledCourses()]);
  } catch (e) {
    showToast(e.message || `改成「${WAIVED_LABEL}」失敗`, 'error');
  } finally {
    waiveLoading.value = false;
  }
}

// F-5a1: 改成不收 / 撤銷收款 / 結案 on the drawer's contract cards. The page decides who may see them (the rules the old
// table used) and answers a click with its existing dialog and request; nothing about the money path is new.
const ledgerModal = ref(null);
const ledgerRowActions = computed(() => Object.fromEntries(rows.value.filter((r) => r?.id != null).map((r) => {
  const paidGroup = ['paid', 'renew_needed', 'monthly_due_soon'].includes(r.payment_status);
  return [Number(r.id), {
    waive: canWaive.value && r.payment_status === 'pending_reconciliation' && Boolean(r.closed_reason),
    // Issue 5721: the waive endpoint's own refusal (server WaiveGate); shown as a disabled item with this reason.
    waiveBlock: r.waive_block || '',
    void: canVoid.value && paidGroup && hasVoidableReceipt(r),
    settle: !r.package_id && (r.payment_status === 'renew_needed' || r.payment_status === 'monthly_due_soon'),
    settleBlockedReason: r.package_id ? '共用方案須整包核對，目前不能只結束其中一門課。' : '',
  }];
})));
function onLedgerRowAction({ kind, courseId }) {
  const row = rows.value.find((r) => Number(r.id) === Number(courseId));
  if (!row || !ledgerRowActions.value[Number(courseId)]?.[kind] || (kind === 'waive' && ledgerRowActions.value[Number(courseId)].waiveBlock)) return;
  if (kind === 'waive') openWaiveDialog(row);
  else if (kind === 'void') openVoidDialog(row);
  else if (kind === 'settle') openSettleDialog(row);
  // The dialog sits outside the drawer: move the keyboard into it (reason field, or the confirm button).
  nextTick(() => document.querySelector('[data-testid="tc-void-dialog"] textarea, [data-testid="tc-waive-dialog"] textarea, [data-testid="tc-settle-confirm"]')?.focus());
}

// ═══ Void Dialog ═══
const voidDialogOpen = ref(false);
const voidTarget = ref(null);
const voidReason = ref('');
const voidLoading = ref(false);

function openVoidDialog(row) {
  voidTarget.value = row;
  voidReason.value = '';
  voidDialogOpen.value = true;
}

async function confirmVoid() {
  if (!voidTarget.value || !voidReason.value.trim()) return;

  voidLoading.value = true;
  try {
    const reportId = Number(voidTarget.value.report_id || 0) || await findConfirmedReportForClass(voidTarget.value);
    if (!reportId) {
      showToast('找不到此課程的已確認核帳紀錄', 'error');
      return;
    }

    const res = await paymentActions.voidReport(reportId, voidReason.value.trim());
    if (!res.ok) throw new Error(res.message);
    voidDialogOpen.value = false;
    showToast('已撤銷收款，狀態已重置', 'warning');
    await Promise.all([loadAlerts(), loadAccountingPayments(), loadSettledCourses()]);
  } catch (e) {
    showToast(e.message || '撤銷失敗', 'error');
  } finally {
    voidLoading.value = false;
  }
}

async function findConfirmedReportForClass(row) {
  try {
    const token = getToken();
    const params = new URLSearchParams({ student_class_id: String(row.id), status: 'confirmed' });
    if (props.branchId != null && props.branchId !== '')
      params.set('branch_id', String(Number(props.branchId)));
    const resp = await authedFetch(`/api/v1/payment-reports?${params}`, {
      headers: { Accept: 'application/json' },
    }, token);
    if (!resp.ok) return null;
    const match = ((await resp.json()).data || [])[0];
    return match?.id || null;
  } catch {
    return null;
  }
}

// ═══ Receipt ═══
const receiptOpen = ref(false);
const receiptReportId = ref(null);

// ═══ Settle (Close) ═══
const settleDialogOpen = ref(false);
const settleTarget = ref(null);
const settleLoading = ref(null);
const settleSummary = computed(() => formatTuitionSettleSummary(settleTarget.value || {}));
const settleNewerHint = computed(() => formatTuitionNewerCourseHint(settleTarget.value || {}));
const settleTargetStillOwesSessions = computed(() => Number(settleTarget.value?.remaining_sessions ?? 0) > 0);
// The drawer shows the money state, so it rereads after one of those dialogs closes (done or cancelled).
watch([waiveDialogOpen, voidDialogOpen, settleDialogOpen], (now, before) => {
  if (!ledgerOpen.value || !now.some((open, i) => !open && before[i])) return;
  ledgerModal.value?.reload();
  ledgerModal.value?.focus(); // keyboard goes back to the drawer, where Esc and Tab work again
});

function openSettleDialog(row) {
  settleTarget.value = row;
  settleDialogOpen.value = true;
}

async function confirmSettle() {
  if (!settleTarget.value) return;
  const row = settleTarget.value;
  const remaining = Math.max(0, Number(row.remaining_sessions ?? 0));
  settleLoading.value = row.id;
  try {
    const token = getToken();
    const resp = await authedFetch(`/api/v1/student-classes/${row.id}/pause`, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action: 'pause',
        reason: 'settled',
        ...(remaining > 0 ? { forfeit_remaining: true } : {}),
      }),
    }, token);
    if (!resp.ok) {
      const err = await resp.json().catch(() => ({}));
      throw new Error(err.message || `結案失敗（${resp.status}）`);
    }
    settleDialogOpen.value = false;
    rows.value = rows.value.filter(r => r.id !== row.id);
    showToast(`已結案：${row.student_name} ${row.subject}`);
  } catch (e) {
    showToast(e.message || '結案失敗，請重試', 'error');
  } finally {
    settleLoading.value = null;
  }
}

// ═══ Session Detail Modal ═══
const sessionDetailOpen = ref(false);
const sessionDetailRow = ref(null);
const sessionDetailList = ref([]);
const sessionDetailLoading = ref(false);

const SESSION_STATUS_LABELS = {
  attended:  '已上課',
  completed: '已上課',
  late:      '遲到',
  leave:     '請假',
  absent:    '未到',
  scheduled: '待上課',
  cancelled: '已取消',
};

function sessionStatusLabel(s) {
  return SESSION_STATUS_LABELS[s] || s;
}

function sessionRowClass(s) {
  if (['attended', 'completed', 'late'].includes(s)) return 'srow-attended';
  if (s === 'absent') return 'srow-absent';
  if (s === 'cancelled') return 'srow-cancelled';
  return '';
}

const sessionDetailAttended = computed(() =>
  sessionDetailList.value.filter(s => ['attended', 'completed', 'late'].includes(s.status)).length
);

async function openSessionDetail(row) {
  sessionDetailRow.value = row;
  sessionDetailList.value = [];
  sessionDetailLoading.value = true;
  sessionDetailOpen.value = true;
  try {
    const token = getToken();
    const params = new URLSearchParams({ student_class_id: String(row.id), per_page: '200' });
    const resp = await authedFetch(`/api/v1/class-sessions?${params}`, {
      headers: { Accept: 'application/json' },
    }, token);
    if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
    const data = await resp.json();
    const rows = (data.data ?? data) || [];
    sessionDetailList.value = [...rows].sort((a, b) => {
      const d = (b.session_date || '').localeCompare(a.session_date || '');
      return d !== 0 ? d : (b.start_time || '').localeCompare(a.start_time || '');
    });
  } catch {
    showToast('載入上課紀錄失敗，請重試', 'error');
    sessionDetailOpen.value = false;
  } finally {
    sessionDetailLoading.value = false;
  }
}

// ═══ Watchers ═══
watch(() => props.branchId, () => {
  if (activeAccountingTab.value !== 'students') loadCampusStudents();
  refreshActiveTab();
}, { flush: 'post' });

// The old 待處理 table is unreachable: deep links to one of its filters land on the matching chip of the student list.
const LIST_FILTER_FOR_TAB = { pending: 'confirm', pending_report: 'confirm', unpaid: 'todo', pending_reconciliation: 'todo', amount_review: 'review', renewal: 'issue', all: 'todo' };
watch(() => props.initialTab, (tab) => {
  if (!tab) return;
  if (LIST_FILTER_FOR_TAB[tab]) {
    activeAccountingTab.value = 'students';
    listFilter.value = { key: LIST_FILTER_FOR_TAB[tab] };
  } else if (tab === 'monthly' || tab === 'monthly-review' || tab === 'monthly-drafts') {
    activeAccountingTab.value = 'monthly';
  } else if (tab === 'receipts' || tab === 'payments') {
    activeAccountingTab.value = 'payments';
  } else if (tab === 'settled') {
    activeAccountingTab.value = 'settled';
  } else if (tab === 'roster') {
    activeAccountingTab.value = 'roster';
  } else if (tab === 'ledger') {
    activeAccountingTab.value = 'students';
    listFilter.value = { key: 'todo' };
    const courseId = normalizeNavigationId(props.initialCourseId);
    if (courseId) {
      ledgerOpenedFromDeepLink.value = true;
      ledgerStudentClassId.value = courseId;
      ledgerInitialAction.value = null;
      ledgerReportId.value = null;
      ledgerSheetEntry.value = false;
      ledgerOpen.value = true;
    }
  }
  emit('clear-initial-tab');
}, { immediate: true });

watch(() => [props.initialStudentId, props.initialCourseId, rows.value.length], () => {
  if (!props.initialStudentId && !props.initialCourseId) consumedTuitionFocusKey.value = '';
  applyTuitionFocus();
}, { immediate: true });

watch(activeAccountingTab, (tab) => {
  if (tab === 'monthly' || tab === 'fees' || tab === 'roster') return;
  if (tab === 'students') {
    if (!rows.value.length) loadAlerts();
  } else if (tab === 'settled') {
    loadSettledCourses();
  } else {
    loadAccountingPayments();
  }
}, { flush: 'post' });

// Kept alive by App.vue: on coming back, refresh the student list in the background (no spinner, rows stay).
let activatedOnce = false;
onActivated(() => {
  if (activatedOnce && activeAccountingTab.value === 'students') {
    loadCampusStudents();
    loadAlerts({ quiet: true });
  }
  activatedOnce = true;
});

loadAlerts();
loadCampusStudents();
if (activeAccountingTab.value === 'payments') loadAccountingPayments();
</script>

<style scoped>
.tc-row--focused > td { background: var(--ds-primary-wash, rgba(37, 99, 235, .08)); box-shadow: inset 0 2px 0 var(--ds-cta), inset 0 -2px 0 var(--ds-cta); }
</style>

<style scoped>
/* ─── Page ─── */
.tc-page__body {
  background: var(--card-bg);
  border-radius: 14px;
  padding: 24px;
  box-shadow: 0 1px 4px rgba(0,0,0,0.06);
  min-width: 0;
  max-width: 100%;
}
.tc-page button,
.tc-page input:not([type="checkbox"]),
.tc-page select,
.tc-page textarea {
  min-height: 44px;
}
.tc-page input[type="checkbox"] { min-height: 20px; min-width: 20px; }
.tc-page :deep(.at-btn) { min-height: 44px; }
.tc-page :deep(.at-inline-alert) { flex-wrap: wrap; }
.tc-page :deep(.at-inline-alert__action) { margin-left: auto; }
.tc-process-disclosure,
.tc-summary-disclosure {
  margin-bottom: 16px;
  border: 1px solid var(--ds-hairline);
  border-radius: 10px;
  background: var(--ds-canvas-soft);
}
.tc-process-disclosure summary,
.tc-summary-disclosure summary {
  display: grid;
  grid-template-columns: auto auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 8px;
  min-height: 44px;
  padding: 0 13px;
  color: var(--ds-ink-secondary);
  font-size: 12px;
  font-weight: 800;
  cursor: pointer;
  list-style: none;
}
.tc-process-disclosure summary::-webkit-details-marker,
.tc-summary-disclosure summary::-webkit-details-marker { display: none; }
.tc-process-disclosure summary > .material-symbols-outlined,
.tc-summary-disclosure summary > .material-symbols-outlined { color: var(--ds-ink-mute); font-size: 18px; }
.tc-process-disclosure summary > .material-symbols-outlined:last-child,
.tc-summary-disclosure summary > .material-symbols-outlined:last-child { transition: transform 160ms ease; }
.tc-process-disclosure[open] summary > .material-symbols-outlined:last-child,
.tc-summary-disclosure[open] summary > .material-symbols-outlined:last-child { transform: rotate(180deg); }
.tc-process-disclosure summary:focus-visible,
.tc-summary-disclosure summary:focus-visible { outline: 3px solid var(--ds-info-wash); outline-offset: 2px; border-radius: 5px; }
.tc-process-disclosure__title,
.tc-summary-disclosure summary > span:first-child { color: var(--ds-ink); }
.tc-process-disclosure__hint,
.tc-summary-disclosure__hint { overflow: hidden; color: var(--ds-ink-mute); font-size: 11px; font-weight: 500; text-overflow: ellipsis; white-space: nowrap; }
.tc-process-disclosure > .operations-quick-start { margin: 0 12px 12px; }
.tc-summary-disclosure { margin-top: 4px; margin-bottom: 10px; }
.tc-summary-disclosure .tc-summary { margin: 0; padding: 0 10px 10px; }

/* ─── Accounting center tabs ─── */
.acct-panel {
  display: flex;
  flex-direction: column;
  gap: 16px;
}
.acct-filter-card {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 14px;
  border: 1px solid var(--border);
  border-radius: 12px;
  background: var(--bg);
}
.acct-filter-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(120px, 1fr));
  gap: 10px;
}
.acct-filter-grid label {
  display: flex;
  flex-direction: column;
  gap: 5px;
  font-size: 12px;
  font-weight: 700;
  color: var(--text-light);
}
.acct-filter-grid input,
.acct-filter-grid select {
  min-height: 38px;
  border: 1px solid var(--border);
  border-radius: 8px;
  padding: 0 10px;
  background: var(--card-bg);
  color: var(--text);
  font: inherit;
}
.acct-more-filters { margin-top: 8px; }
.acct-more-filters > summary { cursor: pointer; font-size: var(--ds-font-size-md); min-height: 44px; display: inline-flex; align-items: center; gap: 6px; }
.acct-more-filters__count { background: var(--ds-ink-mute); color: var(--ds-canvas); border-radius: var(--ds-radius-pill); padding: 0 6px; font-size: var(--ds-font-size-sm); }
.acct-warn { color: var(--ds-danger-text); }
.acct-filter-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  flex-wrap: wrap;
}
.acct-chip {
  display: inline-flex;
  align-items: center;
  padding: 3px 8px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 700;
  margin-right: 4px;
}
.acct-chip--prepaid {
  background: var(--ds-info-wash);
  color: var(--ds-info);
}
.acct-chip--backfill {
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
}
.acct-chip--pending {
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
}
.acct-chip--type {
  background: var(--ds-primary-wash);
  color: var(--ds-on-brand);
}
.acct-sub {
  font-size: 11px;
  color: var(--ds-ink-mute);
  margin-top: 2px;
  max-width: 220px;
  line-height: 1.35;
}
.acct-sub--note {
  white-space: normal;
  overflow-wrap: anywhere;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}
.acct-primary { font-weight: 600; }
.acct-col-check { width: 32px; text-align: center; }
.acct-th-sortable { cursor: pointer; user-select: none; white-space: nowrap; }
.acct-th-sortable:hover { color: var(--ds-ink); }
.acct-sort-arrow { font-size: 10px; margin-left: 3px; }
.acct-row-clickable { cursor: pointer; }
.acct-row-clickable:hover { background: var(--ds-canvas-soft); }
.acct-row-selected { background: var(--ds-primary-wash); }
.acct-bulkbar {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 12px;
  margin-bottom: 8px;
  border-radius: 8px;
  background: var(--ds-primary-wash);
  font-size: 13px;
  font-weight: 600;
}
.acct-table .tc-btn {
  white-space: nowrap;
}

/* Keep the dense accounting surface inside its flex parent at tablet widths. */
@media (max-width: 1100px) {
  .acct-filter-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}

/* ─── Summary cards ─── */
.tc-summary {
  display: flex;
  gap: 10px;
  margin-bottom: 10px;
  flex-wrap: wrap;
}
.tc-summary--strip {
  gap: 6px;
  margin-bottom: 8px;
}
.tc-summary--strip .tc-card {
  padding: 6px 12px;
  border-radius: 8px;
}
.tc-summary--strip .tc-card-num {
  font-size: 16px;
}
.tc-summary--strip .tc-card-label {
  font-size: 12px;
}
.tc-summary--strip .tc-card--outstanding .tc-card-num,
.tc-summary--strip .tc-card--success .tc-card-num,
.tc-summary--strip .tc-card--info .tc-card-num {
  font-size: 15px;
}
.tc-summary--strip .tc-rate {
  display: inline;
  margin-left: 4px;
  margin-top: 0;
}
.tc-summary-note {
  margin: 0 0 18px;
  color: var(--text-light);
  font-size: 13px;
  line-height: 1.5;
}
.tc-card {
  display: flex;
  align-items: baseline;
  gap: 6px;
  padding: 10px 16px;
  border-radius: 10px;
  border: 1px solid var(--border);
}
.tc-card-num {
  font-size: 22px;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  line-height: 1;
}
.tc-card-label {
  font-size: 13px;
  color: var(--text-light);
}
/* 金流彙總卡：依設計系統用 semantic wash 底 + 中性 hairline 邊 + semantic 數字色（§3/§6）。 */
.tc-card--total { background: var(--bg); }
.tc-card--total .tc-card-num { color: var(--text); }
.tc-card--danger { background: var(--ds-danger-wash); border-color: var(--ds-hairline); }
.tc-card--danger .tc-card-num { color: var(--ds-danger); }
.tc-card--success { background: var(--ds-success-wash); border-color: var(--ds-hairline); }
.tc-card--success .tc-card-num { color: var(--ds-success); font-size: 18px; }
.tc-card--info { background: var(--ds-info-wash); border-color: var(--ds-hairline); }
.tc-card--info .tc-card-num { color: var(--ds-info); font-size: 18px; }
.tc-card--warn { background: var(--ds-warning-wash); border-color: var(--ds-hairline); }
.tc-card--warn .tc-card-num { color: var(--ds-warning); }
.tc-card--overdue { background: var(--ds-danger-wash); border-color: var(--ds-hairline); }
.tc-card--overdue .tc-card-num { color: var(--ds-danger); }
.tc-card-sub { font-size: 12px; color: var(--ds-danger); font-weight: 500; margin-left: 2px; }
.tc-card--outstanding { background: var(--ds-danger-wash); border-color: var(--ds-hairline); }
.tc-card--outstanding .tc-card-num { color: var(--ds-danger); font-size: 18px; }
.tc-rate { display: block; font-size: 12px; font-weight: 600; margin-top: 2px; }

/* ─── Skeleton ─── */
.tc-card--skeleton {
  background: var(--bg);
  border-color: var(--border);
}
.skel {
  display: inline-block;
  background: linear-gradient(90deg, var(--ds-hairline) 25%, var(--ds-canvas-soft) 50%, var(--ds-hairline) 75%);
  background-size: 200% 100%;
  animation: shimmer 1.5s ease infinite;
  border-radius: 4px;
}
.skel-num { width: 36px; height: 24px; }
.skel-label { width: 48px; height: 14px; }
.skel-th { width: 56px; height: 12px; }
.skel-cell { height: 16px; display: block; }
@keyframes shimmer { 0% { background-position: 200% 0; } 100% { background-position: -200% 0; } }

/* ─── States ─── */
.tc-inline-loading {
  display: flex;
  align-items: center;
  gap: 4px;
  font-size: 13px;
  color: var(--text-light);
}
.spin { animation: rotate 1s linear infinite; }
@keyframes rotate { to { transform: rotate(360deg); } }

.tc-error {
  display: flex;
  align-items: center;
  gap: 8px;
  color: var(--danger);
  padding: 14px 16px;
  background: var(--ds-danger-wash);
  border-radius: 10px;
  font-size: 14px;
}
.tc-empty {
  text-align: center;
  padding: 56px 0;
  color: var(--text-light);
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
}
.tc-empty p { margin: 0; font-size: 14px; }

.tc-action-queue {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin: 14px 0 2px;
  padding: 11px 14px;
  border: 1px solid var(--border);
  border-left: 3px solid var(--primary);
  border-radius: 8px;
  background: var(--bg);
  font-size: 13px;
}
.tc-action-queue > div { display: grid; gap: 2px; }
.tc-action-queue strong { color: var(--text); }
.tc-action-queue span { color: var(--text-light); font-size: 12px; }
.tc-queue-link { border: 0; background: transparent; color: var(--ds-primary-text); font: inherit; font-weight: 700; cursor: pointer; white-space: nowrap; }

.tc-cta-btn {
  padding: 8px 20px;
  border-radius: 8px;
  border: 1px solid var(--primary);
  background: var(--primary);
  color: var(--ds-on-primary);
  font-size: 13px;
  font-weight: 500;
  cursor: pointer;
  font-family: inherit;
  transition: all 0.15s;
}
.tc-cta-btn:hover { opacity: 0.9; }
.tc-cta-btn--ghost {
  background: transparent;
  color: var(--ds-primary-text);
}
.tc-cta-btn--ghost:hover {
  background: rgba(37,99,235,0.05);
}

/* ─── Tabs ─── */
.tc-tabs {
  display: flex;
  gap: 0;
  margin-top: 16px;
  margin-bottom: 12px;
  border-bottom: 1px solid var(--border);
  overflow-x: auto;
  white-space: nowrap;
  -webkit-overflow-scrolling: touch;
}
.tc-tab {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 10px 16px;
  border: none;
  background: none;
  font-size: 14px;
  font-weight: 600;
  color: var(--text-light);
  cursor: pointer;
  border-bottom: 2px solid transparent;
  transition: all 0.15s;
  font-family: inherit;
  min-height: 44px;
}
.tc-tab:hover { color: var(--text); background: var(--bg); }
.tc-tab--active {
  color: var(--ds-on-brand);
  border-bottom-color: var(--primary);
  background: var(--primary-light, rgba(37,99,235,0.06));
}
.tc-tab-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 20px;
  height: 20px;
  padding: 0 6px;
  border-radius: 10px;
  font-size: 11px;
  font-weight: 700;
  background: var(--bg);
  color: var(--text-light);
}
.tc-tab--active .tc-tab-badge { background: var(--primary); color: var(--ds-on-primary); }
.tc-batch-help { color: var(--text-light); font-size: 12px; }

/* ─── Search toolbar ─── */
.tc-toolbar {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 16px;
  flex-wrap: wrap;
}
.tc-search-wrap {
  position: relative;
  display: flex;
  align-items: center;
  width: 260px;
}
.tc-search-icon {
  position: absolute;
  left: 10px;
  font-size: 18px;
  color: var(--text-light);
  pointer-events: none;
}
.tc-search-input {
  width: 100%;
  padding: 8px 32px 8px 36px;
  border: 1px solid var(--border);
  border-radius: 8px;
  font-size: 14px;
  font-family: inherit;
  background: var(--bg);
  color: var(--text);
  transition: border-color 0.15s, box-shadow 0.15s;
  outline: none;
}
.tc-search-input:focus {
  border-color: var(--primary-light);
  box-shadow: 0 0 0 3px rgba(37,99,235,0.08);
}
.tc-search-clear {
  position: absolute;
  right: 6px;
  background: none;
  border: none;
  cursor: pointer;
  color: var(--text-light);
  display: flex;
  align-items: center;
  padding: 2px;
}
.tc-search-clear:hover { color: var(--text); }
.tc-search-hint {
  font-size: 13px;
  color: var(--text-light);
}

/* ─── Table ─── */
.tc-table-wrap {
  overflow-x: auto;
  margin: 0 -4px;
  min-width: 0;
}
.tc-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
}
.tc-table thead tr {
  background: var(--bg);
}
.tc-table th {
  text-align: left;
  font-size: 12px;
  font-weight: 600;
  color: var(--text-light);
  padding: 10px 12px;
  border-bottom: 1px solid var(--border);
  white-space: nowrap;
  text-transform: uppercase;
  letter-spacing: 0.03em;
}
.tc-table th:first-child { border-radius: 8px 0 0 0; }
.tc-table th:last-child { border-radius: 0 8px 0 0; }
.tc-table td {
  padding: 12px 12px;
  border-bottom: 1px solid var(--border);
  font-size: 14px;
  vertical-align: middle;
  white-space: nowrap;
}
.tc-table tbody tr {
  transition: background 0.1s;
}
.tc-table tbody tr:hover {
  background: rgba(0,0,0,0.015);
}
.tc-table tbody tr:last-child td {
  border-bottom: none;
}

/* Keep high-frequency accounting actions reachable when a dense table needs
 * horizontal scrolling at tablet/desktop widths. Mobile widths use the card
 * layout below, so the sticky treatment is intentionally limited to tables. */
@media (min-width: 769px) {
  .tc-table th:last-child,
  .tc-table td:last-child {
    position: sticky;
    right: 0;
    z-index: 1;
    background: var(--card-bg);
    box-shadow: -8px 0 12px -12px rgba(15, 23, 42, 0.75);
  }
  .tc-table thead th:last-child {
    z-index: 2;
    background: var(--bg);
  }
  .tc-table tbody tr:hover td:last-child { background: var(--ds-canvas-soft); }
  .tc-table tbody tr.tc-row--focused td:last-child,
  .tc-table tbody tr.acct-row-selected td:last-child { background: var(--ds-primary-wash); }
  /* In-App 339: retain every action in its existing order without letting the
   * sticky receivables cell cover most of the readable data area. */
  .tc-table:not(.acct-table) .tc-actions {
    flex-wrap: wrap;
    width: max-content;
    max-width: min(18rem, 32vw);
  }
}

.tc-th-sort {
  cursor: pointer;
  user-select: none;
  transition: background 0.15s;
}
.tc-th-sort:hover { background: var(--bg); }
.tc-sort-arrow {
  font-size: 10px;
  margin-left: 3px;
  transition: opacity 0.15s;
}

.tc-toolbar-right {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-left: auto;
}

.tc-btn--csv {
  color: var(--text);
  font-weight: 500;
}
.tc-btn--csv:hover:not(:disabled) { background: var(--bg); border-color: var(--primary-light); color: var(--ds-primary-text); }
.tc-btn--csv:disabled { opacity: 0.5; cursor: not-allowed; }

.tc-btn--batch {
  color: var(--ds-primary-text);
  font-weight: 600;
}
.tc-btn--batch:hover { background: var(--primary-light, rgba(37,99,235,0.08)); border-color: var(--primary); color: var(--ds-on-brand); }

.tc-cell-name { font-weight: 500; }
.tc-col-check {
  width: 36px;
  text-align: center;
  vertical-align: middle;
}
.tc-last5-input {
  display: block;
  margin-top: 4px;
  width: 72px;
  font-size: 12px;
  padding: 2px 6px;
  border: 1px solid var(--border);
  border-radius: 4px;
  background: var(--ds-canvas);
  color: var(--ds-ink);
}
.tc-batch-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: 10px;
  margin: 0 0 12px;
  padding: 10px 12px;
  border: 1px solid var(--border);
  border-radius: 8px;
  background: var(--ds-canvas-soft, var(--bg));
}
.tc-batch-bar--sticky {
  position: sticky;
  top: 0;
  z-index: 6;
  box-shadow: 0 6px 16px rgba(15, 23, 42, 0.06);
}
.tc-batch-count {
  font-size: 13px;
  font-weight: 600;
  color: var(--ds-ink);
  margin-right: 4px;
}
.tc-batch-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 11px;
  font-weight: 600;
  color: var(--text-light);
}
.tc-batch-field input,
.tc-batch-field select {
  font-size: 13px;
  font-weight: 500;
  color: var(--ds-ink);
  padding: 4px 8px;
  border: 1px solid var(--border);
  border-radius: 6px;
  background: var(--ds-canvas);
}
.tc-batch-note { min-width: 160px; flex: 1; }

.tc-col-mode { width: 60px; text-align: center; }
.tc-course-ref { display: block; margin-top: 2px; color: var(--ds-ink-mute); font-size: 11px; white-space: nowrap; }
.tc-col-currency { width: 90px; text-align: right; font-variant-numeric: tabular-nums; font-size: 13px; }
.tc-col-date { white-space: nowrap; }
.tc-col-sessions { white-space: nowrap; min-width: 7rem; }
.tc-col-actions { width: 1%; white-space: nowrap; }

.row-paid { opacity: 0.55; }
.row-paid:hover { opacity: 0.75; }

.tc-outstanding-warn { color: var(--ds-danger); font-weight: 600; }
.tc-amount-warning {
  display: inline-block;
  margin-top: 3px;
  color: var(--ds-warning);
  font-size: 11px;
  font-weight: 600;
  white-space: nowrap;
}
.tc-payable-pending { color: var(--ds-warning); font-weight: 600; }
.tc-payable-estimate,
.tc-billing-period { display: block; margin-top: 3px; color: var(--ds-ink-mute); font-size: 11px; white-space: nowrap; }

/* ─── Tags ─── */
.mode-tag {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
}
.mode-tag.count { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.mode-tag.date { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }

.status-tag {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 3px 10px;
  border-radius: 20px;
  font-size: 12px;
  font-weight: 600;
  white-space: nowrap;
}
.st-unpaid { background: var(--ds-danger-wash); color: var(--ds-danger); }
.st-partial { background: var(--ds-warning-wash); color: var(--ds-warning); }
.st-pending { background: var(--ds-warning-wash); color: var(--ds-warning); }
.st-pending::before {
  content: '';
  width: 6px; height: 6px;
  border-radius: 50%;
  background: var(--ds-warning);
  animation: blink 1.2s ease infinite;
}
@keyframes blink { 0%, 100% { opacity: 1; } 50% { opacity: 0.3; } }
.st-paid { background: var(--ds-success-wash); color: var(--ds-success); }
.st-renew { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.st-monthly { background: var(--ds-warning-wash); color: var(--ds-warning); }

.overdue-tag {
  display: inline-block;
  margin-left: 4px;
  padding: 1px 6px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
  background: var(--ds-danger-wash);
  color: var(--ds-danger);
}
.soon-tag {
  display: inline-block;
  margin-left: 4px;
  padding: 1px 6px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
}

.text-light { color: var(--text-light); }
.paid-date { color: var(--ds-success); font-size: 13px; cursor: help; border-bottom: 1px dotted var(--ds-success); }

/* ─── Action buttons ─── */
.tc-actions {
  display: flex;
  gap: 6px;
  align-items: center;
}
.tc-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 5px 10px;
  border: 1px solid var(--border);
  background: var(--card-bg);
  border-radius: 7px;
  cursor: pointer;
  font-size: 12px;
  font-weight: 500;
  transition: all 0.15s;
  font-family: inherit;
  white-space: nowrap;
}
.tc-btn:disabled { opacity: 0.5; cursor: not-allowed; }
.tc-btn .material-symbols-outlined { font-size: 15px; }

.tc-btn--slip { color: var(--ds-primary-text); }
.tc-btn--slip:hover:not(:disabled) { background: var(--ds-canvas-soft); border-color: var(--ds-hairline); }

.tc-btn--confirm { color: var(--ds-success); }
.tc-btn--confirm:hover:not(:disabled) { background: var(--ds-success-wash); border-color: var(--ds-hairline); }

.tc-btn--receipt { color: var(--ds-success); }
.tc-btn--receipt:hover:not(:disabled) { background: var(--ds-success-wash); border-color: var(--ds-hairline); }

.tc-btn--ledger { color: var(--ds-ink); }
.tc-btn--ledger:hover:not(:disabled) { background: var(--ds-canvas-soft); border-color: var(--ds-hairline); }

.tc-btn--reject { color: var(--ds-danger); }
.tc-btn--reject:hover:not(:disabled) { background: var(--ds-danger-wash); border-color: var(--ds-hairline); }

.tc-btn--void { color: var(--ds-warning); }
.tc-btn--void:hover:not(:disabled) { background: var(--ds-warning-wash); border-color: var(--ds-hairline); }

.tc-btn--ghost {
  background: transparent;
  border-color: var(--border);
  color: var(--text);
}
.tc-btn--ghost:hover:not(:disabled) { background: var(--bg); }

.tc-btn--danger {
  background: var(--ds-danger);
  border-color: var(--ds-danger);
  color: var(--ds-on-primary);
}
.tc-btn--danger:hover:not(:disabled) { background: var(--ds-danger); }
.tc-btn--danger:disabled { background: var(--ds-hairline); border-color: var(--ds-hairline); }

.tc-renew-hint {
  font-size: 12px;
  color: var(--text-light);
  margin-left: 2px;
}

.tc-newer-badge {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
  background: var(--ds-success-wash);
  color: var(--ds-success);
  cursor: help;
  white-space: nowrap;
}

.tc-overlap-badge {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
  cursor: help;
  white-space: nowrap;
}

.tc-btn--settle { color: var(--ds-ink-mute); }
.tc-btn--settle:hover:not(:disabled) { background: var(--ds-canvas-soft); border-color: var(--ds-hairline); }

.tc-btn--primary {
  background: var(--primary);
  border-color: var(--primary);
  color: var(--ds-on-primary);
}
.tc-btn--primary:hover:not(:disabled) { opacity: 0.9; }
.tc-btn--primary:disabled { opacity: 0.5; }

.tc-settle-newer-info,
.tc-settle-warn-info {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 10px 12px;
  border-radius: 8px;
  font-size: 13px;
  margin-bottom: 16px;
  line-height: 1.5;
}
.tc-settle-newer-info {
  background: var(--ds-success-wash);
  border: 1px solid var(--ds-hairline);
  color: var(--ds-success);
}
.tc-settle-warn-info {
  background: var(--ds-warning-wash);
  border: 1px solid var(--ds-hairline);
  color: var(--ds-warning);
}

/* ─── Void Dialog ─── */
.tc-overlay {
  position: fixed;
  inset: 0;
  background: rgba(0,0,0,0.4);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 10000;
  padding: 16px;
}
.tc-dialog {
  background: var(--card-bg);
  border-radius: 14px;
  padding: 24px;
  width: 100%;
  max-width: 440px;
  box-shadow: 0 20px 60px rgba(0,0,0,0.2);
}
.tc-dialog--batch-preview { max-width: 600px; }
.tc-batch-preview-summary {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px;
  margin: 0 0 12px;
}
.tc-batch-preview-summary > div {
  display: flex;
  flex-direction: column;
  gap: 3px;
  padding: 10px 12px;
  border: 1px solid var(--ds-hairline);
  border-radius: 8px;
  background: var(--ds-canvas-soft, var(--bg));
}
.tc-batch-preview-summary strong { color: var(--ds-ink); font-size: 16px; font-variant-numeric: tabular-nums; }
.tc-batch-preview-summary span { color: var(--ds-ink-mute); font-size: 11px; }
.tc-batch-preview-list {
  display: grid;
  gap: 1px;
  max-height: 280px;
  overflow-y: auto;
  padding: 1px;
  border: 1px solid var(--ds-hairline);
  border-radius: 8px;
  background: var(--ds-hairline);
}
.tc-batch-preview-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 9px 11px;
  background: var(--card-bg);
}
.tc-batch-preview-row > div:first-child { min-width: 0; }
.tc-batch-preview-row strong,
.tc-batch-preview-row span { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tc-batch-preview-row > div:first-child span { margin-top: 2px; color: var(--ds-ink-mute); font-size: 11px; }
.tc-batch-preview-row__amount { display: flex; align-items: center; flex-shrink: 0; gap: 8px; }
.tc-batch-preview-row__amount > strong { color: var(--ds-ink); font-size: 13px; font-variant-numeric: tabular-nums; }
.tc-batch-preview-note {
  display: flex;
  align-items: flex-start;
  gap: 6px;
  margin-top: 12px;
  padding: 9px 11px;
  border-radius: 8px;
  background: var(--ds-warning-wash, var(--bg));
  color: var(--ds-ink-secondary);
  font-size: 12px;
  line-height: 1.5;
}
.tc-batch-preview-note .material-symbols-outlined { flex-shrink: 0; color: var(--ds-warning); font-size: 17px; }
.tc-dialog-title {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0 0 8px;
  font-size: 16px;
}
.tc-dialog-desc {
  margin: 0 0 12px;
  font-size: 13px;
  color: var(--text-light);
  line-height: 1.5;
}
.tc-dialog-info {
  padding: 8px 12px;
  background: var(--bg);
  border-radius: 8px;
  font-size: 13px;
  font-weight: 500;
  margin-bottom: 12px;
}
.tc-dialog-info small {
  display: block;
  margin-top: 4px;
  color: var(--text-light);
  font-weight: 400;
}
.tc-tech-id {
  margin-top: 2px;
  font-size: 11px;
  color: var(--text-light);
  font-weight: 400;
}
.tc-dialog-label {
  display: block;
  font-size: 13px;
  font-weight: 500;
  margin-bottom: 6px;
  color: var(--text);
}
.tc-dialog-textarea {
  width: 100%;
  padding: 10px 12px;
  border: 1px solid var(--border);
  border-radius: 8px;
  font-size: 14px;
  font-family: inherit;
  resize: vertical;
  min-height: 72px;
  outline: none;
  background: var(--bg);
  color: var(--text);
  box-sizing: border-box;
}
.tc-dialog-textarea:focus {
  border-color: var(--primary-light);
  box-shadow: 0 0 0 3px rgba(37,99,235,0.08);
}
.tc-dialog-charcount {
  text-align: right;
  font-size: 11px;
  color: var(--text-light);
  margin-top: 4px;
  margin-bottom: 16px;
}
.tc-dialog-btns {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

/* ─── Sessions link ─── */
.tc-sessions-link {
  background: none;
  border: none;
  padding: 0;
  color: var(--ds-primary-text);
  font-size: inherit;
  cursor: pointer;
  text-decoration: underline dotted;
  text-underline-offset: 3px;
}
.tc-sessions-link:hover { color: var(--ds-ink-mute); }

/* ─── Session Detail Dialog ─── */
.tc-dialog-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 12px; }
.tc-dialog-close { background: none; border: none; cursor: pointer; color: var(--text-light); display: flex; align-items: center; padding: 2px; border-radius: 6px; }
.tc-dialog-close:hover { color: var(--text); background: var(--ds-canvas-soft); }
@media (max-width: 560px) {
  .tc-dialog--batch-preview { padding: 18px; }
  .tc-batch-preview-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .tc-batch-preview-summary > div:last-child { grid-column: 1 / -1; }
  .tc-batch-preview-row { align-items: flex-start; flex-direction: column; gap: 6px; }
  .tc-batch-preview-row__amount { width: 100%; justify-content: space-between; }
}
.tc-session-summary {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 8px 12px;
  background: var(--bg);
  border-radius: 8px;
  font-size: 13px;
  margin-bottom: 12px;
  flex-wrap: wrap;
}
:global(.at-dialog__panel.tc-session-dialog) { max-width: 620px; animation: none; }
.tc-session-dialog-title {
  display: flex;
  align-items: center;
  gap: 6px;
  margin: 0;
  color: var(--ds-ink);
  font-size: 18px;
  line-height: 1.25;
}
.tc-session-dialog-title .material-symbols-outlined { color: var(--ds-primary-text); font-size: 20px; }
.tc-session-dialog-subtitle { margin-top: 4px; color: var(--text-light); font-size: 13px; }
:global(.at-dialog__panel.tc-session-dialog .at-dialog__close) { min-width: 44px; min-height: 44px; }
:global(.tc-session-dialog-action) { min-height: 44px; }
@media (max-width: 640px) {
  :global(.at-dialog__panel.tc-session-dialog) { max-height: calc(92dvh - 8px); }
}
.tc-ss-attended strong { color: var(--ds-success); }
.tc-ss-sep { color: var(--text-light); }
.tc-session-loading, .tc-session-empty {
  text-align: center;
  padding: 24px;
  color: var(--text-light);
  font-size: 14px;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
}
.tc-session-table-wrap { overflow-y: auto; flex: 1; border: 1px solid var(--border); border-radius: 8px; }
.tc-session-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.tc-session-table thead th {
  position: sticky;
  top: 0;
  background: var(--bg);
  padding: 8px 10px;
  text-align: left;
  font-weight: 600;
  color: var(--text-light);
  border-bottom: 1px solid var(--border);
  font-size: 12px;
}
.tc-session-table tbody tr { border-bottom: 1px solid var(--border); }
.tc-session-table tbody tr:last-child { border-bottom: none; }
.tc-session-table td { padding: 7px 10px; }
.tc-session-time { white-space: nowrap; color: var(--text-light); font-size: 12px; }
.srow-cancelled td { opacity: 0.45; }
.srow-absent td { background: var(--ds-danger-wash); }
.tc-session-status {
  display: inline-block;
  padding: 2px 7px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
  white-space: nowrap;
}
.ss-attended, .ss-completed { background: var(--ds-success-wash); color: var(--ds-success); }
.ss-late      { background: var(--ds-warning-wash); color: var(--ds-warning); }
.ss-leave     { background: var(--ds-info-wash); color: var(--ds-info); }
.ss-absent    { background: var(--ds-danger-wash); color: var(--ds-danger); }
.ss-scheduled { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.ss-cancelled { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }

/* ─── Toast ─── */
.tc-toast {
  position: fixed;
  bottom: 80px;
  left: 50%;
  transform: translateX(-50%);
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 12px 24px;
  background: var(--ds-ink);
  color: var(--ds-on-primary);
  border-radius: 12px;
  font-size: 14px;
  font-weight: 500;
  box-shadow: 0 8px 30px rgba(0,0,0,0.18);
  z-index: 9999;
}
.tc-toast--error { background: var(--ds-danger); }
.tc-toast--warning { background: var(--ds-warning); }
.toast-enter-active { animation: toastIn 0.25s ease; }
.toast-leave-active { animation: toastOut 0.2s ease forwards; }
@keyframes toastIn { from { opacity: 0; transform: translateX(-50%) translateY(10px); } }
@keyframes toastOut { to { opacity: 0; transform: translateX(-50%) translateY(10px); } }

.tc-mobile-list-controls { display: none; }

/* fade transition for dialog */
.fade-enter-active { transition: opacity 0.2s ease; }
.fade-leave-active { transition: opacity 0.15s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }

/* ─── Responsive ─── */
@media (max-width: 768px) {
  .tc-page__body { padding: 16px; }
  .tc-summary { gap: 8px; }
  .tc-card { padding: 8px 12px; }
  .tc-card-num { font-size: 18px; }
  .tc-card--outstanding .tc-card-num { font-size: 15px; }
  .tc-search-wrap { width: 100%; }
  .acct-filter-grid { grid-template-columns: 1fr 1fr; }
  .tc-mobile-list-controls {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin: 0 0 10px;
  }
  .tc-mobile-list-controls label {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 44px;
    color: var(--text-light);
    font-size: 13px;
    font-weight: 600;
  }
  .tc-mobile-list-controls select { min-height: 44px; }
  .tc-table-wrap:has(.tc-table:not(.acct-table)) {
    overflow: visible;
    margin: 0;
  }
  .tc-table:not(.acct-table),
  .tc-table:not(.acct-table) tbody {
    display: block;
  }
  .tc-table:not(.acct-table) thead { display: none; }
  .tc-table:not(.acct-table) tbody tr {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 0 12px;
    align-items: start;
    margin-bottom: 12px;
    padding: 10px 12px;
    border: 1px solid var(--border);
    border-radius: 10px;
    background: var(--card-bg);
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
  }
  .tc-table:not(.acct-table) tbody tr:last-child { margin-bottom: 0; }
  .tc-table:not(.acct-table) td {
    min-width: 0;
    padding: 4px 0;
    border-bottom: 0;
    white-space: normal;
    overflow-wrap: anywhere;
  }
  .tc-table:not(.acct-table) td:nth-child(1) { grid-column: 2; grid-row: 1; width: 44px; }
  .tc-table:not(.acct-table) td:nth-child(2) { grid-column: 1; grid-row: 1; font-size: 15px; }
  .tc-table:not(.acct-table) td:nth-child(3) { grid-column: 1 / -1; grid-row: 2; color: var(--text-light); }
  .tc-table:not(.acct-table) td:nth-child(3)::before { content: '剩餘堂數'; color: var(--text-light); font-size: 11px; margin-right: 4px; }
  .tc-table:not(.acct-table) td:nth-child(4) { grid-column: 1 / -1; grid-row: 3; color: var(--text-light); }
  .tc-table:not(.acct-table) td:nth-child(5) { grid-column: 1; grid-row: 4; }
  .tc-table:not(.acct-table) td:nth-child(6) { grid-column: 2; grid-row: 4; text-align: right; }
  .tc-table:not(.acct-table) td:nth-child(7) { grid-column: 1; grid-row: 5; }
  .tc-table:not(.acct-table) td:nth-child(8) { grid-column: 2; grid-row: 5; text-align: right; }
  .tc-table:not(.acct-table) td:nth-child(9) { grid-column: 1; grid-row: 6; }
  .tc-table:not(.acct-table) td:nth-child(10) { grid-column: 2; grid-row: 6; text-align: right; }
  .tc-table:not(.acct-table) td:nth-child(11) { grid-column: 1 / -1; grid-row: 7; }
  .tc-table:not(.acct-table) td:nth-child(12) { grid-column: 1 / -1; grid-row: 8; }
  .tc-table:not(.acct-table) td:nth-child(5)::before,
  .tc-table:not(.acct-table) td:nth-child(7)::before,
  .tc-table:not(.acct-table) td:nth-child(8)::before,
  .tc-table:not(.acct-table) td:nth-child(9)::before,
  .tc-table:not(.acct-table) td:nth-child(10)::before,
  .tc-table:not(.acct-table) td:nth-child(11)::before {
    color: var(--text-light);
    font-size: 11px;
    margin-right: 4px;
  }
  .tc-table:not(.acct-table) td:nth-child(5)::before { content: '模式'; }
  .tc-table:not(.acct-table) td:nth-child(7)::before { content: '應繳'; }
  .tc-table:not(.acct-table) td:nth-child(8)::before { content: '已繳'; }
  .tc-table:not(.acct-table) td:nth-child(9)::before { content: '未繳'; }
  .tc-table:not(.acct-table) td:nth-child(10)::before { content: '最近付款'; }
  .tc-table:not(.acct-table) td:nth-child(11)::before { content: '到期／逾期'; }
  .tc-table:not(.acct-table) .tc-actions { justify-content: flex-start; flex-wrap: wrap; }
  .tc-table:not(.acct-table) .tc-col-actions { padding-top: 10px; width: 100%; }

  .tc-table.acct-table,
  .tc-table.acct-table tbody {
    display: block;
  }
  .tc-table.acct-table thead { display: none; }
  .tc-table.acct-table tbody tr {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 0 12px;
    align-items: start;
    margin-bottom: 12px;
    padding: 10px 12px;
    border: 1px solid var(--border);
    border-radius: 10px;
    background: var(--card-bg);
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
  }
  .tc-table.acct-table tbody tr:last-child { margin-bottom: 0; }
  .tc-table.acct-table td {
    min-width: 0;
    padding: 4px 0;
    border-bottom: 0;
    white-space: normal;
    overflow-wrap: anywhere;
  }
  .tc-table.acct-table .tc-actions { justify-content: flex-start; }
  .tc-table.acct-table .acct-col-check { width: 44px; }
  .tc-table.acct-table .tc-actions {
    flex-wrap: wrap;
    width: 100%;
  }
  .tc-table.acct-table .tc-actions .tc-btn {
    flex: 1 1 9rem;
    min-width: 0;
    justify-content: center;
  }
  .acct-bulkbar { flex-wrap: wrap; }
  .acct-bulkbar .tc-btn { flex: 1 1 10rem; justify-content: center; }

  .tc-table.acct-table--payments td:nth-child(1) { grid-column: 2; grid-row: 1; }
  .tc-table.acct-table--payments td:nth-child(2) { grid-column: 1; grid-row: 1; }
  .tc-table.acct-table--payments td:nth-child(3) { grid-column: 1 / -1; grid-row: 2; font-size: 15px; }
  .tc-table.acct-table--payments td:nth-child(4) { grid-column: 1 / -1; grid-row: 3; }
  .tc-table.acct-table--payments td:nth-child(5) { grid-column: 1; grid-row: 4; }
  .tc-table.acct-table--payments td:nth-child(6) { grid-column: 2; grid-row: 4; text-align: right; }
  .tc-table.acct-table--payments td:nth-child(7) { grid-column: 1 / -1; grid-row: 5; }
  .tc-table.acct-table--payments td:nth-child(8) { grid-column: 1 / -1; grid-row: 6; }
  .tc-table.acct-table--payments td:nth-child(9) { grid-column: 1 / -1; grid-row: 7; padding-top: 10px; }
  .tc-table.acct-table--payments td:nth-child(5)::before,
  .tc-table.acct-table--payments td:nth-child(6)::before,
  .tc-table.acct-table--payments td:nth-child(7)::before {
    color: var(--text-light);
    font-size: 11px;
    margin-right: 4px;
  }
  .tc-table.acct-table--payments td:nth-child(5)::before { content: '現金'; }
  .tc-table.acct-table--payments td:nth-child(6)::before { content: '匯款'; }
  .tc-table.acct-table--payments td:nth-child(7)::before { content: '合計'; }

  .tc-table.acct-table--settled td:nth-child(1) { grid-column: 1; grid-row: 1; }
  .tc-table.acct-table--settled td:nth-child(2) { grid-column: 2; grid-row: 1; text-align: right; font-size: 15px; }
  .tc-table.acct-table--settled td:nth-child(3) { grid-column: 1 / -1; grid-row: 2; }
  .tc-table.acct-table--settled td:nth-child(4) { grid-column: 1; grid-row: 3; }
  .tc-table.acct-table--settled td:nth-child(5) { grid-column: 2; grid-row: 3; text-align: right; }
  .tc-table.acct-table--settled td:nth-child(6) { grid-column: 1 / -1; grid-row: 4; }
  .tc-table.acct-table--settled td:nth-child(7) { grid-column: 1 / -1; grid-row: 5; }
  .tc-table.acct-table--settled td:nth-child(8) { grid-column: 1 / -1; grid-row: 6; padding-top: 10px; }
  .tc-table.acct-table--settled td:nth-child(4)::before,
  .tc-table.acct-table--settled td:nth-child(5)::before,
  .tc-table.acct-table--settled td:nth-child(6)::before {
    color: var(--text-light);
    font-size: 11px;
    margin-right: 4px;
  }
  .tc-table.acct-table--settled td:nth-child(4)::before { content: '模式'; }
  .tc-table.acct-table--settled td:nth-child(5)::before { content: '已收'; }
  .tc-table.acct-table--settled td:nth-child(6)::before { content: '最近付款'; }
}
@media (max-width: 900px) and (min-width: 769px) {
  .acct-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 640px) {
  .acct-filter-grid { grid-template-columns: 1fr; }
  .acct-filter-actions { justify-content: stretch; }
  .acct-filter-actions .tc-btn { flex: 1; justify-content: center; }
  .tc-tabs { overflow-x: auto; white-space: nowrap; }
  .tc-action-queue { align-items: flex-start; flex-direction: column; }
  .tc-toolbar { flex-direction: column; align-items: stretch; }
  .tc-toolbar-right { margin-left: 0; justify-content: flex-end; }
}

/* Keep legacy billing actions on the same touch-target floor as shared buttons. */
.tc-page .tc-btn { min-height: 44px; }
.tc-page .acct-filter-grid input,
.tc-page .acct-filter-grid select,
.tc-page .acct-filters input { min-height: 44px; }
</style>
