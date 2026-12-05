<template>
  <div class="payroll-page">
    <PageHeader
      title="兼職老師薪資"
      context="依有效到班點名計薪；評量表不影響薪資計算。"
      class="tw:mb-4"
      data-guide="payroll-header"
    >
      <template #actions>
        <div class="tw:grid tw:w-full tw:grid-cols-2 tw:gap-2 tw:md:w-auto">
          <Button type="button" variant="outline" :class="control.page" class="tw:h-auto tw:min-h-12 tw:min-w-0 tw:px-2 tw:whitespace-normal" :disabled="!canOpenRules" :aria-busy="hasPendingRateSave" @click="openRulesModal">
            薪資計算設定
          </Button>
          <Button type="button" :class="control.page" class="tw:h-auto tw:min-h-12 tw:min-w-0 tw:px-2 tw:whitespace-normal" :disabled="loading || exporting" :aria-busy="exporting" @click="doExport">
            {{ exporting ? '匯出中…' : '匯出 CSV' }}
          </Button>
        </div>
      </template>
    </PageHeader>

    <div class="payroll-card">
      <div ref="payrollFilters" role="group" aria-label="薪資篩選" tabindex="-1" class="tw:mb-4 tw:grid tw:min-w-0 tw:gap-3 tw:sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
        <label class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
          月份
          <input ref="lockMonthInput" v-model="selectedMonth" type="month" :class="payrollFilterField" @input="loadData" />
        </label>
        <label class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
          搜尋老師
          <input v-model="searchQ" type="search" :class="payrollFilterField" @input="debouncedLoad" />
        </label>
      </div>

      <SectionCard v-if="loading" role="status" aria-label="正在載入兼職薪資" aria-busy="true">
        <div class="tw:grid tw:grid-cols-2 tw:gap-3 tw:p-3 tw:lg:grid-cols-4" aria-hidden="true">
          <Skeleton v-for="item in 4" :key="item" class="tw:h-18 tw:motion-reduce:animate-none" />
        </div>
      </SectionCard>
      <Alert v-else-if="error" tone="danger" title="無法載入兼職薪資" class="tw:text-tpl-body">
        <div class="tw:mt-2 tw:flex tw:flex-wrap tw:items-center tw:gap-3">
          <p class="tw:min-w-0 tw:flex-1 tw:text-tpl-body">薪資資料暫時無法載入，請稍後再試。</p>
          <Button type="button" variant="outline" :class="control.row" @click="loadData">重試</Button>
        </div>
      </Alert>
      <StatStrip v-else aria-label="兼職薪資摘要" class="tw:mb-4">
        <StatItem label="應付薪資總額" :value="`NT$ ${formatNum(summary.total_salary)}`" />
        <StatItem label="總教學時數" :value="`${summary.total_hours} 小時`" />
        <StatItem label="兼職老師數" :value="`${summary.teacher_count} 人`" />
        <StatItem label="平均時薪" :value="`NT$ ${formatNum(summary.avg_hourly_rate)}`" sub="含併堂加給" />
      </StatStrip>

      <section v-if="!loading && !error" ref="payrollStatusRegion" aria-label="薪資狀態" data-guide="payroll-status" tabindex="-1" class="tw:my-4 tw:space-y-3">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
          <div class="tw:flex tw:min-w-0 tw:flex-wrap tw:items-center tw:gap-2">
            <StatusBadge :tone="summary.lock_status === 'locked' ? 'success' : 'neutral'">
              {{ summary.lock_status === 'locked' ? '已鎖帳' : summary.lock_status === 'reviewed' ? '已確認' : '草稿' }}
            </StatusBadge>
            <span v-if="summary.locked_at" class="tw:text-tpl-caption tw:text-tpl-secondary tw:tabular-nums">
              {{ summary.locked_at.substring(0, 16) }} 鎖定
            </span>
          </div>
          <Button
            v-if="summary.lock_status !== 'locked'"
            type="button"
            variant="outline"
            :class="control.row"
            :disabled="!canLock"
            :aria-describedby="Number(summary.anomaly_count || 0) > 0 ? anomalyTitleId : undefined"
            @click="openLockConfirmation"
          >{{ payrollMonthPending ? '處理中…' : '鎖帳' }}</Button>
          <Button
            v-if="summary.lock_status === 'locked' && userRole === 'super_admin'"
            type="button"
            variant="outline"
            :class="control.row"
            :disabled="!canReopen"
            @click="openReopenModal"
          >{{ payrollMonthPending ? '處理中…' : '重開' }}</Button>
        </div>
        <p v-if="hasPendingRateSave" role="status" class="tw:text-tpl-caption tw:text-tpl-secondary">
          薪資費率儲存中，完成後會重新載入薪資。
        </p>
        <p v-if="summary.lock_status === 'locked'" class="tw:text-tpl-caption tw:text-tpl-secondary">
          本月薪資已鎖定，以下資料來自逐堂薪資快照；後續點名或費率異動不會改變本次結果。
        </p>
        <p v-else class="tw:text-tpl-caption tw:text-tpl-secondary">
          計薪來源：有效到班點名。評量表可稍後補填，不會阻擋薪資草稿。
        </p>
      </section>

      <Alert v-if="!loading && !error && Number(summary.anomaly_count || 0) > 0" tone="warning" class="tw:mb-3" data-testid="payroll-anomaly-panel">
        <p :id="anomalyTitleId" class="tw:text-tpl-body tw:font-semibold">有 {{ summary.anomaly_count }} 筆點名異常，處理後才能鎖帳</p>
        <ul class="tw:mt-2 tw:list-none tw:divide-y tw:divide-border tw:p-0">
          <li v-for="(item, index) in (summary.anomalies || [])" :key="`${item.code}-${item.class_session_id}-${index}`" :class="payrollNoticeLine">
            <span class="tw:tabular-nums">{{ item.session_date || '日期未定' }}</span>
            <span>{{ item.message }}</span>
            <span v-if="lessonLabel(item)">{{ lessonLabel(item) }}</span>
          </li>
        </ul>
      </Alert>

      <Alert v-if="!loading && !error && Number(summary.unmarked_count || 0) > 0" class="tw:mb-3" data-testid="payroll-unmarked-notice">
        <p class="tw:text-tpl-body tw:font-semibold">有 {{ summary.unmarked_count }} 堂已結束但沒有點名，不會算進薪資。請補點名。</p>
        <ul class="tw:mt-2 tw:list-none tw:divide-y tw:divide-border tw:p-0">
          <li v-for="(item, index) in (summary.unmarked_lessons || [])" :key="`${item.class_session_id}-${index}`" :class="payrollNoticeLine">
            <span class="tw:tabular-nums">{{ item.session_date || '日期未定' }}</span>
            <span>{{ item.message }}</span>
            <span v-if="lessonLabel(item)">{{ lessonLabel(item) }}</span>
          </li>
        </ul>
      </Alert>

      <!-- Empty state -->
      <AtEmpty
        v-if="!loading && !error && teachers.length === 0"
        icon="person_search"
        title="本月無授課紀錄"
        description="該分校本月尚無兼職老師授課資料。"
      />

      <ParttimeAdminBonusAdd
        v-if="!loading && !error && summary.lock_status !== 'locked' && !searchQ"
        :key="`${selectedMonth}-${props.branchId}`"
        :branch-id="props.branchId || summary.branch_id"
        :month="selectedMonth"
        :existing-ids="teachers.map((t) => Number(t.teacher_id))"
        @saved="loadData"
      />

      <!-- Teacher Table -->
      <div v-if="!loading && !error && teachers.length > 0" class="teacher-table">
        <div class="table-header">
          <button type="button" class="col-name sortable" :aria-pressed="sortKey === 'name_asc' ? 'true' : 'false'" @click="toggleSort('name_asc')">
            老師姓名
            <span class="material-symbols-outlined sort-icon" :class="{ active: sortKey === 'name_asc' }" aria-hidden="true">unfold_more</span>
          </button>
          <button type="button" class="col-hours sortable" :aria-pressed="sortKey === 'hours_desc' ? 'true' : 'false'" @click="toggleSort('hours_desc')">
            總時數
            <span class="material-symbols-outlined sort-icon" :class="{ active: sortKey === 'hours_desc' }" aria-hidden="true">unfold_more</span>
          </button>
          <span class="col-high hide-mobile">高中</span>
          <span class="col-junior hide-mobile">國中</span>
          <span class="col-elem hide-mobile">國小</span>
          <span class="col-tutor hide-mobile">輔導</span>
          <button type="button" class="col-salary sortable" :aria-pressed="sortKey === 'salary_desc' ? 'true' : 'false'" @click="toggleSort('salary_desc')">
            應付薪資
            <span class="material-symbols-outlined sort-icon" :class="{ active: sortKey === 'salary_desc' }" aria-hidden="true">unfold_more</span>
          </button>
          <span class="col-count hide-mobile">堂次</span>
        </div>

        <div
          v-for="t in teachers"
          :key="t.teacher_id"
          class="teacher-row-wrap"
          :class="{ 'is-expanded': expandedId === t.teacher_id }"
        >
          <button
            :id="`payroll-teacher-${t.teacher_id}`"
            type="button"
            class="teacher-row"
            :aria-expanded="expandedId === t.teacher_id ? 'true' : 'false'"
            :aria-controls="`payroll-sessions-${t.teacher_id}`"
            @click="toggleExpand(t.teacher_id)"
          >
            <span class="col-name">
              <span class="expand-btn" :class="{ expanded: expandedId === t.teacher_id }">
                <span class="material-symbols-outlined" aria-hidden="true">expand_more</span>
              </span>
              <span class="teacher-avatar" aria-hidden="true">{{ t.teacher_name?.charAt(0) }}</span>
              <span class="tw:min-w-0 tw:[overflow-wrap:anywhere]">{{ t.teacher_name }}</span>
              <span v-if="t.rule_source === 'teacher_override'" class="override-tag">自訂費率</span>
            </span>
            <span class="col-hours">
              <span class="teacher-mobile-label tw:text-tpl-caption">總時數</span>
              <span>{{ t.total_hours }}<span class="col-unit">h</span></span>
            </span>
            <span class="col-high level-pill high">
              <span class="teacher-mobile-label tw:text-tpl-caption">高中</span>
              <span>{{ t.high_hours }}<span class="teacher-mobile-unit">h</span></span>
            </span>
            <span class="col-junior level-pill junior">
              <span class="teacher-mobile-label tw:text-tpl-caption">國中</span>
              <span>{{ t.junior_hours }}<span class="teacher-mobile-unit">h</span></span>
            </span>
            <span class="col-elem level-pill elem">
              <span class="teacher-mobile-label tw:text-tpl-caption">國小</span>
              <span>{{ t.elementary_hours }}<span class="teacher-mobile-unit">h</span></span>
            </span>
            <span class="col-tutor level-pill tutor">
              <span class="teacher-mobile-label tw:text-tpl-caption">輔導</span>
              <span>{{ t.tutoring_hours }}<span class="teacher-mobile-unit">h</span></span>
            </span>
            <span class="col-salary">
              <span class="teacher-mobile-label tw:text-tpl-caption">應付薪資</span>
              <span class="salary-chip">NT$ {{ formatNum(t.total_salary) }}</span>
              <span v-if="t.admin_bonus" class="override-tag">含行政加給 {{ formatNum(t.admin_bonus) }}</span>
            </span>
            <span class="col-count">
              <span class="teacher-mobile-label tw:text-tpl-caption">堂次</span>
              <span class="count-badge">{{ t.session_count }}</span>
            </span>
          </button>

          <!-- Expanded session detail -->
          <transition name="expand-slide">
            <section v-if="expandedId === t.teacher_id" :id="`payroll-sessions-${t.teacher_id}`" :aria-label="`${t.teacher_name}逐堂薪資明細`" tabindex="-1" class="session-detail">
              <ParttimeAdminBonusField
                :branch-id="props.branchId || summary.branch_id"
                :teacher-id="t.teacher_id"
                :month="selectedMonth"
                :amount="t.admin_bonus || 0"
                :reason="t.admin_bonus_reason || ''"
                :locked="summary.lock_status === 'locked'"
                @saved="loadData"
              />
              <Alert v-if="sessionErrorPage !== null" tone="danger" class="tw:mb-3">
                <div class="tw:flex tw:flex-col tw:items-start tw:gap-2 tw:text-tpl-body tw:sm:flex-row tw:sm:flex-wrap tw:sm:items-center tw:sm:justify-between">
                  <p class="tw:m-0">無法載入第 {{ sessionErrorPage }} 頁的堂次明細。</p>
                  <Button type="button" variant="outline" :class="control.row" @click="goToSessionPage($event, sessionErrorPage)">重試第 {{ sessionErrorPage }} 頁</Button>
                </div>
              </Alert>
              <div v-if="sessionsLoading" role="status" aria-label="正在載入逐堂薪資明細" aria-busy="true" class="tw:grid tw:gap-2">
                <Skeleton v-for="row in 3" :key="row" class="tw:h-12 tw:motion-reduce:animate-none" aria-hidden="true" />
              </div>
              <p v-else-if="sessions.length === 0 && sessionErrorPage === null" role="status" class="tw:my-2 tw:rounded-md tw:border tw:border-border tw:bg-background tw:p-3 tw:text-tpl-body">
                本月無堂次紀錄
              </p>
              <template v-else-if="sessions.length">
                <ul role="list" aria-label="逐堂薪資明細" class="tw:m-0 tw:list-none tw:space-y-2 tw:p-0 tw:min-[769px]:hidden">
                  <li v-for="s in sessions" :key="s.learning_record_id" class="tw:min-w-0 tw:rounded-md tw:border tw:border-border tw:bg-background tw:p-3 tw:[overflow-wrap:anywhere]">
                    <div class="tw:flex tw:items-baseline tw:justify-between tw:gap-2">
                      <h4 class="tw:m-0 tw:min-w-0 tw:text-tpl-body tw:font-semibold">{{ s.student_name }}</h4>
                      <time v-if="s.session_date" :datetime="s.session_date" class="tw:shrink-0 tw:text-tpl-caption tw:text-tpl-secondary tw:tabular-nums">{{ s.session_date }}</time>
                    </div>
                    <p class="tw:mt-1 tw:mb-2 tw:text-tpl-caption tw:text-tpl-secondary">
                      {{ s.subject }} · {{ s.level_label }} · {{ classTypeLabel(s.class_type) }}
                    </p>
                    <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:gap-2 tw:text-tpl-body tw:tabular-nums">
                      <div><dt :class="sessionFactLabel">時數</dt><dd>{{ s.hours }} 小時</dd></div>
                      <div><dt :class="sessionFactLabel">堂次薪資</dt><dd class="tw:font-semibold">NT$ {{ formatNum(s.session_salary) }}</dd></div>
                      <div>
                        <dt :class="sessionFactLabel">時薪計算</dt>
                        <dd>
                          {{ formatNum(s.base_rate) }}<template v-if="s.headcount_bonus > 0"> + {{ formatNum(s.headcount_bonus) }} = {{ formatNum(s.effective_rate) }}</template>
                        </dd>
                      </div>
                      <div><dt :class="sessionFactLabel">併堂加給</dt><dd>{{ s.concurrency_bonus_amount > 0 ? '+' + s.concurrency_bonus_amount : '—' }}</dd></div>
                    </dl>
                    <ul v-if="s.concurrency_segments?.length" class="tw:mt-2 tw:list-none tw:border-t tw:border-border tw:p-0 tw:pt-2 tw:text-tpl-caption tw:text-tpl-secondary">
                      <li v-for="(seg, index) in s.concurrency_segments" :key="index">本段採用 ${{ seg.max_base }} 最高時薪（同時段 {{ seg.headcount }} 位學生 · {{ seg.minutes }} 分）</li>
                    </ul>
                  </li>
                </ul>
                <div class="session-table tw:hidden tw:min-[769px]:block">
                  <div class="session-header">
                    <span class="s-date">日期</span>
                    <span class="s-student">學生</span>
                    <span class="s-subject hide-mobile">科目</span>
                    <span class="s-level">學段</span>
                    <span class="s-type hide-mobile">課型</span>
                    <span class="s-hours">時數</span>
                    <span class="s-rate hide-mobile">時薪計算</span>
                    <span class="s-cb hide-mobile">併堂</span>
                    <span class="s-salary">薪資</span>
                  </div>
                  <template v-for="s in sessions" :key="s.learning_record_id">
                    <div class="session-row">
                      <span class="s-date">{{ s.session_date?.substring(5) }}</span>
                      <span class="s-student">{{ s.student_name }}</span>
                      <span class="s-subject hide-mobile">{{ s.subject }}</span>
                      <span class="s-level">
                        <span class="level-tag" :class="s.level_key">{{ s.level_label }}</span>
                      </span>
                      <span class="s-type hide-mobile">
                        <span class="type-tag">{{ classTypeLabel(s.class_type) }}</span>
                      </span>
                      <span class="s-hours">{{ s.hours }}h</span>
                      <span class="s-rate hide-mobile rate-formula">
                        <span class="rate-base">{{ s.base_rate }}</span>
                        <template v-if="s.headcount_bonus > 0">
                          <span class="rate-op">+</span>
                          <span class="rate-bonus">{{ s.headcount_bonus }}</span>
                          <span class="rate-op">=</span>
                          <span class="rate-eff">{{ s.effective_rate }}</span>
                        </template>
                      </span>
                      <span class="s-cb hide-mobile" :class="{ 'has-cb': s.concurrency_bonus_amount > 0 }">
                        {{ s.concurrency_bonus_amount > 0 ? '+' + s.concurrency_bonus_amount : '—' }}
                      </span>
                      <span class="s-salary">{{ formatNum(s.session_salary) }}</span>
                    </div>
                    <!-- #614：併堂時段採「最高時薪」說明（僅歸屬此堂的併堂段才顯示）-->
                    <div v-if="s.concurrency_segments?.length" class="session-concurrency-note">
                      <span class="material-symbols-outlined">groups</span>
                      <span
                        v-for="(seg, i) in s.concurrency_segments"
                        :key="i"
                        class="cc-seg"
                      >本段採用 ${{ seg.max_base }} 最高時薪（同時段 {{ seg.headcount }} 位學生 · {{ seg.minutes }} 分）</span>
                    </div>
                  </template>
                </div>
                <div class="tw:mt-3 tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:border-t tw:border-border tw:pt-3">
                  <div class="session-subtotal tw:flex tw:min-w-0 tw:flex-wrap tw:items-center tw:gap-2 tw:text-tpl-body">
                    <span>小計 <strong>NT$ {{ formatNum(sessionTeacher.total_salary) }}</strong>（{{ sessionTeacher.session_count }} 堂）</span>
                    <Button type="button" variant="outline" :class="control.row" :disabled="!canOpenTeacherRule(t.teacher_id)" @click.stop="openTeacherRuleModal(t.teacher_id, $event)">個別費率</Button>
                  </div>
                  <div v-if="sessionMeta.last_page > 1" role="group" aria-label="堂次明細分頁" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <Button type="button" variant="outline" :class="control.row" :disabled="sessionMeta.current_page <= 1" @click="goToSessionPage($event, sessionMeta.current_page - 1)">上一頁</Button>
                    <span class="tw:text-tpl-caption tw:text-tpl-secondary tw:tabular-nums">{{ sessionMeta.current_page }} / {{ sessionMeta.last_page }}</span>
                    <Button type="button" variant="outline" :class="control.row" :disabled="sessionMeta.current_page >= sessionMeta.last_page" @click="goToSessionPage($event, sessionMeta.current_page + 1)">下一頁</Button>
                  </div>
                </div>
              </template>
            </section>
          </transition>
        </div>
      </div>
    </div>

    <Dialog :open="showReopenModal" @update:open="open => { if (!open && !reopening) showReopenModal = false; }">
      <DialogContent
        :show-close-button="false"
        class="tw:max-h-[calc(100dvh-2rem)] tw:grid-rows-[auto_minmax(0,1fr)_auto] tw:gap-0 tw:overflow-hidden tw:p-0 tw:sm:max-w-sm"
        @close-auto-focus="restoreReopenFocus"
      >
        <DialogHeader class="tw:px-5 tw:pt-4 tw:pb-3">
          <DialogTitle class="tw:text-tpl-unit">重開月結</DialogTitle>
          <DialogDescription class="tw:text-tpl-body tw:[overflow-wrap:anywhere]">
            {{ reopenTarget?.branchName }}・{{ reopenTarget?.month }}。重開原因會留在月結紀錄。
          </DialogDescription>
        </DialogHeader>
        <div class="tw:min-h-0 tw:overflow-y-auto tw:px-5 tw:pb-4">
          <label class="tw:grid tw:gap-1 tw:text-tpl-caption tw:font-semibold">
            原因
            <textarea v-model="reopenReason" :class="payrollFilterField" class="tw:min-h-24 tw:py-2" rows="3" required :disabled="reopening" />
          </label>
        </div>
        <DialogFooter class="tw:flex-row tw:flex-wrap tw:justify-end tw:gap-2 tw:border-t tw:border-border tw:px-5 tw:py-3">
          <Alert v-if="reopenError" tone="danger"><p class="tw:text-tpl-caption tw:[overflow-wrap:anywhere]">{{ reopenError }}</p></Alert>
          <Button type="button" variant="outline" :class="control.row" :disabled="reopening" @click="showReopenModal = false">取消</Button>
          <Button type="button" :class="control.row" :disabled="!reopenReason.trim() || reopening" :aria-busy="reopening" @click="doReopen">
            {{ reopening ? '處理中…' : '確認重開' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <Dialog :open="showRulesModal" @update:open="open => { if (!open) confirmCloseRules(); }">
      <DialogContent
        :show-close-button="false"
        class="tw:max-h-[calc(100dvh-2rem)] tw:grid-rows-[auto_minmax(0,1fr)_auto] tw:gap-0 tw:overflow-hidden tw:p-0"
        @close-auto-focus="restoreRulesTrigger"
      >
        <DialogHeader class="tw:min-w-0 tw:px-5 tw:pt-4 tw:pb-3">
          <DialogTitle class="tw:text-tpl-unit">薪資計算設定</DialogTitle>
          <DialogDescription class="tw:text-tpl-caption">查看目前分校各學段的基礎時薪及併堂加給。</DialogDescription>
        </DialogHeader>
        <div class="tw:min-h-0 tw:min-w-0 tw:space-y-4 tw:overflow-y-auto tw:px-5 tw:pb-4">
          <div v-if="rulesLoading" role="status" aria-label="正在載入薪資計算設定" aria-busy="true" class="tw:grid tw:gap-2">
            <Skeleton v-for="item in 4" :key="item" class="tw:h-12 tw:motion-reduce:animate-none" aria-hidden="true" />
          </div>
          <Alert v-else-if="rulesError" tone="danger" title="無法載入薪資計算設定" class="tw:text-tpl-body">
            <div class="tw:mt-2 tw:flex tw:flex-wrap tw:items-center tw:gap-2">
              <p class="tw:min-w-0 tw:flex-1 tw:text-tpl-body tw:[overflow-wrap:anywhere]">{{ rulesError }}</p>
              <Button type="button" variant="outline" :class="control.row" @click="loadRules">重試</Button>
            </div>
          </Alert>
          <template v-else>
            <p v-if="rulesData.rule_version_id" class="tw:text-tpl-caption tw:text-tpl-secondary tw:[overflow-wrap:anywhere]">
              版本 #{{ rulesData.rule_version_id }}
              <template v-if="rulesData.created_by_name"> · {{ rulesData.created_by_name }}</template>
              <template v-if="rulesData.created_at"> · {{ rulesData.created_at?.substring(0, 16) }}</template>
            </p>
            <Alert v-if="isRulesReadonly">
              <p class="tw:text-tpl-body">本月已鎖帳，依鎖定時的規則計算。總管理員重開後可修改參數。</p>
            </Alert>
            <fieldset :disabled="isRulesReadonly || rulesSaving || !summaryReady" class="tw:min-w-0">
              <legend class="tw:mb-2 tw:text-tpl-body tw:font-semibold">基礎時薪（元／小時）</legend>
              <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2">
                <div v-for="item in rateFields" :key="item.key" class="tw:min-w-0">
                  <label :for="'rate-' + item.key" class="tw:mb-1 tw:block tw:text-tpl-caption tw:font-semibold">{{ item.label }}</label>
                  <input
                    :id="'rate-' + item.key"
                    v-model.number="ruleForm.base_rates[item.key]"
                    type="number"
                    inputmode="numeric"
                    min="100" max="2000" step="1"
                    :class="payrollFilterField"
                    :aria-invalid="Boolean(ruleErrors[item.key])"
                    :aria-describedby="ruleErrors[item.key] ? 'err-' + item.key : undefined"
                  />
                  <p v-if="ruleErrors[item.key]" :id="'err-' + item.key" class="tw:mt-1 tw:text-tpl-caption tw:text-[var(--ds-danger-text)]">{{ ruleErrors[item.key] }}</p>
                </div>
              </div>
            </fieldset>
            <div>
              <p class="tw:text-tpl-body tw:font-semibold">人數加成（併堂加給）</p>
              <p class="tw:mt-1 tw:text-tpl-caption tw:text-tpl-secondary">同時段每多一位學生，時薪加 {{ ruleForm.headcount_bonus }} 元，依實際人數自動計算。</p>
            </div>
          </template>
        </div>
        <DialogFooter class="tw:flex-row tw:flex-wrap tw:gap-2 tw:border-t tw:border-border tw:px-5 tw:py-3">
          <Alert v-if="rulesSaveError" tone="danger">
            <p class="tw:text-tpl-caption tw:[overflow-wrap:anywhere]">{{ rulesSaveError }}</p>
          </Alert>
          <Button v-if="!isRulesReadonly && !rulesLoading && !rulesError" type="button" variant="ghost" :class="control.row" class="tw:mr-auto" :disabled="rulesSaving" @click="resetToDefaults">還原預設</Button>
          <Button type="button" variant="outline" :class="control.row" :disabled="rulesSaving" @click="confirmCloseRules">{{ isRulesReadonly ? '關閉' : '取消' }}</Button>
          <Button v-if="!isRulesReadonly && !rulesLoading && !rulesError" type="button" :class="control.row" :disabled="rulesSaving || !summaryReady || !isRulesDirty" :aria-busy="rulesSaving" @click="saveRules">{{ rulesSaving ? '儲存中…' : '儲存' }}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <ConfirmDialog
      v-model:open="showResetConfirm"
      title="還原系統預設？"
      description="將系統預設帶入表單。儲存後會更新分校設定。"
      confirm-label="確認還原"
      @confirm="doResetDefaults"
      @close-auto-focus="restoreRulesFieldFocus"
    />
    <ConfirmDialog
      v-model:open="showRulesDiscard"
      title="放棄未儲存的變更？"
      description="離開後，這次調整的內容將會捨棄。"
      confirm-label="放棄變更"
      cancel-label="繼續編輯"
      destructive
      @confirm="closeRulesScope"
      @close-auto-focus="restoreRulesFieldFocus"
    />

    <Dialog :open="showTeacherRuleModal" @update:open="open => { if (!open && !trSaving) closeTeacherRuleScope(); }">
      <DialogContent
        :show-close-button="false"
        class="tw:max-h-[calc(100dvh-2rem)] tw:grid-rows-[auto_minmax(0,1fr)_auto] tw:gap-0 tw:overflow-hidden tw:p-0"
        @close-auto-focus="restoreTeacherRuleFocus"
      >
        <DialogHeader class="tw:min-w-0 tw:px-5 tw:pt-4 tw:pb-3">
          <DialogTitle class="tw:text-tpl-unit">個別費率設定</DialogTitle>
          <DialogDescription class="tw:text-tpl-caption tw:[overflow-wrap:anywhere]">{{ trScope?.teacherName || '所選老師' }} · {{ trScope?.month }} 薪資月結</DialogDescription>
        </DialogHeader>
        <div class="tw:min-h-0 tw:min-w-0 tw:space-y-4 tw:overflow-y-auto tw:px-5 tw:pb-4">
          <div v-if="trLoading" role="status" aria-label="正在載入個別費率" aria-busy="true" class="tw:grid tw:gap-2">
            <Skeleton v-for="item in 4" :key="item" class="tw:h-12 tw:motion-reduce:animate-none" aria-hidden="true" />
          </div>
          <Alert v-else-if="trLoadError" tone="danger" title="無法載入個別費率" class="tw:text-tpl-body">
            <div class="tw:mt-2 tw:flex tw:flex-wrap tw:items-center tw:gap-2">
              <p class="tw:min-w-0 tw:flex-1 tw:text-tpl-body tw:[overflow-wrap:anywhere]">{{ trLoadError }}</p>
              <Button type="button" variant="outline" :class="control.row" @click="loadTeacherRule">重試</Button>
            </div>
          </Alert>
          <template v-else>
            <Alert>
              <p class="tw:text-tpl-body">{{ trHasOverride ? '此老師使用個別費率，計算結果不受分校預設影響。' : '此老師目前使用分校預設費率。' }}</p>
            </Alert>
            <fieldset :disabled="trSaving" class="tw:min-w-0">
              <legend class="tw:mb-2 tw:text-tpl-body tw:font-semibold">基礎時薪（元／小時）</legend>
              <label class="tw:mb-1 tw:block tw:text-tpl-caption tw:font-semibold" for="tr-effective-from">生效日</label>
              <input
                id="tr-effective-from"
                v-model="trEffectiveFrom"
                type="date"
                required
                min="0001-01-01"
                max="9999-12-31"
                :class="payrollFilterField"
                :aria-invalid="!trHasValidDate || undefined"
                :aria-describedby="trHasValidDate ? 'tr-effective-hint' : 'tr-effective-hint tr-effective-error'"
              />
              <p v-if="!trHasValidDate" id="tr-effective-error" class="tw:mt-1 tw:text-tpl-caption tw:text-destructive">請選擇有效的生效日。</p>
              <p id="tr-effective-hint" class="tw:mt-1 tw:mb-3 tw:text-tpl-caption tw:text-tpl-secondary">費率自生效日開始適用。修正某月薪資時，請選該月第一天。</p>
              <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2">
                <div v-for="item in rateFields" :key="item.key" class="tw:min-w-0">
                  <label :for="'tr-rate-' + item.key" class="tw:mb-1 tw:block tw:text-tpl-caption tw:font-semibold">{{ item.label }}</label>
                  <input :id="'tr-rate-' + item.key" v-model.number="trForm.base_rates[item.key]" type="number" inputmode="numeric" min="100" max="2000" step="1" :class="payrollFilterField" />
                </div>
              </div>
            </fieldset>
            <div v-if="trHistory.length">
              <p class="tw:font-semibold tw:text-tpl-body">費率卡歷史</p>
              <ul role="list" class="tw:mt-1 tw:list-none tw:divide-y tw:divide-border tw:p-0 tw:text-tpl-caption">
                <li v-for="item in trHistory" :key="item.id" class="tw:flex tw:flex-wrap tw:items-baseline tw:gap-x-2 tw:py-1">
                  <span class="tw:tabular-nums">{{ item.effective_from }}</span>
                  <span class="tw:text-tpl-secondary">{{ item.use_branch_default ? '恢復分校預設' : '個別費率卡' }}</span>
                </li>
              </ul>
            </div>
            <div>
              <p class="tw:text-tpl-body tw:font-semibold">人數加成（併堂加給）</p>
              <p class="tw:mt-1 tw:text-tpl-caption tw:text-tpl-secondary">同時段每多一位學生，時薪加 {{ trForm.headcount_bonus }} 元，依實際人數自動計算。</p>
            </div>
          </template>
        </div>
        <DialogFooter class="tw:flex-row tw:flex-wrap tw:gap-2 tw:border-t tw:border-border tw:px-5 tw:py-3">
          <Alert v-if="trSaveError" tone="danger"><p class="tw:text-tpl-caption tw:[overflow-wrap:anywhere]">{{ trSaveError }}</p></Alert>
          <Button v-if="!trLoading && !trLoadError && trHasOverride" type="button" variant="ghost" :class="control.row" class="tw:mr-auto" :disabled="trSaving || !trHasValidDate" @click="openTeacherRuleRestore">恢復分校預設</Button>
          <Button type="button" variant="outline" :class="control.row" :disabled="trSaving" @click="closeTeacherRuleScope">取消</Button>
          <Button v-if="!trLoading && !trLoadError" type="button" :class="control.row" :disabled="trSaving || !trHasValidDate" :aria-busy="trSaving" @click="applyTeacherRule('save')">{{ trSaving ? '處理中…' : '儲存個別費率' }}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
    <ConfirmDialog
      v-model:open="showTeacherRuleRestore"
      title="恢復此老師的分校預設費率？"
      :description="`從 ${trEffectiveFrom} 起套用分校預設費率。`"
      confirm-label="恢復分校預設"
      @confirm="applyTeacherRule('restore')"
      @close-auto-focus="restoreTeacherRuleAction"
    />
    <ConfirmDialog
      :open="Boolean(lockTarget)"
      title="鎖定這個月的兼職薪資？"
      :description="lockTarget ? lockTarget.branchName + '・' + lockTarget.month + '\n保留本次逐堂薪資快照。\n日後點名或費率異動，不會重算。' : ''"
      :confirm-label="payrollMonthPending ? '鎖帳中…' : '鎖帳'"
      :loading="payrollMonthPending || loading"
      destructive
      @update:open="onLockConfirmationOpen"
      @confirm="doLock"
      @close-auto-focus="restoreLockFocus"
    >
      <p v-if="lockError" role="alert" class="tw:text-tpl-body tw:text-[var(--ds-danger-text)] tw:[overflow-wrap:anywhere]">{{ lockError }}</p>
    </ConfirmDialog>
  </div>
</template>

<script>
import { reactive, shallowRef } from 'vue';

// The shell can remount payroll while a month or settings update is in flight.
const pendingPayrollMonthChanges = reactive(new Set());
const payrollMonthChanged = shallowRef(null);
const pendingRulesSaves = reactive(new Set());
const payrollRulesChanged = shallowRef(null);
const pendingTeacherRuleSaves = reactive(new Map());
const teacherRuleSaved = shallowRef(null);
</script>

<script setup>
// in-app #482: a notice row names the lesson (time, student, subject), never a bare 堂次 id.
const lessonLabel = (item) => [
  item.start_time && item.end_time ? `${item.start_time}–${item.end_time}` : '',
  [item.student_name, item.subject_name].filter(Boolean).join('・'),
].filter(Boolean).join('　');
import { ref, computed, watch, onMounted, onBeforeUnmount, useId } from 'vue';
import { ConfirmDialog } from '../components/app-overlay';
import { Alert } from '../components/ui/alert';
import { Button } from '../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../components/ui/dialog';
import { PageHeader, SectionCard, StatItem, StatStrip, StatusBadge, control } from '../components/ui/page';
import { Skeleton } from '../components/ui/skeleton';
import AtEmpty from '../components/design-system/AtEmpty.vue';
import ParttimeAdminBonusAdd from '../components/ParttimeAdminBonusAdd.vue';
import ParttimeAdminBonusField from '../components/ParttimeAdminBonusField.vue';
import {
  fetchPayrollSummary,
  fetchTeacherSessions,
  exportPayrollCsv,
  lockPayroll,
  reopenPayroll,
  fetchPayrollRules,
  updatePayrollRules,
  fetchTeacherPayrollRules,
  updateTeacherPayrollRules,
  deleteTeacherPayrollRules,
} from '../lib/parttimePayrollApi.js';

const payrollFilterField = 'tw:block tw:min-h-11 tw:min-w-0 tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-2.5 tw:text-tpl-body tw:font-normal tw:text-foreground tw:focus-visible:border-ring tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50';
const payrollNoticeLine = 'tw:grid tw:gap-1 tw:py-2 tw:text-tpl-caption tw:[overflow-wrap:anywhere] tw:lg:grid-cols-[7rem_minmax(0,1fr)_minmax(0,1fr)]';
const sessionFactLabel = 'tw:text-tpl-caption tw:text-tpl-secondary';
const anomalyTitleId = useId();

const props = defineProps({
  branchId: { type: [Number, String], default: null },
  branchName: { type: String, default: '' },
  userRole: { type: String, default: 'director' },
});

const now = new Date();
const selectedMonth = ref(`${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`);

const loading = ref(false);
const error = ref(false);
const summary = ref({});
const confirmedSummaryScope = ref(null);
const summaryScope = computed(() => JSON.stringify([props.branchId, selectedMonth.value]));
const summaryReady = computed(() => !loading.value && !error.value
  && confirmedSummaryScope.value === summaryScope.value
  && ['draft', 'reviewed', 'locked'].includes(summary.value.lock_status));
const teachers = ref([]);
const sortKey = ref('salary_desc');
const searchQ = ref('');
const payrollFilters = ref(null);

const expandedId = ref(null);
const sessionsLoading = ref(false);
const sessionErrorPage = ref(null);
const sessions = ref([]);
const sessionTeacher = ref({});
const sessionMeta = ref({});

const exporting = ref(false);
const payrollMonthKey = computed(() => JSON.stringify([Number(props.branchId), selectedMonth.value]));
const payrollMonthPending = computed(() => pendingPayrollMonthChanges.has(payrollMonthKey.value));
const lockTarget = ref(null);
const lockError = ref('');
const payrollStatusRegion = ref(null);
const lockMonthInput = ref(null);
const canLock = computed(() => Number(props.branchId) > 0 && summaryReady.value && !payrollMonthPending.value && !hasPendingRateSave.value
  && ['draft', 'reviewed'].includes(summary.value.lock_status) && Number(summary.value.anomaly_count || 0) === 0);
const canReopen = computed(() => Number(props.branchId) > 0 && summaryReady.value && !payrollMonthPending.value && !hasPendingRateSave.value
  && summary.value.lock_status === 'locked' && props.userRole === 'super_admin');
let lockTrigger = null;
let payrollViewActive = true;
const payrollView = Symbol();
const showReopenModal = ref(false);
const reopenReason = ref('');
const reopening = ref(false);
const reopenError = ref('');
const reopenTarget = ref(null);
const reopenTrigger = ref(null);

let summaryRequestSerial = 0;
let sessionRequestSerial = 0;
let debounceTimer = null;
function debouncedLoad() {
  clearTimeout(debounceTimer);
  debounceTimer = setTimeout(loadData, 400);
}

async function loadData() {
  const serial = ++summaryRequestSerial;
  const scope = summaryScope.value;
  loading.value = true;
  error.value = false;
  closeSessionDetails();
  try {
    const data = await fetchPayrollSummary({
      month: selectedMonth.value,
      branchId: props.branchId,
      search: searchQ.value || undefined,
      sort: sortKey.value,
    });
    if (serial !== summaryRequestSerial) return;
    summary.value = data.summary || {};
    confirmedSummaryScope.value = scope;
    teachers.value = data.teachers || [];
  } catch (e) {
    if (serial !== summaryRequestSerial) return;
    console.error('Payroll load error:', e);
    error.value = true;
  } finally {
    if (serial === summaryRequestSerial) loading.value = false;
  }
}

function closeSessionDetails() {
  sessionRequestSerial += 1;
  expandedId.value = null;
  sessionsLoading.value = false;
  sessionErrorPage.value = null;
  sessions.value = [];
  sessionTeacher.value = {};
  sessionMeta.value = {};
}

async function toggleExpand(teacherId) {
  if (expandedId.value === teacherId) {
    closeSessionDetails();
    return;
  }
  closeSessionDetails();
  expandedId.value = teacherId;
  await loadSessions(teacherId, 1);
}

function goToSessionPage(event, page) {
  event.currentTarget.closest('.session-detail')?.focus();
  loadSessions(expandedId.value, page);
}

async function loadSessions(teacherId, page = 1) {
  if (teacherId !== expandedId.value) return;
  const serial = ++sessionRequestSerial;
  const isCurrent = () => serial === sessionRequestSerial && expandedId.value === teacherId;
  sessionsLoading.value = true;
  sessionErrorPage.value = null;
  try {
    const data = await fetchTeacherSessions({
      teacherId,
      month: selectedMonth.value,
      branchId: props.branchId,
      page,
    });
    if (!isCurrent()) return;
    sessions.value = data.sessions || [];
    sessionTeacher.value = data.teacher || {};
    sessionMeta.value = data.meta || {};
  } catch (e) {
    if (!isCurrent()) return;
    console.error('Sessions load error:', e);
    sessionErrorPage.value = page;
  } finally {
    if (isCurrent()) sessionsLoading.value = false;
  }
}

function toggleSort(key) {
  sortKey.value = key;
  loadData();
}

async function doExport() {
  exporting.value = true;
  try {
    await exportPayrollCsv({ month: selectedMonth.value, branchId: props.branchId });
  } catch (e) {
    alert('匯出失敗：' + (e.message || ''));
  } finally {
    exporting.value = false;
  }
}

function openLockConfirmation(event) {
  if (!canLock.value) return;
  lockTrigger = event.currentTarget;
  lockTarget.value = {
    key: payrollMonthKey.value,
    month: selectedMonth.value,
    branchId: props.branchId,
    branchName: props.branchName || '目前分校',
  };
  lockError.value = '';
}

function onLockConfirmationOpen(open) {
  if (open) return;
  const target = lockTarget.value;
  queueMicrotask(() => {
    if (lockTarget.value === target && !payrollMonthPending.value) lockTarget.value = null;
  });
}

function restoreLockFocus(event) {
  event.preventDefault();
  const trigger = lockTrigger;
  lockTrigger = null;
  if (!trigger) return;
  const destination = trigger.isConnected && !trigger.disabled ? trigger : payrollStatusRegion.value || lockMonthInput.value;
  destination?.focus();
}

async function refreshPayrollMonth(key) {
  if (payrollViewActive && key === payrollMonthKey.value) await loadData();
  payrollMonthChanged.value = { key, view: payrollView };
}

async function doLock() {
  const target = lockTarget.value;
  if (!target || !canLock.value || target.key !== payrollMonthKey.value) return;
  pendingPayrollMonthChanges.add(target.key);
  lockError.value = '';
  try {
    await lockPayroll({ month: target.month, branchId: target.branchId });
    await refreshPayrollMonth(target.key);
    if (lockTarget.value === target) lockTarget.value = null;
  } catch (e) {
    const anomalyCount = Number(e.anomaly_count) || 0;
    const alreadyLocked = e.message === 'Already locked';
    if (anomalyCount > 0 || alreadyLocked) {
      await refreshPayrollMonth(target.key);
      if (lockTarget.value !== target) return;
      if (error.value || summary.value.lock_status === 'locked' || Number(summary.value.anomaly_count || 0) > 0) {
        lockTarget.value = null;
      } else {
        lockError.value = alreadyLocked
          ? '這個月的薪資已鎖帳，請重新載入薪資資料。'
          : `鎖帳時發現 ${anomalyCount} 筆點名異常。請重新載入薪資資料。`;
      }
    } else if (lockTarget.value === target) {
      lockError.value = e.conflictMessage || '鎖帳未完成，請稍後重試。';
    } else {
      await refreshPayrollMonth(target.key);
    }
  } finally {
    pendingPayrollMonthChanges.delete(target.key);
  }
}

function openReopenModal(event) {
  if (!canReopen.value) return;
  const month = selectedMonth.value;
  const branchId = props.branchId;
  const key = payrollMonthKey.value;
  if (reopenTarget.value?.key !== key) reopenReason.value = '';
  reopenTarget.value = { key, month, branchId, branchName: props.branchName || '目前分校' };
  reopenTrigger.value = event.currentTarget;
  reopenError.value = '';
  showReopenModal.value = true;
}

function clearReopenScope() {
  showReopenModal.value = false;
  reopenTarget.value = null;
  reopenReason.value = '';
  reopenError.value = '';
  reopening.value = false;
}

function restoreReopenFocus(event) {
  event.preventDefault();
  const trigger = reopenTrigger.value;
  if (trigger?.isConnected) trigger.focus();
  else if (payrollStatusRegion.value) payrollStatusRegion.value.focus();
  else payrollFilters.value?.focus();
}

async function doReopen() {
  const target = reopenTarget.value;
  const reason = reopenReason.value;
  if (!target || target.key !== payrollMonthKey.value || !canReopen.value || !reason.trim()) return;
  reopenError.value = '';
  reopening.value = true;
  pendingPayrollMonthChanges.add(target.key);
  try {
    await reopenPayroll({ month: target.month, branchId: target.branchId, reason });
    await refreshPayrollMonth(target.key);
    if (reopenTarget.value === target) clearReopenScope();
  } catch (e) {
    if (reopenTarget.value === target) reopenError.value = e.message ? `重開失敗，${e.message}` : '重開失敗，請稍後再試。';
    else await refreshPayrollMonth(target.key);
  } finally {
    pendingPayrollMonthChanges.delete(target.key);
    if (reopenTarget.value === target) reopening.value = false;
  }
}

function formatNum(n) {
  if (n == null) return '0';
  return Number(n).toLocaleString('zh-TW');
}

function classTypeLabel(ct) {
  const map = { one_on_one: '一對一', one_on_two: '一對二', one_on_three: '一對三', tutoring: '輔導' };
  return map[ct] || ct;
}

// ── Rules Settings ──────────────────────────
const showRulesModal = ref(false);
const rulesLoading = ref(false);
const rulesError = ref('');
const rulesData = ref({});
const ruleForm = ref({ base_rates: {}, headcount_bonus: 50 });
const ruleFormSnapshot = ref('');
const rulesSaving = ref(false);
const rulesSaveError = ref('');
const ruleErrors = ref({});
const showResetConfirm = ref(false);
const showRulesDiscard = ref(false);
const rulesTrigger = ref(null);
const rulesFieldFocus = ref(null);
const rulesBranchId = ref(null);
const selectedBranchKey = computed(() => String(props.branchId ?? ''));
const hasPendingRulesSave = computed(() => pendingRulesSaves.has(selectedBranchKey.value));
const hasPendingRateSave = computed(() => hasPendingRulesSave.value
  || Array.from(pendingTeacherRuleSaves.values()).includes(selectedBranchKey.value));
const canOpenRules = computed(() => summaryReady.value && !payrollMonthPending.value && !hasPendingRateSave.value);
let rulesRequestSerial = 0;
let rulesMounted = true;
onBeforeUnmount(() => { rulesMounted = false; });

const rateFields = [
  { key: 'high', label: '高中' },
  { key: 'junior', label: '國中' },
  { key: 'elementary', label: '國小' },
  { key: 'tutoring', label: '輔導' },
];

const isRulesReadonly = computed(() => summary.value.lock_status === 'locked');
const isRulesDirty = computed(() => JSON.stringify(ruleForm.value) !== ruleFormSnapshot.value);

async function openRulesModal(event) {
  if (!canOpenRules.value) return;
  rulesTrigger.value = event.currentTarget;
  rulesBranchId.value = props.branchId;
  rulesSaveError.value = '';
  showRulesModal.value = true;
  await loadRules();
}

function isCurrentRulesRequest(serial) {
  return rulesMounted && serial === rulesRequestSerial && showRulesModal.value && rulesBranchId.value === props.branchId;
}

async function loadRules() {
  const serial = ++rulesRequestSerial;
  if (!isCurrentRulesRequest(serial)) return;
  rulesLoading.value = true;
  rulesError.value = '';
  ruleErrors.value = {};
  try {
    const data = await fetchPayrollRules({ branchId: rulesBranchId.value });
    if (!isCurrentRulesRequest(serial)) return;
    rulesData.value = data;
    ruleForm.value = {
      base_rates: { ...data.base_rates },
      headcount_bonus: data.headcount_bonus,
    };
    ruleFormSnapshot.value = JSON.stringify(ruleForm.value);
  } catch (e) {
    if (isCurrentRulesRequest(serial)) rulesError.value = e.message || '載入失敗';
  } finally {
    if (isCurrentRulesRequest(serial)) rulesLoading.value = false;
  }
}

function validateRules() {
  const errs = {};
  for (const f of rateFields) {
    const v = ruleForm.value.base_rates[f.key];
    if (v == null || v === '') errs[f.key] = '必填';
    else if (v < 100 || v > 2000) errs[f.key] = '100–2000';
  }
  ruleErrors.value = errs;
  return Object.keys(errs).length === 0;
}

async function saveRules() {
  const serial = rulesRequestSerial;
  if (!isCurrentRulesRequest(serial)) return;
  if (!canOpenRules.value || rulesLoading.value || rulesError.value || isRulesReadonly.value || !isRulesDirty.value) return;
  rulesSaveError.value = '';
  if (!validateRules()) return;
  const branchId = rulesBranchId.value;
  const branchKey = selectedBranchKey.value;
  pendingRulesSaves.add(branchKey);
  rulesSaving.value = true;
  try {
    await updatePayrollRules({
      branchId,
      baseRates: ruleForm.value.base_rates,
      headcountBonus: ruleForm.value.headcount_bonus,
    });
    if (rulesMounted && branchKey === selectedBranchKey.value) await loadData();
    payrollRulesChanged.value = { branchKey, view: payrollView };
    if (isCurrentRulesRequest(serial)) closeRulesScope();
  } catch (e) {
    if (isCurrentRulesRequest(serial)) rulesSaveError.value = e.message ? `儲存失敗，${e.message}` : '儲存失敗，請稍後再試。';
  } finally {
    pendingRulesSaves.delete(branchKey);
    if (isCurrentRulesRequest(serial)) rulesSaving.value = false;
  }
}

function confirmCloseRules() {
  if (rulesSaving.value) return;
  if (!rulesLoading.value && !rulesError.value && isRulesDirty.value && !isRulesReadonly.value) {
    rulesFieldFocus.value = document.activeElement;
    showRulesDiscard.value = true;
    return;
  }
  closeRulesScope();
}

function closeRulesScope() {
  rulesRequestSerial++;
  rulesLoading.value = false;
  rulesSaving.value = false;
  showResetConfirm.value = false;
  showRulesDiscard.value = false;
  showRulesModal.value = false;
}

function restoreRulesTrigger(event) {
  event.preventDefault();
  const trigger = rulesTrigger.value;
  if (trigger?.isConnected && !trigger.disabled) trigger.focus();
  else payrollFilters.value?.focus();
}

function restoreRulesFieldFocus(event) {
  event.preventDefault();
  if (showRulesModal.value) rulesFieldFocus.value?.focus();
}

function resetToDefaults() {
  rulesFieldFocus.value = document.activeElement;
  showResetConfirm.value = true;
}

function doResetDefaults() {
  if (rulesData.value.defaults) {
    ruleForm.value = {
      base_rates: { ...rulesData.value.defaults.base_rates },
      headcount_bonus: rulesData.value.defaults.headcount_bonus,
    };
    ruleErrors.value = {};
    rulesSaveError.value = '';
  }
  showResetConfirm.value = false;
}

// ── Teacher Override Rules ──
const showTeacherRuleModal = ref(false);
const showTeacherRuleRestore = ref(false);
const trLoading = ref(false);
const trSaving = ref(false);
const trHasOverride = ref(false);
const trScope = ref(null);
const trReturnFocus = ref(null);
const trRestoreTrigger = ref(null);
const trLoadError = ref('');
const trSaveError = ref('');
const trForm = ref({ base_rates: { high: 400, junior: 350, elementary: 300, tutoring: 200 }, headcount_bonus: 50 });
// in-app bug 198: default a teacher rate's effective date to the FIRST DAY OF THE
// VIEWED payroll month, not today — effective-dated rules are not retroactive, so
// defaulting to today silently failed to correct the month the admin was reviewing.
const trEffectiveFrom = ref(`${selectedMonth.value}-01`);
const trHasValidDate = computed(() => /^\d{4}-\d{2}-\d{2}$/.test(trEffectiveFrom.value));
const trHistory = ref([]);

function teacherRuleSaveKey(teacherId) {
  return JSON.stringify([selectedBranchKey.value, String(teacherId)]);
}

function canOpenTeacherRule(teacherId) {
  return summaryReady.value && !payrollMonthPending.value && !hasPendingRulesSave.value
    && !pendingTeacherRuleSaves.has(teacherRuleSaveKey(teacherId));
}

async function openTeacherRuleModal(teacherId, event) {
  if (expandedId.value !== teacherId || !canOpenTeacherRule(teacherId)) return;
  const teacher = teachers.value.find(row => row.teacher_id === teacherId);
  if (!teacher) return;
  trScope.value = { teacherId, teacherName: teacher.teacher_name, month: selectedMonth.value, branchId: props.branchId };
  trReturnFocus.value = { ...trScope.value, trigger: event.currentTarget };
  trSaveError.value = '';
  showTeacherRuleModal.value = true;
  await loadTeacherRule();
}

function isCurrentTeacherRule(target) {
  return rulesMounted && target && trScope.value === target && target.month === selectedMonth.value && target.branchId === props.branchId;
}

async function loadTeacherRule() {
  const target = trScope.value;
  if (!isCurrentTeacherRule(target) || trLoading.value) return;
  trLoading.value = true;
  trLoadError.value = '';
  try {
    const data = await fetchTeacherPayrollRules({ branchId: target.branchId, teacherId: target.teacherId });
    if (!isCurrentTeacherRule(target)) return;
    trHasOverride.value = data.has_override;
    trForm.value = {
      base_rates: { ...data.base_rates },
      headcount_bonus: data.headcount_bonus,
    };
    // in-app bug 198: default to the viewed month's first day so a correction applies to
    // the month under review (not the last card's date / today, which silently no-ops on past months).
    trEffectiveFrom.value = `${target.month}-01`;
    trHistory.value = Array.isArray(data.history) ? data.history : [];
  } catch (e) {
    if (isCurrentTeacherRule(target)) trLoadError.value = e.message || '請稍後再試。';
  } finally {
    if (isCurrentTeacherRule(target)) trLoading.value = false;
  }
}

function closeTeacherRuleScope() {
  trScope.value = null;
  trLoading.value = false;
  trSaving.value = false;
  showTeacherRuleRestore.value = false;
  showTeacherRuleModal.value = false;
}

function restoreTeacherRuleFocus(event) {
  event.preventDefault();
  const target = trReturnFocus.value;
  if (target?.branchId === props.branchId && target?.month === selectedMonth.value) {
    const trigger = target.trigger?.isConnected ? target.trigger : document.getElementById(`payroll-teacher-${target.teacherId}`);
    if (trigger) {
      trigger.focus();
      return;
    }
  }
  payrollFilters.value?.focus();
}

function openTeacherRuleRestore(event) {
  const target = trScope.value;
  if (!isCurrentTeacherRule(target) || !canOpenTeacherRule(target.teacherId) || !trHasValidDate.value) return;
  trRestoreTrigger.value = event.currentTarget;
  showTeacherRuleRestore.value = true;
}

function restoreTeacherRuleAction(event) {
  event.preventDefault();
  if (showTeacherRuleModal.value) trRestoreTrigger.value?.focus();
}

async function applyTeacherRule(action) {
  const target = trScope.value;
  if (!isCurrentTeacherRule(target) || !canOpenTeacherRule(target.teacherId) || trLoading.value || trLoadError.value) return;
  // An undated restore uses the legacy API path that deletes rate history.
  if (!trHasValidDate.value) return;
  const restore = action === 'restore';
  const scope = { branchId: target.branchId, teacherId: target.teacherId, effectiveFrom: trEffectiveFrom.value };
  const key = teacherRuleSaveKey(target.teacherId);
  trSaveError.value = '';
  pendingTeacherRuleSaves.set(key, selectedBranchKey.value);
  trSaving.value = true;
  try {
    if (restore) await deleteTeacherPayrollRules(scope);
    else await updateTeacherPayrollRules({ ...scope, baseRates: trForm.value.base_rates, headcountBonus: trForm.value.headcount_bonus });
    if (!isCurrentTeacherRule(target)) {
      teacherRuleSaved.value = { branchKey: String(target.branchId ?? '') };
      return;
    }
    await loadData();
    if (isCurrentTeacherRule(target)) closeTeacherRuleScope();
  } catch (e) {
    if (isCurrentTeacherRule(target)) {
      trSaveError.value = `${restore ? '恢復失敗' : '儲存失敗'}，${e.message || '請稍後再試。'}`;
    }
  } finally {
    pendingTeacherRuleSaves.delete(key);
    if (isCurrentTeacherRule(target)) trSaving.value = false;
  }
}

watch(teacherRuleSaved, ({ branchKey }) => {
  if (selectedBranchKey.value === branchKey) loadData();
}, { flush: 'sync' });

watch(() => props.branchId, () => {
  if (showRulesModal.value) closeRulesScope();
  loadData();
}, { flush: 'sync' });
watch(payrollMonthChanged, ({ key, view }) => {
  if (view !== payrollView && key === payrollMonthKey.value) loadData();
}, { flush: 'sync' });
watch(payrollRulesChanged, ({ branchKey, view }) => {
  if (view !== payrollView && branchKey === selectedBranchKey.value) loadData();
}, { flush: 'sync' });
watch([() => props.branchId, selectedMonth], () => {
  if (lockTarget.value) {
    lockTrigger = null;
    lockTarget.value = null;
  }
  if (reopenTarget.value) clearReopenScope();
  if (trScope.value) closeTeacherRuleScope();
}, { flush: 'sync' });
onBeforeUnmount(() => {
  payrollViewActive = false;
  lockTrigger = null;
  lockTarget.value = null;
  reopenTarget.value = null;
});
onMounted(loadData);
</script>

<style scoped>
.payroll-page :deep(.at-btn),
.payroll-page button,
.payroll-page input,
.payroll-page textarea { min-height: 44px; }
.payroll-page .teacher-row,
.payroll-page .table-header .sortable {
  font: inherit;
  color: inherit;
  text-align: left;
  background: transparent;
  border: 0;
}
.payroll-page .teacher-row { width: 100%; }
.payroll-page .teacher-row:focus-visible,
.payroll-page .table-header .sortable:focus-visible {
  outline: none;
  box-shadow: inset 0 0 0 3px var(--ds-focus-ring);
}
/* ─── Layout ─────────────────────────────── */
.payroll-page {
  max-width: 1200px;
  margin: 0 auto;
  padding: 0 0 32px;
}

/* ─── Card ───────────────────────────────── */
.payroll-card {
  background: var(--ds-canvas);
  border-radius: 16px;
  border: 1px solid var(--ds-canvas-soft);
  padding: 24px;
  box-shadow: 0 1px 4px rgba(0,0,0,0.05);
}

/* ─── Error / Empty States ───────────────── */
.error-state { text-align: center; padding: 40px 16px; }
.error-icon-wrap {
  width: 56px;
  height: 56px;
  background: var(--ds-danger-wash);
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  margin: 0 auto 12px;
}
.error-icon-wrap .material-symbols-outlined { color: var(--ds-danger); font-size: 1.8rem; }
.error-state p { color: var(--ds-ink-mute); margin-bottom: 12px; }

.empty-state { text-align: center; padding: 56px 16px; }
.empty-icon-wrap {
  width: 64px;
  height: 64px;
  background: var(--ds-canvas-soft);
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  margin: 0 auto 14px;
}
.empty-icon-wrap .material-symbols-outlined { color: var(--ds-hairline); font-size: 2rem; }
.empty-title { font-size: 1rem; font-weight: 600; color: var(--ds-ink); margin: 0 0 6px; }
.empty-sub { font-size: 0.85rem; color: var(--ds-hairline); margin: 0; }

/* ─── Teacher Table ──────────────────────── */
.teacher-table {
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 12px;
  overflow: hidden;
}
.table-header,
.teacher-row {
  display: grid;
  grid-template-columns: 2fr 1fr 1fr 1fr 1fr 1fr 1.6fr 0.8fr;
  padding: 10px 16px;
  align-items: center;
  font-size: 0.83rem;
}
.table-header {
  background: var(--ds-canvas-soft);
  font-weight: 700;
  color: var(--ds-ink);
  border-bottom: 1px solid var(--ds-canvas-soft);
  position: sticky;
  top: 0;
}
.sortable {
  cursor: pointer;
  display: flex;
  align-items: center;
  gap: 3px;
  user-select: none;
  transition: color 0.15s;
}
.sortable:hover { color: var(--ds-ink-mute); }
.sort-icon { font-size: 0.9rem; color: var(--ds-canvas-soft); transition: color 0.15s; }
.sort-icon.active { color: var(--ds-ink-mute); }

.teacher-row-wrap { border-top: 1px solid var(--ds-canvas-soft); }
.teacher-row-wrap.is-expanded { background: var(--ds-canvas-soft); }
.teacher-row {
  cursor: pointer;
  transition: background 0.12s;
}
.teacher-row:hover { background: var(--ds-canvas-soft); }

.expand-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 22px;
  height: 22px;
  border-radius: 6px;
  background: var(--ds-canvas-soft);
  margin-right: 6px;
  flex-shrink: 0;
  transition: background 0.15s;
}
.expand-btn .material-symbols-outlined { font-size: 1rem; transition: transform 0.2s; color: var(--ds-ink-mute); }
.expand-btn.expanded { background: var(--ds-canvas-soft); }
.expand-btn.expanded .material-symbols-outlined { transform: rotate(180deg); color: var(--ds-ink-mute); }

.teacher-avatar {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 28px;
  border-radius: 50%;
  background: linear-gradient(135deg, var(--ds-ink-mute), var(--ds-ink-mute));
  color: var(--ds-canvas);
  font-size: 0.75rem;
  font-weight: 700;
  margin-right: 8px;
  flex-shrink: 0;
}

.col-name { display: flex; align-items: center; font-weight: 500; color: var(--ds-ink); gap: 4px; flex-wrap: wrap; }
.col-hours { color: var(--ds-ink); font-weight: 500; }
.teacher-mobile-label, .teacher-mobile-unit { display: none; }

.override-tag {
  display: inline-flex;
  align-items: center;
  padding: 1px 6px;
  font-size: 0.65rem;
  font-weight: 600;
  color: var(--ds-ink-mute);
  background: var(--ds-canvas-soft);
  border-radius: 4px;
  white-space: nowrap;
}
.col-unit { font-size: 0.7rem; color: var(--ds-hairline); margin-left: 1px; }

.level-pill { font-size: 0.75rem; font-weight: 600; }
.level-pill.high { color: var(--ds-ink-mute); }
.level-pill.junior { color: var(--ds-ink-mute); }
.level-pill.elem { color: var(--ds-success); }
.level-pill.tutor { color: var(--ds-warning); }

.salary-chip {
  display: inline-block;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
  font-weight: 700;
  font-size: 0.82rem;
  padding: 3px 10px;
  border-radius: 8px;
  border: 1px solid var(--ds-canvas-soft);
}

.count-badge {
  display: inline-block;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink);
  font-weight: 600;
  font-size: 0.78rem;
  padding: 2px 8px;
  border-radius: 6px;
}

