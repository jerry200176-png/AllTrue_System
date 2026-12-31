<template>
  <template v-if="show">
    <!-- Shell: the shared Sheet (right panel; full screen on phone above the bottom nav). In sheet-entry mode the panel stays
         mounted but hidden: the cards and receipt dialogs below still run from it, and the entry form opens on its own. -->
    <Sheet :open="sheetActive" @update:open="(o) => { if (!o) $emit('close'); }">
      <SheetContent
        side="right"
        force-mount
        data-testid="ledger-sheet"
        aria-labelledby="ledger-modal-title"
        :aria-describedby="undefined"
        :close-button-attrs="{ class: 'tw:hidden' }"
        overlay-class="tw:z-[var(--ds-z-overlay)]"
        class="tw:z-[var(--ds-z-overlay)] tw:w-full tw:gap-0 tw:overflow-hidden tw:p-0 tw:sm:max-w-[720px] tw:max-sm:bottom-[calc(56px+env(safe-area-inset-bottom,0px))] tw:max-sm:h-auto"
        :style="sheetActive ? undefined : { display: 'none' }"
        @escape-key-down="onSheetEscape"
        @open-auto-focus.prevent
      >
      <div
        ref="modalEl"
        class="ledger-modal tw:h-full tw:overflow-y-auto tw:overscroll-contain tw:px-4 tw:pt-4 tw:pb-8 tw:outline-none tw:sm:px-5 tw:sm:pt-5"
        tabindex="-1"
        @pointerdown.capture="keepLedgerPosition"
        @click.capture="keepLedgerPosition"
        @wheel.capture.passive="keepLedgerPosition"
        @keydown.capture="keepLedgerPosition"
        @keydown="onStepKey"
      >
        <div class="tw:mb-4 tw:flex tw:items-start tw:justify-between tw:gap-3">
          <SheetTitle as="h3" id="ledger-modal-title" class="tw:m-0 tw:min-w-0 tw:flex-1 tw:pt-2 tw:text-tpl-list tw:font-bold tw:text-balance">{{ panelTitle }}</SheetTitle>
          <div v-if="canStep" class="tw:ml-auto tw:flex tw:shrink-0 tw:gap-1" role="group" aria-label="切換學生">
            <Button variant="outline" size="icon" class="ledger-step tw:size-11" type="button" aria-label="上一位學生" data-testid="ledger-step-prev" @click="$emit('step', -1)"><ChevronUp aria-hidden="true" class="tw:size-5" /></Button>
            <Button variant="outline" size="icon" class="ledger-step tw:size-11" type="button" aria-label="下一位學生" data-testid="ledger-step-next" @click="$emit('step', 1)"><ChevronDown aria-hidden="true" class="tw:size-5" /></Button>
          </div>
          <Button variant="ghost" size="icon" class="ledger-close tw:size-11 tw:shrink-0" type="button" aria-label="關閉學生帳務" @click="$emit('close')"><X aria-hidden="true" class="tw:size-5" /></Button>
        </div>

        <div v-if="loading" class="tw:grid tw:gap-3 tw:py-2" role="status" aria-label="載入中" data-testid="ledger-loading">
          <Skeleton class="tw:h-8 tw:w-2/3" />
          <Skeleton class="tw:h-20 tw:w-full" />
          <Skeleton class="tw:h-20 tw:w-full" />
        </div>
        <Alert v-else-if="error" tone="danger" class="tw:text-tpl-body">{{ error }}</Alert>
        <template v-else-if="payload">
          <Alert v-if="actionError" tone="danger" class="tw:mb-4 tw:flex tw:flex-wrap tw:items-center tw:gap-3 tw:text-tpl-body" data-testid="ledger-action-error">
            <span class="tw:min-w-0 tw:flex-1 tw:text-pretty">{{ actionError }} 下方是已重新讀取的最新帳務，確認後再操作。</span>
            <Button variant="outline" :class="control.row" data-testid="ledger-action-reload" @click="loadLedger()">重新整理</Button>
          </Alert>
          <!-- 帳務重整 §3: the reason is typed on the drawer itself, not in a browser prompt. -->
          <div v-if="reasonAsk" class="tw:mb-4 tw:grid tw:gap-2 tw:rounded-2xl tw:border tw:border-border tw:p-4" role="group" aria-labelledby="ledger-reason-title" data-testid="ledger-reason">
            <Label id="ledger-reason-title" for="ledger-reason-input" class="tw:text-tpl-body">{{ reasonAsk.title }}</Label>
            <Textarea id="ledger-reason-input" v-model="reasonAsk.text" rows="2" data-testid="ledger-reason-input" @keydown.esc.stop.prevent="closeReason(false)" />
            <div class="ledger-actions tw:flex tw:flex-wrap tw:gap-2">
              <Button variant="outline" :class="control.row" data-testid="ledger-reason-cancel" @click="closeReason(false)">取消</Button>
              <Button :class="control.row" :disabled="reasonAsk.text.trim().length < reasonAsk.min" data-testid="ledger-reason-submit" @click="closeReason(true)">{{ reasonAsk.action }}</Button>
            </div>
          </div>
          <PaymentAllocation
            v-if="allocating"
            :student-name="payload.student?.name || '學生'"
            :contracts="allocContracts"
            :on-confirmed="onAllocConfirmed"
            @close="onAllocClose"
            @done="onAllocDone"
          />
          <div v-show="!allocating">
          <p v-if="initialActionNote" class="tw:rounded-2xl tw:border tw:border-dashed tw:border-border tw:p-6 tw:text-center tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty" role="status" data-testid="ledger-initial-action-note">{{ initialActionNote }}</p>
          <!-- PRD v2 D8: owed-by-today first, same rule as the student list. -->
          <div class="ledger-owed tw:mb-4 tw:grid tw:gap-1" data-testid="ledger-owed">
            <div class="ledger-conclusion tw:m-0 tw:mb-2 tw:text-tpl-body tw:text-pretty" data-testid="ledger-conclusion">
              <strong>{{ conclusion }}</strong>
              <details class="tw:group">
                <summary class="tw:inline-flex tw:min-h-11 tw:cursor-pointer tw:list-none tw:items-center tw:gap-1 tw:rounded-xl tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:[&::-webkit-details-marker]:hidden" aria-label="為什麼？" data-testid="ledger-conclusion-why">
                  <span class="tw:text-tpl-body tw:font-semibold tw:text-tpl-secondary">為什麼？</span><ChevronDown aria-hidden="true" class="tw:size-4 tw:text-tpl-secondary tw:transition-transform tw:motion-reduce:transition-none tw:group-open:rotate-180" />
                </summary>
                <div class="tw:mt-1 tw:grid tw:gap-1 tw:text-tpl-body tw:text-tpl-secondary" data-testid="ledger-why-note">
                  <p class="tw:m-0">「未繳」是到今天已到期、還沒收到的金額；之後才到期的另列在下面。</p>
                  <p class="tw:m-0">「待確認入帳」是家長說繳了、你還沒按「確認入帳」的金額，確認前不算已收。</p>
                  <p v-if="overpaidTotal > 0" class="tw:m-0">多收記在同一張帳單上，不會自動抵上面的未繳金額。</p>
                </div>
              </details>
            </div>
            <p class="ledger-owed__label tw:m-0 tw:text-tpl-body tw:text-tpl-secondary">{{ owedLabel }}</p>
            <p class="ledger-owed__now tw:m-0 tw:text-tpl-page tw:font-bold tw:tabular-nums" :class="owedSplit.now > 0 ? ['due', toneText.danger] : toneText.neutral" data-testid="ledger-owed-now">{{ formatCurrency(owedSplit.now) }}</p>
            <p v-if="owedSplit.later > 0" class="ledger-owed__later tw:m-0 tw:text-tpl-body tw:text-tpl-secondary tw:tabular-nums" data-testid="ledger-owed-later">之後還會到期 {{ formatCurrency(owedSplit.later) }}</p>
            <Alert v-if="overpaidTotal > 0" tone="warning" class="ledger-owed__over tw:mt-2 tw:text-tpl-body" role="status" data-testid="ledger-overpaid"><span class="tw:text-pretty">多收 {{ formatCurrency(overpaidTotal) }}（舊資料）。{{ ledgerExceptions.some((x) => x.can_void) ? '詳情在「要先處理」。' : '這筆多收目前無法在這裡直接處理，請按「回報給總部」核對。' }}</span></Alert>
          </div>

          <section v-if="ledgerExceptions.length" class="tw:mt-6">
            <h4 class="tw:m-0 tw:mb-3 tw:text-tpl-list tw:font-bold tw:text-balance">要先處理</h4>
            <ul class="tw:m-0 tw:list-none tw:divide-y tw:divide-border tw:rounded-2xl tw:border tw:border-solid tw:border-border tw:p-0">
              <li v-for="x in visibleExceptions" :key="x.key" class="tw:grid tw:gap-2 tw:p-4 tw:text-tpl-body">
                <strong class="tw:font-semibold tw:text-pretty">{{ x.title }}</strong>
                <span class="tw:text-pretty">{{ x.message }}</span>
                <div v-if="x.detail || x.refused_message || x.hint || canMoveException(x) || (!x.can_void && !x.report_id && !x.self_service)" class="tw:grid tw:gap-1 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty">
                  <small v-if="x.detail">{{ x.detail }}</small>
                  <small v-if="x.refused_message" class="tw:text-tpl-secondary" data-testid="ledger-void-refused">{{ x.refused_message }}</small>
                  <small v-else-if="x.hint" class="tw:text-tpl-secondary" data-testid="ledger-exception-hint">{{ x.hint }}</small>
                  <!-- 收據移到正確帳單 (#5113): only where the server says the move is on for this campus. -->
                  <small v-if="canMoveException(x)" :data-testid="`ledger-move-hint-${x.report_id}`">這張收據還沒對到這位學生的帳單。如果是收錯帳單，可以移到正確的帳單。</small>
                  <span v-if="!x.can_void && !x.report_id && !x.self_service" class="tw:text-tpl-secondary" data-testid="ledger-exception-drift">{{ x.drift_line }}</span>
                </div>
                <div v-if="canMoveException(x) || x.can_void || x.ask_hq || (!x.can_void && !x.report_id && !x.self_service)" class="tw:flex tw:flex-wrap tw:gap-2">
                  <Button v-if="canMoveException(x)" variant="outline" :class="control.row" type="button" :data-testid="`ledger-move-${x.report_id}`" @click="openMove(x.report_id)">移到正確帳單</Button>
                  <Button
                    v-if="x.can_void"
                    variant="outline"
                    :class="[control.row, 'tw:border-[var(--ds-danger)] tw:text-[var(--ds-danger-text)]']"
                    type="button"
                    data-ledger-action="danger"
                    :disabled="busyReportId === x.report_id"
                    @click="voidReport(x.report_id)"
                  >{{ x.action_label || '撤銷收款' }}</Button>
                  <!-- 帳務重整 §3: a step that needs HQ is a button here, never just 「請聯絡總部」. -->
                  <Button v-if="x.ask_hq || (!x.can_void && !x.report_id && !x.self_service)" variant="outline" :class="control.row" type="button" data-testid="ledger-exception-report" @click="reportToAdmin(x)">回報給總部</Button>
                </div>
              </li>
            </ul>
            <Button
              v-if="ledgerExceptions.length > EXCEPTION_PREVIEW"
              variant="ghost"
              :class="[control.row, 'tw:mt-2']"
              type="button"
              data-testid="ledger-exceptions-more"
              :aria-expanded="showAllExceptions"
              @click="showAllExceptions = !showAllExceptions"
            >
              {{ showAllExceptions ? '收起' : `還有 ${ledgerExceptions.length - EXCEPTION_PREVIEW} 項` }}
            </Button>
          </section>


          <section v-if="contractCourses.length" class="tw:mt-6 tw:border-t tw:border-border tw:pt-4" data-testid="ledger-contracts">
            <h4 class="tw:m-0 tw:mb-1 tw:text-tpl-list tw:font-bold tw:text-balance">合約（每一堂課與付款）</h4>
            <p class="tw:m-0 tw:mb-3 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty">待確認入帳、未繳及待開帳單優先；同科依開課日由新到舊</p>
            <p v-if="contractCourses.some(hasMultiplePackageBills)" class="tw:m-0 tw:mb-3 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty" data-testid="ledger-package-batch-note">共用方案有多門課的帳單待收，請從要處理的課程卡「登記這筆」；不加入下方批次收款。</p>
            <p v-for="[reason, noticeId] in sharedPackageCloseNotices" :id="noticeId" :key="noticeId" class="tw:m-0 tw:mb-3 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty" data-testid="ledger-shared-package-close">{{ reason }}</p>
            <div class="ledger-contracts tw:grid tw:gap-3">
              <ContractCard
                v-for="c in shownContractCourses"
                :key="c.id"
                :course="c"
                :focused="isOpenedCourse(c)"
                :expanded="openCards.has(Number(c.id))"
                @toggle="(v) => (v ? openCards.add(Number(c.id)) : openCards.delete(Number(c.id)))"
                :can-view-docs="canManageInvoices()"
                :has-invoice-documents="Boolean(uniqueInvoiceForCourse(c.id))"
                @show-invoice-documents="showInvoiceDocuments(c.id)"
                :outstanding="owedFor(c.id)"
                :pending-report="packageLead(c) ? pendingReportFor(c.id) : null"
                :shared-follower="!packageLead(c)"
                :shared-lead-subject="packageLead(c) ? '' : (packageLeadOf(c)?.subject || '')"
                :shared-member-subjects="sharedMembersOf(c)"
                :last-payment="payLineFor(c)"
                :amounts="amountsFor(c.id)"
                :month-lines="monthLinesFor(c.id)"
                :bill-draft="draftFor(c.id)"
                :rate-note="issuedBillRateNote(c, payload.invoices)"
                :can-resolve-legacy="canManageInvoices()"
                :has-confirmed-report="hasConfirmedReportFor(c.id)"
                :auto-confirm="autoConfirmId === Number(c.id) && !autoReject"
                :auto-reject="autoConfirmId === Number(c.id) && autoReject"
                :row-actions="actionsForCourse(c)"
                :package-close-notice-id="sharedPackageCloseNotices.get(actionsForCourse(c)?.settleBlockedReason)"
                @row-action="(kind) => onContractRowAction(c, kind)"
                @record="openEntry"
                @legacy-backfill="openEntry($event, 'legacy-backfill')"
                @issue="openIssue"
                @confirmed="openReceipt"
                @changed="onPanelChanged"
                @slip="openSlip"
              />
            </div>
            <Button v-if="doneContractCourses.length" variant="ghost" :class="[control.row, 'tw:mt-2']" type="button" :aria-expanded="showDoneContracts" data-testid="ledger-done-contracts-toggle" @click="showDoneContracts = !showDoneContracts">{{ showDoneContracts ? '收合已結清的舊合約' : `已結清的舊合約（${doneContractCourses.length}）` }}</Button>
          </section>

          <section v-if="payload.invoices?.length || ledgerBothEmpty" class="tw:mt-6 tw:border-t tw:border-border tw:pt-4">
            <h4 class="tw:m-0 tw:mb-3 tw:text-tpl-list tw:font-bold tw:text-balance">
              <button v-if="payload.invoices?.length" type="button" class="tw:inline-flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:rounded-full tw:border-0 tw:bg-transparent tw:p-0 tw:text-left tw:text-tpl-list tw:font-bold tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50" :aria-expanded="fold.inv" :aria-controls="fold.inv ? 'ledger-sec-invoices' : undefined" data-testid="ledger-fold-invoices" @click="fold.inv = !fold.inv">帳單（{{ payload.invoices.length }}）<span v-if="invoiceWarnCount" class="tw:ml-2 tw:text-tpl-body tw:font-semibold tw:text-[var(--ds-warning-text)]" data-testid="ledger-fold-warn">需留意 {{ invoiceWarnCount }}</span><ChevronDown v-if="fold.inv" aria-hidden="true" class="tw:ml-1 tw:size-5" /><ChevronRight v-else aria-hidden="true" class="tw:ml-1 tw:size-5" /></button>
              <span v-else tabindex="-1" data-testid="ledger-fold-invoices">帳單與收款</span>
            </h4>
            <div v-if="ledgerBothEmpty && payload.scope?.no_payment_obligation" class="tw:rounded-2xl tw:border tw:border-dashed tw:border-border tw:p-6 tw:text-center tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty">輔導課不需繳費，所以這裡不會有帳單或收據。</div>
            <div v-else-if="ledgerBothEmpty && (payload.invoices?.length || payload.receipts?.length)" class="tw:rounded-2xl tw:border tw:border-dashed tw:border-border tw:p-6 tw:text-center tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty" data-testid="ledger-target-empty">這門課沒有帳單和收款。下面是這位學生的其他紀錄。</div>
            <div v-else-if="ledgerBothEmpty" class="tw:rounded-2xl tw:border tw:border-dashed tw:border-border tw:p-6 tw:text-center tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty">還沒開帳單，也沒收款。登記收款後會出現在這裡。</div>
            <div v-if="payload.invoices?.length && fold.inv" id="ledger-sec-invoices">
              <table class="ledger-table tw:block tw:w-full tw:text-tpl-body" role="table" data-slot="table">
                <thead class="tw:sr-only" role="rowgroup">
                  <tr role="row">
                    <th role="columnheader" class="ledger-col-expand" scope="col"><span class="tw:sr-only">展開上課日與收款</span></th>
                    <th role="columnheader" scope="col">帳單（科目）</th>
                    <th role="columnheader" scope="col">應繳日</th>
                    <th role="columnheader" scope="col">應收</th>
                    <th role="columnheader" scope="col">已收</th>
                    <th role="columnheader" scope="col">未繳</th>
                    <th role="columnheader" scope="col">狀態</th>
                    <th role="columnheader" scope="col">操作</th>
                  </tr>
                </thead>
                <tbody class="tw:block" role="rowgroup">
                  <template v-for="inv in displayedInvoices" :key="inv.id">
                    <TableRow role="row" :data-testid="`ledger-invoice-${inv.id}`" class="tw:relative tw:grid tw:grid-cols-2 tw:gap-x-4 tw:gap-y-3 tw:border-b tw:border-border tw:py-4 tw:hover:bg-transparent tw:min-[560px]:grid-cols-4">
                      <TableCell role="cell" class="tw:absolute tw:top-2 tw:right-0 tw:z-1 tw:h-auto tw:border-0 tw:bg-transparent! tw:p-0">
                        <Button
                          variant="ghost"
                          class="tw:h-11 tw:min-w-11 tw:gap-1 tw:px-2 tw:text-tpl-body tw:font-semibold tw:text-tpl-secondary"
                          type="button"
                          :aria-expanded="isExpanded(inv.id)"
                          :aria-label="`${inv.payments?.length || 0}筆收款，${documentsView ? (isExpanded(inv.id) ? '收合上課日與備註' : '展開上課日與備註') : (isExpanded(inv.id) ? '收合上課日與收款' : '展開上課日與收款')}`"
                          :title="isExpanded(inv.id) ? undefined : '展開上課日'"
                          :data-testid="`ledger-invoice-toggle-${inv.id}`"
                          @click="toggleExpand(inv.id)"
                        >
                          <ChevronDown v-if="isExpanded(inv.id)" aria-hidden="true" class="tw:size-5" />
                          <ChevronRight v-else aria-hidden="true" class="tw:size-5" />
                          <span v-if="inv.payments?.length" class="tw:tabular-nums">{{ inv.payments.length }}</span>
                        </Button>
                      </TableCell>
                      <TableCell role="cell" class="ledger-cell-title tw:[overflow-wrap:anywhere] tw:block tw:h-auto tw:min-w-0 tw:border-0 tw:bg-transparent! tw:p-0 tw:text-tpl-body tw:whitespace-normal tw:col-span-full tw:pr-14">
                        <strong class="tw:block tw:font-semibold tw:text-pretty">{{ formatAccountingLedgerInvoiceLabel(inv) }}</strong>
                        <small v-if="inv.historical_course_missing" class="tw:mt-0.5 tw:block tw:text-tpl-body tw:font-normal tw:text-tpl-secondary tw:text-pretty" :data-testid="`ledger-historical-${inv.id}`">原課程已移除，帳單與收款保留供核對；如需更正，請回報給總部。</small>
                        <small v-if="isOtherCourseInvoice(inv)" class="tw:mt-0.5 tw:block tw:text-tpl-body tw:font-semibold tw:text-tpl-secondary tw:text-pretty" data-testid="ledger-other-course">其他課程</small>
                        <small class="tw:mt-0.5 tw:block tw:text-tpl-body tw:font-normal tw:text-tpl-secondary tw:text-pretty tw:tabular-nums">{{ inv.period_start && inv.period_end ? `${inv.period_start.replaceAll('-', '/')}–${inv.period_end.replaceAll('-', '/')}` : formatPeriod(inv.billing_period) }}</small>
                        <small v-if="rateNoteFor(inv)" class="tw:mt-0.5 tw:block tw:text-tpl-body tw:font-normal tw:text-tpl-secondary tw:text-pretty" :data-testid="`ledger-rate-hint-${inv.id}`">開單時金額 {{ formatCurrency(rateNoteFor(inv).issued) }} ／ 目前課程金額 {{ formatCurrency(rateNoteFor(inv).current) }}（金額不同可能是約定調整，不代表帳單有誤）</small>
                        <small v-if="inv.amount_discrepancy" class="tw:mt-0.5 tw:block tw:text-tpl-body tw:font-normal tw:text-tpl-secondary tw:text-pretty" :data-testid="`ledger-amount-discrepancy-${inv.id}`">帳單 {{ formatCurrency(inv.stored_total_amount) }}，照這個月上的 {{ inv.period_sessions }} 堂算是 {{ formatCurrency(inv.computed_total_amount) }}</small>
                        <small v-if="(inv.overpaid_amount || 0) > 0" class="tw:mt-0.5 tw:block tw:text-tpl-body tw:font-semibold tw:text-[var(--ds-danger-text)] tw:text-pretty">多收 {{ formatCurrency(inv.overpaid_amount) }}</small>
                        <small v-if="(inv.transferred_amount || 0) > 0" class="tw:mt-0.5 tw:block tw:text-tpl-body tw:font-normal tw:text-tpl-secondary tw:text-pretty">已轉出 {{ formatCurrency(inv.transferred_amount) }}；原收據保留</small>
                      </TableCell>
                      <TableCell role="cell" data-label="應繳日" class="tw:block tw:h-auto tw:min-w-0 tw:border-0 tw:bg-transparent! tw:p-0 tw:text-tpl-body tw:tabular-nums tw:whitespace-nowrap tw:before:mb-1 tw:before:block tw:before:text-tpl-body tw:before:font-medium tw:before:text-tpl-secondary tw:before:content-[attr(data-label)]">{{ fmtDate(inv.due_date) }}</TableCell>
                      <TableCell role="cell" data-label="應收" class="tw:block tw:h-auto tw:min-w-0 tw:border-0 tw:bg-transparent! tw:p-0 tw:text-tpl-body tw:tabular-nums tw:whitespace-nowrap tw:before:mb-1 tw:before:block tw:before:text-tpl-body tw:before:font-medium tw:before:text-tpl-secondary tw:before:content-[attr(data-label)]">{{ formatCurrency(inv.total_amount) }}</TableCell>
                      <TableCell role="cell" data-label="已收" class="tw:block tw:h-auto tw:min-w-0 tw:border-0 tw:bg-transparent! tw:p-0 tw:text-tpl-body tw:tabular-nums tw:whitespace-nowrap tw:before:mb-1 tw:before:block tw:before:text-tpl-body tw:before:font-medium tw:before:text-tpl-secondary tw:before:content-[attr(data-label)]">{{ formatCurrency(inv.calculated_applied_amount) }}</TableCell>
                      <TableCell role="cell" data-label="未繳" class="tw:block tw:h-auto tw:min-w-0 tw:border-0 tw:bg-transparent! tw:p-0 tw:text-tpl-body tw:tabular-nums tw:whitespace-nowrap tw:before:mb-1 tw:before:block tw:before:text-tpl-body tw:before:font-medium tw:before:text-tpl-secondary tw:before:content-[attr(data-label)]" :class="(inv.outstanding_amount || 0) > 0 ? ['due', toneText.danger, 'tw:font-bold'] : ''">{{ formatCurrency(inv.outstanding_amount) }}</TableCell>
                      <TableCell role="cell" data-label="狀態" class="tw:h-auto tw:min-w-0 tw:border-0 tw:bg-transparent! tw:p-0 tw:text-tpl-body tw:whitespace-normal tw:col-span-full tw:flex tw:flex-wrap tw:gap-2">
                        <StatusBadge :tone="invoiceStatusClass(inv.status)">{{ invoiceStatusLabel(inv.status) }}</StatusBadge>
                        <StatusBadge v-if="inv.zero_amount_reason === ZERO_REASON_FREE_GIFT" tone="neutral" :data-testid="`ledger-free-gift-${inv.id}`">{{ FREE_GIFT_LABEL }}</StatusBadge>
                      </TableCell>
                      <TableCell role="cell" class="ledger-cell-actions tw:block tw:h-auto tw:min-w-0 tw:border-0 tw:bg-transparent! tw:p-0 tw:text-tpl-body tw:whitespace-normal tw:col-span-full tw:has-[.ledger-actions:empty]:hidden">
                        <div class="ledger-actions tw:flex tw:flex-wrap tw:gap-2">
                          <Button
                            v-if="canCorrectInvoice(inv)"
                            variant="outline"
                            :class="control.row"
                            type="button"
                            :data-testid="`ledger-correct-${inv.id}`"
                            :disabled="isBusyInvoice(inv)"
                            @click="correctingInvoiceId = inv.id"
                          >更正帳單</Button>
                          <Button
                            v-if="canDirectVoidInvoice(inv)"
                            variant="outline"
                            :class="[control.row, 'ledger-action--danger', 'tw:border-[var(--ds-danger)] tw:text-[var(--ds-danger-text)]']"
                            data-ledger-action="danger"
                            type="button"
                            :disabled="isBusyInvoice(inv)"
                            @click="voidInvoice(inv, 'direct')"
                          >作廢</Button>
                          <Button
                            v-else-if="canExceptionVoidInvoice(inv)"
                            variant="outline"
                            :class="[control.row, 'ledger-action--warning', 'tw:border-[var(--ds-warning)] tw:bg-[var(--ds-warning-wash)] tw:text-[var(--ds-warning-text)]']"
                            type="button"
                            :disabled="isBusyInvoice(inv)"
                            @click="voidInvoice(inv, 'exception')"
                          >更正並作廢</Button>
                        </div>
                      </TableCell>
                    </TableRow>
                    <TableRow role="row" v-if="isExpanded(inv.id) || (documentsView && inv.payments?.length)" class="ledger-detail-row tw:block tw:border-b tw:border-border tw:hover:bg-transparent">
                      <TableCell role="cell" colspan="8" class="tw:block tw:h-auto tw:border-0 tw:bg-transparent! tw:px-0 tw:pt-0 tw:pb-4 tw:whitespace-normal">
                        <LedgerCoverageDates
                          v-if="isExpanded(inv.id)"
                          :coverage-key="`inv-${inv.id}`"
                          :entry="coverage[`inv-${inv.id}`]"
                          @retry="loadCoverage('inv', inv.id)"
                          @toggle-all="toggleCoverageAll(`inv-${inv.id}`)"
                        />
                        <div class="ledger-timeline" role="group" aria-label="收款時間線" :data-testid="`ledger-invoice-payments-${inv.id}`">
                          <p v-if="!inv.payments?.length" class="tw:text-tpl-secondary">尚無收款紀錄</p>
                          <ol v-else role="list" class="ledger-timeline__list tw:m-0 tw:grid tw:list-none tw:gap-0 tw:divide-y tw:divide-border tw:p-0 tw:pt-2">
                            <li
                              v-for="p in inv.payments"
                              :key="p.id"
                              :class="[ 'tw:grid tw:gap-1 tw:py-3 tw:min-[560px]:grid-cols-[7rem_minmax(0,1fr)] tw:min-[560px]:gap-x-4', { 'tw:opacity-65': p.is_void, 'tw:bg-[var(--ds-warning-wash)] tw:px-3 tw:rounded-2xl': p.application_status === 'overpayment_pending_review' }, ]"
                            >
                              <div class="tw:text-tpl-body tw:tabular-nums tw:text-tpl-secondary">{{ p.paid_at ? fmtDate(p.paid_at) : '未記錄日期' }}</div>
                              <div class="tw:flex tw:min-w-0 tw:flex-wrap tw:items-center tw:gap-x-3 tw:gap-y-1">
                                <strong :class="['tw:font-semibold tw:tabular-nums', p.is_void ? 'tw:line-through' : '']">{{ p.is_void ? '更正收款' : paymentMethodLabel(p.method) }} {{ signedCurrency(p.amount) }}</strong>
                                <StatusBadge :tone="applicationStatusClass(p.application_status)" :title="p.application_status === 'partially_applied' ? '已收（多出部分未入帳）' : undefined">
                                  {{ applicationStatusLabel(p.application_status) }}
                                </StatusBadge>
                                <div class="tw:flex tw:w-full tw:flex-wrap tw:gap-x-3 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty">
                                  <span v-if="p.applied_amount">記入 {{ formatCurrency(p.applied_amount) }}</span>
                                  <span v-if="p.unapplied_amount">多收 {{ formatCurrency(p.unapplied_amount) }}</span>
                                  <span v-if="p.note">備註：{{ p.note }}</span>
                                </div>
                                <template v-if="canManageInvoices()">
                                  <Button v-if="paymentHasReceipt(p)" type="button" variant="link" :class="control.row" :data-testid="`ledger-payment-receipt-${p.id}`" @click="viewReceipt(Number(p.report_id))">查看收據<span v-if="p.receipt_no"> {{ p.receipt_no }}</span></Button>
                                  <p v-else class="tw:text-tpl-secondary">{{ paymentReceiptReason(p) }}</p>
                                </template>
                                <BillingNotesPanel v-if="isExpanded(inv.id)" subject-type="payment" :subject-id="p.id" />
                              </div>
                            </li>
                          </ol>
                        </div>
                        <BillingNotesPanel v-if="isExpanded(inv.id)" subject-type="invoice" :subject-id="inv.id" />
                      </TableCell>
                    </TableRow>
                  </template>
                </tbody>
              </table>
            </div>
          </section>

          <!-- #4041: deleting a course voids its bill; that bill's notes stay readable here, never editable. -->
          <section v-if="payload.voided_invoice_notes?.length" class="tw:mt-6 tw:border-t tw:border-border tw:pt-4" data-testid="ledger-voided-invoice-notes">
            <h4 class="tw:m-0 tw:mb-3 tw:text-tpl-list tw:font-bold tw:text-balance"><button type="button" class="tw:inline-flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:rounded-full tw:border-0 tw:bg-transparent tw:p-0 tw:text-left tw:text-tpl-list tw:font-bold tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50" :aria-expanded="fold.voided" :aria-controls="fold.voided ? 'ledger-sec-voided' : undefined" data-testid="ledger-fold-voided" @click="fold.voided = !fold.voided">已刪除課程的帳單備註（{{ payload.voided_invoice_notes.length }}）<ChevronDown v-if="fold.voided" aria-hidden="true" class="tw:ml-1 tw:size-5" /><ChevronRight v-else aria-hidden="true" class="tw:ml-1 tw:size-5" /></button></h4>
            <div v-if="fold.voided" id="ledger-sec-voided">
            <div v-for="g in payload.voided_invoice_notes" :key="g.invoice_id" class="ledger-voided-notes tw:grid tw:gap-1 tw:border-b tw:border-border tw:py-3">
              <strong class="tw:font-semibold">{{ g.invoice_no }}</strong> <small class="tw:text-tpl-body tw:text-tpl-secondary">{{ g.course_ref }}{{ g.label }}</small>
              <ol class="tw:m-0 tw:mt-1 tw:grid tw:list-none tw:gap-2 tw:p-0">
                <li v-for="(n, i) in g.notes" :key="n.id ?? `legacy-${i}`">
                  <small class="tw:text-tpl-body tw:text-tpl-secondary">{{ n.legacy ? '原備註（舊資料）' : `${n.author_name || '未知'}・${fmtDate(n.created_at)}` }}</small>
                  <p class="tw:m-0 tw:mt-0.5 tw:text-tpl-body tw:whitespace-pre-wrap tw:[overflow-wrap:anywhere]">{{ n.body }}</p>
                </li>
              </ol>
            </div>
            <p class="tw:text-tpl-secondary">帳單已作廢，這些備註只能查看，不能新增或修改。</p>
            </div>
          </section>

          <section v-if="payload.receipts?.length" class="tw:mt-6 tw:border-t tw:border-border tw:pt-4">
            <h4 class="tw:m-0 tw:mb-3 tw:text-tpl-list tw:font-bold tw:text-balance"><button type="button" class="tw:inline-flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:rounded-full tw:border-0 tw:bg-transparent tw:p-0 tw:text-left tw:text-tpl-list tw:font-bold tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50" :aria-expanded="fold.rcpt" :aria-controls="fold.rcpt ? 'ledger-sec-receipts' : undefined" data-testid="ledger-fold-receipts" @click="fold.rcpt = !fold.rcpt">收款紀錄（{{ payload.receipts?.length || 0 }}）<ChevronDown v-if="fold.rcpt" aria-hidden="true" class="tw:ml-1 tw:size-5" /><ChevronRight v-else aria-hidden="true" class="tw:ml-1 tw:size-5" /></button></h4>
            <div v-if="fold.rcpt" id="ledger-sec-receipts">
              <div v-if="shownReceipts.length" class="tw:grid tw:divide-y tw:divide-border">
              <template v-for="r in shownReceipts" :key="r.report_id">
              <p v-if="r.report_id === firstForeignReceiptId" class="tw:m-0 tw:mt-2 tw:text-tpl-body tw:font-semibold tw:text-tpl-secondary" data-testid="ledger-foreign-receipts">其他課程的收款（不算在這門課）</p>
              <div class="ledger-receipt tw:flex tw:flex-wrap tw:items-center tw:gap-x-3 tw:gap-y-1 tw:py-3 tw:text-tpl-body">
                <strong v-if="!repeatedReceiptFacts.has(Number(r.report_id))" class="tw:font-semibold tw:tabular-nums">{{ formatCurrency(r.amount) }}</strong>
                <small class="tw:text-tpl-body tw:text-tpl-secondary" :data-testid="`ledger-receipt-course-${r.report_id}`">{{ receiptCourseLabel(r) }}</small>
                <Button
                  v-if="repeatedReceiptFacts.has(Number(r.report_id))"
                  type="button"
                  variant="link" :class="control.row"
                  :data-testid="`ledger-receipt-repeated-${r.report_id}`"
                  @click="focusInvoiceToggle(repeatedReceiptFacts.get(Number(r.report_id)).invoiceId)"
                >查看對應帳單 · {{ repeatedReceiptFacts.get(Number(r.report_id)).receiptNo }}</Button>
                <template v-else>
                  <span>{{ r.payment_date ? fmtDate(r.payment_date) : '未記錄日期' }}</span>
                  <span>{{ paymentMethodLabel(r.payment_method) }}</span>
                </template>
                <StatusBadge :tone="reportStatusClass(r.status)">{{ reportStatusLabel(r.status) }}</StatusBadge>
                <small class="tw:text-tpl-body tw:text-tpl-secondary">{{ formatLedgerReceiptBillLine(r) }}</small>
                <!-- in-app #425: same 查看收據 as the 帳務中心 收款紀錄 tab, on every confirmed row. -->
                <Button
                  v-if="r.status === 'confirmed' && canManageInvoices()"
                  variant="link" :class="control.row"
                  type="button"
                  :data-testid="`ledger-receipt-view-${r.report_id}`"
                  @click="viewReceipt(r.report_id)"
                >查看收據</Button>
                <Button
                  v-if="r.status === 'confirmed' && canMoveReceipt(r)"
                  variant="outline" :class="control.row"
                  type="button"
                  :data-testid="`ledger-receipt-move-${r.report_id}`"
                  @click="openMove(r.report_id)"
                >收錯帳單？</Button>
                <Button
                  v-if="canShowReceiptCoverage(r)"
                  variant="link" class="ledger-receipt-toggle" :class="control.row"
                  type="button"
                  :aria-expanded="isReceiptExpanded(r.report_id)"
                  :data-testid="`ledger-receipt-toggle-${r.report_id}`"
                  @click="toggleReceipt(r.report_id)"
                >{{ isReceiptExpanded(r.report_id) ? '收合上課日' : '展開上課日' }}</Button>
                <small v-if="r.account_last5 || r.note" class="ledger-receipt-extra tw:basis-full tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty tw:line-clamp-2 tw:[overflow-wrap:anywhere]" :title="r.note || undefined">
                  <template v-if="r.account_last5">後5碼 {{ r.account_last5 }}</template>
                  <template v-if="r.account_last5 && r.note"> · </template>
                  <template v-if="r.note">備註：{{ r.note }}</template>
                </small>
                <BillingNotesPanel subject-type="payment_report" :subject-id="r.report_id" />
                <LedgerCoverageDates
                  v-if="isReceiptExpanded(r.report_id)"
                  class="ledger-receipt-coverage tw:basis-full"
                  :coverage-key="`rcpt-${r.report_id}`"
                  :entry="coverage[`rcpt-${r.report_id}`]"
                  @retry="loadCoverage('rcpt', r.report_id)"
                  @toggle-all="toggleCoverageAll(`rcpt-${r.report_id}`)"
                />
              </div>
              </template>
              </div>
              <Button
                v-if="otherReceipts.length"
                variant="link" :class="control.row"
                type="button"
                :aria-expanded="showOtherReceipts"
                data-testid="ledger-other-receipts-toggle"
                @click="showOtherReceipts = !showOtherReceipts"
              >{{ showOtherReceipts ? '收合其他紀錄' : `已退回／已撤銷（${otherReceipts.length}）` }}</Button>
            </div>
          </section>

          <!-- PRD v2 D5/D18: one 登記收款 for every open contract (allocation step); each card keeps 登記這筆. -->
          <div v-if="allocContracts.length" class="tw:sticky tw:bottom-[-2rem] tw:z-[2] tw:-mx-4 tw:-mb-8 tw:mt-4 tw:border-t tw:border-border tw:bg-background tw:px-4 tw:pt-3 tw:pb-[calc(0.75rem+env(safe-area-inset-bottom,0px))] tw:sm:-mx-5 tw:sm:px-5" data-testid="ledger-sticky-pay">
            <p id="ledger-pay-scope" class="tw:m-0 tw:mb-2 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty" data-testid="ledger-pay-scope">{{ payScopeText }}</p>
            <Button type="button" :class="[control.page, 'tw:w-full']" data-testid="ledger-sticky-pay-btn" aria-describedby="ledger-pay-scope" @click="allocating = true">
              登記收款<span class="tw:ml-2 tw:font-normal tw:opacity-85">{{ allocContracts.length > 1 ? `${allocContracts.length} 份合約` : allocContracts[0].subject }}</span>
            </Button>
          </div>
          </div>
        </template>
      </div>
      </SheetContent>
    </Sheet>
    <!-- Dialogs below are siblings of the panel (their own layers), so they also work while the panel is hidden. -->
      <!-- F-2 (Founder A): step 2 right after step 1, same person, but its own button and its own request. -->
      <FormDialog
        :open="!!justRecorded"
        title="已登記，待確認入帳"
        description="確認收到款項後，才算已收。"
        size="sm"
        :cancel-label="sheetOnly ? '稍後' : '稍後再確認'"
        cancel-testid="ledger-recorded-later"
        submit-label="現在確認入帳"
        submit-testid="ledger-recorded-confirm"
        :loading="justRecorded?.busy === true"
        @update:open="(o) => { if (!o) dismissRecorded(); }"
        @submit="confirmJustRecorded"
      >
        <div class="tw:grid tw:gap-3">
          <p v-if="justRecorded" class="tw:m-0 tw:text-tpl-body tw:text-pretty" data-testid="ledger-recorded-text">
            <template v-if="sheetOnly">已登記{{ justRecordedAmount != null ? ` ${formatCurrency(justRecordedAmount)}` : '' }}，待確認入帳。確認收到款項後按「現在確認入帳」才算已收。</template>
            <template v-else>{{ payload?.student?.name || '這位學生' }}已登記{{ justRecordedAmount != null ? ` ${formatCurrency(justRecordedAmount)}` : '' }}，現在是「待確認入帳」。確認收到款項後，按「現在確認入帳」才算已收；也可以稍後在課程卡確認。</template>
          </p>
          <Alert v-if="justRecorded?.error" tone="danger" data-testid="ledger-recorded-error">{{ justRecorded.error }}</Alert>
        </div>
      </FormDialog>
      <FormDialog
        :open="!!issueDraft"
        title="開立這期帳單？"
        description="確認這一期的內容後開立。"
        size="sm"
        submit-label="開立帳單"
        submit-testid="ledger-issue-submit"
        :loading="issueBusy"
        @update:open="(o) => { if (!o) closeIssue(); }"
        @submit="submitIssue"
      >
        <div class="tw:grid tw:gap-3">
          <p v-if="issueDraft" class="tw:m-0 tw:text-tpl-body tw:text-pretty" data-testid="ledger-issue-text">
            {{ issueDraft.subject }}・{{ fmtDate(issueDraft.proposed_start_date) }}–{{ fmtDate(issueDraft.proposed_end_date) }}・{{ issueDraft.period_sessions }} 堂・{{ formatCurrency(issueDraft.amount) }}<template v-if="issueDraft.due_date">・繳費期限 {{ fmtDate(issueDraft.due_date) }}</template>
          </p>
          <Alert v-if="issueError" tone="danger">{{ issueError }}</Alert>
        </div>
      </FormDialog>
      <Dialog :open="sheetWaiting" @update:open="(o) => { if (!o) $emit('close'); }">
        <DialogContent class="tw:sm:max-w-sm">
          <DialogHeader>
            <DialogTitle>載入中…</DialogTitle>
            <DialogDescription data-testid="ledger-sheet-loading">正在讀取帳務…</DialogDescription>
          </DialogHeader>
          <Skeleton class="tw:h-16 tw:w-full" />
        </DialogContent>
      </Dialog>
      <PaymentEntryModal :show="entryOpen" :row="entryRow" :mode="entryMode" :placement="sheetOnly ? 'right' : 'center'" :next-offer="sheetOnly && nextOffer" @close="onEntryClose" @confirmed="onEntryRecorded" @pending="onPanelChanged" @conflict="onEntryConflict" />
      <BillCorrectionDialog :open="correctingInvoiceId != null" :invoice-id="correctingInvoiceId" @update:open="(o) => { if (!o) correctingInvoiceId = null; }" @corrected="onBillCorrected" @changed="onBillCorrected" />
      <ReceiptMoveDialog
        :open="moving != null"
        :report-id="moving?.report_id ?? null"
        :student-id="Number(payload?.student?.id) || null"
        :student-name="payload?.student?.name || ''"
        :campus-id="Number(payload?.student?.campus_id) || null"
        :amount="moving?.amount || 0"
        :from-label="moving?.label || ''"
        @update:open="(o) => { if (!o) moving = null; }"
        @moved="onReceiptMoved"
        @changed="onBillCorrected"
      />
      <ReceiptModal :show="receiptOpen" :report-id="receiptReportId" :later-label="receiptLaterLabel" :return-focus-to="modalEl" @close="closeReceipt" />
      <PaymentSlipModal :show="slipOpen" :invoice-id="slipInvoiceId" :student-class-id="slipStudentClassId" :return-focus-to="modalEl" @close="slipOpen = false" />
  </template>
</template>

<script setup>
import { ymdInTaipei } from '@/lib/sessionDates.js';
import { computed, nextTick, onBeforeUnmount, reactive, ref, useId, watch } from 'vue';
import { formatDate as fmtDate } from '../lib/billingDocumentView.js';
import { splitOwed } from '../lib/studentBillingRows.js';
import { isDirectorRole } from '../lib/roleCapabilities.js';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { Label } from '@/components/ui/label';
import { Alert } from '@/components/ui/alert';
import { Skeleton } from '@/components/ui/skeleton';
import { TableCell, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FormDialog } from '@/components/app-overlay';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { StatusBadge, control, toneText } from '@/components/ui/page';
import { ChevronDown, ChevronRight, ChevronUp, X } from '@lucide/vue';
import {
  formatAccountingLedgerInvoiceLabel,
  formatLedgerCourseLabel,
  formatLedgerReceiptBillLine,
  formatLedgerAnomalyDetail,
  ledgerReceiptHelp,
  formatLedgerDriftLine,
  buildLedgerIssueReport,
} from '../lib/studentClassDisplay.js';
import { humanizeApiErrorMessage } from '../lib/humanizeApiErrorMessage.js';
import { confirmReport, voidReport as voidReportAction, voidInvoice as voidInvoiceAction } from '../lib/paymentActions.js';
import { FREE_GIFT_LABEL, INVOICE_STATUS_LABELS, REPORT_STATUS_LABELS, ZERO_REASON_FREE_GIFT, LEGACY_CONFIRMED_REPORT_HELP, canResolveLegacyPaidFlag, invoiceCoversCourse, isWaivedContract } from '../lib/courseMoneyState.js';
import LedgerCoverageDates from './LedgerCoverageDates.vue';
import BillingNotesPanel from './BillingNotesPanel.vue';
import ContractCard from './tuition/ContractCard.vue';
import { issuedBillRateNote } from '../lib/issuedBillRateNote.js';
import ReceiptModal from './ReceiptModal.vue';
import BillCorrectionDialog from './BillCorrectionDialog.vue';
import ReceiptMoveDialog from './ReceiptMoveDialog.vue';
import PaymentSlipModal from './PaymentSlipModal.vue';
import { useMonthlyRenewal } from '../composables/course-management/useMonthlyRenewal';
import PaymentEntryModal from './PaymentEntryModal.vue';
import PaymentAllocation from './tuition/PaymentAllocation.vue';
import { trackedFetch } from '../lib/loadingBar';
import { captureRequestScope, changedPageOwner, storedPageOwner } from '../lib/requestScope';
import {
  canShowReceiptCoverage,
  coverageFromReceipt,
  coverageFromSlip,
  invoiceCoverageUrl,
  receiptCoverageUrl,
} from '../lib/ledgerCoverageDates.js';

const EXCEPTION_PREVIEW = 2;
// 帳務重整 §3: 帳單 is the main table and starts open; 收款紀錄 / 已刪除課程備註 start folded for each student.
const fold = reactive({ inv: true, rcpt: false, voided: false });
const openCards = reactive(new Set()); // contract ids opened by hand; survives the reload every action triggers
const justRecorded = ref(null); // F-2: the 現在確認入帳 prompt after a 登記 save
const ledgerFellBack = ref(false); // sheet mode: the sheet could not open, so the visible ledger shows (reason, or load error)

const props = defineProps({
  show: Boolean, studentClassId: [Number, String], reportId: [Number, String], studentId: [Number, String], branchId: [Number, String], canStep: Boolean, studentWide: Boolean,
  // In-app #398: 'record' opens 登記收款 for the opened course once the ledger has loaded (only if its card offers it).
  initialAction: { type: String, default: null },
  // Course row 登記收款/補登收款: show only the right-side entry sheet (no ledger behind it). The ledger still loads and runs
  // every guard; if the form does not open (blocked or load error) the ledger shows with the reason.
  sheetEntry: Boolean,
  // Billing v3: the sheet also offers 儲存並看下一筆未繳; the page then opens the next row ('save-next').
  nextOffer: Boolean,
  // F-5a1: { [studentClassId]: { waive, void, settle } } from the page's alert rows (the old table's rules).
  rowActions: { type: Object, default: () => ({}) },
  canReportPackageClose: Boolean,
});

const emit = defineEmits(['close', 'changed', 'step', 'row-action', 'report-package-close', 'save-next']);
const documentsView = computed(() => props.initialAction === 'documents');

function actionsForCourse(course) {
  const actions = props.rowActions[Number(course.id)];
  if (!course.in_package && !course.package_id) return actions || null;
  // Monthly package members have no shared payment anchor. The ledger supplies membership for every course.
  return {
    ...actions,
    settle: false,
    settleBlockedReason: actions?.settleBlockedReason || '共用方案須整包核對，目前不能只結束其中一門課。',
    packageCloseReview: props.canReportPackageClose,
  };
}

function onContractRowAction(course, kind) {
  const courseId = Number(course.id);
  if (kind !== 'packageCloseReview') {
    emit('row-action', { kind, courseId });
    return;
  }
  if (!actionsForCourse(course)?.packageCloseReview) return;
  emit('report-package-close', {
    branchId: payload.value?.student?.campus_id,
    studentId: payload.value?.student?.id,
    courseId,
    packageId: course.package_id,
  });
}

function paymentHasReceipt(p) {
  return !p.is_void && p.report_status === 'confirmed' && Number.isSafeInteger(Number(p.report_id)) && Number(p.report_id) > 0;
}
function paymentReceiptReason(p) {
  if (p.is_void || p.report_status === 'voided') return '已撤銷，不提供有效收據';
  if (p.report_status === 'pending') return `${REPORT_STATUS_LABELS.pending}，尚無收據`;
  if (p.report_status === 'rejected') return '回報已退回，不提供收據';
  return '這筆收款未連結收據';
}
defineExpose({ reload: () => loadLedger(), focus: () => modalEl.value?.focus() });

// a11y: Esc closes, Tab stays inside the panel, focus returns to the opener.
const modalEl = ref(null);
let returnFocusEl = null;
// Esc closes the panel (Reka); while the reason field is open it only cancels that field.
function onSheetEscape(event) {
  if (!reasonAsk.value) return;
  event.preventDefault();
  closeReason(false);
}
// ↑/↓ moves to the adjacent student (Linear-style peek). Only when the drawer itself or a step button has focus,
// so arrows still work inside fields and selects.
function onStepKey(event) {
  if (!props.canStep || !['ArrowUp', 'ArrowDown'].includes(event.key)) return;
  const t = event.target;
  if (t !== modalEl.value && !t.classList?.contains('ledger-step')) return;
  event.preventDefault();
  emit('step', event.key === 'ArrowDown' ? 1 : -1);
}
// A different student keeps the drawer open: start at the top.
watch(() => [props.studentClassId, props.studentId], () => { if (modalEl.value) modalEl.value.scrollTop = 0; });
watch(() => props.show, async (open) => {
  if (open) {
    returnFocusEl = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    await nextTick();
    modalEl.value?.focus();
  } else if (returnFocusEl && !props.canStep) {
    const el = returnFocusEl;
    returnFocusEl = null;
    if (el.isConnected) el.focus();
  }
}, { immediate: true });

const loading = ref(false);
const error = ref('');
// #4551: a failed action (void report/invoice) is not a failed load: keep the ledger on screen, reread it, show the reason.
const actionError = ref('');
// A reason that is empty or too short used to do nothing at all, with no message (it read as 「按了沒反應」).
// One open reason request at a time; a new one, or any reload (closing, another student), cancels the old one.
const reasonAsk = ref(null);
let reasonBack = null; // the control that opened the field; focus returns there (Codex #5435)
function askReason(title, action, min) {
  reasonAsk.value?.resolve(null);
  reasonBack = document.activeElement;
  return new Promise((resolve) => {
    reasonAsk.value = { title, action, min, text: '', resolve };
    nextTick(() => document.getElementById('ledger-reason-input')?.focus());
  });
}
function closeReason(ok) {
  const ask = reasonAsk.value;
  if (!ask) return;
  reasonAsk.value = null;
  ask.resolve(ok ? ask.text.trim() : null);
  // The focused field is gone: keep focus inside the drawer so its Esc and Tab trap still work.
  const back = reasonBack;
  reasonBack = null;
  // After 送出 the ledger reloads and that button is replaced, so the drawer itself takes focus.
  nextTick(() => (!ok && back?.isConnected && modalEl.value?.contains(back) ? back : modalEl.value)?.focus?.());
}
const payload = ref(null);
const busyReportId = ref(null);
// in-app #522: receipts the server already refused to void (it said why); the card stops offering the same dead-end click.
const voidRefused = ref({});
// Not legacy_reversal_unreconciled (409): it can succeed after an admin repair, so the button stays for a retry.
const VOID_REFUSED_CODES = ['void_invoice_mismatch', 'void_course_refunded'];
watch(() => props.show, (open) => { if (open) voidRefused.value = {}; });
const busyInvoiceId = ref(null);
const expandedIds = ref(new Set());
const showAllExceptions = ref(false);
// in-app #446: the one action a director can take on a drift they cannot undo; the launcher opens pre-filled with IDs.
const reportToAdmin = (x) => {
  if (!currentLedger(ledgerRequestVersion)) return;
  const inv = (payload.value?.invoices || []).find((i) => Number(i.id) === Number(x.anomaly?.invoice_id));
  window.dispatchEvent(new CustomEvent('alltrue-open-bug-report', { detail: buildLedgerIssueReport(x.anomaly, inv, payload.value?.student?.id) }));
};
const showOtherReceipts = ref(false);
// 涵蓋上課日, loaded lazily per expanded row: { 'inv-41': { state, sessions, showAll } }.
const coverage = ref({});
const expandedReceiptIds = ref(new Set());

function getToken() {
  const session = JSON.parse(localStorage.getItem('alltrue_session') || 'null');
  return session?.access_token;
}

function needsAttention(inv) {
  return (inv.overpaid_amount || 0) > 0
    || (inv.outstanding_amount || 0) > 0
    || (inv.anomalies?.length || 0) > 0
    || (inv.payments || []).some((p) => p.application_status === 'overpayment_pending_review');
}

// What the folded 帳單 must not hide: a bill that disagrees with itself, an overpayment or a price note.
const invoiceWarn = (inv) => (inv.overpaid_amount || 0) > 0 || inv.amount_discrepancy || (inv.anomalies?.length || 0) > 0
  || (inv.payments || []).some((p) => p.application_status === 'overpayment_pending_review') || Boolean(rateNoteFor(inv));
const invoiceWarnCount = computed(() => (payload.value?.invoices || []).filter(invoiceWarn).length);

function isExpanded(id) {
  return expandedIds.value.has(Number(id));
}

function toggleExpand(id) {
  const next = new Set(expandedIds.value);
  const key = Number(id);
  if (next.has(key)) next.delete(key);
  else next.add(key);
  expandedIds.value = next;
  if (next.has(key)) ensureCoverage('inv', key);
}

function autoExpandAttention() {
  const next = new Set();
  for (const inv of payload.value?.invoices || []) {
    if (needsAttention(inv) && inv.payments?.length) next.add(Number(inv.id));
  }
  expandedIds.value = next;
  next.forEach((id) => ensureCoverage('inv', id));
}

function isReceiptExpanded(id) {
  return expandedReceiptIds.value.has(Number(id));
}

function toggleReceipt(id) {
  const next = new Set(expandedReceiptIds.value);
  const key = Number(id);
  if (next.has(key)) next.delete(key);
  else next.add(key);
  expandedReceiptIds.value = next;
  if (next.has(key)) ensureCoverage('rcpt', key);
}

function ensureCoverage(kind, id) {
  const entry = coverage.value[`${kind}-${id}`];
  if (!entry || entry.state === 'error') loadCoverage(kind, id);
}

function toggleCoverageAll(key) {
  const entry = coverage.value[key];
  if (entry) coverage.value = { ...coverage.value, [key]: { ...entry, showAll: !entry.showAll } };
}

// NFR-005: a failure here only marks this block; ledger amounts stay as loaded.
async function loadCoverage(kind, id) {
  const version = ledgerRequestVersion;
  if (!currentLedger(version)) return;
  const key = `${kind}-${id}`;
  const ledgerAtStart = payload.value;
  coverage.value = { ...coverage.value, [key]: { state: 'loading', sessions: [], showAll: false } };
  let next;
  try {
    const token = getToken();
    if (!token) throw new Error('no_token');
    const url = kind === 'inv' ? invoiceCoverageUrl(id) : receiptCoverageUrl(id);
    const resp = await trackedFetch(url, { headers: { Accept: 'application/json', Authorization: `Bearer ${token}` } });
    if (!resp.ok) throw new Error(`coverage_${resp.status}`);
    const json = await resp.json();
    const sessions = kind === 'inv' ? coverageFromSlip(json) : coverageFromReceipt(json, id);
    next = { state: 'ready', sessions, showAll: false };
  } catch {
    next = { state: 'error', sessions: [], showAll: false };
  }
  // Ignore a response that lands after the ledger was reloaded for another student.
  if (currentLedger(version) && payload.value === ledgerAtStart) coverage.value = { ...coverage.value, [key]: next };
}

let ledgerRequestVersion = 0;
const drafts = ref({});
const issueDraft = ref(null);
const issueError = ref('');
const issueBusy = ref(false);
const ledgerOwner = storedPageOwner();
let ownsView = captureRequestScope();
let disposed = false;

// This drawer can reopen in place. A new campus must never adopt a different signed-in user.
watch([() => props.show, () => props.branchId], ([open]) => {
  if (!open || disposed) return;
  if (changedPageOwner(ledgerOwner, storedPageOwner())) disposed = true;
  else ownsView = captureRequestScope();
}, { flush: 'sync' });

function currentLedger(version) {
  return !disposed && props.show && version === ledgerRequestVersion && ownsView();
}

let userMovedInLedger = false;
function keepLedgerPosition() {
  userMovedInLedger = true;
}
async function loadLedger() {
  closeReason(false); // the reload unmounts the reason field; cancel it rather than leave it hidden
  const requestVersion = ++ledgerRequestVersion;
  drafts.value = {};
  issueDraft.value = null;
  issueError.value = '';
  issueBusy.value = false;
  userMovedInLedger = false;
  loading.value = false;
  payload.value = null;
  if (!currentLedger(requestVersion)) return;
  const studentClassId = Number(props.studentClassId || 0);
  const reportId = Number(props.reportId || 0);
  const studentId = Number(props.studentId || 0);
  if (!studentClassId && !reportId && !studentId) {
    error.value = '缺少課程或收款資訊，無法開啟學生帳務。';
    return;
  }

  loading.value = true;
  error.value = '';
  actionError.value = '';
  showAllExceptions.value = false;
  coverage.value = {};
  expandedReceiptIds.value = new Set();
  let draftsReady;
  try {
    const token = getToken();
    if (!token) throw new Error('請先登入');
    const params = new URLSearchParams();
    if (studentClassId) params.set('student_class_id', String(studentClassId));
    if (reportId) params.set('report_id', String(reportId));
    if (studentId && !studentClassId && !reportId) params.set('student_id', String(studentId));
    if (props.branchId != null && props.branchId !== '') params.set('branch_id', String(Number(props.branchId)));

    const resp = await trackedFetch(`/api/v1/accounting/ledger?${params}`, {
      headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
    });
    const json = await resp.json().catch(() => ({}));
    if (!currentLedger(requestVersion)) return;
    if (!resp.ok) throw new Error(humanizeApiErrorMessage(json.message || `載入失敗（${resp.status}）`));
    payload.value = json;
    // Receipt lookup already shows every linked payment; lesson dates/notes stay on demand.
    if (documentsView.value) expandedIds.value = new Set();
    else autoExpandAttention();
    if (documentsView.value) fold.rcpt = true;
    const armed = pendingInitialAction != null;
    draftsReady = loadDrafts(requestVersion);
    runInitialAction(draftsReady, requestVersion);
    if (armed && !entryOpen.value) ledgerFellBack.value = true; // only the first load decides the fallback
  } catch (e) {
    if (!currentLedger(requestVersion)) return;
    ledgerFellBack.value = true;
    error.value = humanizeApiErrorMessage(e.message || '載入學生帳務失敗');
  } finally {
    if (currentLedger(requestVersion)) loading.value = false;
  }
  if (currentLedger(requestVersion) && payload.value) {
    await nextTick();
    if (!currentLedger(requestVersion)) return;
    if (documentsView.value) {
      const receiptsOnly = !hasScopedInvoice.value && !ledgerBothEmpty.value;
      const documents = modalEl.value?.querySelector(receiptsOnly ? '[data-testid="ledger-fold-receipts"]' : '[data-testid="ledger-fold-invoices"]');
      documents?.focus({ preventScroll: true });
      if (receiptsOnly || displayedInvoices.value.some((inv) => invoiceCoversCourse(inv, Number(props.studentClassId)))) {
        documents?.scrollIntoView?.({ block: 'start' });
        return;
      }
    }
    if (props.studentWide || !Number(props.studentClassId || 0)) return;
    const openedIndex = displayContractCourses.value.findIndex(isOpenedCourse);
    if (!userMovedInLedger) scrollToOpenedContract();
    // A ready draft can move the card. Follow only while the director hasn't taken control.
    void draftsReady?.then(async () => {
      await nextTick();
      if (!currentLedger(requestVersion) || userMovedInLedger) return;
      if (displayContractCourses.value.findIndex(isOpenedCourse) !== openedIndex) scrollToOpenedContract();
    });
  }
}

watch(() => [props.show, props.studentClassId, props.reportId, props.studentId, props.branchId], loadLedger, { immediate: true });

// In-app #396: opened from one course, the panel marks that contract card and scrolls to it,
// so the director does not have to scroll through every contract to find it.
// #3987: a student-wide launch passes an arbitrary first course only to load the ledger; it is not a course scope.
const isOpenedCourse = (c) => !props.studentWide && Number(props.studentClassId || 0) > 0 && Number(c?.id) === Number(props.studentClassId);
function scrollToOpenedContract() {
  if (props.studentWide || !Number(props.studentClassId || 0) || displayContractCourses.value.length < 2) return;
  const card = modalEl.value?.querySelector(`[data-testid="contract-card-${Number(props.studentClassId)}"]`);
  card?.scrollIntoView?.({ block: 'start' });
}

function uniqueInvoiceForCourse(courseId) {
  const matches = (payload.value?.invoices || []).filter((invoice) => invoiceCoversCourse(invoice, courseId));
  return matches.length === 1 ? matches[0] : null;
}

async function showInvoiceDocuments(courseId) {
  if (!canManageInvoices()) return;
  const invoice = uniqueInvoiceForCourse(courseId);
  if (!invoice) return;
  fold.inv = true;
  if (!isExpanded(invoice.id)) toggleExpand(invoice.id);
  await focusInvoiceToggle(invoice.id);
  // In-app #618: with one receipt on the bill there is nothing to choose, so open it; the expanded row alone read as "nothing happened".
  const withReceipt = (invoice.payments || []).filter(paymentHasReceipt);
  if (withReceipt.length === 1) viewReceipt(Number(withReceipt[0].report_id));
}

async function focusInvoiceToggle(invoiceId) {
  await nextTick();
  const rowToggle = modalEl.value?.querySelector(`[data-testid="ledger-invoice-toggle-${Number(invoiceId)}"]`);
  rowToggle?.focus({ preventScroll: true });
  rowToggle?.scrollIntoView?.({ block: 'center' });
}

// 開啟的是單一課程時，列表裡別的課程的帳單要標「其他課程」（#3894）。
const isOtherCourseInvoice = (inv) => {
  const scopeId = props.studentWide ? 0 : Number(payload.value?.scope?.student_class_id || 0);
  return !!scopeId && !invoiceCoversCourse(inv, scopeId);
};
// Document lookup starts with the opened contract, including combined invoices; no bill is hidden.
const displayedInvoices = computed(() => {
  const invoices = payload.value?.invoices || [];
  return documentsView.value ? [...invoices.filter((inv) => !isOtherCourseInvoice(inv)), ...invoices.filter(isOtherCourseInvoice)] : invoices;
});
// Empty-state is judged for the opened course when the API reports one, else student-wide.
const hasScopedInvoice = computed(() => (payload.value?.invoices || []).some((inv) => !isOtherCourseInvoice(inv)));
const ledgerBothEmpty = computed(() => !hasScopedInvoice.value && (payload.value?.receipts || []).every(isForeignReceipt));

const ledgerExceptions = computed(() => {
  const rows = [];
  const byReceipt = new Map(); // in-app #474: one card per receipt, however many checks it fails
  const invoiceById = new Map((payload.value?.invoices || []).map((inv) => [Number(inv.id), inv]));
  const history = (payload.value?.invoices || []).filter((inv) => inv.historical_course_missing);
  const historicalIds = new Set(history.map((inv) => Number(inv.id)));
  const historicalReports = new Set(history.flatMap((inv) => [...(inv.reports || []), ...(inv.payments || [])]).map((r) => Number(r.report_id)).filter((id) => id > 0));
  const uniqueOverpayReportId = (inv) => {
    if (!inv) return null;
    const unappliedRows = (inv.payments || []).filter((p) => !p.is_void
      && !['voided', 'refunded'].includes(p.application_status)
      && (Number(p.unapplied_amount || 0) > 0 || p.application_status === 'overpayment_pending_review'));
    if (!unappliedRows.length || unappliedRows.some((p) => !(Number(p.report_id) > 0))) return null;
    const overpayIds = [...new Set(unappliedRows.map((p) => Number(p.report_id)))];
    return overpayIds.length === 1 ? overpayIds[0] : null;
  };
  (payload.value?.anomalies || []).forEach((a, idx) => {
    const manual = a.action?.type === 'manual_review' || historicalIds.has(Number(a.invoice_id)) || historicalReports.has(Number(a.report_id));
    const inv = invoiceById.get(Number(a.invoice_id));
    const resolvedReportId = a.report_id || (a.code === 'overpayment_pending_review' && inv?.historical_course_missing ? uniqueOverpayReportId(inv) : null);
    const resolvedMessage = a.code === 'overpayment_pending_review' && inv?.historical_course_missing && /撤銷或轉到其他帳單/.test(a.message || '')
      ? `原課程已移除，這張帳單多收 ${formatCurrency(inv.overpaid_amount || 0)}，無法在這裡撤銷或轉移。請按「回報給總部」核對這筆多收。`
      : a.message;
    const anomaly = manual
      ? { ...a, ...(resolvedReportId ? { report_id: resolvedReportId } : {}), action: { ...a.action, type: 'manual_review' } }
      : a;
    const same = resolvedReportId ? byReceipt.get(resolvedReportId) : null;
    if (same) {
      same.codes.push(a.code);
      same.can_void = same.can_void || anomaly.action?.type === 'void_report';
      if (manual) Object.assign(same, { ask_hq: true, message: resolvedMessage, anomaly });
      return;
    }
    const row = {
      key: `a-${idx}-${a.code}-${resolvedReportId || 'na'}-${a.payment_id || 'na'}`,
      codes: [a.code],
      title: anomalyLabel(a.code),
      message: resolvedMessage,
      detail: formatLedgerAnomalyDetail(anomaly),
      report_id: resolvedReportId || null,
      can_void: anomaly.action?.type === 'void_report',
      ask_hq: manual,
      drift_line: formatLedgerDriftLine(inv),
      anomaly,
      severity: a.severity === 'critical' ? 0 : 1,
    };
    rows.push(row);
    if (resolvedReportId) byReceipt.set(resolvedReportId, row);
  });
  rows.forEach((row) => {
    // A server refusal wins over generic receipt advice, including duplicate anomaly cards (#5511).
    if (row.ask_hq) { row.can_void = false; row.detail = formatLedgerAnomalyDetail(row.anomaly); return; }
    const help = ledgerReceiptHelp(row.codes);
    if (help) Object.assign(row, help, { detail: '', action_label: '撤銷收據' });
  });
  (payload.value?.invoices || []).forEach((inv) => {
    const hasHistoricalOverpayCard = !!inv.historical_course_missing
      && rows.some((row) => row.codes?.includes('overpayment_pending_review') && Number(row.anomaly?.invoice_id) === Number(inv.id));
    (inv.payments || []).forEach((p) => {
      if (p.application_status !== 'overpayment_pending_review') return;
      if (hasHistoricalOverpayCard) return;
      rows.push({
        key: `p-${p.id}`,
        title: `多收 ${formatCurrency(p.unapplied_amount)}`,
        message: `${fmtDate(p.paid_at)} ${paymentMethodLabel(p.method)} ${formatCurrency(p.amount)}，比帳單多 ${formatCurrency(p.unapplied_amount)}`,
        detail: formatAccountingLedgerInvoiceLabel(inv),
        action_label: '撤銷這筆收款',
        hint: inv.historical_course_missing ? '原課程已移除，請按「回報給總部」核對這筆多收。' : '多收的錢沒有記進任何帳單。若是重複收款，按「撤銷這筆收款」。',
        report_id: p.report_id || null,
        can_void: !inv.historical_course_missing && !!p.report_id && !p.is_void,
        ask_hq: !!inv.historical_course_missing,
        drift_line: formatLedgerDriftLine(inv),
        anomaly: { code: 'overpayment_pending_review', invoice_id: inv.id, student_class_id: inv.student_class_id, ...(p.report_id ? { report_id: p.report_id } : {}) },
        severity: 1,
      });
    });
  });
  // Founder 2026-11-16 (80 such bills): an old 「0 元」 登記 left a NT$0 bill marked paid. It is not payment, and its
  // receipt sits out of sight with the 0 元 rows, so the way out is offered here: undo the receipt (the bill goes with
  // it), then record the real amount. A bill with no receipt left is voided from the bill list below.
  (payload.value?.invoices || []).forEach((inv) => {
    if (inv.status !== 'paid' || Number(inv.total_amount) !== 0 || inv.zero_amount_reason) return;
    // A fully refunded bill is NT$0 and paid too, but money moved on it: that is history, not a wrong 0 元 登記.
    if ((inv.payments || []).some((p) => Number(p.amount) !== 0)) return;
    const receipt = (inv.reports || []).find((r) => r.status === 'confirmed');
    if (receipt && rows.some((row) => Number(row.report_id) === Number(receipt.report_id))) return;
    rows.push({
      key: `z-${inv.id}`,
      codes: ['zero_amount_bill'],
      title: '這張帳單是 0 元，卻標成已繳',
      message: '收款被登記成 0 元，系統不算有收到錢。',
      detail: formatAccountingLedgerInvoiceLabel(inv),
      action_label: '撤銷 0 元收款',
      hint: inv.historical_course_missing ? '原課程已移除，請按「回報給總部」核對這張 0 元帳單。' : receipt
        ? '其實有收到錢：按「撤銷 0 元收款」，這張 0 元帳單會一起作廢，再照實際金額登記收款。'
        : (inv.can_direct_void ? '到下面「帳單」把這張 0 元帳單按「作廢」，再照實際金額登記收款。' : '這張 0 元帳單不能在這裡直接作廢，按「回報給總部」請總部處理。'),
      report_id: receipt ? receipt.report_id : null,
      can_void: !inv.historical_course_missing && !!receipt,
      ask_hq: !!inv.historical_course_missing,
      self_service: !inv.historical_course_missing && (!!receipt || !!inv.can_direct_void), // the fix is a button on this screen, not a report to an administrator
      anomaly: { code: 'zero_amount_bill', invoice_id: inv.id, student_class_id: inv.student_class_id, report_id: receipt?.report_id || null },
      severity: 1,
    });
  });
  rows.forEach((row) => {
    const why = row.report_id ? voidRefused.value[row.report_id] : '';
    if (why) Object.assign(row, { can_void: false, refused_message: why });
  });
  return rows.sort((a, b) => a.severity - b.severity);
});

// Default list = money that counts (已收 / 待核對入帳); rejected, voided and 0 元 rows sit under 其他紀錄.
const isMainReceipt = (r) => ['confirmed', 'pending'].includes(r.status) && Number(r.amount || 0) > 0;
const otherReceipts = computed(() => (payload.value?.receipts || []).filter((r) => !isMainReceipt(r)));
// in-app #521: when the panel is about one course, receipts of the student's other courses come last, under their own heading.
const receiptScopeId = computed(() => (props.studentWide ? 0 : Number(payload.value?.scope?.student_class_id || 0)));
const isForeignReceipt = (r) => {
  if (!receiptScopeId.value) return false;
  const memberIds = packageMemberIds(receiptScopeId.value);
  if (memberIds.includes(Number(r.student_class_id))) return false;
  const invoice = (payload.value?.invoices || []).find((inv) =>
    (Number(r.invoice_id) > 0 && Number(inv.id) === Number(r.invoice_id))
    || (inv.payments || []).some((p) => Number(p.report_id) === Number(r.report_id)));
  return !invoice || !memberIds.some((id) => invoiceCoversCourse(invoice, id));
};
const shownReceipts = computed(() => {
  const list = [...(payload.value?.receipts || []).filter(isMainReceipt), ...(showOtherReceipts.value ? otherReceipts.value : [])];
  return [...list.filter((r) => !isForeignReceipt(r)), ...list.filter(isForeignReceipt)];
});
const firstForeignReceiptId = computed(() => shownReceipts.value.find(isForeignReceipt)?.report_id ?? null);

// Suppress facts only for one unambiguous receipt whose details are already visible.
// Count all claimants, including records the current receipt filter hides.
const repeatedReceiptFacts = computed(() => {
  const repeated = new Map();
  if (!fold.inv || !canManageInvoices()) return repeated;

  const expanded = new Set(displayedInvoices.value
    .filter(inv => inv.status !== 'void' && (documentsView.value || isExpanded(inv.id)))
    .map(inv => Number(inv.id)));
  if (!expanded.size) return repeated;

  const receiptCountsByInvoice = new Map();
  const receiptCountsByPayment = new Map();
  for (const receipt of payload.value?.receipts || []) {
    const invoiceId = Number(receipt.invoice_id);
    const paymentId = Number(receipt.payment_id);
    receiptCountsByInvoice.set(invoiceId, (receiptCountsByInvoice.get(invoiceId) || 0) + 1);
    receiptCountsByPayment.set(paymentId, (receiptCountsByPayment.get(paymentId) || 0) + 1);
  }

  const byReport = new Map();
  const paymentCountsByReceiptNo = new Map();
  for (const invoice of displayedInvoices.value) {
    for (const payment of invoice.payments || []) {
      const receiptNo = String(payment.receipt_no ?? '').trim();
      if (receiptNo) paymentCountsByReceiptNo.set(receiptNo, (paymentCountsByReceiptNo.get(receiptNo) || 0) + 1);
      const reportId = Number(payment.report_id);
      if (!Number.isSafeInteger(reportId) || reportId <= 0) continue;
      byReport.set(reportId, byReport.has(reportId) ? null : { invoice, payment });
    }
  }
  for (const receipt of shownReceipts.value) {
    if (receipt.status !== 'confirmed' || !isMainReceipt(receipt) || receipt.history_read_only || isForeignReceipt(receipt)) continue;
    const reportId = Number(receipt.report_id);
    const linked = byReport.get(reportId);
    if (!linked) continue;

    const invoiceId = Number(linked.invoice.id);
    const payment = linked.payment;
    const paymentId = Number(receipt.payment_id);
    const receiptNo = String(payment.receipt_no ?? '').trim();
    if (!receiptNo || paymentCountsByReceiptNo.get(receiptNo) !== 1) continue;
    if (expanded.has(invoiceId) && invoiceId === Number(receipt.invoice_id) && receiptCountsByInvoice.get(invoiceId) === 1
      && Number.isSafeInteger(paymentId) && paymentId > 0 && paymentId === Number(payment.id) && receiptCountsByPayment.get(paymentId) === 1
      && paymentHasReceipt(payment) && Number.isFinite(Number(receipt.amount)) && Number(receipt.amount) === Number(payment.amount)
      && receipt.payment_date && payment.paid_at && fmtDate(receipt.payment_date) === fmtDate(payment.paid_at)
      && receipt.payment_method && receipt.payment_method === payment.method) {
      repeated.set(reportId, { invoiceId, receiptNo });
    }
  }
  return repeated;
});
// Which course a receipt belongs to: subject plus the contract's start date (display only).
function receiptCourseLabel(r) {
  const c = (payload.value?.courses || []).find((x) => Number(x.id) === Number(r.student_class_id));
  if (!c) return formatLedgerCourseLabel(r);
  return `${c.subject || '課程'}${c.start_date ? `（${c.start_date} 開始）` : ''}`;
}
const panelTitle = computed(() => (payload.value?.student?.name ? `${payload.value.student.name}的帳務` : '學生帳務'));
const owedSplit = computed(() => splitOwed((payload.value?.invoices || [])
  .filter((inv) => inv.status !== 'void')
  .map((inv) => ({ amount: inv.outstanding_amount, due_date: inv.due_date }))));
// 開啟單一課程、但未繳來自其他課程時，標題要說清楚是整個學生的金額。
const owedLabel = computed(() => {
  const scopeId = props.studentWide ? 0 : Number(payload.value?.scope?.student_class_id || 0);
  const others = (payload.value?.invoices || []).filter((inv) => inv.status !== 'void' && Number(inv.student_class_id) !== scopeId);
  const dueNow = splitOwed(others.map((inv) => ({ amount: inv.outstanding_amount, due_date: inv.due_date }))).now > 0; // 只算到今天已到期的，同 owedSplit
  return scopeId && dueNow ? '此學生到今天未繳（含其他課程）' : '到今天未繳';
});
const overpaidTotal = computed(() => Number(payload.value?.summary?.overpaid_total || 0));
// F-1: one-line conclusion. Only sums figures already on screen (owedSplit.now, pending receipts); no new money rule.
const pendingConfirmTotal = computed(() => (payload.value?.receipts || [])
  .filter((r) => r.status === 'pending').reduce((sum, r) => sum + Number(r.amount || 0), 0));
// F-1: the headline summarises the per-course state the cards below already show, so it cannot contradict them.
// Tutoring (#4699): the API flags every course (courses[].no_payment_obligation, the scope.no_payment_obligation rule);
// the scope flag still covers the opened course for an older payload.
const hasNoObligation = (c) => c.no_payment_obligation === true || c.class_type === 'tutoring'
  || (payload.value?.scope?.no_payment_obligation === true && Number(c.id) === Number(payload.value?.scope?.student_class_id));
const courseNeedsMoney = (c) => !(hasNoObligation(c) || isWaivedContract(c));
const conclusion = computed(() => {
  const cs = (payload.value?.courses || []).filter(courseNeedsMoney);
  const parts = [];
  if (cs.some((c) => owedFor(c.id) <= 0 && c.paid && payLineFor(c)?.legacyUnverified)) parts.push('需核對'); // same as the card's payline
  if (owedSplit.value.now > 0) parts.push(`未繳 ${formatCurrency(owedSplit.value.now)}`);
  if (pendingConfirmTotal.value > 0) parts.push(`待確認入帳 ${formatCurrency(pendingConfirmTotal.value)}`);
  if (cs.some((c) => !c.paid && owedFor(c.id) <= 0)) parts.push('還沒開帳單'); // same as the card's 還沒開帳單
  if (parts.length) return parts.join('・');
  return owedSplit.value.later > 0 ? '到今天沒有未繳' : '已收齊'; // a future-due bill is not 已收齊
});

const owedFor = (id) => (payload.value?.invoices || [])
  .filter((inv) => Number(inv.student_class_id) === Number(id))
  .reduce((sum, inv) => sum + Number(inv.outstanding_amount || 0), 0);
const courseInvoices = (id) => (payload.value?.invoices || [])
  .filter((inv) => Number(inv.student_class_id) === Number(id) && inv.status !== 'void');
// The server nets reversals per invoice (standing_payment = BillingPayableResolver::latestStandingReceipt); the screen only reads it.
const standingPayment = (inv) => (inv.standing_payment ? { date: String(inv.standing_payment.paid_at), amount: Number(inv.standing_payment.amount) } : null);
const lastInvoicePayment = (ids) => ids.flatMap((id) => courseInvoices(id)).map(standingPayment)
  .filter(Boolean).sort((a, b) => b.date.localeCompare(a.date))[0] || null;
// Pay line (spec 2.3): latest confirmed receipt = same source as the printed receipt; invoice payments next.
// #4150: the contract's PayDate / Charge / Paid flag are legacy metadata, not proof of a payment, so they never
// become a 繳費日 line; the card shows the neutral 需核對 note instead (G-009 dual truth, display only).
// Waiver and a current-term 免費／贈送 are server verdicts on the course row (ContractMoneyState::isWaived,
// Invoice::freeGiftHolds); neither is guessed here from balances, Stop or a gift marker on an old bill.
// A shared count-mode package is one obligation (#3753): markPackagePaid() flags every member, while the receipt and
// Payment stay on the member used for collection, so evidence is read across packageMemberIds (as pendingReportFor).
const payLineFor = (course) => {
  const ids = packageMemberIds(course.id);
  const rc = (payload.value?.receipts || [])
    .filter((r) => ids.includes(Number(r.student_class_id)) && r.status === 'confirmed' && Number(r.amount) > 0 && r.payment_date)
    .sort((a, b) => String(b.payment_date).localeCompare(String(a.payment_date)) || Number(b.report_id) - Number(a.report_id))[0];
  if (rc) return { date: String(rc.payment_date).slice(0, 10), amount: Number(rc.amount) };
  const paid = lastInvoicePayment(ids);
  if (paid) return paid;
  if (isWaivedContract(course)) return { waived: true };
  // in-app #428: a trial that carries its payment date has no invoice by design; the server derives this
  // (StudentClass::isTrialFeeRecordedByDate, same rule as legacy_paid_flag_only), so it is not 需核對 legacy data.
  // #4339 review: show that recorded date and the trial fee, never 還沒繳費 beside 已收清.
  // A package-created trial member carries Charge=0 (the fee lives on the package): show the date only, never NT$ 0.
  if (course.trial_fee_recorded_by_date === true && course.paid_at) return { date: course.paid_at, amount: Number(course.charge) > 0 ? Number(course.charge) : null };
  if (course.full_discount_settled === true) return { fullDiscount: true }; // #4656: settled by its NT$0 renewal bill
  return (course.paid_at || course.paid) && course.free_gift_settled !== true ? { legacyUnverified: true } : null;
};
const amountsFor = (id) => {
  const list = courseInvoices(id);
  if (!list.length) return null;
  const sum = (k) => list.reduce((t, inv) => t + Number(inv[k] || 0), 0);
  return { due: sum('total_amount'), received: sum('calculated_applied_amount'), owed: sum('outstanding_amount') };
};
const monthLinesFor = (id) => Object.fromEntries(courseInvoices(id).map((inv) => {
  const key = String(inv.billing_period || inv.period_start || '').slice(0, 7);
  const paid = standingPayment(inv);
  return [key, { due: Number(inv.total_amount || 0), paidDate: paid ? paid.date : '', paidAmount: Number(inv.calculated_applied_amount || 0),
    periodStart: inv.period_start, periodEnd: inv.period_end }];
}).filter(([k]) => k));
// #3753 (D18): members of one shared CoursePackage are one obligation; one pending report covers them all.
const packageMemberIds = (id) => {
  const pkg = (payload.value?.courses || []).find((c) => Number(c.id) === Number(id))?.package_id;
  return pkg ? (payload.value?.courses || []).filter((c) => c.package_id === pkg).map((c) => Number(c.id)) : [Number(id)];
};
const pendingReportFor = (id) => {
  const ids = packageMemberIds(id);
  const r = (payload.value?.receipts || []).find((x) => ids.includes(Number(x.student_class_id)) && x.status === 'pending');
  return r ? { report_id: Number(r.report_id), amount: Number(r.amount || 0), date: r.payment_date || '' } : null;
};
// Mirror the existing server refusal by report status (any member of a shared package counts), independently of payment display completeness.
const hasConfirmedReportFor = (id) => {
  const ids = packageMemberIds(id);
  return (payload.value?.receipts || []).some((r) => ids.includes(Number(r.student_class_id)) && r.status === 'confirmed');
};
// #4115: the issued-bill vs current-contract note for the bill row (display only).
const rateNoteFor = (inv) => {
  const course = (payload.value?.courses || []).find((c) => Number(c.id) === Number(inv.student_class_id));
  const note = course ? issuedBillRateNote(course, payload.value?.invoices) : null;
  return note && note.invoiceId === Number(inv.id) ? note : null;
};
// Contracts with money still due come first (PRD v2 §0.3).
const contractCourses = computed(() => [...(payload.value?.courses || [])].sort((a, b) => owedFor(b.id) - owedFor(a.id)));
// One card of a shared package carries its single payment action; the other members point to it. Lead = the member
// holding a pending report, else the first one that still needs payment (mixed states), else the first member.
// #3892 review: a legacy package whose bills are already open on several members stays actionable per member (each
// card records against its own bills) until reconciled; package-wide allocation is a follow-up.
const packageLeadOf = (c) => {
  if (!c.package_id) return c;
  const members = contractCourses.value.filter((x) => x.package_id === c.package_id);
  const pending = (payload.value?.receipts || []).find((r) => r.status === 'pending' && members.some((m) => Number(m.id) === Number(r.student_class_id)));
  if (!pending && members.filter((m) => owedFor(m.id) > 0).length > 1) return c;
  return (pending && members.find((m) => Number(m.id) === Number(pending.student_class_id)))
    // #4002: a tutoring member has no payment obligation (the server answers tutoring_no_payment_obligation),
    // so a payable regular member leads; the lines below stay as fallbacks (e.g. an all-tutoring package).
    || members.find((m) => !hasNoObligation(m) && !isWaivedContract(m) && (owedFor(m.id) > 0 || !m.paid))
    // #4205: a waiver is terminal (Paid=0 only), so a member that still owes leads before a waived one.
    || members.find((m) => !isWaivedContract(m) && (owedFor(m.id) > 0 || !m.paid))
    || members.find((m) => owedFor(m.id) > 0 || !m.paid) || members[0];
};
const packageLead = (c) => packageLeadOf(c).id === c.id;
// F-3: the lead card of a shared package names the members that follow it (empty when members are billed separately).
const sharedMembersOf = (c) => (c.package_id && packageLead(c)
  ? contractCourses.value.filter((m) => m.package_id === c.package_id && m.id !== c.id && !packageLead(m)).map((m) => m.subject) : []);
// Multiple existing member bills cannot share one batch: the first report blocks siblings. Keep explicit card actions.
const hasMultiplePackageBills = (c) => !!c.package_id && contractCourses.value.filter((m) => m.package_id === c.package_id && owedFor(m.id) > 0).length > 1;

// D18: every contract the card would offer 登記收款 for (no pending report, money due or not yet billed, not waived),
// oldest open invoice first; the allocation step fills the oldest and never exceeds what is owed.
const oldestOpenInvoice = (courseId) => (payload.value?.invoices || [])
  // directorRecord rejects invoices already marked paid or void.
  .filter((inv) => Number(inv.student_class_id) === Number(courseId) && Number(inv.outstanding_amount || 0) > 0 && !['paid', 'void'].includes(inv.status))
  .sort((a, b) => String(a.due_date || a.billing_period || a.issue_date || '').localeCompare(String(b.due_date || b.billing_period || b.issue_date || ''))
    || Number(a.id) - Number(b.id))[0];
const needsLegacyChoice = (course) => !payload.value?.scope?.no_payment_obligation && canResolveLegacyPaidFlag(course, {
  legacyUnverified: payLineFor(course)?.legacyUnverified === true, canResolveLegacy: canManageInvoices(),
  waived: isWaivedContract(course), pendingReport: pendingReportFor(course.id), sharedFollower: !packageLead(course),
});
const allocContracts = computed(() => (payload.value?.scope?.no_payment_obligation ? [] : contractCourses.value
  .filter((c) => !hasNoObligation(c) && !needsLegacyChoice(c) && !hasMultiplePackageBills(c) && packageLead(c) && !pendingReportFor(c.id) && !isWaivedContract(c) && (owedFor(c.id) > 0 || !c.paid))
  .map((c) => {
    const inv = oldestOpenInvoice(c.id);
    return { id: c.id, subject: c.subject, start_date: c.start_date, end_date: c.end_date, owed: Number(owedFor(c.id)) || 0, invoice_id: inv?.id || null, key: String(inv?.due_date || inv?.billing_period || inv?.issue_date || '~') };
  })
  .sort((a, b) => a.key.localeCompare(b.key) || a.id - b.id)));
// In-app #437: the director opened a course with nothing to collect and the button collected another one; say so plainly.
const payScopeText = computed(() => {
  const opened = contractCourses.value.find(isOpenedCourse);
  const subjects = [...new Set(allocContracts.value.map((c) => c.subject).filter(Boolean))].join('、');
  if (!opened || allocContracts.value.some((c) => c.id === opened.id) || !subjects) {
    return '此入口處理這位學生的可收款合約，不限於點開的課程；請在下一步確認科目與金額。';
  }
  // Only say "nothing to collect" when it is true; a shared-package or pending course is just left out of this button.
  return !(owedFor(opened.id) > 0) && (opened.paid || isWaivedContract(opened))
    ? `你點開的「${opened.subject}」目前沒有要收的款；這個按鈕是登記「${subjects}」的收款，下一步可再確認科目與金額。`
    : `這個按鈕是登記「${subjects}」的收款，不含你點開的「${opened.subject}」；「${opened.subject}」請看它自己的課程卡。`;
});
const allocating = ref(false);
// Back from the result page after money was reported (or confirmed there): the ledger behind it is stale.
// Money was booked from the allocation result: tell the list (and reload here unless 完成／back will).
function onAllocConfirmed() {
  emit('changed');
  if (!allocating.value) loadLedger();
}
async function onAllocClose(changed) {
  allocating.value = false;
  if (changed === true) await onPanelChanged();
}
async function onAllocDone() {
  allocating.value = false;
  await onPanelChanged();
}

// 開帳單 in place: only where the existing monthly-drafts endpoint has a ready draft for this contract;
// confirming uses the same renew-monthly request as 本月待開帳單 (no new money logic).
const { submit: submitRenewal } = useMonthlyRenewal({
  form: ref({}), warnings: ref([]), previewRequestId: ref(0),
  isModalOpen: () => false, currentCourseId: () => null,
});
const todayStr = () => ymdInTaipei();
async function loadDrafts(requestVersion) {
  if (!currentLedger(requestVersion)) return;
  try {
    const token = getToken();
    if (!token) return;
    const params = new URLSearchParams({ month: todayStr().slice(0, 7) });
    if (props.branchId != null && props.branchId !== '') params.set('branch_id', String(Number(props.branchId)));
    const resp = await trackedFetch(`/api/v1/accounting/monthly-drafts?${params}`, { headers: { Accept: 'application/json', Authorization: `Bearer ${token}` } });
    const json = await resp.json().catch(() => ({}));
    if (!currentLedger(requestVersion) || !resp.ok || !Array.isArray(json.data)) return;
    drafts.value = Object.fromEntries(json.data
      .filter((r) => r.status === 'ready' && r.proposed_end_date && r.proposed_end_date > todayStr())
      .map((r) => [Number(r.student_class_id), r]));
  } catch { /* The current request starts with no drafts. */ }
}
const draftFor = (id) => drafts.value[Number(id)] || null;
// Display priority never decides which shared contract owns payment or changes the allocation sequence.
function contractDisplayPriority(course) {
  if (!packageLead(course)) return 3;
  if (pendingReportFor(course.id)) return 0;
  if (owedFor(course.id) > 0) return 1;
  // The current term can be paid while the next monthly bill is ready to issue.
  if (draftFor(course.id) && !hasNoObligation(course) && !isWaivedContract(course)) return 2;
  return 3;
}
const subjectOrder = new Intl.Collator('zh-Hant', { numeric: true });
const contractOrderDate = (c) => /^\d{4}-\d{2}-\d{2}(?:$|[ T])/.test(String(c.start_date || '')) ? String(c.start_date).slice(0, 10) : '';
const displayContractCourses = computed(() => contractCourses.value
  .map((course) => ({ course, priority: contractDisplayPriority(course) }))
  .sort(({ course: a, priority: aPriority }, { course: b, priority: bPriority }) =>
    aPriority - bPriority
    || subjectOrder.compare(String(a.subject || ''), String(b.subject || ''))
    || contractOrderDate(b).localeCompare(contractOrderDate(a))
    || Number(b.id) - Number(a.id))
  .map(({ course }) => course));
// in-app #665: finished and fully paid contracts pile up over the years. They fold behind one line (open items first,
// as Stripe / QuickBooks list Open before Paid); the contract the drawer was opened on is never folded.
const showDoneContracts = ref(false);
const isDoneContract = (c) => c.paid === true && !payLineFor(c)?.legacyUnverified && !(owedFor(c.id) > 0)
  && !pendingReportFor(c.id) && !draftFor(c.id) && !isOpenedCourse(c) && autoConfirmId.value !== Number(c.id)
  && !openCards.has(Number(c.id)) // a card opened by hand (maybe with an unsaved note) stays
  // any warning the card would show keeps it in view
  && (!c.record_block || c.record_block.code === 'course_already_paid') && !c.amount_pending_confirmation
  && !(Array.isArray(c.lessons_outside_contract) && c.lessons_outside_contract.length)
  // A count contract's end date alone does not prove its lessons are used up (R109): it must be closed or at 0 left.
  && (c.stop === true || c.schedule_mode === 'date' || (c.remaining_sessions != null && Number(c.remaining_sessions) <= 0))
  && /^\d{4}-\d{2}-\d{2}/.test(String(c.end_date || '')) && String(c.end_date).slice(0, 10) < todayStr();
const doneContractCourses = computed(() => {
  const done = displayContractCourses.value.filter(isDoneContract);
  return done.length >= 2 ? done : []; // one old card is not clutter
});
const shownContractCourses = computed(() => (showDoneContracts.value || !doneContractCourses.value.length
  ? displayContractCourses.value : displayContractCourses.value.filter((c) => !doneContractCourses.value.includes(c))));
const packageCloseNoticePrefix = useId();
const sharedPackageCloseNotices = computed(() => {
  const counts = new Map();
  for (const course of displayContractCourses.value) {
    const reason = actionsForCourse(course)?.settleBlockedReason;
    if (reason) counts.set(reason, (counts.get(reason) || 0) + 1);
  }
  return new Map([...counts]
    .filter(([, count]) => count > 1)
    .map(([reason], index) => [reason, `${packageCloseNoticePrefix}-package-close-${index}`]));
});
function openIssue(draft) {
  if (!currentLedger(ledgerRequestVersion) || issueBusy.value) return;
  issueError.value = '';
  issueDraft.value = draft;
}
const closeIssue = () => { issueDraft.value = null; };
async function submitIssue() {
  const d = issueDraft.value;
  const version = ledgerRequestVersion;
  const valid = () => currentLedger(version) && issueDraft.value === d;
  if (!d || issueBusy.value || !valid()) return;
  const sameScope = ownsView;
  issueBusy.value = true;
  issueError.value = '';
  try {
    const out = await submitRenewal({ id: d.student_class_id }, d.proposed_end_date, valid);
    if (!valid()) {
      // The bill exists even though this drawer moved on: leave the drawer alone, but the list must reread.
      if (out.status === 'ok' && sameScope()) emit('changed');
      return;
    }
    if (out.status !== 'ok') { issueError.value = out.message || '請重新登入後再試'; return; }
    issueDraft.value = null;
    await onPanelChanged();
  } catch {
    if (valid()) issueError.value = '連線失敗，請稍後再試';
  } finally {
    if (valid()) issueBusy.value = false;
  }
}

// PRD v2 D2/D9: 登記收款 (step 1) opens the existing entry form inside the panel.
const entryOpen = ref(false);
const entryRow = ref(null);
const entryMode = ref('record');
const sheetOnly = computed(() => props.sheetEntry && !ledgerFellBack.value);
// In sheet-entry mode the panel stays hidden while the entry form or the confirm prompt is up, even if the ledger read fails meanwhile:
// opening it then would put it on top of the form in the layer stack.
const sheetActive = computed(() => !(sheetOnly.value || (props.sheetEntry && (entryOpen.value || justRecorded.value))));
function onEntryClose() {
  entryOpen.value = false;
  if (sheetOnly.value) emit('close');
}
function openEntry(course, mode = 'record') {
  if (mode === 'legacy-backfill' && hasConfirmedReportFor(course.id)) {
    initialActionNote.value = LEGACY_CONFIRMED_REPORT_HELP;
    return;
  }
  entryMode.value = mode;
  // Oldest open invoice first (PRD v2 D18); no invoice yet → amount left for the director.
  const oldest = oldestOpenInvoice(course.id);
  // in-app #432: no open bill on a monthly contract → the month and amount the server will check (collection_period).
  const collect = oldest ? null : course.collection_period;
  // in-app #623: an unbilled count contract owes its fee (Founder Q3, #4582); show it as the estimate instead of a bare 還沒開帳單.
  // Same test as 登記這筆 (isUnbilledCountOwingFee): package, stopped, 金額待確認 or server-blocked contracts get none.
  const countFee = !oldest && !collect && mode === 'record' && isUnbilledCountOwingFee(course) ? Number(course.charge) : null;
  entryRow.value = {
    id: course.id,
    charge: mode === 'legacy-backfill' ? (course.current_contract_charge ?? course.charge) : course.charge,
    current_contract_rate_positive: course.current_contract_rate_positive,
    student_name: payload.value?.student?.name,
    subject: course.subject,
    invoice_id: oldest?.id,
    billing_period: oldest ? oldest.billing_period : collect?.billing_period,
    billing_period_start: oldest?.period_start || undefined,
    billing_period_end: oldest?.period_end || undefined,
    ...(collect ? { estimated_amount: Number(collect.amount) } : countFee != null ? { estimated_amount: countFee } : {}),
    payable_status: oldest ? 'invoiced' : 'unbilled',
    payable_amount: oldest ? Number(oldest.outstanding_amount) : null,
    payable_outstanding: oldest ? Number(oldest.outstanding_amount) : null,
  };
  entryOpen.value = true;
}
// #398/#405: same step as the 待處理 queue — after 確認入帳 the receipt opens here; 稍後再開 keeps it in 收款紀錄.
const receiptOpen = ref(false);
const receiptReportId = ref(null);
const receiptLaterLabel = ref('');
function closeReceipt() {
  receiptOpen.value = false;
  if (sheetOnly.value) emit('close');
}
function openReceipt(reportId) {
  fold.rcpt = true; // the receipt step sits on 收款紀錄
  receiptReportId.value = Number(reportId);
  receiptLaterLabel.value = '稍後再開';
  receiptOpen.value = true;
}
// In-app #425: viewing a confirmed row's receipt is not the post-確認入帳 step, so no 稍後再開 label.
function viewReceipt(reportId) {
  openReceipt(reportId);
  receiptLaterLabel.value = '';
}
// In-app #425: 繳費單 on a contract card, same modal and request as the 帳務中心 list (oldest open bill first).
const slipOpen = ref(false);
const slipInvoiceId = ref(null);
const slipStudentClassId = ref(null);
function openSlip(course) {
  const inv = oldestOpenInvoice(course.id);
  slipInvoiceId.value = inv ? Number(inv.id) : null;
  slipStudentClassId.value = inv ? null : Number(course.id);
  slipOpen.value = true;
}
watch(() => [props.show, props.studentClassId, props.studentId, props.reportId, props.branchId], () => { receiptOpen.value = false; });
watch(() => [props.show, props.studentClassId, props.studentId, props.reportId, props.branchId], () => { fold.inv = true; fold.rcpt = fold.voided = false; openCards.clear(); });
watch(() => [props.show, props.studentClassId, props.studentId], () => { slipOpen.value = false; });

// In-app #398: 「登記繳費回報」 from 課程查找 lands on the entry form, with the ledger behind it. Armed once per open;
// a course whose card would not offer 登記這筆 (pending report, waived, tutoring, package member) just shows the ledger.
let pendingInitialAction = null;
watch(() => props.show, (open) => { pendingInitialAction = open ? props.initialAction : null; }, { immediate: true });
const initialActionNote = ref('');
watch(() => [props.show, props.studentClassId, props.studentId, props.reportId, props.branchId], ([open], [wasOpen]) => {
  // An issue shortcut belongs to the original row, including while its first ledger is loading.
  if (!open || !wasOpen) return;
  if (pendingInitialAction === 'issue') pendingInitialAction = null;
  initialActionNote.value = '';
});
watch(() => props.show, () => { initialActionNote.value = ''; ledgerFellBack.value = false; });
watch(() => entryOpen.value && entryMode.value === 'legacy-backfill' && hasConfirmedReportFor(entryRow.value?.id), (blocked) => {
  if (blocked) {
    entryOpen.value = false; initialActionNote.value = LEGACY_CONFIRMED_REPORT_HELP;
    if (props.sheetEntry) ledgerFellBack.value = true; // the visible ledger shows the reason
  }
});
// Sheet mode: another row's 登記收款 while open (same show, new course) re-arms the pending action for that course.
watch(() => props.studentClassId, () => {
  if (!props.show || !props.sheetEntry) return;
  pendingInitialAction = props.initialAction;
  ledgerFellBack.value = false;
  entryOpen.value = false;
  justRecorded.value = null;
});
// Sheet mode invariant: while open, one of form, confirm prompt, receipt, loading sheet or the fallback ledger is visible, never nothing.
const sheetWaiting = computed(() => props.show && sheetOnly.value && !entryOpen.value && !justRecorded.value && !receiptOpen.value);
let waitTimer = null;
watch(sheetWaiting, (waiting) => {
  clearTimeout(waitTimer);
  if (waiting) waitTimer = setTimeout(() => { ledgerFellBack.value = true; }, 10000); // ledger never answered: show it with its own error/retry
}, { immediate: true });
onBeforeUnmount(() => {
  disposed = true;
  ++ledgerRequestVersion;
  clearTimeout(waitTimer);
  closeReason(false);
});
// F-2: 'confirm' (list row 確認入帳) asks the card's own confirm question straight away.
const autoConfirmId = ref(null);
const autoReject = ref(false); // 'reject' reuses the same lead-card lookup, then asks for the reason
watch(() => props.show, () => { autoConfirmId.value = null; autoReject.value = false; showDoneContracts.value = false; });
async function runInitialAction(draftsReady, requestVersion) {
  const action = pendingInitialAction;
  pendingInitialAction = null;
  const id = Number(props.studentClassId || 0);
  if (action === 'confirm' || action === 'reject') {
    autoReject.value = action === 'reject';
    // A shared package shows its one pending report on the lead card, which may not be the alert's anchor id.
    const course = contractCourses.value.find((c) => Number(c.id) === id);
    const leadId = course ? Number(packageLeadOf(course).id) : id;
    if (pendingReportFor(leadId)) autoConfirmId.value = leadId;
    return;
  }
  if (action === 'issue') {
    // Spec T3: 開帳單 on the list row asks the same 開立這期帳單？ question as the card button.
    await draftsReady;
    // The drawer may have moved to another student (↑/↓) or closed while the drafts loaded.
    if (!currentLedger(requestVersion) || Number(props.studentClassId || 0) !== id) return;
    const draft = draftFor(id);
    if (draft) openIssue(draft);
    else initialActionNote.value = '這門課目前沒有可以開立的帳單。';
    return;
  }
  if (action === 'legacy-backfill') {
    // In-app #490: row button 補登收款 → straight to the back-fill form; anything else just shows the ledger.
    const legacy = contractCourses.value.find((c) => Number(c.id) === id);
    if (legacy && needsLegacyChoice(legacy)) openEntry(legacy, 'legacy-backfill');
    return;
  }
  if (action !== 'record' && action !== 'record-unbilled') return;
  const course = contractCourses.value.find((c) => Number(c.id) === id);
  if (action === 'record-unbilled') {
    if (course && canRecordUnbilledCountCourse(course, id)) openEntry(course);
    else initialActionNote.value = course?.record_block?.message || '課程或帳單狀態已更新，請先核對下方資料後再登記收款。';
    return;
  }
  if (!course) return;
  if (needsLegacyChoice(course)) {
    if (hasConfirmedReportFor(course.id)) {
      initialActionNote.value = LEGACY_CONFIRMED_REPORT_HELP;
      return;
    }
    initialActionNote.value = '這門課只有舊資料標記已收，請先在課程卡確認是否已收款，再從卡片的「⋯」選擇補登收款或改成未繳。';
    return;
  }
  if (allocContracts.value.some((c) => Number(c.id) === id)) {
    openEntry(course);
    return;
  }
  // Say why the form did not open (the same conditions the card uses), instead of falling back silently.
  initialActionNote.value = recordBlockedReason(course);
}
/** An open, unbilled count contract that owes its fee (no live bill, not stopped / paid / 金額待確認 / server-blocked, not a package member). */
function isUnbilledCountOwingFee(course) {
  const id = Number(course.id);
  return course.schedule_mode === 'count' && !course.in_package && !course.package_id
    && !course.stop && !course.paid && !course.amount_pending_confirmation
    && Number(course.charge) > 0
    && !course.record_block // the server would refuse this record (RecordGate)
    && !payload.value?.invoices?.some((inv) => inv.status !== 'void' && invoiceCoversCourse(inv, id));
}
function canRecordUnbilledCountCourse(course, id) {
  return canManageInvoices() && Number(payload.value?.scope?.student_class_id) === id
    && isUnbilledCountOwingFee(course)
    && allocContracts.value.some((c) => Number(c.id) === id);
}
function recordBlockedReason(c) {
  if (payload.value?.scope?.no_payment_obligation || hasNoObligation(c)) return '輔導課不用繳費，所以沒有打開登記表。';
  if (pendingReportFor(c.id)) return '這門課已有待確認入帳的回報，請在下面的課程卡按「確認入帳」，或從「⋯」退回。';
  if (isWaivedContract(c)) return '這門課已確認不收，所以沒有打開登記表。';
  if (c.package_id) return '這是共用方案，請在下面的課程卡處理收款。';
  if (c.record_block?.message) return c.record_block.message; // the server's own refusal (RecordGate)
  return '這門課目前沒有要收的款，所以沒有打開登記表。';
}

async function onEntryConflict() {
  await loadLedger();
  emit('changed');
}

// F-2: a recorded (pending) report offers 現在確認入帳; legacy backfill is already confirmed and offers nothing.
const justRecordedAmount = computed(() => {
  const r = (payload.value?.receipts || []).find((x) => Number(x.report_id) === justRecorded.value?.reportId);
  return r ? Number(r.amount) : null;
});
const drawerScope = () => `${props.show}|${props.branchId}|${props.studentClassId}|${props.studentId}|${props.reportId}`;
async function onEntryRecorded(result) {
  const reportId = Number(result?.report_id);
  const offer = entryMode.value === 'record' && result?.status === 'pending' && reportId > 0 && canManageInvoices();
  const scope = drawerScope();
  const owner = ownsView;
  await onPanelChanged();
  if (disposed || !owner() || !props.show || scope !== drawerScope()) return;
  // 儲存並看下一筆未繳: hand over to the next row.
  if (result?.save_and_next && sheetOnly.value && scope === drawerScope()) { emit('save-next'); return; }
  // The director may have stepped to another student while the ledger reloaded: offer only for a drawer that still shows this report.
  const stillHere = scope === drawerScope()
    && (payload.value?.receipts || []).some((r) => Number(r.report_id) === reportId && r.status === 'pending');
  if (offer && stillHere) justRecorded.value = { reportId, busy: false, error: '' };
  // #6124 item 2: the director's record came back posted; show its receipt, only on the ledger that holds that report.
  else if (entryMode.value === 'record' && result?.status === 'confirmed' && Number.isSafeInteger(reportId) && reportId > 0
    && (payload.value?.receipts || []).some((r) => Number(r.report_id) === reportId && r.status === 'confirmed')) openReceipt(reportId);
  else if (sheetOnly.value && scope === drawerScope()) emit('close'); // sheet flow: no confirm offer (same conditions as the ledger prompt), nothing left to show
}
function dismissRecorded() {
  if (justRecorded.value?.busy) return; // a confirm is in flight
  justRecorded.value = null;
  if (sheetOnly.value) emit('close');
}
let promptSeq = 0;
async function confirmJustRecorded() {
  const cur = justRecorded.value;
  if (!cur || cur.busy) return;
  const seq = ++promptSeq;
  justRecorded.value = { ...cur, busy: true, error: '', seq };
  const scope0 = drawerScope();
  const owner = ownsView;
  const res = await confirmReport(cur.reportId);
  if (disposed || !owner()) return;
  // A dismissed or replaced prompt must not come back (or confirm a report the drawer no longer shows).
  const same = justRecorded.value?.seq === seq;
  if (!res.ok) { if (same) justRecorded.value = { ...cur, busy: false, error: res.message }; return; }
  if (sheetOnly.value) {
    // The pending report was verified on this ledger. The confirmation succeeded. Never post another payment.
    if (same && props.show && scope0 === drawerScope()) {
      justRecorded.value = null;
      openReceipt(cur.reportId);
    }
    emit('changed');
    return;
  }
  if (same) justRecorded.value = null;
  const scope = drawerScope();
  await onPanelChanged();
  if (same && owner() && !disposed && props.show && scope0 === scope && scope === drawerScope()) openReceipt(cur.reportId);
}
watch(() => props.show, () => { justRecorded.value = null; });

async function onPanelChanged() {
  entryOpen.value = false;
  // A write succeeded: closing or stepping during the reload must not hide it from the list. Only another account or campus does.
  const sameScope = ownsView;
  await loadLedger();
  if (sameScope()) emit('changed');
}

const visibleExceptions = computed(() => (
  showAllExceptions.value
    ? ledgerExceptions.value
    : ledgerExceptions.value.slice(0, EXCEPTION_PREVIEW)
));

function getAuthRole() {
  const session = JSON.parse(localStorage.getItem('alltrue_session') || 'null');
  return session?.user?.role || session?.role || '';
}

async function voidReport(reportId) {
  if (!reportId || !isDirectorRole(getAuthRole())) return;
  const reason = await askReason('撤銷這筆收款（帳單金額不變）。請寫原因：', '撤銷', 1);
  if (reason == null) return; // cancelled
  busyReportId.value = reportId;
  try {
    const res = await voidReportAction(reportId, reason.trim());
    if (!res.ok) {
      if (VOID_REFUSED_CODES.includes(res.code) && res.message) voidRefused.value = { ...voidRefused.value, [reportId]: res.message };
      throw new Error(res.message);
    }
    await loadLedger();
    emit('changed');
  } catch (e) {
    const msg = humanizeApiErrorMessage(e.message || '撤銷失敗');
    await loadLedger(); // the outcome may be uncertain (network/5xx): reread the authoritative ledger before the next write
    if (!error.value) actionError.value = msg;
  } finally {
    busyReportId.value = null;
  }
}

const canManageInvoices = () => isDirectorRole(getAuthRole());
const canDirectVoidInvoice = (invoice) => canManageInvoices() && !invoice?.historical_course_missing && !!invoice?.can_direct_void;
const canExceptionVoidInvoice = (invoice) => canManageInvoices() && !invoice?.historical_course_missing && !!invoice?.can_exception_void;
const canCorrectInvoice = (invoice) => canManageInvoices() && !invoice?.historical_course_missing && !!invoice?.can_correct;
const correctingInvoiceId = ref(null);
// 收據移到正確帳單 (#5113): the server hint says the move is on for this student's campus; the dialog's own answers decide the rest.
const MOVE_CODES = ['receipt_without_invoice']; // not confirmed_receipt_without_payment: the backend mostly refuses that shape
const moving = ref(null); // { report_id, amount, label }
const canMoveReceipt = (r) => canManageInvoices() && !!payload.value?.can_reassign_receipt && !r?.history_read_only
  && !!(r?.payment_id || r?.invoice_id) && Number(r?.amount) > 0; // the service finds the source bill from one of these
// manual_review = the server's read-only history judgment (#5516); ask_hq alone is generic receipt advice, not a refusal.
const canMoveException = (x) => !!x.report_id && x.anomaly?.action?.type !== 'manual_review' && x.codes?.some((c) => MOVE_CODES.includes(c))
  && canMoveReceipt((payload.value?.receipts || []).find((r) => Number(r.report_id) === Number(x.report_id)));
function openMove(reportId) {
  const r = (payload.value?.receipts || []).find((x) => Number(x.report_id) === Number(reportId));
  if (r) moving.value = { report_id: Number(r.report_id), amount: Number(r.amount), label: `${receiptCourseLabel(r)}，${formatLedgerReceiptBillLine(r)}` };
}
async function onReceiptMoved() {
  await loadLedger();
  emit('changed');
}
async function onBillCorrected() {
  await loadLedger();
  emit('changed');
}
const isBusyInvoice = (invoice) => busyInvoiceId.value === invoice?.id;

async function voidInvoice(invoice, mode) {
  if (!invoice?.id || !canManageInvoices()) return;
  const isException = mode === 'exception';
  const actionLabel = isException ? '更正並作廢' : '作廢';
  // #6124: an old month cannot be billed again from the app, so say it where the bill is voided, not in the list's warning.
  const month = String(invoice.billing_period || '').slice(0, 7);
  const oldMonth = month && month < todayStr().slice(0, 7) ? '舊月份作廢後不能自己重開，金額要改請先「回報給總部」。' : '';
  const reason = await askReason(`${oldMonth}請輸入${actionLabel}原因（至少 2 個字，會保留稽核紀錄）`, actionLabel, 2);
  if (reason == null) return; // cancelled

  busyInvoiceId.value = invoice.id;
  try {
    const res = await voidInvoiceAction(invoice.id, reason.trim(), { exception: isException });
    if (!res.ok) throw new Error(res.message);
    await loadLedger();
    emit('changed');
  } catch (e) {
    const msg = humanizeApiErrorMessage(e.message || `${actionLabel}失敗`);
    await loadLedger(); // the outcome may be uncertain (network/5xx): reread the authoritative ledger before the next write
    if (!error.value) actionError.value = msg;
  } finally {
    busyInvoiceId.value = null;
  }
}

const labelMap = (map, key) => map[key] || key || '—';
const formatCurrency = (value) => 'NT$ ' + Number(value || 0).toLocaleString('zh-TW');
const signedCurrency = (value) => `${Number(value || 0) > 0 ? '+' : Number(value || 0) < 0 ? '-' : ''}${formatCurrency(Math.abs(Number(value || 0)))}`;
const formatPeriod = (period) => !period ? '—' : (String(period).split('-').length === 2 ? String(period).replace('-', '/') : period);
const paymentMethodLabel = (method) => labelMap({ cash: '現金', transfer: '匯款', void: '更正收款',
  transfer_out: '額度轉出', transfer_in: '額度轉入', transfer_reversal_out: '還原轉出', transfer_reversal_in: '還原轉入' }, method);
const invoiceStatusLabel = (status) => labelMap(INVOICE_STATUS_LABELS, status);
const reportStatusLabel = (status) => labelMap(REPORT_STATUS_LABELS, status);
const applicationStatusLabel = (status) => labelMap({ applied: '已收', partially_applied: '已收超額', overpayment_pending_review: '多收', voided: '已撤銷', refunded: '已退費', transferred: '額度異動' }, status);
const invoiceStatusClass = (status) => labelMap({
  paid: 'success',
  unpaid: 'danger',
  partial: 'warning',
  void: 'neutral',
  estimate: 'neutral',
}, status);
const reportStatusClass = (status) => labelMap({
  confirmed: 'success',
  pending: 'warning',
  voided: 'neutral',
  rejected: 'neutral',
}, status);
const applicationStatusClass = (status) => labelMap({
  transferred: 'neutral',
  applied: 'success',
  partially_applied: 'warning',
  overpayment_pending_review: 'danger',
  voided: 'neutral',
}, status);
const anomalyLabel = (code) => labelMap({
  overpayment_pending_review: '多收',
  duplicate_effective_payments: '同一張帳單收了多次',
  paid_amount_mismatch: '帳單金額對不上',
  paid_status_with_balance: '標示已收，但還有餘額',
  open_status_without_balance: '標示未繳，但金額已收足',
  payment_without_receipt: '收款缺少收據',
  receipt_without_payment: '收據缺少收款',
  receipt_without_invoice: '收據尚未對到帳單',
  confirmed_receipt_without_payment: '已確認收據缺少收款',
  receipt_payment_outside_ledger: '收據收款不在本學生帳本',
}, code) || '需注意';
</script>