/* ─── Session Detail ─────────────────────── */
.expand-slide-enter-active { animation: slideDown 0.18s ease-out; }
.expand-slide-leave-active { animation: slideUp 0.15s ease-in; }
@keyframes slideDown {
  from { opacity: 0; transform: translateY(-6px); }
  to { opacity: 1; transform: translateY(0); }
}
@keyframes slideUp {
  from { opacity: 1; transform: translateY(0); }
  to { opacity: 0; transform: translateY(-4px); }
}

.session-detail {
  background: var(--ds-canvas-soft);
  padding: 14px 20px 14px 32px;
  border-top: 1px solid var(--ds-canvas-soft);
}
.session-loading, .session-empty {
  display: flex;
  align-items: center;
  gap: 8px;
  color: var(--ds-hairline);
  font-size: 0.85rem;
  padding: 8px 0;
}
.session-table { font-size: 0.79rem; }
.session-header,
.session-row {
  display: grid;
  grid-template-columns: 0.9fr 1.2fr 1fr 0.7fr 0.8fr 0.6fr 1.6fr 0.6fr 0.8fr;
  padding: 6px 2px;
  align-items: center;
}
.session-header {
  font-weight: 700;
  color: var(--ds-hairline);
  border-bottom: 1px solid var(--ds-canvas-soft);
  font-size: 0.72rem;
  text-transform: uppercase;
  letter-spacing: 0.03em;
}
.session-row {
  border-bottom: 1px solid var(--ds-canvas-soft);
  color: var(--ds-ink);
}
.session-row:last-child { border-bottom: none; }

.level-tag {
  display: inline-block;
  font-size: 0.72rem;
  font-weight: 600;
  padding: 1px 6px;
  border-radius: 4px;
}
.level-tag.high { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.level-tag.junior { background: var(--ds-canvas-soft); color: var(--ds-ink); }
.level-tag.elem { background: var(--ds-success-wash); color: var(--ds-success); }
.level-tag.tutoring { background: var(--ds-warning-wash); color: var(--ds-warning); }

.type-tag {
  display: inline-block;
  font-size: 0.72rem;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink);
  padding: 1px 6px;
  border-radius: 4px;
  font-weight: 500;
}

.rate-formula { display: flex; align-items: center; gap: 3px; font-size: 0.75rem; }
.rate-base { color: var(--ds-ink); font-weight: 500; }
.rate-op { color: var(--ds-hairline); }
.rate-bonus { color: var(--ds-ink-mute); }
.rate-eff { color: var(--ds-ink-mute); font-weight: 700; }

.s-cb { font-size: 0.75rem; color: var(--ds-hairline); text-align: center; }
.s-cb.has-cb { color: var(--ds-success); font-weight: 600; }

/* var(--ds-ink)：併堂「最高時薪」說明列（橫跨整列，視覺上附屬於上一堂）*/
.session-concurrency-note {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px 10px;
  padding: 4px 10px 8px 28px;
  margin-top: -4px;
  font-size: 0.72rem;
  color: var(--ds-success);
  background: var(--ds-success-wash);
  border-bottom: 1px solid var(--ds-canvas-soft);
}
.session-concurrency-note .material-symbols-outlined { font-size: 1rem; color: var(--ds-success); }
.session-concurrency-note .cc-seg { white-space: nowrap; }

/* ─── Responsive ─────────────────────────── */
@media (max-width: 768px) {
  .table-header { grid-template-columns: repeat(3, minmax(0, 1fr)); }
  .sortable { justify-content: center; min-width: 0; }
  .sort-icon { color: var(--ds-ink-mute); }
  .sort-icon.active { color: var(--ds-ink); }
  .teacher-row {
    grid-template-columns: repeat(4, minmax(0, 1fr));
    grid-template-areas:
      'name name name name'
      'salary salary hours count'
      'high junior elem tutor';
    align-items: start;
    gap: 10px 8px;
    text-align: start;
  }
  .teacher-row .col-name { grid-area: name; }
  .teacher-row .col-salary { grid-area: salary; }
  .teacher-row .col-hours { grid-area: hours; }
  .teacher-row .col-count { grid-area: count; }
  .teacher-row .col-high { grid-area: high; }
  .teacher-row .col-junior { grid-area: junior; }
  .teacher-row .col-elem { grid-area: elem; }
  .teacher-row .col-tutor { grid-area: tutor; }
  .teacher-row > span { min-width: 0; overflow-wrap: anywhere; }
  .teacher-row .level-pill { color: var(--ds-ink); font-size: inherit; }
  .teacher-row .col-unit { color: var(--ds-ink-mute); font-size: inherit; }
  .teacher-row .col-salary .override-tag { white-space: normal; }
  .teacher-row .salary-chip, .teacher-row .count-badge { font-size: inherit; }
  .teacher-row .count-badge { padding-inline: 0; }
  .teacher-mobile-label {
    display: block;
    margin-bottom: 2px;
    color: var(--ds-ink-mute);
  }
  .teacher-mobile-unit { display: inline; margin-left: 1px; }
  .session-header, .session-row { grid-template-columns: 0.9fr 1.2fr 0.7fr 0.6fr 0.8fr; }
  .hide-mobile { display: none !important; }
  .payroll-card { padding: 16px; }
}
</style>
